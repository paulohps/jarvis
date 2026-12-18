<?php

namespace App\Actions\Chats;

use App\Models\ChatConversation;
use App\Models\User;
use App\Services\Chats\ChatProviderException;
use App\Services\Chats\ChatProviderRegistry;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * "Sync this conversation": brings its name, picture and latest messages
 * in line with the provider, or loads the messages before `$olderThanId`
 * (the oldest shown) when the provider keeps history
 * (ChatCapabilities::history). Answers how many new messages came from the
 * provider, or null when it does not count them (Slack).
 */
final readonly class SyncChatConversation
{
    use AuthorizesChats;

    public function __construct(private ChatProviderRegistry $registry) {}

    /**
     * @throws AuthorizationException
     * @throws ChatProviderException
     */
    public function __invoke(User $actor, ChatConversation $conversation, ?string $olderThanId = null): ?int
    {
        $this->authorizeConversation($actor, $conversation);

        $driver = $this->registry->for($conversation);

        if ($olderThanId !== null && ! $driver->capabilities($conversation)->history) {
            throw new ChatProviderException(__('This channel keeps no older messages.'));
        }

        return $driver->refresh($conversation, $olderThanId);
    }
}
