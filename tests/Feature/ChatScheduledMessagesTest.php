<?php

use App\Actions\Chats\ScheduleChatMessage;
use App\Actions\Chats\SendChatScheduledMessage;
use App\Ai\Agents\ChatReplyAgent;
use App\Events\ChatConversationUpdated;
use App\Livewire\Chats\ChatsPage;
use App\Livewire\Chats\ScheduledMessageEditor;
use App\Livewire\Chats\ScheduledMessages;
use App\Livewire\Chats\SendingHistory;
use App\Models\AiProviderConnection;
use App\Models\ChatConversation;
use App\Models\ChatProvider;
use App\Models\ChatScheduledDelivery;
use App\Models\ChatScheduledMessage;
use App\Models\Module;
use App\Models\RecurrenceFrequency;
use App\Models\SlackAccount;
use App\Models\SlackConversation;
use App\Models\SlackMessage;
use App\Models\SlackUser;
use App\Models\User;
use App\Models\Weekday;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Database\Seeders\LookupSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Fixtures\Slack\FakeSlackApi;

beforeEach(function () {
    $this->seed(LookupSeeder::class);
    // A Wednesday.
    $this->travelTo(CarbonImmutable::parse('2026-10-14 12:00', 'UTC'));
    Event::fake([ChatConversationUpdated::class]);
    FakeSlackApi::install();
    AiProviderConnection::factory()->active()->create();

    $this->workspace = Workspace::factory()->create();
    $this->owner = User::factory()->inWorkspace($this->workspace, [Module::CHATS])->create(['timezone' => 'UTC']);
    $slack = ChatProvider::idFor(ChatProvider::SLACK);
    $this->workspace->chatProviders()->sync([$slack => ['enabled_by_id' => $this->owner->id]]);
    $this->owner->memberships()->sole()->chatProviders()->sync([$slack => ['enabled_by_id' => $this->owner->id]]);
    $this->owner->forgetMemberships();

    $account = SlackAccount::factory()->for($this->owner)->create(['team_id' => FakeSlackApi::TEAM_ID, 'slack_user_id' => FakeSlackApi::USER_ID, 'team_domain' => 'acme']);
    SlackUser::factory()->for($account, 'account')->create(['slack_user_id' => FakeSlackApi::ANA_ID, 'name' => 'ana', 'real_name' => 'Ana Lima', 'display_name' => 'Ana']);
    $dm = SlackConversation::factory()->for($account, 'account')->directWith(FakeSlackApi::ANA_ID)->create(['channel_id' => FakeSlackApi::DM_ID]);
    SlackMessage::factory()->for($dm, 'conversation')->create(['ts' => '1700000100.000100', 'slack_user_id' => FakeSlackApi::USER_ID, 'text' => 'Bom dia, Ana! Foco total hoje.', 'sent_at' => now()->subDay()]);
    $this->ana = ChatConversation::factory()->for($this->owner)->forSlack($dm)->direct()->create(['name' => 'Ana Lima', 'last_message_at' => now()->subDay()]);
});

