<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Problem extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['resolved_at' => 'datetime', 'closed_at' => 'datetime'];
    public function tickets() { return $this->hasMany(Ticket::class); }
    public function category() { return $this->belongsTo(Category::class); }
    public function itService() { return $this->belongsTo(ItService::class); }
    public function owner() { return $this->belongsTo(User::class, 'owner_id'); }
    public function reports() { return $this->hasMany(IncidentReport::class); }
}
