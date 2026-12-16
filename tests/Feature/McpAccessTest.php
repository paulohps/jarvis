<?php

use App\Actions\Mcp\CreateMcpAccess;
use App\Actions\Mcp\RevokeMcpAccess;
use App\Actions\Mcp\UpdateMcpAccess;
use App\Livewire\Chats\ChatsPage;
use App\Livewire\Profile\AgentAccesses;
use App\Livewire\Profile\ProfilePage;
use App\Models\ChatConversation;
use App\Models\ChatProvider;
use App\Models\McpAccess;
use App\Models\Module;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappTarget;
use App\Models\Workspace;
use Database\Seeders\LookupSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Livewire;
use Tests\Fixtures\Whatsapp\FakeEvolutionApi;

beforeEach(function () {
    $this->seed(LookupSeeder::class);
    FakeEvolutionApi::install();

    $this->workspace = Workspace::factory()->create();
    $this->owner = User::factory()->inWorkspace($this->workspace, [Module::CHATS, Module::WHATSAPP])->create();
    $whatsapp = ChatProvider::idFor(ChatProvider::WHATSAPP);
    $this->workspace->chatProviders()->sync([$whatsapp => ['enabled_by_id' => $this->owner->id]]);
    $this->owner->memberships()->sole()->chatProviders()->sync([$whatsapp => ['enabled_by_id' => $this->owner->id]]);
    $this->owner->forgetMemberships();

    $account = WhatsappAccount::factory()->open()->for($this->owner)->create();
    $sister = WhatsappTarget::factory()->contact()->create(['whatsapp_account_id' => $account->id, 'name' => 'Bia Souza', 'jid' => '5511911110000@s.whatsapp.net']);
    $sister->forceFill(['last_message_at' => now()->subMinute()])->save();
    $this->sister = $sister->conversation;
    $friend = WhatsappTarget::factory()->contact()->create(['whatsapp_account_id' => $account->id, 'name' => 'Carlos', 'jid' => '5511922220000@s.whatsapp.net']);
    $friend->forceFill(['last_message_at' => now()->subHour()])->save();
    $this->friend = $friend->conversation;
});

test('an access is created for some conversations of a channel, with its own token shown once', function () {
    $issued = app(CreateMcpAccess::class)($this->owner, [
        'name' => '  Flight alerts ',
        'providers' => [ChatProvider::WHATSAPP],
        'conversations' => [$this->sister->friendly_id],
    ]);

    $access = $issued->access->fresh(['providers', 'conversations', 'token']);

    expect($access->name)->toBe('Flight alerts')
        ->and($access->all_conversations)->toBeFalse()
        ->and($access->providers->pluck('slug')->all())->toBe([ChatProvider::WHATSAPP])
        ->and($access->conversations->modelKeys())->toBe([$this->sister->id])
        ->and($access->token->name)->toBe('mcp:Flight alerts')
        ->and(PersonalAccessToken::findToken($issued->plainTextToken)?->is($access->token))->toBeTrue()
        ->and($access->reaches($this->sister))->toBeTrue()
        ->and($access->reaches($this->friend))->toBeFalse();
});

test('an access is refused what the user may not give', function (Closure $input, string $field) {
    $stranger = User::factory()->inWorkspace($this->workspace, [Module::CHATS])->create();
    $theirs = ChatConversation::factory()->for($stranger)->create();
    McpAccess::factory()->for($this->owner)->create(['name' => 'Taken']);

    expect(fn () => app(CreateMcpAccess::class)($this->owner, $input($theirs)))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toHaveKey($field));
})->with([
    'no channel' => [fn () => ['name' => 'x', 'providers' => [], 'all_conversations' => true], 'providers'],
    'a channel switched off for the user' => [fn () => ['name' => 'x', 'providers' => [ChatProvider::SLACK], 'all_conversations' => true], 'providers.0'],
    'no conversation and not all' => [fn () => ['name' => 'x', 'providers' => [ChatProvider::WHATSAPP]], 'conversations'],
    'someone else\'s conversation' => [fn (ChatConversation $theirs) => ['name' => 'x', 'providers' => [ChatProvider::WHATSAPP], 'conversations' => [$theirs->friendly_id]], 'conversations'],
    'a name already used, whatever the case' => [fn () => ['name' => 'TAKEN', 'providers' => [ChatProvider::WHATSAPP], 'all_conversations' => true], 'name'],
]);

test('without the chats and whatsapp modules no access is created, but one can still be revoked', function () {
    $access = McpAccess::factory()->for($this->owner)->create();
    $this->owner->memberships()->sole()->modules()->detach([Module::idFor(Module::CHATS), Module::idFor(Module::WHATSAPP)]);
    $this->owner->forgetMemberships();

    expect(fn () => app(CreateMcpAccess::class)($this->owner, ['name' => 'x', 'providers' => [ChatProvider::WHATSAPP], 'all_conversations' => true]))
        ->toThrow(AuthorizationException::class);

    app(RevokeMcpAccess::class)($this->owner, $access);

    expect(McpAccess::query()->count())->toBe(0)
        ->and(PersonalAccessToken::query()->count())->toBe(0);
});

