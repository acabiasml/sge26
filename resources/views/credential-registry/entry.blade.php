@extends('layouts.app')
@section('title', __('Registro').' '.$entry->referenceNumber())
@section('page-title', __('Registro').' '.$entry->referenceNumber().' · '.$entry->book->identifier)
@section('content')
@php($institutional = isset($entry->snapshot['institutional_fields']))
@php($signed=$entry->files->where('kind','signed_document')->sortByDesc('id')->first())
<p><strong>{{ $entry->snapshot['registry_subject'] ?? $entry->snapshot['student']['full_name'] ?? $entry->snapshot['participant_name'] ?? '—' }}</strong> · {{ $entry->snapshot['title'] }}</p>
<div class="card sge-panel-card mb-3"><div class="card-body"><dl class="row mb-0"><dt class="col-md-3">{{ $entry->book->isPhysical() ? __('Livro físico / folha') : __('Livro digital / folha') }}</dt><dd class="col-md-9">{{ $entry->book->identifier }} / {{ $entry->referenceFolio() }}</dd><dt class="col-md-3">{{ __('Registro') }}</dt><dd class="col-md-9">{{ $entry->registered_on->format('d/m/Y') }} · {{ $entry->snapshot['registration']['registered_by'] ?? $entry->registrar->person?->full_name ?? $entry->registrar->name }}</dd>@if($entry->sistec_code)<dt class="col-md-3">SISTEC</dt><dd class="col-md-9">{{ $entry->sistec_code }}</dd>@endif<dt class="col-md-3">{{ __('Autenticidade') }}</dt><dd class="col-md-9">@if($institutional){{ $entry->document->verification_code }}@else<a href="{{ route('documents.verify',$entry->document->verification_code) }}">{{ $entry->document->verification_code }}</a>@endif</dd><dt class="col-md-3">SHA-256</dt><dd class="col-md-9 text-break">{{ $entry->document_sha256 }}</dd></dl><a class="btn btn-outline-primary mr-2" href="{{ route('credential-registry.original',$entry) }}" target="_blank" rel="noopener">{{ __('Abrir PDF original') }}</a><a class="btn btn-outline-secondary" data-navigation-return href="{{ route('credential-registry.show',$entry->book) }}">{{ __('Voltar ao livro') }}</a></div></div>
@if($institutional || isset($entry->snapshot['process_fields']))
<section class="card sge-panel-card mb-3">
    <div class="card-body">
        <dl class="row mb-0">
            <dt class="col-md-3">{{ __('Data do ato') }}</dt>
            <dd class="col-md-9">{{ \Illuminate\Support\Carbon::parse($entry->snapshot['act_date'])->format('d/m/Y') }}</dd>
            @foreach($entry->snapshot['institutional_fields'] ?? $entry->snapshot['process_fields'] as $label => $value)
                <dt class="col-md-3">{{ __($label) }}</dt>
                <dd class="col-md-9 text-break" style="white-space: pre-wrap">{{ $value }}</dd>
            @endforeach
        </dl>
        @if(isset($entry->snapshot['source_registration_id']))
            <a href="{{ route('credential-registry.entry', $entry->snapshot['source_registration_id']) }}">{{ __('Abrir registro de origem') }}</a>
        @endif
    </div>
</section>
@endif
@if($entry->document->revoked_at)<div class="alert alert-danger">{{ __('Registro cancelado. O acervo e a consulta de autenticidade permanecem preservados.') }}</div>@else
@unless($entry->snapshot['original_received'] ?? false)
<div class="alert alert-{{ ($physical || ($signed?->metadata['complete']??false))?'success':'warning' }}"><strong>{{ $physical ? __('Via física assinada arquivada') : (!$signed?__('Aguardando assinaturas'):(($signed->metadata['complete']??false)?__('Conferência externa completa'):__('Assinatura parcial'))) }}</strong><ul class="mb-0">@foreach($signers as $key=>$name)<li>{{ $name }} — {{ in_array($key,$signed?->metadata['signers']??[])?__('conferência externa registrada'):__('pendente') }}</li>@endforeach</ul></div>
<details class="card mb-3"><summary class="card-header">{{ __('Assinar digitalmente e arquivar') }}</summary>
<div class="card-body">
    <ol class="pl-3">
        <li>{{ __('Baixe o original. Encaminhe a versão já assinada ao próximo signatário para preservar as assinaturas.') }}</li>
        <li>{{ __('Confira as assinaturas ICP-Brasil e os carimbos de tempo no validador externo.') }} <a href="https://validar.iti.gov.br/" target="_blank" rel="noopener">{{ __('VALIDAR do ITI') }}</a></li>
        <li>{{ __('Anexe o PDF assinado e o relatório. Indique quais assinaturas foram conferidas nessa versão.') }}</li>
    </ol>
    <p class="small text-muted"><x-school-document-regulation :articles="__('art. 7º')" /></p>
