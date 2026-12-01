<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CatalogItem extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['active' => 'boolean', 'identity_check' => 'boolean', 'form_fields' => 'array'];
    public function category() { return $this->belongsTo(Category::class); }
    public function defaultGroup() { return $this->belongsTo(SupportGroup::class, 'default_group_id'); }
}
