<?php

namespace App\Console\Commands;

use App\Actions\Mcp\CreateMcpAccess;
use App\Actions\Mcp\RevokeMcpAccess;
use App\Models\McpAccess;
use App\Models\User;
use App\Services\Chats\ChatProviderRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Gives an AI agent access to Jarvis's MCP server (`routes/ai.php`) as a
 * user, from the terminal: an access (McpAccess) to every channel switched
 * on for the user and every conversation, whose token is printed once.
 * Narrower accesses are made under Profile → AI agents. With `--revoke`,
 * deletes the user's access of that name instead.
 */
#[Signature('jarvis:mcp-token {email : The e-mail of the user the agent acts as} {--name=agent : What the access is for, e.g. "flight-alerts"} {--revoke : Delete the user\'s access of that name instead}')]
#[Description('Give (or take back) an AI agent access to Jarvis\'s MCP server as a user, to every channel and conversation')]
class IssueMcpToken extends Command
{
    public function handle(CreateMcpAccess $createAccess, RevokeMcpAccess $revokeAccess, ChatProviderRegistry $registry): int
    {
        $email = Str::lower(mb_trim((string) $this->argument('email')));
        $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();

        if ($user === null) {
            $this->error("No user has the e-mail {$email}.");

            return self::FAILURE;
        }

        $name = mb_trim((string) $this->option('name'));

        if ($this->option('revoke')) {
            $accesses = $user->mcpAccesses()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->get();
            $accesses->each(fn (McpAccess $access) => $revokeAccess($user, $access));
            $this->info("{$accesses->count()} access(es) named {$name} revoked.");

            return self::SUCCESS;
        }

        try {
            $issued = $createAccess($user, [
                'name' => $name,
                'providers' => $registry->providersFor($user)->pluck('slug')->all(),
                'all_conversations' => true,
            ]);
        } catch (AuthorizationException) {
            $this->error('The user does not have the chats module.');

            return self::FAILURE;
        } catch (ValidationException $exception) {
            $this->error(implode(' ', $exception->validator->errors()->all()));

            return self::FAILURE;
        }

        $this->info("Access {$issued->access->name} for {$user->email}, to every channel and conversation. Its token is shown only once:");
        $this->line($issued->plainTextToken);
        $this->newLine();
        $this->line('MCP server: '.url('/mcp').' (header Authorization: Bearer <token>)');

        return self::SUCCESS;
    }
}
