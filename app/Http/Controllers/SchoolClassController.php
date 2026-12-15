<?php

namespace App\Http\Controllers;

use App\Models\AcademicCourse;
use App\Models\AcademicYear;
use App\Models\Person;
use App\Models\PersonSchoolRole;
use App\Models\SchoolClass;
use App\Models\SchoolClassComponent;
use App\Support\AcademicStructureStatus;
use App\Support\AcademicStructureValidator;
use App\Support\SchoolClassEnrollmentCourses;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class SchoolClassController extends Controller
{
    public function create(Request $request, AcademicYear $academicYear): View
    {
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);

        return view('school-classes.create', [
            'academicYear' => $academicYear->load('school', 'courses.components', 'periods'),
            'class' => new SchoolClass([
                'starts_period_id' => $academicYear->periods()->orderBy('position')->orderBy('starts_at')->value('id'),
                'ends_period_id' => $academicYear->periods()->orderByDesc('position')->orderByDesc('ends_at')->value('id'),
                'active' => true,
            ]),
            'readyCourses' => $this->readyCourses($academicYear),
        ]);
    }

    public function show(Request $request, AcademicYear $academicYear, SchoolClass $class): View
    {
        abort_unless($class->academic_year_id === $academicYear->id, 404);
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);

        try {
            $class->load([
                'courses.components',
                'startsPeriod',
                'endsPeriod',
                'enrollments.student',
                'componentAssignments.component.area',
                'componentAssignments.component.course',
                'componentAssignments.teacher',
                'componentAssignments.substitutions.substituteTeacher',
                'schedules.slots.componentAssignment.component',
            ]);

            $classStatus = AcademicStructureStatus::schoolClass($class);
            $structureIssues = AcademicStructureValidator::forClass($class);
        } catch (Throwable $exception) {
            Log::error(__('Erro ao carregar página da turma'), ['exception' => $exception, 'class_id' => $class->id]);

            return response()->view('errors.custom', [
                'message' => __('Erro ao carregar a página da turma: ').$exception->getMessage(),
                'exception' => $exception,
            ], 500);
        }

        return view('school-classes.show', [
            'academicYear' => $academicYear->load(['school', 'classes.courses']),
            'class' => $class,
            'classStatus' => $classStatus,
            'structureIssues' => $structureIssues,
            'teachers' => $this->teachers($academicYear),
        ]);
    }

    public function edit(Request $request, AcademicYear $academicYear, SchoolClass $class): View
    {
        abort_unless($class->academic_year_id === $academicYear->id, 404);
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);

        try {
            $academicYear->load('school', 'courses.components', 'periods');
            $class->load('courses', 'startsPeriod', 'endsPeriod');
        } catch (Throwable $exception) {
            Log::error(__('Erro ao carregar edição da turma'), ['exception' => $exception, 'class_id' => $class->id]);

            return response()->view('errors.custom', [
                'message' => __('Erro ao carregar a edição da turma: ').$exception->getMessage(),
                'exception' => $exception,
            ], 500);
        }

        return view('school-classes.edit', [
            'academicYear' => $academicYear,
            'class' => $class,
            'readyCourses' => $this->readyCourses($academicYear),
        ]);
    }

    public function store(Request $request, AcademicYear $academicYear): RedirectResponse
    {
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureCanChangeApprovedCalendar($request, $academicYear);

        try {
            $data = $this->validatedData($request, $academicYear);
            $courseIds = $data['course_ids'];
            unset($data['course_ids']);

            $coursesWithoutComponents = $academicYear->courses()
                ->whereIn('id', $courseIds)
                ->whereDoesntHave('components', fn ($query) => $query->where('active', true))
                ->pluck('name')
                ->all();

            if ($coursesWithoutComponents !== []) {
                throw ValidationException::withMessages([
                    'course_ids' => __('Cadastre os componentes da matriz antes de criar turma para: ').implode(', ', $coursesWithoutComponents).'.',
                ]);
            }

            $class = $academicYear->classes()->create($data);
            $class->courses()->sync($courseIds);
            $this->syncComponentAssignments($class);

            return redirect()->route('academic-years.classes.show', [$academicYear, $class])
                ->with('status', __('Turma cadastrada com sucesso.'));
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            return $this->handleSaveFailure($exception, $request, $academicYear);
        }
    }

    public function update(Request $request, AcademicYear $academicYear, SchoolClass $class): RedirectResponse
    {
        abort_unless($class->academic_year_id === $academicYear->id, 404);
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureCanChangeApprovedCalendar($request, $academicYear);

        try {
            $data = $this->validatedData($request, $academicYear, $class);
            $courseIds = $data['course_ids'];
            unset($data['course_ids']);

            $coursesWithoutComponents = $academicYear->courses()
                ->whereIn('id', $courseIds)
                ->whereDoesntHave('components', fn ($query) => $query->where('active', true))
                ->pluck('name')
                ->all();

            if ($coursesWithoutComponents !== []) {
                throw ValidationException::withMessages([
                    'course_ids' => __('Cadastre os componentes da matriz antes de vincular turma para: ').implode(', ', $coursesWithoutComponents).'.',
                ]);
            }

            DB::transaction(function () use ($class, $data, $courseIds): void {
                $class->update($data);
                $class->courses()->sync($courseIds);
                $this->syncComponentAssignments($class);
                SchoolClassEnrollmentCourses::synchronize($class);
            });

            return redirect()->route('academic-years.classes.show', [$academicYear, $class])
                ->with('status', __('Turma atualizada com sucesso.'));
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            return $this->handleSaveFailure($exception, $request, $academicYear, $class);
        }
    }

    public function destroy(Request $request, AcademicYear $academicYear, SchoolClass $class): RedirectResponse
    {
        abort_unless($class->academic_year_id === $academicYear->id, 404);
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureCanChangeApprovedCalendar($request, $academicYear);

        $class->delete();

        return redirect()->route('academic-years.show', $academicYear)
            ->with('status', __('Turma removida com sucesso.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request, AcademicYear $academicYear, ?SchoolClass $class = null): array
    {
        $courseIds = $academicYear->courses()->pluck('id')->all();
        $periodIds = $academicYear->periods()->pluck('id')->all();

        $data = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('school_classes')
                    ->where('academic_year_id', $academicYear->id)
                    ->ignore($class?->id),
            ],
            'shift' => ['nullable', 'string', 'max:255'],
            'stage' => ['required', Rule::in([
                AcademicCourse::STAGE_ELEMENTARY,
                AcademicCourse::STAGE_HIGH_SCHOOL,
            ])],
            'starts_period_id' => ['required', Rule::in($periodIds)],
            'ends_period_id' => ['required', Rule::in($periodIds)],
            'course_ids' => ['required', 'array', 'min:1'],
            'course_ids.*' => ['required', Rule::in($courseIds)],
            'notes' => ['nullable', 'string', 'max:5000'],
            'active' => ['nullable', 'boolean'],
        ]);

        $data['active'] = $request->boolean('active', true);
        $this->ensureValidPeriodSpan($academicYear, $data['starts_period_id'], $data['ends_period_id']);
        $this->ensureCoursesMatchStage($academicYear, $data['course_ids'], $data['stage']);
        unset($data['stage']);

        return $data;
    }

    /**
     * @param  list<int|string>  $courseIds
     */
    private function ensureCoursesMatchStage(AcademicYear $academicYear, array $courseIds, string $stage): void
    {
        $courses = $academicYear->courses()->whereIn('id', $courseIds)->get();
        $baseCourses = $courses->reject(fn (AcademicCourse $course): bool => $course->isItineraryMatrix());

        if ($baseCourses->isEmpty()) {
            throw ValidationException::withMessages([
                'course_ids' => __('Selecione uma matriz de Formação Geral Básica compatível com a etapa da turma.'),
            ]);
        }

        if ($baseCourses->contains(fn (AcademicCourse $course): bool => $course->stage !== $stage)) {
            throw ValidationException::withMessages([
                'course_ids' => __('As matrizes de Formação Geral Básica devem pertencer à etapa selecionada para a turma.'),
            ]);
        }

        if ($stage === AcademicCourse::STAGE_ELEMENTARY
            && $courses->contains(fn (AcademicCourse $course): bool => $course->isItineraryMatrix())) {
            throw ValidationException::withMessages([
                'course_ids' => __('Turmas do Ensino Fundamental não podem receber matrizes de Itinerário Formativo.'),
            ]);
        }
    }

    private function readyCourses(AcademicYear $academicYear)
    {
        return $academicYear->courses()
            ->with('components')
            ->orderBy('name')
            ->get()
            ->filter->hasMatrixComponents();
    }

    private function handleSaveFailure(Throwable $exception, Request $request, AcademicYear $academicYear, ?SchoolClass $class = null): RedirectResponse
    {
        Log::error(__('Erro ao salvar turma'), [
            'exception' => $exception,
            'academic_year_id' => $academicYear->id,
            'class_id' => $class?->id,
            'request' => $request->except(['_token']),
        ]);

        return back()
            ->withInput()
            ->withErrors([
                'general' => __('Erro ao salvar turma: ').$exception->getMessage(),
            ]);
    }

    private function ensureValidPeriodSpan(AcademicYear $academicYear, ?int $startsPeriodId, ?int $endsPeriodId): void
    {
        if (! $startsPeriodId || ! $endsPeriodId) {
            return;
        }

        $periods = $academicYear->periods()->whereIn('id', [$startsPeriodId, $endsPeriodId])->get()->keyBy('id');
        $starts = $periods->get($startsPeriodId);
        $ends = $periods->get($endsPeriodId);

        if ($starts && $ends && $starts->position > $ends->position) {
            throw ValidationException::withMessages([
                'ends_period_id' => __('O período final da turma deve ser igual ou posterior ao período inicial.'),
            ]);
        }
    }

    private function syncComponentAssignments(SchoolClass $class): void
    {
        $componentIds = $class->courses()
            ->with('components')
            ->get()
            ->flatMap(fn ($course) => $course->components->where('active', true)->pluck('id'))
            ->unique()
            ->values();

        foreach ($componentIds as $componentId) {
            SchoolClassComponent::query()->firstOrCreate([
                'school_class_id' => $class->id,
                'curriculum_component_id' => $componentId,
            ], [
                'active' => true,
            ]);
        }

        $class->componentAssignments()
            ->whereNotIn('curriculum_component_id', $componentIds)
            ->delete();
    }

    private function teachers(AcademicYear $academicYear)
    {
        return Person::query()
            ->whereHas('schoolRoles', function ($query) use ($academicYear): void {
                $query->where('school_id', $academicYear->school_id)
                    ->where('role', PersonSchoolRole::ROLE_TEACHER)
                    ->where('active', true);
            })
            ->orderBy('full_name')
            ->get();
    }

    private function ensureCanChangeApprovedCalendar(Request $request, AcademicYear $academicYear): void
    {
        if ($academicYear->isPlanningReadOnly()) {
            throw ValidationException::withMessages([
                'closed_at' => __('Este ano letivo está fechado. Reabra o ano letivo antes de alterar turmas.'),
            ]);
        }

        if (! $academicYear->approved_at || $request->user()->isAdministrator()) {
            return;
        }

        throw ValidationException::withMessages([
            'approved_at' => __('Ano letivo aprovado só pode ter sua estrutura acadêmica alterada pela Administração global.'),
        ]);
    }
}
