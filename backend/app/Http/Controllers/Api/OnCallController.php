<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OnCallShift;
use App\Services\Audit;
use Illuminate\Http\Request;

/** Planning d'astreinte (EF-95, EF-96). */
class OnCallController extends Controller
{
    public function index(Request $r)
    {
        abort_unless($r->user()->isAgent() || $r->user()->hasRole('admin', 'dsi'), 403);

        return OnCallShift::query()->with('user:id,name,phone')
            ->where('ends_at', '>=', $r->date('from') ?? now()->subDays(7))
            ->orderBy('starts_at')->limit(200)->get();
    }

    private function data(Request $r): array
    {
        return $r->validate(['user_id' => 'required|exists:users,id', 'starts_at' => 'required|date', 'ends_at' => 'required|date|after:starts_at',
            'phone' => 'required|string|max:40', 'note' => 'nullable|string|max:250']);
    }

    public function store(Request $r)
    {
        $s = OnCallShift::create($this->data($r));
        Audit::log('astreinte_creee', $s, null, $s->toArray());

        return response()->json($s->load('user:id,name'), 201);
    }

    public function update(Request $r, OnCallShift $shift)
    {
        $old = $shift->toArray();
        $shift->update($this->data($r));
        Audit::log('astreinte_modifiee', $shift, $old, $shift->toArray());

        return $shift->load('user:id,name');
    }

    public function destroy(OnCallShift $shift)
    {
        Audit::log('astreinte_supprimee', $shift, $shift->toArray());
        $shift->delete();

        return response()->noContent();
    }
}
