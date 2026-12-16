<?php

use App\Mcp\Servers\JarvisServer;
use App\Mcp\Tools\Chats\ListConversationsTool;
use App\Mcp\Tools\Chats\SendMessageTool;
use App\Models\ChatContact;
use App\Models\ChatConversation;
use App\Models\ChatProvider;
use App\Models\Module;
use App\Models\SlackAccount;
use App\Models\SlackConversation;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappTarget;
use App\Models\Workspace;
use Database\Seeders\LookupSeeder;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Slack\FakeSlackApi;
use Tests\Fixtures\Whatsapp\FakeEvolutionApi;

beforeEach(function () {
    $this->seed(LookupSeeder::class);
    FakeEvolutionApi::install();
    FakeSlackApi::alongside();

    $this->workspace = Workspace::factory()->create();
    $this->owner = User::factory()->inWorkspace($this->workspace, [Module::CHATS, Module::WHATSAPP])->create(['email' => 'owner@example.com']);
    $providers = collect([ChatProvider::WHATSAPP, ChatProvider::SLACK])->mapWithKeys(fn (string $slug): array => [ChatProvider::idFor($slug) => ['enabled_by_id' => $this->owner->id]])->all();
    $this->workspace->chatProviders()->sync($providers);
    $this->owner->memberships()->sole()->chatProviders()->sync($providers);
    $this->owner->forgetMemberships();

    $account = WhatsappAccount::factory()->open()->for($this->owner)->create(['instance_name' => 'jarvis']);
    $sister = WhatsappTarget::factory()->contact()->create(['whatsapp_account_id' => $account->id, 'name' => 'Bia Souza', 'jid' => '5511911110000@s.whatsapp.net']);
    $sister->forceFill(['last_message_at' => now()->subMinute()])->save();
    $this->sister = $sister->conversation;

    $friend = WhatsappTarget::factory()->contact()->create(['whatsapp_account_id' => $account->id, 'name' => 'Carlos', 'jid' => '5511922220000@s.whatsapp.net']);
    $friend->forceFill(['last_message_at' => now()->subHour()])->save();
    $this->friend = $friend->conversation;

    $slack = SlackAccount::factory()->for($this->owner)->create(['team_id' => FakeSlackApi::TEAM_ID, 'slack_user_id' => FakeSlackApi::USER_ID, 'team_domain' => 'acme']);
    $dm = SlackConversation::factory()->for($slack, 'account')->directWith(FakeSlackApi::ANA_ID)->create(['channel_id' => FakeSlackApi::DM_ID]);
    $this->slack = ChatConversation::factory()->for($this->owner)->forSlack($dm)->direct()->create(['name' => 'Ana Lima', 'last_message_at' => now()->subDay()]);

    $this->sentTexts = fn () => collect(Http::recorded())
        ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), '/message/sendText/'))
        ->map(fn (array $pair): array => $pair[0]->data())
        ->values();
});

test('the server answers only with a token', function () {
    $initialize = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']]];

    $this->postJson('/mcp', $initialize)->assertUnauthorized();

    $this->withToken($this->owner->createToken('mcp:test')->plainTextToken)
        ->postJson('/mcp', $initialize)
        ->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'Jarvis');
});

test('conversations are found by name, nickname, contact or phone number', function () {
    $this->sister->forceFill(['nickname' => 'Maninha'])->save();
    $this->friend->forceFill(['chat_contact_id' => ChatContact::factory()->for($this->owner)->create(['name' => 'Carlão'])->id])->save();

    JarvisServer::actingAs($this->owner)->tool(ListConversationsTool::class, ['search' => 'bia'])
        ->assertOk()->assertSee($this->sister->friendly_id)->assertDontSee($this->friend->friendly_id);

    JarvisServer::actingAs($this->owner)->tool(ListConversationsTool::class, ['search' => 'maninha'])
        ->assertOk()->assertSee($this->sister->friendly_id);

    JarvisServer::actingAs($this->owner)->tool(ListConversationsTool::class, ['search' => 'carlão'])
        ->assertOk()->assertSee($this->friend->friendly_id)->assertDontSee($this->sister->friendly_id);

    JarvisServer::actingAs($this->owner)->tool(ListConversationsTool::class, ['search' => '+55 (11) 91111-0000'])
        ->assertOk()->assertSee($this->sister->friendly_id)->assertSee('+5511911110000')->assertDontSee($this->friend->friendly_id);

    JarvisServer::actingAs($this->owner)->tool(ListConversationsTool::class, ['provider' => 'slack'])
        ->assertOk()->assertSee($this->slack->friendly_id)->assertDontSee($this->sister->friendly_id);
});

test('conversations of someone else are never listed', function () {
    $stranger = User::factory()->inWorkspace($this->workspace, [Module::CHATS])->create();

    JarvisServer::actingAs($stranger)->tool(ListConversationsTool::class, ['search' => 'bia'])
        ->assertOk()->assertDontSee($this->sister->friendly_id)->assertSee('No conversation matches');
});

