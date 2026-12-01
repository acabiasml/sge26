@extends('layouts.app')

@section('title', __('Períodos avaliativos'))
@section('page-title', __('Períodos: ').$academicYear->name)

@section('page-actions')
    <a data-navigation-return class="btn btn-sm btn-outline-secondary shadow-sm sge-icon-action" href="{{ route('academic-years.show', $academicYear) }}" aria-label="{{ __('Voltar ao ano letivo') }}" title="{{ __('Voltar ao ano letivo') }}"><i class="fas fa-arrow-left" aria-hidden="true"></i></a>
@endsection

@section('content')
    @php($periods = $academicYear->periods->sortBy('position'))
    @php($errorPeriodId = (int) (old('period_edit_form_id') ?: old('period_form_id')))
    @php($warningPeriodId = (int) data_get(session('assessment_change_warning'), 'period_id', 0))
    @php($currentPeriod = $periods->first(fn ($period) => now()->betweenIncluded($period->starts_at, $period->ends_at)))
    @php($activePeriodId = $errorPeriodId ?: $warningPeriodId ?: ($currentPeriod?->id ?? $periods->first()?->id))
    @php($behaviorClasses = $behaviorEnrollments->pluck('schoolClass')->filter()->unique('id')->sortBy(fn ($class) => mb_strtolower(\Illuminate\Support\Str::ascii($class->name))))

    <nav class="sge-section-nav sge-academic-tabs mb-4" aria-label="{{ __('Áreas dos períodos avaliativos') }}" role="tablist" data-section-tabs data-default-tab="{{ $errors->any() ? 'novo' : 'periodos' }}">
        <a href="#section-contexto" class="sge-section-nav-item" data-academic-tab="contexto" role="tab"><i class="fas fa-info-circle"></i><span>{{ __('Dados do ano letivo') }}</span><small>{{ $periods->count() }} {{ __('períodos') }}</small></a>
        <a href="#section-novo" class="sge-section-nav-item" data-academic-tab="novo" role="tab"><i class="fas fa-plus-circle"></i><span>{{ __('Novo período') }}</span></a>
        <a href="#section-periodos" class="sge-section-nav-item" data-academic-tab="periodos" role="tab"><i class="fas fa-layer-group"></i><span>{{ __('Períodos') }}</span></a>
    </nav>

    <div class="row">
        <div id="section-contexto" class="col-12 mb-4" data-academic-panel="contexto" role="tabpanel">
            <section class="card shadow sge-academic-context sge-period-context" aria-labelledby="period-context-title">
                <div class="card-header py-3"><h2 id="period-context-title" class="h6 m-0 font-weight-bold text-primary">{{ __('Contexto') }}</h2></div>
                <div class="card-body">
                    <div class="sge-context-school-mark"><i class="fas fa-school" aria-hidden="true"></i></div>
                    <h3 class="h6 font-weight-bold">{{ $academicYear->school?->name }}</h3>
                    <p class="small text-muted">{{ $academicYear->name }} · {{ $academicYear->starts_at?->format('d/m/Y') }} {{ __('a') }} {{ $academicYear->ends_at?->format('d/m/Y') }}</p>
                    <div role="group" class="sge-period-context-metrics" aria-label="{{ __('Resumo dos períodos cadastrados') }}">
                        <div><strong>{{ $periods->count() }}</strong><span>{{ __('períodos') }}</span></div>
                        <div><strong>{{ $periods->sum(fn ($period) => $period->schoolDayCount()) }}</strong><span>{{ __('dias nos períodos') }}</span></div>
                        <div><strong>{{ $periods->sum(fn ($period) => $period->assessmentRules->count()) }}</strong><span>{{ __('regras de avaliação') }}</span></div>
                        <div><strong>{{ $periods->filter(fn ($period) => $period->diaryConsolidation?->consolidated)->count() }}/{{ $periods->count() }}</strong><span>{{ __('períodos consolidados') }}</span></div>
                    </div>

                </div>
            </section>
        </div>
        <div id="section-novo" class="col-12 mb-4" data-academic-panel="novo" role="tabpanel">
            <section class="card shadow sge-new-period-panel" aria-labelledby="new-period-title">
                <div class="card-header py-3"><h2 id="new-period-title" class="h6 m-0 font-weight-bold text-primary">{{ __('Novo período avaliativo') }}</h2></div>
                <div class="card-body">
                    @if ($canChangeCalendar)
                        <form method="POST" action="{{ route('academic-years.periods.store', $academicYear) }}">
                            @csrf
                            <div class="row sge-period-form-row">
                                <div class="col-md-4 form-group"><label for="period_name">{{ __('Nome') }}</label><input id="period_name" name="name" class="form-control" placeholder="{{ __('1º Bimestre') }}" required></div>
                                <div class="col-md-2 form-group"><label for="position">{{ __('Ordem') }}</label><input id="position" name="position" type="number" min="1" class="form-control" value="{{ $academicYear->periods->count() + 1 }}" required></div>
                                <div class="col-md-3 form-group"><label for="period_starts_at">{{ __('Início') }}</label><input id="period_starts_at" name="starts_at" type="date" class="form-control" required></div>
                                <div class="col-md-3 form-group"><label for="period_ends_at">{{ __('Fim') }}</label><input id="period_ends_at" name="ends_at" type="date" class="form-control" required></div>
                            </div>
                            <div class="form-group mb-2"><label for="period_notes">{{ __('Observações') }}</label><input id="period_notes" name="notes" class="form-control" placeholder="{{ __('Opcional') }}"></div>
                            <div class="sge-weekday-options mb-3">
                                <input type="checkbox" class="sge-weekday-input" id="period_ignore_saturdays" name="ignore_saturdays" value="1" checked>
                                <label class="sge-weekday-option" for="period_ignore_saturdays"><span class="sge-weekday-icon"><i class="fas fa-calendar-day" aria-hidden="true"></i></span><span><strong>{{ __('Sábados') }}</strong><small>{{ __('Manter como fim de semana.') }}</small></span></label>
                                <input type="checkbox" class="sge-weekday-input" id="period_ignore_sundays" name="ignore_sundays" value="1" checked>
                                <label class="sge-weekday-option" for="period_ignore_sundays"><span class="sge-weekday-icon"><i class="fas fa-calendar-check" aria-hidden="true"></i></span><span><strong>{{ __('Domingos') }}</strong><small>{{ __('Manter como fim de semana.') }}</small></span></label>
                            </div>
                            <div class="custom-control custom-switch mb-3">
                                <input type="checkbox" class="custom-control-input" id="period_allow_diary_entries_outside_period" name="allow_diary_entries_outside_period" value="1" @checked(old('allow_diary_entries_outside_period'))>
                                <label class="custom-control-label" for="period_allow_diary_entries_outside_period">{{ __('Permitir que professores lancem frequência e conteúdo fora das datas deste período') }}</label>
                                <small class="form-text text-muted">{{ __('Os lançamentos continuam limitados aos dias letivos deste ano letivo.') }}</small>
                            </div>
                            <button class="btn btn-primary" type="submit"><i class="fas fa-plus mr-1" aria-hidden="true"></i>{{ __('Criar período') }}</button>
                        </form>
                    @else
                        <p class="mb-0 text-muted">{{ __('Calendário aprovado. Períodos avaliativos estão bloqueados para edição.') }}</p>
                    @endif
                </div>
            </section>
        </div>
    </div>

    <section id="section-periodos" class="card shadow sge-periods-panel" aria-labelledby="periods-title" data-academic-panel="periodos" role="tabpanel">
        <div class="card-header py-3 d-flex align-items-center justify-content-between">
            <h2 id="periods-title" class="h6 m-0 font-weight-bold text-primary">{{ __('Períodos cadastrados') }}</h2>
            <span class="sge-periods-count">{{ $periods->count() }}</span>
        </div>
        <div class="card-body">
            @if($periods->isNotEmpty())
                <div class="sge-period-selector" role="tablist" aria-label="{{ __('Selecionar período avaliativo') }}" data-period-selector data-storage-key="academic-year-{{ $academicYear->id }}-period">
                    @foreach($periods as $selectorPeriod)
                        <button id="period-tab-{{ $selectorPeriod->id }}" type="button" class="sge-period-selector-item {{ $selectorPeriod->id === $activePeriodId ? 'is-active' : '' }}" role="tab" aria-selected="{{ $selectorPeriod->id === $activePeriodId ? 'true' : 'false' }}" tabindex="{{ $selectorPeriod->id === $activePeriodId ? 0 : -1 }}" aria-controls="period-panel-{{ $selectorPeriod->id }}" data-period-target="{{ $selectorPeriod->id }}">
                            <span class="sge-period-selector-order">{{ $selectorPeriod->position }}</span>
                            <span><strong>{{ $selectorPeriod->name }}</strong><small>{{ $selectorPeriod->starts_at?->format('d/m') }} {{ __('a') }} {{ $selectorPeriod->ends_at?->format('d/m/Y') }}</small></span>
                            <span class="badge badge-{{ $selectorPeriod->diaryConsolidation?->consolidated ? 'success' : 'secondary' }}">{{ $selectorPeriod->diaryConsolidation?->consolidated ? __('Consolidado') : __('Aberto') }}</span>
                        </button>
                    @endforeach
                </div>
            @endif
            @forelse ($periods as $period)
                @php($periodSchoolDays = $period->schoolDayCount())
                @php($diarySummaries = $periodDiaryStatus->get($period->id, collect()))
                @php($confirmedDiaries = $diarySummaries->filter(fn ($summary) => $summary['confirmation']?->confirmed)->count())
                @php($pendingDiaries = $diarySummaries->filter(fn ($summary) => $summary['pending']['is_pending'])->count())
                @php($behaviorStatus = $periodBehaviorStatus->get($period->id, ['total' => 0, 'missing' => 0]))
                @php($missingBehaviorGrades = $behaviorStatus['missing'])
                @php($canConsolidatePeriod = $diarySummaries->isNotEmpty() && $confirmedDiaries === $diarySummaries->count() && $pendingDiaries === 0 && $missingBehaviorGrades === 0)
                @php($consolidation = $period->diaryConsolidation)
                @php($useOldForPeriod = (int) old('period_form_id') === $period->id)
                @php($useOldForPeriodEdit = (int) old('period_edit_form_id') === $period->id)
                @php($assessmentErrorKeys = ['assessment_count', 'weights', 'assessment_names', 'recovery_mode', 'recovery_weight', 'recovery_replaced_position'])
                @php($periodHasAssessmentErrors = $useOldForPeriod && collect($assessmentErrorKeys)->contains(fn ($key) => $errors->has($key) || $errors->has($key.'.*')))
                @php($assessmentChangeWarning = session('assessment_change_warning'))
                @php($periodHasAssessmentWarning = (int) ($assessmentChangeWarning['period_id'] ?? 0) === $period->id)
                @php($periodHasEditErrors = $useOldForPeriodEdit && collect(['name', 'position', 'starts_at', 'ends_at', 'notes', 'approved_at', 'closed_at'])->contains(fn ($key) => $errors->has($key)))

                <div id="period-panel-{{ $period->id }}" class="sge-period-card" role="tabpanel" aria-labelledby="period-tab-{{ $period->id }}" tabindex="0" data-period-panel="{{ $period->id }}" @if($period->id !== $activePeriodId) hidden @endif>
                    <div class="sge-period-card-header">
                        <div class="sge-period-card-title">
                            <span class="sge-period-position">
                                <span class="sge-period-position-label">{{ __('Ordem') }}</span>
                                <strong>{{ $period->position }}</strong>
                            </span>
                            <div><strong>{{ $period->name }}</strong><span>{{ $period->starts_at?->format('d/m/Y') }} {{ __('a') }} {{ $period->ends_at?->format('d/m/Y') }}</span></div>
                        </div>
                        <div class="sge-period-card-stats">
                            <span><i class="fas fa-calendar-check" aria-hidden="true"></i>{{ $periodSchoolDays }} {{ __('dias letivos') }}</span>
                            <span><i class="fas fa-clipboard-list" aria-hidden="true"></i>{{ $period->assessmentRules->count() ?: '—' }} {{ __('avaliações') }}</span>
                            <span><i class="fas fa-user-check" aria-hidden="true"></i>{{ $missingBehaviorGrades }} {{ __('comp. pendente(s)') }}</span>
                            <span class="badge badge-{{ $consolidation?->consolidated ? 'success' : 'secondary' }}">{{ $consolidation?->consolidated ? __('Consolidado') : __('Aberto') }}</span>
                        </div>
                        @if ($canChangeCalendar)
                            <form method="POST" action="{{ route('academic-years.periods.destroy', [$academicYear, $period]) }}" data-confirm-message="{{ __('Remover este período?') }}">
                                @csrf @method('DELETE')
                                <button class="btn btn-sm btn-outline-danger sge-icon-action" type="submit" aria-label="{{ __('Remover período') }} {{ $period->name }}" title="{{ __('Remover período') }}"><i class="fas fa-trash-alt" aria-hidden="true"></i></button>
                            </form>
                        @endif
                    </div>

                    @if ($canChangeCalendar)
                        <details class="sge-period-assessments mb-3" @if($periodHasEditErrors) open @endif>
                            <summary>
                                <span><i class="fas fa-edit" aria-hidden="true"></i>{{ __('Editar período') }}</span>
                                <small>{{ __('Nome, ordem, datas e fins de semana') }}</small>
                            </summary>
                            <div class="pt-3">
                                <form method="POST" action="{{ route('academic-years.periods.update', [$academicYear, $period]) }}">
                                    @csrf @method('PUT')
                                    <input type="hidden" name="period_edit_form_id" value="{{ $period->id }}">
                                    @if($periodHasEditErrors)
                                        <div class="alert alert-danger" role="alert">
                                            <strong>{{ __('Não foi possível atualizar este período.') }}</strong>
                                            <ul class="mb-0 pl-3">
                                                @foreach($errors->all() as $message)
                                                    <li>{{ __($message) }}</li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    @endif
                                    <div class="row sge-period-form-row">
                                        <div class="col-md-4 form-group">
                                            <label for="edit_period_name_{{ $period->id }}">{{ __('Nome') }}</label>
                                            <input id="edit_period_name_{{ $period->id }}" name="name" class="form-control" value="{{ $useOldForPeriodEdit ? old('name', $period->name) : $period->name }}" required>
                                        </div>
                                        <div class="col-md-2 form-group">
                                            <label for="edit_period_position_{{ $period->id }}">{{ __('Ordem') }}</label>
                                            <input id="edit_period_position_{{ $period->id }}" name="position" type="number" min="1" max="99" class="form-control" value="{{ $useOldForPeriodEdit ? old('position', $period->position) : $period->position }}" required>
                                        </div>
                                        <div class="col-md-3 form-group">
                                            <label for="edit_period_starts_at_{{ $period->id }}">{{ __('Início') }}</label>
                                            <input id="edit_period_starts_at_{{ $period->id }}" name="starts_at" type="date" class="form-control" value="{{ $useOldForPeriodEdit ? old('starts_at', $period->starts_at?->toDateString()) : $period->starts_at?->toDateString() }}" required>
                                        </div>
                                        <div class="col-md-3 form-group">
                                            <label for="edit_period_ends_at_{{ $period->id }}">{{ __('Fim') }}</label>
                                            <input id="edit_period_ends_at_{{ $period->id }}" name="ends_at" type="date" class="form-control" value="{{ $useOldForPeriodEdit ? old('ends_at', $period->ends_at?->toDateString()) : $period->ends_at?->toDateString() }}" required>
                                        </div>
                                    </div>
                                    <div class="form-group mb-2">
                                        <label for="edit_period_notes_{{ $period->id }}">{{ __('Observações') }}</label>
                                        <input id="edit_period_notes_{{ $period->id }}" name="notes" class="form-control" value="{{ $useOldForPeriodEdit ? old('notes', $period->notes) : $period->notes }}" placeholder="{{ __('Opcional') }}">
                                    </div>
                                    <div class="sge-weekday-options mb-3">
                                        <input type="checkbox" class="sge-weekday-input" id="edit_period_ignore_saturdays_{{ $period->id }}" name="ignore_saturdays" value="1" @checked($useOldForPeriodEdit ? old('ignore_saturdays', $period->ignore_saturdays) : $period->ignore_saturdays)>
                                        <label class="sge-weekday-option" for="edit_period_ignore_saturdays_{{ $period->id }}"><span class="sge-weekday-icon"><i class="fas fa-calendar-day" aria-hidden="true"></i></span><span><strong>{{ __('Sábados') }}</strong><small>{{ __('Manter como fim de semana.') }}</small></span></label>
                                        <input type="checkbox" class="sge-weekday-input" id="edit_period_ignore_sundays_{{ $period->id }}" name="ignore_sundays" value="1" @checked($useOldForPeriodEdit ? old('ignore_sundays', $period->ignore_sundays) : $period->ignore_sundays)>
                                        <label class="sge-weekday-option" for="edit_period_ignore_sundays_{{ $period->id }}"><span class="sge-weekday-icon"><i class="fas fa-calendar-check" aria-hidden="true"></i></span><span><strong>{{ __('Domingos') }}</strong><small>{{ __('Manter como fim de semana.') }}</small></span></label>
                                    </div>
                                    <button class="btn btn-primary" type="submit"><i class="fas fa-save mr-1" aria-hidden="true"></i>{{ __('Salvar período') }}</button>
                                </form>
                            </div>
                        </details>
                    @endif

                    <section class="sge-period-assessments mb-3" aria-labelledby="diary-settings-{{ $period->id }}">
                        <div class="p-3">
                            <h3 id="diary-settings-{{ $period->id }}" class="h6 font-weight-bold text-primary mb-2"><i class="fas fa-calendar-plus mr-1" aria-hidden="true"></i>{{ __('Limites dos lançamentos') }}</h3>
                            <form method="POST" action="{{ route('academic-years.periods.diary-settings.update', [$academicYear, $period]) }}">
                                @csrf @method('PUT')
                                <div class="custom-control custom-switch">
                                    <input type="checkbox" class="custom-control-input" id="allow_diary_entries_outside_period_{{ $period->id }}" name="allow_diary_entries_outside_period" value="1" @checked($period->allow_diary_entries_outside_period)>
                                    <label class="custom-control-label" for="allow_diary_entries_outside_period_{{ $period->id }}">{{ __('Permitir que professores lancem frequência e conteúdo fora das datas deste período') }}</label>
                                </div>
                                <p class="small text-muted mt-2 mb-3">{{ __('Mesmo com a permissão ativa, os lançamentos ficam limitados aos dias letivos deste ano letivo.') }}</p>
                                <button class="btn btn-sm btn-primary" type="submit"><i class="fas fa-save mr-1" aria-hidden="true"></i>{{ __('Salvar limites dos lançamentos') }}</button>
                            </form>
                        </div>
                    </section>

                    <section class="sge-period-assessments mb-3" aria-labelledby="diary-closing-{{ $period->id }}">
                        <div class="p-3">
                            <div class="d-flex justify-content-between align-items-start flex-wrap mb-3">
                                <div>
                                    <h3 id="diary-closing-{{ $period->id }}" class="h6 font-weight-bold text-primary mb-1"><i class="fas fa-check-double mr-1" aria-hidden="true"></i>{{ __('Fechamento dos diários') }}</h3>
                                    <p class="small text-muted mb-0">{{ __('A gestão consolida o período apenas quando todos os diários estiverem confirmados e sem pendências.') }}</p>
                                </div>
                                <div class="sge-action-buttons mt-2 mt-md-0">
                                    @if($consolidation?->consolidated)
                                        <button class="btn btn-sm btn-outline-warning" type="button" data-toggle="collapse" data-target="#reopen-period-{{ $period->id }}" aria-expanded="false" aria-controls="reopen-period-{{ $period->id }}"><i class="fas fa-unlock mr-1" aria-hidden="true"></i>{{ __('Reabrir') }}</button>
                                    @else
                                        <form method="POST" action="{{ route('academic-years.periods.diaries.consolidate', [$academicYear, $period]) }}">
                                            @csrf
                                            <button class="btn btn-sm btn-success" type="submit" @disabled(! $canConsolidatePeriod)><i class="fas fa-check-double mr-1" aria-hidden="true"></i>{{ __('Consolidar período') }}</button>
                                        </form>
                                    @endif
                                </div>
                            </div>

                            <div role="group" class="sge-period-context-metrics mb-3" aria-label="{{ __('Resumo do fechamento dos diários') }}">
                                <div><strong>{{ $diarySummaries->count() }}</strong><span>{{ __('diários') }}</span></div>
                                <div><strong>{{ $confirmedDiaries }}</strong><span>{{ __('confirmados') }}</span></div>
                                <div><strong>{{ $pendingDiaries }}</strong><span>{{ __('com pendência') }}</span></div>
                                <div><strong>{{ $missingBehaviorGrades }}</strong><span>{{ __('comportamentos pendentes') }}</span></div>
                                <div><strong>{{ max(0, $diarySummaries->count() - $confirmedDiaries) }}</strong><span>{{ __('aguardando') }}</span></div>
                            </div>

                            @if($consolidation?->consolidated)
                                <p class="small text-success mb-2"><i class="fas fa-check-circle mr-1" aria-hidden="true"></i>{{ __('Consolidado em') }} {{ $consolidation->consolidated_at?->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }} {{ __('por') }} {{ $consolidation->consolidatedBy?->full_name ?? __('gestão') }}.</p>
                                <div class="collapse" id="reopen-period-{{ $period->id }}">
                                    <form method="POST" action="{{ route('academic-years.periods.diaries.reopen', [$academicYear, $period]) }}" class="border rounded p-3 mb-3">
                                        @csrf
                                        <label for="period_reopen_reason_{{ $period->id }}">{{ __('Motivo da reabertura') }}</label>
                                        <div class="input-group"><input id="period_reopen_reason_{{ $period->id }}" name="reopen_reason" class="form-control" required><div class="input-group-append"><button class="btn btn-warning" type="submit">{{ __('Confirmar reabertura') }}</button></div></div>
                                    </form>
                                </div>
                            @elseif(! $canConsolidatePeriod)
                                <p class="small text-muted mb-2">{{ __('Ainda há diários aguardando confirmação ou com pendências.') }}</p>
                            @endif

                            @if($consolidation?->reopened_at && ! $consolidation?->consolidated)
                                <p class="small text-warning mb-2"><i class="fas fa-history mr-1" aria-hidden="true"></i>{{ __('Reaberto em') }} {{ $consolidation->reopened_at?->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }} {{ __('por') }} {{ $consolidation->reopenedBy?->full_name ?? __('gestão') }}: {{ $consolidation->reopen_reason }}</p>
                            @endif

                            <details>
                                <summary><span><i class="fas fa-list-check" aria-hidden="true"></i>{{ __('Ver diários deste período') }}</span><small>{{ $diarySummaries->count() }} {{ __('registros') }}</small></summary>
                                <div class="table-responsive mt-3">
                                    <x-livewire-table>
                                    <table class="table table-sm table-bordered mb-0">
                                        <thead><tr><th>{{ __('Turma') }}</th><th>{{ __('Componente') }}</th><th>{{ __('Docência') }}</th><th>{{ __('Situação') }}</th><th>{{ __('Pendências') }}</th><th>{{ __('Ações') }}</th></tr></thead>
                                        <tbody>
                                            @forelse($diarySummaries as $summary)
                                                @php($assignment = $summary['assignment'])
                                                <tr>
                                                    <td>{{ $assignment->schoolClass?->name }}</td>
                                                    <td>{{ $assignment->component?->name }}</td>
                                                    <td>{{ $assignment->teacher?->full_name ?? __('Não definida') }}</td>
                                                    <td><span class="badge badge-{{ $summary['confirmation']?->confirmed ? 'success' : 'warning' }}">{{ $summary['confirmation']?->confirmed ? __('Confirmado') : __('Em aberto') }}</span></td>
                                                    <td class="small">{{ count($summary['pending']['attendance_without_content']) }} {{ __('freq. sem conteúdo ·') }} {{ count($summary['pending']['content_without_attendance']) }} {{ __('conteúdo sem freq. ·') }} {{ $summary['pending']['missing_grades'] }} {{ __('notas') }}</td>
                                                    <td>
                                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('teacher-diaries.show', [$assignment->schoolClass, $assignment->component, 'period' => $period->id]) }}"><i class="fas fa-eye mr-1" aria-hidden="true"></i>{{ __('Abrir') }}</a>
                                                        <a target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary" href="{{ route('teacher-diaries.pdf', [$assignment->schoolClass, $assignment->component, 'period' => $period->id]) }}"><i class="fas fa-file-pdf mr-1" aria-hidden="true"></i>PDF</a>
                                                    </td>
                                                </tr>
                                            @empty
                                                <tr><td colspan="6">{{ __('Nenhum diário ativo neste período.') }}</td></tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                    </x-livewire-table>
                                </div>
                            </details>
                        </div>
                    </section>

                    <details class="sge-period-assessments mb-3">
                        <summary>
                            <span><i class="fas fa-user-check" aria-hidden="true"></i>{{ __('Comportamento dos estudantes') }}</span>
                            <small>{{ $behaviorStatus['total'] }} {{ __('estudante(s) ·') }} {{ $missingBehaviorGrades }} {{ __('pendente(s)') }}</small>
                        </summary>
                        <div class="pt-3">
                            @if($behaviorEnrollments->isEmpty())
                                <p class="text-muted mb-0">{{ __('Nenhuma matrícula ativa para lançamento de comportamento neste ano letivo.') }}</p>
                            @else
                                <form method="POST" action="{{ route('academic-years.periods.behavior.update', [$academicYear, $period]) }}">
                                    @csrf @method('PUT')
                                    <div class="form-group">
                                        <label for="behavior-class-filter-{{ $period->id }}">{{ __('Filtrar por turma') }}</label>
                                        <select id="behavior-class-filter-{{ $period->id }}" class="form-control" data-behavior-class-filter aria-controls="behavior-rows-{{ $period->id }}">
                                            <option value="">{{ __('Todas as turmas') }}</option>
                                            @foreach($behaviorClasses as $behaviorClass)
                                                <option value="{{ $behaviorClass->id }}">{{ $behaviorClass->name }}</option>
                                            @endforeach
                                        </select>
                                        <p class="small text-muted mt-1 mb-0" data-behavior-filter-status role="status" aria-live="polite"></p>
                                    </div>
                                    <div class="table-responsive">
                                        <x-livewire-table>
                                        <table class="table table-sm table-bordered">
                                            <thead>
                                                <tr>
                                                    <th>{{ __('Estudante') }}</th>
                                                    <th>{{ __('Turma') }}</th>
                                                    <th style="width: 160px;">{{ __('Nota') }}</th>
                                                    <th>{{ __('Observações') }}</th>
                                                </tr>
                                            </thead>
                                            <tbody id="behavior-rows-{{ $period->id }}">
                                                @foreach($behaviorEnrollments as $behaviorEnrollment)
                                                    @php($behaviorGrade = $behaviorGrades->get($period->id.'-'.$behaviorEnrollment->id))
                                                    <tr data-behavior-class-id="{{ $behaviorEnrollment->school_class_id }}">
                                                        <td>{{ $behaviorEnrollment->student?->full_name }}</td>
                                                        <td>{{ $behaviorEnrollment->schoolClass?->name }}</td>
                                                        <td>
                                                            <label class="sr-only" for="behavior_score_{{ $period->id }}_{{ $behaviorEnrollment->id }}">{{ __('Comportamento de') }} {{ $behaviorEnrollment->student?->full_name }}</label>
                                                            <input id="behavior_score_{{ $period->id }}_{{ $behaviorEnrollment->id }}" name="behavior_scores[{{ $behaviorEnrollment->id }}]" data-mask="decimal" inputmode="decimal" class="form-control form-control-sm" value="{{ old('behavior_scores.'.$behaviorEnrollment->id, $behaviorGrade?->score) }}">
                                                        </td>
                                                        <td>
                                                            <label class="sr-only" for="behavior_notes_{{ $period->id }}_{{ $behaviorEnrollment->id }}">{{ __('Observações de comportamento de') }} {{ $behaviorEnrollment->student?->full_name }}</label>
                                                            <input id="behavior_notes_{{ $period->id }}_{{ $behaviorEnrollment->id }}" name="behavior_notes[{{ $behaviorEnrollment->id }}]" class="form-control form-control-sm" value="{{ old('behavior_notes.'.$behaviorEnrollment->id, $behaviorGrade?->notes) }}">
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                        </x-livewire-table>
                                    </div>
                                    <div class="sge-form-actions">
                                        <button class="btn btn-primary" type="submit" @disabled($consolidation?->consolidated)>
                                            <i class="fas fa-save mr-1" aria-hidden="true"></i>{{ __('Salvar comportamento') }}
                                        </button>
                                    </div>
                                    @if($consolidation?->consolidated)
                                        <p class="small text-muted mt-2 mb-0">{{ __('Período consolidado. Reabra o período antes de alterar comportamento.') }}</p>
                                    @endif
                                </form>
                            @endif
                        </div>
                    </details>

                    <details class="sge-period-assessments" data-assessment-rules-form @if($periodHasAssessmentErrors || $periodHasAssessmentWarning) open @endif>
                        <summary><span><i class="fas fa-sliders-h" aria-hidden="true"></i>{{ __('Configurar avaliações e recuperação') }}</span><small>{{ __('Regras aplicadas aos diários') }}</small></summary>
                        <div class="pt-3">
                            <form method="POST" action="{{ route('academic-years.periods.assessment-rules.update', [$academicYear, $period]) }}">
                                @csrf @method('PUT')
                                <input type="hidden" name="period_form_id" value="{{ $period->id }}">
                                @if($periodHasAssessmentErrors)
                                    <div class="alert alert-danger" role="alert">
                                        <strong>{{ __('Não foi possível salvar as configurações deste período.') }}</strong>
                                        <ul class="mb-0 pl-3">
                                            @foreach($errors->all() as $message)
                                                <li>{{ __($message) }}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif
                                @if($periodHasAssessmentWarning)
                                    <div class="alert alert-warning" role="alert" aria-labelledby="assessment-warning-title-{{ $period->id }}">
                                        <strong id="assessment-warning-title-{{ $period->id }}" class="d-block mb-1">{{ __('Há dados cadastrados nesta forma de avaliação.') }}</strong>
                                        <p class="mb-2">{{ __('A alteração apagará') }} {{ $assessmentChangeWarning['grade_count'] }} {{ __('nota(s) lançada(s) e recriará as avaliações deste período. Conteúdos, chamadas e faltas não serão apagados.') }}</p>
                                        <div class="custom-control custom-checkbox">
                                            <input class="custom-control-input" id="confirm_delete_assessment_data_{{ $period->id }}" type="checkbox" name="confirm_delete_assessment_data" value="1" required>
                                            <label class="custom-control-label" for="confirm_delete_assessment_data_{{ $period->id }}">{{ __('Sim, quero continuar e apagar esses lançamentos.') }}</label>
                                        </div>
                                    </div>
                                @endif
                                @php($ruleCount = max(1, (int) ($useOldForPeriod ? old('assessment_count') : ($period->assessmentRules->max('position') ?? 1))))
                                <div class="sge-assessment-workspace">
                                    <div class="sge-assessment-intro">
                                        <div>
                                            <strong>{{ __('Plano de avaliação') }}</strong>
                                            <span>{{ __('Essas regras aparecem para todas as turmas e componentes deste período.') }}</span>
                                        </div>
                                        <div class="form-group mb-0">
                                            <label for="assessment_count_{{ $period->id }}">{{ __('Quantidade') }}</label>
                                            <select id="assessment_count_{{ $period->id }}" name="assessment_count" class="form-control" data-assessment-count>
                                                @for($count = 1; $count <= 10; $count++)
                                                    <option value="{{ $count }}" @selected($ruleCount === $count)>{{ $count }}</option>
                                                @endfor
                                            </select>
                                        </div>
                                    </div>
                                    <div role="group" class="sge-assessment-grid" aria-label="{{ __('Avaliações do período') }} {{ $period->name }}">
                                        @for($position = 1; $position <= 10; $position++)
                                            @php($rule = $period->assessmentRules->firstWhere('position', $position))
                                            <div data-assessment-weight="{{ $position }}">
                                                <div class="sge-assessment-definition">
                                                    <span class="sge-assessment-number" aria-hidden="true">{{ $position }}</span>
                                                    <div>
                                                        <label for="assessment_name_{{ $period->id }}_{{ $position }}">{{ __('Nome da avaliação') }}</label>
                                                        <input id="assessment_name_{{ $period->id }}_{{ $position }}" name="assessment_names[]" class="form-control" value="{{ $useOldForPeriod ? old('assessment_names.'.($position - 1), $rule?->name ?? 'Avaliação '.$position) : ($rule?->name ?? 'Avaliação '.$position) }}">
                                                    </div>
                                                    <div>
                                                        <label for="weight_{{ $period->id }}_{{ $position }}">{{ __('Peso') }}</label>
                                                        <input id="weight_{{ $period->id }}_{{ $position }}" name="weights[]" data-mask="digits" data-mask-max="3" inputmode="numeric" pattern="[0-9]*" maxlength="3" autocomplete="off" class="form-control" value="{{ $useOldForPeriod ? old('weights.'.($position - 1), $rule?->weight ?? 10) : ($rule?->weight ?? 10) }}">
                                                    </div>
                                                </div>
                                            </div>
                                        @endfor
                                    </div>
                                </div>
                                <fieldset class="sge-recovery-options">
                                    <legend>{{ __('Recuperação') }}</legend>
                                    @php($recoveryMode = $useOldForPeriod ? old('recovery_mode', $period->recovery_mode ?? \App\Models\AcademicPeriod::RECOVERY_NONE) : ($period->recovery_mode ?? \App\Models\AcademicPeriod::RECOVERY_NONE))
                                    @foreach(\App\Models\AcademicPeriod::RECOVERY_MODE_LABELS as $mode => $label)
                                        <div class="custom-control custom-radio sge-recovery-choice"><input class="custom-control-input" id="recovery_{{ $period->id }}_{{ $mode }}" type="radio" name="recovery_mode" value="{{ $mode }}" @checked($recoveryMode === $mode) data-recovery-mode><label class="custom-control-label" for="recovery_{{ $period->id }}_{{ $mode }}">{{ __($label) }}</label></div>
                                    @endforeach
                                    <div class="row mt-2" data-recovery-details>
                                        <div class="col-md-4 form-group" data-recovery-weight><label for="recovery_weight_{{ $period->id }}">{{ __('Peso da recuperação') }}</label><input id="recovery_weight_{{ $period->id }}" name="recovery_weight" data-mask="digits" data-mask-max="3" inputmode="numeric" autocomplete="off" class="form-control" value="{{ $useOldForPeriod ? old('recovery_weight', $period->recovery_weight ?? 1) : ($period->recovery_weight ?? 1) }}"></div>
                                        <div class="col-md-5 form-group" data-recovery-replace><label for="recovery_replace_{{ $period->id }}">{{ __('Avaliação substituída') }}</label><select id="recovery_replace_{{ $period->id }}" name="recovery_replaced_position" class="form-control"><option value="">{{ __('Selecione') }}</option>@for($position=1;$position<=10;$position++)<option value="{{ $position }}" @selected((int) ($useOldForPeriod ? old('recovery_replaced_position', $period->recoveryReplacedRule?->position ?? 1) : ($period->recoveryReplacedRule?->position ?? 1)) === $position) data-recovery-option="{{ $position }}">{{ __('Avaliação') }} {{ $position }}</option>@endfor</select></div>
                                    </div>
                                </fieldset>
                                <button class="btn btn-primary" type="submit"><i class="fas fa-save mr-1" aria-hidden="true"></i>{{ __('Salvar configuração') }}</button>
                            </form>
                        </div>
                    </details>
                </div>
            @empty
                <div class="sge-empty-state"><i class="fas fa-layer-group" aria-hidden="true"></i><p>{{ __('Nenhum período avaliativo cadastrado.') }}</p></div>
            @endforelse
        </div>
    </section>
