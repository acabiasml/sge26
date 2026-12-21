<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class StudentEnrollment extends Model
{
    use Auditable, HasFactory;

    public const STATUS_ENROLLED = 'matriculado';

    public const STATUS_TRANSFERRED = 'transferido';

    public const STATUS_RECLASSIFIED = 'reclassificado';

    public const STATUS_CANCELLED = 'cancelado';

    public const STATUS_NOT_RENEWED = 'nao_renovado';

    public const TYPE_REGULAR = 'regular';

    public const TYPE_LISTENER = 'ouvinte';

    public const FINAL_PENDING = 'pendente';

    public const FINAL_APPROVED = 'aprovado';

    public const FINAL_DEPENDENCY = 'dependencia';

    public const FINAL_RETAINED_POINTS = 'retido_por_pontos';

    public const FINAL_RETAINED_ATTENDANCE = 'retido_por_frequencia';

    public const FINAL_TRANSFERRED = 'transferido';

    public const FINAL_RECLASSIFIED = 'reclassificado';

    public const FINAL_CANCELLED = 'cancelado';

    public const FINAL_NOT_RENEWED = 'nao_renovado';

    public const STATUS_LABELS = [
        self::STATUS_ENROLLED => 'Matriculado',
        self::STATUS_TRANSFERRED => 'Transferido',
        self::STATUS_RECLASSIFIED => 'Reclassificado',
        self::STATUS_CANCELLED => 'Matrícula cancelada',
        self::STATUS_NOT_RENEWED => 'Matrícula não renovada',
    ];

    public const TYPE_LABELS = [
        self::TYPE_REGULAR => 'Regular',
        self::TYPE_LISTENER => 'Ouvinte',
    ];

    public const FINAL_RESULT_LABELS = [
        self::FINAL_PENDING => 'Em apuração',
        self::FINAL_APPROVED => 'Aprovado',
        self::FINAL_DEPENDENCY => 'Aprovado com progressão parcial',
        self::FINAL_RETAINED_POINTS => 'Reprovado por rendimento insuficiente',
        self::FINAL_RETAINED_ATTENDANCE => 'Reprovado por frequência insuficiente',
        self::FINAL_TRANSFERRED => 'Transferido',
        self::FINAL_RECLASSIFIED => 'Reclassificado',
        self::FINAL_CANCELLED => self::STATUS_LABELS[self::STATUS_CANCELLED],
        self::FINAL_NOT_RENEWED => self::STATUS_LABELS[self::STATUS_NOT_RENEWED],
    ];

    public const MISSING_PROGRESSION_LIMIT = 'Informe o limite de componentes curriculares para progressão parcial previsto no regimento escolar.';

    public const WITHIN_PROGRESSION_LIMIT = 'O número de componentes com rendimento insuficiente está dentro do limite para progressão parcial.';

    public const ABOVE_PROGRESSION_LIMIT = 'O número de componentes com rendimento insuficiente excede o limite para progressão parcial.';

    public const INSUFFICIENT_TECHNICAL_SCORE = 'O componente técnico exige no mínimo 6,0 pontos por período previsto na soma anual.';

    // Nomes anteriores presentes nos históricos gerados pelo sistema.
    public const PREVIOUS_RESULT_LABELS = [
        self::FINAL_PENDING => 'Pendente',
        self::FINAL_CANCELLED => 'Cancelado',
        self::FINAL_NOT_RENEWED => 'Não renovada',
        self::FINAL_DEPENDENCY => 'Em dependência',
        self::FINAL_RETAINED_POINTS => 'Retido por pontos',
        self::FINAL_RETAINED_ATTENDANCE => 'Retido por frequência',
    ];

    protected $fillable = [
        'religious_education',
        'school_class_id',
        'person_id',
        'enrolled_by_person_id',
        'transferred_by_person_id',
        'cancelled_by_person_id',
        'reclassified_from_enrollment_id',
        'reclassification_registration_id',
        'reclassified_by_person_id',
        'enrolled_at',
        'transferred_at',
        'cancelled_at',
        'reclassified_at',
        'status',
        'type',
        'final_result_status',
        'final_result_details',
        'final_result_calculated_at',
        'final_result_calculated_by_person_id',
        'notes',
        'legacy_source',
        'legacy_id',
        'legacy_metadata',
    ];

    protected function casts(): array
    {
        return [
            'religious_education' => 'boolean',
            'technical_itinerary_course_id' => 'integer',
            'enrolled_at' => 'date',
            'transferred_at' => 'date',
            'cancelled_at' => 'date',
            'reclassified_at' => 'date',
            'final_result_details' => 'array',
            'final_result_calculated_at' => 'datetime',
            'legacy_metadata' => 'array',
        ];
    }

    public function attendanceEndsAt(): ?string
    {
        $reclassificationEnd = $this->status === self::STATUS_RECLASSIFIED && $this->reclassified_at
            ? $this->reclassified_at->copy()->subDay()->toDateString() : null;
        $transferEnd = $this->transferred_at?->toDateString();
        if ($reclassificationEnd && $transferEnd && $transferEnd > $reclassificationEnd) {
            $transferEnd = $reclassificationEnd;
        }
        $dates = array_filter([
            $transferEnd,
            $this->cancelled_at?->toDateString(),
            $reclassificationEnd,
            $this->status !== self::STATUS_ENROLLED && $this->status !== self::STATUS_RECLASSIFIED && ! $this->reclassified_from_enrollment_id
                && ! $this->transferred_at && ! $this->cancelled_at
                ? $this->reclassified_at?->toDateString() : null,
            $this->status === self::STATUS_NOT_RENEWED
                ? ($this->legacy_metadata['non_renewal']['attendance_ends_at'] ?? null) : null,
        ]);

        return $dates === [] ? null : min($dates);
    }

    public function exitDate(): ?CarbonInterface
    {
        if ($this->transferred_at) {
            return $this->transferred_at;
        }

        $academicYear = $this->schoolClass?->academicYear;
        if ($this->final_result_status !== self::FINAL_APPROVED || ! $academicYear?->isClosed()) {
            return null;
        }

        $lastSchoolDay = $academicYear->days()
            ->where('counts_as_school_day', true)
            ->when($this->enrolled_at, fn ($query) => $query->whereDate('date', '>=', $this->enrolled_at->toDateString()))
            ->whereDate('date', '<=', $academicYear->ends_at->toDateString())
            ->max('date');

        return $lastSchoolDay ? Carbon::parse($lastSchoolDay) : null;
    }

    public function includesAttendanceDate(?CarbonInterface $date): bool
    {
        if (! $date) {
            return false;
        }

        $classDate = $date->toDateString();
        $endsAt = $this->attendanceEndsAt();

        return (! $this->enrolled_at || $classDate >= $this->enrolled_at->toDateString())
            && (! $endsAt || $classDate <= $endsAt);
    }

    public function overlapsPeriod(AcademicPeriod $period): bool
    {
        $end = $this->attendanceEndsAt();

        return (! $this->enrolled_at || $period->ends_at?->toDateString() >= $this->enrolled_at->toDateString())
            && (! $end || $period->starts_at?->toDateString() <= $end);
    }

    public function includesAssessment(DiaryAssessment $assessment, ?AcademicPeriod $period = null): bool
    {
        $period ??= $assessment->period;
        if ($period && ! $this->overlapsPeriod($period)) {
            // A reclassificação pode trazer notas já reconhecidas de períodos anteriores.
            return $this->reclassified_from_enrollment_id && $this->enrolled_at && $period->ends_at?->lt($this->enrolled_at);
        }

        // Avaliações da regra usam a data automática de fim do período, não a data da prova.
        return ! $assessment->assessment_date
            || (! $assessment->is_recovery && $assessment->school_assessment_rule_id !== null)
            || $this->includesAttendanceDate($assessment->assessment_date);
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'person_id');
    }

    public function enrolledBy(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'enrolled_by_person_id');
    }

    public function transferredBy(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'transferred_by_person_id');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'cancelled_by_person_id');
    }

    public function reclassifiedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reclassified_from_enrollment_id');
    }

    public function reclassificationRegistration(): BelongsTo
    {
        return $this->belongsTo(CredentialRegistration::class, 'reclassification_registration_id');
    }

    public function reclassifiedBy(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'reclassified_by_person_id');
    }

    public function finalResultCalculatedBy(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'final_result_calculated_by_person_id');
    }

    public function courses(): BelongsToMany
    {
        return $this->belongsToMany(AcademicCourse::class, 'academic_course_student_enrollment')->withPivot('technical_offer_form')->withTimestamps();
    }

    public function assessmentResults(): HasMany
    {
        return $this->hasMany(DiaryAssessmentResult::class);
    }

    public function attendanceEntries(): HasMany
    {
        return $this->hasMany(DiaryAttendanceEntry::class);
    }

    public function attendanceJustifications(): HasMany
    {
        return $this->hasMany(DiaryAttendanceJustification::class);
    }

    public function behaviorGrades(): HasMany
    {
        return $this->hasMany(StudentBehaviorGrade::class);
    }

    public function periodConvalidations(): HasMany
    {
        return $this->hasMany(StudentPeriodConvalidation::class);
    }

    public function statusLabel(): string
    {
        if ($this->isActive() && $this->academicYearIsClosed()) {
            return 'Encerrada';
        }

        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function typeLabel(): string
    {
        return self::TYPE_LABELS[$this->type] ?? $this->type;
    }

    public function offersReligiousEducation(): bool
    {
        return $this->courses->contains(fn ($course) => $course->components
            ->contains(fn ($component) => $component->active && $component->isReligiousEducation()));
    }

    public function attendsComponent(CurriculumComponent $component): bool
    {
        return $this->religious_education !== false || ! $component->isReligiousEducation();
    }

    public static function resultReason(?string $reason): ?string
    {
        // Apenas as mensagens padronizadas já gravadas pelo sistema.
        return match ($reason) {
            'Cadastre o limite de componentes em dependência da escola para concluir o resultado por pontos.' => self::MISSING_PROGRESSION_LIMIT,
            'Estudante ficou abaixo da pontuação mínima dentro do limite de dependência da escola.' => self::WITHIN_PROGRESSION_LIMIT,
            'Estudante ficou abaixo da pontuação mínima em componentes acima do limite de dependência da escola.' => self::ABOVE_PROGRESSION_LIMIT,
            'Soma de pontos inferior à meta do componente técnico: 6,0 pontos por período previsto para esse componente.' => self::INSUFFICIENT_TECHNICAL_SCORE,
            default => $reason,
        };
    }

    public function finalResultLabel(): string
    {
        if (in_array($this->final_result_status, [null, self::FINAL_PENDING], true)) {
            if ($this->isActive() && ! $this->academicYearIsClosed()) {
                return 'Cursando';
            }

            if (! $this->isActive() && isset(self::STATUS_LABELS[$this->status])) {
                return $this->statusLabel();
            }
        }

        return self::FINAL_RESULT_LABELS[$this->final_result_status] ?? self::FINAL_RESULT_LABELS[self::FINAL_PENDING];
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ENROLLED;
    }

    private function academicYearIsClosed(): bool
    {
        if (! $this->school_class_id && ! $this->relationLoaded('schoolClass')) {
            return false;
        }

        return $this->schoolClass?->academicYear?->isClosed() ?? false;
    }
}
