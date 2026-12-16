<?php

namespace App\Models;

use App\Models\Concerns\HasFriendlyId;
use App\Services\Chats\ChatProviderRegistry;
use Database\Factories\McpAccessFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Contracts\HasAbilities;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * What one AI agent may reach through the MCP server (`/mcp`), as its user:
 * the chat channels it may use and, unless `all_conversations`, the only
 * conversations it sees and messages. It holds the agent's own Sanctum
 * token; deleting either takes the other along (RevokeMcpAccess deletes the
 * token, and the row goes with it).
 *
 * The tools read it from the token of the call (`ofUser()`), so a token of
 * the apps or the browser never passes as an agent's.
 *
 * @property int $id
 * @property string $friendly_id
 * @property int $user_id
 * @property int $personal_access_token_id
 * @property string $name
 * @property bool $all_conversations
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read PersonalAccessToken $token
 * @property-read Collection<int, ChatProvider> $providers
 * @property-read Collection<int, ChatConversation> $conversations
 */
#[Fillable(['user_id', 'personal_access_token_id', 'name', 'all_conversations'])]
class McpAccess extends Model
{
    /** @use HasFactory<McpAccessFactory> */
    use HasFactory, HasFriendlyId;

    public const int MAX_NAME_LENGTH = 60;

    /**
     * The most conversations one access may list by name.
     */
    public const int MAX_CONVERSATIONS = 50;

    /**
     * The prefix of the name of its Sanctum token.
     */
    public const string TOKEN_PREFIX = 'mcp:';

    public static function idPrefix(): string
    {
        return 'mcpa';
    }

    /**
     * The access of the token the user called with, or null for a token
     * that is not an agent's (the apps', the browser's) or no token at all.
     */
    public static function ofUser(User $user): ?self
    {
        $tokenId = self::idOfToken($user->currentAccessToken());

        if ($tokenId === null) {
            return null;
        }

        return self::query()->where('personal_access_token_id', $tokenId)->where('user_id', $user->id)->first();
    }

    /**
     * Sanctum types the current token as the token model, but a browser
     * session carries a TransientToken (no id) and a user outside a call
     * none at all.
     */
    private static function idOfToken(?HasAbilities $token): ?int
    {
        return $token instanceof PersonalAccessToken ? (int) $token->getKey() : null;
    }

    /**
     * The conversations it may reach: the user's, on channels both switched
     * on for the user and given to it, limited to its own unless it has them
     * all.
     *
     * @return Builder<ChatConversation>
     */
    public function conversationsQuery(): Builder
    {
        $providerIds = app(ChatProviderRegistry::class)->providersFor($this->user)->modelKeys();
        $allowed = array_values(array_intersect($providerIds, $this->providers()->pluck('chat_providers.id')->all()));

        return ChatConversation::query()
            ->ofUser($this->user)
            ->whereIn('chat_provider_id', $allowed)
            ->unless($this->all_conversations, fn (Builder $query) => $query->whereIn('id', $this->conversations()->select('chat_conversations.id')));
    }

    /**
     * Whether it may reach this conversation.
     */
    public function reaches(ChatConversation $conversation): bool
    {
        return $this->conversationsQuery()->whereKey($conversation->id)->exists();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<PersonalAccessToken, $this>
     */
    public function token(): BelongsTo
    {
        return $this->belongsTo(PersonalAccessToken::class, 'personal_access_token_id');
    }

    /**
     * @return BelongsToMany<ChatProvider, $this>
     */
    public function providers(): BelongsToMany
    {
        return $this->belongsToMany(ChatProvider::class, 'chat_provider_mcp_access');
    }

    /**
     * @return BelongsToMany<ChatConversation, $this>
     */
    public function conversations(): BelongsToMany
    {
        return $this->belongsToMany(ChatConversation::class, 'chat_conversation_mcp_access');
    }

    protected function casts(): array
    {
        return [
            'all_conversations' => 'boolean',
        ];
    }
}
