<?php

namespace App\Mcp\Tools\Chats;

use App\Actions\Chats\SendChatMessage;
use App\Models\McpAccess;
use App\Models\Module;
use App\Models\User;
use App\Services\Chats\ChatProviderException;
use App\Services\Chats\OutgoingChatFile;
use finfo;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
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
 * Sends one text, and/or up to MAX_FILES files given in base64 (each up to
 * MAX_FILE_BYTES; the text is then their caption), as the user, to each of
 * up to MAX_CONVERSATIONS of the conversations the agent's access reaches
 * (McpAccess), through `SendChatMessage` (so the channel must be on for
 * the user, able to send there and, for files, to take them). Files are
 * never fetched from a URL: the agent hands the bytes over. They are
 * written to temporary files once, for every conversation, and deleted
 * after. One that fails does not stop the
 * others, nor does an unexpected error (reported), so the answer always
 * lists what was sent and what failed, with why, and a retry need not
 * send anything twice. It is an error only when nothing went.
 */
#[Name('send-message')]
#[Description('Send a message, as the user, to one or more of their chat conversations (WhatsApp, Slack): a text, files (photos, documents, audio… given as base64; the text is then their caption), or both. Get the ids from list-conversations. The same message goes to each conversation; links are sent as written. Returns which were sent and which failed, with the reason.')]
#[IsDestructive(false)]
#[IsIdempotent(false)]
#[IsOpenWorld]
class SendMessageTool extends Tool
{
    public const int MAX_CONVERSATIONS = 10;

    public const int MAX_FILES = 5;

    /** 16 MB a file, as decoded. */
    public const int MAX_FILE_BYTES = 16 * 1024 * 1024;

    public function __construct(private readonly SendChatMessage $sendMessage) {}

    public function shouldRegister(Request $request): bool
    {
        return $request->user()?->can('access-module', Module::CHATS) ?? false;
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        /** @var array{conversation_ids: list<string>, text?: string|null, files?: list<array{name: string, content_base64: string, mime_type?: string|null}>} $validated */
        $validated = $request->validate([
            'conversation_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_CONVERSATIONS],
            'conversation_ids.*' => ['required', 'string', 'distinct', 'max:64'],
            'text' => ['nullable', 'string', 'max:'.SendChatMessage::MAX_LENGTH, 'required_without:files'],
            'files' => ['nullable', 'array', 'max:'.self::MAX_FILES],
            'files.*' => ['array:name,content_base64,mime_type'],
            'files.*.name' => ['required', 'string', 'max:255'],
            'files.*.content_base64' => ['required', 'string', 'max:'.((int) ceil(self::MAX_FILE_BYTES / 3 * 4) + 4)],
            'files.*.mime_type' => ['nullable', 'string', 'max:255'],
        ], [
            'conversation_ids.required' => 'Give the ids of the conversations to message, from list-conversations.',
            'conversation_ids.max' => 'Send to at most '.self::MAX_CONVERSATIONS.' conversations at once.',
            'conversation_ids.*.distinct' => 'Each conversation id may appear only once.',
            'text.required_without' => 'Write the text of the message, or give files.',
            'text.max' => 'The text may have at most '.SendChatMessage::MAX_LENGTH.' characters.',
            'files.max' => 'Send at most '.self::MAX_FILES.' files at once.',
            'files.*.name.required' => 'Give each file a name, with its extension (report.pdf).',
            'files.*.content_base64.required' => 'Give the content of each file, in base64.',
            'files.*.content_base64.max' => 'Each file may have at most '.(self::MAX_FILE_BYTES / 1024 / 1024).' MB.',
        ]);

        /** @var User $user */
        $user = $request->user();
        $access = McpAccess::ofUser($user);

        if ($access === null) {
            return Response::error('This access may not use the chats.');
        }

        $files = [];

        try {
            foreach ($validated['files'] ?? [] as $file) {
                $files[] = $this->temporaryFile($file);
            }
        } catch (InvalidArgumentException $exception) {
            $this->deleteFiles($files);

            return Response::error($exception->getMessage());
        }

        try {
            [$sent, $failed] = $this->sendToEach($user, $access, $validated['conversation_ids'], $validated['text'] ?? null, $files);
        } finally {
            $this->deleteFiles($files);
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
     * @param  list<string>  $conversationIds
     * @param  list<OutgoingChatFile>  $files
     * @return array{0: list<array{conversation_id: string, name: string, message_id: string}>, 1: list<array{conversation_id: string, error: string}>}
     */
    private function sendToEach(User $user, McpAccess $access, array $conversationIds, ?string $text, array $files): array
    {
        $sent = [];
        $failed = [];

        foreach ($conversationIds as $conversationId) {
            try {
                $conversation = $access->conversationsQuery()->byFriendlyId($conversationId)->with(['provider', 'conversable'])->firstOrFail();
                $message = ($this->sendMessage)($user, $conversation, $text, $files);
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

        return [$sent, $failed];
    }

    /**
     * Writes a file the agent gave to a temporary file, with its type: the
     * one given, else the one its content shows.
     *
     * @param  array{name: string, content_base64: string, mime_type?: string|null}  $file
     *
     * @throws InvalidArgumentException when the content is not base64 or too big
     */
    private function temporaryFile(array $file): OutgoingChatFile
    {
        $content = base64_decode(preg_replace('/\s+/', '', $file['content_base64']) ?? '', true);

        if ($content === false || $content === '') {
            throw new InvalidArgumentException("The content of {$file['name']} is not valid base64.");
        }

        if (strlen($content) > self::MAX_FILE_BYTES) {
            throw new InvalidArgumentException("{$file['name']} has more than ".(self::MAX_FILE_BYTES / 1024 / 1024).' MB.');
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'mcp-file-');
        file_put_contents($path, $content);
        $mime = filled($file['mime_type'] ?? null) ? (string) $file['mime_type'] : ((new finfo(FILEINFO_MIME_TYPE))->file($path) ?: null);

        return new OutgoingChatFile($path, basename($file['name']), $mime);
    }

    /**
     * @param  list<OutgoingChatFile>  $files
     */
    private function deleteFiles(array $files): void
    {
        foreach ($files as $file) {
            @unlink($file->path);
        }
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'conversation_ids' => $schema->array()->items($schema->string())->min(1)->max(self::MAX_CONVERSATIONS)
                ->description('The ids of the conversations to send to (from list-conversations), up to '.self::MAX_CONVERSATIONS.'.')->required(),
            'text' => $schema->string()->description('The message, up to '.SendChatMessage::MAX_LENGTH.' characters; with files, their caption (optional). WhatsApp formatting (*bold*, _italic_) works there; links are sent as they are.'),
            'files' => $schema->array()->max(self::MAX_FILES)->items($schema->object([
                'name' => $schema->string()->description('The file name, with its extension (report.pdf).')->required(),
                'content_base64' => $schema->string()->description('The file content, in base64, up to '.(self::MAX_FILE_BYTES / 1024 / 1024).' MB decoded.')->required(),
                'mime_type' => $schema->string()->description('Its type (image/png, application/pdf…); found from the content when left out.'),
            ]))->description('Up to '.self::MAX_FILES.' files to send (photos and videos show as media on WhatsApp, others as documents). Channels that take no files refuse them.'),
        ];
    }
}
