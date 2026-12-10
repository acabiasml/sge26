<?php

namespace App\Support;

use App\Models\AcademicYear;
use App\Models\CalendarDay;
use App\Models\DiaryAssessmentResult;
use App\Models\DiaryAttendanceRecord;
use App\Models\DiaryContent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class LiceuCalendarProposal
{
    private const START = '2027-01-01';

    private const END = '2027-12-31';

    private const PERIODS = [
        1 => ['2027-02-01', '2027-04-10', 54],
        2 => ['2027-04-13', '2027-06-22', 54],
        3 => ['2027-08-02', '2027-09-28', 46],
        4 => ['2027-09-30', '2027-12-06', 46],
    ];

    public function register(int $yearId, array $manifest, bool $apply, string $expectedSnapshot): array
    {
        $this->validateManifest($manifest);

        return DB::transaction(function () use ($yearId, $manifest, $apply, $expectedSnapshot): array {
            $year = AcademicYear::query()->lockForUpdate()->findOrFail($yearId);
            $school = $year->school;
            if ($year->reference_year != 2027
                || ! str_contains(Str::lower(Str::ascii($school->name)), 'liceu')
                || ! str_contains(Str::lower(Str::ascii($school->name)), 'sao francisco de assis')
                || $year->approved_at || $year->closed_at
                || $year->starts_at->year !== 2027 || $year->ends_at->year !== 2027) {
                throw new RuntimeException('O alvo deve ser um calendário em elaboração de 2027 do Liceu São Francisco de Assis.');
            }

            $periods = $year->periods()->orderBy('position')->get();
            if ($periods->count() !== $periods->unique('position')->count()
                || $periods->contains(fn ($period) => ! array_key_exists($period->position, self::PERIODS))) {
                throw new RuntimeException('O calendário tem períodos adicionais ou posições duplicadas.');
            }

            $days = $year->days()->orderBy('date')->get()->keyBy(fn (CalendarDay $day) => $day->date->toDateString());
            $current = [
                'year' => $year->getAttributes(),
                'periods' => $periods->map->getAttributes()->all(),
                'days' => $days->values()->map->getAttributes()->all(),
            ];
            $snapshot = hash('sha256', json_encode([$current, $manifest], JSON_THROW_ON_ERROR));
            $yearValues = ['starts_at' => self::START, 'ends_at' => self::END, 'minimum_school_days' => 200];
            $year->fill($yearValues);

            $pendingPeriods = collect(self::PERIODS)->map(function (array $dates, int $position) use ($year, $periods) {
                $period = $periods->firstWhere('position', $position) ?? $year->periods()->make([
                    'position' => $position,
                    'name' => ['', 'I', 'II', 'III', 'IV'][$position].' Bimestre',
                    'ignore_saturdays' => true,
                    'ignore_sundays' => true,
                ]);

                return $period->fill(['starts_at' => $dates[0], 'ends_at' => $dates[1]]);
            })->filter(fn ($period) => $period->isDirty());

            $pendingDays = collect($manifest['days'])->map(function (array $row, string $date) use ($year, $days) {
                $day = $days->get($date) ?? $year->days()->make(['date' => $date]);

                return $day->fill(['type' => $row[0], 'counts_as_school_day' => $row[1], 'title' => $row[2]]);
            })->filter(fn (CalendarDay $day) => $day->isDirty());

            $yearChanged = $year->isDirty();
            $report = [
                'mode' => $apply ? 'apply' : 'dry-run',
                'year_id' => $year->id,
                'school' => $school->name,
                'snapshot_sha256' => $snapshot,
                'year_before' => array_intersect_key($current['year'], $yearValues),
                'year_after' => $yearValues,
                'year_changes' => $yearChanged,
                'periods_before' => array_map(fn (array $period) => Arr::only($period, ['position', 'name', 'starts_at', 'ends_at']), $current['periods']),
                'period_changes' => $pendingPeriods->count(),
                'day_changes' => $pendingDays->count(),
                'customized_dates_to_review' => $pendingDays->filter(fn (CalendarDay $day) => filled($day->getOriginal('title'))
                    && ! in_array($day->getOriginal('title'), ['Férias', 'Fim de semana', 'Recesso escolar'], true))
                    ->map(fn (CalendarDay $day) => ['date' => $day->date->toDateString(), 'type_before' => $day->getOriginal('type'),
                        'title_before' => $day->getOriginal('title'), 'type_after' => $day->type, 'title_after' => $day->title])->values(),
            ];

            if (! $apply) {
                return $report;
            }
            if (! hash_equals($snapshot, $expectedSnapshot)) {
                throw new RuntimeException('O calendário ou a proposta mudou desde a simulação.');
            }
            if ($pendingPeriods->isNotEmpty() || $pendingDays->isNotEmpty() || $yearChanged) {
                $this->ensureNoDiaryEntries($year);
                $backup = 'calendar-proposal/backup-'.Str::uuid().'.json';
                $disk = Storage::disk('local');
                if (! $disk->put($backup, json_encode($current, JSON_THROW_ON_ERROR), 'private')) {
                    throw new RuntimeException('Falha ao guardar a cópia anterior do calendário.');
                }

                $year->save();
                $pendingPeriods->each->save();
                $pendingDays->each->save();
                $report['backup'] = $backup;
            }

            $report['school_days'] = $year->schoolDayCount();
            $report['calendar_days'] = $year->days()->count();
            if ($report['school_days'] !== 200 || $report['calendar_days'] !== 365) {
                throw new RuntimeException('A conferência do calendário gravado diverge da proposta.');
            }

            return $report;
        });
    }

    private function validateManifest(array $manifest): void
    {
        $dates = $manifest['days'] ?? [];
        if (count($dates) !== 365 || ! preg_match('/\A[a-f0-9]{64}\z/', $manifest['source_sha256'] ?? '')) {
            throw new RuntimeException('A proposta deve identificar o PDF e informar as 365 datas de 2027.');
        }

        $periodTotals = array_fill_keys(array_keys(self::PERIODS), 0);
        $schoolDays = 0;
        $saturdays = 0;
        for ($date = CarbonImmutable::parse(self::START); $date->toDateString() <= self::END; $date = $date->addDay()) {
            $key = $date->toDateString();
            $row = $dates[$key] ?? [];
            if (count($row) !== 3 || ! isset(CalendarDay::TYPE_LABELS[$row[0] ?? ''])
                || ! is_bool($row[1] ?? null) || (isset($row[2]) && (! is_string($row[2]) || mb_strlen($row[2]) > 255))) {
                throw new RuntimeException('Data inválida na proposta: '.$key);
            }
            if ($row[1]) {
                $schoolDays++;
                $saturdays += (int) $date->isSaturday();
                foreach (self::PERIODS as $position => [$start, $end]) {
                    if ($key >= $start && $key <= $end) {
                        $periodTotals[$position]++;
                    }
                }
            }
        }

        if ($schoolDays !== 200 || $saturdays !== 27 || $periodTotals !== array_map(fn ($period) => $period[2], self::PERIODS)) {
            throw new RuntimeException('A proposta diverge dos 200 dias letivos, 27 sábados e totais por bimestre conferidos.');
        }
    }

    private function ensureNoDiaryEntries(AcademicYear $year): void
    {
        $classIds = $year->classes()->pluck('id');
        if (DiaryAttendanceRecord::whereIn('school_class_id', $classIds)->exists()
            || DiaryContent::whereIn('school_class_id', $classIds)->exists()
            || DiaryAssessmentResult::whereHas('assessment', fn ($query) => $query->whereIn('school_class_id', $classIds))
                ->whereNotNull('score')->exists()) {
            throw new RuntimeException('O ano letivo já possui lançamentos em diários. A proposta não foi aplicada.');
        }
    }
}
