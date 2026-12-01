<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Approval;
use App\Models\Attachment;
use App\Models\KbArticle;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Audit;
use App\Services\SlaService;
use App\Services\TicketAbilities;
use App\Services\TicketWorkflow;
use App\Support\Roles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class TicketController extends Controller
{
    public function __construct(private TicketWorkflow $flow, private SlaService $sla) {}

    // ------------------------------------------------------------------ Listes

    private function query(Request $r)
    {
        $u = $r->user();
        $q = Ticket::query()->visibleTo($u)->with(['tags:id,name', 'requester:id,name', 'assignee:id,name', 'group:id,name', 'category:id,name,is_security', 'catalogItem:id,name']);

        match ($r->input('scope')) {
            'mine' => $q->where(fn ($w) => $w->where('requester_id', $u->id)->orWhere('beneficiary_id', $u->id)),
            'assigned' => $q->where('assignee_id', $u->id),
            'groups' => $q->whereIn('group_id', $u->groupIds() ?: [0]),
            'to_qualify' => $q->where('status', Ticket::NOUVEAU),
            'unassigned' => $q->whereNull('assignee_id')->whereNotIn('status', Ticket::DONE),
            'late' => $q->whereNotIn('status', Ticket::DONE)->whereNotIn('status', Ticket::SUSPENDED)->where(fn ($w) => $w
                ->where('resolution_due_at', '<', now())
                ->orWhere(fn ($x) => $x->whereNull('acknowledged_at')->where('ack_due_at', '<', now()))),
            'at_risk' => $q->whereNotIn('status', Ticket::DONE)->whereNotNull('escalation_flags->seuil_75'),
            'p1' => $q->where('priority', 'P1')->whereNotIn('status', Ticket::DONE),
            'security' => $q->whereHas('category', fn ($c) => $c->where('is_security', true)),
            'open' => $q->whereNotIn('status', Ticket::DONE),
            default => null,
        };

        if ($r->filled('tag')) {
            $q->whereHas('tags', fn ($w) => $w->where('name', $r->input('tag')));
        }
        foreach (['type', 'priority', 'category_id', 'group_id', 'assignee_id', 'channel', 'it_service_id', 'requester_id'] as $f) {
            if ($r->filled($f)) {
                $q->whereIn($f, (array) $r->input($f));
            }
        }
        if ($r->filled('status')) {
            $q->whereIn('status', (array) $r->input('status'));
        }
        if ($r->filled('q')) {
            $s = '%'.str_replace(['%', '_'], ['\%', '\_'], $r->input('q')).'%';
            $q->where(fn ($w) => $w->where('number', 'like', $s)->orWhere('title', 'like', $s)->orWhere('description', 'like', $s));
        }
        if ($r->filled('from')) {
            $q->where('registered_at', '>=', $r->date('from')->startOfDay());
        }
        if ($r->filled('to')) {
            $q->where('registered_at', '<=', $r->date('to')->endOfDay());
        }
        $sort = in_array($r->input('sort'), ['registered_at', 'priority', 'resolution_due_at', 'status', 'number', 'updated_at'], true) ? $r->input('sort') : 'registered_at';
        $q->orderBy($sort, $r->input('dir') === 'asc' ? 'asc' : 'desc')->orderByDesc('id');

        return $q;
    }

    public function index(Request $r)
    {
        $page = $this->query($r)->paginate(min(100, (int) $r->input('per_page', 25)));
        $page->getCollection()->transform(fn ($t) => $this->summary($t));

        return $page;
    }

    /** EF-126 : export CSV (ouvrable dans Excel). */
    public function export(Request $r)
    {
        abort_unless($r->user()->isAgent() || $r->user()->hasRole(Roles::DSI, Roles::ADMIN), 403);
        $rows = $this->query($r)->with('itService:id,name')->limit(20000)->get();
        Audit::log('export_tickets', null, null, ['count' => $rows->count()]);
        $headers = ['Numéro', 'Type', 'Canal', 'Statut', 'Priorité', 'Impact', 'Gravité', 'Catégorie', 'Catalogue', 'Service', 'Titre', 'Demandeur', 'Groupe', 'Technicien', 'Niveau',
            'Enregistré le', 'Pris en compte le', 'Contourné le', 'Résolu le', 'Clos le', 'Échéance prise en compte', 'Échéance résolution',
            'Suspension (min)', 'Durée effective (min)', 'Prise en compte respectée', 'Contournement respecté', 'Résolution respectée', 'Rouvert'];
        $d = fn ($v) => $v?->format('d/m/Y H:i') ?? '';
        $b = fn ($v) => $v === null ? '' : ($v ? 'oui' : 'non');

        return response()->streamDownload(function () use ($rows, $headers, $d, $b) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers, ';');
            foreach ($rows as $t) {
                fputcsv($out, [$t->number, $t->type, $t->channel, Ticket::STATUS_LABELS[$t->status] ?? $t->status, $t->priority, $t->impact, $t->gravity,
                    $t->category?->name, $t->catalogItem?->name, $t->itService?->name, $t->title, $t->requester?->name, $t->group?->name, $t->assignee?->name, $t->level,
                    $d($t->registered_at), $d($t->acknowledged_at), $d($t->workaround_at), $d($t->resolved_at), $d($t->closed_at), $d($t->ack_due_at), $d($t->resolution_due_at),
                    $t->suspended_minutes, $t->effective_minutes, $b($t->ack_met), $b($t->workaround_met), $b($t->resolution_met), $b($t->reopened_within_5_days)], ';');
            }
            fclose($out);
        }, 'tickets-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** EF-08 : saisines ouvertes similaires. */
    public function similar(Request $r)
    {
        $q = Ticket::query()->visibleTo($r->user())->whereNotIn('status', Ticket::DONE)->where('registered_at', '>=', now()->subDays(7));
        if ($r->filled('category_id')) {
            $q->where('category_id', $r->input('category_id'));
        }
        if ($r->filled('it_service_id')) {
            $q->where('it_service_id', $r->input('it_service_id'));
        }
        if ($r->filled('q')) {
            $words = array_filter(preg_split('/\s+/', mb_strtolower($r->input('q'))), fn ($w) => mb_strlen($w) > 3);
            if ($words) {
                $q->where(fn ($w) => collect($words)->each(fn ($word) => $w->orWhere('title', 'like', "%$word%")));
            }
        } elseif (! $r->filled('category_id') && ! $r->filled('it_service_id')) {
            return [];
        }
        if ($r->filled('exclude')) {
            $q->where('id', '!=', $r->input('exclude'));
        }

        return $q->latest('registered_at')->limit(5)->get(['id', 'number', 'title', 'status', 'priority', 'registered_at'])
            ->map(fn ($t) => $t->only('id', 'number', 'title', 'priority', 'registered_at') + ['status_label' => Ticket::STATUS_LABELS[$t->status]]);
    }

    /** Aide au calcul de priorité (EF-20, EF-24) pour l'interface. */
    public function priority(Request $r)
    {
        $d = $r->validate(['impact' => 'required|in:A,B,C,D', 'gravity' => 'required|integer|between:1,4', 'security' => 'boolean', 'spread' => 'boolean']);
        $g = $r->boolean('security') ? $this->sla->securityGravity((int) $d['gravity'], $r->boolean('spread')) : (int) $d['gravity'];

        return ['gravity' => $g, 'priority' => $this->sla->priorityFor($d['impact'], $g)];
    }

    public function approvals(Request $r)
    {
        $u = $r->user();
        $ids = User::query()->where('delegate_id', $u->id)->pluck('id')->push($u->id);

        return Approval::query()->with(['ticket.requester:id,name', 'ticket.catalogItem:id,name', 'approver:id,name'])
            ->whereIn('approver_id', $ids)
            ->when($r->input('state', 'pending') === 'pending', fn ($q) => $q->where('decision', 'en_attente'), fn ($q) => $q->where('decision', '!=', 'en_attente'))
            ->latest('requested_at')->limit(200)->get()
            ->map(fn ($a) => [
                'id' => $a->id, 'decision' => $a->decision, 'requested_at' => $a->requested_at, 'decided_at' => $a->decided_at, 'reason' => $a->reason,
                'approver' => $a->approver?->name, 'delegated' => $a->approver_id !== $u->id,
                'ticket' => $a->ticket ? $a->ticket->only('id', 'number', 'title', 'description', 'form_data') + [
                    'requester' => $a->ticket->requester?->name, 'catalog' => $a->ticket->catalogItem?->name] : null,
            ]);
    }

    // ------------------------------------------------------------------ Création

    public function store(Request $r)
    {
        $d = $r->validate([
            'title' => 'required|string|max:200',
            'description' => 'required|string|max:20000',
            'symptoms' => 'nullable|string|max:5000',
            'workstation' => 'nullable|string|max:100',
            'error_message' => 'nullable|string|max:5000',
            'category_id' => 'nullable|exists:categories,id',
            'catalog_item_id' => 'nullable|exists:catalog_items,id',
            'it_service_id' => 'nullable|exists:it_services,id',
            'form_data' => 'nullable|array',
            'requester_id' => 'nullable|exists:users,id',
            'beneficiary_id' => 'nullable|exists:users,id',
            'channel' => ['nullable', Rule::in(['portail', 'courriel', 'telephone', 'visite', 'courrier', 'supervision'])],
            'registered_at' => 'nullable|date',
            'parent_id' => 'nullable|exists:tickets,id',
            // Qualification immédiate par un agent
            'type' => 'nullable|in:incident,demande',
            'impact' => 'nullable|in:A,B,C,D',
            'gravity' => 'nullable|integer|between:1,4',
            'doubt_impact' => 'boolean',
            'doubt_gravity' => 'boolean',
            'security_spread' => 'boolean',
            'group_id' => 'nullable|exists:support_groups,id',
        ]);
        // Matrice des droits §2.2 : les profils DSI et Administrateur ne créent pas de tickets
        abort_if($r->user()->hasRole(Roles::DSI, Roles::ADMIN) && ! $r->user()->isAgent(), 403, 'Votre profil ne permet pas de créer de ticket.');
        $t = $this->flow->create($d, $r->user());

        return response()->json($this->detail($t, $r->user()), 201);
    }

    // ------------------------------------------------------------------ Détail

    public function show(Request $r, Ticket $ticket)
    {
        abort_unless($ticket->isVisibleTo($r->user()), 403, 'Vous n\'avez pas accès à ce ticket.');
        if ($ticket->isSecurity()) {
            Audit::log('consultation_ticket_securite', $ticket); // ENF-04 : consultation des tickets sensibles
        }

        return $this->detail($ticket, $r->user());
    }

    // ------------------------------------------------------------------ Actions du cycle de vie

    public function action(Request $r, Ticket $ticket, string $action)
    {
        $u = $r->user();
        abort_unless($ticket->isVisibleTo($u), 403);
        $ticket->load('category', 'catalogItem', 'requester', 'assignee', 'group', 'approvals.approver', 'survey', 'itService');
        $check = $action === 'lower_p1' ? 'prioritize' : $action;
        TicketAbilities::check($u, $ticket, $check);

        switch ($action) {
            case 'qualify':
                $d = $r->validate([
                    'type' => 'required|in:incident,demande', 'category_id' => 'required|exists:categories,id',
                    'catalog_item_id' => 'nullable|exists:catalog_items,id', 'it_service_id' => 'nullable|exists:it_services,id',
                    'impact' => 'nullable|in:A,B,C,D', 'gravity' => 'nullable|integer|between:1,4', 'doubt_impact' => 'boolean', 'doubt_gravity' => 'boolean',
                    'security_spread' => 'boolean', 'group_id' => 'nullable|exists:support_groups,id', 'form_data' => 'nullable|array',
                    'justification' => 'nullable|string|max:2000', 'approver_id' => 'nullable|exists:users,id',
                ]);
                $this->flow->qualify($ticket, $d, $u);
                break;
            case 'prioritize':
                $d = $r->validate(['impact' => 'required|in:A,B,C,D', 'gravity' => 'required|integer|between:1,4', 'doubt_impact' => 'boolean',
                    'doubt_gravity' => 'boolean', 'security_spread' => 'boolean', 'justification' => 'required|string|max:2000']);
                $this->flow->reprioritize($ticket, $d, $u);
                break;
            case 'assign':
                $d = $r->validate(['group_id' => 'nullable|exists:support_groups,id', 'assignee_id' => 'nullable|exists:users,id']);
                $this->flow->assign($ticket, $d['group_id'] ?? null, $d['assignee_id'] ?? null, $u);
                break;
            case 'take_charge':
                $this->flow->takeCharge($ticket, $u);
                break;
            case 'start':
                $this->flow->start($ticket, $u);
                break;
            case 'escalate':
                $d = $r->validate(['level' => 'required|in:N1,N2,N3', 'group_id' => 'nullable|exists:support_groups,id', 'diagnosis' => 'required|string|max:5000']);
                $this->flow->escalate($ticket, $d['level'], $d['group_id'] ?? null, $d['diagnosis'], $u);
                break;
            case 'supplier':
                $d = $r->validate(['supplier_id' => 'required|exists:suppliers,id', 'reference' => 'nullable|string|max:100', 'suspend' => 'boolean']);
                $this->flow->supplier($ticket, $d['supplier_id'], $d['reference'] ?? null, $r->boolean('suspend'), $u);
                break;
            case 'suspend':
                $d = $r->validate(['type' => 'required|in:demandeur,fournisseur', 'reason' => 'required|string|max:500', 'question' => 'nullable|string|max:5000']);
                $this->flow->suspend($ticket, $d['type'], $d['reason'], $u, $d['question'] ?? null);
                break;
            case 'resume':
                $this->flow->resume($ticket, $u);
                break;
            case 'workaround':
                $d = $r->validate(['workaround' => 'required|string|max:5000']);
                $this->flow->workaround($ticket, $d['workaround'], $u);
                break;
            case 'resolve':
                $d = $r->validate(['cause' => 'nullable|string|max:5000', 'solution' => 'required|string|max:10000', 'downtime_minutes' => 'nullable|integer|min:0']);
                $this->flow->resolve($ticket, $d, $u);
                break;
            case 'accept':
                $this->flow->requesterDecision($ticket, true, $r->input('comment'), $u);
                break;
            case 'refuse_resolution':
                $d = $r->validate(['comment' => 'required|string|max:5000']);
                $this->flow->requesterDecision($ticket, false, $d['comment'], $u);
                break;
            case 'close':
                $this->flow->close($ticket, $u, $r->input('reason') ?: 'Clôturé par '.$u->name);
                break;
            case 'reopen':
                $d = $r->validate(['comment' => 'required|string|max:5000']);
                $this->flow->reopen($ticket, $d['comment'], $u);
                break;
            case 'redirect':
                $d = $r->validate(['reason_id' => 'required|exists:reasons,id', 'comment' => 'required|string|max:2000']);
                $this->flow->redirect($ticket, $d['reason_id'], $d['comment'], $u);
                break;
            case 'cancel':
                $d = $r->validate(['reason' => 'required|string|max:2000']);
                $this->flow->cancel($ticket, $d['reason'], $u);
                break;
            case 'change_approver':
                $d = $r->validate(['approver_id' => 'required|exists:users,id']);
                $this->flow->changeApprover($ticket, $d['approver_id'], $u);
                break;
            case 'approve':
                $d = $r->validate(['approve' => 'required|boolean', 'reason' => 'nullable|string|max:2000']);
                $this->flow->decide($ticket, $r->boolean('approve'), $d['reason'] ?? null, $u);
                break;
            case 'note':
            case 'reply':
            case 'comment':
                $d = $r->validate(['body' => 'required|string|max:20000', 'time_spent' => 'nullable|integer|min:0|max:6000']);
                $this->flow->note($ticket, $d['body'], $action !== 'note', $d['time_spent'] ?? null, $u);
                break;
            case 'link':
                $d = $r->validate(['parent_id' => 'nullable|exists:tickets,id', 'problem_id' => 'nullable|exists:problems,id', 'article_id' => 'nullable|exists:kb_articles,id']);
                if ($r->has('parent_id')) {
                    abort_if((int) $d['parent_id'] === $ticket->id, 422, 'Un ticket ne peut pas être son propre parent.');
                    $ticket->parent_id = $d['parent_id'];
                    $this->flow->event($ticket, 'lien', ['body' => $d['parent_id'] ? 'Rattaché à l\'incident principal '.Ticket::find($d['parent_id'])->number : 'Rattachement supprimé'], $u);
                }
                if ($r->has('problem_id')) {
                    $ticket->problem_id = $d['problem_id'];
                    $this->flow->event($ticket, 'lien', ['body' => 'Problème lié : '.($ticket->problem()->first()?->number ?? 'aucun')], $u);
                }
                if (! empty($d['article_id'])) {
                    $ticket->articles()->syncWithoutDetaching([$d['article_id']]);
                    $this->flow->event($ticket, 'lien', ['body' => 'Article de connaissance utilisé : '.KbArticle::find($d['article_id'])->title], $u);
                }
                $ticket->save();
                break;
            case 'downtime':
                $d = $r->validate(['downtime_minutes' => 'required|integer|min:0']);
                $ticket->downtime_minutes = $d['downtime_minutes'];
                $ticket->save();
                $this->flow->event($ticket, 'champ', ['field' => 'indisponibilité (min)', 'new_value' => $d['downtime_minutes']], $u);
                break;
            case 'security':
                $d = $r->validate(['pilot' => 'boolean', 'isolation_decided' => 'boolean', 'isolation_note' => 'nullable|string|max:2000']);
                $this->flow->security($ticket, $d, $u);
                break;
            case 'tags':
                $d = $r->validate(['tags' => 'present|array|max:10', 'tags.*' => 'string|max:60']);
                $this->flow->tags($ticket, $d['tags'], $u);
                break;
            case 'follow':
                $this->flow->follow($ticket, $u, $r->boolean('on', true));
                break;
            case 'add_watcher':
                $d = $r->validate(['user_id' => 'required|exists:users,id', 'remove' => 'boolean']);
                $this->flow->follow($ticket, User::findOrFail($d['user_id']), ! $r->boolean('remove'), $u);
                break;
            case 'merge':
                $d = $r->validate(['target' => 'required|string|max:30']);
                $target = Ticket::query()->where('number', $d['target'])->orWhere('id', (int) $d['target'])->first();
                abort_unless($target && $target->isVisibleTo($u), 422, 'Ticket principal introuvable.');
                return $this->detail($this->flow->merge($ticket, $target, $u)->fresh(), $u);
            default:
                abort(404, 'Action inconnue.');
        }

        return $this->detail($ticket->fresh(), $u);
    }

    public function survey(Request $r, Ticket $ticket)
    {
        abort_unless($ticket->requester_id === $r->user()->id || $ticket->beneficiary_id === $r->user()->id, 403);
        $d = $r->validate(['rating' => 'required|integer|between:1,5', 'comment' => 'nullable|string|max:2000']);
        $s = $ticket->survey;
        abort_unless($s && ! $s->answered_at, 422, 'Enquête indisponible ou déjà renseignée.');
        $s->update($d + ['answered_at' => now()]);
        $this->flow->event($ticket, 'enquete', ['body' => "Satisfaction : {$d['rating']}/5".(! empty($d['comment']) ? ' — '.$d['comment'] : ''), 'is_public' => true], $r->user());

        return $this->detail($ticket->fresh(), $r->user());
    }

    // ------------------------------------------------------------------ Pièces jointes (ENF-05)

    public function upload(Request $r, Ticket $ticket)
    {
        abort_unless($ticket->isVisibleTo($r->user()), 403);
        $r->validate(['file' => ['required', 'file', 'max:'.Setting::int('attachment_max_kb'), 'mimes:'.Setting::get('attachment_extensions')]]);
        $f = $r->file('file');
        $path = $f->store('attachments/'.$ticket->id, 'local');
        $a = $ticket->attachments()->create([
            'path' => $path, 'original_name' => mb_substr($f->getClientOriginalName(), 0, 200), 'mime' => $f->getMimeType(),
            'size' => $f->getSize(), 'user_id' => $r->user()->id,
        ]);
        $this->flow->event($ticket, 'piece_jointe', ['body' => 'Pièce jointe ajoutée : '.$a->original_name, 'is_public' => true], $r->user());

        return response()->json($a->only('id', 'original_name', 'size', 'mime', 'created_at'), 201);
    }

    public function download(Request $r, Attachment $attachment)
    {
        $owner = $attachment->attachable;
        if ($owner instanceof Ticket) {
            abort_unless($owner->isVisibleTo($r->user()), 403);
        } elseif ($owner instanceof KbArticle) {
            abort_unless($owner->visibility === 'publique' || $r->user()->isAgent(), 403);
        }

        return Storage::disk('local')->download($attachment->path, $attachment->original_name);
    }

    // ------------------------------------------------------------------ Actions groupées et présence (v2)

    /** Actions groupées sur une sélection de tickets (affecter, étiqueter, suivre, prendre en charge). */
    public function bulk(Request $r)
    {
        $u = $r->user();
        $d = $r->validate(['ids' => 'required|array|min:1|max:100', 'ids.*' => 'integer',
            'action' => 'required|in:assign,tags,follow,take_charge', 'group_id' => 'nullable|exists:support_groups,id',
            'assignee_id' => 'nullable|exists:users,id', 'tags' => 'array', 'tags.*' => 'string|max:60']);
        $done = 0;
        $skipped = [];
        foreach (Ticket::query()->visibleTo($u)->whereIn('id', $d['ids'])->with('category', 'approvals.approver', 'group', 'assignee', 'requester')->get() as $t) {
            $ability = $d['action'] === 'tags' ? 'tags' : $d['action'];
            if (! in_array($ability, TicketAbilities::for($u, $t), true)) {
                $skipped[] = $t->number;
                continue;
            }
            match ($d['action']) {
                'assign' => $this->flow->assign($t, $d['group_id'] ?? $t->group_id, $d['assignee_id'] ?? null, $u),
                'tags' => $this->flow->tags($t, array_unique(array_merge($t->tags()->pluck('name')->all(), $d['tags'] ?? [])), $u),
                'follow' => $this->flow->follow($t, $u, true),
                'take_charge' => $this->flow->takeCharge($t, $u),
            };
            $done++;
        }

        return ['done' => $done, 'skipped' => $skipped];
    }

    /** Détection de collision : qui consulte ce ticket en ce moment (signal toutes les 20 s). */
    public function presence(Request $r, Ticket $ticket)
    {
        abort_unless($ticket->isVisibleTo($r->user()), 403);
        $key = "presence:ticket:{$ticket->id}";
        $now = now()->timestamp;
        $list = collect(\Illuminate\Support\Facades\Cache::get($key, []))->filter(fn ($v) => $now - $v['at'] < 45);
        $list[$r->user()->id] = ['name' => $r->user()->name, 'at' => $now, 'typing' => $r->boolean('typing')];
        \Illuminate\Support\Facades\Cache::put($key, $list->all(), 120);

        return [
            'viewers' => $list->except($r->user()->id)->map(fn ($v, $id) => ['id' => $id, 'name' => $v['name'], 'typing' => $v['typing']])->values(),
            'updated_at' => $ticket->fresh()->updated_at,
        ];
    }

    /** Étapes visibles du suivi (barre de progression du demandeur). */
    private function progress(Ticket $t): array
    {
        $steps = [['key' => 'recu', 'label' => 'Reçu', 'at' => $t->registered_at]];
        if ($t->type === 'demande' && $t->catalogItem && $t->catalogItem->approval !== 'none') {
            $steps[] = ['key' => 'valide', 'label' => 'Validé', 'at' => $t->approved_at];
        }
        $steps[] = ['key' => 'pris', 'label' => 'Pris en charge', 'at' => $t->acknowledged_at];
        $steps[] = ['key' => 'resolu', 'label' => 'Résolu', 'at' => $t->resolved_at];
        $steps[] = ['key' => 'clos', 'label' => 'Clos', 'at' => $t->status === Ticket::CLOS ? $t->closed_at : null];

        return $steps;
    }

    // ------------------------------------------------------------------ Présentation

    public function summary(Ticket $t): array
    {
        return [
            'id' => $t->id, 'number' => $t->number, 'title' => $t->title, 'type' => $t->type, 'status' => $t->status,
            'status_label' => Ticket::STATUS_LABELS[$t->status] ?? $t->status, 'priority' => $t->priority, 'channel' => $t->channel,
            'level' => $t->level, 'registered_at' => $t->registered_at, 'resolution_due_at' => $t->resolution_due_at,
            'requester' => $t->requester?->name, 'assignee' => $t->assignee?->name, 'group' => $t->group?->name,
            'category' => $t->category?->name, 'is_security' => (bool) $t->category?->is_security, 'catalog' => $t->catalogItem?->name,
            'sla' => $this->sla->state($t),
            'tags' => $t->relationLoaded('tags') ? $t->tags->pluck('name') : [],
            'updated_at' => $t->updated_at,
        ];
    }

    public function detail(Ticket $t, User $u): array
    {
        $t->load(['requester.department', 'beneficiary:id,name', 'creator:id,name', 'assignee:id,name,phone', 'group:id,name,level', 'category', 'catalogItem',
            'itService', 'supplier', 'parent:id,number,title', 'children:id,parent_id,number,title,status', 'problem:id,number,title,status',
            'approvals.approver:id,name', 'approvals.decider:id,name', 'escalations.user:id,name', 'suspensions', 'survey', 'articles:id,title',
            'attachments', 'reports:id,ticket_id,status,due_at', 'tags', 'watchers:id,name', 'mergedInto:id,number', 'rssiPilot:id,name', 'resolver:id,name']);
        $agent = $u->isAgent();
        $events = $t->events()->with('user:id,name')->get()
            ->filter(fn ($e) => $agent || $e->is_public || $e->type === 'statut')
            ->values()->map(fn ($e) => $e->only('id', 'type', 'field', 'old_value', 'new_value', 'body', 'is_public', 'time_spent', 'created_at') + ['user' => $e->user?->name]);

        $data = array_merge($this->summary($t), [
            'description' => $t->description, 'symptoms' => $t->symptoms, 'workstation' => $t->workstation, 'error_message' => $t->error_message,
            'form_data' => $t->form_data, 'impact' => $t->impact, 'gravity' => $t->gravity, 'security_spread' => $t->security_spread,
            'requester' => $t->requester?->only('id', 'name', 'email', 'phone', 'job_title') + ['department' => $t->requester->department?->only('name', 'direction', 'site')],
            'beneficiary' => $t->beneficiary?->only('id', 'name'), 'creator' => $t->creator?->name,
            'assignee' => $t->assignee?->only('id', 'name', 'phone'), 'group' => $t->group?->only('id', 'name', 'level'),
            'category' => $t->category?->only('id', 'name', 'is_security'), 'catalog_item' => $t->catalogItem?->only('id', 'name', 'approval', 'identity_check', 'form_fields'),
            'it_service' => $t->itService?->only('id', 'name', 'critical'),
            'parent' => $t->parent, 'children' => $t->children->map->only('id', 'number', 'title', 'status'), 'problem' => $t->problem,
            'qualified_at' => $t->qualified_at, 'approved_at' => $t->approved_at, 'acknowledged_at' => $t->acknowledged_at, 'workaround_at' => $t->workaround_at,
            'resolved_at' => $t->resolved_at, 'closed_at' => $t->closed_at, 'reopen_count' => $t->reopen_count,
            'deadlines' => [
                'qualification' => $t->qualification_due_at, 'ack' => $t->ack_due_at, 'workaround' => $t->workaround_due_at,
                'resolution' => $t->resolution_due_at, 'next_update' => $t->next_update_due_at, 'calendar' => $t->sla_calendar,
                'targets' => ['ack' => $t->sla_ack_minutes, 'workaround' => $t->sla_workaround_minutes, 'resolution' => $t->sla_resolution_minutes, 'update' => $t->sla_update_minutes],
                'resolution_percent' => $this->sla->resolutionPercent($t),
            ],
            'measures' => [
                'suspended_minutes' => $t->suspended_minutes, 'effective_minutes' => $t->effective_minutes, 'resolution_minutes' => $t->resolution_minutes_actual,
                'ack_met' => $t->ack_met, 'workaround_met' => $t->workaround_met, 'resolution_met' => $t->resolution_met, 'downtime_minutes' => $t->downtime_minutes,
            ],
            'workaround' => $t->workaround, 'cause' => $t->cause, 'solution' => $t->solution, 'resolver' => $t->resolver?->name,
            'redirected_to' => $t->redirected_to, 'redirect_reason' => $t->redirect_reason, 'cancel_reason' => $t->cancel_reason, 'closure_reason' => $t->closure_reason,
            'approvals' => $t->approvals->map(fn ($a) => $a->only('id', 'approver_type', 'requested_at', 'decision', 'decided_at', 'reason', 'reminders') + ['approver' => $a->approver?->name, 'decider' => $a->decider?->name]),
            'survey' => $t->survey?->only('rating', 'comment', 'sent_at', 'answered_at'),
            'articles' => $t->articles,
            'attachments' => $t->attachments->map->only('id', 'original_name', 'size', 'mime', 'created_at'),
            'events' => $events,
            'abilities' => TicketAbilities::for($u, $t),
            'watchers' => $t->watchers->map->only('id', 'name'),
            'following' => $t->watchers->contains('id', $u->id),
            'merged_into' => $t->mergedInto?->only('id', 'number'),
            'progress' => $this->progress($t),
        ]);

        if ($agent) {
            $data += [
                'supplier' => $t->supplier?->only('id', 'name'), 'supplier_reference' => $t->supplier_reference,
                'escalations' => $t->escalations->map(fn ($e) => $e->only('type', 'from', 'to', 'trigger', 'diagnosis', 'created_at') + ['user' => $e->user?->name]),
                'suspensions' => $t->suspensions->map->only('type', 'reason', 'started_at', 'ended_at', 'minutes'),
                'reports' => $t->reports, 'isolation_decided' => $t->isolation_decided, 'isolation_note' => $t->isolation_note,
                'rssi_pilot' => $t->rssiPilot?->name, 'escalation_flags' => $t->escalation_flags,
            ];
        }

        return $data;
    }
}
