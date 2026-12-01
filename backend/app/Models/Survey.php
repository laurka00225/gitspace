<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Survey extends Model
{
    protected $guarded = ['id'];
    public $timestamps = false;
    protected $casts = ['sent_at' => 'datetime', 'answered_at' => 'datetime'];
    public function ticket() { return $this->belongsTo(Ticket::class); }
}