test('an access is changed without a new token, and only by its owner', function () {
    $access = McpAccess::factory()->for($this->owner)->create(['name' => 'Everything']);
    $tokenId = $access->personal_access_token_id;

    app(UpdateMcpAccess::class)($this->owner, $access, ['name' => 'Sister', 'providers' => [ChatProvider::WHATSAPP], 'conversations' => [$this->sister->friendly_id]]);

    $access->refresh();

    expect($access->personal_access_token_id)->toBe($tokenId)
        ->and($access->token->name)->toBe('mcp:Sister')
        ->and($access->all_conversations)->toBeFalse()
        ->and($access->conversations->modelKeys())->toBe([$this->sister->id]);

    $stranger = User::factory()->inWorkspace($this->workspace, [Module::CHATS])->create();

    expect(fn () => app(UpdateMcpAccess::class)($stranger, $access, ['name' => 'Mine', 'providers' => [ChatProvider::WHATSAPP], 'all_conversations' => true]))
        ->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(RevokeMcpAccess::class)($stranger, $access))
        ->toThrow(ModelNotFoundException::class);
});

test('the AI agents tab creates an access and shows its token inside the install instructions', function () {
    $this->actingAs($this->owner)->get(route('profile', ['tab' => ProfilePage::TAB_AGENTS]))
        ->assertOk()
        ->assertSeeLivewire(AgentAccesses::class)
        ->assertSee(url('/mcp'));

    $panel = Livewire::actingAs($this->owner)->test(AgentAccesses::class)
        ->assertSeeHtml('data-mcp-client="claude-code"')
        ->assertSee('Bearer &lt;token&gt;', false)
        ->call('create')
        ->set('accessName', 'Flight alerts')
        ->set('conversationSearch', 'bia')
        ->assertSeeHtml('data-mcp-option="'.$this->sister->friendly_id.'"')
        ->assertDontSeeHtml('data-mcp-option="'.$this->friend->friendly_id.'"')
        ->call('pick', $this->sister->friendly_id)
        ->assertSeeHtml('data-mcp-picked="'.$this->sister->friendly_id.'"')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showForm', false);

    $token = $panel->get('issuedToken');

    expect($token)->toBeString();
    $panel->assertSeeHtml('data-mcp-issued')
        ->assertSeeHtml('data-mcp-install-client')
        ->assertSeeHtml('data-mcp-install-for="cursor"')
        ->assertSee('claude mcp add --transport http --scope user jarvis '.url('/mcp')." --header &quot;Authorization: Bearer {$token}&quot;", false)
        ->assertSeeHtml('data-mcp-access="'.McpAccess::query()->sole()->friendly_id.'"')
        ->call('forgetToken')
        ->assertDontSee($token);
});

test('the AI agents tab shows the errors of the access under its fields', function () {
    McpAccess::factory()->for($this->owner)->create(['name' => 'Taken']);

    Livewire::actingAs($this->owner)->test(AgentAccesses::class)
        ->call('create')
        ->set('accessName', 'taken')
        ->call('save')
        ->assertHasErrors(['accessName', 'conversations'])
        ->assertSet('showForm', true);

    expect(McpAccess::query()->count())->toBe(1);
});

test('the AI agents tab edits and revokes an access', function () {
    $access = McpAccess::factory()->for($this->owner)->create(['name' => 'Everything']);

    Livewire::actingAs($this->owner)->test(AgentAccesses::class)
        ->call('edit', $access->friendly_id)
        ->assertSet('accessName', 'Everything')
        ->assertSet('allConversations', true)
        ->set('allConversations', false)
        ->call('pick', $this->friend->friendly_id)
        ->call('save')
        ->assertHasNoErrors()
        ->call('revoke', $access->friendly_id)
        ->assertSeeHtml('data-mcp-access-new');

    expect(McpAccess::query()->exists())->toBeFalse();
});

test('the AI agents tab opened from a conversation starts an access to it alone', function () {
    Livewire::actingAs($this->owner)->test(AgentAccesses::class, ['conversation' => $this->sister->friendly_id])
        ->assertSet('showForm', true)
        ->assertSet('accessName', 'Bia Souza')
        ->assertSet('providers', [ChatProvider::WHATSAPP])
        ->assertSet('conversations', [$this->sister->friendly_id]);
});

test('the conversation gives the instructions for an agent to message it, and which accesses reach it', function () {
    $page = Livewire::actingAs($this->owner)->test(ChatsPage::class, ['conversationId' => $this->sister->friendly_id])
        ->assertSeeHtml('data-chat-agent-prompt-open')
        ->call('openAgentPrompt')
        ->assertSet('showAgentPrompt', true)
        ->assertSeeHtml('data-chat-agent-prompt-no-access');

    expect($page->get('agentPrompt'))
        ->toContain('`send-message`', '`jarvis`', '["'.$this->sister->friendly_id.'"]', 'Bia Souza', '*text*', '~text~', 'https://');

    McpAccess::factory()->for($this->owner)->forConversations([$this->sister->id])->create(['name' => 'Flight alerts']);
    McpAccess::factory()->for($this->owner)->forConversations([$this->friend->id])->create(['name' => 'Carlos only']);

    $page->call('openAgentPrompt')
        ->assertSeeHtml('data-chat-agent-prompt-accesses')
        ->assertSee('Flight alerts')
        ->assertDontSee('Carlos only');
});

test('the migration gives the tokens issued before an access to everything', function () {
    $migration = include database_path('migrations/2026_12_16_190702_create_mcp_accesses_table.php');
    $migration->down();

    $old = $this->owner->createToken('mcp:flights');
    $this->owner->createToken('iPhone');

    $migration->up();

    $access = McpAccess::query()->sole();

    expect($access->personal_access_token_id)->toBe($old->accessToken->getKey())
        ->and($access->name)->toBe('flights')
        ->and($access->all_conversations)->toBeTrue()
        ->and($access->providers()->count())->toBe(DB::table('chat_providers')->count());
});
