<?php

namespace App\Http\Controllers;

use App\Models\AcademicCourse;
use App\Models\AcademicYear;
use App\Models\IssuedDocument;
use App\Models\PersonSchoolRole;
use App\Support\CurriculumCatalog;
use App\Support\PdfLetterhead;
use App\Support\PdfMetadata;
use App\Support\SchoolSignatureStaff;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AcademicMatricesPdfController extends Controller
{
    public function __invoke(Request $request, AcademicYear $academicYear, ?AcademicCourse $course = null): Response
    {
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);

        if ($course) {
            abort_unless($course->academic_year_id === $academicYear->id, 404);
        }

        $academicYear->load('school', 'periods');
        $courses = $course
            ? $course->newCollection([$course])
            : $academicYear->courses;
        $courses->loadMissing('components.area.technicalPrograms', 'components.historyCatalogEntries', 'technicalProgram', 'technicalItineraries.technicalProgram');

        $issuedDocument = $this->issuedDocument($request, $academicYear, $courses);
        $signatureDate = $academicYear->approved_at ?? now();

        $pdf = Pdf::loadView('reports.academic-matrices', [
            'academicYear' => $academicYear,
            'matrixGroups' => $this->matrixGroups($courses, $academicYear->school_id),
            'issuedDocument' => $issuedDocument,
            'verificationUrl' => route('documents.verify', $issuedDocument->verification_code),
            'letterhead' => PdfLetterhead::forCourses($academicYear->school, $courses, $academicYear->reference_year),
            'directorName' => $this->directorName($academicYear, $signatureDate),
            'signatureDate' => $signatureDate,
        ])->setPaper('a4', 'portrait');

        return PdfMetadata::stream($pdf, 'beaba-matrizes-'.$academicYear->id.'-'.now()->format('Ymd-His').'.pdf');
    }

    private function matrixGroups(Collection $courses, int $schoolId): Collection
    {
        return $courses
            ->sortBy([
                ['stage', 'asc'],
                ['name', 'asc'],
            ])
            ->groupBy('stage')
            ->flatMap(fn (Collection $stageCourses): Collection => $stageCourses->sortBy('name')->chunk(5))
            ->map(function (Collection $stageCourses) use ($schoolId): array {
                $firstCourse = $stageCourses->first();
                $rows = collect();
                $formationComponents = [];

                foreach ($stageCourses as $course) {
                    foreach ($course->componentsGroupedByFormationAndArea() as $formationGroup) {
                        foreach ($formationGroup['areas'] as $areaGroup) {
                            $area = $areaGroup['components']->first()->area;
                            $program = $course->technicalProgram;
                            if ($program?->knowledge_area_id !== $area?->id || $program?->school_id !== $schoolId) {
                                $program = $area?->technicalProgramForSchool($schoolId);
                            }
                            $areaName = $program?->name ?? $areaGroup['area'];
                            foreach ($areaGroup['components'] as $component) {
                                $formationComponents[$formationGroup['formation']][$course->id][] = $component;
                                $key = implode('|', [
                                    $formationGroup['formation'],
                                    $areaName,
                                    $component->name,
                                ]);

                                $row = $rows->get($key, [
                                    'formation' => $formationGroup['formation'],
                                    'area' => $areaName,
                                    'area_model' => $area,
                                    'area_course' => $course,
                                    'component' => $component->name,
                                    'weekly_lessons' => [],
                                    'workload_hours' => [],
                                    'uses_total_workload' => [],
                                ]);

                                $row['weekly_lessons'][$course->id] = $component->hasPeriodLoads() ? $component->weeklyLessonsLabel() : $component->weekly_lessons;
                                $row['workload_hours'][$course->id] = $component->calculatedWorkloadHours($course);
                                $row['uses_total_workload'][$course->id] = $component->workload_hours !== null;
                                $rows->put($key, $row);
                            }
                        }
                    }
                }

                $rows = $rows
                    ->sort(function (array $first, array $second): int {
                        $formationComparison = CurriculumCatalog::formationOrder($first['formation'])
                            <=> CurriculumCatalog::formationOrder($second['formation']);

                        if ($formationComparison !== 0) {
                            return $formationComparison;
                        }

                        $areaComparison = strnatcasecmp($first['area'], $second['area']);

                        return $areaComparison !== 0
                            ? $areaComparison
                            : strnatcasecmp($first['component'], $second['component']);
                    })
                    ->values();

                $workloadChoices = $rows
                    ->flatMap(fn (array $row): array => array_values($row['uses_total_workload']))
                    ->filter(fn ($value): bool => $value !== null);
                $valueMode = $workloadChoices->every(fn (bool $value): bool => $value)
                    ? 'hours'
                    : ($workloadChoices->contains(true) ? 'mixed' : 'weekly');
                $periodTotals = $stageCourses->mapWithKeys(fn (AcademicCourse $course): array => [
                    $course->id => $valueMode === 'weekly' && $course->components->where('active', true)
                        ->contains(fn ($component) => $component->hasPeriodLoads()),
                ]);

                $groups = $this->groupRowsForPrinting($rows)->map(function (array $group) use ($formationComponents, $stageCourses, $valueMode, $periodTotals): array {
                    $components = $formationComponents[$group['formation']];
                    $group['subtotals'] = $stageCourses->mapWithKeys(fn (AcademicCourse $course): array => [
                        $course->id => $this->loadTotal($course, collect($components[$course->id] ?? []), $valueMode, $periodTotals[$course->id]),
                    ]);
                    if ($valueMode === 'weekly') {
                        $group['subtotal_hours'] = $stageCourses->mapWithKeys(fn (AcademicCourse $course): array => [
                            $course->id => $this->loadTotal($course, collect($components[$course->id] ?? []), 'hours', false),
                        ]);
                    }

                    return $group;
                });

                return [
                    'stage' => $firstCourse?->stage,
                    'title' => $this->matrixTitle($stageCourses),
                    'courses' => $stageCourses,
                    'rows' => $groups,
                    'value_mode' => $valueMode,
                    'totals' => $stageCourses->mapWithKeys(fn (AcademicCourse $course): array => [
                        $course->id => $this->loadTotal($course, $course->components->where('active', true), $valueMode, $periodTotals[$course->id]),
                    ]),
                    'period_load_notes' => $stageCourses->flatMap(fn ($course) => $course->components->where('active', true)->filter(fn ($component) => $component->hasPeriodLoads())
                        ->map(fn ($component) => $course->name.' — '.$component->name.': '.$course->academicYear->periods->sortBy('position')
                            ->map(fn ($period) => $period->name.': '.$component->weeklyLessonsForPeriod($period).' aula(s)/sem.')->implode('; '))),
                    'total_hours' => $stageCourses->mapWithKeys(
                        fn (AcademicCourse $course): array => [$course->id => $course->formattedCalculatedWorkloadHours()]
                    ),
                ];
            })
            ->values();
    }

    private function loadTotal(AcademicCourse $course, Collection $components, string $mode, bool $byPeriod): string
    {
        if ($mode !== 'weekly') {
            return number_format($components->sum(fn ($component) => $component->calculatedWorkloadHours($course)), 2, ',', '.')
                .($mode === 'mixed' ? ' h' : '');
        }

        return $byPeriod
            ? $course->academicYear->periods->sortBy('position')->map(fn ($period) => $components->sum(fn ($component) => $component->weeklyLessonsForPeriod($period) ?? 0))->implode(' / ')
            : (string) $components->sum('weekly_lessons');
    }

    private function groupRowsForPrinting(Collection $rows): Collection
    {
        return $rows
            ->groupBy('formation')
            ->map(fn (Collection $formationRows, string $formation): array => [
                'formation' => $formation,
                'areas' => $formationRows
                    ->groupBy('area')
                    ->map(fn (Collection $areaRows, string $area): array => [
                        'area' => $area,
                        'model' => $areaRows->first()['area_model'],
                        'course' => $areaRows->first()['area_course'],
                        'components' => $areaRows->values(),
                    ])
                    ->values(),
            ])
            ->values();
    }

    private function matrixTitle(Collection $courses): string
    {
        $firstCourse = $courses->first();
        $stageLabel = $firstCourse?->stageLabel() ?? 'Curso';
        $modalities = $courses
            ->map(fn (AcademicCourse $course): string => $course->modalityLabel())
            ->map(fn (string $modality): string => trim($modality))
            ->filter()
            ->unique()
            ->values();

        $title = 'Matriz do '.$stageLabel;

        if ($modalities->count() === 1) {
            $modality = $this->modalityWithoutRepeatedStageWords($modalities->first(), $stageLabel);

            if ($modality !== '') {
                $title .= ' '.$modality;
            }
        }

        return $title;
    }

    private function modalityWithoutRepeatedStageWords(string $modality, string $stageLabel): string
    {
        $stageWords = explode(' ', $this->comparableLabel($stageLabel));
        $modalityWords = preg_split('/\s+/u', trim($modality)) ?: [];

        $filteredWords = array_filter($modalityWords, function (string $word) use ($stageWords): bool {
            $comparableWord = $this->comparableLabel($word);

            return $comparableWord === '' || ! in_array($comparableWord, $stageWords, true);
        });

        return trim(implode(' ', $filteredWords));
    }

    private function comparableLabel(string $value): string
    {
        return Str::of($value)
            ->ascii()
            ->lower()
            ->replaceMatches('/[^a-z0-9]+/', ' ')
            ->squish()
            ->toString();
    }

    private function issuedDocument(Request $request, AcademicYear $academicYear, Collection $courses): IssuedDocument
    {
        return IssuedDocument::query()->create([
            'uuid' => (string) Str::uuid(),
            'verification_code' => $this->verificationCode(),
            'type' => 'academic-matrices',
            'person_id' => $request->user()->person_id,
            'school_id' => $academicYear->school_id,
            'issued_by_user_id' => $request->user()->id,
            'payload' => [
                'title' => 'Matrizes curriculares - '.$academicYear->name,
                'academic_year_id' => $academicYear->id,
                'school_id' => $academicYear->school_id,
                'rows_count' => $courses->count(),
            ],
            'issued_at' => now(),
        ]);
    }

    private function directorName(AcademicYear $academicYear, Carbon $date): ?string
    {
        $person = SchoolSignatureStaff::forSchool($academicYear->school, $date)[PersonSchoolRole::POSITION_DIRECTOR];

        return $person?->social_name ?: $person?->full_name;
    }

    private function verificationCode(): string
    {
        do {
            $code = 'BEABA-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4));
        } while (IssuedDocument::query()->where('verification_code', $code)->exists());

        return $code;
    }
}
