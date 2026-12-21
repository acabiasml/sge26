@extends('layouts.app')
@section('title', $kind==='certificate' ? 'Certificado de Qualificação Profissional Técnica' : 'Diploma de Técnico de Nível Médio')
@section('content')
<h1 class="h3">{{ $kind==='certificate' ? 'Emissão de Certificado de Qualificação Profissional Técnica' : 'Emissão de Diploma de Técnico de Nível Médio' }}</h1>
<p><strong>{{ $enrollment->student->full_name }}</strong> · {{ $enrollment->schoolClass->name }} · {{ $enrollment->schoolClass->academicYear->referenceYearsLabel() }}</p>
<p>{{ __('Confira a prévia antes de registrar. Tenha em mãos o histórico escolar do curso que fundamenta a emissão.') }} <x-school-document-regulation :articles="__('art. 20')" :page="21" /></p>
<p><a href="{{ route('technical-credentials.history.prepare', ['enrollment' => $enrollment, 'course_id' => $course->id]) }}">{{ __('Preparar histórico técnico para certificação') }}</a></p>
@if($kind === 'diploma')
    <p class="small text-muted">{{ __('Confira a CIN ou outro documento oficial com foto válido na ficha do estudante.') }} <x-school-document-regulation :articles="__('art. 21, IX')" :page="22" /></p>
