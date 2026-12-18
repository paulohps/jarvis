<?php

namespace App\Actions\Chats;

use App\Exceptions\AiProviderNotConfigured;
use App\Models\AiPurpose;
use App\Models\ChatScheduledMessage;
use App\Models\User;
use App\Services\Ai\AiRoute;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * What the Actions that change, pause, resume and skip a scheduled message
 * share: only its owner changes it, while it is still pending, and its
 * text (a body typed, or the AI's prompt) is read as ScheduleChatMessage
 * reads it.
 */
trait ManagesChatScheduledMessages
{
    use AuthorizesChats;

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    private function authorizeScheduled(User $actor, ChatScheduledMessage $scheduled): void
    {
        $this->authorizeChats($actor);

        if ($scheduled->user_id !== $actor->id) {
            throw new AuthorizationException(__('This scheduled message is not yours.'));
        }

        if (! $scheduled->isPending()) {
            throw ValidationException::withMessages(['scheduled' => __('This message was already sent or cancelled.')]);
        }
    }

    /**
     * The text of the message: `body`, or `ai_prompt` when given (then the
     * body is dropped), trimmed and checked; the prompt needs an AI set up
     * for the chat replies. A message with files may have no text (their
     * caption) and is not written by the AI.
     *
     * @param  array<string, mixed>  $input
     * @return array{body: string|null, ai_prompt: string|null}
     *
     * @throws AiProviderNotConfigured
     * @throws ValidationException
     */
    private function validatedText(array $input, bool $withFiles = false): array
    {
        if ($withFiles && is_string($input['ai_prompt'] ?? null) && filled($input['ai_prompt'])) {
            throw ValidationException::withMessages(['ai_prompt' => __('Files go with a message you write, not with one the AI writes or a poll.')]);
        }

        $aiPrompt = is_string($input['ai_prompt'] ?? null) && filled($input['ai_prompt']) ? mb_trim($input['ai_prompt']) : null;

        /** @var array{body: string|null, ai_prompt: string|null} $validated */
        $validated = Validator::make(
            [
                'body' => $aiPrompt === null && is_string($input['body'] ?? null) && filled($input['body']) ? mb_trim($input['body']) : null,
                'ai_prompt' => $aiPrompt,
            ],
            [
                'body' => [$aiPrompt === null && ! $withFiles ? 'required' : 'nullable', 'string', 'max:'.ChatScheduledMessage::MAX_BODY_LENGTH],
                'ai_prompt' => ['nullable', 'string', 'max:'.ChatScheduledMessage::MAX_AI_PROMPT_LENGTH],
            ],
            attributes: ['body' => __('message'), 'ai_prompt' => __('prompt')],
        )->validate();

        if ($aiPrompt !== null && AiRoute::for(AiPurpose::CHAT_REPLY) === null) {
            throw new AiProviderNotConfigured;
        }

        return $validated;
    }
}
