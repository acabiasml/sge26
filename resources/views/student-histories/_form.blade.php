@push('styles')
    <link href="{{ asset('template/css/sge-history-editor.css') }}?v={{ filemtime(public_path('template/css/sge-history-editor.css')) }}" rel="stylesheet">
@endpush

@php
    $draft = $draft ?? null;
    $draftInput = $draft?->payload ?? [];
    $draftConflict = $draft && $history->exists && $draft->history_version !== $historyVersion;
    $curriculumOnly = $curriculumOnly ?? false;
    $manualOnly = $manualOnly ?? false;
    $history->loadMissing(['years.records', 'components.records.year', 'components.catalogEntries']);
    $editableYears = $manualOnly ? $history->years->filter(fn ($year) => $year->source !== 'system')->values() : $history->years->values();
    $catalogStage = \App\Support\CurriculumAreaStage::historyStage($history) ?: 'fundamental';
    $historyCatalogs = \App\Support\HistoryCurriculumCatalog::all();
    $modalityOptions = \App\Models\AcademicCourse::MODALITY_LABELS;
    $defaultYearCount = match ($history->education_stage) {
        'fundamental' => 9,
        'medio' => 3,
        default => 1,
    };
    $defaultYears = collect(range(1, $defaultYearCount))->map(fn ($number) => [
        'label' => $number.'º Ano', 'year' => '', 'stage' => $history->stage ?: '', 'modality' => 'Regular',
        'grade_phase' => $number.'º Ano', 'grade_number' => $history->education_stage ? $number : null,
        'school_name' => '', 'city' => '', 'state' => '', 'country' => 'Brasil',
        'transcript_mode' => 'detailed', 'final_result' => '', 'workload_hours' => '', 'school_days' => '',
        'attendance_label' => '', 'minimum_attendance_percentage' => '', 'notes' => '',
    ])->all();
    $registeredSystemGrades = $history->years->where('source', 'system')
        ->map(fn ($year) => app(\App\Support\StudentAcademicHistoryCompleteness::class)->gradeNumber((string) $year->grade_phase, $history->education_stage))
        ->filter()->all();
    $firstManualYear = collect($defaultYears)->first(fn ($year, $index) => ! in_array($index + 1, $registeredSystemGrades, true))
        ?? array_merge($defaultYears[0], ['label' => '', 'grade_phase' => '']);
    $yearsInput = collect(old('years', $draftInput['years'] ?? ($history->exists && $editableYears->isNotEmpty()
        ? $editableYears->map(fn ($year) => [
            'id' => $year->id,
            'label' => $year->label,
            'source' => $year->source,
            'student_enrollment_id' => $year->student_enrollment_id,
            'year' => $year->year,
            'stage' => $year->stage,
            'modality' => $year->modality,
            'grade_phase' => $year->grade_phase,
            'grade_number' => $year->grade_number ?: app(\App\Support\StudentAcademicHistoryCompleteness::class)->gradeNumber((string) $year->grade_phase, $history->education_stage ?: match ($year->stage) { 'Ensino Médio' => 'medio', default => 'fundamental' }),
            'imported_from_history_year_id' => $year->imported_from_history_year_id,
            'school_name' => $year->school_name,
            'school_authorization' => $year->school_authorization,
            'source_document' => $year->source_document,
            'city' => $year->city,
            'state' => $year->state,
            'country' => $year->country,
            'transcript_mode' => $year->transcript_mode,
            'final_result' => $year->displayedFinalResult(),
            'workload_hours' => $year->workload_hours,
            'summary_score' => $year->summary_assessment['score'] ?? null,
            'formation_workload_hours' => $year->summary_assessment['block_hours'] ?? \App\Support\HistoryFormationWorkloads::yearHours($history, $year),
            'school_days' => $year->school_days,
            'attendance_label' => $year->attendance_label,
            'minimum_attendance_percentage' => $year->minimum_attendance_percentage,
            'notes' => $year->notes,
        ])->all()
        : ($manualOnly ? [$firstManualYear] : $defaultYears))))->values();

    $yearComponentsInput = [];
    foreach ($yearsInput as $yearIndex => $yearInput) {
        $savedYear = $editableYears->firstWhere('id', $yearInput['id'] ?? null);
        $yearComponentsInput[$yearIndex] = collect($history->components)->map(function ($component) use ($yearInput, $savedYear) {
            $record = $component->records->firstWhere('student_academic_history_year_id', $yearInput['id'] ?? null);
            if (! $record) return null;
            $separate = $savedYear?->summaryComponent((string) $component->formation, (string) $component->name);

            return [
                'formation' => $component->formation, 'knowledge_area' => $component->knowledge_area,
                'name' => $component->name, 'module_label' => $component->module_label, 'regulatory_reference' => $component->regulatory_reference,
                'separate_score' => $separate['score'] ?? null,
                'separate_hours' => isset($separate['hours']) ? number_format($separate['hours'], 2, ',', '') : null,
                'record' => $record->only(['score_label', 'score_numeric', 'workload_hours', 'completed_workload_hours', 'frequency_label', 'frequency_percentage', 'absences', 'result']),
            ];
        })->filter()->values()->all();
    }
    $yearComponentsInput = old('year_components', $draft ? ($draftInput['year_components'] ?? []) : $yearComponentsInput);

    $historyEditorConfig = [
    'fixedStage' => $history->education_stage ?: '',
    'stageLabels' => \App\Models\AcademicCourse::STAGE_LABELS,
    'catalogs' => $historyCatalogs,
    'formations' => collect(['fundamental', 'medio', 'tecnico'])->mapWithKeys(fn ($stage) => [$stage => \App\Support\HistoryCurriculumCatalog::formations($stage)])->all(),
    'errors' => $errors->keys(),
    'sessionUrl' => route('student-histories.editor-session'),
    'userId' => (int) auth()->id(),
    'sessionExpired' => __('Sua sessão expirou. Os dados digitados continuam nesta aba. Entre novamente e depois clique em salvar.'),
    'differentUser' => __('Entre com a mesma conta com que abriu o histórico e depois clique em salvar.'),
    'saveError' => __('Não foi possível confirmar o salvamento. Confira o histórico em outra aba antes de enviar novamente.'),
    'saving' => __('Salvando…'),
    'draftUrl' => $history->exists ? route('people.histories.edit-draft', [$person, $history]) : route('people.histories.create-draft', $person),
    'draftSavedAt' => $draft?->updated_at?->toIso8601String(),
    'draftIdle' => __('Salvamento automático do rascunho ativado'),
    'draftPending' => __('Rascunho com alterações pendentes'),
    'draftSaving' => __('Salvando rascunho…'),
    'draftSaved' => __('Rascunho salvo automaticamente em :data'),
    'draftRestored' => __('Rascunho recuperado, salvo em :data'),
    'draftError' => __('O rascunho ainda não foi salvo. Tente novamente.'),
    'draftSession' => __('Sessão expirada. Entre novamente para salvar o rascunho.'),
    'draftConflict' => __('O rascunho mudou em outra aba. Confira o rascunho mais recente antes de continuar.'),
    'draftDiscard' => __('Descartar o rascunho deste histórico?'),
    'select' => __('Selecione'), 'newYear' => __('Novo ano'), 'preview' => __('Preencha os dados deste ano'),
    'empty' => __('Nenhum componente cadastrado neste ano.'),
    'components' => __('Notas e componentes'), 'globalComponents' => __('Componentes do global'), 'area' => __('Área'),
    'confirmRemove' => __('Remover este ano e suas notas transcritas ao salvar o histórico?'),
    'formationLabels' => collect(['Formação Geral Básica', 'Parte Complementar', 'Parte Diversificada', 'Itinerário Formativo', 'Formação Técnica Profissional'])->mapWithKeys(fn ($value) => [$value => __($value)])->all(),
];

