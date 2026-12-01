<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public const DEFAULTS = [
        'business_start' => '07:30',
        'business_end' => '17:30',
        'business_days' => '1,2,3,4,5',
        'business_day_minutes' => '600',
        'escalation_threshold' => '75',
        'qualification_minutes' => '120',
        'acknowledgement_receipt_minutes' => '60',
        'auto_close_resolved_minutes' => '1200',
        'requester_reminder_interval_minutes' => '600',
        'requester_reminders_max' => '3',
        'requester_close_after_minutes' => '3000',
        'approval_reminder_minutes' => '600',
        'reopen_window_days' => '5',
        'incident_report_minutes' => '1200',
        'p2_repeat_count' => '3',
        'p2_repeat_days' => '30',
        'matrix_reference' => 'DGTCP-DSI-PS5-MAT-88-2025',
        'matrix_version' => '2.0',
        'on_call_phone' => '',
        'service_email' => 'support.systeme@dgtcp.local',
        'monthly_report_day' => '5',
        'attachment_max_kb' => '10240',
        'attachment_extensions' => 'pdf,png,jpg,jpeg,gif,txt,log,doc,docx,xls,xlsx,csv,zip,msg,eml',
        'audit_retention_days' => '365',
        'auto_assign' => '1',
    ];

    public static function get(string $key, ?string $default = null): ?string
    {
        $all = Cache::rememberForever('settings', fn () => static::query()->pluck('value', 'key')->all());

        return $all[$key] ?? $default ?? (self::DEFAULTS[$key] ?? null);
    }

    public static function int(string $key): int
    {
        return (int) static::get($key);
    }

    public static function put(string $key, ?string $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget('settings');
    }

    public static function flush(): void
    {
        Cache::forget('settings');
    }
}
