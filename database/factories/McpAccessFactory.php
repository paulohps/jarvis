<?php

namespace Database\Factories;

use App\Models\ChatProvider;
use App\Models\McpAccess;
use App\Models\User;
use Database\Factories\Concerns\ResolvesLookups;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An agent's access with its own token, to every conversation of the user's
 * WhatsApp unless `forConversations()` or `onProviders()` says otherwise.
 *
 * @extends Factory<McpAccess>
 */
class McpAccessFactory extends Factory
{
    use ResolvesLookups;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->unique()->slug(2),
            'personal_access_token_id' => fn (array $attributes): int => User::query()->whereKey($attributes['user_id'])->firstOrFail()->createToken(McpAccess::TOKEN_PREFIX.$attributes['name'])->accessToken->getKey(),
            'all_conversations' => true,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (McpAccess $access): void {
            if (! $access->providers()->exists()) {
                $access->providers()->attach(static::lookupId(ChatProvider::class, ChatProvider::WHATSAPP, ['name' => 'WhatsApp']));
            }
        });
    }

    /**
     * Only these chat channels (slugs).
     *
     * @param  list<string>  $slugs
     */
    public function onProviders(array $slugs): static
    {
        return $this->afterCreating(function (McpAccess $access) use ($slugs): void {
            $access->providers()->sync(array_map(fn (string $slug): int => ChatProvider::idFor($slug), $slugs));
        });
    }

    /**
     * Only these conversations.
     *
     * @param  list<int>  $conversationIds
     */
    public function forConversations(array $conversationIds): static
    {
        return $this->state(['all_conversations' => false])
            ->afterCreating(fn (McpAccess $access) => $access->conversations()->sync($conversationIds));
    }
}
