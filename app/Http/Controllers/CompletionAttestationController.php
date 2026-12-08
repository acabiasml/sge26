<?php

namespace App\Http\Controllers;

use App\Models\IssuedDocument;
use App\Models\Person;
use App\Models\School;
use App\Models\User;
use App\Support\CompletionAttestation;
use App\Support\CredentialRegistry;
use App\Support\PdfLetterhead;
use App\Support\PdfMetadata;
use App\Support\SchoolRecordPdf;
use App\Support\SchoolSignatureStaff;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class CompletionAttestationController extends Controller
{
    public function create(Request $request, Person $person): View
    {
        $user = $request->user();
        $this->authorizePerson($user, $person);
        $schools = School::query()
            ->when(! $user->isAdministrator(), fn (Builder $query) => $query->whereKey($user->manageableSchoolIds()))
            ->orderBy('name')->get();

        return view('document-issuance.completion-attestation', [
            'person' => $person,
            'schools' => $schools,
            'stages' => CompletionAttestation::STAGES,
            'currentYear' => now('America/Cuiaba')->year,
        ]);
    }

    public function store(Request $request, Person $person, SchoolRecordPdf $records, CredentialRegistry $archive): Response
    {
        $user = $request->user();
        $this->authorizePerson($user, $person);
        $data = $request->validate([
            'school_id' => ['required', 'integer'],
            'stage' => ['required', Rule::in(array_keys(CompletionAttestation::STAGES))],
            'completion_year' => ['required', 'digits:4', 'integer', 'min:1900', 'max:'.now('America/Cuiaba')->year],
            'modality' => ['nullable', 'string', 'max:100'],
            'source_reference' => ['nullable', 'string', 'max:200'],
            'signature_mode' => ['required', Rule::in(['physical', 'digital'])],
            'intent' => ['required', Rule::in(['preview', 'issue'])],
            'confirmed' => ['accepted_if:intent,issue'],
        ], [
            'confirmed.accepted_if' => __('Confirme a conclusão no acervo da escola antes de emitir o atestado.'),
        ]);
        abort_unless($user->canManageSchool((int) $data['school_id']), 403);
        $school = School::query()->findOrFail($data['school_id']);
        $stageLabel = CompletionAttestation::STAGES[$data['stage']];
        $staff = SchoolSignatureStaff::forSchool($school);
        $payload = [
            'title' => CompletionAttestation::TITLE.' do '.$stageLabel,
            'education_stage' => $data['stage'],
            'completion_year' => (int) $data['completion_year'],
            'modality' => $data['modality'] ?? null,
            'source_reference' => $data['source_reference'] ?? null,
            'signature_mode' => $data['signature_mode'],
            'signers' => [
                'Direção escolar'.($staff['diretor'] ? ' · '.$staff['diretor']->full_name : ''),
                'Secretaria escolar'.($staff['secretário'] ? ' · '.$staff['secretário']->full_name : ''),
            ],
        ];
        $letterhead = PdfLetterhead::make($school, $data['stage']);
        $render = fn (IssuedDocument $issuedDocument): Response => PdfMetadata::stream(
            Pdf::loadView('reports.certificates.completion-attestation', [
                'person' => $person, 'school' => $school, 'stageLabel' => $stageLabel,
                'issuedDocument' => $issuedDocument, 'letterhead' => $letterhead, 'signatureStaff' => $staff,
            ])->setPaper('a4', 'portrait'),
            'beaba-atestado-de-conclusao.pdf',
            $payload['title'],
        );

        if ($data['intent'] === 'preview') {
            return $render($records->draft($user, $school, CompletionAttestation::TYPE, $person->id, $payload));
        }

        $path = null;
        try {
            return DB::transaction(function () use ($user, $school, $person, $payload, $render, $archive, &$path): Response {
                $document = IssuedDocument::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'verification_code' => 'BEABA-'.implode('-', str_split(Str::upper(Str::random(12)), 4)),
                    'type' => CompletionAttestation::TYPE,
                    'school_id' => $school->id,
                    'person_id' => $person->id,
                    'issued_by_user_id' => $user->id,
                    'issued_at' => now(),
                    'payload' => $payload + ['confirmed_school_records' => true],
                ]);
                $response = $render($document);
                if ($payload['signature_mode'] === 'physical') {
                    $path = 'completion-attestations/'.$document->uuid.'.pdf';
                    $bytes = $response->getContent();
                    $archive->writePrivate($path, $bytes);
                    $document->update(['file_path' => $path, 'file_sha256' => hash('sha256', $bytes)]);
                }

                return $response;
            });
        } catch (\Throwable $exception) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }
    }

    private function authorizePerson(User $user, Person $person): void
    {
        abort_unless($user->canManagePeople(), 403);
        abort_unless(CompletionAttestation::people($user)->whereKey($person->id)->exists(), 404);
    }
}
