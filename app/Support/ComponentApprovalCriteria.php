<?php

namespace App\Support;

use App\Models\AcademicCourse;
use App\Models\CurriculumComponent;
use App\Models\DiaryAssessment;

final class ComponentApprovalCriteria
{
    public const TECHNICAL_PASSING_POINTS_PER_PERIOD = 6.0;

    public static function finalAverage(array $summary): ?float
    {
        $periodCount = (int) ($summary['total_periods'] ?? 0);
        if ($periodCount === 0 || (int) ($summary['complete_periods'] ?? 0) < $periodCount) {
            return null;
        }

        return DiaryGradeCalculator::roundToNearestHalf((float) $summary['points'] / $periodCount);
    }

    public static function evaluate(array $summary, float $annualPassingPoints, bool $useFinalRounding = true): array
    {
        $technical = $summary['component']->course?->stage === AcademicCourse::STAGE_TECHNICAL;
        $values = collect($summary['periods'] ?? [])->pluck('average.value')->filter(fn ($value) => $value !== null);
        $value = $technical && $values->isEmpty() ? null : (float) ($summary['points'] ?? 0);
        $periodCount = max(1, (int) ($summary['total_periods'] ?? $values->count()));
        $target = $technical ? self::TECHNICAL_PASSING_POINTS_PER_PERIOD * $periodCount : $annualPassingPoints;
        $finalAverage = self::finalAverage($summary);
        // A média arredondada pode atingir a meta sem retirar pontos já conquistados.
        $approvalPoints = $useFinalRounding && $finalAverage !== null
            ? max($value, $finalAverage * $periodCount)
            : $value;
        $passed = $value !== null && $approvalPoints >= $target;

        return ['basis' => $technical ? 'period_points' : 'annual_points', 'value' => $value, 'target' => $target,
            'final_average' => $finalAverage, 'missing' => $passed ? 0 : max(0, round($target - ($value ?? 0), 2)), 'passed' => $passed];
    }

    public static function forOverview(array $summary, float $annualPassingPoints, string $today): array
    {
        $periods = $summary['periods']->keyBy('period.id');
        $ended = $periods->filter(fn (array $item): bool => $item['period']->ends_at !== null
            && $item['period']->ends_at->toDateString() < $today);
        $complete = $ended->filter(fn (array $item): bool => self::hasCompletePeriodGrade($item, $summary['component']));
        $provisional = $periods->diffKeys($ended)->whereNotNull('average.value');
        $counted = $complete->union($provisional);
        // O último período pode ter todas as notas antes do encerramento no calendário.
        $graded = $complete->count() + $provisional->filter(
            fn (array $item): bool => self::hasCompletePeriodGrade($item, $summary['component'])
        )->count();
        $criteria = self::evaluate(array_replace($summary, [
            'periods' => $counted,
            'points' => round($counted->sum('average.value'), 2),
            'complete_periods' => $graded,
        ]), $annualPassingPoints);

        return [
            'ended_periods' => $ended,
            'provisional_periods' => $provisional,
            'counted_periods' => $counted,
            'value' => $counted->isEmpty() ? null : $criteria['value'],
            'target' => $criteria['target'],
            'final_average' => $criteria['final_average'],
            'missing' => $criteria['missing'],
            'complete_periods' => $complete->count(),
            'status' => match (true) {
                $complete->count() < $ended->count() => 'Notas pendentes',
                $complete->isEmpty() || $complete->count() < $summary['total_periods'] => 'Em andamento',
                $criteria['passed'] => 'Rendimento suficiente',
                default => 'Rendimento insuficiente',
            },
        ];
    }

    public static function hasCompletePeriodGrade(array $item, CurriculumComponent $component): bool
    {
        return $item['average']['value'] !== null
            && ($item['average']['complete'] || self::hasImportedPeriodAverage($item, $component));
    }

    private static function hasImportedPeriodAverage(array $item, CurriculumComponent $component): bool
    {
        if (($item['average']['completed_assessments'] ?? 0) !== 1) {
            return false;
        }

        $period = $item['period'];

        return collect($item['assessments'] ?? [])->contains(function (DiaryAssessment $assessment) use ($component, $period): bool {
            if ($assessment->is_recovery || $assessment->results->whereNotNull('score')->isEmpty()) {
                return false;
            }

            // The legacy importer stores the whole period average in one assessment.
            return ($assessment->legacy_metadata['source'] ?? null) === 'medias'
                || ($assessment->legacy_source !== null
                    && $assessment->legacy_source === $component->legacy_source
                    && $assessment->legacy_source === $period->legacy_source
                    && (int) $component->legacy_id > 0
                    && (int) $period->legacy_id > 0
                    && (int) $assessment->legacy_id === (int) $component->legacy_id * 100000 + (int) $period->legacy_id);
        });
    }
}
