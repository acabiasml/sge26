<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SupportConversation extends Model
{
    protected $fillable = ['user_id', 'request_id', 'subject', 'last_message_at', 'closed_at'];

    protected function casts(): array
    {
        return ['last_message_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class, 'conversation_id');
    }

    public function latestMessage(): HasOne
    {
        return $this->messages()->one()->ofMany(['id' => 'max'], fn (Builder $query) => $query->where('is_automatic', false));
    }

    public function scopeAwaitingReply(Builder $query): Builder
    {
        return $query->whereNull('closed_at')->whereHas('latestMessage', fn (Builder $message) => $message->where('from_support', false));
    }
}
