<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\CalendarDay;
use App\Models\IssuedDocument;
use App\Models\PersonSchoolRole;
use App\Support\AcademicCalendarSummary;
use App\Support\PdfLetterhead;
use App\Support\PdfMetadata;
use App\Support\SchoolSignatureStaff;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DocumentPdf;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AcademicCalendarPdfController extends Controller
{
    public function __invoke(Request $request, AcademicYear $academicYear): Response
    {
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);

        $academicYear->load(['school', 'days', 'periods']);
        $calendar = $this->calendar($academicYear);
        $cells = collect($calendar['months'])->pluck('days')->collapse();
        $codes = $cells->reject(fn (array $cell): bool => isset($cell['weekend_code']) && $cell['code'] === '')
            ->pluck('code')
            ->concat($cells->pluck('weekend_code')->filter())
            ->concat($cells->pluck('event_code')->filter());
        $issuedDocument = $this->issuedDocument($request, $academicYear, $calendar['schoolDays'], $calendar['schoolWeeks']);
        $signatureDate = $academicYear->approved_at ?? now();

        $pdf = $this->renderCalendar([
            'academicYear' => $academicYear,
            'issuedDocument' => $issuedDocument,
            'verificationUrl' => route('documents.verify', $issuedDocument->verification_code),
            'calendar' => $calendar['months'],
            'legend' => CalendarDay::printLegend($codes),
            'letterhead' => PdfLetterhead::forCourses($academicYear->school, $academicYear->courses, $academicYear->reference_year),
            'signatureDate' => $signatureDate,
            'directorName' => $this->directorName($academicYear, $signatureDate),
            'calendarYearLabel' => $this->calendarYearLabel($academicYear),
            'periodSummary' => $calendar['periods'],
            'schoolDays' => $calendar['schoolDays'],
            'schoolWeeks' => $calendar['schoolWeeks'],
            'specialDates' => $this->specialDates($academicYear),
        ]);

        return PdfMetadata::stream($pdf, 'beaba-calendario-'.$academicYear->id.'-'.now()->format('Ymd-His').'.pdf', rendered: true);
    }

    private function renderCalendar(array $data): DocumentPdf
    {
        // Descrições compridas podem ocupar menos linhas distribuídas em três colunas.
        foreach ([4, 3] as $dateColumns) {
            $html = view('reports.academic-calendar', $data + ['dateColumns' => $dateColumns])->render();
            foreach ([96, 104, 112, 120] as $dpi) {
                $pdf = Pdf::loadHTML($html)->setPaper('a4', 'landscape')->setOption(['dpi' => $dpi, 'fontHeightRatio' => 1.0]);
                $pdf->render();
                if ($pdf->getDomPDF()->getCanvas()->get_page_count() === 1) {
                    return $pdf;
                }
            }
        }

        return $pdf;
    }

    private function calendar(AcademicYear $academicYear): array
    {
        $days = $academicYear->days->keyBy(fn (CalendarDay $day): string => $day->date->toDateString());
        $periods = $academicYear->periods->sortBy('position')->values();
        $periodColors = $periods->mapWithKeys(fn ($period, int $index): array => [$period->id => 'period-color-'.(($index % 8) + 1)]);
        $periodStarts = $periods->keyBy(fn ($period): string => $period->starts_at->toDateString());
        $periodEnds = $periods->keyBy(fn ($period): string => $period->ends_at->toDateString());
        $months = [];
        $periodTotals = [];
        $periodWeeks = [];
        $weeks = [];
        $schoolDays = 0;

        foreach ($this->monthsInPeriod($academicYear) as $month) {
            $monthDays = [];
            $daysInMonth = $month->daysInMonth;

            for ($dayNumber = 1; $dayNumber <= 31; $dayNumber++) {
                if ($dayNumber > $daysInMonth) {
                    $monthDays[$dayNumber] = [
                        'code' => '',
                        'class' => 'empty',
                    ];

                    continue;
                }

                $date = $month->copy()->day($dayNumber);
                $dateKey = $date->toDateString();
                $calendarDay = $days->get($dateKey);
                $isSchoolDay = $calendarDay?->counts_as_school_day
                    && $date->betweenIncluded($academicYear->starts_at, $academicYear->ends_at);
                $periodColor = null;
                if ($isSchoolDay) {
                    $period = $periods->first(fn ($period): bool => $date->betweenIncluded($period->starts_at, $period->ends_at));
                    $periodId = $period?->id ?? 0;
                    $periodTotals[$periodId] = ($periodTotals[$periodId] ?? 0) + 1;
                    $week = $date->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
                    $weeks[$week] = $periodWeeks[$periodId][$week] = true;
                    $periodColor = $periodColors->get($periodId);
                    $schoolDays++;
                }

                $start = $periodStarts->get($dateKey);
                $end = $periodEnds->get($dateKey);
                $periodCode = $start ? 'IP' : ($end ? 'TP' : null);
                if ($date->isWeekend()) {
                    $monthDays[$dayNumber] = [
                        'weekend_code' => $date->isSaturday() ? 'S' : 'D',
                        'code' => ($periodCode ?? $calendarDay?->eventCode() ?? '').($isSchoolDay ? '*' : ''),
                        'class' => 'weekend',
                        'event_code' => $periodCode ? $calendarDay?->eventCode() : null,
                    ];

                    continue;
                }

                if ($periodCode) {
                    $monthDays[$dayNumber] = [
                        'code' => $periodCode.($isSchoolDay ? '*' : ''),
                        'class' => $periodColor ?? $periodColors->get(($start ?? $end)->id),
                        'event_code' => $calendarDay?->eventCode(),
                    ];

                    continue;
                }

                $monthDays[$dayNumber] = $this->weekdayCell($calendarDay, $isSchoolDay, $periodColor);
            }

            $months[] = [
                'name' => $this->monthLabel($month, $academicYear),
                'days' => $monthDays,
            ];
        }

        $dateFormat = $academicYear->starts_at->year === $academicYear->ends_at->year ? 'd/m' : 'd/m/y';
        $periodSummary = $periods->map(fn ($period): array => [
            'name' => $period->name,
            'dates' => $period->starts_at->format($dateFormat).' a '.$period->ends_at->format($dateFormat),
            'school_days' => $periodTotals[$period->id] ?? 0,
            'school_weeks' => count($periodWeeks[$period->id] ?? []),
            'color_class' => $periodColors->get($period->id),
        ])->all();

        if (isset($periodTotals[0])) {
            $periodSummary[] = [
                'name' => 'Fora dos períodos',
                'dates' => '',
                'school_days' => $periodTotals[0],
                'school_weeks' => count($periodWeeks[0]),
                'color_class' => 'school-day',
            ];
        }

        return [
            'months' => $months,
            'periods' => $periodSummary,
            'schoolDays' => $schoolDays,
            'schoolWeeks' => count($weeks),
        ];
    }

    /**
     * @return array{code: string, class: string}
     */
    private function weekdayCell(?CalendarDay $calendarDay, bool $isSchoolDay, ?string $periodColor): array
    {
        if ($calendarDay === null) {
            return ['code' => '', 'class' => 'empty'];
        }

        if ($calendarDay->type === CalendarDay::TYPE_WEEKEND && ! $isSchoolDay) {
            return ['code' => 'O', 'class' => 'other'];
        }

        $eventCode = $calendarDay->eventCode();

        return [
            'code' => $eventCode.($isSchoolDay ? '*' : ''),
            'class' => $periodColor ?? ($isSchoolDay && $eventCode === '' ? 'school-day' : $this->dayClass($calendarDay)),
        ];
    }

    private function dayClass(CalendarDay $calendarDay): string
    {
        return match ($calendarDay->type) {
            CalendarDay::TYPE_SCHOOL_DAY => 'empty',
            CalendarDay::TYPE_HOLIDAY => 'holiday',
            CalendarDay::TYPE_FINAL_VACATION => 'vacation',
            CalendarDay::TYPE_RECESS => 'recess',
            CalendarDay::TYPE_TRAINING => 'training',
            CalendarDay::TYPE_CLASS_COUNCIL => 'council',
            CalendarDay::TYPE_PARENT_MEETING => 'parent-meeting',
            CalendarDay::TYPE_MEMORY => 'memory',
            default => 'other',
        };
    }

    /**
     * @return array<int, Carbon>
     */
    private function monthsInPeriod(AcademicYear $academicYear): array
    {
        $months = [];

        foreach (CarbonPeriod::create(
            $academicYear->starts_at->copy()->startOfMonth(),
            '1 month',
            $academicYear->ends_at->copy()->startOfMonth()
        ) as $month) {
            $months[] = $month->copy();
        }

        return $months;
    }

    private function monthLabel(Carbon $month, AcademicYear $academicYear): string
    {
        $label = ucfirst($month->translatedFormat('F'));

        if ($academicYear->starts_at->year !== $academicYear->ends_at->year) {
            return $label.'/'.$month->format('Y');
        }

        return $label;
    }

    private function calendarYearLabel(AcademicYear $academicYear): string
    {
        if ($academicYear->starts_at->year === $academicYear->ends_at->year) {
            return (string) $academicYear->starts_at->year;
        }

        return $academicYear->starts_at->year.'/'.$academicYear->ends_at->year;
    }

    private function specialDates(AcademicYear $academicYear): array
    {
        $groups = collect(AcademicCalendarSummary::forYear($academicYear)['groups']);
        $groups = collect([
            'general' => $groups->except(['periods', 'councils', 'parent_meetings'])->pluck('items')->collapse(),
            'councils' => $groups['councils']['items'],
            'parent_meetings' => $groups['parent_meetings']['items'],
        ]);

        return $groups->map(fn ($items): array => collect($items)->sortBy('start')
            ->map(fn (array $item): array => [
                'date' => $this->dateRangeLabel($item['start'], $item['end']),
                'description' => $item['title'],
            ])
            ->values()
            ->all())->all();
    }

    private function dateRangeLabel(?Carbon $startsAt, ?Carbon $endsAt): string
    {
        if (! $startsAt) {
            return '-';
        }

        if (! $endsAt || $startsAt->isSameDay($endsAt)) {
            return $startsAt->format('d/m');
        }

        return $startsAt->format('d/m').' a '.$endsAt->format('d/m');
    }

    private function directorName(AcademicYear $academicYear, Carbon $date): ?string
    {
        $person = SchoolSignatureStaff::forSchool($academicYear->school, $date)[PersonSchoolRole::POSITION_DIRECTOR];

        return $person?->social_name ?: $person?->full_name;
    }

    private function issuedDocument(Request $request, AcademicYear $academicYear, int $schoolDays, int $schoolWeeks): IssuedDocument
    {
        return IssuedDocument::query()->create([
            'uuid' => (string) Str::uuid(),
            'verification_code' => $this->verificationCode(),
            'type' => 'academic-calendar',
            'person_id' => $request->user()->person_id,
            'school_id' => $academicYear->school_id,
            'issued_by_user_id' => $request->user()->id,
            'payload' => [
                'title' => 'Calendário escolar '.$this->calendarYearLabel($academicYear),
                'academic_year_id' => $academicYear->id,
                'school_id' => $academicYear->school_id,
                'school_days' => $schoolDays,
                'school_weeks' => $schoolWeeks,
            ],
            'issued_at' => now(),
        ]);
    }

    private function verificationCode(): string
    {
        do {
            $code = 'BEABA-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4));
        } while (IssuedDocument::query()->where('verification_code', $code)->exists());

        return $code;
    }
}
