@php
    $historyKnowledgeAreas = $historyKnowledgeAreas ?? \App\Models\KnowledgeArea::withSubtitlesByName();
    $technicalComponents = $history->components->sortBy(fn ($component) => collect([$component->module_label, $component->position])->filter()->join('|'))->values();
    $modules = $technicalComponents->pluck('module_label')->filter()->unique()->sort()->values();
    $technicalArea = $technicalComponents->pluck('knowledge_area')->filter()->first() ?: __('Curso técnico');
    $historyYear = $history->years->first();
@endphp
<div class="px-3 pt-3 small text-muted">{{ __('A certificação intermediária corresponde à qualificação profissional prevista no plano de curso para o módulo com terminalidade. O diploma exige a conclusão do curso e do Ensino Médio.') }}</div>
<div class="table-responsive">
    <x-livewire-table per-page="0">
    <table class="table table-sm table-bordered mb-0 sge-history-read-table">
        <thead><tr><th>{{ __('Área') }}</th><th>{{ __('Componente') }}</th>@foreach($modules as $module)<th class="text-center">{{ \Illuminate\Support\Str::before($module, ' —') }}</th>@endforeach</tr></thead>
        <tbody>
            @forelse($technicalComponents as $component)
                @php($record = $component->records->firstWhere('student_academic_history_year_id', $historyYear?->id))
                <tr @if($component->id) id="history-component-{{ $component->id }}" tabindex="-1" @endif>
                    @if($loop->index % 10 === 0)<td rowspan="{{ min(10, $technicalComponents->count() - $loop->index) }}" class="align-middle"><strong>@include('partials.knowledge-area-label', ['labelCourse'=>$history->technicalCourse, 'labelName' => $technicalArea, 'labelArea' => $historyKnowledgeAreas->get(mb_strtolower(trim($technicalArea)))])</strong></td>@endif
                    <td><strong>{{ $component->name }}</strong></td>
                    @foreach($modules as $module)
                        <td class="text-center">
                            @if($component->module_label === $module)
                                <strong>{{ $record?->score_label ?: '-' }}</strong>
                                <span class="d-block small text-muted"><abbr title="{{ __('Carga horária cursada, em horas') }}">CHC</abbr> {{ $record?->completedWorkloadHours($historyYear) !== null ? number_format((float) $record->completedWorkloadHours($historyYear), 2, ',', '.') : '-' }}</span>
                            @else - @endif
                        </td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ 2 + $modules->count() }}" class="text-center text-muted">{{ __('Histórico sem componentes técnicos.') }}</td></tr>
            @endforelse
        </tbody>
    </table>
    </x-livewire-table>
</div>
@if(($technicalPeriodDurations ?? collect())->isNotEmpty())
    <div class="px-3 py-2 small text-muted border-top">
        <strong>{{ __('Duração dos períodos avaliativos:') }}</strong>
        {{ $technicalPeriodDurations->map(fn ($period) => $period->name.': '.$period->starts_at?->format('d/m/Y').__(' a ').$period->ends_at?->format('d/m/Y'))->join(' · ') }}
    </div>
@endif
