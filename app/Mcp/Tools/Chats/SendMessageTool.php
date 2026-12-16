<?php

namespace App\Mcp\Tools\Chats;

use App\Actions\Chats\SendChatMessage;
use App\Models\McpAccess;
use App\Models\Module;
use App\Models\User;
use App\Services\Chats\ChatProviderException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Throwable;

/**
 * Sends one text, as the user, to each of up to MAX_CONVERSATIONS of the
 * conversations the agent's access reaches (McpAccess), through
 * `SendChatMessage` (so the channel must be on for
 * the user and able to send there). One that fails does not stop the
 * others, nor does an unexpected error (reported), so the answer always
 * lists what was sent and what failed, with why, and a retry need not
 * send anything twice. It is an error only when nothing went.
 */
#[Name('send-message')]
#[Description('Send a text message, as the user, to one or more of their chat conversations (WhatsApp, Slack). Get the ids from list-conversations. The same text goes to each conversation; links are sent as written. Returns which were sent and which failed, with the reason.')]
#[IsDestructive(false)]
#[IsIdempotent(false)]
#[IsOpenWorld]
class SendMessageTool extends Tool
{
    public const int MAX_CONVERSATIONS = 10;

    public function __construct(private readonly SendChatMessage $sendMessage) {}

    public function shouldRegister(Request $request): bool
    {
        return $request->user()?->can('access-module', Module::CHATS) ?? false;
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        /** @var array{conversation_ids: list<string>, text: string} $validated */
        $validated = $request->validate([
            'conversation_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_CONVERSATIONS],
            'conversation_ids.*' => ['required', 'string', 'distinct', 'max:64'],
            'text' => ['required', 'string', 'max:'.SendChatMessage::MAX_LENGTH],
        ], [
            'conversation_ids.required' => 'Give the ids of the conversations to message, from list-conversations.',
            'conversation_ids.max' => 'Send to at most '.self::MAX_CONVERSATIONS.' conversations at once.',
            'conversation_ids.*.distinct' => 'Each conversation id may appear only once.',
            'text.required' => 'Write the text of the message.',
            'text.max' => 'The text may have at most '.SendChatMessage::MAX_LENGTH.' characters.',
        ]);

        /** @var User $user */
        $user = $request->user();
        $access = McpAccess::ofUser($user);

        if ($access === null) {
            return Response::error('This access may not use the chats.');
        }

        $sent = [];
        $failed = [];

        foreach ($validated['conversation_ids'] as $conversationId) {
            try {
                $conversation = $access->conversationsQuery()->byFriendlyId($conversationId)->with(['provider', 'conversable'])->firstOrFail();
                $message = ($this->sendMessage)($user, $conversation, $validated['text']);
                $sent[] = ['conversation_id' => $conversationId, 'name' => $conversation->displayName(), 'message_id' => $message->id];
            } catch (ModelNotFoundException) {
                $failed[] = ['conversation_id' => $conversationId, 'error' => 'No conversation this access reaches has this id.'];
            } catch (AuthorizationException) {
                $failed[] = ['conversation_id' => $conversationId, 'error' => 'The user may not send on this channel.'];
            } catch (ValidationException $exception) {
                $failed[] = ['conversation_id' => $conversationId, 'error' => implode(' ', $exception->validator->errors()->all())];
            } catch (ChatProviderException $exception) {
                $failed[] = ['conversation_id' => $conversationId, 'error' => $exception->getMessage()];
            } catch (Throwable $exception) {
                // Reported, not thrown: the ones already sent must show as sent, or a retry would send them twice.
                report($exception);
                $failed[] = ['conversation_id' => $conversationId, 'error' => 'Something went wrong sending it; it may not have gone.'];
            }
        }

        $lines = [
            ...array_map(fn (array $row): string => "Sent to {$row['name']} ({$row['conversation_id']}).", $sent),
            ...array_map(fn (array $row): string => "Not sent to {$row['conversation_id']}: {$row['error']}", $failed),
        ];
        $text = Response::text(implode("\n", $lines));

        return Response::make($sent === [] ? Response::error(implode("\n", $lines)) : $text)
            ->withStructuredContent(['sent' => $sent, 'failed' => $failed]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'conversation_ids' => $schema->array()->items($schema->string())->min(1)->max(self::MAX_CONVERSATIONS)
                ->description('The ids of the conversations to send to (from list-conversations), up to '.self::MAX_CONVERSATIONS.'.')->required(),
            'text' => $schema->string()->description('The message, up to '.SendChatMessage::MAX_LENGTH.' characters. WhatsApp formatting (*bold*, _italic_) works there; links are sent as they are.')->required(),
        ];
    }
}
