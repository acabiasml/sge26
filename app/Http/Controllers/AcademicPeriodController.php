<?php

namespace App\Http\Controllers;

use App\Models\AcademicPeriod;
use App\Models\AcademicPeriodDiaryConsolidation;
use App\Models\AcademicYear;
use App\Models\CalendarDay;
use App\Models\DiaryAssessment;
use App\Models\DiaryPeriodConfirmation;
use App\Models\Person;
use App\Models\SchoolAssessmentRule;
use App\Models\SchoolClassComponent;
use App\Models\StudentBehaviorGrade;
use App\Models\StudentEnrollment;
use App\Support\DiaryPeriodStatus;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AcademicPeriodController extends Controller
{
    public function index(Request $request, AcademicYear $academicYear, DiaryPeriodStatus $diaryStatus): View
    {
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);

        $academicYear->load('school', 'periods.assessmentRules', 'periods.diaryConsolidation.consolidatedBy', 'periods.diaryConsolidation.reopenedBy');
        $behaviorEnrollments = $this->behaviorEnrollments($academicYear);
        $behaviorGrades = StudentBehaviorGrade::query()
            ->with('updatedBy')
            ->whereIn('academic_period_id', $academicYear->periods->pluck('id'))
            ->whereIn('student_enrollment_id', $behaviorEnrollments->pluck('id'))
            ->get()
            ->keyBy(fn (StudentBehaviorGrade $grade): string => $grade->academic_period_id.'-'.$grade->student_enrollment_id);
        $periodBehaviorStatus = $academicYear->periods
            ->mapWithKeys(fn (AcademicPeriod $period): array => [
                $period->id => [
                    'total' => $behaviorEnrollments->count(),
                    'missing' => $behaviorEnrollments
                        ->filter(fn (StudentEnrollment $enrollment): bool => ! $behaviorGrades->has($period->id.'-'.$enrollment->id))
                        ->count(),
                ],
            ]);
        $periodDiaryStatus = $academicYear->periods
            ->mapWithKeys(fn (AcademicPeriod $period): array => [$period->id => $diaryStatus->summaries($academicYear, $period)]);

        return view('academic-years.periods.index', [
            'academicYear' => $academicYear,
            'canChangeCalendar' => $academicYear->canEditPlanning(),
            'periodDiaryStatus' => $periodDiaryStatus,
            'behaviorEnrollments' => $behaviorEnrollments,
            'behaviorGrades' => $behaviorGrades,
            'periodBehaviorStatus' => $periodBehaviorStatus,
        ]);
    }

    public function consolidate(Request $request, AcademicYear $academicYear, AcademicPeriod $period, DiaryPeriodStatus $diaryStatus): RedirectResponse
    {
        abort_unless($period->academic_year_id === $academicYear->id, 404);
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureYearIsOpen($academicYear);

        $summaries = $diaryStatus->summaries($academicYear, $period);
        $behaviorMissing = $this->missingBehaviorGrades($academicYear, $period);
        if ($summaries->isEmpty()) {
            throw ValidationException::withMessages(['period' => __('Não há diários ativos para consolidar neste período.')]);
        }

        $hasUnconfirmedOrPending = $summaries->contains(fn (array $summary): bool => ! $summary['confirmation']?->confirmed || $summary['pending']['is_pending']);
        if ($hasUnconfirmedOrPending) {
            throw ValidationException::withMessages(['period' => __('Todos os diários precisam estar confirmados e sem pendências antes da consolidação.')]);
        }

        if ($behaviorMissing > 0) {
            throw ValidationException::withMessages(['period' => __('Todos os estudantes precisam ter a nota de comportamento lançada antes da consolidação.')]);
        }

        AcademicPeriodDiaryConsolidation::query()->updateOrCreate([
            'academic_period_id' => $period->id,
        ], [
            'consolidated' => true,
            'consolidated_at' => now(),
            'consolidated_by_person_id' => $request->user()->person_id,
            'reopened_at' => null,
            'reopened_by_person_id' => null,
            'reopen_reason' => null,
        ]);

        return redirect()->route('academic-years.periods.index', $academicYear)
            ->with('status', __('Período consolidado pela gestão.'));
    }

    public function reopenConsolidation(Request $request, AcademicYear $academicYear, AcademicPeriod $period): RedirectResponse
    {
        abort_unless($period->academic_year_id === $academicYear->id, 404);
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureYearIsOpen($academicYear);
        $data = $request->validate([
            'reopen_reason' => ['required', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($period, $request, $data): void {
            AcademicPeriodDiaryConsolidation::query()->updateOrCreate([
                'academic_period_id' => $period->id,
            ], [
                'consolidated' => false,
                'reopened_at' => now(),
                'reopened_by_person_id' => $request->user()->person_id,
                'reopen_reason' => $data['reopen_reason'],
            ]);

            DiaryPeriodConfirmation::query()
                ->where('academic_period_id', $period->id)
                ->update([
                    'confirmed' => false,
                    'reopened_at' => now(),
                    'reopened_by_person_id' => $request->user()->person_id,
                    'reopen_reason' => $data['reopen_reason'],
                    'updated_at' => now(),
                ]);
        });

        return redirect()->route('academic-years.periods.index', $academicYear)
            ->with('status', __('Período reaberto. Os diários voltaram para lançamento e confirmação.'));
    }

    public function updateBehaviorGrades(Request $request, AcademicYear $academicYear, AcademicPeriod $period): RedirectResponse
    {
        abort_unless($period->academic_year_id === $academicYear->id, 404);
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureYearIsOpen($academicYear);

        if (! $academicYear->allowsAdministrativeChanges() && $period->diaryConsolidation()->where('consolidated', true)->exists()) {
            throw ValidationException::withMessages([
                'behavior_scores' => __('Este período já foi consolidado. Reabra o período antes de alterar comportamento.'),
            ]);
        }

        $request->merge([
            'behavior_scores' => collect($request->input('behavior_scores', []))
                ->map(fn ($score) => is_string($score) ? str_replace(',', '.', $score) : $score)
                ->all(),
        ]);

        $data = $request->validate([
            'behavior_scores' => ['nullable', 'array'],
            'behavior_scores.*' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'behavior_notes' => ['nullable', 'array'],
            'behavior_notes.*' => ['nullable', 'string', 'max:2000'],
        ]);

        $enrollments = $this->behaviorEnrollments($academicYear)->keyBy('id');
        $scores = $data['behavior_scores'] ?? [];
        $notes = $data['behavior_notes'] ?? [];

        DB::transaction(function () use ($period, $request, $enrollments, $scores, $notes): void {
            foreach ($scores as $enrollmentId => $score) {
                if (! $enrollments->has((int) $enrollmentId)) {
                    continue;
                }

                if ($score === null || $score === '') {
                    StudentBehaviorGrade::query()
                        ->where('academic_period_id', $period->id)
                        ->where('student_enrollment_id', $enrollmentId)
                        ->delete();

                    continue;
                }

                StudentBehaviorGrade::query()->updateOrCreate(
                    [
                        'academic_period_id' => $period->id,
                        'student_enrollment_id' => $enrollmentId,
                    ],
                    [
                        'updated_by_person_id' => $request->user()->person_id,
                        'score' => $score,
                        'notes' => $notes[$enrollmentId] ?? null,
                    ]
                );
            }
        });

        return redirect()->route('academic-years.periods.index', $academicYear)
            ->with('status', __('Comportamento do período salvo pela gestão.'));
    }

    public function store(Request $request, AcademicYear $academicYear): RedirectResponse
    {
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureYearIsOpen($academicYear, planning: true);
        $this->ensureCanChangeApprovedCalendar($request, $academicYear);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'starts_at' => ['required', 'date', 'after_or_equal:'.$academicYear->starts_at->toDateString(), 'before_or_equal:'.$academicYear->ends_at->toDateString()],
            'ends_at' => ['required', 'date', 'after_or_equal:starts_at', 'before_or_equal:'.$academicYear->ends_at->toDateString()],
            'ignore_saturdays' => ['nullable', 'boolean'],
            'ignore_sundays' => ['nullable', 'boolean'],
            'allow_diary_entries_outside_period' => ['nullable', 'boolean'],
            'position' => ['required', 'integer', 'min:1', 'max:99'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $data['ignore_saturdays'] = $request->boolean('ignore_saturdays');
        $data['ignore_sundays'] = $request->boolean('ignore_sundays');
        $data['allow_diary_entries_outside_period'] = $request->boolean('allow_diary_entries_outside_period');

        $overlaps = $academicYear->periods()
            ->where(function (Builder $query) use ($data): void {
                $query->whereDate('starts_at', '<=', $data['ends_at'])
                    ->whereDate('ends_at', '>=', $data['starts_at']);
            })
            ->exists();

        if ($overlaps) {
            return back()->withErrors(['starts_at' => __('O período informado se sobrepõe a outro período deste ano letivo.')])->withInput();
        }

        $period = $academicYear->periods()->create($data);
        $defaultRule = $period->assessmentRules()->where('position', 1)->firstOrFail();
        $this->createAssessmentsForRule($academicYear->id, $defaultRule);
        $this->applyPeriodToCalendarDays($period);
        $this->normalizeRecessBetweenPeriods($academicYear);

        return redirect()->route('academic-years.periods.index', $academicYear)
            ->with('status', __('Período cadastrado com sucesso.'));
    }

    public function destroy(Request $request, AcademicYear $academicYear, AcademicPeriod $period): RedirectResponse
    {
        abort_unless($period->academic_year_id === $academicYear->id, 404);
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureYearIsOpen($academicYear, planning: true);
        $this->ensureCanChangeApprovedCalendar($request, $academicYear);

        $periodStartsAt = $period->starts_at;
        $periodEndsAt = $period->ends_at;

        $period->delete();

        if ($academicYear->periods()->doesntExist()) {
            $this->resetCalendarDaysToVacation($academicYear, $academicYear->starts_at, $academicYear->ends_at);
        } else {
            $this->resetCalendarDaysToVacation($academicYear, $periodStartsAt, $periodEndsAt);
            $this->normalizeRecessBetweenPeriods($academicYear);
        }

        return redirect()->route('academic-years.periods.index', $academicYear)
            ->with('status', __('Período removido com sucesso.'));
    }

    public function update(Request $request, AcademicYear $academicYear, AcademicPeriod $period): RedirectResponse
    {
        abort_unless($period->academic_year_id === $academicYear->id, 404);
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureYearIsOpen($academicYear, planning: true);
        $this->ensureCanChangeApprovedCalendar($request, $academicYear);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'starts_at' => ['required', 'date', 'after_or_equal:'.$academicYear->starts_at->toDateString(), 'before_or_equal:'.$academicYear->ends_at->toDateString()],
            'ends_at' => ['required', 'date', 'after_or_equal:starts_at', 'before_or_equal:'.$academicYear->ends_at->toDateString()],
            'ignore_saturdays' => ['nullable', 'boolean'],
            'ignore_sundays' => ['nullable', 'boolean'],
            'position' => ['required', 'integer', 'min:1', 'max:99'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $data['ignore_saturdays'] = $request->boolean('ignore_saturdays');
        $data['ignore_sundays'] = $request->boolean('ignore_sundays');

        $overlaps = $academicYear->periods()
            ->whereKeyNot($period->id)
            ->where(function (Builder $query) use ($data): void {
                $query->whereDate('starts_at', '<=', $data['ends_at'])
                    ->whereDate('ends_at', '>=', $data['starts_at']);
            })
            ->exists();

        if ($overlaps) {
            return back()->withErrors(['starts_at' => __('O período informado se sobrepõe a outro período deste ano letivo.')])->withInput();
        }

        $oldStartsAt = $period->starts_at->copy();
        $oldEndsAt = $period->ends_at->copy();

        DB::transaction(function () use ($academicYear, $period, $data, $oldStartsAt, $oldEndsAt): void {
            $period->update($data);
            $period->refresh();

            $this->resetCalendarDaysOutsidePeriods($academicYear, $oldStartsAt, $oldEndsAt);
            $this->applyPeriodToCalendarDays($period);
            $this->normalizeRecessBetweenPeriods($academicYear);
        });

        return redirect()->route('academic-years.periods.index', $academicYear)
            ->with('status', __('Período atualizado com sucesso.'));
    }

    public function updateDiarySettings(Request $request, AcademicYear $academicYear, AcademicPeriod $period): RedirectResponse
    {
        abort_unless($period->academic_year_id === $academicYear->id, 404);
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureYearIsOpen($academicYear, planning: true);

        $request->validate([
            'allow_diary_entries_outside_period' => ['nullable', 'boolean'],
        ]);

        $period->update([
            'allow_diary_entries_outside_period' => $request->boolean('allow_diary_entries_outside_period'),
        ]);

        return redirect()->route('academic-years.periods.index', $academicYear)
            ->with('status', __('Configuração de lançamentos do período atualizada.'));
    }

    public function updateAssessmentRules(Request $request, AcademicYear $academicYear, AcademicPeriod $period): RedirectResponse
    {
        abort_unless($period->academic_year_id === $academicYear->id, 404);
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureYearIsOpen($academicYear, planning: true);

        if (! $academicYear->allowsAdministrativeChanges() && $period->diaryConsolidation()->where('consolidated', true)->exists()) {
            throw ValidationException::withMessages([
                'assessment_count' => __('Este período já foi consolidado pela gestão. Reabra o período antes de alterar as regras de avaliação.'),
            ]);
        }

        $data = $request->validate([
            'assessment_count' => ['required', 'integer', 'min:1', 'max:10'],
            'weights' => ['nullable', 'array'],
            'weights.*' => ['nullable', 'integer', 'min:1', 'max:100'],
            'assessment_names' => ['nullable', 'array'],
            'assessment_names.*' => ['nullable', 'string', 'max:100'],
            'recovery_mode' => ['required', Rule::in(array_keys(AcademicPeriod::RECOVERY_MODE_LABELS))],
            'recovery_weight' => ['nullable', 'integer', 'min:1', 'max:100'],
            'recovery_replaced_position' => ['nullable', 'integer', 'min:1', 'max:10'],
            'confirm_delete_assessment_data' => ['nullable', 'boolean'],
        ]);
        $assessmentCount = (int) $data['assessment_count'];
        $weights = array_values(array_slice($data['weights'] ?? [], 0, $assessmentCount));
        $names = array_values(array_slice($data['assessment_names'] ?? [], 0, $assessmentCount));
        if (count($weights) !== $assessmentCount) {
            throw ValidationException::withMessages(['weights' => __('Informe um peso para cada avaliação.')]);
        }
        $names = collect(range(1, $assessmentCount))
            ->map(fn (int $position): string => filled($names[$position - 1] ?? null) ? $names[$position - 1] : 'Avaliação '.$position)
            ->all();

        if ($data['recovery_mode'] === AcademicPeriod::RECOVERY_WEIGHTED && empty($data['recovery_weight'])) {
            $data['recovery_weight'] = 1;
        }
        if ($data['recovery_mode'] === AcademicPeriod::RECOVERY_REPLACE_ASSESSMENT && empty($data['recovery_replaced_position'])) {
            $data['recovery_replaced_position'] = 1;
        }
        if ($data['recovery_mode'] === AcademicPeriod::RECOVERY_REPLACE_ASSESSMENT && $data['recovery_replaced_position'] > $assessmentCount) {
            throw ValidationException::withMessages(['recovery_replaced_position' => __('Selecione uma avaliação existente neste período.')]);
        }

        $existingRules = $period->assessmentRules()
            ->with('assessments.results')
            ->where('school_id', $academicYear->school_id)
            ->orderBy('position')
            ->get();
        $storedGradeCount = DiaryAssessment::query()
            ->where('academic_period_id', $period->id)
            ->whereHas('results', fn (Builder $query): Builder => $query->whereNotNull('score'))
            ->withCount(['results' => fn (Builder $query): Builder => $query->whereNotNull('score')])
            ->get()
            ->sum('results_count');
        $regularConfigurationChanged = $this->regularAssessmentConfigurationChanged($existingRules, $weights, $names);
        $recoveryConfigurationChanged = $this->recoveryConfigurationChanged($period, $data);
        $requiresDataReset = $this->regularAssessmentConfigurationRequiresDataReset($existingRules, $weights);
        $configurationChanged = $regularConfigurationChanged || $recoveryConfigurationChanged;

        if (! $configurationChanged) {
            return redirect()->route('academic-years.periods.index', $academicYear)
                ->with('status', __('A configuração de avaliação já estava atualizada. Nenhum lançamento foi alterado.'));
        }

        if ($storedGradeCount > 0 && $requiresDataReset && ! $request->boolean('confirm_delete_assessment_data')) {
            return back()
                ->withInput()
                ->with('assessment_change_warning', [
                    'period_id' => $period->id,
                    'grade_count' => $storedGradeCount,
                ]);
        }

        DB::transaction(function () use ($existingRules, $weights, $names, $academicYear, $period, $data, $requiresDataReset): void {
            if ($requiresDataReset) {
                $existingRules->flatMap->assessments->each->delete();
                $existingRules->each->delete();
                DiaryAssessment::query()->where('academic_period_id', $period->id)->where('is_recovery', true)->delete();
                DiaryPeriodConfirmation::query()->where('academic_period_id', $period->id)->delete();

                $createdRules = collect();
                foreach ($weights as $index => $weight) {
                    $rule = SchoolAssessmentRule::query()->create([
                        'school_id' => $academicYear->school_id,
                        'academic_period_id' => $period->id,
                        'name' => $names[$index],
                        'position' => $index + 1,
                        'weight' => $weight,
                        'maximum_score' => 10,
                    ]);
                    $this->createAssessmentsForRule($academicYear->id, $rule);
                    $createdRules->put($rule->position, $rule);
                }

                $recoveryRule = $data['recovery_mode'] === AcademicPeriod::RECOVERY_REPLACE_ASSESSMENT
                    ? $createdRules->get((int) $data['recovery_replaced_position'])
                    : null;
                $period->update([
                    'recovery_mode' => $data['recovery_mode'],
                    'recovery_weight' => $data['recovery_mode'] === AcademicPeriod::RECOVERY_WEIGHTED ? $data['recovery_weight'] : null,
                    'recovery_replaced_rule_id' => $recoveryRule?->id,
                ]);

                if ($data['recovery_mode'] !== AcademicPeriod::RECOVERY_NONE) {
                    $this->createRecoveryAssessments($academicYear->id, $period);
                }

                return;
            }

            if ($existingRules->isEmpty()) {
                foreach ($weights as $index => $weight) {
                    $rule = SchoolAssessmentRule::query()->create([
                        'school_id' => $academicYear->school_id,
                        'academic_period_id' => $period->id,
                        'name' => $names[$index],
                        'position' => $index + 1,
                        'weight' => $weight,
                        'maximum_score' => 10,
                    ]);
                    $this->createAssessmentsForRule($academicYear->id, $rule);
                }

                $period->update([
                    'recovery_mode' => $data['recovery_mode'],
                    'recovery_weight' => $data['recovery_mode'] === AcademicPeriod::RECOVERY_WEIGHTED ? $data['recovery_weight'] : null,
                    'recovery_replaced_rule_id' => $data['recovery_mode'] === AcademicPeriod::RECOVERY_REPLACE_ASSESSMENT
                        ? SchoolAssessmentRule::query()->where('school_id', $academicYear->school_id)->where('academic_period_id', $period->id)->where('position', (int) $data['recovery_replaced_position'])->value('id')
                        : null,
                ]);

                if ($data['recovery_mode'] !== AcademicPeriod::RECOVERY_NONE) {
                    $this->createRecoveryAssessments($academicYear->id, $period);
                }

                return;
            }

            foreach ($existingRules->sortBy('position') as $rule) {
                $ruleIndex = ((int) $rule->position) - 1;

                if (array_key_exists($ruleIndex, $weights) && array_key_exists($ruleIndex, $names)) {
                    $rule->update([
                        'name' => $names[$ruleIndex],
                        'weight' => $weights[$ruleIndex],
                        'maximum_score' => 10,
                    ]);

                    $rule->assessments()->update([
                        'title' => $this->assessmentTitleForRule($rule, $names[$ruleIndex]),
                        'weight' => $weights[$ruleIndex],
                        'maximum_score' => 10,
                    ]);
                    if (! $rule->assessments()->exists()) {
                        $this->createAssessmentsForRule($academicYear->id, $rule);
                    }
                }
            }

            $period->update([
                'recovery_mode' => $data['recovery_mode'],
                'recovery_weight' => $data['recovery_mode'] === AcademicPeriod::RECOVERY_WEIGHTED ? $data['recovery_weight'] : null,
                'recovery_replaced_rule_id' => $data['recovery_mode'] === AcademicPeriod::RECOVERY_REPLACE_ASSESSMENT
                    ? $period->assessmentRules()->where('school_id', $academicYear->school_id)->where('position', (int) $data['recovery_replaced_position'])->value('id')
                    : null,
            ]);

            DiaryAssessment::query()
                ->where('academic_period_id', $period->id)
                ->where('is_recovery', true)
                ->update([
                    'title' => 'Recuperação',
                    'weight' => $data['recovery_mode'] === AcademicPeriod::RECOVERY_WEIGHTED ? $data['recovery_weight'] : 0,
                    'maximum_score' => 10,
                    'recovery_mode' => $data['recovery_mode'],
                    'recovery_replaced_rule_id' => $data['recovery_mode'] === AcademicPeriod::RECOVERY_REPLACE_ASSESSMENT
                        ? $period->assessmentRules()->where('school_id', $academicYear->school_id)->where('position', (int) $data['recovery_replaced_position'])->value('id')
                        : null,
                ]);

            if ($data['recovery_mode'] !== AcademicPeriod::RECOVERY_NONE) {
                $this->createRecoveryAssessments($academicYear->id, $period);
            }
        });

        return redirect()->route('academic-years.periods.index', $academicYear)
            ->with('status', $storedGradeCount > 0 && $requiresDataReset
                ? __('Forma de avaliação alterada. Os lançamentos anteriores foram apagados conforme a confirmação da gestão.')
                : __('Avaliações do período configuradas. As notas existentes foram preservadas.'));
    }

    /**
     * @param  Collection<int, SchoolAssessmentRule>  $existingRules
     * @param  array<int, int>  $weights
     * @param  array<int, string>  $names
     */
    private function regularAssessmentConfigurationChanged(Collection $existingRules, array $weights, array $names): bool
    {
        $orderedRules = $existingRules->sortBy('position')->values();

        if ($orderedRules->count() !== count($weights)) {
            return true;
        }

        foreach ($orderedRules as $index => $rule) {
            if ((int) $rule->position !== $index + 1) {
                return true;
            }

            if ((int) $rule->weight !== (int) $weights[$index]) {
                return true;
            }

            if ((string) $rule->name !== (string) $names[$index]) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, SchoolAssessmentRule>  $existingRules
     */
    private function regularAssessmentConfigurationRequiresDataReset(Collection $existingRules, array $weights): bool
    {
        $orderedRules = $existingRules->sortBy('position')->values();

        if ($orderedRules->count() !== count($weights)) {
            return true;
        }

        foreach ($orderedRules as $index => $rule) {
            if ((int) $rule->position !== $index + 1) {
                return true;
            }

        }

        return false;
    }

    /**
     * @param  Collection<int, SchoolAssessmentRule>  $existingRules
     * @param  array<int, int>  $weights
     * @param  array<int, string>  $names
     */
    private function regularAssessmentConfigurationTouchesRulesWithResults(Collection $existingRules, array $weights, array $names): bool
    {
        foreach ($existingRules as $rule) {
            $hasResults = $rule->assessments
                ->contains(fn (DiaryAssessment $assessment): bool => ! $assessment->is_recovery && $assessment->results->isNotEmpty());

            if (! $hasResults) {
                continue;
            }

            $index = ((int) $rule->position) - 1;

            if (! array_key_exists($index, $weights) || ! array_key_exists($index, $names)) {
                return true;
            }

            if ((int) $rule->weight !== (int) $weights[$index]) {
                return true;
            }

            if ((string) $rule->name !== (string) $names[$index]) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, SchoolAssessmentRule>  $existingRules
     * @param  array<int, int>  $weights
     * @param  array<int, string>  $names
     * @return Collection<int, SchoolAssessmentRule>
     */
    private function syncRegularAssessmentRules(AcademicYear $academicYear, AcademicPeriod $period, Collection $existingRules, array $weights, array $names, bool $protectRulesWithResults): Collection
    {
        $desiredCount = count($weights);

        foreach ($existingRules as $rule) {
            $hasResults = $rule->assessments
                ->contains(fn (DiaryAssessment $assessment): bool => ! $assessment->is_recovery && $assessment->results->isNotEmpty());

            if ($protectRulesWithResults && $hasResults) {
                continue;
            }

            if ((int) $rule->position > $desiredCount) {
                $rule->assessments()->delete();
                $rule->delete();
            }
        }

        for ($position = 1; $position <= $desiredCount; $position++) {
            $rule = SchoolAssessmentRule::query()
                ->where('school_id', $academicYear->school_id)
                ->where('academic_period_id', $period->id)
                ->where('position', $position)
                ->with('assessments.results')
                ->first();

            $hasResults = $rule?->assessments
                ->contains(fn (DiaryAssessment $assessment): bool => ! $assessment->is_recovery && $assessment->results->isNotEmpty()) ?? false;

            if ($rule && (! $protectRulesWithResults || ! $hasResults)) {
                if ($protectRulesWithResults) {
                    continue;
                }

                $rule->update([
                    'name' => $names[$position - 1],
                    'weight' => $weights[$position - 1],
                    'maximum_score' => 10,
                ]);
                $this->createAssessmentsForRule($academicYear->id, $rule->fresh());

                continue;
            }

            if (! $rule) {
                if ($protectRulesWithResults) {
                    continue;
                }

                $rule = SchoolAssessmentRule::query()->create([
                    'school_id' => $academicYear->school_id,
                    'academic_period_id' => $period->id,
                    'name' => $names[$position - 1],
                    'position' => $position,
                    'weight' => $weights[$position - 1],
                    'maximum_score' => 10,
                ]);
                $this->createAssessmentsForRule($academicYear->id, $rule);
            }
        }

        return $period->assessmentRules()
            ->where('school_id', $academicYear->school_id)
            ->with('assessments.results')
            ->orderBy('position')
            ->get();
    }

    private function recoveryConfigurationChanged(AcademicPeriod $period, array $data): bool
    {
        $period->loadMissing('recoveryReplacedRule');

        $currentMode = $period->recovery_mode ?? AcademicPeriod::RECOVERY_NONE;
        $requestedMode = $data['recovery_mode'];

        if ($currentMode !== $requestedMode) {
            return true;
        }

        if ($requestedMode === AcademicPeriod::RECOVERY_WEIGHTED) {
            return (int) $period->recovery_weight !== (int) $data['recovery_weight'];
        }

        if ($requestedMode === AcademicPeriod::RECOVERY_REPLACE_ASSESSMENT) {
            return (int) ($period->recoveryReplacedRule?->position ?? 0) !== (int) $data['recovery_replaced_position'];
        }

        return false;
    }

    private function assessmentTitleForRule(SchoolAssessmentRule $rule, string $name): string
    {
        return $name ?: $rule->label();
    }

    /**
     * @param  Collection<int, SchoolAssessmentRule>  $rules
     */
    private function updateRecoveryConfiguration(AcademicYear $academicYear, AcademicPeriod $period, Collection $rules, array $data): void
    {
        DiaryAssessment::query()
            ->where('academic_period_id', $period->id)
            ->where('is_recovery', true)
            ->delete();

        $recoveryRule = $data['recovery_mode'] === AcademicPeriod::RECOVERY_REPLACE_ASSESSMENT
            ? $rules->firstWhere('position', (int) $data['recovery_replaced_position'])
            : null;

        $period->update([
            'recovery_mode' => $data['recovery_mode'],
            'recovery_weight' => $data['recovery_mode'] === AcademicPeriod::RECOVERY_WEIGHTED ? $data['recovery_weight'] : null,
            'recovery_replaced_rule_id' => $recoveryRule?->id,
        ]);

        if ($data['recovery_mode'] !== AcademicPeriod::RECOVERY_NONE) {
            $this->createRecoveryAssessments($academicYear->id, $period->fresh());
        }
    }

    private function ensureCanChangeApprovedCalendar(Request $request, AcademicYear $academicYear): void
    {
        if (! $academicYear->approved_at || $request->user()->isAdministrator()) {
            return;
        }

        throw ValidationException::withMessages([
            'approved_at' => __('Calendário aprovado só pode ser alterado pela Administração global.'),
        ]);
    }

    private function ensureYearIsOpen(AcademicYear $academicYear, bool $planning = false): void
    {
        if (! ($planning ? $academicYear->isPlanningReadOnly() : $academicYear->isReadOnly())) {
            return;
        }

        throw ValidationException::withMessages([
            'closed_at' => __('Este ano letivo está fechado. Reabra o ano letivo antes de alterar períodos, consolidações ou comportamento.'),
        ]);
    }

    /** @return Collection<int, StudentEnrollment> */
    private function behaviorEnrollments(AcademicYear $academicYear): Collection
    {
        return StudentEnrollment::query()
            ->with(['student', 'schoolClass'])
            ->where('status', StudentEnrollment::STATUS_ENROLLED)
            ->whereHas('schoolClass', fn (Builder $query) => $query
                ->where('academic_year_id', $academicYear->id)
                ->where('active', true))
            ->orderBy(Person::query()->select('full_name')->whereColumn('people.id', 'student_enrollments.person_id'))
            ->get()
            ->sortBy(fn ($row) => $row->schoolClass->name.'|'.$row->school_class_id, SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    private function missingBehaviorGrades(AcademicYear $academicYear, AcademicPeriod $period): int
    {
        $enrollmentIds = $this->behaviorEnrollments($academicYear)->pluck('id');

        if ($enrollmentIds->isEmpty()) {
            return 0;
        }

        $launched = StudentBehaviorGrade::query()
            ->where('academic_period_id', $period->id)
            ->whereIn('student_enrollment_id', $enrollmentIds)
            ->count();

        return max(0, $enrollmentIds->count() - $launched);
    }

    private function createAssessmentsForRule(int $academicYearId, SchoolAssessmentRule $rule): void
    {
        $assignments = SchoolClassComponent::query()
            ->where('active', true)
            ->whereHas('schoolClass', fn (Builder $query) => $query->where('academic_year_id', $academicYearId)->where('active', true))
            ->whereHas('component.course', fn (Builder $query) => $query->where('academic_year_id', $academicYearId))
            ->get();

        foreach ($assignments as $assignment) {
            DiaryAssessment::query()->updateOrCreate(
                [
                    'school_class_id' => $assignment->school_class_id,
                    'curriculum_component_id' => $assignment->curriculum_component_id,
                    'academic_period_id' => $rule->academic_period_id,
                    'school_assessment_rule_id' => $rule->id,
                ],
                [
                    'teacher_person_id' => $assignment->teacher_person_id,
                    'title' => $rule->label(),
                    'weight' => $rule->weight,
                    'maximum_score' => $rule->maximum_score,
                    'assessment_date' => now()->toDateString(),
                ]
            );
        }
    }

    private function createRecoveryAssessments(int $academicYearId, AcademicPeriod $period): void
    {
        $assignments = SchoolClassComponent::query()
            ->where('active', true)
            ->whereHas('schoolClass', fn (Builder $query) => $query->where('academic_year_id', $academicYearId)->where('active', true))
            ->whereHas('component.course', fn (Builder $query) => $query->where('academic_year_id', $academicYearId))
            ->get();

        foreach ($assignments as $assignment) {
            DiaryAssessment::query()->updateOrCreate(
                [
                    'school_class_id' => $assignment->school_class_id,
                    'curriculum_component_id' => $assignment->curriculum_component_id,
                    'academic_period_id' => $period->id,
                    'is_recovery' => true,
                ],
                [
                    'school_assessment_rule_id' => null,
                    'teacher_person_id' => $assignment->teacher_person_id,
                    'title' => 'Recuperação',
                    'weight' => $period->recovery_mode === AcademicPeriod::RECOVERY_WEIGHTED ? $period->recovery_weight : 0,
                    'maximum_score' => 10,
                    'assessment_date' => now()->toDateString(),
                    'recovery_mode' => $period->recovery_mode,
                    'recovery_replaced_rule_id' => $period->recovery_replaced_rule_id,
                ]
            );
        }
    }

    private function applyPeriodToCalendarDays(AcademicPeriod $period): void
    {
        $now = now();
        $memoryDates = $period->academicYear->days()->where('type', CalendarDay::TYPE_MEMORY)
            ->get(['date'])->keyBy(fn (CalendarDay $day): string => $day->date->toDateString());

        foreach (CarbonPeriod::create($period->starts_at, $period->ends_at) as $date) {
            if ($memoryDates->has($date->toDateString())) {
                continue;
            }

            $isIgnoredWeekend = ($period->ignore_saturdays && $date->isSaturday())
                || ($period->ignore_sundays && $date->isSunday());

            CalendarDay::query()->updateOrCreate(
                [
                    'academic_year_id' => $period->academic_year_id,
                    'date' => $date->toDateTimeString(),
                ],
                [
                    'type' => $isIgnoredWeekend ? CalendarDay::TYPE_WEEKEND : CalendarDay::TYPE_SCHOOL_DAY,
                    'counts_as_school_day' => ! $isIgnoredWeekend,
                    'title' => $isIgnoredWeekend ? 'Fim de semana' : null,
                    'description' => null,
                    'updated_at' => $now,
                ]
            );
        }
    }

    private function resetCalendarDaysToVacation(AcademicYear $academicYear, $startsAt, $endsAt): void
    {
        $academicYear->days()
            ->where('type', '!=', CalendarDay::TYPE_MEMORY)
            ->whereDate('date', '>=', $startsAt->toDateString())
            ->whereDate('date', '<=', $endsAt->toDateString())
            ->update([
                'type' => CalendarDay::TYPE_FINAL_VACATION,
                'counts_as_school_day' => false,
                'title' => 'Férias',
                'description' => null,
            ]);
    }

    private function resetCalendarDaysOutsidePeriods(AcademicYear $academicYear, $startsAt, $endsAt): void
    {
        $periods = $academicYear->periods()->get(['id', 'starts_at', 'ends_at']);
        $preservedTypes = [
            CalendarDay::TYPE_HOLIDAY,
            CalendarDay::TYPE_TRAINING,
            CalendarDay::TYPE_CLASS_COUNCIL,
            CalendarDay::TYPE_MEMORY,
            CalendarDay::TYPE_OTHER,
        ];

        foreach (CarbonPeriod::create($startsAt, $endsAt) as $date) {
            $belongsToPeriod = $periods->contains(
                fn (AcademicPeriod $period): bool => $date->betweenIncluded($period->starts_at, $period->ends_at)
            );

            if ($belongsToPeriod) {
                continue;
            }

            $calendarDay = $academicYear->days()
                ->whereDate('date', $date->toDateString())
                ->first();

            if (in_array($calendarDay?->type, $preservedTypes, true)) {
                continue;
            }

            CalendarDay::query()->updateOrCreate(
                [
                    'academic_year_id' => $academicYear->id,
                    'date' => $date->toDateTimeString(),
                ],
                [
                    'type' => $date->isWeekend() ? CalendarDay::TYPE_WEEKEND : CalendarDay::TYPE_FINAL_VACATION,
                    'counts_as_school_day' => false,
                    'title' => $date->isWeekend() ? null : 'Férias',
                    'description' => null,
                ]
            );
        }
    }

    private function normalizeRecessBetweenPeriods(AcademicYear $academicYear): void
    {
        $periods = $academicYear->periods()
            ->orderBy('starts_at')
            ->get()
            ->values();

        if ($periods->count() < 2) {
            return;
        }

        $preservedTypes = [
            CalendarDay::TYPE_WEEKEND,
            CalendarDay::TYPE_HOLIDAY,
            CalendarDay::TYPE_TRAINING,
            CalendarDay::TYPE_CLASS_COUNCIL,
            CalendarDay::TYPE_MEMORY,
            CalendarDay::TYPE_OTHER,
        ];

        $periods->each(function (AcademicPeriod $period, int $index) use ($periods, $academicYear, $preservedTypes): void {
            $nextPeriod = $periods->get($index + 1);

            if (! $nextPeriod) {
                return;
            }

            $startsAt = $period->ends_at->copy()->addDay();
            $endsAt = $nextPeriod->starts_at->copy()->subDay();

            if ($startsAt->gt($endsAt)) {
                return;
            }

            foreach (CarbonPeriod::create($startsAt, $endsAt) as $date) {
                $calendarDay = $academicYear->days()
                    ->whereDate('date', $date->toDateString())
                    ->first();

                if ($date->isWeekend()) {
                    if (! $calendarDay) {
                        CalendarDay::query()->create([
                            'academic_year_id' => $academicYear->id,
                            'date' => $date->toDateTimeString(),
                            'type' => CalendarDay::TYPE_WEEKEND,
                            'counts_as_school_day' => false,
                            'title' => null,
                            'description' => null,
                        ]);
                    }

                    continue;
                }

                if ($calendarDay?->counts_as_school_day || in_array($calendarDay?->type, $preservedTypes, true)) {
                    continue;
                }

                CalendarDay::query()->updateOrCreate(
                    [
                        'academic_year_id' => $academicYear->id,
                        'date' => $date->toDateTimeString(),
                    ],
                    [
                        'type' => CalendarDay::TYPE_RECESS,
                        'counts_as_school_day' => false,
                        'title' => 'Recesso escolar',
                        'description' => null,
                    ]
                );
            }
        });
    }
}