test('a message written by the AI goes out on a recurring schedule, each time anew, and each sending is kept', function () {
    Livewire::actingAs($this->owner)
        ->test(ChatsPage::class, ['conversationId' => $this->ana->friendly_id])
        ->call('startSchedule')
        ->set('scheduleWithAi', true)
        ->set('schedulePrompt', 'Deseje bom dia com uma frase motivacional diferente')
        ->set('scheduleRecurrence.frequency', RecurrenceFrequency::WEEKLY)
        ->set('scheduleRecurrence.weekdays', [Weekday::THURSDAY, Weekday::FRIDAY])
        ->set('scheduleRecurrence.time_of_day', '08:30')
        ->call('schedule')
        ->assertHasNoErrors()
        ->assertSet('showSchedule', false)
        ->assertSeeHtml('data-chat-scheduled=');

    $scheduled = ChatScheduledMessage::query()->sole();
    expect($scheduled)
        ->body->toBeNull()
        ->ai_prompt->toBe('Deseje bom dia com uma frase motivacional diferente')
        ->send_at->toBeNull()
        ->and($scheduled->repeats())->toBeTrue()
        ->and($scheduled->nextSendAt()->toDateTimeString())->toBe('2026-10-15 08:30:00');

    ChatReplyAgent::fake(['Bom dia, Ana! Hoje é dia de fazer acontecer.'])->preventStrayPrompts();

    $this->travelTo(CarbonImmutable::parse('2026-10-15 08:31', 'UTC'));
    $this->artisan('recurrences:dispatch')->assertSuccessful();
    // The same occurrence again sends nothing.
    app(SendChatScheduledMessage::class)($scheduled->fresh(), CarbonImmutable::parse('2026-10-15 08:30', 'UTC'));

    ChatReplyAgent::assertPrompted(fn ($prompt): bool => $prompt->contains('Deseje bom dia com uma frase motivacional diferente')
        && $prompt->contains('Bom dia, Ana! Foco total hoje.')
        && $prompt->contains('say it anew'));
    expect(FakeSlackApi::called('chat.postMessage', ['text' => 'Bom dia, Ana! Hoje é dia de fazer acontecer.']))->toBeTrue();

    $delivery = ChatScheduledDelivery::query()->sole();
    expect($delivery)
        ->status->toBe(ChatScheduledDelivery::SENT)
        ->body->toBe('Bom dia, Ana! Hoje é dia de fazer acontecer.')
        ->slot_at->toDateTimeString()->toBe('2026-10-15 08:30:00')
        ->conversation_name->toBe('Ana Lima')
        ->and($scheduled->fresh())->sent_at->toBeNull()->isPending()->toBeTrue()
        ->and($scheduled->fresh()->nextSendAt()->toDateTimeString())->toBe('2026-10-16 08:30:00');

    Livewire::actingAs($this->owner)
        ->test(ScheduledMessages::class)
        ->assertSeeHtml('data-chat-scheduled="'.$scheduled->friendly_id.'"')
        ->assertSeeHtml('data-chat-scheduled-repeats')
        ->assertSee('Deseje bom dia');

    Livewire::actingAs($this->owner)
        ->test(SendingHistory::class)
        ->assertSeeHtml('data-chat-delivery="'.$delivery->friendly_id.'"')
        ->assertSee('Hoje é dia de fazer acontecer.');
});

test('a message once goes out a single time and leaves the scheduled ones', function () {
    $this->actingAs($this->owner)->get(route('chats.scheduled'))->assertOk()->assertSee('Nothing scheduled');

    Livewire::actingAs($this->owner)
        ->test(ChatsPage::class, ['conversationId' => $this->ana->friendly_id])
        ->set('text', 'Reunião às 10h')
        ->call('startSchedule')
        ->assertSet('scheduleBody', 'Reunião às 10h')
        ->assertSet('scheduleRecurrence.starts_at', '2026-10-15T09:00')
        ->call('schedule')
        ->assertHasNoErrors()
        ->assertSet('text', '');

    $scheduled = ChatScheduledMessage::query()->sole();

    $this->travelTo(CarbonImmutable::parse('2026-10-15 09:01', 'UTC'));
    $this->artisan('recurrences:dispatch')->assertSuccessful();

    expect(FakeSlackApi::called('chat.postMessage', ['text' => 'Reunião às 10h']))->toBeTrue()
        ->and($scheduled->fresh())->sent_at->not->toBeNull()->isPending()->toBeFalse()
        ->and(ChatScheduledDelivery::query()->sole()->status)->toBe(ChatScheduledDelivery::SENT);

    $this->actingAs($this->owner)->get(route('chats.scheduled'))->assertSee('Nothing scheduled');
    $this->actingAs($this->owner)->get(route('chats.history'))->assertOk()->assertSee('Reunião às 10h');
});

test('what is missing or in the past is said where it is typed', function () {
    $screen = Livewire::actingAs($this->owner)
        ->test(ChatsPage::class, ['conversationId' => $this->ana->friendly_id])
        ->call('startSchedule')
        ->call('schedule')
        ->assertHasErrors(['scheduleBody' => 'required'])
        ->set('scheduleBody', 'Oi')
        ->set('scheduleRecurrence.starts_at', '2026-10-14T11:00')
        ->call('schedule')
        ->assertHasErrors('scheduleRecurrence.starts_at')
        ->set('scheduleWithAi', true)
        ->call('schedule')
        ->assertHasErrors(['schedulePrompt' => 'required']);

    AiProviderConnection::query()->delete();

    $screen->set('schedulePrompt', 'Um bom dia')
        ->set('scheduleRecurrence.starts_at', '2026-10-15T09:00')
        ->call('schedule')
        ->assertHasErrors('schedulePrompt');

    expect(ChatScheduledMessage::query()->count())->toBe(0);
});

