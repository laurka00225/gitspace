<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IncidentReport;
use App\Models\Ticket;
use App\Services\Audit;
use App\Services\KpiService;
use App\Services\SlaService;
use App\Support\Roles;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /** EF-120 : tableau de bord opérationnel temps réel. */
    public function operational(Request $r, SlaService $sla)
    {
        $u = $r->user();
        $base = Ticket::query()->visibleTo($u)->whereNotIn('status', Ticket::DONE);

        if (! $u->isAgent() && ! $u->hasRole(Roles::DSI, Roles::ADMIN)) {
            return ['role' => 'demandeur'];
        }

        $open = (clone $base)->with('assignee:id,name', 'group:id,name', 'category:id,name,is_security', 'requester:id,name', 'catalogItem:id,name')->get();
        $withSla = $open->map(fn ($t) => ['t' => $t, 'sla' => $sla->state($t)]);
        $present = fn ($x) => app(TicketController::class)->summary($x['t']);

        return [
            'role' => 'agent',
            'totals' => [
                'open' => $open->count(),
                'to_qualify' => $open->where('status', Ticket::NOUVEAU)->count(),
                'unassigned' => $open->whereNull('assignee_id')->count(),
                'mine' => $open->where('assignee_id', $u->id)->count(),
                'at_risk' => $withSla->where('sla.state', 'risque')->count(),
                'late' => $withSla->where('sla.state', 'depasse')->count(),
                'suspended' => $open->whereIn('status', Ticket::SUSPENDED)->count(),
                'p1' => $open->where('priority', 'P1')->count(),
                'resolved_today' => Ticket::query()->visibleTo($u)->where('resolved_at', '>=', now()->startOfDay())->count(),
                'received_today' => Ticket::query()->visibleTo($u)->where('registered_at', '>=', now()->startOfDay())->count(),
                'approvals' => (clone $base)->where('status', Ticket::ATTENTE_VALIDATION)->count(),
                'reports_due' => IncidentReport::query()->where('status', '!=', 'valide')->count(),
            ],
            'by_status' => $open->groupBy('status')->map->count(),
            'by_priority' => $open->whereNotNull('priority')->groupBy('priority')->map->count()->sortKeys(),
            'by_group' => $open->groupBy(fn ($t) => $t->group?->name ?? 'Sans groupe')->map->count()->sortDesc(),
            'by_technician' => $open->groupBy(fn ($t) => $t->assignee?->name ?? 'Non affecté')->map->count()->sortDesc(),
            'p1' => $withSla->filter(fn ($x) => $x['t']->priority === 'P1')->map($present)->values(),
            'late' => $withSla->where('sla.state', 'depasse')->take(15)->map($present)->values(),
            'at_risk' => $withSla->where('sla.state', 'risque')->take(15)->map($present)->values(),
            'trend' => collect(range(13, 0))->map(function ($i) use ($u) {
                $d = now()->subDays($i);

                return [
                    'date' => $d->toDateString(),
                    'received' => Ticket::query()->visibleTo($u)->whereDate('registered_at', $d)->count(),
                    'resolved' => Ticket::query()->visibleTo($u)->whereDate('resolved_at', $d)->count(),
                ];
            }),
        ];
    }

    public function monthly(Request $r, KpiService $kpi)
    {
        [$y, $m] = $this->period($r);

        return $kpi->month($y, $m);
    }

    /** EF-124 : rapport mensuel PDF ou CSV (Excel). */
    public function monthlyExport(Request $r, KpiService $kpi)
    {
        [$y, $m] = $this->period($r);
        $data = $kpi->month($y, $m);
        Audit::log('export_rapport_mensuel', null, null, ['periode' => "$y-$m", 'format' => $r->input('format')]);
        $name = sprintf('rapport-mensuel-%04d-%02d', $y, $m);

        if ($r->input('format') === 'csv') {
            return response()->streamDownload(function () use ($data) {
                $o = fopen('php://output', 'w');
                fwrite($o, "\xEF\xBB\xBF");
                fputcsv($o, ['Rapport mensuel SysHelpdesk', $data['period']['label']], ';');
                fputcsv($o, [], ';');
                fputcsv($o, ['Indicateur', 'Valeur', 'Objectif'], ';');
                $g = $data['global'];
                $t = $data['targets'];
                foreach ([
                    ['Tickets reçus', $g['received'], ''], ['Tickets résolus', $g['resolved'], ''],
                    ['Respect du délai de prise en compte (%)', $g['ack_rate'], '≥ '.$t['ack']],
                    ['Respect du délai de résolution (%)', $g['resolution_rate'], '≥ '.$t['resolution']],
                    ['Résolution au premier niveau (%)', $g['n1_rate'], '≥ '.$t['n1']],
                    ['Taux de réouverture (%)', $g['reopen_rate'], '≤ '.$t['reopen']],
                    ['Stock de tickets en retard', $g['late_stock'], 'mois précédent : '.$g['late_stock_previous']],
                    ['Disponibilité des services critiques (%)', $g['availability'], '≥ '.$t['availability']],
                    ['Satisfaction (1 à 5)', $g['satisfaction'], '≥ '.$t['satisfaction']],
                ] as $row) {
                    fputcsv($o, $row, ';');
                }
                fputcsv($o, [], ';');
                fputcsv($o, ['Priorité', 'Reçus', 'Résolus', 'Prise en compte (%)', 'Résolution (%)', 'Délai moyen hors suspensions (min)', 'Délai cible (min)', 'Objectif 90 %'], ';');
                foreach ($data['by_priority'] as $p) {
                    fputcsv($o, [$p['priority'], $p['received'], $p['resolved'], $p['ack_rate'], $p['resolution_rate'], $p['avg_effective_minutes'], $p['target_minutes'],
                        $p['objective_90_met'] === null ? '' : ($p['objective_90_met'] ? 'atteint' : 'non atteint')], ';');
                }
                fclose($o);
            }, "$name.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return Pdf::loadView('pdf.monthly', ['d' => $data])->setPaper('a4')->download("$name.pdf");
    }

    public function quarterly(Request $r, KpiService $kpi)
    {
        $y = (int) $r->input('year', now()->year);
        $q = (int) $r->input('quarter', (int) ceil(now()->month / 3));

        return $kpi->quarter($y, max(1, min(4, $q)));
    }

    private function period(Request $r): array
    {
        $d = now()->subMonth();

        return [(int) $r->input('year', $d->year), max(1, min(12, (int) $r->input('month', $d->month)))];
    }
}
