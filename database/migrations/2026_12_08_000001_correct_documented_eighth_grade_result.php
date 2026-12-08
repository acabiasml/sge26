<?php

use App\Models\AuditLog;
use App\Models\StudentAcademicHistoryYear;
use App\Models\StudentEnrollment;
use App\Support\StudentFinalResultCalculator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $enrollment = StudentEnrollment::query()->whereKey(289)->where('person_id', 707)
                ->where('school_class_id', 25)->with('schoolClass.academicYear')->lockForUpdate()->first();
            if (! $enrollment || $enrollment->final_result_status === StudentEnrollment::FINAL_APPROVED) {
                return;
            }

            $year = $enrollment->schoolClass->academicYear;
            $failed = $enrollment->final_result_details['failed_components'] ?? [];
            if ((int) $year->reference_year !== 2025 || $enrollment->final_result_status !== StudentEnrollment::FINAL_RETAINED_POINTS
                || count($failed) !== 1 || (float) ($failed[0]['points'] ?? 0) !== 23.5
                || (float) ($failed[0]['passing_points'] ?? 0) !== 24.0) {
                throw new RuntimeException('O resultado anterior da matrícula mudou desde a conferência da ficha individual.');
            }

            $result = app(StudentFinalResultCalculator::class)->calculate($enrollment);
            if ($result['status'] !== StudentEnrollment::FINAL_APPROVED) {
                throw new RuntimeException('O resultado recalculado diverge da aprovação documentada na ficha individual.');
            }

            $oldLabel = $enrollment->finalResultLabel();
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
                ->whereRaw('lower(final_result) = ?', [mb_strtolower($oldLabel)])->get();
            foreach ($historyYears as $historyYear) {
                $historyYear->update(['final_result' => $newLabel]);
                $historyYear->records()->whereRaw('lower(result) = ?', [mb_strtolower($oldLabel)])->update(['result' => $newLabel]);
            }

            AuditLog::query()->create([
                'school_id' => $year->school_id,
                'auditable_type' => StudentEnrollment::class,
                'auditable_id' => $enrollment->id,
                'action' => 'updated',
                'old_values' => $previous,
                'new_values' => $values,
                'metadata' => ['source' => 'Ficha individual assinada do 8º ano de 2025, emitida em 23/02/2026.'],
            ]);
        });
    }

    public function down(): void
    {
        // Preserva o resultado documentado e sua trilha de auditoria.
    }
};
