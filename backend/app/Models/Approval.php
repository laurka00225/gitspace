<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Approval extends Model
{
    protected $guarded = ['id'];
    public $timestamps = false;
    protected $casts = ['requested_at' => 'datetime', 'decided_at' => 'datetime', 'last_reminder_at' => 'datetime'];
    public function ticket() { return $this->belongsTo(Ticket::class); }
    public function approver() { return $this->belongsTo(User::class, 'approver_id'); }
    public function decider() { return $this->belongsTo(User::class, 'decided_by'); }
}
