<?php

namespace App\Services;

use App\Models\Approval;
use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\Escalation;
use App\Models\IncidentReport;
use App\Models\Problem;
use App\Models\Reason;
use App\Models\Setting;
use App\Models\SupportGroup;
use App\Models\Supplier;
use App\Models\Survey;
use App\Models\Suspension;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cycle de vie d'un ticket (§4 du cahier des charges) et règles de gestion RG-01 à RG-15.
 */
class TicketWorkflow
{
    public function __construct(private SlaService $sla, private Notifier $notify) {}

    // ------------------------------------------------------------------ utilitaires

    public function nextNumber(string $prefix): string
    {
        $year = now()->year;
        $key = "$prefix-$year";

        return DB::transaction(function () use ($key) {
            $row = DB::table('ticket_sequences')->where('prefix', $key)->lockForUpdate()->first();
            $n = ($row->last ?? 0) + 1;
            $row ? DB::table('ticket_sequences')->where('prefix', $key)->update(['last' => $n])
                 : DB::table('ticket_sequences')->insert(['prefix' => $key, 'last' => $n]);

            return $key.'-'.str_pad((string) $n, str_starts_with($key, 'SYS') ? 6 : 4, '0', STR_PAD_LEFT);
        });
    }

    public function event(Ticket $t, string $type, array $data = [], ?User $user = null): TicketEvent
    {
        return $t->events()->create($data + ['type' => $type, 'user_id' => $user?->id ?? auth()->id(), 'created_at' => now()]);
    }

    private function change(Ticket $t, string $field, $old, $new, ?User $u, ?string $why = null): void
    {
        $fmt = fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i') : (is_bool($v) ? ($v ? 'oui' : 'non') : $v);
        if ((string) $fmt($old) !== (string) $fmt($new)) {
            $this->event($t, 'champ', ['field' => $field, 'old_value' => $fmt($old), 'new_value' => $fmt($new), 'body' => $why], $u);
        }
    }

