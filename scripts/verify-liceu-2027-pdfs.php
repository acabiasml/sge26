<?php

use App\Http\Controllers\AcademicCalendarPdfController;
use App\Http\Controllers\AcademicMatricesPdfController;
use App\Models\AcademicYear;
use App\Models\CalendarDay;
use App\Models\PersonSchoolRole;
use App\Models\User;
use App\Support\AcademicCalendarSummary;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$years = AcademicYear::query()
    ->where('reference_year', 2027)
    ->whereHas('school', fn ($schools) => $schools->where('name', 'like', '%Liceu%'))
    ->with('courses')
    ->get();

if ($years->isEmpty() || $years->sum(fn (AcademicYear $year) => $year->courses->count()) === 0) {
    throw new RuntimeException('O Liceu deve ter ano letivo e matrizes cadastradas em 2027.');
}

$larYears = AcademicYear::query()
    ->where('reference_year', 2027)
    ->whereHas('school', fn ($schools) => $schools->where('name', 'Lar São Domingos Sávio'))
    ->get();

if ($larYears->isEmpty()) {
    throw new RuntimeException('O Lar São Domingos Sávio deve ter o calendário cadastrado em 2027.');
}

$administrators = User::query()->whereHas('person.schoolRoles', fn ($roles) => $roles
    ->where('role', PersonSchoolRole::ROLE_ADMINISTRATOR))->get();

$pageCount = static function (string $pdf): int {
    $pages = preg_match_all('~/Type\s*/Page\b~', $pdf);
    if (! str_starts_with($pdf, '%PDF-') || ! $pages) {
        throw new RuntimeException('O sistema não gerou um PDF válido.');
    }

    return $pages;
};

