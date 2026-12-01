<?php

namespace App\Services;

use App\Models\Approval;
use App\Models\IncidentReport;
use App\Models\Setting;
use App\Models\Ticket;
use App\Support\Roles;
use Carbon\CarbonInterface;

/**
 * Tâche planifiée exécutée chaque minute (ENF-11) : escalades, rappels, relances et clôtures automatiques.
 */
class SlaMonitor
{
    public function __construct(private SlaService $sla, private TicketWorkflow $flow, private Notifier $notify) {}

    public function run(?CarbonInterface $now = null): array
    {
        $now ??= now();
        $stats = ['qualification' => 0, 'escalade_75' => 0, 'hierarchique' => 0, 'avancement' => 0, 'relances' => 0, 'clotures' => 0, 'valideurs' => 0, 'rapports' => 0];
        $managers = $this->notify->role(Roles::RESPONSABLE);
        $threshold = Setting::int('escalation_threshold');

        $open = Ticket::query()->with(['category', 'catalogItem', 'assignee', 'group.users', 'requester'])
            ->whereNotIn('status', Ticket::DONE)->get();

        foreach ($open as $t) {
            // EF-10 : saisines non qualifiées approchant les 2 h ouvrées
            if (! $t->type && $t->qualification_due_at && ! $t->flag('qualif_alerte')
                && $this->sla->consumed($t, $t->registered_at, $now) >= Setting::int('qualification_minutes') * $threshold / 100) {
                $this->notify->inApp($this->notify->role(Roles::N1), "À qualifier : {$t->number}", 'Le délai de qualification (2 h ouvrées) approche.', $t, 'warning');
                $t->setFlag('qualif_alerte');
                $t->save();
                $stats['qualification']++;
            }
            if ($t->isSuspended() || $t->status === Ticket::ATTENTE_VALIDATION) {
                continue;
            }

            // EF-36 / RG-08 : 75 % du délai de résolution
            $pct = $this->sla->resolutionPercent($t, $now);
            if ($pct !== null && $pct >= $threshold && ! $t->flag('seuil_75')) {
                $t->setFlag('seuil_75');
                $t->save();
                $to = ['N1' => 'N2', 'N2' => 'N3', 'N3' => 'N3'][$t->level];
                \App\Models\Escalation::create(['ticket_id' => $t->id, 'type' => 'fonctionnelle', 'from' => $t->level, 'to' => $to, 'trigger' => 'seuil_75',
                    'diagnosis' => "{$pct} % du délai de résolution consommé"]);
                $this->flow->event($t, 'escalade', ['body' => "Seuil de {$threshold} % du délai de résolution atteint : escalade déclenchée"]);
                $this->notify->inApp(collect([$t->assignee])->merge($managers)->merge($t->assignee ? [] : ($t->group?->users ?? [])),
                    "Escalade {$threshold} % : {$t->number}", "{$pct} % du délai consommé ({$t->priority}).", $t, 'warning');
                $this->notify->mail(collect([$t->assignee])->merge($managers), 'escalade', $t, ['motif' => "{$threshold} % du délai de résolution consommé"]);
                $stats['escalade_75']++;
            }

            // EF-63 : escalade hiérarchique (annexe D)
            $stats['hierarchique'] += $this->hierarchy($t, $now, $managers);

            // EF-37 : rappel du point d'avancement
            if ($t->next_update_due_at && $now->gte($t->next_update_due_at) && $t->assignee
                && ($t->escalation_flags['avancement_rappel'] ?? null) !== $t->next_update_due_at->toIso8601String()) {
                $flags = $t->escalation_flags ?? [];
                $flags['avancement_rappel'] = $t->next_update_due_at->toIso8601String();
                $t->escalation_flags = $flags;
                $t->save();
                $this->notify->inApp($t->assignee, "Point d'avancement dû : {$t->number}", 'Informez le demandeur de l\'avancement.', $t, 'warning');
                $stats['avancement']++;
            }
        }

        // EF-73 / RG-10 : relances du demandeur, clôture après 3 relances sur 5 jours ouvrés
        $cal = $this->sla->calendar();
        $interval = Setting::int('requester_reminder_interval_minutes');
        foreach (Ticket::query()->with('requester')->where('status', Ticket::ATTENTE_DEMANDEUR)->whereNotNull('suspended_since')->get() as $t) {
            $elapsed = $cal->between($t->suspended_since, $now);
            if ($t->requester_reminders >= Setting::int('requester_reminders_max') && $elapsed >= Setting::int('requester_close_after_minutes')) {
                $this->flow->close($t, null, 'Sans réponse du demandeur');
                $stats['clotures']++;
            } elseif ($t->requester_reminders < Setting::int('requester_reminders_max') && $elapsed >= ($t->requester_reminders + 1) * $interval) {
                $t->requester_reminders++;
                $t->last_reminder_at = $now;
                $t->save();
                $this->notify->mail($t->requester, 'relance_demandeur', $t, ['relance' => $t->requester_reminders]);
                $this->flow->event($t, 'notification', ['body' => "Relance n° {$t->requester_reminders} envoyée au demandeur", 'is_public' => true]);
                $stats['relances']++;
            }
        }

        // EF-71 / RG-09 : clôture tacite 2 jours ouvrés après la résolution
        foreach (Ticket::query()->with('requester', 'survey')->where('status', Ticket::RESOLU)->whereNotNull('resolved_at')->get() as $t) {
            if ($cal->between($t->resolved_at, $now) >= Setting::int('auto_close_resolved_minutes')) {
                $this->flow->close($t, null, 'Clôture automatique (sans réponse du demandeur sous 2 jours ouvrés)');
                $stats['clotures']++;
            }
        }

        // EF-53 : relance des valideurs
        foreach (Approval::query()->with('approver.delegate', 'ticket')->where('decision', 'en_attente')->get() as $a) {
            $since = $a->last_reminder_at ?? $a->requested_at;
            if ($cal->between($since, $now) >= Setting::int('approval_reminder_minutes')) {
                $a->update(['reminders' => $a->reminders + 1, 'last_reminder_at' => $now]);
                $this->notify->mail(collect([$a->approver, $a->approver->delegate]), 'relance_valideur', $a->ticket, ['valideur' => $a->approver->name]);
                $this->notify->inApp(collect([$a->approver, $a->approver->delegate]), "Relance : validation de {$a->ticket->number}", $a->ticket->title, $a->ticket, 'warning');
                $stats['valideurs']++;
            }
        }

        // EF-80 : rapports d'incident en retard
        foreach (IncidentReport::query()->with('ticket')->where('status', 'a_rediger')->where('due_at', '<', $now)->whereNull('validated_at')->get() as $r) {
            $key = 'rapport_retard_'.$r->id;
            if ($r->ticket && ! $r->ticket->flag($key)) {
                $r->ticket->setFlag($key);
                $r->ticket->save();
                $this->notify->inApp(collect([$r->author])->merge($managers), "Rapport d'incident en retard", "Ticket {$r->ticket->number}", $r->ticket, 'warning');
                $stats['rapports']++;
            }
        }

        // EF-124 : rappel du rapport mensuel (du 1er au 5 du mois)
        if ($now->day <= Setting::int('monthly_report_day') && $now->hour >= 8) {
            $key = 'rapport_mensuel_'.$now->format('Y-m');
            if (! Setting::get($key)) {
                Setting::put($key, $now->toIso8601String());
                $this->notify->inApp($managers, 'Rapport mensuel à transmettre', 'Le tableau de bord de '.$now->copy()->subMonth()->locale('fr')->isoFormat('MMMM YYYY').' est à transmettre à la DSI avant le 5.', null, 'info');
            }
        }

        return $stats;
    }

