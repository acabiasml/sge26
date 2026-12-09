<?php

namespace Tests\Feature;

use App\Models\AcademicCourse;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\CalendarDay;
use App\Models\IssuedDocument;
use App\Models\Person;
use App\Models\PersonContact;
use App\Models\PersonSchoolRole;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SchoolClassComponent;
use App\Models\StudentAcademicHistory;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Support\CompletionAttestation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class DocumentIssuancePanelTest extends TestCase
{
    use RefreshDatabase;

    private int $personSequence = 0;

    public function test_management_can_attest_completion_from_the_school_archive_without_enrollment_or_result(): void
    {
        Storage::fake('local');
        $school = School::create(['name' => 'Escola do Acervo']);
        $otherSchool = School::create(['name' => 'Outra Escola']);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $teacher = $this->userWithRole(PersonSchoolRole::ROLE_TEACHER, $school->id);
        $student = Person::create(['full_name' => 'Estudante do Arquivo']);
        $otherStudent = $this->personWithRole('Estudante de outra escola', PersonSchoolRole::ROLE_STUDENT, $otherSchool->id);
        $student->academicHistories()->create([
            'school_id' => $school->id, 'title' => 'Histórico do acervo', 'stage' => 'Ensino Fundamental',
            'education_stage' => 'fundamental', 'is_unified' => true, 'active' => false,
        ]);
        $prepare = route('people.completion-attestation.create', $student);
        $submit = route('people.completion-attestation.store', $student);

        $this->actingAs($manager)->get(route('document-issuance.index', ['type' => 'completion-declaration']))
            ->assertOk()
            ->assertSee('Atestado de conclusão')
            ->assertDontSee('value="completion-declaration"', false);
        $this->getJson(route('document-issuance.targets', ['type' => 'completion-attestation', 'q' => 'Estudante']))
            ->assertOk()->assertJsonCount(1, 'targets')->assertJsonPath('targets.0.id', $student->id);
        $this->get(route('document-issuance.issue', ['type' => 'completion-attestation', 'target_id' => $student->id]))
            ->assertRedirect($prepare);
        $this->get($prepare)->assertOk()->assertSee('Ensino Fundamental')->assertSee('Ensino Médio')
            ->assertDontSee($otherSchool->name)->assertDontSee('name="confirmed"', false);
        $this->get(route('people.completion-attestation.create', $otherStudent))->assertNotFound();

        $data = [
            'school_id' => $school->id, 'stage' => 'fundamental', 'completion_year' => 2018,
            'source_reference' => 'Ata de resultados finais, folha 15', 'signature_mode' => 'physical',
        ];
        $this->post($submit, $data + ['intent' => 'preview'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertDatabaseCount('issued_documents', 0);
        $this->post($submit, array_replace($data, ['school_id' => $otherSchool->id, 'intent' => 'issue']))
            ->assertForbidden();
        $physical = $this->post($submit, $data + ['intent' => 'issue'])
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $issued = IssuedDocument::where('type', CompletionAttestation::TYPE)->sole();
        $this->assertSame('fundamental', $issued->payload['education_stage']);
        $this->assertSame(2018, $issued->payload['completion_year']);
        $this->assertSame(hash('sha256', $physical->getContent()), $issued->file_sha256);
        Storage::disk('local')->assertExists($issued->file_path);
        $this->get(route('documents.verify', $issued->verification_code))->assertOk()->assertSee('Atestado de conclusão')->assertDontSee($student->full_name);

        $digital = $this->post($submit, array_replace($data, [
            'stage' => 'medio', 'signature_mode' => 'digital', 'intent' => 'issue',
        ]));
        $digitalDocument = IssuedDocument::where('type', CompletionAttestation::TYPE)->where('payload->education_stage', 'medio')->sole();
        $digital->assertRedirect(route('document-signatures.show', $digitalDocument));
        Storage::disk('local')->assertExists($digitalDocument->file_path);
        $this->assertSame(['Direção escolar', 'Secretaria escolar'], $digitalDocument->payload['signers']);
        $this->assertDatabaseCount('credential_registrations', 0);
        $this->assertDatabaseCount('student_enrollments', 0);

        $this->actingAs($teacher)->get(route('document-issuance.index'))->assertOk()->assertDontSee('value="completion-attestation"', false);
        $this->get($prepare)->assertForbidden();
        $this->post($submit, $data + ['intent' => 'issue'])->assertForbidden();
    }

    public function test_class_tracking_sheet_opens_a_pdf_with_one_page_per_active_component(): void
    {
        $school = School::create(['name' => 'Escola da ficha', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $year = $school->academicYears()->create([
            'name' => '2026', 'reference_year' => 2026, 'active' => true, 'approved_at' => now(),
            'starts_at' => '2026-01-01', 'ends_at' => '2026-12-31',
        ]);
        $course = $year->courses()->create(['name' => 'Ensino Médio', 'stage' => 'medio']);
        $class = $year->classes()->create(['name' => 'Turma da ficha', 'active' => true]);
        $class->courses()->attach($course);
        $math = $course->components()->create(['name' => 'Matemática', 'active' => true]);
        $course->components()->create(['name' => 'Português', 'active' => true]);
        $inactive = $course->components()->create(['name' => 'Inglês', 'active' => true]);
        $class->componentAssignments()->create(['curriculum_component_id' => $math->id, 'active' => true]);
        $class->componentAssignments()->create(['curriculum_component_id' => $inactive->id, 'active' => false]);

        for ($number = 1; $number <= 35; $number++) {
            $student = $this->personWithRole('Estudante da ficha '.$number, PersonSchoolRole::ROLE_STUDENT, $school->id);
            $class->enrollments()->create([
                'person_id' => $student->id, 'enrolled_at' => '2026-02-01', 'status' => StudentEnrollment::STATUS_ENROLLED,
            ]);
        }

        $this->actingAs($manager)->get(route('document-issuance.index'))
            ->assertOk()->assertSee('Ficha de Acompanhamento da Turma');
        $this->getJson(route('document-issuance.targets', ['type' => 'class-tracking-sheet', 'q' => $class->name]))
            ->assertOk()->assertJsonPath('targets.0.id', $class->id)->assertJsonPath('targets.0.enabled', true);

        $pdfUrl = route('classes.tracking-sheet.pdf', $class);
        $issue = $this->get(route('document-issuance.issue', ['type' => 'class-tracking-sheet', 'target_id' => $class->id]))
            ->assertRedirectContains($pdfUrl.'?emissao=');
        $pdf = $this->get($issue->headers->get('Location'))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->assertHeader('CDN-Cache-Control', 'no-store');

        $this->assertSame(2, preg_match_all('~/Type\s+/Page\b~', $pdf->getContent()));

        $issued = IssuedDocument::where('type', 'class-tracking-sheet')->sole();
        $this->assertSame(35, $issued->payload['rows_count']);
        $this->get(route('documents.verify', $issued->verification_code))
            ->assertOk()->assertSee('Ficha de Acompanhamento da Turma');

        $anotherSchool = School::create(['name' => 'Outra escola', 'active' => true]);
        $this->actingAs($this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $anotherSchool->id))
            ->get($pdfUrl)->assertForbidden();
    }

    public function test_existing_elementary_history_does_not_hide_high_school_and_issuance_prepares_it_once(): void
    {
        $school = School::create(['name' => 'Escola das etapas', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $student = $this->personWithRole('Estudante das duas etapas', PersonSchoolRole::ROLE_STUDENT, $school->id);
        $elementary = $student->academicHistories()->create([
            'school_id' => $school->id, 'title' => 'Histórico Escolar - Ensino Fundamental',
            'stage' => 'Ensino Fundamental', 'education_stage' => 'fundamental', 'is_unified' => true, 'active' => true,
        ]);
        $year = $school->academicYears()->create(['name' => '2026', 'reference_year' => 2026,
            'starts_at' => '2026-02-01', 'ends_at' => '2026-12-20']);
        $course = $year->courses()->create(['name' => '1º Ano', 'stage' => 'medio']);
        $class = $year->classes()->create(['name' => '1º Ano', 'active' => true]);
        $class->courses()->attach($course);
        $enrollment = $class->enrollments()->create(['person_id' => $student->id,
            'enrolled_at' => '2026-02-01', 'status' => 'matriculado']);
        $enrollment->courses()->attach($course);
        $before = $enrollment->fresh()->getAttributes();

        $targets = $this->actingAs($manager)->getJson(route('document-issuance.targets', [
            'type' => 'academic-history', 'q' => $student->full_name,
        ]))->assertOk()->assertJsonCount(2, 'targets')->json('targets');
        $pending = collect($targets)->firstWhere('history_stage', 'medio');
        $this->assertNotNull($pending);
        $this->assertStringContainsString('Ensino Médio', $pending['subtitle']);
        $this->assertFalse($pending['missing_student_cpf']);
        $this->assertSame($student->id, $pending['history_person_id']);
        $this->assertDatabaseCount('student_academic_histories', 1);
        $issue = route('document-issuance.issue', ['type' => 'academic-history',
            'target_id' => $student->id, 'history_person_id' => $student->id, 'history_stage' => 'medio']);
        $response = $this->get($issue)->assertRedirect();
        $history = $student->academicHistories()->where('education_stage', 'medio')->sole();
        $response->assertRedirectContains(route('people.histories.prepare-official', [$student, $history]).'?emissao=');
        $this->assertSame($enrollment->id, $history->years()->sole()->student_enrollment_id);
        $this->get($issue)->assertRedirect();
        $this->assertDatabaseCount('student_academic_histories', 2);
        $this->getJson(route('document-issuance.targets', ['type' => 'academic-history', 'q' => $student->full_name]))
            ->assertOk()->assertJsonCount(2, 'targets')->assertJsonMissingPath('targets.0.history_stage')
            ->assertJsonMissingPath('targets.1.history_stage');
        $this->assertSame($before, $enrollment->fresh()->getAttributes());
        $this->assertTrue($elementary->fresh()->active);
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_pending_history_stage_requires_an_enrollment_in_a_school_managed_by_the_issuer(): void
    {
        $school = School::create(['name' => 'Escola autorizada', 'active' => true]);
        $foreign = School::create(['name' => 'Outra escola', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $student = $this->personWithRole('Estudante com vínculo externo', PersonSchoolRole::ROLE_STUDENT, $school->id);
        $student->academicHistories()->create(['school_id' => $school->id, 'title' => 'Histórico Fundamental',
            'education_stage' => 'fundamental', 'is_unified' => true, 'active' => true]);
        $year = $foreign->academicYears()->create(['name' => '2026', 'reference_year' => 2026,
            'starts_at' => '2026-02-01', 'ends_at' => '2026-12-20']);
        $course = $year->courses()->create(['name' => '1º Ano', 'stage' => 'medio']);
        $class = $year->classes()->create(['name' => '1º Ano']);
        $enrollment = $class->enrollments()->create(['person_id' => $student->id,
            'enrolled_at' => '2026-02-01', 'status' => 'matriculado']);
        $enrollment->courses()->attach($course);

        $this->actingAs($manager)->getJson(route('document-issuance.targets', [
            'type' => 'academic-history', 'q' => $student->full_name,
        ]))->assertOk()->assertJsonCount(1, 'targets')->assertJsonMissingPath('targets.0.history_stage');
        $this->get(route('document-issuance.issue', ['type' => 'academic-history', 'target_id' => $student->id,
            'history_person_id' => $student->id, 'history_stage' => 'medio']))->assertNotFound();
        $this->assertDatabaseCount('student_academic_histories', 1);
    }

    public function test_each_pdf_issuance_has_a_new_url_preserves_filters_and_cannot_be_cached(): void
    {
        $school = School::create(['name' => 'Escola', 'active' => true]);
        $this->actingAs($this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id));
        $url = route('document-issuance.issue', ['type' => 'listing-people', 'target_id' => 1]);
        $first = $this->get($url)->assertRedirect()->assertHeader('Pragma', 'no-cache')->assertHeader('CDN-Cache-Control', 'no-store');
        $second = $this->get($url)->assertRedirect();
        $this->assertNotSame($first->headers->get('Location'), $second->headers->get('Location'));
        $this->assertStringStartsWith(route('reports.pdf', 'people').'?emissao=', $first->headers->get('Location'));
        parse_str(parse_url($first->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertTrue(Str::isUuid($query['emissao']));
        $this->assertStringContainsString('no-store', $first->headers->get('Cache-Control'));
        $this->get(route('document-issuance.issue', ['type' => 'listing-people', 'target_id' => 2]))
            ->assertRedirect(route('reports.excel', 'people'));

        Storage::fake('local');
        $digital = $this->get($url.'&signature_mode=digital')->assertRedirectContains('signature_mode=digital');
        $prepared = $this->get($digital->headers->get('Location'));
        $document = IssuedDocument::sole();
        $prepared->assertRedirect(route('document-signatures.show', $document));
        Storage::disk('local')->assertExists($document->file_path);
        $this->assertDatabaseCount('credential_registrations', 0);
        $this->get(route('document-issuance.issue', ['type' => 'listing-people', 'target_id' => 2, 'signature_mode' => 'digital']))
            ->assertRedirect(route('reports.excel', 'people'));
    }

    public function test_manager_finds_former_student_without_prepared_history_or_school_role_and_can_open_the_archive(): void
    {
        $school = School::create(['name' => 'Escola do arquivo', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $student = $this->personWithRole('Joaquim do Arquivo', PersonSchoolRole::ROLE_STUDENT, $school->id);
        $student->update(['active' => false]);
        $student->schoolRoles()->delete();
        $year = AcademicYear::create(['school_id' => $school->id, 'name' => '2024', 'reference_year' => 2024,
            'starts_at' => '2024-02-01', 'ends_at' => '2024-12-20', 'closed_at' => '2025-01-01', 'active' => false]);
        $course = $year->courses()->create(['name' => '3º Ano', 'stage' => 'medio']);
        $class = $year->classes()->create(['name' => '3º Ano', 'active' => false]);
        $class->courses()->attach($course);
        $enrollment = $class->enrollments()->create(['person_id' => $student->id, 'enrolled_at' => '2024-02-01',
            'status' => 'matriculado', 'final_result_status' => 'aprovado']);
        $enrollment->courses()->attach($course);
        $before = $enrollment->fresh()->getAttributes();

        $this->actingAs($manager)->getJson(route('document-issuance.targets', ['type' => 'academic-history', 'q' => 'Joaquim']))
            ->assertOk()->assertJsonCount(1, 'targets')->assertJsonPath('targets.0.history_person_id', $student->id)
            ->assertJsonPath('targets.0.enabled', true);
        $this->assertDatabaseCount('student_academic_histories', 0);
        $this->get(route('document-issuance.issue', ['type' => 'academic-history', 'target_id' => $student->id, 'history_person_id' => $student->id]))
            ->assertRedirect(route('student-histories.student', $student));
        $this->get(route('student-histories.student', $student))->assertOk()->assertSee('Joaquim do Arquivo');
        $this->post(route('student-histories.unified', [$student, 'medio']))->assertRedirect();
        $canonical = $student->academicHistories()->where('is_unified', true)->sole();
        $this->getJson(route('document-issuance.targets', ['type' => 'academic-history', 'q' => 'Joaquim']))
            ->assertOk()->assertJsonCount(1, 'targets')->assertJsonPath('targets.0.id', $canonical->id);
        $this->get(route('document-issuance.issue', ['type' => 'academic-history', 'target_id' => $canonical->id]))
            ->assertRedirectContains(route('people.histories.prepare-official', ['person' => $student, 'history' => $canonical]).'?emissao=');
        $this->assertFalse($student->fresh()->active);
        $this->assertSame($before, $enrollment->fresh()->getAttributes());
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_manager_searches_inactive_history_owner_and_cannot_open_a_former_student_from_another_school(): void
    {
        $school = School::create(['name' => 'Escola A', 'active' => true]);
        $other = School::create(['name' => 'Escola B', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $students = [];
        foreach ([$school, $other] as $source) {
            $student = $this->personWithRole('Joaquim Arquivo '.$source->id, PersonSchoolRole::ROLE_STUDENT, $source->id);
            $student->schoolRoles()->delete();
            $student->update(['active' => false]);
            $history = $student->academicHistories()->create(['school_id' => $source->id, 'title' => 'Histórico escolar',
                'education_stage' => 'medio', 'stage' => 'Ensino Médio', 'is_unified' => true, 'active' => true]);
            $students[] = [$student, $history];
        }
        [$student, $history] = $students[0];
        [$foreign, $foreignHistory] = $students[1];
        $this->actingAs($manager)->getJson(route('document-issuance.targets', ['type' => 'academic-history', 'q' => 'Joaquim']))
            ->assertOk()->assertJsonCount(1, 'targets')->assertJsonPath('targets.0.id', $history->id);
        $this->get(route('document-issuance.issue', ['type' => 'academic-history', 'target_id' => $history->id]))->assertRedirect();
        $this->get(route('student-histories.student', $student))->assertOk();
        $this->get(route('document-issuance.issue', ['type' => 'academic-history', 'target_id' => $foreignHistory->id]))->assertNotFound();
        $this->get(route('document-issuance.issue', ['type' => 'academic-history', 'target_id' => $foreign->id, 'history_person_id' => $foreign->id]))->assertNotFound();
        $this->get(route('student-histories.student', $foreign))->assertForbidden();
    }

    public function test_history_targets_offer_only_active_unified_documents_and_preserve_legacy_years(): void
    {
        $school = School::create(['name' => 'Escola A', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $student = $this->personWithRole('Estudante do Histórico', PersonSchoolRole::ROLE_STUDENT, $school->id);
        $source = StudentAcademicHistory::create(['person_id' => $student->id, 'school_id' => $school->id,
            'title' => 'Observação.', 'stage' => 'Ensino Fundamental Anos Iniciais', 'is_unified' => false, 'active' => true]);
        $year = $source->years()->create(['label' => '1º Ano', 'grade_number' => 1, 'stage' => 'Ensino Fundamental',
            'year' => '2017', 'source' => 'external', 'workload_hours' => 800]);
        $sourceComponent = $source->components()->create(['name' => 'Matemática', 'position' => 1]);
        $record = $sourceComponent->records()->create(['student_academic_history_year_id' => $year->id, 'score_label' => '8,5', 'workload_hours' => 160]);
        $canonical = StudentAcademicHistory::create(['person_id' => $student->id, 'school_id' => $school->id,
            'title' => 'Histórico Escolar - Ensino Fundamental', 'stage' => 'Ensino Fundamental',
            'education_stage' => 'fundamental', 'is_unified' => true, 'active' => true]);
        $sourceBefore = $source->fresh()->getAttributes();
        $yearBefore = $year->fresh()->getAttributes();
        $recordBefore = $record->fresh()->getAttributes();
        StudentAcademicHistory::create(['person_id' => $student->id, 'school_id' => $school->id,
            'title' => 'Histórico antigo inativo', 'stage' => 'Ensino Fundamental Anos Finais', 'is_unified' => false, 'active' => false]);
        $inactiveStudent = $this->personWithRole('Estudante do Histórico Inativo', PersonSchoolRole::ROLE_STUDENT, $school->id);
        StudentAcademicHistory::create(['person_id' => $inactiveStudent->id, 'school_id' => $school->id,
            'title' => 'Histórico unificado desativado', 'education_stage' => 'fundamental', 'is_unified' => true, 'active' => false]);
        StudentAcademicHistory::create(['person_id' => $student->id, 'school_id' => $school->id,
            'title' => 'Etapa não identificada', 'is_unified' => true, 'active' => true]);

        $this->actingAs($manager)->getJson(route('document-issuance.targets', ['type' => 'academic-history', 'q' => 'Estudante do Histórico']))
            ->assertOk()->assertJsonCount(1, 'targets')->assertJsonPath('targets.0.id', $canonical->id)
            ->assertJsonPath('targets.0.enabled', true);
        $this->assertSame($sourceBefore, $source->fresh()->getAttributes());
        $this->assertSame($yearBefore, $year->fresh()->getAttributes());
        $this->assertSame($recordBefore, $record->fresh()->getAttributes());
        $this->get(route('document-issuance.issue', ['type' => 'academic-history', 'target_id' => $canonical->id]))
            ->assertRedirectContains(route('people.histories.prepare-official', ['person' => $student, 'history' => $canonical]).'?emissao=');
    }

    public function test_history_issuance_rejects_legacy_and_inactive_ids_and_keeps_other_stages_available(): void
    {
        $school = School::create(['name' => 'Escola A', 'active' => true]);
        $otherSchool = School::create(['name' => 'Escola B', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $student = $this->personWithRole('Estudante de Etapas', PersonSchoolRole::ROLE_STUDENT, $school->id);
        $this->actingAs($manager);
        $available = [];
        $technicalYear = AcademicYear::create(['school_id' => $school->id, 'name' => 'Técnico', 'reference_year' => 2026, 'starts_at' => '2026-02-01', 'ends_at' => '2026-12-20']);
        $technicalCourse = $technicalYear->courses()->create(['name' => 'Técnico em Móveis', 'stage' => 'tecnico']);
        $technicalClass = $technicalYear->classes()->create(['name' => 'Técnico']);
        $technicalEnrollment = $technicalClass->enrollments()->create(['person_id' => $student->id, 'status' => 'matriculado', 'enrolled_at' => '2026-02-01']);
        $technicalEnrollment->courses()->attach($technicalCourse);
        foreach (['fundamental', 'medio', 'tecnico'] as $stage) {
            $history = StudentAcademicHistory::create(['person_id' => $student->id, 'school_id' => $school->id,
                'title' => 'Histórico '.$stage, 'education_stage' => $stage, 'is_unified' => true, 'active' => true, 'technical_course_id' => $stage === 'tecnico' ? $technicalCourse->id : null]);
            $available[] = $history->id;
            $this->get(route('document-issuance.issue', ['type' => 'academic-history', 'target_id' => $history->id]))->assertRedirect();
        }
        foreach ([['is_unified' => false, 'active' => true, 'education_stage' => null], ['is_unified' => false, 'active' => false, 'education_stage' => null],
            ['is_unified' => true, 'active' => false], ['is_unified' => true, 'active' => true, 'education_stage' => null],
            ['is_unified' => true, 'active' => true, 'school_id' => $otherSchool->id]] as $attributes) {
            $targetStudent = $this->personWithRole('Estudante de Fonte Antiga', PersonSchoolRole::ROLE_STUDENT, $attributes['school_id'] ?? $school->id);
            $history = StudentAcademicHistory::create(array_merge(['person_id' => $targetStudent->id, 'school_id' => $school->id,
                'title' => 'Fonte antiga ou inacessível', 'education_stage' => 'fundamental'], $attributes));
            $this->get(route('document-issuance.issue', ['type' => 'academic-history', 'target_id' => $history->id]))->assertNotFound();
        }
        $response = $this->getJson(route('document-issuance.targets', ['type' => 'academic-history']))->assertOk()->assertJsonCount(3, 'targets');
        $this->assertEqualsCanonicalizing($available, collect($response->json('targets'))->pluck('id')->all());
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_student_can_only_issue_own_schedule_and_cannot_generate_grade_documents(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $school->id);
        $other = $this->personWithRole('Outro aluno', PersonSchoolRole::ROLE_STUDENT, $school->id);
        $year = AcademicYear::query()->create(['school_id' => $school->id, 'name' => 'Ensino', 'reference_year' => 2026, 'starts_at' => '2026-01-01', 'ends_at' => '2026-12-31']);
        $class = $year->classes()->create(['name' => 'Turma', 'active' => true]);
        $enrollments = [];
        foreach ([$student->person, $other] as $person) {
            $enrollments[] = $class->enrollments()->create(['person_id' => $person->id, 'enrolled_at' => '2026-02-01', 'status' => StudentEnrollment::STATUS_ENROLLED, 'type' => StudentEnrollment::TYPE_REGULAR]);
        }
        $this->actingAs($student)->get(route('document-issuance.index'))->assertOk()
            ->assertSee('value="student-schedule"', false)->assertDontSee('value="report-card"', false)->assertDontSee('value="academic-history"', false);
        $this->getJson(route('document-issuance.targets', ['type' => 'student-schedule']))->assertOk()->assertJsonCount(1, 'targets')->assertJsonPath('targets.0.id', $enrollments[0]->id);
        $this->get(route('document-issuance.issue', ['type' => 'student-schedule', 'target_id' => $enrollments[0]->id]))->assertRedirectContains(route('student-diaries.schedule-pdf', $enrollments[0]));
        $this->get(route('document-issuance.issue', ['type' => 'student-schedule', 'target_id' => $enrollments[1]->id]))->assertNotFound();
        foreach (['report-card', 'individual-record', 'academic-history', 'teacher-diary', 'class-grade-mirror', 'person-record', 'class-approval-overview'] as $type) {
            $this->getJson(route('document-issuance.targets', ['type' => $type]))->assertUnprocessable();
            $this->getJson(route('document-issuance.issue', ['type' => $type, 'target_id' => $enrollments[0]->id]))->assertUnprocessable();
        }
        foreach (['enrollments.report-card.pdf', 'enrollments.individual-record.pdf'] as $route) {
            $this->get(route($route, $enrollments[0]))->assertForbidden();
        }
    }

    public function test_additional_report_links_keep_working_after_sections_are_hidden(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $this->actingAs($admin);
        foreach (['schools', 'people', 'roles', 'audit-logs'] as $listing) {
            $type = 'listing-'.$listing;
            $this->get(route('document-issuance.index'))->assertDontSee('value="'.$type.'"', false);
            $this->getJson(route('document-issuance.targets', ['type' => $type]))->assertOk()->assertJsonCount(2, 'targets');
            foreach ([1 => 'pdf', 2 => 'excel'] as $id => $format) {
                $this->get(route('document-issuance.issue', ['type' => $type, 'target_id' => $id]))
                    ->assertRedirectContains(route('reports.'.$format, ['type' => $listing]));
            }
        }
        foreach (['teacher-schedule' => 'teacher-schedules.pdf', 'compliance-report' => 'data-quality.pdf', 'official-editor' => 'official-documents.create'] as $type => $route) {
            $page = $this->get(route('document-issuance.index'));
            if ($type === 'teacher-schedule') {
                $page->assertSee('value="'.$type.'"', false);
            } else {
                $page->assertDontSee('value="'.$type.'"', false);
            }
            $this->getJson(route('document-issuance.targets', ['type' => $type]))->assertOk()->assertJsonCount(1, 'targets');
            $this->get(route('document-issuance.issue', ['type' => $type, 'target_id' => 1]))->assertRedirectContains(route($route));
        }
        $this->getJson(route('document-issuance.targets', ['type' => 'student-schedule']))->assertOk()->assertJsonCount(0, 'targets');
        $this->get(route('document-issuance.issue', ['type' => 'student-schedule', 'target_id' => 999]))->assertNotFound();
        $this->get(route('document-issuance.issue', ['type' => 'listing-people', 'target_id' => 999]))->assertNotFound();
    }

    public function test_transfer_certificate_is_available_before_and_after_transfer_in_issuance_panel(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $student = $this->personWithRole('Estudante em transferência', PersonSchoolRole::ROLE_STUDENT, $school->id);
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Ano letivo 2026',
            'reference_year' => 2026,
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-31',
            'active' => true,
        ]);
        $class = $year->classes()->create(['name' => 'Turma A', 'active' => true]);
        $enrollment = $class->enrollments()->create([
            'person_id' => $student->id,
            'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);

        $this->actingAs($manager)->getJson(route('document-issuance.targets', [
            'type' => 'transfer-certificate',
        ]))->assertOk()->assertJsonPath('targets.0.id', $enrollment->id)
            ->assertJsonPath('targets.0.enabled', true);
        $this->get(route('document-issuance.issue', [
            'type' => 'transfer-certificate',
            'target_id' => $enrollment->id,
        ]))->assertRedirectContains(route('enrollments.transfer-certificate.pdf', $enrollment));
        $this->assertSame(StudentEnrollment::STATUS_ENROLLED, $enrollment->fresh()->status);

        $enrollment->update(['status' => StudentEnrollment::STATUS_TRANSFERRED, 'transferred_at' => '2026-04-01']);

        $this->getJson(route('document-issuance.targets', [
            'type' => 'transfer-certificate',
        ]))->assertOk()->assertJsonPath('targets.0.id', $enrollment->id)
            ->assertJsonPath('targets.0.enabled', true);
    }

    public function test_individual_matrix_selection_respects_managed_school(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $other = School::query()->create(['name' => 'Escola B', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $courses = [];
        foreach ([$school, $other] as $unit) {
            $year = AcademicYear::query()->create(['school_id' => $unit->id, 'name' => 'Ensino', 'reference_year' => 2026, 'starts_at' => '2026-01-01', 'ends_at' => '2026-12-31']);
            $courses[] = $year->courses()->create(['name' => 'Matriz de teste', 'stage' => 'fundamental', 'active' => true]);
        }
        $this->actingAs($manager)->getJson(route('document-issuance.targets', ['type' => 'course-matrix']))
            ->assertOk()->assertJsonCount(1, 'targets')->assertJsonPath('targets.0.id', $courses[0]->id);
        $this->get(route('document-issuance.issue', ['type' => 'course-matrix', 'target_id' => $courses[0]->id]))
            ->assertRedirectContains(route('academic-years.courses.matrix-pdf', [$courses[0]->academic_year_id, $courses[0]]));
        $this->get(route('document-issuance.issue', ['type' => 'course-matrix', 'target_id' => $courses[1]->id]))->assertNotFound();
    }

    public function test_class_search_filters_same_named_classes_by_civil_year(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $classes = [];
        foreach ([2025, 2026] as $referenceYear) {
            $year = AcademicYear::query()->create([
                'school_id' => $school->id,
                'name' => 'Ano letivo '.$referenceYear,
                'reference_year' => $referenceYear,
                'starts_at' => $referenceYear.'-01-01',
                'ends_at' => $referenceYear.'-12-31',
                'active' => true,
            ]);
            $classes[$referenceYear] = $year->classes()->create(['name' => 'Turma A', 'active' => true]);
        }

        $this->actingAs($manager)->get(route('document-issuance.index'))
            ->assertOk()
            ->assertSee('id="target-school-filter"', false)
            ->assertSee('id="target-class-filters"', false)
            ->assertSee('id="target-year-filter"', false)
            ->assertSee('Ano civil')
            ->assertSee('<option value="2025">2025</option>', false)
            ->assertSee('<option value="2026">2026</option>', false);

        $this->getJson(route('document-issuance.targets', [
            'type' => 'class-student-contacts', 'q' => 'Turma A',
        ]))->assertOk()->assertJsonCount(2, 'targets');

        $this->getJson(route('document-issuance.targets', [
            'type' => 'class-student-contacts', 'q' => 'Turma A',
            'reference_year' => 2025,
        ]))->assertOk()->assertJsonCount(1, 'targets')->assertJsonPath('targets.0.id', $classes[2025]->id);
    }

    public function test_class_search_combines_school_and_civil_year_with_access_scope(): void
    {
        $schools = [
            School::query()->create(['name' => 'Escola A', 'active' => true]),
            School::query()->create(['name' => 'Escola B', 'active' => true]),
        ];
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $schools[0]->id);
        $classes = [];
        foreach ($schools as $school) {
            foreach ([2025, 2026] as $referenceYear) {
                $year = AcademicYear::query()->create([
                    'school_id' => $school->id,
                    'name' => 'Ano letivo '.$referenceYear,
                    'reference_year' => $referenceYear,
                    'starts_at' => $referenceYear.'-01-01',
                    'ends_at' => $referenceYear.'-12-31',
                    'active' => true,
                ]);
                $classes[$school->id][$referenceYear] = $year->classes()->create(['name' => 'Turma A', 'active' => true]);
            }
        }

        $this->actingAs($administrator)->getJson(route('document-issuance.targets', [
            'type' => 'class-student-contacts', 'q' => 'Turma A',
            'school_id' => $schools[1]->id, 'reference_year' => 2026,
        ]))->assertOk()->assertJsonCount(1, 'targets')
            ->assertJsonPath('targets.0.id', $classes[$schools[1]->id][2026]->id);

        $this->actingAs($manager)->getJson(route('document-issuance.targets', [
            'type' => 'class-student-contacts', 'school_id' => $schools[1]->id,
        ]))->assertForbidden();
    }

    public function test_administration_and_management_can_open_the_document_issuance_panel(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);

        $this->actingAs($administrator)
            ->get(route('document-issuance.index'))
            ->assertOk()
            ->assertSee('Central de emissão')
            ->assertDontSee('<optgroup label="Ano letivo">', false)
            ->assertDontSee('<optgroup label="Gestão">', false)
            ->assertDontSee('<optgroup label="Documentos personalizados">', false)
            ->assertDontSee('<optgroup label="Listagens">', false)
            ->assertSee('value="enrollment-declaration"', false)
            ->assertDontSee('value="academic-calendar"', false)
            ->assertSee('value="attendance-report"', false)
            ->assertSee('value="class-report-cards"', false)
            ->assertSee('value="class-student-contacts"', false)
            ->assertSee('value="class-grade-mirror"', false)
            ->assertSee('name="attendance_scope"', false)
            ->assertSee('name="attendance_month"', false)
            ->assertSee('name="federal_aid_only"', false)
            ->assertSee('target="_blank"', false)
            ->assertSee('data-download-form="true"', false)
            ->assertSee('Ficha cadastral da escola');

        $this->actingAs($manager)
            ->get(route('document-issuance.index'))
            ->assertOk()
            ->assertSee('Central de emissão')
            ->assertDontSee('Ficha cadastral da escola');
    }

    public function test_regular_users_can_open_the_panel_without_management_documents(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $teacher = $this->userWithRole(PersonSchoolRole::ROLE_TEACHER, $school->id);

        $this->actingAs($teacher)
            ->get(route('document-issuance.index'))
            ->assertOk()
            ->assertSee('value="person-record"', false)
            ->assertDontSee('value="report-card"', false)
            ->assertDontSee('Redigir novo documento oficial');
    }

    public function test_teacher_panel_counts_linked_school_and_only_assigned_classes(): void
    {
        $school = School::query()->create(['name' => 'Escola Docente', 'active' => true]);
        $otherSchool = School::query()->create(['name' => 'Outra Escola', 'active' => true]);
        $teacher = $this->userWithRole(PersonSchoolRole::ROLE_TEACHER, $school->id);
        $teacher->person->schoolRoles()->create([
            'school_id' => $otherSchool->id, 'role' => PersonSchoolRole::ROLE_MANAGER, 'active' => true,
        ]);
        $teacher->update(['preferred_role_view' => PersonSchoolRole::ROLE_TEACHER]);

        $this->actingAs($teacher)->get(route('document-issuance.index'))
            ->assertOk()
            ->assertSee('1 escola(s) · 0 ano(s) letivo(s) · 0 turma(s) acessíveis');

        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Ano letivo 2026',
            'reference_year' => 2026,
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-31',
            'active' => true,
            'approved_at' => now(),
        ]);
        $class = $year->classes()->create(['name' => 'Turma atribuída', 'active' => true]);
        $year->classes()->create(['name' => 'Turma sem atribuição', 'active' => true]);
        $course = $year->courses()->create(['name' => 'Ensino Fundamental', 'stage' => AcademicCourse::STAGE_ELEMENTARY, 'active' => true]);
        foreach (['Português', 'Matemática'] as $name) {
            $component = $course->components()->create(['name' => $name, 'active' => true]);
            SchoolClassComponent::query()->create([
                'school_class_id' => $class->id,
                'curriculum_component_id' => $component->id,
                'teacher_person_id' => $teacher->person_id,
                'active' => true,
            ]);
        }

        $this->get(route('document-issuance.index'))
            ->assertOk()
            ->assertSee('1 escola(s) · 1 ano(s) letivo(s) · 1 turma(s) acessíveis')
            ->assertSee('<option value="'.$school->id.'">Escola Docente</option>', false)
            ->assertDontSee('<option value="'.$otherSchool->id.'">Outra Escola</option>', false);
        $this->getJson(route('document-issuance.targets', ['type' => 'teacher-diary']))
            ->assertOk()->assertJsonCount(2, 'targets');
        $this->getJson(route('document-issuance.targets', [
            'type' => 'teacher-diary', 'school_id' => $otherSchool->id,
        ]))->assertForbidden();
    }

    public function test_attendance_report_selection_preserves_period_scope(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-31',
            'active' => true,
        ]);
        $period = $year->periods()->create([
            'name' => 'I Bimestre',
            'starts_at' => '2026-02-01',
            'ends_at' => '2026-04-15',
            'position' => 1,
        ]);

        $this->actingAs($administrator)
            ->get(route('document-issuance.issue', [
                'type' => 'attendance-report',
                'target_id' => $year->id,
                'attendance_scope' => 'period',
                'academic_period_id' => $period->id,
            ]))
            ->assertRedirectContains(route('academic-years.attendance-report.pdf', [
                'academicYear' => $year,
                'attendance_scope' => 'period',
                'academic_period_id' => $period->id,
                'attendance_month' => null,
            ]));
    }

    public function test_attendance_report_selection_preserves_month_and_aid_filter(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-31',
            'active' => true,
        ]);

        $this->actingAs($administrator)
            ->get(route('document-issuance.issue', [
                'type' => 'attendance-report',
                'target_id' => $year->id,
                'attendance_scope' => 'month',
                'attendance_month' => '2026-06',
                'federal_aid_only' => 1,
            ]))
            ->assertRedirectContains(route('academic-years.attendance-report.pdf', [
                'academicYear' => $year,
                'attendance_scope' => 'month',
                'academic_period_id' => null,
                'attendance_month' => '2026-06',
                'federal_aid_only' => 1,
            ]));

        CalendarDay::query()->create([
            'academic_year_id' => $year->id,
            'date' => '2026-06-01',
            'type' => CalendarDay::TYPE_SCHOOL_DAY,
            'counts_as_school_day' => true,
        ]);
        CalendarDay::query()->create([
            'academic_year_id' => $year->id,
            'date' => '2026-06-02',
            'type' => CalendarDay::TYPE_SCHOOL_DAY,
            'counts_as_school_day' => true,
        ]);

        $this->actingAs($administrator)
            ->get(route('academic-years.attendance-report.pdf', [
                'academicYear' => $year,
                'attendance_scope' => 'month',
                'attendance_month' => '2026-06',
                'federal_aid_only' => 1,
            ]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->assertSame([
            'calendar_days' => 30,
            'school_days' => 2,
            'non_school_days' => 28,
            'saturdays' => 4,
            'sundays' => 4,
        ], IssuedDocument::query()->latest('id')->firstOrFail()->payload['calendar']);
    }

    public function test_manager_search_only_returns_people_from_managed_school(): void
    {
        $managedSchool = School::query()->create(['name' => 'Escola Gerenciada', 'active' => true]);
        $otherSchool = School::query()->create(['name' => 'Outra Escola', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $managedSchool->id);
        $visiblePerson = $this->personWithRole('Pessoa Visível', PersonSchoolRole::ROLE_STUDENT, $managedSchool->id);
        $this->personWithRole('Pessoa de Outra Escola', PersonSchoolRole::ROLE_STUDENT, $otherSchool->id);

        $this->actingAs($manager)
            ->getJson(route('document-issuance.targets', [
                'type' => 'person-record',
                'q' => 'Pessoa',
            ]))
            ->assertOk()
            ->assertJsonFragment(['id' => $visiblePerson->id, 'title' => 'Pessoa Visível'])
            ->assertJsonMissing(['title' => 'Pessoa de Outra Escola']);

        $this->actingAs($manager)
            ->getJson(route('document-issuance.targets', [
                'type' => 'person-record',
                'school_id' => $otherSchool->id,
            ]))
            ->assertForbidden();
    }

    public function test_report_card_selection_redirects_to_existing_pdf_emitter_with_score_view(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $student = $this->personWithRole('Estudante Teste', PersonSchoolRole::ROLE_STUDENT, $school->id);
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-31',
            'active' => true,
        ]);
        $class = SchoolClass::query()->create([
            'academic_year_id' => $year->id,
            'name' => '1º Ano A',
            'active' => true,
        ]);
        $enrollment = StudentEnrollment::query()->create([
            'school_class_id' => $class->id,
            'person_id' => $student->id,
            'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);

        $this->actingAs($administrator)
            ->get(route('document-issuance.issue', [
                'type' => 'report-card',
                'target_id' => $enrollment->id,
                'score_view' => 'conceitos',
            ]))
            ->assertRedirectContains(route('enrollments.report-card.pdf', [
                'enrollment' => $enrollment,
                'notas' => 'conceitos',
            ]));
    }

    public function test_enrollment_search_returns_the_most_recent_enrollment_first(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $student = $this->personWithRole('Estudante com Histórico', PersonSchoolRole::ROLE_STUDENT, $school->id);

        $olderYear = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2025,
            'starts_at' => '2025-01-01',
            'ends_at' => '2025-12-31',
            'active' => false,
        ]);
        $currentYear = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-31',
            'active' => true,
        ]);
        $olderClass = SchoolClass::query()->create([
            'academic_year_id' => $olderYear->id,
            'name' => '1º Ano',
            'active' => false,
        ]);
        $currentClass = SchoolClass::query()->create([
            'academic_year_id' => $currentYear->id,
            'name' => '2º Ano',
            'active' => true,
        ]);
        $fundamentalMatrix = AcademicCourse::query()->create([
            'academic_year_id' => $currentYear->id,
            'name' => '2º Ano',
            'stage' => AcademicCourse::STAGE_ELEMENTARY,
            'modality' => AcademicCourse::MODALITY_REGULAR,
            'active' => true,
        ]);
        $currentClass->courses()->attach($fundamentalMatrix);
        $olderEnrollment = StudentEnrollment::query()->create([
            'school_class_id' => $olderClass->id,
            'person_id' => $student->id,
            'enrolled_at' => '2025-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $currentEnrollment = StudentEnrollment::query()->create([
            'school_class_id' => $currentClass->id,
            'person_id' => $student->id,
            'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);

        $response = $this->actingAs($administrator)
            ->getJson(route('document-issuance.targets', [
                'type' => 'enrollment-declaration',
                'q' => 'Estudante com Histórico',
            ]))
            ->assertOk();

        $response->assertJsonPath('targets.0.id', $currentEnrollment->id);
        $response->assertJsonPath('targets.0.enabled', true);
        $response->assertJsonPath('targets.0.reason', null);
        $this->assertStringContainsString('Ensino Fundamental', $response->json('targets.0.subtitle'));
        $this->assertStringNotContainsString('Etapa não informada', $response->json('targets.0.subtitle'));
        $this->assertCount(1, $response->json('targets'));

        $archiveResponse = $this->actingAs($administrator)
            ->getJson(route('document-issuance.targets', [
                'type' => 'individual-record',
                'q' => 'Estudante com',
            ]))
            ->assertOk();

        $archiveResponse->assertJsonPath('targets.0.id', $currentEnrollment->id)
            ->assertJsonPath('targets.1.id', $olderEnrollment->id);
    }

    public function test_current_enrollment_documents_keep_ongoing_technical_enrollments_visible(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $student = $this->personWithRole('Estudante Tecnico', PersonSchoolRole::ROLE_STUDENT, $school->id);

        $closedYear = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educacao Basica',
            'reference_year' => 2025,
            'starts_at' => '2025-01-01',
            'ends_at' => '2025-12-31',
            'active' => false,
            'closed_at' => '2025-12-31 18:00:00',
        ]);
        $technicalClass = SchoolClass::query()->create([
            'academic_year_id' => $closedYear->id,
            'name' => 'Curso Tecnico em Moveis',
            'active' => true,
        ]);
        $regularClass = SchoolClass::query()->create([
            'academic_year_id' => $closedYear->id,
            'name' => '2 Ano',
            'active' => false,
        ]);
        $technicalCourse = AcademicCourse::query()->create([
            'academic_year_id' => $closedYear->id,
            'name' => 'Curso Tecnico em Moveis',
            'stage' => AcademicCourse::STAGE_TECHNICAL,
            'modality' => AcademicCourse::MODALITY_PROFESSIONAL_TECHNOLOGICAL,
            'active' => true,
        ]);
        $regularCourse = AcademicCourse::query()->create([
            'academic_year_id' => $closedYear->id,
            'name' => '2 Ano',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'modality' => AcademicCourse::MODALITY_REGULAR,
            'active' => false,
        ]);
        $technicalCourse->classes()->attach($technicalClass);
        $regularCourse->classes()->attach($regularClass);
        $technicalEnrollment = StudentEnrollment::query()->create([
            'school_class_id' => $technicalClass->id,
            'person_id' => $student->id,
            'enrolled_at' => '2025-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $regularEnrollment = StudentEnrollment::query()->create([
            'school_class_id' => $regularClass->id,
            'person_id' => $student->id,
            'enrolled_at' => '2025-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $technicalEnrollment->courses()->attach($technicalCourse);
        $regularEnrollment->courses()->attach($regularCourse);

        $response = $this->actingAs($administrator)
            ->getJson(route('document-issuance.targets', [
                'type' => 'enrollment-form',
                'q' => 'Estudante Tecnico',
            ]))
            ->assertOk();

        $response->assertJsonPath('targets.0.id', $technicalEnrollment->id);
        $this->assertCount(1, $response->json('targets'));
    }

    public function test_closed_regular_class_is_historical_while_ongoing_technical_class_remains_active(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $student = $this->personWithRole('Estudante de Teste', PersonSchoolRole::ROLE_STUDENT, $school->id);
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Ano encerrado',
            'reference_year' => 2025,
            'starts_at' => '2025-01-01',
            'ends_at' => '2025-12-31',
            'active' => true,
            'closed_at' => '2025-12-31 18:00:00',
        ]);
        $regularClass = $year->classes()->create(['name' => 'Turma regular encerrada', 'active' => true]);
        $technicalClass = $year->classes()->create(['name' => 'Técnico em Móveis', 'active' => true]);
        $regularCourse = $year->courses()->create([
            'name' => '9º Ano',
            'stage' => AcademicCourse::STAGE_ELEMENTARY,
            'modality' => AcademicCourse::MODALITY_REGULAR,
            'active' => true,
        ]);
        $regularCourse->classes()->attach($regularClass);
        $technicalCourse = $year->courses()->create([
            'name' => 'Técnico em Móveis',
            'stage' => AcademicCourse::STAGE_TECHNICAL,
            'modality' => AcademicCourse::MODALITY_PROFESSIONAL_TECHNOLOGICAL,
            'active' => true,
        ]);
        $technicalCourse->classes()->attach($technicalClass);
        foreach ([$regularClass, $technicalClass] as $class) {
            $class->enrollments()->create([
                'person_id' => $student->id,
                'enrolled_at' => '2025-02-01',
                'status' => StudentEnrollment::STATUS_ENROLLED,
                'type' => StudentEnrollment::TYPE_REGULAR,
            ]);
        }

        $archive = $this->actingAs($administrator)->getJson(route('document-issuance.targets', [
            'type' => 'class-student-contacts',
            'class_id' => $regularClass->id,
        ]))->assertOk();
        $this->assertStringContainsString('1 matrícula registrada', $archive->json('targets.0.subtitle'));
        $this->assertStringContainsString('Turma encerrada', $archive->json('targets.0.subtitle'));
        $this->assertStringNotContainsString('matrícula ativa', $archive->json('targets.0.subtitle'));

        $this->actingAs($administrator)->getJson(route('document-issuance.targets', [
            'type' => 'class-schedule',
            'class_id' => $regularClass->id,
        ]))->assertOk()->assertJsonCount(0, 'targets');

        $technical = $this->actingAs($administrator)->getJson(route('document-issuance.targets', [
            'type' => 'class-schedule',
            'class_id' => $technicalClass->id,
        ]))->assertOk()->assertJsonPath('targets.0.id', $technicalClass->id);
        $this->assertStringContainsString('Turma ativa', $technical->json('targets.0.subtitle'));

        $this->actingAs($administrator)->get(route('academic-years.classes.show', [$year, $regularClass]))
            ->assertOk()->assertSee('Turma encerrada')->assertDontSee('matrículas ativas');
        $this->actingAs($administrator)->get(route('academic-years.show', $year))
            ->assertOk()->assertSee('1/2')->assertSee('Encerrada');
        $this->actingAs($administrator)->get(route('enrollments.index'))
            ->assertOk()->assertSee('matrículas registradas')->assertSee($regularClass->name);

        $this->actingAs($manager)->getJson(route('document-issuance.targets', [
            'type' => 'class-student-contacts',
            'class_id' => $regularClass->id,
        ]))->assertOk()->assertJsonCount(0, 'targets');
        $this->actingAs($manager)->getJson(route('document-issuance.targets', [
            'type' => 'class-student-contacts',
            'class_id' => $technicalClass->id,
        ]))->assertOk()->assertJsonPath('targets.0.id', $technicalClass->id);
        $this->actingAs($manager)->get(route('enrollments.index'))
            ->assertOk()->assertDontSee($regularClass->name)->assertSee($technicalClass->name);
        $this->actingAs($manager)->get(route('academic-years.show', $year))
            ->assertOk()->assertDontSee($regularClass->name)->assertSee($technicalClass->name);
        $this->actingAs($manager)->get(route('academic-years.courses.show', [$year, $regularCourse]))
            ->assertOk()->assertDontSee($regularClass->name);
        $this->actingAs($administrator)->get(route('academic-years.courses.show', [$year, $regularCourse]))
            ->assertOk()->assertSee($regularClass->name);
        $this->actingAs($manager)->get(route('academic-years.classes.show', [$year, $regularClass]))
            ->assertOk()->assertSee($regularClass->name);
    }

    public function test_current_enrollment_documents_cannot_be_forced_for_closed_regular_year(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $student = $this->personWithRole('Estudante Arquivado', PersonSchoolRole::ROLE_STUDENT, $school->id);
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educacao Basica',
            'reference_year' => 2025,
            'starts_at' => '2025-01-01',
            'ends_at' => '2025-12-31',
            'active' => false,
            'closed_at' => '2025-12-31 18:00:00',
        ]);
        $class = SchoolClass::query()->create([
            'academic_year_id' => $year->id,
            'name' => '1 Ano',
            'active' => false,
        ]);
        $enrollment = StudentEnrollment::query()->create([
            'school_class_id' => $class->id,
            'person_id' => $student->id,
            'enrolled_at' => '2025-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);

        $this->actingAs($administrator)
            ->from(route('document-issuance.index'))
            ->get(route('document-issuance.issue', [
                'type' => 'enrollment-form',
                'target_id' => $enrollment->id,
            ]))
            ->assertRedirect(route('document-issuance.index'))
            ->assertSessionHasErrors('target_id');
    }

    public function test_only_administrator_lists_inactive_class_in_open_year(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Ano em andamento',
            'reference_year' => 2026,
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-31',
            'active' => true,
        ]);
        $course = $year->courses()->create([
            'name' => 'Ensino Fundamental',
            'stage' => AcademicCourse::STAGE_ELEMENTARY,
            'active' => true,
        ]);
        $class = $year->classes()->create(['name' => 'Turma inativa de teste', 'active' => false]);
        $course->classes()->attach($class);

        $this->actingAs($manager)->getJson(route('document-issuance.targets', [
            'type' => 'class-student-contacts',
            'class_id' => $class->id,
        ]))->assertOk()->assertJsonCount(0, 'targets');
        $this->actingAs($manager)->get(route('enrollments.index'))->assertOk()->assertDontSee($class->name);
        $this->actingAs($manager)->get(route('academic-years.show', $year))->assertOk()->assertDontSee($class->name);

        $this->actingAs($administrator)->getJson(route('document-issuance.targets', [
            'type' => 'class-student-contacts',
            'class_id' => $class->id,
        ]))->assertOk()->assertJsonPath('targets.0.id', $class->id);
        $this->actingAs($administrator)->get(route('enrollments.index'))->assertOk()->assertSee($class->name);
        $this->actingAs($administrator)->get(route('academic-years.show', $year))->assertOk()->assertSee($class->name);
    }

    public function test_class_academic_documents_redirect_to_their_emitters_with_score_view(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $student = $this->personWithRole('Estudante da Turma', PersonSchoolRole::ROLE_STUDENT, $school->id);
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-31',
            'active' => true,
        ]);
        $class = SchoolClass::query()->create([
            'academic_year_id' => $year->id,
            'name' => '2º Ano',
            'active' => true,
        ]);
        StudentEnrollment::query()->create([
            'school_class_id' => $class->id,
            'person_id' => $student->id,
            'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);

        $this->actingAs($administrator)
            ->get(route('document-issuance.issue', ['type' => 'class-student-contacts', 'target_id' => $class->id]))
            ->assertRedirectContains(route('classes.student-contacts.pdf', ['class' => $class]));

        $this->actingAs($administrator)
            ->get(route('document-issuance.issue', [
                'type' => 'class-report-cards',
                'target_id' => $class->id,
                'score_view' => 'numeros',
            ]))
            ->assertRedirectContains(route('classes.report-cards.pdf', [
                'class' => $class,
                'notas' => 'numeros',
            ]));

        $this->actingAs($administrator)
            ->get(route('document-issuance.issue', [
                'type' => 'class-grade-mirror',
                'target_id' => $class->id,
                'score_view' => 'conceitos',
            ]))
            ->assertRedirectContains(route('classes.grade-mirror.pdf', [
                'class' => $class,
                'notas' => 'conceitos',
            ]));
    }

    public function test_attendance_certificate_selection_preserves_the_period_scope(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $student = $this->personWithRole('Estudante Frequência', PersonSchoolRole::ROLE_STUDENT, $school->id);
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-31',
            'active' => true,
        ]);
        $period = AcademicPeriod::query()->create([
            'academic_year_id' => $year->id,
            'name' => '1º Bimestre',
            'starts_at' => '2026-02-01',
            'ends_at' => '2026-04-10',
            'position' => 1,
        ]);
        $class = SchoolClass::query()->create([
            'academic_year_id' => $year->id,
            'name' => '1º Ano',
            'active' => true,
        ]);
        $enrollment = StudentEnrollment::query()->create([
            'school_class_id' => $class->id,
            'person_id' => $student->id,
            'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);

        $this->actingAs($administrator)
            ->get(route('document-issuance.issue', [
                'type' => 'attendance-certificate',
                'target_id' => $enrollment->id,
                'attendance_scope' => 'period',
                'academic_period_id' => $period->id,
            ]))
            ->assertRedirectContains(route('enrollments.attendance-certificate.pdf', [
                'enrollment' => $enrollment,
                'attendance_scope' => 'period',
                'academic_period_id' => $period->id,
            ]));
    }

    public function test_class_attendance_certificates_selection_preserves_scope_and_targets_the_class(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $student = $this->personWithRole('Estudante da Turma', PersonSchoolRole::ROLE_STUDENT, $school->id);
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-31',
            'active' => true,
        ]);
        $class = SchoolClass::query()->create(['academic_year_id' => $year->id, 'name' => '3º Ano', 'active' => true]);
        StudentEnrollment::query()->create([
            'school_class_id' => $class->id,
            'person_id' => $student->id,
            'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);

        $this->actingAs($administrator)
            ->getJson(route('document-issuance.targets', ['type' => 'class-attendance-certificates']))
            ->assertOk()
            ->assertJsonPath('targets.0.id', $class->id)
            ->assertJsonPath('targets.0.enabled', true);

        $this->actingAs($administrator)
            ->get(route('document-issuance.issue', [
                'type' => 'class-attendance-certificates',
                'target_id' => $class->id,
                'attendance_scope' => 'month',
                'attendance_month' => '2026-05',
            ]))
            ->assertRedirectContains(route('classes.attendance-certificates.pdf', [
                'class' => $class,
                'attendance_scope' => 'month',
                'academic_period_id' => null,
                'attendance_month' => '2026-05',
                'confirm_missing_student_cpf' => null,
            ]));
    }

    public function test_manager_cannot_force_emission_for_enrollment_from_another_school(): void
    {
        $managedSchool = School::query()->create(['name' => 'Escola Gerenciada', 'active' => true]);
        $otherSchool = School::query()->create(['name' => 'Outra Escola', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $managedSchool->id);
        $student = $this->personWithRole('Estudante Externo', PersonSchoolRole::ROLE_STUDENT, $otherSchool->id);
        $year = AcademicYear::query()->create([
            'school_id' => $otherSchool->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-31',
            'active' => true,
        ]);
        $class = SchoolClass::query()->create([
            'academic_year_id' => $year->id,
            'name' => '2º Ano',
            'active' => true,
        ]);
        $enrollment = StudentEnrollment::query()->create([
            'school_class_id' => $class->id,
            'person_id' => $student->id,
            'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);

        $this->actingAs($manager)
            ->get(route('document-issuance.issue', [
                'type' => 'report-card',
                'target_id' => $enrollment->id,
            ]))
            ->assertNotFound();
    }

    public function test_every_target_category_can_be_searched_without_query_errors(): void
    {
        School::query()->create(['name' => 'Escola A', 'active' => true]);
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);

        foreach ([
            'enrollment-declaration',
            'person-record',
            'academic-history',
            'class-schedule',
            'class-student-contacts',
            'class-report-cards',
            'class-grade-mirror',
            'academic-calendar',
            'school-record',
            'teacher-diary',
        ] as $type) {
            $this->actingAs($administrator)
                ->getJson(route('document-issuance.targets', ['type' => $type]))
                ->assertOk()
                ->assertJsonStructure(['targets']);
        }
    }

    public function test_student_without_cpf_can_be_issued_only_after_confirmation_when_parent_has_cpf(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $student = $this->personWithRole('Estudante sem CPF', PersonSchoolRole::ROLE_STUDENT, $school->id);
        $student->update(['cpf' => null]);
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-31',
            'active' => true,
        ]);
        $class = SchoolClass::query()->create(['academic_year_id' => $year->id, 'name' => '6º Ano', 'active' => true]);
        $enrollment = StudentEnrollment::query()->create([
            'school_class_id' => $class->id,
            'person_id' => $student->id,
            'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);

        $this->actingAs($administrator)
            ->getJson(route('document-issuance.targets', ['type' => 'enrollment-form', 'q' => 'Estudante sem CPF']))
            ->assertOk()
            ->assertJsonPath('targets.0.enabled', true)
            ->assertJsonPath('targets.0.missing_student_cpf', true);

        $this->actingAs($administrator)
            ->from(route('document-issuance.index'))
            ->get(route('document-issuance.issue', ['type' => 'enrollment-form', 'target_id' => $enrollment->id]))
            ->assertRedirect(route('document-issuance.index'))
            ->assertSessionHasErrors('target_id');

        $this->actingAs($administrator)
            ->get(route('document-issuance.issue', [
                'type' => 'enrollment-form',
                'target_id' => $enrollment->id,
                'confirm_missing_student_cpf' => 1,
            ]))
            ->assertRedirectContains(route('enrollments.pdf', [
                'enrollment' => $enrollment,
                'confirm_missing_student_cpf' => 1,
            ]));
    }

    public function test_student_with_own_cpf_does_not_require_parent_cpf_for_document(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $student = $this->personWithRole('Estudante sem responsável identificado', PersonSchoolRole::ROLE_STUDENT, $school->id);
        $student->contacts()->delete();
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-31',
            'active' => true,
        ]);
        $class = SchoolClass::query()->create(['academic_year_id' => $year->id, 'name' => '7º Ano', 'active' => true]);
        StudentEnrollment::query()->create([
            'school_class_id' => $class->id,
            'person_id' => $student->id,
            'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);

        $this->actingAs($administrator)
            ->getJson(route('document-issuance.targets', ['type' => 'enrollment-form', 'q' => 'responsável identificado']))
            ->assertOk()
            ->assertJsonPath('targets.0.enabled', true)
            ->assertJsonPath('targets.0.missing_student_cpf', false);

        $student->update(['cpf' => null]);

        $this->actingAs($administrator)
            ->getJson(route('document-issuance.targets', ['type' => 'enrollment-form', 'q' => 'responsável identificado']))
            ->assertOk()
            ->assertJsonPath('targets.0.enabled', false)
            ->assertJsonPath('targets.0.missing_student_cpf', true);
    }

    public function test_search_matches_separated_name_words_in_any_order_and_keeps_school_scope(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $otherSchool = School::query()->create(['name' => 'Escola B', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id);
        $student = $this->personWithRole('Lucas da Silva Arruda', PersonSchoolRole::ROLE_STUDENT, $school->id);
        $other = $this->personWithRole('Lucas Arruda de Outra Escola', PersonSchoolRole::ROLE_STUDENT, $otherSchool->id);
        foreach ([$student, $other] as $person) {
            $year = AcademicYear::query()->create([
                'school_id' => $person->id === $student->id ? $school->id : $otherSchool->id,
                'name' => 'Ano letivo', 'reference_year' => 2026, 'active' => true,
                'starts_at' => '2026-01-01', 'ends_at' => '2026-12-31',
            ]);
            $class = SchoolClass::query()->create(['academic_year_id' => $year->id, 'name' => '3º Ano', 'active' => true]);
            StudentEnrollment::query()->create([
                'school_class_id' => $class->id, 'person_id' => $person->id,
                'enrolled_at' => '2026-02-01', 'status' => StudentEnrollment::STATUS_ENROLLED,
            ]);
        }
        foreach (['person-record', 'attendance-certificate'] as $type) {
            foreach (['Lucas Arruda', 'Arruda   Lucas'] as $term) {
                $this->actingAs($manager)->getJson(route('document-issuance.targets', ['type' => $type, 'q' => $term]))
                    ->assertOk()->assertJsonCount(1, 'targets')->assertJsonPath('targets.0.title', $student->full_name);
            }
            $this->actingAs($manager)->getJson(route('document-issuance.targets', ['type' => $type, 'q' => 'Lucas Inexistente']))
                ->assertOk()->assertJsonCount(0, 'targets');
        }
    }

    private function userWithRole(string $role, ?int $schoolId = null): User
    {
        $person = $this->personWithRole('Usuário '.$role, $role, $schoolId);

        return User::factory()->create([
            'person_id' => $person->id,
            'name' => $person->full_name,
            'email' => $person->institutional_email,
        ]);
    }

    private function personWithRole(string $name, string $role, ?int $schoolId): Person
    {
        $this->personSequence++;
        $person = Person::query()->create([
            'full_name' => $name,
            'institutional_email' => 'pessoa'.$this->personSequence.'@ctjj.org',
            'cpf' => str_pad((string) $this->personSequence, 11, '0', STR_PAD_LEFT),
            'birth_date' => '1990-01-01',
            'birth_city' => 'Poxoréu',
            'birth_state' => 'MT',
            'nationality' => 'Brasileira',
            'mother_name' => 'Maria de Teste',
            'phone' => '(66) 99999-0000',
            'address' => 'Rua de Teste',
            'city' => 'Poxoréu',
            'state' => 'MT',
            'postal_code' => '78800-000',
            'profile_completed_at' => now(),
            'active' => true,
        ]);

        $person->schoolRoles()->create([
            'school_id' => $schoolId,
            'role' => $role,
            'active' => true,
            'started_at' => '2026-01-01',
        ]);

        if ($role === PersonSchoolRole::ROLE_STUDENT) {
            $person->contacts()->create([
                'name' => 'Maria de Teste',
                'relationship_type' => PersonContact::TYPE_MOTHER,
                'cpf' => str_pad((string) (900000 + $this->personSequence), 11, '0', STR_PAD_LEFT),
            ]);
        }

        return $person;
    }
}
