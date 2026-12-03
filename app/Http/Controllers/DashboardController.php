<?php

namespace App\Http\Controllers;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\Announcement;
use App\Models\CalendarDay;
use App\Models\Person;
use App\Models\PersonSchoolRole;
use App\Models\School;
use App\Models\SchoolClassComponent;
use App\Models\StudentEnrollment;
use App\Models\SupportConversation;
use App\Models\User;
use App\Support\AcademicCalendarGrid;
use App\Support\DiaryPeriodStatus;
use App\Support\TeacherAccess;
use App\Support\TeacherLastAccessOverview;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function teacherAccess(Request $request): View
    {
        return view('dashboard', [
            'teacherLastAccess' => app(TeacherLastAccessOverview::class)->build($request->user(), $request),
        ]);
    }

    public function __invoke(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        $canManagePeople = $user->canManagePeople();
        if ($canManagePeople) {
            $query = TeacherLastAccessOverview::canonicalQuery($request->query());
            if ($query !== $request->query()) {
                return redirect()->route('dashboard', $query);
            }
        }

        if ($request->filled('calendar_month') && ! $request->hasAny(['docente', 'unidade', 'acesso', 'teacher_access_page'])) {
            return redirect()->route('dashboard.calendar', $request->only('calendar_month'));
        }

        $today = today('America/Cuiaba');
        $role = $user->currentView();
        $schoolIds = $this->calendarSchools($user);
        $periodYears = $canManagePeople ? $this->yearsInProgress($schoolIds, $today) : collect();
        $contextYears = $canManagePeople ? $periodYears : $this->yearsInProgress($schoolIds, $today);
        $currentPeriod = $contextYears->count() === 1 ? $contextYears->first()->periods->first() : null;
        $contextSchools = $schoolIds === null ? collect() : School::query()->whereKey($schoolIds)->orderBy('name')->get(['id', 'name']);

        return view('dashboard', [
            'role' => $role,
            'today' => $today,
            'contextSchools' => $contextSchools,
            'currentPeriod' => $currentPeriod,
            'periodYears' => $periodYears,
            'pendingPeriods' => $canManagePeople ? $this->pendingPeriods($schoolIds, $today) : collect(),
            'complianceSchools' => $user->isAdministrator() ? $this->complianceSchools() : collect(),
            'waitingSupport' => $user->isAdministrator() ? SupportConversation::query()->awaitingReply()->count() : null,
            'teacherOverview' => $role === PersonSchoolRole::ROLE_TEACHER ? $this->teacherOverview($user, $today) : null,
            'teacherLastAccess' => $canManagePeople ? app(TeacherLastAccessOverview::class)->build($user, $request) : null,
            'enrollment' => $role === PersonSchoolRole::ROLE_STUDENT ? $this->studentEnrollment($user) : null,
            'upcomingEvents' => $this->upcomingEvents($schoolIds, $today),
            'announcements' => Announcement::query()->visibleTo($user)->unreadBy($user)->with('school')
                ->orderByDesc('highlight')->latest('starts_at')->limit(3)->get(),
        ]);
    }

    public function calendar(Request $request): View
    {
        return view('dashboard.calendar', $this->calendarData($request));
    }

    public function indicators(Request $request): View
    {
        $user = $request->user();
        abort_unless($user->canManagePeople(), 403);

        $schoolIds = $this->calendarSchools($user);
        $roleCounts = collect(PersonSchoolRole::ROLE_LABELS)
            ->except(PersonSchoolRole::ROLE_ADMINISTRATOR)
            ->mapWithKeys(fn (string $label, string $role): array => [$role => $this->activeRoleCount($role, $schoolIds)])
            ->all();
        $calendar = $this->calendarData($request);

        return view('dashboard.indicators', [
            'roleChart' => $this->roleChart($roleCounts),
            'studentsBySchoolChart' => $this->studentsBySchoolChart($schoolIds),
            'calendarTypeChart' => $this->calendarTypeChart($calendar['combinedCalendarMonth']),
            'calendarMonth' => $calendar['calendarMonth'],
        ]);
    }

    private function calendarSchools(User $user): ?array
    {
        if ($user->isAdministrator()) {
            return null;
        }

        return $user->isManager() ? $user->manageableSchoolIds() : $user->visibleSchoolIds();
    }

    private function yearsInProgress(?array $schoolIds, CarbonInterface $today): Collection
    {
        return AcademicYear::query()->with([
            'school',
            'periods' => fn ($query) => $query->whereDate('starts_at', '<=', $today)
                ->whereDate('ends_at', '>=', $today)->orderBy('position'),
        ])->where('active', true)->whereHas('school', fn (Builder $query) => $query->where('active', true))
            ->whereDate('starts_at', '<=', $today)->whereDate('ends_at', '>=', $today)
            ->when($schoolIds !== null, fn (Builder $query) => $query->whereIn('school_id', $schoolIds))
            ->get()->sortBy([['school.name', 'asc'], ['name', 'asc']])->values();
    }

    private function pendingPeriods(?array $schoolIds, CarbonInterface $today): Collection
    {
        return AcademicPeriod::query()->with('academicYear.school')
            ->whereHas('academicYear', fn (Builder $year) => $year->where('active', true)
                ->whereNotNull('approved_at')->whereNull('closed_at')->whereDate('starts_at', '<=', $today)
                ->whereHas('school', fn (Builder $school) => $school->where('active', true))
                ->when($schoolIds !== null, fn (Builder $query) => $query->whereIn('school_id', $schoolIds)))
            ->whereDate('ends_at', '<=', $today->copy()->addDays(7))
            ->whereDoesntHave('diaryConsolidation', fn (Builder $query) => $query->where('consolidated', true))
            ->orderByRaw('CASE WHEN ends_at < ? THEN 0 ELSE 1 END', [$today->toDateString()])
            ->orderByRaw('CASE WHEN ends_at < ? THEN ends_at END DESC', [$today->toDateString()])
            ->orderBy('ends_at')->limit(4)->get();
    }

    private function complianceSchools(): Collection
    {
        return $this->activeRoleScope(PersonSchoolRole::query())
            ->whereHas('school', fn (Builder $query) => $query->where('active', true))
            ->whereHas('person', function (Builder $query): void {
                $query->where(fn (Builder $person) => $person->whereNull('cpf')->orWhere('cpf', '')
                    ->orWhereNull('birth_date')->orWhereNull('profile_completed_at')
                    ->orWhereNull('mother_name')->orWhere('mother_name', ''));
            })
            ->selectRaw('school_id, count(distinct person_id) as pending_count')
            ->groupBy('school_id')->orderByDesc('pending_count')->orderBy('school_id')
            ->with('school:id,name')->limit(4)->get();
    }

    private function studentEnrollment(User $user): ?StudentEnrollment
    {
        return StudentEnrollment::query()->where('person_id', $user->person_id)
            ->where('status', StudentEnrollment::STATUS_ENROLLED)
            ->with('schoolClass.academicYear.school')
            ->latest('enrolled_at')->latest('id')->first();
    }

    private function upcomingEvents(?array $schoolIds, CarbonInterface $today): Collection
    {
        return CalendarDay::query()->with('academicYear.school')
            ->whereDate('date', '>=', $today)->whereDate('date', '<=', $today->copy()->addDays(30))
            ->whereNotIn('type', [CalendarDay::TYPE_SCHOOL_DAY, CalendarDay::TYPE_WEEKEND])
            ->whereHas('academicYear', fn (Builder $year) => $year->where('active', true)
                ->when($schoolIds !== null, fn (Builder $query) => $query->whereIn('school_id', $schoolIds)))
            ->orderBy('date')->orderBy('academic_year_id')->limit(4)->get();
    }

    private function calendarData(Request $request): array
    {
        $schoolIds = $this->calendarSchools($request->user());
        $today = now('America/Cuiaba');
        $weekStartsAt = $today->copy()->startOfWeek(CarbonInterface::SUNDAY);
        $weekEndsAt = $today->copy()->endOfWeek(CarbonInterface::SATURDAY);
        [$month, $minimum, $maximum] = $this->calendarMonth($request, $schoolIds, $today);
        $birthdays = $this->birthdays($schoolIds, $month->month);
        $calendars = $this->monthAcademicCalendars($schoolIds, $month);
        $combined = AcademicCalendarGrid::combinedMonth($calendars, $birthdays, $month);

        return [
            'monthSchoolDayCount' => $combined['school_days_count'],
            'birthdays' => $birthdays,
            'weekBirthdays' => $this->birthdaysBetween($schoolIds, $weekStartsAt, $weekEndsAt),
            'birthdayWeekStartsAt' => $weekStartsAt,
            'birthdayWeekEndsAt' => $weekEndsAt,
            'monthAcademicCalendars' => $calendars,
            'combinedCalendarMonth' => $combined,
            'calendarMonth' => $month,
            'calendarPreviousMonth' => $month->copy()->subMonth()->gte($minimum) ? $month->copy()->subMonth() : null,
            'calendarNextMonth' => $month->copy()->addMonth()->lte($maximum) ? $month->copy()->addMonth() : null,
        ];
    }

    private function teacherOverview(User $user, CarbonInterface $today): array
    {
        $assignments = TeacherAccess::assignments($user)
            ->with(['schoolClass.academicYear.school', 'schoolClass.academicYear.periods.diaryConsolidation',
                'schoolClass.startsPeriod', 'schoolClass.endsPeriod', 'component.course',
                'component.startsPeriod', 'component.endsPeriod'])
            ->get()->keyBy('id');
        $schoolDays = CalendarDay::query()->whereDate('date', $today)
            ->whereIn('academic_year_id', $assignments->pluck('schoolClass.academic_year_id')->unique())
            ->where('counts_as_school_day', true)->pluck('academic_year_id');
        $slots = TeacherAccess::scheduleSlots($user->person_id, $today, $today->dayOfWeekIso)
            ->filter(fn ($slot) => $assignments->has($slot->school_class_component_id)
                && $schoolDays->contains($slot->schedule->schoolClass->academic_year_id));
        $currentSchedules = $slots->groupBy('schedule.school_class_id')->map(fn (Collection $classSlots) => $classSlots
            ->sortBy([['schedule.starts_at', 'desc'], ['schedule.id', 'desc']])->first()->school_class_schedule_id);
        $todayClasses = $slots->filter(fn ($slot) => $currentSchedules->get($slot->schedule->school_class_id) === $slot->school_class_schedule_id);

        $diaryStatus = app(DiaryPeriodStatus::class);
        $pending = $assignments->map(function (SchoolClassComponent $assignment) use ($diaryStatus, $today): ?array {
            $period = $assignment->schoolClass->academicYear->periods
                ->filter(fn (AcademicPeriod $period): bool => $period->starts_at->lte($today)
                    && ! $period->diaryConsolidation?->consolidated
                    && $diaryStatus->assignmentIsActiveInPeriod($assignment, $period))
                ->sortByDesc('position')->first();

            if (! $period) {
                return null;
            }

            $state = $diaryStatus->pending($assignment, $period);

            return $state['is_pending'] ? [
                'assignment' => $assignment,
                'period' => $period,
                'state' => $state,
            ] : null;
        })->filter()->sortBy('period.ends_at')->take(5)->values();

        return ['classesToday' => $todayClasses, 'pending' => $pending];
    }

    private function activeRoleScope(Builder $query): Builder
    {
        return $query
            ->where('active', true)
            ->where(function (Builder $query): void {
                $query->whereNull('started_at')
                    ->orWhereDate('started_at', '<=', now()->toDateString());
            })
            ->where(function (Builder $query): void {
                $query->whereNull('ended_at')
                    ->orWhereDate('ended_at', '>=', now()->toDateString());
            });
    }

    /**
     * @param  list<int>|null  $schoolIds
     */
    private function activeRoleCount(string $role, ?array $schoolIds): int
    {
        return $this->activeRoleScope(PersonSchoolRole::query())
            ->where('role', $role)
            ->when($schoolIds !== null, fn (Builder $query) => $query->whereIn('school_id', $schoolIds))
            ->distinct('person_id')
            ->count('person_id');
    }

    /**
     * @param  array<string, int>  $roleCounts
     * @return array{labels: list<string>, values: list<int>, colorVariables: list<string>}
     */
    private function roleChart(array $roleCounts): array
    {
        return [
            'labels' => collect($roleCounts)->keys()
                ->map(fn (string $role): string => PersonSchoolRole::ROLE_LABELS[$role] ?? $role)
                ->values()
                ->all(),
            'values' => array_values($roleCounts),
            'colorVariables' => collect($roleCounts)->keys()->map(fn (string $role): string => match ($role) {
                PersonSchoolRole::ROLE_MANAGER => '--sge-chart-recesso',
                PersonSchoolRole::ROLE_TEACHER => '--sge-chart-fim-de-semana',
                PersonSchoolRole::ROLE_EMPLOYEE => '--sge-chart-feriado',
                PersonSchoolRole::ROLE_STUDENT => '--sge-chart-letivo',
                default => '--sge-chart-conselho-classe',
            })->all(),
        ];
    }

    /**
     * @param  list<int>|null  $schoolIds
     * @return array{labels: list<string>, values: list<int>}
     */
    private function studentsBySchoolChart(?array $schoolIds): array
    {
        $rows = $this->activeRoleScope(PersonSchoolRole::query())
            ->selectRaw('school_id, count(distinct person_id) as total')
            ->where('role', PersonSchoolRole::ROLE_STUDENT)
            ->whereNotNull('school_id')
            ->when($schoolIds !== null, fn (Builder $query) => $query->whereIn('school_id', $schoolIds))
            ->groupBy('school_id')
            ->orderByDesc('total')
            ->limit(8)
            ->with('school')
            ->get();

        return [
            'labels' => $rows->map(fn (PersonSchoolRole $role): string => $role->school?->name ?? __('Sem escola'))->all(),
            'values' => $rows->map(fn (PersonSchoolRole $role): int => (int) $role->total)->all(),
        ];
    }

    /**
     * @param  array{weeks: Collection<int, Collection<int, array<string, mixed>>>}  $month
     * @return array{types: list<string>, labels: list<string>, values: list<int>}
     */
    private function calendarTypeChart(array $month): array
    {
        $counts = $month['weeks']
            ->flatMap(fn (Collection $week): Collection => $week)
            ->filter(fn (array $day): bool => $day['in_month'] && $day['day_entries']->isNotEmpty())
            ->groupBy('primary_type')
            ->map->count()
            ->sortDesc();

        return [
            'types' => $counts->keys()->values()->all(),
            'labels' => $counts->keys()
                ->map(fn (string $type): string => CalendarDay::TYPE_LABELS[$type] ?? $type)
                ->values()
                ->all(),
            'values' => $counts->values()->all(),
        ];
    }

    /**
     * @param  list<int>|null  $schoolIds
     * @return Collection<int, Person>
     */
    private function birthdays(?array $schoolIds, int $month): Collection
    {
        return $this->birthdayQuery($schoolIds)
            ->whereMonth('birth_date', $month)
            ->get()
            ->sortBy(fn (Person $person): int => (int) $person->birth_date?->format('d'))
            ->values();
    }

    /**
     * @param  list<int>|null  $schoolIds
     * @return Collection<int, Person>
     */
    private function birthdaysBetween(?array $schoolIds, CarbonInterface $startsAt, CarbonInterface $endsAt): Collection
    {
        $dateOrder = collect(range(0, (int) $startsAt->diffInDays($endsAt)))
            ->mapWithKeys(fn (int $offset): array => [
                $startsAt->copy()->addDays($offset)->format('m-d') => $offset,
            ]);
        $months = $dateOrder->keys()
            ->map(fn (string $date): int => (int) substr($date, 0, 2))
            ->unique()
            ->values();

        return $this->birthdayQuery($schoolIds)
            ->where(function (Builder $query) use ($months): void {
                $months->each(fn (int $month) => $query->orWhereMonth('birth_date', $month));
            })
            ->get()
            ->filter(fn (Person $person): bool => $dateOrder->has($person->birth_date?->format('m-d')))
            ->sortBy(fn (Person $person): int => $dateOrder->get($person->birth_date?->format('m-d')))
            ->values();
    }

    /**
     * @param  list<int>|null  $schoolIds
     * @return Builder<Person>
     */
    private function birthdayQuery(?array $schoolIds): Builder
    {
        return Person::query()
            ->where('active', true)
            ->whereNotNull('birth_date')
            ->when($schoolIds !== null, function (Builder $query) use ($schoolIds): void {
                $query->whereHas('schoolRoles', fn (Builder $roles) => $this->activeRoleScope($roles)->whereIn('school_id', $schoolIds));
            });
    }

    /**
     * @param  list<int>|null  $schoolIds
     * @return Collection<int, AcademicYear>
     */
    private function monthAcademicCalendars(?array $schoolIds, Carbon $month): Collection
    {
        $monthStart = $month->copy()->startOfMonth()->toDateString();
        $monthEnd = $month->copy()->endOfMonth()->toDateString();

        return AcademicYear::query()
            ->with([
                'school',
                'periods',
                'days' => fn ($query) => $query
                    ->whereDate('date', '>=', $monthStart)
                    ->whereDate('date', '<=', $monthEnd)
                    ->orderBy('date'),
            ])
            ->where('academic_years.active', true)
            ->whereDate('academic_years.starts_at', '<=', $monthEnd)
            ->whereDate('academic_years.ends_at', '>=', $monthStart)
            ->when($schoolIds !== null, fn (Builder $query) => $query->whereIn('academic_years.school_id', $schoolIds))
            ->join('schools', 'academic_years.school_id', '=', 'schools.id')
            ->orderBy('schools.name')
            ->orderBy('academic_years.name')
            ->select('academic_years.*')
            ->get();
    }

    /** @return array{Carbon, Carbon, Carbon} */
    private function calendarMonth(Request $request, ?array $schoolIds, Carbon $fallback): array
    {
        // Compare calendar months in the same timezone as the stored academic dates.
        $fallbackMonth = Carbon::parse($fallback->format('Y-m').'-01')->startOfMonth();
        $years = AcademicYear::query()
            ->where('active', true)
            ->when($schoolIds !== null, fn (Builder $query) => $query->whereIn('school_id', $schoolIds))
            ->get(['starts_at', 'ends_at']);
        $minimum = ($years->min('starts_at') ?? $fallbackMonth)->copy()->startOfMonth();
        $maximum = ($years->max('ends_at') ?? $fallbackMonth)->copy()->startOfMonth();
        $selected = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('calendar_month')) === 1
            ? Carbon::parse($request->query('calendar_month').'-01')->startOfMonth()
            : $fallbackMonth->copy();

        if ($selected->lt($minimum)) {
            $selected = $minimum->copy();
        } elseif ($selected->gt($maximum)) {
            $selected = $maximum->copy();
        }

        return [$selected, $minimum, $maximum];
    }
}