    private function hierarchy(Ticket $t, CarbonInterface $now, $managers): int
    {
        if ($t->type !== 'incident' || ! $t->priority) {
            return 0;
        }
        $n = 0;
        $overdue = $t->resolution_due_at && $now->gt($t->resolution_due_at);
        $since = (int) $t->registered_at->diffInMinutes($now); // P1 : temps calendaire
        $fire = function (string $flag, string $to, string $trigger, $users) use ($t, &$n) {
            if ($t->flag($flag)) {
                return;
            }
            $t->setFlag($flag);
            $t->save();
            $this->flow->escalateHierarchy($t, $to, $trigger);
            $this->notify->inApp($users, "Escalade hiérarchique : {$t->number}", "{$t->priority} — {$t->title}", $t, 'critical');
            $this->notify->mail($users, 'escalade', $t, ['motif' => 'Escalade hiérarchique ('.str_replace('_', ' ', $trigger).')']);
            $n++;
        };
        $dsi = $this->notify->role(Roles::DSI);

        switch ($t->priority) {
            case 'P1':
                if (! $t->flag('p1_alerte')) {
                    $t->setFlag('p1_alerte');
                    $t->save();
                    $this->flow->escalateHierarchy($t, 'Responsable Système', 'p1');
                    $this->notify->alertP1($t, $this->sla->calendar());
                    $n++;
                }
                if ($since >= 30) {
                    $fire('dsi_30min', 'DSI', '30_min', $dsi);
                }
                if ($since >= 120 && ! $t->workaround_at) {
                    $fire('dg_2h', 'Direction générale', 'interruption_2_h', $dsi);
                }
                break;
            case 'P2':
                if ($this->sla->consumed($t, $t->registered_at, $now) >= 60) {
                    $fire('resp_1h', 'Responsable Système', '1_h', $managers);
                }
                if ($overdue) {
                    $fire('dsi_depasse', 'DSI', 'delai_depasse', $dsi);
                }
                break;
            default:
                if ($overdue) {
                    $fire('resp_depasse', 'Responsable Système', 'delai_depasse', $managers);
                }
        }

        return $n;
    }
}
