@php
    $linked = $enrollment->courses->firstWhere('id', $technicalCourse->id);
    $automatic = $enrollment->courses->contains('stage', 'medio');
    $registered = $linked?->pivot?->technical_offer_form;
    $mode = $automatic ? app(\App\Support\TechnicalEnrollmentOffer::class)->resolve($enrollment, $technicalCourse) : ($registered ?: ($suggestion ?? null));
    $label = \App\Models\TechnicalProgram::OFFER_MODES[$mode] ?? 'Não informada';
    $authorized = $technicalCourse->technicalProgram?->offer_modes ?? [];
    $fieldId = 'offer-'.$enrollment->id.'-'.$technicalCourse->id;
@endphp
@if($automatic || !$editable)
    <div class="small mt-1">Forma de oferta · <strong>{{ $label }}</strong>
        @if($automatic) · definida pelo vínculo com o Ensino Médio na mesma matrícula @endif
    </div>
@else
    <details class="mt-1" @if($expanded ?? false) open @endif>
        <summary class="text-primary" style="cursor:pointer">
            Forma de oferta · <strong>{{ $label }}</strong>
            @if(!$registered && $mode) (sugestão) @endif
            · {{ $registered ? 'Alterar' : 'Confirmar' }}
        </summary>
        <form method="post" action="{{ route('enrollments.technical-offer', $enrollment) }}" class="mt-2">
            @csrf @method('PATCH')
            <label for="{{ $fieldId }}" class="small mb-1">{{ $technicalCourse->name }} · {{ $enrollment->student->full_name }}</label>
            <div class="d-flex flex-wrap align-items-center">
                <select class="form-control form-control-sm w-auto mw-100 mr-2 mb-1" id="{{ $fieldId }}" name="technical_offer_forms[{{ $technicalCourse->id }}]" required>
                    <option value="">Selecione</option>
                    @foreach(['subsequente', 'concomitante'] as $option)
                        @continue($authorized && !in_array($option, $authorized, true))
                        <option value="{{ $option }}" @selected($mode === $option)>{{ \App\Models\TechnicalProgram::OFFER_MODES[$option] }}</option>
                    @endforeach
                </select>
                <button type="submit" class="btn btn-sm btn-outline-primary mb-1">Salvar na matrícula</button>
            </div>
            <small class="d-block text-muted">Subsequente exige Ensino Médio concluído e conferido no ingresso. Na concomitante, os cursos coincidem em parte ou no todo. A integrada exige a mesma matrícula para o Ensino Médio e o técnico.</small>
        </form>
    </details>
@endif
