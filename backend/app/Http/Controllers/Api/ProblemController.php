<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Problem;
use App\Models\Ticket;
use App\Services\Audit;
use App\Services\TicketWorkflow;
use Illuminate\Http\Request;

/** Gestion des problèmes (EF-82). */
class ProblemController extends Controller
{
    public function index(Request $r)
    {
        return Problem::query()->with('owner:id,name', 'category:id,name', 'itService:id,name')->withCount('tickets')
            ->when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')))
            ->latest()->limit(200)->get();
    }

    public function show(Problem $problem)
    {
        return $problem->load(['owner:id,name', 'category:id,name', 'itService:id,name',
            'tickets:id,problem_id,number,title,status,priority,registered_at', 'reports.author:id,name', 'reports.ticket:id,number']);
    }

    private function rules(): array
    {
        return [
            'title' => 'required|string|max:200', 'description' => 'nullable|string', 'root_cause' => 'nullable|string', 'workaround' => 'nullable|string',
            'corrective_actions' => 'nullable|string', 'status' => 'nullable|in:ouvert,analyse,cause_identifiee,resolu,clos',
            'category_id' => 'nullable|exists:categories,id', 'it_service_id' => 'nullable|exists:it_services,id', 'owner_id' => 'nullable|exists:users,id',
        ];
    }

    public function store(Request $r, TicketWorkflow $flow)
    {
        $d = $r->validate($this->rules() + ['ticket_ids' => 'array', 'ticket_ids.*' => 'exists:tickets,id']);
        $p = Problem::create(collect($d)->except('ticket_ids')->all() + ['number' => $flow->nextNumber('PRB'), 'origin' => 'manuel', 'created_by' => $r->user()->id]);
        if (! empty($d['ticket_ids'])) {
            Ticket::query()->whereIn('id', $d['ticket_ids'])->update(['problem_id' => $p->id]);
        }
        Audit::log('probleme_cree', $p);

        return response()->json($p, 201);
    }

    public function update(Request $r, Problem $problem)
    {
        $d = $r->validate($this->rules());
        $old = $problem->only(array_keys($d));
        if (($d['status'] ?? null) === 'resolu' && ! $problem->resolved_at) {
            $d['resolved_at'] = now();
        }
        if (($d['status'] ?? null) === 'clos' && ! $problem->closed_at) {
            $d['closed_at'] = now();
        }
        $problem->update($d);
        Audit::log('probleme_modifie', $problem, $old, $d);

        return $this->show($problem);
    }

    public function link(Request $r, Problem $problem)
    {
        $d = $r->validate(['ticket_id' => 'required|exists:tickets,id', 'detach' => 'boolean']);
        Ticket::query()->whereKey($d['ticket_id'])->update(['problem_id' => $r->boolean('detach') ? null : $problem->id]);

        return $this->show($problem);
    }
}
