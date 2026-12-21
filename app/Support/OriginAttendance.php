<?php

namespace App\Support;

use App\Models\DiaryAttendanceRecord;
use App\Models\StudentEnrollment;
use App\Models\StudentPeriodConvalidation;
use Illuminate\Support\Collection;

final class OriginAttendance
{
    public function __construct(private readonly AttendanceSummaryCalculator $calculator) {}

    /**
     * O diário da turma fornece a base, inclusive antes do ingresso. As chamadas
     * individuais continuam restritas ao vínculo ativo em cada relatório.
     *
     * @param  Collection<array-key, StudentPeriodConvalidation>  $records
     * @return Collection<int, int> Aulas da turma por registro de origem.
     */
    public function destinationLessons(StudentEnrollment $enrollment, Collection $records): Collection
    {
        $sheets = $records->filter(fn (StudentPeriodConvalidation $row): bool =>
            $row->verified_diary_attended_minutes === null
            && ($row->attendance_absences !== null || $row->attendance_justified_absences !== null)
            && (! $row->attendance_lessons || (filled($row->source_school) && ! $enrollment->reclassified_from_enrollment_id))
            && (! $enrollment->attendanceEndsAt() || $row->period->starts_at?->toDateString() <= $enrollment->attendanceEndsAt())
        );
        if ($sheets->isEmpty()) {
            return collect();
        }

        $totals = DiaryAttendanceRecord::query()
            ->where('school_class_id', $enrollment->school_class_id)
            ->whereIn('academic_period_id', $sheets->pluck('academic_period_id')->unique())
            ->whereIn('curriculum_component_id', $sheets->pluck('curriculum_component_id')->unique())
            ->when($enrollment->attendanceEndsAt(), fn ($query, $end) => $query->whereDate('class_date', '<=', $end))
            ->selectRaw('academic_period_id, curriculum_component_id, SUM(lesson_count) AS total')
            ->groupBy('academic_period_id', 'curriculum_component_id')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->academic_period_id.'-'.$row->curriculum_component_id => (int) $row->total]);

        return $sheets->toBase()->mapWithKeys(function (StudentPeriodConvalidation $row) use ($totals): array {
            $lessons = $totals->get($row->academic_period_id.'-'.$row->curriculum_component_id, 0);

            // Preserve créditos históricos com carga explícita quando não existe diário de referência.
            return $lessons || ! $row->attendance_lessons ? [$row->id => $lessons] : [];
        });
    }

    public function combine(array $diary, StudentPeriodConvalidation $origin, int $lessons, ?int $lessonMinutes = null): array
    {
        $justified = (int) $origin->attendance_justified_absences;
        $absences = (int) ($origin->attendance_absences ?? $justified);
        $total = $diary['absent'] + $absences;

        if ($total > $lessons) {
            // Não descarte faltas nem invente aulas quando os totais forem incompatíveis.
            return $this->calculator->aggregate(collect([
                $diary, $this->calculator->fromAbsencesWithoutLessons($absences, $justified),
            ])) + ['destination_lessons' => $lessons];
        }

        $attended = $lessons - $total;

        return $this->calculator->fromTotals($lessons, $attended, $diary['justified'] + $justified) + [
            'diary_attended_minutes' => $lessonMinutes > 0 ? $attended * $lessonMinutes : null,
        ];
    }
}
