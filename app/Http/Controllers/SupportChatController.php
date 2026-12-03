<?php

namespace App\Http\Controllers;

use App\Models\PersonSchoolRole;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class SupportChatController extends Controller
{
    private const INBOX_SIZE = 20;

    private const HISTORY_SIZE = 50;

    private const PRESENCE_SECONDS = 45;

    public function index(Request $request): View
    {
        return view('support.index', ['admin' => $this->isCentral($request)]);
    }

    public function state(Request $request): JsonResponse
    {
        $data = $request->validate([
            'conversation' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'in:open,closed'],
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        $admin = $this->isCentral($request);
        $conversations = $this->conversations($request);
        $selected = empty($data['conversation']) ? null : (clone $conversations)->findOrFail($data['conversation']);
        $incoming = fn (Builder $query) => $query->where('from_support', ! $admin);
        $search = $data['q'] ?? '';
        $inbox = $conversations
            ->with(['latestMessage:id,conversation_id,body', ...($admin ? ['requester:id,name'] : [])])
            ->withCount(['messages as unread_count' => fn (Builder $query) => $incoming($query)->whereNull('read_at')])
            ->withMax(['messages as delivery_through' => fn (Builder $query) => $incoming($query)->whereNull('delivered_at')], 'id')
            ->when(($data['status'] ?? null) === 'open', fn (Builder $query) => $query->whereNull('closed_at'))
            ->when(($data['status'] ?? null) === 'closed', fn (Builder $query) => $query->whereNotNull('closed_at'))
            ->when($search !== '', function (Builder $query) use ($admin, $search): void {
                $query->where(function (Builder $query) use ($admin, $search): void {
                    $query->whereLike('subject', '%'.$search.'%');
                    if ($admin) {
                        $query->orWhereHas('requester', fn (Builder $query) => $query->whereLike('name', '%'.$search.'%'));
                    }
                });
            })
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->simplePaginate(self::INBOX_SIZE, page: (int) ($data['page'] ?? 1));

        return $this->privateJson([
            'online' => $admin ? null : $this->teamIsOnline(),
            'conversations' => $inbox->getCollection()->map(fn (SupportConversation $conversation): array => [
                ...$this->conversationData($conversation, $admin),
                'preview' => Str::limit($conversation->latestMessage?->body ?? '', 110),
                'unread' => (int) $conversation->unread_count,
                'delivery_through' => $conversation->delivery_through ? (int) $conversation->delivery_through : null,
            ]),
            'has_next' => $inbox->hasMorePages(),
            'selected' => $selected ? [
                ...$this->conversationData($selected, $admin),
                ...$this->messagePage($selected, $admin),
            ] : null,
        ]);
    }

    public function history(Request $request, int $conversation): JsonResponse
    {
        $data = $request->validate(['before' => ['required', 'integer', 'min:1']]);
        $thread = $this->conversations($request)->findOrFail($conversation);

        return $this->privateJson($this->messagePage($thread, $this->isCentral($request), (int) $data['before']));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:5000'],
            'request_id' => ['required', 'uuid'],
        ]);
        $userId = $request->user()->id;

        $thread = DB::transaction(function () use ($data, $userId): SupportConversation {
            User::query()->lockForUpdate()->findOrFail($userId);

            $thread = SupportConversation::query()->firstOrCreate([
                'user_id' => $userId,
                'request_id' => $data['request_id'],
            ], [
                'subject' => $data['subject'],
                'last_message_at' => now(),
            ]);

            if ($thread->wasRecentlyCreated) {
                $thread->messages()->create([
                    'author_user_id' => $userId,
                    'request_id' => $data['request_id'],
                    'from_support' => false,
                    'body' => $data['body'],
                ]);
            }

            return $thread;
        }, attempts: 3);

        return $this->privateJson(['id' => $thread->id], $thread->wasRecentlyCreated ? 201 : 200);
    }

    public function reply(Request $request, int $conversation): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'request_id' => ['required', 'uuid'],
        ]);
        $admin = $this->isCentral($request);

        $message = DB::transaction(function () use ($request, $conversation, $data, $admin): SupportMessage {
            $thread = $this->conversations($request)->lockForUpdate()->findOrFail($conversation);
            $message = $thread->messages()->firstOrCreate(
                ['request_id' => $data['request_id']],
                ['author_user_id' => $request->user()->id, 'from_support' => $admin, 'body' => $data['body']],
            );

            abort_unless((int) $message->author_user_id === $request->user()->id && $message->from_support === $admin, 409);

            if ($message->wasRecentlyCreated) {
                $thread->update(['last_message_at' => $message->created_at, 'closed_at' => null]);
            }

            return $message;
        }, attempts: 3);

        return $this->privateJson(['id' => $message->id], $message->wasRecentlyCreated ? 201 : 200);
    }

    public function status(Request $request, int $conversation): JsonResponse
    {
        $data = $request->validate(['closed' => ['required', 'boolean']]);

        $closed = DB::transaction(function () use ($request, $conversation, $data): bool {
            $thread = $this->conversations($request)->lockForUpdate()->findOrFail($conversation);
            $thread->update(['closed_at' => $data['closed'] ? ($thread->closed_at ?? now()) : null]);

            return $thread->closed_at !== null;
        }, attempts: 3);

        return $this->privateJson(['closed' => $closed]);
    }

    public function receipts(Request $request): Response
    {
        $data = $request->validate([
            'delivered' => ['sometimes', 'array', 'max:'.self::INBOX_SIZE],
            'delivered.*' => ['required', 'array:conversation,through'],
            'delivered.*.conversation' => ['required', 'integer', 'min:1'],
            'delivered.*.through' => ['required', 'integer', 'min:1'],
            'read' => ['nullable', 'array:conversation,through', 'required_array_keys:conversation,through'],
            'read.conversation' => ['required_with:read', 'integer', 'min:1'],
            'read.through' => ['required_with:read', 'integer', 'min:1'],
            'presence' => ['sometimes', 'boolean'],
        ]);

        $admin = $this->isCentral($request);
        $read = $data['read'] ?? null;
        $delivered = collect($data['delivered'] ?? []);
        $ids = $delivered->pluck('conversation')->when($read, fn ($ids) => $ids->push($read['conversation']));
        $threads = $ids->isEmpty()
            ? collect()
            : $this->conversations($request)->whereKey($ids->unique()->all())->get()->keyBy('id');

        foreach ($delivered as $receipt) {
            $thread = $threads->get($receipt['conversation']);
            if ($thread) {
                $this->recordReceipt($thread, ! $admin, (int) $receipt['through'], read: false);
            }
        }

        if ($read && ($thread = $threads->get($read['conversation']))) {
            $this->recordReceipt($thread, ! $admin, (int) $read['through'], read: true);
        }

        if ($admin && ($data['presence'] ?? false)) {
            $now = now();
            DB::table('users')->where('id', $request->user()->id)
                ->where(fn (QueryBuilder $query) => $query->whereNull('support_available_at')
                    ->orWhere('support_available_at', '<=', $now->copy()->subSeconds(15)))
                ->update(['support_available_at' => $now]);
        }

        return response()->noContent();
    }

    private function recordReceipt(SupportConversation $thread, bool $fromSupport, int $through, bool $read): void
    {
        $messages = $thread->messages()->where('from_support', $fromSupport);
        if (! (clone $messages)->whereKey($through)->exists()) {
            return;
        }

        $messages->where('id', '<=', $through);
        $now = now();
        (clone $messages)->whereNull('delivered_at')->toBase()->update(['delivered_at' => $now]);

        if ($read) {
            $messages->whereNull('read_at')->toBase()->update(['read_at' => $now]);
        }
    }

    private function conversationData(SupportConversation $thread, bool $admin): array
    {
        return [
            'id' => $thread->id,
            'subject' => $thread->subject,
            'requester' => $admin ? $thread->requester?->name : null,
            'closed' => $thread->closed_at !== null,
            'last_message_at' => $thread->last_message_at->toIso8601String(),
        ];
    }

    private function messagePage(SupportConversation $thread, bool $admin, ?int $before = null): array
    {
        $page = $thread->messages()
            ->when($before !== null, fn ($query) => $query->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit(self::HISTORY_SIZE + 1)
            ->get();
        $messages = $page->take(self::HISTORY_SIZE)->reverse()->values();

        return [
            'messages' => $messages->map(fn (SupportMessage $message): array => [
                'id' => $message->id,
                'body' => $message->body,
                'outgoing' => $message->from_support === $admin,
                'created_at' => $message->created_at->toIso8601String(),
                'delivered_at' => $message->delivered_at?->toIso8601String(),
                'read_at' => $message->read_at?->toIso8601String(),
            ]),
            'before' => $page->count() > self::HISTORY_SIZE ? $messages->first()->id : null,
        ];
    }

    private function teamIsOnline(): bool
    {
        return User::query()
            ->where('support_available_at', '>', now()->subSeconds(self::PRESENCE_SECONDS))
            ->whereIn('person_id', PersonSchoolRole::activeAdministratorQuery()->select('person_id'))
            ->get(['id', 'person_id', 'preferred_role_view'])
            ->contains(fn (User $user): bool => $user->isAdministrator());
    }

    private function conversations(Request $request): Builder
    {
        return SupportConversation::query()
            ->when(! $this->isCentral($request), fn (Builder $query) => $query->where('user_id', $request->user()->id));
    }

    private function isCentral(Request $request): bool
    {
        return $request->routeIs('support.admin.*');
    }

    private function privateJson(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
