<?php

use Illuminate\Support\Facades\Schedule;

// ENF-11 : échéances et escalades calculées au moins toutes les minutes
Schedule::command('helpdesk:tick')->everyMinute()->withoutOverlapping();

// ENF-04 : purge du journal d'audit au-delà de la durée de conservation paramétrée
Schedule::call(function () {
    \App\Models\AuditLog::query()->where('created_at', '<', now()->subDays(\App\Models\Setting::int('audit_retention_days')))->delete();
})->daily();
