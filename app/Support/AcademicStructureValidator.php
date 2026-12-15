<?php

namespace App\Support;

use App\Models\AcademicCourse;
use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\SchoolClassScheduleSlot;
use Illuminate\Support\Str;

class AcademicStructureValidator
{
    /**
     * @return array<int, array{level:string,title:string,description:string,action_label?:string,action_url?:string}>
     */
    public static function forAcademicYear(AcademicYear $academicYear): array
    {
        $academicYear->loadMissing([
            'periods.assessmentRules',
            'days',
            'courses.components.area',
            'classes.courses.components',
            'classes.startsPeriod',
            'classes.endsPeriod',
            'classes.componentAssignments.teacher',
            'classes.enrollments',
        ]);

        $items = [];
        if ($academicYear->periods->isEmpty()) {
            $items[] = self::issue('danger', __('Nenhum período avaliativo cadastrado'), __('Cadastre os períodos para permitir avaliações, diários e fechamento por etapa.'), __('Gerenciar períodos'), route('academic-years.periods.index', $academicYear));
        }

        if ($academicYear->courses->isEmpty()) {
            $items[] = self::issue('danger', __('Nenhuma matriz cadastrada'), __('Crie ao menos uma matriz curricular antes de montar turmas.'), __('Nova matriz'), route('academic-years.courses.create', $academicYear));
        }

        foreach ($academicYear->courses as $course) {
            foreach (self::forCourse($course, false) as $issue) {
                $items[] = $issue;
            }
        }

        foreach ($academicYear->classes as $class) {
            foreach (self::forClass($class, false) as $issue) {
                $items[] = $issue;
            }
        }

        return $items;
    }

    /**
     * @return array<int, array{level:string,title:string,description:string,action_label?:string,action_url?:string}>
     */
    public static function forCourse(AcademicCourse $course, bool $load = true): array
    {
        if ($load) {
            $course->loadMissing('academicYear.periods', 'components.area', 'components.startsPeriod', 'components.endsPeriod', 'classes');
        }

        $items = [];
        $baseUrl = route('academic-years.courses.show', [$course->academic_year_id, $course]);

        if ($cohort = app(HighSchoolCohortWorkload::class)->forCourse($course)) {
            $target = number_format($cohort['target_hours'], 0, ',', '.');
            $hours = number_format($cohort['registered_hours'], 2, ',', '.');
            $description = __('Ingresso em :year: :hours h cadastradas de :target h de formação geral básica nos três anos.', [
                'year' => $cohort['entry_year'], 'hours' => $hours, 'target' => $target,
            ]);
            if ($cohort['status'] === 'incomplete') {
                $description .= ' '.__('Ainda faltam as matrizes do :grades. Saldo para completar a formação básica: :hours h.', [
                    'grades' => collect($cohort['missing_grades'])->map(fn ($grade) => $grade.'º ano')->join(', '),
                    'hours' => number_format($cohort['remaining_hours'], 2, ',', '.'),
                ]);
            } elseif ($cohort['status'] === 'ambiguous') {
                $description .= ' '.__('Há matrizes da mesma série com cargas diferentes; confira o percurso de cada turma.');
            }
            $items[] = self::issue(in_array($cohort['status'], ['exceeded', 'mismatch', 'ambiguous'], true) ? 'danger' : 'info',
                $cohort['status'] === 'complete' ? __('Formação básica dos três anos conferida') : __('Conferência da formação básica dos três anos'),
                $description);
        }

        if ($course->stage === AcademicCourse::STAGE_HIGH_SCHOOL && blank($course->itinerary_name)
            && app(MatrixTechnicalItinerary::class)->internalAreas($course)->isEmpty()
            && ! $course->technicalItineraries()->exists()
            && ! $course->classes()->whereHas('courses', fn ($q) => $q->where('stage', AcademicCourse::STAGE_TECHNICAL))->exists()) {
            $items[] = self::issue('danger', __('Matriz do Médio sem itinerário'), __('Informe o itinerário próprio ou vincule a oferta técnica que integra esta matriz.'), __('Editar matriz'), route('academic-years.courses.edit', [$course->academic_year_id, $course]));
        }
        if ($course->components->where('active', true)->isEmpty()) {
            $items[] = self::issue('danger', __('Matriz sem componentes ativos'), __('Inclua os componentes curriculares antes de criar turmas para esta matriz.'), __('Gerenciar matriz'), $baseUrl);
        }

        foreach ($course->components->where('active', true) as $component) {
            if (self::isBehaviorComponentName($component->name)) {
                continue;
            }

            if (blank($component->knowledge_area_id)) {
                $items[] = self::issue('warning', __('Componente sem área'), __(':component ainda não possui área do conhecimento.', ['component' => $component->name]), __('Abrir componente'), route('academic-years.courses.components.show', [$course->academic_year_id, $course, $component]));
            }

            if ($component->calculatedWorkloadHours($course) <= 0) {
                $items[] = self::issue('warning', __('Componente sem carga horária'), __(':component precisa de aulas semanais ou carga horária total.', ['component' => $component->name]), __('Abrir componente'), route('academic-years.courses.components.show', [$course->academic_year_id, $course, $component]));
            }

            $starts = $component->startsPeriod;
            $ends = $component->endsPeriod;

            if ($starts && $ends && $starts->position > $ends->position) {
                $items[] = self::issue('danger', __('Duração inválida de componente'), __(':component começa depois do período final informado.', ['component' => $component->name]), __('Abrir componente'), route('academic-years.courses.components.show', [$course->academic_year_id, $course, $component]));
            }
        }

        if ($course->components->where('active', true)->isNotEmpty() && $course->classes->isEmpty()) {
            $items[] = self::issue('info', __('Matriz ainda sem turma'), __('A matriz está cadastrada, mas ainda não foi vinculada a nenhuma turma.'), __('Criar turma'), route('academic-years.classes.create', $course->academic_year_id));
        }

        return $items;
    }

