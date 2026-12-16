<div>
    @use('App\Support\SchoolArchiveCatalog', 'Catalog')
    <div class="d-flex flex-wrap align-items-center sge-page-actions mb-3">
        <a class="btn btn-outline-primary" href="{{ route('school-archive.folders', [$school, $group]) }}" data-navigation-return>{{ __(Catalog::GROUPS[$group]) }}</a>
        @if ($group === 'student')
            <a class="btn btn-outline-primary" href="{{ route('people.student-map.show', $person) }}">{{ __('Vida escolar') }}</a>
        @endif
        <a class="btn btn-primary" href="{{ route('school-archive.create', [$school, 'group' => $group, 'person' => $person->id, 'year' => $group === 'student' ? $year : null]) }}">{{ __('Arquivar PDF nesta pasta') }}</a>
        @if ($permanent) <span>{{ __('Pasta funcional passiva · guarda permanente') }}</span> @endif
    </div>

    <section class="card sge-panel-card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">{{ __('Checklist') }}</h2></div>
        <div class="card-body">
            @if ($group === 'student')
                <div class="form-group">
                    <label for="archive-folder-year">{{ __('Ano dos itens anuais') }}</label>
                    <input id="archive-folder-year" type="number" class="form-control w-auto" wire:model.change="filters.year" min="1900" max="2100" placeholder="{{ $year }}">
                </div>
            @endif
            @foreach ($checklist as $code => $item)
                <details class="py-2 border-bottom" wire:key="check-{{ $code }}-{{ $year }}">
                    <summary>
                        {{ __($item['label']) }} <span class="text-muted"> · {{ __(Catalog::CHECKLIST_STATUSES[$item['status']]) }}</span>
                        @if ($item['annual']) <small>({{ $year }})</small> @endif
                    </summary>
                    <p class="small mb-2">@include('school-archive.sources', ['sources' => $item['sources']])</p>
                    @if ($item['has_file'] || $item['from_system'])
                        <p class="mb-2">{{ $item['has_file'] ? __('PDF disponível nesta pasta.') : __('Identificação disponível no cadastro da pessoa.') }}</p>
                    @else
                        <form method="POST" action="{{ route('school-archive.checklist', [$school, $group, $person]) }}">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="category" value="{{ $code }}">
                            <input type="hidden" name="year" value="{{ $year }}">
                            <div class="form-row align-items-end">
                                <div class="form-group col-md-3">
                                    <label for="{{ $code }}-status">{{ __('Situação') }}</label>
                                    <select class="form-control" id="{{ $code }}-status" name="status" required>
                                        @foreach (Catalog::CHECKLIST_STATUSES as $value => $label)
                                            <option value="{{ $value }}" @selected($item['status'] === $value)>{{ __($label) }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="form-group col-md-6">
                                    <label for="{{ $code }}-ref">{{ __('Localização do original ou justificativa') }}</label>
                                    <input class="form-control" id="{{ $code }}-ref" name="reference" maxlength="500" value="{{ $item['reference'] }}">
                                </div>
                                <div class="form-group col-md-3">
                                    <button class="btn btn-outline-primary" type="submit">{{ __('Salvar') }}</button>
                                </div>
                            </div>
                        </form>
                    @endif
                </details>
            @endforeach
        </div>
    </section>
    <h2 class="h6">{{ __('PDFs desta pasta') }}</h2>
    @include('school-archive.records', ['records' => $records])
    @if ($existing->isNotEmpty())
        <section class="card sge-panel-card">
            <div class="card-header"><h2 class="h6 mb-0">{{ __('Registros da expedição oficial') }}</h2></div>
            <div class="list-group list-group-flush">
                @foreach ($existing as $issued)
                    <a class="list-group-item list-group-item-action" href="{{ route('credential-registry.entry', $issued->registration) }}">
                        {{ $issued->payload['title'] ?? $issued->verification_code }} · {{ $issued->issued_at?->format('d/m/Y') }}
                    </a>
                @endforeach
            </div>
            @if ($existing->hasPages()) <div class="card-footer">{{ $existing->links() }}</div> @endif
        </section>
    @endif
</div>