test('a message goes to several conversations of any channel at once', function () {
    $text = 'Alerta de preço: GRU → LIS por R$ 2.890. Compre em https://example.com/voo/123';

    JarvisServer::actingAs($this->owner)
        ->tool(SendMessageTool::class, ['conversation_ids' => [$this->sister->friendly_id, $this->friend->friendly_id, $this->slack->friendly_id], 'text' => $text])
        ->assertOk()
        ->assertSee('Sent to Bia Souza')
        ->assertSee('Sent to Carlos')
        ->assertSee('Sent to Ana Lima');

    expect(($this->sentTexts)()->pluck('number')->all())->toBe(['5511911110000@s.whatsapp.net', '5511922220000@s.whatsapp.net'])
        ->and(($this->sentTexts)()->pluck('text')->unique()->all())->toBe([$text])
        ->and(collect(Http::recorded())->contains(fn (array $pair): bool => str_contains($pair[0]->url(), 'chat.postMessage')))->toBeTrue();
});

test('a conversation that fails does not stop the others, and nothing sent is an error', function () {
    $stranger = User::factory()->inWorkspace($this->workspace, [Module::CHATS, Module::WHATSAPP])->create();
    $strangerAccount = WhatsappAccount::factory()->open()->for($stranger)->create(['instance_name' => 'other']);
    $theirs = WhatsappTarget::factory()->contact()->create(['whatsapp_account_id' => $strangerAccount->id, 'name' => 'Theirs']);
    $theirs->forceFill(['last_message_at' => now()])->save();

    JarvisServer::actingAs($this->owner)
        ->tool(SendMessageTool::class, ['conversation_ids' => [$theirs->conversation->friendly_id, $this->sister->friendly_id], 'text' => 'Oi'])
        ->assertOk()
        ->assertSee('Sent to Bia Souza')
        ->assertSee('No conversation of the user has this id.');

    JarvisServer::actingAs($this->owner)
        ->tool(SendMessageTool::class, ['conversation_ids' => ['cnv_doesnotexist'], 'text' => 'Oi'])
        ->assertHasErrors(['No conversation of the user has this id.']);

    expect(($this->sentTexts)()->pluck('number')->all())->toBe(['5511911110000@s.whatsapp.net']);
});

test('an unexpected failure on one conversation still reports the ones sent', function () {
    FakeEvolutionApi::install(['sendText' => fn ($request) => str_contains((string) json_encode($request->data()), '5511922220000')
        ? throw new RuntimeException('Connection reset')
        : Http::response(['key' => ['id' => FakeEvolutionApi::MESSAGE_ID, 'remoteJid' => '5511911110000@s.whatsapp.net', 'fromMe' => true], 'status' => 'PENDING'])]);

    JarvisServer::actingAs($this->owner)
        ->tool(SendMessageTool::class, ['conversation_ids' => [$this->friend->friendly_id, $this->sister->friendly_id], 'text' => 'Oi'])
        ->assertOk()
        ->assertSee('Sent to Bia Souza')
        ->assertSee('it may not have gone');
});

test('a channel switched off for the user is refused', function () {
    $this->owner->memberships()->sole()->chatProviders()->detach(ChatProvider::idFor(ChatProvider::WHATSAPP));
    $this->owner->forgetMemberships();

    JarvisServer::actingAs($this->owner)
        ->tool(SendMessageTool::class, ['conversation_ids' => [$this->sister->friendly_id], 'text' => 'Oi'])
        ->assertHasErrors(['The user may not send on this channel.']);

    expect(($this->sentTexts)())->toBeEmpty();
});

test('the message is validated before anything goes', function () {
    JarvisServer::actingAs($this->owner)
        ->tool(SendMessageTool::class, ['conversation_ids' => [], 'text' => 'Oi'])
        ->assertHasErrors();

    JarvisServer::actingAs($this->owner)
        ->tool(SendMessageTool::class, ['conversation_ids' => [$this->sister->friendly_id], 'text' => ''])
        ->assertHasErrors(['Write the text of the message.']);

    expect(($this->sentTexts)())->toBeEmpty();
});

test('without the chats module the chat tools are not offered', function () {
    $outsider = User::factory()->inWorkspace($this->workspace, [Module::SHOPPING])->create();

    JarvisServer::actingAs($outsider)->tool(SendMessageTool::class, ['conversation_ids' => [$this->sister->friendly_id], 'text' => 'Oi'])
        ->assertHasErrors();

    expect(($this->sentTexts)())->toBeEmpty();
});

test('the command issues and revokes a token for an agent', function () {
    $this->artisan('jarvis:mcp-token', ['email' => 'OWNER@example.com', '--name' => 'flight-alerts'])
        ->expectsOutputToContain('mcp:flight-alerts')
        ->assertSuccessful();

    expect($this->owner->tokens()->where('name', 'mcp:flight-alerts')->count())->toBe(1);

    $this->artisan('jarvis:mcp-token', ['email' => 'owner@example.com', '--name' => 'flight-alerts', '--revoke' => true])->assertSuccessful();

    expect($this->owner->tokens()->count())->toBe(0);

    $this->artisan('jarvis:mcp-token', ['email' => 'nobody@example.com'])->assertFailed();
});
