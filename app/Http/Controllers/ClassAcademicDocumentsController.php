<?php

namespace App\Http\Controllers;

use App\Models\AcademicCourse;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\CurriculumComponent;
use App\Models\IssuedDocument;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\StudentEnrollment;
use App\Support\AcademicContextLabel;
use App\Support\ClassStudentContacts;
use App\Support\ComponentApprovalCriteria;
use App\Support\CurriculumCatalog;
use App\Support\OfficialDocumentCompliance;
use App\Support\PdfLetterhead;
use App\Support\PdfMetadata;
use App\Support\StudentAttendanceCertificateBuilder;
use App\Support\StudentReportCardBuilder;
use App\Support\TeacherAccess;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ClassAcademicDocumentsController extends Controller
{
    public function __construct(private readonly StudentAttendanceCertificateBuilder $attendanceCertificateBuilder) {}

    public function trackingSheet(Request $request, SchoolClass $class): Response
    {
        [$academicYear, $enrollments] = $this->classContext($request, $class, allowTeacher: true);
        $class->load(['courses.components', 'componentAssignments.component']);
        $assignments = $class->componentAssignments->keyBy('curriculum_component_id');

        $components = $class->courses->flatMap->components
            ->concat($class->componentAssignments->map->component->filter())
            ->unique('id')
            ->filter(fn (CurriculumComponent $component): bool => $component->active
                && ($assignments->get($component->id)?->active ?? true))
            ->sortBy(fn (CurriculumComponent $component): string => mb_strtolower(Str::ascii($component->name)))
            ->values();

        if ($components->isEmpty()) {
            return $this->blocked(__('A turma não possui componentes curriculares ativos.'));
        }

        $title = __('Ficha de Acompanhamento da Turma');
        $studentNames = $enrollments->pluck('student.full_name')->filter();
        $issuedDocument = $this->issuedDocument(
            $request, $class, 'class-tracking-sheet', $title, $studentNames->count(), '',
        );

        $pdf = Pdf::loadView('reports.class-tracking-sheet', [
            'title' => $title,
            'schoolName' => $academicYear->school->name,
            'classLabel' => AcademicContextLabel::classWithStages($class->name, $class->courses),
            'yearLabel' => $academicYear->referenceYearsLabel(),
            'components' => $components,
            'studentNames' => $studentNames,
            'issuedDocument' => $issuedDocument,
            'letterhead' => PdfLetterhead::forClass($class),
        ])->setPaper('a4', 'portrait');

        return PdfMetadata::stream($pdf, 'beaba-ficha-acompanhamento-turma-'.$class->id.'.pdf', $title);
    }

    public function studentContacts(Request $request, SchoolClass $class): Response
    {
        [$academicYear, $enrollments] = $this->classContext($request, $class);
        $enrollments->load('student.relationships.relatedPerson');
        $issuedDocument = $this->issuedDocument($request, $class, 'class-student-contacts',
            'Estudantes e responsáveis da turma', $enrollments->count(), '');
        $referenceDate = CarbonImmutable::instance($issuedDocument->issued_at)->setTimezone('America/Cuiaba')->startOfDay();
        $rows = $enrollments->map(fn (StudentEnrollment $enrollment): array => ClassStudentContacts::student($enrollment->student, $referenceDate));

        $pdf = Pdf::loadView('reports.class-student-contacts', [
            'schoolClass' => $class, 'academicYear' => $academicYear, 'rows' => $rows,
            'referenceDate' => $referenceDate, 'issuedDocument' => $issuedDocument,
            'letterhead' => PdfLetterhead::forClass($class),
        ])->setPaper('a4', 'portrait');

        return PdfMetadata::stream($pdf, 'beaba-alunos-responsaveis-turma-'.$class->id.'.pdf');
    }

    public function attendanceCertificates(Request $request, SchoolClass $class): Response|RedirectResponse
    {
        [$academicYear, $enrollments] = $this->classContext($request, $class);

        if ($enrollments->isEmpty()) {
            return $this->blocked(__('Não foi possível emitir os atestados: a turma não possui matrículas ativas.'));
        }

        if ($message = $this->complianceMessage($request, $academicYear->school, $enrollments)) {
            return $this->blocked($message);
        }

        $scope = $this->attendanceScope($request, $academicYear);
        $certificates = $enrollments->map(function (StudentEnrollment $enrollment) use ($scope): array {
            $report = $this->attendanceCertificateBuilder->build(
                $enrollment,
                $scope['starts_at'],
                $scope['ends_at'],
                $scope['period'],
            );

            return [
                'enrollment' => $enrollment,
                'attendance' => $report['attendance'],
                'matrices' => $report['matrices'],
                'letterhead' => PdfLetterhead::forEnrollment($enrollment),
            ];
        })->values();

        $issuedDocument = IssuedDocument::query()->create([
            'uuid' => (string) Str::uuid(),
            'verification_code' => $this->verificationCode(),
            'type' => 'class-attendance-certificates',
            'person_id' => $request->user()->person_id,
            'school_id' => $academicYear->school_id,
            'issued_by_user_id' => $request->user()->id,
            'payload' => [
                'title' => __('Atestados de frequência da turma'),
                'scope_label' => $scope['label'],
                'school_class_id' => $class->id,
                'academic_year_id' => $class->academic_year_id,
                'rows_count' => $enrollments->count(),
            ],
            'issued_at' => now(),
        ]);

        $pdf = Pdf::loadView('reports.class-attendance-certificates', [
            'academicYear' => $academicYear,
            'class' => $class,
            'certificates' => $certificates,
            'scope' => $scope,
            'issuedDocument' => $issuedDocument,
        ])->setPaper('a4', 'portrait');

        return PdfMetadata::stream($pdf, 'beaba-atestados-frequencia-turma-'.$class->id.'-'.$scope['filename'].'-'.now()->format('Ymd-His').'.pdf');
    }

    public function reportCards(
        Request $request,
        SchoolClass $class,
        StudentReportCardBuilder $builder,
    ): Response|RedirectResponse {
        [$academicYear, $enrollments] = $this->classContext($request, $class);

        if ($enrollments->isEmpty()) {
            return $this->blocked(__('Não foi possível emitir os boletins: a turma não possui matrículas ativas.'));
        }

        if ($message = $this->complianceMessage($request, $academicYear->school, $enrollments)) {
            return $this->blocked($message);
        }

        $scoreView = $this->scoreView($request);

        if ($message = $this->conceptsMessage($academicYear->school, $academicYear->ends_at, $scoreView)) {
            return $this->blocked($message);
        }

        $reports = $enrollments->map(function (StudentEnrollment $enrollment) use ($builder, $academicYear): array {
            $report = $builder->build($enrollment);
            $report['letterhead'] = PdfLetterhead::forCourses($academicYear->school, $report['courses'], $academicYear->reference_year);

            return $report;
        })->values();

        if ($reports->every(fn (array $report): bool => $report['annualComponents']->isEmpty())) {
            return $this->blocked(__('Não foi possível emitir os boletins: as matrículas ativas da turma não possuem componentes curriculares vinculados.'));
        }

        $issuedDocument = $this->issuedDocument(
            $request,
            $class,
            'class-report-cards',
            'Boletins da turma - '.AcademicContextLabel::classWithStages($class->name, $class->courses),
            $enrollments->count(),
            $scoreView,
        );

        $pdf = Pdf::loadView('reports.class-report-cards', [
            'reports' => $reports,
            'scoreView' => $scoreView,
            'issuedDocument' => $issuedDocument,
            'verificationUrl' => route('documents.verify', $issuedDocument->verification_code),
        ])->setPaper('a4', 'portrait');

        return PdfMetadata::stream($pdf, 'beaba-boletins-turma-'.$class->id.'-'.now()->format('Ymd-His').'.pdf');
    }

    public function approvalOverview(Request $request, SchoolClass $class, StudentReportCardBuilder $builder): Response
    {
        [$academicYear, $enrollments, $teacherComponentIds] = $this->classContext($request, $class, allowTeacher: true);
        $today = now('America/Cuiaba')->toDateString();
        $reports = $enrollments->map(function (StudentEnrollment $enrollment) use ($builder, $teacherComponentIds, $today): array {
            $report = $builder->build($enrollment, $teacherComponentIds);

            return [
                'studentName' => $report['student']->full_name,
                'annualComponents' => $report['annualComponents']->map(fn (array $summary): array => $summary + [
                    'overview' => ComponentApprovalCriteria::forOverview($summary, (float) $report['passingPoints'], $today),
                ]),
                'annualAttendance' => $teacherComponentIds === null ? $report['annualAttendance'] : null,
                'minimumAttendance' => $teacherComponentIds === null ? $report['minimumAttendance'] : null,
            ];
        });
        $issuedDocument = $this->issuedDocument($request, $class, 'class-approval-overview',
            'Panorama de aprovação da turma', $enrollments->count(), 'numeros');
        $pdf = Pdf::loadView('reports.class-approval-overview', [
            'schoolClass' => $class, 'academicYear' => $academicYear, 'reports' => $reports,
            'teacherComponentScope' => $teacherComponentIds !== null,
            'issuedDocument' => $issuedDocument,
            'verificationUrl' => route('documents.verify', $issuedDocument->verification_code),
            'letterhead' => PdfLetterhead::forClass($class),
        ])->setPaper('a4', 'landscape');

        return PdfMetadata::stream($pdf, 'beaba-panorama-turma-'.$class->id.'.pdf');
    }

    public function gradeMirror(
        Request $request,
        SchoolClass $class,
        StudentReportCardBuilder $builder,
    ): Response|RedirectResponse {
        [$academicYear, $enrollments] = $this->classContext($request, $class);

        if ($enrollments->isEmpty()) {
            return $this->blocked(__('Não foi possível emitir o espelho: a turma não possui matrículas ativas.'));
        }

        if ($message = $this->complianceMessage($request, $academicYear->school, $enrollments)) {
            return $this->blocked($message);
        }

        $scoreView = $this->scoreView($request);

        if ($message = $this->conceptsMessage($academicYear->school, $academicYear->ends_at, $scoreView)) {
            return $this->blocked($message);
        }

        $reports = $enrollments
            ->map(fn (StudentEnrollment $enrollment): array => $builder->build($enrollment))
            ->values();
        $components = $this->mirrorComponents($reports);
        $periods = $reports
            ->flatMap(fn (array $report): Collection => $report['periods'])
            ->unique('id')
            ->sortBy(fn (AcademicPeriod $period): string => $period->starts_at->format('Y-m-d').sprintf('-%010d', $period->id))
            ->values();

        if ($components->isEmpty()) {
            return $this->blocked(__('Não foi possível emitir o espelho: a turma não possui componentes curriculares vinculados às matrículas ativas.'));
        }

        if ($periods->isEmpty()) {
            return $this->blocked(__('Não foi possível emitir o espelho: o ano letivo não possui períodos avaliativos cadastrados.'));
        }

        $issuedDocument = $this->issuedDocument(
            $request,
            $class,
            'class-grade-mirror',
            'Espelho de notas - '.AcademicContextLabel::classWithStages($class->name, $class->courses),
            $enrollments->count(),
            $scoreView,
        );

        $pdf = Pdf::loadView('reports.class-grade-mirror', [
            'schoolClass' => $class,
            'academicYear' => $academicYear,
            'reports' => $reports,
            'components' => $components,
            'periods' => $periods,
            'scoreView' => $scoreView,
            'issuedDocument' => $issuedDocument,
            'verificationUrl' => route('documents.verify', $issuedDocument->verification_code),
            'letterhead' => PdfLetterhead::forClass($class),
        ])->setPaper('a4', 'landscape');

        return PdfMetadata::stream($pdf, 'beaba-espelho-notas-turma-'.$class->id.'-'.now()->format('Ymd-His').'.pdf');
    }

    /**
     * @return array{0: AcademicYear, 1: Collection<int, StudentEnrollment>, 2: Collection<int, int>|null}
     */
    private function classContext(Request $request, SchoolClass $class, bool $allowTeacher = false): array
    {
        $class->load(['academicYear.school', 'courses']);
        $academicYear = $class->academicYear;

        abort_unless($academicYear, 404);
        $teacherComponentIds = null;
        if (! $request->user()->canManageSchool($academicYear->school_id)) {
            abort_unless($allowTeacher, 403);
            $teacherComponentIds = TeacherAccess::assignments($request->user())
                ->where('school_class_id', $class->id)
                ->pluck('curriculum_component_id');
            abort_if($teacherComponentIds->isEmpty(), 403);
        }

        $enrollments = StudentEnrollment::query()
            ->with('student.contacts')
            ->where('school_class_id', $class->id)
            ->where('status', StudentEnrollment::STATUS_ENROLLED)
            ->get()
            ->sortBy(fn (StudentEnrollment $enrollment): string => Str::ascii($enrollment->student?->full_name ?? ''))
            ->values();

        return [$academicYear, $enrollments, $teacherComponentIds];
    }

    private function scoreView(Request $request): string
    {
        return $request->query('notas') === 'numeros' ? 'numeros' : 'conceitos';
    }

    /** @return array{type: string, label: string, filename: string, starts_at: CarbonInterface, ends_at: CarbonInterface, period: AcademicPeriod|null} */
    private function attendanceScope(Request $request, AcademicYear $academicYear): array
    {
        $data = $request->validate([
            'attendance_scope' => ['nullable', Rule::in(['annual', 'period', 'month'])],
            'academic_period_id' => ['nullable', 'integer'],
            'attendance_month' => ['nullable', 'date_format:Y-m'],
        ]);
        $type = $data['attendance_scope'] ?? 'annual';
        $yearStartsAt = $academicYear->starts_at?->toImmutable() ?? CarbonImmutable::create((int) $academicYear->reference_year, 1, 1);
        $yearEndsAt = $academicYear->ends_at?->toImmutable() ?? CarbonImmutable::create((int) $academicYear->reference_year, 12, 31);

        if ($type === 'period') {
            $period = empty($data['academic_period_id']) ? null : $academicYear->periods()->find($data['academic_period_id']);
            if (! $period) {
                throw ValidationException::withMessages(['academic_period_id' => __('Selecione um período avaliativo deste ano letivo.')]);
            }

            return ['type' => $type, 'label' => __('Período avaliativo: ').$period->name, 'filename' => 'periodo-'.$period->id,
                'starts_at' => $period->starts_at->toImmutable(), 'ends_at' => $period->ends_at->toImmutable(), 'period' => $period];
        }

        if ($type === 'month') {
            if (empty($data['attendance_month'])) {
                throw ValidationException::withMessages(['attendance_month' => __('Selecione o mês do atestado.')]);
            }
            $monthStartsAt = CarbonImmutable::createFromFormat('Y-m-d', $data['attendance_month'].'-01')->startOfMonth();
            $monthEndsAt = $monthStartsAt->endOfMonth();
            if ($monthEndsAt->isBefore($yearStartsAt) || $monthStartsAt->isAfter($yearEndsAt)) {
                throw ValidationException::withMessages(['attendance_month' => __('O mês selecionado está fora da duração deste ano letivo.')]);
            }

            return ['type' => $type, 'label' => __('Mensal: ').Str::ucfirst($monthStartsAt->locale('pt_BR')->translatedFormat('F \d\e Y')),
                'filename' => 'mes-'.$data['attendance_month'], 'starts_at' => $monthStartsAt->isAfter($yearStartsAt) ? $monthStartsAt : $yearStartsAt,
                'ends_at' => $monthEndsAt->isBefore($yearEndsAt) ? $monthEndsAt : $yearEndsAt, 'period' => null];
        }

        return ['type' => 'annual', 'label' => __('Ano letivo completo'), 'filename' => 'anual',
            'starts_at' => $yearStartsAt, 'ends_at' => $yearEndsAt, 'period' => null];
    }

    private function complianceMessage(Request $request, School $school, Collection $enrollments): ?string
    {
        if ($message = OfficialDocumentCompliance::schoolMessage($school)) {
            return $message;
        }

        $incomplete = $enrollments->filter(
            fn (StudentEnrollment $enrollment): bool => $enrollment->student
                && OfficialDocumentCompliance::studentMessage(
                    $enrollment->student,
                    $request->boolean('confirm_missing_student_cpf')
                ) !== null
        )->values();

        if ($incomplete->isEmpty()) {
            return null;
        }

        $names = $incomplete
            ->take(4)
            ->map(fn (StudentEnrollment $enrollment): string => $enrollment->student?->full_name ?? __('Estudante sem nome'))
            ->join(', ');
        $remaining = $incomplete->count() - 4;

        return __('Emissão bloqueada: ')
            .$incomplete->count()
            .' matrícula(s) ativa(s) possuem cadastro pessoal incompleto. Revise: '
            .$names
            .($remaining > 0 ? ' e mais '.$remaining.'.' : '.');
    }

    private function conceptsMessage(School $school, mixed $date, string $scoreView): ?string
    {
        if ($scoreView !== 'conceitos' || $school->conceptsForDate($date)->isNotEmpty()) {
            return null;
        }

        return __('Emissão bloqueada: cadastre uma tabela de conceitos vigente para a escola ou escolha notas numéricas.');
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $reports
     * @return Collection<int, array{id: int, component: CurriculumComponent, course: AcademicCourse, formation: string, area: string, name: string}>
     */
    private function mirrorComponents(Collection $reports): Collection
    {
        $components = $reports
            ->flatMap(function (array $report): Collection {
                return $report['annualComponents']
                    ->map(function (array $summary) use ($report): ?array {
                        $component = $summary['component'];
                        $course = $component->course ?? $report['courses']->first();

                        if (! $course) {
                            return null;
                        }

                        return [
                            'id' => $component->id,
                            'component' => $component,
                            'course' => $course,
                            'formation' => CurriculumCatalog::formationLabelForComponent($component),
                            'area' => $component->area?->name ?? 'Área não definida',
                            'name' => $component->name,
                        ];
                    })
                    ->filter();
            })
            ->unique('id')
            ->values();

        $nameCounts = $components
            ->countBy(fn (array $item): string => mb_strtolower(Str::ascii($item['name']), 'UTF-8'));

        return $components
            ->map(function (array $item) use ($nameCounts): array {
                $key = mb_strtolower(Str::ascii($item['name']), 'UTF-8');

                if (($nameCounts[$key] ?? 0) > 1) {
                    $item['name'] .= ' ('.$item['course']->name.')';
                }

                return $item;
            })
            ->sort(function (array $first, array $second): int {
                $formation = CurriculumCatalog::formationOrder($first['formation'])
                    <=> CurriculumCatalog::formationOrder($second['formation']);

                if ($formation !== 0) {
                    return $formation;
                }

                $area = strnatcasecmp(Str::ascii($first['area']), Str::ascii($second['area']));

                return $area !== 0
                    ? $area
                    : strnatcasecmp(Str::ascii($first['name']), Str::ascii($second['name']));
            })
            ->values();
    }

    private function blocked(string $message): RedirectResponse
    {
        return redirect()->route('document-issuance.index')->with('status', $message);
    }

    private function issuedDocument(
        Request $request,
        SchoolClass $class,
        string $type,
        string $title,
        int $rowsCount,
        string $scoreView,
    ): IssuedDocument {
        return IssuedDocument::query()->create([
            'uuid' => (string) Str::uuid(),
            'verification_code' => $this->verificationCode(),
            'type' => $type,
            'person_id' => $request->user()->person_id,
            'school_id' => $class->academicYear->school_id,
            'issued_by_user_id' => $request->user()->id,
            'payload' => [
                'title' => $title,
                'scope_label' => AcademicContextLabel::classWithStages($class->name, $class->courses),
                'school_class_id' => $class->id,
                'academic_year_id' => $class->academic_year_id,
                'rows_count' => $rowsCount,
                'score_view' => $scoreView,
            ],
            'issued_at' => now(),
        ]);
    }

    private function verificationCode(): string
    {
        do {
            $code = 'BEABA-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4));
        } while (IssuedDocument::query()->where('verification_code', $code)->exists());

        return $code;
    }
}
