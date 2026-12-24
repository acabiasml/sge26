<?php

namespace Tests\Feature;

use App\Http\Controllers\AcademicCalendarPdfController;
use App\Http\Controllers\AcademicMatricesPdfController;
use App\Livewire\ScreenListing;
use App\Models\AcademicCourse;
use App\Models\AcademicPeriodDiaryConsolidation;
use App\Models\AcademicYear;
use App\Models\Announcement;
use App\Models\AuditLog;
use App\Models\CalendarDay;
use App\Models\CurriculumComponent;
use App\Models\DiaryAssessment;
use App\Models\HistoryCurriculumComponent;
use App\Models\IssuedDocument;
use App\Models\KnowledgeArea;
use App\Models\Person;
use App\Models\PersonContact;
use App\Models\PersonSchoolRole;
use App\Models\School;
use App\Models\StudentAcademicHistory;
use App\Models\StudentEnrollment;
use App\Models\TechnicalProgram;
use App\Models\User;
use App\Support\AcademicCalendarGrid;
use App\Support\AcademicStructureValidator;
use App\Support\AcademicYearClosureStatus;
use App\Support\CredentialRegistry;
use App\Support\CurriculumCatalog;
use App\Support\HistoryCatalogIntegrator;
use App\Support\SchoolRecordPdf;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\TestCase;

class AcademicCalendarTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_groups_periods_under_one_shortcut_and_keeps_role_based_actions(): void
    {
        $this->travelTo(Carbon::parse('2026-10-07'));
        $years = collect(range(1, 4))->map(fn () => $this->academicYear());
        $ownYear = $years->first();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $ownYear->school_id);
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR, $ownYear->school_id, 'admin-atalhos@ctjj.org');

        $response = $this->actingAs($administrator)->get(route('dashboard'))->assertOk()
            ->assertSee('Ver fila de atendimento')->assertSee('sge-home-periods', false);
        foreach ($years as $year) {
            $response->assertSee(route('academic-years.periods.index', $year));
        }

        $this->actingAs($manager)->get(route('dashboard'))->assertOk()
            ->assertSee(route('enrollments.index'))->assertSee(route('academic-years.periods.index', $ownYear))
            ->assertDontSee(route('academic-years.periods.index', $years->last()));
    }

    public function test_class_student_contacts_pdf_is_scoped_and_includes_only_enrolled_students(): void
    {
        $year = $this->academicYear();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id);
        $class = $year->classes()->create(['name' => 'Turma de contatos', 'active' => true]);
        $student = Person::query()->create(['full_name' => 'Aluno de Contatos', 'birth_date' => '2010-10-07']);
        $student->contacts()->create(['name' => 'Responsável de Teste', 'relationship_type' => 'responsavel_legal',
            'phone' => '66999990001', 'secondary_phone' => '66999990002']);
        $class->enrollments()->create(['person_id' => $student->id, 'enrolled_at' => '2026-02-02',
            'status' => StudentEnrollment::STATUS_ENROLLED, 'type' => StudentEnrollment::TYPE_REGULAR]);
        $former = Person::query()->create(['full_name' => 'Aluno Transferido']);
        $class->enrollments()->create(['person_id' => $former->id, 'enrolled_at' => '2026-02-02',
            'status' => StudentEnrollment::STATUS_TRANSFERRED, 'type' => StudentEnrollment::TYPE_REGULAR]);
        $response = $this->actingAs($manager)->get(route('classes.student-contacts.pdf', $class));
        $response->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $document = IssuedDocument::query()->where('type', 'class-student-contacts')->sole();
        $this->assertSame(1, $document->payload['rows_count']);
        $otherYear = $this->academicYear();
        $otherClass = $otherYear->classes()->create(['name' => 'Outra turma', 'active' => true]);
        $this->get(route('classes.student-contacts.pdf', $otherClass))->assertForbidden();
        $this->assertSame(1, IssuedDocument::query()->where('type', 'class-student-contacts')->count());
    }

    public function test_historical_area_usages_are_available_through_the_catalog(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'historic-area-manager@ctjj.org');
        $student = Person::create(['full_name' => 'Estudante do Histórico']);
        $history = StudentAcademicHistory::create([
            'person_id' => $student->id, 'school_id' => $year->school_id,
            'title' => 'Histórico importado', 'stage' => 'Fundamental',
        ]);
        $component = $history->components()->create(['name' => 'Saberes e Fazeres do Campo', 'formation' => 'Parte Diversificada', 'knowledge_area' => 'Ciências da Natureza', 'position' => 1]);
        $url = route('knowledge-areas.historical-usages', ['formation' => $component->formation, 'area' => $component->knowledge_area]);
        $this->actingAs($manager)->get($url)->assertForbidden();
        app(HistoryCatalogIntegrator::class)->importAll();
        $entry = $component->catalogEntries()->sole();
        $this->actingAs($admin)->get(route('knowledge-areas.index'))->assertOk()->assertDontSee('Áreas registradas nos históricos');
        $this->get($url)->assertRedirect(route('history-curriculum.index', ['table-search' => $component->knowledge_area]));
        $this->get(route('history-curriculum.usages', $entry))->assertOk()->assertSee($student->full_name)->assertSee($component->name)->assertSee(route('people.histories.show', [$student, $history]).'#history-component-'.$component->id);
        $this->assertDatabaseHas('student_academic_history_components', ['id' => $component->id, 'formation' => 'Parte Diversificada']);
    }

    public function test_weekly_workload_uses_the_fraction_of_evaluative_periods(): void
    {
        $year = $this->academicYear(['minimum_school_days' => 200]);
        $periods = collect(range(1, 4))->map(fn ($position) => $year->periods()->create([
            'name' => "Período {$position}", 'position' => $position,
            'starts_at' => '2026-02-01', 'ends_at' => '2026-11-30',
        ]));
        $course = new AcademicCourse(['class_hour_minutes' => 50]);
        $course->setRelation('academicYear', $year->load('periods'));
        $course->setRelation('startsPeriod', null)->setRelation('endsPeriod', null);
        $component = new CurriculumComponent(['weekly_lessons' => 2]);
        $component->setRelation('startsPeriod', $periods[0])->setRelation('endsPeriod', $periods[1]);
        $this->assertSame(33.33, $component->calculatedWorkloadHours($course));
        $component->setRelation('startsPeriod', $periods[2])->setRelation('endsPeriod', null);
        $component->weekly_lessons = 1;
        $this->assertSame(16.67, $component->calculatedWorkloadHours($course));
        $component->setRelation('startsPeriod', null);
        $this->assertSame(33.33, $component->calculatedWorkloadHours($course));
        $year->minimum_school_days = 220;
        $this->assertSame(36.67, $component->calculatedWorkloadHours($course));
        $component->workload_hours = 60;
        $this->assertSame(60.0, $component->calculatedWorkloadHours($course));
    }

    public function test_school_day_count_is_not_compared_with_a_fixed_200_day_warning(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear([
            'minimum_school_days' => 200,
        ]);

        $this->actingAs($admin)
            ->get(route('academic-years.show', $year))
            ->assertOk()
            ->assertDontSee('Dias letivos abaixo do mínimo')
            ->assertDontSee('Mínimo legal')
            ->assertDontSee('mínimo 200');

        $structureIssues = collect(AcademicStructureValidator::forAcademicYear($year));
        $closureIssues = collect((new AcademicYearClosureStatus)->issues($year));

        $this->assertFalse($structureIssues->contains(
            fn (array $issue): bool => str_contains($issue['title'], 'Dias letivos abaixo do mínimo')
        ));
        $this->assertFalse($closureIssues->contains(
            fn (array $issue): bool => str_contains($issue['message'], 'mínimo de dias letivos')
        ));
    }

    public function test_administrator_can_create_academic_year_inside_school(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $school = School::query()->create($this->officialSchoolData(['name' => 'Escola A']));

        $this->actingAs($admin)
            ->post(route('schools.academic-years.store', $school), [
                'name' => 'Educação Básica',
                'reference_year' => 2026,
                'starts_at' => '2026-01-20',
                'ends_at' => '2026-12-18',
                'class_hour_minutes' => 50,
                'active' => '1',
            ])
            ->assertRedirect(route('schools.academic-years.index', $school));

        $this->assertDatabaseHas('academic_years', [
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'class_hour_minutes' => 50,
        ]);
    }

    public function test_academic_year_creation_generates_all_days_as_vacation(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);

        $this->actingAs($admin)
            ->post(route('schools.academic-years.store', $school), [
                'name' => 'Educação Básica',
                'reference_year' => 2026,
                'starts_at' => '2026-01-05',
                'ends_at' => '2026-01-11',
                'active' => '1',
            ])
            ->assertRedirect(route('schools.academic-years.index', $school));

        $year = AcademicYear::query()->firstOrFail();

        $this->assertSame(7, $year->days()->count());
        $this->assertSame(0, $year->days()->where('counts_as_school_day', true)->count());
        $this->assertSame(5, $year->days()->where('type', CalendarDay::TYPE_FINAL_VACATION)->count());
        $this->assertSame(2, $year->days()->where('type', CalendarDay::TYPE_WEEKEND)->count());
        $this->assertDatabaseHas('calendar_days', [
            'academic_year_id' => $year->id,
            'date' => '2026-01-07',
            'type' => CalendarDay::TYPE_FINAL_VACATION,
            'counts_as_school_day' => false,
            'title' => 'Férias',
        ]);
        $this->assertDatabaseHas('calendar_days', [
            'academic_year_id' => $year->id,
            'date' => '2026-01-10',
            'type' => CalendarDay::TYPE_WEEKEND,
            'counts_as_school_day' => false,
            'title' => null,
        ]);
    }

    public function test_academic_period_creation_can_ignore_only_saturdays(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear([
            'starts_at' => '2026-01-10',
            'ends_at' => '2026-01-11',
        ]);

        $this->actingAs($admin)
            ->post(route('academic-years.periods.store', $year), [
                'name' => '1º Bimestre',
                'starts_at' => '2026-01-10',
                'ends_at' => '2026-01-11',
                'position' => 1,
                'ignore_saturdays' => '1',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('calendar_days', [
            'academic_year_id' => $year->id,
            'date' => '2026-01-10 00:00:00',
            'type' => CalendarDay::TYPE_WEEKEND,
            'counts_as_school_day' => false,
        ]);
        $this->assertDatabaseHas('calendar_days', [
            'academic_year_id' => $year->id,
            'date' => '2026-01-11 00:00:00',
            'type' => CalendarDay::TYPE_SCHOOL_DAY,
            'counts_as_school_day' => true,
        ]);
    }

    public function test_management_can_change_diary_date_limits_after_calendar_approval(): void
    {
        $year = $this->academicYear(['approved_at' => '2025-12-10 08:00:00']);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-limites@ctjj.org');
        $period = $year->periods()->create([
            'name' => '1º Bimestre',
            'starts_at' => '2026-02-01',
            'ends_at' => '2026-04-10',
            'position' => 1,
        ]);

        $this->actingAs($manager)
            ->put(route('academic-years.periods.diary-settings.update', [$year, $period]), [
                'allow_diary_entries_outside_period' => '1',
            ])
            ->assertRedirect(route('academic-years.periods.index', $year));

        $this->assertTrue($period->fresh()->allow_diary_entries_outside_period);
    }

    public function test_period_page_uses_a_compact_selector_and_displays_one_period_panel_at_a_time(): void
    {
        $year = $this->academicYear();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-seletor@ctjj.org');
        $firstPeriod = $year->periods()->create([
            'name' => '1º Bimestre', 'starts_at' => '2026-02-01', 'ends_at' => '2026-04-10', 'position' => 1,
        ]);
        $secondPeriod = $year->periods()->create([
            'name' => '2º Bimestre', 'starts_at' => '2026-04-13', 'ends_at' => '2026-07-08', 'position' => 2,
        ]);

        $this->actingAs($manager)
            ->get(route('academic-years.periods.index', $year))
            ->assertOk()
            ->assertSee('data-period-selector', false)
            ->assertSee('data-period-target="'.$firstPeriod->id.'"', false)
            ->assertSee('data-period-target="'.$secondPeriod->id.'"', false)
            ->assertSee('data-period-panel="'.$firstPeriod->id.'"', false)
            ->assertSee('data-period-panel="'.$secondPeriod->id.'"', false);
    }

    public function test_academic_period_creation_can_ignore_only_sundays(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear([
            'starts_at' => '2026-01-10',
            'ends_at' => '2026-01-11',
        ]);

        $this->actingAs($admin)
            ->post(route('academic-years.periods.store', $year), [
                'name' => '1º Bimestre',
                'starts_at' => '2026-01-10',
                'ends_at' => '2026-01-11',
                'position' => 1,
                'ignore_sundays' => '1',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('calendar_days', [
            'academic_year_id' => $year->id,
            'date' => '2026-01-10 00:00:00',
            'type' => CalendarDay::TYPE_SCHOOL_DAY,
            'counts_as_school_day' => true,
        ]);
        $this->assertDatabaseHas('calendar_days', [
            'academic_year_id' => $year->id,
            'date' => '2026-01-11 00:00:00',
            'type' => CalendarDay::TYPE_WEEKEND,
            'counts_as_school_day' => false,
        ]);
    }

    public function test_academic_period_starts_with_one_assessment_of_weight_ten(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();

        $this->actingAs($admin)
            ->post(route('academic-years.periods.store', $year), [
                'name' => '1º Bimestre',
                'starts_at' => '2026-02-02',
                'ends_at' => '2026-04-10',
                'position' => 1,
            ])
            ->assertRedirect();

        $period = $year->periods()->firstOrFail();
        $this->assertDatabaseHas('school_assessment_rules', [
            'school_id' => $year->school_id,
            'academic_period_id' => $period->id,
            'name' => 'Avaliação 1',
            'position' => 1,
            'weight' => 10,
            'maximum_score' => 10,
        ]);
    }

    public function test_days_between_academic_periods_become_recess(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear([
            'starts_at' => '2026-02-01',
            'ends_at' => '2026-02-20',
        ]);

        $this->actingAs($admin)
            ->post(route('academic-years.periods.store', $year), [
                'name' => '1º Bimestre',
                'starts_at' => '2026-02-02',
                'ends_at' => '2026-02-06',
                'position' => 1,
                'ignore_saturdays' => '1',
                'ignore_sundays' => '1',
            ])
            ->assertRedirect();

        CalendarDay::query()->updateOrCreate(
            [
                'academic_year_id' => $year->id,
                'date' => '2026-02-11',
            ],
            [
                'type' => CalendarDay::TYPE_HOLIDAY,
                'counts_as_school_day' => false,
                'title' => 'Feriado',
            ]
        );

        $this->actingAs($admin)
            ->post(route('academic-years.periods.store', $year), [
                'name' => '2º Bimestre',
                'starts_at' => '2026-02-16',
                'ends_at' => '2026-02-20',
                'position' => 2,
                'ignore_saturdays' => '1',
                'ignore_sundays' => '1',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('calendar_days', [
            'academic_year_id' => $year->id,
            'date' => '2026-02-09 00:00:00',
            'type' => CalendarDay::TYPE_RECESS,
            'counts_as_school_day' => false,
            'title' => 'Recesso escolar',
        ]);
        $this->assertDatabaseHas('calendar_days', [
            'academic_year_id' => $year->id,
            'date' => '2026-02-11 00:00:00',
            'type' => CalendarDay::TYPE_HOLIDAY,
            'counts_as_school_day' => false,
            'title' => 'Feriado',
        ]);
        $this->assertDatabaseHas('calendar_days', [
            'academic_year_id' => $year->id,
            'date' => '2026-02-14 00:00:00',
            'type' => CalendarDay::TYPE_WEEKEND,
            'counts_as_school_day' => false,
        ]);
    }

    public function test_removing_last_academic_period_resets_all_school_days(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear([
            'starts_at' => '2026-02-01',
            'ends_at' => '2026-02-10',
        ]);

        $this->actingAs($admin)
            ->post(route('academic-years.periods.store', $year), [
                'name' => '1º Bimestre',
                'starts_at' => '2026-02-02',
                'ends_at' => '2026-02-06',
                'position' => 1,
            ])
            ->assertRedirect();

        $this->assertSame(5, $year->fresh()->schoolDayCount());

        $period = $year->periods()->firstOrFail();

        $this->actingAs($admin)
            ->delete(route('academic-years.periods.destroy', [$year, $period]))
            ->assertRedirect(route('academic-years.periods.index', $year));

        $year->refresh();

        $this->assertSame(0, $year->schoolDayCount());
        $this->assertSame(
            0,
            $year->days()->where('type', CalendarDay::TYPE_SCHOOL_DAY)->count()
        );
    }

    public function test_management_can_edit_an_inactive_year_while_preparing_its_calendar(): void
    {
        $year = $this->academicYear(['active' => false]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id);
        $edit = route('academic-years.edit', $year);
        $update = route('academic-years.update', $year);
        $data = [
            'name' => 'Calendário em preparação', 'reference_year' => 2026,
            'starts_at' => '2026-01-20', 'ends_at' => '2026-12-18',
        ];

        $this->actingAs($manager)->get(route('schools.academic-years.index', $year->school))->assertOk()->assertSee($edit);
        $this->get($edit)->assertOk()->assertDontSee('name="approved_at"', false);
        $this->put($update, $data + ['approved_at' => '2025-12-10'])->assertSessionHasErrors('approved_at');
        $this->put($update, $data)->assertRedirect(route('academic-years.show', $year));
        $this->getJson(route('academic-years.calendar.state', $year))->assertOk()->assertJsonPath('can_edit', true);
        $this->post(route('academic-years.periods.store', $year), [
            'name' => '1º Bimestre', 'position' => 1, 'starts_at' => '2026-02-01', 'ends_at' => '2026-04-25',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('academic-years.days.store', $year), ['date' => '2026-03-10', 'type' => CalendarDay::TYPE_HOLIDAY])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('calendar_days', ['academic_year_id' => $year->id, 'date' => '2026-03-10 00:00:00', 'type' => CalendarDay::TYPE_HOLIDAY]);
        $this->assertFalse($year->fresh()->active);
        $this->assertNull($year->fresh()->approved_at);
    }

    public function test_academic_year_approval_requires_pdfs_and_archives_multiple_private_documents(): void
    {
        $disk = Storage::fake('local');
        $year = $this->academicYear(['active' => false]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id);
        $approve = route('academic-years.approve', $year);
        $show = route('academic-years.show', $year);
        $date = ['approved_at' => '2025-12-10'];
        $act = "%PDF-1.4\nAto de teste\n%%EOF";
        $calendar = "%PDF-1.4\nCalendário de teste\n%%EOF";

        $this->actingAs($manager)->get($show)->assertOk()->assertSee('name="approval_documents[]"', false)->assertSee('multiple', false);
        $this->from($show)->patch($approve, $date)->assertSessionHasErrors('approval_documents');
        $text = UploadedFile::fake()->createWithContent('texto.txt', 'Arquivo de texto');
        $disguised = new UploadedFile($text->getPathname(), 'texto.pdf', 'application/pdf', test: true);
        $this->from($show)->patch($approve, $date + ['approval_documents' => [$disguised]])
            ->assertSessionHasErrors('approval_documents.0');
        $this->get($show)->assertOk()->assertSee('Os comprovantes devem ser arquivos PDF.');
        $this->assertNull($year->fresh()->approved_at);
        $this->assertSame([], $disk->allFiles());

        $files = fn () => [
            UploadedFile::fake()->createWithContent('ato.pdf', $act),
            UploadedFile::fake()->createWithContent('calendario.pdf', $calendar),
        ];
        $this->patch($approve, $date + ['approval_documents' => $files()])
            ->assertRedirect(route('academic-years.show', [$year, 'section' => 'gestao']));
        $this->patch($approve, $date + ['approval_documents' => $files()])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('academic_years', [
            'id' => $year->id, 'approved_at' => '2025-12-10 00:00:00', 'active' => false,
        ]);
        $documents = $year->approvalDocuments()->get();
        $this->assertSame(['ato.pdf', 'calendario.pdf'], $documents->pluck('name')->all());
        $this->assertSame([$manager->id], $documents->pluck('uploaded_by_user_id')->unique()->all());
        $this->assertSame([$act, $calendar], $documents->map(fn ($document) => $disk->get($document->path))->all());
        $this->assertCount(2, $disk->allFiles());
        $this->get($show)->assertOk()->assertSee('ato.pdf')->assertSee('calendario.pdf');
        $download = route('academic-years.approval-documents.download', [$year, $documents->first()->id]);
        $this->get($download)->assertOk()->assertDownload('ato.pdf');
        $this->getJson(route('academic-years.calendar.state', $year))->assertOk()->assertJsonPath('can_edit', false);
        $other = $this->academicYear();
        $anotherManager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $other->school_id, 'outra-gestora@ctjj.org');
        $this->actingAs($anotherManager)->get($download)->assertForbidden();
        $this->get(route('academic-years.approval-documents.download', [$other, $documents->first()->id]))->assertNotFound();
        $this->patch($approve, $date + ['approval_documents' => $files()])->assertForbidden();
    }

    public function test_management_can_add_proof_to_an_existing_approval_without_changing_its_date(): void
    {
        Storage::fake('local');
        $year = $this->academicYear(['approved_at' => '2025-12-10', 'closed_at' => '2026-12-18']);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id);

        $this->actingAs($manager)->patch(route('academic-years.approve', $year), [
            'approval_documents' => [UploadedFile::fake()->createWithContent('ato.pdf', "%PDF-1.4\nAto de teste\n%%EOF")],
        ])->assertRedirect(route('academic-years.show', [$year, 'section' => 'gestao']));

        $this->assertSame('2025-12-10', $year->fresh()->approved_at->toDateString());
        $this->assertSame('ato.pdf', $year->approvalDocuments()->sole()->name);
    }

    public function test_failing_to_archive_one_pdf_does_not_homologate_the_year(): void
    {
        $year = $this->academicYear();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id);
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->twice()->andReturn('primeiro.pdf', false);
        $disk->shouldReceive('delete')->once()->with(\Mockery::on(fn ($paths) => count($paths) === 2));
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);

        $this->actingAs($manager)->patch(route('academic-years.approve', $year), [
            'approved_at' => '2025-12-10',
            'approval_documents' => [
                UploadedFile::fake()->createWithContent('ato.pdf', "%PDF-1.4\nAto de teste\n%%EOF"),
                UploadedFile::fake()->createWithContent('calendario.pdf', "%PDF-1.4\nCalendário de teste\n%%EOF"),
            ],
        ])->assertSessionHasErrors('approval_documents');

        $this->assertNull($year->fresh()->approved_at);
        $this->assertSame(0, $year->approvalDocuments()->count());
    }

    public function test_academic_periods_cannot_overlap(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();

        $year->periods()->create([
            'name' => '1º Bimestre',
            'starts_at' => '2026-02-01',
            'ends_at' => '2026-04-30',
            'position' => 1,
        ]);

        $this->actingAs($admin)
            ->post(route('academic-years.periods.store', $year), [
                'name' => '2º Bimestre',
                'starts_at' => '2026-04-15',
                'ends_at' => '2026-06-30',
                'position' => 2,
            ])
            ->assertSessionHasErrors('starts_at');
    }

    public function test_academic_period_can_be_updated_and_calendar_days_are_rebuilt(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear([
            'starts_at' => '2026-02-01',
            'ends_at' => '2026-02-15',
        ]);

        $this->actingAs($admin)
            ->post(route('academic-years.periods.store', $year), [
                'name' => '1º Bimestre',
                'starts_at' => '2026-02-02',
                'ends_at' => '2026-02-06',
                'position' => 1,
                'ignore_saturdays' => '1',
                'ignore_sundays' => '1',
            ])
            ->assertRedirect();

        $period = $year->periods()->firstOrFail();

        $this->actingAs($admin)
            ->put(route('academic-years.periods.update', [$year, $period]), [
                'name' => 'I Bimestre',
                'starts_at' => '2026-02-04',
                'ends_at' => '2026-02-10',
                'position' => 2,
                'ignore_saturdays' => '1',
                'ignore_sundays' => '1',
                'notes' => 'Período ajustado pela gestão.',
            ])
            ->assertRedirect(route('academic-years.periods.index', $year));

        $this->assertDatabaseHas('academic_periods', [
            'id' => $period->id,
            'name' => 'I Bimestre',
            'starts_at' => '2026-02-04 00:00:00',
            'ends_at' => '2026-02-10 00:00:00',
            'position' => 2,
            'notes' => 'Período ajustado pela gestão.',
        ]);
        $this->assertDatabaseHas('calendar_days', [
            'academic_year_id' => $year->id,
            'date' => '2026-02-03 00:00:00',
            'type' => CalendarDay::TYPE_FINAL_VACATION,
            'counts_as_school_day' => false,
        ]);
        $this->assertDatabaseHas('calendar_days', [
            'academic_year_id' => $year->id,
            'date' => '2026-02-04 00:00:00',
            'type' => CalendarDay::TYPE_SCHOOL_DAY,
            'counts_as_school_day' => true,
        ]);
        $this->assertDatabaseHas('calendar_days', [
            'academic_year_id' => $year->id,
            'date' => '2026-02-07 00:00:00',
            'type' => CalendarDay::TYPE_WEEKEND,
            'counts_as_school_day' => false,
        ]);
        $this->assertDatabaseHas('calendar_days', [
            'academic_year_id' => $year->id,
            'date' => '2026-02-09 00:00:00',
            'type' => CalendarDay::TYPE_SCHOOL_DAY,
            'counts_as_school_day' => true,
        ]);
    }

    public function test_period_changes_preserve_registered_dates_and_recalculate_automatic_days(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear(['starts_at' => '2026-02-01', 'ends_at' => '2026-02-20']);
        $this->actingAs($admin);

        $holiday = ['date' => '2026-02-05', 'type' => CalendarDay::TYPE_HOLIDAY, 'counts_as_school_day' => false,
            'title' => 'Feriado municipal', 'description' => 'Feriado cadastrado antes da proteção'];
        $year->days()->create($holiday);
        $legacyRecess = ['date' => '2026-02-12', 'type' => CalendarDay::TYPE_RECESS, 'counts_as_school_day' => false,
            'title' => 'Recesso do aniversário da escola'];
        $year->days()->create($legacyRecess);

        foreach ([
            ['date' => '2026-02-03', 'type' => CalendarDay::TYPE_CLASS_COUNCIL, 'counts_as_school_day' => true, 'title' => 'Conselho'],
            ['date' => '2026-02-07', 'type' => CalendarDay::TYPE_SCHOOL_DAY, 'counts_as_school_day' => true],
            ['date' => '2026-02-11', 'type' => CalendarDay::TYPE_TRAINING, 'counts_as_school_day' => false, 'description' => 'Planejamento'],
            ['date' => '2026-02-14', 'type' => CalendarDay::TYPE_RECESS, 'counts_as_school_day' => false, 'title' => 'Recesso escolar'],
        ] as $day) {
            $this->postJson(route('academic-years.days.store', $year), $day)->assertOk();
        }
        $snapshot = $year->days()->orderBy('date')->get()->keyBy(fn (CalendarDay $day) => $day->date->toDateString());

        $attributes = ['name' => '1º Bimestre', 'starts_at' => '2026-02-02', 'ends_at' => '2026-02-09',
            'position' => 1, 'ignore_saturdays' => true, 'ignore_sundays' => true];
        $this->post(route('academic-years.periods.store', $year), $attributes)->assertRedirect();
        $period = $year->periods()->sole();
        $this->post(route('academic-years.periods.store', $year), [
            ...$attributes, 'name' => '2º Bimestre', 'starts_at' => '2026-02-17',
            'ends_at' => '2026-02-20', 'position' => 2,
        ])->assertRedirect();
        $this->put(route('academic-years.periods.update', [$year, $period]), [
            ...$attributes, 'starts_at' => '2026-02-04', 'ends_at' => '2026-02-15',
        ])->assertRedirect();

        foreach ($snapshot as $day) {
            $this->assertSame($day->getAttributes(), $day->fresh()->getAttributes());
        }
        $this->assertSame(CalendarDay::TYPE_FINAL_VACATION, $year->days()->whereDate('date', '2026-02-02')->sole()->type);
        $this->assertSame(CalendarDay::TYPE_SCHOOL_DAY, $year->days()->whereDate('date', '2026-02-13')->sole()->type);

        $this->delete(route('academic-years.periods.destroy', [$year, $period]))->assertRedirect();
        $this->delete(route('academic-years.periods.destroy', [$year, $year->periods()->sole()]))->assertRedirect();
        foreach ($snapshot as $day) {
            $this->assertSame($day->getAttributes(), $day->fresh()->getAttributes());
        }
        $this->assertSame(2, $year->schoolDayCount());
    }

    public function test_academic_period_update_cannot_overlap_another_period(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $firstPeriod = $year->periods()->create([
            'name' => '1º Bimestre',
            'starts_at' => '2026-02-01',
            'ends_at' => '2026-04-30',
            'position' => 1,
        ]);
        $secondPeriod = $year->periods()->create([
            'name' => '2º Bimestre',
            'starts_at' => '2026-05-01',
            'ends_at' => '2026-07-10',
            'position' => 2,
        ]);

        $this->actingAs($admin)
            ->put(route('academic-years.periods.update', [$year, $secondPeriod]), [
                'name' => '2º Bimestre',
                'starts_at' => '2026-04-15',
                'ends_at' => '2026-07-10',
                'position' => 2,
            ])
            ->assertSessionHasErrors('starts_at');

        $this->assertDatabaseHas('academic_periods', [
            'id' => $firstPeriod->id,
            'ends_at' => '2026-04-30 00:00:00',
        ]);
        $this->assertDatabaseHas('academic_periods', [
            'id' => $secondPeriod->id,
            'starts_at' => '2026-05-01 00:00:00',
        ]);
    }

    public function test_approved_academic_year_can_be_changed_only_by_global_administrator(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id, 'gestao@ctjj.org');
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR, null, 'admin@ctjj.org');
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-20',
            'ends_at' => '2026-12-18',
            'approved_at' => '2025-12-10',
            'class_hour_minutes' => 50,
            'minimum_school_days' => 200,
            'active' => true,
        ]);

        $this->actingAs($manager)
            ->post(route('academic-years.periods.store', $year), [
                'name' => '1º Bimestre',
                'starts_at' => '2026-02-01',
                'ends_at' => '2026-04-30',
                'position' => 1,
            ])
            ->assertSessionHasErrors('approved_at');

        $period = $year->periods()->create([
            'name' => '1º Bimestre',
            'starts_at' => '2026-02-01',
            'ends_at' => '2026-04-30',
            'position' => 1,
        ]);

        $this->actingAs($manager)
            ->put(route('academic-years.periods.update', [$year, $period]), [
                'name' => 'I Bimestre',
                'starts_at' => '2026-02-02',
                'ends_at' => '2026-04-30',
                'position' => 1,
            ])
            ->assertSessionHasErrors('approved_at');

        $this->actingAs($manager)
            ->post(route('academic-years.days.store', $year), [
                'date' => '2026-03-10',
                'type' => CalendarDay::TYPE_HOLIDAY,
                'counts_as_school_day' => '0',
            ])
            ->assertSessionHasErrors('approved_at');

        $this->actingAs($admin)
            ->post(route('academic-years.days.store', $year), [
                'date' => '2026-03-10',
                'type' => CalendarDay::TYPE_HOLIDAY,
                'counts_as_school_day' => '0',
                'title' => 'Feriado',
            ])
            ->assertRedirect(route('academic-years.show', $year).'#section-calendario');

        $this->assertDatabaseHas('calendar_days', [
            'academic_year_id' => $year->id,
            'date' => '2026-03-10 00:00:00',
            'type' => CalendarDay::TYPE_HOLIDAY,
        ]);
    }

    public function test_calendar_day_settings_can_be_applied_to_a_date_range(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();

        $this->actingAs($admin)
            ->post(route('academic-years.days.store', $year), [
                'date' => '2026-08-01',
                'date_end' => '2026-08-08',
                'type' => CalendarDay::TYPE_RECESS,
                'title' => 'Recesso escolar',
            ])
            ->assertRedirect(route('academic-years.show', $year).'#section-calendario');

        $this->assertSame(8, $year->days()
            ->whereDate('date', '>=', '2026-08-01')
            ->whereDate('date', '<=', '2026-08-08')
            ->where('type', CalendarDay::TYPE_RECESS)
            ->where('counts_as_school_day', false)
            ->count());
    }

    public function test_calendar_updates_another_users_snapshot_with_grouped_dates_and_school_saturday(): void
    {
        $year = $this->academicYear(['starts_at' => '2026-08-01', 'ends_at' => '2026-09-30']);
        $editor = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $viewer = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-calendario@ctjj.org');
        $outsider = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $this->academicYear()->school_id, 'gestao-externa@ctjj.org');
        $state = route('academic-years.calendar.state', $year);
        $store = route('academic-years.days.store', $year);
        $year->periods()->create(['name' => 'III Bimestre', 'starts_at' => '2026-08-01', 'ends_at' => '2026-09-30', 'position' => 3]);
        $year->days()->create(['date' => '2026-08-01', 'type' => CalendarDay::TYPE_WEEKEND, 'description' => 'Registro anterior']);

        $this->actingAs($outsider)->getJson($state)->assertForbidden();
        $initial = $this->actingAs($viewer)->getJson($state)->assertOk()->assertJsonPath('school_day_count', 0);
        $revision = $initial->headers->get('ETag');
        $this->getJson($state, ['If-None-Match' => $revision])->assertStatus(304);

        $this->actingAs($editor)->postJson($store, ['date' => '2026-08-01', 'type' => CalendarDay::TYPE_WEEKEND, 'counts_as_school_day' => true])
            ->assertOk()->assertJsonPath('message', 'Dia do calendário salvo com sucesso.');
        $this->assertSame('Registro anterior', $year->days()->sole()->description);
        $this->postJson($store, ['date' => '2026-08-10', 'date_end' => '2026-08-12', 'type' => CalendarDay::TYPE_RECESS, 'title' => 'Pausa entre aulas'])
            ->assertOk();
        $this->postJson($store, ['date' => '2026-08-15', 'type' => CalendarDay::TYPE_MEMORY, 'title' => 'Fundação da escola'])
            ->assertOk();
        $this->postJson($store, ['date' => '2026-09-07', 'type' => CalendarDay::TYPE_HOLIDAY, 'title' => 'Independência'])
            ->assertOk();
        $this->postJson($store, ['date' => '2026-09-08', 'date_end' => '2026-09-09', 'type' => CalendarDay::TYPE_RECESS, 'title' => 'Emenda da Independência'])
            ->assertOk();
        $this->postJson($store, ['date' => '2026-09-30', 'type' => CalendarDay::TYPE_CLASS_COUNCIL, 'counts_as_school_day' => true])
            ->assertOk();

        $html = $this->actingAs($viewer)->getJson($state, ['If-None-Match' => $revision])
            ->assertOk()->assertJsonPath('school_day_count', 2)->assertJsonPath('day_count', 9)->json('html');
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($document);
        $this->assertSame('IP*', $xpath->evaluate('normalize-space(//button[@data-calendar-day="2026-08-01"]/span[@class="sge-calendar-code"])'));
        $this->assertSame('M', $xpath->evaluate('normalize-space(//button[@data-calendar-day="2026-08-15"]/span[@class="sge-calendar-code"])'));
        $this->assertSame('TP* CC', $xpath->evaluate('normalize-space(//button[@data-calendar-day="2026-09-30"]/span[@class="sge-calendar-code"])'));
        $this->assertStringContainsString('is-in-period sge-calendar-period-1', $xpath->evaluate('string(//button[@data-calendar-day="2026-09-30"]/@class)'));
        $this->assertSame(1, $xpath->query('//details[@data-calendar-group="recesses"]//li')->length);
        $this->assertSame(1, $xpath->query('//details[@data-calendar-group="bridges"]//li')->length);
        $this->assertSame(2, $xpath->query('//details[@data-calendar-group="bridges"]//time')->length);
        $this->assertStringContainsString('Fundação da escola', $xpath->evaluate('string(//details[@data-calendar-group="memories"]//li)'));
        $this->assertStringContainsString('III Bimestre', $xpath->evaluate('string(//details[@data-calendar-group="periods"]//li)'));
        $legendItems = $xpath->query('//div[contains(@class, "sge-calendar-legend")]//strong');
        $legendCodes = array_map(fn (\DOMElement $item): string => $item->textContent, iterator_to_array($legendItems));
        $this->assertSame(['*', 'S', 'D', 'F', 'RE', 'CC', 'IP', 'TP', 'M'], $legendCodes);
    }

    public function test_dashboard_shows_announcements_and_calendar_days(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $school->id, 'estudante@ctjj.org');
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => now()->year,
            'starts_at' => now()->startOfYear()->toDateString(),
            'ends_at' => now()->endOfYear()->toDateString(),
            'class_hour_minutes' => 50,
            'minimum_school_days' => 200,
            'active' => true,
        ]);

        Announcement::query()->create([
            'school_id' => $school->id,
            'title' => 'Reunião Geral',
            'body' => 'Atenção ao recado.',
            'starts_at' => now()->subHour(),
            'active' => true,
        ]);

        $year->days()->create([
            'date' => now()->startOfDay(),
            'type' => CalendarDay::TYPE_CLASS_COUNCIL,
            'counts_as_school_day' => false,
            'title' => 'Conselho de Classe',
        ]);

        $this->actingAs($student)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Reunião Geral')
            ->assertSee('Conselho de Classe');
    }

    public function test_class_council_is_saved_as_calendar_day_type(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();

        $this->actingAs($admin)
            ->post(route('academic-years.days.store', $year), [
                'date' => '2026-03-10',
                'type' => CalendarDay::TYPE_CLASS_COUNCIL,
                'counts_as_school_day' => '0',
                'title' => 'Conselho de Classe',
                'description' => 'Fechamento do bimestre.',
            ])
            ->assertRedirect(route('academic-years.show', $year).'#section-calendario');

        $this->assertDatabaseHas('calendar_days', [
            'academic_year_id' => $year->id,
            'date' => '2026-03-10 00:00:00',
            'type' => CalendarDay::TYPE_CLASS_COUNCIL,
            'counts_as_school_day' => false,
            'title' => 'Conselho de Classe',
        ]);
    }

    public function test_calendar_pdf_data_uses_period_markers_and_description_special_dates(): void
    {
        $year = $this->academicYear([
            'starts_at' => '2026-01-02',
            'ends_at' => '2026-01-31',
        ]);

        $year->periods()->create([
            'name' => 'I Bimestre',
            'starts_at' => '2026-01-05',
            'ends_at' => '2026-01-23',
            'position' => 1,
        ]);

        $year->days()->create([
            'date' => '2026-01-05',
            'type' => CalendarDay::TYPE_SCHOOL_DAY,
            'counts_as_school_day' => true,
        ]);

        $year->days()->create([
            'date' => '2026-01-23',
            'type' => CalendarDay::TYPE_PARENT_MEETING,
            'counts_as_school_day' => true,
        ]);

        $year->periods()->create([
            'name' => 'II Bimestre',
            'starts_at' => '2026-01-20',
            'ends_at' => '2026-01-27',
            'position' => 2,
        ]);

        $year->days()->create([
            'date' => '2026-01-15',
            'type' => CalendarDay::TYPE_HOLIDAY,
            'counts_as_school_day' => false,
            'description' => 'Feriado municipal',
        ]);

        $expectedCodes = [];
        foreach ([
            1 => [CalendarDay::TYPE_SCHOOL_DAY, true, ''],
            3 => [CalendarDay::TYPE_SCHOOL_DAY, false, 'S'],
            10 => [CalendarDay::TYPE_SCHOOL_DAY, true, 'S*'],
            12 => [CalendarDay::TYPE_CLASS_COUNCIL, true, 'CC*'],
            17 => [CalendarDay::TYPE_WEEKEND, true, 'S*'],
            24 => [CalendarDay::TYPE_WEEKEND, false, 'S'],
            26 => [CalendarDay::TYPE_PARENT_MEETING, false, 'RP'],
            31 => [CalendarDay::TYPE_CLASS_COUNCIL, true, 'CC*'],
        ] as $day => [$type, $schoolDay, $code]) {
            $year->days()->create([
                'date' => sprintf('2026-01-%02d', $day),
                'type' => $type,
                'counts_as_school_day' => $schoolDay,
            ]);
            $expectedCodes[$day] = $code;
        }

        $controller = app(AcademicCalendarPdfController::class);
        $calendarMethod = new ReflectionMethod($controller, 'calendar');
        $calendarMethod->setAccessible(true);
        $specialDatesMethod = new ReflectionMethod($controller, 'specialDates');
        $specialDatesMethod->setAccessible(true);
        $year->load(['days', 'periods']);

        $calendar = $calendarMethod->invoke($controller, $year);
        $specialDates = $specialDatesMethod->invoke($controller, $year);
        $grid = AcademicCalendarGrid::forAcademicYear($year)->first();
        $gridEntries = $grid['weeks']->flatten(1)->keyBy(fn (array $entry): string => $entry['date']->toDateString());

        $cells = $calendar['months'][0]['days'];
        $this->assertSame('IP*', $cells[5]['code']);
        $this->assertSame('TP*', $cells[23]['code']);
        $this->assertSame('RP', $cells[23]['event_code']);
        $this->assertSame('IP*', $gridEntries->get('2026-01-05')['code']);
        $this->assertSame('TP*', $gridEntries->get('2026-01-23')['code']);
        $this->assertSame('RP', $gridEntries->get('2026-01-23')['event_code']);
        foreach ($expectedCodes as $day => $code) {
            $pdfCode = match ($code) {
                'S' => '',
                'S*' => '*',
                default => $code,
            };
            $this->assertSame($pdfCode, $cells[$day]['code']);
            $entry = $gridEntries->get(sprintf('2026-01-%02d', $day));
            if ($entry['in_academic_year']) {
                $this->assertSame($code, $entry['code']);
            }
        }
        $this->assertSame('weekend', $cells[10]['class']);
        $this->assertSame('S', $cells[10]['weekend_code']);
        $this->assertSame('S', $cells[31]['weekend_code']);
        $this->assertSame('period-color-1', $cells[12]['class']);
        $this->assertSame($cells[12]['class'], $cells[23]['class']);
        $this->assertSame('parent-meeting', $cells[26]['class']);
        $this->assertSame(6, $calendar['schoolDays']);
        $this->assertSame(6, $year->schoolDayCount());
        $this->assertSame(4, $calendar['schoolWeeks']);
        $this->assertSame([5, 0, 1], array_column($calendar['periods'], 'school_days'));
        $this->assertSame(6, collect($cells)->filter(fn (array $cell): bool => str_ends_with($cell['code'], '*'))->count());
        $this->assertContains('Feriado municipal', array_column($specialDates['general'], 'description'));
        $this->assertSame(['12/01', '31/01'], array_column($specialDates['councils'], 'date'));
        $this->assertSame(['23/01', '26/01'], array_column($specialDates['parent_meetings'], 'date'));
    }

    public function test_classifies_only_existing_parent_meetings_marked_other_in_lar_2027_calendar(): void
    {
        $year = $this->academicYear(['reference_year' => 2027, 'starts_at' => '2027-01-01', 'ends_at' => '2027-12-31']);
        $year->school()->update(['name' => 'Lar São Domingos Sávio']);
        $otherYear = $this->academicYear(['school_id' => $year->school_id]);
        $otherSchool = $this->academicYear(['reference_year' => 2027, 'starts_at' => '2027-01-01', 'ends_at' => '2027-12-31']);
        $meeting = $year->days()->create([
            'date' => '2027-04-09',
            'type' => CalendarDay::TYPE_OTHER,
            'title' => 'Atividade da escola',
            'description' => 'Reunião bimestral com os pais',
            'counts_as_school_day' => true,
        ]);

        $untouched = collect([
            [$year, '2027-04-10', 'Reunião da equipe pedagógica', CalendarDay::TYPE_OTHER],
            [$year, '2027-04-11', 'Reunião de pais e mestres cancelada', CalendarDay::TYPE_OTHER],
            [$year, '2027-04-12', 'Reunião de pais e mestres', CalendarDay::TYPE_TRAINING],
            [$otherYear, '2026-04-09', 'Reunião com os pais', CalendarDay::TYPE_OTHER],
            [$otherSchool, '2027-04-09', 'Reunião com os pais', CalendarDay::TYPE_OTHER],
        ])->map(fn (array $record): CalendarDay => $record[0]->days()->create([
            'date' => $record[1],
            'title' => $record[2],
            'type' => $record[3],
            'counts_as_school_day' => false,
        ]));

        $migration = require database_path('migrations/2026_12_22_000002_classify_parent_meetings_in_lar_2027_calendar.php');
        $migration->up();
        $migration->up();

        $updated = $meeting->fresh();
        $this->assertSame(CalendarDay::TYPE_PARENT_MEETING, $updated->type);
        $this->assertSame($meeting->title, $updated->title);
        $this->assertSame($meeting->description, $updated->description);
        $this->assertTrue($updated->counts_as_school_day);
        $this->assertTrue($meeting->date->isSameDay($updated->date));
        $audit = AuditLog::query()->whereMorphedTo('auditable', $meeting)->where('action', 'updated')->sole();
        $this->assertSame(['type' => CalendarDay::TYPE_OTHER], $audit->old_values);
        $this->assertSame(['type' => CalendarDay::TYPE_PARENT_MEETING], $audit->new_values);
        foreach ($untouched as $day) {
            $this->assertSame($day->type, $day->fresh()->type);
        }
    }

    public function test_administrator_can_create_course_component_and_class_inside_academic_year(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $firstPeriod = $year->periods()->create([
            'name' => 'I Bimestre',
            'starts_at' => '2026-02-02',
            'ends_at' => '2026-04-10',
            'position' => 1,
        ]);
        $lastPeriod = $year->periods()->create([
            'name' => 'IV Bimestre',
            'starts_at' => '2026-10-14',
            'ends_at' => '2026-12-18',
            'position' => 4,
        ]);
        $area = KnowledgeArea::query()->where('name', 'Linguagens e suas Tecnologias')->firstOrFail();
        $teacher = $this->userWithRole(PersonSchoolRole::ROLE_TEACHER, $year->school_id, 'docente@ctjj.org');

        $this->actingAs($admin)
            ->post(route('academic-years.courses.store', $year), [
                'name' => '3º Ano',
                'itinerary_name' => 'Aprofundamento de Estudos',
                'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
                'modality' => AcademicCourse::MODALITY_REGULAR,
                'status' => 'iniciado',
                'workload_hours' => 1000,
                'class_hour_minutes' => 50,
                'active' => '1',
            ])
            ->assertRedirect(route('academic-years.courses.show', [$year, 1]));

        $course = $year->courses()->firstOrFail();

        $this->actingAs($admin)
            ->post(route('academic-years.courses.components.store', [$year, $course]), [
                'catalog_component_id' => HistoryCurriculumComponent::where('education_stage', $course->stage)->where('name', 'Língua Portuguesa')->where('knowledge_area_id', $area->id)->value('id'),
                'workload_mode' => 'weekly_lessons',
                'weekly_lessons' => '5',
                'active' => '1',
            ])
            ->assertRedirect(route('academic-years.courses.show', [$year, $course]));

        $this->actingAs($admin)
            ->post(route('academic-years.classes.store', $year), [
                'name' => '3º Ano A',
                'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
                'shift' => 'Vespertino',
                'starts_period_id' => $firstPeriod->id,
                'ends_period_id' => $lastPeriod->id,
                'course_ids' => [$course->id],
                'active' => '1',
            ])
            ->assertRedirect(route('academic-years.classes.show', [$year, 1]));

        $course->refresh()->load('components');

        $this->assertDatabaseHas('academic_courses', [
            'academic_year_id' => $year->id,
            'name' => '3º Ano',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'class_hour_minutes' => 50,
        ]);
        $this->assertEqualsWithDelta(166.67, $course->calculatedWorkloadHours(), 0.001);
        $this->assertDatabaseHas('curriculum_components', [
            'academic_course_id' => $course->id,
            'name' => 'Língua Portuguesa',
        ]);
        $this->assertDatabaseHas('school_classes', [
            'academic_year_id' => $year->id,
            'starts_period_id' => $firstPeriod->id,
            'ends_period_id' => $lastPeriod->id,
            'name' => '3º Ano A',
        ]);
        $class = $year->classes()->firstOrFail();
        $this->assertSame('2026-02-02', $class->starts_at->toDateString());
        $this->assertSame('2026-12-18', $class->ends_at->toDateString());
        $this->assertEqualsWithDelta(166.67, $class->plannedWorkloadHours(), 0.001);

        $this->actingAs($admin)
            ->get(route('academic-years.show', $year))
            ->assertOk()
            ->assertSee('166,67 horas previstas');

        $this->actingAs($admin)
            ->get(route('academic-years.classes.edit', [$year, $class]))
            ->assertOk()
            ->assertSee('name="shift"', false)
            ->assertSee('name="stage"', false)
            ->assertSee('<option value="medio" selected', false)
            ->assertSee('<option value="Vespertino" selected', false)
            ->assertSee('Formação Geral Básica')
            ->assertSee('Itinerário Formativo')
            ->assertDontSee('name="starts_at"', false)
            ->assertDontSee('name="ends_at"', false)
            ->assertSee('name="starts_period_id"', false)
            ->assertSee('name="ends_period_id"', false);
        $this->assertFalse($course->isItineraryMatrix());
        $this->assertTrue((new AcademicCourse([
            'stage' => AcademicCourse::STAGE_TECHNICAL,
            'modality' => AcademicCourse::MODALITY_PROFESSIONAL_TECHNOLOGICAL,
        ]))->isItineraryMatrix());
        $this->assertDatabaseHas('academic_course_school_class', [
            'academic_course_id' => $course->id,
        ]);
        $this->assertDatabaseHas('school_class_components', [
            'curriculum_component_id' => $course->components->first()->id,
            'teacher_person_id' => null,
            'active' => true,
        ]);
    }

    public function test_period_loads_keep_one_component_and_validate_matrix_periods(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        foreach ([['01-20', '04-10'], ['04-11', '07-10'], ['07-11', '09-30'], ['10-01', '12-18']] as $i => [$start, $end]) {
            $year->periods()->create(['name' => 'Bimestre '.($i + 1), 'position' => $i + 1, 'starts_at' => '2026-'.$start, 'ends_at' => '2026-'.$end]);
        }
        $course = $year->courses()->create(['name' => '3º Ano', 'stage' => 'medio', 'class_hour_minutes' => 50]);
        $area = KnowledgeArea::create(['name' => 'Linguagens e suas Tecnologias', 'formation' => 'Formação Geral Básica']);
        $component = $course->components()->create(['knowledge_area_id' => $area->id, 'name' => 'Língua Inglesa', 'weekly_lessons' => 2]);
        $periods = $year->periods()->orderBy('position')->get();
        $loads = $periods->mapWithKeys(fn ($period, $index) => [$period->id => ['weekly_lessons' => $index < 2 ? 2 : 1, 'workload_hours' => $index < 2 ? 15 : null]])->all();
        $definition = $component->historyCatalogEntries()->firstOrFail();
        $url = route('academic-years.courses.components.update', [$year, $course, $component]);
        $data = ['catalog_component_id' => $definition->id, 'workload_mode' => 'periods', 'period_loads' => $loads];
        $this->actingAs($admin)->put($url, $data)->assertSessionHasNoErrors()->assertRedirect();
        $component->refresh();
        $this->assertNull($component->weekly_lessons);
        $this->assertNull($component->workload_hours);
        $this->assertEquals(46.67, $component->calculatedWorkloadHours());
        $this->assertEquals(30, $component->calculatedWorkloadHoursForPeriods($periods->take(2)));
        $this->assertSame('2 / 2 / 1 / 1', $component->weeklyLessonsLabel());
        $matrixMethod = new ReflectionMethod(AcademicMatricesPdfController::class, 'matrixGroups');
        $group = $matrixMethod->invoke(app(AcademicMatricesPdfController::class), collect([$course->fresh()]), $year->school_id)->first();
        $row = collect($group['rows'])->flatMap(fn ($formation) => $formation['areas'])->flatMap(fn ($area) => $area['components'])->first();
        foreach ([$row['loads'][$course->id], $group['rows']->first()['subtotals'][$course->id], $group['totals'][$course->id]] as $load) {
            $this->assertSame('2 / 2 / 1 / 1', $load['weekly']);
            $this->assertEqualsWithDelta(140 / 3, $load['annual_hours'], 0.0001);
        }
        $this->assertSame(2, $component->weeklyLessonsForDate($periods[0]->starts_at));
        $this->assertSame(1, $component->weeklyLessonsForDate($periods[2]->starts_at));
        $this->get(route('academic-years.courses.components.show', [$year, $course, $component]))->assertOk()->assertSee('Por período letivo');
        $invalid = $data;
        $invalid['period_loads'][999999] = ['weekly_lessons' => 1];
        $this->put($url, $invalid)->assertSessionHasErrors('period_loads');
        $invalid = $data;
        $invalid['period_loads'][$periods[0]->id]['weekly_lessons'] = 0;
        $this->put($url, $invalid)->assertSessionHasErrors('period_loads');
        $this->put($url, ['catalog_component_id' => $definition->id, 'workload_mode' => 'weekly_lessons', 'weekly_lessons' => 2])->assertSessionHasNoErrors();
        $this->assertNull($component->fresh()->period_loads);
        $this->assertEquals(66.67, $component->fresh()->calculatedWorkloadHours());
    }

    public function test_period_loads_require_separate_schedule_versions_for_different_weekly_rates(): void
    {
        $year = $this->academicYear();
        foreach ([['01-20', '04-10'], ['04-11', '07-10'], ['07-11', '09-30'], ['10-01', '12-18']] as $i => [$start, $end]) {
            $year->periods()->create(['name' => 'Bimestre '.($i + 1), 'position' => $i + 1, 'starts_at' => '2026-'.$start, 'ends_at' => '2026-'.$end]);
        }
        $course = $year->courses()->create(['name' => '3º Ano', 'stage' => 'medio', 'class_hour_minutes' => 50]);
        $periods = $year->periods()->orderBy('position')->get();
        $loads = $periods->mapWithKeys(fn ($p, $i) => [$p->id => ['weekly_lessons' => $i < 2 ? 2 : 1]])->all();
        $component = $course->components()->create(['name' => 'Inglês', 'period_loads' => $loads]);
        $class = $year->classes()->create(['name' => '3º Ano']);
        $schedule = $class->schedules()->create(['name' => 'Anual', 'starts_at' => $periods[0]->starts_at, 'ends_at' => $periods[3]->ends_at]);
        $this->assertNull($component->weeklyLessonsForSchedule($schedule));
        $schedule->update(['starts_at' => $periods[2]->starts_at]);
        $this->assertSame(1, $component->weeklyLessonsForSchedule($schedule));
        $component->update(['period_loads' => [$periods[0]->id => ['weekly_lessons' => 0], $periods[2]->id => ['weekly_lessons' => 1]]]);
        $this->assertFalse($component->isActiveInPeriod($periods[0]));
        $this->assertFalse($component->isActiveInPeriod($periods[1]));
        $this->assertEquals(8.33, $component->calculatedWorkloadHours());
    }

    public function test_legacy_component_workload_editor_matches_calculation_and_can_switch_to_weekly(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $course = $year->courses()->create(['name' => '1º Ano', 'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'class_hour_minutes' => 50, 'active' => true]);
        $component = $course->components()->create(['name' => 'Arte', 'weekly_lessons' => 1, 'workload_hours' => 33, 'active' => true]);
        $this->assertEquals(33, $component->calculatedWorkloadHours($course));
        $response = $this->actingAs($admin)->get(route('academic-years.courses.components.show', [$year, $course, $component]));
        $response->assertOk()->assertSee('O cálculo usa 33 horas totais');
        $this->assertMatchesRegularExpression('/id="component_workload_mode_total"[^>]*checked/', $response->getContent());
        $this->actingAs($admin)->put(route('academic-years.courses.components.update', [$year, $course, $component]), [
            'catalog_component_id' => HistoryCurriculumComponent::where('education_stage', 'medio')->where('name', 'Arte')->where('formation', 'Formação Geral Básica')->value('id'), 'workload_mode' => 'weekly_lessons', 'weekly_lessons' => 1, 'active' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($component->fresh()->workload_hours);
        $this->assertEquals(33.33, $component->fresh()->calculatedWorkloadHours($course));
    }

    public function test_course_workload_is_recalculated_when_component_is_removed(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $course = $year->courses()->create([
            'name' => 'Ensino Médio',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'workload_hours' => 200,
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $remainingComponent = $course->components()->create([
            'name' => 'Matemática',
            'weekly_lessons' => 3,
            'active' => true,
        ]);
        $removedComponent = $course->components()->create([
            'name' => 'Física',
            'weekly_lessons' => 2,
            'active' => true,
        ]);
        $course->refreshWorkloadHours();

        $this->assertEqualsWithDelta(166.67, $course->fresh()->calculatedWorkloadHours(), 0.001);

        $this->actingAs($admin)
            ->delete(route('academic-years.courses.components.destroy', [$year, $course, $removedComponent]))
            ->assertRedirect(route('academic-years.courses.show', [$year, $course]));

        $course->refresh();

        $this->assertEqualsWithDelta(100.0, $course->calculatedWorkloadHours(), 0.001);
        $this->assertDatabaseHas('curriculum_components', [
            'id' => $remainingComponent->id,
            'academic_course_id' => $course->id,
        ]);
        $this->assertDatabaseMissing('curriculum_components', [
            'id' => $removedComponent->id,
        ]);
    }

    public function test_class_can_have_non_overlapping_schedule_versions_and_weekly_blocks(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $course = $year->courses()->create(['name' => '1º Ano', 'stage' => AcademicCourse::STAGE_HIGH_SCHOOL, 'status' => 'iniciado', 'class_hour_minutes' => 50, 'active' => true]);
        $component = $course->components()->create(['name' => 'Matemática', 'weekly_lessons' => 4, 'active' => true]);
        $class = $year->classes()->create(['name' => '1º Ano A', 'starts_at' => $year->starts_at, 'ends_at' => $year->ends_at, 'active' => true]);
        $class->courses()->attach($course);
        $assignment = $class->componentAssignments()->create(['curriculum_component_id' => $component->id, 'active' => true]);

        $this->actingAs($admin)->post(route('academic-years.classes.schedules.store', [$year, $class]), [
            'name' => 'Horário regular', 'starts_at' => '2026-01-20', 'ends_at' => '2026-06-30',
        ])->assertRedirect();
        $schedule = $class->schedules()->firstOrFail();

        $this->actingAs($admin)->post(route('academic-years.classes.schedules.slots.store', [$year, $class, $schedule]), [
            'weekday' => 1, 'type' => 'aula', 'school_class_component_id' => $assignment->id, 'starts_at' => '06:00', 'ends_at' => '06:50',
        ])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('academic-years.classes.schedules.slots.store', [$year, $class, $schedule]), [
            'weekday' => 1, 'type' => 'intervalo', 'starts_at' => '06:50', 'ends_at' => '07:15', 'label' => 'Intervalo',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('school_class_schedule_slots', ['school_class_schedule_id' => $schedule->id, 'weekday' => 1, 'starts_at' => '06:00', 'ends_at' => '06:50']);
        $this->actingAs($admin)->post(route('academic-years.classes.schedules.store', [$year, $class]), [
            'name' => 'Sobreposto', 'starts_at' => '2026-06-15', 'ends_at' => '2026-07-10',
        ])->assertSessionHasErrors('starts_at');
    }

    public function test_schedule_creation_uses_academic_year_dates_when_class_dates_are_missing(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $course = $year->courses()->create(['name' => '1º Ano', 'stage' => AcademicCourse::STAGE_HIGH_SCHOOL, 'status' => 'iniciado', 'class_hour_minutes' => 50, 'active' => true]);
        $class = $year->classes()->create(['name' => '1º Ano A', 'active' => true]);
        $class->courses()->attach($course);

        $this->actingAs($admin)
            ->post(route('academic-years.classes.schedules.store', [$year, $class]), [
                'name' => 'Horário regular',
                'starts_at' => $year->starts_at->toDateString(),
                'ends_at' => $year->ends_at->toDateString(),
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('school_class_schedules', [
            'school_class_id' => $class->id,
            'name' => 'Horário Regular',
        ]);
    }

    public function test_schedule_blocks_respect_school_saturdays_and_weekly_lesson_limit(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $course = $year->courses()->create(['name' => '1º Ano', 'stage' => AcademicCourse::STAGE_HIGH_SCHOOL, 'status' => 'iniciado', 'class_hour_minutes' => 50, 'active' => true]);
        $component = $course->components()->create(['name' => 'Filosofia', 'weekly_lessons' => 1, 'active' => true]);
        $class = $year->classes()->create(['name' => '1º Ano A', 'starts_at' => $year->starts_at, 'ends_at' => $year->ends_at, 'active' => true]);
        $class->courses()->attach($course);
        $assignment = $class->componentAssignments()->create(['curriculum_component_id' => $component->id, 'active' => true]);
        $schedule = $class->schedules()->create(['name' => 'Horário regular', 'starts_at' => '2026-01-20']);

        $this->actingAs($admin)->post(route('academic-years.classes.schedules.slots.store', [$year, $class, $schedule]), [
            'weekday' => 6,
            'type' => 'aula',
            'school_class_component_id' => $assignment->id,
            'starts_at' => '06:00',
            'ends_at' => '06:40',
        ])->assertSessionHasErrors('weekday');

        $this->actingAs($admin)->post(route('academic-years.classes.schedules.slots.store', [$year, $class, $schedule]), [
            'weekday' => 1,
            'type' => 'aula',
            'school_class_component_id' => $assignment->id,
            'starts_at' => '06:00',
            'ends_at' => '06:40',
        ])->assertSessionHasNoErrors();

        $this->actingAs($admin)->post(route('academic-years.classes.schedules.slots.store', [$year, $class, $schedule]), [
            'weekday' => 2,
            'type' => 'aula',
            'school_class_component_id' => $assignment->id,
            'starts_at' => '06:00',
            'ends_at' => '06:40',
        ])->assertSessionHasErrors('school_class_component_id');
    }

    public function test_schedule_block_can_be_created_when_schedule_and_class_have_no_end_date(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $course = $year->courses()->create(['name' => '1º Ano', 'stage' => AcademicCourse::STAGE_HIGH_SCHOOL, 'status' => 'iniciado', 'class_hour_minutes' => 50, 'active' => true]);
        $component = $course->components()->create(['name' => 'Filosofia', 'weekly_lessons' => 1, 'active' => true]);
        $class = $year->classes()->create(['name' => '1º Ano A', 'starts_at' => null, 'ends_at' => null, 'active' => true]);
        $class->courses()->attach($course);
        $assignment = $class->componentAssignments()->create(['curriculum_component_id' => $component->id, 'active' => true]);
        $schedule = $class->schedules()->create(['name' => 'Horário regular', 'starts_at' => '2026-01-20']);

        $this->actingAs($admin)->post(route('academic-years.classes.schedules.slots.store', [$year, $class, $schedule]), [
            'weekday' => 1,
            'type' => 'aula',
            'school_class_component_id' => $assignment->id,
            'starts_at' => '07:00',
            'ends_at' => '07:50',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('school_class_schedule_slots', ['school_class_schedule_id' => $schedule->id, 'starts_at' => '07:00', 'ends_at' => '07:50']);
    }

    public function test_schedule_block_can_be_updated_and_schedule_pdfs_create_verifiable_documents(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $course = $year->courses()->create(['name' => '1º Ano', 'stage' => AcademicCourse::STAGE_HIGH_SCHOOL, 'status' => 'iniciado', 'class_hour_minutes' => 50, 'active' => true]);
        $component = $course->components()->create(['name' => 'História', 'weekly_lessons' => 2, 'active' => true]);
        $class = $year->classes()->create(['name' => '1º Ano A', 'starts_at' => $year->starts_at, 'ends_at' => $year->ends_at, 'active' => true]);
        $class->courses()->attach($course);
        $assignment = $class->componentAssignments()->create(['curriculum_component_id' => $component->id, 'active' => true]);
        $schedule = $class->schedules()->create(['name' => 'Horário regular', 'starts_at' => '2026-01-20']);
        $slot = $schedule->slots()->create([
            'weekday' => 1,
            'type' => 'aula',
            'school_class_component_id' => $assignment->id,
            'starts_at' => '06:00',
            'ends_at' => '06:50',
        ]);

        $this->actingAs($admin)->put(route('academic-years.classes.schedules.slots.update', [$year, $class, $schedule, $slot]), [
            'weekday' => 2,
            'type' => 'aula',
            'school_class_component_id' => $assignment->id,
            'starts_at' => '07:00',
            'ends_at' => '07:45',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('school_class_schedule_slots', [
            'id' => $slot->id,
            'weekday' => 2,
            'starts_at' => '07:00',
            'ends_at' => '07:45',
        ]);

        $this->actingAs($admin)
            ->get(route('academic-years.classes.schedules.pdf', [$year, $class, 'schedule' => $schedule->id]))
            ->assertOk()
            ->assertHeader('content-disposition');

        $this->actingAs($admin)
            ->get(route('academic-years.schedules-pdf', $year))
            ->assertOk()
            ->assertHeader('content-disposition');

        $this->assertDatabaseHas('issued_documents', ['type' => 'class-schedule', 'school_id' => $year->school_id]);
        $this->assertDatabaseHas('issued_documents', ['type' => 'academic-year-schedules', 'school_id' => $year->school_id]);
    }

    public function test_component_weekly_lessons_must_be_integer(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $course = $year->courses()->create([
            'name' => 'Ensino Médio',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('academic-years.courses.components.store', [$year, $course]), [
                'catalog_component_id' => HistoryCurriculumComponent::where('education_stage', $course->stage)->where('name', 'Matemática')->value('id'),
                'workload_mode' => 'weekly_lessons',
                'weekly_lessons' => '2.5',
                'active' => '1',
            ])
            ->assertSessionHasErrors('weekly_lessons');

        $this->assertDatabaseMissing('curriculum_components', [
            'academic_course_id' => $course->id,
            'name' => 'Matemática',
        ]);
    }

    public function test_area_usage_detaching_and_deletion_preserve_components_and_require_administrator(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'manager-area-usage@ctjj.org');
        $course = $year->courses()->create(['name' => 'Matriz dos usos', 'stage' => 'fundamental', 'active' => true]);
        $area = KnowledgeArea::query()->create(['name' => 'Área para revisão', 'formation' => CurriculumCatalog::FORMATION_FGB]);
        $first = $course->components()->create(['name' => 'Componente preservado', 'knowledge_area_id' => $area->id]);
        $second = $course->components()->create(['name' => 'Outro componente', 'knowledge_area_id' => $area->id]);
        $this->actingAs($manager)->delete(route('knowledge-areas.detach', [$area, $first]))->assertForbidden();
        $this->delete(route('knowledge-areas.detach-all', $area))->assertForbidden();
        $this->delete(route('knowledge-areas.destroy', $area))->assertForbidden();
        $this->actingAs($admin)->get(route('knowledge-areas.usages', $area))->assertOk()->assertSee($first->name)->assertSee($course->name)->assertSee($year->school->name);
        $this->delete(route('knowledge-areas.destroy', $area))->assertSessionHasErrors('area');
        $this->delete(route('knowledge-areas.detach', [$area, $first]))->assertSessionHasErrors('area');
        $this->delete(route('knowledge-areas.detach-all', $area))->assertSessionHasErrors('area');
        $this->assertSame($area->id, $first->fresh()->knowledge_area_id);
        $this->assertSame($area->id, $second->fresh()->knowledge_area_id);
        $this->delete(route('knowledge-areas.destroy', $area))->assertSessionHasErrors('area');
    }

    public function test_explicit_area_formation_controls_components_across_stages_and_can_be_edited(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'area-manager@ctjj.org');
        $this->actingAs($manager)->get(route('knowledge-areas.index'))->assertForbidden();
        $this->post(route('knowledge-areas.store'), ['name' => 'Nova área', 'formation' => CurriculumCatalog::FORMATION_FGB])->assertForbidden();
        $this->actingAs($admin)->post(route('knowledge-areas.store'), ['name' => 'Área escolhida', 'formation' => CurriculumCatalog::FORMATION_COMPLEMENTARY])->assertSessionHasNoErrors();
        $area = KnowledgeArea::query()->where('name', 'Área Escolhida')->firstOrFail();
        $course = $year->courses()->create(['name' => 'Fundamental', 'stage' => AcademicCourse::STAGE_ELEMENTARY, 'status' => 'curricular', 'active' => true]);
        $component = $course->components()->create(['name' => 'Língua Portuguesa', 'workload_hours' => 80]);
        HistoryCurriculumComponent::create(['name' => $component->name, 'education_stage' => 'fundamental', 'formation' => 'Parte Complementar', 'knowledge_area_id' => $area->id]);
        $this->get(route('academic-years.courses.components.show', [$year, $course, $component]))->assertOk()->assertSee('name="catalog_component_id"', false);
        $this->put(route('academic-years.courses.components.update', [$year, $course, $component]), [
            'catalog_component_id' => HistoryCurriculumComponent::where('education_stage', 'fundamental')->where('name', $component->name)->where('knowledge_area_id', $area->id)->value('id'), 'workload_mode' => 'workload_hours', 'workload_hours' => 80,
        ])->assertSessionHasNoErrors();
        $this->assertSame($area->id, $component->refresh()->knowledge_area_id);
        $this->assertSame(CurriculumCatalog::FORMATION_COMPLEMENTARY, CurriculumCatalog::formationLabelForArea($course, $component->area));
        $this->put(route('knowledge-areas.update', $area), ['name' => $area->name, 'formation' => CurriculumCatalog::FORMATION_FGB])->assertSessionHasNoErrors();
        $this->assertSame(CurriculumCatalog::FORMATION_FGB, CurriculumCatalog::formationLabelForArea($course, $area->refresh()));
        $course->stage = AcademicCourse::STAGE_HIGH_SCHOOL;
        $this->assertSame(CurriculumCatalog::FORMATION_FGB, CurriculumCatalog::formationLabelForArea($course, $area));
        $this->assertSame('Formação não definida', CurriculumCatalog::formationLabelForArea($course, null));
        $this->put(route('knowledge-areas.update', $area), ['name' => $area->name, 'formation' => 'Inválida'])->assertSessionHasErrors('formation');
        $languages = KnowledgeArea::query()->where('name', 'Linguagens e suas Tecnologias')->firstOrFail();
        $course->stage = AcademicCourse::STAGE_ELEMENTARY;
        $this->assertSame(CurriculumCatalog::FORMATION_FGB, CurriculumCatalog::formationLabelForArea($course, $languages));
    }

    public function test_component_name_alone_cannot_create_an_unclassified_matrix_component(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $course = $year->courses()->create(['name' => 'Ensino Médio', 'stage' => 'medio']);
        $this->actingAs($admin)->post(route('academic-years.courses.components.store', [$year, $course]), [
            'name' => 'Biologia', 'workload_mode' => 'workload_hours', 'workload_hours' => 80,
        ])->assertSessionHasErrors('catalog_component_id');
        $this->assertSame(0, $course->components()->count());
    }

    public function test_component_requires_exactly_one_workload_definition(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $course = $year->courses()->create([
            'name' => 'Ensino Médio',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('academic-years.courses.components.store', [$year, $course]), [
                'catalog_component_id' => HistoryCurriculumComponent::where('education_stage', $course->stage)->where('name', 'Matemática')->value('id'),
                'workload_mode' => 'weekly_lessons',
                'weekly_lessons' => 5,
                'workload_hours' => 160,
                'active' => '1',
            ])
            ->assertSessionHasErrors('workload_hours');

        $this->actingAs($admin)
            ->post(route('academic-years.courses.components.store', [$year, $course]), [
                'catalog_component_id' => HistoryCurriculumComponent::where('education_stage', $course->stage)->where('name', 'Matemática')->value('id'),
                'workload_mode' => 'workload_hours',
                'active' => '1',
            ])
            ->assertSessionHasErrors('workload_hours');

        $this->assertDatabaseMissing('curriculum_components', [
            'academic_course_id' => $course->id,
            'name' => 'Matemática',
        ]);
    }

    public function test_component_area_options_follow_the_course_stage(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $unofficialArea = KnowledgeArea::query()->create([
            'name' => 'Informática',
            'sort_order' => 999,
            'active' => true,
        ]);
        $highSchool = $year->courses()->create([
            'name' => '2º Ano',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'curricular',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $elementarySchool = $year->courses()->create([
            'name' => '9º Ano',
            'stage' => AcademicCourse::STAGE_ELEMENTARY,
            'status' => 'curricular',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('academic-years.courses.show', [$year, $highSchool]))
            ->assertOk()
            ->assertSee('Linguagens e suas Tecnologias')
            ->assertSee('Ciências Humanas e Sociais Aplicadas')
            ->assertViewHas('knowledgeAreas', fn ($areas) => $areas->contains('name', 'Informática'));

        $this->actingAs($admin)
            ->get(route('academic-years.courses.show', [$year, $elementarySchool]))
            ->assertOk()
            ->assertSee('Linguagens')
            ->assertSee('Ciências Humanas')
            ->assertSee('Ensino Religioso')

            ->assertViewHas('knowledgeAreas', fn ($areas) => $areas->pluck('name')->intersect(['Itinerário Formativo', 'Linguagens e suas Tecnologias', 'Ciências Humanas e Sociais Aplicadas'])->isEmpty());

        HistoryCurriculumComponent::create(['name' => 'Informática Básica', 'knowledge_area_id' => $unofficialArea->id, 'education_stage' => 'medio', 'formation' => 'Parte Complementar', 'active' => true]);
        $this->actingAs($admin)
            ->post(route('academic-years.courses.components.store', [$year, $highSchool]), [
                'catalog_component_id' => HistoryCurriculumComponent::where('education_stage', 'medio')->where('name', 'Informática Básica')->value('id'),
                'workload_mode' => 'workload_hours',
                'workload_hours' => 40,
                'active' => '1',
            ])
            ->assertSessionHasNoErrors();
    }

    public function test_course_components_are_grouped_by_area_and_sorted_by_name(): void
    {
        $year = $this->academicYear();
        $languages = KnowledgeArea::query()->where('name', 'Linguagens')->firstOrFail();
        $math = KnowledgeArea::query()->where('name', 'Matemática')->firstOrFail();
        $course = $year->courses()->create([
            'name' => 'Ensino Médio',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);

        $course->components()->create(['name' => 'Redação', 'knowledge_area_id' => $languages->id, 'workload_hours' => 80, 'active' => true]);
        $course->components()->create(['name' => 'Álgebra', 'knowledge_area_id' => $math->id, 'workload_hours' => 80, 'active' => true]);
        $course->components()->create(['name' => 'Arte', 'knowledge_area_id' => $languages->id, 'workload_hours' => 80, 'active' => true]);

        $groups = $course->fresh()->load('components.area')->componentsGroupedByArea();

        $this->assertSame(['Linguagens', 'Matemática'], $groups->pluck('area')->all());
        $this->assertSame(['Arte', 'Redação'], $groups->first()['components']->pluck('name')->all());
        $this->assertSame(['Álgebra'], $groups->last()['components']->pluck('name')->all());
    }

    public function test_course_components_are_grouped_by_curriculum_formation_for_printing(): void
    {
        $year = $this->academicYear();
        $languages = KnowledgeArea::query()
            ->where('name', 'like', 'Linguagens%')
            ->where('name', 'like', '%Tecnologias')
            ->firstOrFail();
        $itinerary = KnowledgeArea::query()->where('name', 'like', 'Itiner%')->firstOrFail();
        $course = $year->courses()->create([
            'name' => 'Ensino Médio',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);

        $course->components()->create(['name' => 'Arte', 'knowledge_area_id' => $languages->id, 'workload_hours' => 80, 'active' => true]);
        $course->components()->create(['name' => 'Projeto de Vida', 'knowledge_area_id' => $itinerary->id, 'workload_hours' => 80, 'active' => true]);

        $groups = $course->fresh()->load('components.area')->componentsGroupedByFormationAndArea();

        $this->assertSame(
            [CurriculumCatalog::FORMATION_FGB, CurriculumCatalog::FORMATION_ITINERARY],
            $groups->pluck('formation')->all()
        );
        $this->assertSame(1, $groups->first()['rowspan']);
        $this->assertSame(1, $groups->last()['rowspan']);
        $this->assertSame('Itinerário Formativo', $groups->last()['areas']->first()['area']);

        $course->update(['itinerary_name' => 'Cultura Digital e Projeto de Vida']);
        $namedGroups = $course->fresh()->load('components.area')->componentsGroupedByFormationAndArea();
        $this->assertSame('Itinerário Formativo', $namedGroups->last()['areas']->first()['area']);
    }

    public function test_technical_course_name_identifies_its_itinerary_area(): void
    {
        $year = $this->academicYear();
        $technicalArea = KnowledgeArea::query()->where('name', 'like', 'Educação Profissional%')->firstOrFail();
        $course = $year->courses()->create([
            'name' => 'Técnico em Móveis',
            'stage' => AcademicCourse::STAGE_TECHNICAL,
            'status' => 'curricular',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $course->components()->create([
            'name' => 'Desenho Técnico I',
            'knowledge_area_id' => $technicalArea->id,
            'workload_hours' => 80,
            'active' => true,
        ]);

        $groups = $course->fresh()->load('components.area')->componentsGroupedByFormationAndArea();

        $this->assertSame('Formação Técnica Profissional', $groups->first()['formation']);
        $this->assertSame('Educação Profissional e Tecnológica', $groups->first()['areas']->first()['area']);
    }

    public function test_class_cannot_be_created_for_matrix_without_components(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $course = $year->courses()->create([
            'name' => '3º Ano',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $period = $year->periods()->create([
            'name' => 'I Bimestre',
            'starts_at' => '2026-02-02',
            'ends_at' => '2026-04-10',
            'position' => 1,
        ]);

        $this->actingAs($admin)
            ->post(route('academic-years.classes.store', $year), [
                'name' => '3º Ano A',
                'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
                'course_ids' => [$course->id],
                'starts_period_id' => $period->id,
                'ends_period_id' => $period->id,
                'active' => '1',
            ])
            ->assertSessionHasErrors('course_ids');

        $this->assertDatabaseMissing('school_classes', [
            'academic_year_id' => $year->id,
            'name' => '3º Ano A',
        ]);
    }

    public function test_elementary_class_cannot_receive_high_school_itinerary_matrix(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $period = $year->periods()->create([
            'name' => 'I Bimestre',
            'starts_at' => '2026-02-02',
            'ends_at' => '2026-04-10',
            'position' => 1,
        ]);
        $elementary = $year->courses()->create([
            'name' => '9º Ano',
            'stage' => AcademicCourse::STAGE_ELEMENTARY,
            'modality' => AcademicCourse::MODALITY_REGULAR,
            'status' => 'curricular',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $elementary->components()->create(['name' => 'Matemática', 'weekly_lessons' => 5, 'active' => true]);
        $itinerary = $year->courses()->create([
            'name' => 'Técnico em Móveis',
            'stage' => AcademicCourse::STAGE_TECHNICAL,
            'modality' => AcademicCourse::MODALITY_PROFESSIONAL_TECHNOLOGICAL,
            'status' => 'curricular',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $itinerary->components()->create(['name' => 'Desenho Técnico', 'workload_hours' => 80, 'active' => true]);

        $this->actingAs($admin)
            ->get(route('academic-years.classes.create', $year))
            ->assertOk()
            ->assertSee('Etapa de ensino')
            ->assertSee('data-course-stage="fundamental"', false)
            ->assertSee('data-matrix-group="itinerary"', false);

        $this->actingAs($admin)
            ->post(route('academic-years.classes.store', $year), [
                'name' => '9º Ano A',
                'stage' => AcademicCourse::STAGE_ELEMENTARY,
                'course_ids' => [$elementary->id, $itinerary->id],
                'starts_period_id' => $period->id,
                'ends_period_id' => $period->id,
                'active' => '1',
            ])
            ->assertSessionHasErrors('course_ids');

        $this->assertDatabaseMissing('school_classes', ['name' => '9º Ano A']);
    }

    public function test_class_component_can_receive_temporary_substitute_teacher(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $teacher = $this->userWithRole(PersonSchoolRole::ROLE_TEACHER, $year->school_id, 'titular@ctjj.org');
        $substitute = $this->userWithRole(PersonSchoolRole::ROLE_TEACHER, $year->school_id, 'substituto@ctjj.org');
        $course = $year->courses()->create([
            'name' => 'Ensino Médio',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $component = $course->components()->create([
            'name' => 'Matemática',
            'workload_hours' => 120,
            'active' => true,
        ]);
        $class = $year->classes()->create([
            'name' => '1º Ano A',
            'active' => true,
        ]);
        $class->courses()->attach($course);
        $assignment = $class->componentAssignments()->create([
            'curriculum_component_id' => $component->id,
            'teacher_person_id' => $teacher->person_id,
            'active' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('academic-years.classes.components.substitutions.store', [$year, $class, $assignment]), [
                'substitute_teacher_person_id' => $substitute->person_id,
                'starts_at' => '2026-03-01',
                'ends_at' => '2026-03-20',
                'notes' => 'Licença temporária.',
            ])
            ->assertRedirect(route('academic-years.classes.show', [$year, $class]));

        $this->assertDatabaseHas('school_class_component_substitutions', [
            'school_class_component_id' => $assignment->id,
            'substitute_teacher_person_id' => $substitute->person_id,
            'starts_at' => '2026-03-01 00:00:00',
            'ends_at' => '2026-03-20 00:00:00',
        ]);
    }

    public function test_school_management_can_change_teacher_after_calendar_approval(): void
    {
        $year = $this->academicYear();
        $year->update(['approved_at' => '2025-12-15']);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'coordenacao-docente@ctjj.org');
        $teacher = $this->userWithRole(PersonSchoolRole::ROLE_TEACHER, $year->school_id, 'nova-docencia@ctjj.org');
        $course = $year->courses()->create([
            'name' => 'Ensino Médio',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $component = $course->components()->create(['name' => 'Matemática', 'weekly_lessons' => 5, 'active' => true]);
        $class = $year->classes()->create(['name' => '1º Ano A', 'active' => true]);
        $class->courses()->attach($course);
        $assignment = $class->componentAssignments()->create([
            'curriculum_component_id' => $component->id,
            'active' => true,
        ]);

        $this->actingAs($manager)
            ->get(route('academic-years.classes.show', [$year, $class]))
            ->assertOk()
            ->assertSee($teacher->person->full_name);

        $this->actingAs($manager)
            ->put(route('academic-years.classes.components.update', [$year, $class, $assignment]), [
                'teacher_person_id' => $teacher->person_id,
                'active' => '1',
            ])
            ->assertRedirect(route('academic-years.classes.show', [$year, $class]));

        $this->assertDatabaseHas('school_class_components', [
            'id' => $assignment->id,
            'teacher_person_id' => $teacher->person_id,
            'active' => true,
        ]);
    }

    public function test_administrator_can_duplicate_course_matrix_with_components(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $area = KnowledgeArea::query()->where('name', 'Linguagens e suas Tecnologias')->firstOrFail();
        $course = $year->courses()->create([
            'name' => '1º Ano',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'modality' => AcademicCourse::MODALITY_REGULAR,
            'status' => 'iniciado',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $course->components()->create([
            'name' => 'Língua Portuguesa',
            'knowledge_area_id' => $area->id,
            'weekly_lessons' => 5,
            'active' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('academic-years.courses.duplicate', [$year, $course]))
            ->assertRedirect();

        $copy = $year->courses()
            ->where('name', 'Cópia de 1º Ano')
            ->with('components')
            ->firstOrFail();

        $this->assertSame(AcademicCourse::STAGE_HIGH_SCHOOL, $copy->stage);
        $this->assertSame(AcademicCourse::MODALITY_REGULAR, $copy->modality);
        $this->assertSame('curricular', $copy->status);
        $this->assertSame(50, (int) $copy->class_hour_minutes);
        $this->assertCount(1, $copy->components);

        $component = $copy->components->first();
        $this->assertSame('Língua Portuguesa', $component->name);
        $this->assertSame($area->id, $component->knowledge_area_id);
        $this->assertSame(5, $component->weekly_lessons);
        $this->assertEqualsWithDelta(166.67, $copy->calculatedWorkloadHours(), 0.001);
    }

    public function test_enrollment_can_be_transferred_reclassified_and_exported_as_pdf(): void
    {
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $this->reclassificationPeriods($year);
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $year->school_id, 'aluno.reclassificacao@ctjj.org');
        $courseA = $year->courses()->create([
            'name' => '1º Ano',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $courseA->components()->create(['name' => 'Matemática', 'workload_hours' => 120, 'active' => true]);
        $courseB = $year->courses()->create([
            'name' => '2º Ano',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $courseB->components()->create(['name' => 'Matemática', 'workload_hours' => 120, 'active' => true]);
        $classA = $year->classes()->create(['name' => '1º Ano A', 'active' => true]);
        $classA->courses()->attach($courseA);
        $classB = $year->classes()->create(['name' => '2º Ano A', 'active' => true]);
        $classB->courses()->attach($courseB);

        $enrollment = $classA->enrollments()->create([
            'person_id' => $student->person_id,
            'enrolled_by_person_id' => $manager->person_id,
            'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $enrollment->courses()->attach($courseA);

        $process = $this->recordReclassification($manager, $enrollment, $courseB);
        $this->actingAs($manager)
            ->post(route('enrollments.reclassify', $enrollment), [
                'target_school_class_id' => $classB->id,
                'reclassification_registration_id' => $process,
                'course_ids' => [$courseB->id],
                'reclassified_at' => '2026-04-01',
                'notes' => 'Reclassificação pedagógica.',
            ])
            ->assertRedirect(route('classes.enrollments.index', $classA));

        $newEnrollment = StudentEnrollment::query()
            ->where('school_class_id', $classB->id)
            ->where('person_id', $student->person_id)
            ->firstOrFail();

        $this->assertSame($enrollment->id, $newEnrollment->reclassified_from_enrollment_id);
        $this->assertSame($process, $newEnrollment->reclassificationRegistration->id);
        $this->assertDatabaseHas('student_enrollments', [
            'id' => $enrollment->id,
            'status' => StudentEnrollment::STATUS_RECLASSIFIED,
            'final_result_status' => StudentEnrollment::FINAL_RECLASSIFIED,
            'final_result_calculated_by_person_id' => $manager->person_id,
        ]);
        $this->assertSame('Matrícula encerrada por reclassificação.', $enrollment->fresh()->final_result_details['reason']);
        $this->assertNotNull($enrollment->fresh()->final_result_calculated_at);
        $this->assertNull($newEnrollment->final_result_status);

        $secondPeriod = $year->periods()->where('position', 2)->firstOrFail();
        $assessment = DiaryAssessment::create(['school_class_id' => $classB->id,
            'curriculum_component_id' => $courseB->components()->firstOrFail()->id,
            'academic_period_id' => $secondPeriod->id, 'school_assessment_rule_id' => $secondPeriod->assessmentRules()->firstOrFail()->id,
            'title' => 'Avaliação do período da transferência', 'assessment_date' => '2026-05-01']);
        $assessment->results()->create(['student_enrollment_id' => $newEnrollment->id, 'score' => 8]);

        $this->actingAs($manager)
            ->patch(route('enrollments.transfer', $newEnrollment), [
                'transferred_at' => '2026-05-01',
                'confirm_transfer' => '1',
                'notes' => 'Transferência externa.',
            ])
            ->assertRedirect(route('classes.enrollments.index', $classB));

        $this->assertDatabaseHas('student_enrollments', [
            'id' => $newEnrollment->id,
            'status' => StudentEnrollment::STATUS_TRANSFERRED,
            'transferred_at' => '2026-05-01 00:00:00',
        ]);

        $this->actingAs($manager)
            ->get(route('enrollments.pdf', $newEnrollment))
            ->assertOk()
            ->assertHeader('content-disposition');

        $this->assertDatabaseHas('issued_documents', [
            'type' => 'student-enrollment',
            'person_id' => $student->person_id,
            'school_id' => $year->school_id,
        ]);
    }

    public function test_reclassification_is_limited_to_first_period_and_missing_date_defaults_to_second_period_start(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $this->reclassificationPeriods($year);
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $year->school_id, 'regra.reclassificacao@ctjj.org');
        $course = $year->courses()->create(['name' => '1º Ano', 'stage' => AcademicCourse::STAGE_HIGH_SCHOOL, 'active' => true]);
        $from = $year->classes()->create(['name' => 'Origem', 'active' => true]);
        $from->courses()->attach($course);
        $to = $year->classes()->create(['name' => 'Destino', 'active' => true]);
        $next = $year->courses()->create(['name' => '2º Ano', 'stage' => AcademicCourse::STAGE_HIGH_SCHOOL, 'active' => true]);
        $to->courses()->attach($next);
        $enrollment = $from->enrollments()->create(['person_id' => $student->person_id, 'enrolled_at' => '2026-02-01', 'status' => 'matriculado']);
        $enrollment->courses()->attach($course);
        $payload = ['target_school_class_id' => $to->id, 'course_ids' => [$next->id]];
        $this->actingAs($admin)->post(route('enrollments.reclassify', $enrollment), $payload + ['reclassified_at' => '2026-06-01'])
            ->assertSessionHasErrors('reclassified_at');
        $this->assertDatabaseMissing('student_enrollments', ['school_class_id' => $to->id, 'person_id' => $student->person_id]);
        $this->post(route('enrollments.reclassify', $enrollment), $payload)->assertSessionHasErrors('reclassification_registration_id');
        $late = $this->recordReclassification($admin, $enrollment, $next, '2026-04-22');
        $this->post(route('enrollments.reclassify', $enrollment), $payload + ['reclassification_registration_id' => $late])
            ->assertSessionHasErrors('reclassification_registration_id');
        $payload['reclassification_registration_id'] = $this->recordReclassification($admin, $enrollment, $next);
        $this->flushSession();
        $this->actingAs($admin)->post(route('enrollments.reclassify', $enrollment), $payload)->assertSessionHasNoErrors();
        $destination = $to->enrollments()->firstOrFail();
        $this->assertSame('2026-04-22', $destination->enrolled_at->toDateString());
        $this->assertSame('2026-04-21', $enrollment->fresh()->attendanceEndsAt());
        $this->assertNull($destination->attendanceEndsAt());
    }

    public function test_reclassification_result_backfill_only_updates_unfinished_historical_results(): void
    {
        $year = $this->academicYear();
        $class = $year->classes()->create(['name' => 'Turma histórica', 'active' => true]);
        $makeEnrollment = function (string $name, string $status, ?string $result) use ($class): StudentEnrollment {
            $student = Person::query()->create(['full_name' => $name]);

            return $class->enrollments()->create([
                'person_id' => $student->id,
                'enrolled_at' => '2025-02-01',
                'status' => $status,
                'type' => StudentEnrollment::TYPE_REGULAR,
                'final_result_status' => $result,
            ]);
        };

        $withoutResult = $makeEnrollment('Reclassificado sem resultado', StudentEnrollment::STATUS_RECLASSIFIED, null);
        $pending = $makeEnrollment('Reclassificado pendente', StudentEnrollment::STATUS_RECLASSIFIED, StudentEnrollment::FINAL_PENDING);
        $alreadyFinal = $makeEnrollment('Resultado já registrado', StudentEnrollment::STATUS_RECLASSIFIED, StudentEnrollment::FINAL_APPROVED);
        $unrelated = $makeEnrollment('Outra matrícula', StudentEnrollment::STATUS_ENROLLED, null);

        $migration = require database_path('migrations/2026_10_23_000001_backfill_reclassified_enrollment_results.php');
        $migration->up();

        foreach ([$withoutResult, $pending] as $enrollment) {
            $enrollment->refresh();
            $this->assertSame(StudentEnrollment::FINAL_RECLASSIFIED, $enrollment->final_result_status);
            $this->assertSame('Matrícula encerrada por reclassificação.', $enrollment->final_result_details['reason']);
            $this->assertNotNull($enrollment->final_result_calculated_at);
            $this->assertNull($enrollment->final_result_calculated_by_person_id);
        }
        $this->assertSame(StudentEnrollment::FINAL_APPROVED, $alreadyFinal->fresh()->final_result_status);
        $this->assertNull($unrelated->fresh()->final_result_status);
    }

    public function test_enrollment_cancellation_preserves_history_and_blocks_new_movements(): void
    {
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $year->school_id, 'aluno.cancelamento@ctjj.org');
        $course = $year->courses()->create([
            'name' => '2º Ano',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'active' => true,
        ]);
        $schoolClass = $year->classes()->create(['name' => '2º Ano A', 'active' => true]);
        $schoolClass->courses()->attach($course);
        $enrollment = $schoolClass->enrollments()->create([
            'person_id' => $student->person_id,
            'enrolled_by_person_id' => $administrator->person_id,
            'enrolled_at' => '2026-02-02',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $enrollment->courses()->attach($course);

        $this->actingAs($administrator)
            ->patch(route('enrollments.cancel', $enrollment), [
                'cancelled_at' => '2026-03-10',
                'notes' => 'Desistência formalizada pela família.',
            ])
            ->assertRedirect(route('classes.enrollments.index', $schoolClass));

        $this->assertDatabaseHas('student_enrollments', [
            'id' => $enrollment->id,
            'status' => StudentEnrollment::STATUS_CANCELLED,
            'cancelled_at' => '2026-03-10 00:00:00',
            'cancelled_by_person_id' => $administrator->person_id,
        ]);

        $this->get(route('classes.enrollments.index', $schoolClass))->assertOk()
            ->assertViewHas('class', fn ($class) => $class->enrollments->isEmpty())
            ->assertSee('0 estudantes');
        Livewire::test(ScreenListing::class, ['screen' => 'enrollments', 'context' => ['class' => $schoolClass->id]])
            ->assertDontSee($student->person->full_name)
            ->set('filters.q', $student->person->full_name)->assertSee('Nenhuma matrícula cadastrada.');
        $this->get(route('enrollments.index'))->assertOk()
            ->assertViewHas('schools', fn ($schools) => $schools->flatMap->academicYears->flatMap->classes
                ->flatMap->enrollments->doesntContain('id', $enrollment->id));
        $this->get(route('academic-years.classes.show', [$year, $schoolClass]))->assertOk()
            ->assertDontSee($student->person->full_name);
        $this->get(route('people.show', $student->person))->assertOk()
            ->assertSee('Matrícula cancelada')->assertSee('10/03/2026')
            ->assertSee(route('enrollments.restore-cancellation', $enrollment), false);
        $this->assertDatabaseHas('academic_course_student_enrollment', [
            'student_enrollment_id' => $enrollment->id, 'academic_course_id' => $course->id,
        ]);

        $this->actingAs($administrator)
            ->patch(route('enrollments.transfer', $enrollment), [
                'transferred_at' => '2026-03-12',
            ])
            ->assertSessionHasErrors('enrollment');

        $this->patch(route('enrollments.restore-cancellation', $enrollment), ['notes' => 'Cancelamento registrado por engano.'])
            ->assertSessionHasNoErrors()->assertRedirect(route('classes.enrollments.index', $schoolClass));
        $this->get(route('classes.enrollments.index', $schoolClass))->assertOk()
            ->assertViewHas('class', fn ($class) => $class->enrollments->contains('id', $enrollment->id))
            ->assertSee('1 estudantes');
        $this->assertStringContainsString('Desistência formalizada pela família.', $enrollment->fresh()->notes);
    }

    public function test_transfer_requires_confirmation_and_one_partial_grade_instead_of_every_assessment(): void
    {
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $period = $year->periods()->create([
            'name' => '1º Bimestre',
            'starts_at' => '2026-02-02',
            'ends_at' => '2026-04-10',
            'position' => 1,
        ]);
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $year->school_id, 'aluno.transferencia@ctjj.org');
        $course = $year->courses()->create([
            'name' => '6º Ano',
            'stage' => AcademicCourse::STAGE_ELEMENTARY,
            'status' => 'curricular',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $component = $course->components()->create([
            'name' => 'Matemática',
            'weekly_lessons' => 5,
            'active' => true,
        ]);
        $class = $year->classes()->create(['name' => '6º Ano', 'active' => true]);
        $class->courses()->attach($course);
        $enrollment = $class->enrollments()->create([
            'person_id' => $student->person_id,
            'enrolled_by_person_id' => $administrator->person_id,
            'enrolled_at' => '2026-02-02',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $enrollment->courses()->attach($course);

        $rule = $period->assessmentRules()->firstOrFail();
        $assessment = DiaryAssessment::query()->create([
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id,
            'school_assessment_rule_id' => $rule->id,
            'title' => 'Avaliação 1',
            'weight' => 10,
            'maximum_score' => 10,
            'is_recovery' => false,
        ]);

        DiaryAssessment::create([
            'school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id, 'title' => 'Avaliação ainda não realizada',
            'is_recovery' => false, 'assessment_date' => '2026-04-10',
        ]);

        $this->actingAs($administrator)
            ->patch(route('enrollments.transfer', $enrollment), [
                'transferred_at' => '2026-03-15',
            ])
            ->assertSessionHasErrors('confirm_transfer');

        $this->actingAs($administrator)
            ->patch(route('enrollments.transfer', $enrollment), [
                'transferred_at' => '2026-03-15',
                'confirm_transfer' => '1',
            ])
            ->assertSessionHasErrors('transferred_at');

        $assessment->results()->create([
            'student_enrollment_id' => $enrollment->id,
            'updated_by_person_id' => $administrator->person_id,
            'score' => 8,
        ]);

        $this->actingAs($administrator)
            ->patch(route('enrollments.transfer', $enrollment), [
                'transferred_at' => '2026-03-15',
                'confirm_transfer' => '1',
            ])
            ->assertRedirect(route('classes.enrollments.index', $class));

        $this->assertDatabaseHas('student_enrollments', [
            'id' => $enrollment->id,
            'status' => StudentEnrollment::STATUS_TRANSFERRED,
            'transferred_at' => '2026-03-15 00:00:00',
            'final_result_status' => StudentEnrollment::FINAL_TRANSFERRED,
        ]);
    }

    public function test_transferred_student_can_be_enrolled_again_and_restore_is_blocked_when_new_active_exists(): void
    {
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $year->school_id, 'aluna.retorno@ctjj.org');
        $course = $year->courses()->create([
            'name' => '9º Ano',
            'stage' => AcademicCourse::STAGE_ELEMENTARY,
            'status' => 'curricular',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $course->components()->create([
            'name' => 'Língua Portuguesa',
            'weekly_lessons' => 5,
            'active' => true,
        ]);
        $class = $year->classes()->create(['name' => '9º Ano', 'active' => true]);
        $class->courses()->attach($course);
        $oldEnrollment = $class->enrollments()->create([
            'person_id' => $student->person_id,
            'enrolled_by_person_id' => $administrator->person_id,
            'transferred_by_person_id' => $administrator->person_id,
            'enrolled_at' => '2026-02-02',
            'transferred_at' => '2026-05-20',
            'status' => StudentEnrollment::STATUS_TRANSFERRED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $oldEnrollment->courses()->attach($course);

        $this->actingAs($administrator)
            ->post(route('classes.enrollments.store', $class), [
                'person_id' => $student->person_id,
                'course_ids' => [$course->id],
                'enrolled_at' => '2026-07-31',
                'type' => StudentEnrollment::TYPE_REGULAR,
            ])
            ->assertRedirect(route('classes.enrollments.index', $class));

        $this->assertSame(2, $class->enrollments()->where('person_id', $student->person_id)->count());
        $this->assertSame(1, $class->enrollments()->where('person_id', $student->person_id)->where('status', StudentEnrollment::STATUS_ENROLLED)->count());

        $this->actingAs($administrator)
            ->patch(route('enrollments.restore-transfer', $oldEnrollment), [
                'notes' => 'Tentativa de reversão depois do retorno.',
            ])
            ->assertSessionHasErrors('enrollment');
    }

    public function test_transfer_can_be_restored_when_no_other_active_enrollment_exists(): void
    {
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $year->school_id, 'aluno.reversao@ctjj.org');
        $course = $year->courses()->create([
            'name' => '7º Ano',
            'stage' => AcademicCourse::STAGE_ELEMENTARY,
            'status' => 'curricular',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $course->components()->create([
            'name' => 'Ciências',
            'weekly_lessons' => 3,
            'active' => true,
        ]);
        $class = $year->classes()->create(['name' => '7º Ano', 'active' => true]);
        $class->courses()->attach($course);
        $enrollment = $class->enrollments()->create([
            'person_id' => $student->person_id,
            'enrolled_by_person_id' => $administrator->person_id,
            'transferred_by_person_id' => $administrator->person_id,
            'enrolled_at' => '2026-02-02',
            'transferred_at' => '2026-05-20',
            'status' => StudentEnrollment::STATUS_TRANSFERRED,
            'final_result_status' => StudentEnrollment::FINAL_TRANSFERRED,
            'final_result_calculated_at' => now(),
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $enrollment->courses()->attach($course);

        $this->actingAs($administrator)
            ->patch(route('enrollments.restore-transfer', $enrollment), [
                'notes' => 'Transferência registrada por engano.',
            ])
            ->assertRedirect(route('classes.enrollments.index', $class));

        $this->assertDatabaseHas('student_enrollments', [
            'id' => $enrollment->id,
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'transferred_at' => null,
            'transferred_by_person_id' => null,
            'final_result_status' => null,
            'final_result_calculated_at' => null,
        ]);
    }

    public function test_management_can_calculate_final_results_for_class_enrollments(): void
    {
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $year->school_id, 'aluno.resultado@ctjj.org');
        $course = $year->courses()->create([
            'name' => '1 Ano',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'active' => true,
        ]);
        $schoolClass = $year->classes()->create(['name' => '1 Ano A', 'active' => true]);
        $schoolClass->courses()->attach($course);
        $enrollment = $schoolClass->enrollments()->create([
            'person_id' => $student->person_id,
            'enrolled_by_person_id' => $administrator->person_id,
            'enrolled_at' => '2026-02-02',
            'status' => StudentEnrollment::STATUS_TRANSFERRED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $enrollment->courses()->attach($course);

        $this->actingAs($administrator)
            ->post(route('classes.final-results.calculate', $schoolClass))
            ->assertRedirect(route('classes.enrollments.index', $schoolClass));

        $this->assertDatabaseHas('student_enrollments', [
            'id' => $enrollment->id,
            'final_result_status' => StudentEnrollment::FINAL_TRANSFERRED,
            'final_result_calculated_by_person_id' => $administrator->person_id,
        ]);

        $this->actingAs($administrator)
            ->get(route('classes.final-results.pdf', $schoolClass))
            ->assertOk()
            ->assertHeader('content-disposition');

        $this->assertDatabaseMissing('issued_documents', [
            'type' => 'class-final-results',
            'school_id' => $year->school_id,
        ]);
    }

    public function test_management_can_review_closure_and_export_academic_year_final_results(): void
    {
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear(['approved_at' => '2025-12-18']);

        $this->actingAs($administrator)
            ->get(route('academic-years.closure', $year))
            ->assertOk()
            ->assertSee('Conferência de fechamento');

        $this->actingAs($administrator)
            ->get(route('academic-years.final-results.pdf', $year))
            ->assertOk()
            ->assertHeader('content-disposition');

        $this->assertDatabaseHas('issued_documents', [
            'type' => 'academic-year-final-results',
            'school_id' => $year->school_id,
        ]);
    }

    public function test_management_can_close_academic_year_only_after_consolidation_and_final_results(): void
    {
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear(['approved_at' => '2025-12-18']);
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $year->school_id, 'aluno.fechamento@ctjj.org');
        $period = $year->periods()->create([
            'name' => '1º Bimestre',
            'starts_at' => '2026-02-02',
            'ends_at' => '2026-04-10',
            'position' => 1,
        ]);
        $course = $year->courses()->create([
            'name' => '1º Ano',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'active' => true,
        ]);
        $schoolClass = $year->classes()->create(['name' => '1º Ano A', 'active' => true]);
        $schoolClass->courses()->attach($course);
        $enrollment = $schoolClass->enrollments()->create([
            'person_id' => $student->person_id,
            'enrolled_by_person_id' => $administrator->person_id,
            'enrolled_at' => '2026-02-02',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $enrollment->courses()->attach($course);

        $this->actingAs($administrator)
            ->patch(route('academic-years.close', $year), ['closed_at' => '2026-12-23'])
            ->assertSessionHasErrors('closed_at');

        AcademicPeriodDiaryConsolidation::query()->create([
            'academic_period_id' => $period->id,
            'consolidated' => true,
            'consolidated_at' => now(),
            'consolidated_by_person_id' => $administrator->person_id,
        ]);
        $enrollment->update([
            'final_result_status' => StudentEnrollment::FINAL_APPROVED,
            'final_result_calculated_at' => now(),
            'final_result_calculated_by_person_id' => $administrator->person_id,
        ]);

        $this->actingAs($administrator)
            ->patch(route('academic-years.close', $year), ['closed_at' => '2026-12-23'])
            ->assertRedirect(route('academic-years.show', $year));

        $this->assertDatabaseHas('academic_years', [
            'id' => $year->id,
            'closed_at' => '2026-12-23 00:00:00',
            'closed_by_person_id' => $administrator->person_id,
            'active' => true,
        ]);
    }

    public function test_closed_academic_year_blocks_final_result_recalculation(): void
    {
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear([
            'approved_at' => '2025-12-18',
            'closed_at' => '2026-12-23 12:00:00',
            'closed_by_person_id' => $administrator->person_id,
        ]);
        $course = $year->courses()->create([
            'name' => '1º Ano',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'active' => true,
        ]);
        $schoolClass = $year->classes()->create(['name' => '1º Ano A', 'active' => true]);
        $schoolClass->courses()->attach($course);

        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'manager.closed@ctjj.org');
        $this->actingAs($manager)
            ->post(route('classes.final-results.calculate', $schoolClass))
            ->assertSessionHasErrors('academic_year');
        $this->actingAs($administrator)->post(route('classes.final-results.calculate', $schoolClass))->assertSessionHasNoErrors();
    }

    public function test_student_cannot_have_two_active_enrollments_in_the_same_academic_calendar(): void
    {
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $year->school_id, 'aluno.duplicado@ctjj.org');
        $courseA = $year->courses()->create(['name' => '1º Ano', 'stage' => AcademicCourse::STAGE_HIGH_SCHOOL, 'status' => 'iniciado', 'active' => true]);
        $courseB = $year->courses()->create(['name' => '2º Ano', 'stage' => AcademicCourse::STAGE_HIGH_SCHOOL, 'status' => 'iniciado', 'active' => true]);
        $classA = $year->classes()->create(['name' => '1º Ano A', 'active' => true]);
        $classB = $year->classes()->create(['name' => '2º Ano A', 'active' => true]);
        $classA->courses()->attach($courseA);
        $classB->courses()->attach($courseB);
        $classA->enrollments()->create([
            'person_id' => $student->person_id,
            'enrolled_by_person_id' => $administrator->person_id,
            'enrolled_at' => '2026-02-02',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);

        $this->actingAs($administrator)
            ->post(route('classes.enrollments.store', $classB), [
                'person_id' => $student->person_id,
                'course_ids' => [$courseB->id],
                'enrolled_at' => '2026-02-03',
                'type' => StudentEnrollment::TYPE_REGULAR,
            ])
            ->assertSessionHasErrors('person_id');
    }

    public function test_manager_cannot_change_academic_structure_after_year_approval(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id, 'gestor@ctjj.org');
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-20',
            'ends_at' => '2026-12-18',
            'approved_at' => '2025-12-10',
            'class_hour_minutes' => 50,
            'minimum_school_days' => 200,
            'active' => true,
        ]);

        $this->actingAs($manager)
            ->post(route('academic-years.courses.store', $year), [
                'name' => '9º Ano',
                'stage' => AcademicCourse::STAGE_ELEMENTARY,
                'status' => 'iniciado',
                'active' => '1',
            ])
            ->assertSessionHasErrors('approved_at');

        $this->assertDatabaseMissing('academic_courses', [
            'academic_year_id' => $year->id,
            'name' => '9º Ano',
        ]);
    }

    public function test_manager_can_update_academic_year_approval_date(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id, 'gestor.aprovacao@ctjj.org');
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-20',
            'ends_at' => '2026-12-18',
            'approved_at' => '2025-12-10',
            'minimum_school_days' => 200,
            'passing_points' => 24,
            'minimum_attendance_percentage' => 75,
            'active' => true,
        ]);
        $originalName = $year->name;

        $this->actingAs($manager)
            ->put(route('academic-years.update', $year), [
                'name' => $year->name,
                'reference_year' => 2026,
                'starts_at' => '2026-01-20',
                'ends_at' => '2026-12-18',
                'approved_at' => '2025-12-12',
                'passing_points' => 24,
                'minimum_attendance_percentage' => 75,
                'active' => '1',
            ])
            ->assertRedirect(route('academic-years.show', $year));

        $this->assertSame('2025-12-12', $year->refresh()->approved_at?->toDateString());
    }

    public function test_manager_cannot_update_sensitive_academic_year_data_after_approval(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id, 'gestor.sensivel@ctjj.org');
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-20',
            'ends_at' => '2026-12-18',
            'approved_at' => '2025-12-10',
            'minimum_school_days' => 200,
            'passing_points' => 24,
            'minimum_attendance_percentage' => 75,
            'active' => true,
        ]);
        $originalName = $year->name;

        $this->actingAs($manager)
            ->put(route('academic-years.update', $year), [
                'name' => 'Educação Regular',
                'reference_year' => 2026,
                'starts_at' => '2026-01-20',
                'ends_at' => '2026-12-18',
                'approved_at' => '2025-12-12',
                'passing_points' => 24,
                'minimum_attendance_percentage' => 75,
                'active' => '1',
            ])
            ->assertSessionHasErrors('approved_at');

        $year->refresh();
        $this->assertSame($originalName, $year->name);
        $this->assertSame('2025-12-10', $year->approved_at?->toDateString());
    }

    public function test_manager_can_enroll_student_in_approved_academic_year_class_without_selecting_courses(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id, 'gestao.matricula@ctjj.org');
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $school->id, 'aluno.matricula@ctjj.org');
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-20',
            'ends_at' => '2026-12-18',
            'approved_at' => '2025-12-10',
            'class_hour_minutes' => 50,
            'minimum_school_days' => 200,
            'active' => true,
        ]);
        $course = $year->courses()->create([
            'name' => '3º Ano',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'active' => true,
        ]);
        $class = $year->classes()->create([
            'name' => '3º Ano A',
            'active' => true,
        ]);
        $class->courses()->attach($course);

        $this->actingAs($manager)
            ->post(route('classes.enrollments.store', $class), [
                'person_id' => $student->person_id,
                'enrolled_at' => '2026-01-20',
                'status' => StudentEnrollment::STATUS_ENROLLED,
                'type' => StudentEnrollment::TYPE_REGULAR,
            ])
            ->assertRedirect(route('classes.enrollments.index', $class));

        $enrollment = StudentEnrollment::query()
            ->where('school_class_id', $class->id)
            ->where('person_id', $student->person_id)
            ->firstOrFail();

        $this->assertDatabaseHas('student_enrollments', [
            'id' => $enrollment->id,
            'school_class_id' => $class->id,
            'person_id' => $student->person_id,
            'status' => StudentEnrollment::STATUS_ENROLLED,
        ]);
        $this->assertDatabaseHas('academic_course_student_enrollment', [
            'student_enrollment_id' => $enrollment->id,
            'academic_course_id' => $course->id,
        ]);
    }

    public function test_manager_can_enroll_student_in_approved_academic_year_class(): void
    {
        $school = School::query()->create(['name' => 'Escola A', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id, 'gestao.matricula@ctjj.org');
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $school->id, 'aluno.matricula@ctjj.org');
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-20',
            'ends_at' => '2026-12-18',
            'approved_at' => '2025-12-10',
            'class_hour_minutes' => 50,
            'minimum_school_days' => 200,
            'active' => true,
        ]);
        $course = $year->courses()->create([
            'name' => '3º Ano',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'active' => true,
        ]);
        $class = $year->classes()->create([
            'name' => '3º Ano A',
            'active' => true,
        ]);
        $class->courses()->attach($course);

        $this->actingAs($manager)
            ->post(route('classes.enrollments.store', $class), [
                'person_id' => $student->person_id,
                'course_ids' => [$course->id],
                'enrolled_at' => '2026-01-20',
                'status' => StudentEnrollment::STATUS_ENROLLED,
                'type' => StudentEnrollment::TYPE_REGULAR,
            ])
            ->assertRedirect(route('classes.enrollments.index', $class));

        $this->assertDatabaseHas('student_enrollments', [
            'school_class_id' => $class->id,
            'person_id' => $student->person_id,
            'status' => StudentEnrollment::STATUS_ENROLLED,
        ]);
        $this->assertDatabaseHas('academic_course_student_enrollment', [
            'academic_course_id' => $course->id,
        ]);
    }

    public function test_enrollment_creates_student_role_with_first_enrollment_and_latest_course_end_dates(): void
    {
        $school = School::query()->create(['name' => 'Escola da Matricula', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $school->id, 'gestao.matricula.datas@ctjj.org');
        $year = AcademicYear::query()->create([
            'school_id' => $school->id,
            'name' => 'Educacao Basica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-20',
            'ends_at' => '2026-12-18',
            'class_hour_minutes' => 50,
            'minimum_school_days' => 200,
            'active' => true,
        ]);
        $firstPeriod = $year->periods()->create([
            'name' => 'Primeiro semestre',
            'starts_at' => '2026-01-20',
            'ends_at' => '2026-06-30',
            'position' => 1,
        ]);
        $lastPeriod = $year->periods()->create([
            'name' => 'Segundo semestre',
            'starts_at' => '2026-07-01',
            'ends_at' => '2026-12-18',
            'position' => 2,
        ]);
        $shortCourse = $year->courses()->create([
            'name' => 'Matriz Semestral',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'ends_period_id' => $firstPeriod->id,
            'status' => 'iniciado',
            'active' => true,
        ]);
        $longCourse = $year->courses()->create([
            'name' => 'Matriz Anual',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'ends_period_id' => $lastPeriod->id,
            'status' => 'iniciado',
            'active' => true,
        ]);
        $class = $year->classes()->create([
            'name' => '1 Ano A',
            'active' => true,
        ]);
        $class->courses()->attach([$shortCourse->id, $longCourse->id]);
        $student = Person::query()->create([
            'full_name' => 'Estudante Sem Vinculo',
            'institutional_email' => 'estudante.sem.vinculo@ctjj.org',
            'cpf' => '12345678901',
            'active' => true,
        ]);

        $this->assertDatabaseMissing('person_school_roles', [
            'person_id' => $student->id,
            'role' => PersonSchoolRole::ROLE_STUDENT,
        ]);

        $this->actingAs($manager)
            ->post(route('classes.enrollments.store', $class), [
                'person_id' => $student->id,
                'course_ids' => [$shortCourse->id, $longCourse->id],
                'enrolled_at' => '2026-02-03',
                'type' => StudentEnrollment::TYPE_REGULAR,
            ])
            ->assertRedirect(route('classes.enrollments.index', $class));

        $this->assertDatabaseHas('person_school_roles', [
            'person_id' => $student->id,
            'school_id' => $school->id,
            'role' => PersonSchoolRole::ROLE_STUDENT,
            'active' => true,
            'started_at' => '2026-02-03 00:00:00',
            'ended_at' => '2026-12-18 00:00:00',
        ]);
    }

    public function test_manager_only_sees_managed_school_on_enrollment_overview(): void
    {
        $managedSchool = School::query()->create(['name' => 'Escola da Gestão', 'active' => true]);
        $otherSchool = School::query()->create(['name' => 'Outra Escola', 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $managedSchool->id, 'gestao.overview@ctjj.org');

        foreach ([$managedSchool, $otherSchool] as $school) {
            $year = AcademicYear::query()->create([
                'school_id' => $school->id,
                'name' => 'Educação Básica',
                'reference_year' => 2026,
                'starts_at' => '2026-01-20',
                'ends_at' => '2026-12-18',
                'class_hour_minutes' => 50,
                'minimum_school_days' => 200,
                'active' => true,
            ]);
            $course = $year->courses()->create([
                'name' => '1º Ano',
                'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
                'status' => 'iniciado',
                'active' => true,
            ]);
            $class = $year->classes()->create(['name' => '1º Ano A', 'active' => true]);
            $class->courses()->attach($course);
        }

        $this->actingAs($manager)
            ->get(route('enrollments.index'))
            ->assertOk()
            ->assertSee('Escola da Gestão')
            ->assertDontSee('Outra Escola');
    }

    public function test_administrative_reopening_allows_archived_enrollment_changes_only_for_administrators(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear(['active' => false, 'closed_at' => now()]);
        $this->reclassificationPeriods($year);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'manager.reopen@ctjj.org');
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $year->school_id, 'student.reopen@ctjj.org');
        $course = $year->courses()->create(['name' => '1º Ano', 'stage' => AcademicCourse::STAGE_HIGH_SCHOOL, 'status' => 'iniciado', 'active' => true]);
        $course->components()->create(['name' => 'Matemática', 'weekly_lessons' => 5, 'active' => true]);
        $class = $year->classes()->create(['name' => 'Turma arquivada', 'active' => false]);
        $class->courses()->attach($course);
        $this->actingAs($manager)->patch(route('academic-years.reopen', $year), ['reopen_reason' => 'Correção'])->assertForbidden();
        $this->actingAs($admin)->patch(route('academic-years.reopen', $year), [])->assertSessionHasErrors('reopen_reason');
        $this->patch(route('academic-years.reopen', $year), ['reopen_reason' => 'Conferência do histórico'])->assertRedirect();
        $this->assertTrue($year->refresh()->active);
        $this->assertFalse($year->isClosed());
        $this->assertNotNull($year->administrative_reopened_at);
        $this->get(route('academic-years.show', $year))->assertOk()->assertSee('id="administrative-reopening"', false);
        $year->update(['active' => false, 'closed_at' => now(), 'administrative_reopened_at' => null]);
        $this->get(route('classes.enrollments.index', $class))->assertOk()->assertSee('id="section-nova"', false);
        $data = ['person_id' => $student->person_id, 'course_ids' => [$course->id], 'enrolled_at' => '2026-02-01', 'type' => StudentEnrollment::TYPE_REGULAR];
        $this->post(route('classes.enrollments.store', $class), $data)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('student_enrollments', ['person_id' => $student->person_id, 'school_class_id' => $class->id]);
        $this->actingAs($manager)->get(route('classes.enrollments.index', $class))->assertOk()->assertDontSee('id="section-nova"', false);
        $class->update(['active' => true]);
        $year->update(['active' => true]);
        $this->post(route('classes.enrollments.store', $class), $data)->assertSessionHasErrors('academic_year');
        $this->assertTrue($year->isReadOnly());
        $this->get(route('academic-years.show', $year))->assertOk()->assertDontSee('id="administrative-reopening"', false);
        $target = $year->classes()->create(['name' => 'Destino arquivado', 'active' => false]);
        $next = $year->courses()->create(['name' => '2º Ano', 'stage' => AcademicCourse::STAGE_HIGH_SCHOOL, 'active' => true]);
        $target->courses()->attach($next);
        $enrollment = $class->enrollments()->firstOrFail();
        $movement = ['target_school_class_id' => $target->id, 'course_ids' => [$next->id], 'reclassified_at' => '2026-03-01'];
        $this->post(route('enrollments.reclassify', $enrollment), $movement)->assertSessionHasErrors('academic_year');
        $movement['reclassification_registration_id'] = $this->recordReclassification($admin, $enrollment, $next);
        $this->actingAs($admin)->post(route('enrollments.reclassify', $enrollment), $movement)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('student_enrollments', ['person_id' => $student->person_id, 'school_class_id' => $target->id]);
    }

    public function test_archived_year_enrollments_remain_available_for_read_only_consultation(): void
    {
        $year = $this->academicYear(['active' => false, 'closed_at' => now()]);
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'manager.archived@ctjj.org');
        $class = $year->classes()->create(['name' => 'Turma arquivada', 'active' => true]);
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $year->school_id, 'historico.turma@ctjj.org');
        $enrollment = $class->enrollments()->create([
            'person_id' => $student->person_id, 'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED, 'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $this->actingAs($admin)->get(route('classes.enrollments.index', $class))
            ->assertOk()->assertSee($student->person->full_name)
            ->assertSee('Consulta de matrículas de turma ou ano letivo encerrado/inativo.')
            ->assertSee(route('enrollments.documents', $enrollment), false)
            ->assertDontSee('id="section-nova"', false)
            ->assertDontSee('id="enrollmentMovementModal'.$enrollment->id.'"', false);
        $this->post(route('classes.enrollments.store', $class), [])->assertSessionHasErrors('academic_year_id');

        $year->update(['active' => true, 'closed_at' => null]);
        $class->update(['active' => false]);
        $this->get(route('classes.enrollments.index', $class))->assertOk()->assertDontSee('id="section-nova"', false);
        $this->actingAs($student)->get(route('classes.enrollments.index', $class))->assertForbidden();
    }

    public function test_student_cannot_be_enrolled_in_inactive_class(): void
    {
        $year = $this->academicYear();
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'manager.archived@ctjj.org');
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $year->school_id, 'aluno.matriz.inativa@ctjj.org');
        $course = $year->courses()->create([
            'name' => 'Matriz Regular',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'active' => true,
        ]);
        $course->components()->create(['name' => 'Matemática', 'weekly_lessons' => 5, 'active' => true]);
        $class = $year->classes()->create(['name' => 'Turma A', 'active' => false]);
        $class->courses()->attach($course);

        $this->actingAs($admin)
            ->post(route('classes.enrollments.store', $class), [
                'person_id' => $student->person_id,
                'course_ids' => [$course->id],
                'enrolled_at' => '2026-01-20',
                'status' => StudentEnrollment::STATUS_ENROLLED,
                'type' => StudentEnrollment::TYPE_REGULAR,
            ])
            ->assertSessionHasErrors('school_class_id');

        $this->assertDatabaseMissing('student_enrollments', [
            'person_id' => $student->person_id,
            'school_class_id' => $class->id,
        ]);
    }

    public function test_student_without_cpf_cannot_be_enrolled(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $student = Person::query()->create([
            'full_name' => 'Estudante Sem CPF',
            'cpf' => null,
            'active' => true,
        ]);
        $student->schoolRoles()->create([
            'school_id' => $year->school_id,
            'role' => PersonSchoolRole::ROLE_STUDENT,
            'active' => true,
        ]);
        $course = $year->courses()->create([
            'name' => '9º Ano',
            'stage' => AcademicCourse::STAGE_ELEMENTARY,
            'status' => 'iniciado',
            'active' => true,
        ]);
        $class = $year->classes()->create(['name' => '9º Ano A', 'active' => true]);
        $class->courses()->attach($course);

        $this->actingAs($admin)
            ->post(route('classes.enrollments.store', $class), [
                'person_id' => $student->id,
                'course_ids' => [$course->id],
                'enrolled_at' => '2026-01-20',
                'status' => StudentEnrollment::STATUS_ENROLLED,
                'type' => StudentEnrollment::TYPE_REGULAR,
            ])
            ->assertSessionHasErrors('person_id');

        $this->assertDatabaseMissing('student_enrollments', [
            'person_id' => $student->id,
            'school_class_id' => $class->id,
        ]);
    }

    public function test_academic_year_without_periods_can_be_deleted(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();

        $year->days()->create([
            'date' => '2026-01-20',
            'type' => CalendarDay::TYPE_SCHOOL_DAY,
            'counts_as_school_day' => true,
        ]);

        $this->actingAs($admin)
            ->delete(route('academic-years.destroy', $year))
            ->assertRedirect(route('schools.academic-years.index', $year->school_id));

        $this->assertDatabaseMissing('academic_years', ['id' => $year->id]);
        $this->assertDatabaseMissing('calendar_days', ['academic_year_id' => $year->id]);
    }

    public function test_academic_year_with_periods_cannot_be_deleted(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();

        $year->periods()->create([
            'name' => '1º Bimestre',
            'starts_at' => '2026-02-01',
            'ends_at' => '2026-04-30',
            'position' => 1,
        ]);

        $this->actingAs($admin)
            ->delete(route('academic-years.destroy', $year))
            ->assertRedirect(route('schools.academic-years.index', $year->school_id));

        $this->assertDatabaseHas('academic_years', ['id' => $year->id]);
    }

    public function test_academic_calendar_pdf_creates_verifiable_document(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();

        $year->days()->create([
            'date' => '2026-01-20',
            'type' => CalendarDay::TYPE_SCHOOL_DAY,
            'counts_as_school_day' => true,
        ]);
        $year->periods()->create([
            'name' => '1º Bimestre',
            'starts_at' => '2026-01-20',
            'ends_at' => '2026-04-30',
            'position' => 1,
        ]);

        $this->actingAs($admin)
            ->get(route('academic-years.calendar-pdf', $year))
            ->assertOk()
            ->assertHeader('content-disposition');

        $document = IssuedDocument::query()
            ->where('type', 'academic-calendar')
            ->firstOrFail();

        $this->assertSame($year->school_id, $document->school_id);
        $this->assertSame($year->id, $document->payload['academic_year_id']);
        $this->assertStringStartsWith('BEABA-', $document->verification_code);
    }

    public function test_full_academic_calendar_fits_on_one_pdf_page(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear([
            'reference_year' => 2027,
            'starts_at' => '2027-01-01',
            'ends_at' => '2027-12-31',
        ]);

        $director = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'direcao-calendario@ctjj.org');
        $director->person->schoolRoles()->sole()->update(['position' => PersonSchoolRole::POSITION_DIRECTOR]);

        foreach (range(1, 4) as $period) {
            $start = \Illuminate\Support\Carbon::create(2027, 3 * $period - 2, 1);
            $year->periods()->create([
                'name' => $period.'º Bimestre',
                'starts_at' => $period === 1 ? $start->copy()->addDay() : $start,
                'ends_at' => $start->copy()->addMonths(3)->subDay(),
                'position' => $period,
            ]);
        }

        foreach (range(1, 14) as $day) {
            $year->days()->create([
                'date' => sprintf('2027-10-%02d', $day),
                'type' => CalendarDay::TYPE_HOLIDAY,
                'title' => 'Atividades escolares e programação da comunidade no dia '.$day,
                'counts_as_school_day' => false,
            ]);
        }
        $year->days()->create(['date' => '2027-05-03', 'type' => CalendarDay::TYPE_SCHOOL_DAY, 'counts_as_school_day' => true]);
        $year->days()->create(['date' => '2027-05-08', 'type' => CalendarDay::TYPE_SCHOOL_DAY, 'counts_as_school_day' => true]);
        $year->days()->create(['date' => '2027-05-09', 'type' => CalendarDay::TYPE_FINAL_VACATION, 'counts_as_school_day' => false]);
        $year->days()->create(['date' => '2027-05-10', 'type' => CalendarDay::TYPE_RECESS, 'counts_as_school_day' => false]);
        $year->days()->create(['date' => '2027-05-11', 'type' => CalendarDay::TYPE_FINAL_VACATION, 'counts_as_school_day' => false]);
        $year->days()->create(['date' => '2027-04-01', 'type' => CalendarDay::TYPE_PARENT_MEETING, 'counts_as_school_day' => false]);
        $year->days()->create(['date' => '2027-04-11', 'type' => CalendarDay::TYPE_MEMORY, 'counts_as_school_day' => false]);
        $year->days()->create(['date' => '2027-01-02', 'type' => CalendarDay::TYPE_HOLIDAY, 'counts_as_school_day' => false]);

        $boxes = [];
        $captions = [];
        $this->app->extend('dompdf.wrapper', function ($pdf) use (&$boxes, &$captions) {
            $pdf->getDomPDF()->setCallbacks([['event' => 'begin_page_render', 'f' => function ($frame, $canvas) use (&$boxes, &$captions): void {
                if ($canvas->get_page_number() === 1) {
                    $boxes = $captions = [];
                }
            }], ['event' => 'end_frame', 'f' => function ($frame, $canvas) use (&$boxes, &$captions): void {
                $node = $frame->get_node();
                if (! $node instanceof \DOMElement) {
                    return;
                }

                $class = $node->getAttribute('class');
                if (in_array($class, ['calendar-wrap', 'calendar', 'special-dates', 'summary', 'signature-space', 'signature-line', 'signature-date', 'document-footer'], true)) {
                    $boxes[$class] = $frame->get_border_box();
                }
                if ($class === 'day-number') {
                    $captions['days'][(int) $node->textContent] = $frame->get_border_box();
                    $captions['page-width'] = $canvas->get_width();
                }
                if ($node->tagName === 'td' && $class === 'weekend' && ($annotation = $node->getElementsByTagName('sup')->item(0))) {
                    $captions['weekend-marks'][Str::squish($node->textContent)] = Str::squish($annotation->textContent);
                    $captions['colors']['weekend'] = $frame->get_style()->background_color;
                }
                if ($node->tagName === 'td' && $class === 'month') {
                    $captions['month-widths'][] = $frame->get_border_box()['w'];
                    $captions['month-lines'][] = count(array_filter($frame->get_line_boxes(), fn ($line): bool => $line->get_frames() !== []));
                }
                if ($node->tagName === 'td' && $node->parentNode?->parentNode?->parentNode?->getAttribute('class') === 'calendar'
                    && str_contains($node->textContent, '*')) {
                    $captions['school-day-marks'][] = $canvas->get_page_number();
                }
                if (in_array($class, ['calendar-subtitle', 'panel-title'], true)) {
                    $captions[$class][] = Str::lower(Str::squish($node->textContent));
                }
                if ($node->tagName === 'th' && Str::lower(Str::squish($node->textContent)) === 'datas especiais do calendário') {
                    $captions['special-date-columns'] = (int) $node->getAttribute('colspan');
                }
                if ($node->tagName === 'td' && str_starts_with($class, 'code ')) {
                    $captions['legend'][Str::squish($node->textContent)] = Str::squish($node->nextElementSibling->textContent);
                }
                if (in_array($class, ['day-number', 'vacation', 'recess', 'code vacation', 'code recess'], true)) {
                    $captions['colors'][$class] = $frame->get_style()->background_color;
                }
            }]]);

            return $pdf;
        });

        $pdf = $this->actingAs($admin)
            ->get(route('academic-years.calendar-pdf', $year))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, preg_match_all('~/Type\s*/Page\b~', $pdf), json_encode($boxes));
        $this->assertSame(range(1, 31), array_keys($captions['days']));
        $right = static fn (array $box): float => $box['x'] + $box['w'];
        $this->assertLessThan($captions['page-width'], $right($boxes['calendar-wrap']));
        $this->assertGreaterThanOrEqual($boxes['calendar-wrap']['x'], $boxes['calendar']['x']);
        $this->assertLessThanOrEqual($right($boxes['calendar-wrap']), $right($boxes['calendar']));
        $this->assertLessThanOrEqual($right($boxes['calendar-wrap']), $right($captions['days'][31]));
        $this->assertEqualsWithDelta($captions['days'][1]['w'], $captions['days'][31]['w'], 0.1);
        $this->assertArrayNotHasKey('calendar-subtitle', $captions);
        $this->assertContains('períodos · 2 dias letivos · 1 semana letiva', $captions['panel-title']);
        $this->assertContains('conselhos de classe', $captions['panel-title']);
        $this->assertContains('reuniões de pais e mestres', $captions['panel-title']);
        $this->assertSame('Recesso escolar', $captions['legend']['RE']);
        $this->assertSame('Reunião de pais e mestres', $captions['legend']['RP']);
        $this->assertArrayNotHasKey('CC', $captions['legend']);
        $this->assertArrayNotHasKey('EP', $captions['legend']);
        foreach (array_keys($captions['legend']) as $code) {
            $this->assertMatchesRegularExpression('/^(?:[A-Z]{1,2}|\*)?$/D', $code);
        }
        $this->assertNotSame($captions['colors']['day-number'], $captions['colors']['vacation']);
        $this->assertNotSame($captions['colors']['recess'], $captions['colors']['vacation']);
        $this->assertSame($captions['colors']['vacation'], $captions['colors']['code vacation']);
        $this->assertSame($captions['colors']['recess'], $captions['colors']['code recess']);
        $this->assertSame(4, $captions['special-date-columns']);
        $this->assertSame('*', $captions['weekend-marks']['S*']);
        $this->assertSame('M', $captions['weekend-marks']['DM']);
        $this->assertSame('FF', $captions['weekend-marks']['DFF']);
        $this->assertSame('IP F', $captions['weekend-marks']['SIP F']);
        $this->assertSame('#ffffffff', strtolower($captions['colors']['weekend']['hex']));
        $this->assertLessThan(55, max($captions['month-widths']));
        $this->assertSame([1], array_values(array_unique($captions['month-lines'])));
        $this->assertSame([1, 1], $captions['school-day-marks']);
        $this->assertGreaterThanOrEqual(45, $boxes['signature-space']['h']);
        $this->assertGreaterThanOrEqual($boxes['signature-date']['y'] + $boxes['signature-date']['h'], $boxes['signature-space']['y']);
        $this->assertGreaterThanOrEqual($boxes['signature-space']['y'] + $boxes['signature-space']['h'], $boxes['signature-line']['y']);
        $this->assertLessThan($boxes['document-footer']['y'], $boxes['signature-line']['y'] + $boxes['signature-line']['h']);
    }

    public function test_calendar_pdf_fits_a_dense_list_of_special_dates_on_one_page(): void
    {
        $year = $this->academicYear(['reference_year' => 2027, 'starts_at' => '2027-01-01', 'ends_at' => '2027-12-31']);
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $director = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'direcao-calendario@ctjj.org');
        $director->person->schoolRoles()->sole()->update(['position' => PersonSchoolRole::POSITION_DIRECTOR]);

        foreach (range(1, 4) as $position) {
            $start = Carbon::create(2027, 3 * $position - 2, 1);
            $year->periods()->create([
                'name' => $position.'º Bimestre',
                'starts_at' => $start,
                'ends_at' => $start->copy()->addMonths(3)->subDay(),
                'position' => $position,
            ]);
        }

        foreach (range(0, 59) as $index) {
            $year->days()->create([
                'date' => Carbon::parse('2027-01-03')->addDays($index * 6),
                'type' => match ($index) {
                    0 => CalendarDay::TYPE_CLASS_COUNCIL,
                    1 => CalendarDay::TYPE_PARENT_MEETING,
                    default => CalendarDay::TYPE_OTHER,
                },
                'title' => sprintf('Evento especial %02d · Atividades escolares e programação da comunidade', $index + 1),
                'counts_as_school_day' => false,
            ]);
        }
        $year->days()->create(['date' => '2027-12-25', 'type' => CalendarDay::TYPE_HOLIDAY, 'counts_as_school_day' => false]);

        $entries = [];
        $footerTops = [];
        $signatureBoxes = [];
        $this->app->extend('dompdf.wrapper', function ($pdf) use (&$entries, &$footerTops, &$signatureBoxes) {
            $pdf->getDomPDF()->setCallbacks([['event' => 'begin_page_render', 'f' => function ($frame, $canvas) use (&$entries, &$footerTops, &$signatureBoxes): void {
                if ($canvas->get_page_number() === 1) {
                    $entries = $footerTops = $signatureBoxes = [];
                }
            }], ['event' => 'end_frame', 'f' => function ($frame, $canvas) use (&$entries, &$footerTops, &$signatureBoxes): void {
                $node = $frame->get_node();
                if (! $node instanceof \DOMElement) {
                    return;
                }
                $class = $node->getAttribute('class');
                $page = $canvas->get_page_number();
                if ($class === 'special-date-label') {
                    $box = $frame->get_border_box();
                    $entries[] = ['title' => Str::squish($node->textContent), 'page' => $page, 'bottom' => $box['y'] + $box['h']];
                } elseif (in_array($class, ['signature-date', 'signature-space', 'signature-line'], true)) {
                    $signatureBoxes[$class] = $frame->get_border_box();
                } elseif ($class === 'document-footer') {
                    $footerTops[$page] = $frame->get_border_box()['y'];
                }
            }]]);

            return $pdf;
        });

        $response = $this->actingAs($admin)->get(route('academic-years.calendar-pdf', $year))->assertOk();
        $this->assertSame(1, preg_match_all('~/Type\s*/Page\b~', $response->getContent()), json_encode([$footerTops, $signatureBoxes, array_slice($entries, -3)]));
        $this->assertCount(61, $entries);
        $this->assertStringContainsString('Evento especial 60', $entries[57]['title']);
        $this->assertSame('25/12 Feriado', $entries[58]['title']);
        $this->assertSame('03/01', $entries[59]['title']);
        $this->assertSame('09/01', $entries[60]['title']);
        $this->assertGreaterThanOrEqual(45, $signatureBoxes['signature-space']['h']);
        $this->assertGreaterThanOrEqual($signatureBoxes['signature-date']['y'] + $signatureBoxes['signature-date']['h'], $signatureBoxes['signature-space']['y']);
        $this->assertLessThan($footerTops[1], $signatureBoxes['signature-line']['y'] + $signatureBoxes['signature-line']['h']);
        foreach ($entries as $entry) {
            $this->assertLessThan($footerTops[$entry['page']], $entry['bottom']);
        }
    }

    public function test_academic_matrices_pdf_creates_verifiable_document(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $area = KnowledgeArea::query()->where('name', 'Linguagens')->firstOrFail();
        $course = $year->courses()->create([
            'name' => '9º Ano',
            'stage' => AcademicCourse::STAGE_ELEMENTARY,
            'status' => 'iniciado',
            'class_hour_minutes' => 60,
            'active' => true,
        ]);
        $course->components()->create([
            'knowledge_area_id' => $area->id,
            'name' => 'Língua Portuguesa',
            'weekly_lessons' => 6,
            'workload_hours' => 240,
            'active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('academic-years.matrices-pdf', $year))
            ->assertOk()
            ->assertHeader('content-disposition');

        $document = IssuedDocument::query()
            ->where('type', 'academic-matrices')
            ->firstOrFail();

        $this->assertSame($year->school_id, $document->school_id);
        $this->assertSame($year->id, $document->payload['academic_year_id']);
        $this->assertStringStartsWith('BEABA-', $document->verification_code);
    }

    public function test_academic_matrices_pdf_paginates_wide_and_long_stages(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear(['reference_year' => 2027]);
        $areas = KnowledgeArea::query()->whereIn('name', ['Linguagens', 'Matemática'])->pluck('id', 'name');
        $reference = 'Autorização conforme Resolução do Conselho Estadual de Educação publicada no Diário Oficial do Estado.';
        KnowledgeArea::findOrFail($areas['Matemática'])->update(['subtitle' => $reference]);

        foreach (range(1, 6) as $number) {
            $course = $year->courses()->create([
                'name' => 'Matriz do Ensino Fundamental '.$number,
                'stage' => AcademicCourse::STAGE_ELEMENTARY,
                'status' => 'iniciado',
                'class_hour_minutes' => 50,
                'active' => true,
            ]);

            foreach (range(1, 48) as $component) {
                $course->components()->create([
                    'knowledge_area_id' => $areas[$component <= 12 ? 'Linguagens' : 'Matemática'],
                    'name' => sprintf('Componente curricular %02d', $component),
                    'weekly_lessons' => 2,
                    'active' => true,
                ]);
            }
        }

        $labels = [];
        $components = [];
        $references = [];
        $componentHeights = [];
        $metadata = [];
        $this->app->extend('dompdf.wrapper', function ($pdf) use (&$labels, &$components, &$references, &$componentHeights, &$metadata) {
            $pdf->getDomPDF()->setCallbacks([['event' => 'end_frame', 'f' => function ($frame) use (&$labels, &$components, &$references, &$componentHeights, &$metadata): void {
                $node = $frame->get_node();
                if (! $node instanceof \DOMElement) {
                    return;
                }

                $class = $node->getAttribute('class');
                $label = trim($node->textContent);
                if (str_starts_with($class, 'area-cell') && $label !== '') {
                    $labels[] = $label;
                } elseif ($class === 'component-cell') {
                    $components[] = $label;
                    $componentHeights[$label][] = $frame->get_border_box()['h'];
                } elseif (in_array($class, ['matrix-subtitle', 'matrix-legend'], true)) {
                    $metadata[$class][] = Str::squish($label);
                } elseif ($class === 'area-authorization') {
                    $references[] = Str::squish($label);
                }
            }]]);

            return $pdf;
        });

        $pdf = $this->actingAs($admin)
            ->get(route('academic-years.matrices-pdf', $year))
            ->assertOk()
            ->getContent();

        $this->assertGreaterThanOrEqual(3, preg_match_all('~/Type\s*/Page\b~', $pdf));
        $this->assertSame(array_fill(0, 2, 'Ano letivo 2026 · Hora-aula de 50 minutos · 0 dias letivos'), $metadata['matrix-subtitle']);
        $this->assertCount(2, $metadata['matrix-legend']);
        $this->assertSame(['Linguagens', 'Matemática', 'Linguagens', 'Matemática'], $labels);
        $expected = array_map(fn (int $number): string => sprintf('Componente curricular %02d', $number), range(1, 48));
        $this->assertSame([...$expected, ...$expected], $components);
        $this->assertSame(array_fill(0, 2, 'Matemática · '.$reference), $references);
        $this->assertEqualsWithDelta($componentHeights[$expected[13]][0], $componentHeights[$expected[12]][0], 1);
    }

    public function test_academic_matrices_pdf_groups_the_final_elementary_years_and_labels_each_table(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear(['minimum_school_days' => 200]);
        foreach (['2026-02-02', '2026-02-07'] as $date) {
            $year->days()->create(['date' => $date, 'type' => CalendarDay::TYPE_SCHOOL_DAY, 'counts_as_school_day' => true]);
        }
        $year->days()->create(['date' => '2026-02-03', 'type' => CalendarDay::TYPE_HOLIDAY, 'counts_as_school_day' => false]);
        $elementaryArea = KnowledgeArea::where('name', 'Matemática')->firstOrFail();
        $highSchoolArea = KnowledgeArea::where('name', 'Matemática e suas Tecnologias')->firstOrFail();
        $minutesByStage = [AcademicCourse::STAGE_ELEMENTARY => 50, AcademicCourse::STAGE_HIGH_SCHOOL => 60];

        foreach ($minutesByStage as $stage => $minutes) {
            $grades = $stage === AcademicCourse::STAGE_ELEMENTARY ? [6, 7, 8, 9] : [1, 2, 3];
            $area = $stage === AcademicCourse::STAGE_ELEMENTARY ? $elementaryArea : $highSchoolArea;
            foreach ($grades as $grade) {
                $course = $year->courses()->create(['name' => $grade.'º Ano', 'stage' => $stage, 'class_hour_minutes' => $minutes]);
                $course->components()->create(['name' => 'Matemática', 'knowledge_area_id' => $area->id, 'weekly_lessons' => 5]);
                $course->components()->create(['name' => 'Componente em horas', 'knowledge_area_id' => $area->id, 'workload_hours' => 900]);
            }
        }

        $sections = [];
        $this->app->extend('dompdf.wrapper', function ($pdf) use (&$sections) {
            $pdf->getDomPDF()->setCallbacks([['event' => 'end_frame', 'f' => function ($frame, $canvas) use (&$sections): void {
                $node = $frame->get_node();
                if (! $node instanceof \DOMElement) {
                    return;
                }

                $class = $node->getAttribute('class');
                if (in_array($class, ['matrix-subtitle', 'matrix-legend', 'total-row'], true)) {
                    $sections[$class][] = Str::squish($node->textContent);
                }
                if ($class === 'annual-heading' && $frame instanceof \Dompdf\FrameDecorator\TableCell) {
                    $sections['annual_header_lines'][] = count(array_filter($frame->get_line_boxes(), fn ($line) => $line->get_frames() !== []));
                }
                if ($node->tagName === 'thead' && $node->parentNode->getAttribute('class') === 'matrix-table') {
                    $sections['grades'][] = collect(iterator_to_array($node->getElementsByTagName('th')))
                        ->filter(fn ($cell) => $cell->getAttribute('scope') === 'colgroup')
                        ->map(fn ($cell) => Str::squish($cell->textContent))->values()->all();
                    $box = $frame->get_border_box();
                    $sections['right_edge'][] = $box['x'] + $box['w'];
                    $sections['page_width'][] = $canvas->get_width();
                }
            }]]);

            return $pdf;
        });

        $this->actingAs($admin)->get(route('academic-years.matrices-pdf', $year))->assertOk();
        $this->assertSame([['6º Ano', '7º Ano', '8º Ano', '9º Ano'], ['1º Ano', '2º Ano', '3º Ano']], $sections['grades']);
        $this->assertSame([
            'Ano letivo 2026 · Hora-aula de 50 minutos · 2 dias letivos',
            'Ano letivo 2026 · Hora-aula de 60 minutos · 2 dias letivos',
        ], $sections['matrix-subtitle']);
        $this->assertCount(2, $sections['matrix-legend']);
        $this->assertSame(array_fill(0, 7, 1), $sections['annual_header_lines']);
        $this->assertCount(2, $sections['total-row']);
        foreach ($sections['right_edge'] as $index => $rightEdge) {
            $this->assertLessThan($sections['page_width'][$index], $rightEdge);
        }
    }

    public function test_high_school_matrices_pdf_prints_the_registered_technical_course_and_formation_subtotals(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear(['minimum_school_days' => 205]);
        $basicArea = KnowledgeArea::where('name', 'Linguagens e suas Tecnologias')->firstOrFail();
        $humanities = KnowledgeArea::where('name', 'Ciências Humanas e Sociais Aplicadas')->firstOrFail();
        $technicalArea = KnowledgeArea::create(['name' => 'Técnico em Móveis', 'formation' => CurriculumCatalog::FORMATION_ITINERARY]);
        TechnicalProgram::create([
            'school_id' => $year->school_id, 'knowledge_area_id' => $technicalArea->id,
            'name' => 'Curso Técnico em Móveis', 'graduate_title' => $technicalArea->name, 'modules' => [],
            'authorization_act' => 'Ato 056/2025-CEE/MT', 'official_gazette_reference' => 'DOE-MT nº 28.918',
        ]);
        $first = $year->courses()->create(['name' => '1º Ano', 'stage' => 'medio', 'class_hour_minutes' => 60, 'itinerary_name' => 'Rótulo antigo']);
        $second = $year->courses()->create(['name' => '2º Ano', 'stage' => 'medio', 'class_hour_minutes' => 50]);
        $first->components()->create(['name' => 'Língua Portuguesa', 'knowledge_area_id' => $basicArea->id, 'weekly_lessons' => 5]);
        $second->components()->create(['name' => 'Língua Portuguesa', 'knowledge_area_id' => $basicArea->id, 'weekly_lessons' => 6]);
        $second->components()->create(['name' => 'Geografia', 'knowledge_area_id' => $humanities->id, 'weekly_lessons' => 1]);
        foreach (['Filosofia', 'Geografia'] as $name) {
            $first->components()->create(['name' => $name, 'knowledge_area_id' => $humanities->id, 'weekly_lessons' => 1]);
        }
        $technicalComponent = $first->components()->create(['name' => 'Administração Aplicada ao Setor Moveleiro', 'knowledge_area_id' => $technicalArea->id, 'weekly_lessons' => 4]);
        foreach (['Contabilidade', 'Desenho Técnico', 'Processo de Fabricação'] as $name) {
            $first->components()->create(['name' => $name, 'knowledge_area_id' => $technicalArea->id, 'weekly_lessons' => 1]);
        }
        $first->components()->create(['name' => 'Informática', 'knowledge_area_id' => $technicalArea->id, 'weekly_lessons' => 3, 'active' => false]);

        $rows = [];
        $componentLoads = [];
        $subtitles = [];
        $legends = [];
        $technicalLabels = [];
        $componentHeights = [];
        $signature = [];
        $this->app->extend('dompdf.wrapper', function ($pdf) use (&$rows, &$componentLoads, &$subtitles, &$legends, &$technicalLabels, &$componentHeights, &$signature) {
            $pdf->getDomPDF()->setCallbacks([['event' => 'end_frame', 'f' => function ($frame, $canvas) use (&$rows, &$componentLoads, &$subtitles, &$legends, &$technicalLabels, &$componentHeights, &$signature): void {
                $node = $frame->get_node();
                if (! $node instanceof \DOMElement) {
                    return;
                }
                $class = $node->getAttribute('class');
                if (in_array($class, ['subtotal-row', 'total-row'], true)) {
                    $rows[$class][] = collect(iterator_to_array($node->childNodes))->filter(fn ($cell) => $cell instanceof \DOMElement)
                        ->map(fn ($cell) => Str::squish($cell->textContent))->values()->all();
                } elseif ($class === 'matrix-subtitle') {
                    $subtitles[] = Str::squish($node->textContent);
                } elseif ($class === 'matrix-legend') {
                    $legends[] = Str::squish($node->textContent);
                } elseif (str_starts_with($class, 'area-cell') && str_contains($node->textContent, 'Curso Técnico')) {
                    $technicalLabels[] = $node->textContent;
                } elseif ($class === 'component-cell') {
                    $name = Str::squish($node->textContent);
                    $componentHeights[$name] = $frame->get_border_box()['h'];
                    $componentLoads[$name] = [];
                    for ($cell = $node->nextSibling; $cell; $cell = $cell->nextSibling) {
                        if ($cell instanceof \DOMElement) {
                            $componentLoads[$name][] = Str::squish($cell->textContent);
                        }
                    }
                } elseif (in_array($class, ['signature-date', 'signature-space', 'signature-line', 'document-footer'], true)) {
                    $signature[$class] = $frame->get_border_box() + ['page' => $canvas->get_page_number()];
                }
            }]]);

            return $pdf;
        });

        $this->actingAs($admin)->get(route('academic-years.matrices-pdf', $year))->assertOk();
        $this->assertSame(['Ano letivo 2026 · 0 dias letivos', 'Duração da hora-aula · 50 min (2º Ano) · 60 min (1º Ano)'], $subtitles);
        $this->assertSame(['CHS — Carga horária semanal (aulas por semana) · CHA — Carga horária anual (horas-relógio)'], $legends);
        $this->assertSame(['5', '200,00', '6', '200,00'], $componentLoads['Língua Portuguesa']);
        $this->assertSame(['1', '40,00', '1', '33,33'], $componentLoads['Geografia']);
        $this->assertSame(['1', '40,00', '—', '—'], $componentLoads['Filosofia']);
        $this->assertSame([
            ['Subtotal · Formação Geral Básica', '7', '280,00', '7', '233,33'],
            ['Subtotal · Itinerário Formativo', '7', '280,00', '0', '0,00'],
        ], $rows['subtotal-row']);
        $this->assertSame([['TOTAL GERAL', '14', '560,00', '7', '233,33']], $rows['total-row']);
        $this->assertCount(1, $technicalLabels);
        $this->assertStringContainsString('Curso Técnico em Móveis', $technicalLabels[0]);
        $this->assertStringContainsString('Ato 056/2025-CEE/MT · DOE-MT', $technicalLabels[0]);
        $this->assertStringContainsString('28.918', $technicalLabels[0]);
        $this->assertEqualsWithDelta($componentHeights['Geografia'], $componentHeights['Filosofia'], 0.5);
        $this->assertEqualsWithDelta($componentHeights['Geografia'], $componentHeights['Administração Aplicada ao Setor Moveleiro'], 0.5);
        $this->assertSame($signature['signature-date']['page'], $signature['signature-line']['page']);
        $this->assertGreaterThanOrEqual(60, $signature['signature-line']['y'] - $signature['signature-date']['y'] - $signature['signature-date']['h']);
        $this->assertLessThan($signature['document-footer']['y'], $signature['signature-line']['y'] + $signature['signature-line']['h']);

        $technicalComponent->update(['weekly_lessons' => null, 'workload_hours' => 60]);
        $group = (new ReflectionMethod(AcademicMatricesPdfController::class, 'matrixGroups'))
            ->invoke(app(AcademicMatricesPdfController::class), collect([$first->fresh()]), $year->school_id)->sole();
        $technicalRow = $group['rows']->last()['areas']->first()['components']->first();
        $this->assertSame(['weekly' => '—', 'annual_hours' => 60.0], $technicalRow['loads'][$first->id]);
        $this->assertSame([
            ['weekly' => '7', 'annual_hours' => 280.0],
            ['weekly' => '3', 'annual_hours' => 180.0],
        ], $group['rows']->map(fn ($row) => $row['subtotals'][$first->id])->all());
        $this->assertSame(['weekly' => '10', 'annual_hours' => 460.0], $group['totals'][$first->id]);
    }

    public function test_matrix_totals_sum_workloads_before_rounding_in_the_pdf_and_school_screens(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear(['minimum_school_days' => 200]);
        $course = $year->courses()->create(['name' => '1º Ano', 'stage' => AcademicCourse::STAGE_HIGH_SCHOOL, 'class_hour_minutes' => 50]);
        $basic = KnowledgeArea::where('name', 'Linguagens e suas Tecnologias')->firstOrFail();
        $itinerary = KnowledgeArea::create(['name' => 'Aprofundamento de Estudos', 'formation' => CurriculumCatalog::FORMATION_ITINERARY]);
        foreach ([[$basic, [...array_fill(0, 10, 2), 1, 1, 1, 1]], [$itinerary, [1, 1, 1, 2, 1]]] as [$area, $loads]) {
            foreach ($loads as $index => $weeklyLessons) {
                $course->components()->create([
                    'name' => $area->name.' '.($index + 1), 'knowledge_area_id' => $area->id,
                    'weekly_lessons' => $weeklyLessons,
                ]);
            }
        }

        $rows = [];
        $this->app->extend('dompdf.wrapper', function ($pdf) use (&$rows) {
            $pdf->getDomPDF()->setCallbacks([['event' => 'end_frame', 'f' => function ($frame) use (&$rows): void {
                $node = $frame->get_node();
                if ($node instanceof \DOMElement && in_array($node->getAttribute('class'), ['subtotal-row', 'total-row'], true)) {
                    $rows[] = collect(iterator_to_array($node->childNodes))->filter(fn ($cell) => $cell instanceof \DOMElement)
                        ->map(fn ($cell) => Str::squish($cell->textContent))->values()->all();
                }
            }]]);

            return $pdf;
        });

        $this->actingAs($admin)->get(route('academic-years.courses.matrix-pdf', [$year, $course]))->assertOk();
        $this->assertSame([
            ['Subtotal · Formação Geral Básica', '24', '800,00'],
            ['Subtotal · Itinerário Formativo', '6', '200,00'],
            ['TOTAL GERAL', '30', '1.000,00'],
        ], $rows);
        $this->assertSame(1000.0, $course->calculatedWorkloadHours());
        $this->get(route('academic-years.courses.show', [$year, $course]))->assertOk()->assertSee('1.000,00h');

        $class = $year->classes()->create(['name' => 'Turma com ofertas fracionárias']);
        $class->courses()->attach($course);
        foreach (['Oferta complementar A', 'Oferta complementar B'] as $name) {
            $complement = $year->courses()->create(['name' => $name, 'class_hour_minutes' => 50]);
            $complement->components()->create(['name' => 'Componente complementar', 'weekly_lessons' => 1]);
            $class->courses()->attach($complement);
        }
        $this->assertSame('1.066,67', $class->formattedPlannedWorkloadHours());

        $course->components()->where('knowledge_area_id', $basic->id)->where('weekly_lessons', 2)->firstOrFail()->update(['active' => false]);
        $rows = [];
        $this->get(route('academic-years.courses.matrix-pdf', [$year, $course]))->assertOk();
        $this->assertSame([
            ['Subtotal · Formação Geral Básica', '22', '733,33'],
            ['Subtotal · Itinerário Formativo', '6', '200,00'],
            ['TOTAL GERAL', '28', '933,33'],
        ], $rows);
    }

    public function test_single_matrix_pdf_includes_the_linked_itinerary_hours_for_its_reference_year(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $technicalYear = $year->school->academicYears()->create([
            'name' => 'Oferta técnica 2025–2026',
            'reference_year' => 2025,
            'starts_at' => '2025-02-01',
            'ends_at' => '2026-12-18',
        ]);
        $earlierModule = $technicalYear->periods()->create([
            'name' => 'Módulo I', 'position' => 1, 'starts_at' => '2025-02-01', 'ends_at' => '2025-12-18',
        ]);
        $finalModule = $technicalYear->periods()->create([
            'name' => 'Módulo II', 'position' => 2, 'starts_at' => '2026-02-01', 'ends_at' => '2026-12-18',
        ]);
        $course = $year->courses()->create(['name' => '3º Ano', 'stage' => AcademicCourse::STAGE_HIGH_SCHOOL, 'class_hour_minutes' => 50]);
        $offer = $technicalYear->courses()->create(['name' => 'Curso Técnico', 'stage' => AcademicCourse::STAGE_TECHNICAL, 'class_hour_minutes' => 55]);
        $course->technicalItineraries()->attach($offer);
        $course->components()->create(['name' => 'Língua Portuguesa', 'weekly_lessons' => 1]);
        $offer->components()->create(['name' => 'Módulo anterior', 'workload_hours' => 80, 'ends_period_id' => $earlierModule->id]);
        $offer->components()->create(['name' => 'Desenho Técnico', 'workload_hours' => 60, 'starts_period_id' => $finalModule->id, 'ends_period_id' => $finalModule->id]);
        $offer->components()->create([
            'name' => 'Prática do módulo', 'weekly_lessons' => 1,
            'starts_period_id' => $finalModule->id, 'ends_period_id' => $finalModule->id,
        ]);
        $offer->components()->create(['name' => 'Componente desativado', 'workload_hours' => 100, 'ends_period_id' => $finalModule->id, 'active' => false]);

        $printedRows = [];
        $subtitles = [];
        $this->app->extend('dompdf.wrapper', function ($pdf) use (&$printedRows, &$subtitles) {
            $pdf->getDomPDF()->setCallbacks([['event' => 'end_frame', 'f' => function ($frame) use (&$printedRows, &$subtitles): void {
                $node = $frame->get_node();
                if ($node instanceof \DOMElement && $node->getAttribute('class') === 'matrix-subtitle') {
                    $subtitles[] = Str::squish($node->textContent);
                }
                if ($node instanceof \DOMElement && $node->tagName === 'tr') {
                    $printedRows[] = collect(iterator_to_array($node->childNodes))->filter(fn ($cell) => $cell instanceof \DOMElement)
                        ->map(fn ($cell) => Str::squish($cell->textContent))->values()->all();
                }
            }]]);

            return $pdf;
        });

        $this->actingAs($admin)->get(route('academic-years.courses.matrix-pdf', [$year, $course]))->assertOk();
        $this->assertSame([
            'Ano letivo 2026 · Hora-aula de 50 minutos · 0 dias letivos',
            'Ano letivo 2026 · Hora-aula de 55 minutos · 0 dias letivos',
        ], $subtitles);
        $this->assertContains(['Desenho Técnico', 'Módulo II', '—', '60,00'], $printedRows);
        $this->assertContains(['Prática do módulo', 'Módulo II', '0 / 1', '18,33'], $printedRows);
        $this->assertContains(['TOTAL GERAL DA MATRIZ COM ESTE ITINERÁRIO', '—', '111,67'], $printedRows);
        $text = collect($printedRows)->flatten()->implode(' ');
        $this->assertStringNotContainsString('Módulo anterior', $text);
        $this->assertStringNotContainsString('Componente desativado', $text);
    }

    public function test_academic_matrix_pdf_title_does_not_repeat_stage_words_from_modality(): void
    {
        $year = $this->academicYear();
        $course = $year->courses()->create([
            'name' => '1º Ano',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'modality' => 'Medio Regular',
            'status' => 'iniciado',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);

        $controller = new AcademicMatricesPdfController;
        $method = new ReflectionMethod($controller, 'matrixTitle');
        $method->setAccessible(true);

        $this->assertSame('Matriz do Ensino Médio Regular', $method->invoke($controller, collect([$course])));

        $course->forceFill(['modality' => 'Ensino Medio']);

        $this->assertSame('Matriz do Ensino Médio', $method->invoke($controller, collect([$course])));
    }

    public function test_single_academic_matrix_pdf_creates_verifiable_document(): void
    {
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR);
        $year = $this->academicYear();
        $area = KnowledgeArea::query()->where('name', 'Linguagens')->firstOrFail();
        $course = $year->courses()->create([
            'name' => '1º Ano',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $course->components()->create([
            'knowledge_area_id' => $area->id,
            'name' => 'Língua Portuguesa',
            'weekly_lessons' => 5,
            'active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('academic-years.courses.matrix-pdf', [$year, $course]))
            ->assertOk()
            ->assertHeader('content-disposition');

        $document = IssuedDocument::query()
            ->where('type', 'academic-matrices')
            ->firstOrFail();

        $this->assertSame($year->school_id, $document->school_id);
        $this->assertSame(1, $document->payload['rows_count']);
        $this->assertStringStartsWith('BEABA-', $document->verification_code);
    }

    private function recordReclassification(User $user, StudentEnrollment $enrollment, AcademicCourse $course, string $date = '2026-03-01'): int
    {
        $school = $course->academicYear->school;
        $registry = app(CredentialRegistry::class);
        $book = $registry->open($user, ['school_id' => $school->id, 'kind' => 'special-process',
            'identifier' => 'PROC-'.Str::uuid(), 'reference_year' => (int) now('America/Cuiaba')->year,
            'first_number' => 1, 'first_folio' => 1, 'opened_on' => now('America/Cuiaba')->toDateString(), 'opening_term' => 'Abertura para teste.']);
        $pdf = "%PDF-1.4\nTeste de registro";
        $document = app(SchoolRecordPdf::class)->issue($user, $school, 'school-special-process', $enrollment->person_id,
            ['title' => 'Processo especial', 'enrollment_id' => $enrollment->id, 'process_kind' => 'reclassification',
                'reclassification_decision' => 'approved', 'reclassification_target_course_id' => $course->id, 'act_date' => $date],
            ['registry_book_id' => $book->id, 'signature_mode' => 'physical', 'issuance_token' => (string) Str::uuid()],
            fn () => $pdf, evidence: ['signed_process_summary' => $pdf, 'supporting_document' => $pdf]);

        return $document->registration->id;
    }

    private function reclassificationPeriods(AcademicYear $year): void
    {
        $year->periods()->create(['name' => 'I Bimestre', 'position' => 1, 'starts_at' => '2026-01-20', 'ends_at' => '2026-04-17']);
        $year->periods()->create(['name' => 'II Bimestre', 'position' => 2, 'starts_at' => '2026-04-22', 'ends_at' => '2026-07-03']);
    }

    private function academicYear(array $overrides = []): AcademicYear
    {
        $school = School::query()->create($this->officialSchoolData(['name' => 'Escola A']));

        return AcademicYear::query()->create(array_merge([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-20',
            'ends_at' => '2026-12-18',
            'class_hour_minutes' => 50,
            'minimum_school_days' => 200,
            'active' => true,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function officialSchoolData(array $overrides = []): array
    {
        static $sequence = 0;

        $sequence++;

        return array_merge([
            'name' => 'Escola Oficial '.$sequence,
            'legal_name' => 'Centro Tecnico Juvenil de Jarudore',
            'cnpj' => str_pad((string) $sequence, 14, '0', STR_PAD_LEFT),
            'inep' => str_pad((string) $sequence, 8, '0', STR_PAD_LEFT),
            'founded_at' => '1990-10-04',
            'phone' => '(66) 99613-6796',
            'address' => 'Rua de Teste',
            'city' => 'Poxoreu',
            'state' => 'MT',
            'postal_code' => '78700-000',
            'email' => 'ctjj.mt@gmail.com',
            'website' => 'https://ctjj.org',
            'letterhead_text' => 'Credenciamento e autorizacao vigentes.',
            'address' => 'Av. Sao Joao',
            'district' => 'Jarudore',
            'number' => 's/n',
            'city' => 'Poxoreu',
            'state' => 'MT',
            'postal_code' => '78700-970',
            'active' => true,
        ], $overrides);
    }

    private function userWithRole(string $role, ?int $schoolId = null, string $email = 'usuario@ctjj.org'): User
    {
        $person = Person::query()->create([
            'full_name' => 'Pessoa '.$role,
            'institutional_email' => $email,
            'cpf' => fake()->unique()->numerify('###########'),
            'birth_date' => '1990-01-01',
            'birth_city' => 'Poxoreu',
            'birth_state' => 'MT',
            'nationality' => 'Brasileira',
            'mother_name' => 'Maria da Silva',
            'father_name' => 'José da Silva',
            'phone' => '(65) 99999-0000',
            'address' => 'Rua de Teste',
            'city' => 'Poxoreu',
            'state' => 'MT',
            'postal_code' => '78700-000',
            'profile_completed_at' => now(),
        ]);

        $person->schoolRoles()->create([
            'school_id' => $schoolId,
            'role' => $role,
            'active' => true,
            'started_at' => now()->subMonth()->toDateString(),
        ]);

        if ($role === PersonSchoolRole::ROLE_STUDENT) {
            $person->contacts()->create([
                'name' => 'Maria da Silva',
                'relationship_type' => PersonContact::TYPE_MOTHER,
                'cpf' => fake()->unique()->numerify('###########'),
            ]);
        }

        return User::factory()->create([
            'person_id' => $person->id,
            'email' => $person->institutional_email,
        ]);
    }
}
