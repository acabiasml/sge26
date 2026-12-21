<?php

namespace App\Support;

use App\Models\AcademicCourse;
use App\Models\IssuedDocument;
use App\Models\SchoolClass;
use App\Models\StudentEnrollment;
use Illuminate\Support\Collection;

final class TechnicalDocumentReview
{
    public function readiness(StudentEnrollment $enrollment, AcademicCourse $course): array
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

    public function offeringAuthorizationMessage(StudentEnrollment $enrollment, AcademicCourse $course, ?string $offerForm): ?string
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

    public static function fullName(string $value): bool
    {
        return count(preg_split('/\s+/u', trim($value))) >= 2 && ! str_contains($value, '.')
            && ! preg_match('/(?:^|\s)[\p{L}]\.?(?=\s|$)/u', preg_replace('/\b[eE]\b/u', 'e-e', $value));
    }

    public function documents(StudentEnrollment $enrollment, AcademicCourse $course, string $type)
    {
        $history = $type === 'student-academic-history';

        return IssuedDocument::where('school_id', $course->academicYear->school_id)
            ->where('person_id', $enrollment->person_id)->where('type', $type)->whereNull('revoked_at')
            ->where('payload->enrollment_id', $enrollment->id)
            ->where($history ? 'payload->technical_course_id' : 'payload->course_id', $course->id)
            ->when($history, fn ($q) => $q->where('payload->course_transcript', true)
                ->where('payload->education_stage', AcademicCourse::STAGE_TECHNICAL)->whereNull('payload->module_key'),
                fn ($q) => $q->where('payload->is_final', true))
            ->whereHas('registration')->with('registration')->latest('id');
    }

    public function roster(SchoolClass $class, AcademicCourse $course): Collection
    {
        abort_unless($course->stage === AcademicCourse::STAGE_TECHNICAL && $course->technicalProgram
            && $course->technicalProgram->school_id === $class->academicYear->school_id
            && $course->academic_year_id === $class->academic_year_id && $class->courses()->whereKey($course->id)->exists(), 404);

        return $class->enrollments()->whereHas('courses', fn ($q) => $q->whereKey($course->id))
            ->with(['student', 'schoolClass.academicYear.school', 'courses.technicalProgram'])->get()
            ->sortBy(fn ($e) => str($e->student->full_name)->ascii()->lower()->value())->values();
    }

    public function inspect(StudentEnrollment $enrollment, AcademicCourse $course): array
    {
        $state = app(TechnicalCredentialEligibility::class)->evaluate($enrollment, $course);
        $history = $this->documents($enrollment, $course, 'student-academic-history')->first();
        $diploma = $this->documents($enrollment, $course, 'technical-course-diploma')->first();
        $identity = OfficialDocumentCompliance::historyIdentityErrors($enrollment->student);
        if ($history) {
            // A validação automática dos documentos de identificação e do título de eleitor ocorre no histórico.
            unset($identity['school-cin-confirmed'], $identity['school_voter_registration']);
        }
        $missing = $this->readiness($enrollment, $course);
        $program = $course->technicalProgram;
        if (blank($program->professional_profile)) {
            $missing[] = 'perfil profissional do curso';
        }
        if (blank($program->professional_practice)) {
            $missing[] = 'prática profissional ou estágio';
        }
        $offer = $state['offer_form'];
        $authorization = $this->offeringAuthorizationMessage($enrollment, $course, $offer);
        $staff = SchoolSignatureStaff::forSchool($course->academicYear->school);
        $signers = [];
        foreach (['diretor' => 'direção', 'secretário' => 'secretaria'] as $role => $label) {
            if (! $staff[$role]) {
                $missing[] = 'designação da '.$label;
            } elseif (! self::fullName($staff[$role]->full_name)) {
                $signers[] = 'Nome completo, sem abreviação, da pessoa responsável pela '.$label.'.';
            }
        }
        $academic = collect($state['modules'])->filter(fn ($module) => ! $module['eligible'])
            ->mapWithKeys(fn ($module) => [$module['name'] => $module['issues']])->all();
        $signed = (bool) $history?->registration?->finalCopy();
        $ready = $enrollment->isActive() && ! $identity && ! $missing && ! $authorization && ! $academic && $state['completed_at'];

        $checklist = collect($identity)->map(fn ($message, $field) => match ($field) {
            'school-cin-confirmed' => 'CIN ou documento oficial com foto válido',
            'school_voter_registration' => 'Título de eleitor ou motivo da dispensa',
            'birth_city' => 'Município de nascimento',
            default => $message,
        })->values()->merge($missing)->reject(fn ($item) => $item === 'naturalidade' && isset($identity['birth_city']))
            ->map(fn ($item) => str_starts_with($item, 'forma de oferta') ? 'Forma de oferta da matrícula' : $item)
            ->when($authorization && $offer, fn ($items) => $items->push($authorization))->unique()->values()->all();
        $diplomaIssues = array_merge(array_diff($state['reasons'], ['Há módulos ainda não concluídos.']), $signers);
        $secondary = $state['high_school_review'] ?? null;
        if ($secondary['reason'] ?? null) {
            $diplomaIssues = array_merge([$secondary['reason']], $signers);
        }
        if (! $signed) {
            $diplomaIssues[] = $history ? 'Arquivar a via assinada.' : 'Histórico assinado pendente.';
        }

        return ['offer_form' => $offer, 'verified_at_enrollment' => $state['verified_at_enrollment'],
            'secondary' => $secondary, 'checklist' => $checklist, 'diploma_issues' => $diplomaIssues] + compact('identity', 'missing', 'authorization', 'academic', 'signers', 'history', 'signed', 'diploma')
            + ['reasons' => $state['reasons'], 'history_ready' => $ready && ! $history && ! $diploma,
                'diploma_ready' => $ready && $state['final'] && ! $signers && $signed && ! $diploma];
    }
}
