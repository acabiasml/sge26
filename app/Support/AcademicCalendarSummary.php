<?php

namespace App\Support;

use App\Models\AcademicYear;
use App\Models\CalendarDay;
use Carbon\Carbon;
use Illuminate\Support\Str;

class AcademicCalendarSummary
{
    public static function forYear(AcademicYear $year): array
    {
        $days = $year->days->sortBy('date');
        $schoolDays = $days->where('counts_as_school_day', true);
        $groups = [
            'periods' => ['label' => __('Períodos avaliativos'), 'items' => []],
            'holidays' => ['label' => __('Feriados'), 'items' => []],
            'bridges' => ['label' => __('Emendas'), 'items' => []],
            'recesses' => ['label' => __('Recessos'), 'items' => []],
            'memories' => ['label' => __('Memória institucional'), 'items' => []],
            'vacations' => ['label' => __('Férias'), 'items' => []],
            'councils' => ['label' => __('Conselhos de classe'), 'items' => []],
            'parent_meetings' => ['label' => __('Reuniões de pais e mestres'), 'items' => []],
            'events' => ['label' => __('Outras datas'), 'items' => []],
        ];

        foreach ($year->periods->sortBy('position') as $period) {
            $groups['periods']['items'][] = ['title' => $period->name, 'start' => $period->starts_at, 'end' => $period->ends_at];
        }

        $lastGroup = null;
        foreach ($days as $day) {
            if ($day->type === CalendarDay::TYPE_WEEKEND && ! $day->counts_as_school_day && $day->date->isWeekend()) {
                continue;
            }

            $group = self::groupForDay($day);
            if ($group !== null) {
                $items = &$groups[$group]['items'];
                $title = trim((string) ($day->title ?: $day->description)) ?: __($day->label());
                [$title, $memory] = array_pad(explode(' · Memória: ', $title, 2), 2, null);
                if (filled($memory)) {
                    $groups['memories']['items'][] = [
                        'title' => $memory, 'type' => CalendarDay::TYPE_MEMORY, 'start' => $day->date, 'end' => $day->date,
                    ];
                }
                $last = array_key_last($items);

                if ($group === $lastGroup && $items[$last]['type'] === $day->type
                    && $items[$last]['title'] === $title && self::continuesRange($items[$last]['end'], $day->date, $group)) {
                    $items[$last]['end'] = $day->date;
                } else {
                    $items[] = ['title' => $title, 'type' => $day->type, 'start' => $day->date, 'end' => $day->date];
                }

                unset($items);
            }

            $lastGroup = $group;
        }

        return [
            'counts' => $days->countBy('type'),
            'schoolDays' => $schoolDays->count(),
            'schoolSaturdays' => $schoolDays->filter(fn (CalendarDay $day): bool => $day->date->isSaturday())->count(),
            'groups' => $groups,
        ];
    }

    private static function groupForDay(CalendarDay $day): ?string
    {
        if (in_array($day->type, [CalendarDay::TYPE_RECESS, CalendarDay::TYPE_HOLIDAY, CalendarDay::TYPE_OTHER], true)
            && preg_match('/\b(emendas?|pontes?)\b/i', Str::ascii($day->title ?: ($day->description ?? '')))) {
            return 'bridges';
        }

        return match ($day->type) {
            CalendarDay::TYPE_HOLIDAY => 'holidays',
            CalendarDay::TYPE_RECESS => 'recesses',
            CalendarDay::TYPE_MEMORY => 'memories',
            CalendarDay::TYPE_FINAL_VACATION => 'vacations',
            CalendarDay::TYPE_CLASS_COUNCIL => 'councils',
            CalendarDay::TYPE_PARENT_MEETING => 'parent_meetings',
            CalendarDay::TYPE_TRAINING, CalendarDay::TYPE_OTHER => 'events',
            default => null,
        };
    }

    private static function continuesRange(Carbon $end, Carbon $date, string $group): bool
    {
        $next = $end->copy()->addDay();
        if (in_array($group, ['bridges', 'recesses', 'vacations'], true)) {
            while ($next->lt($date) && $next->isWeekend()) {
                $next->addDay();
            }
        }

        return $next->isSameDay($date);
    }
}
