<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IncidentReport;
use App\Services\Audit;
use App\Services\TicketWorkflow;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

/** Rapports d'incident (EF-80, EF-83). */
class ReportController extends Controller
{
    public function index(Request $r)
    {
        return IncidentReport::query()->with('ticket:id,number,title,priority', 'problem:id,number', 'author:id,name', 'validator:id,name')
            ->when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')))
            ->orderByRaw("status = 'valide'")->orderBy('due_at')->limit(200)->get()
            ->map(fn ($x) => $x->toArray() + ['late' => $x->status !== 'valide' && $x->due_at->isPast()]);
    }

    public function show(IncidentReport $report, TicketWorkflow $flow)
    {
        $report->load('ticket.category', 'ticket.itService', 'problem', 'author:id,name', 'validator:id,name');
        if (! $report->chronology && $report->ticket) {
            $report->chronology = $flow->chronology($report->ticket);
        }

        return $report;
    }

    public function update(Request $r, IncidentReport $report)
    {
        abort_if($report->status === 'valide', 422, 'Rapport déjà validé.');
        $d = $r->validate(['chronology' => 'nullable|string', 'impact' => 'nullable|string', 'cause' => 'nullable|string',
            'actions' => 'nullable|string', 'lessons' => 'nullable|string', 'submit' => 'boolean']);
        $report->fill(collect($d)->except('submit')->all());
        if ($r->boolean('submit')) {
            $report->status = 'soumis';
        }
        $report->author_id ??= $r->user()->id;
        $report->save();

        return $this->show($report, app(TicketWorkflow::class));
    }

    public function validateReport(Request $r, IncidentReport $report)
    {
        $report->update(['status' => 'valide', 'validated_by' => $r->user()->id, 'validated_at' => now()]);
        Audit::log('rapport_valide', $report);

        return $this->show($report, app(TicketWorkflow::class));
    }

    public function pdf(IncidentReport $report, TicketWorkflow $flow)
    {
        $report = $this->show($report, $flow);

        return Pdf::loadView('pdf.incident-report', ['r' => $report])->download('rapport-incident-'.($report->ticket?->number ?? $report->id).'.pdf');
    }
}
