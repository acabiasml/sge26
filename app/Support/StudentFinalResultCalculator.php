<?php

namespace App\Support;

use App\Models\StudentEnrollment;

class StudentFinalResultCalculator
{
    public function __construct(private readonly StudentReportCardBuilder $reportCardBuilder) {}

    /**
     * @return array{status: string, details: array<string, mixed>}
     */
    public function calculate(StudentEnrollment $enrollment, bool $useFinalRounding = true): array
    {
        return $this->resolve($enrollment, $useFinalRounding);
    }

    public function reportCardLabel(array $report, string $issuedDate): ?string
    {
        return $this->reportCardOutcome($report, $issuedDate)['label'];
    }

    /** @return array{label: ?string, dependencies: list<string>} */
    public function reportCardOutcome(array $report, string $issuedDate): array
    {
        $result = $this->reportCardResult($report, $issuedDate);
        $status = $result['status'] ?? null;

        return [
            'label' => $status === StudentEnrollment::FINAL_PENDING
                ? 'EM APURAÇÃO'
                : (StudentEnrollment::FINAL_RESULT_LABELS[$status] ?? null),
            'dependencies' => $status === StudentEnrollment::FINAL_DEPENDENCY
                ? array_column($result['details']['failed_components'], 'name')
                : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{groups: list<array{components: list<string>, periods: list<array{period: string, completed_assessments: int, total_assessments: int}>}>, missing_attendance: bool, attendance_messages: list<string>, missing_dependency_limit: bool}
     */
    public function reportCardPendingDetails(array $report, string $issuedDate): array
    {
        $result = $this->reportCardResult($report, $issuedDate);
        if ($result === null || $result['status'] !== StudentEnrollment::FINAL_PENDING) {
            return ['groups' => [], 'missing_attendance' => false, 'attendance_messages' => [], 'missing_dependency_limit' => false];
        }

        $details = $result['details'];
        $incompleteComponents = collect($details['pending_components'] ?? []);
        $pendingGroups = $incompleteComponents->isEmpty()
            ? collect()
            : collect($report['annualComponents'])
                ->reject(fn (array $summary): bool => $summary['component']->isReligiousEducation())
                ->filter(fn (array $summary): bool => (int) ($summary['complete_periods'] ?? 0) < (int) ($summary['total_periods'] ?? 0))
                ->map(function (array $summary): array {
                    $periods = collect($summary['periods'] ?? [])
                        ->filter(fn (array $period): bool => ! ($period['average']['complete'] ?? false))
                        ->map(fn (array $period): array => [
                            'period' => $period['period']?->name ?? 'Período não identificado',
                            'completed_assessments' => (int) ($period['average']['completed_assessments'] ?? 0),
                            'total_assessments' => (int) ($period['average']['total_assessments'] ?? 0),
                        ])
                        ->values();

                    return ['component' => $summary['component']->name, 'periods' => $periods->all()];
                })
                ->filter(fn (array $summary): bool => $summary['periods'] !== [])
                ->groupBy(fn (array $summary): string => serialize($summary['periods']))
                ->map(fn ($group): array => [
                    'components' => $group->pluck('component')->values()->all(),
                    'periods' => $group->first()['periods'],
                ])
                ->values();

        return [
            'groups' => $pendingGroups->all(),
            'missing_attendance' => (bool) ($details['missing_attendance'] ?? false),
            'attendance_messages' => ! empty($details['missing_attendance']) ? $this->attendanceMessages($report) : [],
            'missing_dependency_limit' => array_key_exists('dependency_component_limit', $details)
                && $details['dependency_component_limit'] === null
                && ! empty($details['failed_components']),
        ];
    }

    /** @return list<string> */
    private function attendanceMessages(array $report): array
    {
        $entry = $report['enrollment']->enrolled_at?->format('d/m/Y');
        $checkEntry = $entry
            ? __('Confira a data de ingresso registrada (:date).', ['date' => $entry])
            : __('A data de ingresso não foi informada. Confira a matrícula.');

        $components = $report['annualComponents']->concat($report['attendanceCreditComponents'] ?? [])
            ->reject(fn (array $row): bool => $row['component']->isReligiousEducation());
        if ($components->isEmpty()) {
            return [__('Frequência anual sem cálculo. Nenhum componente da matrícula participa da frequência. Confira a matriz curricular e a turma.')];
        }

        // O total da turma está ausente ou é inferior à soma das faltas.
        $missing = $components->flatMap(fn (array $row) => $row['periods'])
            ->filter(fn (array $item): bool => array_key_exists('unbased_absences', $item['attendance']))
            ->sortBy('period.starts_at')
            ->groupBy('period.id');

        if ($missing->isEmpty()) {
            return [
                __('Frequência anual sem cálculo. Nenhuma aula com frequência registrada foi contabilizada no período da matrícula.'),
                $checkEntry.' '.__('Confira as chamadas do estudante no diário da turma.'),
            ];
        }

        $messages = [__('Frequência anual sem cálculo. O total de faltas supera o número de aulas registradas no diário da turma de destino.')];
        foreach ($missing as $items) {
            $counts = $items->map(function (array $item): string {
                $attendance = $item['attendance'];
                $origin = (int) $attendance['unbased_absences'];
                $total = (int) $attendance['absent'];
                $breakdown = $total > $origin
                    ? __(':origin da origem + :diary do diário = :total', ['origin' => $origin, 'diary' => $total - $origin, 'total' => $total])
                    : (string) $origin;

                $lessons = $attendance['destination_lessons'] ?? $attendance['lessons'];
                $base = match ($lessons) {
                    0 => __('nenhuma aula registrada'),
                    1 => __('1 aula registrada'),
                    default => __(':count aulas registradas', ['count' => $lessons]),
                };

                return $item['component']->name.' ('.$breakdown.' '.($total === 1 ? __('falta') : __('faltas')).($total === $origin ? __(' da origem') : '').', '.$base.')';
            });
            $messages[] = $items->first()['period']->name.' · '.$counts->implode(', ').'.';
        }
        $messages[] = $checkEntry.' '.__('Confira as aulas e as chamadas no diário da turma e as faltas na ficha de origem. Cada falta da origem conta uma vez.');

        return $messages;
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{label: string, by_points: bool, by_attendance: bool, failed_components: list<array<string, mixed>>, attendance_percentage: ?float, minimum_attendance_percentage: ?int}|null
     */
    public function reportCardRetentionDetails(array $report, string $issuedDate): ?array
    {
        $result = $this->reportCardResult($report, $issuedDate);
        if ($result === null) {
            return null;
        }

        $byAttendance = $result['status'] === StudentEnrollment::FINAL_RETAINED_ATTENDANCE;
        $failedComponents = array_values($result['details']['failed_components'] ?? []);
        $byPoints = $result['status'] === StudentEnrollment::FINAL_RETAINED_POINTS
            || ($byAttendance && $failedComponents !== []);
        if (! $byPoints && ! $byAttendance) {
            return null;
        }

        return [
            'label' => $byPoints && $byAttendance ? 'Nota e frequência' : ($byPoints ? 'Nota' : 'Frequência'),
            'by_points' => $byPoints,
            'by_attendance' => $byAttendance,
            'failed_components' => $failedComponents,
            'attendance_percentage' => $byAttendance ? (float) $result['details']['attendance_percentage'] : null,
            'minimum_attendance_percentage' => $byAttendance ? (int) $result['details']['minimum_attendance_percentage'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{status: string, details: array<string, mixed>}|null
     */
    private function reportCardResult(array $report, string $issuedDate): ?array
    {
        $enrollment = $report['enrollment'];
        $end = $report['academicYear']->ends_at;
        if ($enrollment->isActive() && (! $end || $issuedDate < $end->copy()->subDays(15)->toDateString())) {
            return null;
        }

        return $this->resolve($enrollment, true, $report);
    }

    private function resolve(StudentEnrollment $enrollment, bool $useFinalRounding, ?array $report = null): array
    {
        $enrollment->loadMissing('schoolClass.academicYear.school');

        if ($enrollment->status === StudentEnrollment::STATUS_NOT_RENEWED) {
            return $this->movementResult(StudentEnrollment::FINAL_NOT_RENEWED, $enrollment->notes ?: 'Matrícula não renovada no ano seguinte.');
        }

        if ($enrollment->status === StudentEnrollment::STATUS_TRANSFERRED) {
            return $this->movementResult(StudentEnrollment::FINAL_TRANSFERRED, 'Matrícula encerrada por transferência.');
        }

        if ($enrollment->status === StudentEnrollment::STATUS_RECLASSIFIED) {
            return $this->movementResult(StudentEnrollment::FINAL_RECLASSIFIED, 'Matrícula encerrada por reclassificação.');
        }

        if ($enrollment->status === StudentEnrollment::STATUS_CANCELLED) {
            return $this->movementResult(StudentEnrollment::FINAL_CANCELLED, 'Matrícula cancelada.');
        }

        $verified = $enrollment->legacy_metadata['verified_final_result'] ?? [];
        if ($enrollment->status === StudentEnrollment::STATUS_ENROLLED
            && ($verified['confirmed_by_management'] ?? false) === true
            && ($verified['status'] ?? null) === StudentEnrollment::FINAL_APPROVED
            && ($verified['enrollment_id'] ?? null) === $enrollment->id
            && ($verified['person_id'] ?? null) === $enrollment->person_id
            && ($verified['school_class_id'] ?? null) === $enrollment->school_class_id
            && ($verified['reference_year'] ?? null) === $enrollment->schoolClass->academicYear->reference_year
            && ! empty($verified['source_documents'])) {
            return ['status' => StudentEnrollment::FINAL_APPROVED, 'details' => [
                'reason' => $verified['reason'], 'basis' => 'verified_legacy_result',
                'source_documents' => $verified['source_documents'],
            ]];
        }

        return $this->calculateFromReport($report ?? $this->reportCardBuilder->build($enrollment), $useFinalRounding);
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{status: string, details: array<string, mixed>}
     */
    public function calculateFromReport(array $report, bool $useFinalRounding = true): array
    {
        $academicYear = $report['academicYear'];
        $school = $academicYear->school;
        $passingPoints = (float) $report['passingPoints'];
        $minimumAttendance = (int) $report['minimumAttendance'];
        $dependencyLimit = $school?->dependencyComponentLimitForDate($academicYear->ends_at);

        $report['annualComponents'] = $report['annualComponents']
            ->reject(fn (array $row) => $row['component']->isReligiousEducation());

        $incompleteComponents = $report['annualComponents']
            ->filter(fn (array $summary): bool => (int) ($summary['complete_periods'] ?? 0) < (int) ($summary['total_periods'] ?? 0))
            ->map(fn (array $summary): array => $this->componentSummary($summary, $passingPoints))
            ->values();

        $missingAttendance = ($report['annualAttendance']['percentage'] ?? null) === null;

        if ($incompleteComponents->isNotEmpty() || $missingAttendance) {
            return [
                'status' => StudentEnrollment::FINAL_PENDING,
                'details' => [
                    'reason' => 'Ainda há lançamentos necessários antes do fechamento anual.',
                    'pending_components' => $incompleteComponents->all(),
                    'missing_attendance' => $missingAttendance,
                    'passing_points' => $passingPoints,
                    'minimum_attendance_percentage' => $minimumAttendance,
                    'dependency_component_limit' => $dependencyLimit,
                ],
            ];
        }

        $attendancePercentage = (float) ($report['annualAttendance']['percentage'] ?? 0);
        $failedByPoints = $report['annualComponents']
            ->filter(fn (array $summary): bool => $summary['total_periods'] > 0
                && ! ComponentApprovalCriteria::evaluate($summary, $passingPoints, $useFinalRounding)['passed'])
            ->map(fn (array $summary): array => $this->componentSummary($summary, $passingPoints))
            ->values();

        if ($attendancePercentage < $minimumAttendance) {
            return [
                'status' => StudentEnrollment::FINAL_RETAINED_ATTENDANCE,
                'details' => [
                    'reason' => 'Frequência anual efetiva abaixo do mínimo definido para aprovação.',
                    'attendance_percentage' => $attendancePercentage,
                    'minimum_attendance_percentage' => $minimumAttendance,
                    'failed_components' => $failedByPoints->all(),
                    'passing_points' => $passingPoints,
                    'dependency_component_limit' => $dependencyLimit,
                ],
            ];
        }

        if ($failedByPoints->isEmpty()) {
            return [
                'status' => StudentEnrollment::FINAL_APPROVED,
                'details' => [
                    'reason' => 'Estudante alcançou o mínimo exigido para a nota final e a frequência.',
                    'attendance_percentage' => $attendancePercentage,
                    'passing_points' => $passingPoints,
                    'minimum_attendance_percentage' => $minimumAttendance,
                    'dependency_component_limit' => $dependencyLimit,
                ],
            ];
        }

        if ($failedByPoints->contains('grading_basis', 'period_points')) {
            return [
                'status' => StudentEnrollment::FINAL_RETAINED_POINTS,
                'details' => [
                    'reason' => 'Soma de pontos inferior à meta do componente técnico: 6,0 pontos por período previsto para esse componente.',
                    'attendance_percentage' => $attendancePercentage,
                    'failed_components' => $failedByPoints->all(),
                    'technical_passing_points_per_period' => ComponentApprovalCriteria::TECHNICAL_PASSING_POINTS_PER_PERIOD,
                    'passing_points' => $passingPoints,
                    'minimum_attendance_percentage' => $minimumAttendance,
                    'dependency_component_limit' => $dependencyLimit,
                ],
            ];
        }

        if ($dependencyLimit === null) {
            return [
                'status' => StudentEnrollment::FINAL_PENDING,
                'details' => [
                    'reason' => 'Cadastre o limite de componentes em dependência da escola para concluir o resultado por pontos.',
                    'attendance_percentage' => $attendancePercentage,
                    'failed_components' => $failedByPoints->all(),
                    'passing_points' => $passingPoints,
                    'minimum_attendance_percentage' => $minimumAttendance,
                    'dependency_component_limit' => null,
                ],
            ];
        }

        if ($dependencyLimit > 0 && $failedByPoints->count() <= $dependencyLimit) {
            return [
                'status' => StudentEnrollment::FINAL_DEPENDENCY,
                'details' => [
                    'reason' => 'Estudante ficou abaixo da pontuação mínima dentro do limite de dependência da escola.',
                    'attendance_percentage' => $attendancePercentage,
                    'failed_components' => $failedByPoints->all(),
                    'passing_points' => $passingPoints,
                    'minimum_attendance_percentage' => $minimumAttendance,
                    'dependency_component_limit' => $dependencyLimit,
                ],
            ];
        }

        return [
            'status' => StudentEnrollment::FINAL_RETAINED_POINTS,
            'details' => [
                'reason' => 'Estudante ficou abaixo da pontuação mínima em componentes acima do limite de dependência da escola.',
                'attendance_percentage' => $attendancePercentage,
                'failed_components' => $failedByPoints->all(),
                'passing_points' => $passingPoints,
                'minimum_attendance_percentage' => $minimumAttendance,
                'dependency_component_limit' => $dependencyLimit,
            ],
        ];
    }

    /**
     * @return array{status: string, details: array<string, mixed>}
     */
    private function movementResult(string $status, string $reason): array
    {
        return [
            'status' => $status,
            'details' => ['reason' => $reason],
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array{name: string, points: float, passing_points: float, final_average: ?float, grading_basis: string}
     */
    private function componentSummary(array $summary, float $passingPoints): array
    {
        $criteria = ComponentApprovalCriteria::evaluate($summary, $passingPoints);

        return [
            'name' => $summary['component']->name,
            'points' => round((float) ($criteria['value'] ?? 0), 2),
            'passing_points' => $criteria['target'],
            'final_average' => $criteria['final_average'],
            'grading_basis' => $criteria['basis'],
        ];
    }
}
