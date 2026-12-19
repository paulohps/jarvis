<?php

namespace App\Livewire\Chats\Concerns;

use App\Actions\Whatsapp\CancelWhatsappMessage;
use App\Actions\Whatsapp\EnsureWhatsappConversation;
use App\Actions\Whatsapp\ForwardWhatsappChatMessages;
use App\Actions\Whatsapp\LoadWhatsappChatMedia;
use App\Actions\Whatsapp\LoadWhatsappSenderPictures;
use App\Actions\Whatsapp\RefreshWhatsappChatPicture;
use App\Actions\Whatsapp\SendWhatsappReadReceipts;
use App\Actions\Whatsapp\SetWhatsappChatNotifications;
use App\Actions\Whatsapp\SetWhatsappChatPrivacy;
use App\Actions\Whatsapp\ShowWhatsappTyping;
use App\Actions\Whatsapp\StartWhatsappChat;
use App\Actions\Whatsapp\StarWhatsappChatMessage;
use App\Actions\Whatsapp\WatchWhatsappChatPresence;
use App\Exceptions\EvolutionApiException;
use App\Models\Module;
use App\Models\WhatsappAccount;
use App\Models\WhatsappChatMessage;
use App\Models\WhatsappDelivery;
use App\Models\WhatsappDraftMessage;
use App\Models\WhatsappMessage;
use App\Models\WhatsappTarget;
use App\Services\Chats\ChatMessageData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * What the chat screen (ChatsPage) offers on WhatsApp only, over the
 * WhatsApp chat behind the open conversation (`whatsappChat`): the rows of
 * the shown messages (for what the generic message has not: the quoted
 * message, forwarded, location, contacts, polls, ticks, starred), starring
 * and the info of a message, forwarding to chats of the same number, a new
 * chat by number or from a shared contact card, the privacy and
 * notifications of the number and of the chat, "typing…", loading a
 * file kept on the phone and the conversations with the AI that write a
 * message (DraftAssistant, `whatsapp-draft`), and the WhatsApp messages
 * scheduled to the chat from the messages screen, the API or the apps
 * (`whatsappScheduled`). Each goes through the same WhatsApp Action as
 * the API.
 *
 * @property-read array<string, WhatsappChatMessage> $whatsappMessages
 * @property-read WhatsappChatMessage|null $infoMessage
 * @property-read Collection<int, WhatsappTarget> $forwardChats
 * @property-read Collection<int, WhatsappAccount> $whatsappAccounts
 * @property-read array<string, string> $draftedMessages
 * @property-read Collection<int, WhatsappMessage> $whatsappScheduled
 */
trait HandlesWhatsappConversations
{
    public const string FOLLOW_ACCOUNT = 'account';

    public bool $showMessageInfo = false;

    #[Locked]
    public ?string $infoMessageId = null;

    public bool $showForward = false;

    /** @var list<string> */
    #[Locked]
    public array $forwardIds = [];

    /** @var list<string> */
    public array $forwardTo = [];

    public string $forwardSearch = '';

    public bool $showWhatsappSettings = false;

    /** @var array{read_receipts: bool, typing: bool, notifications: bool, phone_reads: bool} */
    public array $accountPrivacy = ['read_receipts' => false, 'typing' => false, 'notifications' => true, 'phone_reads' => true];

    /** @var array{read_receipts: string, typing: string, notifications: string} */
    public array $chatPrivacy = ['read_receipts' => self::FOLLOW_ACCOUNT, 'typing' => self::FOLLOW_ACCOUNT, 'notifications' => self::FOLLOW_ACCOUNT];

    public bool $showNewChat = false;

    public string $newChatAccountId = '';

    public string $number = '';

    /**
     * The message of a conversation with the AI (DraftAssistant) the text
     * came from, linked to what goes out.
     */
    #[Locked]
    public ?string $draftMessageId = null;

    /**
     * The WhatsApp rows of the shown messages, with what they quote, by
     * friendly id.
     *
     * @return array<string, WhatsappChatMessage>
     */
    #[Computed]
    public function whatsappMessages(): array
    {
        $chat = $this->whatsappChat;

        if ($chat === null) {
            return [];
        }

        $ids = $this->messages->pluck('id')->all();

        if ($ids === []) {
            return [];
        }

        return WhatsappChatMessage::withContext($chat->chatMessages()->whereIn('friendly_id', $ids)->with('pollVotes')->get(), $chat)
            ->keyBy('friendly_id')
            ->all();
    }

