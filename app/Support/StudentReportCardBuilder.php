<?php

namespace App\Support;

use App\Models\AcademicCourse;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\CurriculumComponent;
use App\Models\DiaryAssessment;
use App\Models\DiaryAttendanceJustification;
use App\Models\DiaryAttendanceRecord;
use App\Models\SchoolClassComponent;
use App\Models\StudentBehaviorGrade;
use App\Models\StudentEnrollment;
use App\Models\StudentPeriodConvalidation;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class StudentReportCardBuilder
{
    private function annualAttendance(Collection $components, Collection $credits): array
    {
        $summaries = $components->concat($credits)
            ->reject(fn (array $row) => $row['component']->isReligiousEducation())
            ->pluck('attendance');

        return $this->attendanceCalculator->aggregate($summaries);
    }

    public function __construct(
        private readonly DiaryGradeCalculator $gradeCalculator,
        private readonly AttendanceSummaryCalculator $attendanceCalculator,
        private readonly StudentEnrollmentContinuity $continuity,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(StudentEnrollment $enrollment, ?Collection $classComponentIds = null): array
    {
        $report = $this->buildEnrollment($enrollment, $classComponentIds);
        $report = $this->includePreviousEnrollments($report, $classComponentIds);

        if ($classComponentIds !== null || ! $report['courses']->contains('stage', AcademicCourse::STAGE_HIGH_SCHOOL)) {
            return $report;
        }

        $referenceYear = (int) ($report['academicYear']->reference_year
            ?: $report['academicYear']->starts_at?->year);
        $supplements = $this->technicalSupplements($enrollment, $referenceYear);

        if ($supplements->isEmpty()) {
            return $report;
        }

        $report['courses'] = $report['courses']
            ->concat($supplements->pluck('course'))
            ->unique('id')
            ->values();
        $report['annualComponents'] = $report['annualComponents']
            ->concat($supplements->flatMap(fn (array $supplement): Collection => $supplement['components']))
            ->unique(fn (array $summary): int => $summary['component']->id)
            ->values();
        $report['periodReports'] = $report['periodReports']
            ->concat($supplements->flatMap(fn (array $supplement): Collection => $supplement['periodReports']))
            ->unique(fn (array $periodReport): int => $periodReport['period']->id)
            ->sortBy(fn (array $periodReport): string => sprintf(
                '%s-%010d',
                $periodReport['period']->starts_at?->format('Y-m-d') ?? '9999-12-31',
                $periodReport['period']->position,
            ))
            ->values();
        $report['periods'] = $report['periodReports']->pluck('period')->values();
        $report['annualAttendance'] = $this->annualAttendance($report['annualComponents'], $report['attendanceCreditComponents'] ?? collect());

        return $report;
    }

    /**
     * Reúne resultados de matrículas transferidas no mesmo ano e série. A ficha
     * recebida na matrícula atual prevalece quando já informa o mesmo período.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function includePreviousEnrollments(array $report, ?Collection $classComponentIds = null): array
    {
        $previous = $this->continuity->previous(
            $report['enrollment'],
            withinClass: $classComponentIds !== null,
        );

        if ($previous->isEmpty()) {
            return $report;
        }

        foreach ($previous as $source) {
            $sourceReport = $this->buildEnrollment($source, $classComponentIds);
            foreach ($report['periodReports'] as $periodIndex => $periodReport) {
                $sourcePeriod = $sourceReport['periodReports']->first(
                    fn (array $item): bool => (int) $item['period']->position === (int) $periodReport['period']->position
                );
                if (! $sourcePeriod) {
                    continue;
                }

                $periodReport['behavior'] ??= $sourcePeriod['behavior'];

                foreach ($periodReport['components'] as $componentIndex => $componentReport) {
                    $prior = $sourcePeriod['components']->first(
                        fn (array $item): bool => $this->continuity->componentKey($item['component']) === $this->continuity->componentKey($componentReport['component'])
                    );
                    if (! $prior) {
                        continue;
                    }

                    $origin = $componentReport['convalidation'];
                    if (! ($componentReport['average']['complete'] ?? false) && ($prior['average']['complete'] ?? false)) {
                        $componentReport['average'] = $prior['average'];
                        $componentReport['assessments'] = $prior['assessments'];
                        $componentReport['convalidation'] = $prior['convalidation'];
                    }
                    $hasReceivingSchoolConvalidationAttendance = $origin
                        && ! $this->isOriginAttendanceBeforeEnrollment($origin, $componentReport['period'], $report['enrollment'])
                        && ($origin->attendance_lessons !== null
                            || $origin->attendance_absences !== null
                            || $origin->attendance_justified_absences !== null
                            || $origin->verified_diary_attended_minutes !== null);
                    $sameSchool = $source->schoolClass->academicYear->school_id === $report['academicYear']->school_id;
                    if ($sameSchool && ! $hasReceivingSchoolConvalidationAttendance) {
                        $componentReport['attendance'] = $this->attendanceCalculator->aggregate(collect([
                            $componentReport['attendance'],
                            $prior['attendance'],
                        ]));
                    }
                    $periodReport['components'][$componentIndex] = $componentReport;
                }
                $report['periodReports'][$periodIndex] = $periodReport;
            }
        }

        $report['annualComponents'] = $this->annualComponentSummary(
            $report['annualComponents']->pluck('component'),
            $report['periodReports'],
            $report['enrollment'],
        );
        $report['annualAttendance'] = $this->annualAttendance($report['annualComponents'], $report['attendanceCreditComponents'] ?? collect());

        return $report;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildEnrollment(StudentEnrollment $enrollment, ?Collection $classComponentIds = null): array
    {
        $enrollment->load([
            'student',
            'finalResultCalculatedBy',
            'schoolClass.academicYear.school.concepts',
            'schoolClass.academicYear.school.academicCriteria',
            'schoolClass.startsPeriod',
            'schoolClass.endsPeriod',
            'periodConvalidations.period',
            'periodConvalidations.component',
            'courses.components.area',
            'courses.components.course',
            'courses.startsPeriod',
            'courses.endsPeriod',
        ]);

        $schoolClass = $enrollment->schoolClass;
        $academicYear = $schoolClass->academicYear;
        $periods = $academicYear->periods()
            ->orderBy('starts_at')
            ->orderBy('position')
            ->get();
        $courses = $enrollment->courses->sortBy('name')->values();
        $components = $courses
            ->flatMap(fn ($course) => $course->components->where('active', true))
            ->filter(fn ($component) => $enrollment->attendsComponent($component))
            ->when($classComponentIds !== null, fn (Collection $components) => $components->whereIn('id', $classComponentIds))
            ->unique('id')
            ->sortBy([
                [fn (CurriculumComponent $component): string => $component->area?->name ?? 'Área não definida', 'asc'],
                [fn (CurriculumComponent $component): string => $component->name, 'asc'],
            ])
            ->values();
        $componentIds = $components->pluck('id');
        $periodIds = $periods->pluck('id');

        $assignments = SchoolClassComponent::query()
            ->with('teacher')
            ->where('school_class_id', $schoolClass->id)
            ->whereIn('curriculum_component_id', $componentIds)
            ->get()
            ->keyBy('curriculum_component_id');

        $assessments = DiaryAssessment::query()
            ->with(['results' => fn ($query) => $query->where('student_enrollment_id', $enrollment->id), 'rule'])
            ->where('school_class_id', $schoolClass->id)
            ->whereIn('curriculum_component_id', $componentIds)
            ->whereIn('academic_period_id', $periodIds)
            ->orderBy('is_recovery')
            ->orderBy('school_assessment_rule_id')
            ->orderBy('title')
            ->get();

        $attendance = DiaryAttendanceRecord::query()
            ->with(['entries' => fn ($query) => $query->where('student_enrollment_id', $enrollment->id)])
            ->where('school_class_id', $schoolClass->id)
            ->whereIn('curriculum_component_id', $componentIds)
            ->whereIn('academic_period_id', $periodIds)
            ->whereHas('entries', fn ($query) => $query->where('student_enrollment_id', $enrollment->id))
            ->when($enrollment->enrolled_at, fn ($query) => $query->whereDate('class_date', '>=', $enrollment->enrolled_at->toDateString()))
            ->when($enrollment->attendanceEndsAt(), fn ($query, $endsAt) => $query->whereDate('class_date', '<=', $endsAt))
            ->orderBy('class_date')
            ->get();

        $justifications = DiaryAttendanceJustification::query()
            ->where('student_enrollment_id', $enrollment->id)
            ->get();

        $behaviorGrades = StudentBehaviorGrade::query()
            ->where('student_enrollment_id', $enrollment->id)
            ->whereIn('academic_period_id', $periodIds)
            ->get()
            ->keyBy('academic_period_id');

        $allConvalidations = $enrollment->periodConvalidations->whereIn('academic_period_id', $periodIds);
        $convalidations = $allConvalidations
            ->whereIn('curriculum_component_id', $componentIds)
            ->keyBy(fn (StudentPeriodConvalidation $convalidation): string => $convalidation->academic_period_id.'-'.$convalidation->curriculum_component_id);

        $periodReports = $periods->map(function (AcademicPeriod $period) use ($components, $assessments, $attendance, $justifications, $enrollment, $behaviorGrades, $assignments, $convalidations, $schoolClass, $courses): array {
            $enrolledAt = $enrollment->enrolled_at?->toDateString();
            $endsAt = $enrollment->attendanceEndsAt();
            $periodWithinEnrollment = (! $enrolledAt || $period->ends_at?->toDateString() >= $enrolledAt)
                && (! $endsAt || $period->starts_at?->toDateString() <= $endsAt);
            $componentReports = $components
                ->filter(function (CurriculumComponent $component) use ($period, $schoolClass, $courses): bool {
                    $course = $courses->firstWhere('id', $component->academic_course_id);

                    return $component->isActiveInPeriod($period)
                        && $period->position >= max($schoolClass->startsPeriod?->position ?? 0, $course?->startsPeriod?->position ?? 0)
                        && $period->position <= min($schoolClass->endsPeriod?->position ?? PHP_INT_MAX, $course?->endsPeriod?->position ?? PHP_INT_MAX);
                })
                ->map(function (CurriculumComponent $component) use ($period, $assessments, $attendance, $justifications, $enrollment, $assignments, $convalidations, $periodWithinEnrollment, $endsAt): array {
                    $componentAssessments = $assessments
                        ->where('academic_period_id', $period->id)
                        ->where('curriculum_component_id', $component->id)
                        // A data das avaliações vinculadas às regras é preenchida
                        // automaticamente com o fim do bimestre. Ela não indica
                        // quando o estudante realizou a avaliação e não pode
                        // ocultar a nota de um período que ele frequentou.
                        ->filter(fn (DiaryAssessment $assessment): bool => ($periodWithinEnrollment
                            || ($enrollment->reclassified_from_enrollment_id && $enrollment->enrolled_at && $period->ends_at?->lt($enrollment->enrolled_at)))
                            && (! $endsAt || ! $assessment->assessment_date
                                || (! $assessment->is_recovery && $assessment->school_assessment_rule_id !== null)
                                || $assessment->assessment_date->toDateString() <= $endsAt))
                        ->values();
                    $average = $this->gradeCalculator->averages(collect([$enrollment]), $componentAssessments)[$enrollment->id];
                    $convalidation = $convalidations->get($period->id.'-'.$component->id);

                    if ($convalidation && $convalidation->score !== null && ! ($average['complete'] ?? false)) {
                        $average = [
                            'value' => (float) $convalidation->score,
                            'completed_assessments' => 1,
                            'total_assessments' => 1,
                            'complete' => true,
                            'source' => 'convalidated',
                        ];
                    }

                    $componentAttendance = $attendance
                        ->where('academic_period_id', $period->id)
                        ->where('curriculum_component_id', $component->id)
                        ->values();
                    $attendanceSummary = $this->attendanceCalculator->summarize($componentAttendance, $justifications, (int) $component->course?->class_hour_minutes);

                    $originAttendanceBeforeEnrollment = $this->isOriginAttendanceBeforeEnrollment($convalidation, $period, $enrollment);
                    $hasReceivingSchoolConvalidation = $convalidation && ! $originAttendanceBeforeEnrollment;
                    if ($hasReceivingSchoolConvalidation && (int) ($convalidation->attendance_lessons ?? 0) > 0) {
                        $creditedMinutes = $convalidation->verified_diary_attended_minutes;
                        if ($creditedMinutes === null) {
                            $lessonMinutes = (int) $component->course?->class_hour_minutes;
                            if ($lessonMinutes > 0) {
                                // A ficha de origem registra aulas, não minutos; usa-se a duração da hora-aula da matriz.
                                $absences = max((int) ($convalidation->attendance_absences ?? 0), (int) ($convalidation->attendance_justified_absences ?? 0));
                                $attendedLessons = max(0, (int) $convalidation->attendance_lessons - $absences);
                                $creditedMinutes = $attendedLessons * $lessonMinutes;
                            }
                        }
                        $creditedAttendance = $this->attendanceCalculator->fromTotals(
                            (int) $convalidation->attendance_lessons,
                            max(0, (int) $convalidation->attendance_lessons - (int) ($convalidation->attendance_absences ?? 0)),
                            (int) ($convalidation->attendance_justified_absences ?? 0),
                        );
                        if ($creditedMinutes !== null) {
                            $creditedAttendance['diary_attended_minutes'] = (int) $creditedMinutes;
                        }
                        $attendanceSummary = $this->attendanceCalculator->aggregate(collect([$attendanceSummary, $creditedAttendance]));
                    } elseif ($hasReceivingSchoolConvalidation && ($convalidation->attendance_absences !== null || $convalidation->attendance_justified_absences !== null)) {
                        $attendanceSummary = $this->attendanceCalculator->aggregate(collect([
                            $attendanceSummary,
                            $this->attendanceCalculator->fromAbsencesWithoutLessons(
                                $convalidation->attendance_absences,
                                $convalidation->attendance_justified_absences,
                            ),
                        ]));
                    }

                    return [
                        'period' => $period,
                        'component' => $component,
                        'assignment' => $assignments->get($component->id),
                        'assessments' => $componentAssessments,
                        'average' => $average,
                        'convalidation' => $convalidation,
                        'attendance' => $attendanceSummary,
                    ];
                })
                ->values();

            return [
                'period' => $period,
                'behavior' => $behaviorGrades->get($period->id),
                'components' => $componentReports,
            ];
        })->values();

        $annualComponents = $this->annualComponentSummary($components, $periodReports, $enrollment)
            ->filter(fn (array $summary): bool => $summary['total_periods'] > 0
                // A matriz técnica vinculada pode ter períodos em outro calendário.
                // O histórico usa o período do próprio componente para apurar o ano de conclusão.
                || ($summary['component']->course?->stage === AcademicCourse::STAGE_TECHNICAL
                    && $summary['component']->course->academic_year_id !== $academicYear->id))
            ->values();
        // Horas efetivamente cursadas em componente sem correspondência na
        // matriz de destino continuam como aproveitamento, sem criar exigência
        // curricular ou nota fictícia nessa matriz.
        $attendanceCredits = $classComponentIds === null && $enrollment->reclassified_from_enrollment_id
            ? $allConvalidations->whereNotIn('curriculum_component_id', $componentIds)
                ->filter(fn ($c) => $c->verified_diary_attended_minutes !== null && $c->attendance_lessons > 0)
                ->groupBy('curriculum_component_id')->map(function ($credits) use ($periods): array {
                    $items = $credits->map(function ($credit) use ($periods): array {
                        $attendance = $this->attendanceCalculator->fromTotals((int) $credit->attendance_lessons,
                            max(0, (int) $credit->attendance_lessons - (int) $credit->attendance_absences), (int) $credit->attendance_justified_absences)
                            + ['diary_attended_minutes' => $credit->verified_diary_attended_minutes];

                        return ['period' => $periods->firstWhere('id', $credit->academic_period_id), 'component' => $credit->component,
                            'average' => ['value' => null], 'attendance' => $attendance];
                    })->values();

                    return ['component' => $credits->first()->component, 'periods' => $items,
                        'attendance' => $this->attendanceCalculator->aggregate($items->pluck('attendance')),
                        'points' => 0, 'complete_periods' => 0, 'total_periods' => $items->count(),
                        'credited_attendance_only' => true, 'planned_workload_hours' => 0, 'score_label' => 'AP'];
                })->values() : collect();
        $annualAttendance = $this->annualAttendance($annualComponents, $attendanceCredits);

        return [
            'enrollment' => $enrollment,
            'student' => $enrollment->student,
            'schoolClass' => $schoolClass,
            'academicYear' => $academicYear,
            'courses' => $courses,
            'periods' => $periods,
            'periodReports' => $periodReports,
            'annualComponents' => $annualComponents,
            'attendanceCreditComponents' => $attendanceCredits,
            'annualAttendance' => $annualAttendance,
            'passingPoints' => (float) $academicYear->passing_points,
            'minimumAttendance' => $academicYear->minimumAttendanceForCourses($courses),
            'finalResult' => [
                'status' => $enrollment->final_result_status,
                'label' => $enrollment->finalResultLabel(),
                'details' => $enrollment->final_result_details ?? [],
                'calculated_at' => $enrollment->final_result_calculated_at,
                'calculated_by' => $enrollment->finalResultCalculatedBy,
            ],
        ];
    }

    /**
     * Localiza a matrícula técnica paralela que alimenta o itinerário do Ensino Médio.
     * Componentes plurianuais entram no boletim do ano em que seu período termina,
     * seguindo a mesma regra usada pelo histórico escolar unificado.
     *
     * @return Collection<int, array{course: AcademicCourse, components: Collection, periodReports: Collection}>
     */
    private function technicalSupplements(StudentEnrollment $enrollment, int $referenceYear): Collection
    {
        $courseIds = app(StudentTechnicalItinerary::class)->courseIdsForEnrollment($enrollment);
        if ($courseIds->isEmpty()) {
            return collect();
        }

        return StudentEnrollment::query()
            ->where('person_id', $enrollment->person_id)
            ->where('id', '!=', $enrollment->id)
            ->where('status', '!=', StudentEnrollment::STATUS_CANCELLED)
            ->whereHas('courses', fn ($query) => $query->whereIn('academic_courses.id', $courseIds)->where('stage', AcademicCourse::STAGE_TECHNICAL))
            ->with([
                'courses.components.area',
                'courses.components.course',
                'courses.components.startsPeriod',
                'courses.components.endsPeriod',
                'schoolClass.academicYear',
            ])
            ->get()
            ->filter(fn (StudentEnrollment $source): bool => $this->academicYearIncludes(
                $source->schoolClass->academicYear,
                $referenceYear,
            ))
            ->flatMap(function (StudentEnrollment $source) use ($courseIds): Collection {
                $sourceReport = $this->buildEnrollment($source);

                return $source->courses
                    ->whereIn('id', $courseIds)
                    ->map(fn (AcademicCourse $course): array => [
                        'enrollment' => $source,
                        'course' => $course,
                        'report' => $sourceReport,
                    ]);
            })
            ->groupBy(fn (array $source): string => $this->technicalProgramKey($source['course']->name))
            ->map(function (Collection $programSources) use ($referenceYear): ?array {
                $source = $programSources
                    ->sortByDesc(fn (array $item): string => sprintf(
                        '%010d-%010d',
                        $item['report']['academicYear']->starts_at?->diffInDays($item['report']['academicYear']->ends_at) ?? 0,
                        $item['enrollment']->id,
                    ))
                    ->first();

                if (! $source) {
                    return null;
                }

                $components = $source['report']['annualComponents']
                    ->filter(fn (array $summary): bool => $summary['component']->academic_course_id === $source['course']->id)
                    ->filter(fn (array $summary): bool => $this->componentCompletionYear(
                        $summary['component'],
                        $source['report']['academicYear'],
                    ) === $referenceYear)
                    ->values();
                $componentIds = $components->pluck('component.id');

                if ($componentIds->isEmpty()) {
                    return null;
                }

                return [
                    'course' => $source['course'],
                    'components' => $components,
                    'periodReports' => $source['report']['periodReports']
                        ->map(function (array $periodReport) use ($componentIds): array {
                            $periodReport['components'] = $periodReport['components']
                                ->whereIn('component.id', $componentIds)
                                ->values();

                            return $periodReport;
                        })
                        ->filter(fn (array $periodReport): bool => $periodReport['components']->isNotEmpty())
                        ->values(),
                ];
            })
            ->filter()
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

    /**
     * @param  Collection<int, CurriculumComponent>  $components
     * @param  Collection<int, array<string, mixed>>  $periodReports
     * @return Collection<int, array<string, mixed>>
     */
    private function annualComponentSummary(Collection $components, Collection $periodReports, StudentEnrollment $enrollment): Collection
    {
        $lastPeriodEnd = $periodReports->max(
            fn (array $periodReport): ?string => $periodReport['period']->ends_at?->toDateString()
        );
        $lastPeriodEnded = $lastPeriodEnd !== null && $lastPeriodEnd <= now()->toDateString();

        return $components->map(function (CurriculumComponent $component) use ($periodReports, $lastPeriodEnded, $enrollment): array {
            $periodComponentReports = $periodReports
                ->map(fn (array $periodReport) => $periodReport['components']->first(fn (array $componentReport): bool => $componentReport['component']->id === $component->id))
                ->filter()
                ->values();
            $points = $periodComponentReports->sum(fn (array $componentReport): float => (float) ($componentReport['average']['value'] ?? 0));
            $attendance = $this->attendanceCalculator->aggregate($periodComponentReports->pluck('attendance'));
            $course = $component->course;
            $lessonMinutes = (int) ($course?->class_hour_minutes ?? 0);
            $hasReceivingSchoolLessonTotal = $periodComponentReports->contains(fn (array $period): bool => ! $this->isOriginAttendanceBeforeEnrollment(
                $period['convalidation'],
                $period['period'],
                $enrollment,
            ) && ((int) ($period['convalidation']?->attendance_lessons ?? 0) > 0
                || $period['convalidation']?->verified_diary_attended_minutes !== null)
            );
            $hasAttendanceEvidence = (int) ($attendance['lessons'] ?? 0) > 0
                || (int) ($attendance['unbased_absences'] ?? 0) > 0;

            if ($lastPeriodEnded && $lessonMinutes > 0 && $hasAttendanceEvidence && ! $hasReceivingSchoolLessonTotal) {
                // Aulas previstas sem falta registrada são consideradas cursadas.
                $plannedMinutes = (int) round($component->calculatedWorkloadHours($course) * 60);
                if ($plannedMinutes > 0) {
                    $absenceMinutes = max(0, (int) ($attendance['absent'] ?? 0)) * $lessonMinutes;
                    $attendance['diary_attended_minutes'] = max(0, $plannedMinutes - $absenceMinutes);
                }
            }

            return [
                'component' => $component,
                'periods' => $periodComponentReports,
                'points' => $points,
                'complete_periods' => $periodComponentReports->filter(fn (array $componentReport): bool => (bool) ($componentReport['average']['complete'] ?? false))->count(),
                'total_periods' => $periodComponentReports->count(),
                'attendance' => $attendance,
            ];
        })->values();
    }

    private function isOriginAttendanceBeforeEnrollment(
        ?StudentPeriodConvalidation $convalidation,
        AcademicPeriod $period,
        StudentEnrollment $enrollment,
    ): bool {
        return $convalidation !== null
            && filled($convalidation->source_school)
            && ! $enrollment->reclassified_from_enrollment_id
            && $enrollment->enrolled_at !== null
            && $period->starts_at !== null
            && $period->starts_at->lt($enrollment->enrolled_at);
    }
}
