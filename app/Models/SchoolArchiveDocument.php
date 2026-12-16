<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

class SchoolArchiveDocument extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['document_date' => 'date', 'retention_review_on' => 'date', 'permanent' => 'boolean',
            'published_at' => 'datetime', 'withdrawn_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw ValidationException::withMessages(['archive' => __('Registre a destinação e preserve os arquivos do acervo.')]));
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(AcademicCourse::class, 'academic_course_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(SchoolArchiveVersion::class, 'document_id');
    }

    public function latestVersion(): HasOne
    {
        return $this->hasOne(SchoolArchiveVersion::class, 'document_id')->latestOfMany('number');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SchoolArchiveEvent::class, 'document_id');
    }
}
