<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\CalendarDay;
use App\Support\AcademicCalendarGrid;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CalendarDayController extends Controller
{
    public function state(Request $request, AcademicYear $academicYear): JsonResponse
    {
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);

        $academicYear->load([
            'days' => fn ($query) => $query->select('id', 'academic_year_id', 'date', 'type', 'counts_as_school_day', 'title', 'description')->orderBy('date'),
            'periods' => fn ($query) => $query->select('id', 'academic_year_id', 'name', 'position', 'starts_at', 'ends_at')->orderBy('position')->orderBy('id'),
        ]);
        $canEdit = $academicYear->canEditPlanning();
        $revision = hash('sha256', serialize([
            app()->getLocale(), $canEdit, $academicYear->starts_at->toDateString(), $academicYear->ends_at->toDateString(),
            $academicYear->days->toArray(), $academicYear->periods->toArray(),
        ]));

        $response = response()->json()->setPrivate()->setEtag($revision);
        $response->headers->addCacheControlDirective('no-cache');

        if ($response->isNotModified($request)) {
            return $response;
        }

        return $response->setData([
            'html' => view('academic-years._calendar-content', [
                'academicYear' => $academicYear,
                'calendarMonths' => AcademicCalendarGrid::forAcademicYear($academicYear),
                'canChangeCalendar' => $canEdit,
            ])->render(),
            'can_edit' => $canEdit,
            'day_count' => $academicYear->days->count(),
            'school_day_count' => $academicYear->days->where('counts_as_school_day', true)->count(),
        ]);
    }

    public function store(Request $request, AcademicYear $academicYear): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureCanChangeApprovedCalendar($request, $academicYear);

        $data = $request->validate([
            'date' => ['required', 'date', 'after_or_equal:'.$academicYear->starts_at->toDateString(), 'before_or_equal:'.$academicYear->ends_at->toDateString()],
            'date_end' => ['nullable', 'date', 'after_or_equal:date', 'before_or_equal:'.$academicYear->ends_at->toDateString()],
            'type' => ['required', Rule::in(array_keys(CalendarDay::TYPE_LABELS))],
            'counts_as_school_day' => ['nullable', 'boolean'],
            'title' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $dates = CarbonPeriod::create($data['date'], $data['date_end'] ?? $data['date']);
        $values = [
            'type' => $data['type'],
            'manually_configured' => true,
            'counts_as_school_day' => $request->boolean('counts_as_school_day'),
            'title' => $data['title'] ?? null,
        ];
        if (array_key_exists('description', $data)) {
            $values['description'] = $data['description'];
        }

        DB::transaction(function () use ($academicYear, $dates, $values, $request): void {
            $year = AcademicYear::query()->lockForUpdate()->findOrFail($academicYear->id);
            $this->ensureCanChangeApprovedCalendar($request, $year);
            $existing = $year->days()
                ->whereDate('date', '>=', $dates->getStartDate()->toDateString())
                ->whereDate('date', '<=', $dates->getEndDate()->toDateString())
                ->get()->keyBy(fn (CalendarDay $day): string => $day->date->toDateString());

            foreach ($dates as $date) {
                $key = $date->toDateString();
                $day = $existing->get($key) ?? $year->days()->make(['date' => $key]);
                $day->fill($values)->save();
            }
        });

        $total = $dates->count();
        $message = $total === 1
            ? __('Dia do calendário salvo com sucesso.')
            : __(':total dias do calendário foram salvos com sucesso.', ['total' => $total]);

        return $request->expectsJson()
            ? response()->json(['message' => $message])
            : redirect()->to(route('academic-years.show', $academicYear).'#section-calendario')->with('status', $message);
    }

    public function destroy(Request $request, AcademicYear $academicYear, CalendarDay $day): RedirectResponse
    {
        abort_unless($day->academic_year_id === $academicYear->id, 404);
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        DB::transaction(function () use ($request, $academicYear, $day): void {
            $year = AcademicYear::query()->lockForUpdate()->findOrFail($academicYear->id);
            $this->ensureCanChangeApprovedCalendar($request, $year);
            $day->delete();
        });

        return redirect()->to(route('academic-years.show', $academicYear).'#section-calendario')
            ->with('status', __('Dia do calendário removido com sucesso.'));
    }

    private function ensureCanChangeApprovedCalendar(Request $request, AcademicYear $academicYear): void
    {
        if ($academicYear->isPlanningReadOnly()) {
            throw ValidationException::withMessages([
                'closed_at' => __('Este ano letivo está fechado. Reabra o ano letivo antes de alterar o calendário.'),
            ]);
        }

        if (! $academicYear->approved_at || $request->user()->isAdministrator()) {
            return;
        }

        throw ValidationException::withMessages([
            'approved_at' => __('Calendário aprovado só pode ser alterado pela Administração global.'),
        ]);
    }
}
