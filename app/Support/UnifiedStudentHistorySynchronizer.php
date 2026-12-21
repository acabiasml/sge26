<?php

namespace App\Support;

use App\Models\AcademicCourse;
use App\Models\AcademicYear;
use App\Models\CurriculumComponent;
use App\Models\Person;
use App\Models\School;
use App\Models\StudentAcademicHistory;
use App\Models\StudentEnrollment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UnifiedStudentHistorySynchronizer
{
    public function __construct(
        private readonly StudentReportCardBuilder $reportCardBuilder,
        private readonly StudentAcademicHistoryCompleteness $completeness,
    ) {}

    public function synchronize(Person $student, int $schoolId, int $personId, string $stage, ?int $technicalCourseId = null): StudentAcademicHistory
    {
        if ($stage === AcademicCourse::STAGE_TECHNICAL) {
            $eligible = app(StudentTechnicalItinerary::class)->independentCourses($student);
            $technicalCourseId ??= $eligible->count() === 1 ? $eligible->first()->id : null;
            if (! $technicalCourseId || ! $eligible->contains('id', $technicalCourseId)) {
                throw ValidationException::withMessages(['technical_course_id' => __('Selecione o curso técnico independente. Cursos usados como itinerário integram o histórico do Médio.')]);
            }
        } else {
            $technicalCourseId = null;
        }

        return DB::transaction(function () use ($student, $schoolId, $personId, $stage, $technicalCourseId): StudentAcademicHistory {
            $school = School::query()->findOrFail($schoolId);
            $stageLabel = $stage === AcademicCourse::STAGE_TECHNICAL
                ? 'Ensino Técnico Profissionalizante — '.AcademicCourse::findOrFail($technicalCourseId)->name
                : AcademicCourse::STAGE_LABELS[$stage];
            if ($technicalCourseId) {
                $legacyHistory = StudentAcademicHistory::where('person_id', $student->id)->where('is_unified', true)
                    ->where('education_stage', AcademicCourse::STAGE_TECHNICAL)->whereNull('technical_course_id')->lockForUpdate()->first();
                // Só identifica automaticamente um documento antigo quando todos os seus anos
                // e registros comprovam a mesma oferta. Lançamentos manuais ambíguos são preservados.
                if ($legacyHistory && ! $legacyHistory->years()->where('source', '!=', 'system')->exists()
                    && ! $legacyHistory->years()->whereDoesntHave('enrollment.courses', fn ($q) => $q->whereKey($technicalCourseId))->exists()
                    && ! $legacyHistory->years()->whereHas('records', fn ($q) => $q->whereNull('curriculum_component_id')
                        ->orWhereHas('curriculumComponent', fn ($q) => $q->where('academic_course_id', '!=', $technicalCourseId)))->exists()
                    && ! StudentAcademicHistory::where('person_id', $student->id)->where('is_unified', true)->where('education_stage', 'tecnico')->where('technical_course_id', $technicalCourseId)->exists()) {
                    $legacyHistory->update(['technical_course_id' => $technicalCourseId, 'title' => 'Histórico escolar - '.$stageLabel]);
                }
            }
            $history = StudentAcademicHistory::query()->firstOrCreate(
                ['person_id' => $student->id, 'is_unified' => true, 'education_stage' => $stage, 'technical_course_id' => $technicalCourseId],
                [
                    'school_id' => $school->id,
                    'created_by_person_id' => $personId,
                    'updated_by_person_id' => $personId,
                    'title' => 'Histórico escolar - '.$stageLabel,
                    'stage' => $stageLabel,
                    'legal_basis' => 'Lei Federal nº 9.394/1996 (LDB) e normas educacionais aplicáveis.',
                    'issued_place' => $this->issuedPlace($school),
                    'issued_date' => now()->toDateString(),
                    'active' => true,
                ],
            );

            $history = StudentAcademicHistory::query()->whereKey($history->id)->lockForUpdate()->firstOrFail();

            $allEnrollments = StudentEnrollment::query()
                ->where('person_id', $student->id)
                ->with([
                    'schoolClass.academicYear.school',
                    'courses.components.area',
                    'courses.components.course',
                    'courses.components.startsPeriod',
                    'courses.components.endsPeriod',
                ])
                ->get()
                ->sortBy(fn (StudentEnrollment $item) => $item->schoolClass?->academicYear?->reference_year ?? 0)
                ->values();

            $enrollments = $allEnrollments->filter(
                fn (StudentEnrollment $enrollment): bool => $enrollment->courses->contains('stage', $stage)
                    && (! $technicalCourseId || $enrollment->courses->contains('id', $technicalCourseId))
            )->values();
            $technicalSources = $stage === AcademicCourse::STAGE_HIGH_SCHOOL
                ? $this->technicalSources($allEnrollments)
                : collect();
            $technicalCourses = $allEnrollments->flatMap->courses
                ->where('stage', AcademicCourse::STAGE_TECHNICAL)
                ->when($technicalCourseId, fn ($courses) => $courses->where('id', $technicalCourseId))
                ->unique('id');
            $enrollmentIds = $enrollments->pluck('id');
            $obsoleteYears = $history->years()->where('source', 'system');
            if ($enrollmentIds->isNotEmpty()) {
                $obsoleteYears->whereNotIn('student_enrollment_id', $enrollmentIds);
            }
            $obsoleteYears->delete();
            foreach ($enrollments as $position => $enrollment) {
                $this->synchronizeEnrollment(
                    $history,
                    $enrollment,
                    $position + 1,
                    $stage,
                    $position < $enrollments->count() - 1,
                    $technicalSources,
                );
            }
            app(StudentHistoryConsolidator::class)->consolidate($history);
            $this->reorderYears($history, $stage);
            $history->components()->whereDoesntHave('records')->delete();
            $technicalLegalBasis = $technicalCourses->map->regulatoryReference()->filter()->unique()->join(' ');
            $legalBasis = $history->legal_basis;
            if ($stage === AcademicCourse::STAGE_TECHNICAL && filled($technicalLegalBasis)
                && ! str_contains((string) $legalBasis, $technicalLegalBasis)) {
                $legalBasis = collect([$legalBasis, $technicalLegalBasis])->filter()->join(' ');
            }
            $history->update([
                'updated_by_person_id' => $personId,
                'issued_place' => $this->issuedPlace($school),
                'legal_basis' => $legalBasis,
            ]);

            app(HistoryCatalogIntegrator::class)->syncHistory($history);
            app(HistoryCatalogIntegrator::class)->pruneObsoleteSystemReferences($history);

            return $history->fresh(['years.records', 'components.records.year']);
        });
    }

    public function synchronizeExisting(Person $student, int $personId, ?array $schoolIds = null): void
    {
        $histories = $student->academicHistories()
            ->when($schoolIds !== null, fn ($query) => $query->whereIn('school_id', $schoolIds))
            ->with('years')->get();
        $processed = [];
        foreach ($histories as $history) {
            $stages = $history->years->pluck('stage')
                ->map(fn ($label) => array_search($label, AcademicCourse::STAGE_LABELS, true))
                ->push(app(StudentHistoryConsolidator::class)->stage($history))
                ->filter(fn ($stage) => in_array($stage, [AcademicCourse::STAGE_ELEMENTARY, AcademicCourse::STAGE_HIGH_SCHOOL, AcademicCourse::STAGE_TECHNICAL], true))
                ->unique();
            foreach ($stages as $stage) {
                if ($stage === AcademicCourse::STAGE_TECHNICAL) {
                    foreach (app(StudentTechnicalItinerary::class)->independentCourses($student, $schoolIds) as $course) {
                        $key = 'technical:'.$course->id;
                        if (! isset($processed[$key])) {
                            $this->synchronize($student, $course->academicYear->school_id, $personId, $stage, $course->id);
                            $processed[$key] = true;
                        }
                    }

                    continue;
                }
                $key = $history->school_id.':'.$stage;
                if ($history->school_id && ! isset($processed[$key])) {
                    $this->synchronize($student, $history->school_id, $personId, $stage);
                    $processed[$key] = true;
                }
            }
        }
    }

    private function issuedPlace(School $school): string
    {
        return collect([$school->city, $school->state])
            ->filter(fn (?string $value): bool => filled($value))
            ->map(fn (string $value): string => trim($value))
            ->join('-');
    }

    /** @param Collection<int, array{enrollment: StudentEnrollment, course: AcademicCourse, report: array<string, mixed>}> $technicalSources */
    private function synchronizeEnrollment(StudentAcademicHistory $history, StudentEnrollment $enrollment, int $position, string $stage, bool $hasLaterEnrollment, Collection $technicalSources): void
    {
        $report = $this->reportCardBuilder->build($enrollment);
        $course = $history->technical_course_id ? $report['courses']->firstWhere('id', $history->technical_course_id) : $report['courses']->firstWhere('stage', $stage);
        $stageComponents = $report['annualComponents']->filter(fn (array $item): bool => $item['component']->course?->stage === $stage
            && (! $history->technical_course_id || $item['component']->academic_course_id === $history->technical_course_id))
            ->concat(($report['attendanceCreditComponents'] ?? collect())->filter(fn ($item) => $item['component']->course?->stage === $stage));
        $year = $report['academicYear'];
        $referenceYear = (int) ($year->reference_year ?: $year->starts_at?->year);
        $itineraryCourseIds = $stage === AcademicCourse::STAGE_HIGH_SCHOOL
            ? app(StudentTechnicalItinerary::class)->courseIdsForEnrollment($enrollment) : collect();
        $supplementalComponents = $stage === AcademicCourse::STAGE_HIGH_SCHOOL
            ? $this->technicalComponentsForYear($technicalSources->filter(fn ($source) => $itineraryCourseIds->contains($source['course']->id) || $source['enrollment']->id === $enrollment->id), $referenceYear)
            : collect();
        $historyComponents = $stageComponents->concat($supplementalComponents)->values();
        $school = $year->school;
        $currentActs = $course && $school->usesAutomaticLetterhead()
            ? OfficialDocumentCompliance::courseAuthorizationDetails($school, [$course], $referenceYear)['acts'] : null;
        $attendance = $report['annualAttendance'];
        $percentage = $attendance['percentage'] ?? null;
        $isTransferred = $enrollment->status === StudentEnrollment::STATUS_TRANSFERRED;
        $transferredBeforeYearEnd = $isTransferred && (
            ! $enrollment->transferred_at
            || ! $year->ends_at
            || $enrollment->transferred_at->lt($year->ends_at)
        );
        $withoutTranscription = $enrollment->status === StudentEnrollment::STATUS_RECLASSIFIED;
        $finalResult = $this->historicalResult($enrollment, $hasLaterEnrollment);
        $isInProgress = $finalResult === 'Cursando' && ! $year->isClosed();
        $yearRow = $history->years()->updateOrCreate(
            ['student_enrollment_id' => $enrollment->id],
            [
                'position' => $position,
                'source' => 'system',
                'label' => $course?->name ?: $report['schoolClass']->name,
                'year' => (string) $referenceYear,
                'stage' => AcademicCourse::STAGE_LABELS[$course?->stage] ?? 'Etapa não informada',
                'modality' => AcademicCourse::MODALITY_LABELS[$course?->modality] ?? 'Regular',
                'grade_phase' => $course?->name ?: $report['schoolClass']->name,
                'grade_number' => $this->completeness->gradeNumber($course?->name ?: $report['schoolClass']->name, $stage),
                'school_name' => $school->name,
                'school_authorization' => implode("\n", $school->letterheadTextsForStages([$stage], $currentActs)),
                'city' => $school->city,
                'state' => $school->state,
                'country' => 'Brasil',
                'transcript_mode' => $withoutTranscription ? 'no_transcription' : 'detailed',
                'final_result' => $finalResult,
                'workload_hours' => $withoutTranscription ? 0 : $historyComponents->sum(fn (array $item) => $item['planned_workload_hours'] ?? $this->historicalWorkloadHours($item['component'])),
                'school_days' => $isTransferred || $enrollment->status === StudentEnrollment::STATUS_NOT_RENEWED
                    ? $year->days()->where('counts_as_school_day', true)
                        ->when($enrollment->enrolled_at, fn ($query) => $query->whereDate('date', '>=', $enrollment->enrolled_at->toDateString()))
                        ->when($enrollment->attendanceEndsAt(), fn ($query, $endsAt) => $query->whereDate('date', '<=', $endsAt))
                        ->count()
                    : $year->schoolDayCount(),
                'attendance_label' => ! $withoutTranscription && $percentage !== null ? number_format((float) $percentage, 2, ',', '.').'%' : null,
                'minimum_attendance_percentage' => $year->minimum_attendance_percentage,
                'notes' => $enrollment->status === StudentEnrollment::STATUS_TRANSFERRED && $enrollment->transferred_at
                    ? 'Transferido em '.$enrollment->transferred_at->format('d/m/Y').'.'
                    : ($enrollment->status === StudentEnrollment::STATUS_NOT_RENEWED ? $enrollment->notes : null),
            ],
        );

        if ($withoutTranscription) {
            $yearRow->records()->delete();

            return;
        }

        $synchronizedComponentIds = collect();
        foreach ($historyComponents as $componentReport) {
            $component = $componentReport['component'];
            $technicalCourse = $component->course?->stage === AcademicCourse::STAGE_TECHNICAL ? $component->course : null;
            $moduleLabel = $technicalCourse && $stage === AcademicCourse::STAGE_TECHNICAL
                ? $this->technicalModuleLabel($component, $technicalCourse)
                : null;
            $formation = ($technicalCourse && $stage !== AcademicCourse::STAGE_TECHNICAL ? CurriculumCatalog::formationLabelForArea($component->course, $component->area) : CurriculumCatalog::formationLabelForComponent($component));
            $knowledgeArea = CurriculumCatalog::areaLabelForComponent($component->course, $component->area);
            if ($stage === AcademicCourse::STAGE_TECHNICAL) {
                $formation = 'Formação Técnica Profissional';
            }
            $historyComponent = $history->components()->whereHas('records', fn ($query) => $query
                ->where('student_academic_history_year_id', $yearRow->id)->where('curriculum_component_id', $component->id))->first();
            $historyComponent ??= $history->components()
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($component->name), 'UTF-8')])
                ->where('knowledge_area', $knowledgeArea)
                ->when($moduleLabel !== null, fn ($query) => $query->where('module_label', $moduleLabel))
                ->first();
            $historyComponent ??= $history->components()
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($component->name), 'UTF-8')])
                ->whereIn('knowledge_area', ['Itinerário Formativo', 'Educação Profissional e Tecnológica', 'Parte Complementar', 'Área não definida'])
                ->when($moduleLabel !== null, fn ($query) => $query->where('module_label', $moduleLabel))
                ->first();
            if (! $historyComponent) {
                $previousRows = $history->components()
                    ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($component->name), 'UTF-8')])
                    ->when($moduleLabel !== null, fn ($query) => $query->where('module_label', $moduleLabel))
                    ->whereHas('records', fn ($query) => $query->where('student_academic_history_year_id', $yearRow->id))
                    ->get();
                if ($previousRows->count() === 1) {
                    $historyComponent = $previousRows->first();
                }
            }
            $historyComponent ??= $history->components()->create([
                'position' => $history->components()->count() + 1,
                'formation' => $formation,
                'module_label' => $moduleLabel,
                'regulatory_reference' => $technicalCourse?->conciseRegulatoryReference(),
                'knowledge_area' => $knowledgeArea,
                'name' => $component->name,
            ]);
            $historyComponent->update([
                'name' => $component->name,
                'formation' => $formation,
                'module_label' => $moduleLabel,
                'regulatory_reference' => $technicalCourse?->conciseRegulatoryReference(),
                'knowledge_area' => $knowledgeArea,
            ]);
            if ($catalogEntry = app(MatrixHistoryCatalog::class)->syncComponent($component)) {
                $historyComponent->catalogEntries()->syncWithoutDetaching([$catalogEntry->id]);
            }
            $synchronizedComponentIds->push($historyComponent->id);
            $periodCount = max(1, (int) $componentReport['total_periods']);
            $rawScore = $componentReport['complete_periods'] > 0 ? (float) $componentReport['points'] / $periodCount : null;
            $usesLegacyScale = filled($component->legacy_source) || filled($component->legacy_metadata);
            $modulePeriod = $component->endsPeriod ?: $component->startsPeriod;
            $moduleConcluded = $stage === AcademicCourse::STAGE_TECHNICAL
                && $modulePeriod?->ends_at?->copy()->endOfDay()->isPast();
            $score = ! $transferredBeforeYearEnd && (! $isInProgress || $moduleConcluded) && $rawScore !== null
                ? (ComponentApprovalCriteria::finalAverage($componentReport) ?? round($rawScore, $usesLegacyScale ? 0 : 2, PHP_ROUND_HALF_UP))
                : null;
            $componentAttendance = $componentReport['attendance'];
            $componentPercentage = $componentAttendance['percentage'] ?? null;

            $historyComponent->records()->updateOrCreate(
                ['student_academic_history_year_id' => $yearRow->id],
                [
                    'curriculum_component_id' => $component->id,
                    'score_label' => $componentReport['score_label'] ?? ($score !== null ? number_format($score, $usesLegacyScale ? 1 : 2, ',', '.') : '-'),
                    'score_numeric' => $score,
                    'workload_hours' => $stage === AcademicCourse::STAGE_TECHNICAL && $isInProgress && ! $moduleConcluded
                        ? null
                        : ($componentReport['planned_workload_hours'] ?? $this->historicalWorkloadHours($component)),
                    'completed_workload_hours' => $stage === AcademicCourse::STAGE_TECHNICAL && $isInProgress && ! $moduleConcluded
                        ? null
                        : app(AttendanceSummaryCalculator::class)->completedWorkloadHours($componentAttendance),
                    'frequency_label' => $componentPercentage !== null ? number_format((float) $componentPercentage, 2, ',', '.').'%' : null,
                    'frequency_percentage' => $componentPercentage,
                    'absences' => $componentAttendance['absent'] ?? null,
                    'result' => $finalResult,
                ],
            );
        }

        $obsoleteRecords = $yearRow->records();
        if ($synchronizedComponentIds->isNotEmpty()) {
            $obsoleteRecords->whereNotIn('student_academic_history_component_id', $synchronizedComponentIds->unique());
        }
        $obsoleteRecords->delete();
    }

    private function technicalModuleLabel(CurriculumComponent $component, AcademicCourse $course): string
    {
        $period = $component->endsPeriod ?: $component->startsPeriod;
        $position = (int) ($period?->position ?: 1);
        $roman = match ($position) {
            1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', default => (string) $position,
        };
        $certificate = $course->moduleCertificationForPeriod($position) ?: 'Certificação intermediária';

        $periodLabel = $period?->name ?: 'Período avaliativo '.$roman;

        return $periodLabel.($certificate ? ' — '.$certificate : '');
    }

    /**
     * @param  Collection<int, StudentEnrollment>  $enrollments
     * @return Collection<int, array{enrollment: StudentEnrollment, course: AcademicCourse, report: array<string, mixed>}>
     */
    private function technicalSources(Collection $enrollments): Collection
    {
        return $enrollments->flatMap(function (StudentEnrollment $enrollment): Collection {
            $technicalCourses = $enrollment->courses
                ->where('stage', AcademicCourse::STAGE_TECHNICAL)
                ->values();

            if ($technicalCourses->isEmpty()) {
                return collect();
            }

            $report = $this->reportCardBuilder->build($enrollment);

            return $technicalCourses->map(fn (AcademicCourse $course): array => [
                'enrollment' => $enrollment,
                'course' => $course,
                'report' => $report,
            ]);
        })->values();
    }

    /**
     * A matrícula técnica pode usar um calendário plurianual diferente do calendário
     * da formação geral. Cada componente é lançado na série regular do ano em que o
     * período avaliativo termina, evitando repetir a mesma carga horária em dois anos.
     *
     * @param  Collection<int, array{enrollment: StudentEnrollment, course: AcademicCourse, report: array<string, mixed>}>  $sources
     * @return Collection<int, array<string, mixed>>
     */
    private function technicalComponentsForYear(Collection $sources, int $referenceYear): Collection
    {
        return $sources
            ->filter(fn (array $source): bool => $this->academicYearIncludes($source['report']['academicYear'], $referenceYear))
            ->groupBy(fn (array $source): string => $this->technicalProgramKey($source['course']->name))
            ->flatMap(function (Collection $programSources) use ($referenceYear): Collection {
                $source = $programSources
                    ->sortByDesc(fn (array $item): string => sprintf(
                        '%010d-%010d',
                        $item['report']['academicYear']->starts_at?->diffInDays($item['report']['academicYear']->ends_at) ?? 0,
                        $item['enrollment']->id,
                    ))
                    ->first();

                if (! $source) {
                    return collect();
                }

                $courseId = $source['course']->id;

                return $source['report']['annualComponents']
                    ->filter(fn (array $item): bool => $item['component']->academic_course_id === $courseId)
                    ->filter(fn (array $item): bool => $this->componentCompletionYear($item['component'], $source['report']['academicYear']) === $referenceYear)
                    ->values();
            })
            ->values();
    }

    private function academicYearIncludes(AcademicYear $academicYear, int $year): bool
    {
        $startsIn = (int) ($academicYear->starts_at?->year ?? $academicYear->reference_year);
        $endsIn = (int) ($academicYear->ends_at?->year ?? $startsIn);

        return $year >= $startsIn && $year <= $endsIn;
    }

    private function componentCompletionYear(CurriculumComponent $component, AcademicYear $academicYear): int
    {
        $component->loadMissing('startsPeriod', 'endsPeriod');

        return (int) (
            $component->endsPeriod?->ends_at?->year
            ?? $component->startsPeriod?->ends_at?->year
            ?? $academicYear->ends_at?->year
            ?? $academicYear->reference_year
        );
    }

    private function technicalProgramKey(string $name): string
    {
        $normalized = Str::lower(Str::ascii(trim($name)));
        $normalized = (string) preg_replace('/^curso\s+/', '', $normalized);

        return (string) preg_replace('/\s+/', ' ', $normalized);
    }

    private function reorderYears(StudentAcademicHistory $history, string $stage): void
    {
        $history->years()
            ->get()
            ->sortBy(fn ($year): string => sprintf(
                '%02d-%010s-%010d',
                $this->completeness->gradeNumber((string) ($year->grade_phase ?: $year->label), $stage) ?? 99,
                $year->year ?: '9999',
                $year->id,
            ))
            ->values()
            ->each(fn ($year, int $position) => $year->update(['position' => $position + 1]));
    }

    private function historicalResult(StudentEnrollment $enrollment, bool $hasLaterEnrollment): string
    {
        if ($enrollment->status === StudentEnrollment::STATUS_RECLASSIFIED) {
            return StudentEnrollment::FINAL_RESULT_LABELS[StudentEnrollment::FINAL_RECLASSIFIED];
        }

        if ($enrollment->status === StudentEnrollment::STATUS_TRANSFERRED) {
            return StudentEnrollment::FINAL_RESULT_LABELS[StudentEnrollment::FINAL_TRANSFERRED];
        }

        if (filled($enrollment->final_result_status) && $enrollment->final_result_status !== StudentEnrollment::FINAL_PENDING) {
            return $enrollment->finalResultLabel();
        }

        if ($hasLaterEnrollment) {
            return StudentEnrollment::FINAL_RESULT_LABELS[StudentEnrollment::FINAL_APPROVED];
        }

        return $enrollment->finalResultLabel();
    }

    private function historicalWorkloadHours(CurriculumComponent $component): float
    {
        return $component->calculatedWorkloadHours();
    }
}