@endsection

@push('scripts')
<script>
document.querySelectorAll('[data-period-selector]').forEach((selector) => {
    const buttons = Array.from(selector.querySelectorAll('[data-period-target]'));
    const panels = Array.from(document.querySelectorAll('[data-period-panel]'));
    const storageKey = selector.dataset.storageKey;
    const showPeriod = (periodId, remember = true) => {
        if (!panels.some((panel) => panel.dataset.periodPanel === periodId)) return;
        buttons.forEach((button) => {
            const active = button.dataset.periodTarget === periodId;
            button.classList.toggle('is-active', active);
            button.setAttribute('aria-selected', active ? 'true' : 'false');
            button.tabIndex = active ? 0 : -1;
        });
        panels.forEach((panel) => { panel.hidden = panel.dataset.periodPanel !== periodId; });
        if (remember) sessionStorage.setItem(storageKey, periodId);
    };
    buttons.forEach((button, index) => {
        button.addEventListener('click', () => showPeriod(button.dataset.periodTarget));
        button.addEventListener('keydown', (event) => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;

            event.preventDefault();
            let nextIndex = (index + (event.key === 'ArrowRight' ? 1 : -1) + buttons.length) % buttons.length;
            if (event.key === 'Home') nextIndex = 0;
            if (event.key === 'End') nextIndex = buttons.length - 1;
            const next = buttons[nextIndex];
            showPeriod(next.dataset.periodTarget);
            next.focus();
        });
    });
    const forcedPanel = panels.find((panel) => panel.querySelector('.alert-danger, [data-assessment-rules-form][open]'));
    const savedPeriod = sessionStorage.getItem(storageKey);
    showPeriod(forcedPanel?.dataset.periodPanel || savedPeriod || buttons[0]?.dataset.periodTarget, false);
});