<form method="POST" enctype="multipart/form-data" action="{{ route('credential-registry.signed',$entry) }}">@csrf<label for="signed-pdf">{{ __('PDF com assinaturas (parciais ou completas)') }}</label><input class="form-control mb-2" id="signed-pdf" name="signed_pdf" type="file" accept="application/pdf" required><label for="validation-report">{{ __('Relatório de validação externa em PDF') }}</label><input class="form-control mb-2" id="validation-report" name="validation_report" type="file" accept="application/pdf" required><label for="validator">{{ __('Validador utilizado') }}</label><input class="form-control mb-3" id="validator" name="validator" maxlength="150" value="VALIDAR — ITI" required><fieldset><legend class="h6">{{ __('Signatários conferidos nesta versão') }}</legend>@foreach($signers as $key=>$name)<label class="d-block"><input type="checkbox" name="signers[]" value="{{ $key }}" @checked(in_array($key,$signed?->metadata['signers']??[]))> {{ $name }} — {{ __(['director'=>'Direção','secretary'=>'Secretaria / outro signatário','registrar'=>'Responsável pelo registro'][$key]) }}</label>@endforeach</fieldset><label class="d-block"><input type="checkbox" name="timestamp_checked" value="1"> {{ __('Carimbo de tempo ICP-Brasil conferido no relatório externo.') }}</label><label class="d-block"><input type="checkbox" name="reviewed" value="1" required> {{ __('Conferi o conteúdo, o código do documento e as assinaturas declaradas, com os respectivos certificados ICP-Brasil, no relatório anexado.') }}</label><button class="btn btn-primary">{{ __('Arquivar esta versão') }}</button></form></div></details>
@include('credential-registry.physical-and-amendments')
@if($entry->book->kind !== 'final-results')
<details class="card mb-3"><summary class="card-header">{{ __('Registrar entrega') }}</summary>
<div class="card-body">
    <p>{{ __('Selecione a via assinada que foi entregue e anexe o protocolo assinado pelo recebedor.') }} <x-school-document-regulation :articles="__('arts. 38 e 39')" :page="23" /></p>
    <p class="small text-muted">{{ __('Se a entrega for a terceiro, anexe a comprovação de responsabilidade legal pelo menor ou a procuração específica emitida nos últimos seis meses, com firma reconhecida ou assinatura digital.') }}</p>
    <form method="POST" enctype="multipart/form-data" action="{{ route('credential-registry.deliver',$entry) }}">@csrf<input type="hidden" name="delivery_token" value="{{ old('delivery_token', (string) \Illuminate\Support\Str::uuid()) }}"><div class="form-row"><div class="form-group col-md-4"><label for="delivery-method">{{ __('Forma de entrega') }}</label><select class="form-control" id="delivery-method" name="method"><option value="physical">{{ __('Física') }}</option><option value="digital">{{ __('Digital — todas as assinaturas e carimbos conferidos') }}</option></select></div><div class="form-group col-md-4"><label for="recipient-kind">{{ __('Recebedor') }}</label><select class="form-control" id="recipient-kind" name="recipient_kind"><option value="student">{{ __('Titular') }}</option><option value="guardian">{{ __('Responsável legal por menor') }}</option><option value="proxy">{{ __('Procurador') }}</option></select></div><div class="form-group col-md-4"><label for="delivery-date">{{ __('Data') }}</label><input class="form-control" type="date" id="delivery-date" name="delivered_on" max="{{ now()->toDateString() }}" required></div></div><label for="delivery-version">{{ __('Via assinada entregue') }}</label>
    <select class="form-control mb-2" name="signed_file_id" id="delivery-version" required>
        <option value="">{{ __('Selecione') }}</option>
        @foreach($deliveryVersions as $file)
            <option value="{{ $file->id }}">{{ __(\App\Support\CredentialRegistry::ACTIONS[$file->kind]) }} · {{ $file->created_at->format('d/m/Y H:i') }}</option>
        @endforeach
    </select>
    <label for="delivery-request">{{ __('Data da solicitação, quando houver procuração') }}</label>
    <input class="form-control mb-2" type="date" name="requested_on" id="delivery-request" value="{{ old('requested_on') }}">
    <label for="recipient-name">{{ __('Nome completo de quem recebeu') }}</label><input class="form-control mb-2" id="recipient-name" name="recipient" maxlength="150" required><label for="receipt">{{ __('Protocolo assinado pelo recebedor (PDF)') }}</label><input class="form-control mb-2" type="file" id="receipt" name="receipt" accept="application/pdf" required><label for="authority">{{ __('Comprovação de representação, se terceiro (PDF)') }}</label><input class="form-control mb-2" type="file" id="authority" name="authority" accept="application/pdf"><label for="authority-date">{{ __('Data de emissão da procuração, se aplicável') }}</label><input class="form-control mb-2" type="date" id="authority-date" name="authority_issued_on"><label class="d-block"><input type="checkbox" name="reviewed" value="1" required> {{ __('Conferi o protocolo assinado e a comprovação de representação, quando aplicável.') }}</label><button class="btn btn-primary">{{ __('Arquivar protocolo') }}</button></form></div></details>
