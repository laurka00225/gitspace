<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Software extends Model
{
    protected $guarded = ['id'];
    protected $table = 'software';
    protected $casts = ['active' => 'boolean'];

}
