<?php

namespace App\Http\Controllers;

use App\Models\AcademicCourse;
use App\Models\SchoolClass;
use App\Models\StudentEnrollment;
use App\Support\CredentialRegistry;
use App\Support\SchoolRecordPdf;
use App\Support\TechnicalCredentialEligibility;
use App\Support\TechnicalDocumentReview;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TechnicalClassController extends Controller
{
    public function __construct(private TechnicalDocumentReview $review, private CredentialRegistry $registry) {}

    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user->canManagePeople(), 403);
        $courses = AcademicCourse::where('stage', AcademicCourse::STAGE_TECHNICAL)
            ->whereHas('technicalProgram')->whereHas('classes')
            ->when(! $user->isAdministrator(), fn ($q) => $q->whereHas('academicYear',
                fn ($years) => $years->whereIn('school_id', $user->visibleSchoolIds())))
            ->with('academicYear.school', 'technicalProgram', 'classes')->latest('id')->get()
            ->filter(fn ($course) => $user->canManageSchool($course->academicYear->school_id)
                && $course->technicalProgram->school_id === $course->academicYear->school_id);

        return view('technical-credentials.classes', compact('courses'));
    }

    public function show(Request $request, SchoolClass $class, AcademicCourse $course)
    {
        $school = $class->academicYear->school;
        $this->registry->authorize($request->user(), $school->id);
        $step = $request->query('etapa', 'conferencia');
        abort_unless(in_array($step, ['conferencia', 'historicos', 'diplomas', 'imprimir', 'lista'], true), 404);
        $rows = $this->review->roster($class, $course)->map(fn ($enrollment) =>
            ['student' => $enrollment->student, 'enrollment' => $enrollment] + $this->review->inspect($enrollment, $course));
        $kind = $step === 'diplomas' ? 'diploma' : 'history';
        $books = $this->registry->digitalBooks($request->user(), $school, $kind)->whereNull('scope')->get();
        $today = now('America/Cuiaba')->toDateString();
        $view = $step === 'lista' ? 'class-list' : 'class';

        return response()->view('technical-credentials.'.$view,
            compact('school', 'class', 'course', 'rows', 'step', 'books', 'today', 'kind'))
            ->header('Cache-Control', 'private, no-store');
    }

    // Um registro por requisição mantém a transação e os comprovantes de cada pessoa independentes.
    public function issue(Request $request, SchoolClass $class, AcademicCourse $course, StudentEnrollment $enrollment,
        string $kind, TechnicalCredentialController $controller, TechnicalCredentialEligibility $eligibility, SchoolRecordPdf $records)
    {
        $school = $class->academicYear->school;
        $this->registry->authorize($request->user(), $school->id);
        abort_unless($enrollment->school_class_id === $class->id && $this->review->roster($class, $course)->contains($enrollment), 404);
        $request->validate(['confirm_batch' => ['required', 'accepted']]);
        $row = $this->review->inspect($enrollment, $course);
        if (! $row[$kind.'_ready']) {
            throw ValidationException::withMessages(['document' => 'Registro já existente ou requisitos pendentes. Atualize a conferência da turma.']);
        }
        $request->merge(['course_id' => $course->id, 'kind' => 'diploma', 'module_key' => null,
            'history_code' => $row['history']?->verification_code]);
        if ($kind === 'history') {
            $controller->courseHistory($request, $enrollment, $eligibility, $records);
        } else {
            $controller->store($request, $enrollment, $eligibility);
        }
        $document = $this->review->documents($enrollment, $course, $kind === 'history'
            ? 'student-academic-history' : 'technical-course-diploma')->firstOrFail();

        return response()->json(['entry' => route('credential-registry.entry', $document->registration)]);
    }

    public function original(Request $request, SchoolClass $class, AcademicCourse $course, StudentEnrollment $enrollment, string $kind)
    {
        $this->registry->authorize($request->user(), $class->academicYear->school_id);
        abort_unless($enrollment->school_class_id === $class->id && $this->review->roster($class, $course)->contains($enrollment), 404);
        $document = $this->review->documents($enrollment, $course, $kind === 'history'
            ? 'student-academic-history' : 'technical-course-diploma')->firstOrFail();
        abort_unless($document->file_path && $document->registration->book->school_id === $class->academicYear->school_id, 404);

        return response($this->registry->bytes($document->file_path, $document->registration->document_sha256),
            200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store']);
    }
}
