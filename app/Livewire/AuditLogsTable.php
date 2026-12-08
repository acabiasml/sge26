<?php

namespace App\Livewire;

use App\Models\AuditLog;
use App\Models\School;
use App\Support\AuditLogGroups;
use App\Support\AuditLogPresenter;
use App\Support\AuditLogSearch;
use Illuminate\Database\Eloquent\Builder;
use Rappasoft\LaravelLivewireTables\DataTableComponent;
use Rappasoft\LaravelLivewireTables\Views\Column;
use Rappasoft\LaravelLivewireTables\Views\Filters\SelectFilter;

class AuditLogsTable extends DataTableComponent
{
    public string $auditTimezone = 'America/Sao_Paulo';

    public function configure(): void
    {
        $this->setPrimaryKey('id');
        $this->setAdditionalSelects([
            'audit_logs.id as id',
            'audit_logs.actor_user_id',
            'audit_logs.actor_person_id',
            'audit_logs.school_id',
            'audit_logs.auditable_type',
            'audit_logs.auditable_id',
            'audit_logs.old_values',
            'audit_logs.new_values',
            'audit_logs.metadata',
            'audit_groups.group_count',
            'audit_groups.first_id',
        ]);
        $this->setDefaultSort('created_at', 'desc');
        $this->setOfflineIndicatorDisabled();
        $this->setPerPageAccepted([10]);
        $this->setPerPageVisibilityDisabled();
    }

    public function builder(): Builder
    {
        $user = auth()->user();

        return AuditLogGroups::query($user);
    }

    public function columns(): array
    {
        return [
            Column::make(__('screens.when'), 'created_at')
                ->format(fn ($value): string => $value
                    ? $value->timezone($this->auditTimezone)->format('d/m/Y H:i').'<span class="d-block text-muted small">'.$this->auditTimezone.'</span>'
                    : '-')
                ->html()
                ->sortable(),
            Column::make(__('screens.who'))
                ->label(fn (AuditLog $row): string => e($row->actorPerson?->full_name ?? $row->actorUser?->name ?? __('screens.system')))
                ->html()
                ->searchable(fn (Builder $query, string $search) => AuditLogSearch::apply($query, $search, $this->auditTimezone)),
            Column::make(__('screens.action'), 'action')
                ->format(fn (?string $value): string => AuditLogPresenter::actionLabel($value))
                ->sortable(),
            Column::make(__('screens.record'))
                ->label(fn (AuditLog $row): string => e(AuditLogGroups::label($row)).((int) $row->group_count > 1 ? '<span class="d-block text-muted small">'.e(__(':count registros em sequência', ['count' => $row->group_count])).'</span>' : ''))
                ->html(),
            Column::make(__('screens.school'), 'school.name')->sortable(),
            Column::make(__('screens.details'))
                ->label(fn (AuditLog $row): string => view('livewire.tables.audit-log-actions', ['auditLog' => $row])->render())
                ->html(),
        ];
    }

    public function filters(): array
    {
        $user = auth()->user();
        $schools = School::query()
            ->when(! $user->isAdministrator(), fn (Builder $query) => $query->whereIn('id', $user->manageableSchoolIds()))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->mapWithKeys(fn (string $name, int $id): array => [(string) $id => $name])
            ->all();

        return [
            SelectFilter::make(__('screens.action'))
                ->options([
                    '' => __('screens.all_f'),
                    'created' => __('screens.created'),
                    'updated' => __('screens.updated'),
                    'deleted' => __('screens.deleted'),
                ])
                ->filter(fn (Builder $builder, string $value) => $builder->where('action', $value)),
            SelectFilter::make(__('screens.school'))
                ->options(['' => __('screens.all_f'), 'global' => __('screens.global')] + $schools)
                ->filter(fn (Builder $builder, string $value) => $value === 'global'
                    ? $builder->whereNull('school_id')
                    : $builder->where('school_id', (int) $value)),
        ];
    }
}
