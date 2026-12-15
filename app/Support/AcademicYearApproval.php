<?php

namespace App\Support;

use App\Models\AcademicYear;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AcademicYearApproval
{
    /** @param list<UploadedFile> $files */
    public function register(AcademicYear $academicYear, User $actor, ?string $date, array $files): void
    {
        $disk = Storage::disk('local');
        $paths = [];

        try {
            DB::transaction(function () use ($academicYear, $actor, $date, $files, $disk, &$paths): void {
                $year = AcademicYear::query()->lockForUpdate()->findOrFail($academicYear->id);
                $date = $date === null ? null : Carbon::parse($date)->toDateString();
                if ($year->approved_at === null && ($date === null || $year->isPlanningReadOnly())) {
                    throw ValidationException::withMessages([
                        'approved_at' => $year->isPlanningReadOnly()
                            ? __('Este ano letivo está fechado para homologação.')
                            : __('Informe a data da homologação.'),
                    ]);
                }
                if ($date !== null && $year->approved_at !== null && $date !== $year->approved_at->toDateString()) {
                    throw ValidationException::withMessages(['approved_at' => __('Este ano letivo já tem uma data de homologação registrada.')]);
                }

                foreach ($files as $file) {
                    $hash = hash_file('sha256', $file->getPathname());
                    if ($hash === false) {
                        throw ValidationException::withMessages(['approval_documents' => __('Não foi possível ler o PDF de comprovação.')]);
                    }
                    $existing = $year->approvalDocuments()->where('sha256', $hash)->first();
                    if ($existing && $disk->exists($existing->path)) {
                        continue;
                    }

                    $path = $existing?->path ?? 'academic-year-approvals/'.$year->id.'/'.Str::uuid().'.pdf';
                    $paths[] = $path;
                    if ($disk->putFileAs(dirname($path), $file, basename($path), 'private') === false) {
                        throw ValidationException::withMessages(['approval_documents' => __('Não foi possível arquivar o PDF de comprovação.')]);
                    }

                    if (! $existing) {
                        $name = preg_replace('/\p{C}/u', '', basename(str_replace('\\', '/', $file->getClientOriginalName())));
                        $year->approvalDocuments()->create([
                            'uploaded_by_user_id' => $actor->id, 'name' => Str::limit($name ?: 'comprovante.pdf', 255, ''),
                            'path' => $path, 'sha256' => $hash,
                        ]);
                    }
                }

                if ($year->approved_at === null) {
                    $year->update(['approved_at' => $date]);
                }
            });
        } catch (Throwable $exception) {
            $disk->delete($paths);
            throw $exception;
        }
    }
}
