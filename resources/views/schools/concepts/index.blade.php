@extends('layouts.app')

@section('title', __('Conceitos e critérios'))
@section('page-title', __('Conceitos e critérios'))

@section('page-actions')
    <a data-navigation-return class="btn btn-sm btn-outline-secondary shadow-sm sge-icon-action" href="{{ route('schools.edit', $school) }}" aria-label="{{ __('Voltar para a escola') }} {{ $school->name }}" title="{{ __('Voltar') }}">
        <i class="fas fa-arrow-left" aria-hidden="true"></i>
    </a>
@endsection

@section('content')
    @php
        $editingConcept = $school->concepts->firstWhere('id', (int) request('edit_concept'));
        $currentConcepts = $school->conceptsForDate(now());
        $currentLimit = $school->dependencyComponentLimitForDate();
        $nextOrder = ($school->concepts->max('sort_order') ?? 0) + 1;
    @endphp

    <section class="sge-concept-hero mb-4" aria-labelledby="concepts-school-title">
        <div class="sge-concept-hero-main">
            <div class="sge-avatar-lg" aria-hidden="true">
                <i class="fas fa-school"></i>
            </div>
            <div>
                <div class="sge-page-kicker">{{ __('Critérios próprios') }}</div>
                <h2 id="concepts-school-title" class="h4 mb-1">{{ $school->name }}</h2>
                <p class="mb-0 text-gray-600">{{ __('Configure conceitos exibidos aos estudantes, regras de progressão parcial e faixas de desempenho da escola.') }}</p>
            </div>
        </div>

        <div role="group" class="sge-concept-stat-grid" aria-label="{{ __('Resumo dos critérios') }}">
            <div class="sge-concept-stat">
                <span>{{ $currentConcepts->count() }}</span>
                <small>{{ __('conceitos vigentes') }}</small>
            </div>
            <div class="sge-concept-stat">
                <span>{{ $currentLimit ?? '-' }}</span>
                <small>{{ __('limite para progressão parcial') }}</small>
            </div>
            <div class="sge-concept-stat">
                <span>{{ $school->concepts->count() }}</span>
                <small>{{ __('registros históricos') }}</small>
            </div>
        </div>
    </section>

    @php
        $conceptTabs = [
            'conceitos' => ['label' => __('Tabela de conceitos'), 'icon' => 'fa-list', 'count' => $school->concepts->count()],
            'edicao' => ['label' => $editingConcept ? __('Editar conceito') : __('Novo conceito'), 'icon' => 'fa-pen'],
            'dependencia' => ['label' => __('Progressão parcial e padrão sugerido'), 'icon' => 'fa-sliders-h'],
        ];
        $defaultConceptTab = old('criteria_form') === 'dependencia' ? 'dependencia' : ($editingConcept || $errors->any() ? 'edicao' : 'conceitos');
    @endphp
    <div>
        <x-section-tabs :tabs="$conceptTabs" :label="__('Seções dos conceitos e critérios')" :default-tab="$defaultConceptTab" />
        <div id="section-edicao" data-academic-panel="edicao" role="tabpanel">
            @if ($editingConcept)
                <div class="card shadow mb-4 sge-concept-edit-card">
                    <div class="card-header d-flex justify-content-between align-items-start flex-wrap">
                        <div>
                            <span class="sge-page-kicker">{{ __('Editando') }}</span>
                            <h3 class="h5 mb-1">{{ $editingConcept->name }}</h3>
                            <p class="text-gray-600 mb-0">{{ __('Altere abreviatura, faixa de notas, ordem ou vigência deste conceito.') }}</p>
                        </div>
                        <a class="btn btn-sm btn-outline-secondary sge-icon-action" href="{{ route('schools.concepts.index', $school) }}#section-conceitos" aria-label="{{ __('Cancelar edição de conceito') }}" title="{{ __('Cancelar edição') }}">
                            <i class="fas fa-times" aria-hidden="true"></i>
                        </a>
                    </div>
                    <div class="card-body">
                        @include('schools.concepts._form', [
                            'action' => route('schools.concepts.update', [$school, $editingConcept]),
                            'method' => 'PUT',
                            'concept' => $editingConcept,
                            'submitLabel' => __('Salvar conceito'),
                        ])
                    </div>
                </div>
            @else
                <div class="card shadow mb-4">
                    <div class="card-header">
                        <span class="font-weight-bold">{{ __('Novo conceito') }}</span>
                    </div>
                    <div class="card-body">
                        @include('schools.concepts._form', [
                            'action' => route('schools.concepts.store', $school),
                            'method' => 'POST',
                            'concept' => new \App\Models\SchoolConcept(['minimum_inclusive' => true, 'maximum_inclusive' => false, 'sort_order' => $nextOrder]),
                            'submitLabel' => __('Adicionar conceito'),
                        ])
                    </div>
                </div>
            @endif

        </div>
        <div id="section-conceitos" data-academic-panel="conceitos" role="tabpanel">
            <div class="card shadow mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span class="font-weight-bold">{{ __('Tabela de conceitos') }}</span>
                    <span class="badge badge-light">{{ $school->concepts->count() }} {{ __('conceito(s)') }}</span>
                </div>
                <div class="card-body">
                    <ul class="sge-concept-list list-unstyled mb-0" role="list">
                        @forelse ($school->concepts as $concept)
                            <li class="sge-concept-item @if($editingConcept?->is($concept)) is-editing @endif">
                                <div class="sge-concept-abbr" aria-hidden="true">{{ $concept->shortLabel() }}</div>
                                <div class="sge-concept-copy">
                                    <div class="sge-concept-title-row">
                                        <h3 class="h6 mb-0">{{ $concept->name }}</h3>
                                        <span class="badge badge-light">{{ __('Ordem') }} {{ $concept->sort_order }}</span>
                                    </div>
                                    <p class="mb-0 text-gray-600">{{ __('Vigente a partir de') }} {{ $concept->effective_from?->format('d/m/Y') ?? __('data não informada') }}</p>
                                </div>
                                <div class="sge-concept-range">
                                    <span>{{ __('Faixa') }}</span>
                                    <strong>{{ $concept->rangeLabel() }}</strong>
                                </div>
                                <div class="sge-concept-actions">
                                    <a class="btn btn-sm btn-outline-primary sge-icon-action" href="{{ route('schools.concepts.index', ['school' => $school, 'edit_concept' => $concept->id]) }}#section-edicao" aria-label="{{ __('Editar conceito') }} {{ $concept->name }}" title="{{ __('Editar conceito') }}">
                                        <i class="fas fa-pen" aria-hidden="true"></i>
                                    </a>

                                    <form method="POST" action="{{ route('schools.concepts.destroy', [$school, $concept]) }}" data-confirm-message="{{ __('Remover este conceito?') }}">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-outline-danger sge-icon-action" type="submit" aria-label="{{ __('Remover conceito') }} {{ $concept->name }}" title="{{ __('Remover conceito') }}">
                                            <i class="fas fa-trash-alt" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                </div>
                            </li>
                        @empty
                            <li class="sge-empty-state">
                                <i class="fas fa-list-check" aria-hidden="true"></i>
                                <p class="mb-0">{{ __('Nenhum conceito cadastrado para esta escola.') }}</p>
                            </li>
                        @endforelse
                    </ul>
                </div>
            </div>
        </div>
        <div id="section-dependencia" data-academic-panel="dependencia" role="tabpanel">
            <div class="card shadow mb-4">
                <div class="card-header font-weight-bold">{{ __('Progressão parcial') }}</div>
                <div class="card-body">
                    <p class="text-gray-600">{{ __('Informe o número máximo de componentes com rendimento insuficiente para os quais o regimento escolar admite progressão parcial.') }}</p>
                    <form method="POST" action="{{ route('schools.academic-criteria.update', $school) }}">
                        @csrf
                        <input type="hidden" name="criteria_form" value="dependencia">
                        @method('PUT')

                        <div class="form-group">
                            <label for="criteria_effective_from">{{ __('Vigente a partir de') }}</label>
                            <input
                                id="criteria_effective_from"
                                name="effective_from"
                                type="date"
                                class="form-control @error('effective_from') is-invalid @enderror"
                                value="{{ old('effective_from', now()->toDateString()) }}"
                                required
                            >
                            @error('effective_from') <div class="invalid-feedback">{{ __($message) }}</div> @enderror
                        </div>

                        <div class="form-group">
                            <label for="dependency_component_limit">{{ __('Limite de componentes curriculares para progressão parcial') }}</label>
                            <input
                                id="dependency_component_limit"
                                name="dependency_component_limit"
                                data-mask="digits"
                                data-mask-max="2"
                                inputmode="numeric"
                                autocomplete="off"
                                class="form-control @error('dependency_component_limit') is-invalid @enderror"
                                aria-describedby="dependency-limit-help"
                                value="{{ old('dependency_component_limit', $school->dependencyComponentLimitForDate()) }}"
                            >
                            @error('dependency_component_limit') <div class="invalid-feedback">{{ __($message) }}</div> @enderror
                            <small id="dependency-limit-help" class="form-text text-muted">{{ __('Informe 0 se o regimento escolar não admitir progressão parcial. Deixe em branco se o limite ainda não foi definido.') }}</small>
                        </div>

                        <button class="btn btn-primary" type="submit">
                            <i class="fas fa-save" aria-hidden="true"></i> {{ __('Salvar critério') }}
                        </button>
                    </form>
                </div>
            </div>

            <div class="card shadow mb-4">
                <div class="card-header font-weight-bold">{{ __('Padrão sugerido') }}</div>
                <div class="card-body">
                    <p class="text-gray-600">{{ __('Preenche uma vigência com os conceitos do exemplo enviado: Ótimo, Bom, Suficiente, Insuficiente e Insuficiente Grave.') }}</p>
                    <form method="POST" action="{{ route('schools.concepts.default', $school) }}" data-confirm-message="{{ __('Substituir a tabela desta vigência pelos conceitos padrão?') }}">
                        @csrf
                        <input type="hidden" name="criteria_form" value="dependencia">
                        <div class="form-group">
                            <label for="default_effective_from">{{ __('Vigente a partir de') }}</label>
                            <input id="default_effective_from" name="effective_from" type="date" class="form-control" value="{{ now()->toDateString() }}" required>
                        </div>
                        <button class="btn btn-outline-primary" type="submit">
                            <i class="fas fa-magic" aria-hidden="true"></i> {{ __('Aplicar padrão') }}
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection
