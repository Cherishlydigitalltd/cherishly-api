<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContentBlock extends Model
{
    protected $fillable = ['user_id', 'sender_key', 'label'];

    protected $hidden = ['sender_key'];
}
