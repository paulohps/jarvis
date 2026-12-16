<?php

namespace App\Actions\Mcp;

use App\Models\ChatConversation;
use App\Models\ChatProvider;
use App\Models\McpAccess;
use App\Models\User;
use App\Services\Chats\ChatProviderRegistry;
use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The fields of an agent's access, shared by creating and changing one: a
 * name unique among the user's accesses (whatever the case), at least one
 * chat channel switched on for the user, and either every conversation of
 * those channels or up to McpAccess::MAX_CONVERSATIONS of the user's own,
 * all on those channels.
 */
trait ValidatesMcpAccess
{
    /**
     * @param  array{name?: mixed, providers?: mixed, all_conversations?: mixed, conversations?: mixed}  $input
     * @return array{name: string, provider_ids: list<int>, all_conversations: bool, conversation_ids: list<int>}
     *
     * @throws ValidationException
     */
    private function validateAccess(User $actor, array $input, ?McpAccess $access = null): array
    {
        $available = app(ChatProviderRegistry::class)->providersFor($actor);
        $input['name'] = is_string($input['name'] ?? null) ? mb_trim($input['name']) : ($input['name'] ?? null);
        $input['all_conversations'] = filter_var($input['all_conversations'] ?? false, FILTER_VALIDATE_BOOLEAN);

        /** @var array{name: string, providers: list<string>, all_conversations: bool, conversations?: list<string>} $validated */
        $validated = Validator::make(
            $input,
            [
                'name' => ['required', 'string', 'max:'.McpAccess::MAX_NAME_LENGTH, function (string $attribute, mixed $value, Closure $fail) use ($actor, $access): void {
                    $taken = McpAccess::query()
                        ->where('user_id', $actor->id)
                        ->whereRaw('lower(name) = ?', [mb_strtolower((string) $value)])
                        ->when($access !== null, fn ($query) => $query->whereKeyNot($access->id))
                        ->exists();

                    if ($taken) {
                        $fail(__('You already have an access with this name.'));
                    }
                }],
                'providers' => ['required', 'array', 'min:1'],
                'providers.*' => ['string', 'distinct', Rule::in($available->pluck('slug')->all())],
                'all_conversations' => ['boolean'],
                'conversations' => ['exclude_if:all_conversations,true', 'required', 'array', 'min:1', 'max:'.McpAccess::MAX_CONVERSATIONS],
                'conversations.*' => ['string', 'distinct'],
            ],
            [
                'providers.required' => __('Pick at least one channel.'),
                'providers.*.in' => __('This channel is not switched on for you.'),
                'conversations.required' => __('Pick the conversations, or give it every conversation.'),
                'conversations.max' => __('Pick at most :max conversations.', ['max' => McpAccess::MAX_CONVERSATIONS]),
            ],
            ['name' => __('name'), 'providers' => __('channels'), 'conversations' => __('conversations')],
        )->validate();

        $providerIds = array_values($available
            ->whereIn('slug', $validated['providers'])
            ->map(fn (ChatProvider $provider): int => $provider->id)
            ->all());
        $conversationIds = [];

        if (! $validated['all_conversations']) {
            $friendlyIds = $validated['conversations'] ?? [];
            $conversationIds = ChatConversation::query()
                ->ofUser($actor)
                ->whereIn('friendly_id', $friendlyIds)
                ->whereIn('chat_provider_id', $providerIds)
                ->get()
                ->map(fn (ChatConversation $conversation): int => $conversation->id)
                ->all();

            if (count($conversationIds) !== count($friendlyIds)) {
                throw ValidationException::withMessages(['conversations' => __('Pick conversations of yours on the channels given.')]);
            }
        }

        return [
            'name' => $validated['name'],
            'provider_ids' => $providerIds,
            'all_conversations' => $validated['all_conversations'],
            'conversation_ids' => array_values($conversationIds),
        ];
    }
}
