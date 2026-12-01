<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Contrôle d'accès par profil, appliqué côté serveur (ENF-02). Usage : role:admin,responsable_systeme */
class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles)
    {
        abort_unless($request->user()?->hasRole(...$roles), 403, 'Accès réservé à votre profil.');

        return $next($request);
    }
}
