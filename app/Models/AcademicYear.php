<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasTitleCaseAttributes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AcademicYear extends Model
{
    use Auditable, HasFactory, HasTitleCaseAttributes;

    protected $fillable = [
        'school_id',
        'name',
        'reference_year',
        'starts_at',
        'ends_at',
        'approved_at',
        'administrative_reopened_at',
        'closed_at',
        'closed_by_person_id',
        'closure_notes',
        'class_hour_minutes',
        'minimum_school_days',
        'passing_points',
        'minimum_attendance_percentage',
        'notes',
        'active',
        'legacy_source',
        'legacy_id',
        'legacy_metadata',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'date',
            'ends_at' => 'date',
            'approved_at' => 'date',
            'closed_at' => 'datetime',
            'administrative_reopened_at' => 'datetime',
            'passing_points' => 'decimal:1',
            'minimum_attendance_percentage' => 'integer',
            'active' => 'boolean',
            'legacy_metadata' => 'array',
        ];
    }

    protected function titleCaseAttributes(): array
    {
        return [
            'name',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (AcademicYear $academicYear): void {
            $academicYear->passing_points ??= 24;
            $academicYear->minimum_attendance_percentage ??= 75;
        });
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'closed_by_person_id');
    }

    public function approvalDocuments(): HasMany
    {
        return $this->hasMany(AcademicYearApprovalDocument::class)->orderBy('id');
    }

    public function periods(): HasMany
    {
        return $this->hasMany(AcademicPeriod::class);
    }

    public function days(): HasMany
    {
        return $this->hasMany(CalendarDay::class);
    }

    public function courses(): HasMany
    {
        return $this->hasMany(AcademicCourse::class);
    }

    public function classes(): HasMany
    {
        return $this->hasMany(SchoolClass::class);
    }

    public function schoolDayCount(): int
    {
        return $this->days()
            ->where('counts_as_school_day', true)
            ->whereDate('date', '>=', $this->starts_at->toDateString())
            ->whereDate('date', '<=', $this->ends_at->toDateString())
            ->count();
    }

    public function minimumAttendanceForCourses(iterable $courses): int
    {
        return max((int) $this->minimum_attendance_percentage, self::statutoryAttendanceMinimum($courses));
    }

    public static function statutoryAttendanceMinimum(iterable $courses): int
    {
        $grades = app(\App\Support\StudentAcademicHistoryCompleteness::class);
        foreach ($courses as $course) {
            if ($course->stage === AcademicCourse::STAGE_HIGH_SCHOOL || $course->stage === AcademicCourse::STAGE_TECHNICAL) {
                return 75;
            }
            if ($course->stage === AcademicCourse::STAGE_ELEMENTARY) {
                $grade = $grades->gradeNumber($course->name, $course->stage);
                if ($grade === null || $grade > 3) {
                    return 75;
                }
            }
        }

        return 0;
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    public function allowsAdministrativeChanges(): bool
    {
        return auth()->user()?->isAdministrator() ?? false;
    }

    public function isReadOnly(): bool
    {
        return ! $this->allowsAdministrativeChanges()
            && ($this->isClosed() || ! $this->active || $this->administrative_reopened_at !== null);
    }

    public function isPlanningReadOnly(): bool
    {
        return ! $this->allowsAdministrativeChanges() && ($this->isClosed()
            || $this->administrative_reopened_at !== null || (! $this->active && $this->approved_at !== null));
    }

    public function canEditPlanning(): bool
    {
        return ! $this->isPlanningReadOnly() && ($this->approved_at === null || $this->allowsAdministrativeChanges());
    }

    public function referenceYearsLabel(): string
    {
        $startYear = $this->starts_at?->year ?? $this->reference_year;
        $endYear = $this->ends_at?->year ?? $startYear;

        if (! $startYear) {
            return 'Não informado';
        }

        return (int) $startYear === (int) $endYear
            ? (string) $startYear
            : $startYear.' a '.$endYear;
    }

    public function passingScorePerPeriod(): float
    {
        return (float) $this->passing_points / max(1, $this->periods()->count());
    }
}
