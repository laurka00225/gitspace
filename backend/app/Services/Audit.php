<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

/**
 * Journal d'audit (ENF-04, EF-133). Les enregistrements ne sont jamais modifiés par l'application.
 */
class Audit
{
    public static function log(string $action, ?Model $subject = null, ?array $old = null, ?array $new = null, ?int $userId = null): void
    {
        $req = request();
        AuditLog::create([
            'user_id' => $userId ?? auth()->id(),
            'action' => $action,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'old_values' => $old,
            'new_values' => $new,
            'ip' => $req?->ip(),
            'user_agent' => substr((string) $req?->userAgent(), 0, 250),
        ]);
    }
}
