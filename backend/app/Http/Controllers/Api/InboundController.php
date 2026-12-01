<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\ItService;
use App\Models\Ticket;
use App\Models\User;
use App\Services\TicketWorkflow;
use App\Support\Roles;
use Illuminate\Http\Request;

/**
 * Intégrations entrantes, appelées par la passerelle de messagerie (EF-02) et l'outil de supervision (EF-07).
 * Authentification par jeton partagé : en-tête « X-Inbound-Token ».
 */
class InboundController extends Controller
{
    public function __construct(private TicketWorkflow $flow) {}

    private function guard(Request $r): void
    {
        $token = (string) config('services.inbound.token');
        abort_if($token === '' || $token === 'change-me' || ! hash_equals($token, (string) $r->header('X-Inbound-Token')), 401, 'Jeton invalide.');
    }

    private function systemUser(): User
    {
        return User::query()->where('username', 'syshelpdesk')->first()
            ?? User::query()->whereHas('roles', fn ($q) => $q->where('code', Roles::N1))->firstOrFail();
    }

    /** Courriel reçu : réponse rattachée (numéro dans l'objet) ou nouveau ticket. */
    public function email(Request $r)
    {
        $this->guard($r);
        $d = $r->validate(['from' => 'required|email', 'subject' => 'required|string|max:250', 'body' => 'required|string|max:50000']);
        $sender = User::query()->where('email', $d['from'])->first();

        if (preg_match('/SYS-\d{4}-\d{6}/', $d['subject'], $m) && ($t = Ticket::query()->where('number', $m[0])->first())) {
            $author = $sender ?? $this->systemUser();
            $this->flow->note($t, "Réponse par courriel de {$d['from']} :\n\n".$d['body'], $sender && in_array($sender->id, [$t->requester_id, $t->beneficiary_id], true), null, $author);

            return ['ticket' => $t->number, 'action' => 'reponse_rattachee'];
        }

        abort_unless($sender, 422, 'Expéditeur inconnu de l\'annuaire.');
        $t = $this->flow->create(['title' => mb_substr($d['subject'], 0, 200), 'description' => $d['body'], 'channel' => 'courriel'], $sender);

        return response()->json(['ticket' => $t->number, 'action' => 'ticket_cree'], 201);
    }

    /** Alerte de supervision : création d'un incident (dédoublonné sur la même alerte ouverte). */
    public function monitoring(Request $r)
    {
        $this->guard($r);
        $d = $r->validate(['host' => 'required|string|max:150', 'service' => 'nullable|string|max:150', 'state' => 'required|string|max:30',
            'message' => 'required|string|max:5000', 'category' => 'nullable|string|max:40', 'impact' => 'nullable|in:A,B,C,D', 'gravity' => 'nullable|integer|between:1,4']);
        $title = mb_substr("[Supervision] {$d['host']}".(! empty($d['service']) ? " — {$d['service']}" : '')." : {$d['state']}", 0, 200);

        $existing = Ticket::query()->where('title', $title)->where('channel', 'supervision')->whereNotIn('status', Ticket::DONE)->first();
        $actor = $this->systemUser();
        if ($existing) {
            $this->flow->note($existing, 'Nouvelle occurrence de l\'alerte : '.$d['message'], false, null, $actor);

            return ['ticket' => $existing->number, 'action' => 'occurrence_ajoutee'];
        }
        $category = Category::query()->where('code', $d['category'] ?? 'serveur')->first();
        $service = ItService::query()->where('name', $d['service'] ?? '')->first();
        $data = ['title' => $title, 'description' => $d['message'], 'channel' => 'supervision', 'category_id' => $category?->id, 'it_service_id' => $service?->id];
        if (! empty($d['impact']) && ! empty($d['gravity']) && $category) {
            $data += ['type' => 'incident', 'impact' => $d['impact'], 'gravity' => $d['gravity']];
        }
        $t = $this->flow->create($data, $actor);

        return response()->json(['ticket' => $t->number, 'action' => 'ticket_cree'], 201);
    }
}
