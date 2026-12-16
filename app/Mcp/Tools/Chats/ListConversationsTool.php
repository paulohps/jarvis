<?php

namespace App\Mcp\Tools\Chats;

use App\Models\ChatConversation;
use App\Models\ChatProvider;
use App\Models\McpAccess;
use App\Models\Module;
use App\Models\User;
use App\Models\WhatsappTarget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Finds the conversations the agent's access reaches (McpAccess: its
 * channels, and only its conversations unless it has them all) by name,
 * nickname, linked contact or phone number (a WhatsApp contact's number,
 * matched on its digits), latest first and archived ones included: the
 * ids `send-message` takes. Without a search, the latest ones.
 */
#[Name('list-conversations')]
#[Description('Find the user\'s chat conversations (WhatsApp, Slack) by the name of the person or group, the user\'s nickname for it, the contact it is linked to, or a phone number. Returns the conversation ids that send-message takes. Without a search, the latest conversations.')]
#[IsReadOnly]
#[IsIdempotent]
class ListConversationsTool extends Tool
{
    public const int DEFAULT_LIMIT = 20;

    public const int MAX_LIMIT = 50;

    /**
     * Fewer digits than this in a search are not taken as a phone number.
     */
    public const int MIN_PHONE_DIGITS = 6;

    public function shouldRegister(Request $request): bool
    {
        return $request->user()?->can('access-module', Module::CHATS) ?? false;
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        /** @var array{search?: string|null, provider?: string|null, limit?: int|null} $validated */
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'provider' => ['nullable', 'string', 'in:'.ChatProvider::WHATSAPP.','.ChatProvider::SLACK],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ], [
            'limit.max' => 'Ask for at most '.self::MAX_LIMIT.' conversations.',
        ]);

        /** @var User $user */
        $user = $request->user();
        $access = McpAccess::ofUser($user);

        if ($access === null || ! $user->can('access-module', Module::CHATS)) {
            return Response::error('This access may not use the chats.');
        }

        $search = mb_trim((string) ($validated['search'] ?? ''));
        $digits = (string) preg_replace('/\D+/', '', $search);

        $conversations = $access->conversationsQuery()
            ->when(filled($validated['provider'] ?? null), fn (Builder $query) => $query->where('chat_provider_id', ChatProvider::idFor((string) $validated['provider'])))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereLike('name', "%{$search}%")
                ->orWhereLike('nickname', "%{$search}%")
                ->orWhereHas('contact', fn (Builder $query) => $query->whereLike('name', "%{$search}%"))
                ->when(strlen($digits) >= self::MIN_PHONE_DIGITS, fn (Builder $query) => $query
                    ->orWhereHasMorph('conversable', [WhatsappTarget::class], fn (Builder $query) => $query->whereLike('jid', "%{$digits}%")))))
            ->with(['provider', 'conversable', 'contact'])
            ->recentFirst()
            ->limit($validated['limit'] ?? self::DEFAULT_LIMIT)
            ->get();

        $rows = $conversations->map(fn (ChatConversation $conversation): array => [
            'id' => $conversation->friendly_id,
            'name' => $conversation->displayName(),
            'name_on_channel' => $conversation->name,
            'channel' => $conversation->provider->slug,
            'kind' => $conversation->kind,
            'phone' => $conversation->conversable instanceof WhatsappTarget ? $conversation->conversable->phoneNumber() : null,
            'contact' => $conversation->contact?->name,
            'archived' => $conversation->isArchived(),
            'last_message_at' => $conversation->last_message_at?->toIso8601String(),
        ])->values()->all();

        $summary = $rows === []
            ? ($search === '' ? 'This access reaches no conversation.' : "No conversation this access reaches matches \"{$search}\".")
            : implode("\n", array_map(
                fn (array $row): string => "- {$row['id']}: {$row['name']} ({$row['channel']}, {$row['kind']}".($row['phone'] !== null ? ", {$row['phone']}" : '').($row['contact'] !== null ? ", contact {$row['contact']}" : '').')',
                $rows,
            ));

        return Response::make(Response::text($summary))->withStructuredContent(['conversations' => $rows]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('Part of the name, nickname, contact name or phone number (digits, any format) to look for. Leave out for the latest conversations.'),
            'provider' => $schema->string()->enum(['whatsapp', 'slack'])->description('Only this channel.'),
            'limit' => $schema->integer()->min(1)->max(self::MAX_LIMIT)->default(self::DEFAULT_LIMIT)->description('How many conversations at most.'),
        ];
    }
}
