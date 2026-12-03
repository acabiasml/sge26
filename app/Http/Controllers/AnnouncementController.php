<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\School;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AnnouncementController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()->canManagePeople(), 403);

        return view('announcements.index', [
            'announcements' => Announcement::query()
                ->with('school')
                ->when($request->filled('q'), fn (Builder $query) => $query->where('title', 'like', '%'.trim((string) $request->input('q')).'%'))
                ->when(! $request->user()->isAdministrator(), fn (Builder $query) => $query->whereIn('school_id', $request->user()->manageableSchoolIds()))
                ->latest('starts_at')
                ->paginate(10),
            'schools' => $this->schools($request),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request);
        abort_unless($request->user()->isAdministrator() || $request->user()->canManageSchool((int) ($data['school_id'] ?? 0)), 403);

        Announcement::query()->create($data + [
            'created_by_user_id' => $request->user()->id,
        ]);

        return redirect()->route('announcements.index')
            ->with('status', __('Recado cadastrado com sucesso.'));
    }

    public function edit(Request $request, Announcement $announcement): View
    {
        $this->authorizeEdit($request, $announcement);

        return view('announcements.edit', ['announcement' => $announcement, 'schools' => $this->schools($request)]);
    }

    public function update(Request $request, Announcement $announcement): RedirectResponse
    {
        $this->authorizeEdit($request, $announcement);
        $data = $this->validatedData($request);
        abort_unless($request->user()->isAdministrator() || $request->user()->canManageSchool((int) ($data['school_id'] ?? 0)), 403);
        $announcement->update($data);

        return redirect()->route('announcements.index')->with('status', __('Recado atualizado com sucesso.'));
    }

    public function received(Request $request): View
    {
        $user = $request->user();
        $readByUser = fn (Builder $readers) => $readers->whereKey($user->id);

        return view('announcements.received', [
            'announcements' => Announcement::query()->forAudience($user)->with('school')
                ->where(fn (Builder $query) => $query->visibleNow()->orWhereHas('readers', $readByUser))
                ->withExists(['readers as was_read' => $readByUser])
                ->orderBy('was_read')->latest('starts_at')->paginate(15),
        ]);
    }

    public function seen(Request $request, Announcement $announcement): Response|RedirectResponse
    {
        abort_unless(Announcement::query()->visibleTo($request->user())->whereKey($announcement->id)->exists(), 403);
        DB::table('announcement_reads')->insertOrIgnore([
            'announcement_id' => $announcement->id,
            'user_id' => $request->user()->id,
            'seen_at' => now(),
        ]);

        return $request->boolean('voltar') ? back() : response()->noContent();
    }

    private function authorizeEdit(Request $request, Announcement $announcement): void
    {
        abort_unless($announcement->school_id === null
            ? $request->user()->isAdministrator()
            : $request->user()->canManageSchool($announcement->school_id), 403);
    }

    public function destroy(Request $request, Announcement $announcement): RedirectResponse
    {
        abort_unless($announcement->school_id === null
            ? $request->user()->isAdministrator()
            : $request->user()->canManageSchool($announcement->school_id), 403);

        $announcement->delete();

        return redirect()->route('announcements.index')
            ->with('status', __('Recado removido com sucesso.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request): array
    {
        $rules = [
            'school_id' => [$request->user()->isAdministrator() ? 'nullable' : 'required', 'nullable', 'integer', Rule::exists('schools', 'id')],
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:5000'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'highlight' => ['nullable', 'boolean'],
            'active' => ['nullable', 'boolean'],
        ];

        $data = $request->validate($rules);
        $data['school_id'] = $data['school_id'] ?? null;
        $data['highlight'] = $request->boolean('highlight');
        $data['active'] = $request->boolean('active');

        return $data;
    }

    private function schools(Request $request)
    {
        return School::query()
            ->when(! $request->user()->isAdministrator(), fn (Builder $query) => $query->whereIn('id', $request->user()->manageableSchoolIds()))
            ->orderBy('name')
            ->get();
    }
}