@endif
@endunless
@endif
@if(!empty($entry->snapshot['offer_files']))
<div class="card mb-3"><div class="card-body">
    <h2 class="h6">Documentos da oferta usados neste registro</h2>
    @foreach($entry->snapshot['offer_files'] as $key => $reference)
        <a class="d-block" href="{{ \App\Support\TechnicalCredentialEvidence::url($reference) }}">{{ \App\Support\TechnicalCredentialEvidence::LABELS[$key] }} (PDF)</a>
    @endforeach
</div></div>
@endif
<details class="card mb-3"><summary class="card-header">{{ __('Arquivos e versões preservadas') }}</summary><div class="card-body"><ul class="list-group">@foreach($files as $file)<li class="list-group-item"><a href="{{ route('credential-registry.files',$file) }}">{{ $file->kind }} #{{ $file->id }}</a> · {{ $file->created_at->format('d/m/Y H:i') }}<small class="d-block text-break">SHA-256: {{ $file->sha256 }}</small></li>@endforeach</ul>{{ $files->links() }}</div></details>
<details class="card mb-3"><summary class="card-header">{{ __('Averbações e auditoria') }}</summary><div class="card-body"><form method="POST" action="{{ route('credential-registry.annotate',$entry) }}">@csrf<label for="annotation">{{ __('Nova averbação (sem modificar o original)') }}</label><textarea id="annotation" class="form-control mb-2" name="text" maxlength="5000" required></textarea><button class="btn btn-outline-primary">{{ __('Acrescentar averbação') }}</button></form><livewire:screen-listing screen="credential-entry-events" :context="['entry' => $entry->id]" /></div></details>
@if(auth()->user()->isAdministrator() && !$entry->document->revoked_at)<details class="card"><summary class="card-header text-danger">{{ __('Cancelar registro') }}</summary><div class="card-body"><p>{{ __('O cancelamento não libera o número nem remove o documento. Em caso de correção, emita outra versão oficial.') }}</p><form method="POST" action="{{ route('credential-registry.cancel',$entry) }}" data-confirm-message="{{ __('Cancelar este registro mantendo o acervo e sua numeração?') }}">@csrf<label for="cancel-reason">{{ __('Justificativa') }}</label><textarea id="cancel-reason" class="form-control mb-2" name="reason" minlength="10" maxlength="2000" required></textarea><button class="btn btn-outline-danger">{{ __('Cancelar e preservar original') }}</button></form></div></details>@endif
@endsection
