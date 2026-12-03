<?php

namespace App\Support;

use App\Models\PersonSchoolRole;
use App\Models\School;
use App\Models\SchoolClassComponent;
use App\Models\SchoolClassScheduleSlot;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class TeacherAccess
{
    /** @return Builder<SchoolClassComponent> */
    public static function assignments(User $user): Builder
    {
        $query = SchoolClassComponent::query()->where('school_class_components.active', true)
            ->whereHas('schoolClass', fn (Builder $class) => $class->operational()
                ->whereHas('academicYear', fn (Builder $year) => $year->where('active', true)->whereNotNull('approved_at')));

        if ($user->currentView() !== PersonSchoolRole::ROLE_TEACHER || ! $user->person_id) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $assignment) use ($user): void {
            $assignment->where('teacher_person_id', $user->person_id)
                ->orWhereHas('substitutions', fn (Builder $substitution) => $substitution
                    ->where('substitute_teacher_person_id', $user->person_id)
                    ->whereDate('starts_at', '<=', now()->toDateString())
                    ->where(fn (Builder $end) => $end->whereNull('ends_at')
                        ->orWhereDate('ends_at', '>=', now()->toDateString())));
        });
    }

    public static function scheduleSlots(?int $personId, ?CarbonInterface $date = null, ?int $weekday = null): Collection
    {
        if (! $personId) {
            return collect();
        }

        $date ??= now();
        $day = $date->toDateString();
        $assignmentIds = SchoolClassComponent::query()
            ->where('active', true)
            ->where(function (Builder $query) use ($personId, $day): void {
                $query->where('teacher_person_id', $personId)
                    ->orWhereHas('substitutions', function (Builder $substitutions) use ($personId, $day): void {
                        $substitutions
                            ->where('substitute_teacher_person_id', $personId)
                            ->whereDate('starts_at', '<=', $day)
                            ->where(function (Builder $ends) use ($day): void {
                                $ends->whereNull('ends_at')->orWhereDate('ends_at', '>=', $day);
                            });
                    });
            })
            ->pluck('id');

        return SchoolClassScheduleSlot::query()
            ->with([
                'schedule.schoolClass.academicYear.school',
                'componentAssignment.component.course',
                'componentAssignment.teacher',
            ])
            ->where('type', SchoolClassScheduleSlot::TYPE_CLASS)
            ->whereIn('school_class_component_id', $assignmentIds)
            ->when($weekday !== null, fn (Builder $query) => $query->where('weekday', $weekday))
            ->get()
            ->filter(function (SchoolClassScheduleSlot $slot) use ($day): bool {
                $schedule = $slot->schedule;
                $academicYear = $schedule?->schoolClass?->academicYear;

                return $academicYear?->approved_at !== null
                    && (bool) $academicYear->active
                    && $schedule->starts_at->toDateString() <= $day
                    && ($schedule->ends_at === null || $schedule->ends_at->toDateString() >= $day);
            })
            ->sortBy([
                ['weekday', 'asc'],
                ['starts_at', 'asc'],
                ['schedule.schoolClass.name', 'asc'],
            ])
            ->values();
    }

    /** @return Collection<int, int> */
    public static function classIds(User $user): Collection
    {
        return self::assignments($user)->pluck('school_class_id')->unique()->values();
    }

    public static function canSeePerson(User $user, int $personId): bool
    {
        return $user->currentView() === PersonSchoolRole::ROLE_TEACHER
            && $user->person_id === $personId;
    }

    public static function schoolForTeacher(User $user): ?School
    {
        return School::query()->whereKey($user->visibleSchoolIds())->orderBy('name')->first();
    }
}
