<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Holiday extends Model
{
    protected $guarded = ['id'];
    public $timestamps = false;
    protected $casts = ['date' => 'date:Y-m-d'];

}