    /**
     * @return array<int, array{level:string,title:string,description:string,action_label?:string,action_url?:string}>
     */
    public static function forClass(SchoolClass $class, bool $load = true): array
    {
        if ($load) {
            $class->loadMissing([
                'academicYear.periods',
                'startsPeriod',
                'endsPeriod',
                'courses.components',
                'componentAssignments.component.course',
                'componentAssignments.teacher',
                'enrollments',
                'schedules.slots.componentAssignment.component',
            ]);
        }

        $items = [];
        $academicYear = $class->academicYear;

        if (! $class->active) {
            $items[] = self::issue('warning', __('Turma inativa'), __('Turmas inativas não devem receber matrículas nem lançamentos de diário.'), __('Editar turma'), route('academic-years.classes.edit', [$academicYear, $class]));
        }

        if ($class->courses->isEmpty()) {
            $items[] = self::issue('danger', __('Turma sem matriz'), __('Vincule ao menos uma matriz curricular para gerar componentes, matrículas e diários.'), __('Editar turma'), route('academic-years.classes.edit', [$academicYear, $class]));
        }

        if ($class->startsPeriod && $class->endsPeriod && $class->startsPeriod->position > $class->endsPeriod->position) {
            $items[] = self::issue('danger', __('Duração inválida da turma'), __('O período inicial da turma está depois do período final.'), __('Editar turma'), route('academic-years.classes.edit', [$academicYear, $class]));
        }

        if ($class->enrollments->isEmpty()) {
            $items[] = self::issue('info', __('Turma sem matrículas'), __('Nenhum estudante foi matriculado nesta turma ainda.'), __('Gerenciar matrículas'), route('classes.enrollments.index', $class));
        }

        foreach ($class->componentAssignments->where('active', true) as $assignment) {
            if (self::isBehaviorComponentName($assignment->component?->name)) {
                continue;
            }

            if (blank($assignment->teacher_person_id)) {
                $items[] = self::issue('warning', __('Componente sem docência titular'), __(':component ainda não possui professor titular.', ['component' => $assignment->component?->name ?? __('Componente sem nome')]), __('Gerenciar turma'), route('academic-years.classes.show', [$academicYear, $class]));
            }
        }

        foreach ($class->componentAssignments->where('active', true) as $assignment) {
            if (self::isBehaviorComponentName($assignment->component?->name)) {
                continue;
            }

            foreach ($class->schedules as $schedule) {
                $expected = $assignment->component?->weeklyLessonsForSchedule($schedule);
                if ($expected === null && $assignment->component?->hasPeriodLoads()) {
                    $items[] = self::issue('warning', __('Horário abrange cargas diferentes'), __('Esta versão abrange períodos com quantidades diferentes de aulas. Cadastre uma versão de horário para cada faixa de períodos.'), __('Gerenciar horário'), route('academic-years.classes.schedules.index', [$academicYear, $class]));

                    continue;
                }
                if (! $expected || $expected < 1) {
                    continue;
                }
                $scheduled = $schedule->slots->where('type', SchoolClassScheduleSlot::TYPE_CLASS)->where('school_class_component_id', $assignment->id)->count();

                if ($scheduled === 0) {
                    $items[] = self::issue('warning', __('Componente fora do horário'), __(':component ainda não aparece em nenhum bloco de horário.', ['component' => $assignment->component?->name ?? __('Componente sem nome')]), __('Gerenciar horário'), route('academic-years.classes.schedules.index', [$academicYear, $class]));
                } elseif ($scheduled > $expected) {
                    $items[] = self::issue('danger', __('Horário acima das aulas semanais'), __(':component possui :scheduled bloco(s), mas a matriz prevê :expected.', ['component' => $assignment->component?->name ?? __('Componente sem nome'), 'scheduled' => $scheduled, 'expected' => $expected]), __('Gerenciar horário'), route('academic-years.classes.schedules.index', [$academicYear, $class]));
                }
            }
        }

        return $items;
    }

    /**
     * @return array{errors:int,warnings:int,info:int,total:int}
     */
    public static function summarize(array $items): array
    {
        $collection = collect($items);

        return [
            'errors' => $collection->where('level', 'danger')->count(),
            'warnings' => $collection->where('level', 'warning')->count(),
            'info' => $collection->where('level', 'info')->count(),
            'total' => $collection->count(),
        ];
    }

    /**
     * @return array{level:string,title:string,description:string,action_label?:string,action_url?:string}
     */
    private static function issue(string $level, string $title, string $description, ?string $actionLabel = null, ?string $actionUrl = null): array
    {
        return array_filter([
            'level' => $level,
            'title' => $title,
            'description' => $description,
            'action_label' => $actionLabel,
            'action_url' => $actionUrl,
        ], fn ($value) => $value !== null);
    }

    private static function isBehaviorComponentName(?string $name): bool
    {
        return Str::lower(Str::ascii(trim((string) $name))) === 'comportamento';
    }
}
