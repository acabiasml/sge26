<div class="mb-3">
    <strong>Documentos da turma</strong>
    @foreach(\App\Support\TechnicalCredentialEvidence::LABELS as $key => $label)
        @continue($key === 'authorization_act' && $kind !== 'diploma')
        @continue($key === 'authorized_continuation' && now('America/Cuiaba')->toDateString() <= $course->technicalProgram->authorization_ends_at?->toDateString())
        <div class="small">
            @if(isset($offerFiles[$key]))
                <input type="hidden" name="offer_hashes[{{ $key }}]" value="{{ $offerFiles[$key]['sha256'] }}">
                {{ $label }} · <a href="{{ \App\Support\TechnicalCredentialEvidence::url($offerFiles[$key]) }}">Conferir PDF</a> · uso automático
            @else
                {{ $label }} · pendente no cadastro da oferta. Anexe o PDF antes do registro.
            @endif
        </div>
    @endforeach
    <a class="small" target="_blank" rel="noopener" href="{{ route('technical-programs.documents', [$course->technicalProgram, $course, $offerClass]) }}">Gerenciar documentos da turma no curso ↗</a>
</div>
