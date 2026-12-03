<?php

namespace App\Http\Controllers;

use App\Models\IssuedDocument;
use App\Models\PersonSchoolRole;
use App\Models\SchoolClassScheduleSlot;
use App\Support\PdfLetterhead;
use App\Support\PdfMetadata;
use App\Support\TeacherAccess;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class TeacherScheduleController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorizeTeacherView($request);
        $personId = $request->user()->person_id;

        return view('teacher-schedules.index', [
            'slots' => TeacherAccess::scheduleSlots($personId),
            'weekdays' => SchoolClassScheduleSlot::WEEKDAY_LABELS,
        ]);
    }

    public function pdf(Request $request): Response
    {
        $this->authorizeTeacherView($request);
        $person = $request->user()->person;
        $slots = TeacherAccess::scheduleSlots($request->user()->person_id);
        $school = $slots->first()?->schedule?->schoolClass?->academicYear?->school;
        $issuedDocument = $this->issuedDocument($request, $school?->id, $slots->count());

        $pdf = Pdf::loadView('reports.teacher-schedule', [
            'person' => $person,
            'slots' => $slots,
            'weekdays' => SchoolClassScheduleSlot::WEEKDAY_LABELS,
            'issuedDocument' => $issuedDocument,
            'verificationUrl' => route('documents.verify', $issuedDocument->verification_code),
            'letterhead' => PdfLetterhead::make($school),
        ])->setPaper('a4', 'landscape');

        return PdfMetadata::stream($pdf, 'beaba-meu-horario-'.now()->format('Ymd-His').'.pdf');
    }

    private function authorizeTeacherView(Request $request): void
    {
        abort_unless($request->user()->hasActiveRole(PersonSchoolRole::ROLE_TEACHER) || $request->user()->hasTeachingDiaries(), 403);
    }

    private function issuedDocument(Request $request, ?int $schoolId, int $slotCount): IssuedDocument
    {
        return IssuedDocument::query()->create([
            'uuid' => (string) Str::uuid(),
            'verification_code' => $this->verificationCode(),
            'type' => 'teacher-schedule',
            'person_id' => $request->user()->person_id,
            'school_id' => $schoolId,
            'issued_by_user_id' => $request->user()->id,
            'payload' => [
                'title' => __('Meu horário docente'),
                'slots_count' => $slotCount,
            ],
            'issued_at' => now(),
        ]);
    }

    private function verificationCode(): string
    {
        do {
            $code = 'BEABA-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4));
        } while (IssuedDocument::query()->where('verification_code', $code)->exists());

        return $code;
    }
}