    /**
     * The user's WhatsApp numbers, for a new chat.
     *
     * @return Collection<int, WhatsappAccount>
     */
    #[Computed]
    public function whatsappAccounts(): Collection
    {
        if (! $this->user()->can('access-module', Module::WHATSAPP)) {
            return new Collection;
        }

        return WhatsappAccount::query()->where('user_id', $this->user()->id)->orderBy('nickname')->orderBy('id')->get();
    }

    /**
     * The user's WhatsApp messages scheduled to the open chat (the messages
     * screen, the API, the apps) that did not go out yet, the next first.
     * The ones scheduled here are ChatScheduledMessages (`scheduled`).
     *
     * @return Collection<int, WhatsappMessage>
     */
    #[Computed]
    public function whatsappScheduled(): Collection
    {
        $chat = $this->whatsappChat;

        if ($chat === null) {
            return new Collection;
        }

        return WhatsappMessage::query()
            ->where('user_id', $this->user()->id)
            ->whereNull('cancelled_at')
            ->whereHas('targets', fn (Builder $query) => $query->whereKey($chat->id))
            ->whereHas('recurrence', fn (Builder $query) => $query->whereNotNull('next_run_at')->where('is_paused', false))
            ->with('recurrence')
            ->get()
            ->sortBy(fn (WhatsappMessage $message) => $message->recurrence?->next_run_at)
            ->values();
    }

    /**
     * Cancels a WhatsApp message scheduled once; a repeating one is paused
     * or changed on the messages screen. It goes to none of its chats.
     */
    public function cancelWhatsappScheduled(string $messageId, CancelWhatsappMessage $cancelMessage): void
    {
        $message = WhatsappMessage::query()->where('user_id', $this->user()->id)->where('friendly_id', $messageId)->firstOrFail();

        try {
            $cancelMessage($this->user(), $message);
        } catch (ValidationException $exception) {
            $this->error = (string) collect($exception->errors())->flatten()->first();

            return;
        }

        $this->notice = __('Scheduled message cancelled.');
        unset($this->whatsappScheduled);
    }

    public function toggleStar(string $messageId, StarWhatsappChatMessage $star): void
    {
        $message = $this->whatsappRow($messageId);

        $star($this->user(), $message, $message->starred_at === null);
        unset($this->messages, $this->whatsappMessages);
    }

    /**
     * Opens the info of a message the number sent: when it reached the
     * contact and when they read or played it.
     */
    public function openMessageInfo(string $messageId): void
    {
        $this->infoMessageId = $this->whatsappRow($messageId)->friendly_id;
        unset($this->infoMessage);
        $this->showMessageInfo = true;
    }

    #[Computed]
    public function infoMessage(): ?WhatsappChatMessage
    {
        $chat = $this->whatsappChat;

        if ($this->infoMessageId === null || $chat === null) {
            return null;
        }

        return $chat->chatMessages()->where('friendly_id', $this->infoMessageId)->with('receipts')->first()?->setRelation('target', $chat);
    }

    /**
     * Opens the forwarding of one message, or of the picked ones.
     */
    public function startForward(?string $messageId = null): void
    {
        $this->forwardIds = $messageId !== null ? [$messageId] : $this->selected;

        if ($this->forwardIds === [] || $this->whatsappChat === null) {
            return;
        }

        $this->resetErrorBag();
        $this->reset('forwardTo', 'forwardSearch');
        $this->showForward = true;
    }

