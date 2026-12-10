<?php

namespace App\Http\Controllers;

use App\Models\IssuedDocument;
use App\Models\OfficialDocument;
use App\Models\School;
use App\Models\User;
use App\Support\OfficialDocumentCompliance;
use App\Support\OfficialDocumentContent;
use App\Support\OfficialDocumentPdf;
use App\Support\PdfLetterhead;
use App\Support\PdfMetadata;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class OfficialDocumentController extends Controller
{
    public function create(Request $request, ?OfficialDocument $document = null): Response
    {
        if ($document) {
            abort_unless($request->user()->canManagePeople()
                && $request->user()->canManageSchool($document->school_id)
                && $this->canView($request, $document), 403);
        }

        return response()->view('official-documents.create', $this->listing($request)->getData() + [
            'sourceDocument' => $document,
            'editorContent' => $this->sanitizeContent((string) $request->old('content_html', $document?->content_html ?? '')),
            'schools' => $request->user()->canManagePeople() ? $this->availableSchools($request) : collect(),
        ]);
    }

    public function listing(Request $request): View
    {
        $user = $request->user();
        $tab = $request->query('visibility', 'public');
        $tab = $tab === 'private' ? 'mine' : $tab;
        abort_unless(in_array($tab, ['public', 'mine', 'all'], true), 404);
        abort_if($tab === 'all' && ! $user->isAdministrator(), 403);
        $visibleSchoolIds = $user->visibleSchoolIds();

        return view('official-documents.create', [
            'tab' => $tab,
            'recentDocuments' => OfficialDocument::query()
                ->when($request->filled('q'), fn ($query) => $query->where('title', 'like', '%'.trim((string) $request->input('q')).'%'))
                ->with(['school', 'issuedDocument.issuedBy.person', 'createdBy.person', 'privateOwner.person'])
                ->when($tab === 'public', function ($query) use ($user, $visibleSchoolIds): void {
                    $query->where('visibility', OfficialDocument::VISIBILITY_PUBLIC)
                        ->when(! $user->isAdministrator(), fn ($query) => $query->whereIn('school_id', $visibleSchoolIds));
                })
                ->when($tab === 'mine', function ($query) use ($user, $visibleSchoolIds): void {
                    $query->where(function ($query) use ($user, $visibleSchoolIds): void {
                        $query->where(function ($query) use ($user): void {
                            $query->where('visibility', OfficialDocument::VISIBILITY_PRIVATE)
                                ->where('private_owner_user_id', $user->id);
                        })->orWhere(function ($query) use ($user, $visibleSchoolIds): void {
                            $query->where('visibility', OfficialDocument::VISIBILITY_PUBLIC)
                                ->where('created_by_user_id', $user->id)
                                ->when(! $user->isAdministrator(), fn ($query) => $query->whereIn('school_id', $visibleSchoolIds));
                        });
                    });
                })
                ->latest('id')
                ->paginate(5)->withQueryString(),
        ]);
    }

    public function store(Request $request): Response
    {
        abort_unless($request->user()->canManagePeople(), 403);

        $availableSchoolIds = $this->availableSchools($request)->pluck('id')->all();

        $data = $request->validate([
            'school_id' => ['required', Rule::in($availableSchoolIds)],
            'type' => ['nullable', Rule::in(array_keys(OfficialDocument::TYPE_LABELS))],
            'title' => ['required', 'string', 'max:255'],
            'content_html' => ['required', 'string', 'max:6000000'],
            'orientation' => ['required', Rule::in(['portrait', 'landscape'])],
            'letterhead_scope' => ['nullable', Rule::in([OfficialDocument::LETTERHEAD_SCHOOL, OfficialDocument::LETTERHEAD_MAINTAINER])],
            'line_spacing' => ['required', 'numeric', 'min:1', 'max:2'],
            'visibility' => ['required', Rule::in([OfficialDocument::VISIBILITY_PUBLIC, OfficialDocument::VISIBILITY_PRIVATE])],
            'signature_mode' => ['nullable', Rule::in(['physical', 'digital'])],
        ]);

        $school = School::query()->findOrFail($data['school_id']);
        abort_unless($request->user()->canManageSchool($school->id), 403);

        $letterheadScope = $data['letterhead_scope'] ?? OfficialDocument::LETTERHEAD_SCHOOL;
        if ($message = OfficialDocumentCompliance::schoolMessage($school)) {
            throw ValidationException::withMessages(['school_id' => $message]);
        }

        $content = $this->sanitizeContent($data['content_html']);

        if (blank(strip_tags($content)) && ! str_contains($content, '<img ')) {
            throw ValidationException::withMessages([
                'content_html' => __('Digite o conteúdo do documento antes de gerar o PDF.'),
            ]);
        }

        return DB::transaction(function () use ($request, $school, $data, $content, $letterheadScope): Response {
            $officialDocument = OfficialDocument::query()->create([
                'school_id' => $school->id,
                'created_by_user_id' => $request->user()->id,
                'private_owner_user_id' => $data['visibility'] === OfficialDocument::VISIBILITY_PRIVATE
                    ? $request->user()->id : null,
                'type' => $data['type'] ?? OfficialDocument::TYPE_OTHER,
                'title' => $data['title'],
                'content_html' => $content,
                'paper_size' => 'a4',
                'orientation' => $data['orientation'],
                'line_spacing' => $data['line_spacing'],
                'visibility' => $data['visibility'],
            ]);

            $issuedDocument = $this->issuedDocument($request, $officialDocument, $letterheadScope);
            $officialDocument->update(['issued_document_id' => $issuedDocument->id]);

            return $this->archivedPdf($officialDocument);
        });
    }

    public function reissue(Request $request, OfficialDocument $document): Response
    {
        abort_unless($this->canView($request, $document), 403);

        return DB::transaction(function () use ($document): Response {
            $document = OfficialDocument::query()->lockForUpdate()->findOrFail($document->id);
            abort_unless($document->issuedDocument, 404);

            return $this->archivedPdf($document);
        });
    }

    public function updateVisibility(Request $request, OfficialDocument $document): RedirectResponse
    {
        abort_unless($request->user()->isAdministrator(), 403);

        $data = $request->validate([
            'visibility' => ['required', Rule::in([OfficialDocument::VISIBILITY_PUBLIC, OfficialDocument::VISIBILITY_PRIVATE])],
            'private_owner_user_id' => [
                Rule::requiredIf($request->input('visibility') === OfficialDocument::VISIBILITY_PRIVATE),
                'nullable', 'integer', Rule::exists('users', 'id'),
            ],
        ]);

        $document->update([
            'visibility' => $data['visibility'],
            'private_owner_user_id' => $data['visibility'] === OfficialDocument::VISIBILITY_PRIVATE
                ? $data['private_owner_user_id'] : null,
        ]);

        return redirect()->route('official-documents.create', [
            'visibility' => $data['visibility'] === OfficialDocument::VISIBILITY_PRIVATE ? 'all' : 'public',
        ])
            ->with('status', __('Visibilidade do documento atualizada.'));
    }

    public function choosePrivateOwner(Request $request, OfficialDocument $document): Response
    {
        abort_unless($request->user()->isAdministrator(), 403);
        abort_unless($document->visibility === OfficialDocument::VISIBILITY_PUBLIC, 404);

        $users = User::query()->with('person:id,full_name')
            ->get(['id', 'person_id', 'name', 'email'])
            ->sortBy(fn (User $user): string => mb_strtolower(Str::ascii($user->person?->full_name ?: $user->name)))
            ->values();

        return response()->view('official-documents.choose-private-owner', [
            'document' => $document->load('school'),
            'users' => $users,
        ]);
    }

    public function destroy(Request $request, OfficialDocument $document): RedirectResponse
    {
        $tab = DB::transaction(function () use ($request, $document): string {
            $document = OfficialDocument::query()->lockForUpdate()->findOrFail($document->id);
            abort_unless($request->user()->isAdministrator()
                || ($document->visibility === OfficialDocument::VISIBILITY_PRIVATE
                    && $document->private_owner_user_id === $request->user()->id), 403);

            $issued = $document->issuedDocument;
            if ($issued?->signatureVersions()->exists()) {
                throw ValidationException::withMessages(['document' => __('O documento possui assinaturas arquivadas e precisa ser preservado.')]);
            }
            $filePath = $issued?->file_path;
            $tab = $document->visibility === OfficialDocument::VISIBILITY_PUBLIC ? 'public'
                : ($document->private_owner_user_id === $request->user()->id ? 'mine' : 'all');

            $document->delete();
            $issued?->delete();

            if ($filePath && Storage::disk('local')->exists($filePath)) {
                abort_unless(Storage::disk('local')->delete($filePath), 500);
            }

            return $tab;
        });

        return redirect()->route('official-documents.create', ['visibility' => $tab])
            ->with('status', __('Documento excluído.'));
    }

    private function canView(Request $request, OfficialDocument $document): bool
    {
        $user = $request->user();

        return $user->isAdministrator()
            || ($document->visibility === OfficialDocument::VISIBILITY_PRIVATE
                ? $document->private_owner_user_id === $user->id
                : in_array($document->school_id, $user->visibleSchoolIds(), true));
    }

    private function archivedPdf(OfficialDocument $document): Response
    {
        $issued = $document->issuedDocument;
        $disk = Storage::disk('local');
        if ($issued->file_path) {
            // Never silently replace an archived generation with a fresh render.
            abort_unless($disk->exists($issued->file_path), 404);
            $bytes = $disk->get($issued->file_path);
        } else {
            $document->loadMissing('school');
            $letterhead = PdfLetterhead::make($document->school);
            if ($document->letterheadScope() === OfficialDocument::LETTERHEAD_MAINTAINER) {
                $letterhead = array_replace(PdfLetterhead::make(), ['footer_lines' => $letterhead['footer_lines']]);
            }

            $pdf = app(OfficialDocumentPdf::class)->make([
                'officialDocument' => $document,
                'issuedDocument' => $issued,
                'verificationUrl' => route('documents.verify', $issued->verification_code),
                'letterhead' => $letterhead,
            ]);
            $response = PdfMetadata::stream($pdf, $this->filename($document), $document->title.' - Beabá');
            $bytes = $response->getContent();
            $path = 'issued-documents/'.$issued->uuid.'.pdf';
            abort_unless($disk->put($path, $bytes), 500);
            $issued->update(['file_path' => $path]);
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->filename($document).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function issuedDocument(Request $request, OfficialDocument $officialDocument, string $letterheadScope): IssuedDocument
    {
        return IssuedDocument::query()->create([
            'uuid' => (string) Str::uuid(),
            'verification_code' => $this->verificationCode(),
            'type' => 'official-document',
            'person_id' => $request->user()->person_id,
            'school_id' => $officialDocument->school_id,
            'issued_by_user_id' => $request->user()->id,
            'payload' => [
                'title' => $officialDocument->title,
                'official_document_id' => $officialDocument->id,
                'official_document_type' => $officialDocument->type,
                'official_document_type_label' => $officialDocument->typeLabel(),
                'letterhead_scope' => $letterheadScope,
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

    private function filename(OfficialDocument $document): string
    {
        return 'beaba-documento-'.Str::slug($document->title).'-'.($document->issuedDocument?->issued_at ?? $document->created_at)->format('Ymd-His').'.pdf';
    }

    private function sanitizeContent(string $html): string
    {
        return app(OfficialDocumentContent::class)->sanitize($html);
    }

    private function availableSchools(Request $request)
    {
        return School::query()
            ->where('active', true)
            ->when(! $request->user()->isAdministrator(), function ($query) use ($request): void {
                $query->whereIn('id', $request->user()->manageableSchoolIds());
            })
            ->orderBy('name')
            ->get();
    }
}
