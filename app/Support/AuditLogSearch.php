<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

final class AuditLogSearch
{
    public static function apply(Builder $query, string $search, string $timezone): Builder
    {
        $search = trim($search);
        $pattern = '%'.$search.'%';
        $term = Str::lower(Str::ascii($search));
        $matchesLabel = fn (string $label): bool => Str::contains(Str::lower(Str::ascii(__($label))), $term);
        $actions = array_keys(array_filter(AuditLogPresenter::ACTION_LABELS, $matchesLabel));
        $models = array_keys(array_filter(AuditLogPresenter::MODEL_LABELS, $matchesLabel));
        $modelTypes = collect($models)->flatMap(fn (string $model): array => [$model, class_basename($model), (new $model)->getTable()])->unique()->all();

        return $query->where(function (Builder $matches) use ($pattern, $matchesLabel, $actions, $modelTypes, $search, $timezone): void {
            $matches->whereHas('actorPerson', fn (Builder $person) => $person->whereLike('full_name', $pattern))
                ->orWhere(fn (Builder $fallback) => $fallback->doesntHave('actorPerson')
                    ->whereHas('actorUser', fn (Builder $user) => $user->whereLike('name', $pattern)))
                ->when($matchesLabel('screens.system'), fn (Builder $matches) => $matches
                    ->orWhere(fn (Builder $system) => $system->doesntHave('actorPerson')->doesntHave('actorUser')))
                ->orWhereLike('audit_logs.action', $pattern)
                ->orWhereIn('audit_logs.action', $actions)
                ->orWhereLike('audit_logs.auditable_type', $pattern)
                ->orWhereIn('audit_logs.auditable_type', $modelTypes)
                ->orWhere('audit_logs.auditable_id', 'like', $pattern)
                ->orWhereLike('audit_logs.metadata->record_description', $pattern)
                ->orWhereHas('school', fn (Builder $school) => $school->whereLike('name', $pattern));

            self::matchDate($matches, $search, $timezone);
        });
    }

    private static function matchDate(Builder $query, string $search, string $timezone): void
    {
        if (! preg_match('~^\d{2}/\d{2}/\d{4}(?: \d{2}:\d{2})?$~D', $search)) {
            return;
        }

        $format = strlen($search) === 10 ? 'd/m/Y' : 'd/m/Y H:i';
        $start = DateTimeImmutable::createFromFormat('!'.$format, $search, new DateTimeZone($timezone));
        if (! $start || $start->format($format) !== $search) {
            return;
        }

        $end = $start->modify($format === 'd/m/Y' ? '+1 day' : '+1 minute');
        $storageTimezone = new DateTimeZone(config('app.timezone'));
        $query->orWhere(fn (Builder $date) => $date
            ->where('audit_logs.created_at', '>=', $start->setTimezone($storageTimezone))
            ->where('audit_logs.created_at', '<', $end->setTimezone($storageTimezone)));
    }
}