$administrationRows = [];
$matrixTotals = [];
$yearSubtitles = [];
$rowHeights = [];
$signatureBoxes = [];
$calendarDates = [];
$calendarPeriodsLabel = null;
$calendarDateColumns = null;
$schoolDayMarks = 0;
$verifyingCalendar = false;
$app->extend('dompdf.wrapper', function ($pdf) use (&$administrationRows, &$matrixTotals, &$yearSubtitles, &$rowHeights, &$signatureBoxes, &$calendarDates, &$calendarPeriodsLabel, &$calendarDateColumns, &$schoolDayMarks, &$verifyingCalendar) {
    $pdf->getDomPDF()->setCallbacks([['event' => 'begin_page_render', 'f' => function ($frame, $canvas) use (&$calendarDates, &$calendarPeriodsLabel, &$signatureBoxes, &$schoolDayMarks, &$verifyingCalendar): void {
        if ($verifyingCalendar && $canvas->get_page_number() === 1) {
            $calendarDates = $signatureBoxes = [];
            $calendarPeriodsLabel = null;
            $schoolDayMarks = 0;
        }
    }], ['event' => 'end_frame', 'f' => function ($frame, $canvas) use (&$administrationRows, &$matrixTotals, &$yearSubtitles, &$rowHeights, &$signatureBoxes, &$calendarDates, &$calendarPeriodsLabel, &$calendarDateColumns, &$schoolDayMarks): void {
        $node = $frame->get_node();
        if (! $node instanceof DOMElement) {
            return;
        }
        $class = $node->getAttribute('class');
        if ($node->tagName === 'td' && $node->parentNode?->parentNode?->parentNode?->getAttribute('class') === 'calendar'
            && str_contains($node->textContent, '*')) {
            $schoolDayMarks++;
        }
        if ($class === 'special-date-label') {
            $box = $frame->get_border_box();
            $calendarDates[] = ['page' => $canvas->get_page_number(), 'bottom' => $box['y'] + $box['h']];
        }
        if ($node->tagName === 'th' && Str::lower(Str::squish($node->textContent)) === 'datas especiais do calendário') {
            $calendarDateColumns = (int) $node->getAttribute('colspan');
        }
        if ($class === 'panel-title' && str_starts_with(Str::lower($label = Str::squish($node->textContent)), 'períodos')) {
            $calendarPeriodsLabel = $label;
        }
        if ($class === 'matrix-subtitle' && str_starts_with($subtitle = Str::squish($node->textContent), 'Ano letivo')) {
            $yearSubtitles[] = $subtitle;
        }
        if ($class === 'component-cell' && in_array($name = Str::squish($node->textContent), ['Administração Aplicada ao Setor Moveleiro', 'Filosofia', 'Geografia'], true)) {
            $rowHeights[$name] = round($frame->get_border_box()['h'], 1);
        }
        if ($class === 'day-number' && trim($node->textContent) === '31') {
            $box = $frame->get_border_box();
            $signatureBoxes['day-31-right'] = $box['x'] + $box['w'];
            $signatureBoxes['page-width'] = $canvas->get_width();
        }
        if (in_array($class, ['signature-date', 'signature-line', 'document-footer', 'calendar-wrap', 'calendar'], true)) {
            $signatureBoxes[$class][$canvas->get_page_number()] = $frame->get_border_box();
        }
        if ($node->tagName !== 'tr'
            || $node->parentNode?->parentNode?->getAttribute('class') !== 'matrix-table') {
            return;
        }

        if (in_array($node->getAttribute('class'), ['subtotal-row', 'total-row'], true)) {
            $matrixTotals[] = collect(iterator_to_array($node->childNodes))->filter(fn ($cell) => $cell instanceof DOMElement)
                ->map(fn (DOMElement $cell) => Str::squish($cell->textContent))->values()->all();
        }
        if (! str_contains(Str::lower(Str::ascii($node->textContent)), 'administracao')) {
            return;
        }

        $cells = [];
        foreach ($frame->get_children() as $cell) {
            if (! $cell instanceof \Dompdf\FrameDecorator\TableCell) {
                continue;
            }

            $cells[] = [
                'texto' => Str::squish($cell->get_node()->textContent),
                'largura_pt' => round($cell->get_content_box()['w'], 1),
                'altura_texto_pt' => round($cell->get_content_height(), 1),
                'linhas' => count(array_filter($cell->get_line_boxes(), fn ($line) => $line->get_frames() !== [])),
            ];
        }

        $administrationRows[] = [
            'pagina' => $canvas->get_page_number(),
            'altura_pt' => round($frame->get_border_box()['h'], 1),
            'celulas' => $cells,
        ];
    }]]);

    return $pdf;
});

