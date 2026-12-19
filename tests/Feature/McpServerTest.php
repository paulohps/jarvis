<?php

use App\Mcp\Servers\JarvisServer;
use App\Mcp\Tools\Chats\ListConversationsTool;
use App\Mcp\Tools\Chats\SendMessageTool;
use App\Models\ChatContact;
use App\Models\ChatConversation;
use App\Models\ChatProvider;
use App\Models\McpAccess;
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

    $this->everything = McpAccess::factory()->for($this->owner)->onProviders([ChatProvider::WHATSAPP, ChatProvider::SLACK])->create(['name' => 'everything']);
    // The tools read the access from the token of the call, as over HTTP.
    $this->as = fn (McpAccess $access) => JarvisServer::actingAs($this->owner->withAccessToken($access->token));

    $this->sentTexts = fn () => collect(Http::recorded())
        ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), '/message/sendText/'))
        ->map(fn (array $pair): array => $pair[0]->data())
        ->values();
});

test('the server lets in only the token of an agent access', function () {
    $initialize = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']]];

    $this->postJson('/mcp', $initialize)->assertUnauthorized();

    // The token of the apps is the user's, but not an agent's.
    $this->withToken($this->owner->createToken('iPhone')->plainTextToken)->postJson('/mcp', $initialize)->assertForbidden();
    app('auth')->forgetGuards();

    $token = $this->owner->createToken('mcp:http');
    $access = McpAccess::factory()->for($this->owner)->create(['name' => 'http', 'personal_access_token_id' => $token->accessToken->getKey()]);

    $this->withToken($token->plainTextToken)
        ->postJson('/mcp', $initialize)
        ->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'Jarvis');

    expect($access->token->refresh()->last_used_at)->not->toBeNull();
});

test('conversations are found by name, nickname, contact or phone number', function () {
    $this->sister->forceFill(['nickname' => 'Maninha'])->save();
    $this->friend->forceFill(['chat_contact_id' => ChatContact::factory()->for($this->owner)->create(['name' => 'Carlão'])->id])->save();

    ($this->as)($this->everything)->tool(ListConversationsTool::class, ['search' => 'bia'])
        ->assertOk()->assertSee($this->sister->friendly_id)->assertDontSee($this->friend->friendly_id);

    ($this->as)($this->everything)->tool(ListConversationsTool::class, ['search' => 'maninha'])
        ->assertOk()->assertSee($this->sister->friendly_id);

    ($this->as)($this->everything)->tool(ListConversationsTool::class, ['search' => 'carlão'])
        ->assertOk()->assertSee($this->friend->friendly_id)->assertDontSee($this->sister->friendly_id);

    ($this->as)($this->everything)->tool(ListConversationsTool::class, ['search' => '+55 (11) 91111-0000'])
        ->assertOk()->assertSee($this->sister->friendly_id)->assertSee('+5511911110000')->assertDontSee($this->friend->friendly_id);

    ($this->as)($this->everything)->tool(ListConversationsTool::class, ['provider' => 'slack'])
        ->assertOk()->assertSee($this->slack->friendly_id)->assertDontSee($this->sister->friendly_id);
});

test('conversations of someone else are never listed', function () {
    $stranger = User::factory()->inWorkspace($this->workspace, [Module::CHATS])->create();
    $theirs = McpAccess::factory()->for($stranger)->create();

    JarvisServer::actingAs($stranger->withAccessToken($theirs->token))->tool(ListConversationsTool::class, ['search' => 'bia'])
        ->assertOk()->assertDontSee($this->sister->friendly_id)->assertSee('No conversation this access reaches matches');
});

