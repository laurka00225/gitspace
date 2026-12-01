<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KbArticle extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['published_at' => 'datetime', 'reviewed_at' => 'date:Y-m-d'];
    public function category() { return $this->belongsTo(Category::class); }
    public function author() { return $this->belongsTo(User::class, 'author_id'); }
    public function publisher() { return $this->belongsTo(User::class, 'published_by'); }
    public function tickets() { return $this->belongsToMany(Ticket::class); }
    public function attachments() { return $this->morphMany(Attachment::class, 'attachable'); }
}
