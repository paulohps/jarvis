<?php

use App\Actions\Whatsapp\SetWhatsappChatTags;
use App\Livewire\Chats\ChatsPage;
use App\Models\ChatTag;
use App\Models\Module;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappTag;
use App\Models\WhatsappTarget;
use Database\Seeders\LookupSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;
use Tests\Fixtures\Whatsapp\FakeEvolutionApi;

beforeEach(function () {
    $this->seed(LookupSeeder::class);
    FakeEvolutionApi::install();

    $this->owner = User::factory()->withModules([Module::CHATS, Module::WHATSAPP])->create(['timezone' => 'UTC']);
    $this->account = WhatsappAccount::factory()->open()->for($this->owner)->create();
    $this->ana = WhatsappTarget::factory()->contact()->create(['whatsapp_account_id' => $this->account->id, 'name' => 'Ana', 'last_message_at' => now()]);
    $this->bruno = WhatsappTarget::factory()->contact()->create(['whatsapp_account_id' => $this->account->id, 'name' => 'Bruno', 'last_message_at' => now()->subMinute()]);
    $this->anaEntry = $this->ana->conversation;
    $this->brunoEntry = $this->bruno->conversation;
});

test('the user creates tags, puts them on whatsapp conversations and filters the list by them', function () {
    $screen = Livewire::actingAs($this->owner)
        ->test(ChatsPage::class, ['conversationId' => $this->anaEntry->friendly_id])
        ->call('editTags')
        ->assertSet('showTags', true)
        ->set('tagName', '  Clientes ')
        ->set('tagColor', 'orange')
        ->call('saveTag')
        ->assertHasNoErrors()
        ->set('tagName', 'clientes')
        ->call('saveTag')
        ->assertHasErrors('tagName')
        ->set('tagName', 'Família')
        ->set('tagColor', 'violet')
        ->call('saveTag')
        ->assertHasErrors('tagColor');

    $clients = ChatTag::query()->where('name', 'Clientes')->sole();
    expect($clients->only('user_id', 'color'))->toBe(['user_id' => $this->owner->id, 'color' => 'orange']);

    // A new tag comes picked for the conversation being tagged.
    $screen->assertSet('conversationTags', [$clients->friendly_id])
        ->call('saveConversationTags')
        ->assertSet('showTags', false)
        ->assertSeeHtml('data-chat-tag="'.$clients->friendly_id.'"')
        ->assertSeeInIsland('data-chat-item-tag="'.$clients->friendly_id.'"')
        ->assertSeeInIsland('data-chat-item="'.$this->brunoEntry->friendly_id.'"')
        ->call('filterByTag', $clients->friendly_id)
        ->assertSeeInIsland('data-chat-item="'.$this->anaEntry->friendly_id.'"')
        ->assertDontSeeInIsland('data-chat-item="'.$this->brunoEntry->friendly_id.'"')
        ->call('filterByTag', $clients->friendly_id)
        ->assertSeeInIsland('data-chat-item="'.$this->brunoEntry->friendly_id.'"');

    expect($this->anaEntry->fresh()->tags->pluck('name')->all())->toBe(['Clientes']);

    // Edited, then deleted: it comes off every conversation.
    $screen->call('editTag', $clients->friendly_id)
        ->set('tagName', 'Clientes VIP')
        ->call('saveTag')
        ->assertHasNoErrors()
        ->call('deleteTag', $clients->friendly_id);

    expect(ChatTag::query()->count())->toBe(0)
        ->and($this->anaEntry->fresh()->tags)->toBeEmpty();
});

test('nobody else\'s tags go on a chat, and only the owner tags it', function () {
    $stranger = User::factory()->withModules([Module::CHATS, Module::WHATSAPP])->create();
    $foreign = WhatsappTag::factory()->for($stranger)->create();
    $mine = WhatsappTag::factory()->for($this->owner)->create();

    app(SetWhatsappChatTags::class)($this->owner, $this->ana, [$foreign->friendly_id, $mine->friendly_id]);
    expect($this->ana->fresh()->tags->pluck('id')->all())->toBe([$mine->id]);

    expect(fn () => app(SetWhatsappChatTags::class)($stranger, $this->ana, [$foreign->friendly_id]))->toThrow(AuthorizationException::class);

    $foreignTag = ChatTag::factory()->for($stranger)->create();

    Livewire::actingAs($this->owner)
        ->test(ChatsPage::class)
        ->call('deleteTag', $foreignTag->friendly_id);

    expect($foreignTag->fresh())->not->toBeNull();
});

test('no tag name field is rendered with the id "tagName", which hides the form\'s tagName from Livewire and breaks every action of the screen', function () {
    Livewire::actingAs($this->owner)
        ->test(ChatsPage::class, ['conversationId' => $this->anaEntry->friendly_id])
        ->assertDontSeeHtml('id="tagName"')
        ->assertSeeHtml('id="inbox-tag-name"');
});
