<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $r)
    {
        $u = $r->user();

        return [
            'unread' => $u->unreadNotifications()->count(),
            'items' => $u->notifications()->latest()->limit(40)->get()->map(fn ($n) => ['id' => $n->id, 'read' => (bool) $n->read_at, 'created_at' => $n->created_at] + $n->data),
        ];
    }

    public function read(Request $r)
    {
        $q = $r->user()->unreadNotifications();
        if ($r->filled('id')) {
            $q->where('id', $r->input('id'));
        }
        $q->update(['read_at' => now()]);

        return response()->noContent();
    }
}
