<?php

namespace App\Http\Controllers;

use App\Models\AcademicCourse;
use App\Models\IssuedDocument;
use App\Models\Person;
use App\Models\School;
use App\Models\StudentAcademicHistory;
use App\Models\StudentAcademicHistoryYear;
use App\Models\StudentEnrollment;
use App\Models\StudentHistoryDraft;
use App\Models\User;
use App\Support\BrazilianStates;
use App\Support\CurriculumAreaStage;
use App\Support\CredentialRegistry;
use App\Support\HistoryCatalogIntegrator;
use App\Support\HistoryCurriculumCatalog;
use App\Support\HistoryDocumentVersion;
use App\Support\OfficialDocumentCompliance;
use App\Support\PersonNameSearch;
use App\Support\PdfLetterhead;
use App\Support\SchoolRecordPdf;
use App\Support\SchoolSignatureStaff;
use App\Support\StudentAcademicHistoryCompleteness;
use App\Support\StudentAcademicHistoryPdf;
use App\Support\StudentHistoryConsolidator;
use App\Support\StudentHistoryDraftData;
use App\Support\StudentHistoryEditGuard;
use App\Support\StudentTechnicalItinerary;
use App\Support\UnifiedStudentHistorySynchronizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class StudentAcademicHistoryController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()->canManagePeople(), 403);
        $isAdministrator = $request->user()->isAdministrator();
        $schools = $isAdministrator ? School::query()->where('active', true)->orderBy('name')->get() : collect();
        $selectedSchoolId = $isAdministrator && $request->filled('school') ? $request->integer('school') : null;
        abort_if($selectedSchoolId && ! $schools->contains('id', $selectedSchoolId), 404);
        $schoolIds = $isAdministrator
            ? ($selectedSchoolId ? [$selectedSchoolId] : $schools->pluck('id')->all())
            : $request->user()->manageableSchoolIds();

        $students = Person::query()
            ->whereHas('studentEnrollments.schoolClass.academicYear', fn ($query) => $query->whereIn('school_id', $schoolIds))
            ->when($request->filled('q'), fn ($query) => PersonNameSearch::apply($query, (string) $request->input('q')))
            ->withCount(['studentEnrollments' => fn ($query) => $query->whereHas('schoolClass.academicYear', fn ($academicYearQuery) => $academicYearQuery->whereIn('school_id', $schoolIds))])
            ->with(['academicHistories' => fn ($query) => $query->where('is_unified', true)->withCount('years')])
            ->orderBy('full_name')
            ->paginate(10)
            ->withQueryString();

        return view('student-histories.index', compact('students', 'schools', 'selectedSchoolId', 'isAdministrator'));
    }

    public function student(Request $request, Person $person, StudentAcademicHistoryCompleteness $completeness): View
    {
        $this->authorizeEnrolledStudent($request, $person);

        $this->synchronizeExistingHistories($request, $person);

        $visibleSchoolIds = $request->user()->manageableSchoolIds();
        $person->load(['academicHistories' => fn ($query) => $query
            ->when(! $request->user()->isAdministrator(), fn ($query) => $query->where(function ($query) use ($visibleSchoolIds): void {
                $query->whereNull('school_id')->orWhereIn('school_id', $visibleSchoolIds);
            }))
            ->with('years.records.component')->withCount(['years', 'components'])]);
        $unidentifiedTechnicalHistories = $person->academicHistories->filter(fn ($history) => ! $history->technical_course_id
            && app(StudentHistoryConsolidator::class)->stage($history) === AcademicCourse::STAGE_TECHNICAL
            && $history->years->contains(fn ($year) => $year->source !== 'system'));
        $person->setRelation('academicHistories', $person->academicHistories->filter(fn ($history) => $history->education_stage !== AcademicCourse::STAGE_TECHNICAL || app(StudentTechnicalItinerary::class)->canIssue($history)));
        $unifiedHistories = $person->academicHistories->where('is_unified', true);

        return view('student-histories.student', [
            'person' => $person,
            'unidentifiedTechnicalHistories' => $unidentifiedTechnicalHistories,
            'historyCompleteness' => $unifiedHistories->mapWithKeys(fn ($history) => [$history->id => $completeness->evaluate($history)]),
            'separateHistories' => $person->academicHistories->where('is_unified', false)->filter(fn ($history) => $history->years->isNotEmpty()),
            'availableHistoryStages' => $this->availableHistoryStages($request, $person),
            'technicalCourses' => app(StudentTechnicalItinerary::class)->independentCourses($person, $request->user()->isAdministrator() ? null : $visibleSchoolIds),
        ]);
    }

    public function identifyTechnicalCourse(Request $request, Person $person, StudentAcademicHistory $history, UnifiedStudentHistorySynchronizer $synchronizer): RedirectResponse
    {
        $this->authorizeEnrolledStudent($request, $person);
        abort_unless($history->person_id === $person->id && ! $history->technical_course_id
            && app(StudentHistoryConsolidator::class)->stage($history) === AcademicCourse::STAGE_TECHNICAL, 404);
        abort_unless($request->user()->canManageSchool($history->school_id), 403);
        $request->validate(['technical_course_id' => ['required', 'integer']]);
        $course = app(StudentTechnicalItinerary::class)->independentCourses($person, $request->user()->isAdministrator() ? null : $request->user()->manageableSchoolIds())->firstWhere('id', $request->integer('technical_course_id'));
        abort_unless($course, 422);
        if ($history->years()->where('source', '!=', 'system')->whereHas('records.curriculumComponent', fn ($q) => $q->where('academic_course_id', '!=', $course->id))->exists()) {
            throw ValidationException::withMessages(['technical_course_id' => __('Os registros identificam outra oferta técnica. Nenhum lançamento foi movido.')]);
        }
        $target = DB::transaction(function () use ($request, $person, $history, $course, $synchronizer) {
            // O documento antigo permanece arquivado; somente os anos manuais identificados
            // pela gestão são incorporados, com seus IDs e valores originais.
            $history->update(['is_unified' => false, 'education_stage' => null, 'technical_course_id' => $course->id]);

            return $synchronizer->synchronize($person, $course->academicYear->school_id, $request->user()->person_id, AcademicCourse::STAGE_TECHNICAL, $course->id);
        });

        return redirect()->route('people.histories.edit', [$person, $target])->with('status', __('Lançamentos técnicos identificados e preservados no histórico do curso.'));
    }

    public function unified(Request $request, Person $person, string $stage, UnifiedStudentHistorySynchronizer $synchronizer): RedirectResponse
    {
        $this->authorizeEnrolledStudent($request, $person);
        abort_unless(in_array($stage, [
            AcademicCourse::STAGE_ELEMENTARY,
            AcademicCourse::STAGE_HIGH_SCHOOL,
            AcademicCourse::STAGE_TECHNICAL,
        ], true), 404);
        if (! in_array($stage, $this->availableHistoryStages($request, $person), true)) {
            throw ValidationException::withMessages([
                'stage' => __('O histórico só pode ser iniciado para uma etapa em que o estudante possua matrícula registrada.'),
            ]);
        }
        $technicalCourse = null;
        if ($stage === AcademicCourse::STAGE_TECHNICAL) {
            $eligible = app(StudentTechnicalItinerary::class)->independentCourses($person, $request->user()->isAdministrator() ? null : $request->user()->manageableSchoolIds());
            $technicalCourse = $request->filled('technical_course_id') ? $eligible->firstWhere('id', $request->integer('technical_course_id')) : ($eligible->count() === 1 ? $eligible->first() : null);
            if (! $technicalCourse) {
                throw ValidationException::withMessages(['technical_course_id' => __('Selecione um curso técnico independente disponível para este estudante.')]);
            }
        }
        $schoolId = $person->studentEnrollments()
            ->whereHas('courses', fn ($query) => $query->where('stage', $stage)->when($technicalCourse, fn ($q) => $q->whereKey($technicalCourse->id)))
            ->whereHas('schoolClass.academicYear', fn ($query) => $query
                ->whereIn('school_id', $request->user()->isAdministrator() ? School::query()->pluck('id') : $request->user()->manageableSchoolIds()))
            ->with('schoolClass.academicYear')
            ->latest('enrolled_at')
            ->first()
            ?->schoolClass->academicYear->school_id;
        $schoolId ??= $person->academicHistories()->where('is_unified', true)->where('education_stage', $stage)
            ->when(! $request->user()->isAdministrator(), fn ($query) => $query->whereIn('school_id', $request->user()->manageableSchoolIds()))
            ->value('school_id');
        abort_unless($schoolId, 404);
        $history = $synchronizer->synchronize($person, $schoolId, $request->user()->person_id, $stage, $technicalCourse?->id);

        return redirect()->route('people.histories.show', [$person, $history])
            ->with('status', __('Histórico unificado atualizado com os dados disponíveis no sistema. Os lançamentos manuais foram preservados.'));
    }

    public function importYear(Request $request, Person $person, string $stage, StudentAcademicHistoryYear $year, UnifiedStudentHistorySynchronizer $synchronizer): RedirectResponse
    {
        $this->authorizeEnrolledStudent($request, $person);
        $source = $year->history;
        abort_unless($source && $source->person_id === $person->id, 404);
        $this->authorizeHistory($request, $person, $source);
        abort_unless(in_array($stage, [AcademicCourse::STAGE_ELEMENTARY, AcademicCourse::STAGE_HIGH_SCHOOL, AcademicCourse::STAGE_TECHNICAL], true)
            && $year->stage === AcademicCourse::STAGE_LABELS[$stage], 422);
        $history = $synchronizer->synchronize($person, $source->school_id, $request->user()->person_id, $stage);

        return redirect()->route('people.histories.show', [$person, $history])
            ->with('status', __('Lançamentos incorporados ao histórico único da etapa.'));
    }

    public function editDetails(Request $request, Person $person, StudentAcademicHistory $history): View|RedirectResponse
    {
        $this->authorizeHistory($request, $person, $history);
        if (! $history->is_unified && ($canonical = $this->canonicalHistory($request, $person, $history, app(UnifiedStudentHistorySynchronizer::class)))) {
            return redirect()->route('people.histories.details.edit', [$person, $canonical]);
        }

        return view('student-histories.edit-details', [
            'person' => $person,
            'history' => $history,
            'schools' => $this->schools($request),
        ]);
    }

    public function updateDetails(Request $request, Person $person, StudentAcademicHistory $history): RedirectResponse
    {
        $this->authorizeHistory($request, $person, $history);
        if (! $history->is_unified && ! $history->active) {
            throw ValidationException::withMessages(['history' => __('Este documento foi incorporado ao histórico da etapa. Edite os dados no documento único.')]);
        }
        $completionRules = [];
        if ($history->education_stage === AcademicCourse::STAGE_HIGH_SCHOOL) {
            $today = now('America/Cuiaba')->toDateString();
            $completionRules = [
                'course_entered_on' => ['nullable', 'required_with:course_entry_method,course_entry_year,course_entry_semester,course_completed_on', 'date_format:Y-m-d', 'before_or_equal:'.$today],
                'course_entry_method' => ['nullable', 'required_with:course_entered_on,course_entry_year,course_entry_semester,course_completed_on', 'string', 'max:120'],
                'course_entry_year' => ['nullable', 'required_with:course_entered_on,course_entry_method,course_entry_semester,course_completed_on', 'integer', 'min:1900', 'max:'.substr($today, 0, 4)],
                'course_entry_semester' => ['nullable', 'integer', 'in:1,2'],
                'course_complementary_activities' => ['nullable', 'string', 'max:2000'],
                'course_completed_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:course_entered_on', 'before_or_equal:'.$today],
            ];
        }
        $data = $request->validate([
            'school_id' => ['required', 'integer', Rule::exists('schools', 'id')],
            'title' => ['required', 'string', 'max:255'],
            'legal_basis' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'issued_place' => ['nullable', 'string', 'max:255'],
            'issued_date' => ['nullable', 'date'],
            'active' => ['nullable', 'boolean'],
        ] + $completionRules);
        abort_unless($request->user()->canManageSchool((int) $data['school_id']), 403);
        $history->update(array_merge($data, [
            'active' => $request->boolean('active'),
            'updated_by_person_id' => $request->user()->person_id,
        ]));

        return redirect()->route('people.histories.show', [$person, $history])->with('status', __('Dados gerais do histórico atualizados.'));
    }

    public function editorSession(Request $request): JsonResponse
    {
        abort_unless($request->user()->canManagePeople(), 403);

        return response()->json([
            'user_id' => (int) $request->user()->id,
            'csrf_token' => $request->session()->token(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function updateEditorDraft(Request $request, Person $person, ?StudentAcademicHistory $history = null): JsonResponse|Response
    {
        if ($history) {
            $this->authorizeHistory($request, $person, $history);
        } else {
            $this->authorizePerson($request, $person);
        }
        $this->authorizeHistoryEditor($request);
        $removing = $request->isMethod('DELETE');
        $data = $request->validate([
            'revision' => ['nullable', 'uuid'],
            'history_version' => ['nullable', ...($history && ! $removing ? ['required'] : []), 'string', 'size:64'],
            'snapshot' => $removing ? ['prohibited'] : ['required', 'string', 'max:900000'],
        ]);
        $payload = $removing ? [] : StudentHistoryDraftData::decode($data['snapshot']);

        if (filled($payload['school_id'] ?? null)) {
            abort_unless($request->user()->canManageSchool((int) $payload['school_id']), 403);
        }

        return DB::transaction(function () use ($request, $person, $history, $data, $payload, $removing) {
            $draft = $this->lockMatchingDraft($request->user(), $person, $history, $data['revision'] ?? null);
            if ($removing) {
                $draft?->delete();

                return response()->noContent();
            }

            $draft ??= new StudentHistoryDraft([
                'user_id' => $request->user()->id,
                'person_id' => $person->id,
                'student_academic_history_id' => $history?->id,
                'editor_key' => $history?->id ?? 0,
            ]);
            $draft->fill([
                'revision' => (string) Str::uuid(),
                'history_version' => $history ? $data['history_version'] : null,
                'payload' => $payload,
            ])->save();

            return response()->json([
                'revision' => $draft->revision,
                'saved_at' => $draft->updated_at->toIso8601String(),
            ]);
        });
    }

    private function lockMatchingDraft(User $user, Person $person, ?StudentAcademicHistory $history, mixed $revision): ?StudentHistoryDraft
    {
        // Serializa também a primeira gravação, quando ainda não existe uma linha de rascunho.
        User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        $draft = StudentHistoryDraft::forEditor($user, $person, $history)->first();
        if ($draft?->revision !== $revision) {
            throw ValidationException::withMessages([
                'history_draft_revision' => __('O rascunho mudou em outra aba. Confira o rascunho salvo antes de continuar.'),
            ]);
        }

        return $draft;
    }

    public function create(Request $request, Person $person): View
    {
        $this->authorizePerson($request, $person);

        return view('student-histories.create', [
            'person' => $person,
            'history' => new StudentAcademicHistory,
            'draft' => StudentHistoryDraft::forEditor($request->user(), $person, null)->first(),
            'schools' => $this->schools($request),
            'states' => $this->states(),
            'technicalCourses' => app(StudentTechnicalItinerary::class)->independentCourses($person, $request->user()->isAdministrator() ? null : $request->user()->manageableSchoolIds()),
        ]);
    }

    public function store(Request $request, Person $person, UnifiedStudentHistorySynchronizer $synchronizer): JsonResponse|RedirectResponse
    {
        $this->authorizePerson($request, $person);
        $this->authorizeHistoryEditor($request);
        $this->unpackEditorSubmission($request);
        if ($request->has('history_draft_revision')) {
            $this->validateEditorSubmission($request);
        }
        $data = $this->validatedData($request, creating: true);
        $histories = DB::transaction(function () use ($request, $person, $data, $synchronizer) {
            $draft = $request->has('history_draft_revision')
                ? $this->lockMatchingDraft($request->user(), $person, null, $request->input('history_draft_revision'))
                : null;
            $histories = collect();
            foreach (collect($data['years'])->groupBy('stage', preserveKeys: true) as $label => $years) {
                $stage = array_search($label, AcademicCourse::STAGE_LABELS, true);
                if (! $stage || $stage === AcademicCourse::STAGE_OTHER) {
                    throw ValidationException::withMessages(['years' => __('Identifique a etapa escolar de cada ano antes de salvar.')]);
                }
                $history = $synchronizer->synchronize($person, $data['history']['school_id'], $request->user()->person_id, $stage, $stage === AcademicCourse::STAGE_TECHNICAL ? ($request->integer('technical_course_id') ?: null) : null);
                foreach ($years as $index => $yearData) {
                    unset($yearData['id']);
                    $year = $history->years()->create(array_merge($yearData, [
                        'position' => $history->years()->count() + 1,
                        'source' => 'external', 'student_enrollment_id' => null,
                    ]));
                    foreach ($data['components'] as $componentData) {
                        $record = $componentData['records'][$index] ?? [];
                        $registered = (bool) ($record['registered'] ?? false);
                        unset($record['registered']);
                        if (! $registered && collect($record)->filter(fn ($value) => filled($value))->isEmpty()) {
                            continue;
                        }
                        unset($componentData['records']);
                        $component = $history->components()->firstOrCreate($componentData, ['position' => $history->components()->count() + 1]);
                        $component->records()->create($record + ['student_academic_history_year_id' => $year->id]);
                    }
                }
                $histories->push($history);
            }

            $draft?->delete();

            return $histories;
        });

        $redirect = $histories->count() === 1
            ? redirect()->route('people.histories.show', [$person, $histories->first()])->with('status', __('Anos incorporados ao histórico único da etapa.'))
            : redirect()->route('student-histories.student', $person)->with('status', __('Anos incorporados aos históricos das etapas correspondentes.'));

        return $this->editorSaved($request, $redirect);
    }

    public function show(Request $request, Person $person, StudentAcademicHistory $history, StudentAcademicHistoryCompleteness $completeness, UnifiedStudentHistorySynchronizer $synchronizer): View|RedirectResponse
    {
        $this->authorizeHistory($request, $person, $history);
        if (! $history->is_unified) {
            if ($canonical = $this->canonicalHistory($request, $person, $history, $synchronizer)) {
                return redirect()->route('people.histories.show', [$person, $canonical]);
            }
        }

        if ($history->is_unified && $history->education_stage) {
            $history = $synchronizer->synchronize(
                $person,
                $history->school_id,
                $request->user()->person_id,
                $history->education_stage,
                $history->technical_course_id,
            );
        }

        $history->load(['school', 'years.records', 'components.records.year']);
        if ($history->education_stage === 'fundamental') {
            $history->loadMissing('years.enrollment.schoolClass');
        }

        return view('student-histories.show', [
            'person' => $person,
            'history' => $history,
            'historyCompleteness' => $completeness->evaluate($history),
            'technicalPeriodDurations' => $this->technicalPeriodDurations($history),
        ]);
    }

    public function edit(Request $request, Person $person, StudentAcademicHistory $history, UnifiedStudentHistorySynchronizer $synchronizer): View|RedirectResponse
    {
        $this->authorizeHistory($request, $person, $history);
        if (! $history->is_unified) {
            if ($canonical = $this->canonicalHistory($request, $person, $history, $synchronizer)) {
                return redirect()->route('people.histories.edit', [$person, $canonical]);
            }
        }

        if ($history->is_unified && $history->education_stage) {
            $history = $synchronizer->synchronize(
                $person,
                $history->school_id,
                $request->user()->person_id,
                $history->education_stage,
                $history->technical_course_id,
            );
        }

        return view('student-histories.edit', [
            'person' => $person,
            'history' => $history->load(['school', 'years.records.component', 'components.records.year']),
            'historyVersion' => app(StudentHistoryEditGuard::class)->version($history),
            'draft' => StudentHistoryDraft::forEditor($request->user(), $person, $history)->first(),
            'schools' => $this->schools($request),
            'states' => $this->states(),
        ]);
    }

    public function update(Request $request, Person $person, StudentAcademicHistory $history, UnifiedStudentHistorySynchronizer $synchronizer): JsonResponse|RedirectResponse
    {
        $this->authorizeHistory($request, $person, $history);
        $this->authorizeHistoryEditor($request);
        $this->unpackEditorSubmission($request);

        if (! $history->is_unified && ! $history->active) {
            throw ValidationException::withMessages(['history' => __('Este documento foi incorporado ao histórico da etapa. Reabra o cadastro para editar o documento único.')]);
        }

        DB::transaction(function () use ($history, $request, $person, $synchronizer): void {
            $draft = $request->has('history_draft_revision')
                ? $this->lockMatchingDraft($request->user(), $person, $history, $request->input('history_draft_revision'))
                : null;
            StudentAcademicHistory::query()->whereKey($history->id)->lockForUpdate()->firstOrFail();
            $history->refresh();
            $guard = app(StudentHistoryEditGuard::class);
            $guard->assertCurrent($history, $request->input('history_version'));
            $this->validateEditorSubmission($request);
            $data = $this->validatedData($request);
            $guard->assertYearsRetained($history, $data['years'], $data['removed_year_ids']);
            $history->update($data['history'] + [
                'updated_by_person_id' => $request->user()->person_id,
            ]);
            if ($history->is_unified) {
                $data['years'] = collect($data['years'])->map(function (array $year): array {
                    $year['source'] = ($year['source'] ?? null) === 'external' ? 'external' : 'manual';
                    $year['student_enrollment_id'] = null;

                    return $year;
                })->all();

            }

            $this->syncRows($history, $data);

            if ($history->is_unified && $history->education_stage) {
                $synchronizer->synchronize(
                    $person,
                    $history->school_id,
                    $request->user()->person_id,
                    $history->education_stage,
                    $history->technical_course_id,
                );
            }

            $draft?->delete();
        });

        return $this->editorSaved($request, redirect()->route('people.histories.show', [$person, $history])
            ->with('status', __('Histórico escolar atualizado com sucesso.')));
    }

    private function authorizeHistoryEditor(Request $request): void
    {
        abort_if(
            $request->has('_history_editor_user') && $request->integer('_history_editor_user') !== (int) $request->user()->id,
            409,
            __('Entre com a mesma conta com que abriu o histórico e depois clique em salvar.'),
        );
    }

    private function unpackEditorSubmission(Request $request): void
    {
        if (! $request->has('editor_snapshot')) {
            return;
        }
        $data = $request->validate(['editor_snapshot' => ['required', 'string', 'max:900000']]);
        $fields = StudentHistoryDraftData::decode($data['editor_snapshot']);
        array_walk_recursive($fields, static function (?string &$value): void {
            $value = Str::trim($value);
            if ($value === '') {
                $value = null;
            }
        });
        $request->merge($fields);
    }

    private function validateEditorSubmission(Request $request): void
    {
        $request->validate(['history_payload_complete' => ['required', Rule::in(['1'])]], [
            'history_payload_complete.required' => __('O formulário chegou incompleto. Nenhum dado foi salvo. Reabra o histórico e tente novamente.'),
            'history_payload_complete.in' => __('O formulário chegou incompleto. Nenhum dado foi salvo. Reabra o histórico e tente novamente.'),
        ]);
    }

    private function editorSaved(Request $request, RedirectResponse $redirect): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() ? response()->json(['redirect' => $redirect->getTargetUrl()]) : $redirect;
    }

    public function destroy(Request $request, Person $person, StudentAcademicHistory $history): RedirectResponse
    {
        $this->authorizeHistory($request, $person, $history);

        $history->delete();

        return redirect()->route('people.student-map.show', $person)
            ->with('status', __('Histórico escolar removido.'));
    }

    public function destroyYear(Request $request, Person $person, StudentAcademicHistory $history, StudentAcademicHistoryYear $year): RedirectResponse
    {
        $this->authorizeHistory($request, $person, $history);
        abort_unless($year->student_academic_history_id === $history->id && $year->source !== 'system', 404);

        DB::transaction(function () use ($history, $year): void {
            StudentAcademicHistory::query()->whereKey($history->id)->lockForUpdate()->firstOrFail();
            $history->years()->findOrFail($year->id)->delete();
            $history->components()->whereDoesntHave('records')->delete();
            if (! $history->is_unified && ! $history->years()->exists()) {
                $history->delete();
            }
        });

        return redirect()->route('student-histories.student', $person)
            ->with('status', __('Ano cadastrado removido do histórico.'));
    }

    public function prepareOfficial(Request $request, Person $person, StudentAcademicHistory $history, UnifiedStudentHistorySynchronizer $synchronizer, StudentAcademicHistoryCompleteness $completeness)
    {
        $this->authorizeHistory($request, $person, $history);
        if (! $history->is_unified) {
            return redirect()->route('student-histories.student', $person);
        }
        if ($history->education_stage) {
            $history = $synchronizer->synchronize($person, $history->school_id, $request->user()->person_id, $history->education_stage, $history->technical_course_id);
        }
        $history->load('school', 'student', 'years.records', 'components.records.year');

        return view('credential-registry.history-prepare', ['person' => $person, 'history' => $history,
            'school' => $history->school, 'version' => HistoryDocumentVersion::of($history),
            'completeness' => $this->issuanceCompleteness($history, $completeness),
            'identityErrors' => OfficialDocumentCompliance::historyIdentityErrors($person),
            'books' => app(CredentialRegistry::class)->digitalBooks($request->user(), $history->school, 'history')->get(),
            'recent' => IssuedDocument::where('person_id', $person->id)->where('school_id', $history->school_id)
                ->where('type', 'student-academic-history')->where('payload->student_academic_history_id', $history->id)
                ->with('registration')->whereNotNull('file_sha256')->whereNull('revoked_at')->latest('id')->paginate(10)]);
    }

    public function pdf(Request $request, Person $person, StudentAcademicHistory $history, UnifiedStudentHistorySynchronizer $synchronizer, StudentAcademicHistoryCompleteness $completeness): Response|RedirectResponse
    {
        $this->authorizeHistory($request, $person, $history);
        $official = $request->isMethod('post');
        if (! $history->is_unified) {
            if ($canonical = $this->canonicalHistory($request, $person, $history, $synchronizer)) {
                return redirect()->to($canonical->freshPdfUrl());
            }

            return redirect()->route('student-histories.student', $person)
                ->with('status', __('Identifique a etapa dos lançamentos antes de emitir o histórico.'));
        }

        if ($history->is_unified && $history->education_stage) {
            $history = $synchronizer->synchronize(
                $person,
                $history->school_id,
                $request->user()->person_id,
                $history->education_stage,
                $history->technical_course_id,
            );
        }

        $history->load(['school', 'student', 'years.records', 'years.enrollment.schoolClass.academicYear', 'components.records.year']);

        $historyCompleteness = $this->issuanceCompleteness($history, $completeness);
        if ($official && ! $historyCompleteness['complete']) {
            return redirect()->route('people.histories.show', [$person, $history])->with('error', $historyCompleteness['message']);
        }

        if ($official && ($identityErrors = OfficialDocumentCompliance::historyIdentityErrors($person))) {
            throw ValidationException::withMessages($identityErrors)->errorBag('historyIdentity')
                ->redirectTo(route('people.histories.prepare-official', [$person, $history]));
        }

        if ($official && ($message = OfficialDocumentCompliance::studentMessage($person, $request->boolean('confirm_missing_student_cpf')))) {
            return redirect()->route('people.histories.show', [$person, $history])->with('error', $message);
        }

        if (! $history->school) {
            return redirect()->route('people.histories.edit', [$person, $history])
                ->with('error', __('Não é possível emitir histórico escolar sem escola relacionada ao documento.'));
        }

        if ($official && ($message = OfficialDocumentCompliance::schoolMessage($history->school))) {
            return redirect()->route('schools.edit', $history->school)->with('error', $message);
        }

        $records = app(SchoolRecordPdf::class);
        $version = HistoryDocumentVersion::of($history);
        $stages = [$history->education_stage];
        $authorization = OfficialDocumentCompliance::authorizationDetails($history->school, $stages, $history->issuingSchoolOfferings());
        $completion = $history->highSchoolCompletionDetails();
        if ($official) {
            $data = $request->validate(SchoolRecordPdf::rules($history->school) + ['expected_version' => ['required', 'string', 'size:64']]);
            if (! hash_equals($version, $data['expected_version'])) {
                throw ValidationException::withMessages(['expected_version' => 'O histórico mudou. Gere outra prévia e confira antes de emitir.']);
            }
            if ($message = $authorization['message']) {
                throw ValidationException::withMessages(['document' => $message]);
            }
        }

        $staff = $official ? $records->signers($history->school) : SchoolSignatureStaff::forSchool($history->school);
        $processes = IssuedDocument::where('school_id', $history->school_id)->where('person_id', $person->id)
            ->where('type', 'school-special-process')->whereNull('revoked_at')->whereHas('registration')->with('registration.book', 'registration.reclassifiedEnrollment.courses')
            ->orderBy('issued_at')->get()->filter(function (IssuedDocument $document) use ($history): bool {
                $stages = $document->payload['education_stages'] ?? [];
                if (isset($document->payload['reclassification_decision'])) {
                    $destination = $document->registration->reclassifiedEnrollment;
                    if (! $destination) {
                        return false;
                    }
                    $stages = array_merge($stages, $destination->courses->pluck('stage')->all());
                }

                return in_array($history->education_stage, $stages, true);
            })->map(fn (IssuedDocument $document) => [
                'kind' => $document->payload['process_kind'],
                'date' => $document->payload['act_date'],
                'book' => $document->registration->book->identifier,
                'number' => $document->registration->referenceNumber(),
                'folio' => $document->registration->referenceFolio(),
            ])->values()->all();
        $payload = [
            'title' => $history->title,
            'student_academic_history_id' => $history->id,
            'history_version' => $version,
            'education_stage' => $history->education_stage,
            'technical_course_id' => $history->technical_course_id,
            'high_school_completion' => $completion,
            'completed_enrollment_ids' => $completion ? $history->highSchoolCompletionYears()
                ->pluck('student_enrollment_id')->filter()->map(fn ($id) => (int) $id)->values()->all() : [],
            'student' => ['full_name' => $person->full_name],
            'rows_count' => $history->components->count(),
            'school_special_processes' => $processes,
            'authorizations' => $authorization['acts'],
            'authorization_renewal_notices' => $authorization['renewal_notices'],
            'signers' => ['director' => $staff['diretor']?->full_name, 'secretary' => $staff['secretário']?->full_name],
        ];
        $render = function (IssuedDocument $document) use ($person, $history, $official, $staff, $authorization) {
            $pdf = app(StudentAcademicHistoryPdf::class)->make([
                'person' => $person, 'history' => $history, 'issuedDocument' => $document, 'isDraft' => ! $official,
                'historySignatureStaff' => $staff,
                'verificationUrl' => $official ? route('documents.verify', $document->verification_code) : null,
                'letterhead' => PdfLetterhead::make($history->school, $history->education_stage, $authorization),
                'technicalPeriodDurations' => $this->technicalPeriodDurations($history),
            ]);
            $pdf->addInfo(['Title' => ($official ? '' : 'PRÉVIA TEMPORÁRIA — ').$history->title, 'Author' => 'Beabá']);

            return $pdf->stream('beaba-'.($official ? 'historico-' : 'previa-historico-').$person->id.'-'.$document->uuid.'.pdf');
        };
        if ($official) {
            $document = $records->issue($request->user(), $history->school, 'student-academic-history', $person->id, $payload, $data, $render);

            return redirect()->route('credential-registry.entry', $document->registration);
        }

        return $render($records->draft($request->user(), $history->school, 'student-academic-history', $person->id, $payload));
    }

    private function issuanceCompleteness(StudentAcademicHistory $history, StudentAcademicHistoryCompleteness $completeness): array
    {
        $result = $completeness->evaluate($history);
        if ($result['complete'] && $history->highSchoolCompletionYears()->isNotEmpty() && ! $history->highSchoolCompletionDetails()) {
            $result['complete'] = false;
            $result['message'] = __('Preencha os dados de ingresso e a data de conclusão do Ensino Médio em Dados gerais do histórico.');
        }

        return $result;
    }

    private function technicalPeriodDurations(StudentAcademicHistory $history)
    {
        if ($history->education_stage !== AcademicCourse::STAGE_TECHNICAL) {
            return collect();
        }

        return $history->student->studentEnrollments()
            ->whereHas('schoolClass.academicYear', fn ($query) => $query->where('school_id', $history->school_id))
            ->with(['courses.startsPeriod', 'courses.endsPeriod', 'schoolClass.academicYear.periods'])
            ->get()
            ->flatMap(function (StudentEnrollment $enrollment) use ($history) {
                $technicalCourses = $enrollment->courses->where('id', $history->technical_course_id);
                $periods = $enrollment->schoolClass?->academicYear?->periods ?? collect();

                return $technicalCourses->flatMap(function (AcademicCourse $course) use ($periods) {
                    $firstPosition = $course->startsPeriod?->position ?? $periods->min('position');
                    $lastPosition = $course->endsPeriod?->position ?? $periods->max('position');

                    return $periods->whereBetween('position', [$firstPosition, $lastPosition]);
                });
            })
            ->unique('id')
            ->sortBy([['starts_at', 'asc'], ['position', 'asc']])
            ->values();
    }

    private function canonicalHistory(Request $request, Person $person, StudentAcademicHistory $source, UnifiedStudentHistorySynchronizer $synchronizer): ?StudentAcademicHistory
    {
        $stage = app(StudentHistoryConsolidator::class)->stage($source);
        if (! $stage || ! $source->school_id || $stage === AcademicCourse::STAGE_OTHER) {
            return null;
        }

        return $synchronizer->synchronize($person, $source->school_id, $request->user()->person_id, $stage, $source->technical_course_id);
    }

    private function synchronizeExistingHistories(Request $request, Person $person): void
    {
        app(UnifiedStudentHistorySynchronizer::class)->synchronizeExisting(
            $person, $request->user()->person_id,
            $request->user()->isAdministrator() ? null : $request->user()->manageableSchoolIds(),
        );
    }

    private function authorizePerson(Request $request, Person $person): void
    {
        abort_unless($request->user()->canManagePeople(), 403);

        if (! $request->user()->isAdministrator()) {
            $schoolIds = $request->user()->manageableSchoolIds();
            abort_unless($person->schoolRoles()->whereIn('school_id', $schoolIds)->exists()
                || $person->studentEnrollments()->whereHas('schoolClass.academicYear', fn ($query) => $query->whereIn('school_id', $schoolIds))->exists()
                || $person->academicHistories()->whereIn('school_id', $schoolIds)->exists(), 403);
        }
    }

    private function authorizeEnrolledStudent(Request $request, Person $person): void
    {
        $this->authorizePerson($request, $person);
        $schoolIds = $request->user()->isAdministrator() ? School::query()->pluck('id')->all() : $request->user()->manageableSchoolIds();
        abort_unless($person->studentEnrollments()->whereHas('schoolClass.academicYear', fn ($query) => $query->whereIn('school_id', $schoolIds))->exists()
            || $person->academicHistories()->whereIn('school_id', $schoolIds)->exists(), 404);
    }

    /**
     * @return array<int, string>
     */
    private function availableHistoryStages(Request $request, Person $person): array
    {
        $schoolIds = $request->user()->isAdministrator()
            ? School::query()->pluck('id')->all()
            : $request->user()->manageableSchoolIds();

        $stages = $person->studentEnrollments()
            ->whereHas('schoolClass.academicYear', fn ($query) => $query
                ->whereIn('school_id', $schoolIds))
            ->with('courses:id,stage')
            ->get()
            ->flatMap->courses
            ->pluck('stage')
            ->filter(fn (string $stage): bool => in_array($stage, [
                AcademicCourse::STAGE_ELEMENTARY,
                AcademicCourse::STAGE_HIGH_SCHOOL,
                AcademicCourse::STAGE_TECHNICAL,
            ], true))
            ->unique()
            ->values()
            ->all();

        return collect($stages)->merge($person->academicHistories()
            ->where('is_unified', true)->whereIn('school_id', $schoolIds)->pluck('education_stage'))
            ->filter(fn ($stage) => $stage !== AcademicCourse::STAGE_TECHNICAL || app(StudentTechnicalItinerary::class)->independentCourses($person, $schoolIds)->isNotEmpty())->filter()->unique()->values()->all();
    }

    private function authorizeHistory(Request $request, Person $person, StudentAcademicHistory $history): void
    {
        abort_unless($history->person_id === $person->id, 404);
        $this->authorizePerson($request, $person);
        abort_unless(app(StudentTechnicalItinerary::class)->canIssue($history), 422, __('Este curso integra o histórico do Ensino Médio ou ainda precisa ser identificado por curso.'));

        if (! $request->user()->isAdministrator() && $history->school_id) {
            abort_unless(in_array($history->school_id, $request->user()->manageableSchoolIds(), true), 403);
        }
    }

    /**
     * @return array<int, School>
     */
    private function schools(Request $request)
    {
        return $request->user()->isAdministrator()
            ? School::query()->where('active', true)->orderBy('name')->get()
            : School::query()->whereIn('id', $request->user()->manageableSchoolIds())->orderBy('name')->get();
    }

    /**
     * @return array<string, string>
     */
    private function states(): array
    {
        return array_combine(BrazilianStates::codes(), BrazilianStates::codes());
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request, bool $creating = false): array
    {
        // O campo persistido é montado somente a partir dos campos validados da ficha.
        if (is_array($request->input('years'))) {
            $request->merge(['years' => array_map(fn ($year) => is_array($year)
                ? array_diff_key($year, ['summary_assessment' => true]) : $year, $request->input('years'))]);
        }
        if ($request->boolean('formation_totals_present')) {
            $this->prepareGlobalYears($request);
        }
        if (! $request->boolean('year_components_present')) {
            return $this->validatedMatrixData($request, $creating);
        }
        $request->validate([
            'years' => ['required', 'array', 'min:1'],
            'year_components' => ['nullable', 'array'],
            'year_components.*' => ['array'],
            'year_components.*.*' => ['array'],
            'year_components.*.*.record' => ['nullable', 'array'],
        ]);
        $components = [];
        $origins = [];
        foreach ($request->input('year_components', []) as $yearIndex => $rows) {
            if (! ctype_digit((string) $yearIndex) || ! array_key_exists($yearIndex, $request->input('years'))) {
                throw ValidationException::withMessages(['year_components' => __('O componente deve pertencer a um ano deste formulário.')]);
            }
            foreach ($rows as $rowIndex => $row) {
                $origins[count($components)] = "year_components.{$yearIndex}.{$rowIndex}";
                $record = $row['record'] ?? [];
                $components[] = [
                    'formation' => $row['formation'] ?? null,
                    'knowledge_area' => $row['knowledge_area'] ?? null,
                    'name' => $row['name'] ?? null,
                    'module_label' => $row['module_label'] ?? null,
                    'regulatory_reference' => $row['regulatory_reference'] ?? null,
                    'records' => [$yearIndex => array_merge($record, ['registered' => true])],
                ];
            }
        }
        $request->merge(['components' => $components]);
        try {
            return $this->validatedMatrixData($request, $creating);
        } catch (ValidationException $exception) {
            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                if (preg_match('/^components\.(\d+)\.(.*)$/', $field, $match) && isset($origins[(int) $match[1]])) {
                    $field = $origins[(int) $match[1]].'.'.preg_replace('/^records\.\d+\./', 'record.', $match[2]);
                }
                $errors[$field] = $messages;
            }
            throw ValidationException::withMessages($errors);
        }
    }

    private function prepareGlobalYears(Request $request): void
    {
        $request->validate([
            'years' => ['required', 'array', 'min:1'],
            'years.*' => ['array'],
            'years.*.id' => ['nullable', 'integer'],
            'years.*.stage' => ['nullable', 'string'],
            'years.*.transcript_mode' => ['nullable', 'string'],
            'years.*.enabled_formations' => ['nullable', 'array'],
            'years.*.enabled_formations.*' => ['string'],
            'years.*.formation_workload_hours' => ['nullable', 'array'],
            'years.*.summary_score' => ['nullable', 'string', 'max:20'],
            'year_components.*.*.separate_score' => ['nullable', 'string', 'max:20'],
            'year_components.*.*.separate_hours' => ['nullable', 'regex:/^\d{1,6}([,.]\d{1,2})?$/D'],
            'year_components' => ['nullable', 'array'],
            'year_components.*' => ['array'],
            'year_components.*.*' => ['array'],
            'year_components.*.*.record' => ['nullable', 'array'],
            'year_components.*.*.formation' => ['nullable', 'string'],
            'year_components.*.*.knowledge_area' => ['nullable', 'string'],
            'year_components.*.*.name' => ['nullable', 'string'],
            'year_components.*.*.module_label' => ['nullable', 'string'],
            'year_components.*.*.regulatory_reference' => ['nullable', 'string'],
        ]);
        $history = $request->route('history');
        $groups = $request->input('year_components', []);
        $years = $request->input('years');
        foreach ($years as $index => &$year) {
            $mode = $year['transcript_mode'] ?? 'detailed';
            $stage = $history?->education_stage ?: CurriculumAreaStage::stageFromLabel($year['stage'] ?? null);
            $saved = $history instanceof StudentAcademicHistory && ! empty($year['id'])
                ? $history->years()->where('source', '!=', 'system')->whereKey($year['id'])->with('records.component')->first() : null;
            if ($mode === 'summary') {
                $allowed = array_values(array_unique([
                    ...HistoryCurriculumCatalog::formations($stage),
                    ...($saved?->records->pluck('component.formation')->filter()->all() ?? []),
                ]));
                $base = $allowed[0];
                $enabled = $year['enabled_formations'] ?? [];
                $hours = $year['formation_workload_hours'] ?? [];
                if (! is_array($enabled) || ! is_array($hours) || array_diff($enabled, $allowed) || array_diff(array_keys($hours), $allowed)) {
                    throw ValidationException::withMessages(["years.{$index}.formation_workload_hours" => __('Selecione formações válidas para esta etapa.')]);
                }
                $totals = [];
                foreach (array_unique([$base, ...$enabled]) as $formation) {
                    $value = $this->number($hours[$formation] ?? null);
                    if (filled($value) && (! is_numeric($value) || (float) $value < 0)) {
                        throw ValidationException::withMessages(["years.{$index}.formation_workload_hours.{$formation}" => __('Informe uma carga horária válida para esta formação.')]);
                    }
                    $totals[$formation] = filled($value) ? round((float) $value, 2) : null;
                }
                if ($request->boolean('summary_grades_present')) {
                    $score = $year['summary_score'] ?? null;
                    $blockHours = $totals;
                    $items = [];
                    foreach ($groups[$index] ?? [] as $rowIndex => $row) {
                        $itemScore = $row['separate_score'] ?? null;
                        $itemHours = $this->number($row['separate_hours'] ?? null);
                        if (blank($itemScore) && blank($itemHours)) {
                            continue;
                        }
                        $formation = $row['formation'] ?? '';
                        $key = "year_components.{$index}.{$rowIndex}";
                        $name = trim($row['name'] ?? '');
                        $context = ($year['grade_phase'] ?? '').' · '.$name.' — ';
                        if (blank($itemScore) || blank($itemHours)) {
                            throw ValidationException::withMessages([$key => $context.__('Informe a nota e as horas do componente separado ou deixe os dois campos em branco.')]);
                        }
                        if (! isset($totals[$formation])) {
                            throw ValidationException::withMessages([$key => $context.__('Informe as horas do bloco sem incluir o componente separado. Use zero se não houver outras horas.')]);
                        }
                        $itemKey = $formation.'|'.mb_strtolower($name);
                        if (isset($items[$itemKey])) {
                            throw ValidationException::withMessages([$key => $context.__('Este componente já tem nota e horas separadas nesta formação.')]);
                        }
                        $items[$itemKey] = ['formation' => $formation, 'name' => $name, 'score' => $itemScore, 'hours' => (float) $itemHours];
                        $totals[$formation] = round($totals[$formation] + (float) $itemHours, 2);
                    }
                    if (count($totals) === 1 && $blockHours[$base] === null && filled($year['workload_hours'] ?? null)) {
                        $annual = $this->number($year['workload_hours']);
                        if (is_numeric($annual)) {
                            $blockHours[$base] = round((float) $annual, 2);
                        }
                    }
                    // Guarde os valores da ficha separados dos subtotais calculados para reedição.
                    $year['summary_assessment'] = filled($score) || $items
                        ? ['score' => $score, 'block_hours' => $blockHours, 'components' => array_values($items)] : null;
                }
                $year['formation_workload_hours'] = $totals;
                if (! in_array(null, $totals, true)) {
                    $year['workload_hours'] = round(array_sum($totals), 2);
                }
            } else {
                if ($request->boolean('summary_grades_present')) {
                    $year['summary_assessment'] = null;
                }
                unset($year['formation_workload_hours']);
            }
            if (in_array($mode, ['summary', 'no_transcription'], true)) {
                $savedRows = $saved ? $saved->records->map(fn ($record) => [
                    'formation' => $record->component->formation, 'knowledge_area' => $record->component->knowledge_area,
                    'name' => $record->component->name, 'module_label' => $record->component->module_label,
                    'regulatory_reference' => $record->component->regulatory_reference,
                    'record' => $record->only(['score_label', 'score_numeric', 'workload_hours', 'completed_workload_hours', 'frequency_label', 'frequency_percentage', 'absences', 'result']),
                ])->all() : [];
                if ($mode === 'summary' && $request->boolean('global_components_present')) {
                    // O global edita a composição, preservando dados individuais já existentes.
                    $byComponent = collect($savedRows)->groupBy(fn ($row) => $this->catalogComponentKey(collect($row)->except('record')->all()));
                    $groups[$index] ??= [];
                    foreach ($groups[$index] as $rowIndex => &$row) {
                        if (! array_key_exists($row['formation'] ?? '', $totals)) {
                            throw ValidationException::withMessages(["year_components.{$index}.{$rowIndex}.formation" => __('Ative esta formação antes de incluir seus componentes.')]);
                        }
                        $key = $this->catalogComponentKey([
                            'formation' => $row['formation'] ?? null, 'knowledge_area' => $row['knowledge_area'] ?? null,
                            'name' => $row['name'] ?? null, 'module_label' => $row['module_label'] ?? null,
                            'regulatory_reference' => $row['regulatory_reference'] ?? null,
                        ]);
                        $row['record'] = $byComponent->get($key)?->shift()['record'] ?? [];
                    }
                    unset($row);
                } else {
                    // Compatibilidade com formulários antigos e anos sem transcrição.
                    $groups[$index] = $savedRows;
                }
            }
        }
        unset($year);
        $request->merge(['years' => $years, 'year_components' => $groups]);
    }

    private function validatedMatrixData(Request $request, bool $creating = false): array
    {
        $routeHistory = $request->route('history');
        $fixedYearStage = $routeHistory instanceof StudentAcademicHistory && $routeHistory->is_unified
            ? AcademicCourse::STAGE_LABELS[$routeHistory->education_stage] ?? $routeHistory->stage
            : null;

        $request->merge([
            'years' => collect($request->input('years', []))->map(function (array $year) use ($fixedYearStage, $request): array {
                // Série/fase é a identificação apresentada para a coluna e no histórico.
                $year['label'] = $year['grade_phase'] ?? '';
                if (! $request->boolean('formation_totals_present')) {
                    unset($year['formation_workload_hours']);
                }

                if ($fixedYearStage) {
                    $year['stage'] = $fixedYearStage;
                }
                if (! filled($year['grade_number'] ?? null)) {
                    $yearStage = array_search($year['stage'] ?? '', AcademicCourse::STAGE_LABELS, true);
                    $year['grade_number'] = app(StudentAcademicHistoryCompleteness::class)
                        ->gradeNumber((string) ($year['grade_phase'] ?? ''), $yearStage ?: null);
                }

                foreach (['workload_hours', 'minimum_attendance_percentage'] as $field) {
                    if (! isset($year[$field])) {
                        continue;
                    }

                    $year[$field] = $this->number($year[$field]);
                }

                if (isset($year['school_days'])) {
                    $year['school_days'] = preg_replace('/\D/', '', (string) $year['school_days']);
                }

                if (($year['country'] ?? '') === '') {
                    $year['country'] = 'Brasil';
                }

                if (($year['transcript_mode'] ?? '') === '') {
                    $year['transcript_mode'] = 'detailed';
                }

                if (isset($year['workload_hours'])) {
                    $year['workload_hours'] = $this->number($year['workload_hours']);
                }

                return $year;
            })->all(),
            'components' => collect($request->input('components', []))->map(function (array $component): array {
                $component['records'] = collect($component['records'] ?? [])->map(function (array $record): array {
                    foreach (['score_numeric', 'workload_hours', 'completed_workload_hours', 'frequency_percentage'] as $field) {
                        if (isset($record[$field])) {
                            $record[$field] = $this->number($record[$field]);
                        }
                    }

                    if (isset($record['absences'])) {
                        $record['absences'] = preg_replace('/\D/', '', (string) $record['absences']);
                    }

                    return $record;
                })->all();

                return $component;
            })->all(),
        ]);

        $data = $request->validate([
            'school_id' => ['required', 'integer', Rule::exists('schools', 'id')],
            'title' => [$creating ? 'nullable' : 'required', 'string', 'max:255'],
            'stage' => [$creating ? 'nullable' : 'required', 'string', 'max:255'],
            'legal_basis' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'issued_place' => ['nullable', 'string', 'max:255'],
            'issued_date' => ['nullable', 'date'],
            'active' => ['nullable', 'boolean'],
            'is_unified' => ['nullable', 'boolean'],
            'years' => ['required', 'array', 'min:1'],
            'years.*.id' => ['nullable', 'integer', 'distinct'],
            'removed_year_ids' => ['nullable', 'array'],
            'removed_year_ids.*' => ['required', 'integer', 'distinct'],
            'years.*.label' => ['required', 'string', 'max:255'],
            'years.*.source' => ['nullable', Rule::in(['manual', 'external', 'system'])],
            'years.*.student_enrollment_id' => ['nullable', 'integer', Rule::exists('student_enrollments', 'id')],
            'years.*.year' => ['required', 'string', 'max:20'],
            'years.*.stage' => ['required', 'string', 'max:255'],
            'years.*.modality' => ['required', 'string', 'max:255'],
            'years.*.grade_phase' => ['required', 'string', 'max:255'],
            'years.*.grade_number' => ['nullable', 'integer', 'between:1,9'],
            'years.*.imported_from_history_year_id' => ['nullable', 'integer'],
            'years.*.school_name' => ['required', 'string', 'max:255'],
            'years.*.school_authorization' => ['nullable', 'string'],
            'years.*.source_document' => ['nullable', 'string', 'max:255'],
            'years.*.city' => ['nullable', 'string', 'max:255'],
            'years.*.state' => ['nullable', 'string', 'size:2', Rule::in(BrazilianStates::codes())],
            'years.*.country' => ['nullable', 'string', 'max:255'],
            'years.*.transcript_mode' => ['required', Rule::in(['detailed', 'summary', 'no_transcription'])],
            'years.*.final_result' => ['nullable', 'string', 'max:255'],
            'years.*.workload_hours' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'years.*.formation_workload_hours' => ['nullable', 'array'],
            'years.*.summary_assessment' => ['nullable', 'array'],
            'years.*.formation_workload_hours.*' => ['nullable', 'numeric', 'min:0'],
            'years.*.school_days' => ['nullable', 'integer', 'min:0', 'max:400'],
            'years.*.attendance_label' => ['nullable', 'string', 'max:255'],
            'years.*.minimum_attendance_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'years.*.notes' => ['nullable', 'string'],
            'components' => ['nullable', 'array'],
            'components.*.formation' => ['nullable', 'string', 'max:255'],
            'components.*.knowledge_area' => ['nullable', 'string', 'max:255'],
            'components.*.name' => ['required', 'string', 'max:255'],
            'components.*.module_label' => ['nullable', 'string', 'max:255'],
            'components.*.regulatory_reference' => ['nullable', 'string'],
            'components.*.records' => ['nullable', 'array'],
            'components.*.records.*.registered' => ['nullable', 'boolean'],
            'components.*.records.*.score_label' => ['nullable', 'string', 'max:255'],
            'components.*.records.*.score_numeric' => ['nullable', 'numeric', 'min:0', 'max:10'],
            // A carga horária pertence ao ano/série, não ao lançamento de cada componente.
            // Preserve complementary data transcribed from external documents.
            'components.*.records.*.completed_workload_hours' => ['nullable', 'numeric', 'min:0'],
            'components.*.records.*.workload_hours' => ['nullable', 'numeric', 'min:0'],
            'components.*.records.*.frequency_label' => ['nullable', 'string', 'max:255'],
            'components.*.records.*.frequency_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'components.*.records.*.absences' => ['nullable', 'integer', 'min:0', 'max:999'],
            'components.*.records.*.result' => ['nullable', 'string', 'max:255'],
        ]);

        $schoolId = $data['school_id'] ?? null;
        abort_unless($request->user()->canManageSchool($schoolId), 403);
        $studentId = (int) ($request->route('person')?->id ?? 0);
        $existingImportIds = $routeHistory instanceof StudentAcademicHistory
            ? $routeHistory->years()->whereNotNull('imported_from_history_year_id')->pluck('imported_from_history_year_id')->all()
            : [];
        foreach ($data['years'] as $index => $year) {
            abort_unless(empty($year['imported_from_history_year_id'])
                || in_array((int) $year['imported_from_history_year_id'], $existingImportIds, true), 422);
            $submittedStage = array_search($year['stage'], AcademicCourse::STAGE_LABELS, true);
            $yearStage = $routeHistory instanceof StudentAcademicHistory && $routeHistory->is_unified
                ? $routeHistory->education_stage : $submittedStage;
            $savedYear = $routeHistory instanceof StudentAcademicHistory && ! empty($year['id']) ? $routeHistory->years()->find($year['id']) : null;
            if ((! $submittedStage || $submittedStage === AcademicCourse::STAGE_OTHER || $submittedStage !== $yearStage)
                && (! $savedYear || $savedYear->stage !== $year['stage'])) {
                throw ValidationException::withMessages(["years.{$index}.stage" => __('Identifique a etapa escolar de cada ano antes de salvar.')]);
            }
            $allowedFormations = array_unique([...HistoryCurriculumCatalog::formations($yearStage ?: ''), ...array_keys($savedYear?->formation_workload_hours ?? [])]);
            if (array_diff(array_keys($year['formation_workload_hours'] ?? []), $allowedFormations)) {
                throw ValidationException::withMessages(["years.{$index}.formation_workload_hours" => __('Selecione uma formação válida para esta etapa.')]);
            }
            if (in_array($yearStage, [AcademicCourse::STAGE_ELEMENTARY, AcademicCourse::STAGE_HIGH_SCHOOL], true)
                && (! isset($year['grade_number']) || (int) $year['grade_number'] > ($yearStage === AcademicCourse::STAGE_HIGH_SCHOOL ? 3 : 9))) {
                throw ValidationException::withMessages(["years.{$index}.grade_number" => __('Selecione o ano escolar correspondente à etapa informada.')]);
            }
        }
        $enrollmentIds = collect($data['years'])->pluck('student_enrollment_id')->filter()->map(fn ($id) => (int) $id);
        abort_unless(
            $enrollmentIds->isEmpty() || StudentEnrollment::query()->where('person_id', $studentId)->whereIn('id', $enrollmentIds)->count() === $enrollmentIds->unique()->count(),
            422,
            __('Uma das matrículas informadas não pertence ao estudante deste histórico.'),
        );
        foreach ($data['components'] ?? [] as $index => $component) {
            $componentStages = $routeHistory?->education_stage ? collect([$routeHistory->education_stage])
                : collect($data['years'])->filter(function ($year, $yearIndex) use ($component) {
                    return collect($component['records'][$yearIndex] ?? [])->contains(fn ($value) => filled($value));
                })->pluck('stage')->map(fn ($label) => CurriculumAreaStage::stageFromLabel($label))->filter()->unique();
            if ($componentStages->isEmpty()) {
                $componentStages = collect($data['years'])->pluck('stage')->map(fn ($label) => CurriculumAreaStage::stageFromLabel($label))->filter()->unique();
            }
            if ($componentStages->isEmpty()) {
                throw ValidationException::withMessages(["components.{$index}.name" => __('Identifique a etapa escolar de cada ano antes de salvar.')]);
            }
            $existingOnly = $routeHistory instanceof StudentAcademicHistory && ! empty($component['records']);
            $preservesMatrixReference = $existingOnly;
            foreach ($component['records'] ?? [] as $yearIndex => $record) {
                $yearId = $data['years'][$yearIndex]['id'] ?? null;
                $existing = $existingOnly && $yearId ? $routeHistory->components()->where('name', $component['name'])
                    ->where('formation', $component['formation'] ?? null)->where('knowledge_area', $component['knowledge_area'] ?? null)
                    ->whereHas('records', fn ($query) => $query->where('student_academic_history_year_id', $yearId)
                        ->whereHas('year', fn ($query) => $query->whereIn('source', ['manual', 'external'])))->first() : null;
                if (! $existing) {
                    $existingOnly = false;
                    $preservesMatrixReference = false;
                } elseif (! $existing->catalogEntries()->where('matrix_origin', true)->exists()) {
                    $preservesMatrixReference = false;
                }
            }
            foreach ($componentStages as $componentStage) {
                if ($preservesMatrixReference) {
                    continue;
                }
                CurriculumAreaStage::validate($component['knowledge_area'] ?? null, $componentStage, "components.{$index}.knowledge_area");
                // Valores antigos só podem permanecer nos anos em que já estavam salvos.
                // Nenhum campo enviado pelo navegador desativa a validação de novos vínculos.
                if ($existingOnly) {
                    continue;
                }
                if (! in_array($component['formation'] ?? null, HistoryCurriculumCatalog::formations($componentStage), true)) {
                    throw ValidationException::withMessages(["components.{$index}.formation" => __('Selecione uma formação válida para esta etapa.')]);
                }
                if (! HistoryCurriculumCatalog::contains($componentStage, $component['formation'] ?? null, $component['knowledge_area'] ?? null, $component['name'])) {
                    throw ValidationException::withMessages(["components.{$index}.name" => __('Selecione um componente do catálogo com etapa, formação e área compatíveis.')]);
                }
            }
        }

        if ($routeHistory instanceof StudentAcademicHistory && $routeHistory->is_unified) {
            $stage = $routeHistory->education_stage ?: AcademicCourse::STAGE_ELEMENTARY;
            $systemGrades = $routeHistory->years()->where('source', 'system')->get(['grade_number', 'grade_phase'])
                ->map(fn ($year): ?int => $year->grade_number ?: app(StudentAcademicHistoryCompleteness::class)->gradeNumber($year->grade_phase, $stage))
                ->filter()->all();
            foreach ($data['years'] as $index => $year) {
                $grade = $year['grade_number'] ?? app(StudentAcademicHistoryCompleteness::class)->gradeNumber($year['grade_phase'], $stage);
                if ($grade !== null && in_array($grade, $systemGrades, true)) {
                    throw ValidationException::withMessages(["years.{$index}.grade_phase" => __('Esta série já está registrada no sistema e não pode ser lançada manualmente.')]);
                }
            }

        }

        return [
            'history' => [
                'school_id' => $schoolId,
                'title' => $data['title'] ?? null,
                'stage' => $data['stage'] ?? null,
                'legal_basis' => $data['legal_basis'] ?? null,
                'notes' => $data['notes'] ?? null,
                'issued_place' => $data['issued_place'] ?? null,
                'issued_date' => $data['issued_date'] ?? null,
                'active' => $request->boolean('active'),
                'is_unified' => $routeHistory instanceof StudentAcademicHistory && $routeHistory->is_unified,
            ],
            'years' => $data['years'],
            'removed_year_ids' => $data['removed_year_ids'] ?? [],
            'components' => $this->mergeEquivalentComponents($data['components'] ?? []),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $components
     * @return array<int, array<string, mixed>>
     */
    private function mergeEquivalentComponents(array $components): array
    {
        $merged = [];
        foreach ($components as $index => $component) {
            $key = collect([$component['formation'] ?? '', $component['knowledge_area'] ?? '', $component['name'], $component['module_label'] ?? '', $component['regulatory_reference'] ?? ''])
                ->map(fn ($value) => Str::lower(trim((string) $value)))->join('|');
            if (! isset($merged[$key])) {
                $merged[$key] = $component;

                continue;
            }
            foreach ($component['records'] ?? [] as $yearIndex => $record) {
                foreach ($record as $field => $value) {
                    $previous = $merged[$key]['records'][$yearIndex][$field] ?? null;
                    if ($field !== 'registered' && filled($previous) && filled($value) && (string) $previous !== (string) $value
                        && ! (is_numeric($previous) && is_numeric($value) && (float) $previous === (float) $value)) {
                        throw ValidationException::withMessages(["components.{$index}.records.{$yearIndex}.{$field}" => __('Há valores diferentes para o mesmo componente neste ano. Confira as linhas repetidas.')]);
                    }
                    if (! filled($previous) || $field === 'registered') {
                        $merged[$key]['records'][$yearIndex][$field] = $value;
                    }
                }
            }
        }

        return array_values($merged);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function syncRows(StudentAcademicHistory $history, array $data): void
    {
        foreach ($data['removed_year_ids'] ?? [] as $id) {
            $history->years()->findOrFail($id)->delete();
        }
        $catalogLinks = $history->components()->with('catalogEntries')->get()->groupBy(fn ($component) => $this->catalogComponentKey($component->only(['formation', 'knowledge_area', 'name', 'module_label', 'regulatory_reference']))
        )->map(fn ($components) => $components->flatMap(fn ($component) => $component->catalogEntries->modelKeys())->unique()->values()->all());
        $history->components()->delete();

        $yearsByIndex = [];
        foreach (array_values($data['years']) as $index => $yearData) {
            $id = $yearData['id'] ?? null;
            unset($yearData['id']);
            $yearData['position'] = $index + 1;
            if ($id) {
                $year = $history->years()->findOrFail($id);
                $year->update($yearData);
                $yearsByIndex[$index] = $year;
            } else {
                $yearsByIndex[$index] = $history->years()->create($yearData);
            }
        }

        foreach (array_values($data['components']) as $componentIndex => $componentData) {
            $records = $componentData['records'] ?? [];
            unset($componentData['records']);

            $component = $history->components()->create($componentData + [
                'position' => $componentIndex + 1,
            ]);
            $catalogKey = $this->catalogComponentKey($component->only(['formation', 'knowledge_area', 'name', 'module_label', 'regulatory_reference']));
            if ($ids = $catalogLinks->get($catalogKey)) {
                $component->catalogEntries()->sync($ids);
                $matrixEntries = $component->catalogEntries()->where('matrix_origin', true)->get();
                if ($matrixEntries->count() === 1) {
                    $component->adoptCatalogDefinition($matrixEntries->sole());
                }
            }

            foreach ($records as $yearIndex => $recordData) {
                if (! isset($yearsByIndex[(int) $yearIndex])) {
                    continue;
                }

                $registered = (bool) ($recordData['registered'] ?? false);
                unset($recordData['registered']);
                if (! $registered && collect($recordData)->filter(fn ($value) => filled($value))->isEmpty()) {
                    continue;
                }

                $component->records()->create($recordData + [
                    'student_academic_history_year_id' => $yearsByIndex[(int) $yearIndex]->id,
                ]);
            }
        }
        app(HistoryCatalogIntegrator::class)->syncHistory($history);
    }

    private function catalogComponentKey(array $attributes): string
    {
        return json_encode(array_map(fn ($value) => Str::lower(trim((string) $value)), $attributes), JSON_THROW_ON_ERROR);
    }

    private function number(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return $value;
        }

        return str_replace(',', '.', (string) $value);
    }
}
