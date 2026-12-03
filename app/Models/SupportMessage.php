<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupportMessage extends Model
{
    protected $fillable = ['author_user_id', 'request_id', 'from_support', 'body'];

    protected function casts(): array
    {
        return ['from_support' => 'boolean', 'delivered_at' => 'datetime', 'read_at' => 'datetime'];
    }
}
