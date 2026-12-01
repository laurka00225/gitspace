<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SlaPolicy extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['effective_from' => 'date'];

}
