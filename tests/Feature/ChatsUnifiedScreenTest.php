<?php

use App\Actions\Chats\SendChatMessage;
use App\Livewire\Chats\ChatsPage;
use App\Models\ChatContact;
use App\Models\ChatConversation;
use App\Models\ChatProvider;
use App\Models\Module;
use App\Models\SlackAccount;
use App\Models\SlackConversation;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappChatMessage;
use App\Models\WhatsappTarget;
use App\Models\Workspace;
use App\Services\Chats\ChatProviderException;
use Carbon\CarbonImmutable;
use Database\Seeders\LookupSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Fixtures\Slack\FakeSlackApi;
use Tests\Fixtures\Whatsapp\FakeEvolutionApi;

beforeEach(function () {
    $this->seed(LookupSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00', 'UTC'));
    // Slack's fake first: installed after it, it would leave Evolution's stray.
    FakeSlackApi::install();
    FakeEvolutionApi::install();

    $this->workspace = Workspace::factory()->create();
    $this->owner = User::factory()->inWorkspace($this->workspace, [Module::CHATS, Module::WHATSAPP])->create(['timezone' => 'UTC']);
    $slackId = ChatProvider::idFor(ChatProvider::SLACK);
    $this->workspace->chatProviders()->sync([$slackId => ['enabled_by_id' => $this->owner->id]]);
    $this->owner->memberships()->sole()->chatProviders()->sync([$slackId => ['enabled_by_id' => $this->owner->id]]);
    $this->owner->forgetMemberships();

    $account = WhatsappAccount::factory()->open()->for($this->owner)->create(['instance_name' => 'jarvis']);
    $this->target = WhatsappTarget::factory()->contact()->create(['whatsapp_account_id' => $account->id, 'name' => 'Ana', 'jid' => '5511911110000@s.whatsapp.net']);
    $this->question = WhatsappChatMessage::factory()->create(['whatsapp_target_id' => $this->target->id, 'external_id' => 'Q1', 'body' => 'Vem amanhã?', 'sent_at' => now()->subMinutes(2)]);
    $this->target->forceFill(['last_message_at' => now()->subMinutes(2)])->save();
    $this->ana = $this->target->conversation;

    $slack = SlackAccount::factory()->for($this->owner)->create(['team_id' => FakeSlackApi::TEAM_ID, 'slack_user_id' => FakeSlackApi::USER_ID, 'team_domain' => 'acme']);
    $dm = SlackConversation::factory()->for($slack, 'account')->directWith(FakeSlackApi::ANA_ID)->create(['channel_id' => FakeSlackApi::DM_ID]);
    $this->slack = ChatConversation::factory()->for($this->owner)->forSlack($dm)->direct()->create(['name' => 'Ana Lima', 'last_message_at' => now()->subDay()]);
});

test('the menu of a conversation puts what works everywhere first, then its channel, then the same person on the other channels', function () {
    $contact = ChatContact::factory()->for($this->owner)->create(['name' => 'Ana']);
    $this->ana->forceFill(['chat_contact_id' => $contact->id])->save();
    $this->slack->forceFill(['chat_contact_id' => $contact->id])->save();

    Livewire::actingAs($this->owner)
        ->test(ChatsPage::class, ['conversationId' => $this->ana->friendly_id])
        ->assertSeeHtmlInOrder([
            'data-chat-pin',
            'data-chat-menu-section="whatsapp"',
            'data-chat-open-starred',
            'data-chat-settings',
            'data-chat-sync',
            'data-chat-menu-section="slack"',
            'data-chat-open-linked="'.$this->slack->friendly_id.'"',
        ])
        ->assertDontSeeHtml('data-chat-whatsapp-screen')
        ->call('openConversation', $this->slack->friendly_id)
        ->assertSet('conversationId', $this->slack->friendly_id)
        ->assertSeeHtml('data-chat-menu-section="slack"')
        ->assertSeeHtml('data-chat-open-linked="'.$this->ana->friendly_id.'"')
        ->assertDontSeeHtml('data-chat-open-starred')
        ->assertDontSeeHtml('data-chat-reply="');
});

test('a whatsapp message is answered quoting it from the chat screen', function () {
    Livewire::actingAs($this->owner)
        ->test(ChatsPage::class, ['conversationId' => $this->ana->friendly_id])
        ->assertSeeHtml('data-chat-reply="'.$this->question->friendly_id.'"')
        ->call('reply', $this->question->friendly_id)
        ->assertSeeHtml('data-chat-reply-bar="'.$this->question->friendly_id.'"')
        ->set('text', 'Vou sim')
        ->call('send')
        ->assertHasNoErrors()
        ->assertSet('replyToId', null);

    $sent = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0])->first(fn (Request $request): bool => str_contains($request->url(), '/message/sendText/'));

    expect($sent['text'])->toBe('Vou sim')
        ->and($sent['quoted']['key']['id'] ?? null)->toBe('Q1');
});

test('a channel that does not quote refuses a reply, and a quoted message must be in the conversation', function () {
    expect(fn () => app(SendChatMessage::class)($this->owner, $this->slack, 'Oi', [], replyToId: 'anything'))
        ->toThrow(ValidationException::class, 'This channel does not quote messages.');

    Livewire::actingAs($this->owner)
        ->test(ChatsPage::class, ['conversationId' => $this->slack->friendly_id])
        ->call('reply', 'anything')
        ->assertSet('replyToId', null);

    expect(fn () => app(SendChatMessage::class)($this->owner, $this->ana, 'Oi', [], replyToId: 'wcm_gone'))
        ->toThrow(ChatProviderException::class, 'The message it answers is no longer in the conversation.');
});

test('with the whatsapp module alone the chat screen shows only whatsapp, with its tools', function () {
    $alone = User::factory()->inWorkspace($this->workspace, [Module::WHATSAPP])->create();
    $account = WhatsappAccount::factory()->open()->for($alone)->create();
    $target = WhatsappTarget::factory()->contact()->create(['whatsapp_account_id' => $account->id, 'name' => 'Bia']);
    $target->forceFill(['last_message_at' => now()])->save();

    $this->actingAs($alone)->get(route('chats.chat'))->assertOk();

    Livewire::actingAs($alone)
        ->test(ChatsPage::class, ['conversationId' => $target->conversation->friendly_id])
        ->assertSeeHtml('data-chat-new')
        ->assertSeeHtml('data-chat-settings')
        ->assertDontSeeHtml('data-chat-filter-provider="slack"');
});
