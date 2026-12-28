<?php

namespace Tests\Feature;

use App\Livewire\DiaryAlertManager;
use App\Livewire\ScreenListing;
use App\Models\AcademicCourse;
use App\Models\AcademicPeriod;
use App\Models\AcademicPeriodDiaryConsolidation;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\CalendarDay;
use App\Models\CurriculumComponent;
use App\Models\DiaryAlert;
use App\Models\DiaryAssessment;
use App\Models\DiaryAssessmentResult;
use App\Models\DiaryAttendanceJustification;
use App\Models\DiaryAttendanceRecord;
use App\Models\DiaryContent;
use App\Models\DiaryExcludedDate;
use App\Models\DiaryPeriodConfirmation;
use App\Models\IssuedDocument;
use App\Models\KnowledgeArea;
use App\Models\Person;
use App\Models\PersonContact;
use App\Models\PersonSchoolRole;
use App\Models\School;
use App\Models\SchoolAssessmentRule;
use App\Models\SchoolClass;
use App\Models\SchoolClassComponent;
use App\Models\StudentAcademicHistory;
use App\Models\StudentBehaviorGrade;
use App\Models\StudentEnrollment;
use App\Models\User;
use App\Support\AttendanceSummaryCalculator;
use App\Support\ComponentApprovalCriteria;
use App\Support\CurriculumCatalog;
use App\Support\DiaryListSummary;
use App\Support\DiaryPeriodStatus;
use App\Support\FinalResultRoundingReview;
use App\Support\PdfLetterhead;
use App\Support\SchoolClassEnrollmentCourses;
use App\Support\StudentAttendanceCertificateBuilder;
use App\Support\StudentFinalResultCalculator;
use App\Support\StudentProgressSummary;
use App\Support\StudentReportCardBuilder;
use App\Support\TransferCertificate;
use App\Support\UnifiedStudentHistorySynchronizer;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TeacherDiaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_change_religious_education_participation_for_one_enrollment(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'opcao@ctjj.org');
        $url = route('enrollments.religious-education', $enrollment);
        $this->actingAs($manager)->patch($url, ['religious_education' => '0'])->assertStatus(422);
        $component->update(['name' => 'Ensino Religioso']);
        $this->get(route('classes.enrollments.index', $class))->assertOk()->assertSee('Salvar opção');
        $this->actingAs($teacher)->patch($url, ['religious_education' => '0'])->assertForbidden();
        foreach ([false, true] as $choice) {
            $this->actingAs($manager)->patch($url, ['religious_education' => (int) $choice])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($choice, $enrollment->fresh()->religious_education);
            $this->actingAs($teacher)->get(route('teacher-diaries.attendance', [$class, $component, 'period' => $period->id]))
                ->assertOk()->assertViewHas('enrollments', fn ($rows) => $rows->contains('id', $enrollment->id) === $choice);
        }
    }

    public function test_entry_date_change_excludes_old_records_without_erasing_them_and_refreshes_the_result(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-ingresso@ctjj.org');
        $url = route('enrollments.entry-date', $enrollment);
        $this->actingAs($teacher)->patch($url, ['entry_date' => '2026-03-12'])->assertForbidden();
        $this->actingAs($manager)->get(route('classes.enrollments.index', $class))->assertOk()->assertSee('Salvar data');
        $this->patch($url, ['entry_date' => '2025-12-31'])->assertSessionHasErrors('entry_date');
        $keys = ['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id];
        foreach (['2026-03-11' => 0, '2026-03-12' => 2] as $date => $present) {
            $record = DiaryAttendanceRecord::create($keys + ['class_date' => $date, 'lesson_count' => 2]);
            $record->entries()->create(['student_enrollment_id' => $enrollment->id, 'status' => $present ? 'presente' : 'falta',
                'attended_lessons' => $present, 'lesson_presence' => [(bool) $present, (bool) $present]]);
            $assessment = DiaryAssessment::create($keys + ['title' => 'Prova '.$date, 'assessment_date' => $date]);
            $assessment->results()->create(['student_enrollment_id' => $enrollment->id, 'score' => $present ? 8 : 2]);
        }
        $enrollment->update(['final_result_status' => StudentEnrollment::FINAL_PENDING]);
        $this->patch($url, ['entry_date' => '2026-03-12'])->assertRedirect()->assertSessionHasNoErrors();
        $enrollment->refresh();
        $this->assertSame('2026-03-12', $enrollment->enrolled_at->toDateString());
        $this->assertNotNull($enrollment->final_result_calculated_at);
        $build = fn () => app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $report = $build();
        $this->assertSame(2, $report['annualAttendance']['lessons']);
        $this->assertSame(0, $report['annualAttendance']['absent']);
        $this->assertSame(8.0, $report['periodReports']->first()['components']->first()['average']['value']);
        $this->actingAs($teacher)->get(route('teacher-diaries.attendance', [$class, $component, 'period' => $period->id]))
            ->assertOk()->assertSee('Fora do período da matrícula')->assertDontSee('attendance_2026-03-11_'.$enrollment->id.'_1');
        $this->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), [
            'academic_period_id' => $period->id, 'scheduled_dates' => ['2026-03-11'], 'lesson_counts' => ['2026-03-11' => 2],
            'attendance' => ['2026-03-11' => [$enrollment->id => [1 => '1', 2 => '1']]],
        ])->assertSessionHasNoErrors();
        $this->actingAs($manager)->patch($url, ['entry_date' => '2026-03-11'])->assertSessionHasNoErrors();
        $this->assertSame(2, $build()['annualAttendance']['absent']);
        $this->assertSame(2, $enrollment->attendanceEntries()->count());
        $this->assertCount(2, $build()['periodReports']->first()['components']->first()['assessments']);
    }

    public function test_entry_date_prevents_an_old_call_from_creating_an_implicit_absence_for_a_late_registration(): void
    {
        [$teacher, , $class, $component, $period, $enrollment] = $this->diaryScenario();
        $record = DiaryAttendanceRecord::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id, 'class_date' => '2026-03-11', 'lesson_count' => 2]);
        $record->forceFill(['created_at' => $enrollment->created_at->copy()->subDay()])->save();
        $this->actingAs($teacher)->get(route('teacher-diaries.attendance', [$class, $component, 'period' => $period->id]))
            ->assertOk()->assertSee('Sem lançamento');
        $student = User::where('person_id', $enrollment->person_id)->firstOrFail();
        $this->actingAs($student)->get(route('student-diaries.show', [$enrollment, $component]))
            ->assertOk()->assertViewHas('attendance', fn ($rows) => $rows->isEmpty());
        $this->actingAs($teacher);
        $data = ['academic_period_id' => $period->id, 'scheduled_dates' => ['2026-03-11'], 'lesson_counts' => ['2026-03-11' => 2]];
        $this->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), $data)->assertSessionHasNoErrors();
        $this->assertSame(0, $record->entries()->count());
        $data['resolve_unrecorded'] = ['2026-03-11' => [$enrollment->id => '1']];
        $this->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), $data)->assertSessionHasNoErrors();
        $this->assertSame('falta', $record->entries()->sole()->status);
    }

    public function test_entry_date_keeps_origin_grades_and_separates_absences_from_the_current_school(): void
    {
        [, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-origem@ctjj.org');
        $keys = ['academic_period_id' => $period->id, 'curriculum_component_id' => $component->id];
        $enrollment->periodConvalidations()->create($keys + ['score' => 7, 'source_school' => 'Escola anterior',
            'attendance_absences' => 9, 'convalidated_at' => '2026-05-01']);
        foreach (['2026-03-11' => 2, '2026-03-12' => 1] as $date => $lessons) {
            $record = DiaryAttendanceRecord::create($keys + ['school_class_id' => $class->id, 'class_date' => $date, 'lesson_count' => $lessons]);
            $record->entries()->create(['student_enrollment_id' => $enrollment->id, 'status' => 'falta', 'attended_lessons' => 0]);
        }
        $build = fn () => app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        DiaryAttendanceRecord::create($keys + ['school_class_id' => $class->id, 'class_date' => '2026-03-10', 'lesson_count' => 17]);
        $this->assertSame(12, $build()['annualAttendance']['absent']);
        $this->assertSame(20, $build()['annualAttendance']['lessons']);
        $this->assertSame(40.0, $build()['annualAttendance']['percentage']);
        $calculator = app(StudentFinalResultCalculator::class);

        $this->actingAs($manager)->patch(route('enrollments.entry-date', $enrollment), ['entry_date' => '2026-03-12'])
            ->assertSessionHasNoErrors();
        $report = $build();
        $this->assertSame(10, $report['annualAttendance']['absent']);
        $this->assertSame([], $calculator->reportCardPendingDetails($report, '2026-12-18')['attendance_messages']);
        $this->assertSame(20, $report['annualAttendance']['lessons']);
        $this->assertSame(50.0, $report['annualAttendance']['percentage']);
        $certificate = app(StudentAttendanceCertificateBuilder::class)->build($enrollment->fresh(), $year->starts_at, $year->ends_at);
        $this->assertSame(10, $certificate['attendance']['absent']);
        $this->assertSame(20, $certificate['attendance']['lessons']);
        $this->assertSame(7.0, $report['periodReports']->first()['components']->first()['average']['value']);
        $this->assertSame(9, $enrollment->periodConvalidations()->sole()->attendance_absences);
    }

    public function test_every_component_rejects_attendance_before_the_receiving_enrollment_starts(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $other = $component->course->components()->create(['name' => 'Arte', 'weekly_lessons' => 1, 'active' => true]);
        $class->componentAssignments()->create(['curriculum_component_id' => $other->id, 'teacher_person_id' => $teacher->person_id, 'active' => true]);
        $enrollment->update(['enrolled_at' => '2026-03-12', 'reclassified_at' => '2026-03-12']);
        $data = ['academic_period_id' => $period->id, 'scheduled_dates' => ['2026-03-11'],
            'starts_at' => '2026-03-11', 'ends_at' => '2026-03-11',
            'lesson_counts' => ['2026-03-11' => 1], 'attendance' => ['2026-03-11' => [$enrollment->id => [1 => '1']]]];
        foreach ([$component, $other] as $subject) {
            $this->actingAs($teacher)->put(route('teacher-diaries.attendance.batch-update', [$class, $subject]), $data)
                ->assertSessionHasNoErrors();
        }
        $this->assertSame(0, $enrollment->attendanceEntries()->count());
        $this->actingAs($teacher)->get(route('teacher-diaries.attendance', [$class, $component, 'period' => $period->id]))
            ->assertOk()->assertSee('Fora do período da matrícula');
        $enrollment->update(['enrolled_at' => '2026-03-11', 'reclassified_at' => '2026-03-11']);
        foreach ([$component, $other] as $subject) {
            $this->actingAs($teacher)->put(route('teacher-diaries.attendance.batch-update', [$class, $subject]), $data)
                ->assertSessionHasNoErrors();
        }
        $this->assertSame(2, $enrollment->attendanceEntries()->count());
    }

    public function test_unrecorded_attendance_is_not_silently_converted_into_absence_when_saving_other_calls(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $record = DiaryAttendanceRecord::create(['school_class_id' => $class->id,
            'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id,
            'class_date' => '2026-03-11', 'lesson_count' => 1,
            'legacy_metadata' => ['unrecorded_enrollment_ids' => [$enrollment->id]]]);
        $this->actingAs($teacher)->get(route('teacher-diaries.attendance', [$class, $component, 'period' => $period->id]))
            ->assertOk()->assertSee('Sem lançamento');
        $data = ['academic_period_id' => $period->id, 'scheduled_dates' => ['2026-03-11'],
            'lesson_counts' => ['2026-03-11' => 1]];
        $this->actingAs($teacher)->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), $data)
            ->assertSessionHasNoErrors();
        $this->assertSame(0, $record->entries()->count());
        $data['resolve_unrecorded'] = ['2026-03-11' => [$enrollment->id => '1']];
        $this->actingAs($teacher)->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), $data)
            ->assertSessionHasNoErrors();
        $this->assertSame('falta', $record->entries()->sole()->status);
    }

    public function test_returning_student_report_combines_prior_enrollment_origin_sheet_and_current_diary(): void
    {
        [$teacher, $year, $class, $component, $first, $original] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'retorno@ctjj.org');
        $second = $year->periods()->create(['name' => '2º Bimestre', 'starts_at' => '2026-04-11', 'ends_at' => '2026-06-30', 'position' => 2]);
        $third = $year->periods()->create(['name' => '3º Bimestre', 'starts_at' => '2026-07-01', 'ends_at' => '2026-09-30', 'position' => 3]);
        $fourth = $year->periods()->create(['name' => '4º Bimestre', 'starts_at' => '2026-10-01', 'ends_at' => '2026-12-18', 'position' => 4]);

        $assessment = DiaryAssessment::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $first->id, 'title' => 'Nota antes da saída', 'assessment_date' => '2026-03-10']);
        $assessment->results()->create(['student_enrollment_id' => $original->id, 'score' => 8]);
        $lateAssessment = DiaryAssessment::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $third->id, 'title' => 'Lançamento indevido após saída', 'assessment_date' => '2026-08-10']);
        $lateAssessment->results()->create(['student_enrollment_id' => $original->id, 'score' => 0]);
        $original->update(['status' => StudentEnrollment::STATUS_TRANSFERRED, 'transferred_at' => '2026-04-10']);

        foreach ([['2026-03-11', $first->id, $original->id, 1], ['2026-08-10', $third->id, $original->id, 0]] as [$date, $periodId, $enrollmentId, $attended]) {
            $record = DiaryAttendanceRecord::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
                'academic_period_id' => $periodId, 'class_date' => $date, 'lesson_count' => 2]);
            $record->entries()->create(['student_enrollment_id' => $enrollmentId, 'status' => DiaryAttendanceRecord::STATUS_PARTIAL, 'attended_lessons' => $attended]);
        }

        $returnClass = $year->classes()->create(['name' => '1º Ano B', 'active' => true]);
        $returnClass->courses()->attach($component->course);
        $returned = $returnClass->enrollments()->create(['person_id' => $original->person_id, 'enrolled_at' => '2026-10-01',
            'status' => StudentEnrollment::STATUS_ENROLLED, 'type' => StudentEnrollment::TYPE_REGULAR]);
        $returned->courses()->attach($component->course);
        foreach ([[$second, 7, 20, 2], [$third, 9, 25, 3]] as [$period, $score, $lessons, $absences]) {
            $returned->periodConvalidations()->create(['academic_period_id' => $period->id, 'curriculum_component_id' => $component->id,
                'score' => $score, 'attendance_lessons' => $lessons, 'attendance_absences' => $absences,
                'source_school' => 'Escola fictícia', 'convalidated_at' => '2026-10-01']);
        }
        $currentAssessment = DiaryAssessment::query()->create(['school_class_id' => $returnClass->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $fourth->id, 'title' => 'Nota do retorno', 'assessment_date' => '2026-11-10']);
        $currentAssessment->results()->create(['student_enrollment_id' => $returned->id, 'score' => 6]);
        $currentRecord = DiaryAttendanceRecord::query()->create(['school_class_id' => $returnClass->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $fourth->id, 'class_date' => '2026-11-10', 'lesson_count' => 2]);
        $currentRecord->entries()->create(['student_enrollment_id' => $returned->id, 'status' => DiaryAttendanceRecord::STATUS_PARTIAL, 'attended_lessons' => 1]);

        $report = app(StudentReportCardBuilder::class)->build($returned->fresh());
        $this->assertSame([8.0, 7.0, 9.0, 6.0], $report['periodReports']->map(fn ($period) => $period['components']->first()['average']['value'])->all());
        $this->assertSame([1, 0, 0, 1], $report['periodReports']->map(fn ($period) => $period['components']->first()['attendance']['absent'])->all());
        $this->assertSame(2, $report['annualAttendance']['absent']);
        $this->assertSame(4, $report['annualAttendance']['lessons']);
        $this->assertSame(50.0, $report['annualAttendance']['percentage']);
        $this->assertSame(30.0, $report['annualComponents']->first()['points']);

        $certificate = app(StudentAttendanceCertificateBuilder::class)->build($returned->fresh(), $year->starts_at, $year->ends_at);
        $this->assertSame(49, $certificate['attendance']['lessons']);
        $this->assertSame(7, $certificate['attendance']['absent']);
        $march = app(StudentAttendanceCertificateBuilder::class)->build($returned->fresh(), CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-31'));
        $this->assertSame(2, $march['attendance']['lessons']);

        $this->actingAs($manager)->get(route('enrollments.report-card.show', $returned))->assertOk()->assertSee('Escola fictícia');
        $this->get(route('enrollments.individual-record.pdf', $returned))->assertOk()->assertHeader('content-type', 'application/pdf');

        $returnClass->componentAssignments()->create(['curriculum_component_id' => $component->id, 'teacher_person_id' => $teacher->person_id, 'active' => true]);
        $points = null;
        View::composer('reports.class-approval-overview', function ($view) use (&$points): void {
            $points = $view->getData()['reports']->sole()['annualComponents']->sole()['points'];
        });
        $this->actingAs($teacher)->get(route('classes.approval-overview.pdf', $returnClass))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame(22.0, $points);
    }

    public function test_returning_student_in_another_network_school_keeps_previous_period_by_series_and_component(): void
    {
        [$teacher, $year, $class, $component, $first, $original] = $this->diaryScenario();
        $assessment = DiaryAssessment::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $first->id, 'title' => 'Nota da escola anterior', 'assessment_date' => '2026-03-10']);
        $assessment->results()->create(['student_enrollment_id' => $original->id, 'score' => 8]);
        $record = DiaryAttendanceRecord::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $first->id, 'class_date' => '2026-03-11', 'lesson_count' => 2]);
        $record->entries()->create(['student_enrollment_id' => $original->id, 'status' => DiaryAttendanceRecord::STATUS_PARTIAL, 'attended_lessons' => 1]);
        $original->update(['status' => StudentEnrollment::STATUS_TRANSFERRED, 'transferred_at' => '2026-04-10']);

        $otherSchool = School::query()->create($this->officialSchoolData(['name' => 'Escola B']));
        $otherYear = $otherSchool->academicYears()->create(['name' => 'Educação Básica', 'reference_year' => 2026,
            'starts_at' => '2026-01-20', 'ends_at' => '2026-12-18', 'active' => true]);
        $otherFirst = $otherYear->periods()->create(['name' => '1º Bimestre', 'starts_at' => '2026-02-01', 'ends_at' => '2026-04-10', 'position' => 1]);
        $otherCourse = $otherYear->courses()->create(['name' => '1º Ano', 'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado', 'class_hour_minutes' => 50, 'active' => true]);
        $otherComponent = $otherCourse->components()->create(['name' => 'Matemática', 'weekly_lessons' => 5, 'active' => true]);
        $otherClass = $otherYear->classes()->create(['name' => '1º Ano B', 'active' => true]);
        $otherClass->courses()->attach($otherCourse);
        $returned = $otherClass->enrollments()->create(['person_id' => $original->person_id, 'enrolled_at' => '2026-10-01',
            'status' => StudentEnrollment::STATUS_ENROLLED, 'type' => StudentEnrollment::TYPE_REGULAR]);
        $returned->courses()->attach($otherCourse);

        $report = app(StudentReportCardBuilder::class)->build($returned->fresh());
        $this->assertSame(8.0, $report['periodReports']->firstWhere('period.id', $otherFirst->id)['components']->first()['average']['value']);
        $this->assertSame($otherComponent->id, $report['annualComponents']->first()['component']->id);
        $this->assertSame(0, $report['annualAttendance']['absent']);
        $this->assertNull($report['annualAttendance']['percentage']);
        $certificate = app(StudentAttendanceCertificateBuilder::class)->build($returned->fresh(), $otherYear->starts_at, $otherYear->ends_at);
        $this->assertSame(1, $certificate['attendance']['absent']);
    }

    public function test_management_saves_origin_sheet_together_and_reopens_existing_values(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'sheet-manager@ctjj.org');
        $second = $year->periods()->create(['name' => '2º Bimestre', 'starts_at' => '2026-04-11', 'ends_at' => '2026-06-30', 'position' => 2]);
        $another = $component->course->components()->create(['name' => 'História', 'active' => true, 'weekly_lessons' => 2]);
        $key = $period->id.'_'.$component->id;
        $secondKey = $second->id.'_'.$another->id;
        $data = ['source_school' => 'Escola anterior', 'previous_source_school' => '', 'convalidated_at' => '2026-07-01', 'sheet_complete' => 1,
            'rows' => [$key => ['score' => '7,5', 'attendance_lessons' => 40, 'attendance_absences' => 3],
                $secondKey => ['score' => '0', 'attendance_lessons' => 30, 'attendance_absences' => 0]]];
        $this->actingAs($manager)->post(route('enrollments.origin-sheet.store', $enrollment), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(2, $enrollment->periodConvalidations()->count());
        $this->assertDatabaseCount('diary_attendance_records', 0);
        $this->assertDatabaseCount('diary_assessment_results', 0);
        $this->get(route('enrollments.origin-sheet', $enrollment))->assertOk()->assertSee('value="Escola anterior"', false)->assertSee('value="7.5"', false);
        $data['previous_source_school'] = 'Escola anterior';
        $data['rows'][$key]['score'] = '8,0';
        $this->post(route('enrollments.origin-sheet.store', $enrollment), $data)->assertSessionHasNoErrors();
        $this->assertSame(2, $enrollment->periodConvalidations()->count());
        $this->assertSame('8.0', $enrollment->periodConvalidations()->where('academic_period_id', $period->id)->sole()->score);
        $data['rows'][$key]['score'] = 9;
        $data['rows'][$secondKey]['attendance_absences'] = 99;
        $this->post(route('enrollments.origin-sheet.store', $enrollment), $data)->assertSessionHasErrors('rows.'.$secondKey.'.attendance_absences');
        $this->assertSame('8.0', $enrollment->periodConvalidations()->where('academic_period_id', $period->id)->sole()->score);
        $data['rows'][$secondKey]['attendance_absences'] = 0;
        $data['rows'][$key] = ['score' => '', 'attendance_lessons' => '', 'attendance_absences' => ''];
        $this->post(route('enrollments.origin-sheet.store', $enrollment), $data)->assertSessionHasNoErrors();
        $this->assertSame('8.0', $enrollment->periodConvalidations()->where('academic_period_id', $period->id)->sole()->score);
        unset($data['sheet_complete']);
        $this->post(route('enrollments.origin-sheet.store', $enrollment), $data)->assertSessionHasErrors('sheet_complete');
        $this->actingAs($teacher)->get(route('enrollments.origin-sheet', $enrollment))->assertForbidden();
        $this->post(route('enrollments.origin-sheet.store', $enrollment), $data)->assertForbidden();
    }

    public function test_individual_record_completed_hours_use_receiving_school_attendance_not_origin_sheet(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00'));
        [$teacher, $year, $class, $component, $first, $enrollment] = $this->diaryScenario();
        $second = $year->periods()->create(['name' => '2º Bimestre', 'starts_at' => '2026-04-11', 'ends_at' => '2026-06-30', 'position' => 2]);
        $third = $year->periods()->create(['name' => '3º Bimestre', 'starts_at' => '2026-07-01', 'ends_at' => '2026-09-30', 'position' => 3]);
        $fourth = $year->periods()->create(['name' => '4º Bimestre', 'starts_at' => '2026-10-01', 'ends_at' => '2026-12-18', 'position' => 4]);
        $enrollment->update(['enrolled_at' => '2026-10-01']);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'transfer-hours@ctjj.org');

        $this->actingAs($manager)->post(route('enrollments.origin-sheet.store', $enrollment), [
            'source_school' => 'Escola de origem',
            'previous_source_school' => '',
            'convalidated_at' => '2026-10-01',
            'sheet_complete' => 1,
            'rows' => [
                $first->id.'_'.$component->id => ['attendance_lessons' => 40, 'attendance_absences' => 4],
                $second->id.'_'.$component->id => ['attendance_lessons' => 40, 'attendance_absences' => 2],
                $third->id.'_'.$component->id => ['attendance_lessons' => 40, 'attendance_justified_absences' => 2],
            ],
        ])->assertSessionHasNoErrors();

        $record = DiaryAttendanceRecord::create([
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $fourth->id,
            'teacher_person_id' => $teacher->person_id,
            'class_date' => '2026-10-02',
            'lesson_count' => 10,
        ]);
        $record->entries()->create(['student_enrollment_id' => $enrollment->id, 'status' => 'parcial', 'attended_lessons' => 8]);

        $report = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $attendance = $report['annualComponents']->first()['attendance'];
        $this->assertSame(9500, $attendance['diary_attended_minutes']);
        $this->assertSame(158.33, app(AttendanceSummaryCalculator::class)->completedWorkloadHours($attendance));

        $document = new IssuedDocument(['issued_at' => now(), 'verification_code' => 'TRANSFER-HOURS']);
        $document->setRelation('issuedBy', null);
        $html = View::make('reports.student-individual-record', [
            'report' => $report,
            'scoreView' => 'numeros',
            'canChooseScoreView' => false,
            'issuedDocument' => $document,
            'verificationUrl' => '',
            'letterhead' => PdfLetterhead::make($year->school),
        ])->render();
        $this->assertMatchesRegularExpression('/>160<\\/td>\\s*<td[^>]*>158,33<\\/td>/', $html);

        $enrollment->periodConvalidations()->where('academic_period_id', $first->id)->firstOrFail()
            ->update(['verified_diary_attended_minutes' => 1750]);
        $reportWithVerifiedMinutes = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $this->assertSame(9500, $reportWithVerifiedMinutes['annualComponents']->first()['attendance']['diary_attended_minutes']);
    }

    public function test_english_closure_inspection_matches_origin_records_without_writing_school_records(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-29'));
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $component->update(['name' => 'Língua Inglesa']);
        $rule = SchoolAssessmentRule::query()->where('academic_period_id', $period->id)->orderBy('position')->firstOrFail();
        DiaryAssessment::query()->create([
            'school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id, 'school_assessment_rule_id' => $rule->id,
            'teacher_person_id' => $teacher->person_id, 'title' => 'Avaliação', 'assessment_date' => '2026-03-11',
        ]);
        $enrollment->periodConvalidations()->create([
            'academic_period_id' => $period->id, 'curriculum_component_id' => $component->id,
            'score' => 7.5, 'source_school' => 'Escola de origem', 'convalidated_by_person_id' => $teacher->person_id,
        ]);
        $auditCount = AuditLog::query()->count();
        ob_start();
        try {
            require base_path('scripts/inspect-english-closures.php');
            $report = json_decode(ob_get_contents(), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            ob_end_clean();
        }
        $this->assertCount(1, $report['diaries']);
        $this->assertSame($enrollment->id, $report['diaries'][0]['missing'][0]['enrollment_id']);
        $this->assertSame('7.5', $report['diaries'][0]['missing'][0]['origin']['score']);
        $this->assertSame(0, $report['diaries'][0]['pending']['missing_grades']);
        $this->assertDatabaseCount('diary_assessment_results', 0);
        $this->assertDatabaseCount('diary_period_confirmations', 0);
        $this->assertDatabaseCount('student_period_convalidations', 1);
        $this->assertSame($auditCount, AuditLog::query()->count());
    }

    public function test_transfer_preserves_one_or_two_of_three_grades_without_blocking_diary_confirmation(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-04-11'));
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-parciais@ctjj.org');
        $this->actingAs($manager)->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
            'assessment_count' => 3, 'weights' => [1, 1, 1], 'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
        ])->assertSessionHasNoErrors();
        $assessments = DiaryAssessment::where('is_recovery', false)->orderBy('id')->get();
        $this->assertCount(3, $assessments);
        $second = $class->enrollments()->create([
            'person_id' => Person::create(['full_name' => 'Estudante com duas notas'])->id,
            'status' => StudentEnrollment::STATUS_ENROLLED, 'enrolled_at' => '2026-02-01',
        ]);
        $second->courses()->attach($component->academic_course_id);
        $assessments[0]->results()->create(['student_enrollment_id' => $enrollment->id, 'score' => 0]);
        $assessments[0]->results()->create(['student_enrollment_id' => $second->id, 'score' => 7]);
        $assessments[1]->results()->create(['student_enrollment_id' => $second->id, 'score' => 8]);
        $transfer = ['status' => StudentEnrollment::STATUS_TRANSFERRED, 'transferred_at' => '2026-03-15'];
        $enrollment->update($transfer);
        $show = route('teacher-diaries.show', [$class, $component, 'period' => $period->id]);
        $confirm = route('teacher-diaries.confirmation.confirm', [$class, $component]);
        $this->actingAs($teacher)->get($show)->assertOk()->assertSee('Notas parciais (1/3)')
            ->assertSee('Notas incompletas')->assertViewHas('diaryPending', fn ($pending) => $pending['missing_grades'] === 1);
        $this->post($confirm, ['academic_period_id' => $period->id])->assertSessionHasErrors('academic_period_id');

        $second->update($transfer);
        $this->get($show)->assertOk()->assertSee('Notas parciais (2/3)')->assertSee('Sem pendência por transferência')
            ->assertDontSee('Notas incompletas')->assertViewHas('diaryPending', fn ($pending) => $pending['missing_grades'] === 0);
        $assignment = $class->componentAssignments()->sole();
        $this->assertFalse(app(DiaryPeriodStatus::class)->pending($assignment, $period)['is_pending']);
        $this->assertSame(0, app(DiaryListSummary::class)->forAssignments(collect([$assignment]))->sole()['issues']['missing_grades']);
        $this->post($confirm, ['academic_period_id' => $period->id])->assertSessionHasNoErrors()->assertRedirect($show);
        $this->assertDatabaseHas('diary_period_confirmations', ['academic_period_id' => $period->id, 'confirmed' => true]);
        $this->assertSame(['0.00', '7.00', '8.00'], DiaryAssessmentResult::orderBy('id')->get()->pluck('score')->all());
    }

    public function test_diary_closure_accepts_origin_grades_including_zero_and_keeps_real_pendencies(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-29'));
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'origin-closure-manager@ctjj.org');
        $this->actingAs($manager)->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
            'assessment_count' => 2, 'weights' => [1, 1], 'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
        ])->assertSessionHasNoErrors();
        $assessments = DiaryAssessment::query()->where('is_recovery', false)->get();
        $this->assertCount(2, $assessments);
        $others = collect();
        foreach (['zero-origin', 'missing-origin'] as $key) {
            $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $year->school_id, $key.'@ctjj.org');
            $other = $class->enrollments()->create(['person_id' => $student->person_id, 'enrolled_at' => '2026-02-01', 'status' => StudentEnrollment::STATUS_ENROLLED, 'type' => StudentEnrollment::TYPE_REGULAR]);
            $other->courses()->attach($component->academic_course_id);
            $others->put($key, $other);
        }
        foreach ([[$enrollment, 7.5], [$others['zero-origin'], 0]] as [$studentEnrollment, $score]) {
            $studentEnrollment->periodConvalidations()->create([
                'academic_period_id' => $period->id, 'curriculum_component_id' => $component->id,
                'score' => $score, 'source_school' => 'Escola de origem', 'convalidated_by_person_id' => $manager->person_id,
            ]);
        }
        $otherComponent = $component->course->components()->create(['name' => 'Outro componente', 'active' => true]);
        $otherPeriod = $year->periods()->create(['name' => '2º Bimestre', 'starts_at' => '2026-04-11', 'ends_at' => '2026-06-30', 'position' => 2]);
        foreach ([[$period->id, $otherComponent->id], [$otherPeriod->id, $component->id]] as [$periodId, $componentId]) {
            $others['missing-origin']->periodConvalidations()->create(['academic_period_id' => $periodId, 'curriculum_component_id' => $componentId, 'score' => 9]);
        }
        $assignment = SchoolClassComponent::query()->where('school_class_id', $class->id)->where('curriculum_component_id', $component->id)->firstOrFail();
        $this->assertSame(2, app(DiaryPeriodStatus::class)->pending($assignment, $period)['missing_grades']);
        $parameters = [$class, $component, 'period' => $period->id];
        $this->actingAs($teacher)->get(route('teacher-diaries.show', $parameters))
            ->assertOk()->assertViewHas('diaryPending', fn ($pending) => $pending['missing_grades'] === 2);
        $this->post(route('teacher-diaries.confirmation.confirm', [$class, $component]), ['academic_period_id' => $period->id])
            ->assertSessionHasErrors('academic_period_id');
        foreach ($assessments as $assessment) {
            $assessment->results()->create(['student_enrollment_id' => $others['missing-origin']->id, 'score' => 8]);
        }
        $record = DiaryAttendanceRecord::query()->create([
            'school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id, 'class_date' => '2026-03-11', 'lesson_count' => 1,
        ]);
        $pending = app(DiaryPeriodStatus::class)->pending($assignment, $period);
        $this->assertSame(0, $pending['missing_grades']);
        $this->assertSame(['2026-03-11'], $pending['attendance_without_content']);
        $this->post(route('teacher-diaries.confirmation.confirm', [$class, $component]), ['academic_period_id' => $period->id])
            ->assertSessionHasErrors('academic_period_id');
        $this->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id, 'selected_dates' => ['2026-03-11'], 'contents' => ['2026-03-11' => 'Conteúdo ministrado.'],
        ])->assertSessionHasNoErrors();
        $this->get(route('teacher-diaries.show', $parameters))
            ->assertOk()->assertViewHas('diaryPending', fn ($pending) => $pending['missing_grades'] === 0);
        $this->assertFalse(app(DiaryPeriodStatus::class)->pending($assignment, $period)['is_pending']);
        $this->post(route('teacher-diaries.confirmation.confirm', [$class, $component]), ['academic_period_id' => $period->id])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('diary_period_confirmations', ['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'confirmed' => true]);
        $this->assertDatabaseCount('diary_assessment_results', 2);
        $this->assertSame('7.5', $enrollment->periodConvalidations()->sole()->score);
        $this->assertSame('0.0', $others['zero-origin']->periodConvalidations()->sole()->score);
        $this->assertModelExists($record);
    }

    public function test_origin_sheet_rejects_foreign_components_and_preserves_other_source_results(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'sheet-scope@ctjj.org');
        $key = $period->id.'_'.$component->id;
        $enrollment->periodConvalidations()->create(['academic_period_id' => $period->id, 'curriculum_component_id' => $component->id, 'score' => 6, 'source_school' => 'Escola preservada']);
        $data = ['source_school' => 'Outra escola', 'previous_source_school' => '', 'convalidated_at' => '2026-07-01', 'sheet_complete' => 1, 'rows' => [$key => ['score' => 9]]];
        $this->actingAs($manager)->post(route('enrollments.origin-sheet.store', $enrollment), $data)->assertSessionHasErrors('rows');
        $this->assertSame('6.0', $enrollment->periodConvalidations()->sole()->score);
        $this->get(route('enrollments.origin-sheet', ['enrollment' => $enrollment, 'new' => 1]))->assertOk()->assertViewHas('sourceSchool', '')->assertSee('Resultado cadastrado em outra ficha');
        $data['rows'] = [$period->id.'_999999' => ['score' => 8]];
        $this->post(route('enrollments.origin-sheet.store', $enrollment), $data)->assertSessionHasErrors('rows');
        $this->assertSame(1, $enrollment->periodConvalidations()->count());
        $otherSchool = School::query()->create(['name' => 'Outra unidade', 'active' => true]);
        $otherManager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $otherSchool->id, 'other-sheet@ctjj.org');
        $this->actingAs($otherManager)->get(route('enrollments.origin-sheet', $enrollment))->assertForbidden();
        $this->post(route('enrollments.origin-sheet.store', $enrollment), $data)->assertForbidden();
    }

    public function test_teacher_central_only_lists_and_issues_assigned_diaries(): void
    {
        [$teacher, $year, $class, $component] = $this->diaryScenario();
        $own = SchoolClassComponent::query()->where('school_class_id', $class->id)->where('curriculum_component_id', $component->id)->firstOrFail();
        $other = $own->replicate();
        $otherClass = $year->classes()->create(['name' => 'Outra turma', 'active' => true]);
        $other->school_class_id = $otherClass->id;
        $other->teacher_person_id = null;
        $other->save();
        $this->actingAs($teacher)->get(route('document-issuance.index'))->assertOk()
            ->assertSee('value="teacher-diary"', false)->assertSee('value="attendance-sheet"', false)
            ->assertDontSee('value="class-report-cards"', false);
        $this->getJson(route('document-issuance.targets', ['type' => 'teacher-diary']))->assertOk()
            ->assertJsonCount(1, 'targets')->assertJsonPath('targets.0.id', $own->id);
        $this->get(route('document-issuance.issue', ['type' => 'teacher-diary', 'target_id' => $own->id]))
            ->assertRedirectContains(route('teacher-diaries.pdf', ['schoolClass' => $class, 'component' => $component, 'notas' => 'numeros']));
        $this->get(route('document-issuance.issue', ['type' => 'teacher-diary', 'target_id' => $other->id]))->assertNotFound();
    }

    public function test_teacher_sees_diary_for_approved_academic_year_component(): void
    {
        [$teacher, $year, $class, $component] = $this->diaryScenario();

        $this->actingAs($teacher)
            ->get(route('teacher-diaries.index'))
            ->assertOk()
            ->assertSee('Matemática')
            ->assertSee('1º Ano A');

        $this->actingAs($teacher)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Meus diários')
            ->assertSee('Meus horários');
    }

    public function test_diary_list_counts_lessons_for_contents_and_attendance_with_visible_inconsistencies(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-20'));
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $component->update(['weekly_lessons' => 2]);
        $schedule = $class->schedules()->firstOrFail();
        $slot = $schedule->slots()->firstOrFail()->replicate();
        $slot->starts_at = '09:00';
        $slot->ends_at = '09:50';
        $slot->save();
        foreach (['2026-03-04', '2026-03-18', '2026-03-25'] as $date) {
            $year->days()->create(['date' => $date, 'type' => $date === '2026-03-25' ? CalendarDay::TYPE_HOLIDAY : CalendarDay::TYPE_SCHOOL_DAY, 'counts_as_school_day' => $date !== '2026-03-25']);
        }
        foreach ([['2026-03-11', 2], ['2026-03-18', 1]] as [$date, $lessons]) {
            DiaryAttendanceRecord::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => $date, 'lesson_count' => $lessons]);
        }
        foreach (['2026-03-04', '2026-03-11'] as $date) {
            DiaryContent::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => $date, 'content' => 'Conteúdo para as aulas do dia.']);
        }
        $response = $this->actingAs($teacher)->get(route('teacher-diaries.index'))
            ->assertOk()->assertSee('66,7%')->assertSee('50,0%')->assertSee('Inconsistências: 2')
            ->assertSee('Previsão pelo horário e calendário letivo')
            ->assertSee(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]).'#section-situacao', false);
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame(6, $summary['planned']);
        $this->assertSame(['registered' => 4, 'percentage' => 66.7], $summary['content']);
        $this->assertSame(['registered' => 3, 'percentage' => 50.0], $summary['attendance']);
        $this->assertSame(['attendance_without_content' => 1, 'content_without_attendance' => 1, 'missing_grades' => 0], $summary['issues']);
        $this->assertSame(2, substr_count($response->getContent(), '<progress '));
        $teacher->update(['locale' => 'it']);
        $this->actingAs($teacher->fresh())->get(route('teacher-diaries.index'))->assertOk()
            ->assertSee('Incongruenze: 2')->assertSee('lezioni', false)->assertDontSee('Ver pendências');
    }

    public function test_diary_delay_grows_towards_school_year_deadline_and_zero_records_are_not_shown_as_healthy(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $component->update(['weekly_lessons' => 1]);
        $class->update(['ends_period_id' => $period->id]);
        $this->travelTo(CarbonImmutable::parse('2026-01-31'));
        $response = $this->actingAs($teacher)->get(route('teacher-diaries.index'))->assertOk()->assertSee('Sem aulas previstas até hoje');
        $this->assertSame(0, $response->viewData('diaries')->sole()['summary']['timeliness']['urgency']);
        $this->travelTo(CarbonImmutable::parse('2026-03-12'));
        $response = $this->get(route('teacher-diaries.index'))->assertOk()->assertSee('Lançamentos em atraso');
        $middle = $response->viewData('diaries')->sole()['summary']['timeliness']['urgency'];
        $this->travelTo(CarbonImmutable::parse('2026-12-17'));
        $response = $this->get(route('teacher-diaries.index'))->assertOk()->assertSee('Atraso crítico nos lançamentos')
            ->assertSee('Nenhum lançamento de conteúdo ou frequência.')->assertSee('Encerramento do ano letivo: 18/12/2026');
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame(0, $summary['issue_count']);
        $this->assertGreaterThan($middle, $summary['timeliness']['urgency']);
        $this->assertGreaterThanOrEqual(65, $summary['timeliness']['urgency']);
        $this->assertSame(1, $summary['timeliness']['content']['missing']);
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent());
        $issues = (new \DOMXPath($document))->query('//details[contains(@class, "sge-diary-issues")]/summary')->item(0);
        $this->assertStringNotContainsString('text-success', $issues->getAttribute('class'));
        DiaryAttendanceRecord::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-03-11', 'lesson_count' => 1]);
        DiaryContent::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-03-11', 'content' => 'Aula em dia.']);
        $response = $this->get(route('teacher-diaries.index'))->assertOk()->assertSee('Lançamentos em dia')->assertDontSee('Atraso crítico nos lançamentos');
        $this->assertSame(0, $response->viewData('diaries')->sole()['summary']['timeliness']['urgency']);
    }

    public function test_diary_list_uses_accessible_traffic_lights_and_keeps_explanations_collapsed(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $component->update(['weekly_lessons' => 1]);
        $this->travelTo(CarbonImmutable::parse('2026-12-17'));
        $response = $this->actingAs($teacher)->get(route('teacher-diaries.index'))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent());
        $xpath = new \DOMXPath($document);
        $details = $xpath->query('//details[contains(@class, "sge-diary-issues")]')->item(0);
        $this->assertFalse($details->hasAttribute('open'));
        $this->assertSame(0, $xpath->query('//div[contains(@class, "sge-diary-overview")]//p[not(ancestor::details)]')->length);
        $signals = $xpath->query('//span[contains(@class, "sge-diary-traffic") and @role="img"]');
        $this->assertSame(1, $signals->length);
        $this->assertSame('critical', $signals->item(0)->getAttribute('data-state'));
        $this->assertSame('Atraso crítico nos lançamentos', $signals->item(0)->getAttribute('aria-label'));
        $this->assertSame(3, $xpath->query('.//span[contains(@class, "sge-diary-light")]', $signals->item(0))->length);
        $active = $xpath->query('.//span[contains(@class, "is-active")]', $signals->item(0));
        $this->assertSame(1, $active->length);
        $this->assertStringContainsString('sge-diary-light-critical', $active->item(0)->getAttribute('class'));
        foreach ($document->getElementsByTagName('progress') as $progress) {
            $this->assertStringContainsString('Atraso crítico nos lançamentos', $progress->getAttribute('aria-valuetext'));
            $this->assertStringContainsString('aulas por registrar até hoje', $progress->getAttribute('aria-valuetext'));
        }
        DiaryAttendanceRecord::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-03-11', 'lesson_count' => 1]);
        DiaryContent::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-03-11', 'content' => 'Conteúdo em dia.']);
        $response = $this->get(route('teacher-diaries.index'))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent());
        $active = (new \DOMXPath($document))->query('//span[contains(@class, "sge-diary-light") and contains(@class, "is-active")]');
        $this->assertSame(1, $active->length);
        $this->assertStringContainsString('sge-diary-light-success', $active->item(0)->getAttribute('class'));
    }

    public function test_matrix_delay_uses_school_year_end_and_remains_critical_after_deadline_even_with_one_missing_lesson(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $year->periods()->create(['name' => 'Segundo período', 'starts_at' => '2026-04-11', 'ends_at' => '2026-12-18', 'position' => 2]);
        $class->update(['ends_period_id' => $period->id]);
        $class->schedules()->get()->each->delete();
        $year->days()->delete();
        $component->update(['workload_hours' => 50]);
        $this->travelTo(CarbonImmutable::parse('2026-12-19'));
        $response = $this->actingAs($teacher)->get(route('teacher-diaries.index'))->assertOk()->assertSee('Atraso crítico nos lançamentos');
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame(30, $summary['planned']);
        $this->assertSame(30, $summary['timeliness']['expected_today']);
        $this->assertSame('2026-12-18', $summary['timeliness']['ends_at']);
        $this->assertSame(100, $summary['timeliness']['urgency']);
        foreach ([['2026-03-11', 15], ['2026-03-12', 14]] as [$date, $count]) {
            DiaryAttendanceRecord::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => $date, 'lesson_count' => $count]);
            DiaryContent::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => $date, 'content' => 'Conteúdo quase concluído.']);
        }
        $response = $this->get(route('teacher-diaries.index'))->assertOk();
        $pace = $response->viewData('diaries')->sole()['summary']['timeliness'];
        $this->assertSame(1, $pace['content']['missing']);
        $this->assertSame(100, $pace['urgency']);
    }

    public function test_recent_contents_and_attendance_keep_the_diary_regular_despite_matrix_estimate_and_period_end(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $class->schedules()->get()->each->delete();
        $component->update(['workload_hours' => 100]);
        $period->update(['ends_at' => '2026-03-10']);
        $this->travelTo(CarbonImmutable::parse('2026-03-15'));
        DiaryAttendanceRecord::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-03-05', 'lesson_count' => 1]);
        DiaryContent::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-03-05', 'content' => 'Aula recente.']);
        $response = $this->actingAs($teacher)->get(route('teacher-diaries.index'))->assertOk()->assertSee('Regular');
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertGreaterThan(1, $summary['timeliness']['expected_today']);
        $this->assertTrue($summary['timeliness']['content']['recent']);
        $this->assertFalse($summary['timeliness']['content']['is_delayed']);
        $this->assertSame(0, $summary['timeliness']['urgency']);
        $this->assertSame('2026-12-18', $summary['timeliness']['ends_at']);
        $this->travelTo(CarbonImmutable::parse('2026-03-16'));
        $response = $this->get(route('teacher-diaries.index'))->assertOk()->assertSee('Lançamentos em atraso');
        $this->assertTrue($response->viewData('diaries')->sole()['summary']['timeliness']['content']['is_delayed']);
    }

    public function test_recent_content_does_not_hide_outdated_attendance_and_editing_an_old_lesson_does_not_make_it_recent(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $class->schedules()->get()->each->delete();
        $component->update(['workload_hours' => 100]);
        $this->travelTo(CarbonImmutable::parse('2026-03-15'));
        $attendance = DiaryAttendanceRecord::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-03-01', 'lesson_count' => 1]);
        DiaryContent::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-03-14', 'content' => 'Conteúdo recente.']);
        $attendance->update(['notes' => 'Registro antigo editado hoje.']);
        $response = $this->actingAs($teacher)->get(route('teacher-diaries.index'))->assertOk();
        $pace = $response->viewData('diaries')->sole()['summary']['timeliness'];
        $this->assertTrue($pace['content']['recent']);
        $this->assertFalse($pace['content']['is_delayed']);
        $this->assertFalse($pace['attendance']['recent']);
        $this->assertTrue($pace['attendance']['is_delayed']);
    }

    public function test_recent_entries_can_be_regular_without_an_hour_forecast_and_future_entries_do_not_extend_the_window(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $class->schedules()->get()->each->delete();
        $component->update(['workload_hours' => null, 'weekly_lessons' => null]);
        $this->travelTo(CarbonImmutable::parse('2026-03-15'));
        foreach (['2026-03-05', '2026-03-20'] as $date) {
            DiaryAttendanceRecord::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => $date, 'lesson_count' => 1]);
            DiaryContent::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => $date, 'content' => 'Conteúdo da aula.']);
        }
        $response = $this->actingAs($teacher)->get(route('teacher-diaries.index'))->assertOk()->assertSee('Regular');
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertNull($summary['planned']);
        $this->assertNull($summary['attendance']['percentage']);
        $this->assertSame('2026-03-05', $summary['timeliness']['content']['last_date']);
        $this->travelTo(CarbonImmutable::parse('2026-03-16'));
        $response = $this->get(route('teacher-diaries.index'))->assertOk()->assertSee('Sem previsão');
        $this->assertFalse($response->viewData('diaries')->sole()['summary']['timeliness']['content']['recent']);
    }

    public function test_end_of_school_year_requires_the_full_forecast_even_with_a_recent_lesson(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $class->schedules()->get()->each->delete();
        $component->update(['workload_hours' => 100]);
        $period->update(['ends_at' => '2026-12-18']);
        $this->travelTo(CarbonImmutable::parse('2026-12-17'));
        DiaryAttendanceRecord::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-12-17', 'lesson_count' => 1]);
        DiaryContent::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-12-17', 'content' => 'Aula recente.']);
        $response = $this->actingAs($teacher)->get(route('teacher-diaries.index'))->assertOk()->assertSee('Regular');
        $this->assertSame(0, $response->viewData('diaries')->sole()['summary']['timeliness']['urgency']);
        $this->travelTo(CarbonImmutable::parse('2026-12-19'));
        $response = $this->get(route('teacher-diaries.index'))->assertOk()->assertSee('Atraso crítico nos lançamentos');
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame($summary['planned'], $summary['timeliness']['expected_today']);
        $this->assertSame(100, $summary['timeliness']['urgency']);
        $this->assertFalse($summary['timeliness']['content']['recent']);
    }

    public function test_future_entries_do_not_hide_today_delay_and_calendar_days_drive_matrix_estimate(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $class->schedules()->get()->each->delete();
        $component->update(['workload_hours' => 5]);
        $year->days()->create(['date' => '2026-04-09', 'type' => CalendarDay::TYPE_SCHOOL_DAY, 'counts_as_school_day' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-03-15'));
        DiaryAttendanceRecord::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-04-09', 'lesson_count' => 6]);
        DiaryContent::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-04-09', 'content' => 'Conteúdo futuro.']);
        $response = $this->actingAs($teacher)->get(route('teacher-diaries.index'))->assertOk();
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame(0.0, $summary['attendance']['percentage']);
        $this->assertSame(6, $summary['future']['attendance_lessons']);
        $this->assertSame(1, $summary['future']['content_dates']);
        $this->assertSame(3, $summary['timeliness']['expected_today']);
        $this->assertSame(3, $summary['timeliness']['attendance']['missing']);
        $this->assertGreaterThan(0, $summary['timeliness']['urgency']);
    }

    public function test_diary_list_handles_only_attendance_or_only_contents_in_a_period(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $record = DiaryAttendanceRecord::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-03-11', 'lesson_count' => 1]);
        $response = $this->actingAs($teacher)->get(route('teacher-diaries.index'))->assertOk()->assertSee('Inconsistências: 1');
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame(1, $summary['issues']['attendance_without_content']);
        $this->assertSame(0, $summary['content']['registered']);
        $record->delete();
        DiaryContent::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-03-11', 'content' => 'Conteúdo sem frequência ainda.']);
        $response = $this->get(route('teacher-diaries.index'))->assertOk()->assertSee('Inconsistências: 1');
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame(1, $summary['issues']['content_without_attendance']);
        $this->assertSame(0, $summary['attendance']['registered']);
        $this->assertSame(1, $summary['content']['registered']);
    }

    public function test_diary_list_uses_matrix_without_schedule_and_does_not_invent_unknown_percentages(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $class->schedules()->get()->each->delete();
        $component->update(['workload_hours' => 40]);
        DiaryAttendanceRecord::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-03-11', 'lesson_count' => 2]);
        DiaryContent::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-03-11', 'content' => 'Conteúdo registrado.']);
        $response = $this->actingAs($teacher)->get(route('teacher-diaries.index'))->assertOk()->assertSee('Previsão estimada pela carga horária da matriz')->assertSee('4,2%');
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame(48, $summary['planned']); // 40 horas de 60 minutos / aulas de 50 minutos.
        $this->assertSame(2, $summary['content']['registered']);
        $component->update(['workload_hours' => null, 'weekly_lessons' => null]);
        $response = $this->get(route('teacher-diaries.index'))->assertOk()->assertSee('Previsão de aulas não definida');
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertNull($summary['planned']);
        $this->assertNull($summary['attendance']['percentage']);
        $this->assertSame(2, $summary['attendance']['registered']);
        $this->assertStringContainsString('previsão indisponível', $response->getContent());
    }

    public function test_partial_schedule_does_not_reduce_the_yearly_matrix_forecast(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-13'));
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $component->update(['weekly_lessons' => 6, 'workload_hours' => null]);
        $period->update(['ends_at' => '2026-12-18']);
        $schedule = $class->schedules()->firstOrFail();
        $schedule->update(['starts_at' => '2026-08-03']);
        $template = $schedule->slots()->firstOrFail();
        foreach (range(1, 5) as $index) {
            $copy = $template->replicate();
            $copy->starts_at = sprintf('%02d:00', 9 + $index);
            $copy->ends_at = sprintf('%02d:50', 9 + $index);
            $copy->save();
        }
        foreach (['2026-08-05', '2026-11-04'] as $date) {
            $year->days()->create(['date' => $date, 'type' => CalendarDay::TYPE_SCHOOL_DAY, 'counts_as_school_day' => true]);
        }
        foreach (range(0, 76) as $index) {
            $date = Carbon::parse('2026-02-02')->addWeekdays($index)->toDateString();
            DiaryAttendanceRecord::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => $date, 'lesson_count' => 2]);
            DiaryContent::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => $date, 'content' => 'Conteúdo registrado.']);
        }
        $response = $this->actingAs($teacher)->get(route('teacher-diaries.index'))->assertOk()->assertSee('Previsão anual pela matriz');
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame('matrix_partial_schedule', $summary['source']);
        $this->assertSame(240, $summary['planned']);
        $this->assertSame(154, $summary['attendance']['registered']);
        $this->assertSame(64.2, $summary['attendance']['percentage']);
        $previous = $class->schedules()->create(['name' => 'Horário anterior', 'starts_at' => '2026-01-20', 'ends_at' => '2026-08-02']);
        foreach ($schedule->slots()->get() as $slot) {
            $copy = $slot->replicate();
            $copy->school_class_schedule_id = $previous->id;
            $copy->save();
        }
        $response = $this->get(route('teacher-diaries.index'))->assertOk();
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame('schedule', $summary['source']);
        $this->assertSame(18, $summary['planned']);
    }

    public function test_incomplete_weekly_grid_uses_the_matrix_and_unknown_matrix_does_not_present_a_partial_annual_total(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $response = $this->actingAs($teacher)->get(route('teacher-diaries.index'))->assertOk();
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame('matrix_partial_schedule', $summary['source']);
        $this->assertSame(192, $summary['planned']);
        $component->update(['weekly_lessons' => null, 'workload_hours' => null]);
        $class->schedules()->firstOrFail()->update(['starts_at' => '2026-08-03']);
        $response = $this->get(route('teacher-diaries.index'))->assertOk()->assertSee('Previsão anual indisponível');
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame('partial_schedule', $summary['source']);
        $this->assertNull($summary['planned']);
        $this->assertNull($summary['attendance']['percentage']);
    }

    public function test_future_lesson_counts_are_separate_until_the_lesson_date_without_modifying_records(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-15'));
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $class->schedules()->get()->each->delete();
        $component->update(['workload_hours' => 40]);
        foreach ([['2026-03-11', 2], ['2026-04-09', 4]] as [$date, $count]) {
            DiaryAttendanceRecord::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => $date, 'lesson_count' => $count]);
        }
        DiaryContent::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-03-11', 'content' => 'Conteúdo da aula.']);
        $response = $this->actingAs($teacher)->get(route('teacher-diaries.index'))->assertOk()->assertSee('Lançamentos futuros');
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame(2, $summary['attendance']['registered']);
        $this->assertSame(4.2, $summary['attendance']['percentage']);
        $this->assertSame(4, $summary['future']['attendance_lessons']);
        $this->assertSame(0, $summary['issues']['attendance_without_content']);
        $this->travelTo(CarbonImmutable::parse('2026-04-09'));
        $response = $this->get(route('teacher-diaries.index'))->assertOk();
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame(6, $summary['attendance']['registered']);
        $this->assertSame(0, $summary['future']['attendance_lessons']);
        $this->assertSame(1, $summary['issues']['attendance_without_content']);
        $this->assertDatabaseCount('diary_attendance_records', 2);
    }

    public function test_diary_list_keeps_actual_counts_above_forecast_without_overflowing_progress_bars(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $component->update(['weekly_lessons' => 1]);
        DiaryAttendanceRecord::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-03-12', 'lesson_count' => 3]);
        DiaryContent::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $period->id, 'class_date' => '2026-03-12', 'content' => 'Aulas fora do horário atual.']);
        $response = $this->actingAs($teacher)->get(route('teacher-diaries.index'))->assertOk()->assertSee('300,0%')->assertSee('Acima do previsto');
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame(1, $summary['planned']);
        $this->assertSame(3, $summary['attendance']['registered']);
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent());
        foreach ($document->getElementsByTagName('progress') as $progress) {
            $this->assertSame('100', $progress->getAttribute('value'));
            $this->assertStringContainsString('300,0%', $progress->getAttribute('aria-valuetext'));
        }
    }

    public function test_diary_list_restricts_component_periods_and_counts_only_due_grades_with_origin_credit(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-29'));
        [$teacher, $year, $class, $component, $first, $enrollment] = $this->diaryScenario();
        $component->update(['weekly_lessons' => 1]);
        $second = $year->periods()->create(['name' => '2º Bimestre', 'starts_at' => '2026-04-11', 'ends_at' => '2026-06-30', 'position' => 2]);
        $future = $year->periods()->create(['name' => 'Último período', 'starts_at' => '2026-11-01', 'ends_at' => '2026-12-18', 'position' => 3]);
        $component->update(['starts_period_id' => $second->id]);
        $year->days()->create(['date' => '2026-05-13', 'type' => CalendarDay::TYPE_SCHOOL_DAY, 'counts_as_school_day' => true]);
        $rule = SchoolAssessmentRule::query()->where('academic_period_id', $second->id)->orderBy('position')->firstOrFail();
        $assessment = DiaryAssessment::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $second->id, 'school_assessment_rule_id' => $rule->id, 'title' => 'Avaliação encerrada']);
        $futureRule = SchoolAssessmentRule::query()->where('academic_period_id', $future->id)->orderBy('position')->firstOrFail();
        DiaryAssessment::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $future->id, 'school_assessment_rule_id' => $futureRule->id, 'title' => 'Avaliação futura']);
        DiaryAttendanceRecord::query()->create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id, 'academic_period_id' => $first->id, 'class_date' => '2026-03-11', 'lesson_count' => 10]);
        $response = $this->actingAs($teacher)->get(route('teacher-diaries.index'))->assertOk();
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame(1, $summary['planned']);
        $this->assertSame(0, $summary['attendance']['registered']);
        $this->assertSame(1, $summary['issues']['missing_grades']);
        $enrollment->periodConvalidations()->create(['academic_period_id' => $second->id, 'curriculum_component_id' => $component->id, 'score' => 0, 'source_school' => 'Escola de origem']);
        $response = $this->get(route('teacher-diaries.index'))->assertOk();
        $summary = $response->viewData('diaries')->sole()['summary'];
        $this->assertSame(0, $summary['issue_count']);
        $this->assertSame(0, $assessment->results()->count());
        $this->assertSame([$second->id, $future->id], $summary['periods']->pluck('period.id')->all());
    }

    public function test_only_administrator_lists_diaries_from_closed_classes(): void
    {
        [$teacher, $year, $class, $component] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'manager-closed-class@ctjj.org');
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR, $year->school_id, 'admin-closed-class@ctjj.org');
        $year->update(['closed_at' => '2026-12-31 18:00:00']);

        $this->actingAs($teacher)->get(route('teacher-diaries.index'))
            ->assertOk()->assertDontSee($class->name);
        $this->actingAs($teacher)->getJson(route('document-issuance.targets', ['type' => 'teacher-diary']))
            ->assertOk()->assertJsonCount(0, 'targets');
        $this->actingAs($manager)->get(route('teacher-diaries.index'))
            ->assertOk()->assertDontSee($class->name);
        $this->actingAs($manager)->getJson(route('document-issuance.targets', ['type' => 'teacher-diary']))
            ->assertOk()->assertJsonCount(0, 'targets');
        $this->actingAs($administrator)->get(route('teacher-diaries.index', [
            'academic_year' => $year->id,
            'period' => $year->periods->first()->id,
        ]))->assertOk()->assertSee($class->name)->assertSee($component->name);
        $this->actingAs($administrator)->getJson(route('document-issuance.targets', ['type' => 'teacher-diary']))
            ->assertOk()->assertJsonCount(1, 'targets');
    }

    public function test_administrator_can_filter_all_school_years_and_see_inactive_diaries(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR, $year->school_id, 'admin-all-years@ctjj.org');
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'manager-all-years@ctjj.org');
        $year->school->update(['active' => false]);
        $year->update(['active' => false, 'approved_at' => null, 'reference_year' => 2022]);
        $class->update(['active' => false]);
        SchoolClassComponent::query()->where('school_class_id', $class->id)->update(['active' => false]);
        $other = School::query()->create(['name' => 'Outra escola arquivada', 'active' => false]);
        $otherYear = $other->academicYears()->create(['name' => 'Ano antigo', 'reference_year' => 2021, 'starts_at' => '2021-01-01', 'ends_at' => '2021-12-31', 'active' => false]);
        $this->actingAs($admin)->get(route('teacher-diaries.index'))
            ->assertOk()->assertSee($other->name)
            ->assertViewHas('years', fn ($years) => $years->contains('id', $year->id) && $years->contains('id', $otherYear->id));
        $this->get(route('teacher-diaries.index', ['year' => 2022, 'academic_year' => $year->id]))
            ->assertOk()->assertViewHas('years', fn ($years) => $years->count() === 1 && $years->first()->id === $year->id)
            ->assertSee($class->name)->assertSee($component->name)
            ->assertViewHas('stats', fn ($stats) => $stats['total'] > 0);
        $this->actingAs($manager)->get(route('teacher-diaries.index', ['academic_year' => $otherYear->id]))
            ->assertOk()->assertViewHas('years', fn ($years) => $years->isEmpty())->assertDontSee($other->name);
    }

    public function test_management_diary_index_is_grouped_by_class_with_filters(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-painel-diarios@ctjj.org');

        $this->actingAs($manager)
            ->get(route('teacher-diaries.index', [
                'academic_year' => $year->id,
                'period' => $period->id,
                'class' => $class->id,
                'component' => $component->id,
                'teacher' => $teacher->person_id,
                'status' => 'waiting',
            ]))
            ->assertOk()
            ->assertSee('Acompanhamento')
            ->assertSee($class->name)
            ->assertSee($component->name)
            ->assertSee('Aguardando');
    }

    public function test_component_filter_groups_identical_names_and_matches_all_corresponding_diaries(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'manager-filter@ctjj.org');
        $otherCourse = $component->course->replicate();
        $otherCourse->name = 'Outra matriz';
        $otherCourse->save();
        $otherComponent = $component->replicate();
        $otherComponent->academic_course_id = $otherCourse->id;
        $otherComponent->save();
        $otherClass = $class->replicate();
        $otherClass->name = 'Outra turma';
        $otherClass->save();
        $otherClass->courses()->attach($otherCourse);
        SchoolClassComponent::create(['school_class_id' => $otherClass->id, 'curriculum_component_id' => $otherComponent->id, 'teacher_person_id' => $teacher->person_id, 'active' => true]);
        foreach ([$component->id, $otherComponent->id] as $id) {
            $this->actingAs($manager)->get(route('teacher-diaries.index', ['academic_year' => $year->id, 'period' => $period->id, 'component' => $id]))
                ->assertOk()->assertViewHas('componentOptions', fn ($options) => $options->count() === 1)
                ->assertViewHas('groupedClasses', fn ($classes) => $classes->count() === 2);
        }
    }

    public function test_component_with_short_duration_rejects_launches_outside_its_periods(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $secondPeriod = AcademicPeriod::query()->create([
            'academic_year_id' => $year->id,
            'name' => '2º Bimestre',
            'starts_at' => '2026-04-13',
            'ends_at' => '2026-07-08',
            'position' => 2,
        ]);
        $component->update([
            'starts_period_id' => $period->id,
            'ends_period_id' => $period->id,
        ]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-componente-curto@ctjj.org');

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 1,
                'weights' => [1],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
            ]);
        $assessment = DiaryAssessment::query()->firstOrFail();

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.grades.update', [$class, $component]), [
                'academic_period_id' => $secondPeriod->id,
                'scores' => [$assessment->id => [$enrollment->id => 8]],
            ])
            ->assertSessionHasErrors('academic_period_id');
    }

    public function test_management_can_send_diary_alert_to_teacher(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-alerta-diario@ctjj.org');

        $this->actingAs($manager)
            ->post(route('teacher-diaries.alerts.store', [$class, $component]), [
                'academic_period_id' => $period->id,
                'message' => 'Confira os lançamentos de frequência desta semana.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('diary_alerts', [
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id,
            'to_person_id' => $teacher->person_id,
            'message' => 'Confira os lançamentos de frequência desta semana.',
        ]);
        $alert = DiaryAlert::query()->firstOrFail();

        $this->actingAs($teacher)->get(route('profile.edit'))->assertOk()
            ->assertSee('id="diary-alert-', false)
            ->assertSee('Abrir diário')
            ->assertSee('Já visto')
            ->assertSee(route('teacher-diaries.alerts.dismiss', $alert))
            ->assertSee($manager->person->full_name)
            ->assertSee('Confira os lançamentos de frequência desta semana.');
        $this->actingAs($manager)->get(route('profile.edit'))->assertOk()
            ->assertDontSee('id="diary-alert-', false);

        $this->actingAs($teacher)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Alerta da gestão em Matemática')
            ->assertSee('Confira os lançamentos de frequência desta semana.');

        $this->actingAs($teacher)
            ->get(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]))
            ->assertOk()
            ->assertSee('Confira os lançamentos de frequência desta semana.')
            ->assertSee('Já visto');

        $this->actingAs($manager)
            ->get(route('teacher-diaries.index', ['academic_year' => $year->id, 'period' => $period->id]))
            ->assertOk()
            ->assertSee('Gerenciar alertas')
            ->assertDontSee('Confira os lançamentos de frequência desta semana.');
        Livewire::test(DiaryAlertManager::class)
            ->call('open', $class->id, $component->id, $period->id)
            ->assertSee('Confira os lançamentos de frequência desta semana.')->assertSee('Não visto');

        $this->actingAs($teacher)
            ->patch(route('teacher-diaries.alerts.dismiss', $alert))
            ->assertRedirect()
            ->assertSessionHas('status', 'Alerta marcado como já visto.');

        $this->assertNotNull($alert->fresh()->dismissed_at);

        $this->actingAs($teacher)
            ->get(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]))
            ->assertOk()
            ->assertDontSee('Confira os lançamentos de frequência desta semana.');

        $this->actingAs($teacher)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Alerta da gestão em Matemática');

        $this->actingAs($teacher)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertDontSee('id="diary-alert-', false);
        $this->delete(route('teacher-diaries.alerts.destroy', $alert))->assertForbidden();

        $this->actingAs($manager)
            ->get(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]))
            ->assertOk()
            ->assertSee('Gerenciar alertas')
            ->assertDontSee('Confira os lançamentos de frequência desta semana.');
        $this->get(route('teacher-diaries.index', ['academic_year' => $year->id, 'period' => $period->id]))
            ->assertOk()
            ->assertSee('Gerenciar alertas')
            ->assertDontSee('Confira os lançamentos de frequência desta semana.');
        Livewire::test(DiaryAlertManager::class)
            ->call('open', $class->id, $component->id, $period->id)
            ->assertSee('Confira os lançamentos de frequência desta semana.')->assertSee('Já visto');

        $otherSchool = School::query()->create($this->officialSchoolData(['name' => 'Escola sem acesso ao alerta']));
        $otherManager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $otherSchool->id, 'outra-gestao-alerta@ctjj.org');
        $this->actingAs($otherManager)->delete(route('teacher-diaries.alerts.destroy', $alert))->assertForbidden();

        $this->actingAs($manager)->delete(route('teacher-diaries.alerts.destroy', $alert))->assertRedirect();
        $this->assertDatabaseMissing('diary_alerts', ['id' => $alert->id]);
        $this->get(route('teacher-diaries.index', ['academic_year' => $year->id, 'period' => $period->id]))
            ->assertOk()
            ->assertDontSee('Confira os lançamentos de frequência desta semana.');
    }

    public function test_period_cannot_be_configured_without_an_assessment(): void
    {
        [, $year, , , $period] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-avaliacao-obrigatoria@ctjj.org');

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 0,
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
            ])
            ->assertSessionHasErrors('assessment_count');

        $this->assertDatabaseHas('school_assessment_rules', [
            'academic_period_id' => $period->id,
            'position' => 1,
            'weight' => 10,
        ]);
    }

    public function test_student_can_view_own_diary_entries_without_editing_them(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $student = User::query()->where('person_id', $enrollment->person_id)->firstOrFail();

        $this->actingAs($student)
            ->get(route('student-diaries.index'))
            ->assertOk()
            ->assertSee('Matemática');

        $this->actingAs($student)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Meu diário')
            ->assertSee('Minha vida escolar');

        $this->actingAs($student)
            ->get(route('student-diaries.show', [$enrollment, $component]))
            ->assertOk()
            ->assertSee('Conceitos lançados')
            ->assertDontSee('Notas lançadas');
    }

    public function test_diary_lists_students_enrolled_in_the_class_without_a_direct_course_link(): void
    {
        [$teacher, , $class, $component, $period, $enrollment] = $this->diaryScenario();
        $studentName = $enrollment->student->full_name;

        $enrollment->courses()->detach();

        $this->actingAs($teacher)
            ->get(route('teacher-diaries.show', [
                'schoolClass' => $class,
                'component' => $component,
                'period' => $period->id,
            ]))
            ->assertOk()
            ->assertSee($studentName);

        $student = User::query()->where('person_id', $enrollment->person_id)->firstOrFail();

        $this->actingAs($student)
            ->get(route('student-diaries.index'))
            ->assertOk()
            ->assertSee($component->name);

        $this->actingAs($student)
            ->get(route('student-diaries.show', [$enrollment, $component]))
            ->assertOk();
    }

    public function test_report_card_respects_student_concept_view_and_manager_pdf(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-boletim@ctjj.org');
        $student = User::query()->where('person_id', $enrollment->person_id)->firstOrFail();

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 1,
                'weights' => [1],
                'assessment_names' => ['Avaliação 1'],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
            ]);

        $assessment = DiaryAssessment::query()->firstOrFail();

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.grades.update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scores' => [$assessment->id => [$enrollment->id => 8.5]],
            ])
            ->assertRedirect();

        $this->actingAs($student)
            ->get(route('enrollments.report-card.show', $enrollment))
            ->assertOk()
            ->assertSee('Boletim escolar')
            ->assertSee('Média final')
            ->assertSee('Conceito não definido')
            ->assertDontSee('8,5');

        $this->actingAs($manager)
            ->get(route('enrollments.report-card.show', ['enrollment' => $enrollment, 'notas' => 'numeros']))
            ->assertOk()
            ->assertSee('8,5');

        $this->actingAs($manager)
            ->get(route('enrollments.report-card.pdf', $enrollment))
            ->assertOk();
    }

    #[DataProvider('studentScoreViews')]
    public function test_student_only_sees_concepts_including_origin_grades_with_behavior_as_numeric_exception(string $conceptState, ?string $requestedView): void
    {
        [, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $student = User::query()->where('person_id', $enrollment->person_id)->firstOrFail();
        $assessment = DiaryAssessment::query()->create([
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id,
            'title' => 'Avaliação protegida',
            'assessment_date' => '2026-03-10',
        ]);
        $assessment->results()->create(['student_enrollment_id' => $enrollment->id, 'score' => 8.3]);
        $enrollment->periodConvalidations()->create([
            'academic_period_id' => $period->id,
            'curriculum_component_id' => $component->id,
            'score' => 7.4,
            'source_school' => 'Escola de origem',
            'convalidated_at' => '2026-03-01',
        ]);
        StudentBehaviorGrade::query()->create([
            'academic_period_id' => $period->id,
            'student_enrollment_id' => $enrollment->id,
            'score' => 9.6,
        ]);

        if ($conceptState === 'available') {
            $year->school->concepts()->createMany([
                ['name' => 'Bom', 'abbreviation' => 'BOM', 'minimum_score' => 8, 'maximum_score' => 9,
                    'effective_from' => '2025-01-01'],
                ['name' => 'Suficiente', 'abbreviation' => 'SUF', 'minimum_score' => 7, 'maximum_score' => 8,
                    'effective_from' => '2025-01-01'],
            ]);
        } elseif ($conceptState === 'unmapped') {
            $year->school->concepts()->create([
                'name' => 'Ótimo', 'abbreviation' => 'OT', 'minimum_score' => 9, 'maximum_score' => 10,
                'effective_from' => '2025-01-01',
            ]);
        }

        $query = $requestedView === null ? [] : ['notas' => $requestedView];
        foreach ([
            'report' => route('enrollments.report-card.show', ['enrollment' => $enrollment] + $query),
            'map' => route('people.student-map.show', ['person' => $enrollment->person_id] + $query),
            'diary' => route('student-diaries.show', ['enrollment' => $enrollment, 'component' => $component] + $query),
        ] as $page => $url) {
            $response = $this->actingAs($student)->get($url)->assertOk()
                ->assertDontSee('8,3')->assertDontSee('8.3')
                ->assertDontSee('7,4')->assertDontSee('7.4')
                ->assertSee('Comportamento')->assertSee('9,6')
                ->assertDontSee('sge-score-view-switch', false);

            if ($conceptState === 'available') {
                $response->assertSee('BOM');
                if ($page !== 'diary') {
                    $response->assertSee('SUF');
                }
            } else {
                $response->assertSee('Conceito não definido');
            }
        }

        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-conceitos@ctjj.org');
        foreach ([
            route('enrollments.report-card.show', ['enrollment' => $enrollment, 'notas' => 'numeros']),
            route('people.student-map.show', ['person' => $enrollment->person_id, 'notas' => 'numeros']),
        ] as $url) {
            $this->actingAs($manager)->get($url)->assertOk()->assertSee('8,3')->assertSee('7,4')->assertSee('9,6');
        }
    }

    public static function studentScoreViews(): array
    {
        $cases = [];
        foreach (['available', 'missing', 'unmapped'] as $conceptState) {
            foreach ([null, 'numeros', 'conceitos'] as $requestedView) {
                $cases[$conceptState.'-'.($requestedView ?? 'default')] = [$conceptState, $requestedView];
            }
        }

        return $cases;
    }

    public function test_student_cannot_access_management_grade_documents_even_by_direct_url(): void
    {
        [, , $class, $component, , $enrollment] = $this->diaryScenario();
        $student = User::query()->where('person_id', $enrollment->person_id)->firstOrFail();
        foreach (['enrollments.report-card.pdf', 'enrollments.individual-record.pdf', 'enrollments.progress.pdf'] as $route) {
            $this->actingAs($student)->get(route($route, ['enrollment' => $enrollment, 'notas' => 'numeros']))->assertForbidden();
        }
        $this->get(route('teacher-diaries.pdf', [$class, $component, 'notas' => 'numeros']))->assertForbidden();
        $this->assertDatabaseCount('issued_documents', 0);
    }

    public function test_management_can_emit_class_report_cards_and_grade_mirror_as_pdf(): void
    {
        [, $year, $class] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-documentos-turma@ctjj.org');

        $this->actingAs($manager)
            ->get(route('classes.report-cards.pdf', [
                'class' => $class,
                'notas' => 'numeros',
            ]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($manager)
            ->get(route('classes.grade-mirror.pdf', [
                'class' => $class,
                'notas' => 'numeros',
            ]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->assertDatabaseHas('issued_documents', [
            'type' => 'class-report-cards',
            'school_id' => $year->school_id,
            'issued_by_user_id' => $manager->id,
        ]);
        $this->assertDatabaseHas('issued_documents', [
            'type' => 'class-grade-mirror',
            'school_id' => $year->school_id,
            'issued_by_user_id' => $manager->id,
        ]);
    }

    public function test_grade_mirror_prints_one_letterhead_and_keeps_rows_clear_of_the_footer_on_each_page(): void
    {
        [, $year, $class, $component, $period] = $this->diaryScenario();
        $periods = collect([$period, (clone $period)->forceFill(['id' => $period->id + 1, 'name' => '2º Bimestre'])]);
        $components = collect(range(1, 17))->map(fn (int $id) => [
            'id' => $id, 'name' => 'Disciplina '.$id, 'formation' => 'Formação geral básica',
            'area' => $id === 1 ? 'Matemática e suas Tecnologias' : 'Linguagens e suas Tecnologias',
            'component' => (clone $component)->forceFill(['id' => $id])->setRelation('area', null),
        ]);
        $periodReports = $periods->map(fn ($item) => ['period' => $item, 'components' => $components]);
        $reports = collect(range(1, 24))->map(fn (int $number) => [
            'student' => new Person(['full_name' => 'Estudante '.$number]), 'periodReports' => $periodReports,
        ]);
        $issued = (new IssuedDocument(['verification_code' => 'BEABA-TEST-ABCD-1234', 'issued_at' => now()]))
            ->setRelation('issuedBy', null);
        $issued->payload = ['authorization_renewal_notices' => ['Autorização em renovação.']];
        $pdf = Pdf::loadView('reports.class-grade-mirror', [
            'academicYear' => $year, 'schoolClass' => $class, 'periods' => $periods, 'reports' => $reports,
            'components' => $components, 'letterhead' => PdfLetterhead::forClass($class),
            'issuedDocument' => $issued, 'scoreView' => 'numeros',
            'verificationUrl' => route('documents.verify', $issued->verification_code),
        ])->setPaper('a4', 'landscape');

        $headers = $footers = $bottoms = [];
        $rows = $notices = 0;
        $pdf->getDomPDF()->setCallbacks([['event' => 'end_frame', 'f' => static function ($frame, $canvas) use (&$headers, &$footers, &$bottoms, &$rows, &$notices): void {
            $node = $frame->get_node();
            if (! $node instanceof \DOMElement) {
                return;
            }
            $page = $canvas->get_page_number();
            $box = $frame->get_border_box();
            if ($node->tagName === 'header') {
                $headers[$page][] = $box['y'];
            }
            if ($node->tagName === 'footer') {
                $footers[$page][] = $box['y'];
            }
            if ($node->tagName === 'p' && str_contains($node->textContent, 'Autorização em renovação.')) {
                $notices++;
            }
            $class = $node->getAttribute('class');
            if ($class === 'student-name') {
                $rows++;
            }
            if (in_array($class, ['mirror-table', 'student-name', 'mirror-notes'], true)) {
                $bottoms[$page] = max($bottoms[$page] ?? 0, $box['y'] + $box['h']);
            }
        }]]);
        $pdf->render();
        $pages = $pdf->getDomPDF()->getCanvas()->get_page_count();
        $this->assertGreaterThan(4, $pages);
        $this->assertSame(4, $notices);
        $this->assertSame(4 * $reports->count(), $rows);
        foreach (range(1, $pages) as $page) {
            $this->assertCount(1, $headers[$page] ?? []);
            $this->assertCount(1, $footers[$page] ?? []);
            $this->assertArrayHasKey($page, $bottoms);
            $this->assertGreaterThan($bottoms[$page] + 5, $footers[$page][0], 'Rodapé sobreposto na página '.$page);
        }
    }

    public function test_individual_and_class_report_cards_use_director_and_secretary_signatures(): void
    {
        [, $year, , , , $enrollment] = $this->diaryScenario();
        $names = [
            PersonSchoolRole::POSITION_DIRECTOR => 'Helena Albuquerque',
            PersonSchoolRole::POSITION_SECRETARY => 'Beatriz Ferreira',
            PersonSchoolRole::POSITION_COORDINATOR => 'Carolina Ribeiro',
        ];
        foreach ($names as $position => $name) {
            $person = Person::query()->create(['full_name' => $name, 'active' => true]);
            $person->schoolRoles()->create([
                'school_id' => $year->school_id,
                'role' => PersonSchoolRole::ROLE_MANAGER,
                'position' => $position,
                'active' => true,
            ]);
        }

        $report = app(StudentReportCardBuilder::class)->build($enrollment);
        $document = new IssuedDocument(['issued_at' => now(), 'verification_code' => 'TESTE']);
        $document->setRelation('issuedBy', null);
        $data = [
            'scoreView' => 'numeros',
            'issuedDocument' => $document,
            'verificationUrl' => route('documents.verify', 'TESTE'),
            'letterhead' => PdfLetterhead::make($year->school),
        ];

        foreach ([
            ['reports.student-report-card', ['report' => $report]],
            ['reports.class-report-cards', ['reports' => collect([$report])]],
        ] as [$template, $reportData]) {
            $html = View::make($template, $data + $reportData)->render();

            $this->assertMatchesRegularExpression('/<td colspan="6"><strong>Estudante:<\/strong>[^<]+<\/td>/u', $html);
            $this->assertStringContainsString('<strong>Nascimento:</strong>', $html);
            $this->assertStringContainsString('Helena Albuquerque', $html);
            $this->assertStringContainsString('Beatriz Ferreira', $html);
            $this->assertStringContainsString('Direção escolar', $html);
            $this->assertStringContainsString('Secretaria escolar', $html);
            $this->assertStringNotContainsString('Carolina Ribeiro', $html);
            $this->assertStringNotContainsString('Coordenação escolar', $html);
        }
    }

    public function test_report_cards_show_enrollment_date_and_only_components_in_partial_progression(): void
    {
        $this->travelTo(now()->parse('2026-12-18 12:00'));
        [, $year, , $math, $period, $enrollment] = $this->diaryScenario();
        $year->update(['passing_points' => 6]);
        $year->school->update(['dependency_component_limit' => 2]);
        foreach (['Matemática' => 5, 'História' => 4, 'Geografia' => 8] as $name => $score) {
            $component = $name === $math->name ? $math : $math->course->components()->create([
                'name' => $name, 'weekly_lessons' => 2, 'active' => true,
            ]);
            $enrollment->periodConvalidations()->create([
                'academic_period_id' => $period->id, 'curriculum_component_id' => $component->id,
                'score' => $score, 'attendance_lessons' => 20, 'attendance_absences' => 1,
            ]);
        }
        $report = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $calculator = app(StudentFinalResultCalculator::class);
        $this->assertSame(['label' => null, 'dependencies' => []], $calculator->reportCardOutcome($report, '2026-11-30'));
        $this->assertSame(['label' => 'Aprovado com progressão parcial', 'dependencies' => ['História', 'Matemática']],
            $calculator->reportCardOutcome($report, '2026-12-18'));

        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'progressao@ctjj.org');
        $this->actingAs($manager)->get(route('enrollments.report-card.show', $enrollment))->assertOk()
            ->assertSee('Data da matrícula: 01/02/2026')->assertSee('Aprovado com progressão parcial')
            ->assertSee('Componentes em progressão parcial: História, Matemática');
        $document = new IssuedDocument(['issued_at' => now(), 'verification_code' => 'TESTE']);
        $document->setRelation('issuedBy', null);
        $data = ['scoreView' => 'numeros', 'issuedDocument' => $document,
            'verificationUrl' => route('documents.verify', 'TESTE'), 'letterhead' => PdfLetterhead::make($year->school)];
        foreach ([
            'reports.student-report-card' => ['report' => $report],
            'reports.class-report-cards' => ['reports' => collect([$report])],
        ] as $view => $payload) {
            $html = View::make($view, $data + $payload)->render();
            $this->assertStringContainsString('Data da matrícula:</strong> 01/02/2026', $html);
            $this->assertStringContainsString('Aprovado com progressão parcial', $html);
            $this->assertStringContainsString('Componentes em progressão parcial', $html);
            $this->assertStringContainsString('>História, Matemática</td>', $html);
            $this->assertStringNotContainsString('Motivo da reprovação', $html);
            $pdf = Pdf::loadHTML($html)->setPaper('a4', 'portrait');
            $pdf->render();
            $this->assertSame(1, $pdf->getDomPDF()->getCanvas()->get_page_count());
        }
        $report['annualAttendance']['percentage'] = 40;
        $this->assertSame(['label' => 'Reprovado por frequência insuficiente', 'dependencies' => []],
            $calculator->reportCardOutcome($report, '2026-12-18'));
    }

    public function test_confirmed_year_criteria_recalculate_saved_results_without_reopening_the_year(): void
    {
        [, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $course = $class->courses()->firstOrFail();
        foreach ([2, 3, 4] as $number) {
            $year->periods()->create([
                'name' => "{$number}º Bimestre", 'position' => $number,
                'starts_at' => '2026-04-11', 'ends_at' => '2026-12-18',
            ]);
        }
        $components = collect([$component]);
        foreach (['História', 'Língua Inglesa'] as $name) {
            $components->push($course->components()->create(['name' => $name, 'workload_hours' => 80, 'active' => true]));
        }
        $scores = [[5, 5, 5, 6], [5.5, 5.5, 5.5, 6], [5, 6, 6, 6]];
        foreach ($components as $index => $item) {
            foreach ($year->periods()->orderBy('position')->get() as $position => $evaluationPeriod) {
                $enrollment->periodConvalidations()->create([
                    'academic_period_id' => $evaluationPeriod->id, 'curriculum_component_id' => $item->id,
                    'score' => $scores[$index][$position], 'source_school' => 'Escola anterior',
                    'attendance_lessons' => 20, 'attendance_absences' => 1,
                ]);
            }
        }
        $year->update(['closed_at' => now(), 'passing_points' => 24]);
        $enrollment->update(['final_result_status' => StudentEnrollment::FINAL_RETAINED_POINTS, 'final_result_calculated_at' => now()]);
        $closedAt = $year->closed_at;
        $this->artisan('academic-years:correct-criteria', [
            'enrollment' => $enrollment->id, '--passing-points' => '22.5', '--dependency-limit' => '2',
        ])->assertSuccessful();
        $this->assertSame(24.0, (float) $year->fresh()->passing_points);

        $this->artisan('academic-years:correct-criteria', [
            'enrollment' => $enrollment->id, '--passing-points' => '22.5', '--dependency-limit' => '2', '--apply' => true,
        ])->assertSuccessful();
        $this->assertSame(22.5, (float) $year->fresh()->passing_points);
        $this->assertTrue($closedAt->equalTo($year->fresh()->closed_at));
        $this->assertSame(2, $year->school->fresh()->dependencyComponentLimitForDate($year->ends_at));
        $this->assertSame(StudentEnrollment::FINAL_DEPENDENCY, $enrollment->fresh()->final_result_status);
        $this->assertCount(1, $enrollment->fresh()->final_result_details['failed_components']);
        $this->assertSame(12, $enrollment->periodConvalidations()->count());
    }

    public function test_final_average_uses_school_year_target_before_the_result_window_in_all_reports(): void
    {
        [, $year, $class, $component, $first, $enrollment] = $this->diaryScenario();
        $year->update(['passing_points' => 28]);
        $year->school->update(['dependency_component_limit' => 0]);
        $this->travelTo(now()->parse('2026-11-20 12:00'));
        foreach ([1 => 7, 2 => 7, 3 => 6.5, 4 => 6.5] as $position => $score) {
            $period = $position === 1 ? $first : $year->periods()->create([
                'name' => $position.'º Bimestre', 'position' => $position,
                'starts_at' => '2026-04-11', 'ends_at' => $position === 4 ? '2026-12-18' : '2026-09-30',
            ]);
            $grade = $enrollment->periodConvalidations()->create([
                'academic_period_id' => $period->id, 'curriculum_component_id' => $component->id,
                'score' => $score, 'source_school' => 'Escola de origem',
                'attendance_lessons' => 20, 'attendance_absences' => 1,
            ]);
        }

        $build = fn () => app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $report = $build();
        $calculator = app(StudentFinalResultCalculator::class);
        $this->assertNull($calculator->reportCardLabel($report, '2026-11-20'));
        $this->assertSame('Aprovado', $calculator->reportCardLabel($report, '2026-12-03'));
        $summary = $report['annualComponents']->sole();
        $this->assertSame(27.0, $summary['points']);
        $overview = ComponentApprovalCriteria::forOverview($summary, $report['passingPoints'], '2026-11-20');
        $this->assertSame(7.0, $overview['final_average']);
        $this->assertSame(0, $overview['missing']);
        $progress = app(StudentProgressSummary::class)->fromReport($report)['components']->sole();
        $this->assertSame(7.0, $progress['final_average']);
        $this->assertSame(28.0, $progress['target']);
        $this->assertSame(0, $progress['missing_points']);

        $document = new IssuedDocument(['issued_at' => now(), 'verification_code' => 'TESTE']);
        $document->setRelation('issuedBy', null);
        $data = ['scoreView' => 'numeros', 'issuedDocument' => $document,
            'verificationUrl' => route('documents.verify', 'TESTE'), 'letterhead' => PdfLetterhead::make($year->school)];
        foreach (['reports.student-report-card' => ['report' => $report], 'reports.class-report-cards' => ['reports' => collect([$report])],
            'reports.student-individual-record' => ['report' => $report]] as $view => $payload) {
            $html = View::make($view, $data + $payload)->render();
            $this->assertStringContainsString('>MF</th>', $html);
            $this->assertStringContainsString('<strong>7,0</strong>', $html);
            if ($view !== 'reports.student-individual-record') {
                $this->assertStringNotContainsString('Resultado final', $html);
            }
        }

        $year->school->concepts()->create([
            'name' => 'Bom', 'abbreviation' => 'BOM', 'minimum_score' => 7, 'maximum_score' => 8,
            'minimum_inclusive' => true, 'maximum_inclusive' => false, 'sort_order' => 1, 'effective_from' => '2026-01-01',
        ]);
        $data['scoreView'] = 'conceitos';
        $report = $build();
        foreach (['reports.student-report-card' => ['report' => $report], 'reports.class-report-cards' => ['reports' => collect([$report])]] as $view => $payload) {
            $html = View::make($view, $data + $payload)->render();
            $this->assertStringContainsString('<strong>BOM</strong>', $html);
            $this->assertStringNotContainsString('<strong>7,0</strong>', $html);
        }
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'boletim-conceito@ctjj.org');
        $this->actingAs($manager)->get(route('enrollments.report-card.show', [$enrollment, 'notas' => 'conceitos']))
            ->assertOk()->assertSee('<strong>BOM</strong>', false)->assertDontSee('<strong>7,0</strong>', false);

        $grade->update(['score' => 6]);
        $report = $build();
        $this->assertSame(6.5, ComponentApprovalCriteria::finalAverage($report['annualComponents']->sole()));
        $this->assertSame(StudentEnrollment::FINAL_RETAINED_POINTS, $calculator->calculateFromReport($report)['status']);
        $grade->update(['score' => null]);
        foreach (['Avaliação 1', 'Avaliação 2', 'Avaliação 3'] as $index => $title) {
            $assessment = DiaryAssessment::query()->create([
                'school_class_id' => $class->id,
                'curriculum_component_id' => $component->id,
                'academic_period_id' => $period->id,
                'title' => $title,
            ]);
            if ($index < 2) {
                $assessment->results()->create(['student_enrollment_id' => $enrollment->id, 'score' => 8]);
            }
        }
        $report = $build();
        $this->assertNull(ComponentApprovalCriteria::finalAverage($report['annualComponents']->sole()));
        $this->assertSame('Em apuração', $calculator->reportCardLabel($report, '2026-12-03'));
        $pendingDetails = $calculator->reportCardPendingDetails($report, '2026-12-03');
        $this->assertSame([
            [
                'components' => ['Matemática'],
                'periods' => [[
                    'period' => '4º Bimestre',
                    'completed_assessments' => 2,
                    'total_assessments' => 3,
                ]],
            ],
        ], $pendingDetails['groups']);
        $this->assertFalse($pendingDetails['missing_attendance']);
        $this->assertFalse($pendingDetails['missing_dependency_limit']);

        $pendingDocument = new IssuedDocument([
            'issued_at' => now()->parse('2026-12-03 12:00'),
            'verification_code' => 'PENDENTE',
        ]);
        $pendingDocument->setRelation('issuedBy', null);
        $pendingData = array_replace($data, ['issuedDocument' => $pendingDocument]);
        foreach ([
            'reports.student-report-card' => ['report' => $report],
            'reports.class-report-cards' => ['reports' => collect([$report])],
        ] as $view => $payload) {
            $html = View::make($view, $pendingData + $payload)->render();
            $this->assertStringContainsString('Pendências que mantêm o resultado em apuração', $html);
            $this->assertStringContainsString('4º Bimestre', $html);
            $this->assertStringContainsString('2/3 avaliações lançadas; faltam 1.', $html);
        }
        $this->assertStringStartsWith(
            '%PDF-',
            Pdf::loadView('reports.student-report-card', $pendingData + ['report' => $report])
                ->setPaper('a4', 'portrait')->output(),
        );
        $this->assertStringStartsWith(
            '%PDF-',
            Pdf::loadView('reports.class-report-cards', $pendingData + ['reports' => collect([$report])])
                ->setPaper('a4', 'portrait')->output(),
        );

        $this->travelTo(now()->parse('2026-12-03 12:00'));
        $this->actingAs($manager)->get(route('enrollments.report-card.show', [$enrollment, 'notas' => 'conceitos']))
            ->assertOk()
            ->assertSee('Pendências que mantêm o resultado em apuração')
            ->assertSee('Matemática')
            ->assertSee('4º Bimestre')
            ->assertSee('2/3 avaliações lançadas; faltam 1.');
        $grade->update(['score' => 0]);
        $this->assertSame(5.0, ComponentApprovalCriteria::finalAverage($build()['annualComponents']->sole()));
    }

    public function test_pending_explanation_identifies_more_absences_than_destination_lessons_in_each_report(): void
    {
        $this->travelTo(now()->parse('2026-12-18 12:00'));
        [, $year, $class, $component, $first, $enrollment] = $this->diaryScenario();
        $component->update(['name' => 'Língua Portuguesa']);
        $second = $year->periods()->create(['name' => '2º Bimestre', 'position' => 2, 'starts_at' => '2026-04-11', 'ends_at' => '2026-06-30']);
        foreach ([[$first, 9], [$second, 0]] as [$period, $absences]) {
            $enrollment->periodConvalidations()->create([
                'academic_period_id' => $period->id, 'curriculum_component_id' => $component->id,
                'score' => 7, 'source_school' => 'Escola anterior', 'attendance_absences' => $absences,
            ]);
        }
        foreach (range(1, 31) as $day) {
            $record = DiaryAttendanceRecord::create([
                'academic_period_id' => $first->id, 'curriculum_component_id' => $component->id,
                'school_class_id' => $class->id, 'class_date' => sprintf('2026-03-%02d', $day), 'lesson_count' => 1,
            ]);
            $record->entries()->create(['student_enrollment_id' => $enrollment->id, 'status' => 'falta', 'attended_lessons' => 0]);
        }

        $report = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $messages = app(StudentFinalResultCalculator::class)->reportCardPendingDetails($report, '2026-12-18')['attendance_messages'];
        $this->assertContains('1º Bimestre · Língua Portuguesa (9 da origem + 31 do diário = 40 faltas, 31 aulas registradas).', $messages);
        $this->assertStringNotContainsString('2º Bimestre', implode(' ', $messages));
        $this->assertStringContainsString('01/02/2026', implode(' ', $messages));
        $this->assertStringNotContainsString('preencha “Aulas”', implode(' ', $messages));

        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'boletim@ctjj.org');
        $this->actingAs($manager)->get(route('enrollments.report-card.show', $enrollment))
            ->assertOk()->assertSeeInOrder($messages)->assertSee(route('enrollments.origin-sheet', $enrollment));
        $document = new IssuedDocument(['issued_at' => now(), 'verification_code' => 'PENDENTE']);
        $document->setRelation('issuedBy', null);
        $data = [
            'scoreView' => 'numeros', 'issuedDocument' => $document,
            'verificationUrl' => route('documents.verify', 'PENDENTE'),
            'letterhead' => PdfLetterhead::make($year->school),
        ];
        foreach ([
            'reports.student-report-card' => ['report' => $report],
            'reports.class-report-cards' => ['reports' => collect([$report])],
        ] as $view => $payload) {
            $html = View::make($view, $data + $payload)->render();
            foreach ($messages as $message) {
                $this->assertStringContainsString($message, $html);
            }
            $this->assertStringStartsWith('%PDF-', Pdf::loadHTML($html)->setPaper('a4', 'portrait')->output());
        }

        // A ficha anterior permanece. As chamadas locais anteriores ao ingresso deixam de contar.
        $enrollment->update(['enrolled_at' => '2026-04-11']);
        DiaryAttendanceRecord::create(['academic_period_id' => $second->id, 'curriculum_component_id' => $component->id,
            'school_class_id' => $class->id, 'class_date' => '2026-04-15', 'lesson_count' => 9]);
        $corrected = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $this->assertSame(9, $corrected['annualAttendance']['absent']);
        $this->assertSame(40, $corrected['annualAttendance']['lessons']);
        $this->assertSame(77.5, $corrected['annualAttendance']['percentage']);
        $this->assertSame([], app(StudentFinalResultCalculator::class)->reportCardPendingDetails($corrected, '2026-12-18')['attendance_messages']);
    }

    public function test_pending_explanation_includes_missing_attendance_and_unconfigured_dependency_limit(): void
    {
        [, $year, , $component, $period, $enrollment] = $this->diaryScenario();
        $year->update(['passing_points' => 28]);
        $calculator = app(StudentFinalResultCalculator::class);
        $builder = app(StudentReportCardBuilder::class);

        $incompleteReport = $builder->build($enrollment);
        $incomplete = $calculator->reportCardPendingDetails($incompleteReport, '2026-12-03');
        $this->assertTrue($incomplete['missing_attendance']);
        $this->assertStringContainsString('Nenhuma aula com frequência registrada', $incomplete['attendance_messages'][0]);
        $this->assertStringContainsString('chamadas do estudante', $incomplete['attendance_messages'][1]);
        $this->assertSame(0, $incomplete['groups'][0]['periods'][0]['total_assessments']);
        $document = new IssuedDocument([
            'issued_at' => now()->parse('2026-12-03 12:00'),
            'verification_code' => 'PENDENTE',
        ]);
        $document->setRelation('issuedBy', null);
        $html = View::make('reports.student-report-card', [
            'report' => $incompleteReport,
            'scoreView' => 'numeros',
            'issuedDocument' => $document,
            'verificationUrl' => route('documents.verify', 'PENDENTE'),
            'letterhead' => PdfLetterhead::make($year->school),
        ])->render();
        $this->assertStringContainsString('Sem avaliações cadastradas.', $html);

        $enrollment->periodConvalidations()->create([
            'academic_period_id' => $period->id,
            'curriculum_component_id' => $component->id,
            'score' => 5,
            'source_school' => 'Escola de origem',
            'attendance_lessons' => 20,
            'attendance_absences' => 0,
        ]);
        $pending = $calculator->reportCardPendingDetails($builder->build($enrollment->fresh()), '2026-12-03');
        $this->assertSame([], $pending['groups']);
        $this->assertFalse($pending['missing_attendance']);
        $this->assertTrue($pending['missing_dependency_limit']);
    }

    public function test_final_result_uses_the_rounded_average_after_all_periods_are_complete(): void
    {
        [, $year, , $component, $firstPeriod, $enrollment] = $this->diaryScenario();
        $component->course->update(['name' => '8º Ano', 'stage' => AcademicCourse::STAGE_ELEMENTARY]);
        $year->update(['passing_points' => 24, 'closed_at' => now()]);
        $periods = collect([$firstPeriod]);
        foreach ([2, 3, 4] as $position) {
            $periods->push($year->periods()->create([
                'name' => $position.'º Bimestre', 'position' => $position,
                'starts_at' => '2026-04-11', 'ends_at' => '2026-12-18',
            ]));
        }
        $scores = [5, 6.5, 6, 6];
        foreach ($periods as $index => $period) {
            $enrollment->periodConvalidations()->create([
                'academic_period_id' => $period->id, 'curriculum_component_id' => $component->id,
                'score' => $scores[$index], 'source_school' => 'Escola de origem',
                'attendance_lessons' => 20, 'attendance_absences' => 1,
            ]);
        }
        $calculator = app(StudentFinalResultCalculator::class);
        $this->assertSame(StudentEnrollment::FINAL_APPROVED, $calculator->calculate($enrollment->fresh())['status']);
        $report = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $summary = $report['annualComponents']->sole();
        $this->assertSame(23.5, $summary['points']);
        $this->assertSame(6.0, ComponentApprovalCriteria::finalAverage($summary));

        $year->school->update(['dependency_component_limit' => 0]);
        $enrollment->update(['final_result_status' => StudentEnrollment::FINAL_RETAINED_POINTS]);
        $review = app(FinalResultRoundingReview::class);
        $inspection = $review->inspect();
        $this->assertSame(1, $inspection['reviewed']);
        $this->assertCount(1, $inspection['candidates']);
        $this->assertSame($enrollment->id, $inspection['candidates'][0]['enrollment_id']);
        $this->assertSame(StudentEnrollment::FINAL_RETAINED_POINTS, $inspection['candidates'][0]['before']['status']);
        $this->assertSame(StudentEnrollment::FINAL_APPROVED, $inspection['candidates'][0]['after']['status']);
        $this->assertSame(StudentEnrollment::FINAL_RETAINED_POINTS, $enrollment->fresh()->final_result_status);

        $last = $enrollment->periodConvalidations()->where('academic_period_id', $periods->last()->id)->sole();
        $last->update(['score' => null]);
        $this->assertSame(StudentEnrollment::FINAL_PENDING, $calculator->calculate($enrollment->fresh())['status']);
        $this->assertEmpty($review->inspect()['candidates']);

        $last->update(['score' => 5]);
        $this->assertSame(StudentEnrollment::FINAL_RETAINED_POINTS, $calculator->calculate($enrollment->fresh())['status']);

        $last->update(['score' => 6]);
        $enrollment->update(['final_result_details' => $calculator->calculate($enrollment->fresh(), useFinalRounding: false)['details']]);
        $year->school->update(['dependency_component_limit' => null]);
        $verified = $review->inspect()['candidates'][0];
        $this->assertSame(StudentEnrollment::FINAL_PENDING, $verified['before']['status']);
        $history = StudentAcademicHistory::create([
            'person_id' => $enrollment->person_id, 'school_id' => $year->school_id, 'title' => 'Histórico',
        ]);
        $systemYear = $history->years()->create([
            'label' => '8º Ano', 'source' => 'system', 'student_enrollment_id' => $enrollment->id, 'final_result' => 'Retido por pontos',
        ]);
        $externalYear = $history->years()->create(['label' => '7º Ano', 'source' => 'manual', 'final_result' => 'Retido por pontos']);
        $historyComponent = $history->components()->create(['name' => 'Língua Inglesa']);
        $record = $systemYear->records()->create([
            'student_academic_history_component_id' => $historyComponent->id,
            'result' => 'Retido por pontos', 'score_numeric' => 5.88, 'frequency_percentage' => 95,
        ]);

        try {
            $review->correct([$enrollment->id => str_repeat('0', 64)]);
            $this->fail('A gravação deve exigir a conferência correspondente.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('mudou desde a consulta protegida', $exception->getMessage());
        }
        $this->assertSame(StudentEnrollment::FINAL_RETAINED_POINTS, $enrollment->fresh()->final_result_status);
        $review->correct([$enrollment->id => $verified['sha256']]);
        $review->correct([$enrollment->id => $verified['sha256']]);
        $this->assertSame(StudentEnrollment::FINAL_APPROVED, $enrollment->fresh()->final_result_status);
        $this->assertSame('Aprovado', $systemYear->fresh()->final_result);
        $this->assertSame('Aprovado', $record->fresh()->result);
        $this->assertSame('5.88', $record->fresh()->score_numeric);
        $this->assertSame('95.00', $record->fresh()->frequency_percentage);
        $this->assertSame($externalYear->final_result, $externalYear->fresh()->final_result);
        $this->assertSame(6.0, (float) $last->fresh()->score);
        $verifiedAfter = $review->inspect();
        $this->assertEmpty($verifiedAfter['candidates']);
        $this->assertCount(1, $verifiedAfter['applied']);
        $this->assertSame(StudentEnrollment::FINAL_APPROVED, $verifiedAfter['applied'][0]['calculated']);
    }

    public function test_imported_period_grade_correction_updates_only_target_result_and_recalculates_closed_enrollment(): void
    {
        [, $year, $class, $component, $firstPeriod, $enrollment] = $this->diaryScenario();
        $component->update(['name' => 'Geografia']);
        $year->school->update(['dependency_component_limit' => 2]);
        foreach ([['2026-04-11', '2026-06-30'], ['2026-07-01', '2026-09-30'], ['2026-10-01', '2026-12-18']] as $index => [$start, $end]) {
            $year->periods()->create(['name' => ($index + 2).'º Bimestre', 'position' => $index + 2, 'starts_at' => $start, 'ends_at' => $end]);
        }
        $year->update(['passing_points' => 22.5, 'closed_at' => now()]);
        $closedAt = $year->closed_at;
        $scores = [6, 5, 6, 4];
        $target = null;
        foreach ($year->periods()->orderBy('position')->get() as $index => $period) {
            $assessment = DiaryAssessment::query()->create([
                'school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
                'academic_period_id' => $period->id, 'is_recovery' => false, 'title' => 'Nota importada',
                'weight' => 10, 'maximum_score' => 10, 'legacy_source' => 'fixture', 'legacy_id' => 100 + $index,
            ]);
            $result = $assessment->results()->create(['student_enrollment_id' => $enrollment->id, 'score' => $scores[$index]]);
            if ($index === 3) {
                $target = $result;
            }
        }
        $attendance = DiaryAttendanceRecord::query()->create([
            'school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $firstPeriod->id, 'class_date' => '2026-03-10', 'lesson_count' => 1,
        ]);
        $attendance->entries()->create(['student_enrollment_id' => $enrollment->id, 'status' => DiaryAttendanceRecord::STATUS_PRESENT, 'attended_lessons' => 1]);
        $otherPerson = Person::query()->create(['full_name' => 'Outro estudante']);
        $other = $class->enrollments()->create(['person_id' => $otherPerson->id, 'status' => StudentEnrollment::STATUS_ENROLLED, 'type' => StudentEnrollment::TYPE_REGULAR]);
        $otherResult = $target->assessment->results()->create(['student_enrollment_id' => $other->id, 'score' => 4]);
        $enrollment->update(['final_result_status' => StudentEnrollment::FINAL_DEPENDENCY, 'final_result_calculated_at' => now()]);

        $arguments = ['enrollment' => $enrollment->id, 'component' => 'Geografia', 'period' => 4, 'score' => 6, '--expected' => '4'];
        $this->artisan('diaries:correct-imported-grade', $arguments)->assertSuccessful();
        $this->assertSame(4.0, (float) $target->fresh()->score);
        $this->artisan('diaries:correct-imported-grade', $arguments + ['--apply' => true])->assertSuccessful();
        $this->assertSame(6.0, (float) $target->fresh()->score);
        $this->assertSame(4.0, (float) $otherResult->fresh()->score);
        $this->assertSame(StudentEnrollment::FINAL_APPROVED, $enrollment->fresh()->final_result_status);
        $this->assertTrue($closedAt->equalTo($year->fresh()->closed_at));
        $report = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $this->assertSame([6.0, 5.0, 6.0, 6.0], $report['annualComponents']->first()['periods']->map(fn ($item) => (float) $item['average']['value'])->all());
        $this->assertSame(23.0, (float) $report['annualComponents']->first()['points']);
        $audit = AuditLog::query()->where('auditable_type', DiaryAssessmentResult::class)->where('auditable_id', $target->id)->where('action', 'updated')->latest('id')->firstOrFail();
        $this->assertSame(4.0, (float) $audit->old_values['score']);
        $this->assertSame(6.0, (float) $audit->new_values['score']);
        $this->artisan('diaries:correct-imported-grade', $arguments + ['--apply' => true])->assertFailed();
        $this->assertSame(6.0, (float) $target->fresh()->score);
    }

    public static function individualRecordScoreViews(): array
    {
        return ['notas' => ['numeros'], 'conceitos' => ['conceitos']];
    }

    #[DataProvider('individualRecordScoreViews')]
    public function test_individual_record_keeps_signatures_above_footer_and_hours_follow_relative_attendance(string $scoreView): void
    {
        [, $year, $class, $component, , $enrollment] = $this->diaryScenario();
        $enrollment->student->update([
            'full_name' => 'Estudante com Identificação Completa de Demonstração',
            'legacy_code' => '12345', 'cpf' => '12345678901', 'student_inep' => '177607249507',
            'birth_date' => '2013-07-25', 'birth_city' => 'Barra do Garças', 'birth_state' => 'MT',
            'nationality' => 'Brasileira', 'phone' => '(66) 99999-9999', 'nis' => '12345678901',
            'receives_federal_aid' => true, 'personal_email' => 'estudante@example.org',
            'institutional_email' => 'estudante.demonstracao@ctjj.org',
            'mother_name' => 'Nome Completo da Mãe do Estudante', 'father_name' => 'Nome Completo do Pai do Estudante',
            'address' => 'Rua C9, Qd A-52, Lote 29 Residencial', 'district' => 'Jardim dos Ipês',
            'city' => 'Barra do Garças', 'state' => 'MT', 'postal_code' => '78696-512',
        ]);
        $course = $class->courses()->firstOrFail();
        foreach ([2, 3, 4] as $number) {
            $year->periods()->create(['name' => "{$number}º Bimestre", 'position' => $number, 'starts_at' => '2026-04-11', 'ends_at' => '2026-12-18']);
        }
        foreach (['Ciências', 'Geografia', 'História', 'Ensino Religioso', 'Arte', 'Educação Física', 'Língua Inglesa', 'Língua Portuguesa'] as $name) {
            $course->components()->create(['name' => $name, 'workload_hours' => 67, 'active' => true]);
        }
        $area = KnowledgeArea::query()->create(['name' => 'Linguagens e suas Tecnologias', 'formation' => CurriculumCatalog::FORMATION_FGB]);
        $course->components()->update(['knowledge_area_id' => $area->id]);
        $mathArea = KnowledgeArea::query()->create(['name' => 'Matemática e suas Tecnologias', 'formation' => CurriculumCatalog::FORMATION_FGB]);
        $component->update(['knowledge_area_id' => $mathArea->id, 'workload_hours' => 166.67]);
        foreach ([PersonSchoolRole::POSITION_DIRECTOR => 'Thelma Vieira Arrais', PersonSchoolRole::POSITION_SECRETARY => 'Erika Thayellen de Sousa Miranda'] as $position => $name) {
            $person = Person::query()->create(['full_name' => $name]);
            $person->schoolRoles()->create(['school_id' => $year->school_id, 'role' => PersonSchoolRole::ROLE_MANAGER, 'position' => $position, 'active' => true]);
        }
        $year->school->concepts()->createMany([
            ['name' => 'Bom', 'abbreviation' => 'B', 'minimum_score' => 8, 'maximum_score' => 10, 'effective_from' => '2025-01-01'],
            ['name' => 'Suficiente', 'abbreviation' => 'S', 'minimum_score' => 6, 'maximum_score' => 8, 'effective_from' => '2025-01-01'],
            ['name' => 'Insuficiente', 'abbreviation' => 'I', 'minimum_score' => 3.5, 'maximum_score' => 6, 'effective_from' => '2025-01-01'],
            ['name' => 'Insuficiente Grave', 'abbreviation' => 'IG', 'minimum_score' => 2, 'maximum_score' => 3.5, 'effective_from' => '2025-01-01'],
            ['name' => 'Insuficiente Gravíssimo', 'abbreviation' => 'IGV', 'minimum_score' => 0, 'maximum_score' => 2, 'effective_from' => '2025-01-01'],
        ]);
        $year->update(['closed_at' => now()]);
        $enrollment->update([
            'final_result_status' => StudentEnrollment::FINAL_DEPENDENCY, 'final_result_calculated_at' => now(),
            'final_result_details' => ['reason' => 'Estudante ficou abaixo da pontuação mínima dentro do limite de dependência da escola.'],
        ]);
        $report = app(StudentReportCardBuilder::class)->build($enrollment);
        $report['annualComponents'] = $report['annualComponents']->map(function ($summary) use ($component) {
            $summary['points'] = 22.5;
            $summary['attendance'] = app(AttendanceSummaryCalculator::class)->fromTotals(200, 190, 0)
                + ['diary_attended_minutes' => $summary['component']->is($component) ? 9500 : 400];
            $summary['periods'] = $summary['periods']->map(function ($periodSummary) {
                $periodSummary['average']['value'] = 1.5;
                $periodSummary['attendance']['absent'] = 15;

                return $periodSummary;
            });

            return $summary;
        });
        $document = new IssuedDocument(['issued_at' => now(), 'verification_code' => 'TESTE']);
        $document->setRelation('issuedBy', null);
        $data = ['report' => $report, 'scoreView' => $scoreView, 'issuedDocument' => $document,
            'verificationUrl' => route('documents.verify', 'TESTE'), 'letterhead' => PdfLetterhead::make($year->school)];
        $html = View::make('reports.student-individual-record', $data)->render();
        $this->assertStringContainsString('Encerrada · Regular', $html);
        foreach (['123.456.789-01', '177607249507', '12345', '12345678901', '25/07/2013', '78696-512', 'Nome Completo da Mãe do Estudante', 'Nome Completo do Pai do Estudante'] as $value) {
            $this->assertStringContainsString($value, $html);
        }
        $this->assertStringNotContainsString('estudante@example.org', $html);
        $this->assertStringNotContainsString('estudante.demonstracao@ctjj.org', $html);
        $this->assertStringNotContainsString('Gênero:', $html);
        $this->assertMatchesRegularExpression('/>67<\/td>\s*<td[^>]*>6,67<\/td>/', $html);
        $pdf = Pdf::loadHTML($html)->setPaper('a4', 'portrait');
        $signatureBottom = 0;
        $signatureLineTop = INF;
        $issueDateBottom = 0;
        $footerTop = INF;
        $hourCells = [];
        $tableRight = 0;
        $pdf->getDomPDF()->setCallbacks([['event' => 'end_frame', 'f' => function ($frame) use (&$signatureBottom, &$signatureLineTop, &$issueDateBottom, &$footerTop, &$hourCells, &$tableRight): void {
            $node = $frame->get_node();
            if (! $node instanceof \DOMElement) {
                return;
            }
            $box = $frame->get_border_box();
            if ($node->getAttribute('class') === 'report-table') {
                $tableRight = max($tableRight, $box[0] + $box[2]);
            }
            if ($node->tagName === 'td' && in_array('hours-cell', explode(' ', $node->getAttribute('class')), true)) {
                $lines = array_filter($frame->get_line_boxes(), fn ($line): bool => trim(implode('', array_map(
                    fn ($textFrame): string => $textFrame->get_node()->textContent,
                    $line->get_frames(),
                ))) !== '');
                $hourCells[] = ['text' => trim($node->textContent), 'lines' => count($lines),
                    'line_width' => max(array_map(fn ($line): float => $line->w, $lines)), 'cell_width' => $box[2]];
            }
            if ($node->getAttribute('class') === 'signature-role') {
                $signatureBottom = max($signatureBottom, $box[1] + $box[3]);
            }
            if ($node->getAttribute('class') === 'signature-line') {
                $signatureLineTop = min($signatureLineTop, $box[1]);
            }
            if ($node->getAttribute('class') === 'issue-place-date') {
                $issueDateBottom = max($issueDateBottom, $box[1] + $box[3]);
            }
            if ($node->getAttribute('class') === 'document-footer') {
                $footerTop = min($footerTop, $box[1]);
            }
        }]]);
        $this->assertStringStartsWith('%PDF-', $pdf->output());
        $this->assertSame(1, $pdf->getDomPDF()->getCanvas()->get_page_count());
        $this->assertCount(18, $hourCells);
        foreach ($hourCells as $cell) {
            $this->assertMatchesRegularExpression('/^\d[\d.,]*$/u', $cell['text']);
            $this->assertSame(1, $cell['lines'], 'A carga horária deve ocupar uma única linha: '.$cell['text']);
            $this->assertLessThanOrEqual($cell['cell_width'], $cell['line_width'], 'A carga horária deve caber na coluna.');
        }
        $this->assertLessThanOrEqual($pdf->getDomPDF()->getCanvas()->get_width() - 18 + 1, $tableRight);
        $this->assertGreaterThan(0, $signatureBottom);
        $this->assertNotSame(INF, $footerTop);
        $this->assertGreaterThanOrEqual($signatureBottom + 6, $footerTop, 'As assinaturas devem terminar antes do rodapé, com espaço livre.');
        $this->assertGreaterThanOrEqual($issueDateBottom + 30, $signatureLineTop, 'Deve haver ao menos 40px de espaço livre para assinar.');
    }

    public function test_report_cards_with_full_curriculum_keep_each_student_on_one_page(): void
    {
        [, $year, $class, , , $enrollment] = $this->diaryScenario();
        $course = $class->courses()->firstOrFail();
        $enrollment->student->update(['full_name' => 'Maria Eduarda de Oliveira e Albuquerque Ferreira dos Santos']);
        foreach ([
            ['2º Bimestre', '2026-04-11', '2026-06-30'],
            ['3º Bimestre', '2026-07-01', '2026-09-30'],
            ['4º Bimestre', '2026-10-01', '2026-12-18'],
        ] as $index => [$name, $startsAt, $endsAt]) {
            $year->periods()->create([
                'name' => $name, 'starts_at' => $startsAt,
                'ends_at' => $endsAt, 'position' => $index + 2,
            ]);
        }
        foreach ([
            'Língua Portuguesa', 'Língua Inglesa', 'Arte', 'Educação Física',
            'Física', 'Química', 'Biologia', 'História', 'Geografia',
            'Filosofia', 'Sociologia', 'Projeto de Vida',
            'Tecnologia e Inovação', 'Educação Financeira', 'Empreendedorismo',
            'Produção Textual', 'Robótica Educacional', 'Educação Ambiental',
            'Estudos Orientados', 'Práticas de Laboratório',
        ] as $name) {
            $course->components()->create(['name' => $name, 'workload_hours' => 80, 'active' => true]);
        }
        $itinerary = KnowledgeArea::query()->firstOrCreate(
            ['name' => 'Itinerários Formativos'],
            ['formation' => CurriculumCatalog::FORMATION_ITINERARY, 'active' => true],
        );
        foreach (['Laboratório de Leitura', 'Pesquisa Aplicada', 'Iniciação Científica'] as $name) {
            $course->components()->create(['name' => $name, 'knowledge_area_id' => $itinerary->id, 'workload_hours' => 80, 'active' => true]);
        }
        $year->school->concepts()->createMany([
            ['name' => 'Excelente', 'abbreviation' => 'E', 'minimum_score' => 8, 'maximum_score' => 10, 'minimum_inclusive' => true, 'maximum_inclusive' => true, 'sort_order' => 1, 'effective_from' => '2026-01-01'],
            ['name' => 'Suficiente', 'abbreviation' => 'S', 'minimum_score' => 6, 'maximum_score' => 8, 'minimum_inclusive' => true, 'maximum_inclusive' => false, 'sort_order' => 2, 'effective_from' => '2026-01-01'],
            ['name' => 'Insuficiente', 'abbreviation' => 'I', 'minimum_score' => 0, 'maximum_score' => 6, 'minimum_inclusive' => true, 'maximum_inclusive' => false, 'sort_order' => 3, 'effective_from' => '2026-01-01'],
        ]);
        foreach ([PersonSchoolRole::POSITION_DIRECTOR => 'Maria Aparecida dos Santos', PersonSchoolRole::POSITION_SECRETARY => 'Ana Cláudia Ferreira de Souza'] as $position => $name) {
            $person = Person::query()->create(['full_name' => $name, 'active' => true]);
            $person->schoolRoles()->create([
                'school_id' => $year->school_id, 'role' => PersonSchoolRole::ROLE_MANAGER,
                'position' => $position, 'active' => true,
            ]);
        }

        $report = app(StudentReportCardBuilder::class)->build($enrollment);
        $document = new IssuedDocument(['issued_at' => now(), 'verification_code' => 'TESTE']);
        $document->setRelation('issuedBy', null);
        $data = [
            'scoreView' => 'numeros', 'issuedDocument' => $document,
            'verificationUrl' => route('documents.verify', 'TESTE'),
            'letterhead' => PdfLetterhead::make($year->school),
        ];

        $single = Pdf::loadView('reports.student-report-card', $data + ['report' => $report])->setPaper('a4', 'portrait');
        $this->assertStringStartsWith('%PDF-', $single->output());

        $secondReport = $report;
        $secondReport['student'] = clone $report['student'];
        $secondReport['student']->full_name = 'Segundo Estudante da Turma';
        $classPdf = Pdf::loadView('reports.class-report-cards', $data + ['reports' => collect([$report, $secondReport])])->setPaper('a4', 'portrait');
        $this->assertStringStartsWith('%PDF-', $classPdf->output());
        $this->assertSame([1, 2], [
            $single->getDomPDF()->getCanvas()->get_page_count(),
            $classPdf->getDomPDF()->getCanvas()->get_page_count(),
        ]);

        $course->components()->whereIn('name', [
            'Empreendedorismo', 'Estudos Orientados', 'Educação Financeira',
            'Robótica Educacional', 'Educação Ambiental', 'Produção Textual', 'Práticas de Laboratório',
        ])->delete();
        $year->school->concepts()->createMany([
            ['name' => 'Insuficiente grave', 'abbreviation' => 'IG', 'minimum_score' => 0, 'maximum_score' => 2, 'minimum_inclusive' => true, 'maximum_inclusive' => false, 'sort_order' => 4, 'effective_from' => '2026-01-01'],
            ['name' => 'Ótimo', 'abbreviation' => 'O', 'minimum_score' => 8, 'maximum_score' => 9, 'minimum_inclusive' => true, 'maximum_inclusive' => false, 'sort_order' => 5, 'effective_from' => '2026-01-01'],
        ]);
        $spaciousReport = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $this->assertCount(17, $spaciousReport['annualComponents']);
        $spaciousHtml = View::make('reports.class-report-cards', $data + ['reports' => collect([$spaciousReport])])->render();
        $this->assertStringContainsString('class="signatures spacious"', $spaciousHtml);
        $spaciousPdf = Pdf::loadHTML($spaciousHtml)->setPaper('a4', 'portrait');
        $this->assertStringStartsWith('%PDF-', $spaciousPdf->output());
        $this->assertSame(1, $spaciousPdf->getDomPDF()->getCanvas()->get_page_count());
        $spaciousSingle = Pdf::loadView('reports.student-report-card', $data + ['report' => $spaciousReport])->setPaper('a4', 'portrait');
        $this->assertStringStartsWith('%PDF-', $spaciousSingle->output());
        $this->assertSame(1, $spaciousSingle->getDomPDF()->getCanvas()->get_page_count());
    }

    public function test_associated_matrix_repairs_current_enrollments_without_changing_history(): void
    {
        [, $year, $class, $component, , $enrollment] = $this->diaryScenario();
        $course = $year->courses()->create([
            'name' => 'Técnico em Móveis', 'stage' => AcademicCourse::STAGE_TECHNICAL,
            'status' => 'iniciado', 'class_hour_minutes' => 50, 'active' => true,
        ]);
        $technical = $course->components()->create([
            'name' => 'Equipamentos e Tecnologia da Madeira', 'workload_hours' => 80, 'active' => true,
        ]);
        $class->courses()->attach($course);
        $enrollment->update(['status' => StudentEnrollment::STATUS_TRANSFERRED]);
        $migration = require database_path('migrations/2026_09_09_000002_link_current_enrollments_to_class_courses.php');
        $migration->up();
        SchoolClassEnrollmentCourses::synchronize($class);
        $this->assertFalse($enrollment->courses()->whereKey($course->id)->exists());
        $enrollment->update(['status' => StudentEnrollment::STATUS_ENROLLED]);
        $migration->up();
        $migration->up();
        $this->assertSame(2, $enrollment->courses()->count());
        $report = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $this->assertContains($technical->id, $report['annualComponents']->pluck('component.id')->all());
        $this->assertContains($component->id, $report['annualComponents']->pluck('component.id')->all());
        $enrollment->courses()->detach($course);
        SchoolClassEnrollmentCourses::synchronize($class);
        $this->assertSame(2, $enrollment->courses()->count());
        $enrollment->courses()->detach($course);
        $year->update(['closed_at' => now()]);
        $migration->up();
        SchoolClassEnrollmentCourses::synchronize($class->fresh());
        $this->assertSame(1, $enrollment->courses()->count());
    }

    public function test_individual_record_report_includes_calculated_final_result(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-ficha-final@ctjj.org');

        $enrollment->update([
            'final_result_status' => StudentEnrollment::FINAL_APPROVED,
            'final_result_details' => ['reason' => 'Aprovado por pontos e frequencia.'],
            'final_result_calculated_at' => now(),
            'final_result_calculated_by_person_id' => $manager->person_id,
        ]);

        $report = app(StudentReportCardBuilder::class)->build($enrollment->fresh());

        $this->assertSame('Aprovado', $report['finalResult']['label']);
        $this->assertSame('Aprovado por pontos e frequencia.', $report['finalResult']['details']['reason']);
        $this->assertSame($manager->person_id, $report['finalResult']['calculated_by']->id);
    }

    public function test_student_life_individual_record_button_uses_latest_enrollment_even_when_transferred(): void
    {
        [, $year, $class, , , $oldEnrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-ficha-recente@ctjj.org');
        $newClass = $year->classes()->create(['name' => '1º Ano B', 'active' => true]);
        $newClass->courses()->attach($class->courses->pluck('id'));
        $latestEnrollment = $newClass->enrollments()->create([
            'person_id' => $oldEnrollment->person_id,
            'enrolled_at' => '2026-04-01',
            'transferred_at' => '2026-04-15',
            'status' => StudentEnrollment::STATUS_TRANSFERRED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $latestEnrollment->courses()->attach($class->courses->pluck('id'));

        $response = $this->actingAs($manager)->get(route('people.student-map.show', $oldEnrollment->person_id))->assertOk();
        preg_match('/<div class="sge-life-actions">(.*?)<\/div>/s', $response->getContent(), $matches);

        $this->assertStringContainsString(route('enrollments.individual-record.pdf', $latestEnrollment), $matches[1] ?? '');
        $this->assertStringNotContainsString(route('enrollments.individual-record.pdf', $oldEnrollment), $matches[1] ?? '');

        $oldEnrollment->update(['status' => StudentEnrollment::STATUS_TRANSFERRED, 'transferred_at' => '2026-03-15']);
        $response = $this->get(route('people.student-map.show', $oldEnrollment->person_id))->assertOk();
        preg_match('/<div class="sge-life-actions">(.*?)<\/div>/s', $response->getContent(), $matches);
        $this->assertStringContainsString(route('enrollments.individual-record.pdf', $latestEnrollment), $matches[1] ?? '');
    }

    public function test_transfer_preserves_recorded_period_grades_with_automatic_assessment_dates(): void
    {
        [, $year, $class, $component, , $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'notas-transferencia@ctjj.org');
        $second = $year->periods()->create(['name' => '2º Bimestre', 'position' => 2, 'starts_at' => '2026-04-22', 'ends_at' => '2026-07-03']);
        $third = $year->periods()->create(['name' => '3º Bimestre', 'position' => 3, 'starts_at' => '2026-07-29', 'ends_at' => '2026-10-09']);
        $fourth = $year->periods()->create(['name' => '4º Bimestre', 'position' => 4, 'starts_at' => '2026-10-13', 'ends_at' => '2026-12-18']);
        foreach ([[$second, '2026-09-18', 6.5], [$third, '2026-10-09', 0], [$fourth, '2026-12-18', 9]] as [$period, $date, $score]) {
            $assessment = DiaryAssessment::create([
                'school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
                'academic_period_id' => $period->id, 'school_assessment_rule_id' => $period->assessmentRules()->firstOrFail()->id,
                'title' => 'Nota bimestral', 'assessment_date' => $date, 'is_recovery' => false,
            ]);
            $assessment->results()->create(['student_enrollment_id' => $enrollment->id, 'score' => $score]);
        }
        foreach (['2026-09-09', '2026-09-11'] as $date) {
            $attendance = DiaryAttendanceRecord::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
                'academic_period_id' => $third->id, 'class_date' => $date, 'lesson_count' => 1]);
            $attendance->entries()->create(['student_enrollment_id' => $enrollment->id, 'status' => DiaryAttendanceRecord::STATUS_ABSENT, 'attended_lessons' => 0]);
        }
        $before = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $this->assertSame([6.5, 0.0], $before['periodReports']->whereIn('period.id', [$second->id, $third->id])->map(fn ($period) => $period['components']->first()['average']['value'])->values()->all());
        $storedResults = DiaryAssessmentResult::where('student_enrollment_id', $enrollment->id)->get()->toArray();

        $this->actingAs($manager)->patch(route('enrollments.transfer', $enrollment), ['transferred_at' => '2026-09-10', 'confirm_transfer' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $after = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $this->assertSame([6.5, 0.0], $after['periodReports']->whereIn('period.id', [$second->id, $third->id])->map(fn ($period) => $period['components']->first()['average']['value'])->values()->all());
        $this->assertNull($after['periodReports']->firstWhere('period.id', $fourth->id)['components']->first()['average']['value']);
        $this->assertSame(1, $after['annualAttendance']['absent']);
        $this->assertSame($storedResults, DiaryAssessmentResult::where('student_enrollment_id', $enrollment->id)->get()->toArray());

        $pdfReport = null;
        View::composer('reports.student-individual-record', function ($view) use (&$pdfReport): void {
            $pdfReport = $view->getData()['report'];
        });
        $this->get(route('enrollments.individual-record.pdf', $enrollment))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame([6.5, 0.0], $pdfReport['periodReports']->whereIn('period.id', [$second->id, $third->id])->map(fn ($period) => $period['components']->first()['average']['value'])->values()->all());
    }

    public function test_transferred_student_report_still_excludes_dated_assessments_after_exit_within_the_same_period(): void
    {
        [, , $class, $component, $period, $enrollment] = $this->diaryScenario();
        $enrollment->update(['status' => StudentEnrollment::STATUS_TRANSFERRED, 'transferred_at' => '2026-03-12']);
        foreach ([['2026-03-10', 7], ['2026-03-13', 10]] as [$date, $score]) {
            $assessment = DiaryAssessment::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
                'academic_period_id' => $period->id, 'title' => 'Avaliação com data própria', 'assessment_date' => $date]);
            $assessment->results()->create(['student_enrollment_id' => $enrollment->id, 'score' => $score]);
        }
        $report = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $this->assertSame(7.0, $report['periodReports']->first()['components']->first()['average']['value']);
        $this->assertCount(1, $report['periodReports']->first()['components']->first()['assessments']);
    }

    public function test_retroactive_transfer_limits_absences_in_attendance_documents_and_student_views(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-ficha-transferida@ctjj.org');
        $enrollment->update(['enrolled_at' => '2026-02-10']);

        foreach (['2026-02-09' => 0, '2026-02-10' => 0, '2026-03-12' => 1, '2026-03-13' => 0] as $classDate => $attendedLessons) {
            $record = DiaryAttendanceRecord::query()->create([
                'school_class_id' => $class->id,
                'curriculum_component_id' => $component->id,
                'academic_period_id' => $period->id,
                'teacher_person_id' => $teacher->person_id,
                'class_date' => $classDate,
                'lesson_count' => 2,
            ]);
            $record->entries()->create([
                'student_enrollment_id' => $enrollment->id,
                'status' => $attendedLessons ? DiaryAttendanceRecord::STATUS_PARTIAL : DiaryAttendanceRecord::STATUS_ABSENT,
                'attended_lessons' => $attendedLessons,
            ]);
        }

        $enrollment->update(['status' => StudentEnrollment::STATUS_TRANSFERRED, 'transferred_at' => '2026-03-12']);

        $validAssessment = DiaryAssessment::query()->create([
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id,
            'title' => 'Avaliação antes da transferência',
            'assessment_date' => '2026-03-10',
        ]);
        $validAssessment->results()->create([
            'student_enrollment_id' => $enrollment->id,
            'score' => 0,
        ]);

        $thirdPeriod = $year->periods()->create([
            'name' => '3º Bimestre',
            'starts_at' => '2026-07-01',
            'ends_at' => '2026-09-30',
            'position' => 3,
        ]);
        $laterAssessment = DiaryAssessment::query()->create([
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $thirdPeriod->id,
            'title' => 'Avaliação após transferência',
            'assessment_date' => '2026-08-10',
        ]);
        $laterAssessment->results()->create([
            'student_enrollment_id' => $enrollment->id,
            'score' => 0,
        ]);
        $undatedLaterAssessment = DiaryAssessment::query()->create([
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $thirdPeriod->id,
            'title' => 'Avaliação sem data após transferência',
        ]);
        $undatedLaterAssessment->results()->create([
            'student_enrollment_id' => $enrollment->id,
            'score' => 0,
        ]);

        $report = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $this->assertSame(4, $report['annualAttendance']['lessons']);
        $this->assertSame(3, $report['annualAttendance']['absent']);
        $this->assertSame(25.0, $report['annualAttendance']['percentage']);
        $this->assertSame(0.0, $report['periodReports']->firstWhere('period.id', $period->id)['components']->first()['average']['value']);
        $this->assertNull($report['periodReports']->firstWhere('period.id', $thirdPeriod->id)['components']->first()['average']['value']);

        $pdfReport = null;
        View::composer('reports.student-individual-record', function ($view) use (&$pdfReport): void {
            $pdfReport = $view->getData()['report'];
        });
        $this->actingAs($manager)->get(route('enrollments.individual-record.pdf', $enrollment))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame(3, $pdfReport['annualAttendance']['absent']);
        $this->assertNull($pdfReport['periodReports']->firstWhere('period.id', $thirdPeriod->id)['components']->first()['average']['value']);

        $certificate = app(StudentAttendanceCertificateBuilder::class)->build($enrollment->fresh(), $year->starts_at, $year->ends_at);
        $this->assertSame(4, $certificate['attendance']['lessons']);
        $this->assertSame(3, $certificate['attendance']['absent']);

        $annualRows = null;
        View::composer('reports.academic-year-attendance', function ($view) use (&$annualRows): void {
            $annualRows = $view->getData()['rows'];
        });
        $this->get(route('academic-years.attendance-report.pdf', $year))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame(4, $annualRows->first()['summary']['lessons']);
        $this->assertSame(3, $annualRows->first()['summary']['absent']);

        $diaryData = null;
        View::composer('reports.teacher-diary', function ($view) use (&$diaryData): void {
            $diaryData = $view->getData();
        });
        $this->get(route('teacher-diaries.pdf', [$class, $component, 'period' => $period->id]))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $diaryHtml = view('reports.teacher-diary', $diaryData)->render();
        preg_match('/<td class="student-name">.*?<\/tr>/s', $diaryHtml, $diaryRow);
        $this->assertSame(3, substr_count($diaryRow[0] ?? '', '>F</td>'));
        $this->assertSame(4, substr_count($diaryRow[0] ?? '', '>-</td>'));
        $this->assertMatchesRegularExpression('/<td class="center attendance-total">1<\/td>\s*<td class="center attendance-total">3<\/td>/', $diaryRow[0] ?? '');

        $this->get(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]))
            ->assertOk()->assertViewHas('attendanceSummary', fn ($summary): bool => collect($summary)->sum('absent') === 3);

        $this->get(route('people.student-map.show', $enrollment->person_id))
            ->assertOk()
            ->assertViewHas('attendanceSummary', fn ($summary): bool => $summary->count() === 1
                && $summary->first()['total'] === 4
                && $summary->first()['absent'] === 3);

        $student = User::query()->where('person_id', $enrollment->person_id)->firstOrFail();
        $this->actingAs($student)->get(route('student-diaries.show', [$enrollment, $component]))
            ->assertOk()->assertViewHas('attendance', fn ($attendance): bool => $attendance->count() === 2);
        $this->assertDatabaseCount('diary_attendance_entries', 4);
    }

    public function test_report_card_and_individual_record_include_parallel_technical_itinerary_for_the_regular_year(): void
    {
        [, $regularYear, , , , $regularEnrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $regularYear->school_id, 'gestao-itinerario-documentos@ctjj.org');
        $technicalYear = AcademicYear::query()->create([
            'school_id' => $regularYear->school_id,
            'name' => 'Itinerário Técnico 2025-2027',
            'reference_year' => 2025,
            'starts_at' => '2025-01-20',
            'ends_at' => '2027-12-18',
            'approved_at' => '2024-12-10',
            'class_hour_minutes' => 50,
            'minimum_school_days' => 200,
            'active' => true,
        ]);
        $technicalPeriod = $technicalYear->periods()->create([
            'name' => 'Módulo II',
            'starts_at' => '2026-02-01',
            'ends_at' => '2026-11-30',
            'position' => 2,
        ]);
        $technicalCourse = $technicalYear->courses()->create([
            'name' => 'Técnico em Móveis',
            'stage' => AcademicCourse::STAGE_TECHNICAL,
            'status' => 'iniciado',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $technicalComponent = $technicalCourse->components()->create([
            'name' => 'Desenho Técnico de Móveis',
            'starts_period_id' => $technicalPeriod->id,
            'ends_period_id' => $technicalPeriod->id,
            'workload_hours' => 80,
            'active' => true,
        ]);
        $technicalClass = $technicalYear->classes()->create([
            'name' => 'Técnico em Móveis',
            'starts_period_id' => $technicalPeriod->id,
            'ends_period_id' => $technicalPeriod->id,
            'active' => true,
        ]);
        $technicalClass->courses()->attach($technicalCourse);
        $technicalEnrollment = $technicalClass->enrollments()->create([
            'person_id' => $regularEnrollment->person_id,
            'enrolled_at' => '2025-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $technicalEnrollment->courses()->attach($technicalCourse);

        $regularEnrollment->courses()->where('stage', 'medio')->first()->technicalItineraries()->attach($technicalCourse);

        $report = app(StudentReportCardBuilder::class)->build($regularEnrollment->fresh());

        $this->assertContains($technicalCourse->id, $report['courses']->pluck('id')->all());
        $this->assertContains($technicalComponent->id, $report['annualComponents']->pluck('component.id')->all());
        $this->assertContains($technicalPeriod->id, $report['periods']->pluck('id')->all());
        $mirrorData = null;
        View::composer('reports.class-grade-mirror', function ($view) use (&$mirrorData): void {
            $mirrorData = $view->getData();
        });
        $this->actingAs($manager)
            ->get(route('classes.grade-mirror.pdf', ['class' => $regularEnrollment->school_class_id, 'notas' => 'numeros']))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertContains($technicalPeriod->id, $mirrorData['periods']->pluck('id')->all());
        $this->assertContains($technicalComponent->id, $mirrorData['components']->pluck('id')->all());

        $this->actingAs($manager)
            ->get(route('enrollments.report-card.pdf', $regularEnrollment))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($manager)
            ->get(route('enrollments.individual-record.pdf', $regularEnrollment))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_individual_record_orders_periods_chronologically_when_positions_are_inconsistent(): void
    {
        [, $year, , , $period, $enrollment] = $this->diaryScenario();
        $period->update([
            'name' => 'II Bimestre',
            'starts_at' => '2026-04-20',
            'ends_at' => '2026-07-03',
            'position' => 4,
        ]);
        $year->periods()->create([
            'name' => 'III Bimestre',
            'starts_at' => '2026-07-20',
            'ends_at' => '2026-10-02',
            'position' => 2,
        ]);

        $report = app(StudentReportCardBuilder::class)->build($enrollment->fresh());

        $this->assertSame(
            ['II Bimestre', 'III Bimestre'],
            $report['periodReports']->pluck('period.name')->all(),
        );
    }

    public function test_management_can_emit_attendance_certificate_pdf(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-atestado-frequencia@ctjj.org');
        $record = DiaryAttendanceRecord::query()->create([
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id,
            'teacher_person_id' => $teacher->person_id,
            'updated_by_person_id' => $teacher->person_id,
            'class_date' => '2026-03-11',
            'lesson_count' => 2,
        ]);
        $record->entries()->create([
            'student_enrollment_id' => $enrollment->id,
            'status' => DiaryAttendanceRecord::STATUS_PARTIAL,
            'attended_lessons' => 1,
            'lesson_presence' => [1 => true, 2 => false],
        ]);

        $this->actingAs($manager)
            ->get(route('enrollments.attendance-certificate.pdf', $enrollment))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->assertDatabaseHas('issued_documents', [
            'type' => 'student-attendance-certificate',
            'person_id' => $enrollment->person_id,
            'school_id' => $year->school_id,
        ]);
    }

    public function test_attendance_certificate_supports_month_period_and_all_enrollment_matrices(): void
    {
        [$teacher, $year, $class, $component, $firstPeriod, $enrollment] = $this->diaryScenario();
        $secondPeriod = AcademicPeriod::query()->create([
            'academic_year_id' => $year->id,
            'name' => '2º Bimestre',
            'starts_at' => '2026-04-13',
            'ends_at' => '2026-07-08',
            'position' => 2,
        ]);
        $technicalCourse = $year->courses()->create([
            'name' => 'Técnico em Móveis',
            'stage' => AcademicCourse::STAGE_TECHNICAL,
            'status' => 'iniciado',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);
        $technicalComponent = $technicalCourse->components()->create([
            'name' => 'Desenho Técnico',
            'weekly_lessons' => 1,
            'active' => true,
        ]);
        $class->courses()->attach($technicalCourse);
        $enrollment->courses()->attach($technicalCourse);

        $records = [
            [$component, $firstPeriod, '2026-03-11', 2, 1],
            [$technicalComponent, $firstPeriod, '2026-04-05', 1, 1],
            [$component, $secondPeriod, '2026-05-06', 3, 3],
        ];

        foreach ($records as [$recordComponent, $period, $date, $lessons, $attended]) {
            $record = DiaryAttendanceRecord::query()->create([
                'school_class_id' => $class->id,
                'curriculum_component_id' => $recordComponent->id,
                'academic_period_id' => $period->id,
                'teacher_person_id' => $teacher->person_id,
                'updated_by_person_id' => $teacher->person_id,
                'class_date' => $date,
                'lesson_count' => $lessons,
            ]);
            $record->entries()->create([
                'student_enrollment_id' => $enrollment->id,
                'status' => $attended === $lessons ? DiaryAttendanceRecord::STATUS_PRESENT : DiaryAttendanceRecord::STATUS_PARTIAL,
                'attended_lessons' => $attended,
            ]);
        }

        DiaryAttendanceRecord::query()->create([
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $firstPeriod->id,
            'teacher_person_id' => $teacher->person_id,
            'updated_by_person_id' => $teacher->person_id,
            'class_date' => '2026-03-12',
            'lesson_count' => 4,
        ]);

        $builder = app(StudentAttendanceCertificateBuilder::class);
        $monthly = $builder->build(
            $enrollment->fresh(),
            CarbonImmutable::parse('2026-03-01'),
            CarbonImmutable::parse('2026-03-31'),
        );
        $period = $builder->build(
            $enrollment->fresh(),
            $firstPeriod->starts_at,
            $firstPeriod->ends_at,
            $firstPeriod,
        );
        $annual = $builder->build(
            $enrollment->fresh(),
            $year->starts_at,
            $year->ends_at,
        );

        $this->assertSame(2, $monthly['attendance']['lessons']);
        $this->assertSame(3, $period['attendance']['lessons']);
        $this->assertSame(6, $annual['attendance']['lessons']);
        $this->assertCount(2, $monthly['matrices']);
        $this->assertSame(
            ['Ensino Médio', 'Educação Profissional Técnica de Nível Médio'],
            $monthly['matrices']->pluck('stage')->all(),
        );
        $this->assertSame(0, $monthly['matrices']->firstWhere('course.id', $technicalCourse->id)['attendance']['lessons']);

        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-atestado-mensal@ctjj.org');
        $this->actingAs($manager)
            ->get(route('enrollments.attendance-certificate.pdf', [
                'enrollment' => $enrollment,
                'attendance_scope' => 'month',
                'attendance_month' => '2026-03',
            ]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $document = IssuedDocument::query()->latest('id')->firstOrFail();
        $this->assertSame('month', $document->payload['scope']);
        $this->assertSame(2, $document->payload['lessons']);
        $this->assertCount(2, $document->payload['matrices']);
    }

    public function test_third_bimester_and_its_months_can_be_issued_from_the_document_hub(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $period->update(['name' => 'III Bimestre', 'starts_at' => '2026-08-03', 'ends_at' => '2026-10-09']);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'terceiro-bimestre@ctjj.org');

        foreach ([
            ['attendance_scope' => 'period', 'academic_period_id' => $period->id],
            ['attendance_scope' => 'month', 'attendance_month' => '2026-08'],
            ['attendance_scope' => 'month', 'attendance_month' => '2026-09'],
            ['attendance_scope' => 'month', 'attendance_month' => '2026-10'],
        ] as $scope) {
            $redirect = $this->actingAs($manager)->get(route('document-issuance.issue', [
                'type' => 'attendance-certificate', 'target_id' => $enrollment->id, ...$scope,
            ]))->assertRedirect();
            $this->get($redirect->headers->get('Location'))->assertOk()->assertHeader('content-type', 'application/pdf');
            $document = IssuedDocument::query()->latest('id')->firstOrFail();
            $this->assertSame($scope['attendance_scope'], $document->payload['scope']);
        }
    }

    public function test_management_can_review_and_emit_student_declarations(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-declaracoes@ctjj.org');
        $manager->person->update(['full_name' => 'Diretora da Escola']);
        $manager->person->schoolRoles()->firstOrFail()->update(['position' => PersonSchoolRole::POSITION_DIRECTOR]);
        $secretary = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'secretaria-declaracoes@ctjj.org');
        $secretary->person->update(['full_name' => 'Secretária da Escola']);
        $secretary->person->schoolRoles()->firstOrFail()->update(['position' => PersonSchoolRole::POSITION_SECRETARY]);

        $enrollment->update(['final_result_status' => StudentEnrollment::FINAL_RETAINED_POINTS]);
        $completionForm = route('people.completion-attestation.create', $enrollment->person_id);
        $this->actingAs($manager)
            ->get(route('enrollments.documents', $enrollment))
            ->assertOk()
            ->assertSee('Conferência documental')
            ->assertSee('Declaração de matrícula')
            ->assertSee('Atestado de conclusão')
            ->assertSee('href="'.$completionForm.'"', false);

        $this->actingAs($manager)
            ->get(route('enrollments.enrollment-declaration.pdf', $enrollment))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $issuedDocument = IssuedDocument::query()->where('type', 'student-enrollment-declaration')->latest('id')->firstOrFail();
        $declaration = view('reports.certificates.declaration', [
            'academicYear' => $year->load('school'),
            'class' => $class->load('courses'),
            'enrollment' => $enrollment->load('student', 'courses'),
            'issuedDocument' => $issuedDocument,
            'letterhead' => PdfLetterhead::make($year->school),
            'title' => 'Declaração de matrícula',
            'statement' => 'Declaramos a matrícula do estudante.',
        ])->render();
        $this->assertStringContainsString('Diretora da Escola', $declaration);
        $this->assertStringContainsString('Secretária da Escola', $declaration);
        $this->assertStringContainsString('Direção escolar', $declaration);
        $this->assertStringContainsString('Secretaria escolar', $declaration);

        $this->actingAs($manager)
            ->get(route('enrollments.schooling-declaration.pdf', $enrollment))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($manager)
            ->get(route('enrollments.completion-declaration.pdf', $enrollment))
            ->assertRedirect($completionForm);
        $this->get($completionForm)->assertOk();
        Storage::fake('local');
        $this->post(route('people.completion-attestation.store', $enrollment->person_id), [
            'school_id' => $year->school_id, 'stage' => 'medio', 'completion_year' => 2026,
            'signature_mode' => 'physical', 'intent' => 'issue',
        ])->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame(StudentEnrollment::FINAL_RETAINED_POINTS, $enrollment->fresh()->final_result_status);

        $this->assertDatabaseHas('issued_documents', [
            'type' => 'student-enrollment-declaration',
            'person_id' => $enrollment->person_id,
        ]);
        $this->assertDatabaseHas('issued_documents', [
            'type' => 'student-schooling-declaration',
            'person_id' => $enrollment->person_id,
        ]);
        $this->assertDatabaseHas('issued_documents', [
            'type' => 'student-completion-attestation',
            'person_id' => $enrollment->person_id,
        ]);
    }

    public function test_management_can_emit_transfer_certificate_without_a_book_or_effecting_transfer(): void
    {
        $this->travelTo(Carbon::parse('2026-11-24 12:00', 'America/Cuiaba'));
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $school = $year->school;
        $renewal = ['act' => 'Ato 104/2021-CEE/MT', 'published_on' => '2021-04-30',
            'starts_on' => '2021-01-01', 'ends_on' => '2025-12-31',
            'renewal_protocol' => '1757/2025', 'renewal_filed_on' => '2025-10-23'];
        $stage = $component->course->stage;
        $school->update(['document_authorizations' => array_replace($school->document_authorizations, [
            $stage => $renewal, $stage.'_regular' => $renewal,
        ])]);
        $component->course->update(['modality' => AcademicCourse::MODALITY_REGULAR]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-atestado-transferencia@ctjj.org');

        $this->actingAs($manager)
            ->get(route('enrollments.transfer-certificate.pdf', $enrollment))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $issuedBeforeTransfer = IssuedDocument::query()->where('type', 'student-transfer-certificate')->firstOrFail();
        $this->assertNull($issuedBeforeTransfer->registration);
        $this->get(route('documents.verify', $issuedBeforeTransfer->verification_code))
            ->assertOk()->assertSee('Atestado de transferência escolar');
        $this->assertSame(StudentEnrollment::STATUS_ENROLLED, $enrollment->fresh()->status);
        $this->assertNull($enrollment->fresh()->transferred_at);
        $this->assertSame(StudentEnrollment::STATUS_ENROLLED, $issuedBeforeTransfer->payload['enrollment_status']);
        $this->assertNull($issuedBeforeTransfer->payload['transferred_at']);
        $this->assertCount(1, $issuedBeforeTransfer->payload['authorization_renewal_notices']);

        $certificateBeforeTransfer = view('reports.certificates.transfer', [
            'academicYear' => $year->load('school'),
            'class' => $class->load('courses'),
            'enrollment' => $enrollment->fresh()->load('student', 'courses', 'transferredBy'),
            'issuedDocument' => $issuedBeforeTransfer,
            'letterhead' => PdfLetterhead::make($year->school),
        ])->render();
        $this->assertStringNotContainsString('A emissão deste atestado não altera', $certificateBeforeTransfer);
        $this->assertStringNotContainsString('Qualquer movimentação deverá ser registrada', $certificateBeforeTransfer);
        $this->assertStringNotContainsString('a se matricular no', $certificateBeforeTransfer);
        $this->assertStringNotContainsString('Data da transferência</th>', $certificateBeforeTransfer);
        $this->assertStringContainsString('SIPE nº 1757/2025', $certificateBeforeTransfer);
        $this->assertStringContainsString('Vigência encerrada em 31/12/2025', $certificateBeforeTransfer);

        $enrollment->update([
            'status' => StudentEnrollment::STATUS_TRANSFERRED,
            'transferred_at' => '2026-04-01',
            'transferred_by_person_id' => $manager->person_id,
        ]);
        $school->update(['registry_medium' => 'physical']);

        $this->actingAs($manager)
            ->get(route('enrollments.transfer-certificate.pdf', $enrollment->fresh()))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $issuedAfterTransfer = IssuedDocument::query()->where('type', 'student-transfer-certificate')->latest('id')->firstOrFail();
        $this->assertNull($issuedAfterTransfer->registration);
        $this->assertSame(StudentEnrollment::STATUS_TRANSFERRED, $issuedAfterTransfer->payload['enrollment_status']);
        $this->assertSame('2026-04-01', $issuedAfterTransfer->payload['transferred_at']);

        $this->assertDatabaseHas('issued_documents', [
            'type' => 'student-transfer-certificate',
            'person_id' => $enrollment->person_id,
            'school_id' => $year->school_id,
        ]);

        $previousUrl = url('matriculas/'.$enrollment->id.'/atestado-transferencia');
        $this->get($previousUrl)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->post($previousUrl, [])->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertDatabaseCount('issued_documents', 4);
        $this->assertDatabaseCount('credential_registrations', 0);
        $this->assertDatabaseCount('credential_books', 0);
    }

    public function test_transfer_certificate_records_next_grade_and_formats_cpf_without_changing_enrollment(): void
    {
        $this->travelTo(Carbon::parse('2026-11-19 00:00', 'America/Cuiaba'));
        [, $year, $class, $component, $period, $enrollment] = $this->diaryScenario(['passing_points' => 6]);
        $component->course->update(['modality' => AcademicCourse::MODALITY_REGULAR]);
        $component->course->components()->create(['name' => 'Arte', 'weekly_lessons' => 1, 'active' => true]);
        $enrollment->student->update(['cpf' => '01234567890', 'school_gender' => 'Feminino']);
        $enrollment->periodConvalidations()->create([
            'academic_period_id' => $period->id, 'curriculum_component_id' => $component->id,
            'score' => 7, 'source_school' => 'Escola de origem', 'attendance_lessons' => 20, 'attendance_absences' => 1,
        ]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-proxima-serie@ctjj.org');
        $url = route('enrollments.transfer-certificate.preview', $enrollment);
        $first = $this->actingAs($manager)->get($url)->assertRedirectContains($url.'?emissao=')
            ->assertHeader('CDN-Cache-Control', 'no-store')->headers->get('Location');
        $second = $this->get($url)->assertRedirectContains($url.'?emissao=')->headers->get('Location');
        $this->assertNotSame($first, $second);
        $preview = $this->get($first)->assertOk()->assertHeader('content-type', 'application/pdf')
            ->assertHeader('CDN-Cache-Control', 'no-store');
        $this->assertStringContainsString('beaba-previa-transferencia-', $preview->headers->get('Content-Disposition'));
        $this->assertNotSame($preview->headers->get('Content-Disposition'), $this->get($second)->assertOk()->headers->get('Content-Disposition'));
        $this->assertDatabaseCount('issued_documents', 0);
        $this->get(route('enrollments.transfer-certificate.pdf', $enrollment))
            ->assertOk()->assertHeader('content-type', 'application/pdf');

        $issuedDocument = IssuedDocument::query()->where('type', 'student-transfer-certificate')->sole();
        $this->assertSame('2º ano do Ensino Médio', $issuedDocument->payload['next_grade']);
        $html = view('reports.certificates.transfer', [
            'academicYear' => $year, 'class' => $class, 'enrollment' => $enrollment,
            'issuedDocument' => $issuedDocument, 'letterhead' => PdfLetterhead::make($year->school),
        ])->render();
        $this->assertStringContainsString('A estudante está apta a se matricular no 2º ano do Ensino Médio no próximo ano letivo.', strip_tags($html));
        $this->assertStringContainsString('CPF 012.345.678-90', $html);
        $this->assertSame('01234567890', $enrollment->student->fresh()->cpf);
        $this->assertSame($enrollment->final_result_status, $enrollment->fresh()->final_result_status);
        $this->assertTrue($enrollment->fresh()->isActive());
        $this->assertSame('012.345.678-90', (new Person(['cpf' => '012.345.678-90']))->formattedCpf());
        $this->assertSame('-', (new Person)->formattedCpf());
    }

    public function test_transfer_certificate_uses_local_calendar_and_only_recognized_next_grades(): void
    {
        [, , , $component, $period, $enrollment] = $this->diaryScenario(['passing_points' => 6]);
        $enrollment->periodConvalidations()->create([
            'academic_period_id' => $period->id, 'curriculum_component_id' => $component->id,
            'score' => 8, 'source_school' => 'Escola de origem', 'attendance_lessons' => 20, 'attendance_absences' => 1,
        ]);
        $certificate = app(TransferCertificate::class);
        foreach (['2026-11-18 23:59', '2026-12-18 00:00', '2026-12-19 12:00'] as $date) {
            $this->assertNull($certificate->nextGrade($enrollment, Carbon::parse($date, 'America/Cuiaba')->utc()));
        }

        $issuedAt = Carbon::parse('2026-12-17 23:59', 'America/Cuiaba')->utc();
        foreach ([
            [AcademicCourse::STAGE_ELEMENTARY, '6º Ano', '7º ano do Ensino Fundamental'],
            [AcademicCourse::STAGE_ELEMENTARY, '8º Ano', '9º ano do Ensino Fundamental'],
            [AcademicCourse::STAGE_ELEMENTARY, '8° Ano', '9º ano do Ensino Fundamental'],
            [AcademicCourse::STAGE_ELEMENTARY, '9º Ano', '1º ano do Ensino Médio'],
            [AcademicCourse::STAGE_HIGH_SCHOOL, '2ª Série', '3º ano do Ensino Médio'],
            [AcademicCourse::STAGE_HIGH_SCHOOL, '3º Ano', null],
            [AcademicCourse::STAGE_TECHNICAL, '1º Ano', null],
        ] as [$stage, $name, $next]) {
            $component->course->update(compact('stage', 'name'));
            $this->assertSame($next, $certificate->nextGrade($enrollment->fresh(), $issuedAt), $name);
        }
    }

    public function test_transfer_certificate_only_evaluates_complete_components_without_changing_annual_closure(): void
    {
        [, $year, , $math, $first, $enrollment] = $this->diaryScenario(['passing_points' => 10]);
        $last = $year->periods()->create(['name' => '2º Bimestre', 'position' => 2,
            'starts_at' => '2026-04-11', 'ends_at' => '2026-12-18']);
        $art = $math->course->components()->create(['name' => 'Arte', 'weekly_lessons' => 1, 'active' => true]);
        $record = fn ($subject, $period, $score) => $enrollment->periodConvalidations()->create([
            'academic_period_id' => $period->id, 'curriculum_component_id' => $subject->id,
            'source_school' => 'Escola de origem', 'score' => $score,
            'attendance_lessons' => 20, 'attendance_absences' => 0,
        ]);
        $record($math, $first, 10);
        $record($art, $first, 1);
        $certificate = app(TransferCertificate::class);
        $date = Carbon::parse('2026-12-12 12:00');
        $this->assertNull($certificate->nextGrade($enrollment->fresh(), $date));

        $record($math, $last, 6);
        $this->assertSame([$math->id], $certificate->academicReport($enrollment->fresh())['annualComponents']->pluck('component.id')->all());
        $this->assertSame('2º ano do Ensino Médio', $certificate->nextGrade($enrollment->fresh(), $date));
        $this->assertSame(StudentEnrollment::FINAL_PENDING, app(StudentFinalResultCalculator::class)->calculate($enrollment->fresh())['status']);

        $finalArt = $record($art, $last, 0);
        $this->assertNull($certificate->nextGrade($enrollment->fresh(), $date));
        $finalArt->update(['score' => 9]);
        $this->assertSame('2º ano do Ensino Médio', $certificate->nextGrade($enrollment->fresh(), $date));
    }

    public function test_transfer_certificate_requires_a_complete_component_and_approval_even_after_transfer(): void
    {
        [, $year, , $component, $period, $enrollment] = $this->diaryScenario(['passing_points' => 10]);
        $last = $year->periods()->create(['name' => '2º Bimestre', 'position' => 2,
            'starts_at' => '2026-04-11', 'ends_at' => '2026-12-18']);
        $enrollment->update(['final_result_status' => StudentEnrollment::FINAL_APPROVED]);
        $data = ['curriculum_component_id' => $component->id, 'source_school' => 'Escola de origem',
            'attendance_lessons' => 20, 'attendance_absences' => 0];
        $first = $enrollment->periodConvalidations()->create(['academic_period_id' => $period->id, 'score' => 10] + $data);
        $certificate = app(TransferCertificate::class);
        $date = Carbon::parse('2026-12-12 12:00');
        $this->assertNull($certificate->nextGrade($enrollment->fresh(), $date));
        $first->update(['score' => 4]);
        $second = $enrollment->periodConvalidations()->create(['academic_period_id' => $last->id, 'score' => 4] + $data);
        $this->assertNull($certificate->nextGrade($enrollment->fresh(), $date));
        $second->update(['score' => 8, 'attendance_absences' => 18]);
        $this->assertNull($certificate->nextGrade($enrollment->fresh(), $date));
        $second->update(['attendance_absences' => 0]);
        $enrollment->update(['status' => StudentEnrollment::STATUS_TRANSFERRED, 'transferred_at' => '2026-12-11',
            'final_result_status' => StudentEnrollment::FINAL_TRANSFERRED]);
        $this->assertSame('2º ano do Ensino Médio', $certificate->nextGrade($enrollment->fresh(), $date));
        $this->assertSame(StudentEnrollment::FINAL_TRANSFERRED, $enrollment->fresh()->final_result_status);
    }

    public function test_transfer_certificate_can_confirm_missing_student_cpf_without_a_book(): void
    {
        [, $year, , $component, , $enrollment] = $this->diaryScenario();
        $component->course->update(['modality' => AcademicCourse::MODALITY_REGULAR]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-transferencia-sem-cpf@ctjj.org');
        $enrollment->student->update(['cpf' => null]);
        $enrollment->student->contacts()->create([
            'name' => 'Mãe do Estudante', 'relationship_type' => PersonContact::TYPE_MOTHER, 'cpf' => '12345678909',
        ]);

        $this->actingAs($manager)->followingRedirects()->get(route('enrollments.transfer-certificate.preview', $enrollment))
            ->assertOk()->assertSee('Visualizar prévia');
        $this->followingRedirects()->get(route('enrollments.transfer-certificate.preview', ['enrollment' => $enrollment, 'confirm_missing_student_cpf' => 1]))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get(route('enrollments.transfer-certificate.pdf', $enrollment))
            ->assertOk()->assertSee('Confirmo a emissão sem CPF do estudante')->assertDontSee('Referência do livro físico');
        $this->assertDatabaseCount('issued_documents', 0);
        $this->get(route('enrollments.transfer-certificate.pdf', ['enrollment' => $enrollment, 'confirm_missing_student_cpf' => 1]))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertDatabaseCount('issued_documents', 1);
        $this->assertDatabaseCount('credential_registrations', 0);
    }

    public function test_management_can_convalidate_partial_period_result_for_transfer_student(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao.convalidacao@ctjj.org');

        $this->actingAs($manager)
            ->post(route('enrollments.convalidations.store', $enrollment), [
                'academic_period_id' => $period->id,
                'curriculum_component_id' => $component->id,
                'score' => '7,0',
                'attendance_lessons' => 10,
                'attendance_absences' => 2,
                'attendance_justified_absences' => 1,
                'source_school' => 'Escola de origem',
                'convalidated_at' => '2026-03-01',
                'notes' => 'Resultado parcial apresentado na matrícula.',
            ])
            ->assertRedirect(route('enrollments.report-card.show', $enrollment));

        $saved = $enrollment->periodConvalidations()->sole();
        $this->get(route('enrollments.origin-sheet', $enrollment))
            ->assertOk()->assertSee('Ficha da escola de origem')->assertSee('value="Escola de origem"', false);
        $this->assertDatabaseCount('diary_attendance_records', 0);
        $this->actingAs($teacher)->post(route('enrollments.convalidations.store', $enrollment), [])->assertForbidden();
        $this->actingAs($manager)->post(route('enrollments.convalidations.store', $enrollment), [
            'academic_period_id' => $period->id, 'curriculum_component_id' => $component->id,
            'score' => 7, 'attendance_lessons' => 1, 'attendance_absences' => 2,
        ])->assertSessionHasErrors('attendance_absences');

        $report = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $componentReport = $report['periodReports']->first()['components']->first();

        $this->assertSame(7.0, $componentReport['average']['value']);
        $this->assertTrue($componentReport['average']['complete']);
        $this->assertSame('convalidated', $componentReport['average']['source']);
        $this->assertSame(10, $componentReport['attendance']['lessons']);
        $this->assertSame(2, $componentReport['attendance']['absent']);
        $this->assertSame(1, $componentReport['attendance']['justified']);
        $this->assertSame(90.0, $componentReport['attendance']['percentage']);
        $this->assertDatabaseHas('student_period_convalidations', [
            'student_enrollment_id' => $enrollment->id,
            'score' => 7.0,
            'attendance_lessons' => 10,
            'attendance_absences' => 2,
            'attendance_justified_absences' => 1,
        ]);
    }

    public function test_grade_entry_displays_all_students_without_pagination(): void
    {
        [$teacher, , $class, $component, $period] = $this->diaryScenario();

        for ($index = 1; $index <= 10; $index++) {
            $student = Person::query()->create(['full_name' => "Estudante de Teste {$index}"]);
            $class->enrollments()->create([
                'person_id' => $student->id,
                'enrolled_at' => '2026-02-01',
                'status' => StudentEnrollment::STATUS_ENROLLED,
                'type' => StudentEnrollment::TYPE_REGULAR,
            ])->courses()->attach($component->academic_course_id);
        }

        $response = $this->actingAs($teacher)
            ->get(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]))
            ->assertOk();

        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($document);
        $grades = $xpath->query('//section[@id="section-notas"]')->item(0);
        $this->assertNotNull($grades);
        $this->assertSame(11, $xpath->query('.//tbody/tr', $grades)->length);
        $this->assertSame(11, $xpath->query('.//input[starts-with(@name, "scores[") and not(@disabled)]', $grades)->length);
        $this->assertSame(0, $xpath->query('.//*[contains(@x-data, "sgeTable(")]', $grades)->length);
    }

    public function test_management_configures_assessments_and_teacher_launches_grades_and_attendance(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-avaliacoes@ctjj.org');

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 2,
                'weights' => [2, 1],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
            ])
            ->assertRedirect(route('academic-years.periods.index', $year));

        $assessment = DiaryAssessment::query()->orderBy('id')->firstOrFail();
        $this->assertSame('Avaliação 1', $assessment->title);
        $this->assertSame(2, $assessment->weight);

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.grades.update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scores' => [
                    $assessment->id => [
                        $enrollment->id => 8.5,
                    ],
                ],
            ])
            ->assertRedirect(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]));

        $this->assertDatabaseHas('diary_assessment_results', [
            'diary_assessment_id' => $assessment->id,
            'student_enrollment_id' => $enrollment->id,
            'score' => 8.5,
        ]);

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scheduled_dates' => ['2026-03-11'],
                'page' => 1,
                'lesson_counts' => ['2026-03-11' => 3],
                'attendance' => [
                    '2026-03-11' => [$enrollment->id => [1 => '1']],
                ],
            ])
            ->assertRedirect(route('teacher-diaries.attendance', [$class, $component, 'period' => $period->id, 'page' => 1]));

        $this->assertDatabaseHas('diary_attendance_entries', [
            'student_enrollment_id' => $enrollment->id,
            'status' => DiaryAttendanceRecord::STATUS_PARTIAL,
            'attended_lessons' => 1,
        ]);
        $this->assertDatabaseHas('diary_attendance_records', [
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'lesson_count' => 3,
        ]);

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scheduled_dates' => ['2026-03-11'],
                'page' => 1,
                'lesson_counts' => ['2026-03-11' => 2],
                'attendance' => ['2026-03-11' => [$enrollment->id => [1 => '1', 2 => '1']]],
            ])
            ->assertRedirect();

        $this->assertSame(1, DiaryAttendanceRecord::query()
            ->where('school_class_id', $class->id)
            ->where('curriculum_component_id', $component->id)
            ->whereDate('class_date', '2026-03-11')
            ->count());
        $this->assertDatabaseHas('diary_attendance_records', [
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'lesson_count' => 2,
        ]);

        $this->actingAs($teacher)
            ->get(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]))
            ->assertOk()
            ->assertSee('8.5');
    }

    public function test_opening_diary_creates_missing_assessment_from_period_rule(): void
    {
        [$teacher, , $class, $component, $period, $enrollment] = $this->diaryScenario();
        $rule = $period->assessmentRules()->firstOrFail();

        $this->assertDatabaseMissing('diary_assessments', [
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id,
            'school_assessment_rule_id' => $rule->id,
        ]);

        $this->actingAs($teacher)
            ->get(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]))
            ->assertOk()
            ->assertSee('scores[');

        $assessment = DiaryAssessment::query()
            ->where('school_class_id', $class->id)
            ->where('curriculum_component_id', $component->id)
            ->where('academic_period_id', $period->id)
            ->where('school_assessment_rule_id', $rule->id)
            ->firstOrFail();

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.grades.update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scores' => [$assessment->id => [$enrollment->id => '8,5']],
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('diary_assessment_results', [
            'diary_assessment_id' => $assessment->id,
            'student_enrollment_id' => $enrollment->id,
            'score' => 8.5,
        ]);
    }

    public function test_teacher_cannot_change_school_assessment_rules(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();

        $this->actingAs($teacher)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 1,
                'weights' => [1],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
            ])
            ->assertForbidden();
    }

    public function test_management_can_configure_weighted_recovery_for_a_period(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-recuperacao@ctjj.org');

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 2,
                'weights' => [2, 1],
                'recovery_mode' => AcademicPeriod::RECOVERY_WEIGHTED,
                'recovery_weight' => 3,
            ])
            ->assertRedirect(route('academic-years.periods.index', $year));

        $this->assertDatabaseHas('academic_periods', [
            'id' => $period->id,
            'recovery_mode' => AcademicPeriod::RECOVERY_WEIGHTED,
            'recovery_weight' => 3,
        ]);
        $this->assertDatabaseHas('diary_assessments', [
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id,
            'is_recovery' => true,
            'recovery_mode' => AcademicPeriod::RECOVERY_WEIGHTED,
            'weight' => 3,
        ]);
    }

    public function test_weighted_recovery_uses_default_weight_when_period_type_is_changed(): void
    {
        [$teacher, $year, $class, $component] = $this->diaryScenario();
        $period = AcademicPeriod::query()->create([
            'academic_year_id' => $year->id,
            'name' => '2º Bimestre',
            'starts_at' => '2026-04-13',
            'ends_at' => '2026-07-08',
            'position' => 2,
        ]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-recuperacao-padrao@ctjj.org');

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'period_form_id' => $period->id,
                'assessment_count' => 2,
                'weights' => [1, 1],
                'recovery_mode' => AcademicPeriod::RECOVERY_WEIGHTED,
            ])
            ->assertRedirect(route('academic-years.periods.index', $year));

        $this->assertDatabaseHas('academic_periods', [
            'id' => $period->id,
            'recovery_mode' => AcademicPeriod::RECOVERY_WEIGHTED,
            'recovery_weight' => 1,
        ]);
        $this->assertDatabaseHas('diary_assessments', [
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id,
            'is_recovery' => true,
            'weight' => 1,
        ]);
    }

    public function test_management_can_configure_recovery_to_replace_a_specific_assessment(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-substituicao@ctjj.org');

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 2,
                'weights' => [1, 1],
                'recovery_mode' => AcademicPeriod::RECOVERY_REPLACE_ASSESSMENT,
                'recovery_replaced_position' => 2,
            ])
            ->assertRedirect(route('academic-years.periods.index', $year));

        $replacedRule = $period->fresh()->assessmentRules()->where('position', 2)->firstOrFail();
        $this->assertDatabaseHas('diary_assessments', [
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id,
            'is_recovery' => true,
            'recovery_mode' => AcademicPeriod::RECOVERY_REPLACE_ASSESSMENT,
            'recovery_replaced_rule_id' => $replacedRule->id,
        ]);
    }

    public function test_recovery_can_replace_the_lowest_launched_grade_in_the_period_average(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-menor-nota@ctjj.org');

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 2,
                'weights' => [1, 1],
                'recovery_mode' => AcademicPeriod::RECOVERY_REPLACE_LOWEST,
            ]);

        $assessments = DiaryAssessment::query()
            ->where('school_class_id', $class->id)
            ->where('curriculum_component_id', $component->id)
            ->orderBy('is_recovery')
            ->orderBy('school_assessment_rule_id')
            ->get();
        $regularAssessments = $assessments->where('is_recovery', false)->values();
        $recoveryAssessment = $assessments->firstWhere('is_recovery', true);

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.grades.update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scores' => [
                    $regularAssessments[0]->id => [$enrollment->id => 4],
                    $regularAssessments[1]->id => [$enrollment->id => 8],
                    $recoveryAssessment->id => [$enrollment->id => 9],
                ],
            ]);

        $response = $this->actingAs($teacher)
            ->get(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]));

        $this->assertSame(8.5, $response->viewData('averages')[$enrollment->id]['value']);
        $this->assertFalse($response->viewData('assessments')->first()->is_recovery);
        $this->assertTrue($response->viewData('assessments')->last()->is_recovery);
    }

    public function test_recovery_can_keep_the_greater_between_period_average_and_recovery_score(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-media-recuperacao@ctjj.org');

        foreach ([2, 3, 4] as $position) {
            $year->periods()->create([
                'name' => $position.'º Bimestre',
                'starts_at' => "2026-0{$position}-01",
                'ends_at' => "2026-0{$position}-28",
                'position' => $position,
            ]);
        }

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 2,
                'weights' => [1, 1],
                'recovery_mode' => AcademicPeriod::RECOVERY_REPLACE_PERIOD_AVERAGE,
            ])
            ->assertRedirect(route('academic-years.periods.index', $year));

        $assessments = DiaryAssessment::query()
            ->where('school_class_id', $class->id)
            ->where('curriculum_component_id', $component->id)
            ->orderBy('is_recovery')
            ->orderBy('school_assessment_rule_id')
            ->get();
        $regularAssessments = $assessments->where('is_recovery', false)->values();
        $recoveryAssessment = $assessments->firstWhere('is_recovery', true);

        $this->actingAs($teacher)->put(route('teacher-diaries.grades.update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'scores' => [
                $regularAssessments[0]->id => [$enrollment->id => 4],
                $regularAssessments[1]->id => [$enrollment->id => 5],
            ],
        ]);

        $average = $this->actingAs($teacher)
            ->get(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]))
            ->viewData('averages')[$enrollment->id];
        $this->assertSame(4.5, $average['regular_value']);
        $this->assertSame(6.0, $average['period_passing_score']);
        $this->assertTrue($average['recovery_required']);
        $this->assertTrue($average['complete']);

        $this->actingAs($teacher)->put(route('teacher-diaries.grades.update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'scores' => [$recoveryAssessment->id => [$enrollment->id => 3]],
        ]);
        $average = $this->actingAs($teacher)
            ->get(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]))
            ->viewData('averages')[$enrollment->id];
        $this->assertSame(4.5, $average['value']);
        $this->assertFalse($average['recovery_applied']);

        $this->actingAs($teacher)->put(route('teacher-diaries.grades.update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'scores' => [$recoveryAssessment->id => [$enrollment->id => 8]],
        ]);
        $average = $this->actingAs($teacher)
            ->get(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]))
            ->viewData('averages')[$enrollment->id];
        $this->assertSame(4.5, $average['regular_value']);
        $this->assertSame(8.0, $average['recovery_value']);
        $this->assertSame(8.0, $average['value']);
        $this->assertTrue($average['recovery_applied']);
        $this->assertTrue($average['complete']);
    }

    public function test_period_average_is_rounded_to_the_nearest_half_point(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-arredondamento@ctjj.org');

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 1,
                'weights' => [1],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
            ]);

        $assessment = DiaryAssessment::query()->firstOrFail();
        $this->actingAs($teacher)
            ->put(route('teacher-diaries.grades.update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scores' => [$assessment->id => [$enrollment->id => 8.3]],
            ]);

        $response = $this->actingAs($teacher)
            ->get(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]));

        $this->assertSame(8.5, $response->viewData('averages')[$enrollment->id]['value']);
    }

    public function test_content_attendance_and_grades_can_be_confirmed_and_reopened_by_management(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-fechamento@ctjj.org');

        $this->actingAs($manager)->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
            'assessment_count' => 1,
            'weights' => [1],
            'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
        ]);
        $assessment = DiaryAssessment::query()->firstOrFail();

        $this->actingAs($teacher)->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'scheduled_dates' => ['2026-03-11'],
            'page' => 1,
            'lesson_counts' => ['2026-03-11' => 1],
            'attendance' => ['2026-03-11' => [$enrollment->id => [1 => '1']]],
        ]);
        $this->actingAs($teacher)->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'selected_dates' => ['2026-03-11'],
            'contents' => ['2026-03-11' => 'Revisão de equações do primeiro grau.'],
        ]);
        $this->actingAs($teacher)->put(route('teacher-diaries.grades.update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'scores' => [$assessment->id => [$enrollment->id => 8]],
        ]);

        $this->actingAs($teacher)->post(route('teacher-diaries.confirmation.confirm', [$class, $component]), [
            'academic_period_id' => $period->id,
        ])->assertRedirect(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]));

        $this->assertDatabaseHas('diary_period_confirmations', [
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id,
            'confirmed' => true,
        ]);

        $this->actingAs($teacher)->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'starts_at' => '2026-03-11',
            'ends_at' => '2026-03-11',
            'contents' => ['2026-03-11' => 'Ajuste posterior.'],
        ])->assertSessionHasErrors('academic_period_id');

        $this->actingAs($manager)->put(route('teacher-diaries.grades.update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'scores' => [$assessment->id => [$enrollment->id => 9]],
        ])->assertSessionHasNoErrors();
        $this->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'scheduled_dates' => ['2026-03-11'],
            'lesson_counts' => ['2026-03-11' => 2],
            'attendance' => ['2026-03-11' => [$enrollment->id => [1 => '1', 2 => '1']]],
        ])->assertSessionHasNoErrors();
        $this->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'selected_dates' => ['2026-03-11'],
            'contents' => ['2026-03-11' => 'Ajuste posterior pela gestão.'],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('diary_assessment_results', [
            'diary_assessment_id' => $assessment->id,
            'student_enrollment_id' => $enrollment->id,
            'score' => 9,
            'updated_by_person_id' => $manager->person_id,
        ]);
        $attendance = DiaryAttendanceRecord::query()->sole();
        $this->assertSame(2, $attendance->lesson_count);
        $this->assertSame(2, $attendance->entries()->sole()->attended_lessons);
        $this->assertSame('Ajuste posterior pela gestão.', DiaryContent::query()->sole()->content);
        $this->assertTrue(DiaryPeriodConfirmation::query()->sole()->confirmed);

        $this->actingAs($manager)->post(route('teacher-diaries.confirmation.reopen', [$class, $component]), [
            'academic_period_id' => $period->id,
            'reopen_reason' => 'Correção solicitada pela coordenação.',
        ])->assertRedirect(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]));

        $this->assertDatabaseHas('diary_period_confirmations', [
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id,
            'confirmed' => false,
        ]);
    }

    public function test_management_consolidates_period_only_after_all_diaries_are_confirmed(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-consolidacao@ctjj.org');

        $this->actingAs($manager)->post(route('academic-years.periods.diaries.consolidate', [$year, $period]))
            ->assertSessionHasErrors('period');

        $this->actingAs($manager)->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
            'assessment_count' => 1,
            'weights' => [1],
            'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
        ]);
        $assessment = DiaryAssessment::query()->firstOrFail();

        $this->actingAs($teacher)->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'scheduled_dates' => ['2026-03-11'],
            'page' => 1,
            'lesson_counts' => ['2026-03-11' => 1],
            'attendance' => ['2026-03-11' => [$enrollment->id => [1 => '1']]],
        ]);
        $this->actingAs($teacher)->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'selected_dates' => ['2026-03-11'],
            'contents' => ['2026-03-11' => 'Estudo dirigido.'],
        ]);
        $this->actingAs($teacher)->put(route('teacher-diaries.grades.update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'scores' => [$assessment->id => [$enrollment->id => 8]],
        ]);
        $this->actingAs($teacher)->post(route('teacher-diaries.confirmation.confirm', [$class, $component]), [
            'academic_period_id' => $period->id,
        ]);

        $this->actingAs($manager)->put(route('academic-years.periods.behavior.update', [$year, $period]), [
            'behavior_scores' => [$enrollment->id => 9],
        ])->assertRedirect(route('academic-years.periods.index', $year));

        $this->actingAs($manager)->post(route('academic-years.periods.diaries.consolidate', [$year, $period]))
            ->assertRedirect(route('academic-years.periods.index', $year));

        $this->assertDatabaseHas('academic_period_diary_consolidations', [
            'academic_period_id' => $period->id,
            'consolidated' => true,
            'consolidated_by_person_id' => $manager->person_id,
        ]);

        $this->actingAs($teacher)->put(route('teacher-diaries.grades.update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'scores' => [$assessment->id => [$enrollment->id => 9]],
        ])->assertSessionHasErrors('academic_period_id');

        $this->actingAs($manager)->put(route('teacher-diaries.grades.update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'scores' => [$assessment->id => [$enrollment->id => 9]],
        ])->assertSessionHasErrors('academic_period_id');

        $this->actingAs($manager)->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
            'assessment_count' => 2,
            'weights' => [1, 1],
            'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
        ])->assertSessionHasErrors('assessment_count');

        $this->actingAs($manager)->post(route('academic-years.periods.diaries.reopen', [$year, $period]), [
            'reopen_reason' => 'Correção necessária nos lançamentos.',
        ])->assertRedirect(route('academic-years.periods.index', $year));

        $this->assertDatabaseHas('academic_period_diary_consolidations', [
            'academic_period_id' => $period->id,
            'consolidated' => false,
            'reopened_by_person_id' => $manager->person_id,
        ]);
        $this->assertDatabaseHas('diary_period_confirmations', [
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id,
            'confirmed' => false,
        ]);
    }

    public function test_management_cannot_consolidate_period_without_behavior_grades(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-comportamento@ctjj.org');

        $this->actingAs($manager)->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
            'assessment_count' => 1,
            'weights' => [1],
            'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
        ]);
        $assessment = DiaryAssessment::query()->firstOrFail();

        $this->actingAs($teacher)->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'scheduled_dates' => ['2026-03-11'],
            'page' => 1,
            'lesson_counts' => ['2026-03-11' => 1],
            'attendance' => ['2026-03-11' => [$enrollment->id => [1 => '1']]],
        ]);
        $this->actingAs($teacher)->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'selected_dates' => ['2026-03-11'],
            'contents' => ['2026-03-11' => 'Estudo dirigido.'],
        ]);
        $this->actingAs($teacher)->put(route('teacher-diaries.grades.update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'scores' => [$assessment->id => [$enrollment->id => 8]],
        ]);
        $this->actingAs($teacher)->post(route('teacher-diaries.confirmation.confirm', [$class, $component]), [
            'academic_period_id' => $period->id,
        ]);

        $this->actingAs($manager)->post(route('academic-years.periods.diaries.consolidate', [$year, $period]))
            ->assertSessionHasErrors('period');

        $this->actingAs($manager)->put(route('academic-years.periods.behavior.update', [$year, $period]), [
            'behavior_scores' => [$enrollment->id => 8.5],
            'behavior_notes' => [$enrollment->id => 'Participativo.'],
        ])->assertRedirect(route('academic-years.periods.index', $year));

        $this->assertDatabaseHas('student_behavior_grades', [
            'academic_period_id' => $period->id,
            'student_enrollment_id' => $enrollment->id,
            'updated_by_person_id' => $manager->person_id,
            'score' => 8.5,
        ]);

        $this->actingAs($manager)->post(route('academic-years.periods.diaries.consolidate', [$year, $period]))
            ->assertRedirect(route('academic-years.periods.index', $year));
    }

    public function test_behavior_class_filter_lists_year_classes_and_saving_one_class_preserves_another(): void
    {
        [, $year, $class, , $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-filtro-comportamento@ctjj.org');
        $otherStudent = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $year->school_id, 'outro-estudante-filtro@ctjj.org');
        $otherClass = $year->classes()->create(['name' => '2º Ano B', 'active' => true]);
        $otherEnrollment = $otherClass->enrollments()->create([
            'person_id' => $otherStudent->person_id,
            'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);

        $this->actingAs($manager)->get(route('academic-years.periods.index', $year))
            ->assertOk()
            ->assertSeeInOrder(['id="behavior-class-filter-'.$period->id.'"', $class->name, $otherClass->name, 'Todas as turmas',
                'data-behavior-class-id="'.$class->id.'"', 'data-behavior-class-id="'.$otherClass->id.'"'], false)
            ->assertSee('value="'.$class->id.'"', false)
            ->assertSee('value="'.$otherClass->id.'"', false)
            ->assertSee('data-behavior-class-id="'.$otherClass->id.'"', false);

        $this->put(route('academic-years.periods.behavior.update', [$year, $period]), [
            'behavior_scores' => [$enrollment->id => 8, $otherEnrollment->id => 9],
        ])->assertRedirect(route('academic-years.periods.index', $year));
        $this->put(route('academic-years.periods.behavior.update', [$year, $period]), [
            'behavior_scores' => [$enrollment->id => 7],
        ])->assertRedirect(route('academic-years.periods.index', $year));

        $this->assertDatabaseHas('student_behavior_grades', [
            'academic_period_id' => $period->id,
            'student_enrollment_id' => $otherEnrollment->id,
            'score' => 9,
        ]);
    }

    public function test_period_management_screen_handles_diary_date_pendencies(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-pendencias-diario@ctjj.org');

        $this->actingAs($teacher)->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id,
            'selected_dates' => ['2026-03-11'],
            'contents' => ['2026-03-11' => 'Conteúdo lançado sem frequência.'],
        ]);

        $this->actingAs($manager)
            ->get(route('academic-years.periods.index', $year))
            ->assertOk()
            ->assertSee('conteúdo sem freq.');
    }

    public function test_teacher_can_download_diary_pdf_by_period(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();

        $this->actingAs($teacher)
            ->get(route('teacher-diaries.pdf', [$class, $component, 'period' => $period->id]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_diary_pdf_and_pending_dates_agree_before_and_after_attendance_is_recorded(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-04-02'));
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $assignment = $class->componentAssignments()->sole();
        $scope = [
            'school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id, 'class_date' => '2026-04-01',
        ];
        DiaryContent::create($scope + ['content' => 'Atividade de leitura']);
        $record = DiaryAttendanceRecord::create($scope + ['lesson_count' => 0]);
        $record->entries()->create([
            'student_enrollment_id' => $enrollment->id, 'status' => 'presente',
            'attended_lessons' => 1, 'lesson_presence' => [true],
        ]);
        $data = null;
        View::composer('reports.teacher-diary', function ($view) use (&$data): void {
            $data = $view->getData();
        });
        $this->actingAs($teacher);
        $pdf = route('teacher-diaries.pdf', [$class, $component, 'period' => $period->id]);
        $show = route('teacher-diaries.show', [$class, $component, 'period' => $period->id]);
        $expected = ['2026-04-01'];
        $this->assertSame($expected, app(DiaryPeriodStatus::class)->pending($assignment, $period)['content_without_attendance']);
        $this->get($show)->assertOk()->assertViewHas('diaryPending', fn ($pending) => $pending['content_without_attendance'] === $expected);
        $this->get($pdf)->assertOk();
        $html = view('reports.teacher-diary', $data)->render();
        $this->assertStringContainsString('Frequência pendente', $html);
        $this->assertStringNotContainsString('class="center attendance-mark"', $html);

        $record->update(['lesson_count' => 1]);
        $this->assertSame([], app(DiaryPeriodStatus::class)->pending($assignment, $period)['content_without_attendance']);
        $this->get($show)->assertOk()->assertViewHas('diaryPending', fn ($pending) => $pending['content_without_attendance'] === []);
        $this->get($pdf)->assertOk();
        $html = view('reports.teacher-diary', $data)->render();
        $this->assertStringNotContainsString('Frequência pendente', $html);
        $this->assertSame(1, substr_count($html, 'class="center attendance-mark">*</td>'));
    }

    public function test_teacher_cannot_access_unapproved_year_diary(): void
    {
        [$teacher, $year, $class, $component] = $this->diaryScenario(['approved_at' => null]);

        $this->actingAs($teacher)
            ->get(route('teacher-diaries.show', [$class, $component]))
            ->assertForbidden();
    }

    public function test_diary_requires_dates_inside_period_and_calls_on_school_days(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scheduled_dates' => ['2026-03-12'],
                'page' => 1,
                'lesson_counts' => ['2026-03-12' => 1],
                'attendance' => ['2026-03-12' => [$enrollment->id => [1 => '1']]],
            ])
            ->assertSessionHasErrors('scheduled_dates');
    }

    public function test_deleting_content_date_removes_attendance_and_audits_without_saving_other_fields(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $date = '2026-03-11';
        $content = DiaryContent::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id, 'class_date' => $date, 'content' => 'Conteúdo a remover']);
        $record = DiaryAttendanceRecord::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id, 'class_date' => $date, 'lesson_count' => 2]);
        $entry = $record->entries()->create(['student_enrollment_id' => $enrollment->id, 'status' => 'presente', 'attended_lessons' => 2]);
        $other = DiaryContent::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id, 'class_date' => '2026-03-18', 'content' => 'Preservar']);
        $otherPeriod = $year->periods()->create(['name' => 'Outro período', 'position' => 2, 'starts_at' => '2026-04-11', 'ends_at' => '2026-06-30']);
        $otherPeriodRecord = DiaryAttendanceRecord::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $otherPeriod->id, 'class_date' => '2026-05-20', 'lesson_count' => 1]);
        $this->actingAs($teacher)->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id, 'delete_dates' => [$date],
            'contents' => [$date => 'Não recriar', '2026-03-18' => str_repeat('x', 6000)],
        ])->assertSessionHasNoErrors()->assertRedirect();
        foreach ([$content, $record, $entry] as $deleted) {
            $this->assertModelMissing($deleted);
            $this->assertDatabaseHas('audit_logs', ['auditable_type' => $deleted::class, 'auditable_id' => $deleted->id,
                'action' => 'deleted', 'actor_person_id' => $teacher->person_id, 'school_id' => $year->school_id]);
        }
        $this->assertSame('Preservar', $other->fresh()->content);
        $this->assertModelExists($otherPeriodRecord);
        $this->assertSame(1, AuditLog::where('auditable_type', DiaryContent::class)->where('auditable_id', $content->id)->where('action', 'created')->count());
        $this->get(route('teacher-diaries.contents', [$class, $component, 'period' => $period->id]))
            ->assertOk()->assertDontSee('name="contents['.$date.']"', false)->assertSee('Restaurar data');
        $this->get(route('teacher-diaries.attendance', [$class, $component, 'period' => $period->id]))
            ->assertOk()->assertDontSee('name="lesson_counts['.$date.']"', false);
    }

    public function test_empty_scheduled_date_can_be_removed_and_restored_without_recovering_deleted_records(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $component->update(['weekly_lessons' => 1]);
        $date = '2026-03-11';
        $assignment = SchoolClassComponent::where('school_class_id', $class->id)->firstOrFail();
        $before = app(DiaryListSummary::class)->forAssignments(collect([$assignment]))->get($assignment->id)['planned'];
        $this->actingAs($teacher)->get(route('teacher-diaries.contents', [$class, $component, 'period' => $period->id]))
            ->assertOk()->assertSee('form="delete-content-date-'.$date.'"', false)->assertSee('frequências associadas');
        $this->put(route('teacher-diaries.contents.update', [$class, $component]), ['academic_period_id' => $period->id, 'delete_dates' => [$date]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(1, DiaryExcludedDate::count());
        $after = app(DiaryListSummary::class)->forAssignments(collect([$assignment]))->get($assignment->id)['planned'];
        $this->assertSame($before - 1, $after);
        // Um formulário antigo não pode recriar os registros da data removida.
        $this->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id, 'selected_dates' => [$date], 'contents' => [$date => 'Não recriar'],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('diary_contents', 0);
        $this->put(route('teacher-diaries.contents.update', [$class, $component]), ['academic_period_id' => $period->id, 'restore_dates' => [$date]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('diary_excluded_dates', 0);
        $this->get(route('teacher-diaries.contents', [$class, $component, 'period' => $period->id]))
            ->assertOk()->assertSee('name="contents['.$date.']"', false);
        $this->assertDatabaseCount('diary_contents', 0);
        $this->assertDatabaseCount('diary_attendance_records', 0);
    }

    public function test_manual_date_deletion_is_idempotent_and_prevents_stale_attendance(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $class->schedules()->get()->each->delete();
        $date = '2026-03-11';
        $this->actingAs($teacher)->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id, 'selected_dates' => [$date], 'contents' => [$date => 'Manual'],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('diary_contents', 1);
        for ($i = 0; $i < 2; $i++) {
            $this->put(route('teacher-diaries.contents.update', [$class, $component]), ['academic_period_id' => $period->id, 'delete_dates' => [$date]])
                ->assertSessionHasNoErrors();
        }
        $this->assertDatabaseCount('diary_excluded_dates', 1);
        $this->assertDatabaseCount('diary_contents', 0);
        $this->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), [
            'academic_period_id' => $period->id, 'starts_at' => $date, 'ends_at' => $date,
            'lesson_counts' => [$date => 1], 'attendance' => [$date => [$enrollment->id => [1 => '1']]],
        ]);
        $this->assertDatabaseCount('diary_attendance_records', 0);
        $this->get(route('teacher-diaries.contents', [$class, $component, 'period' => $period->id, 'dates' => $date]))
            ->assertOk()->assertDontSee('name="contents['.$date.']"', false);
    }

    public function test_date_deletion_rejects_foreign_dates_and_confirmed_periods(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $this->actingAs($teacher)->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id, 'delete_dates' => ['2026-05-20'],
        ])->assertSessionHasErrors('delete_dates');
        $this->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id, 'delete_dates' => ['2026-03-11'], 'restore_dates' => ['2026-03-11'],
        ])->assertSessionHasErrors();
        DiaryPeriodConfirmation::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id, 'confirmed' => true, 'confirmed_by_person_id' => $teacher->person_id]);
        $this->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id, 'delete_dates' => ['2026-03-11'],
        ])->assertSessionHasErrors('academic_period_id');
        $this->assertDatabaseCount('diary_excluded_dates', 0);
    }

    public function test_only_authorized_diary_users_can_delete_dates(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $otherTeacher = $this->userWithRole(PersonSchoolRole::ROLE_TEACHER, $year->school_id, 'outro-docente@ctjj.org');
        $this->actingAs($otherTeacher)->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id, 'delete_dates' => ['2026-03-11'],
        ])->assertForbidden();
        $this->assertDatabaseCount('diary_excluded_dates', 0);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-diario@ctjj.org');
        $this->actingAs($manager)->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id, 'delete_dates' => ['2026-03-11'],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('diary_excluded_dates', 1);
    }

    public function test_saved_attendance_outside_current_schedule_remains_visible_and_can_be_completed_or_deleted(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        for ($day = CarbonImmutable::parse('2026-02-04'); $day->lte('2026-04-08'); $day = $day->addWeek()) {
            $year->days()->firstOrCreate(['date' => $day->startOfDay()], ['type' => CalendarDay::TYPE_SCHOOL_DAY, 'counts_as_school_day' => true]);
        }
        $date = '2026-04-09'; // Quinta-feira: o horário atual prevê somente quarta-feira.
        $year->days()->create(['date' => $date, 'type' => CalendarDay::TYPE_SCHOOL_DAY, 'counts_as_school_day' => true]);
        $record = DiaryAttendanceRecord::query()->create([
            'school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id, 'teacher_person_id' => $teacher->person_id,
            'class_date' => $date, 'lesson_count' => 2,
        ]);
        $entry = $record->entries()->create(['student_enrollment_id' => $enrollment->id, 'status' => 'presente', 'attended_lessons' => 2, 'lesson_presence' => [true, true]]);
        $assignment = SchoolClassComponent::query()->where('school_class_id', $class->id)->firstOrFail();
        $this->assertSame([$date], app(DiaryPeriodStatus::class)->pending($assignment, $period)['attendance_without_content']);

        $this->actingAs($teacher)->get(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]))
            ->assertOk()->assertSee('09/04/2026')->assertSee('focus_date=2026-04-09', false);
        $parameters = [$class, $component, 'period' => $period->id, 'focus_date' => $date];
        $this->get(route('teacher-diaries.attendance', $parameters))
            ->assertOk()->assertViewHas('page', 2)->assertSee('Fora do horário atual')
            ->assertSee('name="lesson_counts['.$date.']"', false)
            ->assertViewHas('records', fn ($records) => $records->get($date)?->lesson_count === 2);
        $this->get(route('teacher-diaries.contents', $parameters))
            ->assertOk()->assertViewHas('page', 2)->assertSee('name="contents['.$date.']"', false);

        $this->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id, 'page' => 2, 'selected_dates' => [$date],
            'contents' => [$date => 'Conteúdo da aula já realizada.'],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame([], app(DiaryPeriodStatus::class)->pending($assignment, $period)['attendance_without_content']);

        $this->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id, 'page' => 2, 'selected_dates' => [$date], 'delete_dates' => [$date],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertModelMissing($record);
        $this->assertModelMissing($entry);
        $pending = app(DiaryPeriodStatus::class)->pending($assignment, $period);
        $this->assertSame([], $pending['attendance_without_content']);
        $this->assertSame([], $pending['content_without_attendance']);
        $this->get(route('teacher-diaries.contents', $parameters))->assertOk()->assertDontSee('name="contents['.$date.']"', false);
    }

    public function test_existing_contents_remain_accessible_after_calendar_changes_without_allowing_unrecorded_dates(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        // O conteúdo existe, mas a data já não está no calendário nem no horário.
        $date = '2026-03-12';
        DiaryContent::query()->create([
            'school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id, 'class_date' => $date, 'content' => 'Aula registrada anteriormente.',
        ]);
        $otherPeriod = $year->periods()->create(['name' => '2º Bimestre', 'starts_at' => '2026-04-11', 'ends_at' => '2026-06-30', 'position' => 2]);
        DiaryContent::query()->create([
            'school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $otherPeriod->id, 'class_date' => '2026-05-07', 'content' => 'Outro bimestre.',
        ]);
        $parameters = [$class, $component, 'period' => $period->id, 'page' => 1];
        $this->actingAs($teacher)->get(route('teacher-diaries.contents', $parameters))
            ->assertOk()->assertSee('Aula registrada anteriormente.')->assertDontSee('Outro bimestre.');
        $this->get(route('teacher-diaries.attendance', $parameters))
            ->assertOk()->assertSee('name="lesson_counts['.$date.']"', false)
            ->assertDontSee('name="lesson_counts[2026-05-07]"', false);
        $this->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), [
            'academic_period_id' => $period->id, 'scheduled_dates' => [$date], 'lesson_counts' => [$date => 1],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->put(route('teacher-diaries.contents.update', [$class, $component]), [
            'academic_period_id' => $period->id, 'selected_dates' => [$date, '2026-03-13', '2026-05-07'],
            'contents' => [$date => 'Conteúdo corrigido.', '2026-03-13' => 'Data não permitida.', '2026-05-07' => 'Outro período não pode ser alterado.'],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('diary_contents', ['class_date' => $date.' 00:00:00', 'content' => 'Conteúdo corrigido.']);
        $this->assertDatabaseMissing('diary_contents', ['class_date' => '2026-03-13 00:00:00']);
        $this->assertDatabaseHas('diary_contents', ['academic_period_id' => $otherPeriod->id, 'content' => 'Outro bimestre.']);
        $this->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), [
            'academic_period_id' => $period->id, 'scheduled_dates' => ['2026-03-13'], 'lesson_counts' => ['2026-03-13' => 1],
        ])->assertSessionHasErrors('scheduled_dates');
    }

    public function test_diary_without_a_class_schedule_keeps_manual_date_selection(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $class->schedules()->each(fn ($schedule) => $schedule->delete());

        $this->actingAs($teacher)
            ->get(route('teacher-diaries.attendance', [
                $class,
                $component,
                'period' => $period->id,
                'starts_at' => '2026-03-11',
                'ends_at' => '2026-03-11',
            ]))
            ->assertOk()
            ->assertSee('Período de lançamento');

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'starts_at' => '2026-03-11',
                'ends_at' => '2026-03-11',
                'lesson_counts' => ['2026-03-11' => 2],
                'attendance' => ['2026-03-11' => [$enrollment->id => [1 => '1', 2 => '1']]],
            ])
            ->assertRedirect(route('teacher-diaries.attendance', [
                $class,
                $component,
                'period' => $period->id,
                'starts_at' => '2026-03-11',
                'ends_at' => '2026-03-11',
            ]));

        $this->assertDatabaseHas('diary_attendance_records', [
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'class_date' => '2026-03-11 00:00:00',
            'lesson_count' => 2,
        ]);

        $this->actingAs($teacher)
            ->get(route('teacher-diaries.contents', [$class, $component, 'period' => $period->id]))
            ->assertOk()
            ->assertSee('11/03');
    }

    public function test_only_management_can_register_absence_justifications_for_an_enrollment(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao@ctjj.org');

        $payload = [
            'student_enrollment_id' => $enrollment->id,
            'starts_at' => '2026-03-10',
            'ends_at' => '2026-03-11',
            'reason' => 'Atestado médico apresentado.',
        ];

        $this->actingAs($teacher)
            ->post(route('attendance-justifications.store'), $payload)
            ->assertForbidden();

        $this->actingAs($manager)
            ->post(route('attendance-justifications.store'), $payload)
            ->assertRedirect(route('attendance-justifications.index', ['school' => $year->school_id, 'year' => $year->id, 'class' => $class->id]));

        $this->assertDatabaseHas('diary_attendance_justifications', [
            'student_enrollment_id' => $enrollment->id,
            'reason' => 'Atestado médico apresentado.',
            'granted_by_person_id' => $manager->person_id,
            'attendance_effect' => 'documented',
        ]);

        $this->assertSame(1, DiaryAttendanceJustification::query()->count());
        $this->assertFalse(DiaryAttendanceJustification::sole()->appliesTo('2026-03-10'));
        $this->post(route('attendance-justifications.store'), $payload + ['attendance_effect' => 'compensated'])
            ->assertSessionHasErrors('attendance_basis');
        $this->post(route('attendance-justifications.store'), $payload + [
            'attendance_effect' => 'compensated', 'attendance_basis' => 'Atividades domiciliares cumpridas, protocolo de teste 1.',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(DiaryAttendanceJustification::where('attendance_effect', 'compensated')->sole()->appliesTo('2026-03-10'));
    }

    public function test_absence_justifications_filter_by_school_year_and_class(): void
    {
        [, $year, $class, , , $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'filtros-justificativas@ctjj.org');
        $otherClass = $year->classes()->create(['name' => '1º Ano B', 'active' => true]);
        $otherClass->courses()->attach($class->courses()->firstOrFail());
        $otherStudent = Person::query()->create(['full_name' => 'Estudante da Turma B', 'active' => true]);
        $otherEnrollment = $otherClass->enrollments()->create([
            'person_id' => $otherStudent->id, 'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED, 'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $previousYear = $year->school->academicYears()->create([
            'name' => 'Ano anterior', 'reference_year' => 2025, 'starts_at' => '2025-01-20',
            'ends_at' => '2025-12-18', 'active' => true,
        ]);
        $previousClass = $previousYear->classes()->create(['name' => 'Turma antiga', 'active' => true]);
        $previousEnrollment = $previousClass->enrollments()->create([
            'person_id' => $otherStudent->id, 'enrolled_at' => '2025-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED, 'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        foreach ([
            [$enrollment, 'Motivo da turma A', '2026-03-10'],
            [$otherEnrollment, 'Motivo da turma B', '2026-03-11'],
            [$previousEnrollment, 'Motivo do ano anterior', '2025-03-11'],
        ] as [$target, $reason, $date]) {
            DiaryAttendanceJustification::query()->create([
                'student_enrollment_id' => $target->id, 'starts_at' => $date,
                'ends_at' => $date, 'reason' => $reason,
                'granted_by_person_id' => $manager->person_id,
            ]);
        }

        $this->actingAs($manager)->get(route('attendance-justifications.index', [
            'school' => $year->school_id, 'year' => $year->id, 'class' => $class->id,
        ]))->assertOk()
            ->assertSee('Motivo da turma A')
            ->assertDontSee('Motivo da turma B')
            ->assertDontSee('Motivo do ano anterior')
            ->assertSee('Criada por')
            ->assertSee('Última alteração')
            ->assertSee('Alterações');

        $this->get(route('attendance-justifications.index', [
            'school' => $year->school_id, 'year' => $year->id,
        ]))->assertOk()->assertSee('Motivo da turma A')->assertSee('Motivo da turma B')->assertDontSee('Motivo do ano anterior');

        $otherSchool = School::query()->create($this->officialSchoolData(['name' => 'Outra escola']));
        $otherYear = $otherSchool->academicYears()->create([
            'name' => 'Ano letivo', 'reference_year' => 2026, 'starts_at' => '2026-01-20',
            'ends_at' => '2026-12-18', 'active' => true,
        ]);
        $unrelatedClass = $otherYear->classes()->create(['name' => 'Turma de outra escola', 'active' => true]);
        $unrelatedEnrollment = $unrelatedClass->enrollments()->create([
            'person_id' => $otherStudent->id, 'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED, 'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        DiaryAttendanceJustification::query()->create([
            'student_enrollment_id' => $unrelatedEnrollment->id, 'starts_at' => '2026-03-10',
            'ends_at' => '2026-03-10', 'reason' => 'Motivo de outra escola',
        ]);
        $this->get(route('attendance-justifications.index', ['school' => $otherSchool->id]))
            ->assertOk()->assertDontSee('Motivo de outra escola');

        $otherClass->update(['active' => false]);
        $this->get(route('attendance-justifications.index', ['school' => $year->school_id]))
            ->assertOk()->assertDontSee('Motivo da turma B');
        $this->post(route('attendance-justifications.store'), [
            'student_enrollment_id' => $otherEnrollment->id, 'starts_at' => '2026-03-12',
            'ends_at' => '2026-03-12', 'reason' => 'Não autorizado',
        ])->assertForbidden();
    }

    public function test_absence_justifications_paginate_without_losing_filters(): void
    {
        [, $year, $class, , , $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'paginas-justificativas@ctjj.org');

        for ($day = 1; $day <= 21; $day++) {
            $date = sprintf('2026-03-%02d', $day);
            DiaryAttendanceJustification::query()->create([
                'student_enrollment_id' => $enrollment->id,
                'starts_at' => $date, 'ends_at' => $date,
                'reason' => sprintf('Justificativa %02d', $day),
            ]);
        }

        $filters = ['school' => $year->school_id, 'year' => $year->id, 'class' => $class->id];
        $this->actingAs($manager)->get(route('attendance-justifications.index', $filters))
            ->assertOk()
            ->assertSee('21 justificativas')
            ->assertSee('Justificativa 21')
            ->assertDontSee('Justificativa 01')
            ->assertSee('nextPage', false)
            ->assertSee('wire:model.live="filters.year"', false)
            ->assertSee('wire:model.live="filters.class"', false);
        $this->get(route('attendance-justifications.index', $filters + ['page' => 2]))
            ->assertOk()
            ->assertSee('Justificativa 11')
            ->assertDontSee('Justificativa 21');
        $this->get(route('attendance-justifications.index', $filters + ['page' => 3]))
            ->assertOk()
            ->assertSee('Justificativa 01')
            ->assertDontSee('Justificativa 11');
    }

    public function test_management_can_edit_absence_justification_and_see_its_edit_history(): void
    {
        [$teacher, $year, $class, , , $enrollment] = $this->diaryScenario();
        $creator = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'criador-justificativas@ctjj.org');
        $editor = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'editor-justificativas@ctjj.org');
        $lastEditor = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'ultimo-editor-justificativas@ctjj.org');
        $justification = DiaryAttendanceJustification::query()->create([
            'student_enrollment_id' => $enrollment->id,
            'starts_at' => '2026-03-10', 'ends_at' => '2026-03-11',
            'reason' => 'Atestado inicial', 'granted_by_person_id' => $creator->person_id,
        ]);
        $payload = [
            'student_enrollment_id' => $enrollment->id,
            'starts_at' => '2026-03-11', 'ends_at' => '2026-03-11',
            'reason' => 'Atestado corrigido',
        ];

        $this->actingAs($teacher)->get(route('attendance-justifications.edit', $justification))->assertForbidden();
        $this->put(route('attendance-justifications.update', $justification), $payload)->assertForbidden();
        $this->actingAs($editor)->get(route('attendance-justifications.edit', $justification))
            ->assertOk()->assertSee('Atestado inicial');
        $this->put(route('attendance-justifications.update', $justification), $payload)
            ->assertRedirect(route('attendance-justifications.index', ['school' => $year->school_id, 'year' => $year->id, 'class' => $class->id]));
        $this->assertDatabaseHas('diary_attendance_justifications', [
            'id' => $justification->id, 'reason' => 'Atestado corrigido',
            'granted_by_person_id' => $creator->person_id,
            'updated_by_person_id' => $editor->person_id,
            'modification_count' => 1,
        ]);
        $this->put(route('attendance-justifications.update', $justification), $payload)->assertRedirect();
        $this->assertSame(1, $justification->fresh()->modification_count);
        $this->actingAs($lastEditor)->put(route('attendance-justifications.update', $justification), array_merge($payload, [
            'reason' => 'Atestado revisado novamente',
        ]))->assertRedirect();
        $this->assertDatabaseHas('diary_attendance_justifications', [
            'id' => $justification->id, 'modification_count' => 2,
            'updated_by_person_id' => $lastEditor->person_id,
        ]);
        $this->get(route('attendance-justifications.index', ['school' => $year->school_id]))
            ->assertOk()->assertSee($creator->person->full_name)->assertSee($lastEditor->person->full_name)->assertSee('Atestado revisado novamente');

        $correctStudent = Person::query()->create(['full_name' => 'Estudante correto', 'active' => true]);
        $correctEnrollment = $class->enrollments()->create([
            'person_id' => $correctStudent->id, 'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED, 'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $this->put(route('attendance-justifications.update', $justification), array_merge($payload, [
            'student_enrollment_id' => $correctEnrollment->id,
            'reason' => 'Atestado vinculado ao estudante correto',
        ]))->assertRedirect();
        $this->assertDatabaseHas('diary_attendance_justifications', [
            'id' => $justification->id, 'student_enrollment_id' => $correctEnrollment->id,
            'modification_count' => 3, 'granted_by_person_id' => $creator->person_id,
        ]);

        $otherSchool = School::query()->create($this->officialSchoolData(['name' => 'Escola sem acesso']));
        $otherYear = $otherSchool->academicYears()->create([
            'name' => 'Ano letivo', 'reference_year' => 2026, 'starts_at' => '2026-01-20',
            'ends_at' => '2026-12-18', 'active' => true,
        ]);
        $otherClass = $otherYear->classes()->create(['name' => 'Turma alheia', 'active' => true]);
        $otherEnrollment = $otherClass->enrollments()->create([
            'person_id' => $enrollment->person_id, 'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED, 'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $this->put(route('attendance-justifications.update', $justification), array_merge($payload, ['student_enrollment_id' => $otherEnrollment->id]))
            ->assertForbidden();
        $this->put(route('attendance-justifications.update', $justification), array_merge($payload, ['starts_at' => '2026-01-01']))
            ->assertSessionHasErrors('starts_at');
        $this->assertSame(3, $justification->fresh()->modification_count);
    }

    public function test_only_administrators_can_see_and_edit_closed_year_absence_justifications(): void
    {
        [, $year, $class, , , $enrollment] = $this->diaryScenario();
        $administrator = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR, $year->school_id, 'admin-justificativas@ctjj.org');
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-ano-fechado@ctjj.org');
        $justification = DiaryAttendanceJustification::query()->create([
            'student_enrollment_id' => $enrollment->id, 'starts_at' => '2026-03-11',
            'ends_at' => '2026-03-11', 'reason' => 'Atestado de ano encerrado',
        ]);
        $year->update(['closed_at' => now(), 'active' => false]);
        $class->update(['active' => false]);

        $this->actingAs($administrator)->get(route('attendance-justifications.index', [
            'school' => $year->school_id, 'year' => $year->id, 'class' => $class->id,
        ]))->assertOk()
            ->assertSee('Atestado de ano encerrado')
            ->assertSee(route('attendance-justifications.edit', $justification), false);
        $this->get(route('attendance-justifications.edit', $justification))->assertOk();
        $this->put(route('attendance-justifications.update', $justification), [
            'student_enrollment_id' => $enrollment->id, 'starts_at' => '2026-03-11',
            'ends_at' => '2026-03-11', 'reason' => 'Correção administrativa',
        ])->assertRedirect();
        $this->assertSame(1, $justification->fresh()->modification_count);

        $this->actingAs($manager)->get(route('attendance-justifications.index', ['school' => $year->school_id]))
            ->assertOk()->assertDontSee('Correção administrativa');
        $this->get(route('attendance-justifications.edit', $justification))->assertForbidden();
    }

    public function test_teacher_can_issue_approval_overview_only_for_assigned_components(): void
    {
        [$teacher, $year, $class, $component] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'panorama@ctjj.org');
        $otherComponent = $component->course->components()->create(['name' => 'História', 'active' => true]);
        $otherTeacher = $this->userWithRole(PersonSchoolRole::ROLE_TEACHER, $year->school_id, 'outro-panorama@ctjj.org');
        SchoolClassComponent::query()->create([
            'school_class_id' => $class->id, 'curriculum_component_id' => $otherComponent->id,
            'teacher_person_id' => $otherTeacher->person_id, 'active' => true,
        ]);
        $teacher->person->schoolRoles()->create(['school_id' => $year->school_id, 'role' => PersonSchoolRole::ROLE_MANAGER, 'active' => true]);
        $teacher->update(['preferred_role_view' => PersonSchoolRole::ROLE_TEACHER]);
        $unassignedClass = $year->classes()->create(['name' => 'Turma não atribuída', 'active' => true]);
        $unassignedClass->componentAssignments()->create([
            'curriculum_component_id' => $component->id, 'teacher_person_id' => $otherTeacher->person_id, 'active' => true,
        ]);
        $url = route('classes.approval-overview.pdf', $class);
        $componentIds = [];
        View::composer('reports.class-approval-overview', function ($view) use (&$componentIds): void {
            $componentIds = $view->getData()['reports']->flatMap(fn (array $report) => $report['annualComponents']->pluck('component.id'))->unique()->values()->all();
        });
        $this->actingAs($teacher)->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame([$component->id], $componentIds);
        $this->get(route('classes.approval-overview.pdf', $unassignedClass))->assertForbidden();
        $shortcut = route('document-issuance.index', ['type' => 'class-approval-overview']);
        $this->get(route('teacher-diaries.index'))->assertOk()->assertSee('href="'.$shortcut.'"', false);
        $response = $this->get($shortcut)->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//select[@id="document-type"]/optgroup/option[@value="class-approval-overview" and @selected]')->length);
        $this->getJson(route('document-issuance.targets', ['type' => 'class-approval-overview']))
            ->assertOk()->assertJsonCount(1, 'targets')->assertJsonPath('targets.0.id', $class->id);
        $this->get(route('document-issuance.issue', [
            'type' => 'class-approval-overview', 'target_id' => $unassignedClass->id,
        ]))->assertNotFound();
        $this->get(route('document-issuance.issue', [
            'type' => 'class-approval-overview', 'target_id' => $class->id,
        ]))->assertRedirectContains($url);
        $this->actingAs($manager)->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertEqualsCanonicalizing([$component->id, $otherComponent->id], $componentIds);
        $this->assertDatabaseHas('issued_documents', ['type' => 'class-approval-overview', 'school_id' => $year->school_id]);
        $this->actingAs($manager)->get(route('document-issuance.index'))->assertOk()->assertSee('value="class-approval-overview"', false);
        $this->actingAs($manager)->get(route('document-issuance.issue', [
            'type' => 'class-approval-overview', 'target_id' => $class->id,
        ]))->assertRedirectContains($url);
    }

    public function test_origin_sheet_accepts_absences_without_grade_or_total_lessons(): void
    {
        [, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $enrollment->update(['enrolled_at' => '2026-07-01']);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'ficha-faltas@ctjj.org');
        $this->actingAs($manager)->post(route('enrollments.origin-sheet.store', $enrollment), [
            'source_school' => 'Escola anterior', 'convalidated_at' => '2026-07-01', 'sheet_complete' => 1,
            'rows' => [$period->id.'_'.$component->id => ['attendance_absences' => 2, 'attendance_justified_absences' => 1]],
        ])->assertSessionHasNoErrors();

        $record = $enrollment->periodConvalidations()->sole();
        $this->assertNull($record->score);
        $this->assertNull($record->attendance_lessons);
        $report = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $this->assertNull($report['annualAttendance']['percentage']);
        $this->assertSame(2, $report['annualAttendance']['absent']);
        $this->assertSame(1, $report['annualAttendance']['justified']);
        $this->assertDatabaseCount('diary_attendance_records', 0);
        $this->get(route('enrollments.origin-sheet', $enrollment))->assertOk()->assertDontSee('[attendance_lessons]', false);
        DiaryAttendanceRecord::create(['academic_period_id' => $period->id, 'curriculum_component_id' => $component->id,
            'school_class_id' => $class->id, 'class_date' => '2026-03-11', 'lesson_count' => 10]);
        $report = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $this->assertSame(10, $report['annualAttendance']['lessons']);
        $this->assertSame(2, $report['annualAttendance']['absent']);
        $this->assertSame(1, $report['annualAttendance']['justified']);
        $this->assertSame(90.0, $report['annualAttendance']['percentage']);
        $this->assertNull($record->fresh()->attendance_lessons);
        $this->assertDatabaseCount('diary_attendance_entries', 0);
    }

    public function test_teacher_can_issue_only_own_person_record_in_teacher_view(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $otherStudent = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $year->school_id, 'fora-da-turma@ctjj.org');
        $teacher->person->schoolRoles()->create([
            'school_id' => $year->school_id,
            'role' => PersonSchoolRole::ROLE_MANAGER,
            'active' => true,
        ]);
        $teacher->update(['preferred_role_view' => PersonSchoolRole::ROLE_TEACHER]);

        $this->actingAs($teacher)->get(route('document-issuance.index'))
            ->assertOk()->assertSee('value="person-record"', false);
        $this->getJson(route('document-issuance.targets', ['type' => 'person-record']))
            ->assertOk()->assertJsonCount(1, 'targets')
            ->assertJsonPath('targets.0.id', $teacher->person_id);
        $this->getJson(route('document-issuance.targets', [
            'type' => 'person-record', 'school_id' => $year->school_id,
        ]))->assertOk()->assertJsonCount(1, 'targets');

        $this->get(route('document-issuance.issue', [
            'type' => 'person-record', 'target_id' => $teacher->person_id,
        ]))->assertRedirectContains(route('people.pdf', $teacher->person_id));
        $this->get(route('people.pdf', $teacher->person_id))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get(route('document-issuance.issue', [
            'type' => 'person-record', 'target_id' => $enrollment->person_id,
        ]))->assertNotFound();
        $this->get(route('people.pdf', $enrollment->person_id))->assertForbidden();
        $this->get(route('document-issuance.issue', [
            'type' => 'person-record', 'target_id' => $otherStudent->person_id,
        ]))->assertNotFound();
        $this->get(route('people.pdf', $otherStudent->person_id))->assertForbidden();
    }

    public function test_teacher_dashboard_links_to_todays_classes_and_diaries_with_pending_entries(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-11 12:00:00', 'America/Cuiaba'));
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $otherComponent = $component->course->components()->create(['name' => 'Português', 'active' => true]);
        SchoolClassComponent::query()->create([
            'school_class_id' => $class->id, 'curriculum_component_id' => $otherComponent->id,
            'teacher_person_id' => $teacher->person_id, 'active' => true,
        ]);
        $year->classes()->create(['name' => 'Turma de outro docente', 'active' => true]);
        DiaryAttendanceRecord::query()->create([
            'school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id, 'class_date' => '2026-03-11', 'lesson_count' => 2,
        ]);

        $this->actingAs($teacher)->get(route('dashboard'))->assertOk()
            ->assertViewHas('teacherOverview', fn (array $overview): bool => $overview['classesToday']->count() === 1
                && $overview['pending']->count() === 1 && $overview['pending']->first()['period']->is($period))
            ->assertSee('Minhas aulas de hoje')
            ->assertSee(route('teacher-diaries.attendance', [$class, $component]))
            ->assertSee(route('teacher-diaries.contents', [$class, $component]))
            ->assertSee(route('teacher-diaries.show', [$class, $component]))
            ->assertDontSee('Turma de outro docente');
    }

    public function test_management_can_issue_individual_progress_report_but_teacher_cannot(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'situacao@ctjj.org');
        $url = route('enrollments.progress.pdf', $enrollment);

        foreach (['2026-03-11', '2026-03-12'] as $date) {
            $record = DiaryAttendanceRecord::query()->create([
                'school_class_id' => $class->id,
                'curriculum_component_id' => $component->id,
                'academic_period_id' => $period->id,
                'class_date' => $date,
                'lesson_count' => 2,
            ]);
            $record->entries()->create([
                'student_enrollment_id' => $enrollment->id,
                'status' => DiaryAttendanceRecord::STATUS_ABSENT,
                'attended_lessons' => 0,
            ]);
        }
        DiaryAttendanceJustification::query()->create([
            'student_enrollment_id' => $enrollment->id,
            'starts_at' => '2026-03-11',
            'ends_at' => '2026-03-11',
            'reason' => 'Atestado médico',
            'granted_by_person_id' => $manager->person_id,
        ]);

        $report = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $summary = app(StudentProgressSummary::class)->fromReport($report);
        $this->assertSame(4, $summary['raw_absences']);
        $this->assertSame(2, $summary['justified_absences']);
        $this->assertSame(200, $summary['raw_absence_minutes']);
        $this->assertSame(100, $summary['justified_minutes']);
        $this->assertSame(100, $summary['absence_minutes']);
        $this->assertSame(2300, $summary['remaining_absence_minutes']);
        $this->assertSame(200, $summary['components'][0]['raw_absence_minutes']);

        $this->actingAs($teacher)->get($url)->assertForbidden();
        $this->getJson(route('document-issuance.targets', ['type' => 'student-progress']))->assertUnprocessable();

        $otherSchool = School::query()->create($this->officialSchoolData(['name' => 'Outra escola']));
        $otherManager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $otherSchool->id, 'outra-situacao@ctjj.org');
        $this->actingAs($otherManager)->get($url)->assertForbidden();
        $this->getJson(route('document-issuance.targets', ['type' => 'student-progress']))
            ->assertOk()->assertJsonCount(0, 'targets');

        $this->actingAs($manager)->get(route('document-issuance.index'))
            ->assertOk()->assertSee('value="student-progress"', false);
        $this->getJson(route('document-issuance.targets', ['type' => 'student-progress']))
            ->assertOk()->assertJsonPath('targets.0.id', $enrollment->id);
        $this->get(route('document-issuance.issue', ['type' => 'student-progress', 'target_id' => $enrollment->id]))
            ->assertRedirectContains($url);
        $this->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertDatabaseHas('issued_documents', [
            'type' => 'student-progress', 'person_id' => $enrollment->person_id,
            'school_id' => $year->school_id,
        ]);
        $html = view('reports.student-progress', [
            'report' => $report,
            'progress' => $summary,
            'issuedDocument' => IssuedDocument::query()->where('type', 'student-progress')->firstOrFail(),
            'letterhead' => PdfLetterhead::make($year->school),
        ])->render();
        $this->assertStringContainsString('Horas de falta', $html);
        $this->assertStringContainsString('3 h 20 min', $html);
        $this->assertStringNotContainsString('Abatidas:', $html);
    }

    public function test_one_justified_school_day_is_abated_from_overall_absences_across_components(): void
    {
        [, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $second = $component->course->components()->create([
            'name' => 'Biologia', 'workload_hours' => 80, 'active' => true,
        ]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'atestados@ctjj.org');

        foreach ([$component, $second] as $subject) {
            $record = DiaryAttendanceRecord::query()->create([
                'school_class_id' => $class->id,
                'curriculum_component_id' => $subject->id,
                'academic_period_id' => $period->id,
                'class_date' => '2026-03-11',
                'lesson_count' => 2,
            ]);
            $record->entries()->create([
                'student_enrollment_id' => $enrollment->id,
                'status' => DiaryAttendanceRecord::STATUS_ABSENT,
                'attended_lessons' => 0,
            ]);
        }
        DiaryAttendanceJustification::query()->create([
            'student_enrollment_id' => $enrollment->id,
            'starts_at' => '2026-03-11',
            'ends_at' => '2026-03-11',
            'reason' => 'Atestado médico',
            'granted_by_person_id' => $manager->person_id,
        ]);

        $summary = app(StudentProgressSummary::class)->fromReport(
            app(StudentReportCardBuilder::class)->build($enrollment->fresh())
        );

        $this->assertSame(4, $summary['raw_absences']);
        $this->assertSame(4, $summary['justified_absences']);
        $this->assertSame(200, $summary['justified_minutes']);
        $this->assertSame(0, $summary['absence_minutes']);
        $this->assertSame(3600, $summary['remaining_absence_minutes']);
    }

    public function test_weight_change_preserves_existing_grades_without_delete_confirmation(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'pesos@ctjj.org');
        $url = route('academic-years.periods.assessment-rules.update', [$year, $period]);
        $payload = ['assessment_count' => 2, 'weights' => [10, 10], 'recovery_mode' => AcademicPeriod::RECOVERY_NONE];
        $this->actingAs($manager)->put($url, $payload)->assertRedirect();
        $assessments = DiaryAssessment::query()->orderBy('id')->get();
        $scores = [];
        foreach ($assessments as $index => $assessment) {
            $scores[$assessment->id] = [$enrollment->id => $index === 0 ? 8 : 6];
        }
        $this->actingAs($teacher)->put(route('teacher-diaries.grades.update', [$class, $component]), [
            'academic_period_id' => $period->id, 'scores' => $scores,
        ])->assertSessionHasNoErrors();
        $before = DB::table('diary_assessment_results')->orderBy('id')->get()->toJson();
        $this->assertNotSame('[]', $before);
        $payload['weights'] = [10, 5];
        $this->actingAs($manager)->put($url, $payload)->assertSessionHasNoErrors()
            ->assertSessionMissing('assessment_change_warning')
            ->assertSessionHas('status', 'Avaliações do período configuradas. As notas existentes foram preservadas.');
        $this->assertSame($before, DB::table('diary_assessment_results')->orderBy('id')->get()->toJson());
        $this->assertSame($assessments->pluck('id')->all(), DiaryAssessment::query()->orderBy('id')->pluck('id')->all());
        $this->assertSame(5, (int) $assessments->last()->fresh()->weight);
        $this->assertSame(5, (int) $period->assessmentRules()->where('position', 2)->firstOrFail()->weight);
    }

    public function test_management_must_confirm_before_changing_assessment_configuration_with_grades(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-protegida@ctjj.org');

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 1,
                'weights' => [1],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
            ])
            ->assertRedirect(route('academic-years.periods.index', $year));

        $assessment = DiaryAssessment::query()->firstOrFail();

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.grades.update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scores' => [$assessment->id => [$enrollment->id => 8]],
            ])
            ->assertRedirect(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]));

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 2,
                'weights' => [1, 1],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
            ])
            ->assertSessionHas('assessment_change_warning');

        $this->assertDatabaseHas('diary_assessment_results', ['diary_assessment_id' => $assessment->id, 'score' => 8]);

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 2,
                'weights' => [1, 1],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
                'confirm_delete_assessment_data' => 1,
            ])
            ->assertRedirect(route('academic-years.periods.index', $year));

        $this->assertDatabaseMissing('diary_assessment_results', ['diary_assessment_id' => $assessment->id]);
        $this->assertSame(2, SchoolAssessmentRule::query()->where('academic_period_id', $period->id)->count());
    }

    public function test_management_can_remove_unused_assessment_after_grade_entry(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-remove-vazia@ctjj.org');

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 2,
                'weights' => [1, 1],
                'assessment_names' => ['Avaliação 1', 'Avaliação sem uso'],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
            ])
            ->assertRedirect(route('academic-years.periods.index', $year));

        $assessment = DiaryAssessment::query()
            ->whereHas('rule', fn ($query) => $query->where('position', 1))
            ->firstOrFail();

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.grades.update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scores' => [$assessment->id => [$enrollment->id => 8]],
            ])
            ->assertRedirect(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]));

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 1,
                'weights' => [1],
                'assessment_names' => ['Avaliação 1'],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
            ])
            ->assertSessionHas('assessment_change_warning');

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 1,
                'weights' => [1],
                'assessment_names' => ['Avaliação 1'],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
                'confirm_delete_assessment_data' => 1,
            ])
            ->assertRedirect(route('academic-years.periods.index', $year));

        $this->assertDatabaseHas('school_assessment_rules', [
            'academic_period_id' => $period->id,
            'position' => 1,
            'name' => 'Avaliação 1',
        ]);
        $this->assertDatabaseMissing('school_assessment_rules', [
            'academic_period_id' => $period->id,
            'position' => 2,
        ]);
    }

    public function test_management_can_rename_assessment_without_warning_when_grades_exist(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-renomeia-avaliacao@ctjj.org');

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 2,
                'weights' => [5, 5],
                'assessment_names' => ['Avaliação 1', 'Avaliação 2'],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
            ])
            ->assertRedirect(route('academic-years.periods.index', $year));

        $assessment = DiaryAssessment::query()->where('is_recovery', false)->orderBy('id')->firstOrFail();

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.grades.update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scores' => [$assessment->id => [$enrollment->id => 8]],
            ])
            ->assertRedirect(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]));

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 2,
                'weights' => [5, 5],
                'assessment_names' => ['Nova avaliação 1', 'Nova avaliação 2'],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
            ])
            ->assertRedirect(route('academic-years.periods.index', $year))
            ->assertSessionMissing('assessment_change_warning');

        $this->assertDatabaseHas('school_assessment_rules', [
            'academic_period_id' => $period->id,
            'position' => 1,
            'name' => 'Nova avaliação 1',
        ]);
        $this->assertDatabaseHas('diary_assessment_results', [
            'diary_assessment_id' => $assessment->id,
            'score' => 8,
        ]);
    }

    public function test_management_can_change_recovery_mode_without_warning_when_grades_exist(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-altera-recuperacao@ctjj.org');

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 2,
                'weights' => [5, 5],
                'assessment_names' => ['Avaliação 1', 'Avaliação 2'],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
            ])
            ->assertRedirect(route('academic-years.periods.index', $year));

        $assessment = DiaryAssessment::query()->where('is_recovery', false)->orderBy('id')->firstOrFail();

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.grades.update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scores' => [$assessment->id => [$enrollment->id => 8]],
            ])
            ->assertRedirect(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]));

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 2,
                'weights' => [5, 5],
                'assessment_names' => ['Avaliação 1', 'Avaliação 2'],
                'recovery_mode' => AcademicPeriod::RECOVERY_WEIGHTED,
                'recovery_weight' => 2,
            ])
            ->assertRedirect(route('academic-years.periods.index', $year))
            ->assertSessionMissing('assessment_change_warning');

        $this->assertDatabaseHas('academic_periods', [
            'id' => $period->id,
            'recovery_mode' => AcademicPeriod::RECOVERY_WEIGHTED,
            'recovery_weight' => 2,
        ]);
        $this->assertDatabaseHas('diary_assessment_results', [
            'diary_assessment_id' => $assessment->id,
            'score' => 8,
        ]);
    }

    public function test_management_can_change_weights_and_recovery_without_erasing_regular_grades(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-recuperacao-tardia@ctjj.org');

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 2,
                'weights' => [5, 5],
                'assessment_names' => ['Avaliação 1', 'Avaliação 2'],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
            ])
            ->assertRedirect(route('academic-years.periods.index', $year));

        $assessment = DiaryAssessment::query()
            ->where('is_recovery', false)
            ->orderBy('id')
            ->firstOrFail();

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.grades.update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scores' => [$assessment->id => [$enrollment->id => 7.5]],
            ])
            ->assertRedirect(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]));

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'period_form_id' => $period->id,
                'assessment_count' => 2,
                'weights' => [99, 99],
                'assessment_names' => ['Nova Avaliação 1', 'Nova Avaliação 2'],
                'recovery_mode' => AcademicPeriod::RECOVERY_REPLACE_LOWEST,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('assessment_change_warning')
            ->assertRedirect(route('academic-years.periods.index', $year));

        $this->assertDatabaseHas('school_assessment_rules', [
            'academic_period_id' => $period->id,
            'position' => 1,
            'name' => 'Nova Avaliação 1',
            'weight' => 99,
        ]);
        $this->assertDatabaseHas('school_assessment_rules', [
            'academic_period_id' => $period->id,
            'position' => 2,
            'name' => 'Nova Avaliação 2',
            'weight' => 99,
        ]);
        $this->assertDatabaseHas('academic_periods', [
            'id' => $period->id,
            'recovery_mode' => AcademicPeriod::RECOVERY_REPLACE_LOWEST,
        ]);
        $this->assertDatabaseHas('diary_assessments', [
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id,
            'is_recovery' => true,
            'recovery_mode' => AcademicPeriod::RECOVERY_REPLACE_LOWEST,
        ]);
        $this->assertDatabaseHas('diary_assessment_results', [
            'diary_assessment_id' => $assessment->id,
            'student_enrollment_id' => $enrollment->id,
            'score' => 7.5,
        ]);
    }

    public function test_diary_show_creates_missing_recovery_column_from_period_rule(): void
    {
        [$teacher, $year, $class, $component, $period] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-recuperacao-diario@ctjj.org');

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 2,
                'weights' => [5, 5],
                'assessment_names' => ['Avaliação 1', 'Avaliação 2'],
                'recovery_mode' => AcademicPeriod::RECOVERY_REPLACE_LOWEST,
            ])
            ->assertRedirect(route('academic-years.periods.index', $year));

        DiaryAssessment::query()
            ->where('academic_period_id', $period->id)
            ->where('is_recovery', true)
            ->delete();

        $this->actingAs($teacher)
            ->get(route('teacher-diaries.show', [$class, $component, 'period' => $period->id]))
            ->assertOk()
            ->assertSee('Recuperação')
            ->assertSee('Substitui a menor nota');

        $this->assertDatabaseHas('diary_assessments', [
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id,
            'is_recovery' => true,
            'recovery_mode' => AcademicPeriod::RECOVERY_REPLACE_LOWEST,
        ]);
    }

    public function test_diary_rejects_grade_above_assessment_maximum(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-notas@ctjj.org');
        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 1,
                'weights' => [1],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
            ]);
        $assessment = DiaryAssessment::query()->firstOrFail();

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.grades.update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scores' => [$assessment->id => [$enrollment->id => 10.1]],
            ])
            ->assertSessionHasErrors("scores.{$assessment->id}.{$enrollment->id}");
    }

    public function test_administrative_reopening_allows_corrections_in_confirmed_and_consolidated_diary(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $admin = $this->userWithRole(PersonSchoolRole::ROLE_ADMINISTRATOR, $year->school_id, 'admin-reopening@ctjj.org');
        $this->actingAs($admin)->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
            'assessment_count' => 1, 'weights' => [1], 'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
        ])->assertSessionHasNoErrors();
        $assessment = DiaryAssessment::query()->firstOrFail();
        DiaryPeriodConfirmation::query()->create([
            'school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $period->id, 'confirmed' => true,
        ]);
        AcademicPeriodDiaryConsolidation::query()->create([
            'academic_period_id' => $period->id, 'consolidated' => true,
        ]);
        $year->update(['active' => false, 'closed_at' => now()]);
        $this->assertNull($year->administrative_reopened_at);
        $this->assertTrue($year->isClosed());
        $data = ['academic_period_id' => $period->id, 'scores' => [$assessment->id => [$enrollment->id => 8]]];
        $this->put(route('teacher-diaries.grades.update', [$class, $component]), $data)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('diary_assessment_results', ['diary_assessment_id' => $assessment->id, 'student_enrollment_id' => $enrollment->id, 'score' => 8]);
        $year->update(['active' => true]);
        $this->actingAs($teacher)->put(route('teacher-diaries.grades.update', [$class, $component]), $data)->assertSessionHasErrors('academic_period_id');
        $this->get(route('teacher-diaries.show', [$class, $component]))->assertOk();
    }

    public function test_closed_academic_year_blocks_diary_launches(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'gestao-fechamento@ctjj.org');

        $this->actingAs($manager)
            ->put(route('academic-years.periods.assessment-rules.update', [$year, $period]), [
                'assessment_count' => 1,
                'weights' => [1],
                'recovery_mode' => AcademicPeriod::RECOVERY_NONE,
            ]);
        $assessment = DiaryAssessment::query()->firstOrFail();

        $year->update(['closed_at' => '2026-12-23 12:00:00']);

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.grades.update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scores' => [$assessment->id => [$enrollment->id => 8]],
            ])
            ->assertSessionHasErrors('academic_period_id');

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scheduled_dates' => ['2026-03-11'],
                'page' => 1,
                'lesson_counts' => ['2026-03-11' => 1],
                'attendance' => ['2026-03-11' => [$enrollment->id => [1 => '1']]],
            ])
            ->assertSessionHasErrors('academic_period_id');
    }

    public function test_teacher_can_launch_attendance_and_content_outside_period_when_management_allows_it(): void
    {
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario();
        $outsideDate = '2026-05-13';
        $year->days()->create([
            'date' => $outsideDate,
            'type' => CalendarDay::TYPE_SCHOOL_DAY,
            'counts_as_school_day' => true,
        ]);
        $period->update(['allow_diary_entries_outside_period' => true]);

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.attendance.batch-update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'scheduled_dates' => [$outsideDate],
                'page' => 1,
                'lesson_counts' => [$outsideDate => 1],
                'attendance' => [$outsideDate => [$enrollment->id => [1 => '1']]],
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($teacher)
            ->put(route('teacher-diaries.contents.update', [$class, $component]), [
                'academic_period_id' => $period->id,
                'selected_dates' => [$outsideDate],
                'page' => 1,
                'contents' => [$outsideDate => 'Revisão do conteúdo do período.'],
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('diary_attendance_records', [
            'academic_period_id' => $period->id,
            'class_date' => $outsideDate.' 00:00:00',
        ]);
        $this->assertDatabaseHas('diary_contents', [
            'academic_period_id' => $period->id,
            'class_date' => $outsideDate.' 00:00:00',
            'content' => 'Revisão do conteúdo do período.',
        ]);
    }

    public function test_completed_workload_uses_planned_hours_less_absences_in_bulletin_and_history(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00'));
        [$teacher, $year, $class, $component, $period, $enrollment] = $this->diaryScenario(['ends_at' => '2026-12-31']);
        $this->assertFalse($year->isClosed());
        $year->periods()->createMany([
            ['name' => '2º Bimestre', 'starts_at' => '2026-04-11', 'ends_at' => '2026-06-30', 'position' => 2],
            ['name' => '3º Bimestre', 'starts_at' => '2026-07-01', 'ends_at' => '2026-09-30', 'position' => 3],
            ['name' => '4º Bimestre', 'starts_at' => '2026-10-01', 'ends_at' => '2026-12-18', 'position' => 4],
        ]);
        $component->update(['workload_hours' => 100]);
        $enrollment->update(['enrolled_at' => '2026-10-01']);
        $enrollment->periodConvalidations()->create([
            'academic_period_id' => $period->id, 'curriculum_component_id' => $component->id,
            'attendance_lessons' => 40, 'attendance_absences' => 39,
            'source_school' => 'Escola de origem', 'convalidated_at' => '2026-03-11',
        ]);
        $record = DiaryAttendanceRecord::create([
            'school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $year->periods()->where('position', 4)->value('id'),
            'teacher_person_id' => $teacher->person_id, 'class_date' => '2026-10-02', 'lesson_count' => 44,
        ]);
        $record->entries()->create([
            'student_enrollment_id' => $enrollment->id,
            'status' => DiaryAttendanceRecord::STATUS_PARTIAL,
            'attended_lessons' => 20,
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-12-17 12:00'));
        $beforeLastPeriodEnd = app(StudentReportCardBuilder::class)->build($enrollment);
        $this->assertSame(1000, $beforeLastPeriodEnd['annualComponents']->first()['attendance']['diary_attended_minutes']);

        $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00'));
        $report = app(StudentReportCardBuilder::class)->build($enrollment);
        $attendance = $report['annualComponents']->first()['attendance'];
        $this->assertSame(44, $report['annualAttendance']['lessons']);
        $this->assertSame(24, $report['annualAttendance']['absent']);
        $this->assertSame(45.5, $report['annualAttendance']['percentage']);
        $finalResult = app(StudentFinalResultCalculator::class)->calculateFromReport($report);
        $this->assertSame(StudentEnrollment::FINAL_PENDING, $finalResult['status']);
        $this->assertFalse($finalResult['details']['missing_attendance']);
        $this->assertSame(4800, $attendance['diary_attended_minutes']);
        $this->assertSame(80.0, app(AttendanceSummaryCalculator::class)->completedWorkloadHours($attendance));

        $history = app(UnifiedStudentHistorySynchronizer::class)->synchronize(
            $enrollment->student, $year->school_id, $teacher->person_id, AcademicCourse::STAGE_HIGH_SCHOOL,
        );
        $historyYear = $history->years()->where('source', 'system')->firstOrFail();
        $historyRecord = $historyYear->records()->firstOrFail();
        $this->assertSame('100.00', $historyRecord->workload_hours);
        $this->assertSame('80.00', $historyRecord->completed_workload_hours);
        $this->assertSame(80.0, $historyRecord->completedWorkloadHours($historyYear));
        $this->assertSame(80.0, $historyYear->completedWorkloadHours());

        $document = new IssuedDocument(['issued_at' => now(), 'verification_code' => 'TESTE']);
        $document->setRelation('issuedBy', null);
        $data = ['report' => $report, 'scoreView' => 'numeros', 'issuedDocument' => $document,
            'verificationUrl' => route('documents.verify', 'TESTE'), 'letterhead' => PdfLetterhead::make($year->school)];
        foreach (['reports.student-individual-record', 'reports.student-report-card'] as $view) {
            $html = View::make($view, $data)->render();
            $this->assertMatchesRegularExpression('/>100<\/td>\s*<td[^>]*>80<\/td>/', $html);
        }
    }

    public function test_management_class_tabs_keep_selection_and_follow_the_effective_period(): void
    {
        $this->travelTo(Carbon::parse('2026-10-30'));
        [$teacher, $year, $class, $component] = $this->diaryScenario();
        $current = $year->periods()->create(['name' => 'Período atual', 'position' => 2, 'starts_at' => '2026-10-01', 'ends_at' => '2026-12-18']);
        $otherClass = $year->classes()->create(['name' => 'Turma Alternativa', 'active' => true]);
        $otherClass->courses()->attach($component->academic_course_id);
        SchoolClassComponent::create(['school_class_id' => $otherClass->id, 'curriculum_component_id' => $component->id, 'teacher_person_id' => $teacher->person_id, 'active' => true]);
        $manager = $this->userWithRole(PersonSchoolRole::ROLE_MANAGER, $year->school_id, 'abas@ctjj.org');
        $this->actingAs($manager);
        $screen = Livewire::withQueryParams(['academic_year' => $year->id])->test(ScreenListing::class, ['screen' => 'diaries'])
            ->assertSet('filters.academic_year', (string) $year->id)->assertSet('filters.period', (string) $current->id)
            ->assertSet('diaryClassTab', (string) $class->id)
            ->call('selectDiaryClass', $otherClass->id)->assertSet('diaryClassTab', (string) $otherClass->id)
            ->call('refreshDiaryAlerts')->assertSet('diaryClassTab', (string) $otherClass->id);
        $screen->set('filters.q', $class->name)->assertSet('diaryClassTab', (string) $class->id)
            ->set('filters.q', 'Sem resultados possíveis')->assertSet('diaryClassTab', '')
            ->set('filters.q', '')->assertSet('diaryClassTab', (string) $class->id)
            ->set('diaryClassTab', '999999')->assertSet('diaryClassTab', (string) $class->id);
    }

    /**
     * @return array{0: User, 1: AcademicYear, 2: SchoolClass, 3: CurriculumComponent, 4: AcademicPeriod, 5: StudentEnrollment}
     */
    private function diaryScenario(array $yearOverrides = []): array
    {
        $school = School::query()->create($this->officialSchoolData(['name' => 'Escola A']));
        $teacher = $this->userWithRole(PersonSchoolRole::ROLE_TEACHER, $school->id, 'docente@ctjj.org');
        $student = $this->userWithRole(PersonSchoolRole::ROLE_STUDENT, $school->id, 'estudante@ctjj.org');

        $year = AcademicYear::query()->create(array_merge([
            'school_id' => $school->id,
            'name' => 'Educação Básica',
            'reference_year' => 2026,
            'starts_at' => '2026-01-20',
            'ends_at' => '2026-12-18',
            'approved_at' => '2025-12-10',
            'class_hour_minutes' => 50,
            'minimum_school_days' => 200,
            'active' => true,
        ], $yearOverrides));

        $period = AcademicPeriod::query()->create([
            'academic_year_id' => $year->id,
            'name' => '1º Bimestre',
            'starts_at' => '2026-02-01',
            'ends_at' => '2026-04-10',
            'position' => 1,
        ]);

        $year->days()->create([
            'date' => '2026-03-11',
            'type' => CalendarDay::TYPE_SCHOOL_DAY,
            'counts_as_school_day' => true,
        ]);

        $course = $year->courses()->create([
            'name' => '1º Ano',
            'stage' => AcademicCourse::STAGE_HIGH_SCHOOL,
            'status' => 'iniciado',
            'class_hour_minutes' => 50,
            'active' => true,
        ]);

        $component = $course->components()->create([
            'name' => 'Matemática',
            'teacher_person_id' => $teacher->person_id,
            'weekly_lessons' => 5,
            'workload_hours' => 160,
            'active' => true,
        ]);

        $class = $year->classes()->create([
            'name' => '1º Ano A',
            'active' => true,
        ]);
        $class->courses()->attach($course);
        $assignment = SchoolClassComponent::query()->create([
            'school_class_id' => $class->id,
            'curriculum_component_id' => $component->id,
            'teacher_person_id' => $teacher->person_id,
            'active' => true,
        ]);
        $schedule = $class->schedules()->create([
            'name' => 'Horário regular',
            'starts_at' => '2026-01-20',
            'ends_at' => '2026-12-18',
        ]);
        $schedule->slots()->create([
            'weekday' => 3,
            'starts_at' => '08:00',
            'ends_at' => '08:50',
            'type' => 'aula',
            'school_class_component_id' => $assignment->id,
        ]);

        $enrollment = $class->enrollments()->create([
            'person_id' => $student->person_id,
            'enrolled_at' => '2026-02-01',
            'status' => StudentEnrollment::STATUS_ENROLLED,
            'type' => StudentEnrollment::TYPE_REGULAR,
        ]);
        $enrollment->courses()->attach($course);

        return [$teacher, $year, $class, $component, $period, $enrollment];
    }

    private function userWithRole(string $role, int $schoolId, string $email): User
    {
        $person = Person::query()->create([
            'full_name' => fake()->name(),
            'institutional_email' => $email,
            'cpf' => fake()->unique()->numerify('###########'),
            'birth_date' => '1990-01-01',
            'birth_city' => 'Poxoreu',
            'birth_state' => 'MT',
            'nationality' => 'Brasileira',
            'mother_name' => 'Maria da Silva',
            'phone' => '(65) 99999-0000',
            'address' => 'Rua de Teste',
            'city' => 'Poxoreu',
            'state' => 'MT',
            'postal_code' => '78700-000',
            'profile_completed_at' => now(),
            'active' => true,
        ]);

        $person->schoolRoles()->create([
            'school_id' => $schoolId,
            'role' => $role,
            'started_at' => '2026-01-01',
            'active' => true,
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
            'name' => $person->full_name,
            'email' => $email,
        ]);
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
            'document_authorizations' => array_fill_keys(['accreditation', 'fundamental', 'medio', 'fundamental_regular', 'medio_regular'], ['act' => 'Ato escolar de teste', 'published_on' => '2020-01-01', 'starts_on' => '2020-01-01']),
            'address' => 'Av. Sao Joao',
            'district' => 'Jarudore',
            'number' => 's/n',
            'city' => 'Poxoreu',
            'state' => 'MT',
            'postal_code' => '78700-970',
            'active' => true,
        ], $overrides);
    }
}
