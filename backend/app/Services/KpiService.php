<?php

namespace App\Services;

use App\Models\ItService;
use App\Models\SlaPolicy;
use App\Models\Survey;
use App\Models\Ticket;
use Carbon\CarbonImmutable;

/**
 * Indicateurs de la §9 (annexe E) — EF-121 à EF-125.
 */
class KpiService
{
    public const TARGETS = ['ack' => 95, 'resolution' => 90, 'n1' => 60, 'reopen' => 5, 'availability' => 99.5, 'satisfaction' => 4, 'per_priority' => 90];

    public function __construct(private BusinessCalendar $cal) {}

    public function month(int $year, int $month): array
    {
        $start = CarbonImmutable::create($year, $month, 1)->startOfDay();
        $end = $start->endOfMonth();
        $now = CarbonImmutable::now();
        $cut = $end->min($now);

        $received = Ticket::query()->whereBetween('registered_at', [$start, $end])->get();
        $resolved = Ticket::query()->whereBetween('resolved_at', [$start, $end])->get();
        $closed = Ticket::query()->whereBetween('closed_at', [$start, $end])->where('status', Ticket::CLOS)->whereNotNull('resolved_at')->get();
        $reopened = Ticket::query()->whereBetween('reopened_at', [$start, $end])->where('reopened_within_5_days', true)->count();

        $rows = [];
        foreach (['P1', 'P2', 'P3', 'P4', 'demande'] as $p) {
            $rec = $p === 'demande' ? $received->where('type', 'demande') : $received->where('type', 'incident')->where('priority', $p);
            $res = $p === 'demande' ? $resolved->where('type', 'demande') : $resolved->where('type', 'incident')->where('priority', $p);

            // Prise en compte : tickets dont l'échéance est passée ou qui ont été pris en compte
            $ackScope = $rec->filter(fn ($t) => $t->ack_due_at && ($t->acknowledged_at || $t->ack_due_at->lt($cut)));
            $ackMet = $ackScope->filter(fn ($t) => $t->acknowledged_at && $t->acknowledged_at->lte($t->ack_due_at))->count();
            $resScope = $res->filter(fn ($t) => $t->resolution_met !== null);
            $resMet = $resScope->where('resolution_met', true)->count();
            $target = $p === 'demande' ? null : SlaPolicy::query()->where('priority', $p)->orderByDesc('effective_from')->value('resolution_minutes');

            $rows[] = [
                'priority' => $p,
                'received' => $rec->count(),
                'resolved' => $res->count(),
                'ack_rate' => $this->pct($ackMet, $ackScope->count()),
                'resolution_rate' => $this->pct($resMet, $resScope->count()),
                'avg_effective_minutes' => $res->whereNotNull('effective_minutes')->avg('effective_minutes') ? round($res->whereNotNull('effective_minutes')->avg('effective_minutes')) : null,
                'target_minutes' => $target,
                'objective_90_met' => $p === 'demande' ? null : ($resScope->count() ? $this->pct($resMet, $resScope->count()) >= self::TARGETS['per_priority'] : null),
            ];
        }

        $ackAll = $received->filter(fn ($t) => $t->ack_due_at && ($t->acknowledged_at || $t->ack_due_at->lt($cut)));
        $resAll = $resolved->filter(fn ($t) => $t->resolution_met !== null);

        // Stock de tickets en retard à la fin du mois
        $late = Ticket::query()->where('registered_at', '<=', $cut)
            ->where(fn ($q) => $q->whereNull('resolved_at')->orWhere('resolved_at', '>', $cut))
            ->whereNotIn('status', [Ticket::REFUSE, Ticket::REORIENTE, Ticket::ANNULE])
            ->where('resolution_due_at', '<', $cut)->count();
        $prevEnd = $start->subSecond();
        $latePrev = Ticket::query()->where('registered_at', '<=', $prevEnd)
            ->where(fn ($q) => $q->whereNull('resolved_at')->orWhere('resolved_at', '>', $prevEnd))
            ->whereNotIn('status', [Ticket::REFUSE, Ticket::REORIENTE, Ticket::ANNULE])
            ->where('resolution_due_at', '<', $prevEnd)->count();

        // Disponibilité des services critiques (EF-123)
        $critical = ItService::query()->where('critical', true)->where('active', true)->get();
        $planned = $this->cal->between($start, $end->addSecond()) ?: 1;
        $availability = $critical->map(function ($s) use ($start, $end, $planned) {
            $down = (int) Ticket::query()->where('it_service_id', $s->id)->where('type', 'incident')->whereBetween('registered_at', [$start, $end])->sum('downtime_minutes');

            return ['service' => $s->name, 'downtime_minutes' => $down, 'availability' => round(max(0, 100 - $down * 100 / $planned), 2)];
        });

        $surveys = Survey::query()->whereBetween('answered_at', [$start, $end])->whereNotNull('rating');
        $n1 = $closed->where('resolved_level', 'N1')->count();

        $global = [
            'received' => $received->count(),
            'incidents' => $received->where('type', 'incident')->count(),
            'requests' => $received->where('type', 'demande')->count(),
            'resolved' => $resolved->count(),
            'closed' => $closed->count(),
            'ack_rate' => $this->pct($ackAll->filter(fn ($t) => $t->acknowledged_at && $t->acknowledged_at->lte($t->ack_due_at))->count(), $ackAll->count()),
            'resolution_rate' => $this->pct($resAll->where('resolution_met', true)->count(), $resAll->count()),
            'n1_rate' => $this->pct($n1, $closed->count()),
            'reopen_rate' => $this->pct($reopened, $closed->count()),
            'late_stock' => $late,
            'late_stock_previous' => $latePrev,
            'availability' => $availability->count() ? round($availability->avg('availability'), 2) : null,
            'satisfaction' => $surveys->count() ? round((float) $surveys->avg('rating'), 2) : null,
            'surveys' => $surveys->count(),
        ];

        return [
            'period' => ['year' => $year, 'month' => $month, 'label' => $start->locale('fr')->isoFormat('MMMM YYYY'), 'start' => $start->toDateString(), 'end' => $end->toDateString()],
            'targets' => self::TARGETS,
            'global' => $global,
            'by_priority' => $rows,
            'availability' => $availability->values(),
            'by_category' => $received->groupBy(fn ($t) => $t->category?->name ?? 'Non qualifié')->map->count()->sortDesc(),
            'by_channel' => $received->groupBy('channel')->map->count(),
            'compliance' => [
                'ack' => $global['ack_rate'] === null ? null : $global['ack_rate'] >= self::TARGETS['ack'],
                'resolution' => $global['resolution_rate'] === null ? null : $global['resolution_rate'] >= self::TARGETS['resolution'],
                'n1' => $global['n1_rate'] === null ? null : $global['n1_rate'] >= self::TARGETS['n1'],
                'reopen' => $global['reopen_rate'] === null ? null : $global['reopen_rate'] <= self::TARGETS['reopen'],
                'late_stock' => $late <= $latePrev,
                'availability' => $global['availability'] === null ? null : $global['availability'] >= self::TARGETS['availability'],
                'satisfaction' => $global['satisfaction'] === null ? null : $global['satisfaction'] >= self::TARGETS['satisfaction'],
            ],
        ];
    }

