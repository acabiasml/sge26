<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasTitleCaseAttributes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Announcement extends Model
{
    use Auditable, HasTitleCaseAttributes;

    protected $fillable = [
        'school_id',
        'created_by_user_id',
        'title',
        'body',
        'starts_at',
        'ends_at',
        'highlight',
        'active',
        'legacy_source',
        'legacy_id',
        'legacy_metadata',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'highlight' => 'boolean',
            'active' => 'boolean',
            'legacy_metadata' => 'array',
        ];
    }

    protected function titleCaseAttributes(): array
    {
        return [
            'title',
        ];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->visibleNow()->forAudience($user);
    }

    public function scopeForAudience(Builder $query, User $user): Builder
    {
        return $query->when(! $user->isAdministrator(), fn (Builder $query) => $query
            ->where(fn (Builder $audience) => $audience->whereNull('school_id')->orWhereIn('school_id', $user->visibleSchoolIds())));
    }

    public function readers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'announcement_reads');
    }

    public function scopeUnreadBy(Builder $query, User $user): Builder
    {
        return $query->whereDoesntHave('readers', fn (Builder $readers) => $readers->whereKey($user->id));
    }

    public function scopeVisibleNow(Builder $query): Builder
    {
        return $query
            ->where('active', true)
            ->where('starts_at', '<=', now())
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', now()));
    }
}
