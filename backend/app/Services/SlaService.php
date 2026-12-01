<?php

namespace App\Services;

use App\Models\PriorityMatrix;
use App\Models\Setting;
use App\Models\SlaPolicy;
use App\Models\Ticket;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Priorités (§3) et délais (§4, §5) : EF-20, EF-24, EF-30 à EF-39.
 */
class SlaService
{
    public function __construct(private BusinessCalendar $calendar) {}

    public function calendar(): BusinessCalendar
    {
        return $this->calendar;
    }

    /** RG-02 : priorité = matrice(impact, gravité). */
    public function priorityFor(string $impact, int $gravity): string
    {
        return PriorityMatrix::query()->where('impact', $impact)->where('gravity', $gravity)->value('priority')
            ?? throw new \InvalidArgumentException("Combinaison impact/gravité inconnue : $impact/$gravity");
    }

    /** RG-03 : gravité minimale d'un incident de sécurité. */
    public function securityGravity(int $gravity, bool $spread): int
    {
        if ($spread) {
            return 1;
        }

        return min($gravity, 2);
    }

    public function policyFor(string $priority, ?CarbonInterface $at = null): SlaPolicy
    {
        $at ??= now();

        return SlaPolicy::query()->where('priority', $priority)
            ->whereDate('effective_from', '<=', $at->toDateString())
            ->orderByDesc('effective_from')->orderByDesc('id')->firstOrFail();
    }

    /** Point de départ du délai de réalisation / résolution (RG-07). */
    public function resolutionStart(Ticket $t): CarbonImmutable
    {
        if ($t->type === 'demande' && $t->approved_at) {
            return CarbonImmutable::instance($t->approved_at);
        }

        return CarbonImmutable::instance($t->registered_at);
    }

    /**
     * Fixe les délais cibles du ticket selon sa nature, puis calcule les échéances (EF-31).
     */
    public function apply(Ticket $t): void
    {
        $t->qualification_due_at = $this->calendar->add($t->registered_at, Setting::int('qualification_minutes'));

        if ($t->type === 'incident' && $t->priority) {
            $p = $this->policyFor($t->priority, $t->registered_at);
            $t->sla_calendar = $p->calendar;
            $t->sla_ack_minutes = $p->ack_minutes;
            $t->sla_workaround_minutes = $p->workaround_minutes;
            $t->sla_resolution_minutes = $p->resolution_minutes;
            $t->sla_update_minutes = $p->update_minutes;
        } elseif ($t->type === 'demande' && $t->catalogItem) {
            $c = $t->catalogItem;
            $t->sla_calendar = BusinessCalendar::BUSINESS;
            $t->sla_ack_minutes = $c->ack_minutes;
            $t->sla_workaround_minutes = null;
            $t->sla_resolution_minutes = $c->realization_minutes;
            $t->sla_update_minutes = null;
        } else {
            $t->sla_calendar = BusinessCalendar::BUSINESS;
            $t->sla_ack_minutes = $t->sla_workaround_minutes = $t->sla_resolution_minutes = $t->sla_update_minutes = null;
        }

        $this->recompute($t);
    }

    /**
     * Recalcule les échéances en tenant compte des suspensions cumulées (EF-32, scénario de recette 3).
     */
    public function recompute(Ticket $t): void
    {
        $cal = $t->sla_calendar ?: BusinessCalendar::BUSINESS;
        $susp = (int) $t->suspended_minutes;
        $reg = $t->registered_at;

        $t->ack_due_at = $t->sla_ack_minutes !== null ? $this->calendar->add($reg, $t->sla_ack_minutes + ($t->acknowledged_at ? 0 : $susp), $cal) : null;
        $t->workaround_due_at = $t->sla_workaround_minutes !== null ? $this->calendar->add($reg, $t->sla_workaround_minutes + $susp, $cal) : null;

        $waitingApproval = $t->status === Ticket::ATTENTE_VALIDATION
            || ($t->type === 'demande' && $t->catalogItem && $this->needsApproval($t) && ! $t->approved_at);

        if ($t->sla_resolution_minutes !== null && ! $waitingApproval) {
            $t->resolution_due_at = $this->calendar->add($this->resolutionStart($t), $t->sla_resolution_minutes + $susp, $cal);
        } else {
            $t->resolution_due_at = null;
        }

        // RG-12 : départ d'un agent — désactivation le jour même
        if ($t->type === 'demande' && ($t->form_data['nature'] ?? null) === 'depart' && ! empty($t->form_data['date_depart'])) {
            $day = CarbonImmutable::parse($t->form_data['date_depart'])->startOfDay();
            $end = $day->setTimeFromTimeString(Setting::get('business_end'));
            if (! $waitingApproval || $t->approved_at) {
                $t->resolution_due_at = $t->resolution_due_at ? min($t->resolution_due_at, $end) : $end;
            }
        }
    }

    public function needsApproval(Ticket $t): bool
    {
        $c = $t->catalogItem;
        if (! $c || $c->approval === 'none') {
            return false;
        }
        if ($c->approval === 'if_off_catalog') {
            return ($t->form_data['hors_catalogue'] ?? false) == true;
        }

        return true;
    }