document.querySelectorAll('[data-behavior-class-filter]').forEach((filter) => {
    const form = filter.closest('form');
    const rows = Array.from(form.querySelectorAll('[data-behavior-class-id]'));
    const status = form.querySelector('[data-behavior-filter-status]');
    const storageKey = `sge-behavior-class-filter-${filter.id}`;
    const savedClass = sessionStorage.getItem(storageKey);
    if (savedClass && Array.from(filter.options).some((option) => option.value === savedClass)) filter.value = savedClass;

    const sync = () => {
        let visibleCount = 0;
        rows.forEach((row) => {
            const visible = !filter.value || row.dataset.behaviorClassId === filter.value;
            row.hidden = !visible;
            row.querySelectorAll('input').forEach((input) => { input.disabled = !visible; });
            if (visible) visibleCount++;
        });
        status.textContent = `${visibleCount} ${visibleCount === 1 ? @js(__('estudante exibido')) : @js(__('estudantes exibidos'))}`;
        sessionStorage.setItem(storageKey, filter.value);
    };

    filter.addEventListener('change', sync);
    sync();
});

document.querySelectorAll('[data-assessment-rules-form]').forEach((container) => {
    const form = container.querySelector('form');
    const scrollKey = 'sge-academic-assessment-scroll-{{ $academicYear->id }}';
    if (form) {
        form.addEventListener('submit', () => {
            sessionStorage.setItem(scrollKey, String(window.scrollY || document.documentElement.scrollTop || 0));
        });
    }

    const count = container.querySelector('[data-assessment-count]');
    const sync = () => {
        const selectedCount = Number(count.value || 0);
        container.querySelectorAll('[data-assessment-weight]').forEach((field) => {
            const visible = Number(field.dataset.assessmentWeight) <= selectedCount;
            field.hidden = !visible;
            field.querySelectorAll('input, select, textarea').forEach((input) => {
                input.disabled = !visible;
                if (visible && input.dataset.mask === 'digits') {
                    input.value = input.value.replace(/\D/g, '').slice(0, Number(input.dataset.maskMax || 255));
                }
            });
        });
        container.querySelectorAll('[data-recovery-option]').forEach((option) => { const available = Number(option.dataset.recoveryOption) <= selectedCount; option.hidden = !available; option.disabled = !available; });
        if (selectedCount === 0) {
            const noRecovery = container.querySelector('[data-recovery-mode][value="none"]');
            if (noRecovery) {
                noRecovery.checked = true;
            }
            container.querySelectorAll('[data-recovery-mode]').forEach((input) => {
                input.disabled = input.value !== 'none';
            });
        } else {
            container.querySelectorAll('[data-recovery-mode]').forEach((input) => {
                input.disabled = false;
            });
        }
        syncRecovery();
    };
    const syncRecovery = () => {
        const mode = container.querySelector('[data-recovery-mode]:checked')?.value;
        const weight = container.querySelector('[data-recovery-weight]');
        const replacement = container.querySelector('[data-recovery-replace]');
        weight.hidden = mode !== 'weighted';
        replacement.hidden = mode !== 'replace_assessment';
        weight.querySelector('input').disabled = mode !== 'weighted';
        replacement.querySelector('select').disabled = mode !== 'replace_assessment';
    };
    count.addEventListener('change', sync);
    container.querySelectorAll('[data-recovery-mode]').forEach((input) => input.addEventListener('change', syncRecovery));
    sync();
    syncRecovery();
});

window.addEventListener('load', () => {
    const scrollKey = 'sge-academic-assessment-scroll-{{ $academicYear->id }}';
    const savedY = Number(sessionStorage.getItem(scrollKey));
    if (Number.isFinite(savedY) && savedY >= 0) {
        requestAnimationFrame(() => {
            window.scrollTo({ top: savedY, left: 0, behavior: 'auto' });
            sessionStorage.removeItem(scrollKey);
        });
    }
});
</script>
@endpush
