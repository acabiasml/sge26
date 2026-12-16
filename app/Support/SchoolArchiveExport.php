<?php

namespace App\Support;

use App\Models\School;
use App\Models\SchoolArchiveChecklistItem;
use App\Models\SchoolArchiveDocument;
use App\Models\SchoolArchiveEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

final class SchoolArchiveExport
{
    public function __construct(private readonly SchoolArchive $archive) {}

    public function annual(School $school, Builder $documents, int $year): string
    {
        return $this->build($school, $documents, $year, null);
    }

    public function backup(School $school, bool $daily = false): ?string
    {
        $key = (string) config('app.key');
        throw_if($key === '', RuntimeException::class, 'A chave da aplicação é necessária para criptografar o backup.');

        $directory = 'school-archive-backups/'.$school->id.'/';
        $date = now('America/Cuiaba');
        $name = $directory.($daily ? $date->toDateString().'-automatico.zip' : $date->format('Y-m-d_His').'-'.Str::uuid().'.zip');
        $lock = $daily ? Cache::lock('school-archive-backup:'.$school->id, 3600) : null;
        if ($lock && ! $lock->get()) {
            return null;
        }

        try {
            $disk = Storage::disk('local');
            if ($daily && $disk->exists($name)) {
                return null;
            }

            $password = hash_hmac('sha256', 'school-archive-backup-v1', $key);
            $path = $this->build($school, SchoolArchiveDocument::where('school_id', $school->id), null, $password);
            try {
                throw_unless(chmod($path, 0600), RuntimeException::class, 'Não foi possível restringir as permissões do backup.');
                throw_unless($disk->move('school-archive-exports/'.basename($path), $name), RuntimeException::class, 'Não foi possível armazenar o backup.');

                return $name;
            } finally {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        } finally {
            $lock?->release();
        }
    }

    private function build(School $school, Builder $documents, ?int $year, ?string $password): string
    {
        $zip = new ZipArchive;
        $directory = Storage::disk('local')->path('school-archive-exports');
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Não foi possível preparar o diretório privado para exportação.');
        }
        $path = tempnam($directory, 'acervo-');
        throw_unless(is_string($path), RuntimeException::class, 'Não foi possível criar a exportação temporária.');
        $open = false;

        try {
            throw_unless($zip->open($path, ZipArchive::OVERWRITE) === true, RuntimeException::class, 'Não foi possível abrir a exportação ZIP.');
            $open = true;
            DB::transaction(function () use ($zip, $school, $documents, $year, $password): void {
                $index = [];
                foreach ($documents->with('versions')->lazyById(100) as $document) {
                    $record = $document->attributesToArray();
                    foreach ($document->versions->sortBy('number') as $version) {
                        $entry = 'pdfs/'.$document->id.'/'.$version->number.'.pdf';
                        $this->add($zip, $entry, $password, fn () => $zip->addFile($this->archive->verifyFile($version), $entry));
                        $metadata = $version->attributesToArray();
                        if ($password === null) {
                            unset($metadata['path']);
                        }
                        $record['versions'][] = $metadata + ['zip_entry' => $entry];
                    }
                    $index[] = $record;
                }
                $manifest = [
                    'format' => 1, 'school_id' => $school->id, 'school' => $school->name,
                    'reference_year' => $year, 'generated_at' => now()->toIso8601String(), 'documents' => $index,
                ];
                $this->addJson($zip, 'indice.json', $manifest, $password);
                if ($password !== null) {
                    foreach (['checklists' => SchoolArchiveChecklistItem::class, 'auditoria' => SchoolArchiveEvent::class] as $label => $model) {
                        $model::where('school_id', $school->id)->chunkById(500, function ($rows) use ($zip, $label, $password): void {
                            $this->addJson($zip, $label.'/'.$rows->first()->id.'.json', $rows->toArray(), $password);
                        });
                    }
                }
            });
            $closed = $zip->close();
            $open = false;
            throw_unless($closed, RuntimeException::class, 'Não foi possível finalizar a exportação ZIP.');

            return $path;
        } catch (Throwable $exception) {
            if ($open) {
                $zip->unchangeAll();
                $zip->close();
            }
            if (is_file($path)) {
                unlink($path);
            }
            throw $exception;
        }
    }

    private function addJson(ZipArchive $zip, string $entry, array $data, ?string $password): void
    {
        $this->add($zip, $entry, $password, fn () => $zip->addFromString($entry, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)));
    }

    private function add(ZipArchive $zip, string $entry, ?string $password, callable $write): void
    {
        throw_unless($write(), RuntimeException::class, 'Não foi possível adicionar um item à exportação.');
        if ($password !== null) {
            throw_unless($zip->setEncryptionName($entry, ZipArchive::EM_AES_256, $password), RuntimeException::class, 'Não foi possível criptografar o backup.');
        }
    }
}
