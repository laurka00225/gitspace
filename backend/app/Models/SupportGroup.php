<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportGroup extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['active' => 'boolean'];
    public function users() { return $this->belongsToMany(User::class); }
}