    /** Minutes de délai consommées depuis $start, suspensions déduites. */
    public function consumed(Ticket $t, CarbonInterface $start, ?CarbonInterface $at = null): int
    {
        $at ??= now();
        $cal = $t->sla_calendar ?: BusinessCalendar::BUSINESS;
        $elapsed = $this->calendar->between($start, $at, $cal) - (int) $t->suspended_minutes;
        if ($t->suspended_since) {
            $elapsed -= $this->calendar->between($t->suspended_since, $at, $cal);
        }

        return max(0, $elapsed);
    }

    /** Pourcentage du délai de résolution consommé (EF-36). */
    public function resolutionPercent(Ticket $t, ?CarbonInterface $at = null): ?float
    {
        if (! $t->sla_resolution_minutes || $t->resolution_due_at === null) {
            return null;
        }

        return round($this->consumed($t, $this->resolutionStart($t), $at) * 100 / $t->sla_resolution_minutes, 1);
    }

    /** Prochain point d'avancement dû (EF-37). */
    public function nextUpdate(Ticket $t, ?CarbonInterface $from = null): ?CarbonImmutable
    {
        if (! $t->sla_update_minutes) {
            return null;
        }

        return $this->calendar->add($from ?? now(), $t->sla_update_minutes, $t->sla_calendar ?: BusinessCalendar::BUSINESS);
    }

    /** Durée d'une suspension, selon le calendrier du ticket. */
    public function suspensionMinutes(Ticket $t, CarbonInterface $from, CarbonInterface $to): int
    {
        return $this->calendar->between($from, $to, $t->sla_calendar ?: BusinessCalendar::BUSINESS);
    }

    /** Indicateurs de respect et durées réelles, à la résolution (EF-38). */
    public function finalize(Ticket $t): void
    {
        $resolved = $t->resolved_at ?? now();
        $t->ack_met = $t->ack_due_at ? ($t->acknowledged_at !== null && $t->acknowledged_at->lte($t->ack_due_at)) : null;
        if ($t->workaround_due_at) {
            $t->workaround_met = ($t->workaround_at ?? $resolved)->lte($t->workaround_due_at);
        }
        $t->resolution_met = $t->resolution_due_at ? $resolved->lte($t->resolution_due_at) : null;
        $start = $this->resolutionStart($t);
        $t->effective_minutes = $this->consumed($t, $start, $resolved);
        $t->resolution_minutes_actual = $this->calendar->between($t->registered_at, $resolved, $t->sla_calendar ?: BusinessCalendar::BUSINESS);
    }

    /**
     * État visuel du délai (EF-35) : ok / risque / depasse / suspendu / termine / sans_delai.
     */
    public function state(Ticket $t, ?CarbonInterface $at = null): array
    {
        $at ??= now();
        if (! $t->isOpen()) {
            return ['state' => 'termine', 'met' => $t->resolution_met];
        }
        if ($t->isSuspended()) {
            return ['state' => 'suspendu'];
        }

        // Prochaine échéance pertinente
        $targets = [];
        if (! $t->type && $t->qualification_due_at) {
            $targets[] = ['label' => 'Qualification', 'due' => $t->qualification_due_at, 'start' => $t->registered_at, 'minutes' => Setting::int('qualification_minutes')];
        }
        if (! $t->acknowledged_at && $t->ack_due_at) {
            $targets[] = ['label' => 'Prise en compte', 'due' => $t->ack_due_at, 'start' => $t->registered_at, 'minutes' => $t->sla_ack_minutes];
        }
        if (! $t->workaround_at && $t->workaround_due_at && $t->status !== Ticket::CONTOURNE) {
            $targets[] = ['label' => 'Contournement', 'due' => $t->workaround_due_at, 'start' => $t->registered_at, 'minutes' => $t->sla_workaround_minutes];
        }
        if ($t->resolution_due_at) {
            $targets[] = ['label' => $t->type === 'demande' ? 'Réalisation' : 'Résolution', 'due' => $t->resolution_due_at, 'start' => $this->resolutionStart($t), 'minutes' => $t->sla_resolution_minutes];
        }
        if (! $targets) {
            return ['state' => $t->status === Ticket::ATTENTE_VALIDATION ? 'validation' : 'sans_delai'];
        }

        $worst = null;
        foreach ($targets as $x) {
            $minutes = max(1, (int) $x['minutes']);
            $pct = $this->consumed($t, $x['start'], $at) * 100 / $minutes;
            $x['percent'] = round($pct, 1);
            $x['state'] = $at->gt($x['due']) ? 'depasse' : ($pct >= Setting::int('escalation_threshold') ? 'risque' : 'ok');
            $rank = ['ok' => 0, 'risque' => 1, 'depasse' => 2][$x['state']];
            if (! $worst || $rank > $worst['rank'] || ($rank === $worst['rank'] && $x['due']->lt($worst['due']))) {
                $worst = $x + ['rank' => $rank];
            }
        }

        return [
            'state' => $worst['state'],
            'target' => $worst['label'],
            'due_at' => $worst['due']->toIso8601String(),
            'percent' => $worst['percent'],
            'remaining_minutes' => $at->lt($worst['due']) ? $this->calendar->between($at, $worst['due'], $t->sla_calendar ?: BusinessCalendar::BUSINESS) : -$this->calendar->between($worst['due'], $at, $t->sla_calendar ?: BusinessCalendar::BUSINESS),
        ];
    }
}
