@extends('layouts.app')
@section('title', 'Turmas técnicas')
@section('page-title', 'Históricos e diplomas por turma')
@section('content')
<a href="{{ route('document-issuance.index') }}">← Central de emissão</a>
<section class="card sge-panel-card mt-3">
    <div class="card-body">
        <h2 class="h5">Escolha a turma técnica</h2>
        <p>Confira os cadastros, registre os históricos e prepare os diplomas para impressão.</p>
        <div class="list-group">
            @forelse($courses as $course)
                @foreach($course->classes as $class)
                    <a class="list-group-item list-group-item-action" href="{{ route('technical-class.show', [$class, $course]) }}">
                        <strong>{{ $course->name }} · {{ $class->name }}</strong>
                        <span class="d-block small">{{ $course->academicYear->school->name }} · {{ $course->academicYear->name }}</span>
                    </a>
                @endforeach
            @empty
                <p>Nenhuma turma técnica disponível para seu perfil.</p>
            @endforelse
        </div>
    </div>
</section>
@endsection
