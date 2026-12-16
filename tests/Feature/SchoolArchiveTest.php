<?php

namespace Tests\Feature;

use App\Livewire\ScreenListing;
use App\Models\AcademicCourse;
use App\Models\Person;
use App\Models\PersonSchoolRole as Role;
use App\Models\School;
use App\Models\SchoolArchiveDocument;
use App\Models\User;
use App\Support\CredentialRegistry;
use App\Support\SchoolArchiveExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;
use ZipArchive;

class SchoolArchiveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0, 0));
    }

    private function member(School $school, string $role = Role::ROLE_MANAGER, ?string $position = Role::POSITION_SECRETARY): User
    {
        $person = Person::create([
            'full_name' => fake()->name(), 'cpf' => fake()->unique()->numerify('###########'),
            'birth_date' => '1980-01-01', 'nationality' => 'Brasileira', 'birth_city' => 'Poxoréu', 'birth_state' => 'MT',
            'mother_name' => 'Maria de Teste', 'phone' => '66999999999', 'address' => 'Rua de Teste', 'city' => 'Poxoréu',
            'state' => 'MT', 'postal_code' => '78800000', 'profile_completed_at' => now(), 'active' => true,
        ]);
        $person->schoolRoles()->create(['school_id' => $school->id, 'role' => $role, 'position' => $position, 'active' => true]);

        return User::factory()->create(['person_id' => $person->id]);
    }

    private function pdf(string $contents = 'Arquivo original'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('original.pdf', "%PDF-1.4\n".$contents."\n%%EOF");
    }

    private function upload(School $school, array $data = []): SchoolArchiveDocument
    {
        $response = $this->post(route('school-archive.store', $school), $data + [
            'title' => 'Regimento testado', 'category' => 'regiment', 'document_date' => '2026-12-01', 'pdf' => $this->pdf(),
        ])->assertSessionHasNoErrors();
        $document = SchoolArchiveDocument::latest('id')->firstOrFail();
        $response->assertRedirect(route('school-archive.document', $document));

        return $document;
    }

    public function test_archive_versions_are_checked_and_only_the_current_approved_pdf_is_available_to_the_school_community(): void
    {
        $school = School::create(['name' => 'Escola do acervo']);
        $other = School::create(['name' => 'Outra escola']);
        $secretary = $this->member($school);
        $teacher = $this->member($school, Role::ROLE_TEACHER, null);
        $outsider = $this->member($other);

        $this->actingAs($secretary)->get(route('school-archive.schools'))->assertRedirect(route('school-archive.show', $school));
        $this->get(route('school-archive.show', $school))->assertOk()->assertSee('Exportar ZIP');
        $this->get(route('school-archive.create', $school))->assertOk()->assertSee('Arquivar para conferência');
        $record = $this->upload($school);
        $first = $record->latestVersion;
        $oldUrl = route('school-archive.download', [$record, 1]);
        $review = route('school-archive.review', $record);
        $this->get(route('school-archive.documents', $school))->assertOk()->assertSee($record->title);
        $this->get(route('school-archive.document', $record))->assertOk()->assertSee($first->sha256);
        $this->actingAs($teacher)->get($oldUrl)->assertForbidden();
        $this->actingAs($secretary)->patch($review, ['version' => 1, 'status' => 'approved', 'publish' => '1'])->assertSessionHasNoErrors();
        $this->actingAs($teacher)->get(route('school-archive.community'))->assertOk()->assertSee($record->title);
        $this->get($oldUrl)->assertDownload('original.pdf');
        $this->actingAs($outsider)->get($oldUrl)->assertForbidden();
        $this->get(route('school-archive.document', $record))->assertForbidden();
        $this->get(route('school-archive.show', $school))->assertForbidden();

        $this->actingAs($secretary)->post(route('school-archive.version', $record), ['pdf' => $this->pdf('conteúdo atualizado')])->assertSessionHasNoErrors();
        $this->patch($review, ['version' => 1, 'status' => 'approved', 'publish' => '1'])->assertSessionHasErrors('version');
        $this->actingAs($teacher)->get($oldUrl)->assertForbidden();
        $this->actingAs($secretary)->patch($review, ['version' => 2, 'status' => 'approved', 'publish' => '1'])->assertSessionHasNoErrors();
        $this->actingAs($teacher)->get($oldUrl)->assertNotFound();
        $currentUrl = route('school-archive.download', [$record, 2]);
        $this->get($currentUrl)->assertDownload('original.pdf');
        $this->actingAs($secretary)->get($oldUrl)->assertDownload('original.pdf');
        Storage::disk('local')->put($record->fresh()->latestVersion->path, 'corrompido');
        $this->get($currentUrl)->assertStatus(409);
        $this->patch(route('school-archive.withdraw', $record), ['reason' => 'Substituição do ato'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('school_archive_versions', 2);
        $this->assertDatabaseHas('school_archive_events', ['document_id' => $record->id, 'action' => 'withdrawn', 'actor_user_id' => $secretary->id]);
        $this->actingAs($teacher)->get($currentUrl)->assertForbidden();
    }

    public function test_coordination_cannot_consult_or_export_medical_data_and_staff_folders_survive_departure(): void
    {
        $school = School::create(['name' => 'Segurança do acervo']);
        $secretary = $this->member($school);
        $director = $this->member($school, position: Role::POSITION_DIRECTOR);
        $coordinator = $this->member($school, position: Role::POSITION_COORDINATOR);
        $professional = $this->member($school, Role::ROLE_TEACHER, null)->person;
        $professional->schoolRoles()->firstOrFail()->update(['active' => false, 'ended_at' => '2025-12-01']);
        $this->actingAs($secretary);
        $medical = $this->upload($school, ['title' => 'Comprovante clínico restrito', 'category' => 'staff-health', 'person_id' => $professional->id]);
        $common = $this->upload($school, ['title' => 'Diploma profissional', 'category' => 'staff-education', 'person_id' => $professional->id]);
        $folder = route('school-archive.folder', [$school, 'staff', $professional]);

        $this->actingAs($director)->get($folder)->assertOk()->assertSee('Pasta funcional passiva')->assertSee($medical->title);
        $this->actingAs($coordinator)->get($folder)->assertOk()->assertSee($common->title)->assertDontSee($medical->title)->assertDontSee('Atestados médicos');
        $this->get(route('school-archive.download', [$medical, 1]))->assertForbidden();
        $this->get(route('school-archive.document', $medical))->assertForbidden();
        $this->get(route('school-archive.audit', [$school, 'action' => 'version_added']))
            ->assertOk()->assertSee($common->title)->assertDontSee($medical->title);
        $this->post(route('school-archive.version', $medical), ['pdf' => $this->pdf()])->assertForbidden();
        $export = $this->post(route('school-archive.export', $school), ['year' => 2026])
            ->assertDownload('acervo-escola-'.$school->id.'-2026.zip');
        $zip = new ZipArchive;
        $path = $export->baseResponse->getFile()->getPathname();
        $this->assertTrue($zip->open($path));
        $this->assertStringContainsString($common->title, $zip->getFromName('indice.json'));
        $this->assertStringNotContainsString($medical->title, $zip->getFromName('indice.json'));
        $this->assertFalse($zip->locateName('pdfs/'.$medical->id.'/1.pdf'));
        $this->assertNotFalse($zip->locateName('pdfs/'.$common->id.'/1.pdf'));
        $zip->close();
        unlink($path);

        config(['app.key' => 'test-archive-key']);
        $backup = app(SchoolArchiveExport::class)->backup($school);
        $this->assertTrue($zip->open(Storage::disk('local')->path($backup)));
        $this->assertFalse($zip->getFromName('indice.json'));
        $zip->setPassword(hash_hmac('sha256', 'school-archive-backup-v1', 'test-archive-key'));
        $this->assertStringContainsString($medical->title, $zip->getFromName('indice.json'));
        $this->assertSame($medical->latestVersion->sha256, hash('sha256', $zip->getFromName('pdfs/'.$medical->id.'/1.pdf')));
        $zip->close();
        $this->artisan('school-archive:backup', ['--school' => $school->id])->assertSuccessful();
        $this->artisan('school-archive:backup', ['--school' => $school->id, '--daily' => true])->assertSuccessful();
        $files = Storage::disk('local')->files('school-archive-backups/'.$school->id);
        $this->assertCount(3, $files);
        $this->assertContains('school-archive-backups/'.$school->id.'/2026-12-15-automatico.zip', $files);
        $this->artisan('school-archive:backup', ['--school' => $school->id, '--daily' => true])->assertSuccessful();
        $this->assertSame($files, Storage::disk('local')->files('school-archive-backups/'.$school->id));
    }

    public function test_checklist_and_academic_links_remain_scoped_and_searches_reach_beyond_first_page(): void
    {
        $school = School::create(['name' => 'Escola de pesquisa']);
        $other = School::create(['name' => 'Fora da pesquisa']);
        $student = $this->member($school, Role::ROLE_STUDENT, null)->person;
        $outsider = $this->member($other, Role::ROLE_STUDENT, null)->person;
        $this->actingAs($this->member($school));
        $this->get(route('school-archive.folders', [$school, 'student']))->assertOk()->assertSee($student->full_name)->assertDontSee($outsider->full_name);
        $check = ['year' => 2025, 'category' => 'student-contract', 'status' => 'present', 'reference' => 'Arquivo A, pasta 12'];
        $this->put(route('school-archive.checklist', [$school, 'student', $student]), $check)->assertSessionHasNoErrors();
        $this->put(route('school-archive.checklist', [$school, 'student', $outsider]), $check)->assertNotFound();
        $this->post(route('school-archive.store', $school), ['title' => 'Turma inválida', 'category' => 'matrix',
            'document_date' => '2026-12-01', 'school_class_id' => 9999, 'pdf' => $this->pdf(),
        ])->assertSessionHasErrors('academic_year_id');
        $folder = route('school-archive.folder', [$school, 'student', $student]);
        $this->get($folder.'?year=2025')->assertOk()->assertSee('Arquivo A, pasta 12');
        $this->get($folder.'?year=2026')->assertOk()->assertDontSee('Arquivo A, pasta 12');
        $this->upload($school, ['title' => 'Procurado de 2025', 'document_date' => '2025-12-01']);
        for ($number = 1; $number <= 11; $number++) {
            $this->upload($school, ['title' => 'Outro PDF '.$number]);
        }
        Livewire::test(ScreenListing::class, ['screen' => 'archive-documents', 'context' => ['school' => $school->id]])
            ->assertDontSee('Procurado de 2025')->set('filters.q', 'Procurado')->assertSee('Procurado de 2025')->assertDontSee('Outro PDF');
        $this->get(route('school-archive.diaries', $school))->assertOk()->assertSee('Nenhum diário nesta situação');
    }

    public function test_closed_diary_links_and_review_due_date_use_the_school_academic_year(): void
    {
        $school = School::create(['name' => 'Escola dos diários arquivados']);
        $year = $school->academicYears()->create([
            'name' => 'Ano letivo 2025', 'reference_year' => 2025, 'starts_at' => '2025-02-01',
            'ends_at' => '2025-12-19', 'closed_at' => '2025-12-19', 'active' => false,
        ]);
        $year->periods()->create(['name' => 'Período anual', 'starts_at' => '2025-02-01', 'ends_at' => '2025-12-19']);
        $class = $year->classes()->create(['name' => 'Turma arquivada', 'active' => false]);
        $course = $year->courses()->create(['name' => 'Oitavo ano', 'stage' => AcademicCourse::STAGE_ELEMENTARY]);
        $class->courses()->attach($course);
        $component = $course->components()->create(['name' => 'Componente acadêmico', 'weekly_lessons' => 2]);
        $class->componentAssignments()->create(['curriculum_component_id' => $component->id, 'active' => false]);
        $this->actingAs($this->member($school));
        $list = route('school-archive.diaries', $school);
        $this->get($list)->assertOk()->assertSee($component->name);
        $this->get(route('teacher-diaries.pdf', [$class, $component]))->assertOk()->assertHeader('content-type', 'application/pdf');
        $document = $this->upload($school, [
            'category' => 'diary', 'document_date' => '2026-01-05', 'reference_year' => 2025,
            'school_class_id' => $class->id, 'academic_course_id' => $course->id, 'curriculum_component_id' => $component->id,
        ]);
        $this->assertSame(2025, $document->reference_year);
        $this->assertSame('2035-12-31', $document->retention_review_on->toDateString());
        $this->get($list)->assertOk()->assertDontSee($component->name);
    }

    public function test_expedited_transfer_uses_existing_sequential_book_and_signed_evidence(): void
    {
        $school = School::create(['name' => 'Escola com livro de transferências']);
        $user = $this->member($school);
        $book = app(CredentialRegistry::class)->open($user, [
            'school_id' => $school->id, 'kind' => 'transfer', 'identifier' => '001/2026', 'reference_year' => 2026,
            'first_number' => 2, 'first_folio' => 1, 'opened_on' => '2026-01-01', 'opening_term' => 'Livro de transferências.',
        ]);
        $this->actingAs($user)->get(route('institutional-records.index', ['school' => $school->id, 'kind' => 'transfer']))
            ->assertOk()->assertSee('Transferência expedida');
        $this->post(route('institutional-records.store', [$school, 'transfer']), [
            'registry_book_id' => $book->id, 'issuance_token' => (string) Str::uuid(),
            'reviewed' => 1, 'recorded_on' => '2026-12-02', 'subject' => 'Estudante da expedição',
            'stage' => 'Ensino Fundamental, 8º ano', 'destination' => 'Escola de destino',
            'reference' => 'Histórico 2/2026', 'original_pdf' => $this->pdf('Comprovante'),
        ])->assertSessionHasNoErrors();
        $entry = $book->registrations()->sole();
        $this->assertSame(2, $entry->number);
        $this->assertSame('issued-transfer-register', $entry->document->type);
        $this->assertTrue(app(CredentialRegistry::class)->integrity($book->fresh()));
    }
}
