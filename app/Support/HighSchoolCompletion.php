<?php

namespace App\Support;

use App\Models\AcademicCourse;
use App\Models\StudentEnrollment;

final class HighSchoolCompletion
{
    public function course(StudentEnrollment $enrollment): ?AcademicCourse
    {
        if ($enrollment->final_result_status !== StudentEnrollment::FINAL_APPROVED
            || ! $enrollment->schoolClass->academicYear->isClosed()
            || in_array($enrollment->status, [StudentEnrollment::STATUS_CANCELLED, StudentEnrollment::STATUS_TRANSFERRED, StudentEnrollment::STATUS_RECLASSIFIED], true)) {
            return null;
        }
        $enrollment->loadMissing('courses');

        return $enrollment->courses->first(fn (AcademicCourse $course) => $course->stage === AcademicCourse::STAGE_HIGH_SCHOOL
            && app(StudentAcademicHistoryCompleteness::class)->gradeNumber($course->name, $course->stage) === 3);
    }

    /**
     * Conferência para o diploma de Móveis desta turma do Liceu.
     * Não fecha o ano, não grava resultado e não substitui um histórico existente.
     */
    public function furnitureClassReview(StudentEnrollment $technical, AcademicCourse $course, string $today): ?array
    {
        $school = $course->academicYear->school;
        if (! $technical->isActive() || $technical->schoolClass->name !== '2025-2026'
            || $school->name !== LegacyLiceuItineraryLinks::SCHOOL_NAME
            || $course->name !== 'Técnico em Móveis' || $course->stage !== AcademicCourse::STAGE_TECHNICAL
            || $technical->schoolClass->academic_year_id !== $course->academic_year_id) {
            return null;
        }

        $matches = StudentEnrollment::where('person_id', $technical->person_id)
            ->where('status', StudentEnrollment::STATUS_ENROLLED)->where('type', StudentEnrollment::TYPE_REGULAR)
            ->whereHas('schoolClass.academicYear', fn ($q) => $q->where('school_id', $school->id)->where('reference_year', 2026))
            ->whereHas('courses', fn ($q) => $q->where('stage', AcademicCourse::STAGE_HIGH_SCHOOL))
            ->with('courses', 'schoolClass.academicYear.periods')->get()
            ->filter(fn ($e) => $e->courses->contains(fn ($c) => $c->stage === AcademicCourse::STAGE_HIGH_SCHOOL
                && $c->academic_year_id === $e->schoolClass->academic_year_id
                && app(StudentAcademicHistoryCompleteness::class)->gradeNumber($c->name, $c->stage) === 3));
        if ($matches->count() !== 1) {
            return ['date' => null, 'reason' => $matches->isEmpty()
                ? 'Conferir a conclusão do Ensino Médio no histórico ou na escola de origem.'
                : 'Conferir matrículas simultâneas no 3º ano.'];
        }

        $enrollment = $matches->sole();
        $year = $enrollment->schoolClass->academicYear;
        $last = $year->periods->sortByDesc('position')->first();
        $end = $last?->ends_at;
        $date = $end?->copy()->subDays(15);
        if (! $date || $date->toDateString() > $today || ! $enrollment->includesAttendanceDate($date)
            || ! in_array($enrollment->final_result_status, [null, StudentEnrollment::FINAL_PENDING, StudentEnrollment::FINAL_APPROVED], true)
            || ($year->isClosed() && $enrollment->final_result_status !== StudentEnrollment::FINAL_APPROVED)) {
            return ['date' => null, 'reason' => 'Conferir período, vínculo e resultado do 3º ano.'];
        }

        $report = app(StudentReportCardBuilder::class)->build($enrollment);
        $result = app(StudentFinalResultCalculator::class)->calculateFromReport($report);
        $hasThirdYear = $report['annualComponents']->contains(fn ($row) => $row['total_periods'] > 0
            && ! $row['component']->isReligiousEducation() && $row['component']->course?->stage === AcademicCourse::STAGE_HIGH_SCHOOL);
        $approved = $hasThirdYear && $result['status'] === StudentEnrollment::FINAL_APPROVED;

        return [
            'date' => $approved ? $date->toDateString() : null,
            'period_end' => $end->toDateString(),
            'reason' => $approved ? null : 'Conferir aprovação plena no 3º ano. '.($result['details']['reason'] ?? ''),
            'passing_points' => $report['passingPoints'],
            'minimum_attendance' => $report['minimumAttendance'],
        ];
    }
}
