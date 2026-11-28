<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventPhoto extends Model
{
    protected $fillable = ['event_id', 'url', 'uploader_name', 'uploader_key', 'width', 'height', 'hidden'];

    protected $casts = ['hidden' => 'boolean', 'width' => 'integer', 'height' => 'integer'];

    protected $hidden = ['uploader_key'];

    public function event() { return $this->belongsTo(Event::class); }
}
