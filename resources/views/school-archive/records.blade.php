@use('App\Support\SchoolArchiveCatalog', 'Catalog')
<div class="card sge-panel-card mb-3">
    <div class="table-responsive">
        <table class="table mb-0">
            <caption class="sr-only">{{ __('PDFs arquivados') }}</caption>
            <thead><tr>
                <th scope="col">{{ __('Título') }}</th>
                <th scope="col">{{ __('Tipo') }}</th>
                <th scope="col">{{ __('Ano') }}</th>
                <th scope="col">{{ __('Situação') }}</th>
            </tr></thead>
            <tbody>
                @forelse ($records as $record)
                    <tr wire:key="archive-record-{{ $record->id }}">
                        <td>
                            <a href="{{ route('school-archive.document', $record) }}">{{ $record->title }}</a>
                            @if ($record->person)<small class="text-muted d-block">{{ $record->person->full_name }}</small>@endif
                            @if ($record->schoolClass || $record->course)
                                <small class="text-muted d-block">{{ collect([$record->schoolClass?->name, $record->course?->name])->filter()->join(' · ') }}</small>
                            @endif
                        </td>
                        <td>{{ __(Catalog::TYPES[$record->category][1]) }}</td>
                        <td>{{ $record->reference_year }}</td>
                        <td>
                            {{ $record->withdrawn_at ? __('Retirado de uso') : __(Catalog::REVIEW_STATUSES[$record->review_status]) }}
                            @if ($record->permanent) <small class="text-muted d-block">{{ __('Guarda permanente') }}</small>
                            @elseif ($record->retention_review_on) <small class="text-muted d-block">{{ __('Revisar em :date', ['date' => $record->retention_review_on->format('d/m/Y')]) }}</small>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4">{{ __('Nenhum PDF encontrado.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($records->hasPages()) <div class="card-footer">{{ $records->links() }}</div> @endif
</div>
