<?php

use App\Http\Controllers\AcademicCalendarPdfController;
use App\Http\Controllers\AcademicMatricesPdfController;
use App\Models\AcademicYear;
use App\Models\PersonSchoolRole;
use App\Models\User;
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
$app->extend('dompdf.wrapper', function ($pdf) use (&$administrationRows) {
    $pdf->getDomPDF()->setCallbacks([['event' => 'end_frame', 'f' => function ($frame, $canvas) use (&$administrationRows): void {
        $node = $frame->get_node();
        if (! $node instanceof DOMElement || $node->tagName !== 'tr'
            || $node->parentNode?->parentNode?->getAttribute('class') !== 'matrix-table'
            || ! str_contains(Str::lower(Str::ascii($node->textContent)), 'administracao')) {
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
    foreach ($years as $year) {
        $administrator = $administrators->first(fn (User $user) => $user->canManageSchool($year->school_id))
            ?? throw new RuntimeException('Não há administrador habilitado para verificar os PDFs.');
        $request = Request::create('/');
        $request->setUserResolver(fn () => $administrator);

        $calendarPages = $pageCount(app(AcademicCalendarPdfController::class)($request, $year)->getContent());
        $administrationRows = [];
        $matricesPages = $pageCount(app(AcademicMatricesPdfController::class)($request, $year)->getContent());

        echo json_encode([
            'ano_letivo' => $year->id,
            'paginas_calendario' => $calendarPages,
            'matrizes' => $year->courses->count(),
            'paginas_matrizes' => $matricesPages,
            'linhas_administracao' => $administrationRows,
        ], JSON_THROW_ON_ERROR).PHP_EOL;

        if ($calendarPages !== 1) {
            throw new RuntimeException('O calendário precisa caber em uma página.');
        }
    }
} finally {
    // As vias de conferência não ficam registradas como documentos emitidos.
    DB::rollBack();
}
