<?php

namespace App\Actions\Mcp;

use App\Actions\Auth\IssueDeviceToken;
use App\Actions\Chats\AuthorizesChats;
use App\Models\McpAccess;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Gives an AI agent access to the MCP server as the user: a name, the chat
 * channels it may use and every conversation of them or only some (see
 * ValidatesMcpAccess), with a Sanctum token of its own named
 * `mcp:<name>`, returned once in plain text.
 *
 * Only with the `chats` module, the one the MCP tools serve today.
 */
final readonly class CreateMcpAccess
{
    use AuthorizesChats, ValidatesMcpAccess;

    public function __construct(private IssueDeviceToken $issueToken) {}

    /**
     * @param  array{name?: mixed, providers?: mixed, all_conversations?: mixed, conversations?: mixed}  $input
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(User $actor, array $input): IssuedMcpAccess
    {
        $this->authorizeChats($actor);
        $validated = $this->validateAccess($actor, $input);

        return DB::transaction(function () use ($actor, $validated): IssuedMcpAccess {
            $token = ($this->issueToken)($actor, McpAccess::TOKEN_PREFIX.$validated['name']);

            $access = McpAccess::query()->create([
                'user_id' => $actor->id,
                'personal_access_token_id' => $token->accessToken->getKey(),
                'name' => $validated['name'],
                'all_conversations' => $validated['all_conversations'],
            ]);
            $access->providers()->sync($validated['provider_ids']);
            $access->conversations()->sync($validated['conversation_ids']);

            return new IssuedMcpAccess($access, $token->plainTextToken);
        });
    }
}