DB::beginTransaction();
try {
    foreach ($years->concat($larYears) as $year) {
        $administrator = $administrators->first(fn (User $user) => $user->canManageSchool($year->school_id))
            ?? throw new RuntimeException('Não há administrador habilitado para verificar os PDFs.');
        $request = Request::create('/');
        $request->setUserResolver(fn () => $administrator);

        $calendarDates = [];
        $calendarPeriodsLabel = null;
        $calendarDateColumns = null;
        $signatureBoxes = [];
        $verifyingCalendar = true;
        $calendarPages = $pageCount(app(AcademicCalendarPdfController::class)($request, $year)->getContent());
        $verifyingCalendar = false;
        $calendarFooters = $signatureBoxes['document-footer'] ?? [];
        $calendarDate = $signatureBoxes['signature-date'][1] ?? null;
        $calendarLine = $signatureBoxes['signature-line'][1] ?? null;
        $calendarSignatureSpace = $calendarDate && $calendarLine
            ? round($calendarLine['y'] - $calendarDate['y'] - $calendarDate['h'], 1) : null;
        $expectedDates = collect(AcademicCalendarSummary::forYear($year)['groups'])->except('periods')->sum(fn (array $group): int => count($group['items']));
        $grid = $signatureBoxes['calendar'][1] ?? null;
        $wrap = $signatureBoxes['calendar-wrap'][1] ?? null;
        $lastDay = $signatureBoxes['day-31-right'] ?? null;
        if (! $grid || ! $wrap || ! $lastDay || $grid['x'] < $wrap['x']
            || max($grid['x'] + $grid['w'], $lastDay) > $wrap['x'] + $wrap['w']
            || $wrap['x'] + $wrap['w'] >= $signatureBoxes['page-width']) {
            throw new RuntimeException('A grade do calendário deve mostrar os 31 dias dentro das margens do PDF.');
        }
        $calendarReport = [
            'escola' => $year->school->name,
            'ano_letivo' => $year->id,
            'paginas_calendario' => $calendarPages,
            'margem_direita_dia_31_pt' => round($signatureBoxes['page-width'] - $lastDay, 1),
            'datas_especiais_cadastradas' => $expectedDates,
            'datas_especiais_impressas' => count($calendarDates),
            'colunas_datas_especiais' => $calendarDateColumns,
            'espaco_para_assinar_calendario_pt' => $calendarSignatureSpace,
            'periodos_e_total_de_dias_letivos' => $calendarPeriodsLabel,
            'dias_letivos_marcados_na_grade' => $schoolDayMarks,
            'reunioes_de_pais' => $year->days->where('type', CalendarDay::TYPE_PARENT_MEETING)->pluck('date')->map->format('d/m/Y')->values(),
        ];
        echo json_encode($calendarReport, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;

        if ($schoolDayMarks !== $year->schoolDayCount()) {
            throw new RuntimeException('A quantidade de asteriscos na grade precisa corresponder ao total de dias letivos.');
        }
        if ($calendarPages !== 1 || count($calendarDates) !== $expectedDates || collect($calendarDates)->contains(fn ($date) => $date['bottom'] >= ($calendarFooters[$date['page']]['y'] ?? 0))) {
            throw new RuntimeException('O calendário precisa imprimir todas as datas especiais em uma página, acima do rodapé.');
        }
        if ($calendarSignatureSpace === null || $calendarSignatureSpace < 45
            || $calendarLine['y'] + $calendarLine['h'] >= ($calendarFooters[1]['y'] ?? 0)) {
            throw new RuntimeException('A assinatura do calendário precisa de espaço entre a data e a linha, acima do rodapé.');
        }

        if ($larYears->contains($year)) {
            $reclassified = DB::table('audit_logs')->where('school_id', $year->school_id)
                ->where('metadata->migration', 'classify_parent_meetings_in_lar_2027_calendar')->count();
            echo 'Reuniões de pais reclassificadas no Lar: '.$reclassified.PHP_EOL;

            continue;
        }

        $administrationRows = [];
        $matrixTotals = [];
        $yearSubtitles = [];
        $rowHeights = [];
        $signatureBoxes = [];
        $matricesPages = $pageCount(app(AcademicMatricesPdfController::class)($request, $year)->getContent());
        $signatureSpaces = [];
        foreach ($signatureBoxes['signature-line'] ?? [] as $page => $line) {
            $date = $signatureBoxes['signature-date'][$page] ?? null;
            $footer = $signatureBoxes['document-footer'][$page] ?? null;
            $signatureSpaces[$page] = [
                'espaco_para_assinar_pt' => $date ? round($line['y'] - $date['y'] - $date['h'], 1) : null,
                'distancia_ao_rodape_pt' => $footer ? round($footer['y'] - $line['y'] - $line['h'], 1) : null,
            ];
        }

        echo json_encode([
            'ano_letivo' => $year->id,
            'matrizes' => $year->courses->count(),
            'paginas_matrizes' => $matricesPages,
            'linhas_administracao' => $administrationRows,
            'totais_das_matrizes' => $matrixTotals,
            'subtitulos_das_matrizes' => $yearSubtitles,
            'alturas_dos_componentes_pt' => $rowHeights,
            'espaco_das_assinaturas' => $signatureSpaces,
        ], JSON_THROW_ON_ERROR).PHP_EOL;

    }
} finally {
    // As vias de conferência não ficam registradas como documentos emitidos.
    DB::rollBack();
}
