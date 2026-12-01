<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Suspension extends Model
{
    protected $guarded = ['id'];
    public $timestamps = false;
    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime'];
    public function user() { return $this->belongsTo(User::class); }
}
