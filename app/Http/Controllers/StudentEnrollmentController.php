<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\DiaryAssessment;
use App\Models\Person;
use App\Models\PersonSchoolRole;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SchoolClassComponent;
use App\Models\StudentEnrollment;
use App\Support\ReclassificationAttendanceCredits;
use App\Support\ReclassificationProcess;
use App\Support\StudentFinalResultCalculator;
use App\Support\TechnicalEnrollmentOffer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class StudentEnrollmentController extends Controller
{
    public function overview(Request $request): View
    {
        abort_unless($request->user()->canManagePeople(), 403);

        $schools = School::query()
            ->when(! $request->user()->isAdministrator(), fn (Builder $query) => $query->where('active', true))
            ->when(! $request->user()->isAdministrator(), function ($query) use ($request): void {
                $query->whereIn('id', $request->user()->manageableSchoolIds());
            })
            ->with([
                'academicYears' => function ($years) use ($request): void {
                    $years
                        ->with([
                            'classes' => function ($classes) use ($request): void {
                                $classes
                                    ->when(! $request->user()->isAdministrator(), fn (Builder $query) => $query->operational())
                                    ->whereHas('courses')
                                    ->with([
                                        'academicYear',
                                        'courses' => fn ($courses) => $courses->orderBy('name'),
                                        'enrollments' => fn ($query) => $query->where('status', '!=', StudentEnrollment::STATUS_CANCELLED),
                                    ])
                                    ->orderBy('name');
                            },
                        ])
                        ->orderByDesc('reference_year')
                        ->orderBy('name');
                },
            ])
            ->orderBy('name')
            ->get();

        return view('student-enrollments.overview', [
            'schools' => $schools,
        ]);
    }

    public function index(Request $request, SchoolClass $class): View
    {
        $academicYear = $class->academicYear()->with('school')->firstOrFail();
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);

        $availableCourses = $class->courses()
            ->orderBy('name')
            ->get();

        $canManageEnrollments = ($class->active || $academicYear->allowsAdministrativeChanges()) && ($academicYear->active || $academicYear->allowsAdministrativeChanges()) && ! $academicYear->isReadOnly();

        return view('student-enrollments.index', [
            'canManageEnrollments' => $canManageEnrollments,
            'academicYear' => $academicYear,
            'class' => $class->load([
                'courses' => fn ($courses) => $courses->orderBy('name'),
                'enrollments' => fn ($query) => $query->where('status', '!=', StudentEnrollment::STATUS_CANCELLED)
                    ->with(['student', 'courses.components', 'courses.technicalProgram', 'reclassifiedFrom.schoolClass', 'reclassificationRegistration.book']),
            ]),
            'availableCourses' => $availableCourses,
            'reclassificationProcesses' => ReclassificationProcess::approved($academicYear->school_id)
                ->whereIn('snapshot->enrollment_id', $class->enrollments()->where('status', StudentEnrollment::STATUS_ENROLLED)->pluck('id'))
                ->with('book')->orderByDesc('id')->get()->groupBy(fn ($entry) => $entry->snapshot['enrollment_id']),
            'students' => Person::query()
                ->whereActiveByRoles()
                ->whereNotNull('cpf')
                ->orderBy('full_name')
                ->get(),
            'targetClasses' => $academicYear->classes()
                ->whereKeyNot($class->id)
                ->when(! $academicYear->allowsAdministrativeChanges(), fn ($query) => $query->where('active', true))
                ->whereHas('courses')
                ->with(['courses' => fn ($courses) => $courses->orderBy('name')])
                ->orderBy('name')
                ->get(),
            'targetClassCourseOptions' => $academicYear->classes()
                ->whereKeyNot($class->id)
                ->when(! $academicYear->allowsAdministrativeChanges(), fn ($query) => $query->where('active', true))
                ->with(['courses' => fn ($courses) => $courses->orderBy('name')])
                ->get()
                ->mapWithKeys(fn (SchoolClass $targetClass) => [
                    $targetClass->id => $targetClass->courses
                        ->map(fn ($course) => ['id' => $course->id, 'name' => $course->name])
                        ->values(),
                ]),
            'enrollmentStartsAt' => $this->enrollmentWindow($academicYear, $class)['starts_at'],
            'enrollmentEndsAt' => $this->enrollmentWindow($academicYear, $class)['ends_at'],
        ]);
    }

    public function store(Request $request, SchoolClass $class): RedirectResponse
    {
        $academicYear = $class->academicYear()->firstOrFail();
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        if (! $academicYear->active && ! $academicYear->allowsAdministrativeChanges()) {
            throw ValidationException::withMessages([
                'academic_year_id' => __('Não é possível matricular estudante em ano letivo inativo.'),
            ]);
        }

        if (! $class->active && ! $academicYear->allowsAdministrativeChanges()) {
            throw ValidationException::withMessages([
                'school_class_id' => __('Não é possível matricular estudante em turma inativa.'),
            ]);
        }
        $this->ensureAcademicYearIsOpen($academicYear);

        $data = $this->validatedData($request, $academicYear, $class);
        $courseIds = $data['course_ids'];
        $technicalForms = $data['technical_offer_forms'] ?? [];
        unset($data['course_ids'], $data['technical_offer_forms']);

        $student = Person::query()->findOrFail($data['person_id']);

        if (! $student->hasRequiredIdentityForOfficialUse()) {
            throw ValidationException::withMessages([
                'person_id' => __('A matrícula exige estudante com CPF.'),
            ]);
        }

        $hasActiveEnrollmentInYear = StudentEnrollment::query()
            ->where('person_id', $student->id)
            ->where('status', StudentEnrollment::STATUS_ENROLLED)
            ->whereHas('schoolClass', fn ($classes) => $classes->where('academic_year_id', $academicYear->id))
            ->exists();

        if ($hasActiveEnrollmentInYear) {
            throw ValidationException::withMessages([
                'person_id' => __('Este estudante já possui uma matrícula ativa neste calendário acadêmico. Use a turma já vinculada ou registre uma reclassificação.'),
            ]);
        }

        $data['enrolled_by_person_id'] = $request->user()->person_id;
        $data['status'] = StudentEnrollment::STATUS_ENROLLED;

        DB::transaction(function () use ($class, $data, $courseIds, $student, $academicYear, $technicalForms): void {
            $enrollment = $class->enrollments()->create($data);
            $enrollment->courses()->sync($courseIds);
            app(TechnicalEnrollmentOffer::class)->record($enrollment, $technicalForms, $enrollment->courses()->whereNotNull('technical_program_id')->exists());

            $this->syncStudentRole($student, $academicYear->school_id);
        });

        return redirect()->route('classes.enrollments.index', $class)
            ->with('status', __('Matrícula cadastrada com sucesso.'));
    }

    public function entryDate(Request $request, StudentEnrollment $enrollment, StudentFinalResultCalculator $calculator): RedirectResponse
    {
        $class = $enrollment->schoolClass;
        $year = $class->academicYear;
        abort_unless($request->user()->canManageSchool($year->school_id), 403);
        $this->ensureAcademicYearIsOpen($year);
        abort_unless(($class->active && $year->active) || $year->allowsAdministrativeChanges(), 422);
        $window = $this->enrollmentWindow($year, $class);
        $date = $request->validate([
            'entry_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$window['starts_at'], 'before_or_equal:'.$window['ends_at']],
        ], [], ['entry_date' => __('data de ingresso')])['entry_date'];

        DB::transaction(function () use ($enrollment, $class, $year, $date, $calculator, $request): void {
            $current = $class->enrollments()->lockForUpdate()->findOrFail($enrollment->id);
            $this->ensureActiveEnrollment($current);
            if ($current->enrolled_at?->toDateString() === $date) {
                return;
            }
            if ($current->reclassified_from_enrollment_id || $current->reclassification_registration_id) {
                throw ValidationException::withMessages(['entry_date' => __('A data de ingresso está vinculada ao processo de reclassificação.')]);
            }
            $previous = StudentEnrollment::where('person_id', $current->person_id)->whereKeyNot($current->id)
                ->whereHas('schoolClass', fn ($q) => $q->where('academic_year_id', $year->id))->get();
            if ($previous->contains(fn ($other) => $other->attendanceEndsAt() && $other->attendanceEndsAt() >= $date)) {
                throw ValidationException::withMessages(['entry_date' => __('A data se sobrepõe à matrícula anterior neste ano letivo.')]);
            }
            $current->update(['enrolled_at' => $date]);
            $this->syncStudentRole($current->student, $year->school_id);
            if ($current->final_result_calculated_at || $current->final_result_status) {
                $result = $calculator->calculate($current);
                $current->update([
                    'final_result_status' => $result['status'], 'final_result_details' => $result['details'],
                    'final_result_calculated_at' => now(), 'final_result_calculated_by_person_id' => $request->user()->person_id,
                ]);
            }
        });

        return redirect()->route('classes.enrollments.index', $class)
            ->with('status', __('Data de ingresso atualizada. Os lançamentos fora do vínculo foram preservados e ficam fora da apuração.'));
    }

    public function religiousEducation(Request $request, StudentEnrollment $enrollment): RedirectResponse
    {
        $class = $enrollment->schoolClass;
        $year = $class->academicYear;
        abort_unless($request->user()->canManageSchool($year->school_id), 403);
        $this->ensureAcademicYearIsOpen($year);
        $this->ensureActiveEnrollment($enrollment);
        abort_unless(($class->active || $year->allowsAdministrativeChanges()) && $enrollment->offersReligiousEducation(), 422);
        $enrollment->update($request->validate(['religious_education' => ['required', 'boolean']]));

        return back()->with('status', 'Opção de Ensino Religioso atualizada.');
    }

    public function technicalOffer(Request $request, StudentEnrollment $enrollment): RedirectResponse
    {
        abort_unless($request->user()->canManageSchool($enrollment->schoolClass->academicYear->school_id), 403);
        $data = $request->validate(['technical_offer_forms' => ['required', 'array'], 'technical_offer_forms.*' => ['required', Rule::in(['concomitante', 'subsequente', 'integrado'])]]);
        $technicalIds = $enrollment->courses->where('stage', 'tecnico')->pluck('id')->all();
        if (! $enrollment->isActive() || $enrollment->courses->contains('stage', 'medio')
            || array_diff(array_keys($data['technical_offer_forms']), $technicalIds)) {
            throw ValidationException::withMessages(['technical_offer_forms' => 'Confira os cursos vinculados à matrícula ativa. Na matrícula conjunta com o Ensino Médio, a forma de oferta é automática.']);
        }
        app(TechnicalEnrollmentOffer::class)->record($enrollment, $data['technical_offer_forms'], onlySubmitted: true);
        AuditLog::create(['school_id' => $enrollment->schoolClass->academicYear->school_id, 'auditable_type' => StudentEnrollment::class,
            'auditable_id' => $enrollment->id, 'actor_user_id' => $request->user()->id, 'action' => 'updated', 'metadata' => ['technical_offer_forms' => $data['technical_offer_forms']]]);

        return back()->with('updated_offer', $enrollment->id)->with('status', 'Forma de oferta atualizada na matrícula de '.$enrollment->student->full_name.'.');
    }

    public function transfer(Request $request, StudentEnrollment $enrollment): RedirectResponse
    {
        $class = $enrollment->schoolClass()->firstOrFail();
        $academicYear = $class->academicYear()->firstOrFail();
        abort_unless($enrollment->school_class_id === $class->id, 404);
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureAcademicYearIsOpen($academicYear);
        $this->ensureActiveEnrollment($enrollment);

        $window = $this->enrollmentWindow($academicYear, $class, $enrollment);

        $data = $request->validate([
            'transferred_at' => ['required', 'date', 'after_or_equal:'.$window['starts_at'], 'before_or_equal:'.$window['ends_at']],
            'confirm_transfer' => ['accepted'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'technical_offer_forms' => ['nullable', 'array'],
            'technical_offer_forms.*' => ['nullable', Rule::in(['concomitante', 'subsequente', 'integrado'])],
        ], [
            'transferred_at.required' => __('Informe a data da transferência.'),
            'transferred_at.after_or_equal' => __('A data da transferência não pode ser anterior ao início da matrícula.'),
            'transferred_at.before_or_equal' => __('A data da transferência não pode ser posterior ao fim da turma.'),
            'confirm_transfer.accepted' => __('Confirme que a transferência foi conferida antes de registrar.'),
        ]);

        $this->ensureCurrentPeriodHasPartialGrades($enrollment, $class, $academicYear, $data['transferred_at']);

        $enrollment->update([
            'status' => StudentEnrollment::STATUS_TRANSFERRED,
            'transferred_at' => $data['transferred_at'],
            'transferred_by_person_id' => $request->user()->person_id,
            'final_result_status' => StudentEnrollment::FINAL_TRANSFERRED,
            'final_result_details' => ['reason' => 'Matrícula encerrada por transferência.'],
            'final_result_calculated_at' => now(),
            'final_result_calculated_by_person_id' => $request->user()->person_id,
            'notes' => $this->appendNote($enrollment->notes, $data['notes'] ?? null),
        ]);

        $this->syncStudentRole($enrollment->student()->firstOrFail(), $academicYear->school_id);

        return redirect()->route('classes.enrollments.index', $class)
            ->with('status', __('Transferência registrada com sucesso.'));
    }

    public function restoreTransfer(Request $request, StudentEnrollment $enrollment): RedirectResponse
    {
        $class = $enrollment->schoolClass()->firstOrFail();
        $academicYear = $class->academicYear()->firstOrFail();
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureAcademicYearIsOpen($academicYear);

        if ($enrollment->status !== StudentEnrollment::STATUS_TRANSFERRED) {
            throw ValidationException::withMessages([
                'enrollment' => __('Apenas matrículas transferidas podem ter a transferência desfeita.'),
            ]);
        }

        $this->ensureNoOtherActiveEnrollmentInYear($enrollment, $academicYear);

        $data = $request->validate([
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $restorationNote = trim(collect([
            'Transferência desfeita em '.now()->timezone('America/Sao_Paulo')->format('d/m/Y H:i').' por '.($request->user()->person?->full_name ?? 'usuário identificado').'.',
            $data['notes'] ?? null,
        ])->filter()->implode(' '));

        $wasFinalTransfer = $enrollment->final_result_status === StudentEnrollment::FINAL_TRANSFERRED;
        $enrollment->update([
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'transferred_at' => null,
            'transferred_by_person_id' => null,
            'final_result_status' => $wasFinalTransfer ? null : $enrollment->final_result_status,
            'final_result_details' => $wasFinalTransfer ? null : $enrollment->final_result_details,
            'final_result_calculated_at' => $wasFinalTransfer ? null : $enrollment->final_result_calculated_at,
            'final_result_calculated_by_person_id' => $wasFinalTransfer ? null : $enrollment->final_result_calculated_by_person_id,
            'notes' => $this->appendNote($enrollment->notes, $restorationNote),
        ]);

        $this->syncStudentRole($enrollment->student()->firstOrFail(), $academicYear->school_id);

        return redirect()->route('classes.enrollments.index', $class)
            ->with('status', __('Transferência de matrícula desfeita com sucesso.'));
    }

    public function reclassify(Request $request, StudentEnrollment $enrollment): RedirectResponse
    {
        $class = $enrollment->schoolClass()->firstOrFail();
        $academicYear = $class->academicYear()->firstOrFail();
        abort_unless($enrollment->school_class_id === $class->id, 404);
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureAcademicYearIsOpen($academicYear);
        $this->ensureActiveEnrollment($enrollment);

        $targetClassIds = $academicYear->classes()
            ->whereKeyNot($class->id)
            ->when(! $academicYear->allowsAdministrativeChanges(), fn ($query) => $query->where('active', true))
            ->whereHas('courses')
            ->pluck('id')
            ->all();

        $window = $this->enrollmentWindow($academicYear, $class, $enrollment);

        $firstPeriod = $academicYear->periods()->where('position', 1)->first();
        $secondPeriod = $academicYear->periods()->where('position', 2)->first();
        if (! $firstPeriod || ! $secondPeriod) {
            throw ValidationException::withMessages(['reclassified_at' => __('Cadastre o I e o II bimestres antes de registrar a reclassificação.')]);
        }
        $defaultReclassificationDate = blank($request->input('reclassified_at'));
        if ($defaultReclassificationDate) {
            $request->merge(['reclassified_at' => $secondPeriod->starts_at->toDateString()]);
        }
        $reclassificationLimit = $defaultReclassificationDate ? $secondPeriod->starts_at : $firstPeriod->ends_at->min($secondPeriod->starts_at->copy()->subDay());

        $data = $request->validate([
            'target_school_class_id' => ['required', Rule::in($targetClassIds)],
            'reclassification_registration_id' => ['required', 'integer', 'min:1'],
            'course_ids' => ['required', 'array', 'min:1'],
            'course_ids.*' => ['required', 'distinct'],
            'reclassified_at' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$window['starts_at'], 'before_or_equal:'.min($window['ends_at'], $reclassificationLimit->toDateString())],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $targetClass = SchoolClass::query()
            ->where('academic_year_id', $academicYear->id)
            ->findOrFail($data['target_school_class_id']);

        $targetWindow = $this->enrollmentWindow($academicYear, $targetClass);

        if ($data['reclassified_at'] < $targetWindow['starts_at'] || $data['reclassified_at'] > $targetWindow['ends_at']) {
            throw ValidationException::withMessages([
                'reclassified_at' => __('A data da reclassificação precisa estar dentro do período da turma de destino.'),
            ]);
        }

        $targetCourseIds = $targetClass->courses()->pluck('academic_courses.id')->all();
        $selectedCourseIds = collect($data['course_ids'] ?? $targetCourseIds)
            ->map(fn ($id): int => (int) $id)
            ->all();

        if (array_diff($selectedCourseIds, $targetCourseIds) !== []) {
            throw ValidationException::withMessages([
                'course_ids' => __('Selecione apenas matrizes vinculadas à turma de destino.'),
            ]);
        }

        DB::transaction(function () use ($targetClass, $enrollment, $request, $data, $selectedCourseIds, $academicYear, $defaultReclassificationDate, $firstPeriod, $secondPeriod): void {
            $entry = ReclassificationProcess::lockApproved((int) $data['reclassification_registration_id'], $academicYear->school_id, $enrollment);
            $enrollment = StudentEnrollment::whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
            $this->ensureActiveEnrollment($enrollment);
            if ($targetClass->enrollments()->where('person_id', $enrollment->person_id)->exists()) {
                throw ValidationException::withMessages([
                    'target_school_class_id' => __('Este estudante já possui matrícula nesta turma de destino.'),
                ]);
            }
            ReclassificationProcess::validateMovement($entry, $enrollment, $targetClass, $selectedCourseIds, $data['reclassified_at'],
                $firstPeriod->ends_at->toDateString(), $secondPeriod->starts_at->toDateString());

            $newEnrollment = $targetClass->enrollments()->create([
                'person_id' => $enrollment->person_id,
                'enrolled_by_person_id' => $request->user()->person_id,
                'reclassified_by_person_id' => $request->user()->person_id,
                'reclassified_from_enrollment_id' => $enrollment->id,
                'reclassification_registration_id' => $entry->id,
                'enrolled_at' => $data['reclassified_at'],
                'reclassified_at' => $data['reclassified_at'],
                'status' => StudentEnrollment::STATUS_ENROLLED,
                'type' => $enrollment->type,
                'notes' => $data['notes'] ?? null,
                'legacy_metadata' => ['reclassification_date_basis' => $defaultReclassificationDate ? 'effective_start_second_period' : 'recorded_first_period_date'],
            ]);
            $newEnrollment->courses()->sync($selectedCourseIds);

            $enrollment->update([
                'status' => StudentEnrollment::STATUS_RECLASSIFIED,
                'transferred_at' => $data['reclassified_at'],
                'transferred_by_person_id' => $request->user()->person_id,
                'reclassified_at' => $data['reclassified_at'],
                'reclassified_by_person_id' => $request->user()->person_id,
                'final_result_status' => StudentEnrollment::FINAL_RECLASSIFIED,
                'final_result_details' => ['reason' => 'Matrícula encerrada por reclassificação.'],
                'final_result_calculated_at' => now(),
                'final_result_calculated_by_person_id' => $request->user()->person_id,
                'notes' => $this->appendNote($enrollment->notes, $data['notes'] ?? null),
            ]);

            $this->syncStudentRole($enrollment->student()->firstOrFail(), $academicYear->school_id);
            app(ReclassificationAttendanceCredits::class)->synchronize($enrollment->fresh(), $newEnrollment->fresh());
        });

        return redirect()->route('classes.enrollments.index', $class)
            ->with('status', __('Reclassificação registrada com sucesso.'));
    }

    public function cancel(Request $request, StudentEnrollment $enrollment): RedirectResponse
    {
        $class = $enrollment->schoolClass()->firstOrFail();
        $academicYear = $class->academicYear()->firstOrFail();
        abort_unless($enrollment->school_class_id === $class->id, 404);
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureAcademicYearIsOpen($academicYear);
        $this->ensureActiveEnrollment($enrollment);

        $window = $this->enrollmentWindow($academicYear, $class, $enrollment);

        $data = $request->validate([
            'cancelled_at' => ['required', 'date', 'after_or_equal:'.$window['starts_at'], 'before_or_equal:'.$window['ends_at']],
            'notes' => ['required', 'string', 'max:5000'],
        ]);

        $enrollment->update([
            'status' => StudentEnrollment::STATUS_CANCELLED,
            'cancelled_at' => $data['cancelled_at'],
            'cancelled_by_person_id' => $request->user()->person_id,
            'notes' => $this->appendNote($enrollment->notes, $data['notes']),
        ]);

        $this->syncStudentRole($enrollment->student()->firstOrFail(), $academicYear->school_id);

        return redirect()->route('classes.enrollments.index', $class)
            ->with('status', __('Matrícula cancelada com sucesso. O histórico foi preservado.'));
    }

    public function restoreCancellation(Request $request, StudentEnrollment $enrollment): RedirectResponse
    {
        $class = $enrollment->schoolClass()->firstOrFail();
        $academicYear = $class->academicYear()->firstOrFail();
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureAcademicYearIsOpen($academicYear);

        if ($enrollment->status !== StudentEnrollment::STATUS_CANCELLED) {
            throw ValidationException::withMessages([
                'enrollment' => __('Apenas matrículas canceladas podem ter o cancelamento desfeito.'),
            ]);
        }

        $this->ensureNoOtherActiveEnrollmentInYear($enrollment, $academicYear);

        $data = $request->validate([
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $restorationNote = trim(collect([
            'Cancelamento desfeito em '.now()->timezone('America/Sao_Paulo')->format('d/m/Y H:i').' por '.($request->user()->person?->full_name ?? 'usuário identificado').'.',
            $data['notes'] ?? null,
        ])->filter()->implode(' '));

        $enrollment->update([
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'cancelled_at' => null,
            'cancelled_by_person_id' => null,
            'notes' => $this->appendNote($enrollment->notes, $restorationNote),
        ]);

        $this->syncStudentRole($enrollment->student()->firstOrFail(), $academicYear->school_id);

        return redirect()->route('classes.enrollments.index', $class)
            ->with('status', __('Cancelamento de matrícula desfeito com sucesso.'));
    }

    public function calculateFinalResults(Request $request, SchoolClass $class, StudentFinalResultCalculator $calculator): RedirectResponse
    {
        $academicYear = $class->academicYear()->firstOrFail();
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureAcademicYearIsOpen($academicYear);

        $enrollments = $class->enrollments()
            ->with(['student', 'courses.components'])
            ->get();

        DB::transaction(function () use ($enrollments, $calculator, $request): void {
            foreach ($enrollments as $enrollment) {
                $result = $calculator->calculate($enrollment);

                $enrollment->update([
                    'final_result_status' => $result['status'],
                    'final_result_details' => $result['details'],
                    'final_result_calculated_at' => now(),
                    'final_result_calculated_by_person_id' => $request->user()->person_id,
                ]);
            }
        });

        return redirect()->route('classes.enrollments.index', $class)
            ->with('status', __('Resultados finais calculados para esta turma.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request, AcademicYear $academicYear, SchoolClass $class): array
    {
        if (! $class->active && ! $academicYear->allowsAdministrativeChanges()) {
            throw ValidationException::withMessages([
                'school_class_id' => __('Não é possível matricular estudante em turma inativa.'),
            ]);
        }

        $studentIds = Person::query()
            ->where('active', true)
            ->whereNotNull('cpf')
            ->pluck('id')
            ->all();

        $courseIds = $class->courses()
            ->pluck('academic_courses.id')
            ->all();

        $validated = $request->validate([
            'person_id' => [
                'required',
                Rule::in($studentIds),
                Rule::unique('student_enrollments', 'person_id')
                    ->where('school_class_id', $class->id)
                    ->where('status', StudentEnrollment::STATUS_ENROLLED),
            ],
            'course_ids' => ['nullable', 'array'],
            'course_ids.*' => ['required', 'distinct', Rule::in($courseIds)],
            'enrolled_at' => ['required', 'date', 'after_or_equal:'.$this->enrollmentWindow($academicYear, $class)['starts_at'], 'before_or_equal:'.$this->enrollmentWindow($academicYear, $class)['ends_at']],
            'type' => ['required', Rule::in(array_keys(StudentEnrollment::TYPE_LABELS))],
            'notes' => ['nullable', 'string', 'max:5000'],
        ], [
            'person_id.required' => __('Selecione o estudante.'),
            'person_id.in' => __('Selecione um estudante ativo com CPF cadastrado.'),
            'person_id.unique' => __('Este estudante já possui matrícula ativa nesta turma.'),
            'course_ids.array' => __('Selecione apenas matrizes vinculadas a esta turma.'),
            'course_ids.*.in' => __('Selecione apenas matrizes vinculadas a esta turma.'),
            'enrolled_at.required' => __('Informe a data da matrícula.'),
            'enrolled_at.after_or_equal' => __('A data da matrícula não pode ser anterior ao início da turma.'),
            'enrolled_at.before_or_equal' => __('A data da matrícula não pode ser posterior ao fim da turma.'),
            'type.required' => __('Informe o tipo de matrícula.'),
        ]);

        $selectedCourseIds = collect($validated['course_ids'] ?? $courseIds)
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($selectedCourseIds === []) {
            throw ValidationException::withMessages([
                'course_ids' => __('Vincule ao menos uma matriz curricular a esta turma antes de cadastrar a matrícula.'),
            ]);
        }

        return array_merge($validated, ['course_ids' => $selectedCourseIds]);
    }

    private function appendNote(?string $current, ?string $addition): ?string
    {
        if (blank($addition)) {
            return $current;
        }

        return trim(collect([$current, $addition])->filter()->implode("\n\n"));
    }

    /**
     * @return array{starts_at: string, ends_at: string}
     */
    private function enrollmentWindow(AcademicYear $academicYear, SchoolClass $class, ?StudentEnrollment $enrollment = null): array
    {
        $startsAt = $class->starts_at?->toDateString() ?? $academicYear->starts_at->toDateString();
        $endsAt = $class->ends_at?->toDateString() ?? $academicYear->ends_at->toDateString();

        if ($enrollment?->enrolled_at) {
            $startsAt = max($startsAt, $enrollment->enrolled_at->toDateString());
        }

        return [
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ];
    }

    private function syncStudentRole(Person $student, int $schoolId): void
    {
        $enrollments = StudentEnrollment::query()
            ->where('person_id', $student->id)
            ->where('status', '!=', StudentEnrollment::STATUS_CANCELLED)
            ->whereHas('schoolClass.academicYear', fn ($years) => $years->where('school_id', $schoolId))
            ->with(['schoolClass.academicYear', 'courses'])
            ->get();

        $role = $student->schoolRoles()->firstOrNew([
            'school_id' => $schoolId,
            'role' => PersonSchoolRole::ROLE_STUDENT,
        ]);

        if ($enrollments->isEmpty()) {
            if ($role->exists) {
                $role->forceFill([
                    'active' => false,
                    'ended_at' => now()->toDateString(),
                ])->save();
            }

            return;
        }

        $startedAt = $enrollments
            ->map(fn (StudentEnrollment $enrollment): ?string => $this->enrollmentStartDate($enrollment))
            ->filter()
            ->min();

        $endedAt = $enrollments
            ->map(fn (StudentEnrollment $enrollment): ?string => $this->enrollmentEndDate($enrollment))
            ->filter()
            ->max();

        $role->forceFill([
            'position' => null,
            'active' => true,
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
        ])->save();
    }

    private function enrollmentStartDate(StudentEnrollment $enrollment): ?string
    {
        return $enrollment->enrolled_at?->toDateString()
            ?? $enrollment->schoolClass?->starts_at?->toDateString()
            ?? $enrollment->schoolClass?->academicYear?->starts_at?->toDateString();
    }

    private function enrollmentEndDate(StudentEnrollment $enrollment): ?string
    {
        return $enrollment->schoolClass?->ends_at?->toDateString()
            ?? $enrollment->schoolClass?->academicYear?->ends_at?->toDateString();
    }

    private function ensureNoOtherActiveEnrollmentInYear(StudentEnrollment $enrollment, AcademicYear $academicYear): void
    {
        $hasActiveEnrollmentInYear = StudentEnrollment::query()
            ->whereKeyNot($enrollment->id)
            ->where('person_id', $enrollment->person_id)
            ->where('status', StudentEnrollment::STATUS_ENROLLED)
            ->whereHas('schoolClass', fn (Builder $classes) => $classes->where('academic_year_id', $academicYear->id))
            ->exists();

        if ($hasActiveEnrollmentInYear) {
            throw ValidationException::withMessages([
                'enrollment' => __('Este estudante já possui matrícula ativa neste ano letivo.'),
            ]);
        }
    }

    private function ensureCurrentPeriodHasPartialGrades(StudentEnrollment $enrollment, SchoolClass $class, AcademicYear $academicYear, string $transferDate): void
    {
        $period = $academicYear->periods()
            ->whereDate('starts_at', '<=', $transferDate)
            ->whereDate('ends_at', '>=', $transferDate)
            ->first();

        if (! $period) {
            return;
        }

        $components = $enrollment->courses()->with('components.startsPeriod', 'components.endsPeriod')->get()
            ->flatMap(fn ($course) => $course->components)->unique('id')
            ->filter(fn ($component) => $component->active && $component->isActiveInPeriod($period));
        if ($components->isEmpty()) {
            return;
        }
        $gradedComponents = DiaryAssessment::query()
            ->where('school_class_id', $class->id)->where('academic_period_id', $period->id)
            ->whereIn('curriculum_component_id', $components->pluck('id'))->where('is_recovery', false)
            ->where(fn ($query) => $query->whereNotNull('school_assessment_rule_id')->orWhereNull('assessment_date')->orWhereDate('assessment_date', '<=', $transferDate))
            ->whereHas('results', fn ($results) => $results->where('student_enrollment_id', $enrollment->id)->whereNotNull('score'))
            ->pluck('curriculum_component_id')->unique();
        $gradedComponents = $gradedComponents->concat($enrollment->periodConvalidations()->where('academic_period_id', $period->id)->whereNotNull('score')->pluck('curriculum_component_id'))->unique();
        $missing = $components->whereNotIn('id', $gradedComponents)->values();
        if ($missing->isNotEmpty()) {
            $assignments = SchoolClassComponent::where('school_class_id', $class->id)
                ->whereIn('curriculum_component_id', $missing->pluck('id'))->where('active', true)
                ->with(['teacher', 'substitutions' => fn ($query) => $query->whereDate('starts_at', '<=', $transferDate)
                    ->where(fn ($dates) => $dates->whereNull('ends_at')->orWhereDate('ends_at', '>=', $transferDate)), 'substitutions.substituteTeacher'])
                ->get()->groupBy('curriculum_component_id');
            $pending = $missing->map(function ($component) use ($assignments): string {
                $teachers = $assignments->get($component->id, collect())->flatMap(function ($assignment) {
                    return collect([$assignment->teacher?->full_name])->merge($assignment->substitutions
                        ->map(fn ($substitution) => $substitution->substituteTeacher?->full_name ? $substitution->substituteTeacher->full_name.' (substituição)' : null));
                })->filter()->unique()->values();

                return $component->name.' — '.($teachers->isNotEmpty() ? 'Professor: '.$teachers->join(' / ') : 'Professor não associado à turma').'.';
            });
            throw ValidationException::withMessages([
                'transferred_at' => ['Para transferir '.$enrollment->student->full_name.', falta lançar pelo menos uma nota parcial nos componentes abaixo, no período '.$period->name.':', ...$pending->all()],
            ]);
        }
    }

    private function ensureActiveEnrollment(StudentEnrollment $enrollment): void
    {
        if (! $enrollment->isActive()) {
            throw ValidationException::withMessages([
                'enrollment' => __('Esta matrícula já foi encerrada e não pode receber outra movimentação.'),
            ]);
        }
    }

    private function ensureAcademicYearIsOpen(AcademicYear $academicYear): void
    {
        if (! $academicYear->isReadOnly()) {
            return;
        }

        throw ValidationException::withMessages([
            'academic_year' => __('Este ano letivo está fechado. Reabra o ano letivo antes de alterar matrículas ou resultados finais.'),
        ]);
    }
}
