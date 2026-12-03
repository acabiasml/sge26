<div>
    @if ($teacherLastAccess)
        @php
            $access = $teacherLastAccess;
            $expanded = $access['expanded'];
            $rows = $expanded ? $access['teachers'] : $access['preview'];
        @endphp

        <section id="teacher-access" class="sge-home-panel sge-home-stacked sge-teacher-access" aria-labelledby="teacher-access-title">
            <div class="sge-home-section-heading">
                <div class="sge-home-card-heading">
                    <span class="sge-home-icon" aria-hidden="true"><i class="fas fa-user-clock"></i></span>
                    <div>
                        <h2 id="teacher-access-title">{{ __('dashboard.access.title') }}</h2>
                        <p>{{ __('dashboard.access.description') }}</p>
                    </div>
                </div>
                @if ($expanded)
                    <button type="button" class="btn btn-outline-primary btn-sm" wire:click="clearFilters">{{ __('dashboard.access.back_summary') }}</button>
                @else
                    <button type="button" class="btn btn-primary btn-sm" wire:click="selectFilter('acesso', 'lista')">{{ __('dashboard.access.view_all') }}</button>
                @endif
            </div>

            <div class="sge-access-options" aria-label="{{ __('dashboard.access.filters') }}">
                @foreach (['overdue', 'missing', 'recent'] as $status)
                    <button type="button" class="sge-access-option sge-access-{{ $status }}"
                        aria-pressed="{{ $access['status'] === $status ? 'true' : 'false' }}"
                        wire:click="selectFilter('acesso', '{{ $access['status'] === $status ? 'lista' : $status }}')">
                        <strong>{{ $access['summary'][$status] }}</strong>
                        <span>{{ __('dashboard.access.'.$status) }}</span>
                    </button>
                @endforeach
            </div>

            @if ($expanded)
                <form method="GET" wire:submit="applyFilters" action="{{ route('dashboard') }}#teacher-access" class="sge-access-filters" aria-label="{{ __('dashboard.access.filters') }}">
                    <input type="hidden" name="acesso" value="{{ $access['status'] === 'all' ? 'lista' : $access['status'] }}">
                    <div>
                        <label for="teacher-access-search">{{ __('dashboard.access.find_teacher') }}</label>
                        <input id="teacher-access-search" class="form-control" type="search" name="docente" wire:model.live.debounce.350ms="filters.docente" maxlength="120" value="{{ $access['search'] }}">
                    </div>
                    @if ($access['schools']->count() > 1)
                        <div>
                            <label for="teacher-access-school">{{ __('dashboard.school') }}</label>
                            <select id="teacher-access-school" class="form-control" name="unidade" wire:model.live="filters.unidade">
                                <option value="">{{ __('dashboard.access.all_schools') }}</option>
                                @foreach ($access['schools'] as $school)
                                    <option value="{{ $school->id }}" @selected($access['school_id'] === $school->id)>{{ $school->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    @if (in_array($access['status'], ['recent', 'overdue', 'missing'], true))
                        <button type="button" class="btn btn-outline-primary btn-sm" wire:click="selectFilter('acesso', 'lista')">{{ __('dashboard.access.view_all') }}</button>
                    @endif
                    <button class="btn btn-outline-primary btn-sm" type="submit">{{ __('dashboard.access.apply') }}</button>
                </form>
                @if ($errors->any())
                    <p class="text-danger" role="alert">{{ $errors->first() }}</p>
                @endif
            @else
                <h3>{{ __('dashboard.access.follow_up') }}</h3>
            @endif

            @if ($rows->isNotEmpty())
                <ul class="sge-home-rows" aria-label="{{ __('dashboard.access.last_access') }}">
                    @foreach ($rows as $row)
                        @php
                            $lastAccess = $row['last_access_at']?->setTimezone('America/Cuiaba');
                            $label = $lastAccess
                                ? __('dashboard.access.'.$row['status'])
                                : __('dashboard.access.'.($row['has_account'] ? 'missing' : 'no_account'));
                        @endphp
                        <li wire:key="teacher-access-{{ $row['person']->id }}">
                            <div>
                                <strong>{{ $row['person']->full_name }}</strong>
                                <small>{{ $row['schools']->implode(' · ') }}</small>
                            </div>
                            <div class="sge-access-row-status">
                                @if ($lastAccess)
                                    <time datetime="{{ $lastAccess->toIso8601String() }}">{{ $lastAccess->format('d/m/Y H:i') }}</time>
                                @endif
                                <span class="sge-access-status sge-access-{{ $row['status'] }}">{{ $label }}</span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @else
                <p>{{ __($expanded ? 'dashboard.access.empty' : ($access['summary']['total'] ? 'dashboard.access.none_to_follow_up' : 'dashboard.access.empty')) }}</p>
            @endif

            @if ($expanded && $access['teachers']->hasPages())
                <nav aria-label="{{ __('dashboard.access.pages') }}">{{ $access['teachers']->links('livewire::bootstrap') }}</nav>
            @endif
        </section>
    @endif
</div>
