<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CannedResponse;
use App\Models\Device;
use App\Models\KbArticle;
use App\Models\Tag;
use App\Models\Ticket;
use App\Services\PushService;
use Illuminate\Http\Request;

/**
 * Outils de travail (v2) : réponses types, étiquettes, recherche globale, appareils mobiles.
 */
class WorkspaceController extends Controller
{
    // ------------------------------------------------------------------ Réponses types (macros)

    public function canned(Request $r)
    {
        abort_unless($r->user()->isAgent(), 403);

        return CannedResponse::query()->with('user:id,name', 'category:id,name')
            ->where(fn ($q) => $q->where('shared', true)->orWhere('user_id', $r->user()->id))
            ->orderByDesc('uses')->orderBy('title')->get();
    }

    private function cannedData(Request $r): array
    {
        return $r->validate(['title' => 'required|string|max:150', 'body' => 'required|string|max:10000',
            'category_id' => 'nullable|exists:categories,id', 'shared' => 'boolean']);
    }

    public function storeCanned(Request $r)
    {
        abort_unless($r->user()->isAgent(), 403);

        return response()->json(CannedResponse::create($this->cannedData($r) + ['user_id' => $r->user()->id]), 201);
    }

    public function updateCanned(Request $r, CannedResponse $canned)
    {
        abort_unless($canned->user_id === $r->user()->id || $r->user()->hasRole('responsable_systeme', 'admin'), 403);
        $canned->update($this->cannedData($r));

        return $canned;
    }

    public function destroyCanned(Request $r, CannedResponse $canned)
    {
        abort_unless($canned->user_id === $r->user()->id || $r->user()->hasRole('responsable_systeme', 'admin'), 403);
        $canned->delete();

        return response()->noContent();
    }

    public function useCanned(Request $r, CannedResponse $canned)
    {
        abort_unless($r->user()->isAgent(), 403);
        $canned->increment('uses');

        return response()->noContent();
    }

    // ------------------------------------------------------------------ Étiquettes

    public function tags(Request $r)
    {
        return Tag::query()->withCount('tickets')->orderByDesc('tickets_count')->limit(100)->get(['id', 'name', 'color']);
    }

    // ------------------------------------------------------------------ Recherche globale (palette de commandes)

    public function search(Request $r)
    {
        $q = trim((string) $r->input('q'));
        if (mb_strlen($q) < 2) {
            return ['tickets' => [], 'articles' => []];
        }
        $s = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';
        $tickets = Ticket::query()->visibleTo($r->user())
            ->where(fn ($w) => $w->where('number', 'like', $s)->orWhere('title', 'like', $s))
            ->latest('registered_at')->limit(8)->get(['id', 'number', 'title', 'status', 'priority'])
            ->map(fn ($t) => $t->only('id', 'number', 'title', 'priority') + ['status_label' => Ticket::STATUS_LABELS[$t->status]]);
        $articles = KbArticle::query()->where('status', 'publie')
            ->when(! $r->user()->isAgent(), fn ($x) => $x->where('visibility', 'publique'))
            ->where(fn ($w) => $w->where('title', 'like', $s)->orWhere('keywords', 'like', $s))
            ->limit(5)->get(['id', 'title']);

        return ['tickets' => $tickets, 'articles' => $articles];
    }

    // ------------------------------------------------------------------ Appareils mobiles (notifications push)

    public function registerDevice(Request $r, PushService $push)
    {
        $d = $r->validate(['push_token' => 'nullable|string|max:512', 'platform' => 'nullable|string|max:20', 'name' => 'nullable|string|max:150']);
        if (! empty($d['push_token'])) {
            Device::query()->where('push_token', $d['push_token'])->where('user_id', '!=', $r->user()->id)->delete();
        }
        Device::query()->updateOrCreate(
            ['user_id' => $r->user()->id, 'push_token' => $d['push_token'] ?? null],
            ['platform' => $d['platform'] ?? 'android', 'name' => $d['name'] ?? null, 'last_seen_at' => now()],
        );

        return ['push_enabled' => $push->enabled()];
    }

    public function unregisterDevice(Request $r)
    {
        $r->validate(['push_token' => 'required|string|max:512']);
        Device::query()->where('user_id', $r->user()->id)->where('push_token', $r->input('push_token'))->delete();

        return response()->noContent();
    }
}
