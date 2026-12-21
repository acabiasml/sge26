<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\StudentAcademicHistoryYear;
use App\Models\StudentEnrollment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class FinalResultRoundingReview
{
    private const OPERATION = 'final-result-rounding-correction';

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
            } elseif ($this->matchesRecordedResult($comparison)) {
                $candidates[] = $comparison;
            } else {
                $roundingWithPriorDiscrepancy[] = $comparison;
            }
        }

        return [
            'reviewed' => $reviewed,
            'reviewed_by_school' => $reviewedBySchool,
            'candidates' => $candidates,
            'rounding_with_prior_discrepancy' => $roundingWithPriorDiscrepancy,
            'other_differences' => $otherDifferences,
            'applied' => $this->corrections()->with('auditable')->orderBy('id')->get()->map(function (AuditLog $audit): array {
                $enrollment = $audit->auditable;

                return [
                    'enrollment_id' => $audit->auditable_id,
                    'school_id' => $audit->school_id,
                    'from' => $audit->old_values['final_result_status'],
                    'to' => $audit->new_values['final_result_status'],
                    'current' => $enrollment?->final_result_status,
                    'calculated' => $enrollment ? $this->calculator->calculate($enrollment)['status'] : null,
                    'history_year_ids' => $audit->metadata['history_year_ids'],
                ];
            })->all(),
        ];
    }

    /** @param array<int, string> $verified */
    public function correct(array $verified): void
    {
        ksort($verified);

        DB::transaction(function () use ($verified): void {
            foreach ($verified as $id => $hash) {
                $enrollment = StudentEnrollment::query()->with('schoolClass.academicYear.school')->lockForUpdate()->findOrFail($id);
                $audit = $this->corrections()->where('auditable_id', $id)->where('metadata->review_sha256', $hash)->first();
                if ($audit !== null && $enrollment->final_result_status === $audit->new_values['final_result_status']) {
                    continue;
                }

                $comparison = $this->compare($enrollment);
                if ($enrollment->status !== StudentEnrollment::STATUS_ENROLLED || $comparison === null
                    || ! $comparison['closed'] || $comparison['before']['status'] === $comparison['after']['status']
                    || ! $this->matchesRecordedResult($comparison)
                    || ! hash_equals($hash, $comparison['sha256'])) {
                    throw new RuntimeException('O resultado mudou desde a consulta protegida. Nenhuma correção deste lote foi aplicada.');
                }

                $this->saveCorrection($enrollment, $comparison['after'], $hash);
            }
        });
    }

    private function corrections(): Builder
    {
        return AuditLog::query()->where('auditable_type', StudentEnrollment::class)
            ->where('metadata->operation', self::OPERATION);
    }

    private function matchesRecordedResult(array $comparison): bool
    {
        $before = $comparison['before'];
        $recordedStatus = $comparison['recorded_status'];
        if ($before['status'] === $recordedStatus) {
            return true;
        }

        // Algumas retenções antigas usaram limite zero quando o cadastro não tinha limite.
        $recorded = $comparison['recorded_details'] ?? [];
        $raw = $before['details'];
        if ($recordedStatus !== StudentEnrollment::FINAL_RETAINED_POINTS
            || $before['status'] !== StudentEnrollment::FINAL_PENDING
            || $comparison['after']['status'] !== StudentEnrollment::FINAL_APPROVED
            || ($recorded['dependency_component_limit'] ?? null) !== 0
            || ($raw['dependency_component_limit'] ?? null) !== null
            || empty($raw['failed_components'])) {
            return false;
        }

        return $this->failedPoints($recorded) === $this->failedPoints($raw);
    }

    private function failedPoints(array $details): array
    {
        $points = array_map(fn (array $component): array => [(float) $component['points'], (float) $component['passing_points']],
            $details['failed_components'] ?? []);
        sort($points);

        return $points;
    }

    private function saveCorrection(StudentEnrollment $enrollment, array $result, string $hash): void
    {
        $oldLabels = array_map('mb_strtolower', array_filter([
            $enrollment->finalResultLabel(),
            StudentEnrollment::PREVIOUS_RESULT_LABELS[$enrollment->final_result_status] ?? null,
        ]));
        $values = [
            'final_result_status' => $result['status'],
            'final_result_details' => $result['details'],
            'final_result_calculated_at' => now(),
            'final_result_calculated_by_person_id' => null,
        ];
        $previous = $enrollment->only(array_keys($values));
        $enrollment->fill($values)->saveQuietly();
        $newLabel = $enrollment->finalResultLabel();

        $historyYears = StudentAcademicHistoryYear::query()->where('source', 'system')
            ->where('student_enrollment_id', $enrollment->id)
            ->whereIn(DB::raw('lower(final_result)'), $oldLabels)->get();
        foreach ($historyYears as $historyYear) {
            $historyYear->update(['final_result' => $newLabel]);
            $historyYear->records()->whereIn(DB::raw('lower(result)'), $oldLabels)->update(['result' => $newLabel]);
        }

        AuditLog::query()->create([
            'school_id' => $enrollment->schoolClass->academicYear->school_id,
            'auditable_type' => StudentEnrollment::class,
            'auditable_id' => $enrollment->id,
            'action' => 'updated',
            'old_values' => $previous,
            'new_values' => $values,
            'metadata' => ['operation' => self::OPERATION, 'review_sha256' => $hash, 'history_year_ids' => $historyYears->modelKeys()],
        ]);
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