test('an access given one conversation sees and messages only that one', function () {
    $sisterOnly = McpAccess::factory()->for($this->owner)->forConversations([$this->sister->id])->create(['name' => 'flights']);

    ($this->as)($sisterOnly)->tool(ListConversationsTool::class)
        ->assertOk()->assertSee($this->sister->friendly_id)->assertDontSee($this->friend->friendly_id)->assertDontSee($this->slack->friendly_id);

    ($this->as)($sisterOnly)->tool(ListConversationsTool::class, ['search' => 'carlos'])
        ->assertOk()->assertDontSee($this->friend->friendly_id);

    ($this->as)($sisterOnly)
        ->tool(SendMessageTool::class, ['conversation_ids' => [$this->friend->friendly_id, $this->sister->friendly_id], 'text' => 'Oi'])
        ->assertOk()
        ->assertSee('Sent to Bia Souza')
        ->assertSee('No conversation this access reaches has this id.');

    expect(($this->sentTexts)()->pluck('number')->all())->toBe(['5511911110000@s.whatsapp.net']);
});

test('an access sees only its channels, and only while they are switched on for the user', function () {
    $slackOnly = McpAccess::factory()->for($this->owner)->onProviders([ChatProvider::SLACK])->create(['name' => 'slack']);

    ($this->as)($slackOnly)->tool(ListConversationsTool::class)
        ->assertOk()->assertSee($this->slack->friendly_id)->assertDontSee($this->sister->friendly_id);

    $this->owner->memberships()->sole()->chatProviders()->detach(ChatProvider::idFor(ChatProvider::SLACK));
    $this->owner->forgetMemberships();

    ($this->as)($slackOnly)->tool(ListConversationsTool::class)
        ->assertOk()->assertDontSee($this->slack->friendly_id)->assertSee('This access reaches no conversation.');
});

test('a message goes to several conversations of any channel at once', function () {
    $text = 'Alerta de preço: GRU → LIS por R$ 2.890. Compre em https://example.com/voo/123';

    ($this->as)($this->everything)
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

    ($this->as)($this->everything)
        ->tool(SendMessageTool::class, ['conversation_ids' => [$theirs->conversation->friendly_id, $this->sister->friendly_id], 'text' => 'Oi'])
        ->assertOk()
        ->assertSee('Sent to Bia Souza')
        ->assertSee('No conversation this access reaches has this id.');

    ($this->as)($this->everything)
        ->tool(SendMessageTool::class, ['conversation_ids' => ['cnv_doesnotexist'], 'text' => 'Oi'])
        ->assertHasErrors(['No conversation this access reaches has this id.']);

    expect(($this->sentTexts)()->pluck('number')->all())->toBe(['5511911110000@s.whatsapp.net']);
});

test('an unexpected failure on one conversation still reports the ones sent', function () {
    FakeEvolutionApi::install(['sendText' => fn ($request) => str_contains((string) json_encode($request->data()), '5511922220000')
        ? throw new RuntimeException('Connection reset')
        : Http::response(['key' => ['id' => FakeEvolutionApi::MESSAGE_ID, 'remoteJid' => '5511911110000@s.whatsapp.net', 'fromMe' => true], 'status' => 'PENDING'])]);

    ($this->as)($this->everything)
        ->tool(SendMessageTool::class, ['conversation_ids' => [$this->friend->friendly_id, $this->sister->friendly_id], 'text' => 'Oi'])
        ->assertOk()
        ->assertSee('Sent to Bia Souza')
        ->assertSee('it may not have gone');
});

test('a channel the user may no longer use is refused', function () {
    // The WhatsApp module gives the channel; without it, the switch decides.
    $membership = $this->owner->memberships()->sole();
    $membership->modules()->detach(Module::idFor(Module::WHATSAPP));
    $membership->chatProviders()->detach(ChatProvider::idFor(ChatProvider::WHATSAPP));
    $this->owner->forgetMemberships();

    ($this->as)($this->everything)
        ->tool(SendMessageTool::class, ['conversation_ids' => [$this->sister->friendly_id], 'text' => 'Oi'])
        ->assertHasErrors(['No conversation this access reaches has this id.']);

    expect(($this->sentTexts)())->toBeEmpty();
});

