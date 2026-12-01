<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IncidentReport extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['due_at' => 'datetime', 'validated_at' => 'datetime'];
    public function ticket() { return $this->belongsTo(Ticket::class); }
    public function problem() { return $this->belongsTo(Problem::class); }
    public function author() { return $this->belongsTo(User::class, 'author_id'); }
    public function validator() { return $this->belongsTo(User::class, 'validated_by'); }
}
