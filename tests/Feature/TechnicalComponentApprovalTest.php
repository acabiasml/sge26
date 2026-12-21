<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\AcademicPeriod;
use App\Models\DiaryAssessment;
use App\Models\DiaryAttendanceRecord;
use App\Models\IssuedDocument;
use App\Models\Person;
use App\Models\School;
use App\Models\StudentEnrollment;
use App\Support\ComponentApprovalCriteria;
use App\Support\PdfLetterhead;
use App\Support\StudentFinalResultCalculator;
use App\Support\StudentProgressSummary;
use App\Support\StudentReportCardBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

class TechnicalComponentApprovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_integrated_technical_average_six_passes_without_demanding_24_points_or_dependency_configuration(): void
    {
        [$enrollment, $technical, $result] = $this->scenario();
        $report = app(StudentReportCardBuilder::class)->build($enrollment);
        $this->assertCount(2, $report['annualComponents']);
        $this->assertSame('aprovado', app(StudentFinalResultCalculator::class)->calculate($enrollment)['status']);
        $progress = app(StudentProgressSummary::class)->fromReport($report);
        $row = $progress['components']->firstWhere('component.id', $technical->id);
        $this->assertSame(6.0, $row['points']);
        $this->assertSame(0, $row['missing_points']);
        $this->assertSame('6.00', $result->fresh()->score);
    }

    public function test_technical_component_below_six_is_retained_even_when_other_components_have_high_scores(): void
    {
        [$enrollment, $technical, $result] = $this->scenario();
        $result->update(['score' => 5.5]);
        $calculated = app(StudentFinalResultCalculator::class)->calculate($enrollment);
        $this->assertSame('retido_por_pontos', $calculated['status']);
        $this->assertSame(5.5, $calculated['details']['failed_components'][0]['points']);
        $this->assertSame(6.0, $calculated['details']['failed_components'][0]['passing_points']);
        $this->assertSame('period_points', $calculated['details']['failed_components'][0]['grading_basis']);
    }

    public function test_missing_technical_grade_remains_pending_and_modular_points_are_not_added_to_reach_six(): void
    {
        [$enrollment, $technical, $result] = $this->scenario();
        $result->delete();
        $this->assertSame('pendente', app(StudentFinalResultCalculator::class)->calculate($enrollment)['status']);
        $summary = ['component' => $technical, 'points' => 8, 'periods' => collect([
            ['average' => ['value' => 4]], ['average' => ['value' => 4]],
        ])];
        $criteria = ComponentApprovalCriteria::evaluate($summary, 24);
        $this->assertSame(8.0, $criteria['value']);
        $this->assertSame(12.0, $criteria['target']);
        $this->assertFalse($criteria['passed']);
    }

    public function test_points_are_summed_and_targets_follow_school_rule_or_number_of_technical_periods(): void
    {
        [$enrollment, $technical] = $this->scenario();
        foreach ([1 => 6.0, 2 => 12.0, 4 => 24.0] as $periods => $points) {
            $criteria = ComponentApprovalCriteria::evaluate(['component' => $technical, 'points' => $points, 'total_periods' => $periods,
                'periods' => collect(array_fill(0, $periods, ['average' => ['value' => 6.0]]))], 24);
            $this->assertSame($points, $criteria['value']);
            $this->assertSame($points, $criteria['target']);
            $this->assertTrue($criteria['passed']);
        }
        $regular = $enrollment->courses()->first()->components()->first();
        $criteria = ComponentApprovalCriteria::evaluate(['component' => $regular, 'points' => 22.5, 'total_periods' => 4,
            'periods' => collect([['average' => ['value' => 5.5]], ['average' => ['value' => 5.5]], ['average' => ['value' => 5.5]], ['average' => ['value' => 6.0]]])], 22.5);
        $this->assertSame(22.5, $criteria['target']);
        $this->assertSame(22.5, $criteria['value']);
        $this->assertTrue($criteria['passed']);
        $fractionalTarget = ['component' => $regular, 'points' => 22.5, 'total_periods' => 4, 'complete_periods' => 4];
        $this->assertSame(5.5, ComponentApprovalCriteria::finalAverage($fractionalTarget));
        $this->assertTrue(ComponentApprovalCriteria::evaluate($fractionalTarget, 22.5)['passed']);
        $this->assertFalse(ComponentApprovalCriteria::evaluate($fractionalTarget, 24)['passed']);
    }

    public function test_overview_counts_provisional_grades_and_flags_incomplete_closed_periods(): void
    {
        [$enrollment, $technical] = $this->scenario();
        $regular = $enrollment->courses()->first()->components()->first();
        $score = function (int $id, string $end, ?float $value, bool $complete): array {
            $period = new AcademicPeriod(['ends_at' => $end]);
            $period->id = $id;

            return ['period' => $period, 'average' => compact('value', 'complete')];
        };
        $periods = collect([
            $score(1, '2026-04-30', 10, true),
            $score(2, '2026-07-01', 10, true),
            $score(3, '2026-09-30', null, false),
            $score(4, '2026-12-18', 3, false),
        ]);
        $summary = ['component' => $regular, 'periods' => $periods, 'points' => 30, 'total_periods' => 4];
        $progress = ComponentApprovalCriteria::forOverview($summary, 22.5, '2026-10-01');
        $this->assertSame([1, 2, 3], $progress['ended_periods']->keys()->all());
        $this->assertSame([4], $progress['provisional_periods']->keys()->all());
        $this->assertSame([1, 2, 4], $progress['counted_periods']->keys()->all());
        $this->assertSame('Notas pendentes', $progress['status']);
        $this->assertSame(2, $progress['complete_periods']);
        $this->assertSame(23.0, $progress['value']);
        $this->assertSame(0, $progress['missing']);
        $summary['periods'][2] = $score(3, '2026-09-30', 8, false);
        $this->assertSame(23.0, ComponentApprovalCriteria::forOverview($summary, 22.5, '2026-10-01')['value']);

        $summary['periods'][2] = $score(3, '2026-09-30', 8, true);
        $summary['periods'][3] = $score(4, '2026-12-18', 0, true);
        $closingDay = ComponentApprovalCriteria::forOverview($summary, 22.5, '2026-12-18');
        $this->assertSame([4], $closingDay['provisional_periods']->keys()->all());
        $this->assertSame(28.0, $closingDay['value']);
        $this->assertSame('Em andamento', $closingDay['status']);
        $this->assertSame('Rendimento suficiente', ComponentApprovalCriteria::forOverview($summary, 22.5, '2026-12-19')['status']);
        $summary['component'] = $technical;
        $this->assertSame(24.0, ComponentApprovalCriteria::forOverview($summary, 22.5, '2026-10-01')['target']);
    }

    public function test_overview_counts_an_imported_period_average_with_an_unused_assessment(): void
    {
        [$enrollment] = $this->scenario();
        $course = $enrollment->courses()->sole();
        $component = $course->components()->sole();
        $component->update(['legacy_source' => 'lar', 'legacy_id' => 17]);
        $periods = $enrollment->schoolClass->academicYear->periods()->orderBy('position')->get();
        $first = $periods->first();
        $first->update(['legacy_source' => 'lar', 'legacy_id' => 23]);

        DiaryAssessment::where('curriculum_component_id', $component->id)->where('academic_period_id', $first->id)
            ->sole()->update(['title' => 'Avaliação 2', 'legacy_source' => 'lar', 'legacy_id' => 1700023]);

        foreach ($periods->take(2) as $period) {
            DiaryAssessment::create([
                'school_class_id' => $enrollment->school_class_id, 'curriculum_component_id' => $component->id,
                'academic_period_id' => $period->id, 'title' => 'Avaliação adicional em branco',
            ]);
        }

        $report = app(StudentReportCardBuilder::class)->build($enrollment, collect([$component->id]));
        $summary = $report['annualComponents']->sole();
        $progress = ComponentApprovalCriteria::forOverview($summary, $report['passingPoints'], '2025-12-20');

        $this->assertFalse($summary['periods']->first()['average']['complete']);
        $this->assertSame(3, $progress['complete_periods']);
        $this->assertSame(27.0, $progress['value']);
        $this->assertTrue($progress['counted_periods']->has($first->id));
        $this->assertFalse($progress['counted_periods']->has($periods[1]->id));
        $this->assertSame('Notas pendentes', $progress['status']);
    }

    public function test_transfer_certificate_counts_an_imported_period_average_but_never_a_partial_grade(): void
    {
        [$enrollment, , $technicalResult] = $this->scenario();
        $course = $enrollment->courses()->sole();
        $course->update(['name' => '1º Ano']);
        $component = $course->components()->sole();
        $first = $enrollment->schoolClass->academicYear->periods()->orderBy('position')->first();
        $assessment = DiaryAssessment::where('curriculum_component_id', $component->id)
            ->where('academic_period_id', $first->id)->sole();
        DiaryAssessment::create([
            'school_class_id' => $enrollment->school_class_id, 'curriculum_component_id' => $component->id,
            'academic_period_id' => $first->id, 'title' => 'Avaliação adicional em branco',
        ]);
        $certificate = app(\App\Support\TransferCertificate::class);
        $date = \Illuminate\Support\Carbon::parse('2025-12-10 12:00');
        $this->assertNull($certificate->nextGrade($enrollment->fresh(), $date));
        $component->update(['legacy_source' => 'lar', 'legacy_id' => 17]);
        $first->update(['legacy_source' => 'lar', 'legacy_id' => 23]);
        $assessment->update(['legacy_source' => 'lar', 'legacy_id' => 1700023]);
        $this->assertSame('2º ano do Ensino Médio', $certificate->nextGrade($enrollment->fresh(), $date));
        $this->assertSame('pendente', app(StudentFinalResultCalculator::class)->calculate($enrollment->fresh())['status']);
        $technicalResult->update(['score' => 5]);
        $this->assertNull($certificate->nextGrade($enrollment->fresh(), $date));
    }

    public function test_inactive_component_is_removed_from_matrix_totals_and_reports_while_source_results_remain(): void
    {
        [$enrollment, $technical, $result] = $this->scenario();
        $course = $technical->course;
        $this->assertSame(120.0, $course->calculatedWorkloadHours());
        $technical->update(['active' => false]);
        $course->refresh();
        $this->assertSame(0.0, $course->calculatedWorkloadHours());
        $this->assertTrue($course->componentsGroupedByFormationAndArea()->isEmpty());
        $this->assertSame('6.00', $result->fresh()->score);
    }

    public function test_report_card_recalculates_from_fifteen_days_before_end(): void
    {
        [$enrollment, , $result] = $this->scenario();
        $label = fn () => app(StudentFinalResultCalculator::class)->reportCardLabel(
            app(StudentReportCardBuilder::class)->build($enrollment->fresh()), now()->toDateString()
        );
        $this->travelTo(now()->parse('2025-12-03 23:59'));
        $this->assertNull($label());
        $this->travelTo(now()->parse('2025-12-04 00:00'));
        $this->assertSame('Aprovado', $label());
        $result->update(['score' => 4]);
        $this->assertSame('Reprovado por rendimento insuficiente', $label());
        $result->delete();
        $this->assertSame('Em apuração', $label());
        $this->assertNull($enrollment->fresh()->final_result_calculated_at);
    }

    public function test_report_cards_explain_retention_by_points_attendance_or_both(): void
    {
        [$enrollment, , $result] = $this->scenario();
        $calculator = app(StudentFinalResultCalculator::class);
        $builder = app(StudentReportCardBuilder::class);
        $document = new IssuedDocument(['issued_at' => now()->parse('2025-12-19 12:00'), 'verification_code' => 'TESTE']);
        $document->setRelation('issuedBy', null);
        $renderReportCards = function (array $report, string $expectedReason, bool $byPoints, bool $byAttendance) use ($document, $enrollment): void {
            $data = [
                'scoreView' => 'conceitos',
                'issuedDocument' => $document,
                'verificationUrl' => route('documents.verify', 'TESTE'),
                'letterhead' => PdfLetterhead::make($enrollment->schoolClass->academicYear->school),
            ];
            foreach ([
                'reports.student-report-card' => ['report' => $report],
                'reports.class-report-cards' => ['reports' => collect([$report])],
            ] as $view => $payload) {
                $html = View::make($view, $data + $payload)->render();
                $this->assertStringContainsString('Motivo da reprovação', $html);
                $this->assertStringContainsString('<strong>'.$expectedReason.'</strong>', $html);
                $this->assertSame($byPoints, str_contains($html, 'Nota abaixo do mínimo em: Desenho Técnico I.'));
                $this->assertSame($byAttendance, str_contains($html, 'Frequência anual:'));
            }
        };

        $result->update(['score' => 5.5]);
        $report = $builder->build($enrollment->fresh());
        $retention = $calculator->reportCardRetentionDetails($report, '2025-12-19');
        $this->assertSame(StudentEnrollment::FINAL_RETAINED_POINTS, $calculator->calculateFromReport($report)['status']);
        $this->assertSame('Rendimento escolar', $retention['label']);
        $renderReportCards($report, 'Rendimento escolar', true, false);

        $result->update(['score' => 6]);
        DiaryAttendanceRecord::query()->where('school_class_id', $enrollment->school_class_id)->get()
            ->each(fn (DiaryAttendanceRecord $record) => $record->entries()
                ->where('student_enrollment_id', $enrollment->id)->update(['status' => 'ausente', 'attended_lessons' => 0]));
        $report = $builder->build($enrollment->fresh());
        $retention = $calculator->reportCardRetentionDetails($report, '2025-12-19');
        $this->assertSame(StudentEnrollment::FINAL_RETAINED_ATTENDANCE, $calculator->calculateFromReport($report)['status']);
        $this->assertSame('Frequência', $retention['label']);
        $renderReportCards($report, 'Frequência', false, true);

        $result->update(['score' => 5.5]);
        $report = $builder->build($enrollment->fresh());
        $retention = $calculator->reportCardRetentionDetails($report, '2025-12-19');
        $this->assertSame(StudentEnrollment::FINAL_RETAINED_ATTENDANCE, $calculator->calculateFromReport($report)['status']);
        $this->assertSame('Rendimento escolar e frequência', $retention['label']);
        $renderReportCards($report, 'Rendimento escolar e frequência', true, true);
    }

    public function test_religious_education_is_optional_and_never_counts_for_approval(): void
    {
        [$enrollment] = $this->scenario();
        $course = $enrollment->courses->first();
        $religion = $course->components()->create(['name' => 'ENSINO RELIGIOSO', 'active' => true, 'workload_hours' => 40]);
        $call = DiaryAttendanceRecord::create(['school_class_id' => $enrollment->school_class_id,
            'curriculum_component_id' => $religion->id, 'academic_period_id' => $course->academicYear->periods()->first()->id,
            'class_date' => '2025-03-06', 'lesson_count' => 10]);
        $call->entries()->create(['student_enrollment_id' => $enrollment->id, 'status' => 'ausente', 'attended_lessons' => 0]);
        foreach ([true, false] as $choice) {
            $enrollment->update(['religious_education' => $choice]);
            $report = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
            $this->assertEquals(100, $report['annualAttendance']['percentage']);
            $this->assertFalse(app(StudentProgressSummary::class)->fromReport($report)['components']->contains('component.id', $religion->id));
            $this->assertSame($choice, $report['annualComponents']->contains('component.id', $religion->id));
            $this->assertSame('aprovado', app(StudentFinalResultCalculator::class)->calculateFromReport($report)['status']);
        }
    }

    public function test_imported_period_average_covers_empty_diary_but_regular_partial_score_does_not(): void
    {
        [$enrollment] = $this->scenario();
        $assessment = DiaryAssessment::where('school_class_id', $enrollment->school_class_id)->firstOrFail();
        $blank = $assessment->replicate();
        $blank->title = 'Avaliação adicional';
        $blank->save();
        $calculator = app(StudentFinalResultCalculator::class);
        $this->assertSame('pendente', $calculator->calculate($enrollment->fresh())['status']);
        $assessment->update(['legacy_source' => 'lar', 'legacy_metadata' => ['source' => 'medias']]);
        $report = app(StudentReportCardBuilder::class)->build($enrollment->fresh());
        $this->assertSame('Aprovado', $calculator->reportCardLabel($report, '2025-12-05'));
        $this->assertSame(4, $report['annualComponents']->first()['complete_periods']);
        $missing = fn () => app(\App\Support\DiaryPeriodStatus::class)->missingGrades(
            collect([$enrollment]), DiaryAssessment::with('results')->whereIn('id', [$assessment->id, $blank->id])->get()
        );
        $this->assertSame(0, $missing());
        $assessment->results()->update(['score' => null]);
        $this->assertSame('pendente', $calculator->calculate($enrollment->fresh())['status']);
        $this->assertGreaterThan(0, $missing());
    }

    private function scenario(): array
    {
        $school = School::create(['name' => 'Liceu']);
        $person = Person::create(['full_name' => 'Estudante']);
        foreach (['medio', 'tecnico'] as $stage) {
            $year = AcademicYear::create(['school_id' => $school->id, 'name' => $stage, 'reference_year' => 2025,
                'starts_at' => '2025-02-03', 'ends_at' => '2025-12-19', 'passing_points' => 24, 'minimum_attendance_percentage' => 75]);
            $course = $year->courses()->create(['name' => $stage, 'stage' => $stage, 'class_hour_minutes' => 60]);
            $component = $course->components()->create(['name' => $stage === 'medio' ? 'Matemática' : 'Desenho Técnico I', 'active' => true, 'workload_hours' => 120]);
            $class = $year->classes()->create(['name' => $stage]);
            $class->courses()->attach($course);
            $enrollment = $class->enrollments()->create(['person_id' => $person->id, 'enrolled_at' => '2025-02-03', 'status' => 'matriculado']);
            $enrollment->courses()->attach($course);
            $count = $stage === 'medio' ? 4 : 1;
            for ($i = 1; $i <= $count; $i++) {
                $period = $year->periods()->create(['name' => 'Período '.$i, 'position' => $i, 'starts_at' => '2025-02-03', 'ends_at' => '2025-12-19']);
                $assessment = DiaryAssessment::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
                    'academic_period_id' => $period->id, 'title' => 'Avaliação', 'maximum_score' => 10, 'weight' => 10]);
                $result = $assessment->results()->create(['student_enrollment_id' => $enrollment->id, 'score' => $stage === 'medio' ? 9 : 6]);
                $call = DiaryAttendanceRecord::create(['school_class_id' => $class->id, 'curriculum_component_id' => $component->id,
                    'academic_period_id' => $period->id, 'class_date' => '2025-03-0'.$i, 'lesson_count' => 1]);
                $call->entries()->create(['student_enrollment_id' => $enrollment->id, 'status' => 'presente', 'attended_lessons' => 1]);
            }
            if ($stage === 'medio') {
                $regular = $enrollment;
                $regularCourse = $course;
            } else {
                $regularCourse->technicalItineraries()->attach($course);
            }
        }

        return [$regular, $component, $result];
    }
}
