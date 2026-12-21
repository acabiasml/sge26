@php
    $assessedYears = $history->years->filter(fn ($year) => $year->transcript_mode === 'summary' && $year->summary_assessment);
    $summaryBase = $history->education_stage === 'tecnico' ? 'Formação Técnica Profissional' : 'Formação Geral Básica';
@endphp
@foreach($assessedYears->chunk(5) as $group)
    @php
        $separateRows = $group->flatMap(fn ($year) => $year->summary_assessment['components'])
            ->unique(fn ($item) => $item['formation'].'|'.mb_strtolower($item['name']));
        $summaryCell = static function ($score, $hours) {
            return (filled($score) ? $score : '—').' · '.($hours === null ? '—' : number_format($hours, 2, ',', '.').' h');
        };
    @endphp
    @if($onScreen ?? false)<div class="table-responsive px-3 pt-3">@endif
    <table class="{{ ($onScreen ?? false) ? 'table table-sm table-bordered' : 'history-table' }}" style="page-break-inside: avoid">
        <thead><tr>
            <th scope="col" style="width: 24%">{{ __('Nota e carga horária') }}</th>
            @foreach($group as $summaryYear)<th scope="col" class="center text-center">{{ $summaryYear->label }}</th>@endforeach
        </tr></thead>
        <tbody>
            <tr>
                <td><strong>{{ __('Avaliação global') }}</strong></td>
                @foreach($group as $summaryYear)
                    @php($assessment = $summaryYear->summary_assessment)
                    <td class="center text-center">{{ $summaryCell($assessment['score'], $assessment['block_hours'][$summaryBase] ?? null) }}</td>
                @endforeach
            </tr>
            @foreach($separateRows as $separate)
                <tr>
                    <td>{{ $separate['name'] }}</td>
                    @foreach($group as $summaryYear)
                        @php($individual = $summaryYear->summaryComponent($separate['formation'], $separate['name']))
                        <td class="center text-center">{{ $individual ? $summaryCell($individual['score'], $individual['hours']) : '—' }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
    @if($onScreen ?? false)</div>@endif
@endforeach
