<?php

namespace App\Http\Controllers;

use App\Models\AcademicCourse;
use App\Models\AcademicYear;
use App\Models\CredentialBook;
use App\Models\CurriculumComponent;
use App\Models\IssuedDocument;
use App\Models\Person;
use App\Models\School;
use App\Models\SchoolArchiveChecklistItem;
use App\Models\SchoolArchiveDocument;
use App\Models\SchoolArchiveEvent;
use App\Models\SchoolClass;
use App\Models\SchoolClassComponent;
use App\Support\SchoolArchive;
use App\Support\SchoolArchiveCatalog as Catalog;
use App\Support\SchoolArchiveExport;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SchoolArchiveController extends Controller
{
    public function __construct(private readonly SchoolArchive $archive) {}

    public function schools(Request $request)
    {
        $user = $request->user();
        abort_unless($user->canManagePeople(), 403);
        $schools = School::query()->when(! $user->isAdministrator(), fn ($query) => $query->whereIn('id', $user->manageableSchoolIds()))
            ->orderBy('name')->get();

        return $schools->count() === 1 ? redirect()->route('school-archive.show', $schools->first()) : view('school-archive.schools', compact('schools'));
    }

    public function show(Request $request, School $school)
    {
        $documents = $this->archive->documents($request->user(), $school)->whereNull('withdrawn_at');
        $books = CredentialBook::where('school_id', $school->id)->withCount('registrations')->orderBy('kind')->get();
        $reviewDue = now('America/Cuiaba')->addDays(30)->toDateString();
        $counts = [
            'Livros de escrituração' => $books->count(),
            'Registros nos livros' => $books->sum('registrations_count'),
            'Aguardando conferência' => (clone $documents)->where('review_status', 'pending')->count(),
            'Inconsistências a resolver' => (clone $documents)->where('review_status', 'needs_review')->count(),
            'Diários de anos fechados sem PDF' => $this->archive->diariesWithoutFile($school)->count(),
            'Prazos a revisar em até 30 dias' => (clone $documents)->where('permanent', false)->whereDate('retention_review_on', '<=', $reviewDue)->count(),
        ];
        $pendingChecklist = SchoolArchiveChecklistItem::where('school_id', $school->id)->where('status', 'pending')
            ->whereNotIn('category', ['student-registration', 'staff-registration'])
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('school_archive_documents as archived')
                ->whereNull('archived.withdrawn_at')
                ->whereColumn('archived.school_id', 'school_archive_checklist_items.school_id')
                ->whereColumn('archived.person_id', 'school_archive_checklist_items.person_id')
                ->whereColumn('archived.category', 'school_archive_checklist_items.category')
                ->where(fn ($year) => $year->where('school_archive_checklist_items.reference_year', 0)
                    ->orWhereColumn('archived.reference_year', 'school_archive_checklist_items.reference_year')))
            ->when(! $this->archive->canReadRestricted($request->user(), $school), fn ($q) => $q->whereNotIn('category', Catalog::RESTRICTED_TYPES))->count();
        $this->archive->event($request->user(), $school->id, 'dashboard_viewed');

        return view('school-archive.show', compact('school', 'books', 'counts', 'pendingChecklist'));
    }

    public function documents(Request $request, School $school)
    {
        abort_unless($request->user()->canManageSchool($school->id), 403);

        return view('school-archive.listing', ['school' => $school, 'title' => __('Arquivo escolar'), 'screen' => 'archive-documents', 'context' => ['school' => $school->id]]);
    }

    public function documentsListing(Request $request, School $school)
    {
        $query = $this->archive->documents($request->user(), $school);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:160'], 'year' => ['nullable', 'integer', 'between:1900,2100'],
            'category' => ['nullable', Rule::in(array_keys(Catalog::TYPES))], 'group' => ['nullable', Rule::in(array_keys(Catalog::GROUPS))],
            'review' => ['nullable', Rule::in(array_keys(Catalog::REVIEW_STATUSES))],
            'course' => ['nullable', 'integer'], 'class' => ['nullable', 'integer'],
            'withdrawn' => ['nullable', 'boolean'], 'due' => ['nullable', 'boolean'],
        ]);
        foreach (['year' => 'reference_year', 'review' => 'review_status', 'course' => 'academic_course_id', 'class' => 'school_class_id', 'category' => 'category'] as $key => $field) {
            if (filled($filters[$key] ?? null)) {
                $query->where($field, $filters[$key]);
            }
        }
        if ($request->filled('group')) {
            $query->whereIn('category', array_keys(Catalog::typesFor($filters['group'])));
        }
        if ($request->filled('q')) {
            $search = trim($filters['q']);
            $term = '%'.$search.'%';
            $categories = array_keys(array_filter(Catalog::TYPES, fn ($type) => mb_stripos(__($type[1]), $search) !== false));
            $query->where(fn ($match) => $match->whereLike('title', $term)
                ->orWhereIn('category', $categories)
                ->orWhereHas('person', fn ($person) => $person->whereLike('full_name', $term))
                ->orWhereHas('versions', fn ($version) => $version->whereLike('original_name', $term))
                ->orWhereHas('schoolClass', fn ($class) => $class->whereLike('name', $term))
                ->orWhereHas('course', fn ($course) => $course->whereLike('name', $term)));
        }
        if ($request->boolean('due')) {
            $query->where('permanent', false)->whereDate('retention_review_on', '<=', now('America/Cuiaba')->addDays(30)->toDateString());
        }
        $records = $query->when(! $request->boolean('withdrawn'), fn ($q) => $q->whereNull('withdrawn_at'))
            ->with('person:id,full_name', 'schoolClass:id,name', 'course:id,name')->latest('document_date')->latest('id')->paginate(10)->withQueryString();
        $types = $this->visibleTypes($request, $school);
        if (isset($filters['group'])) {
            $types = array_intersect_key($types, Catalog::typesFor($filters['group']));
        }
        $this->archive->event($request->user(), $school->id, 'index_viewed');

        return view('livewire.listings.archive-documents', compact('school', 'records', 'filters', 'types') + $this->academicOptions($school, includeComponents: false));
    }

    public function audit(Request $request, School $school)
    {
        abort_unless($request->user()->canManageSchool($school->id), 403);

        return view('school-archive.listing', [
            'school' => $school, 'title' => __('Auditoria do acervo'), 'screen' => 'archive-audit', 'context' => ['school' => $school->id],
        ]);
    }

    public function auditListing(Request $request, School $school)
    {
        abort_unless($request->user()->canManageSchool($school->id), 403);
        $action = $request->validate(['action' => ['nullable', Rule::in(array_keys(Catalog::EVENT_LABELS))]])['action'] ?? null;
        $events = SchoolArchiveEvent::where('school_id', $school->id)
            ->when(! $this->archive->canReadRestricted($request->user(), $school), fn ($query) => $query->where('restricted', false))
            ->when($action, fn ($query) => $query->where('action', $action))
            ->with('actor.person', 'person:id,full_name', 'document:id,title')->latest('id')->paginate(10);

        return view('livewire.listings.archive-audit', compact('events'));
    }

    public function diaries(Request $request, School $school)
    {
        abort_unless($request->user()->canManageSchool($school->id), 403);

        return view('school-archive.listing', ['school' => $school, 'title' => __('Diários sem PDF arquivado'), 'screen' => 'archive-diaries', 'context' => ['school' => $school->id]]);
    }

    public function diariesListing(Request $request, School $school)
    {
        abort_unless($request->user()->canManageSchool($school->id), 403);
        $year = $request->validate(['year' => ['nullable', 'integer', 'between:1900,2100']])['year'] ?? null;
        $diaryRows = $this->archive->diariesWithoutFile($school)
            ->when($year, fn ($query) => $query->whereHas('schoolClass.academicYear', fn ($yearQuery) => $yearQuery->where('reference_year', $year)))
            ->with('schoolClass.academicYear', 'component.course', 'teacher')
            ->orderByDesc('school_class_id')->orderBy('id')->paginate(10);
        $this->archive->event($request->user(), $school->id, 'diaries_viewed');

        return view('livewire.listings.archive-diaries', compact('school', 'diaryRows'));
    }

    public function folders(Request $request, School $school, string $group)
    {
        abort_unless($request->user()->canManageSchool($school->id), 403);

        return view('school-archive.listing', ['school' => $school, 'title' => __(Catalog::GROUPS[$group]), 'screen' => 'archive-folders', 'context' => ['school' => $school->id, 'group' => $group]]);
    }

    public function foldersListing(Request $request, School $school, string $group)
    {
        abort_unless($request->user()->canManageSchool($school->id), 403);
        $filter = $request->validate(['q' => ['nullable', 'string', 'max:160']]);
        $people = $this->archive->people($school, $group)->when(filled($filter['q'] ?? null), fn ($q) => $q->whereLike('full_name', '%'.$filter['q'].'%'))
            ->orderBy('full_name')->orderBy('id')->paginate(10)->withQueryString();
        $this->archive->event($request->user(), $school->id, 'folders_viewed', details: ['group' => $group]);

        return view('livewire.listings.archive-folders', compact('school', 'group', 'people'));
    }

    public function folder(Request $request, School $school, string $group, Person $person)
    {
        $this->authorizeFolder($request, $school, $group, $person);

        return view('school-archive.listing', ['school' => $school, 'title' => $person->full_name, 'screen' => 'archive-folder', 'context' => ['school' => $school->id, 'group' => $group, 'person' => $person->id]]);
    }

    public function folderListing(Request $request, School $school, string $group, Person $person)
    {
        $this->authorizeFolder($request, $school, $group, $person);
        $year = (int) ($request->validate(['year' => ['nullable', 'integer', 'between:1900,2100']])['year'] ?? now('America/Cuiaba')->year);
        $checklist = $this->archive->checklist($request->user(), $school, $person, $group, $year);
        $records = $this->archive->documents($request->user(), $school)->where('person_id', $person->id)
            ->whereIn('category', array_keys(Catalog::typesFor($group)))->with('person:id,full_name', 'schoolClass:id,name', 'course:id,name')->latest('document_date')->latest('id')->paginate(10)->withQueryString();
        $existing = $group === 'student' ? IssuedDocument::where('school_id', $school->id)->where('person_id', $person->id)->whereNull('revoked_at')
            ->whereHas('registration')->with('registration')->latest('id')->paginate(10, pageName: 'issued_page')->withQueryString() : collect();
        $permanent = $group === 'staff' && ! $person->schoolRoles()->where('school_id', $school->id)->whereIn('role', SchoolArchive::STAFF_ROLES)
            ->get()->contains(fn ($role) => $role->isActiveForDate());
        $this->archive->event($request->user(), $school->id, 'folder_viewed', details: ['group' => $group, 'year' => $year], personId: $person->id);

        return view('livewire.listings.archive-folder', compact('school', 'group', 'person', 'year', 'checklist', 'records', 'existing', 'permanent'));
    }

    public function checklist(Request $request, School $school, string $group, Person $person)
    {
        $this->authorizeFolder($request, $school, $group, $person);
        $data = $request->validate([
            'year' => ['required', 'integer', 'between:1900,2100'],
            'category' => ['required', Rule::in(array_keys(array_intersect_key($this->visibleTypes($request, $school), Catalog::typesFor($group))))],
            'status' => ['required', Rule::in(array_keys(Catalog::CHECKLIST_STATUSES))],
            'reference' => ['required_unless:status,pending', 'nullable', 'string', 'max:500'],
        ]);
        $year = in_array($data['category'], Catalog::ANNUAL_CHECKLIST_TYPES, true) ? $data['year'] : 0;
        DB::transaction(function () use ($request, $school, $person, $data, $year): void {
            Person::whereKey($person->id)->lockForUpdate()->firstOrFail();
            $item = SchoolArchiveChecklistItem::updateOrCreate([
                'school_id' => $school->id, 'person_id' => $person->id, 'category' => $data['category'], 'reference_year' => $year,
            ], ['status' => $data['status'], 'reference' => $data['reference'] ?? null]);
            if ($item->wasRecentlyCreated || $item->wasChanged(['status', 'reference'])) {
                $this->archive->event($request->user(), $school->id, 'checklist_updated', details: ['category' => $data['category'], 'year' => $year,
                    'status' => $data['status'], 'reference' => $data['reference'] ?? null], personId: $person->id,
                    restricted: in_array($data['category'], Catalog::RESTRICTED_TYPES, true));
            }
        });

        return redirect()->route('school-archive.folder', [$school, $group, $person, 'year' => $data['year']])->with('status', __('Checklist atualizado.'));
    }

    public function create(Request $request, School $school)
    {
        abort_unless($request->user()->canManageSchool($school->id), 403);
        $types = $this->visibleTypes($request, $school);
        $person = null;
        if ($request->filled('person')) {
            $group = $request->validate(['group' => ['required', Rule::in(Catalog::PERSONAL_GROUPS)]])['group'];
            $person = $this->archive->people($school, $group)->findOrFail($request->integer('person'));
            $types = array_intersect_key($types, Catalog::typesFor($group));
        } else {
            $types = array_diff_key($types, Catalog::typesFor('student'), Catalog::typesFor('staff'));
        }

        return view('school-archive.create', compact('school', 'types', 'person') + $this->academicOptions($school));
    }

    public function store(Request $request, School $school)
    {
        abort_unless($request->user()->canManageSchool($school->id), 403);
        $data = $request->validate($this->pdfRules() + [
            'category' => ['required', Rule::in(array_keys($this->visibleTypes($request, $school)))],
            'title' => ['required', 'string', 'max:255'], 'document_date' => ['required', 'date_format:Y-m-d'],
            'person_id' => ['nullable', 'integer'], 'academic_year_id' => ['nullable', 'integer'],
            'reference_year' => ['nullable', 'integer', 'between:1900,2100'],
            'school_class_id' => ['nullable', 'integer'], 'academic_course_id' => ['nullable', 'integer'],
            'curriculum_component_id' => ['nullable', 'integer'],
            'retention_reference' => ['nullable', 'string', 'max:255'], 'retention_review_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:document_date'],
        ]);
        $group = Catalog::TYPES[$data['category']][0];
        if (in_array($group, Catalog::PERSONAL_GROUPS, true)) {
            if (! $this->archive->people($school, $group)->whereKey($data['person_id'] ?? 0)->exists()) {
                throw ValidationException::withMessages(['person_id' => __('Abra o prontuário ou a pasta da pessoa vinculada à escola.')]);
            }
        } else {
            $data['person_id'] = null;
        }
        $year = $this->validateAcademicLinks($school, $data);
        if ($year && isset($data['reference_year']) && (int) $data['reference_year'] !== (int) $year->reference_year) {
            throw ValidationException::withMessages(['reference_year' => __('O ano de referência deve corresponder ao ano letivo vinculado.')]);
        }
        $data['reference_year'] = $year?->reference_year ?? $data['reference_year'] ?? (int) substr($data['document_date'], 0, 4);
        $data['permanent'] = $group === 'staff';
        if ($data['permanent']) {
            $data['retention_review_on'] = null;
        } elseif ($data['category'] === 'diary' && blank($data['retention_review_on'] ?? null)) {
            $data['retention_review_on'] = Carbon::create($data['reference_year'] + 10, 12, 31)->toDateString();
            $data['retention_reference'] = 'Portaria SEDUC-MT nº 486/2018, art. 5º, VI, n';
        } elseif (filled($data['retention_review_on'] ?? null) && blank($data['retention_reference'] ?? null)) {
            throw ValidationException::withMessages(['retention_reference' => __('Identifique a tabela de temporalidade para o prazo informado.')]);
        }

        return redirect()->route('school-archive.document', $this->archive->store($request->user(), $school, $data['pdf'], collect($data)->except('pdf')->all()))
            ->with('status', __('PDF arquivado e disponível para conferência.'));
    }

    public function document(Request $request, SchoolArchiveDocument $document)
    {
        $this->archive->authorizeDocument($request->user(), $document);
        $school = $document->school;

        return view('school-archive.listing', ['school' => $school, 'title' => $document->title, 'screen' => 'archive-document', 'context' => ['document' => $document->id]]);
    }

    public function documentListing(Request $request, SchoolArchiveDocument $document)
    {
        $this->archive->authorizeDocument($request->user(), $document);
        $this->archive->event($request->user(), $document->school_id, 'document_viewed', $document);
        $versions = $document->versions()->latest('number')->paginate(10, pageName: 'versions_page')->withQueryString();
        $events = $document->events()->with('actor.person')->latest('id')->paginate(10, pageName: 'events_page')->withQueryString();
        $school = $document->school;

        $document->load('person', 'schoolClass', 'course');
        $current = $document->latestVersion()->firstOrFail();

        return view('livewire.listings.archive-document', compact('school', 'document', 'versions', 'events', 'current'));
    }

    public function version(Request $request, SchoolArchiveDocument $document)
    {
        $this->archive->authorizeDocument($request->user(), $document);
        $data = $request->validate($this->pdfRules());
        $this->archive->store($request->user(), $document->school, $data['pdf'], [], $document);

        return back()->with('status', __('Envio processado. Confira o estado da versão atual.'));
    }

    public function review(Request $request, SchoolArchiveDocument $document)
    {
        $this->archive->authorizeDocument($request->user(), $document);
        $data = $request->validate([
            'version' => ['required', 'integer'], 'status' => ['required', Rule::in(['approved', 'needs_review'])],
            'reason' => ['required_if:status,needs_review', 'nullable', 'string', 'max:2000'], 'publish' => ['nullable', 'boolean'],
        ]);
        DB::transaction(function () use ($request, $document, $data): void {
            $record = SchoolArchiveDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
            $version = $record->latestVersion()->firstOrFail();
            if ($record->withdrawn_at || (int) $data['version'] !== $version->number) {
                throw ValidationException::withMessages(['version' => __('O registro mudou. Abra a versão atual para conferir.')]);
            }
            $this->archive->verifyFile($version);
            $publish = $request->boolean('publish') && $data['status'] === 'approved' && in_array($record->category, Catalog::COMMUNITARY_TYPES, true);
            $record->update(['review_status' => $data['status'], 'published_at' => $publish ? now() : null]);
            $this->archive->event($request->user(), $record->school_id, 'reviewed', $record, [
                'version' => $version->number, 'status' => $data['status'], 'published' => $publish, 'reason' => $data['reason'] ?? null,
            ]);
        });

        return back()->with('status', __('Conferência registrada.'));
    }

    public function retention(Request $request, SchoolArchiveDocument $document)
    {
        $this->archive->authorizeDocument($request->user(), $document);
        $data = $request->validate([
            'retention_review_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$document->document_date->toDateString()],
            'retention_reference' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        DB::transaction(function () use ($request, $document, $data): void {
            $record = SchoolArchiveDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
            $before = $record->only(['retention_reference', 'retention_review_on']);
            $record->update([
                'retention_review_on' => $record->permanent ? null : ($data['retention_review_on'] ?? null),
                'retention_reference' => $data['retention_reference'],
            ]);
            $this->archive->event($request->user(), $record->school_id, 'retention_updated', $record, [
                'before' => $before, 'after' => $record->only(array_keys($before)), 'reason' => $data['reason'],
            ]);
        });

        return back()->with('status', __('Revisão de guarda registrada.'));
    }

    public function export(Request $request, School $school, SchoolArchiveExport $export)
    {
        $documents = $this->archive->documents($request->user(), $school);
        $data = $request->validate(['year' => ['required', 'integer', 'between:1900,2100']]);
        $year = (int) $data['year'];
        $path = $export->annual($school, $documents->where('reference_year', $year), $year);
        $this->archive->event($request->user(), $school->id, 'annual_exported', details: ['year' => $year]);

        return response()->download($path, 'acervo-escola-'.$school->id.'-'.$year.'.zip', ['Cache-Control' => 'private, no-store'])
            ->deleteFileAfterSend();
    }

    public function withdraw(Request $request, SchoolArchiveDocument $document)
    {
        $this->archive->authorizeDocument($request->user(), $document);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        DB::transaction(function () use ($request, $document, $data): void {
            $record = SchoolArchiveDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
            if ($record->withdrawn_at === null) {
                $record->update(['withdrawn_at' => now(), 'published_at' => null]);
                $this->archive->event($request->user(), $record->school_id, 'withdrawn', $record, $data);
            }
        });

        return back()->with('status', __('Documento retirado de uso. Suas versões permanecem no acervo.'));
    }

    public function community(Request $request)
    {
        return view('school-archive.listing', ['school' => null, 'title' => __('Consulta institucional'), 'screen' => 'archive-community', 'context' => []]);
    }

    public function communityListing(Request $request)
    {
        $schools = $request->user()->visibleSchoolIds();
        $records = SchoolArchiveDocument::whereIn('school_id', $schools)->whereIn('category', Catalog::COMMUNITARY_TYPES)
            ->whereNotNull('published_at')->where('review_status', 'approved')->whereNull('withdrawn_at')->with('school', 'latestVersion')
            ->orderByDesc('document_date')->orderByDesc('id')->paginate(10);
        foreach ($records->pluck('school_id')->unique() as $schoolId) {
            $this->archive->event($request->user(), $schoolId, 'community_viewed');
        }

        return view('livewire.listings.archive-community', compact('records'));
    }

    public function download(Request $request, SchoolArchiveDocument $document, int $version)
    {
        if ($request->user()->canManageSchool($document->school_id)) {
            $this->archive->authorizeDocument($request->user(), $document);
            $asset = $document->versions()->where('number', $version)->firstOrFail();
        } else {
            $asset = DB::transaction(function () use ($request, $document, $version) {
                $record = SchoolArchiveDocument::whereKey($document->id)->sharedLock()->firstOrFail();
                abort_unless(in_array($record->school_id, $request->user()->visibleSchoolIds(), true)
                    && in_array($record->category, Catalog::COMMUNITARY_TYPES, true) && $record->published_at
                    && $record->review_status === 'approved' && ! $record->withdrawn_at, 403);
                $current = $record->latestVersion()->firstOrFail();
                abort_unless($current->number === $version, 404);

                return $current;
            });
        }
        $path = $this->archive->verifyFile($asset);
        $this->archive->event($request->user(), $document->school_id, 'downloaded', $document, ['version' => $asset->number]);

        return response()->download($path, $asset->original_name, ['Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function visibleTypes(Request $request, School $school): array
    {
        return $this->archive->canReadRestricted($request->user(), $school)
            ? Catalog::TYPES : array_diff_key(Catalog::TYPES, array_flip(Catalog::RESTRICTED_TYPES));
    }

    private function authorizeFolder(Request $request, School $school, string $group, Person $person): void
    {
        abort_unless($request->user()->canManageSchool($school->id), 403);
        abort_unless($this->archive->people($school, $group)->whereKey($person->id)->exists(), 404);
    }

    private function pdfRules(): array
    {
        return ['pdf' => ['required', 'file', 'mimes:pdf', 'extensions:pdf', 'max:20480']];
    }

    private function academicOptions(School $school, bool $includeComponents = true): array
    {
        $years = $school->academicYears()->orderByDesc('reference_year')->orderBy('name')->get();
        $courses = AcademicCourse::whereIn('academic_year_id', $years->modelKeys())->with('academicYear:id,reference_year')->orderBy('name')->get();
        $classes = SchoolClass::whereIn('academic_year_id', $years->modelKeys())->with('academicYear:id,reference_year')->orderBy('name')->get();

        $components = $includeComponents ? CurriculumComponent::whereIn('academic_course_id', $courses->modelKeys())
            ->with('course.academicYear')->orderBy('name')->get() : collect();

        return compact('years', 'courses', 'classes', 'components');
    }

    private function validateAcademicLinks(School $school, array &$data): ?AcademicYear
    {
        $class = filled($data['school_class_id'] ?? null) ? SchoolClass::whereHas('academicYear', fn ($q) => $q->where('school_id', $school->id))->find($data['school_class_id']) : null;
        $course = filled($data['academic_course_id'] ?? null) ? AcademicCourse::whereHas('academicYear', fn ($q) => $q->where('school_id', $school->id))->find($data['academic_course_id']) : null;
        $id = $data['academic_year_id'] ?? $class?->academic_year_id ?? $course?->academic_year_id;
        $year = $id ? $school->academicYears()->find($id) : null;
        if (($id && ! $year) || (filled($data['school_class_id'] ?? null) && (! $class || $class->academic_year_id !== $year?->id))
            || (filled($data['academic_course_id'] ?? null) && (! $course || $course->academic_year_id !== $year?->id || ($class && ! $class->courses()->where('academic_courses.id', $course->id)->exists())))) {
            throw ValidationException::withMessages(['academic_year_id' => __('Selecione ano, turma e matriz correspondentes à escola e entre si.')]);
        }
        if (filled($data['curriculum_component_id'] ?? null)) {
            $valid = $class && SchoolClassComponent::where('school_class_id', $class->id)->where('curriculum_component_id', $data['curriculum_component_id'])->exists();
            if (! $valid) {
                throw ValidationException::withMessages(['curriculum_component_id' => __('Selecione um componente vinculado à turma.')]);
            }
            $component = CurriculumComponent::findOrFail($data['curriculum_component_id']);
            if ($course && $component->academic_course_id !== $course->id) {
                throw ValidationException::withMessages(['curriculum_component_id' => __('O componente pertence a outra matriz.')]);
            }
            $data['academic_course_id'] = $component->academic_course_id;
        }
        $data['academic_year_id'] = $year?->id;

        return $year;
    }
}
