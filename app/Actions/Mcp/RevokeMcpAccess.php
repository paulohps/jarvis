<?php

namespace App\Actions\Mcp;

use App\Models\McpAccess;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Takes an agent's access away: its token is deleted, and the access with
 * it, so the agent's next call is refused. Works without the `chats`
 * module, so access can always be taken back.
 *
 * Only the access's owner; another user's access is not found.
 */
final readonly class RevokeMcpAccess
{
    /**
     * @throws ModelNotFoundException
     */
    public function __invoke(User $actor, McpAccess $access): void
    {
        if ($access->user_id !== $actor->id) {
            throw (new ModelNotFoundException)->setModel(McpAccess::class);
        }

        // The access goes with its token (cascade).
        $access->token()->delete();
    }
}
