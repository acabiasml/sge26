<?php

use App\Models\CredentialBook;
use App\Models\School;
use App\Models\SchoolArchiveChecklistItem;
use App\Models\SchoolArchiveDocument;
use App\Models\SchoolArchiveEvent;
use App\Support\CredentialBookArchive;
use App\Support\CredentialRegistry;
use App\Support\SchoolArchiveExport;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('credentials:check', function () {
    $failed = 0;
    foreach (CredentialBook::cursor() as $book) {
        $valid = app(CredentialRegistry::class)->integrity($book);
        $this->line('Livro #'.$book->id.': '.($valid ? 'íntegro' : 'DIVERGENTE'));
        if (! $valid) {
            $failed++;
        }
    }

    return $failed ? 1 : 0;
})->purpose('Confere a cadeia de integridade dos livros digitais sem expor dados pessoais');

Artisan::command('credentials:backup {--book=}', function () {
    foreach (CredentialBook::when($this->option('book'), fn ($q) => $q->whereKey($this->option('book')))->cursor() as $book) {
        $file = app(CredentialBookArchive::class)->backup($book, null);
        $this->line('Cópia privada do livro #'.$book->id.': arquivo #'.$file->id);
    }
})->purpose('Gera cópias privadas completas dos livros digitais para recuperação');

Schedule::command('credentials:backup')->dailyAt('02:30')->withoutOverlapping();

Artisan::command('school-archive:backup {--school=} {--daily}', function () {
    $schoolIds = SchoolArchiveDocument::query()->select('school_id')
        ->union(SchoolArchiveChecklistItem::query()->select('school_id'))
        ->union(SchoolArchiveEvent::query()->select('school_id'));
    $schools = School::whereIn('id', $schoolIds)->when($this->option('school'), fn ($query) => $query->whereKey($this->option('school')));
    foreach ($schools->lazyById() as $school) {
        $file = app(SchoolArchiveExport::class)->backup($school, daily: $this->option('daily'));
        if ($file !== null) {
            $this->line('Backup privado da escola #'.$school->id.': '.$file);
        }
    }
})->purpose('Gera cópias cifradas do acervo da Secretaria Escolar');

Schedule::command('school-archive:backup --daily')->dailyAt('03:00')->timezone('America/Cuiaba')->withoutOverlapping();