test('the message is validated before anything goes', function () {
    ($this->as)($this->everything)
        ->tool(SendMessageTool::class, ['conversation_ids' => [], 'text' => 'Oi'])
        ->assertHasErrors();

    ($this->as)($this->everything)
        ->tool(SendMessageTool::class, ['conversation_ids' => [$this->sister->friendly_id], 'text' => ''])
        ->assertHasErrors(['Write the text of the message, or give files.']);

    ($this->as)($this->everything)
        ->tool(SendMessageTool::class, ['conversation_ids' => [$this->sister->friendly_id], 'files' => [['name' => 'boarding-pass.pdf', 'content_base64' => 'not base64!']]])
        ->assertHasErrors(['The content of boarding-pass.pdf is not valid base64.']);

    expect(($this->sentTexts)())->toBeEmpty()
        ->and(collect(Http::recorded())->contains(fn (array $pair): bool => str_contains($pair[0]->url(), '/message/sendMedia/')))->toBeFalse();
});

test('files given in base64 go with the text as their caption, and their type is found from the content', function () {
    $pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF";

    ($this->as)($this->everything)
        ->tool(SendMessageTool::class, [
            'conversation_ids' => [$this->sister->friendly_id, $this->friend->friendly_id],
            'text' => 'Seu cartão de embarque',
            'files' => [['name' => 'boarding-pass.pdf', 'content_base64' => base64_encode($pdf)]],
        ])
        ->assertOk()
        ->assertSee('Sent to Bia Souza')
        ->assertSee('Sent to Carlos');

    $media = collect(Http::recorded())
        ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), '/message/sendMedia/'))
        ->map(fn (array $pair): array => $pair[0]->data())
        ->values();

    expect($media)->toHaveCount(2)
        ->and($media->pluck('number')->all())->toBe(['5511911110000@s.whatsapp.net', '5511922220000@s.whatsapp.net'])
        ->and($media->pluck('fileName')->unique()->all())->toBe(['boarding-pass.pdf'])
        ->and($media->pluck('mimetype')->unique()->all())->toBe(['application/pdf'])
        ->and($media->pluck('caption')->unique()->all())->toBe(['Seu cartão de embarque'])
        ->and(base64_decode($media->first()['media']))->toBe($pdf)
        ->and(($this->sentTexts)())->toBeEmpty();
});

test('without the chats module the chat tools are not offered', function () {
    $outsider = User::factory()->inWorkspace($this->workspace, [Module::SHOPPING])->create();
    $access = McpAccess::factory()->for($outsider)->create();

    JarvisServer::actingAs($outsider->withAccessToken($access->token))->tool(SendMessageTool::class, ['conversation_ids' => [$this->sister->friendly_id], 'text' => 'Oi'])
        ->assertHasErrors();

    expect(($this->sentTexts)())->toBeEmpty();
});

test('the command gives and takes back an agent access to everything', function () {
    $this->artisan('jarvis:mcp-token', ['email' => 'OWNER@example.com', '--name' => 'flight-alerts'])
        ->expectsOutputToContain('Access flight-alerts')
        ->assertSuccessful();

    $access = $this->owner->mcpAccesses()->where('name', 'flight-alerts')->sole();

    expect($access->all_conversations)->toBeTrue()
        ->and($access->providers->pluck('slug')->sort()->values()->all())->toBe([ChatProvider::SLACK, ChatProvider::WHATSAPP])
        ->and($access->token->name)->toBe('mcp:flight-alerts');

    $this->artisan('jarvis:mcp-token', ['email' => 'owner@example.com', '--name' => 'Flight-Alerts', '--revoke' => true])->assertSuccessful();

    expect($this->owner->mcpAccesses()->where('name', 'flight-alerts')->exists())->toBeFalse()
        ->and($this->owner->tokens()->where('name', 'mcp:flight-alerts')->exists())->toBeFalse();

    $this->artisan('jarvis:mcp-token', ['email' => 'nobody@example.com'])->assertFailed();
});