@endif
@if($errors->any())<div class="alert alert-danger" role="alert"><strong>Confira os dados antes da emissão.</strong><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@if(session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif
<form method="GET" class="mb-3"><input type="hidden" name="kind" value="{{ $kind }}"><label for="technical-course">Oferta técnica da matrícula</label><select id="technical-course" class="form-control" name="course_id" onchange="this.form.submit()">@foreach($courses as $item)<option value="{{ $item->id }}" @selected($item->id===$course->id)>{{ $item->name }} — {{ $item->technicalProgram->name }}</option>@endforeach</select></form>
<div class="card mb-4"><div class="card-header">Cadastro de referência</div><div class="card-body"><strong>{{ $program->name }}</strong><p>{{ $program->offer_forms }} · {{ $program->education_mode }} · {{ number_format($program->totalHours(),2,',','.') }} horas-relógio<br>Eixo: {{ $program->technological_axis }}<br>Autorização: {{ $program->authorization_act ?: 'Não preenchida' }}</p><a href="{{ route('technical-programs.edit',$program) }}">Revisar cadastro do curso, autorização e módulos</a> · <a href="{{ route('people.edit',$enrollment->person_id) }}">Revisar identificação do estudante</a></div></div>
<div class="card mb-4"><div class="card-header">Forma de oferta do estudante</div><div class="card-body">
@if($enrollment->courses->contains('stage','medio'))<p class="mb-0"><strong>{{ \App\Models\TechnicalProgram::OFFER_MODES[$offerForm] ?? 'Não informada' }}</strong> — identificada automaticamente pela matrícula com Formação Geral Básica.</p>
@else<form method="POST" action="{{ route('enrollments.technical-offer',$enrollment) }}">@csrf @method('PATCH')<label for="offer-form">Curso técnico em relação ao Ensino Médio</label><select class="form-control mb-2" id="offer-form" name="technical_offer_forms[{{ $course->id }}]" required><option value="">Selecione</option><option value="concomitante" @selected($offerForm==='concomitante')>Concomitante — cursou todo ou parte do Ensino Médio durante o técnico</option><option value="subsequente" @selected($offerForm==='subsequente')>Subsequente — Ensino Médio concluído antes da matrícula no técnico</option></select><button class="btn btn-outline-primary">Salvar forma de oferta na matrícula</button></form>@endif
</div></div>
<div class="card mb-4"><div class="card-header">Conclusão dos módulos</div><div class="card-body">@foreach($state['modules'] as $module)<div class="mb-3"><strong>Módulo {{ $module['position'] }} — {{ $module['name'] }}</strong> · {{ $module['hours'] }} h<br>{{ $module['qualification'] ?: 'Conclusão do curso técnico' }}<br><span>{{ $module['eligible'] ? 'Concluído com os requisitos conferidos' : 'Ainda não disponível para certificação' }}</span>@if($module['completed_at']) · término {{ \Carbon\Carbon::parse($module['completed_at'])->format('d/m/Y') }}@endif
@if($kind==='certificate' && filled($module['qualification']))<br><a target="_blank" rel="noopener" href="{{ route('technical-credentials.preview',['enrollment'=>$enrollment->id,'course_id'=>$course->id,'kind'=>'certificate','module_key'=>$module['key']]) }}">Visualizar prévia deste certificado</a>@endif
@if($module['issues'])<details><summary>Ver pendências do módulo</summary><ul>@foreach($module['issues'] as $index => $issue)<li>{{ $issue }} @if($action = ($moduleIssueActions[$module['key']][$index] ?? null))<a href="{{ $action['url'] }}">{{ $action['label'] }}</a>@endif</li>@endforeach</ul></details>@endif</div>@endforeach</div></div>
@if($missing)<div class="alert alert-warning"><strong>Complete estes dados antes da emissão:</strong> {{ implode(', ',$missing) }}.</div>@endif
@if($kind === 'diploma' && $state['verified_at_enrollment'])
    <p>Ensino Médio já conferido pela secretaria na matrícula subsequente.</p>
@elseif($kind === 'diploma' && !empty($state['high_school_review']['date']))
    <p>Ensino Médio · aprovação plena verificada. Conclusão considerada em {{ \Carbon\Carbon::parse($state['high_school_review']['date'])->format('d/m/Y') }}. Anexe o certificado para registrar o diploma.</p>
@endif
@if($kind==='diploma' && !$state['final'])<div class="alert alert-info"><strong>AINDA NÃO FINALIZADO — prévia para acompanhamento.</strong><p>Resolva as pendências abaixo para liberar o diploma. A prévia estará identificada nas duas faces.</p><ul class="mb-0">
@foreach($state['modules'] as $module)@if(!$module['eligible'])<li><strong>Módulo {{ $module['position'] }} — {{ $module['name'] }}:</strong><ul>@foreach($module['issues'] as $index => $issue)<li>{{ $issue }} @if($action = ($moduleIssueActions[$module['key']][$index] ?? null))<a href="{{ $action['url'] }}">{{ $action['label'] }}</a>@endif</li>@endforeach</ul></li>@endif @endforeach
@if(!$offerForm)<li><a href="#offer-form">Definir a forma de oferta da matrícula</a></li>@endif
@if(in_array('Conclusão do Ensino Médio ainda não cadastrada.', $state['reasons'], true))<li><strong>Conclusão do Ensino Médio ainda não cadastrada.</strong> <a href="{{ route('student-histories.student', $enrollment->student) }}">Abrir histórico escolar</a></li>@endif
@if(!$state['modules'] && in_array('Há módulos ainda não concluídos.', $state['reasons'], true))<li><strong>Não há módulos técnicos cadastrados para conferir.</strong> <a href="{{ route('technical-programs.edit', $program) }}">Revisar módulos do curso</a></li>@endif
</ul></div>@endif
@if($kind==='diploma')<p><a class="btn btn-outline-primary" target="_blank" rel="noopener" href="{{ route('technical-credentials.preview',['enrollment'=>$enrollment->id,'course_id'=>$course->id,'kind'=>'diploma']) }}">Visualizar prévia sem registro</a></p>@endif
@if($kind==='certificate' || $state['final'])
<form method="POST" action="{{ route('technical-credentials.store',$enrollment) }}" enctype="multipart/form-data" target="_blank" rel="noopener" data-download-form="true">
@csrf<input type="hidden" name="kind" value="{{ $kind }}"><input type="hidden" name="course_id" value="{{ $course->id }}">
@if($kind==='certificate')<div class="form-group"><label for="credential-module">Qualificação profissional técnica</label><select name="module_key" id="credential-module" class="form-control" required><option value="">Selecione um módulo concluído</option>@foreach($state['modules'] as $module)@if(filled($module['qualification']))<option value="{{ $module['key'] }}" @disabled(!$module['eligible']) @selected(old('module_key')===$module['key'])>{{ $module['qualification'] }} — {{ $module['hours'] }} h {{ !$module['eligible'] ? '(ainda indisponível)' : '' }}</option>@endif@endforeach</select></div>@endif
@include('credential-registry.book-choice', ['hasRegistrationDate' => true])
<div class="card mb-4"><div class="card-header">Dados obrigatórios do registro e da emissão</div><div class="card-body"><div class="row">
<div class="form-group col-md-6"><label for="credential-issued_place">{{ __('Local de emissão') }}</label><input class="form-control" id="credential-issued_place" name="issued_place" maxlength="150" value="{{ old('issued_place', $defaults['issued_place']) }}" required></div>
@foreach(['registration_date'=>'Data do registro','issued_date'=>'Data da emissão'] as $field=>$label)<div class="form-group col-md-6"><label for="credential-{{ $field }}">{{ $label }}</label><input class="form-control" type="date" id="credential-{{ $field }}" name="{{ $field }}" value="{{ old($field,now('America/Cuiaba')->toDateString()) }}" max="{{ now('America/Cuiaba')->toDateString() }}" required></div>@endforeach
<div class="form-group col-md-6">
    <label for="credential-sistec">{{ __('Código de registro no SISTEC') }}</label>
    <input class="form-control" id="credential-sistec" name="sistec_code" maxlength="100" value="{{ old('sistec_code') }}" aria-describedby="credential-sistec-help" required>
    <small id="credential-sistec-help">
        {{ __('Copie o código conferido no SISTEC. Ele constará no verso do documento, junto ao livro e à folha.') }}
        <a href="https://www.iomat.mt.gov.br/legislacao/diario_oficial/download/37468" target="_blank" rel="noopener">{{ __('Resolução nº 007/2023 do CEE-MT, art. 13') }}</a>
    </small>
</div>
@include('technical-credentials.credential-evidence')
<div class="form-group col-12"><label for="credential-observations">Observações do registro (opcional)</label><textarea class="form-control" id="credential-observations" name="observations" maxlength="500">{{ old('observations') }}</textarea></div>
</div></div></div>
<p class="small text-muted">{{ __('Após o registro, abra o original e colha as assinaturas. Na expedição, arquive o protocolo de entrega.') }} <x-school-document-regulation :articles="__('arts. 7º e 38')" /></p>
<button class="btn btn-primary" @disabled((!$school->usesPhysicalRegistry() && $books->isEmpty()) || $missing || ($kind==='certificate' && !collect($state['modules'])->contains(fn($m)=>$m['eligible'] && filled($m['qualification']))))>{{ $kind==='certificate' ? __('Registrar e emitir certificado') : __('Registrar e emitir diploma') }}<span class="sr-only"> {{ __('(abre em nova aba)') }}</span></button>
<a class="btn btn-outline-secondary" href="{{ route('document-issuance.index') }}">Voltar à central</a>
</form>
@endif
@if($recent->isNotEmpty())<div class="card mt-4"><div class="card-header">Documentos técnicos já emitidos</div><ul class="list-group list-group-flush">@foreach($recent as $document)<li class="list-group-item">{{ $document->payload['title'] }} · {{ $document->issued_at->timezone('America/Cuiaba')->format('d/m/Y H:i') }} <a target="_blank" rel="noopener" href="{{ route('technical-credentials.pdf',$document) }}">Reimprimir documento original</a> @if($document->registration) · <a href="{{ route('credential-registry.entry', $document->registration) }}">{{ __('Abrir registro') }}</a> @endif @include('partials.credential-delete',['document'=>$document])</li>@endforeach</ul></div>@endif
@endsection
