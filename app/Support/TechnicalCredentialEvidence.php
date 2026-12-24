<?php

namespace App\Support;

use App\Models\AcademicCourse;
use App\Models\CredentialRegistryFile;
use App\Models\SchoolArchiveDocument;
use App\Models\SchoolArchiveVersion;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class TechnicalCredentialEvidence
{
    public const LABELS = [
        'authorization_act' => 'Ato autorizativo publicado',
        'authorized_continuation' => 'Comprovante de continuidade dos estudos',
    ];

    public function __construct(private SchoolArchive $archive, private CredentialRegistry $registry) {}

    private function checkScope(SchoolClass $class, AcademicCourse $course): void
    {
        abort_unless($course->stage === AcademicCourse::STAGE_TECHNICAL && $course->technicalProgram
            && $course->technicalProgram->school_id === $class->academicYear->school_id
            && $course->academic_year_id === $class->academic_year_id && $class->courses()->whereKey($course->id)->exists(), 404);
    }

    public function scopeKey(AcademicCourse $course): string
    {
        $program = $course->technicalProgram;

        return hash('sha256', json_encode([$program->id, $program->authorization_act, $program->official_gazette_reference,
            $program->authorization_starts_at?->toDateString(), $program->authorization_ends_at?->toDateString()], JSON_THROW_ON_ERROR));
    }

    private function document(SchoolClass $class, AcademicCourse $course, string $kind): ?SchoolArchiveDocument
    {
        return SchoolArchiveDocument::where('school_id', $class->academicYear->school_id)
            ->where('category', 'authorization')->whereNull('person_id')
            ->where('academic_year_id', $course->academic_year_id)->where('school_class_id', $class->id)
            ->where('academic_course_id', $course->id)
            ->whereHas('events', fn ($q) => $q->where('action', 'technical_offer')
                ->where('details->kind', $kind)->where('details->scope', $this->scopeKey($course)))
            ->with('latestVersion')->latest('id')->first();
    }

    public function save(User $user, SchoolClass $class, AcademicCourse $course, string $kind, UploadedFile $file, string $scope, string $date): void
    {
        $this->checkScope($class, $course);
        abort_unless(isset(self::LABELS[$kind]) && $user->canManageSchool($class->academicYear->school_id), 403);
        DB::transaction(function () use ($user, $class, $course, $kind, $file, $scope, $date) {
            $program = $course->technicalProgram()->lockForUpdate()->firstOrFail();
            $course->setRelation('technicalProgram', $program);
            if (! hash_equals($this->scopeKey($course), $scope) || blank($program->authorization_act)) {
                throw ValidationException::withMessages(['pdf' => 'Confira o ato de autorização salvo no cadastro do curso antes de anexar o PDF.']);
            }
            $school = $class->academicYear->school;
            $current = $this->document($class, $course, $kind);
            $new = ! $current || $current->withdrawn_at;
            $record = $this->archive->store($user, $school, $file, [
                'category' => 'authorization', 'title' => Str::limit(self::LABELS[$kind].' · '.$class->name.' · '.$program->authorization_act, 250),
                'academic_year_id' => $course->academic_year_id, 'academic_course_id' => $course->id, 'school_class_id' => $class->id,
                'reference_year' => $class->academicYear->reference_year, 'document_date' => $date,
            ], $new ? null : $current);
            if ($new) {
                $this->archive->event($user, $school->id, 'technical_offer', $record, [
                    'program_id' => $program->id, 'kind' => $kind, 'scope' => $scope,
                ]);
            }
        });
    }

    public function current(SchoolClass $class, AcademicCourse $course): array
    {
        $this->checkScope($class, $course);
        $files = [];
        foreach (self::LABELS as $kind => $label) {
            $document = $this->document($class, $course, $kind);
            if ($document) {
                if (! $document->withdrawn_at && $document->review_status !== 'needs_review' && $document->latestVersion) {
                    $version = $document->latestVersion;
                    $files[$kind] = ['version_id' => $version->id, 'document_id' => $document->id,
                        'number' => $version->number, 'sha256' => $version->sha256];
                }
            } elseif ($legacy = $this->legacyFile($class, $course, $kind)) {
                $files[$kind] = ['registry_id' => $legacy->id, 'sha256' => $legacy->sha256];
            }
        }

        return $files;
    }

    // Diplomas anteriores guardavam esses anexos no livro individual.
    private function legacyFile(SchoolClass $class, AcademicCourse $course, string $kind): ?CredentialRegistryFile
    {
        $program = $course->technicalProgram;
        $schoolId = $class->academicYear->school_id;
        $file = CredentialRegistryFile::where('kind', $kind)
            ->whereHas('book', fn ($q) => $q->where('school_id', $schoolId))
            ->whereHas('registration.document', fn ($q) => $q->where('school_id', $schoolId)
                ->where('type', 'technical-course-diploma')->whereNull('revoked_at')
                ->where('payload->is_final', true)->where('payload->course_id', $course->id)
                ->where('payload->program_id', $program->id)
                ->whereIn('payload->enrollment_id', $class->enrollments()->select('student_enrollments.id')))
            ->with('registration')->latest('id')->first();
        $snapshot = $file?->registration?->snapshot;
        if (! $file || $file->credential_book_id !== $file->registration->credential_book_id
            || ($snapshot['program']['authorization_act'] ?? null) !== $program->authorization_act
            || ($snapshot['program']['official_gazette_reference'] ?? null) !== $program->official_gazette_reference
            || ($snapshot['authorization_dates']['starts_at'] ?? null) !== $program->authorization_starts_at?->toDateString()
            || ($snapshot['authorization_dates']['ends_at'] ?? null) !== $program->authorization_ends_at?->toDateString()) {
            return null;
        }

        return $file;
    }

    public function forIssue(SchoolClass $class, AcademicCourse $course, string $kind, string $date, array $hashes): array
    {
        $required = $kind === 'diploma' ? ['authorization_act' => 'authorization_pdf'] : [];
        if ($date > $course->technicalProgram->authorization_ends_at->toDateString()) {
            $required['authorized_continuation'] = 'continuation_proof';
        }
        if (! $required) {
            return [];
        }
        $files = $this->current($class, $course);
        foreach ($required as $key => $field) {
            $file = $files[$key] ?? null;
            $expected = $hashes[$key] ?? null;
            if (! $file || ($expected && ! hash_equals($file['sha256'], $expected))) {
                throw ValidationException::withMessages([$field => self::LABELS[$key].' ausente ou alterado. Confira os documentos da turma no cadastro do curso e atualize a página.']);
            }
            try {
                $this->bytes($class->academicYear->school_id, $file);
            } catch (HttpExceptionInterface $error) {
                if (! in_array($error->getStatusCode(), [404, 409], true)) {
                    throw $error;
                }
                throw ValidationException::withMessages([$field => self::LABELS[$key].' indisponível ou com divergência. Confira o PDF da turma no cadastro do curso.']);
            }
        }

        return array_intersect_key($files, $required);
    }

    public static function url(array $file): string
    {
        return isset($file['registry_id']) ? route('credential-registry.files', $file['registry_id'])
            : route('school-archive.download', [$file['document_id'], $file['number']]);
    }

    public function bytes(int $schoolId, array $file): string
    {
        if (isset($file['registry_id'])) {
            $asset = CredentialRegistryFile::whereHas('book', fn ($q) => $q->where('school_id', $schoolId))
                ->whereIn('kind', array_keys(self::LABELS))->findOrFail($file['registry_id']);

            return $this->registry->bytes($asset->file_path, $file['sha256']);
        }
        $version = SchoolArchiveVersion::whereHas('document', fn ($q) => $q->where('school_id', $schoolId)->where('category', 'authorization'))
            ->where('document_id', $file['document_id'])->where('number', $file['number'])->findOrFail($file['version_id']);

        return $this->registry->bytes($version->path, $file['sha256']);
    }
}
