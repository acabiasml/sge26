<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\CredentialBook;
use App\Models\CredentialRegistration;
use App\Models\CurriculumComponent;
use App\Models\DiaryAssessment;
use App\Models\DiaryAssessmentResult;
use App\Models\DiaryAttendanceRecord;
use App\Models\HistoryCurriculumComponent;
use App\Models\IssuedDocument;
use App\Models\KnowledgeArea;
use App\Models\Person;
use App\Models\PersonSchoolRole;
use App\Models\School;
use App\Models\SchoolClassComponent;
use App\Models\TechnicalProgram;
use App\Models\User;
use App\Support\CredentialBookArchive;
use App\Support\CredentialRegistry;
use App\Support\TechnicalCredentialEvidence;
use App\Support\HistoryCurriculumMerger;
use App\Support\HistoryCurriculumRenamer;
use App\Support\TechnicalEnrollmentOffer;
use App\Support\TechnicalFurnitureProject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class TechnicalCredentialsTest extends TestCase
{
    use RefreshDatabase;

    public function test_central_has_exactly_the_two_new_credential_types_and_opens_preparation_before_issuing(): void
    {
        $s = $this->scenario();
        $this->actingAs($s['user'])->get(route('document-issuance.index'))->assertOk()
            ->assertSee('Emissão de Certificado de Qualificação Profissional Técnica')->assertSee('Emissão de Diploma de Técnico de Nível Médio');
        $this->getJson(route('document-issuance.targets', ['type' => 'technical-course-diploma', 'q' => 'Estudante']))
            ->assertOk()->assertJsonCount(1, 'targets');
        $this->get(route('document-issuance.issue', ['type' => 'technical-course-diploma', 'target_id' => $s['enrollment']->id]))
            ->assertRedirect(route('technical-credentials.prepare', ['enrollment' => $s['enrollment']->id, 'kind' => 'diploma']));
        $this->get($this->prepareUrl($s))->assertOk()->assertSee('Visualizar prévia sem registro')->assertSee('AINDA NÃO FINALIZADO');
        $this->assertDatabaseCount('issued_documents', 0);
        $screen = $this->get(route('technical-programs.edit', $s['program']))->assertOk();
        if (is_dir('/setup')) {
            file_put_contents('/setup/technical-program-form.html', $screen->getContent());
        }
    }

    public function test_intermediate_certificate_cannot_be_issued_before_the_actual_module_end_even_with_all_grades(): void
    {
        $s = $this->scenario();
        $this->travelTo(now()->setDate(2025, 3, 30));
        $data = $this->fields($s, 'certificate');
        $data['completed_at'] = '2025-03-01';
        $this->actingAs($s['user'])->post($this->storeUrl($s), $data)->assertSessionHasErrors('module_key');
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_certificate_after_module_end_is_saved_as_final_with_the_matrix_qualification_and_exact_hours(): void
    {
        $s = $this->scenario();
        $fields = $this->fields($s, 'certificate');
        $this->actingAs($s['user'])->post($this->storeUrl($s), array_replace($fields, ['sistec_code' => '', 'sistec_proof' => null]))
            ->assertSessionHasErrors(['sistec_code', 'sistec_proof']);
        $this->assertDatabaseCount('credential_registrations', 0);
        $this->post($this->storeUrl($s), $fields)->assertRedirectContains('/livro-digital/registros/');
        $document = IssuedDocument::sole();
        $response = $this->get(route('credential-registry.original', $document->registration))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('technical-intermediate-certificate', $document->type);
        $this->assertSame($fields['sistec_code'], $document->registration->sistec_code);
        $this->assertTrue($document->registration->files()->where('kind', 'sistec_evidence')->exists());
        $this->assertTrue($document->payload['is_final']);
        $this->assertSame('Auxiliar de Projetista de Móveis', $document->payload['module']['qualification']);
        $this->assertEquals(400, $document->payload['total_hours']);
        $this->assertSame([8, 8, 8, 8], array_column($document->payload['components'], 'final_average'));
        $this->assertNotNull($document->registration_key);
        Storage::disk('local')->assertExists($document->file_path);
        $this->get(route('technical-credentials.pdf', $document))->assertOk();
        $this->assertDatabaseCount('issued_documents', 1);
        $this->assertSame(2, preg_match_all('/\/Type\s*\/Page\b/', $response->getContent()));
        if (is_dir('/setup')) {
            file_put_contents('/setup/technical-certificate-sample.pdf', $response->getContent());
        }
    }

    public function test_a_grade_below_six_prevents_certification_of_that_module(): void
    {
        $s = $this->scenario();
        $first = $s['assessments'][0];
        $first->results()->update(['score' => 5]);
        $this->actingAs($s['user'])->post($this->storeUrl($s), $this->fields($s, 'certificate'))->assertSessionHasErrors('module_key');
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_missing_registry_or_program_data_prevents_pdf_and_protocol_creation(): void
    {
        $s = $this->scenario();
        $data = $this->fields($s, 'certificate');
        unset($data['registry_book_id']);
        $this->actingAs($s['user'])->post($this->storeUrl($s), $data)->assertSessionHasErrors('registry_book_id');
        $s['program']->update(['authorization_act' => null]);
        $this->post($this->storeUrl($s), $this->fields($s, 'certificate'))->assertSessionHasErrors('document');
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_diploma_preview_is_available_while_unfinished_without_reserving_an_official_registration(): void
    {
        $s = $this->scenario();
        $response = $this->actingAs($s['user'])->post($this->storeUrl($s), $this->fields($s));
        $response->assertOk();
        $this->assertDatabaseCount('issued_documents', 0);
        $this->assertSame(2, preg_match_all('/\/Type\s*\/Page\b/', $response->getContent()));
        if (is_dir('/setup')) {
            file_put_contents('/setup/technical-diploma-preview-sample.pdf', $response->getContent());
        }
    }

    public function test_unfinished_diploma_lists_pending_items_with_links_to_their_resolution_pages(): void
    {
        $s = $this->scenario();
        $s['year']->update(['approved_at' => now()]);
        $assessment = $s['assessments'][0];
        $assessment->results()->update(['score' => 5]);
        $component = CurriculumComponent::findOrFail($assessment->curriculum_component_id);
        DiaryAttendanceRecord::where('school_class_id', $s['class']->id)
            ->where('curriculum_component_id', $component->id)
            ->firstOrFail()
            ->entries()
            ->update(['status' => 'ausente', 'attended_lessons' => 0, 'lesson_presence' => [false, false]]);
        SchoolClassComponent::firstOrCreate([
            'school_class_id' => $s['class']->id,
            'curriculum_component_id' => $component->id,
        ], ['active' => true]);

        $this->actingAs($s['user'])->get($this->prepareUrl($s))->assertOk()
            ->assertSee('AINDA NÃO FINALIZADO')
            ->assertSee($component->name.': média inferior a seis.')
            ->assertSee($component->name.': frequência insuficiente ou não registrada.')
            ->assertDontSee('Há módulos ainda não concluídos.')
            ->assertSee('Corrigir notas')
            ->assertSee('Corrigir frequência')
            ->assertSee(route('teacher-diaries.show', [$s['class'], $component, 'period' => $component->starts_period_id]), false)
            ->assertSee(route('teacher-diaries.attendance', [$s['class'], $component, 'period' => $component->starts_period_id]), false)
            ->assertSee('Abrir histórico escolar')
            ->assertSee(route('student-histories.student', $s['student']), false);

        $this->get(route('teacher-diaries.show', [$s['class'], $component, 'period' => $component->starts_period_id]))->assertOk();
        $this->get(route('teacher-diaries.attendance', [$s['class'], $component, 'period' => $component->starts_period_id]))->assertOk();
        $this->get(route('student-histories.student', $s['student']))->assertOk();
    }

    public function test_subsequent_verification_is_only_from_the_registered_offer_not_the_request(): void
    {
        $s = $this->scenario();
        $this->completeHighSchool($s);
        $fields = $this->diplomaFields($s, $this->diplomaBook($s)->id);
        unset($fields['high_school_certificate']);
        $fields['offer_form'] = 'subsequente';
        $this->actingAs($s['user'])->post($this->storeUrl($s), $fields)->assertSessionHasErrors('high_school_certificate');
        $this->assertDatabaseCount('issued_documents', 0);
        $s['enrollment']->courses()->updateExistingPivot($s['course']->id, ['technical_offer_form' => 'subsequente']);
        $this->get(route('technical-credentials.prepare', [$s['enrollment'], 'course_id' => $s['course']->id]))
            ->assertOk()->assertSee('Ensino Médio já conferido')->assertDontSee('name="high_school_certificate"', false);
    }

    public function test_subsequent_verification_is_not_assumed_when_offer_is_unknown(): void
    {
        $s = $this->scenario();
        $s['enrollment']->courses()->updateExistingPivot($s['course']->id, ['technical_offer_form' => null]);
        $row = app(\App\Support\TechnicalDocumentReview::class)->inspect($s['enrollment']->fresh(), $s['course']);
        $this->assertNull($row['offer_form']);
        $this->assertFalse($row['verified_at_enrollment']);
        $this->assertContains('Forma de oferta da matrícula', $row['checklist']);
        $this->assertNotContains('Conclusão do Ensino Médio ainda não cadastrada.', $row['reasons']);
        $this->assertFalse($row['history_ready']);
        $this->assertFalse($row['diploma_ready']);
    }

    public function test_final_diploma_requires_all_modules_and_high_school_completion_and_keeps_a_snapshot(): void
    {
        $s = $this->scenario();
        $s['student']->update(['school_cin_confirmed' => false, 'school_voter_registration' => null]);
        $this->completeHighSchool($s);
        $book = $this->diplomaBook($s);
        $this->actingAs($s['user'])->post($this->storeUrl($s), $this->diplomaFields($s, $book->id))->assertRedirectContains('/livro-digital/registros/');
        $document = IssuedDocument::sole();
        $response = $this->get(route('credential-registry.original', $document->registration))->assertOk();
        $this->assertSame('technical-course-diploma', $document->type);
        $this->assertTrue($document->payload['is_final']);
        $this->assertCount(13, $document->payload['components']);
        $this->assertCount(13, array_filter($document->payload['components'], fn ($row) => $row['final_average'] === 8));
        $this->assertEquals(1200, $document->payload['total_hours']);
        $s['program']->update(['authorization_act' => 'Nova autorização']);
        $this->assertSame('Autorização de teste 056/2025', $document->fresh()->payload['program']['authorization_act']);
        $this->assertSame(2, preg_match_all('/\/Type\s*\/Page\b/', $response->getContent()));
        if (is_dir('/setup')) {
            file_put_contents('/setup/technical-diploma-final-sample.pdf', $response->getContent());
        }
    }

    public function test_duplicate_official_registration_is_rejected_but_original_is_available_for_reprinting(): void
    {
        $s = $this->scenario();
        $this->actingAs($s['user'])->post($this->storeUrl($s), $this->fields($s, 'certificate'))->assertRedirectContains('/livro-digital/registros/');
        $this->post($this->storeUrl($s), $this->fields($s, 'certificate'))->assertSessionHasErrors('registry_number');
        $this->assertDatabaseCount('issued_documents', 1);
        $this->get(route('technical-credentials.pdf', IssuedDocument::sole()))->assertOk();
    }

    public function test_managers_from_another_school_and_teachers_cannot_prepare_or_emit(): void
    {
        $s = $this->scenario();
        $other = School::create(['name' => 'Outra escola']);
        $foreign = $this->manager($other);
        $this->actingAs($foreign)->get($this->prepareUrl($s))->assertForbidden();
        $this->post($this->storeUrl($s), $this->fields($s))->assertForbidden();
        $this->get(route('technical-programs.edit', $s['program']))->assertForbidden();
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_integrated_enrollment_is_automatically_concurrent_and_standalone_inference_respects_high_school(): void
    {
        $s = $this->scenario();
        $this->completeHighSchool($s);
        $service = app(TechnicalEnrollmentOffer::class);
        $s['enrollment']->courses()->updateExistingPivot($s['course']->id, ['technical_offer_form' => null]);
        $this->assertSame('subsequente', $service->suggest($s['student'], '2025-02-01'));
        $service->record($s['enrollment']->fresh(), []);
        $this->assertSame('subsequente', $s['enrollment']->fresh()->courses->first()->pivot->technical_offer_form);
        $regular = $s['year']->courses()->create(['name' => '2º Ano', 'stage' => 'medio']);
        $s['enrollment']->courses()->attach($regular);
        $this->assertSame('concomitante', $service->resolve($s['enrollment']->fresh(), $s['course']));
        $service->record($s['enrollment']->fresh(), [$s['course']->id => 'subsequente']);
        $this->assertSame('concomitante', $s['enrollment']->fresh()->courses->firstWhere('id', $s['course']->id)->pivot->technical_offer_form);
    }

    public function test_program_is_saved_before_associating_existing_catalog_components(): void
    {
        $s = $this->scenario();
        $area = KnowledgeArea::create(['name' => 'Técnico em Informática', 'formation' => 'Formação Técnica Profissional', 'active' => true]);
        $data = ['school_id' => $s['school']->id, 'name' => 'Curso Técnico em Informática', 'graduate_title' => 'Técnico em Informática', 'knowledge_area_id' => $area->id, 'offer_modes' => ['integrado'], 'active' => 1];
        $this->actingAs($s['user'])->post(route('technical-programs.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $new = TechnicalProgram::where('name', 'Curso Técnico em Informática')->sole();
        $this->assertSame([], $new->modules);
        $this->assertEquals(0, $new->totalHours());
        $entry = HistoryCurriculumComponent::create(['knowledge_area_id' => $area->id, 'education_stage' => 'tecnico', 'formation' => 'Formação Técnica Profissional', 'name' => 'Redes']);
        $data['modules'] = [['name' => 'Fundamentos', 'qualification' => 'Auxiliar de Informática', 'components' => [['catalog_component_id' => $entry->id, 'name' => 'Nome indevido enviado', 'hours' => 80]]]];
        $catalogCount = HistoryCurriculumComponent::count();
        $this->put(route('technical-programs.update', $new), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertEquals(80, $new->fresh()->totalHours());
        $this->assertSame('Redes', $new->fresh()->modules[0]['components'][0]['name']);
        $this->assertSame('Integrada', $new->fresh()->offer_forms);
        $this->assertDatabaseCount('history_curriculum_components', $catalogCount);
    }

    public function test_integrated_offer_is_automatic_only_when_authorized_for_the_course(): void
    {
        $s = $this->scenario();
        $s['program']->update(['offer_modes' => ['integrado']]);
        $regular = $s['year']->courses()->create(['name' => '2º Ano', 'stage' => 'medio']);
        $s['enrollment']->courses()->attach($regular);
        $service = app(TechnicalEnrollmentOffer::class);
        $this->assertSame('integrado', $service->resolve($s['enrollment']->fresh(), $s['course']->fresh()));
        $service->record($s['enrollment']->fresh(), []);
        $this->assertSame('integrado', $s['enrollment']->fresh()->courses->firstWhere('id', $s['course']->id)->pivot->technical_offer_form);
    }

    public function test_catalog_merge_keeps_the_course_link_and_academic_records(): void
    {
        $s = $this->scenario();
        $source = HistoryCurriculumComponent::findOrFail($s['program']->modules[0]['components'][0]['catalog_component_id']);
        $target = HistoryCurriculumComponent::create(['name' => 'Desenho Técnico Inicial', 'knowledge_area_id' => $s['area']->id, 'education_stage' => 'tecnico', 'formation' => 'Formação Técnica Profissional']);
        $s['user']->person->schoolRoles()->create(['role' => PersonSchoolRole::ROLE_ADMINISTRATOR, 'active' => true]);
        $grades = DiaryAssessmentResult::orderBy('id')->get()->toArray();
        $hours = $s['program']->totalHours();
        app(HistoryCurriculumMerger::class)->merge($source->id, $target->id, $s['user']->fresh());
        $component = $s['program']->fresh()->modules[0]['components'][0];
        $this->assertSame($target->id, $component['catalog_component_id']);
        $this->assertSame($target->name, $component['name']);
        $this->assertEquals($hours, $s['program']->fresh()->totalHours());
        $this->assertSame($grades, DiaryAssessmentResult::orderBy('id')->get()->toArray());
    }

    public function test_central_program_edits_update_linked_matrices_and_prevent_removing_components_in_use(): void
    {
        $s = $this->scenario();
        $grades = DiaryAssessmentResult::orderBy('id')->get()->toArray();
        $data = $s['program']->toArray();
        $data['modules'][0]['components'][0]['hours'] = 130;
        $this->actingAs($s['user'])->put(route('technical-programs.update', $s['program']), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertEquals(130, $s['course']->components()->where('technical_program_component_key', $data['modules'][0]['components'][0]['key'])->sole()->workload_hours);
        $this->assertEquals(1210, $s['course']->fresh()->workload_hours);
        $this->assertSame($grades, DiaryAssessmentResult::orderBy('id')->get()->toArray());
        array_shift($data['modules'][0]['components']);
        $this->put(route('technical-programs.update', $s['program']), $data)->assertSessionHasErrors('modules');
        $this->assertEquals(1210, $s['program']->fresh()->totalHours());
    }

    public function test_abbreviated_signatory_name_is_rejected_before_any_issuance(): void
    {
        $s = $this->scenario();
        $data = $this->fields($s, 'certificate');
        $s['director']->update(['full_name' => 'D. Fictício']);
        $this->actingAs($s['user'])->post($this->storeUrl($s), $data)->assertSessionHasErrors('director_name');
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_missing_attendance_prevents_an_intermediate_certificate_even_after_the_module_ends(): void
    {
        $s = $this->scenario();
        DiaryAttendanceRecord::where('curriculum_component_id', $s['assessments'][0]->curriculum_component_id)->delete();
        $this->actingAs($s['user'])->post($this->storeUrl($s), $this->fields($s, 'certificate'))->assertSessionHasErrors('module_key');
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_diploma_is_only_a_preview_when_the_course_end_date_is_still_in_the_future(): void
    {
        $s = $this->scenario();
        $this->completeHighSchool($s);
        $this->travelTo(now()->setDate(2025, 3, 30));
        $this->actingAs($s['user'])->post($this->storeUrl($s), $this->fields($s))->assertOk();
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_existing_liceu_offers_are_linked_idempotently_without_changing_grades_or_hours(): void
    {
        $s = $this->scenario();
        $this->completeHighSchool($s);
        $s['course']->update(['technical_program_id' => null, 'authorization_act' => 'Autorização preservada', 'authorization_starts_at' => '2025-01-28']);
        $s['course']->components()->update(['technical_program_component_key' => null]);
        $s['program']->delete();
        $s['enrollment']->courses()->updateExistingPivot($s['course']->id, ['technical_offer_form' => null]);
        $grades = DiaryAssessmentResult::orderBy('id')->get()->toArray();
        $hours = $s['course']->components()->pluck('workload_hours', 'id')->all();
        TechnicalFurnitureProject::registerExisting();
        TechnicalFurnitureProject::registerExisting();
        $program = TechnicalProgram::sole();
        $this->assertSame('Autorização preservada', $program->authorization_act);
        $this->assertSame($program->id, $s['course']->fresh()->technical_program_id);
        $this->assertEquals(1200, $s['course']->fresh()->workload_hours);
        $this->assertSame($hours, $s['course']->components()->pluck('workload_hours', 'id')->all());
        $this->assertEquals(13, $s['course']->components()->whereNotNull('technical_program_component_key')->count());
        $this->assertSame($grades, DiaryAssessmentResult::orderBy('id')->get()->toArray());
        $this->assertSame('subsequente', $s['enrollment']->fresh()->courses->first()->pivot->technical_offer_form);
        $program->update(['authorization_starts_at' => '2026-01-01']);
        $this->assertSame('2026-01-01', $s['course']->fresh()->authorization_starts_at->toDateString());
    }

    public function test_long_full_signatory_names_are_preserved_and_the_document_stays_two_pages(): void
    {
        $s = $this->scenario();
        $fields = $this->fields($s, 'certificate');
        $fields['director_name'] = 'Eleonora Maria Francisca Aparecida de Albuquerque Vasconcelos de Oliveira e Silva Fictícia';
        $fields['secretary_name'] = 'Maria Aparecida Francisca de Albuquerque Vasconcelos de Oliveira e Silva Fictícia';
        $s['director']->update(['full_name' => $fields['director_name']]);
        $s['user']->person->update(['full_name' => $fields['secretary_name']]);
        $this->actingAs($s['user'])->post($this->storeUrl($s), $fields)->assertRedirectContains('/livro-digital/registros/');
        $document = IssuedDocument::sole();
        $response = $this->get(route('credential-registry.original', $document->registration))->assertOk();
        $payload = $document->payload;
        $this->assertSame($fields['director_name'], $payload['registration']['director_name']);
        $this->assertSame($fields['secretary_name'], $payload['registration']['secretary_name']);
        $this->assertSame(2, preg_match_all('/\/Type\s*\/Page\b/', $response->getContent()));
        if (is_dir('/setup')) {
            file_put_contents('/setup/technical-long-names-sample.pdf', $response->getContent());
        }
    }

    public function test_matrix_import_uses_the_central_module_and_does_not_duplicate_components(): void
    {
        $s = $this->scenario();
        $matrix = $s['year']->courses()->create(['name' => 'Nova oferta técnica', 'stage' => 'tecnico', 'class_hour_minutes' => 60, 'technical_program_id' => $s['program']->id]);
        $data = ['modules' => [['key' => $s['program']->modules[0]['key'], 'start' => $s['periods'][0]->id, 'end' => $s['periods'][0]->id]]];
        $url = route('academic-years.courses.technical-components', [$s['year'], $matrix]);
        $this->actingAs($s['user'])->post($url, $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->post($url, $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(4, $matrix->components()->count());
        $this->assertEquals(400, $matrix->fresh()->workload_hours);
        $this->assertEquals(4, $matrix->components()->whereNotNull('technical_program_component_key')->count());
    }

    public function test_final_component_average_uses_all_its_periods_instead_of_the_sum_of_points(): void
    {
        $s = $this->scenario();
        $component = CurriculumComponent::findOrFail($s['assessments'][0]->curriculum_component_id);
        $component->update(['ends_period_id' => $s['periods'][1]->id]);
        $second = DiaryAssessment::create(['school_class_id' => $s['class']->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $s['periods'][1]->id, 'title' => 'Média do segundo período', 'assessment_date' => '2025-06-30']);
        $second->results()->create(['student_enrollment_id' => $s['enrollment']->id, 'score' => 6]);
        $this->actingAs($s['user'])->post($this->storeUrl($s), $this->fields($s, 'certificate'))->assertRedirectContains('/livro-digital/registros/');
        $this->assertEquals(7, IssuedDocument::sole()->payload['components'][0]['final_average']);
    }

    public function test_real_enrollment_preview_uses_current_data_without_creating_a_document_or_registry(): void
    {
        $s = $this->scenario();
        $response = $this->actingAs($s['user'])->get(route('technical-credentials.preview', ['enrollment' => $s['enrollment'], 'course_id' => $s['course']->id, 'kind' => 'diploma']));
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(2, preg_match_all('/\/Type\s*\/Page\b/', $response->getContent()));
        $this->assertDatabaseCount('issued_documents', 0);
        if (is_dir('/setup')) {
            file_put_contents('/setup/technical-real-layout-preview.pdf', $response->getContent());
        }
        $other = $this->manager(School::create(['name' => 'Outra escola de prévias']));
        $this->actingAs($other)->get(route('technical-credentials.preview', ['enrollment' => $s['enrollment'], 'kind' => 'diploma']))->assertForbidden();
    }

    public function test_technical_course_history_preview_returns_a_pdf_without_registering_a_document(): void
    {
        $s = $this->scenario();
        $s['assessments'][0]->results()->update(['score' => 7.5]);
        $s['program']->update([
            'professional_profile' => 'Profissional capaz de planejar, projetar e desenvolver produtos de mobiliário, interpretar desenhos técnicos, selecionar matérias-primas e tecnologias, operar equipamentos e acompanhar processos de fabricação. Atua no controle de qualidade, na organização da produção e na gestão de equipes, observando normas técnicas, legislação aplicável, saúde e segurança do trabalho e princípios de sustentabilidade. Pode empreender e atuar em indústrias moveleiras, escritórios de projetos, marcenarias e serviços de consultoria.',
            'professional_practice' => 'Não se aplica.',
        ]);
        $previewViewData = null;
        view()->composer('reports.technical-course-history', function ($view) use (&$previewViewData): void {
            $previewViewData = $view->getData();
        });
        $response = $this->actingAs($s['user'])->get(route('technical-credentials.history.prepare', [
            'enrollment' => $s['enrollment'], 'course_id' => $s['course']->id, 'preview' => 1,
        ]));

        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertSame(1, preg_match_all('/\/Type\s*\/Page\b/', $response->getContent()));
        $this->assertIsArray($previewViewData);
        $html = view('reports.technical-course-history', $previewViewData)->render();
        $this->assertStringContainsString('>7,5</td>', $html);
        $this->assertStringContainsString('>8,0</td>', $html);
        $this->assertDatabaseMissing('issued_documents', ['type' => 'student-academic-history']);
        $this->assertDatabaseCount('credential_registrations', 0);
    }

    public function test_technical_history_reuses_course_details_and_snapshots_them_at_issuance(): void
    {
        $s = $this->scenario();
        $s['student']->update(['school_voter_registration' => '123456789012']);
        $details = [
            'professional_profile' => 'Forma profissionais técnicos em móveis com competências de projeto e produção.',
            'professional_practice' => 'Prática profissional supervisionada de 120 horas.',
        ];
        $this->actingAs($s['user'])->put(route('technical-programs.update', $s['program']), [
            'school_id' => $s['school']->id,
            'name' => $s['program']->name,
            'graduate_title' => $s['program']->graduate_title,
            'offer_modes' => $s['program']->offer_modes,
            'active' => 1,
        ] + $details)->assertRedirect();
        $this->assertDatabaseHas('technical_programs', $details + ['id' => $s['program']->id]);

        $parameters = ['enrollment' => $s['enrollment'], 'course_id' => $s['course']->id];
        $this->get(route('technical-credentials.history.prepare', $parameters))->assertOk()
            ->assertSee(route('technical-programs.edit', $s['program']))
            ->assertDontSee('name="professional_profile"', false)
            ->assertDontSee('name="professional_practice"', false);
        $previewPayload = null;
        $previewViewData = null;
        view()->composer('reports.technical-course-history', function ($view) use (&$previewPayload, &$previewViewData): void {
            $previewViewData = $view->getData();
            $previewPayload = $view->getData()['issuedDocument']->payload;
        });
        $this->get(route('technical-credentials.history.prepare', $parameters + ['preview' => 1]))->assertOk();
        $this->assertSame($details['professional_profile'], $previewPayload['professional_profile']);
        $this->assertSame($details['professional_practice'], $previewPayload['professional_practice']);
        $this->assertIsArray($previewViewData);
        $html = view('reports.technical-course-history', $previewViewData)->render();
        $this->assertStringContainsString('Dados do curso', $html);
        $this->assertStringContainsString('Perfil profissional e prática', $html);
        $this->assertStringContainsString($details['professional_profile'], $html);
        $this->assertStringContainsString('class="course-rows"', $html);
        $this->assertStringContainsString('class="signatures"', $html);
        $this->assertStringContainsString('class="signature-line"', $html);

        $historyBook = app(CredentialRegistry::class)->open($s['user'], [
            'school_id' => $s['school']->id, 'kind' => 'history', 'identifier' => 'HIST-TÉCNICO-2025',
            'reference_year' => 2025, 'first_number' => 1, 'first_folio' => 1,
            'opened_on' => '2025-01-01', 'opening_term' => 'Livro de históricos técnicos para teste.',
        ]);
        $this->post(route('technical-credentials.history.register', $parameters), [
            'registry_book_id' => $historyBook->id,
            'issuance_token' => (string) Str::uuid(),
            'signature_mode' => 'physical',
        ])->assertRedirectContains('/livro-digital/registros/');

        $document = IssuedDocument::sole();
        $this->assertSame($details['professional_profile'], $document->payload['professional_profile']);
        $this->assertSame($details['professional_practice'], $document->payload['professional_practice']);
        $s['program']->update(['professional_profile' => 'Perfil revisado.', 'professional_practice' => 'Sem estágio.']);
        $this->assertSame($details['professional_profile'], $document->fresh()->payload['professional_profile']);
        $this->assertSame($details['professional_practice'], $document->fresh()->payload['professional_practice']);
    }

    public function test_technical_history_cannot_be_issued_until_course_details_are_filled_in(): void
    {
        $s = $this->scenario();
        $historyBook = app(CredentialRegistry::class)->open($s['user'], [
            'school_id' => $s['school']->id, 'kind' => 'history', 'identifier' => 'HIST-TÉCNICO-2025',
            'reference_year' => 2025, 'first_number' => 1, 'first_folio' => 1,
            'opened_on' => '2025-01-01', 'opening_term' => 'Livro de históricos técnicos para teste.',
        ]);
        $this->actingAs($s['user'])->get(route('technical-credentials.history.prepare', [
            'enrollment' => $s['enrollment'], 'course_id' => $s['course']->id,
        ]))->assertOk()->assertSee('Preencha o perfil profissional e a prática ou estágio')
            ->assertSee('disabled', false);
        $this->actingAs($s['user'])->post(route('technical-credentials.history.register', [
            'enrollment' => $s['enrollment'], 'course_id' => $s['course']->id,
        ]), [
            'registry_book_id' => $historyBook->id,
            'issuance_token' => (string) Str::uuid(),
            'signature_mode' => 'physical',
        ])->assertSessionHasErrors('document');
        $this->assertDatabaseCount('issued_documents', 0);
        $this->assertDatabaseCount('credential_registrations', 0);
    }

    public function test_technical_history_error_identifies_blocking_module_and_official_data(): void
    {
        $s = $this->scenario();
        $s['program']->update([
            'professional_profile' => 'Perfil profissional de teste.',
            'professional_practice' => 'Prática não aplicável.',
        ]);
        $s['assessments'][0]->results()->update(['score' => 5]);
        $s['student']->update(['birth_city' => null]);
        $historyBook = app(CredentialRegistry::class)->open($s['user'], [
            'school_id' => $s['school']->id, 'kind' => 'history', 'identifier' => 'HIST-TÉCNICO-2025',
            'reference_year' => 2025, 'first_number' => 1, 'first_folio' => 1,
            'opened_on' => '2025-01-01', 'opening_term' => 'Livro de históricos técnicos para teste.',
        ]);
        $parameters = ['enrollment' => $s['enrollment'], 'course_id' => $s['course']->id];
        $url = route('technical-credentials.history.prepare', $parameters);

        $this->actingAs($s['user'])->from($url)->post(route('technical-credentials.history.register', $parameters), [
            'registry_book_id' => $historyBook->id,
            'issuance_token' => (string) Str::uuid(),
            'signature_mode' => 'physical',
        ])->assertSessionHasErrors('document');

        $this->get($url)->assertOk()
            ->assertSee('Emissão do histórico técnico bloqueada')
            ->assertSee('Introdução à Marcenaria')
            ->assertSee('Desenho Técnico I: média inferior a seis.')
            ->assertSee('Dados oficiais pendentes: naturalidade.')
            ->assertDontSee('Confira a conclusão dos módulos, a identificação do estudante e os dados oficiais do curso.');
        $this->assertDatabaseCount('issued_documents', 0);
        $this->assertDatabaseCount('credential_registrations', 0);
    }

    public function test_certificate_preview_is_unlimited_before_completion_or_approval_without_registering_an_issuance(): void
    {
        $s = $this->scenario();
        $url = route('technical-credentials.preview', ['enrollment' => $s['enrollment'], 'kind' => 'certificate', 'module_key' => $s['program']->modules[0]['key']]);
        $response = $this->actingAs($s['user'])->get($url)->assertOk();
        $this->assertSame(2, preg_match_all('/\/Type\s*\/Page\b/', $response->getContent()));
        $this->assertDatabaseCount('issued_documents', 0);
        if (is_dir('/setup')) {
            file_put_contents('/setup/technical-real-certificate-preview.pdf', $response->getContent());
        }
        $this->travelTo(now()->setDate(2025, 3, 30));
        $this->get($url)->assertOk();
        $this->travelTo(now()->setDate(2026, 11, 17));
        $s['assessments'][0]->results()->update(['score' => 5]);
        $this->get($url)->assertOk();
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_school_filter_keeps_programs_and_creation_scoped_to_an_accessible_school(): void
    {
        $s = $this->scenario();
        $second = School::create(['name' => 'Outra unidade acessível']);
        $s['user']->person->schoolRoles()->create(['school_id' => $second->id, 'role' => PersonSchoolRole::ROLE_MANAGER, 'active' => true]);
        $other = TechnicalProgram::create(['school_id' => $second->id, 'name' => 'Curso técnico exclusivo da outra unidade',
            'graduate_title' => 'Técnico de teste', 'modules' => $s['program']->modules, 'active' => true]);
        $this->actingAs($s['user']->fresh())->get(route('technical-programs.index'))->assertOk()->assertSee($s['program']->name)->assertSee($other->name);
        $this->get(route('courses.index', ['school_id' => $s['school']->id]))->assertOk()
            ->assertSee($s['program']->name)->assertDontSee($other->name)
            ->assertSee(route('technical-programs.create', ['school_id' => $s['school']->id]));
        $this->get(route('schools.academic-years.index', $s['school']))->assertOk()
            ->assertSee(route('courses.index', ['school_id' => $s['school']->id]));
        $foreign = School::create(['name' => 'Unidade fora da gestão']);
        $this->get(route('technical-programs.index', ['school_id' => $foreign->id]))->assertForbidden();
        $this->get(route('technical-programs.create', ['school_id' => $foreign->id]))->assertForbidden();
    }

    public function test_course_offers_are_checked_options_and_arbitrary_modes_are_rejected(): void
    {
        $s = $this->scenario();
        $data = ['school_id' => $s['school']->id, 'name' => 'Curso novo', 'graduate_title' => 'Técnico novo', 'offer_modes' => ['presencial']];
        $this->actingAs($s['user'])->post(route('technical-programs.store'), $data)->assertSessionHasErrors('offer_modes.0');
        $this->assertDatabaseCount('technical_programs', 1);
    }

    public function test_components_must_exist_in_the_area_of_the_saved_course(): void
    {
        $s = $this->scenario();
        $area = KnowledgeArea::create(['name' => 'Outra área técnica', 'active' => true]);
        $entry = HistoryCurriculumComponent::create(['name' => 'Componente de outra área', 'knowledge_area_id' => $area->id, 'education_stage' => 'tecnico', 'formation' => 'Formação Técnica Profissional']);
        $data = $s['program']->toArray();
        $data['modules'][0]['components'][0]['catalog_component_id'] = $entry->id;
        $this->actingAs($s['user'])->put(route('technical-programs.update', $s['program']), $data)->assertSessionHasErrors('modules.0.components.0.catalog_component_id');
        $this->assertSame($s['program']->modules[0]['components'][0]['catalog_component_id'], $s['program']->fresh()->modules[0]['components'][0]['catalog_component_id']);
    }

    public function test_school_data_is_read_from_the_school_and_never_from_course_copies(): void
    {
        $s = $this->scenario();
        $s['school']->update(['address' => 'Rua Nova da Escola', 'number' => '100', 'maintainer' => 'Mantenedora da ficha da escola']);
        $s['program']->update(['front_address' => 'Endereço duplicado antigo', 'maintainer' => 'Mantenedora duplicada antiga']);
        $data = $s['program']->fresh()->documentData();
        $this->assertStringContainsString('Rua Nova da Escola, 100', $data['front_address']);
        $this->assertStringNotContainsString('duplicado', $data['front_address']);
        $this->assertSame('Mantenedora da ficha da escola', $data['maintainer']);
    }

    public function test_area_authorization_comes_from_the_course_and_respects_the_document_school(): void
    {
        $s = $this->scenario();
        $s['area']->update(['subtitle' => 'Ato antigo escrito na área']);
        $s['program']->update(['authorization_act' => 'Ato 999/2026 — Autorização atual', 'official_gazette_reference' => 'DOE de referência']);
        $other = School::create(['name' => 'Outra instituição']);
        TechnicalProgram::create(['school_id' => $other->id, 'knowledge_area_id' => $s['area']->id, 'name' => 'Curso de outra escola', 'graduate_title' => 'Técnico em Móveis', 'modules' => [], 'offer_modes' => ['subsequente'], 'authorization_act' => 'Ato exclusivo de outra escola']);
        $html = view('partials.knowledge-area-label', ['labelArea' => $s['area']->fresh(), 'labelSchoolId' => $s['school']->id])->render();
        $this->assertStringContainsString('Ato 999/2026', $html);
        $this->assertStringContainsString('DOE de referência', $html);
        $this->assertStringNotContainsString('Ato antigo', $html);
        $this->assertStringNotContainsString('Ato exclusivo', $html);
        $this->assertStringContainsString('Ato 999/2026', $s['course']->fresh()->conciseRegulatoryReference());
    }

    public function test_catalog_rename_is_reflected_in_course_components_and_preserves_grades(): void
    {
        $s = $this->scenario();
        $entry = HistoryCurriculumComponent::findOrFail($s['program']->modules[0]['components'][0]['catalog_component_id']);
        $s['user']->person->schoolRoles()->create(['role' => PersonSchoolRole::ROLE_ADMINISTRATOR, 'active' => true]);
        $grades = DiaryAssessmentResult::orderBy('id')->get()->toArray();
        app(HistoryCurriculumRenamer::class)->rename($entry->id, 'Desenho Técnico Inicial', $s['user']->fresh());
        $this->assertSame('Desenho Técnico Inicial', $s['program']->fresh()->modules[0]['components'][0]['name']);
        $this->assertSame($grades, DiaryAssessmentResult::orderBy('id')->get()->toArray());
    }

    public function test_digital_diploma_receives_real_sistec_reference_and_retries_do_not_consume_another_record(): void
    {
        $s = $this->scenario();
        $this->completeHighSchool($s);
        $registry = app(CredentialRegistry::class);
        $book = $this->diplomaBook($s);
        $data = $this->diplomaFields($s, $book->id);
        $missing = $data;
        unset($missing['sistec_code']);
        $this->actingAs($s['user'])->post($this->storeUrl($s), $missing)->assertSessionHasErrors('sistec_code');
        $first = $this->post($this->storeUrl($s), $data);
        $entry = CredentialRegistration::sole();
        $entryUrl = route('credential-registry.entry', $entry);
        $first->assertRedirect($entryUrl);
        $this->post($this->storeUrl($s), $data)->assertRedirect($entryUrl);
        $this->get($entryUrl)->assertOk()->assertSee('Assinar digitalmente e arquivar')->assertSee('arts. 38 e 39');
        $this->assertDatabaseCount('issued_documents', 1);
        $this->assertDatabaseCount('credential_registrations', 1);
        $this->assertSame('SISTEC-TESTE-0001', $entry->sistec_code);
        $this->assertSame(3, $entry->files()->count());
        $this->assertArrayHasKey('authorization_act', $entry->snapshot['offer_files']);
        $this->assertDatabaseCount('school_archive_versions', 1);
        $this->assertSame('1', $entry->snapshot['registration']['registry_number']);
        $this->assertSame('Diretora de Teste', $entry->snapshot['registration']['director_name']);
        $this->assertTrue($registry->integrity($book->fresh()));
        $before = $book->fresh()->next_number;
        $this->get(route('technical-credentials.preview', ['enrollment' => $s['enrollment'], 'kind' => 'diploma']))->assertOk();
        $this->assertSame($before, $book->fresh()->next_number);
    }

    public function test_class_review_collects_simultaneous_blockers_without_registering_any_document(): void
    {
        $s = $this->scenario();
        $review = app(\App\Support\TechnicalDocumentReview::class);
        $s['student']->update(['school_cin_confirmed' => false]);
        $row = $review->inspect($review->roster($s['class'], $s['course'])->sole(), $s['course']);
        $this->assertArrayHasKey('school_voter_registration', $row['identity']);
        $this->assertArrayHasKey('school-cin-confirmed', $row['identity']);
        $this->assertContains('perfil profissional do curso', $row['missing']);
        $this->assertContains('Conclusão do Ensino Médio ainda não cadastrada.', $row['reasons']);
        $this->assertFalse($row['history_ready']);
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_technical_class_uses_the_central_class_picker_and_checks_the_course_and_school(): void
    {
        $s = $this->scenario();
        $url = route('technical-class.show', [$s['class'], $s['course']]);
        $foreign = $this->manager(School::create(['name' => 'Outra escola']));
        $this->actingAs($foreign);
        $type = ['type' => 'technical-class-credentials'];
        $target = $type + ['target_id' => $s['class']->id, 'technical_course_id' => $s['course']->id];
        $this->getJson(route('document-issuance.targets', $type))->assertOk()->assertJsonCount(0, 'targets');
        $this->get(route('document-issuance.issue', $target))->assertNotFound();
        $central = route('document-issuance.index', $type);
        $this->actingAs($s['user'])->get(route('technical-class.index'))->assertRedirect($central);
        $page = $this->get($central)->assertOk()->assertSee('Históricos e diplomas por turma')
            ->assertDontSee(route('technical-class.index'), false);
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//optgroup[@label="Turma e diário"]/option[@value="technical-class-credentials" and @data-target-kind="class" and @selected]')->length);
        $s['class']->update(['name' => 'Turma A']);
        $s['year']->classes()->create(['name' => 'Turma regular', 'active' => true]);
        $this->getJson(route('document-issuance.targets', $type))->assertOk()->assertJsonCount(1, 'targets')
            ->assertJsonPath('targets.0.id', $s['class']->id)->assertJsonPath('targets.0.technical_course_id', $s['course']->id);
        $this->getJson(route('document-issuance.targets', $type + ['q' => 'Móveis', 'reference_year' => 2025, 'school_id' => $s['school']->id]))
            ->assertOk()->assertJsonPath('targets.0.title', 'Técnico em Móveis · Turma A');
        $this->getJson(route('document-issuance.targets', $type + ['reference_year' => 2024]))->assertOk()->assertJsonCount(0, 'targets');
        $this->get(route('document-issuance.issue', array_replace($target, ['technical_course_id' => 9999])))->assertNotFound();
        $this->get(route('document-issuance.issue', $target))->assertRedirect($url);
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_technical_class_checks_permissions_and_shows_the_whole_checklist_without_issuing(): void
    {
        $s = $this->scenario();
        $url = route('technical-class.show', [$s['class'], $s['course']]);
        $foreign = $this->manager(School::create(['name' => 'Outra escola']));
        $this->actingAs($foreign)->get($url)->assertForbidden();
        $this->postJson(route('technical-class.issue', [$s['class'], $s['course'], $s['enrollment'], 'history']))->assertForbidden();
        $this->actingAs($s['user']);
        $this->get($url)->assertOk()->assertSee('Título de eleitor')->assertSee('Conclusão do Ensino Médio')->assertSee('Lista para a secretaria');
        $this->get($url.'?etapa=lista')->assertOk()->assertSee($s['student']->full_name)->assertSee('Título de eleitor')
            ->assertDontSee($s['student']->cpf)->assertSee('perfil profissional');
        $this->postJson(route('technical-class.issue', [$s['class'], $s['course'], $s['enrollment'], 'history']), ['confirm_batch' => 1])
            ->assertUnprocessable();
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_technical_class_rejects_a_different_class_and_course(): void
    {
        $s = $this->scenario();
        $other = $s['year']->classes()->create(['name' => 'Outra turma', 'active' => true]);
        $other->courses()->attach($s['course']);
        $this->actingAs($s['user'])->postJson(route('technical-class.issue',
            [$other, $s['course'], $s['enrollment'], 'history']), ['confirm_batch' => 1])->assertNotFound();
        $this->get(route('technical-class.original', [$other, $s['course'], $s['enrollment'], 'diploma']))->assertNotFound();
        $other->courses()->detach();
        $this->get(route('technical-class.show', [$other, $s['course']]))->assertNotFound();
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_two_diplomas_share_the_same_act_and_backup_but_never_a_students_history(): void
    {
        $s = $this->scenario();
        $this->completeHighSchool($s);
        $book = $this->diplomaBook($s);
        $data = $this->diplomaFields($s, $book->id);
        $this->actingAs($s['user'])->post($this->storeUrl($s), $data)->assertRedirectContains('/livro-digital/registros/');
        $first = $book->registrations()->sole();

        $second = $s['student']->replicate(['cpf', 'institutional_email']);
        $second->full_name = 'Outro Estudante de Teste';
        $second->cpf = '52998224725';
        $second->save();
        $enrollment = $s['class']->enrollments()->create(['person_id' => $second->id, 'enrolled_at' => '2025-02-01', 'status' => 'matriculado', 'type' => 'regular']);
        $enrollment->courses()->attach($s['course'], ['technical_offer_form' => 'subsequente']);
        foreach ($s['assessments'] as $assessment) {
            $assessment->results()->create(['student_enrollment_id' => $enrollment->id, 'score' => 8]);
        }
        foreach (DiaryAttendanceRecord::where('school_class_id', $s['class']->id)->get() as $record) {
            $record->entries()->create(['student_enrollment_id' => $enrollment->id, 'status' => 'presente', 'attended_lessons' => 2, 'lesson_presence' => [true, true]]);
        }
        $fields = $this->diplomaFields($s, $book->id);
        unset($fields['history_pdf'], $fields['high_school_certificate']);
        $fields['sistec_code'] = 'SISTEC-TESTE-0002';
        $url = route('technical-credentials.store', $enrollment);
        $this->post($url, $fields)->assertSessionHasErrors('history_pdf');
        $fields['history_pdf'] = UploadedFile::fake()->createWithContent('externo.pdf', "%PDF-1.4\nOutra via externa");
        $this->post($url, $fields)->assertRedirectContains('/livro-digital/registros/');
        $last = $book->registrations()->latest('id')->first();
        $this->assertSame(2, $book->registrations()->count());
        $this->assertEquals($first->snapshot['offer_files'], $last->snapshot['offer_files']);
        $this->assertDatabaseCount('school_archive_versions', 1);
        $this->assertSame(0, $book->files()->where('kind', 'authorization_act')->count());
        $this->assertSame(2, $book->files()->where('kind', 'signed_course_history')->count());
        $backup = app(CredentialBookArchive::class)->backup($book, $s['user']);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($backup->file_path)));
        $shared = collect(range(0, $zip->numFiles - 1))->filter(fn ($i) => str_starts_with($zip->getNameIndex($i), 'ofertas/'));
        $this->assertCount(1, $shared);
        $zip->close();
    }

    public function test_offer_documents_are_versioned_once_per_class_and_offer_and_linked_to_the_individual_diploma(): void
    {
        $s = $this->scenario();
        $book = $this->diplomaBook($s, false);
        $s['student']->update(['school_voter_registration' => '123456789012']);
        $s['program']->update(['professional_profile' => 'Perfil do curso.', 'professional_practice' => 'Prática profissional.']);
        $params = [$s['program'], $s['course'], $s['class']];
        $url = route('technical-programs.documents', $params);
        $this->actingAs($s['user'])->get(route('technical-programs.edit', $s['program']))->assertOk()
            ->assertSee('Documentos por turma')->assertSee($url, false);
        $scope = $this->get($url)->assertOk()->viewData('scope');
        $upload = fn ($content) => $this->post(route('technical-programs.documents.store', $params), [
            'scope' => $scope, 'document_date' => '2025-01-28', 'kind' => 'authorization_act',
            'pdf' => UploadedFile::fake()->createWithContent('ato.pdf', "%PDF-1.4\n".$content),
        ]);
        $upload('Ato original')->assertRedirect($url);
        $upload('Ato original')->assertRedirect($url);
        $this->assertDatabaseCount('school_archive_versions', 1);
        $reference = $this->get($url)->assertSee('Conferir PDF')->viewData('offerFiles')['authorization_act'];
        $this->get(route('technical-class.show', [$s['class'], $s['course']]))->assertOk()
            ->assertSee('ato arquivado')->assertSee('Salvar na matrícula');
        $this->get(route('classes.enrollments.index', $s['class']))->assertOk()
            ->assertSee('Salvar na matrícula')->assertSee(route('enrollments.technical-offer', $s['enrollment']), false);
        $this->patch(route('enrollments.technical-offer', $s['enrollment']), [
            'technical_offer_forms' => [$s['course']->id => 'subsequente'],
        ])->assertSessionHasNoErrors();
        $this->assertSame('subsequente', $s['enrollment']->fresh()->courses->first()->pivot->technical_offer_form);

        $registry = app(CredentialRegistry::class);
        $historyBook = $registry->open($s['user'], ['school_id' => $s['school']->id, 'kind' => 'history', 'identifier' => 'H/2026',
            'reference_year' => 2026, 'first_number' => 1, 'first_folio' => 1, 'opened_on' => '2026-01-01', 'opening_term' => 'Abertura do livro de teste.']);
        $this->postJson(route('technical-class.issue', [$s['class'], $s['course'], $s['enrollment'], 'history']),
            ['confirm_batch' => 1, 'signature_mode' => 'digital', 'registry_book_id' => $historyBook->id, 'issuance_token' => (string) Str::uuid()])->assertOk();
        $history = IssuedDocument::sole();
        $fields = $this->diplomaFields($s, $book->id);
        unset($fields['history_pdf'], $fields['high_school_certificate']);
        $this->post($this->storeUrl($s), $fields)->assertSessionHasErrors('history_pdf');
        $registry->storeFile($historyBook, $history->registration, $s['user'], 'physical_signed', "%PDF-1.4\nVia assinada");
        $this->get($this->prepareUrl($s))->assertOk()->assertSee('Histórico assinado vinculado automaticamente')
            ->assertDontSee('name="history_pdf"', false)->assertDontSee('name="authorization_pdf"', false)
            ->assertSee('uso automático');
        $this->post($this->storeUrl($s), $fields + ['offer_hashes' => ['authorization_act' => str_repeat('0', 64)]])
            ->assertSessionHasErrors('authorization_pdf');
        $this->post($this->storeUrl($s), $fields)->assertRedirectContains('/livro-digital/registros/');
        $entry = IssuedDocument::where('type', 'technical-course-diploma')->sole()->registration;
        $this->assertSame($history->registration->id, $entry->snapshot['history_registration_id']);
        $this->assertEquals($reference, $entry->snapshot['offer_files']['authorization_act']);
        $this->assertFalse($entry->files()->whereIn('kind', ['signed_course_history', 'authorization_act'])->exists());
        $this->assertDatabaseCount('school_archive_versions', 1);
        $upload('Nova versão')->assertRedirect($url);
        $this->assertDatabaseCount('school_archive_versions', 2);
        $service = app(TechnicalCredentialEvidence::class);
        $this->assertSame("%PDF-1.4\nAto original", $service->bytes($s['school']->id, $entry->snapshot['offer_files']['authorization_act']));
        $this->assertSame(2, $this->get($url)->viewData('offerFiles')['authorization_act']['number']);
        $backup = app(CredentialBookArchive::class)->backup($book, $s['user']);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($backup->file_path)));
        $this->assertSame("%PDF-1.4\nAto original", $zip->getFromName('ofertas/'.$reference['sha256'].'.pdf'));
        $zip->close();
        $this->get(route('credential-registry.entry', $entry))->assertOk()->assertSee($service->url($reference), false);
        $other = $s['year']->classes()->create(['name' => 'Outra turma', 'active' => true]);
        $other->courses()->attach($s['course']);
        $this->assertSame([], $service->current($other, $s['course']));
        $s['program']->update(['authorization_act' => 'Ato novo']);
        $this->assertSame([], $this->get($url)->viewData('offerFiles'));
        $upload('Desatualizado')->assertSessionHasErrors('pdf');
        $this->assertDatabaseCount('school_archive_versions', 2);
    }

    public function test_technical_class_registers_only_complete_histories_then_requires_signature_before_diploma_and_print(): void
    {
        $s = $this->scenario();
        $s['student']->update(['school_voter_registration' => '123456789012']);
        $s['program']->update(['professional_profile' => 'Perfil técnico completo.', 'professional_practice' => 'Prática na oficina.']);
        $s['enrollment']->courses()->updateExistingPivot($s['course']->id, ['technical_offer_form' => 'subsequente']);
        $registry = app(CredentialRegistry::class);
        $historyBook = $registry->open($s['user'], ['school_id' => $s['school']->id, 'kind' => 'history', 'identifier' => 'H/2026',
            'reference_year' => 2026, 'first_number' => 1, 'first_folio' => 1, 'opened_on' => '2026-01-01', 'opening_term' => 'Abertura do livro de teste.']);
        $params = [$s['class'], $s['course'], $s['enrollment']];
        $url = route('technical-class.show', [$s['class'], $s['course']]);
        $history = route('technical-class.issue', [...$params, 'history']);
        $diploma = route('technical-class.issue', [...$params, 'diploma']);
        $this->actingAs($s['user'])->get($url.'?etapa=historicos')->assertOk()->assertSee('Registrar históricos selecionados');
        $data = ['signature_mode' => 'digital', 'registry_book_id' => $historyBook->id, 'issuance_token' => (string) Str::uuid()];
        $this->postJson($history, $data)->assertUnprocessable();
        $data['confirm_batch'] = 1;
        $this->postJson($history, $data)->assertOk()->assertJsonStructure(['entry']);
        $this->postJson($history, $data)->assertUnprocessable();
        $document = IssuedDocument::sole();
        $this->assertNull($document->payload['module_key']);
        $this->assertTrue($document->payload['course_transcript']);
        $this->assertSame(2, $historyBook->fresh()->next_number);
        $this->get($url)->assertOk()->assertSee('Aguardando assinatura');
        $fields = $this->diplomaFields($s, $this->diplomaBook($s)->id) + ['confirm_batch' => 1];
        unset($fields['history_pdf'], $fields['high_school_certificate']);
        $this->postJson($diploma, $fields)->assertUnprocessable();
        $registry->storeFile($historyBook, $document->registration, $s['user'], 'physical_signed', "%PDF-1.4\nVia assinada de teste");
        $s['student']->update(['school_cin_confirmed' => false, 'school_voter_registration' => null]);
        $this->get($url)->assertOk()->assertSee('Pronto para diploma')->assertDontSee('Título de eleitor')->assertDontSee('CIN ou documento oficial com foto válido');
        $this->get($url.'?etapa=diplomas')->assertOk()->assertSee('Código SISTEC')->assertSee('Registrar diplomas selecionados')
            ->assertDontSee('name="high_school_certificate"', false)
            ->assertDontSee('name="authorization_pdf"', false)->assertSee('uso automático');
        $this->postJson($diploma, $fields)->assertOk()->assertJsonStructure(['entry']);
        $this->postJson($diploma, $fields)->assertUnprocessable();
        $diplomaDoc = IssuedDocument::where('type', 'technical-course-diploma')->sole();
        $this->assertSame('matricula_subsequente', $diplomaDoc->payload['high_school_review']['source']);
        $this->assertSame($document->registration->id, $diplomaDoc->payload['history_registration_id']);
        $this->get($url.'?etapa=imprimir')->assertOk()->assertSee('Imprimir diplomas');
        $pdf = route('technical-class.original', [...$params, 'diploma']);
        $this->get($pdf)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertDatabaseCount('credential_registrations', 2);
        $diplomaDoc->update(['revoked_at' => now()]);
        $this->get($pdf)->assertNotFound();
    }

    public function test_technical_class_counts_fifteen_days_from_the_last_high_school_period_only_with_full_approval(): void
    {
        $s = $this->scenario();
        $s['class']->update(['name' => '2025-2026']);
        $year = $s['school']->academicYears()->create(['name' => 'Ensino Médio', 'reference_year' => 2026,
            'starts_at' => '2026-02-01', 'ends_at' => '2026-12-31', 'class_hour_minutes' => 50,
            'minimum_attendance_percentage' => 80, 'passing_points' => 7, 'active' => true]);
        $period = $year->periods()->create(['position' => 1, 'name' => 'Último período', 'starts_at' => '2026-02-01', 'ends_at' => '2026-12-22']);
        $course = $year->courses()->create(['name' => '3º Ano', 'stage' => 'medio', 'class_hour_minutes' => 50]);
        $class = $year->classes()->create(['name' => '3º Ano', 'active' => true]);
        $class->courses()->attach($course);
        $student = $class->enrollments()->create(['person_id' => $s['student']->id, 'enrolled_at' => '2026-02-01',
            'status' => 'matriculado', 'type' => 'regular']);
        $student->courses()->attach($course);
        $component = $course->components()->create(['name' => 'Língua Portuguesa', 'active' => true,
            'workload_hours' => 60, 'starts_period_id' => $period->id, 'ends_period_id' => $period->id]);
        $ids = ['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id];
        $assessment = DiaryAssessment::create($ids + ['title' => 'Final', 'assessment_date' => '2026-12-01']);
        $result = $assessment->results()->create(['student_enrollment_id' => $student->id, 'score' => 8]);
        $call = DiaryAttendanceRecord::create($ids + ['class_date' => '2026-11-01', 'lesson_count' => 4]);
        $mark = $call->entries()->create(['student_enrollment_id' => $student->id, 'status' => 'presente',
            'attended_lessons' => 4, 'lesson_presence' => [true, true, true, true]]);
        $evaluate = fn () => app(\App\Support\TechnicalCredentialEligibility::class)->evaluate($s['enrollment']->fresh(), $s['course']->fresh());
        $this->travelTo(now()->setDate(2026, 12, 6)->setTime(12, 0));
        $this->assertFalse($evaluate()['final']);
        $this->travelTo(now()->setDate(2026, 12, 7)->setTime(12, 0));
        $state = $evaluate();
        $this->assertSame('2026-12-07', $state['high_school_review']['date'] ?? null, json_encode($state['high_school_review']));
        $this->assertTrue($state['final']);
        $this->actingAs($s['user'])->get(route('technical-class.show', [$s['class'], $s['course'], 'etapa' => 'lista']))
            ->assertOk()->assertSee('07/12/2026');
        $result->update(['score' => 6]);
        $this->assertFalse($evaluate()['final']);
        $result->update(['score' => 8]);
        $mark->update(['attended_lessons' => 3, 'lesson_presence' => [true, true, true, false]]);
        $this->assertFalse($evaluate()['final']);
        $mark->update(['attended_lessons' => 4, 'lesson_presence' => [true, true, true, true]]);
        $student->update(['final_result_status' => 'dependencia']);
        $this->assertFalse($evaluate()['final']);
        $student->update(['final_result_status' => null]);
        $result->delete();
        $this->assertFalse($evaluate()['final']);
        $this->assertNull($year->fresh()->closed_at);
        $this->assertNull($student->fresh()->final_result_status);
        $this->assertDatabaseCount('issued_documents', 0);
    }

    private function diplomaBook(array $s, bool $withAct = true): CredentialBook
    {
        $s['program']->update(['authorization_starts_at' => '2025-01-28', 'authorization_ends_at' => '2029-01-28', 'official_gazette_reference' => 'DOE fictício nº 28.918']);

        if ($withAct) {
            $archive = app(TechnicalCredentialEvidence::class);
            $course = $s['course']->fresh();
            $archive->save($s['user'], $s['class'], $course, 'authorization_act',
                UploadedFile::fake()->createWithContent('ato.pdf', "%PDF-1.4\nAto oficial"), $archive->scopeKey($course), '2025-01-28');
        }

        return app(CredentialRegistry::class)->open($s['user'], ['school_id' => $s['school']->id, 'kind' => 'diploma',
            'identifier' => 'D/2026', 'reference_year' => 2026, 'first_number' => 1, 'first_folio' => 1,
            'opened_on' => '2026-11-01', 'opening_term' => 'Abertura do livro para testes.']);
    }

    private function diplomaFields(array $s, int $bookId): array
    {
        $data = $this->fields($s) + ['registry_book_id' => $bookId, 'evidence_reviewed' => true,
            'title_gender' => 'masculine', 'issuance_token' => (string) Str::uuid()];
        foreach (['sistec_proof', 'high_school_certificate', 'history_pdf'] as $field) {
            $data[$field] = UploadedFile::fake()->createWithContent($field.'.pdf', "%PDF-1.4\nComprovante de teste ".$field);
        }

        return $data;
    }

    private function completeHighSchool(array $s): void
    {
        $history = $s['student']->academicHistories()->create(['school_id' => $s['school']->id, 'title' => 'Ensino Médio', 'education_stage' => 'medio', 'stage' => 'Ensino Médio']);
        $history->years()->create(['position' => 1, 'source' => 'external', 'label' => '3º Ano', 'grade_number' => 3, 'year' => '2024', 'final_result' => 'Aprovado']);
    }

    private function fields(array $s, string $kind = 'diploma'): array
    {
        $fields = ['kind' => $kind, 'course_id' => $s['course']->id, 'module_key' => $s['program']->modules[0]['key'],
            'sistec_code' => 'SISTEC-TESTE-0001', 'registry_number' => '123', 'registry_book' => '01', 'registry_folio' => '12', 'registered_by' => 'Responsável Fictício',
            'secretary_name' => 'Secretária Fictícia', 'director_name' => 'Diretor Fictício', 'issued_place' => 'Jarudore, Poxoréu-MT',
            'registration_date' => now('America/Cuiaba')->toDateString(), 'issued_date' => now('America/Cuiaba')->toDateString(), 'observations' => ''];

        return $kind === 'certificate' ? $fields + ['registry_book_id' => $s['certificateBook']->id, 'evidence_reviewed' => true,
            'issuance_token' => (string) Str::uuid(),
            'sistec_proof' => UploadedFile::fake()->createWithContent('sistec.pdf', "%PDF-1.4\nComprovante do SISTEC"),
            'history_pdf' => UploadedFile::fake()->createWithContent('historico.pdf', "%PDF-1.4\nHistórico assinado de teste")] : $fields;
    }

    private function prepareUrl(array $s): string
    {
        return route('technical-credentials.prepare', ['enrollment' => $s['enrollment'], 'kind' => 'diploma']);
    }

    private function storeUrl(array $s): string
    {
        return route('technical-credentials.store', $s['enrollment']);
    }

    private function manager(School $school): User
    {
        $person = Person::create(['full_name' => 'Gestor de Teste '.$school->id, 'cpf' => str_pad((string) $school->id, 11, '0', STR_PAD_LEFT),
            'birth_date' => '1990-01-01', 'birth_city' => 'Poxoréu', 'birth_state' => 'MT', 'nationality' => 'Brasileira', 'mother_name' => 'Maria de Teste',
            'phone' => '(66) 99999-0000', 'address' => 'Rua de Teste', 'city' => 'Poxoréu', 'state' => 'MT', 'postal_code' => '78800-000', 'profile_completed_at' => now(), 'active' => true]);
        $person->schoolRoles()->create(['school_id' => $school->id, 'role' => PersonSchoolRole::ROLE_MANAGER, 'active' => true, 'started_at' => '2020-01-01']);

        return User::factory()->create(['person_id' => $person->id]);
    }

    private function scenario(): array
    {
        Storage::fake('local');
        $this->travelTo(now()->setDate(2026, 11, 17)->setTime(12, 0));
        $school = School::create(['name' => 'Liceu Pedagógico São Francisco de Assis', 'cnpj' => '00.176.974/0001-20', 'city' => 'Poxoréu', 'state' => 'MT', 'active' => true, 'document_authorizations' => ['accreditation' => ['act' => 'Ato escolar de teste', 'published_on' => '2020-01-01', 'starts_on' => '2020-01-01']], 'address' => 'Rua São João', 'number' => 's/nº', 'district' => 'Jarudore', 'postal_code' => '78800-000',
            'maintainer' => 'Centro Técnico Juvenil de Jarudore – CTJJ', 'creation_act' => 'C. 4668 D.O.M.T. 07/11/1990.', 'education_system' => 'SISTEMA ESTADUAL DE ENSINO']);
        $area = KnowledgeArea::create(['name' => 'Técnico em Móveis', 'formation' => 'Itinerário Formativo', 'active' => true]);
        $modules = TechnicalFurnitureProject::modules();
        foreach ($modules as &$module) {
            foreach ($module['components'] as &$definition) {
                $entry = HistoryCurriculumComponent::create(['knowledge_area_id' => $area->id, 'education_stage' => 'tecnico', 'formation' => 'Formação Técnica Profissional', 'name' => $definition['name']]);
                $definition['catalog_component_id'] = $entry->id;
            }
        }
        unset($module,$definition);
        $program = TechnicalProgram::create(['school_id' => $school->id, 'name' => 'Curso Técnico em Móveis', 'graduate_title' => 'Técnico em Móveis', 'knowledge_area_id' => $area->id, 'offer_modes' => ['concomitante', 'subsequente'],
            'technological_axis' => 'Produção Industrial', 'education_mode' => 'Presencial', 'offer_forms' => 'Concomitante e Subsequente',
            'maintainer' => 'Centro Técnico Juvenil de Jarudore – CTJJ', 'creation_act' => 'C. 4668 D.O.M.T. 07/11/1990.', 'authorization_act' => 'Autorização de teste 056/2025',
            'legal_basis' => 'Lei nº 9.394, de 20/12/1996; Lei nº 11.741 de 16/07/2008; e respectivos atos de Autorização de Curso',
            'authorization_starts_at' => '2025-01-28', 'authorization_ends_at' => '2029-01-28', 'official_gazette_reference' => 'DOE fictício nº 28.918',
            'registry_resolution' => 'Resolução nº 249/07 – CEE/MT', 'front_address' => 'Av. São João, s/n. Jarudore, Poxoréu-MT. CEP 78800-000.',
            'back_address' => 'Rua São João, s/n. Jarudore, Poxoréu-MT. CEP 78800-000. Tel.: (66) 99613-6796.',
            'state_heading' => 'ESTADO DE MATO GROSSO', 'education_system' => 'SISTEMA ESTADUAL DE ENSINO', 'modules' => $modules, 'active' => true]);
        $year = AcademicYear::create(['school_id' => $school->id, 'name' => 'Técnico 2025', 'reference_year' => 2025, 'starts_at' => '2025-02-01', 'ends_at' => '2025-12-19', 'class_hour_minutes' => 60, 'minimum_attendance_percentage' => 75, 'passing_points' => 24, 'active' => true]);
        $dates = [['2025-02-01', '2025-03-31'], ['2025-04-01', '2025-06-30'], ['2025-08-01', '2025-12-19']];
        $periods = [];
        foreach ($dates as $i => [$start, $end]) {
            $periods[] = $year->periods()->create(['position' => $i + 1, 'name' => 'Módulo '.($i + 1), 'starts_at' => $start, 'ends_at' => $end]);
        }
        $course = $year->courses()->create(['name' => 'Técnico em Móveis', 'stage' => 'tecnico', 'class_hour_minutes' => 60, 'workload_hours' => 1200, 'technical_program_id' => $program->id]);
        $class = $year->classes()->create(['name' => 'Técnico em Móveis', 'starts_period_id' => $periods[0]->id, 'ends_period_id' => $periods[2]->id, 'active' => true]);
        $class->courses()->attach($course);
        $student = Person::create(['full_name' => 'Estudante Fictício do Modelo', 'cpf' => '12345678909', 'school_cin_confirmed' => true, 'birth_date' => '2007-05-15', 'nationality' => 'Brasileira', 'birth_city' => 'Poxoréu', 'birth_state' => 'MT', 'mother_name' => 'Mãe Fictícia', 'father_name' => 'Pai Fictício', 'active' => true]);
        $enrollment = $class->enrollments()->create(['person_id' => $student->id, 'enrolled_at' => '2025-02-01', 'status' => 'matriculado', 'type' => 'regular']);
        $enrollment->courses()->attach($course, ['technical_offer_form' => 'concomitante']);
        $assessments = [];
        foreach ($program->modules as $i => $module) {
            foreach ($module['components'] as $definition) {
                $period = $periods[$i];
                $component = $course->components()->create(['name' => $definition['name'], 'workload_hours' => $definition['hours'], 'starts_period_id' => $period->id, 'ends_period_id' => $period->id, 'active' => true, 'knowledge_area_id' => $area->id, 'technical_program_component_key' => $definition['key']]);
                $assessment = DiaryAssessment::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'title' => 'Média do módulo', 'assessment_date' => $period->ends_at]);
                $assessment->results()->create(['student_enrollment_id' => $enrollment->id, 'score' => 8]);
                $assessments[] = $assessment;
                $record = DiaryAttendanceRecord::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => $period->ends_at, 'lesson_count' => 2]);
                $record->entries()->create(['student_enrollment_id' => $enrollment->id, 'status' => 'presente', 'attended_lessons' => 2, 'lesson_presence' => [true, true]]);
            }
        }
        $user = $this->manager($school);
        $director = Person::create(['full_name' => 'Diretora de Teste', 'active' => true]);
        $director->schoolRoles()->create(['school_id' => $school->id, 'role' => 'gestor', 'position' => 'diretor', 'active' => true]);
        $user->person->schoolRoles()->create(['school_id' => $school->id, 'role' => 'gestor', 'position' => 'secretário', 'active' => true]);
        $certificateBook = app(CredentialRegistry::class)->open($user, ['school_id' => $school->id, 'kind' => 'certificate',
            'identifier' => 'C/2025', 'reference_year' => 2025, 'first_number' => 1, 'first_folio' => 1,
            'opened_on' => '2025-01-01', 'opening_term' => 'Abertura do livro para testes.']);

        return compact('school', 'program', 'area', 'year', 'course', 'class', 'student', 'enrollment', 'user', 'assessments', 'periods', 'director', 'certificateBook');
    }
}
