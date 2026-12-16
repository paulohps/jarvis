<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\Chats\ListConversationsTool;
use App\Mcp\Tools\Chats\SendMessageTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * Jarvis for AI agents: each tool acts as the user of the bearer token,
 * the token of an agent's access (McpAccess, checked by EnsureMcpAccess),
 * and reaches only what that access gives, through the same Actions as the
 * screens and the API, so a module or a channel switched off for the user
 * is refused the same way. A tool whose module the user lacks is not
 * listed (`shouldRegister()`).
 *
 * New features plug in as tools under `app/Mcp/Tools/<Area>/`, registered
 * here.
 */
#[Name('Jarvis')]
#[Version('1.0.0')]
#[Instructions(<<<'MARKDOWN'
    Jarvis is the user's personal assistant: their chats (WhatsApp, Slack), reminders, agenda and shopping lists. Every tool acts as the user who owns the access token, and sees only what that access was given (some channels, maybe only some conversations).

    To message people: call `list-conversations` with a name, nickname, contact name or phone number to find the conversation ids, then `send-message` with those ids and the text. Messages go out from the user's own accounts (their WhatsApp number, their Slack), so write them as the user would, in the language of the conversation. Never guess an id; when a search finds more than one plausible person, ask or pick by the details returned, never message all of them.
    MARKDOWN)]
class JarvisServer extends Server
{
    protected array $tools = [
        ListConversationsTool::class,
        SendMessageTool::class,
    ];

    protected array $resources = [
        //
    ];

    protected array $prompts = [
        //
    ];
}