    /**
     * The chats of the same number to forward to, by name or number, the
     * latest first; the chosen ones always show.
     *
     * @return Collection<int, WhatsappTarget>
     */
    #[Computed]
    public function forwardChats(): Collection
    {
        $account = $this->whatsappChat?->account;

        if ($account === null) {
            return new Collection;
        }

        $search = mb_trim($this->forwardSearch);

        return $account->targets()
            ->where(fn (Builder $query) => $query
                ->whereIn('friendly_id', $this->forwardTo)
                ->orWhere(fn (Builder $query) => $query
                    ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                        ->whereLike('name', "%{$search}%")
                        ->orWhereLike('nickname', "%{$search}%")
                        ->orWhereLike('jid', '%'.ltrim($search, '+').'%')))))
            ->orderByRaw('last_message_at is null')
            ->orderByDesc('last_message_at')
            ->limit(30)
            ->get();
    }

    public function forward(ForwardWhatsappChatMessages $forward): void
    {
        $chat = $this->whatsappChat;

        if ($chat === null) {
            return;
        }

        $this->resetErrorBag();
        $messages = array_values($chat->chatMessages()->whereIn('friendly_id', $this->forwardIds)->get()->all());
        $chats = $chat->account->targets()->whereIn('friendly_id', $this->forwardTo)->get()
            ->sortBy(fn (WhatsappTarget $target): int|false => array_search($target->friendly_id, $this->forwardTo, true))->values()->all();
        $chats = array_values($chats);

        try {
            $forward($this->user(), $messages, $chats);
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            throw ValidationException::withMessages(array_filter([
                'forwardTo' => [...($errors['chats'] ?? []), ...($errors['messages'] ?? [])],
            ]));
        }

        $this->notice = trans_choice('{1} Forwarding to 1 chat.|[2,*] Forwarding to :count chats.', count($chats), ['count' => count($chats)]);
        $this->reset('showForward', 'forwardIds', 'forwardTo', 'forwardSearch', 'selected');
    }

    public function openWhatsappSettings(): void
    {
        $chat = $this->whatsappChat;

        if ($chat === null) {
            return;
        }

        $account = $chat->account;
        $this->resetErrorBag();
        $this->accountPrivacy = [
            'read_receipts' => (bool) $account->sends_read_receipts,
            'typing' => (bool) $account->sends_typing,
            'notifications' => (bool) ($account->notifies_messages ?? true),
            'phone_reads' => (bool) ($account->syncs_phone_reads ?? true),
        ];
        $choice = fn (?bool $value): string => match ($value) {
            null => self::FOLLOW_ACCOUNT,
            true => 'on',
            false => 'off',
        };
        $this->chatPrivacy = [
            'read_receipts' => $choice($chat->sends_read_receipts),
            'typing' => $choice($chat->sends_typing),
            'notifications' => $choice($chat->notifies_messages),
        ];
        $this->showWhatsappSettings = true;
    }

    public function saveWhatsappPrivacy(SetWhatsappChatPrivacy $setPrivacy, SetWhatsappChatNotifications $setNotifications): void
    {
        $chat = $this->whatsappChat;

        if ($chat === null) {
            return;
        }

        $account = $chat->account;
        $value = fn (string $choice): ?bool => match ($choice) {
            'on' => true,
            'off' => false,
            default => null,
        };

        $setPrivacy->forAccount($this->user(), $account, (bool) $this->accountPrivacy['read_receipts'], (bool) $this->accountPrivacy['typing']);
        $setNotifications->forAccount($this->user(), $account, (bool) $this->accountPrivacy['notifications']);
        $setNotifications->syncPhoneReads($this->user(), $account, (bool) $this->accountPrivacy['phone_reads']);
        $setPrivacy->forChat($this->user(), $chat, $value($this->chatPrivacy['read_receipts']), $value($this->chatPrivacy['typing']));
        $setNotifications->forChat($this->user(), $chat, $value($this->chatPrivacy['notifications']));

        unset($this->conversation, $this->whatsappChat);
        $this->showWhatsappSettings = false;
        $this->notice = __('Privacy saved.');
    }

    public function startNewChat(): void
    {
        $this->resetErrorBag();
        $this->reset('number');
        $account = $this->whatsappChat !== null ? $this->whatsappChat->account : $this->whatsappAccounts->first();
        $this->newChatAccountId = $account !== null ? $account->friendly_id : '';
        $this->showNewChat = true;
    }

    public function startWhatsappChat(StartWhatsappChat $startChat): void
    {
        $this->resetErrorBag();
        $account = $this->whatsappAccounts->firstWhere('friendly_id', $this->newChatAccountId);

        if ($account === null) {
            throw ValidationException::withMessages(['newChatAccountId' => __('Pick one of your WhatsApp numbers.')]);
        }

        $target = $startChat($this->user(), $account, $this->number);

        $this->reset('showNewChat', 'number');
        $this->openWhatsappChat($target);
    }

    /**
     * Opens the chat with a number of a contact card shared in a chat.
     */
    public function startChatWith(string $number, StartWhatsappChat $startChat): void
    {
        $account = $this->whatsappChat?->account;

        if ($account === null) {
            return;
        }

        try {
            $target = $startChat($this->user(), $account, $number);
        } catch (ValidationException) {
            $this->error = __('This number is not on WhatsApp.');

            return;
        }

        $this->openWhatsappChat($target);
    }

    /**
     * A new group was created (NewGroup): it opens.
     */
    #[On('whatsapp-open-chat')]
    public function openCreatedChat(string $chatId): void
    {
        $target = WhatsappTarget::query()
            ->where('friendly_id', $chatId)
            ->whereHas('account', fn (Builder $query) => $query->where('user_id', $this->user()->id))
            ->first();

        if ($target !== null) {
            $this->openWhatsappChat($target);
        }
    }

    /**
     * Called by the composer every few seconds while the user types.
     */
    public function whatsappTyping(ShowWhatsappTyping $showTyping): void
    {
        $chat = $this->whatsappChat;

        if ($chat !== null) {
            try {
                $showTyping($this->user(), $chat);
            } catch (EvolutionApiException $exception) {
                report($exception);
            }
        }

        $this->skipRender();
    }

    /**
     * The screen came back into view: what the contact sent meanwhile is
     * reported read (when the number or chat sends read receipts).
     */
    public function sendWhatsappReadReceipts(SendWhatsappReadReceipts $sendReceipts): void
    {
        $chat = $this->whatsappChat;

        if ($chat !== null) {
            try {
                $sendReceipts($this->user(), $chat);
            } catch (EvolutionApiException $exception) {
                report($exception);
            }
        }

        $this->skipRender();
    }

    /**
     * Asks WhatsApp for the picture of the open chat, at most once a day.
     */
    public function refreshWhatsappPicture(RefreshWhatsappChatPicture $refreshPicture): void
    {
        $chat = $this->whatsappChat;

        if ($chat === null || ! RefreshWhatsappChatPicture::isDue($chat)) {
            $this->skipRender();

            return;
        }

        try {
            $refreshPicture($this->user(), $chat);
        } catch (EvolutionApiException $exception) {
            report($exception);
            $this->skipRender();

            return;
        }

        unset($this->conversation, $this->whatsappChat);
        $this->refreshList();
    }

    /**
     * Asks WhatsApp for the pictures of who sent the shown messages of a
     * group (the ones not known yet; kept for a day).
     */
    public function loadWhatsappSenderPictures(LoadWhatsappSenderPictures $loadPictures): void
    {
        $chat = $this->whatsappChat;

        if ($chat === null || ! $chat->isGroup()) {
            $this->skipRender();

            return;
        }

        $senders = array_values(array_unique(array_filter(array_map(
            fn (WhatsappChatMessage $row): ?string => $row->from_me ? null : $row->sender_jid,
            $this->whatsappMessages,
        ))));

        $loadPictures($this->user(), $chat, $senders);
        unset($this->messages);
    }

    /**
     * Fetches a file still on the phone, so it shows in place.
     */
    public function loadMedia(string $messageId, LoadWhatsappChatMedia $loadMedia): void
    {
        $message = $this->whatsappRow($messageId);
        $this->error = null;

        try {
            if (! $loadMedia($this->user(), $message)) {
                $this->error = __('Too big. See it on the phone.');
            }
        } catch (EvolutionApiException $exception) {
            report($exception);
            $this->error = __('WhatsApp could not hand over the file. Try again in a moment.');
        }

        unset($this->messages, $this->whatsappMessages);
    }

    /**
     * A poll, location, contacts or sticker went or was scheduled
     * (ChatContent): it answers no message anymore.
     */
    #[On('whatsapp-content-sent')]
    public function whatsappContentSent(): void
    {
        $this->reset('replyToId');
        unset($this->messages, $this->whatsappMessages, $this->conversation);
        $this->refreshList();
        $this->dispatch('chat-sent');
    }

    #[On('whatsapp-poll-scheduled')]
    public function whatsappPollScheduled(): void
    {
        $this->reset('replyToId');
        $this->notice = __('Poll scheduled.');
        unset($this->whatsappScheduled);
    }

    /**
     * The chat changed in the side panel (ChatDetails): a group left or
     * renamed, a contact blocked.
     */
    #[On('whatsapp-chat-changed')]
    public function whatsappChatChanged(): void
    {
        unset($this->conversation, $this->whatsappChat, $this->capabilities, $this->messages, $this->whatsappMessages);
        $this->refreshList();
    }

    #[On('whatsapp-message-changed')]
    public function whatsappMessageChanged(): void
    {
        unset($this->messages, $this->whatsappMessages);
    }

    /**
     * A message the AI wrote (DraftAssistant) goes into the composer.
     */
    #[On('whatsapp-use-draft')]
    public function useWhatsappDraft(string $text, ?string $draftMessageId = null): void
    {
        $this->text = $text;
        $this->draftMessageId = $draftMessageId;
        $this->reset('selected');
        $this->dispatch('chat-reply');
    }

    /**
     * A change the AI wrote to a message already sent (DraftAssistant opened
     * from it): the edit dialog opens with it, to be confirmed.
     */
    #[On('whatsapp-edit-sent')]
    public function editSent(string $messageId, string $text): void
    {
        $this->startEdit($messageId);
        $this->editText = $text;
    }

    /**
     * The conversations with the AI the shown messages were written in, by
     * their WhatsApp id.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function draftedMessages(): array
    {
        $chat = $this->whatsappChat;
        $sent = array_values(array_filter(array_map(fn (WhatsappChatMessage $row): ?string => $row->from_me ? $row->external_id : null, $this->whatsappMessages)));

        if ($chat === null || $sent === []) {
            return [];
        }

        return WhatsappDraftMessage::query()
            ->join('whatsapp_deliveries', 'whatsapp_deliveries.id', '=', 'whatsapp_draft_messages.whatsapp_delivery_id')
            ->join('whatsapp_draft_conversations', 'whatsapp_draft_conversations.id', '=', 'whatsapp_draft_messages.whatsapp_draft_conversation_id')
            ->where('whatsapp_draft_conversations.user_id', $this->user()->id)
            ->where('whatsapp_deliveries.whatsapp_target_id', $chat->id)
            ->whereIn('whatsapp_deliveries.external_message_id', $sent)
            ->pluck('whatsapp_draft_conversations.friendly_id', 'whatsapp_deliveries.external_message_id')
            ->all();
    }

    /**
     * Links the message of the AI the text came from to the delivery that
     * just sent it, so the sent message leads back to that conversation.
     */
    private function linkWhatsappDraft(ChatMessageData $sent): void
    {
        $chat = $this->whatsappChat;

        if ($this->draftMessageId === null || $chat === null) {
            return;
        }

        $externalId = $chat->chatMessages()->where('friendly_id', $sent->id)->value('external_id');
        $delivery = $externalId === null ? null : WhatsappDelivery::query()
            ->where('whatsapp_target_id', $chat->id)
            ->where('external_message_id', $externalId)
            ->latest('id')
            ->first();

        if ($delivery !== null) {
            WhatsappDraftMessage::query()
                ->where('friendly_id', $this->draftMessageId)
                ->whereHas('conversation', fn (Builder $query) => $query->where('user_id', $this->user()->id)->where('whatsapp_target_id', $chat->id))
                ->update(['whatsapp_delivery_id' => $delivery->id]);
        }

        $this->reset('draftMessageId');
    }

    /**
     * Asks WhatsApp for the presence of the WhatsApp chat just opened
     * (typing, online), unseen by the contact.
     */
    private function watchWhatsappPresence(): void
    {
        $chat = $this->whatsappChat;

        if ($chat === null) {
            return;
        }

        try {
            app(WatchWhatsappChatPresence::class)($this->user(), $chat);
        } catch (EvolutionApiException $exception) {
            report($exception);
        }
    }

    private function openWhatsappChat(WhatsappTarget $target): void
    {
        // A chat with no message yet has no entry: opening it writes one.
        $conversation = $target->conversation()->first() ?? app(EnsureWhatsappConversation::class)($target, evenWithoutChat: true);

        $this->refreshList();

        if ($conversation !== null) {
            $this->openConversation($conversation->friendly_id);
        }
    }

    private function whatsappRow(string $messageId): WhatsappChatMessage
    {
        $chat = $this->whatsappChat ?? abort(404);

        return $chat->chatMessages()->where('friendly_id', $messageId)->firstOrFail()->setRelation('target', $chat);
    }
}
