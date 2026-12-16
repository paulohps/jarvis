<?php

namespace App\Console\Commands;

use App\Actions\Auth\IssueDeviceToken;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Gives an AI agent access to Jarvis's MCP server (`routes/ai.php`) as a
 * user: a Sanctum token named `mcp:<name>`, printed once, to send as
 * `Authorization: Bearer <token>` to `/mcp`. With `--revoke`, deletes the
 * user's MCP tokens of that name instead. Deactivating the user deletes
 * them too, like every token of theirs.
 */
#[Signature('jarvis:mcp-token {email : The e-mail of the user the agent acts as} {--name=agent : What the token is for, e.g. "flight-alerts"} {--revoke : Delete the user\'s MCP tokens of that name instead}')]
#[Description('Issue (or revoke) a token for an AI agent to use Jarvis\'s MCP server as a user')]
class IssueMcpToken extends Command
{
    public const string TOKEN_PREFIX = 'mcp:';

    public function handle(IssueDeviceToken $issueToken): int
    {
        $email = Str::lower(mb_trim((string) $this->argument('email')));
        $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();

        if ($user === null) {
            $this->error("No user has the e-mail {$email}.");

            return self::FAILURE;
        }

        $tokenName = self::TOKEN_PREFIX.Str::limit(mb_trim((string) $this->option('name')), 200, '');

        if ($this->option('revoke')) {
            $revoked = $user->tokens()->where('name', $tokenName)->delete();
            $this->info("{$revoked} token(s) named {$tokenName} revoked.");

            return self::SUCCESS;
        }

        $token = $issueToken($user, $tokenName);

        $this->info("Token {$tokenName} for {$user->email}. It is shown only once:");
        $this->line($token->plainTextToken);
        $this->newLine();
        $this->line('MCP server: '.url('/mcp').' (header Authorization: Bearer <token>)');

        return self::SUCCESS;
    }
}