@endphp

<section class="sge-history-workspace mb-4" aria-label="{{ __('Cadastro de histórico escolar') }}">
    <input type="hidden" name="_history_editor_user" value="{{ auth()->id() }}">
    <input type="hidden" name="history_draft_revision" value="{{ $draft?->revision }}">
    <input type="hidden" name="formation_totals_present" value="1">
    <input type="hidden" name="year_components_present" value="1">
    <input type="hidden" name="summary_grades_present" value="1">
    <input type="hidden" name="global_components_present" value="1">
    <input type="hidden" name="is_unified" value="{{ old('is_unified', $history->is_unified) ? 1 : 0 }}">
    @if($curriculumOnly)
        <input type="hidden" name="title" value="{{ $history->title }}">
        <input type="hidden" name="stage" value="{{ $history->stage }}">
        <input type="hidden" name="school_id" value="{{ $history->school_id }}">
        <input type="hidden" name="legal_basis" value="{{ $history->legal_basis }}">
        <input type="hidden" name="notes" value="{{ $history->notes }}">
        <input type="hidden" name="issued_place" value="{{ $history->issued_place }}">
        <input type="hidden" name="issued_date" value="{{ $history->issued_date?->toDateString() }}">
        @if($history->active)<input type="hidden" name="active" value="1">@endif
    @endif
    <div class="sge-history-draft-indicator" data-history-draft-indicator data-state="idle" hidden>
        <i class="fas fa-cloud" data-history-draft-icon aria-hidden="true"></i>
        <div>
            <div class="font-weight-bold" data-history-draft-status role="status" aria-live="polite" aria-atomic="true"></div>
            <div class="small">{{ __('Ao terminar, clique em Salvar histórico.') }}</div>
            <a href="{{ route('login') }}" target="_blank" rel="noopener" data-history-draft-login hidden>{{ __('Entrar em outra aba') }}</a>
            <button type="button" class="btn btn-link btn-sm p-0" data-history-draft-retry hidden>{{ __('Tentar salvar o rascunho') }}</button>
        </div>
    </div>
    <div class="sge-history-main" style="grid-column: 1 / -1;">
        @if($draftConflict)
            <p class="alert alert-warning">{{ __('O histórico mudou desde este rascunho. Confira o histórico atual em outra aba antes de descartar o rascunho ou refazer as alterações.') }}</p>
        @endif
        @unless($curriculumOnly)
            <details class="small mb-4">
                <summary class="text-primary">{{ __('Como preencher') }}</summary>
                <div class="text-muted mt-2">
                    <p>{{ __('Abra o bloco de cada ano para preencher a escola, o resultado e os componentes daquele ano.') }}</p>
                    <p>{{ __('Selecione o tipo de transcrição em cada ano. No modo global, indique os componentes cursados e informe as cargas horárias que constarem no documento.') }}</p>
                </div>
            </details>
            @if($schools->count() === 1)
                <input type="hidden" name="school_id" value="{{ $schools->first()->id }}">
                <p class="small text-muted">{{ __('Escola emissora:') }} {{ $schools->first()->name }}</p>
            @else
                <div class="form-group">
                    <label for="school_id">{{ __('Escola que emitirá o histórico') }}</label>
                    <select id="school_id" name="school_id" class="form-control @error('school_id') is-invalid @enderror" required>
                        <option value="">{{ __('Selecione a escola') }}</option>
                        @foreach($schools as $school)
                            <option value="{{ $school->id }}" @selected((string) old('school_id', $draftInput['school_id'] ?? null) === (string) $school->id)>{{ $school->name }}</option>
                        @endforeach
                    </select>
                    @error('school_id') <div class="invalid-feedback">{{ __($message) }}</div> @enderror
                </div>
            @endif
        @endunless
        <section class="card shadow sge-panel-card mb-4 sge-history-editor-section">
            <div class="sge-panel-header">
                <div>
                    <h2>{{ __('Anos cursados') }}</h2>
                    <p>{{ $manualOnly ? __('Abra um ano para conferir as informações da escola de origem.') : __('Abra um ano por vez para revisar a série e os dados da escola de origem.') }}</p>
                </div>
                <button class="btn btn-sm btn-outline-primary" type="button" data-add-history-year>
                    <i class="fas fa-plus mr-1" aria-hidden="true"></i>{{ __('Adicionar ano') }}
                </button>
            </div>
            <div class="card-body">
                <x-livewire-table per-page="0">
                <div id="history-years" class="sge-history-year-grid" aria-label="{{ __('Anos cadastrados') }}">
                    @foreach($yearsInput as $yearIndex => $year)
                        <details class="sge-history-year-card" data-history-year name="history-year" @if(!empty($year['id'])) id="history-year-{{ $year['id'] }}" @endif>
                            <summary class="sge-history-year-summary">
                                <span class="sge-history-year-marker" aria-hidden="true"><i class="fas fa-calendar-alt"></i></span>
                                <span class="sge-history-year-summary-text">
                                    <strong>{{ filled($year['grade_phase'] ?? null) ? $year['grade_phase'] : __('Ano ').($yearIndex + 1) }}</strong>
                                    <small data-history-year-preview>{{ collect([$year['year'] ?? null, $year['school_name'] ?? null, filled($year['workload_hours'] ?? null) ? ($year['workload_hours'].' h') : null])->filter()->join(' · ') ?: __('Preencha os dados deste ano') }}</small>
                                </span>
                                <i class="fas fa-chevron-down sge-history-year-chevron" aria-hidden="true"></i>
                            </summary>
                            <div class="sge-history-year-body">
                            <input type="hidden" name="years[{{ $yearIndex }}][id]" value="{{ $year['id'] ?? '' }}">
                            <input type="hidden" name="years[{{ $yearIndex }}][source]" value="{{ $year['source'] ?? 'manual' }}">
                            <input type="hidden" name="years[{{ $yearIndex }}][student_enrollment_id]" value="{{ $year['student_enrollment_id'] ?? '' }}">
                            <input type="hidden" name="years[{{ $yearIndex }}][imported_from_history_year_id]" value="{{ $year['imported_from_history_year_id'] ?? '' }}">
                            <fieldset class="sge-history-year-fields">
                                <legend>{{ __('Identificação do ano') }}</legend>
                            <div class="form-row">
                                <div class="form-group col-md-3">
                                    <label>{{ __('Ano civil') }}</label>
                                    <input name="years[{{ $yearIndex }}][year]" data-mask="year" inputmode="numeric" autocomplete="off" class="form-control" value="{{ $year['year'] ?? '' }}" required>
                                </div>
                                <div class="form-group col-md-6">
                                    <label>{{ __('Série/Fase no documento recebido') }}</label>
                                    <input name="years[{{ $yearIndex }}][grade_phase]" class="form-control" value="{{ $year['grade_phase'] ?? '' }}" required>
                                </div>
                                <div class="form-group col-md-3">
                                    <label>{{ __('Ano escolar correspondente') }}</label>
                                    <select name="years[{{ $yearIndex }}][grade_number]" class="form-control" data-history-grade>
                                        <option value="">{{ __('Selecione a série exata') }}</option>
                                        @for($grade = 1; $grade <= 9; $grade++)
                                            <option value="{{ $grade }}" @selected((int) ($year['grade_number'] ?? 0) === $grade)>{{ $grade }}º {{ __('ano') }}</option>
                                        @endfor
                                    </select>
                                    @error("years.{$yearIndex}.grade_number")<div class="invalid-feedback d-block">{{ __($message) }}</div>@enderror
                                </div>
                                <div class="form-group {{ $manualOnly ? 'col-md-6' : 'col-md-12' }}">
                                    <label>{{ __('Tipo de transcrição') }}</label>
                                    @php $transcriptMode = $year['transcript_mode'] ?? 'detailed'; @endphp
                                    <select name="years[{{ $yearIndex }}][transcript_mode]" class="form-control" required>
                                        <option value="detailed" @selected($transcriptMode === 'detailed')>{{ __('Detalhada por componente curricular') }}</option>
                                        <option value="summary" @selected($transcriptMode === 'summary')>{{ __('Global/AP com ou sem nota global') }}</option>
                                        <option value="no_transcription" @selected($transcriptMode === 'no_transcription')>{{ __('Etapa sem transcrição no documento recebido') }}</option>
                                    </select>
                                </div>
                                @if($manualOnly)
                                    <input type="hidden" name="years[{{ $yearIndex }}][stage]" value="{{ \App\Models\AcademicCourse::STAGE_LABELS[$history->education_stage] ?? $history->stage }}">
                                @else
                                <div class="form-group col-md-6">
                                    <label>{{ __('Etapa') }}</label>
                                    <select name="years[{{ $yearIndex }}][stage]" class="form-control" data-history-stage required>
                                        <option value="">{{ __('Selecione') }}</option>
                                        @foreach(\App\Models\AcademicCourse::STAGE_LABELS as $stageCode => $stageLabel)
                                            <option value="{{ $stageLabel }}" @selected(($year['stage'] ?? '') === $stageLabel)>{{ __($stageLabel) }}</option>
                                        @endforeach
                                        @if(filled($year['stage'] ?? null) && ! in_array($year['stage'], \App\Models\AcademicCourse::STAGE_LABELS, true))<option value="{{ $year['stage'] }}" selected>{{ $year['stage'] }}</option>@endif
                                    </select>
                                </div>
                                @endif
                                <div class="form-group col-md-6">
                                    <label>{{ __('Modalidade') }}</label>
                                    @php $selectedModality = $year['modality'] ?? ''; @endphp
                                    <select name="years[{{ $yearIndex }}][modality]" class="form-control" required>
                                        <option value="">{{ __('Selecione') }}</option>
                                        @foreach($modalityOptions as $modality)<option value="{{ $modality }}" @selected($selectedModality === $modality)>{{ __($modality) }}</option>@endforeach
                                        @if($selectedModality && ! in_array($selectedModality, $modalityOptions, true))<option value="{{ $selectedModality }}" selected>{{ $selectedModality }}</option>@endif
                                    </select>
                                </div>
                            </div>
                            </fieldset>
                            <fieldset class="sge-history-year-fields">
                                <legend>{{ __('Escola de origem') }}</legend>
                            <div class="form-row">
                                <div class="form-group col-md-12">
                                    <label>{{ __('Escola onde cursou') }}</label>
                                    <input name="years[{{ $yearIndex }}][school_name]" class="form-control" value="{{ $year['school_name'] ?? '' }}" required>
                                </div>
                                <div class="form-group col-md-6">
                                    <label>{{ __('Cidade') }}</label>
                                    <input name="years[{{ $yearIndex }}][city]" class="form-control" value="{{ $year['city'] ?? '' }}">
                                </div>
                                <div class="form-group col-md-2">
                                    <label>{{ __('UF') }}</label>
                                    <select name="years[{{ $yearIndex }}][state]" class="form-control">
                                        <option value=""></option>
                                        @foreach($states as $uf => $stateName)
                                            <option value="{{ $uf }}" @selected(($year['state'] ?? '') === $uf)>{{ $uf }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="form-group col-md-4">
                                    <label>{{ __('País') }}</label>
                                    <input name="years[{{ $yearIndex }}][country]" class="form-control" value="{{ $year['country'] ?? 'Brasil' }}">
                                </div>
                            </div>
                            </fieldset>
                            <fieldset class="sge-history-year-fields">
                                <legend>{{ __('Carga horária e resultado') }}</legend>
                            <div class="form-row">
                                <div class="form-group col-md-4">
                                    <label>{{ __('Carga horária total (h)') }}</label>
                                    <input name="years[{{ $yearIndex }}][workload_hours]" data-history-total-hours data-mask="decimal" inputmode="decimal" class="form-control" value="{{ $year['workload_hours'] ?? '' }}">
                                </div>
                                <div class="form-group col-md-8">
                                    <label>{{ __('Resultado final nesta escola/ano') }}</label>
                                    <input name="years[{{ $yearIndex }}][final_result]" class="form-control" value="{{ $year['final_result'] ?? '' }}">
                                </div>
                            </div>
                            </fieldset>
                            @php
                                $componentStage = $history->education_stage ?: (\App\Support\CurriculumAreaStage::stageFromLabel($year['stage'] ?? null) ?: $catalogStage);
                                $globalFormations = array_values(array_unique([
                                    ...\App\Support\HistoryCurriculumCatalog::formations($componentStage),
                                    ...collect($yearComponentsInput[$yearIndex] ?? [])->pluck('formation')->filter()->all(),
                                ]));
                                $globalHours = $year['summary_assessment']['block_hours'] ?? $year['formation_workload_hours'] ?? [$globalFormations[0] => $year['workload_hours'] ?? ''];
                                $summaryMode = ($year['transcript_mode'] ?? 'detailed') === 'summary';
                            @endphp
                            <fieldset class="sge-history-year-fields sge-history-global-totals" data-history-formation-totals @unless($summaryMode) hidden disabled @endunless>
                                <legend>{{ __('Avaliação global') }}</legend>
                                <div class="form-row align-items-center">
                                    <div class="form-group col-md-4">
                                        <label>{{ __('Nota ou conceito global') }}</label>
                                        <input name="years[{{ $yearIndex }}][summary_score]" class="form-control" maxlength="20" placeholder="{{ __('Opcional') }}" value="{{ $year['summary_score'] ?? '' }}">
                                    </div>
                                    <p class="col-md-8 small text-muted">{{ __('Informe as horas de cada bloco sem incluir os componentes avaliados separadamente. Se a ficha trouxer apenas o resultado, deixe a nota global em branco.') }}</p>
                                </div>
                                <strong>{{ __('Horas de cada bloco (h)') }}</strong>
                                <div class="form-row">
                                @foreach($globalFormations as $formationIndex => $formation)
                                    @php $formationEnabled = $formationIndex === 0 || (isset($year['enabled_formations']) ? in_array($formation, $year['enabled_formations'], true) : array_key_exists($formation, $globalHours)); @endphp
                                    <div class="form-group col-md-4" data-history-formation-total="{{ $formation }}">
                                        @if($formationIndex === 0)<label><strong>{{ __($formation) }}</strong></label>
                                        @else<label><input type="checkbox" name="years[{{ $yearIndex }}][enabled_formations][]" data-formation-toggle value="{{ $formation }}" @checked($formationEnabled)> {{ __($formation) }}</label>@endif
                                        <input name="years[{{ $yearIndex }}][formation_workload_hours][{{ $formation }}]" data-formation-hours data-mask="decimal" inputmode="decimal" class="form-control" aria-label="{{ __('Total de horas') }} — {{ __($formation) }}" value="{{ $globalHours[$formation] ?? '' }}" @disabled(! $formationEnabled)>
                                        <button class="btn btn-sm btn-outline-primary mt-2" type="button" data-add-history-component data-formation="{{ $formation }}" @disabled(! $formationEnabled) aria-label="{{ __('Adicionar componente') }} — {{ __($formation) }}"><i class="fas fa-plus mr-1" aria-hidden="true"></i>{{ __('Adicionar componente') }}</button>
                                        <small class="d-block text-muted mt-1" data-history-no-catalog hidden>{{ __('Não há componentes ativos desta formação no catálogo.') }}</small>
                                    </div>
                                @endforeach
                                </div>
                                <p class="small text-muted mb-0">{{ __('Para lançar Educação Física ou outro componente separado, adicione o componente e preencha a nota e as horas dele na tabela abaixo. O sistema soma essas horas às do bloco uma única vez.') }}</p>
                            </fieldset>
                            <fieldset class="sge-history-year-fields sge-history-year-components" data-history-components @if(($year['transcript_mode'] ?? 'detailed') === 'no_transcription') hidden disabled @endif>
                                <legend data-history-components-title>{{ $summaryMode ? __('Componentes do global') : __('Notas e componentes') }}</legend>
                                <div class="sge-history-matrix-toolbar" data-history-detailed-only @if($summaryMode) hidden @endif>
                                    <button class="btn btn-sm btn-outline-primary" type="button" data-add-history-component><i class="fas fa-plus mr-1" aria-hidden="true"></i>{{ __('Adicionar componente neste ano') }}</button>
                                </div>
                                <div class="table-responsive" role="region" tabindex="0" aria-label="{{ __('Notas e componentes') }}" x-data="sgeTable($wire, $el, 10)">
                                    <table class="table table-bordered table-sm sge-history-year-table" id="history-components-{{ $yearIndex }}" aria-label="{{ __('Notas e componentes') }} — {{ $year['grade_phase'] ?? '' }}">
                                        <thead><tr><th scope="col">{{ __('Formação') }}</th><th scope="col">{{ __('Área') }}</th><th scope="col">{{ __('Componente') }}</th><th scope="col" data-history-record-fields @if($summaryMode) hidden @endif>{{ __('Nota/conceito') }}</th><th scope="col" data-summary-fields @unless($summaryMode) hidden @endunless>{{ __('Nota e horas separadas (opcional)') }}</th><th scope="col">{{ __('Ações') }}</th></tr></thead>
                                        <tbody>
                                            @forelse($yearComponentsInput[$yearIndex] ?? [] as $componentIndex => $component)
                                                @include('student-histories._year-component-row')
                                            @empty
                                                <tr data-history-empty><td colspan="5" class="text-muted">{{ __('Nenhum componente cadastrado neste ano.') }}</td></tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                            </fieldset>
                            <details class="sge-history-year-extra">
                                <summary><i class="fas fa-sliders-h mr-2" aria-hidden="true"></i>{{ __('Informações complementares do ano') }}</summary>
                                <div class="form-row pt-3">
                                <div class="form-group col-md-7">
                                    <label>{{ __('Ato autorizativo/credenciamento') }}</label>
                                    <textarea name="years[{{ $yearIndex }}][school_authorization]" class="form-control" rows="2" placeholder="{{ __('Ato, resolução, portaria ou credenciamento da escola') }}">{{ $year['school_authorization'] ?? '' }}</textarea>
                                </div>
                                <div class="form-group col-md-5">
                                    <label>{{ __('Documento de origem') }}</label>
                                    <input name="years[{{ $yearIndex }}][source_document]" class="form-control" value="{{ $year['source_document'] ?? '' }}" placeholder="{{ __('Ex.: Histórico nº 123/2025') }}">
                                </div>
                                <div class="form-group col-md-4">
                                    <label>{{ __('Dias letivos') }}</label>
                                    <input name="years[{{ $yearIndex }}][school_days]" data-mask="digits" data-mask-max="3" inputmode="numeric" autocomplete="off" class="form-control" value="{{ $year['school_days'] ?? '' }}">
                                </div>
                                <div class="form-group col-md-4">
                                    <label>{{ __('Frequência mínima') }}</label>
                                    <div class="input-group">
                                        <input name="years[{{ $yearIndex }}][minimum_attendance_percentage]" data-mask="percentage" inputmode="numeric" class="form-control" value="{{ $year['minimum_attendance_percentage'] ?? '' }}">
                                        <div class="input-group-append"><span class="input-group-text">%</span></div>
                                    </div>
                                </div>
                                <div class="form-group col-md-12">
                                    <label>{{ __('Frequência geral ou observação de frequência') }}</label>
                                    <input name="years[{{ $yearIndex }}][attendance_label]" class="form-control" value="{{ $year['attendance_label'] ?? '' }}" placeholder="{{ __('Ex.: 92%, frequência suficiente, etapa sem informação') }}">
                                </div>
                                <div class="form-group col-md-12">
                                    <label>{{ __('Observações deste ano') }}</label>
                                    <textarea name="years[{{ $yearIndex }}][notes]" class="form-control" rows="2" placeholder="{{ __('Reclassificação, etapa sem transcrição, aproveitamento global...') }}">{{ $year['notes'] ?? '' }}</textarea>
                                </div>
                            </div>
                            </details>
                            <div class="sge-history-year-actions">
                                <button class="btn btn-sm btn-outline-danger" type="button" data-remove-history-year><i class="fas fa-trash mr-1" aria-hidden="true"></i>{{ __('Remover este ano do formulário') }}</button>
                            </div>
                            </div>
                        </details>
                    @endforeach
                </div>
                </x-livewire-table>
            </div>
        </section>


    </div>
</section>

<div class="alert alert-danger mb-3" data-history-save-alert data-operation-alert="{{ __('Confira o salvamento do histórico') }}" role="alert" tabindex="-1" hidden>
    <div data-operation-alert-content>
        <div data-history-save-message></div>
        <a href="{{ route('login') }}" target="_blank" rel="noopener" data-history-login hidden>{{ __('Entrar no Beabá em outra aba') }}</a>
    </div>
</div>
<div class="sge-history-save-bar mb-4">
    <button type="button" class="btn btn-link text-danger" data-history-draft-discard @unless($draft) hidden @endunless>{{ __('Descartar rascunho') }}</button>
    <button class="btn btn-primary ml-auto" type="submit">
        <i class="fas fa-save mr-1" aria-hidden="true"></i>{{ __('Salvar histórico') }}
    </button>
</div>

<template id="history-component-template">
    @include('student-histories._year-component-row', ['component' => [], 'yearIndex' => '__YEAR__', 'componentIndex' => '__ROW__', 'componentStage' => $catalogStage, 'summaryMode' => false])
</template>

@push('scripts')
<script type="application/json" id="history-editor-config">@json($historyEditorConfig)</script>
<script src="{{ asset('template/js/sge-history-editor.js') }}?v={{ filemtime(public_path('template/js/sge-history-editor.js')) }}" defer></script>
@endpush
