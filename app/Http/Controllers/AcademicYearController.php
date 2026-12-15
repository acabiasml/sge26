<?php

namespace App\Http\Controllers;

use App\Models\AcademicCourse;
use App\Models\AcademicYear;
use App\Models\CalendarDay;
use App\Models\School;
use App\Support\AcademicStructureStatus;
use App\Support\AcademicStructureValidator;
use App\Support\AcademicYearApproval;
use App\Support\AcademicYearClosureStatus;
use App\Support\UnifiedStudentHistorySynchronizer;
use Carbon\CarbonPeriod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AcademicYearController extends Controller
{
    public function create(Request $request, School $school): View
    {
        abort_unless($request->user()->canManageSchool($school->id), 403);

        return view('academic-years.create', [
            'school' => $school,
        ]);
    }

    public function store(Request $request, School $school): RedirectResponse
    {
        abort_unless($request->user()->canManageSchool($school->id), 403);

        $data = $this->validatedData($request) + ['school_id' => $school->id];

        $year = AcademicYear::query()->create($data);
        $this->generateInitialCalendar($year);

        return redirect()->route('schools.academic-years.index', $school)
            ->with('status', __('Ano letivo cadastrado com sucesso.'));
    }

    public function show(Request $request, AcademicYear $academicYear): View
    {
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);

        $academicYear->load([
            'school',
            'closedBy',
            'approvalDocuments',
            'periods.assessmentRules',
            'periods.diaryConsolidation',
            'days',
            'courses.components.area',
            'courses.classes',
            'classes.academicYear',
            'classes.courses.components',
            'classes.enrollments',
            'classes.componentAssignments.teacher',
            'classes.componentAssignments.component',
            'classes.schedules.slots',
        ]);

        $closureStatus = app(AcademicYearClosureStatus::class);

        return view('academic-years.show', [
            'academicYear' => $academicYear,
            'structureIssues' => AcademicStructureValidator::forAcademicYear($academicYear),
            'closureIssues' => $closureStatus->issues($academicYear),
            'canCloseAcademicYear' => $closureStatus->canClose($academicYear),
            'yearStatus' => AcademicStructureStatus::academicYear($academicYear),
        ]);
    }

    public function edit(Request $request, AcademicYear $academicYear): View
    {
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);

        return view('academic-years.edit', [
            'academicYear' => $academicYear,
        ]);
    }

    public function update(Request $request, AcademicYear $academicYear): RedirectResponse
    {
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);

        DB::transaction(function () use ($request, $academicYear): void {
            $year = AcademicYear::query()->lockForUpdate()->findOrFail($academicYear->id);
            if ($year->isPlanningReadOnly()) {
                throw ValidationException::withMessages(['closed_at' => __('Este ano letivo está bloqueado para edição.')]);
            }
            $data = $this->validatedData($request, $year);
            $this->ensureCanUpdateApprovedYear($request, $year, $data);

            $year->update($data);
        });

        return redirect()->route('academic-years.show', $academicYear)
            ->with('status', __('Ano letivo atualizado com sucesso.'));
    }

    public function destroy(Request $request, AcademicYear $academicYear): RedirectResponse
    {
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureYearIsOpen($academicYear);
        $this->ensureCanChangeApprovedCalendar($request, $academicYear);

        if ($academicYear->periods()->exists()) {
            return redirect()->route('schools.academic-years.index', $academicYear->school_id)
                ->with('error', __('Não é possível excluir um ano letivo que possui períodos associados.'));
        }
        if ($academicYear->approvalDocuments()->exists()) {
            return redirect()->route('schools.academic-years.index', $academicYear->school_id)
                ->with('error', __('Este ano letivo tem comprovantes de homologação arquivados.'));
        }

        $schoolId = $academicYear->school_id;
        $academicYear->delete();

        return redirect()->route('schools.academic-years.index', $schoolId)
            ->with('status', __('Ano letivo excluído com sucesso.'));
    }

    public function approve(Request $request, AcademicYear $academicYear, AcademicYearApproval $approval): RedirectResponse
    {
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);

        $data = $request->validate([
            'approved_at' => [Rule::requiredIf($academicYear->approved_at === null), 'nullable', 'date'],
            'approval_documents' => ['required', 'array', 'list', 'min:1'],
            'approval_documents.*' => ['required', 'file', 'mimes:pdf', 'extensions:pdf', 'max:20480'],
        ], [
            'approval_documents.required' => __('Envie pelo menos um PDF de comprovação.'),
            'approval_documents.*.mimes' => __('Os comprovantes devem ser arquivos PDF.'),
            'approval_documents.*.extensions' => __('Os comprovantes devem ter a extensão .pdf.'),
            'approval_documents.*.max' => __('Cada PDF de comprovação pode ter até 20 MB.'),
        ]);
        $approval->register($academicYear, $request->user(), $data['approved_at'] ?? null, $data['approval_documents']);

        return redirect()->route('academic-years.show', [$academicYear, 'section' => 'gestao'])
            ->with('status', $academicYear->approved_at
                ? __('Comprovantes arquivados com sucesso.')
                : __('Ano letivo homologado e comprovantes arquivados.'));
    }

    public function downloadApprovalDocument(Request $request, AcademicYear $academicYear, int $document): StreamedResponse
    {
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);

        $proof = $academicYear->approvalDocuments()->findOrFail($document);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($proof->path), 404);

        return $disk->download($proof->path, $proof->name, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function close(Request $request, AcademicYear $academicYear, AcademicYearClosureStatus $closureStatus, UnifiedStudentHistorySynchronizer $historySynchronizer): RedirectResponse
    {
        abort_unless($request->user()->canManageSchool($academicYear->school_id), 403);
        $this->ensureYearIsOpen($academicYear);

        $data = $request->validate([
            'closed_at' => ['required', 'date'],
            'closure_notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $errors = collect($closureStatus->issues($academicYear))
            ->where('level', 'error')
            ->pluck('message');

        if ($errors->isNotEmpty()) {
            throw ValidationException::withMessages([
                'closed_at' => $errors->implode(' '),
            ]);
        }

        $academicYear->classes()
            ->with(['enrollments.student', 'enrollments.courses'])
            ->get()
            ->flatMap->enrollments
            ->flatMap(fn ($enrollment) => $enrollment->courses
                ->whereIn('stage', [AcademicCourse::STAGE_ELEMENTARY, AcademicCourse::STAGE_HIGH_SCHOOL])
                ->map(fn ($course): array => ['student' => $enrollment->student, 'stage' => $course->stage]))
            ->filter(fn (array $item): bool => $item['student'] !== null)
            ->unique(fn (array $item): string => $item['student']->id.'-'.$item['stage'])
            ->each(fn (array $item) => $historySynchronizer->synchronize(
                $item['student'],
                $academicYear->school_id,
                $request->user()->person_id,
                $item['stage'],
            ));

        $academicYear->update([
            'closed_at' => $data['closed_at'],
            'closed_by_person_id' => $request->user()->person_id,
            'closure_notes' => $data['closure_notes'] ?? null,
        ]);

        return redirect()->route('academic-years.show', $academicYear)
            ->with('status', __('Ano letivo fechado. Os dados acadêmicos ficam preservados para emissão de documentos.'));
    }

    public function reopen(Request $request, AcademicYear $academicYear): RedirectResponse
    {
        abort_unless($request->user()->isAdministrator(), 403);

        $data = $request->validate([
            'reopen_reason' => ['required', 'string', 'max:2000'],
        ]);

        $academicYear->update([
            'closed_at' => null,
            'active' => true,
            'administrative_reopened_at' => now(),
            'closed_by_person_id' => null,
            'closure_notes' => trim(collect([
                $academicYear->closure_notes,
                'Reaberto em '.now()->timezone('America/Sao_Paulo')->format('d/m/Y H:i').' por '.$request->user()->person?->full_name.'. Motivo: '.$data['reopen_reason'],
            ])->filter()->implode("\n\n")),
        ]);

        return redirect()->route('academic-years.show', $academicYear)
            ->with('status', __('Ano letivo reaberto pela Administração global.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request, ?AcademicYear $academicYear = null): array
    {
        if ($request->filled('passing_points')) {
            $request->merge(['passing_points' => str_replace(',', '.', (string) $request->input('passing_points'))]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'reference_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after_or_equal:starts_at'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'passing_points' => ['nullable', 'numeric', 'min:0', 'max:100', 'multiple_of:0.5'],
            'minimum_attendance_percentage' => ['nullable', 'integer', 'min:1', 'max:100'],
            'approved_at' => [Rule::prohibitedIf($academicYear?->approved_at === null), 'nullable', 'date'],
            'active' => ['nullable', 'boolean'],
        ], ['approved_at.prohibited' => __('Registre a homologação no ano letivo e envie os comprovantes em PDF.')]);

        $data['active'] = $request->boolean('active');
        $data['passing_points'] ??= $academicYear?->passing_points ?? 24;
        $data['minimum_attendance_percentage'] ??= $academicYear?->minimum_attendance_percentage ?? 75;
        if ($academicYear && $data['minimum_attendance_percentage'] < AcademicYear::statutoryAttendanceMinimum($academicYear->courses)) {
            throw ValidationException::withMessages(['minimum_attendance_percentage' => __('As matrizes deste ano letivo exigem pelo menos 75% de frequência.')]);
        }

        return $data;
    }

    private function generateInitialCalendar(AcademicYear $academicYear): void
    {
        $now = now();
        $rows = [];

        foreach (CarbonPeriod::create($academicYear->starts_at, $academicYear->ends_at) as $date) {
            $isWeekend = $date->isWeekend();

            $rows[] = [
                'academic_year_id' => $academicYear->id,
                'date' => $date->toDateString(),
                'type' => $isWeekend ? CalendarDay::TYPE_WEEKEND : CalendarDay::TYPE_FINAL_VACATION,
                'counts_as_school_day' => false,
                'title' => $isWeekend ? null : 'Férias',
                'description' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            CalendarDay::query()->insert($rows);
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

    private function ensureYearIsOpen(AcademicYear $academicYear): void
    {
        if (! $academicYear->isReadOnly()) {
            return;
        }

        throw ValidationException::withMessages([
            'closed_at' => __('Este ano letivo está fechado. Reabra o ano letivo antes de fazer alterações.'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function ensureCanUpdateApprovedYear(Request $request, AcademicYear $academicYear, array $data): void
    {
        if (! $academicYear->approved_at || $request->user()->isAdministrator()) {
            return;
        }

        if (array_key_exists('approved_at', $data) && blank($data['approved_at'])) {
            throw ValidationException::withMessages([
                'approved_at' => __('Informe a data de aprovação do calendário.'),
            ]);
        }

        $protectedFields = [
            'name',
            'reference_year',
            'starts_at',
            'ends_at',
            'notes',
            'passing_points',
            'minimum_attendance_percentage',
            'active',
        ];

        $candidate = $academicYear->newInstance($academicYear->getAttributes(), true);
        $candidate->syncOriginal();
        $candidate->fill($data);

        foreach ($protectedFields as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            if ($candidate->isDirty($field)) {
                throw ValidationException::withMessages([
                    'approved_at' => __('Calendário aprovado só pode ter dados sensíveis alterados pela Administração global. A Gestão pode ajustar apenas a data de aprovação.'),
                ]);
            }
        }
    }
}
