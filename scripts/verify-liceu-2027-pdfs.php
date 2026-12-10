<?php

use App\Http\Controllers\AcademicCalendarPdfController;
use App\Http\Controllers\AcademicMatricesPdfController;
use App\Models\AcademicYear;
use App\Models\PersonSchoolRole;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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

DB::beginTransaction();
try {
    foreach ($years as $year) {
        $administrator = $administrators->first(fn (User $user) => $user->canManageSchool($year->school_id))
            ?? throw new RuntimeException('Não há administrador habilitado para verificar os PDFs.');
        $request = Request::create('/');
        $request->setUserResolver(fn () => $administrator);

        $calendarPages = $pageCount(app(AcademicCalendarPdfController::class)($request, $year)->getContent());
        $matricesPages = $pageCount(app(AcademicMatricesPdfController::class)($request, $year)->getContent());

        echo json_encode([
            'ano_letivo' => $year->id,
            'paginas_calendario' => $calendarPages,
            'matrizes' => $year->courses->count(),
            'paginas_matrizes' => $matricesPages,
        ], JSON_THROW_ON_ERROR).PHP_EOL;

        if ($calendarPages !== 1) {
            throw new RuntimeException('O calendário precisa caber em uma página.');
        }
    }
} finally {
    // As vias de conferência não ficam registradas como documentos emitidos.
    DB::rollBack();
}
