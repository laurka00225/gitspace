<?php

namespace App\Services;

use App\Models\MessageTemplate;
use App\Models\OnCallShift;
use App\Models\OutgoingMessage;
use App\Models\Role;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\InAppNotification;
use App\Support\Roles;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Notifications : courriel (EF-110, EF-111), cloche (EF-112), SMS (EF-113).
 */
class Notifier
{
    /** Notification interne (cloche). */
    public function inApp(iterable|User|null $users, string $title, string $message, ?Ticket $ticket = null, string $level = 'info'): void
    {
        $list = $this->users($users)->reject(fn ($u) => $u->id === auth()->id() && $level === 'info');
        foreach ($list as $u) {
            $u->notify(new InAppNotification($title, $message, $ticket?->id, $ticket?->number, $level));
        }
        // Application mobile (FCM), si configurée
        app(PushService::class)->send($list, $title, $message, array_filter(['ticket_id' => $ticket?->id, 'level' => $level]));
    }

    /** Abonnés d'un ticket (hors auteur de l'action). */
    public function watchers(Ticket $t, string $title, string $message, string $level = 'info'): void
    {
        $this->inApp($t->watchers()->get()->reject(fn ($w) => $w->id === auth()->id()), $title, $message, $t, $level);
    }

    /** Courriel à partir d'un modèle paramétrable. */
    public function mail(iterable|User|string|null $to, string $template, ?Ticket $ticket = null, array $vars = []): void
    {
        $tpl = MessageTemplate::query()->where('code', $template)->first();
        if (! $tpl) {
            Log::warning("Modèle de message absent : $template");

            return;
        }
        $vars = $this->vars($ticket) + $vars;
        $subject = $this->render($tpl->subject, $vars);
        $body = $this->render($tpl->body, $vars);

        $recipients = is_string($to) ? [$to] : $this->users($to)->pluck('email')->filter()->all();
        foreach (array_unique($recipients) as $email) {
            $status = 'envoye';
            try {
                Mail::raw($body, fn ($m) => $m->to($email)->subject($subject));
            } catch (\Throwable $e) {
                $status = 'echec';
                Log::error('Envoi de courriel impossible : '.$e->getMessage());
            }
            OutgoingMessage::create([
                'ticket_id' => $ticket?->id, 'channel' => 'mail', 'template' => $template,
                'recipient' => $email, 'subject' => $subject, 'body' => $body, 'status' => $status,
            ]);
        }
    }

    /** SMS (passerelle optionnelle, sinon simplement tracé). */
    public function sms(?string $phone, string $text, ?Ticket $ticket = null): void
    {
        if (! $phone) {
            return;
        }
        $status = 'journalise';
        if ($url = config('services.sms.url')) {
            try {
                Http::timeout(5)->post($url, ['to' => $phone, 'message' => $text]);
                $status = 'envoye';
            } catch (\Throwable $e) {
                $status = 'echec';
            }
        }
        OutgoingMessage::create(['ticket_id' => $ticket?->id, 'channel' => 'sms', 'recipient' => $phone, 'body' => $text, 'status' => $status]);
    }

    /** Utilisateurs ayant un rôle. */
    public function role(string $code): Collection
    {
        return Role::query()->where('code', $code)->first()?->users()->where('active', true)->get() ?? collect();
    }

    /** Technicien d'astreinte à l'instant donné (EF-96). */
    public function onCall(?\DateTimeInterface $at = null): ?OnCallShift
    {
        $at ??= now();

        return OnCallShift::query()->with('user')->where('starts_at', '<=', $at)->where('ends_at', '>', $at)->orderByDesc('starts_at')->first();
    }

    public function vars(?Ticket $t): array
    {
        if (! $t) {
            return ['app' => config('app.name'), 'url' => config('app.frontend_url')];
        }
        $fmt = fn ($d) => $d?->locale('fr')->isoFormat('DD/MM/YYYY HH:mm');

        return [
            'app' => config('app.name'),
            'numero' => $t->number,
            'titre' => $t->title,
            'statut' => Ticket::STATUS_LABELS[$t->status] ?? $t->status,
            'priorite' => $t->priority ?? '—',
            'type' => $t->type === 'incident' ? 'Incident' : ($t->type === 'demande' ? 'Demande de service' : 'Saisine'),
            'demandeur' => $t->requester?->name,
            'technicien' => $t->assignee?->name ?? '—',
            'echeance_prise_en_compte' => $fmt($t->ack_due_at) ?? '—',
            'echeance_resolution' => $fmt($t->resolution_due_at) ?? '—',
            'url' => rtrim((string) config('app.frontend_url'), '/').'/tickets/'.$t->id,
            'astreinte' => Setting::get('on_call_phone'),
        ];
    }

    public function render(string $text, array $vars): string
    {
        return preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', fn ($m) => (string) ($vars[$m[1]] ?? ''), $text);
    }

    private function users(iterable|User|null $users): Collection
    {
        if ($users === null) {
            return collect();
        }
        if ($users instanceof User) {
            return collect([$users]);
        }

        return collect($users)->filter()->unique('id');
    }

    /** Alerte P1 (EF-64, EF-96) : Responsable Système, et astreinte hors heures ouvrées. */
    public function alertP1(Ticket $t, BusinessCalendar $cal): void
    {
        $managers = $this->role(Roles::RESPONSABLE);
        $this->inApp($managers, "P1 {$t->number}", "Incident critique : {$t->title}", $t, 'critical');
        $this->mail($managers, 'alerte_p1', $t);
        foreach ($managers as $m) {
            $this->sms($m->phone, "[SysHelpdesk] P1 {$t->number} : {$t->title}", $t);
        }
        if (! $cal->isBusinessTime(now())) {
            if ($shift = $this->onCall()) {
                $this->inApp($shift->user, "Astreinte : P1 {$t->number}", $t->title, $t, 'critical');
                $this->mail($shift->user, 'alerte_p1', $t);
                $this->sms($shift->phone, "[SysHelpdesk] ASTREINTE P1 {$t->number} : {$t->title}", $t);
            }
        }
    }
}
