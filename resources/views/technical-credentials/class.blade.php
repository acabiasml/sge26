@extends('layouts.app')
@section('title', 'Emissão por turma')
@section('page-title', $course->name.' · '.$class->name)
@section('page-actions')
    <a href="{{ route('document-issuance.index', ['type' => 'technical-class-credentials']) }}" class="btn btn-sm btn-outline-primary sge-icon-action" aria-label="Trocar turma" title="Trocar turma"><i class="fas fa-exchange-alt" aria-hidden="true"></i></a>
@endsection
@push('styles')
<style>
.tc{max-width:1120px;margin:0 auto 5rem}
.tc .tc-steps{display:grid;grid-template-columns:repeat(4,1fr);gap:.5rem}
.tc .tc-steps a{padding:.65rem .35rem;text-align:center;border:1px solid currentColor;border-radius:.55rem;font-weight:600}
.tc .tc-steps [aria-current]{background:var(--identity-primary,#76432a);color:white;border-color:transparent}
.tc .tc-item{border-bottom:1px solid #8885;padding:.8rem 0;overflow-wrap:anywhere}
.tc .tc-item:last-child{border:0}.tc summary{cursor:pointer}
.tc .tc-toolbar{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.65rem}
.tc .tc-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,230px),1fr));gap:.6rem}
.tc .tc-grid>*{min-width:0}.tc input[type=file]{max-width:100%}
.tc .tc-state{font-size:.86rem;font-weight:600}.tc [hidden]{display:none!important}
.tc form{margin:0}.tc .tc-item label{display:block}
@media(max-width:650px){.tc .tc-steps{grid-template-columns:repeat(2,1fr)}.tc .card-body{padding:.9rem}}
</style>
@endpush
@section('content')
@php
    $link = fn ($stage) => route('technical-class.show', [$class, $course, 'etapa' => $stage]);
    $labels = ['conferencia' => 'Conferência', 'historicos' => 'Históricos', 'diplomas' => 'Diplomas', 'imprimir' => 'Impressão'];
    $ready = $rows->where($kind.'_ready', true);
    $issuing = in_array($step, ['historicos', 'diplomas']);
