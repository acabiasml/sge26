<div class="card sge-panel-card">
    <div class="card-body">
        <label for="archive-diary-year">{{ __('Ano letivo') }}</label>
        <input id="archive-diary-year" type="number" class="form-control w-auto" wire:model.change="filters.year" min="1900" max="2100">
    </div>
    <div class="table-responsive">
        <table class="table mb-0">
            <caption class="sr-only">{{ __('Diários de anos encerrados sem PDF arquivado') }}</caption>
            <thead><tr>
                <th scope="col">{{ __('Ano e turma') }}</th>
                <th scope="col">{{ __('Componente e docente') }}</th>
                <th scope="col">{{ __('Ações') }}</th>
            </tr></thead>
            <tbody>
                @forelse ($diaryRows as $diary)
                    <tr wire:key="archive-diary-{{ $diary->id }}">
                        <td>{{ $diary->schoolClass->academicYear->reference_year }} · {{ $diary->schoolClass->name }}</td>
                        <td>{{ $diary->component->name }} <small class="d-block text-muted">{{ $diary->teacher?->full_name }}</small></td>
                        <td>
                            <a href="{{ route('teacher-diaries.pdf', [$diary->schoolClass, $diary->component]) }}" class="btn btn-outline-primary btn-sm">{{ __('Consultar diário') }}</a>
                            <a href="{{ route('school-archive.create', [$school, 'category' => 'diary', 'school_class_id' => $diary->school_class_id, 'curriculum_component_id' => $diary->curriculum_component_id, 'academic_course_id' => $diary->component->academic_course_id]) }}" class="btn btn-primary btn-sm">{{ __('Arquivar PDF') }}</a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="3">{{ __('Nenhum diário nesta situação.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($diaryRows->hasPages()) <div class="card-footer">{{ $diaryRows->links() }}</div> @endif
</div>
