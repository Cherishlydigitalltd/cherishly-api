<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContentReport extends Model
{
    protected $fillable = ['reporter_id', 'content_type', 'content_id', 'reason', 'details', 'excerpt', 'status'];

    public function reporter()
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }
}