@endphp
<div class="tc" data-technical-class>
    <div class="tc-toolbar mb-3"><span>{{ $school->name }} · {{ $rows->count() }} {{ $rows->count() === 1 ? 'matrícula' : 'matrículas' }}</span>
        <a class="btn btn-sm btn-outline-primary" href="{{ $link('lista') }}" target="_blank" rel="noopener">Lista para a secretaria <i class="fas fa-external-link-alt ml-1" aria-hidden="true"></i></a>
    </div>
    <nav class="tc-steps mb-3" aria-label="Etapas da emissão">
        @foreach($labels as $key => $label)
            <a href="{{ $link($key) }}" @if($step === $key) aria-current="step" @endif>{{ $loop->iteration }}. {{ $label }}</a>
        @endforeach
    </nav>
    <section class="card sge-panel-card"><div class="card-body">
    @if($step === 'imprimir')
        <h2 class="h5">Imprimir a turma</h2>
        <p>Reúna os originais registrados em um PDF para impressão. Assine e arquive cada via individualmente. A impressão não cria novos registros.</p>
        <div class="tc-grid">
        @foreach(['history' => 'Históricos', 'diploma' => 'Diplomas'] as $type => $label)
            @php($documents = $rows->whereNotNull($type))
            <div class="border rounded p-3">
                <h3 class="h6">{{ $label }} · {{ $documents->count() }} de {{ $rows->count() }}</h3>
                <button type="button" class="btn btn-primary" data-print="{{ $type }}" @disabled($documents->isEmpty())>Imprimir {{ strtolower($label) }}</button>
                <details class="mt-2"><summary>Ver documentos incluídos</summary>
                @forelse($documents as $row)
                    <a class="d-block" data-original="{{ $type }}" href="{{ route('technical-class.original', [$class, $course, $row['enrollment'], $type]) }}" target="_blank" rel="noopener">{{ $row['student']->full_name }}</a>
                @empty <p>Ainda não há registros.</p> @endforelse
                </details>
            </div>
        @endforeach
        </div>
        <div class="mt-3" data-progress role="status"></div>
        <a data-pdf hidden class="btn btn-outline-primary mt-2" target="_blank" rel="noopener">Abrir PDF para impressão</a>
    @else
        @if($issuing)
            <h2 class="h5">{{ $labels[$step] }} · Disponíveis para registro ({{ $ready->count() }})</h2>
            <p>{{ $kind === 'history' ? 'Confira a CIN ou outro documento oficial com foto válido e, para maiores de 18 anos, o título de eleitor. Registre o histórico do curso completo e arquive a via assinada.' : 'Os históricos assinados são vinculados automaticamente. Confira a CIN ou outro documento oficial com foto válido em cada ficha.' }}</p>
            @if($ready->count())
                @include('technical-credentials.class-options')
            @else
                <a href="{{ $link('conferencia') }}">Consultar pendências e registros existentes</a>
            @endif
        @else
            <div class="tc-toolbar">
                <h2 class="h5 mb-0">Situação da turma</h2>
                <a href="{{ route('technical-programs.documents', [$course->technicalProgram, $course, $class]) }}">Documentos da turma · {{ isset($offerFiles['authorization_act']) ? 'ato arquivado' : 'anexar ato' }}</a>
                <a href="{{ $link('historicos') }}">Históricos disponíveis ({{ $rows->where('history_ready', true)->count() }}) →</a>
            </div>
            <p class="mt-2">Históricos assinados <strong>{{ $rows->where('signed', true)->count() }}</strong> · Prontos para diploma <strong>{{ $rows->where('diploma_ready', true)->count() }}</strong> · Diplomas registrados <strong>{{ $rows->whereNotNull('diploma')->count() }}</strong></p>
        @endif
        @if(!$issuing || $ready->count())
            <div class="tc-toolbar mt-3">
                <input type="search" class="form-control w-auto mw-100" placeholder="Buscar estudante" aria-label="Buscar estudante" data-search>
                @if($issuing)
                    <label class="mb-0"><input type="checkbox" data-all checked> Selecionar todos os disponíveis</label>
                @else
                    <select data-filter class="form-control w-auto mw-100" aria-label="Filtrar situação">
                        <option value="">Todas as matrículas</option><option value="missing">Pendências cadastrais</option>
                        <option value="school">Conferência acadêmica</option><option value="ended">Vínculos encerrados</option>
                        <option value="history">Prontos para histórico</option><option value="signed">Aguardando assinatura</option>
                        <option value="diploma">Prontos para diploma</option>
                    </select>
                @endif
            </div>
            <div data-rows>
                @foreach(($issuing ? $ready : $rows) as $row)
                    @include('technical-credentials.class-row')
                @endforeach
            </div>
            <div class="tc-toolbar justify-content-center mt-2">
                <button type="button" class="btn btn-sm btn-outline-primary" data-prev>Anterior</button>
                <span data-page role="status"></span>
                <button type="button" class="btn btn-sm btn-outline-primary" data-next>Próxima</button>
            </div>
        @endif
        @if($issuing && $ready->count())
            <hr>
            <button type="button" class="btn btn-primary" data-register @disabled(!$school->usesPhysicalRegistry() && $books->isEmpty())>Registrar {{ strtolower($labels[$step]) }} selecionados</button>
            <div class="mt-2" role="status" data-progress></div>
            <a href="{{ $link('imprimir') }}" class="d-block mt-2">Ver impressão da turma →</a>
        @endif
    @endif
    </div></section>
    <noscript>Ative o JavaScript para usar a seleção e impressão em lote.</noscript>
</div>
@endsection
@push('scripts')
@if($step === 'imprimir')
<script src="{{ asset('template/vendor/pdf-lib/pdf-lib.min.js') }}"></script>
@endif
<script src="{{ asset('template/js/sge-technical-class.js') }}?v={{ filemtime(public_path('template/js/sge-technical-class.js')) }}"></script>
@endpush
