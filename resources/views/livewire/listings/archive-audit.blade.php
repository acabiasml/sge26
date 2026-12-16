<div class="card sge-panel-card">
    @use('App\Support\SchoolArchiveCatalog', 'Catalog')
    <div class="card-body">
        <label for="archive-audit-action">{{ __('Operação') }}</label>
        <select id="archive-audit-action" class="form-control" wire:model.live="filters.action">
            <option value="">{{ __('Todas') }}</option>
            @foreach (Catalog::EVENT_LABELS as $key => $label)
                <option value="{{ $key }}">{{ __($label) }}</option>
            @endforeach
        </select>
    </div>
    <div class="table-responsive">
        <table class="table mb-0">
            <caption class="sr-only">{{ __('Histórico de acesso e alterações do acervo') }}</caption>
            <thead><tr>
                <th scope="col">{{ __('Data e hora') }}</th>
                <th scope="col">{{ __('Quem') }}</th>
                <th scope="col">{{ __('Operação') }}</th>
                <th scope="col">{{ __('Registro associado') }}</th>
            </tr></thead>
            <tbody>
                @forelse ($events as $event)
                    <tr wire:key="archive-audit-{{ $event->id }}">
                        <td class="text-nowrap">{{ $event->created_at->timezone('America/Cuiaba')->format('d/m/Y H:i') }}</td>
                        <td>{{ $event->actor?->person?->full_name ?? $event->actor?->name ?? __('Conta removida') }}</td>
                        <td>{{ __(Catalog::EVENT_LABELS[$event->action]) }}</td>
                        <td>
                            @if ($event->document)
                                <a href="{{ route('school-archive.document', $event->document_id) }}">{{ $event->document->title }}</a>
                            @elseif ($event->person)
                                {{ $event->person->full_name }}
                            @else
                                —
                            @endif
                            @if (isset($event->details['category']))
                                <small class="text-muted d-block">{{ __(Catalog::TYPES[$event->details['category']][1]) }} · {{ __(Catalog::CHECKLIST_STATUSES[$event->details['status']]) }}</small>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4">{{ __('Nenhuma operação encontrada.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($events->hasPages()) <div class="card-footer">{{ $events->links() }}</div> @endif
</div>
