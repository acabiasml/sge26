<?php

namespace App\Http\Controllers;

use App\Models\PersonSchoolRole;
use App\Models\SupportAttachment;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SupportChatController extends Controller
{
    private const INBOX_SIZE = 20;

    private const HISTORY_SIZE = 50;

    private const PRESENCE_SECONDS = 90;

    public function index(Request $request): View
    {
        $data = $request->validate(['conversa' => ['nullable', 'integer', 'min:1'], 'situacao' => ['nullable', 'in:waiting']]);
        $conversation = isset($data['conversa']) ? $this->conversations($request)->findOrFail($data['conversa']) : null;

        return view('support.index', ['admin' => $this->isCentral($request), 'conversation' => $conversation, 'initialStatus' => $data['situacao'] ?? null]);
    }

    public function state(Request $request): JsonResponse
    {
        $data = $request->validate([
            'conversation' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'in:open,closed,waiting'],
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
            ->when($admin && ($data['status'] ?? null) === 'waiting', fn (Builder $query) => $query->awaitingReply())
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
                'preview' => Str::limit($conversation->latestMessage?->body ?: __('support.attachment'), 110),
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
        $data = $this->messageInput($request, ['subject' => ['required', 'string', 'max:120']]);
        $userId = $request->user()->id;

        $thread = $this->persistUploads($data['attachments'] ?? [], function (array $uploads) use ($data, $userId): SupportConversation {
            User::query()->lockForUpdate()->findOrFail($userId);

            $thread = SupportConversation::query()->firstOrCreate([
                'user_id' => $userId,
                'request_id' => $data['request_id'],
            ], [
                'subject' => $data['subject'],
                'last_message_at' => now(),
            ]);

            if ($thread->wasRecentlyCreated) {
                $message = $thread->messages()->create([
                    'author_user_id' => $userId,
                    'request_id' => $data['request_id'],
                    'from_support' => false,
                    'body' => $data['body'] ?? '',
                ]);
                $message->attachments()->createMany($uploads);
                $this->replyIfOffline($thread);
            }

            return $thread;
        });

        return $this->privateJson(['id' => $thread->id], $thread->wasRecentlyCreated ? 201 : 200);
    }

    public function reply(Request $request, int $conversation): JsonResponse
    {
        $data = $this->messageInput($request);
        $admin = $this->isCentral($request);

        $message = $this->persistUploads($data['attachments'] ?? [], function (array $uploads) use ($request, $conversation, $data, $admin): SupportMessage {
            $thread = $this->conversations($request)->lockForUpdate()->findOrFail($conversation);
            $message = $thread->messages()->firstOrCreate(
                ['request_id' => $data['request_id']],
                ['author_user_id' => $request->user()->id, 'from_support' => $admin, 'body' => $data['body'] ?? ''],
            );

            abort_unless((int) $message->author_user_id === $request->user()->id && $message->from_support === $admin, 409);

            if ($message->wasRecentlyCreated) {
                $message->attachments()->createMany($uploads);
                $wasClosed = $thread->closed_at !== null;
                $thread->update(['last_message_at' => $message->created_at, 'closed_at' => null]);
                if (! $admin) {
                    $this->replyIfOffline($thread, $wasClosed);
                }
            }

            return $message;
        });

        return $this->privateJson(['id' => $message->id], $message->wasRecentlyCreated ? 201 : 200);
    }

    public function attachment(Request $request, int $attachment): StreamedResponse
    {
        $file = SupportAttachment::query()->whereHas('message', fn (Builder $query) => $query
            ->whereIn('conversation_id', $this->conversations($request)->select('id')))->findOrFail($attachment);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($file->path), 404);
        $inline = $request->boolean('inline') && $file->canPreview();

        return $disk->response($file->path, $file->name, [
            'Content-Type' => $inline ? $file->mime_type : 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], $inline ? 'inline' : 'attachment');
    }

    public function notifications(Request $request): JsonResponse
    {
        $user = $request->user();
        $modes = $user->isAdministrator() ? ['user', 'admin'] : ['user'];
        $shortcuts = collect();
        $count = 0;
        $summary = $request->boolean('resumo');

        foreach ($modes as $mode) {
            $admin = $mode === 'admin';
            $unread = fn (Builder $query) => $query->where('from_support', ! $admin)->whereNull('read_at');
            $queue = SupportConversation::query()->whereHas('messages', $unread)
                ->when(! $admin, fn (Builder $query) => $query->where('user_id', $user->id));
            if ($summary) {
                $count += $queue->count();

                continue;
            }
            $shortcuts = $shortcuts->concat($queue->withMax(['messages as latest_unread_id' => $unread], 'id')
                ->get()->map(fn (SupportConversation $thread): array => [
                    'title' => $thread->subject,
                    'label' => __($admin ? 'support.center' : 'support.messages'),
                    'url' => route('support.'.$mode.'.index', ['conversa' => $thread->id]),
                    'order' => (int) $thread->latest_unread_id,
                ]));
        }

        return $this->privateJson([
            'count' => $summary ? $count : $shortcuts->count(),
            'shortcuts' => $shortcuts->sortByDesc('order')->values(),
        ]);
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
            return $this->presence($request);
        }

        return response()->noContent();
    }

    public function presence(Request $request): Response
    {
        $now = now();
        DB::table('users')->where('id', $request->user()->id)
            ->where(fn (QueryBuilder $query) => $query->whereNull('support_available_at')
                ->orWhere('support_available_at', '<=', $now->copy()->subSeconds(15)))
            ->update(['support_available_at' => $now]);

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
            ->with('attachments')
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
                'automatic' => $message->is_automatic,
                'created_at' => $message->created_at->toIso8601String(),
                'delivered_at' => $message->delivered_at?->toIso8601String(),
                'read_at' => $message->read_at?->toIso8601String(),
                'attachments' => $message->attachments->map(fn (SupportAttachment $file): array => [
                    'id' => $file->id,
                    'name' => $file->name,
                    'bytes' => $file->bytes,
                    'image' => $file->canPreview(),
                ]),
            ]),
            'before' => $page->count() > self::HISTORY_SIZE ? $messages->first()->id : null,
        ];
    }

    private function messageInput(Request $request, array $rules = []): array
    {
        $types = implode(',', SupportAttachment::EXTENSIONS);
        $data = $request->validate($rules + [
            'body' => ['required_without:attachments', 'nullable', 'string', 'max:5000'],
            'request_id' => ['required', 'uuid'],
            'attachments' => ['sometimes', 'array', 'list', 'max:'.SupportAttachment::MAX_FILES],
            'attachments.*' => ['required', 'file', 'mimes:'.$types, 'extensions:'.$types, 'max:'.SupportAttachment::MAX_KILOBYTES],
        ]);

        if (collect($data['attachments'] ?? [])->sum(fn ($file) => $file->getSize()) > SupportAttachment::MAX_KILOBYTES * 1024) {
            throw ValidationException::withMessages(['attachments' => __('support.ui.files_too_large')]);
        }

        return $data;
    }

    private function persistUploads(array $files, Closure $persist): SupportConversation|SupportMessage
    {
        $disk = Storage::disk('local');
        $uploads = [];
        $record = null;

        try {
            foreach ($files as $file) {
                $original = basename(str_replace('\\', '/', $file->getClientOriginalName()));
                $name = mb_substr(preg_replace('/\p{C}/u', '', $original) ?: 'anexo.'.$file->getClientOriginalExtension(), 0, 255);
                $mime = $file->getMimeType();
                $bytes = $file->getSize();
                $path = $disk->putFileAs('support-chat', $file, (string) Str::uuid());
                abort_if($path === false, 500);
                $uploads[] = ['path' => $path, 'name' => $name, 'mime_type' => $mime, 'bytes' => $bytes];
            }

            $record = DB::transaction(fn () => $persist($uploads), attempts: 3);

            return $record;
        } finally {
            if ($uploads !== [] && ! $record?->wasRecentlyCreated) {
                $disk->delete(array_column($uploads, 'path'));
            }
        }
    }

    private function teamIsOnline(): bool
    {
        return User::query()
            ->where('support_available_at', '>', now()->subSeconds(self::PRESENCE_SECONDS))
            ->whereIn('person_id', PersonSchoolRole::activeAdministratorQuery()->select('person_id'))
            ->get(['id', 'person_id', 'preferred_role_view'])
            ->contains(fn (User $user): bool => $user->isAdministrator());
    }

    private function replyIfOffline(SupportConversation $thread, bool $reopened = false): void
    {
        if ($this->teamIsOnline()) {
            return;
        }

        if (! $reopened && $thread->messages()->where('from_support', true)->latest('id')->first()?->is_automatic) {
            return;
        }

        $reply = $thread->messages()->create([
            'request_id' => (string) Str::uuid(),
            'from_support' => true,
            'is_automatic' => true,
            'body' => __('support.offline_reply'),
        ]);
        $thread->update(['last_message_at' => $reply->created_at]);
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
