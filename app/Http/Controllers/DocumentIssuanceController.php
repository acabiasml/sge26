<?php

namespace App\Http\Controllers;

use App\Http\Requests\VolunteerReceiptRequest;
use App\Models\AcademicCourse;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\FreeCourseOffering;
use App\Models\Person;
use App\Models\PersonSchoolRole;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SchoolClassComponent;
use App\Models\StudentAcademicHistory;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Support\AcademicContextLabel;
use App\Support\CompletionAttestation;
use App\Support\HighSchoolCompletion;
use App\Support\OfficialDocumentCompliance;
use App\Support\PersonNameSearch;
use App\Support\TeacherAccess;
use App\Support\UnifiedStudentHistorySynchronizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Support\Uri;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DocumentIssuanceController extends Controller
{
    private const CURRENT_ENROLLMENT_DOCUMENTS = [
        'enrollment-declaration',
        'attendance-certificate',
        'enrollment-form',
    ];

    private const CURRENT_CLASS_DOCUMENTS = [
        'class-schedule',
        'class-attendance-certificates',
    ];

    private const CURRENT_DIARY_DOCUMENTS = [
        'attendance-sheet',
    ];

    /**
     * @var array<string, array<string, bool|string>>
     */
    private const DOCUMENT_TYPES = [
        'course-matrix' => [
            'group' => 'Ano letivo', 'label' => 'Matriz curricular individual',
            'description' => 'Selecione a matriz do ano letivo.', 'target' => 'course', 'icon' => 'fa-file-alt',
        ],
        'teacher-schedule' => [
            'group' => 'Horários pessoais', 'label' => 'Meu horário docente',
            'description' => 'Emite o horário docente do usuário conectado.', 'target' => 'direct', 'icon' => 'fa-file-alt',
        ],
        'student-schedule' => [
            'group' => 'Horários pessoais', 'label' => 'Meu horário de estudante',
            'description' => 'Selecione uma de suas próprias matrículas.', 'target' => 'own_enrollment', 'icon' => 'fa-file-alt',
        ],
        'compliance-report' => [
            'group' => 'Gestão', 'label' => 'Relatório de conformidade',
            'description' => 'Emite a conferência documental e acadêmica das escolas acessíveis.', 'target' => 'direct', 'icon' => 'fa-file-alt',
        ],
        'official-editor' => [
            'group' => 'Documentos personalizados', 'label' => 'Documento pelo editor',
            'description' => 'Abre o editor para redigir, reeditar ou reemitir documentos.', 'target' => 'direct', 'icon' => 'fa-file-alt',
        ],
        'listing-schools' => [
            'group' => 'Listagens', 'label' => 'Escolas — PDF ou Excel',
            'description' => 'Exporta a listagem completa dentro das suas permissões.', 'target' => 'listing', 'icon' => 'fa-file-alt',
        ],
        'listing-people' => [
            'group' => 'Listagens', 'label' => 'Pessoas — PDF ou Excel',
            'description' => 'Exporta a listagem completa dentro das suas permissões.', 'target' => 'listing', 'icon' => 'fa-file-alt',
        ],
        'listing-roles' => [
            'group' => 'Listagens', 'label' => 'Vínculos — PDF ou Excel',
            'description' => 'Exporta a listagem completa dentro das suas permissões.', 'target' => 'listing', 'icon' => 'fa-file-alt',
        ],
        'listing-audit-logs' => [
            'group' => 'Listagens', 'label' => 'Auditoria — PDF ou Excel',
            'description' => 'Exporta a listagem completa dentro das suas permissões.', 'target' => 'listing', 'icon' => 'fa-file-alt',
        ],

        'enrollment-declaration' => [
            'group' => 'Estudante',
            'label' => 'Declaração de matrícula',
            'description' => 'Comprova a matrícula ativa do estudante.',
            'target' => 'enrollment',
            'icon' => 'fa-id-card',
        ],
        'schooling-declaration' => [
            'group' => 'Estudante',
            'label' => 'Declaração de escolaridade',
            'description' => 'Comprova vínculo escolar atual ou anterior.',
            'target' => 'enrollment',
            'icon' => 'fa-school',
        ],
        'completion-attestation' => [
            'group' => 'Estudante',
            'label' => CompletionAttestation::TITLE,
            'description' => 'Atesta a conclusão do Ensino Fundamental ou Médio com base no acervo da escola.',
            'target' => 'person',
            'icon' => 'fa-award',
        ],
        'high-school-completion-certificate' => [
            'group' => 'Estudante', 'label' => 'Certificado de conclusão do Ensino Médio',
            'description' => 'Registre a conclusão no livro da modalidade com o histórico oficial assinado.',
            'target' => 'enrollment', 'icon' => 'fa-certificate',
        ],
        'attendance-certificate' => [
            'group' => 'Estudante',
            'label' => 'Atestado de frequência',
            'description' => 'Apresenta a frequência mensal, por período avaliativo ou anual, com todas as matrizes da matrícula.',
            'target' => 'enrollment',
            'icon' => 'fa-user-check',
            'attendance_scope' => true,
        ],
        'class-attendance-certificates' => [
            'group' => 'Turma e diário',
            'label' => 'Atestados de frequência da turma',
            'description' => 'Reúne em um único PDF o atestado de frequência de todas as matrículas ativas da turma.',
            'target' => 'class',
            'icon' => 'fa-user-check',
            'attendance_scope' => true,
        ],
        'transfer-certificate' => [
            'group' => 'Estudante',
            'label' => 'Atestado de transferência',
            'description' => 'Pode ser emitido antes ou depois da transferência, sem alterar a matrícula.',
            'target' => 'enrollment',
            'icon' => 'fa-exchange-alt',
        ],
        'enrollment-form' => [
            'group' => 'Estudante',
            'label' => 'Ficha de matrícula',
            'description' => 'Reúne dados da matrícula, do estudante e responsáveis.',
            'target' => 'enrollment',
            'icon' => 'fa-file-signature',
        ],
        'report-card' => [
            'group' => 'Estudante',
            'label' => 'Boletim escolar',
            'description' => 'Resultados, frequência e comportamento por período.',
            'target' => 'enrollment',
            'icon' => 'fa-chart-line',
            'score_view' => true,
        ],
        'student-progress' => [
            'group' => 'Estudante',
            'label' => 'Situação de notas e frequência',
            'description' => 'Mostra pontos ainda necessários por componente e margem estimada de faltas em horas.',
            'target' => 'enrollment',
            'icon' => 'fa-chart-bar',
        ],
        'socioeconomic-form' => [
            'group' => 'Estudante',
            'label' => 'Ficha socioeconômica',
            'description' => 'Dados socioeconômicos, termo de benefícios, matrículas e assinaturas do estudante.',
            'target' => 'enrollment',
            'icon' => 'fa-hand-holding-heart',
        ],
        'individual-record' => [
            'group' => 'Estudante',
            'label' => 'Ficha individual',
            'description' => 'Documento acadêmico individual completo.',
            'target' => 'enrollment',
            'icon' => 'fa-file-alt',
            'score_view' => true,
        ],
        'free-course-certificate' => [
            'group' => 'Estudante', 'label' => 'Emissão de Certificado de Curso Livre',
            'description' => 'Selecione a turma do curso livre. Emita para uma pessoa ou para vários concluintes.', 'target' => 'free_offering', 'icon' => 'fa-certificate',
        ],
        'technical-intermediate-certificate' => [
            'group' => 'Estudante', 'label' => 'Emissão de Certificado de Qualificação Profissional Técnica',
            'description' => 'Registre a qualificação profissional após a conclusão de módulo com terminalidade prevista no plano de curso.', 'target' => 'technical_enrollment', 'icon' => 'fa-award',
        ],
        'technical-course-diploma' => [
            'group' => 'Estudante', 'label' => 'Emissão de Diploma de Técnico de Nível Médio',
            'description' => 'Prepare o diploma. Antes da conclusão, será identificado como AINDA NÃO FINALIZADO.', 'target' => 'technical_enrollment', 'icon' => 'fa-graduation-cap',
        ],
        'academic-history' => [
            'group' => 'Estudante',
            'label' => 'Histórico escolar',
            'description' => 'Localize estudantes atuais ou antigos para conferir e emitir seus históricos.',
            'target' => 'history',
            'icon' => 'fa-history',
        ],
        'technical-class-credentials' => [
            'group' => 'Turma e diário',
            'label' => 'Históricos e diplomas por turma',
            'description' => 'Escolha uma turma técnica para conferir pendências, registrar históricos e imprimir diplomas.',
            'target' => 'class',
            'icon' => 'fa-graduation-cap',
        ],
        'class-schedule' => [
            'group' => 'Turma e diário',
            'label' => 'Horário da turma',
            'description' => 'Imprime o horário vigente ou cadastrado para a turma.',
            'target' => 'class',
            'icon' => 'fa-calendar-week',
        ],
        'class-tracking-sheet' => [
            'group' => 'Turma e diário',
            'label' => 'Ficha de Acompanhamento da Turma',
            'description' => 'Lista os estudantes da turma por componente curricular, com seis colunas em branco para anotações.',
            'target' => 'class',
            'icon' => 'fa-clipboard-list',
        ],
        'class-student-contacts' => [
            'group' => 'Turma e diário',
            'label' => 'Estudantes e responsáveis da turma',
            'description' => 'Lista os estudantes com matrícula ativa, nascimento, idade, CPF, filiação e telefones dos responsáveis.',
            'target' => 'class',
            'icon' => 'fa-address-book',
        ],
        'class-report-cards' => [
            'group' => 'Turma e diário',
            'label' => 'Boletins da turma',
            'description' => 'Reúne em um único PDF o boletim de todas as matrículas ativas da turma.',
            'target' => 'class',
            'icon' => 'fa-file-pdf',
            'score_view' => true,
        ],
        'class-approval-overview' => [
            'group' => 'Turma e diário',
            'label' => 'Panorama de aprovação da turma',
            'description' => 'Pontuação acumulada e pontos que faltam para a aprovação em cada componente.',
            'target' => 'class',
            'icon' => 'fa-chart-line',
        ],
        'class-grade-mirror' => [
            'group' => 'Turma e diário',
            'label' => 'Espelho de notas da turma',
            'description' => 'Apresenta estudantes e resultados por período, com notas numéricas ou conceitos.',
            'target' => 'class',
            'icon' => 'fa-table',
            'score_view' => true,
        ],
        'class-final-results' => [
            'group' => 'Turma e diário',
            'label' => 'Ata de resultados finais da turma',
            'description' => 'Relação dos resultados finais das matrículas da turma.',
            'target' => 'class',
            'icon' => 'fa-poll',
        ],
        'teacher-diary' => [
            'group' => 'Turma e diário',
            'label' => 'Diário de classe',
            'description' => 'Diário consolidado de um componente curricular.',
            'target' => 'diary',
            'icon' => 'fa-book',
            'score_view' => true,
        ],
        'attendance-sheet' => [
            'group' => 'Turma e diário',
            'label' => 'Lista de chamada mensal',
            'description' => 'Folha mensal para chamada manual por componente.',
            'target' => 'diary',
            'icon' => 'fa-clipboard-list',
            'month' => true,
        ],
        'academic-calendar' => [
            'group' => 'Ano letivo',
            'label' => 'Calendário acadêmico',
            'description' => 'Calendário anual com períodos, siglas e dias letivos.',
            'target' => 'academic_year',
            'icon' => 'fa-calendar-alt',
        ],
        'academic-matrices' => [
            'group' => 'Ano letivo',
            'label' => 'Matrizes curriculares',
            'description' => 'Matrizes agrupadas por etapa do ano letivo.',
            'target' => 'academic_year',
            'icon' => 'fa-th-list',
        ],
        'academic-year-schedules' => [
            'group' => 'Ano letivo',
            'label' => 'Horários das turmas',
            'description' => 'Reúne os horários cadastrados nas turmas do ano letivo.',
            'target' => 'academic_year',
            'icon' => 'fa-clock',
        ],
        'academic-year-final-results' => [
            'group' => 'Ano letivo',
            'label' => 'Resultados finais do ano letivo',
            'description' => 'Reúne os resultados finais de todas as turmas.',
            'target' => 'academic_year',
            'icon' => 'fa-clipboard-check',
        ],
        'attendance-report' => [
            'group' => 'Estudante',
            'label' => 'Relatório de Frequência',
            'description' => 'Lista, por escola e em ordem alfabética, a frequência e as faltas dos estudantes no período selecionado.',
            'target' => 'academic_year',
            'icon' => 'fa-user-check',
            'attendance_scope' => true,
        ],
        'volunteer-receipt' => [
            'group' => 'Recibos', 'label' => 'Recibo de atividade voluntária',
            'description' => 'Selecione a pessoa e informe período, valor e data de emissão.',
            'target' => 'person', 'icon' => 'fa-file-invoice-dollar',
        ],
        'person-record' => [
            'group' => 'Cadastros',
            'label' => 'Ficha cadastral da pessoa',
            'description' => 'Dados pessoais, contatos e vínculos cadastrados.',
            'target' => 'person',
            'icon' => 'fa-address-card',
        ],
        'school-record' => [
            'group' => 'Cadastros',
            'label' => 'Ficha cadastral da escola',
            'description' => 'Dados institucionais e vínculos da unidade escolar.',
            'target' => 'school',
            'icon' => 'fa-building',
            'admin_only' => true,
        ],
    ];

    public function index(Request $request): View
    {
        $this->authorizeAccess($request);
        $user = $request->user();
        $isTeacher = $user->currentView() === PersonSchoolRole::ROLE_TEACHER;
        $schoolIds = $user->canManagePeople() || $isTeacher ? $this->accessibleSchoolIds($user) : [];
        $teacherClasses = $isTeacher
            ? SchoolClass::query()->operational()
                ->whereHas('componentAssignments', fn (Builder $query) => $this->scopeTeacherAssignments($query, $user))
                ->get(['id', 'academic_year_id'])
            : collect();
        $academicYearIds = $isTeacher ? $teacherClasses->pluck('academic_year_id')->unique() : null;

        return view('document-issuance.index', [
            'documentTypes' => collect($this->availableTypes($user))
                ->reject(fn (array $type): bool => in_array($type['group'], ['Ano letivo', 'Gestão', 'Documentos personalizados', 'Listagens'], true))
                ->all(),
            'schools' => School::query()->whereKey($schoolIds)->orderBy('name')->get(['id', 'name']),
            'academicYears' => AcademicYear::query()
                ->whereIn('school_id', $schoolIds)
                ->when($isTeacher, fn (Builder $query) => $query->whereKey($academicYearIds))
                ->orderByDesc('reference_year')
                ->orderBy('name')
                ->get(['id', 'school_id', 'name', 'reference_year', 'starts_at', 'ends_at']),
            'academicPeriods' => AcademicPeriod::query()
                ->whereHas('academicYear', fn (Builder $query) => $query->whereIn('school_id', $schoolIds))
                ->when($isTeacher, fn (Builder $query) => $query->whereIn('academic_year_id', $academicYearIds))
                ->orderBy('academic_year_id')
                ->orderBy('position')
                ->get(['id', 'academic_year_id', 'name', 'starts_at', 'ends_at']),
            'classCount' => $isTeacher ? $teacherClasses->count() : SchoolClass::query()
                ->whereHas('academicYear', fn (Builder $query) => $query->whereIn('school_id', $schoolIds))
                ->when(! $user->isAdministrator(), fn (Builder $query) => $query->operational())
                ->count(),
        ]);
    }

    public function targets(Request $request): JsonResponse
    {
        $this->authorizeAccess($request);
        $types = $this->availableTypes($request->user());
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys($types))],
            'q' => ['nullable', 'string', 'max:100'],
            'school_id' => ['nullable', 'integer'],
            'reference_year' => ['nullable', 'integer'],
            'academic_year_id' => ['nullable', 'integer'],
            'class_id' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $schoolIds = $this->accessibleSchoolIds($request->user());
        $this->authorizeSchoolFilter($data['school_id'] ?? null, $schoolIds);
        $term = trim((string) ($data['q'] ?? ''));

        $targets = match ($types[$data['type']]['target']) {
            'course' => $this->courseTargets($request, $schoolIds, $term),
            'own_enrollment' => StudentEnrollment::query()->with('schoolClass')->where('person_id', $request->user()->person_id)->get()->map(fn ($enrollment) => ['id' => $enrollment->id, 'title' => $enrollment->schoolClass?->name ?? '-', 'subtitle' => $enrollment->enrolled_at?->format('d/m/Y'), 'enabled' => true]),
            'direct', 'listing' => collect($types[$data['type']]['target'] === 'listing' ? [1 => 'PDF', 2 => 'Excel'] : [1 => $types[$data['type']]['label']])->map(fn ($label, $id) => ['id' => $id, 'title' => __($label), 'subtitle' => __($types[$data['type']]['description']), 'enabled' => true]),
            'free_offering' => FreeCourseOffering::whereHas('freeCourse', fn ($q) => $q->whereIn('school_id', $schoolIds)
                ->when($request->filled('school_id'), fn ($q) => $q->where('school_id', $request->integer('school_id'))))
                ->where(fn ($q) => $q->where('name', 'like', '%'.$term.'%')->orWhereHas('freeCourse', fn ($c) => $c->where('name', 'like', '%'.$term.'%')))
                ->with('freeCourse.school')->orderByDesc('ends_at')->limit(40)->get()->map(fn ($o) => ['id' => $o->id, 'title' => $o->freeCourse->name.' — '.$o->name, 'subtitle' => $o->freeCourse->school->name.' · '.$o->ends_at->format('d/m/Y'), 'enabled' => true]),
            'technical_enrollment' => $this->technicalEnrollmentTargets($request, $schoolIds, $term),
            'enrollment' => $this->enrollmentTargets($request, $schoolIds, $term, $data['type']),
            'person' => $this->personTargets($request, $schoolIds, $term),
            'history' => $this->historyTargets($request, $schoolIds, $term),
            'class' => $this->classTargets($request, $schoolIds, $term, $data['type']),
            'academic_year' => $this->academicYearTargets($request, $schoolIds, $term),
            'school' => $this->schoolTargets($request, $schoolIds, $term),
            'diary' => $this->diaryTargets($request, $schoolIds, $term, $data['type']),
            default => collect(),
        };

        $hasMore = $types[$data['type']]['target'] === 'person' && $targets->count() > 40;

        return response()->json(['targets' => $targets->take(40)->values(), 'has_more' => $hasMore]);
    }

    public function issue(Request $request): RedirectResponse
    {
        $this->authorizeAccess($request);
        $types = $this->availableTypes($request->user());
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys($types))],
            'target_id' => ['required', 'integer'],
            'technical_course_id' => ['required_if:type,technical-class-credentials', 'integer', 'min:1'],
            'history_person_id' => ['nullable', 'integer', 'min:1'],
            'history_stage' => ['nullable', Rule::in([AcademicCourse::STAGE_ELEMENTARY, AcademicCourse::STAGE_HIGH_SCHOOL])],
            'score_view' => ['nullable', Rule::in(['numeros', 'conceitos'])],
            'month' => ['nullable', 'date_format:Y-m'],
            'attendance_scope' => ['nullable', Rule::in(['annual', 'period', 'month'])],
            'academic_period_id' => ['nullable', 'required_if:attendance_scope,period', 'integer'],
            'attendance_month' => ['nullable', 'required_if:attendance_scope,month', 'date_format:Y-m'],
            'federal_aid_only' => ['nullable', 'boolean'],
            'signature_mode' => ['nullable', Rule::in(['physical', 'digital'])],
            'confirm_missing_student_cpf' => ['nullable', 'boolean'],
        ]);
        if ($data['type'] === 'volunteer-receipt') {
            $data = array_merge($data, $request->validate(VolunteerReceiptRequest::rulesForReceipt()));
        }
        $schoolIds = $this->accessibleSchoolIds($request->user());

        $response = match ($types[$data['type']]['target']) {
            'course' => $this->issueCourse($data, $schoolIds),
            'own_enrollment' => redirect()->route('student-diaries.schedule-pdf', StudentEnrollment::query()->where('person_id', $request->user()->person_id)->findOrFail($data['target_id'])),
            'direct', 'listing' => $this->issueDirect($data),
            'free_offering' => $this->issueFreeCourse($data, $schoolIds),
            'technical_enrollment' => $this->issueTechnical($data, $schoolIds),
            'enrollment' => $this->issueEnrollment($data, $schoolIds),
            'person' => $this->issuePerson($data, $request->user(), $schoolIds),
            'history' => $this->issueHistory($data, $request->user(), $schoolIds),
            'class' => $this->issueClass($data, $schoolIds, $request->user()),
            'academic_year' => $this->issueAcademicYear($data, $schoolIds),
            'school' => $this->issueSchool($data, $request->user()),
            'diary' => $this->issueDiary($data, $schoolIds, $request->user()),
            default => abort(404),
        };
        if (($data['signature_mode'] ?? null) === 'digital') {
            $target = Uri::of($response->getTargetUrl());
            if (preg_match('~(?:[/-]pdf|/recibo-voluntario)/?$~', $target->path())) {
                $response->setTargetUrl((string) $target->withQuery(['signature_mode' => 'digital']));
            }
        }

        return $response;
    }

    private function issueFreeCourse(array $data, array $schoolIds): RedirectResponse
    {
        $offering = FreeCourseOffering::whereHas('freeCourse', fn ($q) => $q->whereIn('school_id', $schoolIds))->findOrFail($data['target_id']);

        return redirect()->route('free-course-certificates.prepare', $offering);
    }

    private function technicalEnrollmentTargets(Request $request, array $schoolIds, string $term): Collection
    {
        return StudentEnrollment::whereHas('schoolClass.academicYear', fn ($q) => $q->whereIn('school_id', $schoolIds))
            ->whereHas('courses', fn ($q) => $q->where('stage', 'tecnico')->whereNotNull('technical_program_id'))
            ->when($request->filled('school_id'), fn ($q) => $q->whereHas('schoolClass.academicYear', fn ($y) => $y->where('school_id', $request->integer('school_id'))))
            ->when($request->filled('academic_year_id'), fn ($q) => $q->whereHas('schoolClass', fn ($c) => $c->where('academic_year_id', $request->integer('academic_year_id'))))
            ->when($request->filled('class_id'), fn ($q) => $q->where('school_class_id', $request->integer('class_id')))
            ->when($term !== '', fn ($q) => $q->whereHas('student', fn ($p) => $p->where('full_name', 'like', '%'.$term.'%')->orWhere('cpf', 'like', '%'.$term.'%')))
            ->with('student', 'schoolClass.academicYear.school')->orderByDesc('id')->limit(40)->get()->map(fn ($e) => [
                'id' => $e->id, 'title' => $e->student->full_name,
                'subtitle' => $e->schoolClass->name.' · '.$e->schoolClass->academicYear->referenceYearsLabel().' · '.$e->schoolClass->academicYear->school->name,
                'enabled' => true, 'academic_year_id' => $e->schoolClass->academic_year_id,
            ]);
    }

    private function issueTechnical(array $data, array $schoolIds): RedirectResponse
    {
        $enrollment = StudentEnrollment::whereHas('schoolClass.academicYear', fn ($q) => $q->whereIn('school_id', $schoolIds))
            ->whereHas('courses', fn ($q) => $q->where('stage', 'tecnico')->whereNotNull('technical_program_id'))->findOrFail($data['target_id']);

        return redirect()->route('technical-credentials.prepare', ['enrollment' => $enrollment, 'kind' => $data['type'] === 'technical-course-diploma' ? 'diploma' : 'certificate']);
    }

    private function courseTargets(Request $request, array $schoolIds, string $term): Collection
    {
        return AcademicCourse::query()->with('academicYear.school')
            ->whereHas('academicYear', fn (Builder $query) => $query->whereIn('school_id', $schoolIds))
            ->when($request->filled('school_id'), fn (Builder $query) => $query->whereHas('academicYear', fn (Builder $year) => $year->where('school_id', $request->integer('school_id'))))
            ->when($request->filled('academic_year_id'), fn (Builder $query) => $query->where('academic_year_id', $request->integer('academic_year_id')))
            ->when($term !== '', fn (Builder $query) => $query->where('name', 'like', '%'.$term.'%'))
            ->orderBy('name')->limit(40)->get()->map(fn (AcademicCourse $course): array => [
                'id' => $course->id, 'title' => $course->name,
                'subtitle' => $course->academicYear->school->name.' · '.$course->academicYear->referenceYearsLabel(), 'enabled' => true,
            ]);
    }

    private function issueCourse(array $data, array $schoolIds): RedirectResponse
    {
        $course = AcademicCourse::query()->whereHas('academicYear', fn (Builder $query) => $query->whereIn('school_id', $schoolIds))->findOrFail($data['target_id']);

        return redirect()->route('academic-years.courses.matrix-pdf', [$course->academic_year_id, $course]);
    }

    private function issueDirect(array $data): RedirectResponse
    {
        if (str_starts_with($data['type'], 'listing-')) {
            abort_unless(in_array((int) $data['target_id'], [1, 2], true), 404);

            return redirect()->route((int) $data['target_id'] === 1 ? 'reports.pdf' : 'reports.excel', ['type' => substr($data['type'], 8)]);
        }
        abort_unless((int) $data['target_id'] === 1, 404);

        return redirect()->route(match ($data['type']) {
            'teacher-schedule' => 'teacher-schedules.pdf',
            'compliance-report' => 'data-quality.pdf',
            'official-editor' => 'official-documents.create',
            default => abort(404),
        });
    }

    /**
     * @return array<string, array<string, bool|string>>
     */
    private function availableTypes(User $user): array
    {
        if (! $user->canManagePeople()) {
            $allowed = [];
            $isTeacher = $user->currentView() === PersonSchoolRole::ROLE_TEACHER;
            if ($user->hasTeachingDiaries()) {
                $allowed = ['teacher-diary', 'attendance-sheet', 'teacher-schedule'];
            }
            if ($isTeacher) {
                $allowed[] = 'person-record';
            }
            if ($user->hasStudentMap()) {
                $allowed[] = 'student-schedule';
            }

            $types = collect(self::DOCUMENT_TYPES)->only($allowed)->all();
            if ($isTeacher && TeacherAccess::assignments($user)->exists()) {
                $types['class-tracking-sheet'] = self::DOCUMENT_TYPES['class-tracking-sheet'];
                $types['class-approval-overview'] = self::DOCUMENT_TYPES['class-approval-overview'];
                $types['class-approval-overview']['description'] = 'Escolha uma turma para consultar o desempenho nos componentes que você leciona.';
            }

            return $types;
        }

        return collect(self::DOCUMENT_TYPES)
            ->reject(fn (array $type): bool => ($type['admin_only'] ?? false) && ! $user->isAdministrator())
            ->all();
    }

    /**
     * @return list<int>
     */
    private function accessibleSchoolIds(User $user): array
    {
        if ($user->isAdministrator()) {
            return School::query()->pluck('id')->map(fn ($id): int => (int) $id)->all();
        }

        if (! $user->canManagePeople()) {
            $assignmentSchoolIds = SchoolClassComponent::query()->whereHas('schoolClass.academicYear')
                ->where(fn (Builder $query) => $this->scopeTeacherAssignments($query, $user))
                ->with('schoolClass.academicYear')->get()
                ->pluck('schoolClass.academicYear.school_id')->unique()->map(fn ($id) => (int) $id)->all();

            return $user->currentView() === PersonSchoolRole::ROLE_TEACHER
                ? array_values(array_unique([...$user->visibleSchoolIds(), ...$assignmentSchoolIds]))
                : $assignmentSchoolIds;
        }

        return $user->manageableSchoolIds();
    }

    private function scopeTeacherAssignments(Builder $query, User $user): void
    {
        $query->where('active', true)
            ->whereHas('schoolClass.academicYear', fn (Builder $year) => $year->whereNotNull('approved_at')->where('active', true))
            ->where(function (Builder $assignment) use ($user): void {
                $assignment->where('teacher_person_id', $user->person_id)
                    ->orWhereHas('substitutions', function (Builder $substitution) use ($user): void {
                        $substitution->where('substitute_teacher_person_id', $user->person_id)
                            ->whereDate('starts_at', '<=', now()->toDateString())
                            ->where(fn (Builder $end) => $end->whereNull('ends_at')->orWhereDate('ends_at', '>=', now()->toDateString()));
                    });
            });
    }

    private function authorizeAccess(Request $request): void
    {
        abort_unless($request->user()->person_id, 403);
    }

    /**
     * @param  list<int>  $schoolIds
     */
    private function authorizeSchoolFilter(?int $schoolId, array $schoolIds): void
    {
        if ($schoolId !== null) {
            abort_unless(in_array($schoolId, $schoolIds, true), 403);
        }
    }

    /**
     * @param  list<int>  $schoolIds
     * @return Collection<int, array<string, bool|int|string|null>>
     */
    private function enrollmentTargets(Request $request, array $schoolIds, string $term, string $type): Collection
    {
        return StudentEnrollment::query()
            ->select('student_enrollments.*')
            ->join('people', 'people.id', '=', 'student_enrollments.person_id')
            ->with([
                'student:id,full_name,social_name,cpf',
                'student.contacts:id,person_id,relationship_type,cpf',
                'schoolClass.academicYear.school:id,name',
                'schoolClass.courses:id,name,stage',
                'schoolClass:id,academic_year_id,name',
                'courses:id,name,stage,active',
            ])
            ->whereHas('schoolClass.academicYear', fn (Builder $query) => $query->whereIn('school_id', $schoolIds))
            ->when($this->requiresCurrentEnrollment($type), fn (Builder $query) => $this->scopeCurrentEnrollments($query))
            ->when($request->filled('school_id'), fn (Builder $query) => $query->whereHas('schoolClass.academicYear', fn (Builder $year) => $year->where('school_id', $request->integer('school_id'))))
            ->when($request->filled('academic_year_id'), fn (Builder $query) => $query->whereHas('schoolClass', fn (Builder $class) => $class->where('academic_year_id', $request->integer('academic_year_id'))))
            ->when($request->filled('class_id'), fn (Builder $query) => $query->where('school_class_id', $request->integer('class_id')))
            ->when($term !== '', function (Builder $query) use ($term): void {
                $query->where(function (Builder $search) use ($term): void {
                    PersonNameSearch::apply($search, $term, 'people.');
                    $search
                        ->orWhere('people.cpf', 'like', '%'.$term.'%');
                });
            })
            ->orderByDesc('student_enrollments.enrolled_at')
            ->orderByDesc('student_enrollments.id')
            ->orderBy('people.full_name')
            ->limit(40)
            ->get()
            ->map(function (StudentEnrollment $enrollment) use ($type): array {
                $year = $enrollment->schoolClass?->academicYear;
                // Current-enrollment documents were already restricted by the
                // database query above. Do not classify the same record again
                // with a second, potentially divergent, presentation rule.
                [$enabled, $reason] = $this->requiresCurrentEnrollment($type)
                    ? [true, null]
                    : $this->enrollmentAvailability($enrollment, $type);
                [$enabled, $reason] = $this->applyStudentAvailability($enrollment->student, $enabled, $reason);

                return [
                    'id' => $enrollment->id,
                    'title' => $enrollment->student?->social_name ?: $enrollment->student?->full_name ?: __('Estudante sem nome'),
                    'subtitle' => collect([
                        $year?->school?->name,
                        $year?->referenceYearsLabel(),
                        AcademicContextLabel::classWithStages($enrollment->schoolClass?->name, $enrollment->schoolClass?->courses ?? collect()),
                        __($enrollment->statusLabel()),
                    ])->filter()->join(' · '),
                    'enabled' => $enabled,
                    'reason' => $reason,
                    'academic_year_id' => $year?->id,
                    'missing_student_cpf' => OfficialDocumentCompliance::studentHasNoCpf($enrollment->student),
                ];
            });
    }

    /**
     * @return array{0: bool, 1: string|null}
     */
    private function enrollmentAvailability(StudentEnrollment $enrollment, string $type): array
    {
        if ($this->requiresCurrentEnrollment($type) && ! $this->isCurrentEnrollment($enrollment)) {
            return [false, $this->currentEnrollmentUnavailableReason($enrollment)];
        }

        if ($type === 'enrollment-declaration' && ! $enrollment->isActive()) {
            return [false, __('A matrícula precisa estar ativa.')];
        }

        if ($type === 'high-school-completion-certificate' && ! app(HighSchoolCompletion::class)->course($enrollment)) {
            return [false, __('Exige a última série do Ensino Médio aprovada em ano letivo encerrado.')];
        }

        return [true, null];
    }

    private function currentEnrollmentUnavailableReason(StudentEnrollment $enrollment): string
    {
        $enrollment->loadMissing('schoolClass.academicYear');
        $class = $enrollment->schoolClass;
        $year = $class?->academicYear;

        return match (true) {
            ! $enrollment->isActive() => __('A matrícula não está ativa.'),
            ! $class?->active => __('A turma desta matrícula está inativa.'),
            ! in_array($enrollment->final_result_status, [null, StudentEnrollment::FINAL_PENDING], true) => __('A matrícula já possui resultado final. Use os documentos acadêmicos de arquivo.'),
            ! $year?->active || $year?->isClosed() => __('O ano letivo está encerrado. Use ficha individual ou histórico escolar.'),
            default => __('Esta matrícula não está disponível para este documento.'),
        };
    }

    private function requiresCurrentEnrollment(string $type): bool
    {
        return in_array($type, self::CURRENT_ENROLLMENT_DOCUMENTS, true);
    }

    private function requiresCurrentClass(string $type): bool
    {
        return in_array($type, self::CURRENT_CLASS_DOCUMENTS, true);
    }

    private function requiresCurrentDiary(string $type): bool
    {
        return in_array($type, self::CURRENT_DIARY_DOCUMENTS, true);
    }

    private function scopeCurrentEnrollments(Builder $query): Builder
    {
        return $query
            ->where('student_enrollments.status', StudentEnrollment::STATUS_ENROLLED)
            ->where(function (Builder $enrollment): void {
                $enrollment
                    ->whereNull('student_enrollments.final_result_status')
                    ->orWhere('student_enrollments.final_result_status', StudentEnrollment::FINAL_PENDING);
            })
            ->whereHas('schoolClass', function (Builder $class): void {
                $class
                    ->where('school_classes.active', true)
                    ->where(function (Builder $context): void {
                        $context
                            ->whereHas('academicYear', fn (Builder $year) => $this->scopeOpenAcademicYear($year))
                            ->orWhereHas('courses', function (Builder $course): void {
                                $course
                                    ->where('academic_courses.stage', AcademicCourse::STAGE_TECHNICAL)
                                    ->where('academic_courses.active', true);
                            });
                    });
            });
    }

    private function scopeCurrentClasses(Builder $query): Builder
    {
        return $query->operational();
    }

    private function scopeOpenAcademicYear(Builder $query): Builder
    {
        return $query
            ->where('academic_years.active', true)
            ->whereNull('academic_years.closed_at');
    }

    private function isCurrentEnrollment(StudentEnrollment $enrollment): bool
    {
        $enrollment->loadMissing('schoolClass.academicYear', 'courses');

        if (! $enrollment->isActive() || ! $enrollment->schoolClass?->active) {
            return false;
        }

        if (! in_array($enrollment->final_result_status, [null, StudentEnrollment::FINAL_PENDING], true)) {
            return false;
        }

        $year = $enrollment->schoolClass->academicYear;
        $openYear = $year && $year->active && ! $year->isClosed();
        $ongoingTechnicalCourse = $enrollment->courses->contains(
            fn (AcademicCourse $course): bool => $course->active && $course->stage === AcademicCourse::STAGE_TECHNICAL
        );

        return $openYear || $ongoingTechnicalCourse;
    }

    private function isCurrentClass(SchoolClass $class): bool
    {
        return $class->isOperational();
    }

    /**
     * @param  list<int>  $schoolIds
     * @return Collection<int, array<string, bool|int|string|null>>
     */
    private function personTargets(Request $request, array $schoolIds, string $term): Collection
    {
        $user = $request->user();
        $completion = $request->query('type') === 'completion-attestation';
        $people = $completion ? CompletionAttestation::people($user) : Person::query();

        return $people
            ->with('schoolRoles')
            ->when($user->currentView() === PersonSchoolRole::ROLE_TEACHER,
                fn (Builder $query) => $query->whereKey($user->person_id))
            ->when(! $completion && ! $user->isAdministrator() && $user->currentView() !== PersonSchoolRole::ROLE_TEACHER,
                fn (Builder $query) => $query->whereHas('schoolRoles', fn (Builder $roles) => $roles->whereIn('school_id', $schoolIds)))
            ->when($request->filled('school_id'), fn (Builder $query) => $query->whereHas('schoolRoles', fn (Builder $roles) => $roles->where('school_id', $request->integer('school_id'))))
            ->when($term !== '', function (Builder $query) use ($term): void {
                $query->where(function (Builder $search) use ($term): void {
                    PersonNameSearch::apply($search, $term);
                    $search
                        ->orWhere('institutional_email', 'like', '%'.$term.'%')
                        ->orWhere('cpf', 'like', '%'.$term.'%');
                });
            })
            ->orderBy('full_name')
            ->offset(($request->integer('page', 1) - 1) * 40)
            ->limit(41)
            ->get(['id', 'full_name', 'social_name', 'institutional_email', 'active'])
            ->map(function (Person $person) use ($request, $schoolIds): array {
                $schoolIdsForPerson = $person->schoolRoles->pluck('school_id')
                    ->filter(fn ($id): bool => $id !== null && in_array((int) $id, $schoolIds, true))
                    ->map(fn ($id): int => (int) $id)->unique()->values()->all();
                $canIssueReceipt = $request->query('type') !== 'volunteer-receipt' || $schoolIdsForPerson !== [];

                return [
                    'id' => $person->id,
                    'title' => $person->social_name ?: $person->full_name,
                    'subtitle' => collect([$person->institutional_email, $person->hasActiveRoleForDate() ? __('Com vínculo ativo') : __('Sem vínculo ativo')])->filter()->join(' · '),
                    'enabled' => $canIssueReceipt,
                    'reason' => $canIssueReceipt ? null : __('Pessoa sem vínculo com uma escola acessível para o recibo.'),
                    'school_ids' => $schoolIdsForPerson,
                ];
            });
    }

    /**
     * @param  list<int>  $schoolIds
     * @return Collection<int, array<string, bool|int|string|null>>
     */
    private function historyTargets(Request $request, array $schoolIds, string $term): Collection
    {
        $histories = StudentAcademicHistory::query()
            ->forIssuance()
            ->select('student_academic_histories.*')
            ->join('people', 'people.id', '=', 'student_academic_histories.person_id')
            ->with(['student:id,full_name,social_name,cpf', 'student.contacts:id,person_id,relationship_type,cpf', 'school:id,name'])
            ->whereIn('school_id', $schoolIds)
            ->when($request->filled('school_id'), fn (Builder $query) => $query->where('school_id', $request->integer('school_id')))
            ->when($term !== '', function (Builder $query) use ($term): void {
                $query->where(function (Builder $search) use ($term): void {
                    PersonNameSearch::apply($search, $term, 'people.');
                    $search
                        ->orWhere('student_academic_histories.title', 'like', '%'.$term.'%')
                        ->orWhere('student_academic_histories.stage', 'like', '%'.$term.'%');
                });
            })
            ->orderBy('people.full_name')
            ->limit(40)
            ->get()
            ->map(function (StudentAcademicHistory $history): array {
                return [
                    'id' => $history->id,
                    'title' => $history->student?->social_name ?: $history->student?->full_name ?: __('Estudante sem nome'),
                    'subtitle' => collect([$history->title, $history->stage, $history->school?->name])->filter()->join(' · '),
                    'enabled' => true,
                    'reason' => null,
                    'missing_student_cpf' => OfficialDocumentCompliance::studentHasNoCpf($history->student),
                ];
            });

        // Cada etapa cursada precisa continuar disponível, mesmo que somente
        // o histórico de outra etapa tenha sido preparado anteriormente.
        $archiveSchoolIds = $request->filled('school_id') ? [$request->integer('school_id')] : $schoolIds;
        $students = Person::query()
            ->where(function (Builder $query) use ($archiveSchoolIds): void {
                $query->whereHas('studentEnrollments.schoolClass.academicYear', fn (Builder $year) => $year->whereIn('school_id', $archiveSchoolIds))
                    ->orWhereHas('academicHistories', fn (Builder $history) => $history->whereIn('school_id', $archiveSchoolIds)
                        ->where('active', true)->whereHas('years'));
            })
            ->with([
                'contacts:id,person_id,relationship_type,cpf',
                'academicHistories' => fn ($query) => $query->forIssuance()->whereIn('school_id', $archiveSchoolIds),
                'studentEnrollments' => fn ($query) => $query
                    ->whereHas('schoolClass.academicYear', fn ($year) => $year->whereIn('school_id', $archiveSchoolIds))
                    ->with(['courses', 'schoolClass.academicYear.school'])->orderByDesc('enrolled_at')->orderByDesc('id'),
            ])
            ->when($term !== '', fn (Builder $query) => PersonNameSearch::apply($query, $term))
            ->orderBy('full_name')->limit(40)->get(['id', 'full_name', 'social_name', 'cpf'])
            ->flatMap(function (Person $person): Collection {
                $availableStages = $person->academicHistories->pluck('education_stage');
                $stages = $person->studentEnrollments->flatMap->courses->pluck('stage')->unique()
                    ->intersect([AcademicCourse::STAGE_ELEMENTARY, AcademicCourse::STAGE_HIGH_SCHOOL])
                    ->diff($availableStages);
                $base = [
                    'id' => $person->id, 'history_person_id' => $person->id,
                    'title' => $person->social_name ?: $person->full_name,
                    'enabled' => true, 'reason' => null,
                    'missing_student_cpf' => OfficialDocumentCompliance::studentHasNoCpf($person),
                ];

                if ($stages->isNotEmpty()) {
                    return $stages->map(fn (string $stage): array => $base + [
                        'history_stage' => $stage,
                        'subtitle' => __('Histórico Escolar').' · '.AcademicCourse::STAGE_LABELS[$stage],
                    ]);
                }

                return $person->academicHistories->isEmpty()
                    ? collect([$base + ['subtitle' => __('Registros escolares · Preparar e conferir o histórico')]])
                    : collect();
            });

        return $histories->concat($students)->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)->take(40)->values();
    }

    /** @param list<int> $schoolIds */
    private function technicalClasses(array $schoolIds): Builder
    {
        // Uma turma pode ter mais de uma matriz técnica, inclusive em anos já encerrados.
        return SchoolClass::query()
            ->join('academic_course_school_class as link', 'link.school_class_id', '=', 'school_classes.id')
            ->join('academic_courses as course', 'course.id', '=', 'link.academic_course_id')
            ->join('academic_years as year', 'year.id', '=', 'school_classes.academic_year_id')
            ->join('technical_programs as program', 'program.id', '=', 'course.technical_program_id')
            ->where('course.stage', AcademicCourse::STAGE_TECHNICAL)
            ->whereColumn('course.academic_year_id', 'year.id')
            ->whereColumn('program.school_id', 'year.school_id')
            ->whereIn('year.school_id', $schoolIds)
            ->select('school_classes.*', 'course.id as technical_course_id', 'course.name as course_name');
    }

    /**
     * @param  list<int>  $schoolIds
     * @return Collection<int, array<string, bool|int|string|null>>
     */
    private function classTargets(Request $request, array $schoolIds, string $term, string $type): Collection
    {
        if ($type === 'technical-class-credentials') {
            return $this->technicalClasses($schoolIds)
                ->with('academicYear.school:id,name')
                ->when($request->filled('school_id'), fn ($q) => $q->where('year.school_id', $request->integer('school_id')))
                ->when($request->filled('reference_year'), fn ($q) => $q->where('year.reference_year', $request->integer('reference_year')))
                ->when($request->filled('academic_year_id'), fn ($q) => $q->where('year.id', $request->integer('academic_year_id')))
                ->when($request->filled('class_id'), fn ($q) => $q->whereKey($request->integer('class_id')))
                ->when($term !== '', fn ($q) => $q->where(fn ($names) => $names
                    ->where('school_classes.name', 'like', '%'.$term.'%')->orWhere('course.name', 'like', '%'.$term.'%')))
                ->orderByDesc('year.reference_year')->orderBy('school_classes.name')->orderBy('course.name')
                ->limit(40)->get()->map(fn (SchoolClass $class) => [
                    'id' => $class->id, 'technical_course_id' => $class->technical_course_id,
                    'title' => $class->course_name.' · '.$class->name,
                    'subtitle' => $class->academicYear->school->name.' · '.$class->academicYear->referenceYearsLabel(),
                    'enabled' => true,
                ]);
        }

        return SchoolClass::query()
            ->with([
                'academicYear.school:id,name',
                'courses:id,name,stage,active',
                'enrollments' => fn ($query) => $query->where('status', StudentEnrollment::STATUS_ENROLLED),
                'enrollments.student:id,full_name,cpf',
                'enrollments.student.contacts:id,person_id,relationship_type,cpf',
            ])
            ->withCount(['schedules', 'enrollments'])
            ->withCount([
                'enrollments as active_enrollments_count' => fn (Builder $query) => $query->where('status', StudentEnrollment::STATUS_ENROLLED),
            ])
            ->whereHas('academicYear', fn (Builder $query) => $query->whereIn('school_id', $schoolIds))
            ->when($request->user()->currentView() === PersonSchoolRole::ROLE_TEACHER,
                fn (Builder $query) => $query->whereIn('id', TeacherAccess::classIds($request->user())))
            ->when($this->requiresCurrentClass($type) || ! $request->user()->isAdministrator(), fn (Builder $query) => $this->scopeCurrentClasses($query))
            ->when($request->filled('school_id'), fn (Builder $query) => $query->whereHas('academicYear', fn (Builder $year) => $year->where('school_id', $request->integer('school_id'))))
            ->when($request->filled('reference_year'), fn (Builder $query) => $query->whereHas('academicYear', fn (Builder $year) => $year->where('reference_year', $request->integer('reference_year'))))
            ->when($request->filled('academic_year_id'), fn (Builder $query) => $query->where('academic_year_id', $request->integer('academic_year_id')))
            ->when($request->filled('class_id'), fn (Builder $query) => $query->whereKey($request->integer('class_id')))
            ->when($term !== '', fn (Builder $query) => $query->where('name', 'like', '%'.$term.'%'))
            ->orderBy('name')
            ->limit(40)
            ->get()
            ->map(function (SchoolClass $class) use ($type): array {
                $requiresEnrollments = in_array($type, ['class-report-cards', 'class-grade-mirror', 'class-attendance-certificates'], true);
                $hasEnrollments = (int) $class->active_enrollments_count > 0;
                $requiresCurrentClass = $this->requiresCurrentClass($type);
                $isOperational = $class->isOperational();
                $isCurrentClass = ! $requiresCurrentClass || $isOperational;
                $isClosedClass = $class->academicYear?->isClosed() && ! $isOperational;
                $studentDocuments = in_array($type, ['class-report-cards', 'class-grade-mirror', 'class-final-results', 'class-attendance-certificates'], true);
                $students = $class->enrollments->map->student->filter();
                $missingIdentityCpf = $studentDocuments && $students->contains(
                    fn (Person $student): bool => OfficialDocumentCompliance::studentHasNoCpf($student)
                        && ! OfficialDocumentCompliance::hasParentCpf($student)
                );
                $missingStudentCpf = $studentDocuments && $students->contains(
                    fn (Person $student): bool => OfficialDocumentCompliance::studentHasNoCpf($student)
                );

                return [
                    'id' => $class->id,
                    'title' => AcademicContextLabel::classWithStages($class->name, $class->courses),
                    'subtitle' => collect([
                        $class->academicYear?->school?->name,
                        $class->academicYear?->referenceYearsLabel(),
                        $isOperational
                            ? (int) $class->active_enrollments_count.' '.((int) $class->active_enrollments_count === 1 ? __('matrícula ativa') : __('matrículas ativas'))
                            : (int) $class->enrollments_count.' '.((int) $class->enrollments_count === 1 ? __('matrícula registrada') : __('matrículas registradas')),
                        $isClosedClass ? __('Turma encerrada') : ($isOperational ? __('Turma ativa') : __('Turma inativa')),
                    ])->filter()->join(' · '),
                    'enabled' => (! $requiresEnrollments || $hasEnrollments) && $isCurrentClass && ! $missingIdentityCpf,
                    'reason' => match (true) {
                        $requiresCurrentClass && ! $isCurrentClass => __('Use documentos de arquivo para turmas de anos letivos encerrados.'),
                        $requiresEnrollments && ! $hasEnrollments => __('A turma não possui matrículas ativas.'),
                        $missingIdentityCpf => __('Há estudante sem CPF próprio e sem CPF cadastrado para mãe ou pai. Revise os responsáveis antes da emissão.'),
                        $missingStudentCpf => __('Há estudante sem CPF. A emissão exigirá confirmação.'),
                        default => null,
                    },
                    'missing_student_cpf' => $missingStudentCpf,
                    'academic_year_id' => $class->academic_year_id,
                ];
            });
    }

    /**
     * @param  list<int>  $schoolIds
     * @return Collection<int, array<string, bool|int|string|null>>
     */
    private function academicYearTargets(Request $request, array $schoolIds, string $term): Collection
    {
        return AcademicYear::query()
            ->with('school:id,name')
            ->whereIn('school_id', $schoolIds)
            ->when($request->filled('school_id'), fn (Builder $query) => $query->where('school_id', $request->integer('school_id')))
            ->when($request->filled('academic_year_id'), fn (Builder $query) => $query->whereKey($request->integer('academic_year_id')))
            ->when($term !== '', fn (Builder $query) => $query->where(function (Builder $search) use ($term): void {
                $search->where('name', 'like', '%'.$term.'%')->orWhere('reference_year', 'like', '%'.$term.'%');
            }))
            ->orderByDesc('reference_year')
            ->orderBy('name')
            ->limit(40)
            ->get()
            ->map(fn (AcademicYear $year): array => [
                'id' => $year->id,
                'title' => $year->referenceYearsLabel(),
                'subtitle' => collect([$year->school?->name, __('Calendário: ').$year->name, $year->active ? __('Ano letivo ativo') : __('Ano letivo inativo')])->filter()->join(' · '),
                'enabled' => true,
                'reason' => null,
                'academic_year_id' => $year->id,
            ]);
    }

    /**
     * @param  list<int>  $schoolIds
     * @return Collection<int, array<string, bool|int|string|null>>
     */
    private function schoolTargets(Request $request, array $schoolIds, string $term): Collection
    {
        return School::query()
            ->whereKey($schoolIds)
            ->when($term !== '', fn (Builder $query) => $query->where('name', 'like', '%'.$term.'%'))
            ->orderBy('name')
            ->limit(40)
            ->get(['id', 'name', 'city', 'state', 'active'])
            ->map(fn (School $school): array => [
                'id' => $school->id,
                'title' => $school->name,
                'subtitle' => collect([$school->city, $school->state, $school->active ? __('Escola ativa') : __('Escola inativa')])->filter()->join(' · '),
                'enabled' => true,
                'reason' => null,
            ]);
    }

    /**
     * @param  list<int>  $schoolIds
     * @return Collection<int, array<string, bool|int|string|null>>
     */
    private function diaryTargets(Request $request, array $schoolIds, string $term, string $type): Collection
    {
        return SchoolClassComponent::query()
            ->when(! $request->user()->canManagePeople(), fn (Builder $query) => $this->scopeTeacherAssignments($query, $request->user()))
            ->with([
                'schoolClass.academicYear.school:id,name',
                'component.course:id,name,stage,academic_year_id',
                'teacher:id,full_name',
            ])
            ->whereHas('schoolClass.academicYear', fn (Builder $query) => $query->whereIn('school_id', $schoolIds))
            ->when(! $request->user()->isAdministrator(), fn (Builder $query) => $query
                ->whereHas('schoolClass', fn (Builder $class) => $class->operational()))
            ->when($this->requiresCurrentDiary($type), function (Builder $query): void {
                $query
                    ->where('school_class_components.active', true)
                    ->whereHas('schoolClass', fn (Builder $class) => $this->scopeCurrentClasses($class));
            })
            ->when($request->filled('school_id'), fn (Builder $query) => $query->whereHas('schoolClass.academicYear', fn (Builder $year) => $year->where('school_id', $request->integer('school_id'))))
            ->when($request->filled('academic_year_id'), fn (Builder $query) => $query->whereHas('schoolClass', fn (Builder $class) => $class->where('academic_year_id', $request->integer('academic_year_id'))))
            ->when($request->filled('class_id'), fn (Builder $query) => $query->where('school_class_id', $request->integer('class_id')))
            ->when($term !== '', function (Builder $query) use ($term): void {
                $query->where(function (Builder $search) use ($term): void {
                    $search->whereHas('component', fn (Builder $component) => $component->where('name', 'like', '%'.$term.'%'))
                        ->orWhereHas('schoolClass', fn (Builder $class) => $class->where('name', 'like', '%'.$term.'%'))
                        ->orWhereHas('teacher', fn (Builder $teacher) => $teacher->where('full_name', 'like', '%'.$term.'%'));
                });
            })
            ->limit(40)
            ->get()
            ->sortBy(fn (SchoolClassComponent $assignment): string => ($assignment->schoolClass?->name ?? '').' '.($assignment->component?->name ?? ''))
            ->values()
            ->map(function (SchoolClassComponent $assignment): array {
                $year = $assignment->schoolClass?->academicYear;

                return [
                    'id' => $assignment->id,
                    'title' => ($assignment->component?->name ?? __('Componente não informado')).' · '
                        .AcademicContextLabel::classWithStages(
                            $assignment->schoolClass?->name,
                            collect([$assignment->component?->course])->filter(),
                        ),
                    'subtitle' => collect([
                        $year?->school?->name,
                        $year?->referenceYearsLabel(),
                        $assignment->component?->course?->name,
                        $assignment->teacher?->full_name ? __('Docência: ').$assignment->teacher->full_name : __('Docência não definida'),
                    ])->filter()->join(' · '),
                    'enabled' => true,
                    'reason' => null,
                ];
            });
    }

    /** @param array<string, mixed> $data @param list<int> $schoolIds */
    private function issueEnrollment(array $data, array $schoolIds): RedirectResponse
    {
        $enrollment = StudentEnrollment::query()
            ->whereKey($data['target_id'])
            ->whereHas('schoolClass.academicYear', fn (Builder $query) => $query->whereIn('school_id', $schoolIds))
            ->firstOrFail();
        $enrollment->loadMissing('schoolClass.academicYear', 'courses', 'student.contacts');
        [$enabled, $reason] = $this->enrollmentAvailability($enrollment, $data['type']);

        if (! $enabled) {
            throw ValidationException::withMessages([
                'target_id' => $reason ?? __('Este documento não está disponível para esta matrícula.'),
            ]);
        }

        $this->ensureStudentCanIssue($enrollment->student, (bool) ($data['confirm_missing_student_cpf'] ?? false));

        $route = match ($data['type']) {
            'enrollment-declaration' => 'enrollments.enrollment-declaration.pdf',
            'schooling-declaration' => 'enrollments.schooling-declaration.pdf',
            'high-school-completion-certificate' => 'enrollments.high-school-certificate.prepare',
            'attendance-certificate' => 'enrollments.attendance-certificate.pdf',
            'transfer-certificate' => 'enrollments.transfer-certificate.pdf',
            'enrollment-form' => 'enrollments.pdf',
            'report-card' => 'enrollments.report-card.pdf',
            'student-progress' => 'enrollments.progress.pdf',
            'socioeconomic-form' => 'enrollments.socioeconomic.pdf',
            'individual-record' => 'enrollments.individual-record.pdf',
            default => abort(404),
        };
        $parameters = ['enrollment' => $enrollment];
        if (! empty($data['confirm_missing_student_cpf'])) {
            $parameters['confirm_missing_student_cpf'] = 1;
        }

        if (in_array($data['type'], ['report-card', 'individual-record'], true)) {
            $parameters['notas'] = $data['score_view'] ?? 'numeros';
        }

        if ($data['type'] === 'attendance-certificate') {
            $parameters['attendance_scope'] = $data['attendance_scope'] ?? 'annual';

            if ($parameters['attendance_scope'] === 'period') {
                $parameters['academic_period_id'] = $data['academic_period_id'] ?? null;
            }

            if ($parameters['attendance_scope'] === 'month') {
                $parameters['attendance_month'] = $data['attendance_month'] ?? null;
            }
        }

        return redirect()->route($route, $parameters);
    }

    /** @param array<string, mixed> $data @param list<int> $schoolIds */
    private function issuePerson(array $data, User $user, array $schoolIds): RedirectResponse
    {
        if ($data['type'] === 'completion-attestation') {
            $person = CompletionAttestation::people($user)->findOrFail($data['target_id']);

            return redirect()->route('people.completion-attestation.create', $person);
        }

        $person = Person::query()
            ->whereKey($data['target_id'])
            ->when($user->currentView() === PersonSchoolRole::ROLE_TEACHER,
                fn (Builder $query) => $query->whereKey($user->person_id))
            ->when(! $user->isAdministrator() && $user->currentView() !== PersonSchoolRole::ROLE_TEACHER,
                fn (Builder $query) => $query->whereHas('schoolRoles', fn (Builder $roles) => $roles->whereIn('school_id', $schoolIds)))
            ->firstOrFail();

        if ($data['type'] === 'volunteer-receipt') {
            return redirect()->route('people.volunteer-receipt', array_merge(['person' => $person], array_intersect_key($data, array_flip(['receipt_school_id', 'period_start', 'period_end', 'amount', 'issued_date']))));
        }

        return redirect()->route('people.pdf', $person);
    }

    /** @param array<string, mixed> $data @param list<int> $schoolIds */
    private function issueHistory(array $data, User $user, array $schoolIds): RedirectResponse
    {
        if (! empty($data['history_person_id'])) {
            abort_unless((int) $data['target_id'] === (int) $data['history_person_id'], 404);
            $person = Person::query()->whereKey($data['history_person_id'])
                ->where(function (Builder $query) use ($schoolIds): void {
                    $query->whereHas('studentEnrollments.schoolClass.academicYear', fn (Builder $year) => $year->whereIn('school_id', $schoolIds))
                        ->orWhereHas('academicHistories', fn (Builder $history) => $history->whereIn('school_id', $schoolIds));
                })->firstOrFail();

            if (empty($data['history_stage'])) {
                return redirect()->route('student-histories.student', $person);
            }

            $enrollment = $person->studentEnrollments()
                ->whereHas('courses', fn ($query) => $query->where('stage', $data['history_stage']))
                ->whereHas('schoolClass.academicYear', fn ($query) => $query->whereIn('school_id', $schoolIds))
                ->with('schoolClass.academicYear')->orderByDesc('enrolled_at')->orderByDesc('id')->firstOrFail();
            $history = app(UnifiedStudentHistorySynchronizer::class)->synchronize(
                $person, $enrollment->schoolClass->academicYear->school_id, $user->person_id, $data['history_stage'],
            );

            return redirect()->route('people.histories.prepare-official', [
                'person' => $person, 'history' => $history,
                'confirm_missing_student_cpf' => ! empty($data['confirm_missing_student_cpf']) ? 1 : null,
                'emissao' => (string) Str::uuid(),
            ]);
        }

        $history = StudentAcademicHistory::query()
            ->forIssuance()
            ->with('student.contacts')
            ->whereKey($data['target_id'])
            ->whereIn('school_id', $schoolIds)
            ->firstOrFail();

        return redirect()->route('people.histories.prepare-official', [
            'person' => $history->student,
            'history' => $history,
            'confirm_missing_student_cpf' => ! empty($data['confirm_missing_student_cpf']) ? 1 : null,
            'emissao' => (string) Str::uuid(),
        ]);
    }

    /** @param array<string, mixed> $data @param list<int> $schoolIds */
    private function issueClass(array $data, array $schoolIds, User $user): RedirectResponse
    {
        if ($data['type'] === 'technical-class-credentials') {
            $class = $this->technicalClasses($schoolIds)->whereKey($data['target_id'])
                ->where('course.id', $data['technical_course_id'])->firstOrFail();

            return redirect()->route('technical-class.show', [$class, $class->technical_course_id]);
        }

        $class = SchoolClass::query()
            ->with(['academicYear', 'courses', 'enrollments.student.contacts'])
            ->whereKey($data['target_id'])
            ->whereHas('academicYear', fn (Builder $query) => $query->whereIn('school_id', $schoolIds))
            ->when($user->currentView() === PersonSchoolRole::ROLE_TEACHER,
                fn (Builder $query) => $query->whereIn('id', TeacherAccess::classIds($user)))
            ->firstOrFail();

        if ($this->requiresCurrentClass($data['type']) && ! $this->isCurrentClass($class)) {
            throw ValidationException::withMessages([
                'target_id' => __('Use documentos de arquivo para turmas de anos letivos encerrados.'),
            ]);
        }

        if (in_array($data['type'], ['class-report-cards', 'class-grade-mirror', 'class-attendance-certificates'], true)
            && ! $class->enrollments->contains(fn (StudentEnrollment $enrollment): bool => $enrollment->isActive())) {
            throw ValidationException::withMessages([
                'target_id' => __('A turma não possui matrículas ativas.'),
            ]);
        }

        if (in_array($data['type'], ['class-report-cards', 'class-grade-mirror', 'class-final-results', 'class-attendance-certificates'], true)) {
            foreach ($class->enrollments->where('status', StudentEnrollment::STATUS_ENROLLED) as $enrollment) {
                $this->ensureStudentCanIssue($enrollment->student, (bool) ($data['confirm_missing_student_cpf'] ?? false));
            }
        }

        $confirmation = ! empty($data['confirm_missing_student_cpf']) ? 1 : null;

        return match ($data['type']) {
            'class-tracking-sheet' => redirect()->route('classes.tracking-sheet.pdf', $class),
            'class-student-contacts' => redirect()->route('classes.student-contacts.pdf', ['class' => $class]),
            'class-schedule' => redirect()->route('academic-years.classes.schedules.pdf', [$class->academicYear, $class]),
            'class-report-cards' => redirect()->route('classes.report-cards.pdf', [
                'class' => $class,
                'notas' => $data['score_view'] ?? 'conceitos',
                'confirm_missing_student_cpf' => $confirmation,
            ]),
            'class-attendance-certificates' => redirect()->route('classes.attendance-certificates.pdf', [
                'class' => $class,
                'attendance_scope' => $data['attendance_scope'] ?? 'annual',
                'academic_period_id' => $data['academic_period_id'] ?? null,
                'attendance_month' => $data['attendance_month'] ?? null,
                'confirm_missing_student_cpf' => $confirmation,
            ]),
            'class-approval-overview' => redirect()->route('classes.approval-overview.pdf', $class),
            'class-grade-mirror' => redirect()->route('classes.grade-mirror.pdf', [
                'class' => $class,
                'notas' => $data['score_view'] ?? 'conceitos',
                'confirm_missing_student_cpf' => $confirmation,
            ]),
            'class-final-results' => redirect()->route('classes.final-results.prepare', [
                'class' => $class,
                'confirm_missing_student_cpf' => $confirmation,
            ]),
            default => abort(404),
        };
    }

    /** @param array<string, mixed> $data @param list<int> $schoolIds */
    private function issueAcademicYear(array $data, array $schoolIds): RedirectResponse
    {
        $year = AcademicYear::query()->whereKey($data['target_id'])->whereIn('school_id', $schoolIds)->firstOrFail();
        $route = match ($data['type']) {
            'academic-calendar' => 'academic-years.calendar-pdf',
            'academic-matrices' => 'academic-years.matrices-pdf',
            'academic-year-schedules' => 'academic-years.schedules-pdf',
            'academic-year-final-results' => 'academic-years.final-results.pdf',
            'attendance-report' => 'academic-years.attendance-report.pdf',
            default => abort(404),
        };
        $parameters = ['academicYear' => $year];
        if ($data['type'] === 'attendance-report') {
            $parameters['attendance_scope'] = $data['attendance_scope'] ?? 'annual';
            $parameters['academic_period_id'] = $data['academic_period_id'] ?? null;
            $parameters['attendance_month'] = $data['attendance_month'] ?? null;
            if (! empty($data['federal_aid_only'])) {
                $parameters['federal_aid_only'] = 1;
            }
        }

        return redirect()->route($route, $parameters);
    }

    /** @param array<string, mixed> $data */
    private function issueSchool(array $data, User $user): RedirectResponse
    {
        abort_unless($user->isAdministrator(), 403);

        return redirect()->route('schools.pdf', School::query()->findOrFail($data['target_id']));
    }

    /** @param array<string, mixed> $data @param list<int> $schoolIds */
    private function issueDiary(array $data, array $schoolIds, User $user): RedirectResponse
    {
        $assignment = SchoolClassComponent::query()
            ->when(! $user->canManagePeople(), fn (Builder $query) => $this->scopeTeacherAssignments($query, $user))
            ->with(['schoolClass.academicYear', 'schoolClass.courses', 'schoolClass.enrollments', 'component'])
            ->whereKey($data['target_id'])
            ->whereHas('schoolClass.academicYear', fn (Builder $query) => $query->whereIn('school_id', $schoolIds))
            ->firstOrFail();

        if ($this->requiresCurrentDiary($data['type'])
            && (! $assignment->active || ! $this->isCurrentClass($assignment->schoolClass))) {
            throw ValidationException::withMessages([
                'target_id' => __('A lista de chamada manual só fica disponível para turmas em andamento.'),
            ]);
        }

        $parameters = [
            'schoolClass' => $assignment->schoolClass,
            'component' => $assignment->component,
        ];

        if ($data['type'] === 'attendance-sheet') {
            $parameters['month'] = $data['month'] ?? now()->format('Y-m');

            return redirect()->route('teacher-diaries.attendance-sheet.pdf', $parameters);
        }

        abort_unless($data['type'] === 'teacher-diary', 404);
        $parameters['notas'] = $data['score_view'] ?? 'numeros';

        return redirect()->route('teacher-diaries.pdf', $parameters);
    }

    /** @return array{0: bool, 1: string|null} */
    private function applyStudentAvailability(?Person $student, bool $enabled, ?string $reason): array
    {
        if (! $enabled || ! $student) {
            return [$enabled, $reason];
        }

        if (OfficialDocumentCompliance::studentHasNoCpf($student)
            && ! OfficialDocumentCompliance::hasParentCpf($student)) {
            return [false, __('Cadastre o CPF da mãe ou do pai em Responsáveis e contatos antes da emissão.')];
        }

        return [true, OfficialDocumentCompliance::studentHasNoCpf($student)
            ? __('O estudante não possui CPF. A emissão exigirá confirmação.')
            : null];
    }

    private function ensureStudentCanIssue(Person $student, bool $missingCpfConfirmed): void
    {
        if ($message = OfficialDocumentCompliance::studentMessage($student, $missingCpfConfirmed)) {
            throw ValidationException::withMessages(['target_id' => $message]);
        }
    }
}
