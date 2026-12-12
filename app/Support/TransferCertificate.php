<?php

namespace App\Support;

use App\Models\AcademicCourse;
use App\Models\StudentEnrollment;
use Carbon\CarbonInterface;

final class TransferCertificate
{
    public function __construct(
        private readonly StudentAcademicHistoryCompleteness $grades,
        private readonly StudentReportCardBuilder $reports,
        private readonly StudentFinalResultCalculator $results,
    ) {}

    public function nextGrade(StudentEnrollment $enrollment, CarbonInterface $issuedAt): ?string
    {
        $class = $enrollment->schoolClass;
        $end = $class->academicYear->ends_at;
        $date = $issuedAt->copy()->setTimezone('America/Cuiaba')->toDateString();
        if (! $end || $date <= $end->copy()->subDays(30)->toDateString() || $date >= $end->toDateString()
            || ! in_array($enrollment->status, [StudentEnrollment::STATUS_ENROLLED, StudentEnrollment::STATUS_TRANSFERRED], true)) {
            return null;
        }

        $courses = $enrollment->courses->whereIn('stage', [AcademicCourse::STAGE_ELEMENTARY, AcademicCourse::STAGE_HIGH_SCHOOL]);
        if ($courses->count() !== 1) {
            return null;
        }

        $course = $courses->first();
        $grade = $this->grades->gradeNumber($course->name, $course->stage)
            ?? $this->grades->gradeNumber($class->name, $course->stage);
        if (! $grade || ($course->stage === AcademicCourse::STAGE_HIGH_SCHOOL && $grade === 3)) {
            return null;
        }

        // A transferência encerra o vínculo, mas não substitui a análise das notas e da frequência.
        $report = $this->academicReport($enrollment);
        if (! $report['annualComponents']->contains(fn (array $item): bool => $item['component']->academic_course_id === $course->id)
            || $this->results->calculateFromReport($report)['status'] !== StudentEnrollment::FINAL_APPROVED) {
            return null;
        }

        return $grade === 9 ? '1º ano do Ensino Médio' : ($grade + 1).'º ano do '.$course->stageLabel();
    }

    /** @return array<string, mixed> */
    public function academicReport(StudentEnrollment $enrollment): array
    {
        $report = $this->reports->build($enrollment);
        // Filtre apenas as notas do atestado, preservando a frequência anual da matrícula.
        // Como no panorama, uma média bimestral importada já representa o período inteiro.
        $report['annualComponents'] = $report['annualComponents']->map(function (array $summary): array {
            $summary['complete_periods'] = $summary['periods']->filter(
                fn (array $item): bool => ComponentApprovalCriteria::hasCompletePeriodGrade($item, $summary['component'])
            )->count();

            return $summary;
        })->filter(fn (array $summary): bool => $summary['total_periods'] > 0
            && $summary['complete_periods'] === $summary['total_periods'])->values();

        return $report;
    }
}