    private function status(Ticket $t, string $new, ?User $u, ?string $why = null): void
    {
        $old = $t->status;
        $t->status = $new;
        $this->event($t, 'statut', ['field' => 'statut', 'old_value' => Ticket::STATUS_LABELS[$old] ?? $old, 'new_value' => Ticket::STATUS_LABELS[$new], 'body' => $why], $u);
        if ($t->exists && $old !== $new) {
            $this->notify->watchers($t, "{$t->number} : ".Ticket::STATUS_LABELS[$new], $t->title);
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function managers()
    {
        return $this->notify->role(Roles::RESPONSABLE);
    }

    // ------------------------------------------------------------------ 1. Enregistrement (EF-01 à EF-08)

    public function create(array $d, User $actor): Ticket
    {
        return DB::transaction(function () use ($d, $actor) {
            $forOther = ! empty($d['requester_id']) && (int) $d['requester_id'] !== $actor->id;
            if ($forOther && ! $actor->isAgent()) {
                abort(403, 'Seul un agent peut enregistrer une saisine pour un tiers.');
            }
            $registeredAt = now();
            // Saisine téléphonique antérieure : heure réelle, tracée (annexe F)
            if (! empty($d['registered_at']) && $actor->isAgent()) {
                $registeredAt = \Carbon\Carbon::parse($d['registered_at']);
                if ($registeredAt->isFuture()) {
                    $registeredAt = now();
                }
            }
            $catalog = ! empty($d['catalog_item_id']) ? CatalogItem::find($d['catalog_item_id']) : null;

            $t = new Ticket([
                'number' => $this->nextNumber('SYS'),
                'channel' => $actor->isAgent() ? ($d['channel'] ?? 'portail') : ($d['channel'] ?? 'portail'),
                'status' => Ticket::NOUVEAU,
                'requester_id' => $forOther ? $d['requester_id'] : $actor->id,
                'beneficiary_id' => $d['beneficiary_id'] ?? null,
                'created_by' => $actor->id,
                'category_id' => $d['category_id'] ?? $catalog?->category_id,
                'catalog_item_id' => $catalog?->id,
                'it_service_id' => $d['it_service_id'] ?? null,
                'title' => $d['title'],
                'description' => $d['description'],
                'symptoms' => $d['symptoms'] ?? null,
                'workstation' => $d['workstation'] ?? null,
                'error_message' => $d['error_message'] ?? null,
                'form_data' => $d['form_data'] ?? null,
                'registered_at' => $registeredAt,
                'parent_id' => $d['parent_id'] ?? null,
                'level' => 'N1',
            ]);
            // Type proposé par le demandeur (confirmé par le N1 à la qualification)
            $t->sla_calendar = BusinessCalendar::BUSINESS;
            $this->sla->apply($t);
            $t->save();

            $this->event($t, 'creation', ['body' => 'Saisine enregistrée (canal : '.$t->channel.')'.($forOther ? ' par '.$actor->name.' pour le compte du demandeur' : ''), 'is_public' => true], $actor);
            if (! empty($d['registered_at']) && $actor->isAgent()) {
                $this->event($t, 'champ', ['field' => 'date de saisine', 'new_value' => $registeredAt->format('Y-m-d H:i'), 'body' => 'Heure réelle de saisine saisie par l\'agent'], $actor);
            }
            // EF-05 : accusé de réception immédiat
            $t->load('requester');
            $this->notify->mail($t->requester, 'accuse_reception', $t);
            $this->event($t, 'notification', ['body' => 'Accusé de réception envoyé au demandeur', 'is_public' => true], $actor);

            // EF-24 / EF-90 : catégorie sécurité → RSSI alerté immédiatement
            if ($t->category?->is_security) {
                $this->alertRssi($t);
            }

            // Agents N1 : nouvelle saisine à qualifier
            $this->notify->inApp($this->notify->role(Roles::N1), "Nouvelle saisine {$t->number}", $t->title, $t);

            // Agent qui crée et qualifie dans le même geste
            if ($actor->isAgent() && ! empty($d['type'])) {
                $this->qualify($t, $d, $actor);
            }

            return $t->fresh();
        });
    }

    private function alertRssi(Ticket $t): void
    {
        if ($t->flag('rssi_alerte')) {
            return;
        }
        $rssi = $this->notify->role(Roles::RSSI);
        $this->notify->inApp($rssi, "Incident de sécurité {$t->number}", $t->title, $t, 'critical');
        $this->notify->mail($rssi, 'alerte_securite', $t);
        foreach ($rssi as $r) {
            $this->notify->sms($r->phone, "[SysHelpdesk] Sécurité {$t->number} : {$t->title}", $t);
        }
        $t->setFlag('rssi_alerte');
        $t->save();
        $this->event($t, 'notification', ['body' => 'RSSI alerté (incident de sécurité)']);
    }

    // ------------------------------------------------------------------ 2-3. Qualification et priorisation (EF-10 à EF-25)

    public function qualify(Ticket $t, array $d, User $u): Ticket
    {
        return DB::transaction(function () use ($t, $d, $u) {
            $oldType = $t->type;
            $oldCat = $t->category_id;
            $type = $d['type'] ?? $t->type;
            if (! in_array($type, ['incident', 'demande'], true)) {
                $this->fail('type', 'Le type (incident ou demande) est obligatoire.');
            }
            $t->type = $type;
            $t->category_id = $d['category_id'] ?? $t->category_id;
            if (! $t->category_id) {
                $this->fail('category_id', 'La catégorie est obligatoire.');
            }
            $t->it_service_id = array_key_exists('it_service_id', $d) ? $d['it_service_id'] : $t->it_service_id;
            $t->setRelation('category', Category::find($t->category_id));

            if ($type === 'demande') {
                $t->catalog_item_id = $d['catalog_item_id'] ?? $t->catalog_item_id;
                if (! $t->catalog_item_id) {
                    $this->fail('catalog_item_id', 'La catégorie du catalogue est obligatoire pour une demande.');
                }
                $t->setRelation('catalogItem', CatalogItem::find($t->catalog_item_id));
                if (isset($d['form_data'])) {
                    $t->form_data = array_merge($t->form_data ?? [], $d['form_data']);
                }
                // EF-42 / RG-13 : contrôle d'identité tracé
                if ($t->catalogItem->identity_check && empty($t->form_data['controle_identite'])) {
                    $this->fail('form_data.controle_identite', 'Le contrôle d\'identité doit être effectué et tracé (méthode).');
                }
                $t->impact = $t->gravity = $t->priority = null;
            } else {
                $t->catalog_item_id = null;
                $t->setRelation('catalogItem', null);
                $this->setPriorityFields($t, $d, $u, $oldType === 'incident');
            }

            $this->change($t, 'type', $oldType, $t->type, $u, $oldType ? ($d['justification'] ?? 'Requalification') : null);
            if ($oldCat !== $t->category_id) {
                $this->change($t, 'catégorie', Category::find($oldCat)?->name, $t->category->name, $u);
            }

            if (! $t->qualified_at) {
                $t->qualified_at = now();
            }

            // Groupe par défaut
            if (! empty($d['group_id'])) {
                $t->group_id = $d['group_id'];
            } elseif (! $t->group_id) {
                $t->group_id = $t->catalogItem?->default_group_id ?? $t->category?->default_group_id;
            }
            if ($t->category?->is_security && ! $t->group_id) {
                $t->group_id = SupportGroup::query()->where('level', 'N2')->value('id');
            }

            $wasNew = $t->status === Ticket::NOUVEAU;
            $this->sla->apply($t);

            if ($wasNew) {
                $this->status($t, Ticket::QUALIFIE, $u);
            }
            $t->save();

            if ($t->category?->is_security) {
                $this->alertRssi($t);
            }

            // Circuit de validation (EF-50)
            if ($t->type === 'demande' && $this->sla->needsApproval($t) && ! $t->approved_at
                && ! $t->approvals()->where('decision', 'en_attente')->exists() && in_array($t->status, [Ticket::QUALIFIE], true)) {
                $this->requestApproval($t, $u, $d['approver_id'] ?? null);
            }

            $this->autoAssign($t);

            // EF-64 : P1 → alerte immédiate
            if ($t->priority === 'P1' && ! $t->flag('p1_alerte')) {
                $this->escalateHierarchy($t, 'Responsable Système', 'p1');
                $this->notify->alertP1($t, $this->sla->calendar());
                $t->setFlag('p1_alerte');
                $t->save();
            }
            if ($t->priority === 'P2') {
                $this->detectRepeatedP2($t);
            }

            return $t;
        });
    }

    /** Priorité calculée par la matrice, règles de sécurité et d'abaissement du P1. */
    private function setPriorityFields(Ticket $t, array $d, User $u, bool $isRevision): void
    {
        $impact = $d['impact'] ?? $t->impact;
        $gravity = isset($d['gravity']) ? (int) $d['gravity'] : $t->gravity;
        if (! $impact || ! $gravity) {
            $this->fail('impact', 'L\'impact et la gravité sont obligatoires pour un incident.');
        }
        // RG-02 : en cas de doute, le niveau le plus élevé
        if (! empty($d['doubt_impact'])) {
            $impact = chr(max(ord('A'), ord($impact) - 1));
        }
        if (! empty($d['doubt_gravity'])) {
            $gravity = max(1, $gravity - 1);
        }
        $spread = array_key_exists('security_spread', $d) ? (bool) $d['security_spread'] : (bool) $t->security_spread;
        if ($t->category?->is_security) {
            $gravity = $this->sla->securityGravity($gravity, $spread); // RG-03
        }
        $priority = $this->sla->priorityFor($impact, $gravity);

        if ($t->priority === 'P1' && $priority !== 'P1' && ! $u->hasRole(Roles::RESPONSABLE)) {
            abort(403, 'Seul le Responsable Système peut abaisser un P1 (RG-04).');
        }
        if ($isRevision && $t->priority && $t->priority !== $priority && empty($d['justification'])) {
            $this->fail('justification', 'Une justification est obligatoire pour réviser la priorité.');
        }
        $why = $d['justification'] ?? null;
        $this->change($t, 'impact', $t->impact, $impact, $u, $why);
        $this->change($t, 'gravité', $t->gravity, $gravity, $u, $why);
        $this->change($t, 'priorité', $t->priority, $priority, $u, $why);
        $this->change($t, 'propagation / exfiltration', $t->security_spread, $spread, $u);
        $t->impact = $impact;
        $t->gravity = $gravity;
        $t->priority = $priority;
        $t->security_spread = $spread;
    }

    /** EF-22 : révision de priorité avec justification (délais recalculés). */
    public function reprioritize(Ticket $t, array $d, User $u): Ticket
    {
        if ($t->type !== 'incident') {
            $this->fail('type', 'Seul un incident a une priorité.');
        }
        if (empty($d['justification'])) {
            $this->fail('justification', 'Une justification est obligatoire.');
        }

        return $this->qualify($t, $d + ['type' => 'incident'], $u);
    }

    /** EF-81 : 3 P2 sur le même service/catégorie en 30 jours glissants. */
    private function detectRepeatedP2(Ticket $t): void
    {
        $count = Ticket::query()->where('type', 'incident')->where('priority', 'P2')
            ->where('category_id', $t->category_id)
            ->when($t->it_service_id, fn ($q) => $q->where('it_service_id', $t->it_service_id))
            ->where('registered_at', '>=', now()->subDays(Setting::int('p2_repeat_days')))
            ->get();
        if ($count->count() < Setting::int('p2_repeat_count')) {
            return;
        }
        $existing = Problem::query()->where('origin', 'p2_repetes')->where('category_id', $t->category_id)
            ->whereNotIn('status', ['resolu', 'clos'])->first();
        if ($existing) {
            Ticket::query()->whereIn('id', $count->pluck('id'))->whereNull('problem_id')->update(['problem_id' => $existing->id]);

            return;
        }
        $problem = Problem::create([
            'number' => $this->nextNumber('PRB'),
            'title' => 'Incidents P2 répétés — '.$t->category->name.($t->itService ? ' / '.$t->itService->name : ''),
            'description' => $count->count().' incidents P2 sur 30 jours : '.$count->pluck('number')->implode(', '),
            'origin' => 'p2_repetes', 'category_id' => $t->category_id, 'it_service_id' => $t->it_service_id,
            'owner_id' => $this->managers()->first()?->id,
        ]);
        Ticket::query()->whereIn('id', $count->pluck('id'))->update(['problem_id' => $problem->id]);
        IncidentReport::create([
            'ticket_id' => $t->id, 'problem_id' => $problem->id, 'origin' => 'p2_repetes',
            'author_id' => $t->assignee_id ?? $this->managers()->first()?->id,
            'due_at' => $this->sla->calendar()->add(now(), Setting::int('incident_report_minutes')),
        ]);
        $this->notify->inApp($this->managers(), 'Incidents P2 répétés', "Problème {$problem->number} ouvert, rapport d'incident à produire.", $t, 'warning');
        $this->event($t, 'probleme', ['body' => "Problème {$problem->number} ouvert (P2 répétés)"]);
    }

    // ------------------------------------------------------------------ Validation préalable (EF-50 à EF-53)

    public function approverFor(Ticket $t): ?User
    {
        $c = $t->catalogItem;
        $requester = $t->requester;
        $manager = $this->managers()->first();

        return match ($c?->approval) {
            'manager', 'hierarchy', 'if_off_catalog' => $requester?->manager ?? $manager,
            'resource_owner' => (! empty($t->form_data['proprietaire_id']) ? User::find($t->form_data['proprietaire_id']) : null)
                ?? $t->itService?->owner ?? $requester?->manager ?? $manager,
            'change_committee' => User::find(Setting::get('change_committee_user_id')) ?? $this->notify->role(Roles::VALIDEUR)->first() ?? $manager,
            'system_manager' => $manager,
            default => null,
        };
    }

    public function requestApproval(Ticket $t, User $u, ?int $approverId = null): Approval
    {
        $approver = $approverId ? User::findOrFail($approverId) : $this->approverFor($t);
        if (! $approver) {
            $this->fail('approver_id', 'Aucun valideur n\'a pu être déterminé : désignez-le.');
        }
        $approval = $t->approvals()->create([
            'approver_id' => $approver->id,
            'approver_type' => $t->catalogItem?->approval ?? 'manuel',
            'requested_at' => now(),
        ]);
        $this->status($t, Ticket::ATTENTE_VALIDATION, $u, 'Validation demandée à '.$approver->name);
        $this->sla->recompute($t);
        $t->save();
        $this->notify->inApp($approver, "Validation demandée : {$t->number}", $t->title, $t, 'warning');
        $this->notify->mail($approver, 'demande_validation', $t, ['valideur' => $approver->name]);
        if ($approver->delegate) {
            $this->notify->inApp($approver->delegate, "Validation (délégation) : {$t->number}", $t->title, $t, 'warning');
        }

        return $approval;
    }

    public function changeApprover(Ticket $t, int $approverId, User $u): void
    {
        $pending = $t->approvals()->where('decision', 'en_attente')->first();
        $old = $pending?->approver?->name;
        $pending?->delete();
        $t->status = Ticket::QUALIFIE;
        $approval = $this->requestApproval($t, $u, $approverId);
        $this->change($t, 'valideur', $old, $approval->approver->name, $u);
    }

    public function decide(Ticket $t, bool $approve, ?string $reason, User $u): Ticket
    {
        return DB::transaction(function () use ($t, $approve, $reason, $u) {
            $a = $t->approvals()->where('decision', 'en_attente')->firstOrFail();
            if (! $approve && ! $reason) {
                $this->fail('reason', 'Le motif du refus est obligatoire.');
            }
            $a->update(['decision' => $approve ? 'approuve' : 'refuse', 'decided_at' => now(), 'decided_by' => $u->id, 'reason' => $reason]);
            $this->event($t, 'validation', ['body' => ($approve ? 'Demande approuvée' : 'Demande refusée').' par '.$u->name.($reason ? ' : '.$reason : ''), 'is_public' => true], $u);

            if ($approve) {
                $t->approved_at = now(); // RG-07 : le délai de réalisation court d'ici
                $this->status($t, $t->assignee_id ? Ticket::PRIS_EN_CHARGE : Ticket::QUALIFIE, $u, 'Approuvée');
                $this->sla->recompute($t);
                $t->save();
                $this->notify->mail($t->requester, 'validation_approuvee', $t);
                $this->notify->inApp($t->assignee ?? ($t->group?->users ?? collect()), "Demande approuvée : {$t->number}", 'Réalisation à effectuer', $t);
            } else {
                $this->status($t, Ticket::REFUSE, $u, $reason);
                $t->closed_at = now();
                $t->closure_reason = 'Refusée par le valideur';
                $t->save();
                $this->notify->mail($t->requester, 'validation_refusee', $t, ['motif' => $reason]);
            }

            return $t;
        });
    }

    // ------------------------------------------------------------------ Affectation et traitement (EF-60 à EF-67)

    public function assign(Ticket $t, ?int $groupId, ?int $assigneeId, User $u): Ticket
    {
        $oldG = $t->group?->name;
        $oldA = $t->assignee?->name;
        $t->group_id = $groupId;
        $t->assignee_id = $assigneeId;
        $t->load('group', 'assignee');
        $this->change($t, 'groupe', $oldG, $t->group?->name, $u);
        $this->change($t, 'technicien', $oldA, $t->assignee?->name, $u);
        $t->save();
        if ($t->assignee && $t->assignee_id !== $u->id) {
            $this->notify->inApp($t->assignee, "Ticket affecté : {$t->number}", $t->title, $t);
        } elseif (! $t->assignee && $t->group) {
            $this->notify->inApp($t->group->users, "Nouveau ticket dans la file {$t->group->name}", "{$t->number} — {$t->title}", $t);
        }

        return $t;
    }

    /** EF-34 : prise en compte = technicien affecté + confirmation au demandeur. */
    public function takeCharge(Ticket $t, User $u): Ticket
    {
        $t->assignee_id = $u->id;
        if (! $t->group_id || ! in_array($t->group_id, $u->groupIds(), true)) {
            $t->group_id = $u->groups()->first()?->id ?? $t->group_id;
        }
        $t->acknowledged_at ??= now();
        $t->level = $u->supportLevel() ?? $t->level;
        $this->status($t, Ticket::PRIS_EN_CHARGE, $u, 'Prise en charge par '.$u->name);
        $t->next_update_due_at = $this->sla->nextUpdate($t);
        $t->save();
        $t->load('assignee');
        $this->notify->mail($t->requester, 'prise_en_charge', $t);
        $this->event($t, 'notification', ['body' => 'Prise en charge confirmée au demandeur', 'is_public' => true], $u);

        return $t;
    }

    public function start(Ticket $t, User $u): Ticket
    {
        $this->status($t, Ticket::EN_COURS, $u);
        $t->save();

        return $t;
    }

    /** EF-61 : escalade fonctionnelle avec diagnostic documenté. */
    public function escalate(Ticket $t, string $level, ?int $groupId, string $diagnosis, User $u, string $trigger = 'competence'): Ticket
    {
        if (trim($diagnosis) === '') {
            $this->fail('diagnosis', 'Le diagnostic documenté est obligatoire pour escalader.');
        }
        $from = $t->level;
        $group = $groupId ? SupportGroup::findOrFail($groupId) : SupportGroup::query()->where('level', $level)->where('active', true)->first();
        Escalation::create(['ticket_id' => $t->id, 'type' => 'fonctionnelle', 'from' => $from, 'to' => $level.($group ? ' — '.$group->name : ''),
            'trigger' => $trigger, 'diagnosis' => $diagnosis, 'user_id' => $u->id]);
        $t->level = $level;
        $t->group_id = $group?->id;
        $t->assignee_id = null;
        if ($t->status === Ticket::PRIS_EN_CHARGE) {
            $t->status = Ticket::EN_COURS;
        }
        $this->event($t, 'escalade', ['field' => 'niveau', 'old_value' => $from, 'new_value' => $level, 'body' => "Escalade fonctionnelle vers $level".($group ? " ({$group->name})" : '')." — diagnostic : $diagnosis"], $u);
        $t->save();
        $this->autoAssign($t);
        if ($group) {
            $this->notify->inApp($group->users, "Escalade {$level} : {$t->number}", $t->title, $t, 'warning');
        }

        return $t;
    }

    /** EF-62 : escalade vers un éditeur / prestataire. */
    public function supplier(Ticket $t, int $supplierId, ?string $reference, bool $suspend, User $u): Ticket
    {
        $s = Supplier::findOrFail($supplierId);
        $t->supplier_id = $s->id;
        $t->supplier_reference = $reference;
        $t->level = 'N3';
        Escalation::create(['ticket_id' => $t->id, 'type' => 'fonctionnelle', 'from' => $t->getOriginal('level'), 'to' => 'N3 — '.$s->name,
            'trigger' => 'competence', 'diagnosis' => 'Transmis au fournisseur'.($reference ? ", réf. $reference" : ''), 'user_id' => $u->id]);
        $this->event($t, 'escalade', ['body' => "Transmis au fournisseur {$s->name}".($reference ? " (réf. $reference)" : '')], $u);
        $t->save();
        if ($suspend) {
            $this->suspend($t, 'fournisseur', 'Attente du fournisseur '.$s->name, $u);
        }

        return $t;
    }

    /** EF-32 / RG-06 : suspension avec motif obligatoire. */
    public function suspend(Ticket $t, string $type, string $reason, User $u, ?string $question = null): Ticket
    {
        if (trim($reason) === '') {
            $this->fail('reason', 'Le motif de suspension est obligatoire.');
        }
        Suspension::create(['ticket_id' => $t->id, 'type' => $type, 'reason' => $reason, 'started_at' => now(), 'user_id' => $u->id]);
        $t->suspended_since = now();
        $t->requester_reminders = 0;
        $t->last_reminder_at = now();
        $this->status($t, $type === 'demandeur' ? Ticket::ATTENTE_DEMANDEUR : Ticket::ATTENTE_FOURNISSEUR, $u, $reason);
        $t->save();
        if ($type === 'demandeur') {
            if ($question) {
                $this->event($t, 'reponse', ['body' => $question, 'is_public' => true], $u);
            }
            $this->notify->mail($t->requester, 'demande_information', $t, ['question' => $question ?? $reason]);
        }

        return $t;
    }

    public function resume(Ticket $t, ?User $u, string $why = 'Reprise du traitement'): Ticket
    {
        $s = $t->suspensions()->whereNull('ended_at')->latest('started_at')->first();
        if ($s) {
            $minutes = $this->sla->suspensionMinutes($t, $s->started_at, now());
            $s->update(['ended_at' => now(), 'minutes' => $minutes]);
            $t->suspended_minutes += $minutes;
        }
        $t->suspended_since = null;
        $t->requester_reminders = 0;
        $this->status($t, $t->workaround_at ? Ticket::CONTOURNE : Ticket::EN_COURS, $u, $why);
        $this->sla->recompute($t);
        if ($t->next_update_due_at) {
            $t->next_update_due_at = $this->sla->nextUpdate($t);
        }
        $t->save();
        if ($t->assignee && $t->assignee_id !== $u?->id) {
            $this->notify->inApp($t->assignee, "Reprise : {$t->number}", $why, $t);
        }

        return $t;
    }

    /** EF-66 : solution de contournement. */
    public function workaround(Ticket $t, string $text, User $u): Ticket
    {
        $t->workaround = $text;
        $t->workaround_at = now();
        $this->status($t, Ticket::CONTOURNE, $u);
        $this->event($t, 'reponse', ['body' => 'Service rétabli provisoirement : '.$text, 'is_public' => true], $u);
        $t->save();
        $this->notify->mail($t->requester, 'point_avancement', $t, ['message' => 'Service rétabli provisoirement : '.$text]);

        return $t;
    }

    /** EF-70 : résolution, cause + solution obligatoires pour un incident. */
    public function resolve(Ticket $t, array $d, User $u): Ticket
    {
        return DB::transaction(function () use ($t, $d, $u) {
            if ($t->type === 'incident' && (empty($d['cause']) || empty($d['solution']))) {
                $this->fail('cause', 'La cause identifiée et la solution définitive sont obligatoires.');
            }
            if (empty($d['solution'])) {
                $this->fail('solution', 'La description de la réalisation est obligatoire.');
            }
            $t->cause = $d['cause'] ?? null;
            $t->solution = $d['solution'];
            if (isset($d['downtime_minutes'])) {
                $t->downtime_minutes = (int) $d['downtime_minutes'];
            }
            $t->resolved_at = now();
            $t->resolved_by = $u->id;
            $t->resolved_level = $t->level;
            $t->acknowledged_at ??= now();
            $this->sla->finalize($t);
            $this->status($t, Ticket::RESOLU, $u);
            $t->next_update_due_at = null;
            $t->save();
            $this->event($t, 'reponse', ['body' => 'Solution : '.$t->solution, 'is_public' => true], $u);
            $this->notify->mail($t->requester, 'resolution', $t, ['solution' => $t->solution]);
            $this->notify->inApp($t->requester, "Ticket résolu : {$t->number}", 'Merci de valider la résolution.', $t);

            // EF-80 / EF-82 : P1 → rapport d'incident sous 2 jours ouvrés + problème
            if ($t->type === 'incident' && $t->priority === 'P1' && ! $t->reports()->exists()) {
                $problem = $t->problem ?? Problem::create([
                    'number' => $this->nextNumber('PRB'), 'title' => 'Incident majeur — '.$t->title,
                    'description' => $t->description, 'origin' => 'p1', 'category_id' => $t->category_id,
                    'it_service_id' => $t->it_service_id, 'owner_id' => $this->managers()->first()?->id, 'created_by' => $u->id,
                    'root_cause' => $t->cause, 'workaround' => $t->workaround,
                ]);
                $t->problem_id = $problem->id;
                $t->save();
                IncidentReport::create([
                    'ticket_id' => $t->id, 'problem_id' => $problem->id, 'origin' => 'p1', 'author_id' => $u->id,
                    'due_at' => $this->sla->calendar()->add(now(), Setting::int('incident_report_minutes')),
                    'chronology' => $this->chronology($t), 'cause' => $t->cause,
                ]);
                $this->notify->inApp($u, "Rapport d'incident à rédiger : {$t->number}", 'À rendre sous 2 jours ouvrés.', $t, 'warning');
                $this->event($t, 'probleme', ['body' => "Rapport d'incident créé et problème {$problem->number} ouvert"]);
            }

            return $t;
        });
    }

    public function chronology(Ticket $t): string
    {
        return $t->events()->with('user')->get()->map(fn ($e) => $e->created_at->format('d/m/Y H:i').' — '
            .($e->user?->name ?? 'Système').' — '.($e->body ?: trim(($e->field ? $e->field.' : ' : '').($e->old_value ? $e->old_value.' → ' : '').$e->new_value)))->implode("\n");
    }

    /** EF-71 : validation de la résolution par le demandeur. */
    public function requesterDecision(Ticket $t, bool $accept, ?string $comment, User $u): Ticket
    {
        if ($accept) {
            $this->event($t, 'validation', ['body' => 'Résolution acceptée par le demandeur'.($comment ? ' : '.$comment : ''), 'is_public' => true], $u);

            return $this->close($t, $u, 'Résolution acceptée par le demandeur');
        }
        if (! $comment) {
            $this->fail('comment', 'Merci d\'indiquer pourquoi le problème n\'est pas résolu.');
        }
        $this->event($t, 'validation', ['body' => 'Résolution refusée par le demandeur : '.$comment, 'is_public' => true], $u);
        $t->resolved_at = null;
        $t->resolution_met = null;
        $this->status($t, Ticket::EN_COURS, $u, 'Refus de la résolution');
        $t->save();
        if ($t->assignee) {
            $this->notify->inApp($t->assignee, "Résolution refusée : {$t->number}", $comment, $t, 'warning');
        }

        return $t;
    }

    /** Clôture (EF-71, EF-73, EF-75). */
    public function close(Ticket $t, ?User $u, string $reason): Ticket
    {
        if (! $t->resolved_at && $t->status !== Ticket::ATTENTE_DEMANDEUR) {
            $this->fail('status', 'Le ticket doit être résolu avant d\'être clos.');
        }
        if ($t->isSuspended()) {
            $s = $t->suspensions()->whereNull('ended_at')->first();
            if ($s) {
                $minutes = $this->sla->suspensionMinutes($t, $s->started_at, now());
                $s->update(['ended_at' => now(), 'minutes' => $minutes]);
                $t->suspended_minutes += $minutes;
            }
            $t->suspended_since = null;
        }
        $t->closed_at = now();
        $t->closure_reason = $reason;
        $this->status($t, Ticket::CLOS, $u, $reason);
        $t->save();
        $this->notify->mail($t->requester, 'cloture', $t, ['motif' => $reason]);

        if ($t->resolved_at && ! $t->survey) {
            Survey::create(['ticket_id' => $t->id, 'sent_at' => now()]);
            $this->notify->mail($t->requester, 'enquete', $t);
            $this->notify->inApp($t->requester, "Votre avis sur {$t->number}", 'Notez le traitement de votre demande (1 à 5).', $t);
        }

        return $t;
    }

    /** EF-72 / RG-14 : réouverture sous 5 jours. */
    public function reopen(Ticket $t, string $comment, User $u): Ticket
    {
        if (! $t->closed_at || $t->closed_at->lt(now()->subDays(Setting::int('reopen_window_days')))) {
            $this->fail('status', 'Ce ticket ne peut plus être rouvert : ouvrez une nouvelle saisine.');
        }
        $t->reopen_count++;
        $t->reopened_within_5_days = true;
        $t->reopened_at = now();
        $t->closed_at = null;
        $t->resolved_at = null;
        $this->status($t, Ticket::EN_COURS, $u, 'Réouverture : '.$comment);
        $t->save();
        $this->notify->mail($t->requester, 'reouverture', $t);
        if ($t->assignee) {
            $this->notify->inApp($t->assignee, "Ticket rouvert : {$t->number}", $comment, $t, 'warning');
        }

        return $t;
    }

    /** EF-12 : réorientation hors périmètre. */
    public function redirect(Ticket $t, int $reasonId, string $why, User $u): Ticket
    {
        $target = Reason::query()->where('type', 'redirection')->findOrFail($reasonId);
        $t->redirected_to = $target->label;
        $t->redirect_reason = $why;
        $t->closed_at = now();
        $this->status($t, Ticket::REORIENTE, $u, "Réorienté vers {$target->label} : $why");
        $t->save();
        $this->notify->mail($t->requester, 'reorientation', $t, ['service' => $target->label, 'motif' => $why]);
        if ($target->email) {
            $this->notify->mail($target->email, 'transfert_service', $t, ['service' => $target->label, 'motif' => $why]);
        }

        return $t;
    }

    public function cancel(Ticket $t, string $reason, User $u): Ticket
    {
        if (trim($reason) === '') {
            $this->fail('reason', 'Le motif d\'annulation est obligatoire.');
        }
        $t->cancel_reason = $reason;
        $t->closed_at = now();
        $this->status($t, Ticket::ANNULE, $u, $reason);
        $t->save();
        $this->notify->mail($t->requester, 'annulation', $t, ['motif' => $reason]);

        return $t;
    }

    /** EF-67 : journal (note interne / réponse publique). */
    public function note(Ticket $t, string $body, bool $public, ?int $minutes, User $u): TicketEvent
    {
        $isRequester = in_array($u->id, [$t->requester_id, $t->beneficiary_id], true) && ! $u->isAgent();
        $e = $this->event($t, $public ? 'reponse' : 'note', ['body' => $body, 'is_public' => $public, 'time_spent' => $minutes], $u);
        $this->mentions($t, $body, $u);
        if ($public) {
            $this->notify->watchers($t, "Nouveau message : {$t->number}", mb_strimwidth($body, 0, 120, '…'));
        }
        if ($public && ! $isRequester) {
            $this->notify->mail($t->requester, 'point_avancement', $t, ['message' => $body]);
            if ($t->sla_update_minutes && $t->isOpen()) {
                $t->next_update_due_at = $this->sla->nextUpdate($t); // EF-37 : point d'avancement tracé
                $t->save();
            }
        }
        if ($isRequester || ($public && in_array($u->id, [$t->requester_id, $t->beneficiary_id], true))) {
            if ($t->assignee) {
                $this->notify->inApp($t->assignee, "Réponse du demandeur : {$t->number}", mb_strimwidth($body, 0, 120, '…'), $t);
            }
            if ($t->status === Ticket::ATTENTE_DEMANDEUR) {
                $this->resume($t, $u, 'Réponse du demandeur');
            }
        }

        return $e;
    }

    /** EF-91 : décision d'isolement / pilotage RSSI. */
    public function security(Ticket $t, array $d, User $u): Ticket
    {
        if (! empty($d['pilot'])) {
            $t->rssi_pilot_id = $u->id;
            $this->event($t, 'securite', ['body' => 'Pilotage pris par le RSSI '.$u->name], $u);
        }
        if (array_key_exists('isolation_decided', $d)) {
            $t->isolation_decided = (bool) $d['isolation_decided'];
            $t->isolation_note = $d['isolation_note'] ?? $t->isolation_note;
            $this->event($t, 'securite', ['body' => ($t->isolation_decided ? 'Isolement décidé' : 'Isolement levé').($t->isolation_note ? ' : '.$t->isolation_note : '')], $u);
        }
        $t->save();

        return $t;
    }

    // ------------------------------------------------------------------ Version 2 : fonctions courantes des helpdesks du marché

    /** Affectation automatique au membre du groupe le moins chargé (équilibrage de charge). */
    public function autoAssign(Ticket $t): void
    {
        if (Setting::get('auto_assign') !== '1' || $t->assignee_id || ! $t->group_id || ! $t->isOpen() || $t->status === Ticket::ATTENTE_VALIDATION) {
            return;
        }
        $members = SupportGroup::find($t->group_id)?->users()->where('active', true)->get() ?? collect();
        if ($members->isEmpty()) {
            return;
        }
        $load = Ticket::query()->whereIn('assignee_id', $members->pluck('id'))->whereNotIn('status', Ticket::DONE)
            ->selectRaw('assignee_id, count(*) as n')->groupBy('assignee_id')->pluck('n', 'assignee_id');
        $pick = $members->sortBy(fn ($m) => [(int) ($load[$m->id] ?? 0), $m->id])->first();
        $t->assignee_id = $pick->id;
        $t->save();
        $this->event($t, 'champ', ['field' => 'technicien', 'new_value' => $pick->name, 'body' => 'Affectation automatique (membre du groupe le moins chargé)'], null);
        $this->notify->inApp($pick, "Ticket affecté : {$t->number}", $t->title, $t);
    }

    /** Mentions @identifiant dans une note : notification des agents concernés. */
    private function mentions(Ticket $t, string $body, User $u): void
    {
        if (! preg_match_all('/@([A-Za-z0-9._-]{2,60})/', $body, $m)) {
            return;
        }
        $users = User::query()->whereIn('username', array_unique($m[1]))->where('id', '!=', $u->id)->get()
            ->filter(fn ($x) => $x->isAgent() && $t->isVisibleTo($x));
        $this->notify->inApp($users, "{$u->name} vous a mentionné", "{$t->number} — ".mb_strimwidth($body, 0, 120, '…'), $t, 'warning');
    }

    public function follow(Ticket $t, User $who, bool $on, ?User $by = null): void
    {
        $on ? $t->watchers()->syncWithoutDetaching([$who->id]) : $t->watchers()->detach($who->id);
        $this->event($t, 'abonne', ['body' => ($on ? 'Abonné ajouté : ' : 'Abonné retiré : ').$who->name, 'is_public' => true], $by ?? $who);
        if ($on && $by && $by->id !== $who->id) {
            $this->notify->inApp($who, "Vous suivez le ticket {$t->number}", $t->title, $t);
        }
    }

    /** Étiquettes (créées à la volée). */
    public function tags(Ticket $t, array $names, User $u): void
    {
        $ids = collect($names)->map(fn ($n) => trim(mb_strtolower((string) $n)))->filter()->unique()->take(10)
            ->map(fn ($n) => \App\Models\Tag::firstOrCreate(['name' => mb_substr($n, 0, 60)])->id);
        $old = $t->tags()->pluck('name')->implode(', ');
        $t->tags()->sync($ids);
        $this->change($t, 'étiquettes', $old ?: null, $t->tags()->pluck('name')->implode(', ') ?: null, $u);
    }

    /** Fusion d'un doublon dans un ticket principal. */
    public function merge(Ticket $source, Ticket $target, User $u): Ticket
    {
        if ($source->id === $target->id || ! $target->isOpen()) {
            $this->fail('target_id', 'Le ticket principal doit être un autre ticket ouvert.');
        }
        return DB::transaction(function () use ($source, $target, $u) {
            $source->merged_into_id = $target->id;
            $source->parent_id = $target->id;
            $source->cancel_reason = "Fusionné dans {$target->number}";
            $source->closed_at = now();
            $this->status($source, Ticket::ANNULE, $u, "Fusionné dans {$target->number}");
            $source->save();
            $target->watchers()->syncWithoutDetaching(array_filter([$source->requester_id]));
            $this->event($target, 'lien', ['body' => "Ticket {$source->number} fusionné ici : {$source->title}

{$source->description}", 'is_public' => false], $u);
            $source->attachments()->update(['attachable_id' => $target->id]);
            $this->notify->mail($source->requester, 'annulation', $source, ['motif' => "Votre saisine est regroupée avec le ticket {$target->number}, que vous suivez désormais."]);

            return $target;
        });
    }

    public function escalateHierarchy(Ticket $t, string $to, string $trigger): void
    {
        Escalation::create(['ticket_id' => $t->id, 'type' => 'hierarchique', 'from' => $t->level, 'to' => $to, 'trigger' => $trigger]);
        $t->events()->create(['type' => 'escalade', 'user_id' => null, 'created_at' => now(), 'body' => "Escalade hiérarchique automatique vers $to (".str_replace('_', ' ', $trigger).')']);
    }
}
