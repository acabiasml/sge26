<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\PersonSchoolRole;
use App\Models\School;
use App\Models\SupportAttachment;
use App\Models\SupportConversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class SupportChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_waiting_queue_tracks_the_latest_human_message_in_open_conversations(): void
    {
        $requester = User::factory()->create();
        $conversation = $this->openConversation($requester);
        $admin = $this->administrator();
        $waiting = route('support.admin.state', ['status' => 'waiting']);

        $this->actingAs($admin)->getJson($waiting)->assertOk()->assertJsonPath('conversations.0.id', $conversation->id);
        $this->postJson(route('support.admin.reply', $conversation), ['body' => 'Em atendimento.', 'request_id' => (string) Str::uuid()])->assertCreated();
        $this->getJson($waiting)->assertOk()->assertJsonCount(0, 'conversations');

        $this->actingAs($requester)->postJson(route('support.user.reply', $conversation), ['body' => 'Tenho mais uma dúvida.', 'request_id' => (string) Str::uuid()])->assertCreated();
        $this->actingAs($admin)->getJson($waiting)->assertOk()->assertJsonPath('conversations.0.id', $conversation->id);
        $this->patchJson(route('support.admin.status', $conversation), ['closed' => true])->assertOk();
        $this->getJson($waiting)->assertOk()->assertJsonCount(0, 'conversations');
    }

    public function test_shared_inbox_tracks_delivery_and_reading_without_revealing_the_administrator(): void
    {
        $requester = User::factory()->create(['name' => 'Usuária de Teste']);
        $administrator = $this->administrator();
        $anotherAdministrator = $this->administrator();
        $conversation = $this->openConversation($requester);
        $conversationId = $conversation->id;
        $first = $conversation->messages()->where('from_support', false)->sole()->id;
        $userState = route('support.user.state', ['conversation' => $conversationId]);

        $this->getJson($userState)->assertOk()->assertJsonPath('online', false)
            ->assertJsonPath('selected.messages.0.delivered_at', null)
            ->assertJsonPath('selected.messages.0.read_at', null);

        $this->actingAs($administrator)->getJson(route('support.admin.state'))->assertOk()
            ->assertJsonPath('conversations.0.requester', $requester->name)
            ->assertJsonPath('conversations.0.unread', 1)
            ->assertJsonPath('conversations.0.delivery_through', $first);

        $receipt = ['conversation' => $conversationId, 'through' => $first];
        $this->postJson(route('support.admin.receipts'), ['delivered' => [$receipt], 'presence' => true])->assertNoContent();

        $this->actingAs($requester)->getJson($userState)->assertOk()->assertJsonPath('online', true)
            ->assertJsonPath('selected.messages.0.read_at', null);
        $this->assertNotNull($conversation->messages()->findOrFail($first)->delivered_at);

        $this->actingAs($anotherAdministrator)->postJson(route('support.admin.receipts'), ['read' => $receipt])->assertNoContent();
        $payload = ['body' => 'A equipe já recebeu sua mensagem.', 'request_id' => (string) Str::uuid()];
        $reply = route('support.admin.reply', $conversation);
        $replyId = $this->postJson($reply, $payload)->assertCreated()->json('id');
        $this->postJson($reply, $payload)->assertOk()->assertJsonPath('id', $replyId);
        $this->assertSame(3, $conversation->messages()->count());

        $this->actingAs($requester)->getJson($userState)->assertOk()
            ->assertJsonPath('selected.messages.2.body', $payload['body'])
            ->assertJsonPath('selected.messages.2.outgoing', false)
            ->assertJsonPath('conversations.0.unread', 2)
            ->assertJsonMissingPath('selected.messages.2.author_user_id')
            ->assertDontSee($anotherAdministrator->name);
        $this->assertNotNull($conversation->messages()->findOrFail($first)->read_at);

        $this->postJson(route('support.user.receipts'), [
            'read' => ['conversation' => $conversationId, 'through' => $replyId],
        ])->assertNoContent();
        $this->assertNotNull($conversation->messages()->findOrFail($replyId)->read_at);

        $this->travel(91)->seconds();
        $this->getJson($userState)->assertOk()->assertJsonPath('online', false);
    }

    public function test_only_the_requester_and_current_administrator_view_can_access_a_conversation(): void
    {
        $this->getJson(route('support.user.state'))->assertUnauthorized();
        $requester = User::factory()->create();
        $conversation = $this->openConversation($requester);
        $ownerPage = route('support.user.index');
        $centralPage = route('support.admin.index');
        $this->get($ownerPage)->assertOk()->assertSee('Nova conversa')->assertDontSee($centralPage);

        $other = User::factory()->create();
        $this->actingAs($other)->getJson(route('support.user.state'))->assertOk()->assertJsonCount(0, 'conversations');
        $this->getJson(route('support.user.state', ['conversation' => $conversation->id]))->assertNotFound();
        $this->getJson(route('support.user.history', [$conversation, 'before' => 999]))->assertNotFound();
        $this->postJson(route('support.user.reply', $conversation), [
            'body' => 'Resposta indevida', 'request_id' => (string) Str::uuid(),
        ])->assertNotFound();
        $this->get($centralPage)->assertForbidden();
        $this->postJson(route('support.admin.receipts'), ['presence' => true])->assertForbidden();
        $this->patchJson(route('support.admin.status', $conversation), ['closed' => true])->assertForbidden();

        $administrator = $this->administrator();
        $this->actingAs($administrator)->get($centralPage)->assertOk()->assertSee('Central de atendimento');
        $this->getJson(route('support.admin.state', ['conversation' => $conversation->id]))->assertOk();
        $this->getJson(route('support.user.state'))->assertOk()->assertJsonCount(0, 'conversations');

        $school = School::query()->create(['name' => 'Escola de Teste']);
        $administrator->person->schoolRoles()->create([
            'role' => PersonSchoolRole::ROLE_TEACHER, 'school_id' => $school->id, 'active' => true,
        ]);
        $administrator->update(['preferred_role_view' => PersonSchoolRole::ROLE_TEACHER]);
        $this->get($centralPage)->assertForbidden();
    }

    public function test_conversation_creation_is_idempotent_and_a_new_message_resumes_the_existing_history(): void
    {
        $requester = User::factory()->create();
        $administrator = $this->administrator();
        $data = ['subject' => 'Dúvida de acesso', 'body' => 'Olá!', 'request_id' => (string) Str::uuid()];
        $this->actingAs($requester)->postJson(route('support.user.store'), [
            ...$data, 'body' => '   ',
        ])->assertUnprocessable();
        $id = $this->postJson(route('support.user.store'), $data)->assertCreated()->json('id');
        $this->postJson(route('support.user.store'), $data)->assertOk()->assertJsonPath('id', $id);
        $this->assertDatabaseCount('support_conversations', 1);
        $this->assertDatabaseCount('support_messages', 2);

        $this->actingAs($administrator)->patchJson(route('support.admin.status', $id), ['closed' => true])
            ->assertOk()->assertJsonPath('closed', true);
        $this->getJson(route('support.admin.state', ['status' => 'closed']))->assertOk()
            ->assertJsonPath('conversations.0.id', $id);

        $this->actingAs($requester)->postJson(route('support.user.reply', $id), [
            'body' => 'Podemos continuar?', 'request_id' => (string) Str::uuid(),
        ])->assertCreated();
        $this->getJson(route('support.user.state', ['conversation' => $id]))->assertOk()
            ->assertJsonPath('selected.closed', false)
            ->assertJsonPath('selected.messages.0.body', $data['body'])
            ->assertJsonPath('selected.messages.2.body', 'Podemos continuar?');
    }

    public function test_older_messages_use_a_cursor_and_read_receipts_do_not_include_later_messages(): void
    {
        $requester = User::factory()->create();
        $conversation = $this->openConversation($requester);
        for ($index = 2; $index <= 52; $index++) {
            $conversation->messages()->create([
                'body' => 'Mensagem '.$index,
                'request_id' => (string) Str::uuid(),
                'author_user_id' => $requester->id,
                'from_support' => false,
            ]);
        }

        $admin = $this->administrator();
        $selected = $this->actingAs($admin)->getJson(route('support.admin.state', ['conversation' => $conversation->id]))
            ->assertOk()->assertJsonCount(50, 'selected.messages')->json('selected');
        $this->getJson(route('support.admin.history', [$conversation, 'before' => $selected['before']]))
            ->assertOk()->assertJsonCount(3, 'messages')->assertJsonPath('before', null);

        $lastId = $conversation->messages()->max('id');
        $this->postJson(route('support.admin.receipts'), [
            'read' => ['conversation' => $conversation->id, 'through' => $lastId - 1],
        ])->assertNoContent();
        $this->assertNotNull($conversation->messages()->findOrFail($lastId - 1)->read_at);
        $this->assertNull($conversation->messages()->findOrFail($lastId)->read_at);
    }

    public function test_participants_can_send_images_and_documents_with_private_previews_and_downloads(): void
    {
        Storage::fake('local');
        $requester = User::factory()->create();
        $administrator = $this->administrator();
        $this->actingAs($requester)->postJson(route('support.user.store'), [
            'subject' => 'Documentos', 'request_id' => (string) Str::uuid(),
        ])->assertUnprocessable();

        $form = [
            'subject' => 'Documentos',
            'request_id' => (string) Str::uuid(),
            'attachments' => [UploadedFile::fake()->image('foto.png')],
        ];
        $id = $this->post(route('support.user.store'), $form, ['Accept' => 'application/json'])->assertCreated()->json('id');
        $this->post(route('support.user.store'), $form, ['Accept' => 'application/json'])->assertOk()->assertJsonPath('id', $id);
        $image = SupportAttachment::query()->sole();
        Storage::disk('local')->assertExists($image->path);
        $this->assertCount(1, Storage::disk('local')->allFiles('support-chat'));

        $this->getJson(route('support.user.state', ['conversation' => $id]))->assertOk()
            ->assertJsonPath('selected.messages.0.attachments.0.name', 'foto.png')
            ->assertJsonPath('selected.messages.0.attachments.0.image', true)
            ->assertJsonMissingPath('selected.messages.0.attachments.0.path');

        $preview = route('support.user.attachment', [$image, 'inline' => 1]);
        $this->get($preview)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs(User::factory()->create())->get($preview)->assertNotFound();
        $this->get(route('support.admin.attachment', $image))->assertForbidden();

        $this->actingAs($administrator)->get(route('support.admin.attachment', $image))->assertDownload('foto.png');
        $this->post(route('support.admin.reply', $id), [
            'request_id' => (string) Str::uuid(),
            'body' => 'Segue o documento.',
            'attachments' => [UploadedFile::fake()->create('comprovante.pdf', 20, 'application/pdf')],
        ], ['Accept' => 'application/json'])->assertCreated();
        $pdf = SupportAttachment::query()->where('name', 'comprovante.pdf')->sole();
        $this->actingAs($requester)->get(route('support.user.attachment', [$pdf, 'inline' => 1]))
            ->assertDownload('comprovante.pdf')->assertHeader('Content-Type', 'application/octet-stream');
        $this->post(route('support.user.reply', $id), [
            'request_id' => (string) Str::uuid(),
            'attachments' => [UploadedFile::fake()->create('pagina.html', 1, 'text/html')],
        ], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertCount(2, Storage::disk('local')->allFiles('support-chat'));
    }

    public function test_bell_only_links_to_unread_conversations_for_the_recipient(): void
    {
        $administrator = $this->administrator();
        $requester = User::factory()->create();
        $other = User::factory()->create();
        $notifications = route('support.user.notifications');
        $this->actingAs($administrator)->postJson(route('support.admin.receipts'), ['presence' => true])->assertNoContent();
        $conversation = $this->openConversation($requester);
        $receipt = ['conversation' => $conversation->id, 'through' => $conversation->messages()->sole()->id];
        $this->getJson($notifications)->assertJsonPath('count', 0);
        $this->actingAs($other)->getJson($notifications)->assertJsonPath('count', 0);
        $this->get(route('support.user.index', ['conversa' => $conversation->id]))->assertNotFound();

        $adminUrl = route('support.admin.index', ['conversa' => $conversation->id]);
        $this->actingAs($administrator)->getJson($notifications)
            ->assertJsonPath('count', 1)->assertJsonPath('shortcuts.0.url', $adminUrl);
        $this->get($adminUrl)->assertOk()->assertSee('data-initial-conversation="'.$conversation->id.'"', false);
        $this->postJson(route('support.admin.receipts'), ['delivered' => [$receipt]])->assertNoContent();
        $this->getJson($notifications.'?resumo=1')->assertJsonPath('count', 1)->assertJsonCount(0, 'shortcuts');
        $this->postJson(route('support.admin.receipts'), ['read' => $receipt])->assertNoContent();
        $this->getJson($notifications)->assertJsonPath('count', 0);

        $replyId = $this->postJson(route('support.admin.reply', $conversation), [
            'body' => 'Boa tarde!', 'request_id' => (string) Str::uuid(),
        ])->assertCreated()->json('id');
        $this->actingAs($requester)->getJson($notifications)->assertJsonPath('count', 1)
            ->assertJsonPath('shortcuts.0.url', route('support.user.index', ['conversa' => $conversation->id]));
        $this->postJson(route('support.user.receipts'), ['read' => [...$receipt, 'through' => $replyId]])->assertNoContent();
        $this->getJson($notifications)->assertJsonPath('count', 0)->assertJsonCount(0, 'shortcuts');
    }

    public function test_offline_acknowledgment_is_sent_once_until_the_team_responds(): void
    {
        $requester = User::factory()->create();
        $conversation = $this->openConversation($requester);
        $auto = $conversation->messages()->where('is_automatic', true)->sole();
        $this->assertTrue($auto->from_support);
        $this->assertNull($auto->author_user_id);
        $this->assertSame(__('support.offline_reply'), $auto->body);
        $message = ['body' => 'Mais um detalhe.', 'request_id' => (string) Str::uuid()];
        $this->postJson(route('support.user.reply', $conversation), $message)->assertCreated();
        $this->postJson(route('support.user.reply', $conversation), $message)->assertOk();
        $this->assertSame(1, $conversation->messages()->where('is_automatic', true)->count());

        $this->actingAs($this->administrator())->postJson(route('support.admin.receipts'), ['presence' => true])->assertNoContent();
        $this->postJson(route('support.admin.reply', $conversation), [
            'body' => 'Estou verificando.', 'request_id' => (string) Str::uuid(),
        ])->assertCreated();
        $online = $this->openConversation($requester);
        $this->assertFalse($online->messages()->where('is_automatic', true)->exists());

        $this->travel(91)->seconds();
        $this->postJson(route('support.user.reply', $conversation), [
            'body' => 'Tem alguma novidade?', 'request_id' => (string) Str::uuid(),
        ])->assertCreated();
        $this->assertSame(2, $conversation->messages()->where('is_automatic', true)->count());
    }

    public function test_any_page_in_the_administrator_view_can_report_team_presence(): void
    {
        $administrator = $this->administrator();
        $requester = User::factory()->create();
        $presence = route('support.admin.presence');
        $profile = route('profile.edit');

        $this->postJson($presence)->assertUnauthorized();
        $this->actingAs($requester)->get($profile)->assertOk()->assertDontSee('data-support-presence-url');
        $this->postJson($presence)->assertForbidden();

        $this->actingAs($administrator)->get($profile)->assertOk()->assertSee('data-support-presence-url="'.$presence.'"', false);
        $lastAccess = $administrator->fresh()->last_access_at;
        $this->travel(2)->minutes();
        $this->postJson($presence)->assertNoContent();
        $this->assertEquals($lastAccess, $administrator->fresh()->last_access_at);

        $this->actingAs($requester)->getJson(route('support.user.state'))->assertOk()->assertJsonPath('online', true);
        $this->assertFalse($this->openConversation($requester)->messages()->where('is_automatic', true)->exists());

        $this->travel(70)->seconds();
        $this->actingAs($administrator)->postJson($presence)->assertNoContent();
        $this->travel(70)->seconds();
        $this->actingAs($requester)->getJson(route('support.user.state'))->assertOk()->assertJsonPath('online', true);
        $this->travel(21)->seconds();
        $this->getJson(route('support.user.state'))->assertOk()->assertJsonPath('online', false);
    }

    public function test_presence_does_not_renew_the_administrator_login_session(): void
    {
        config(['session.driver' => 'database']);
        $administrator = $this->administrator();
        $presence = route('support.admin.presence');
        $sessionId = Str::random(40);
        $handler = new DatabaseSessionHandler(DB::connection(), 'sessions', config('session.lifetime'), app());
        $handler->write($sessionId, serialize([Auth::guard('web')->getName() => $administrator->id]));
        $lastActivity = DB::table('sessions')->where('id', $sessionId)->value('last_activity');
        $this->withCredentials()->withCookie(config('session.cookie'), $sessionId);

        $this->travel(119)->minutes();
        $this->postJson($presence)->assertNoContent();
        $this->assertSame($lastActivity, DB::table('sessions')->where('id', $sessionId)->value('last_activity'));

        Auth::forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->travel(2)->minutes();
        $this->postJson($presence)->assertUnauthorized();
    }

    private function openConversation(User $user): SupportConversation
    {
        $id = $this->actingAs($user)->postJson(route('support.user.store'), [
            'subject' => 'Dúvida de acesso',
            'body' => 'Olá, preciso de ajuda.',
            'request_id' => (string) Str::uuid(),
        ])->assertCreated()->json('id');

        return SupportConversation::query()->findOrFail($id);
    }

    private function administrator(): User
    {
        $person = Person::query()->create(['full_name' => 'Administrador '.Str::random(12)]);
        $person->schoolRoles()->create(['role' => PersonSchoolRole::ROLE_ADMINISTRATOR, 'active' => true]);

        return User::factory()->create(['person_id' => $person->id]);
    }
}
