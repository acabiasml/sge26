<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupportMessage extends Model
{
    protected $fillable = ['author_user_id', 'request_id', 'from_support', 'body', 'is_automatic'];

    protected function casts(): array
    {
        return ['from_support' => 'boolean', 'is_automatic' => 'boolean', 'delivered_at' => 'datetime', 'read_at' => 'datetime'];
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(SupportAttachment::class, 'message_id')->orderBy('id');
    }
}
