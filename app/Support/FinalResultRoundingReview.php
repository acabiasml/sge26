<?php

namespace App\Support;

use App\Models\StudentEnrollment;
use Illuminate\Database\Eloquent\Builder;

class FinalResultRoundingReview
{
    public function __construct(private readonly StudentFinalResultCalculator $calculator) {}

    public function inspect(): array
    {
        $reviewed = 0;
        $reviewedBySchool = [];
        $candidates = [];
        $otherDifferences = [];
        $roundingWithPriorDiscrepancy = [];

        foreach ($this->recordedResults()->lazyById(100) as $enrollment) {
            $reviewed++;
            $schoolId = $enrollment->schoolClass->academicYear->school_id;
            $reviewedBySchool[$schoolId] = ($reviewedBySchool[$schoolId] ?? 0) + 1;
            $comparison = $this->compare($enrollment);
            if ($comparison === null) {
                continue;
            }

            if ($comparison['before']['status'] === $comparison['after']['status']) {
                $otherDifferences[] = $comparison;
            } elseif ($comparison['before']['status'] !== $comparison['recorded_status']) {
                $roundingWithPriorDiscrepancy[] = $comparison;
            } else {
                $candidates[] = $comparison;
            }
        }

        return [
            'reviewed' => $reviewed,
            'reviewed_by_school' => $reviewedBySchool,
            'candidates' => $candidates,
            'rounding_with_prior_discrepancy' => $roundingWithPriorDiscrepancy,
            'other_differences' => $otherDifferences,
        ];
    }

    private function recordedResults(): Builder
    {
        return StudentEnrollment::query()->where('status', StudentEnrollment::STATUS_ENROLLED)
            ->with('schoolClass.academicYear.school')
            ->whereIn('final_result_status', [
                StudentEnrollment::FINAL_RETAINED_POINTS,
                StudentEnrollment::FINAL_DEPENDENCY,
                StudentEnrollment::FINAL_PENDING,
            ]);
    }

    private function compare(StudentEnrollment $enrollment): ?array
    {
        $after = $this->calculator->calculate($enrollment);
        if ($enrollment->final_result_status === $after['status']
            || ! in_array($after['status'], [StudentEnrollment::FINAL_APPROVED, StudentEnrollment::FINAL_DEPENDENCY], true)) {
            return null;
        }

        $before = $this->calculator->calculate($enrollment, useFinalRounding: false);
        $year = $enrollment->schoolClass->academicYear;

        $comparison = [
            'enrollment_id' => $enrollment->id,
            'school_id' => $year->school_id,
            'academic_year' => $year->reference_year,
            'closed' => $year->isClosed(),
            'recorded_status' => $enrollment->final_result_status,
            'recorded_details' => $enrollment->final_result_details,
            'before' => $before,
            'after' => $after,
        ];

        return $comparison + ['sha256' => hash('sha256', json_encode([
            $enrollment->person_id, $enrollment->school_class_id, $year->id,
            $enrollment->getRawOriginal('final_result_calculated_at'), $comparison,
        ], JSON_THROW_ON_ERROR))];
    }
}
