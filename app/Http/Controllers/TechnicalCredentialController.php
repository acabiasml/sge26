<?php

namespace App\Http\Controllers;

use App\Models\AcademicCourse;
use App\Models\IssuedDocument;
use App\Models\PersonSchoolRole;
use App\Models\StudentEnrollment;
use App\Support\CredentialRegistry;
use App\Support\OfficialDocumentCompliance;
use App\Support\PdfLetterhead;
use App\Support\PdfMetadata;
use App\Support\SchoolRecordPdf;
use App\Support\SchoolSignatureStaff;
use App\Support\StudentDocumentPageLayout;
use App\Support\TechnicalCredentialEligibility;
use App\Support\TechnicalEnrollmentOffer;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TechnicalCredentialController extends Controller
{
    private const SISTEC_MINIMUM_PERIOD_FROM = '2027-02-01';

    private function context(Request $request, StudentEnrollment $enrollment): array
    {
        $enrollment->loadMissing('student', 'courses.technicalProgram', 'schoolClass.academicYear.school');
        abort_unless($request->user()->canManagePeople() && $request->user()->canManageSchool($enrollment->schoolClass->academicYear->school_id), 403);
        $courses = $enrollment->courses->where('stage', 'tecnico')->whereNotNull('technical_program_id');
        abort_if($courses->isEmpty(), 404);
        $course = $request->filled('course_id') ? $courses->firstWhere('id', $request->integer('course_id')) : $courses->first();
        abort_unless($course && $course->technicalProgram->school_id === $enrollment->schoolClass->academicYear->school_id, 404);
        $kind = $request->input('kind', 'diploma');
        abort_unless(in_array($kind, ['certificate', 'diploma'], true), 404);

        return [$course, $courses, $kind];
    }

    private function readiness(StudentEnrollment $enrollment, AcademicCourse $course): array
    {
        $student = $enrollment->student;
        $missing = $course->technicalProgram->missingDocumentFields();
        foreach (['full_name' => 'nome do estudante', 'birth_date' => 'nascimento', 'birth_city' => 'naturalidade', 'birth_state' => 'UF da naturalidade', 'nationality' => 'nacionalidade'] as $field => $label) {
            if (blank($student->{$field})) {
                $missing[] = $label;
            }
        }
        if (blank($student->mother_name) && blank($student->father_name)) {
            $missing[] = 'filiação';
        }
        foreach (['full_name' => 'nome do estudante', 'mother_name' => 'nome da mãe', 'father_name' => 'nome do pai'] as $field => $label) {
            if (filled($student->{$field}) && ! self::fullName($student->{$field})) {
                $missing[] = $label.' completo, sem abreviações';
            }
        }
        foreach (['address' => 'endereço da escola', 'city' => 'cidade da escola', 'state' => 'UF da escola', 'postal_code' => 'CEP da escola'] as $field => $label) {
            if (blank($course->academicYear->school->{$field})) {
                $missing[] = $label;
            }
        }
        if (blank($course->academicYear->school->cnpj)) {
            $missing[] = 'CNPJ da escola';
        }
        if (! app(TechnicalEnrollmentOffer::class)->resolve($enrollment, $course)) {
            $missing[] = 'forma de oferta na matrícula (concomitante/subsequente)';
        }

        return $missing;
    }

    private function moduleIssueActions(array $modules, StudentEnrollment $enrollment, AcademicCourse $course): array
    {
        return collect($modules)->mapWithKeys(fn (array $module) => [
            $module['key'] => collect($module['issues'])->map(fn (string $issue) => $this->moduleIssueAction($issue, $enrollment, $course))->all(),
        ])->all();
    }

    private function moduleIssueAction(string $issue, StudentEnrollment $enrollment, AcademicCourse $course): ?array
    {
        $normalized = mb_strtolower($issue);
        $component = $course->components->first(fn ($item) => str_starts_with($issue, $item->name.':'));

        if (str_contains($normalized, 'notas ainda incompletas') || str_contains($normalized, 'média inferior a seis')) {
            return $component ? [
                'url' => route('teacher-diaries.show', [$enrollment->schoolClass, $component, 'period' => $component->starts_period_id]),
                'label' => 'Corrigir notas',
            ] : null;
        }

        if (str_contains($normalized, 'frequência insuficiente ou não registrada')) {
            return $component ? [
                'url' => route('teacher-diaries.attendance', [$enrollment->schoolClass, $component, 'period' => $component->starts_period_id]),
                'label' => 'Corrigir frequência',
            ] : null;
        }

        if (str_contains($normalized, 'componente não vinculado à matriz')
            || str_contains($normalized, 'carga da matriz diverge')
            || str_contains($normalized, 'período de realização não cadastrado')) {
            return [
                'url' => route('academic-years.courses.show', [$course->academicYear, $course]),
                'label' => 'Revisar matriz do curso',
            ];
        }

        if (str_starts_with($normalized, 'o módulo ainda não terminou')) {
            return [
                'url' => route('academic-years.periods.index', $course->academicYear),
                'label' => 'Conferir períodos letivos',
            ];
        }

        if (str_contains($normalized, 'matrícula foi encerrada') || str_contains($normalized, 'matrícula cancelada')) {
            return [
                'url' => route('classes.enrollments.index', $enrollment->schoolClass),
                'label' => 'Revisar matrícula',
            ];
        }

        return null;
    }

    public function prepare(Request $request, StudentEnrollment $enrollment, TechnicalCredentialEligibility $eligibility)
    {
        [$course, $courses, $kind] = $this->context($request, $enrollment);
        $state = $eligibility->evaluate($enrollment, $course);
        $school = $enrollment->schoolClass->academicYear->school;
        $defaults = ['issued_place' => collect([$school->district, $school->city.'-'.$school->state])->filter()->join(', ')];

        return view('technical-credentials.prepare', ['enrollment' => $enrollment, 'course' => $course, 'courses' => $courses,
            'requiresBook' => true, 'school' => $school,
            'books' => app(CredentialRegistry::class)->digitalBooks($request->user(), $school, $kind)->get(),
            'kind' => $kind, 'program' => $course->technicalProgram, 'state' => $state, 'missing' => $this->readiness($enrollment, $course),
            'moduleIssueActions' => $this->moduleIssueActions($state['modules'], $enrollment, $course),
            'defaults' => $defaults, 'offerForm' => app(TechnicalEnrollmentOffer::class)->resolve($enrollment, $course),
            'recent' => IssuedDocument::where('person_id', $enrollment->person_id)->where('school_id', $school->id)
                ->whereIn('type', ['technical-intermediate-certificate', 'technical-course-diploma', 'technical-course-diploma-preview'])->with('registration')->latest('id')->limit(15)->get()]);
    }

    public function store(Request $request, StudentEnrollment $enrollment, TechnicalCredentialEligibility $eligibility)
    {
        [$course, $courses, $kind] = $this->context($request, $enrollment);
        $state = $eligibility->evaluate($enrollment, $course);
        if ($kind === 'diploma' && ! $state['final']) {
            return $this->preview($request, $enrollment, $eligibility);
        }
        $missing = $this->readiness($enrollment, $course);
        if ($missing) {
            throw ValidationException::withMessages(['document' => 'Complete os dados antes da emissão: '.implode(', ', $missing).'.']);
        }
        if ($kind === 'diploma' && blank($enrollment->student->schoolPhotoIdentification())) {
            throw ValidationException::withMessages(['student' => 'Confira a CIN ou outro documento oficial com foto na ficha do estudante antes de registrar o diploma.']);
        }
        $school = $course->academicYear->school;
        $rules = SchoolRecordPdf::registryRules($school) + [
            'sistec_code' => ['required', 'string', 'max:100', 'not_regex:/[<>\r\n]/'], 'course_id' => ['required', 'integer'], 'kind' => ['required', Rule::in(['certificate', 'diploma'])],
            'issued_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('America/Cuiaba')->toDateString()],
            'registration_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:issued_date'],
            'history_code' => ['nullable', 'string', 'max:60'],
            'history_pdf' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            'evidence_reviewed' => ['required', 'accepted'],
            'authorization_pdf' => [Rule::requiredIf($kind === 'diploma'), 'nullable', 'file', 'mimes:pdf', 'max:20480'],
            'sistec_enrolled_on' => [Rule::requiredIf($kind === 'diploma' && $request->input('issued_date') >= self::SISTEC_MINIMUM_PERIOD_FROM), 'nullable', 'date_format:Y-m-d', 'before_or_equal:issued_date'],
            'sistec_completed_on' => ['required_with:sistec_enrolled_on', 'nullable', 'date_format:Y-m-d', 'after_or_equal:sistec_enrolled_on', 'before_or_equal:issued_date'],
            'sistec_proof' => ['required', 'file', 'mimes:pdf', 'max:20480'],
            'high_school_certificate' => [Rule::requiredIf($kind === 'diploma'), 'nullable', 'file', 'mimes:pdf', 'max:20480'],
            'title_gender' => [Rule::requiredIf($kind === 'diploma'), 'nullable', Rule::in(['masculine', 'feminine'])],
            'observations' => ['nullable', 'string', 'max:500']];
        $rules['issued_place'] = ['required', 'string', 'max:150', 'not_regex:/[<>\r\n]/'];
        if ($kind === 'certificate') {
            $rules['module_key'] = ['required', Rule::in(collect($course->technicalProgram->modules)->filter(fn ($m) => filled($m['qualification'] ?? null))->pluck('key')->all())];
        }
        $data = $request->validate($rules);
        $module = $kind === 'certificate' ? ($state['modules'][$data['module_key']] ?? null) : null;
        if ($kind === 'certificate' && (! $module || ! $module['eligible'])) {
            throw ValidationException::withMessages(['module_key' => 'Certificado indisponível: '.implode(' ', $module['issues'] ?? ['Módulo não concluído.'])]);
        }
        $final = $kind === 'certificate' || $state['final'];
        $completion = $module['completed_at'] ?? $state['completed_at'];
        if ($final && ($data['issued_date'] < $completion || $data['registration_date'] < $completion)) {
            throw ValidationException::withMessages(['registration_date' => 'A emissão e o registro não podem ser anteriores à conclusão.']);
        }
        $program = $course->technicalProgram;
        $offerForm = app(TechnicalEnrollmentOffer::class)->resolve($enrollment, $course);
        $evidence = ['sistec_evidence' => $request->file('sistec_proof')->get()];
        $historyEntry = null;
        if ($message = $this->offeringAuthorizationMessage($enrollment, $course, $offerForm)) {
            throw ValidationException::withMessages(['authorization_pdf' => $message]);
        }
        if ($data['issued_date'] > $program->authorization_ends_at->toDateString()) {
            $request->validate(['continuation_proof' => ['required', 'file', 'mimes:pdf', 'max:20480']]);
            $evidence['authorized_continuation'] = $request->file('continuation_proof')->get();
        }
        if ($kind === 'diploma') {
            if (filled($data['sistec_completed_on'] ?? null) && $data['sistec_completed_on'] < $completion) {
                throw ValidationException::withMessages(['sistec_completed_on' => 'A data registrada no SISTEC precisa ser posterior ou igual à conclusão acadêmica.']);
            }
            if (($data['sistec_enrolled_on'] ?? '') >= self::SISTEC_MINIMUM_PERIOD_FROM
                && $data['sistec_completed_on'] < CarbonImmutable::parse($data['sistec_enrolled_on'])->addMonthsNoOverflow(6)->toDateString()) {
                $request->validate(['sistec_exception' => ['required', 'file', 'mimes:pdf', 'max:20480']]);
                $evidence['sistec_exception'] = $request->file('sistec_exception')->get();
            }
            foreach (['authorization_pdf' => 'authorization_act', 'high_school_certificate' => 'high_school_certificate'] as $field => $label) {
                $evidence[$label] = $request->file($field)->get();
            }
        }
        if (filled($data['history_code'] ?? null)) {
            $historyEntry = app(SchoolRecordPdf::class)->signedHistory($data['history_code'], $enrollment->person_id, $school->id, AcademicCourse::STAGE_TECHNICAL, $course->id);
            if (! ($historyEntry->snapshot['course_transcript'] ?? false)
                || (isset($historyEntry->snapshot['module_key']) && $historyEntry->snapshot['module_key'] !== ($module['key'] ?? null))) {
                throw ValidationException::withMessages(['history_code' => 'Use o histórico para certificação que abrange este módulo ou o curso completo.']);
            }
        } else {
            $request->validate(['history_pdf' => ['required', 'file', 'mimes:pdf', 'max:20480']]);
            $evidence['signed_course_history'] = $request->file('history_pdf')->get();
        }
        $staff = SchoolSignatureStaff::forSchool($school, $data['issued_date']);
        foreach (['director_name' => PersonSchoolRole::POSITION_DIRECTOR, 'secretary_name' => PersonSchoolRole::POSITION_SECRETARY] as $field => $position) {
            if (! $staff[$position] || ! self::fullName($staff[$position]->full_name)) {
                throw ValidationException::withMessages([$field => 'Cadastre o responsável ou a substituição vigente para a data da emissão.']);
            }
            $data[$field] = $staff[$position]->full_name;
        }
        if ($kind === 'diploma' && ! $school->usesPhysicalRegistry()) {
            $registrar = SchoolSignatureStaff::forSchool($school, $data['registration_date'])[PersonSchoolRole::POSITION_SECRETARY];
            if (! $registrar) {
                throw ValidationException::withMessages(['registration_date' => 'Confira a designação da secretaria na data do registro.']);
            }
            $data['registered_by'] = $registrar->full_name;
        }
        $student = $enrollment->student;
        $type = $kind === 'certificate' ? 'technical-intermediate-certificate' : 'technical-course-diploma';
        $registryKey = null;
        $rows = $module ? $module['components'] : collect($state['modules'])->flatMap(fn ($item) => $item['components'])->values()->all();
        $programData = $program->documentData();
        $programData['legal_basis'] = rtrim($programData['legal_basis'], '. ').'; '.$course->technicalCurriculumReference().'.';
        if ($kind === 'diploma') {
            $programData['graduate_title'] = preg_replace('/^Técnic[oa]\b/ui', $data['title_gender'] === 'feminine' ? 'Técnica' : 'Técnico', $programData['graduate_title']);
        }
        $payload = ['title' => $kind === 'certificate' ? 'Certificado Técnico Intermediário' : ($final ? 'Diploma de Curso Técnico' : 'Diploma de Curso Técnico — AINDA NÃO FINALIZADO'),
            'kind' => $kind, 'is_final' => $final, 'enrollment_id' => $enrollment->id, 'course_id' => $course->id,
            'program_id' => $program->id, 'program' => $programData, 'module' => $module ? collect($module)->except('issues')->all() : null,
            'components' => $rows, 'total_hours' => $module['hours'] ?? $program->totalHours(), 'completed_at' => $final ? $completion : null,
            'offer_form' => $offerForm, 'status_reasons' => $final ? [] : $state['reasons'],
            'student' => $student->only(['full_name', 'birth_date', 'nationality', 'birth_city', 'birth_state', 'mother_name', 'father_name']) + ['photo_identification' => $student->schoolPhotoIdentification()],
            'school_name' => $school->name, 'school_cnpj' => $school->cnpj,
            'history_registration_id' => $historyEntry?->id,
            'authorization_dates' => ['starts_at' => $program->authorization_starts_at?->toDateString(), 'ends_at' => $program->authorization_ends_at?->toDateString()],
            'registration' => collect($data)->except(['course_id', 'kind', 'module_key', 'registry_book_id', 'issuance_token',
                'history_code', 'history_pdf', 'authorization_pdf', 'sistec_proof', 'high_school_certificate', 'evidence_reviewed', 'title_gender'])->all()];
        $path = null;
        try {
            $emit = function (array $registration) use ($request, $enrollment, $school, $type, $payload, &$registryKey, &$path) {
                $appointedRegistrar = $payload['registration']['registered_by'] ?? null;
                $payload['registration'] = array_replace($payload['registration'], $registration);
                if ($type === 'technical-course-diploma' && ! $school->usesPhysicalRegistry()) {
                    $payload['registration']['registered_by'] = $appointedRegistrar;
                }
                if (IssuedDocument::query()->where('school_id', $school->id)->where('type', $type)
                    ->whereNull('revoked_at')->where('payload->enrollment_id', $enrollment->id)
                    ->where('payload->course_id', $payload['course_id'])
                    ->when($payload['module'], fn ($query) => $query->where('payload->module->key', $payload['module']['key']))
                    ->exists()) {
                    throw ValidationException::withMessages(['registry_number' => 'Já existe uma via emitida para esta matrícula. Consulte o original para segunda via ou correção.']);
                }
                $r = $payload['registration'];
                $keyParts = [$school->id, $payload['kind'], mb_strtolower(trim($r['registry_book'])), mb_strtolower(trim($r['registry_number']))];
                if ($school->usesPhysicalRegistry()) {
                    $keyParts[] = 'physical';
                }
                $registryKey = hash('sha256', implode('|', $keyParts));
                $document = IssuedDocument::create(['uuid' => (string) Str::uuid(), 'verification_code' => Str::upper(Str::random(12)), 'type' => $type,
                    'person_id' => $enrollment->person_id, 'school_id' => $school->id, 'issued_by_user_id' => $request->user()->id,
                    'payload' => $payload, 'registration_key' => $registryKey, 'issued_at' => now()]);
                $pdf = Pdf::loadView('reports.technical-credential', ['data' => $payload, 'document' => $document])->setPaper('a4', 'landscape');
                $response = PdfMetadata::stream($pdf, 'beaba-'.$type.'-'.$document->uuid.'.pdf', $payload['title']);
                $path = 'technical-credentials/'.$document->uuid.'.pdf';
                if (! Storage::disk('local')->put($path, $response->getContent())) {
                    throw new \RuntimeException('Não foi possível guardar o documento emitido.');
                }
                chmod(Storage::disk('local')->path($path), 0600);
                $document->update(['file_path' => $path, 'file_sha256' => hash('sha256', $response->getContent())]);

                return $document;
            };
            $saved = app(CredentialRegistry::class)->issue(isset($data['registry_book_id']) ? (int) $data['registry_book_id'] : null, $school->id, $type, $request->user(), $data['registration_date'], $data['sistec_code'] ?? null, $emit,
                $data['issuance_token'].':'.$enrollment->id.':'.$payload['course_id'].':'.($data['module_key'] ?? ''), evidence: $evidence, physical: SchoolRecordPdf::physicalReference($school, $data));

            return redirect()->route('credential-registry.entry', $saved->registration);
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            if ($e instanceof QueryException && IssuedDocument::where('registration_key', $registryKey)->whereNotNull('registration_key')->exists()) {
                throw ValidationException::withMessages(['registry_number' => 'Este número já foi usado neste livro para este tipo de documento. Use a reimpressão do documento já emitido.']);
            }
            throw $e;
        }
    }

    public function preview(Request $request, StudentEnrollment $enrollment, TechnicalCredentialEligibility $eligibility)
    {
        [$course, $courses, $kind] = $this->context($request, $enrollment);
        $state = $eligibility->evaluate($enrollment, $course);
        $module = $kind === 'certificate' ? ($state['modules'][$request->input('module_key')] ?? null) : null;
        if ($kind === 'certificate') {
            abort_unless($module && filled($module['qualification']), 422, 'Selecione o módulo da prévia.');
        }
        $school = $course->academicYear->school;
        $staff = SchoolSignatureStaff::forSchool($school);
        $rows = $module ? $module['components'] : collect($state['modules'])->flatMap(fn ($item) => $item['components'])->values()->all();
        $data = ['layout_preview' => true, 'kind' => $kind, 'is_final' => ($kind === 'certificate' ? $module['eligible'] : $state['final']),
            'program' => $course->technicalProgram->documentData(), 'module' => $module, 'components' => $rows,
            'total_hours' => $module['hours'] ?? $course->technicalProgram->totalHours(),
            'completed_at' => $module['completed_at'] ?? $state['completed_at'],
            'offer_form' => app(TechnicalEnrollmentOffer::class)->resolve($enrollment, $course) ?: 'forma de oferta pendente na matrícula',
            'student' => $enrollment->student->only(['full_name', 'birth_date', 'nationality', 'birth_city', 'birth_state', 'mother_name', 'father_name']) + ['photo_identification' => $enrollment->student->schoolPhotoIdentification()],
            'school_name' => $school->name, 'school_cnpj' => $school->cnpj,
            'preview_url' => route('technical-credentials.preview', ['enrollment' => $enrollment->id, 'course_id' => $course->id, 'kind' => $kind, 'module_key' => $module['key'] ?? null]),
            'registration' => ['registry_number' => '', 'registry_book' => '', 'registry_folio' => '', 'registered_by' => '', 'registration_date' => '', 'observations' => '',
                'secretary_name' => $staff[PersonSchoolRole::POSITION_SECRETARY]?->full_name ?: 'Nome completo a preencher',
                'director_name' => $staff[PersonSchoolRole::POSITION_DIRECTOR]?->full_name ?: 'Nome completo a preencher',
                'issued_place' => collect([$school->district, $school->city.'-'.$school->state])->filter()->join(', '), 'issued_date' => now('America/Cuiaba')->toDateString()]];
        $document = new IssuedDocument(['verification_code' => 'PREVIA-SEM-REGISTRO']);
        $pdf = Pdf::loadView('reports.technical-credential', compact('data', 'document'))->setPaper('a4', 'landscape');

        return PdfMetadata::stream($pdf, 'beaba-previa-'.$kind.'-'.$enrollment->id.'.pdf', 'Prévia para conferência — sem registro');
    }

    public function courseHistory(Request $request, StudentEnrollment $enrollment, TechnicalCredentialEligibility $eligibility, SchoolRecordPdf $records)
    {
        [$course] = $this->context($request, $enrollment);
        $program = $course->technicalProgram;
        $school = $course->academicYear->school;
        $state = $eligibility->evaluate($enrollment, $course);
        $modules = collect($state['modules']);
        $title = 'Histórico para certificação · '.$program->name;
        $type = 'student-academic-history';
        $payload = [
            'title' => $title, 'education_stage' => AcademicCourse::STAGE_TECHNICAL, 'technical_course_id' => $course->id,
            'enrollment_id' => $enrollment->id, 'student' => ['full_name' => $enrollment->student->full_name],
            'professional_profile' => $program->professional_profile, 'professional_practice' => $program->professional_practice,
        ];
        $render = function (IssuedDocument $document) use ($enrollment, $course, $modules, $title, $school) {
            $section = isset($document->payload['module_key']) ? $modules->only([$document->payload['module_key']]) : $modules;
            $pdf = app(StudentDocumentPageLayout::class)->render('reports.technical-course-history', $title, [
                'enrollment' => $enrollment, 'course' => $course, 'modules' => $section, 'title' => $title,
                'issuedDocument' => $document, 'letterhead' => PdfLetterhead::make($school, AcademicCourse::STAGE_TECHNICAL),
            ]);

            return PdfMetadata::stream($pdf, 'beaba-historico-tecnico-'.$course->id.'-'.$enrollment->id.'.pdf');
        };
        $parameters = ['enrollment' => $enrollment, 'course_id' => $course->id];
        if ($request->isMethod('get')) {
            if ($request->boolean('preview')) {
                return $render($records->draft($request->user(), $school, $type, $enrollment->person_id, $payload));
            }

            return view('credential-registry.prepare-record', [
                'school' => $school, 'title' => $title, 'context' => $enrollment->student->full_name,
                'notice' => 'Esta via acompanha o diploma ou o certificado técnico. O perfil profissional e a prática são reutilizados do cadastro do curso aprovado.',
                'operationAlertTitle' => 'Emissão do histórico técnico bloqueada',
                'action' => route('technical-credentials.history.register', $parameters),
                'preview' => route('technical-credentials.history.prepare', $parameters + ['preview' => 1]),
                'referenceUrl' => route('technical-programs.edit', $program),
                'courseDetailsMissing' => blank($program->professional_profile) || blank($program->professional_practice),
                'books' => app(CredentialRegistry::class)->digitalBooks($request->user(), $school, 'history')->get(),
                'technicalModules' => $modules->filter(fn ($module) => $module['eligible'] && filled($module['qualification'])),
            ]);
        }
        $data = $request->validate(SchoolRecordPdf::rules($school) + [
            'module_key' => ['nullable', Rule::in($modules->keys()->all())],
        ]);
        if (blank($program->professional_profile) || blank($program->professional_practice)) {
            throw ValidationException::withMessages(['document' => 'Preencha o perfil profissional e a prática ou estágio no cadastro do curso aprovado antes de registrar o histórico.']);
        }
        $module = $data['module_key'] ?? null;
        $blockers = [];
        $modulesToCheck = $module ? $modules->only([$module]) : $modules;
        foreach ($modulesToCheck as $item) {
            $issues = $item['issues'];
            if ($module && blank($item['qualification'])) {
                $issues[] = 'qualificação não cadastrada.';
            }
            if (! $item['eligible'] || ($module && blank($item['qualification']))) {
                $blockers[] = $item['name'].': '.implode(' ', array_unique($issues ?: ['módulo não concluído.']));
            }
        }
        $missing = $this->readiness($enrollment, $course);
        if ($missing !== []) {
            $blockers[] = 'Dados oficiais pendentes: '.implode(', ', array_unique($missing)).'.';
        }
        if ($blockers !== []) {
            throw ValidationException::withMessages(['document' => 'Histórico não registrado. '.implode(' ', $blockers)]);
        }
        if ($message = OfficialDocumentCompliance::historyIdentityMessage($enrollment->student)
            ?? $this->offeringAuthorizationMessage($enrollment, $course, app(TechnicalEnrollmentOffer::class)->resolve($enrollment, $course))) {
            throw ValidationException::withMessages(['document' => $message]);
        }
        $staff = $records->signers($school);
        $payload += [
            'signers' => ['director' => $staff['diretor']->full_name, 'secretary' => $staff['secretário']->full_name],
            'module_key' => $module, 'professional_profile' => $program->professional_profile,
            'professional_practice' => $program->professional_practice, 'course_transcript' => true,
        ];
        $document = $records->issue($request->user(), $school, $type, $enrollment->person_id, $payload, $data, $render);

        return redirect()->route('credential-registry.entry', $document->registration);
    }

    private function offeringAuthorizationMessage(StudentEnrollment $enrollment, AcademicCourse $course, ?string $offerForm): ?string
    {
        $program = $course->technicalProgram;
        $start = $enrollment->enrolled_at?->toDateString();
        if (! $start || ! $program->authorization_starts_at || ! $program->authorization_ends_at || blank($program->official_gazette_reference)
            || $start < $program->authorization_starts_at->toDateString() || $start > $program->authorization_ends_at->toDateString()
            || ! in_array($offerForm, $program->offer_modes ?? [], true)) {
            return 'Confira a publicação no Diário Oficial, a vigência da autorização e a forma de oferta da matrícula.';
        }
        if (! $course->technicalCurriculumReference()) {
            return 'Informe na matriz a diretriz que rege a oferta técnica.';
        }

        return OfficialDocumentCompliance::authorizationMessage($course->academicYear->school, []);
    }

    private static function fullName(string $value): bool
    {
        return count(preg_split('/\s+/u', trim($value))) >= 2 && ! str_contains($value, '.')
            && ! preg_match('/(?:^|\s)[\p{L}]\.?(?=\s|$)/u', preg_replace('/\b[eE]\b/u', 'e-e', $value));
    }

    public function pdf(Request $request, IssuedDocument $document)
    {
        return app(CredentialArchiveController::class)->pdf($request, $document);
    }
}
