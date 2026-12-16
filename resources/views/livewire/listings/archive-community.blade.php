<div class="card sge-panel-card">
    <div class="list-group list-group-flush">
        @forelse ($records as $record)
            <a class="list-group-item list-group-item-action" href="{{ route('school-archive.download', [$record, $record->latestVersion->number]) }}" wire:key="community-{{ $record->id }}">
                <i class="fas fa-file-pdf mr-1" aria-hidden="true"></i>
                {{ $record->title }} <small class="text-muted">· {{ $record->school->name }} · {{ $record->reference_year }}</small>
            </a>
        @empty
            <p class="list-group-item mb-0">{{ __('Nenhum documento publicado para a comunidade das suas escolas.') }}</p>
        @endforelse
    </div>
    @if ($records->hasPages()) <div class="card-footer">{{ $records->links() }}</div> @endif
</div>