test('a sending the channel refuses is kept as failed, with why, and a repeating one goes on', function () {
    FakeSlackApi::install(['chat.postMessage' => ['ok' => false, 'error' => 'channel_not_found']]);
    $scheduled = app(ScheduleChatMessage::class)($this->owner, $this->ana, [
        'body' => 'Lembrete diário',
        'recurrence' => ['frequency' => RecurrenceFrequency::DAILY, 'time_of_day' => '13:00'],
    ]);

    $this->travelTo(CarbonImmutable::parse('2026-10-14 13:01', 'UTC'));
    $this->artisan('recurrences:dispatch')->assertSuccessful();

    $delivery = ChatScheduledDelivery::query()->sole();
    expect($delivery->status)->toBe(ChatScheduledDelivery::FAILED)
        ->and($delivery->error)->not->toBeEmpty()
        ->and($scheduled->fresh())->failed_at->toBeNull()->isPending()->toBeTrue();

    Livewire::actingAs($this->owner)->test(SendingHistory::class)->assertSeeHtml('data-chat-delivery-error');
});

test('a scheduled message cancelled from the list stops repeating', function () {
    $scheduled = app(ScheduleChatMessage::class)($this->owner, $this->ana, [
        'body' => 'Lembrete diário',
        'recurrence' => ['frequency' => RecurrenceFrequency::DAILY, 'time_of_day' => '13:00'],
    ]);

    Livewire::actingAs($this->owner)
        ->test(ScheduledMessages::class)
        ->call('cancel', $scheduled->friendly_id)
        ->assertSet('notice', 'Scheduled message cancelled.')
        ->assertDontSeeHtml('data-chat-scheduled="'.$scheduled->friendly_id.'"');

    $this->travelTo(CarbonImmutable::parse('2026-10-14 13:01', 'UTC'));
    $this->artisan('recurrences:dispatch')->assertSuccessful();

    expect($scheduled->fresh()->recurrence->is_paused)->toBeTrue()
        ->and(ChatScheduledDelivery::query()->count())->toBe(0)
        ->and(FakeSlackApi::called('chat.postMessage'))->toBeFalse();

    $stranger = User::factory()->inWorkspace($this->workspace, [Module::CHATS])->create();

    Livewire::actingAs($stranger)->test(ScheduledMessages::class)->call('cancel', $scheduled->friendly_id)->assertNotFound();
});

test('a message scheduled before the recurrences still goes out at its time, into the history', function () {
    $legacy = ChatScheduledMessage::factory()->due()->create(['chat_conversation_id' => $this->ana->id, 'user_id' => $this->owner->id, 'body' => 'Do tempo antigo']);

    $this->artisan('chats:send-scheduled')->assertSuccessful();

    expect($legacy->fresh()->sent_at)->not->toBeNull()
        ->and(ChatScheduledDelivery::query()->sole())->body->toBe('Do tempo antigo')->status->toBe(ChatScheduledDelivery::SENT);
});

