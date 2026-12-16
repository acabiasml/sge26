<?php

namespace App\Support;

use App\Models\Person;
use App\Models\PersonSchoolRole;
use App\Models\School;
use App\Models\SchoolArchiveChecklistItem;
use App\Models\SchoolArchiveDocument;
use App\Models\SchoolArchiveEvent;
use App\Models\SchoolArchiveVersion;
use App\Models\SchoolClassComponent;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class SchoolArchive
{
    public const STAFF_ROLES = [PersonSchoolRole::ROLE_MANAGER, PersonSchoolRole::ROLE_TEACHER, PersonSchoolRole::ROLE_EMPLOYEE];

    public function canReadRestricted(User $user, School $school): bool
    {
        if ($user->isAdministrator()) {
            return true;
        }

        if (! $user->canManageSchool($school->id)) {
            return false;
        }

        $staff = SchoolSignatureStaff::forSchool($school);

        return in_array($user->person_id, [$staff[PersonSchoolRole::POSITION_DIRECTOR]?->id, $staff[PersonSchoolRole::POSITION_SECRETARY]?->id], true);
    }

    public function documents(User $user, School $school): Builder
    {
        abort_unless($user->canManageSchool($school->id), 403);

        return SchoolArchiveDocument::where('school_id', $school->id)
            ->when(! $this->canReadRestricted($user, $school), fn ($q) => $q->whereNotIn('category', SchoolArchiveCatalog::RESTRICTED_TYPES));
    }

    public function authorizeDocument(User $user, SchoolArchiveDocument $document): void
    {
        abort_unless($user->canManageSchool($document->school_id), 403);
        if (in_array($document->category, SchoolArchiveCatalog::RESTRICTED_TYPES, true)) {
            abort_unless($this->canReadRestricted($user, $document->school), 403);
        }
    }

    public function people(School $school, string $group): Builder
    {
        $roles = $group === 'staff' ? self::STAFF_ROLES : [PersonSchoolRole::ROLE_STUDENT];

        return Person::query()->where(fn ($query) => $query
            ->whereHas('schoolRoles', fn ($role) => $role->where('school_id', $school->id)->whereIn('role', $roles))
            ->when($group === 'student', fn ($q) => $q->orWhereHas('studentEnrollments.schoolClass.academicYear', fn ($year) => $year->where('school_id', $school->id)))
            ->orWhereIn('id', SchoolArchiveDocument::where('school_id', $school->id)
                ->whereIn('category', array_keys(SchoolArchiveCatalog::typesFor($group)))->whereNotNull('person_id')->select('person_id')));
    }

    public function diariesWithoutFile(School $school): Builder
    {
        return SchoolClassComponent::query()->whereHas('schoolClass.academicYear', fn ($year) => $year->where('school_id', $school->id)->whereNotNull('closed_at'))
            ->whereDoesntHave('schoolClass', fn ($class) => $class->operational())
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('school_archive_documents as archive')
                ->where('archive.school_id', $school->id)->where('archive.category', 'diary')->whereNull('archive.withdrawn_at')
                ->whereColumn('archive.school_class_id', 'school_class_components.school_class_id')
                ->whereColumn('archive.curriculum_component_id', 'school_class_components.curriculum_component_id'));
    }

    public function store(User $user, School $school, UploadedFile $file, array $data, ?SchoolArchiveDocument $document = null): SchoolArchiveDocument
    {
        abort_unless($user->canManageSchool($school->id) && (! $document || $document->school_id === $school->id), 403);
        $disk = Storage::disk('local');
        $hash = hash_file('sha256', $file->getPathname());
        if ($hash === false) {
            throw ValidationException::withMessages(['pdf' => __('Não foi possível ler o PDF.')]);
        }

        $path = null;
        try {
            return DB::transaction(function () use ($user, $school, $file, $data, $document, $disk, $hash, &$path): SchoolArchiveDocument {
                $record = $document
                    ? SchoolArchiveDocument::query()->lockForUpdate()->findOrFail($document->id)
                    : SchoolArchiveDocument::create($data + ['school_id' => $school->id]);
                $this->authorizeDocument($user, $record);
                if ($record->withdrawn_at) {
                    throw ValidationException::withMessages(['pdf' => __('O registro foi retirado de uso.')]);
                }
                $current = $record->latestVersion()->first();
                if ($current?->sha256 === $hash) {
                    return $record;
                }

                $path = 'school-archive/'.$school->id.'/'.Str::uuid().'.pdf';
                throw_unless($disk->putFileAs(dirname($path), $file, basename($path), 'private'), \RuntimeException::class, 'Não foi possível arquivar o PDF.');
                $name = preg_replace('/\p{C}/u', '', basename(str_replace('\\', '/', $file->getClientOriginalName())));
                $version = $record->versions()->create([
                    'uploaded_by_user_id' => $user->id, 'number' => ($current?->number ?? 0) + 1,
                    'original_name' => Str::limit($name ?: 'documento.pdf', 255, ''), 'path' => $path,
                    'sha256' => $hash, 'bytes' => $file->getSize(),
                ]);
                $record->update(['review_status' => 'pending', 'published_at' => null]);
                $this->event($user, $school->id, 'version_added', $record, ['version' => $version->number, 'sha256' => $hash]);

                return $record;
            });
        } catch (Throwable $exception) {
            if ($path !== null) {
                $disk->delete($path);
            }
            throw $exception;
        }
    }

    public function verifyFile(SchoolArchiveVersion $version): string
    {
        $disk = Storage::disk('local');
        abort_unless($disk->exists($version->path), 404);
        $path = $disk->path($version->path);
        $digest = hash_file('sha256', $path);
        abort_unless(is_string($digest) && hash_equals($version->sha256, $digest), 409, __('A integridade do arquivo divergiu.'));

        return $path;
    }

    public function event(User $user, int $schoolId, string $action, ?SchoolArchiveDocument $document = null, array $details = [], ?int $personId = null, bool $restricted = false): void
    {
        SchoolArchiveEvent::create([
            'school_id' => $schoolId, 'actor_user_id' => $user->id, 'action' => $action,
            'document_id' => $document?->id, 'person_id' => $document?->person_id ?? $personId,
            'restricted' => $restricted || in_array($document?->category, SchoolArchiveCatalog::RESTRICTED_TYPES, true),
            'details' => $details,
        ]);
    }

    public function checklist(User $user, School $school, Person $person, string $group, int $year): array
    {
        $types = SchoolArchiveCatalog::typesFor($group);
        if (! $this->canReadRestricted($user, $school)) {
            $types = array_diff_key($types, array_flip(SchoolArchiveCatalog::RESTRICTED_TYPES));
        }
        $items = SchoolArchiveChecklistItem::where('school_id', $school->id)->where('person_id', $person->id)
            ->whereIn('reference_year', [0, $year])->whereIn('category', array_keys($types))->get()->keyBy(fn ($item) => $item->category.'|'.$item->reference_year);
        $documents = $this->documents($user, $school)->where('person_id', $person->id)->whereNull('withdrawn_at')->get()->groupBy('category');

        $result = [];
        foreach ($types as $key => $type) {
            $annual = in_array($key, SchoolArchiveCatalog::ANNUAL_CHECKLIST_TYPES, true);
            $item = $items->get($key.'|'.($annual ? $year : 0));
            $hasFile = ($documents->get($key) ?? collect())->contains(fn ($document) => ! $annual || $document->reference_year == $year);
            $isRegistration = in_array($key, ['student-registration', 'staff-registration'], true);
            $result[$key] = ['label' => $type[1], 'sources' => $type[2], 'status' => $hasFile || $isRegistration ? 'present' : ($item?->status ?? 'pending'),
                'reference' => $item?->reference, 'has_file' => $hasFile, 'annual' => $annual, 'from_system' => $isRegistration];
        }

        return $result;
    }
}
