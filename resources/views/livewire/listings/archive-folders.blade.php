<div class="card sge-panel-card">
    <div class="card-body">
        <label for="archive-person-search">{{ $group === 'student' ? __('Pesquisar estudante') : __('Pesquisar profissional') }}</label>
        <input id="archive-person-search" class="form-control" type="search" wire:model.live.debounce.350ms="filters.q" maxlength="160">
    </div>
    <div class="list-group list-group-flush">
        @forelse ($people as $person)
            <a class="list-group-item list-group-item-action" href="{{ route('school-archive.folder', [$school, $group, $person]) }}" wire:key="folder-{{ $person->id }}">{{ $person->full_name }}</a>
        @empty
            <p class="list-group-item mb-0">{{ __('Nenhum cadastro encontrado.') }}</p>
        @endforelse
    </div>
    @if ($people->hasPages()) <div class="card-footer">{{ $people->links() }}</div> @endif
</div>
