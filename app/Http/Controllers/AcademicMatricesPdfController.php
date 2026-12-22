<?php

namespace App\Http\Controllers;

use App\Models\AcademicCourse;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\CurriculumComponent;
use App\Models\IssuedDocument;
use App\Models\PersonSchoolRole;
use App\Support\CurriculumCatalog;
use App\Support\PdfLetterhead;
use App\Support\PdfMetadata;
use App\Support\SchoolSignatureStaff;
use App\Support\StudentAcademicHistoryCompleteness;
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
        $courses->loadMissing('components.area.technicalPrograms', 'components.historyCatalogEntries', 'components.startsPeriod', 'components.endsPeriod', 'technicalProgram', 'technicalItineraries.technicalProgram');

        $issuedDocument = $this->issuedDocument($request, $academicYear, $courses);
        $signatureDate = $academicYear->approved_at ?? now();

        $pdf = Pdf::loadView('reports.academic-matrices', [
            'academicYear' => $academicYear,
            'schoolDayCount' => $academicYear->schoolDayCount(),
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
            ->flatMap(fn (Collection $stageCourses): Collection => $this->splitStageCourses($stageCourses))
            ->map(function (Collection $stageCourses) use ($schoolId): array {
                $stageCourses->each(fn (AcademicCourse $course) => $course->loadMissing('academicYear.periods', 'startsPeriod', 'endsPeriod'));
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
                                    'loads' => [],
                                ]);

                                $row['loads'][$course->id] = $this->matrixLoad($course, collect([$component]));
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

                $groups = $this->groupRowsForPrinting($rows)->map(function (array $group) use ($formationComponents, $stageCourses): array {
                    $components = $formationComponents[$group['formation']];
                    $group['subtotals'] = $stageCourses->mapWithKeys(fn (AcademicCourse $course): array => [
                        $course->id => $this->matrixLoad($course, collect($components[$course->id] ?? [])),
                    ]);

                    return $group;
                });
                $totals = $stageCourses->mapWithKeys(fn (AcademicCourse $course): array => [
                    $course->id => $this->matrixLoad($course, $course->components->where('active', true)),
                ]);

                return [
                    'stage' => $stageCourses->first()->stage,
                    'show_modalities' => $stageCourses->pluck('modality')->unique()->count() > 1,
                    'title' => $this->matrixTitle($stageCourses),
                    'courses' => $stageCourses,
                    'rows' => $groups,
                    'totals' => $totals,
                    'itineraries' => $stageCourses->flatMap(fn (AcademicCourse $course) => $course->technicalItineraries->map(function (AcademicCourse $offer) use ($course, $totals): array {
                        $components = $course->incorporatedTechnicalComponents($offer)->where('active', true);
                        $subtotal = $this->matrixLoad($offer, $components);

                        return [
                            'course' => $course,
                            'offer' => $offer,
                            'components' => $components->map(fn (CurriculumComponent $component) => [
                                'model' => $component,
                                'load' => $this->matrixLoad($offer, collect([$component])),
                            ]),
                            'subtotal' => $subtotal,
                            'annual_hours' => $totals[$course->id]['annual_hours'] + $subtotal['annual_hours'],
                        ];
                    }))->filter(fn (array $itinerary) => $itinerary['components']->isNotEmpty()),
                ];
            })
            ->values();
    }

    private function splitStageCourses(Collection $courses): Collection
    {
        if ($courses->first()->stage !== AcademicCourse::STAGE_ELEMENTARY) {
            return $courses->chunk(3);
        }

        $grades = app(StudentAcademicHistoryCompleteness::class);
        [$finalYears, $otherYears] = $courses->partition(
            fn (AcademicCourse $course): bool => $grades->gradeNumber($course->name, $course->stage) >= 6,
        );

        $finalYearTables = [];
        foreach ($finalYears->groupBy(fn (AcademicCourse $course): int => $grades->gradeNumber($course->name, $course->stage))->sortKeys() as $gradeCourses) {
            foreach ($gradeCourses->values() as $index => $course) {
                $finalYearTables[$index][] = $course;
            }
        }

        return $otherYears->chunk(3)->concat(collect($finalYearTables)->map(fn (array $table): Collection => collect($table)));
    }

    private function matrixLoad(AcademicCourse $course, Collection $components): array
    {
        $course->loadMissing('academicYear.periods', 'startsPeriod', 'endsPeriod');
        $periods = $course->academicYear->periods->sortBy('position');
        $hasWeeklyLoads = $components->isEmpty()
            || $components->contains(fn (CurriculumComponent $component) => $component->weekly_lessons !== null || $component->hasPeriodLoads());
        $weekly = collect(['—']);
        if ($hasWeeklyLoads) {
            $weekly = ($periods->isEmpty() ? collect([null]) : $periods)->map(function (?AcademicPeriod $period) use ($course, $components): int|string {
                if ($period && (($course->startsPeriod && $period->position < $course->startsPeriod->position)
                    || ($course->endsPeriod && $period->position > $course->endsPeriod->position))) {
                    return 0;
                }

                $known = $components->map(fn (CurriculumComponent $component) => $period
                    ? $component->weeklyLessonsForPeriod($period)
                    : $component->weekly_lessons)->filter(fn (?int $lessons): bool => $lessons !== null);

                return $components->isNotEmpty() && $known->isEmpty() ? '—' : $known->sum();
            });
        }

        return [
            'weekly' => $weekly->unique()->count() === 1 ? (string) $weekly->first() : $weekly->implode(' / '),
            'annual_hours' => $components->sum(fn (CurriculumComponent $component) => $component->unroundedWorkloadHours($course, schoolWeeks: 40)),
        ];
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
