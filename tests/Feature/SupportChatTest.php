<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\PersonSchoolRole;
use App\Models\School;
use App\Models\SupportConversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SupportChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_inbox_tracks_delivery_and_reading_without_revealing_the_administrator(): void
    {
        $requester = User::factory()->create(['name' => 'Usuária de Teste']);
        $administrator = $this->administrator();
        $anotherAdministrator = $this->administrator();
        $conversation = $this->openConversation($requester);
        $conversationId = $conversation->id;
        $first = $conversation->messages()->sole()->id;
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
        $this->assertNotNull($conversation->messages()->sole()->delivered_at);

        $this->actingAs($anotherAdministrator)->postJson(route('support.admin.receipts'), ['read' => $receipt])->assertNoContent();
        $payload = ['body' => 'A equipe já recebeu sua mensagem.', 'request_id' => (string) Str::uuid()];
        $reply = route('support.admin.reply', $conversation);
        $replyId = $this->postJson($reply, $payload)->assertCreated()->json('id');
        $this->postJson($reply, $payload)->assertOk()->assertJsonPath('id', $replyId);
        $this->assertSame(2, $conversation->messages()->count());

        $this->actingAs($requester)->getJson($userState)->assertOk()
            ->assertJsonPath('selected.messages.1.body', $payload['body'])
            ->assertJsonPath('selected.messages.1.outgoing', false)
            ->assertJsonPath('conversations.0.unread', 1)
            ->assertJsonMissingPath('selected.messages.1.author_user_id')
            ->assertDontSee($anotherAdministrator->name);
        $this->assertNotNull($conversation->messages()->findOrFail($first)->read_at);

        $this->postJson(route('support.user.receipts'), [
            'read' => ['conversation' => $conversationId, 'through' => $replyId],
        ])->assertNoContent();
        $this->assertNotNull($conversation->messages()->findOrFail($replyId)->read_at);

        $this->travel(46)->seconds();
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
        $this->assertDatabaseCount('support_messages', 1);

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
            ->assertJsonPath('selected.messages.1.body', 'Podemos continuar?');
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
            ->assertOk()->assertJsonCount(2, 'messages')->assertJsonPath('before', null);

        $lastId = $conversation->messages()->max('id');
        $this->postJson(route('support.admin.receipts'), [
            'read' => ['conversation' => $conversation->id, 'through' => $lastId - 1],
        ])->assertNoContent();
        $this->assertNotNull($conversation->messages()->findOrFail($lastId - 1)->read_at);
        $this->assertNull($conversation->messages()->findOrFail($lastId)->read_at);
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
