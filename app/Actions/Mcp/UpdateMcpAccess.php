<?php

namespace App\Actions\Mcp;

use App\Actions\Chats\AuthorizesChats;
use App\Models\McpAccess;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes what an agent's access reaches (its name, channels and
 * conversations, see ValidatesMcpAccess) without a new token: the agent
 * keeps working with what it was given, from its next call.
 *
 * Only the access's owner, with the `chats` module; another user's access
 * is not found.
 */
final readonly class UpdateMcpAccess
{
    use AuthorizesChats, ValidatesMcpAccess;

    /**
     * @param  array{name?: mixed, providers?: mixed, all_conversations?: mixed, conversations?: mixed}  $input
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException
     * @throws ValidationException
     */
    public function __invoke(User $actor, McpAccess $access, array $input): McpAccess
    {
        $this->authorizeChats($actor);

        if ($access->user_id !== $actor->id) {
            throw (new ModelNotFoundException)->setModel(McpAccess::class);
        }

        $validated = $this->validateAccess($actor, $input, $access);

        DB::transaction(function () use ($access, $validated): void {
            $access->update(['name' => $validated['name'], 'all_conversations' => $validated['all_conversations']]);
            $access->token()->update(['name' => McpAccess::TOKEN_PREFIX.$validated['name']]);
            $access->providers()->sync($validated['provider_ids']);
            $access->conversations()->sync($validated['conversation_ids']);
        });

        return $access->refresh();
    }
}
