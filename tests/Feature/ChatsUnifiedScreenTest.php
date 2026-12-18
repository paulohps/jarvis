<?php

use App\Actions\Chats\CancelChatScheduledMessage;
use App\Actions\Chats\ScheduleChatMessage;
use App\Actions\Chats\SendChatMessage;
use App\Actions\Chats\SendChatScheduledMessage;
use App\Actions\Whatsapp\CreateWhatsappChatReminder;
use App\Http\Resources\ChatConversationResource;
use App\Livewire\Chats\ChatsPage;
use App\Models\ChatContact;
use App\Models\ChatConversation;
use App\Models\ChatProvider;
use App\Models\ChatScheduledMessage;
use App\Models\Module;
use App\Models\SlackAccount;
use App\Models\SlackConversation;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappChatMessage;
use App\Models\WhatsappMessage;
use App\Models\WhatsappTarget;
use App\Models\Workspace;
use App\Services\Chats\ChatProviderException;
use Carbon\CarbonImmutable;
use Database\Seeders\LookupSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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
    $this->owner = User::factory()->inWorkspace($this->workspace, [Module::CHATS, Module::WHATSAPP, Module::REMINDERS])->create(['timezone' => 'UTC']);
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

test('a file attached in the composer is scheduled with its caption, sent from the private disk and then deleted', function () {
    Storage::fake((string) config('filesystems.private'));

    Livewire::actingAs($this->owner)
        ->test(ChatsPage::class, ['conversationId' => $this->ana->friendly_id])
        ->set('attachments', [UploadedFile::fake()->create('contrato.pdf', 10, 'application/pdf')])
        ->call('startSchedule')
        ->assertSeeHtml('data-chat-schedule-files')
        ->set('scheduleBody', 'Segue o contrato')
        ->set('scheduleRecurrence.starts_at', '2026-12-17T09:00')
        ->call('schedule')
        ->assertHasNoErrors()
        ->assertSet('attachments', [])
        ->assertSeeHtml('data-chat-scheduled-files="1"');

    $scheduled = ChatScheduledMessage::query()->sole();
    $path = $scheduled->files[0]['path'];
    expect($scheduled->body)->toBe('Segue o contrato')
        ->and($scheduled->files[0]['name'])->toBe('contrato.pdf')
        ->and(Storage::disk((string) config('filesystems.private'))->exists($path))->toBeTrue();

    app(SendChatScheduledMessage::class)($scheduled->fresh(), CarbonImmutable::parse('2026-12-17 09:00', 'UTC'));

    $media = collect(Http::recorded())->first(fn (array $pair): bool => str_contains($pair[0]->url(), '/message/sendMedia/'))[0]->data();
    expect($media['fileName'])->toBe('contrato.pdf')
        ->and($media['caption'])->toBe('Segue o contrato')
        ->and($scheduled->fresh()->sent_at)->not->toBeNull()
        ->and($scheduled->fresh()->files)->toBeNull()
        ->and(Storage::disk((string) config('filesystems.private'))->exists($path))->toBeFalse();
});

test('files are not scheduled with the AI writing, and cancelling deletes them', function () {
    Storage::fake((string) config('filesystems.private'));
    $file = ChatScheduledMessage::storeFile($this->owner, UploadedFile::fake()->image('praia.jpg', 10, 10));
    $schedule = fn (array $input) => app(ScheduleChatMessage::class)($this->owner, $this->ana, [...$input, 'files' => [$file], 'send_at' => '2026-12-17 09:00']);

    expect(fn () => $schedule(['ai_prompt' => 'Write a caption']))
        ->toThrow(ValidationException::class, 'Files go with a message you write, not with one the AI writes or a poll.');

    $scheduled = $schedule(['body' => null]);
    app(CancelChatScheduledMessage::class)($this->owner, $scheduled);

    expect($scheduled->fresh()->files)->toBeNull()
        ->and(Storage::disk((string) config('filesystems.private'))->exists($file['path']))->toBeFalse();
});

test('whatsapp messages scheduled elsewhere are listed in the conversation, and one going once is cancelled there', function () {
    $once = WhatsappMessage::factory()->once()->create(['user_id' => $this->owner->id, 'whatsapp_account_id' => $this->target->whatsapp_account_id, 'body' => 'Bom dia, Ana']);
    $poll = WhatsappMessage::factory()->poll()->recurring()->create(['user_id' => $this->owner->id, 'whatsapp_account_id' => $this->target->whatsapp_account_id]);
    $once->targets()->attach($this->target);
    $poll->targets()->attach($this->target);

    Livewire::actingAs($this->owner)
        ->test(ChatsPage::class, ['conversationId' => $this->ana->friendly_id])
        ->assertSeeHtml('data-chat-whatsapp-scheduled="'.$once->friendly_id.'"')
        ->assertSeeHtml('data-chat-whatsapp-scheduled-cancel="'.$once->friendly_id.'"')
        ->assertSeeHtml('data-chat-whatsapp-scheduled="'.$poll->friendly_id.'"')
        ->assertDontSeeHtml('data-chat-whatsapp-scheduled-cancel="'.$poll->friendly_id.'"')
        ->call('cancelWhatsappScheduled', $once->friendly_id)
        ->assertSet('notice', 'Scheduled message cancelled.')
        ->assertDontSeeHtml('data-chat-whatsapp-scheduled="'.$once->friendly_id.'"');

    expect($once->fresh()->cancelled_at)->not->toBeNull();
});

test('the list shows what kind of message came last, and the api leaves the icon out', function () {
    WhatsappChatMessage::factory()->create(['whatsapp_target_id' => $this->target->id, 'external_id' => 'IMG1', 'message_type' => 'imageMessage', 'body' => null, 'sent_at' => now()]);
    $this->target->forceFill(['last_message_at' => now()])->save();

    expect($this->ana->fresh()->last_message)->toMatchArray(['text' => 'Photo', 'kind' => 'image', 'icon' => 'photo'])
        ->and((new ChatConversationResource($this->ana->fresh()))->resolve()['last_message'])->not->toHaveKey('icon');

    Livewire::actingAs($this->owner)
        ->test(ChatsPage::class)
        ->assertSeeHtml('data-chat-item-preview-icon="photo"');
});

test('a reminder from a whatsapp conversation names the number and is listed on the chat, and the apps reminders show here', function () {
    Livewire::actingAs($this->owner)
        ->test(ChatsPage::class, ['conversationId' => $this->ana->friendly_id])
        ->call('startReminder', $this->question->friendly_id)
        ->set('reminderTitle', 'Responder a Ana')
        ->set('reminderDueAt', '2026-12-17T09:00')
        ->call('createReminder')
        ->assertHasNoErrors();

    $reminder = $this->ana->reminders()->sole();
    expect($reminder->note)->toContain('WhatsApp: Ana (+5511911110000)', '“Vem amanhã?”')
        ->and($this->target->reminders()->sole()->id)->toBe($reminder->id)
        ->and($this->target->reminders()->sole()->pivot->whatsapp_chat_message_id)->toBe($this->question->id);

    $fromTheApp = app(CreateWhatsappChatReminder::class)($this->owner, $this->target, [], ['title' => 'Ligar para a Ana', 'due_at' => '2026-12-18 10:00']);

    Livewire::actingAs($this->owner)
        ->test(ChatsPage::class, ['conversationId' => $this->ana->friendly_id])
        ->assertSeeHtml('data-chat-reminder-item="'.$reminder->friendly_id.'"')
        ->assertSeeHtml('data-chat-reminder-item="'.$fromTheApp->friendly_id.'"');
});
