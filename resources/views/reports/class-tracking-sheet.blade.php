<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 150px 22px 96px; }
        body { color: #111; font: 9pt 'Atkinson Hyperlegible Next', DejaVu Sans, sans-serif; }
        @include('reports.partials.letterhead-styles')
        .component + .component { page-break-before: always; }
        .roster { width: 100%; }
        .roster tr { page-break-inside: avoid; }
        .roster th, .roster td { text-align: left; }
        .roster h2 { font-size: 12pt; margin: 4pt 0 7pt; }
        .context { font-weight: normal; padding: 0; }
        .name { width: 40%; }
        .note { width: 10%; }
        .column-heading th, .roster tbody td { border: .5pt solid #888; padding: 0 4pt; }
        .column-heading th { background: #eee; height: 16pt; }
        .roster tbody td { height: 12pt; }
    </style>
</head>
<body>
@include('reports.partials.letterhead', ['showTechnicalRegulation' => false, 'showRenewalNotices' => false])
@include('reports.partials.document-footer', ['showPageNumbers' => false])
@foreach ($components as $component)
    <div class="component">
        <table class="roster">
            <thead>
                <tr>
                    <th colspan="7" class="context">
                        <div>{{ $schoolName }}</div>
                        <div>{{ __('Turma') }} {{ $classLabel }} · {{ __('Ano letivo') }} {{ $yearLabel }}</div>
                        <h2>{{ $component->name }}</h2>
                    </th>
                </tr>
                <tr class="column-heading">
                    <th scope="col" class="name">{{ __('Nome do estudante') }}</th>
                    @for ($column = 0; $column < 6; $column++)
                        <th scope="col" class="note"></th>
                    @endfor
                </tr>
            </thead>
            <tbody>
                @forelse ($studentNames as $name)
                    <tr>
                        <td class="name">{{ $name }}</td>
                        @for ($column = 0; $column < 6; $column++)
                            <td class="note"></td>
                        @endfor
                    </tr>
                @empty
                    <tr><td colspan="7">{{ __('Nenhum estudante com matrícula ativa nesta turma.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endforeach
@include('reports.partials.document-page-numbers')
</body>
</html>
