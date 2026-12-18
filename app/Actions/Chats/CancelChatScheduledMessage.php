<?php

namespace App\Actions\Chats;

use App\Models\ChatScheduledMessage;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Cancels a scheduled message that was not sent yet, or that repeats:
 * its recurrence stops and its files are deleted.
 */
final readonly class CancelChatScheduledMessage
{
    use ManagesChatScheduledMessages;

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(User $actor, ChatScheduledMessage $scheduled): ChatScheduledMessage
    {
        $this->authorizeScheduled($actor, $scheduled);

        $scheduled->forceFill(['cancelled_at' => now()])->save();
        $scheduled->recurrence?->update(['is_paused' => true]);
        $scheduled->forgetFiles();

        return $scheduled;
    }
}