    /** EF-125 : revue trimestrielle. */
    public function quarter(int $year, int $quarter): array
    {
        $months = [];
        for ($i = 0; $i < 3; $i++) {
            $m = ($quarter - 1) * 3 + 1 + $i;
            $months[] = $this->month($year, $m);
        }
        $start = CarbonImmutable::create($year, ($quarter - 1) * 3 + 1, 1);
        $end = $start->addMonths(3)->subSecond();
        $tickets = Ticket::query()->with('category:id,name', 'itService:id,name')->where('type', 'incident')->whereBetween('registered_at', [$start, $end])->get();

        return [
            'period' => ['year' => $year, 'quarter' => $quarter, 'label' => "T$quarter $year"],
            'months' => collect($months)->map(fn ($m) => ['label' => $m['period']['label']] + $m['global']),
            'recurring' => $tickets->groupBy(fn ($t) => ($t->category?->name ?? '—').($t->itService ? ' / '.$t->itService->name : ''))
                ->map(fn ($g, $k) => ['label' => $k, 'count' => $g->count(), 'p1p2' => $g->whereIn('priority', ['P1', 'P2'])->count()])
                ->sortByDesc('count')->take(10)->values(),
            'overruns' => $tickets->where('resolution_met', false)->groupBy('priority')->map->count(),
        ];
    }

    private function pct(int $num, int $den): ?float
    {
        return $den ? round($num * 100 / $den, 1) : null;
    }
}