test('the API schedules a repeating message written by the AI', function () {
    Sanctum::actingAs($this->owner);

    $this->postJson(route('api.chats.conversations.schedule', $this->ana->friendly_id), [
        'ai_prompt' => 'Um bom dia diferente',
        'recurrence' => ['frequency' => RecurrenceFrequency::DAILY, 'time_of_day' => '08:00'],
    ])
        ->assertCreated()
        ->assertJsonPath('data.ai_prompt', 'Um bom dia diferente')
        ->assertJsonPath('data.body', null)
        ->assertJsonPath('data.frequency', RecurrenceFrequency::DAILY)
        ->assertJsonPath('data.send_at', '2026-10-15T08:00:00+00:00');

    $this->postJson(route('api.chats.conversations.schedule', $this->ana->friendly_id), ['body' => 'Oi', 'send_at' => '2026-10-15 10:00'])
        ->assertCreated()
        ->assertJsonPath('data.frequency', RecurrenceFrequency::ONCE)
        ->assertJsonPath('data.send_at', '2026-10-15T10:00:00+00:00');

    $this->postJson(route('api.chats.conversations.schedule', $this->ana->friendly_id), ['body' => 'Oi', 'send_at' => '2026-10-13 10:00'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('send_at');
});

test('a scheduled message is changed in its dialog: text, AI and when it goes', function () {
    $legacy = ChatScheduledMessage::factory()->create(['chat_conversation_id' => $this->ana->id, 'user_id' => $this->owner->id, 'body' => 'Antigo', 'send_at' => now()->addHour()]);

    Livewire::actingAs($this->owner)
        ->test(ScheduledMessageEditor::class)
        ->call('open', $legacy->friendly_id)
        ->assertSet('show', true)
        ->assertSet('body', 'Antigo')
        ->assertSet('recurrence.frequency', RecurrenceFrequency::ONCE)
        ->assertSet('recurrence.starts_at', '2026-10-14T13:00')
        ->set('withAi', true)
        ->call('save')
        ->assertHasErrors(['prompt' => 'required'])
        ->set('prompt', 'Pergunte como foi a semana')
        ->set('recurrence.frequency', RecurrenceFrequency::WEEKLY)
        ->set('recurrence.weekdays', [Weekday::FRIDAY])
        ->set('recurrence.time_of_day', '18:00')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('chat-scheduled-changed');

    $legacy->refresh();
    expect($legacy)
        ->body->toBeNull()
        ->ai_prompt->toBe('Pergunte como foi a semana')
        ->send_at->toBeNull()
        ->and($legacy->repeats())->toBeTrue()
        ->and($legacy->nextSendAt()->toDateTimeString())->toBe('2026-10-16 18:00:00');

    // The legacy sender no longer takes it: its recurrence does.
    $this->travelTo(CarbonImmutable::parse('2026-10-14 13:01', 'UTC'));
    $this->artisan('chats:send-scheduled')->assertSuccessful();
    expect(FakeSlackApi::called('chat.postMessage'))->toBeFalse();
});

test('the next sendings of a repeating message are cancelled, and no more than are left', function () {
    $scheduled = app(ScheduleChatMessage::class)($this->owner, $this->ana, [
        'body' => 'Lembrete diário',
        'recurrence' => ['frequency' => RecurrenceFrequency::DAILY, 'time_of_day' => '13:00', 'ends_at' => '2026-10-20T00:00'],
    ]);

    $editor = Livewire::actingAs($this->owner)
        ->test(ScheduledMessageEditor::class)
        ->call('open', $scheduled->friendly_id)
        ->set('skipCount', 3)
        ->call('skip')
        ->assertHasNoErrors()
        ->assertSet('notice', 'The next 3 sendings were cancelled.');

    expect($scheduled->fresh()->nextSendAt()->toDateTimeString())->toBe('2026-10-17 13:00:00');

    // 17, 18 and 19 are left.
    $editor->set('skipCount', 3)->call('skip')->assertHasErrors('skip_count');
    expect($scheduled->fresh()->nextSendAt()->toDateTimeString())->toBe('2026-10-17 13:00:00');
});

test('a repeating message paused for a while sends nothing until then, and resumes from now', function () {
    $scheduled = app(ScheduleChatMessage::class)($this->owner, $this->ana, [
        'body' => 'Lembrete diário',
        'recurrence' => ['frequency' => RecurrenceFrequency::DAILY, 'time_of_day' => '13:00'],
    ]);

    $editor = Livewire::actingAs($this->owner)
        ->test(ScheduledMessageEditor::class)
        ->call('open', $scheduled->friendly_id)
        ->set('pauseFor', '3d')
        ->call('pause')
        ->assertHasNoErrors();

    $scheduled->refresh();
    expect($scheduled->isPausedForAWhile())->toBeTrue()
        ->and($scheduled->paused_until->toDateTimeString())->toBe('2026-10-17 12:00:00')
        ->and($scheduled->nextSendAt()->toDateTimeString())->toBe('2026-10-17 13:00:00');

    $this->travelTo(CarbonImmutable::parse('2026-10-15 13:01', 'UTC'));
    $this->artisan('recurrences:dispatch')->assertSuccessful();
    expect(FakeSlackApi::called('chat.postMessage'))->toBeFalse();

    // Changing it keeps the pause.
    $editor->call('open', $scheduled->friendly_id)->set('recurrence.time_of_day', '15:00')->call('save')->assertHasNoErrors();
    expect($scheduled->fresh()->nextSendAt()->toDateTimeString())->toBe('2026-10-17 15:00:00');

    $editor->call('resume')->assertHasNoErrors();
    expect($scheduled->fresh())->paused_until->toBeNull()
        ->and($scheduled->fresh()->nextSendAt()->toDateTimeString())->toBe('2026-10-15 15:00:00');
});

test('a repeating message paused until resumed skips what was due meanwhile', function () {
    $scheduled = app(ScheduleChatMessage::class)($this->owner, $this->ana, [
        'body' => 'Lembrete diário',
        'recurrence' => ['frequency' => RecurrenceFrequency::DAILY, 'time_of_day' => '13:00'],
    ]);

    $editor = Livewire::actingAs($this->owner)
        ->test(ScheduledMessageEditor::class)
        ->call('open', $scheduled->friendly_id)
        ->set('pauseFor', 'resume')
        ->call('pause')
        ->assertHasNoErrors();

    $this->travelTo(CarbonImmutable::parse('2026-10-16 14:00', 'UTC'));
    $this->artisan('recurrences:dispatch')->assertSuccessful();

    expect(FakeSlackApi::called('chat.postMessage'))->toBeFalse()
        ->and($scheduled->fresh()->isPending())->toBeTrue()
        ->and($scheduled->fresh()->nextSendAt())->toBeNull();

    Livewire::actingAs($this->owner)->test(ScheduledMessages::class)->assertSeeHtml('data-chat-scheduled-paused');

    $editor->call('skip')->assertHasErrors('scheduled');
    $editor->call('resume')->assertHasNoErrors();

    expect($scheduled->fresh()->nextSendAt()->toDateTimeString())->toBe('2026-10-17 13:00:00');
});

test('a message going once is not paused, and only its owner changes a scheduled message', function () {
    $once = app(ScheduleChatMessage::class)($this->owner, $this->ana, ['body' => 'Oi', 'send_at' => '2026-10-15 10:00']);

    Livewire::actingAs($this->owner)
        ->test(ScheduledMessageEditor::class)
        ->call('open', $once->friendly_id)
        ->set('pauseFor', '1w')
        ->call('pause')
        ->assertHasErrors('scheduled');

    $stranger = User::factory()->inWorkspace($this->workspace, [Module::CHATS])->create();

    Livewire::actingAs($stranger)
        ->test(ScheduledMessageEditor::class)
        ->call('open', $once->friendly_id)
        ->assertSet('show', false)
        ->call('save')
        ->call('cancel');

    expect($once->fresh())->body->toBe('Oi')->cancelled_at->toBeNull();
});

test('the AI writes a scheduled message from how the user writes to that person and what it said before', function () {
    $scheduled = app(ScheduleChatMessage::class)($this->owner, $this->ana, [
        'ai_prompt' => 'Deseje bom dia',
        'recurrence' => ['frequency' => RecurrenceFrequency::DAILY, 'time_of_day' => '13:00'],
    ]);
    ChatScheduledDelivery::factory()->create(['chat_scheduled_message_id' => $scheduled->id, 'user_id' => $this->owner->id, 'chat_conversation_id' => $this->ana->id, 'slot_at' => now()->subDay(), 'body' => 'Bom diaaa Aninha ☀️', 'status' => ChatScheduledDelivery::SENT]);

    ChatReplyAgent::fake(['Bom dia, Aninha!'])->preventStrayPrompts();

    app(SendChatScheduledMessage::class)($scheduled, CarbonImmutable::parse('2026-10-14 13:00', 'UTC'));

    ChatReplyAgent::assertPrompted(fn ($prompt): bool => $prompt->contains('in this very conversation')
        && $prompt->contains('- Bom dia, Ana! Foco total hoje.')
        && $prompt->contains('the times before')
        && $prompt->contains('Bom diaaa Aninha ☀️'));
});

test('a voice note recorded in the composer goes as a file of the message', function () {
    Livewire::actingAs($this->owner)
        ->test(ChatsPage::class, ['conversationId' => $this->ana->friendly_id])
        ->set('voiceNote', UploadedFile::fake()->create('voice-note.ogg', 20, 'audio/ogg'))
        ->call('sendVoice')
        ->assertHasNoErrors()
        ->assertSet('voiceNote', null);

    expect(FakeSlackApi::called('files.completeUploadExternal', ['channel_id' => FakeSlackApi::DM_ID]))->toBeTrue();
});

test('a scheduled poll keeps its question and options when when it goes is changed', function () {
    $poll = ['name' => 'Pizza ou sushi?', 'options' => ['Pizza', 'Sushi'], 'selectable_count' => 1];
    $scheduled = ChatScheduledMessage::factory()->create(['chat_conversation_id' => $this->ana->id, 'user_id' => $this->owner->id, 'body' => 'Pizza ou sushi?', 'poll' => $poll, 'send_at' => now()->addHour()]);

    Livewire::actingAs($this->owner)
        ->test(ScheduledMessageEditor::class)
        ->call('open', $scheduled->friendly_id)
        ->assertSeeHtml('data-chat-scheduled-edit-poll')
        ->set('body', '')
        ->set('recurrence.starts_at', '2026-10-15T20:00')
        ->call('save')
        ->assertHasNoErrors();

    expect($scheduled->fresh())
        ->body->toBe('Pizza ou sushi?')
        ->poll->toBe($poll)
        ->and($scheduled->fresh()->nextSendAt()->toDateTimeString())->toBe('2026-10-15 20:00:00');
});
