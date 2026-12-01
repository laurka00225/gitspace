<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ItService extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['active' => 'boolean', 'critical' => 'boolean'];
    public function category() { return $this->belongsTo(Category::class); }
    public function owner() { return $this->belongsTo(User::class, 'owner_id'); }
}
