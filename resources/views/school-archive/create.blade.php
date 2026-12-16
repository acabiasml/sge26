@extends('layouts.app')
@section('title', __('Arquivar PDF'))
@section('page-title', __('Arquivar PDF'))
@section('page-subtitle', $school->name)
@section('page-actions')
    <a class="btn btn-sm btn-outline-primary sge-icon-action" href="{{ route('school-archive.show', $school) }}" data-navigation-return
       aria-label="{{ __('Voltar') }}" title="{{ __('Voltar') }}">
        <i class="fas fa-arrow-left" aria-hidden="true"></i>
    </a>
@endsection

@section('content')
    <form class="card sge-panel-card" method="POST" enctype="multipart/form-data" action="{{ route('school-archive.store', $school) }}">
        @csrf
        <div class="card-body">
            @if ($person)
                <p>{{ __('Pasta de :name', ['name' => $person->full_name]) }}</p>
                <input type="hidden" name="person_id" value="{{ $person->id }}">
            @endif
            <div class="form-row">
                <div class="form-group col-md-6">
                    <label for="archive-category">{{ __('Tipo') }}</label>
                    <select id="archive-category" name="category" class="form-control" required>
                        <option value="">{{ __('Selecione') }}</option>
                        @foreach ($types as $code => [, $label])
                            <option value="{{ $code }}" @selected(old('category', request('category')) === $code)>{{ __($label) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group col-md-6">
                    <label for="archive-title">{{ __('Título') }}</label>
                    <input id="archive-title" name="title" class="form-control" value="{{ old('title') }}" maxlength="255" required>
                </div>
                <div class="form-group col-md-4">
                    <label for="archive-date">{{ __('Data do documento') }}</label>
                    <input id="archive-date" name="document_date" type="date" class="form-control" value="{{ old('document_date') }}" required>
                </div>
                <div class="form-group col-md-3">
                    <label for="archive-reference-year">{{ __('Ano de referência') }}</label>
                    <input id="archive-reference-year" name="reference_year" type="number" min="1900" max="2100" class="form-control" value="{{ old('reference_year', request('year')) }}">
                </div>
                <div class="form-group col-md-5">
                    <label for="archive-pdf">{{ __('Arquivo PDF (até 20 MB)') }}</label>
                    <input id="archive-pdf" name="pdf" type="file" accept="application/pdf,.pdf" class="form-control-file" required>
                </div>
                @foreach ([
                    'academic_year_id' => ['Ano letivo', $years],
                    'school_class_id' => ['Turma', $classes],
                    'academic_course_id' => ['Matriz curricular', $courses],
                    'curriculum_component_id' => ['Componente da turma', $components],
                ] as $field => [$label, $options])
                    <div class="form-group col-md-6">
                        <label for="archive-{{ $field }}">{{ __($label) }}</label>
                        <select id="archive-{{ $field }}" name="{{ $field }}" class="form-control">
                            <option value="">{{ __('Sem vínculo específico') }}</option>
                            @foreach ($options as $option)
                                @php
                                    $description = match ($field) {
                                        'academic_year_id' => $option->name,
                                        'curriculum_component_id' => $option->name.' · '.$option->course->name.' · '.$option->course->academicYear->reference_year,
                                        default => $option->name.' · '.$option->academicYear->reference_year,
                                    };
                                @endphp
                                <option value="{{ $option->id }}" @selected((string) old($field, request($field)) === (string) $option->id)>
                                    {{ $description }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                @endforeach
                <div class="form-group col-md-4">
                    <label for="archive-retention-date">{{ __('Revisar guarda em') }}</label>
                    <input id="archive-retention-date" name="retention_review_on" type="date" class="form-control" value="{{ old('retention_review_on') }}">
                </div>
                <div class="form-group col-md-8">
                    <label for="archive-retention-source">{{ __('Referência de temporalidade') }}</label>
                    <input id="archive-retention-source" name="retention_reference" class="form-control" maxlength="255" value="{{ old('retention_reference') }}">
                </div>
            </div>
            <button type="submit" class="btn btn-primary">{{ __('Arquivar para conferência') }}</button>
        </div>
    </form>
@endsection
