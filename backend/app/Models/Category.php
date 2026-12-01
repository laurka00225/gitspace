<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['active' => 'boolean', 'is_security' => 'boolean'];
    public function defaultGroup() { return $this->belongsTo(SupportGroup::class, 'default_group_id'); }
}
