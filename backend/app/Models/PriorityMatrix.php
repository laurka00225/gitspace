<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PriorityMatrix extends Model
{
    protected $guarded = ['id'];
    protected $table = 'priority_matrix';
    public $timestamps = false;

}
