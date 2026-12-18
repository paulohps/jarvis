---
paths:
  - 'routes/ai.php'
  - 'app/Mcp/**'
  - 'app/Console/Commands/IssueMcpToken.php'
  - 'tests/Feature/Mcp*.php'
  - 'app/Models/McpAccess.php'
  - 'app/Actions/Mcp/**'
  - 'app/Support/Mcp/**'
  - 'app/Http/Middleware/EnsureMcpAccess.php'
  - 'app/Livewire/Profile/AgentAccesses.php'
  - 'resources/views/livewire/profile/agent-accesses.blade.php'
  - 'resources/views/livewire/profile/partials/mcp-client-guide.blade.php'
---

# MCP server

## One server, tools per area
`routes/ai.php` registers `JarvisServer` at `POST /mcp` with `auth:sanctum`, `EnsureMcpAccess` and `throttle:api` (Laravel MCP loads that file itself; do not add it to `bootstrap/app.php`). Tools live in `app/Mcp/Tools/<Area>/` and are listed in `JarvisServer::$tools`. Keep the server's `#[Instructions]` telling the agent how the tools chain (find ids first, then act).

## Tools are thin, like controllers
A tool validates its arguments with `$request->validate()` (messages written for the AI, saying what to send instead), takes the actor from `$request->user()` and calls the same Action as Livewire and the API. Never repeat a business rule in a tool. Look records up by `friendly_id` through the caller's access (`McpAccess::ofUser($user)->conversationsQuery()`), never the user's whole data; never accept numeric ids. Pin each tool's public name with `#[Name('kebab-name')]` (the default is the class name, `send-message-tool`), since prompts and the panel quote it.

## Module gate twice
`shouldRegister()` hides a tool from users without its module (`can('access-module', Module::X)`), and the Action refuses again when called. Turn the Action's refusals (`ModelNotFoundException`, `AuthorizationException`, `ValidationException`, provider exceptions) into readable text; an answer where nothing happened is `Response::error()`. Return `Response::make(Response::text(...))->withStructuredContent([...])` so agents get both prose and data.

## Annotations
Mark read-only tools `#[IsReadOnly]` `#[IsIdempotent]`; tools that reach people or outside services `#[IsOpenWorld]` and `#[IsIdempotent(false)]`.

## Accesses, not bare tokens
Every agent calls with the token of an `McpAccess` (`mcp_accesses`: user, its own Sanctum token `mcp:<name>`, name, `all_conversations`, pivots to `chat_providers` and `chat_conversations`). `EnsureMcpAccess` refuses any other token with 403. What an access reaches is `conversationsQuery()`: the user's conversations on channels both switched on for the user and given to the access, and only its own conversations unless `all_conversations`. A new tool area adds its own scope to the access (a pivot or flag), never reads the user's data unscoped.

`CreateMcpAccess` / `UpdateMcpAccess` (validation in `ValidatesMcpAccess`, chats module required) and `RevokeMcpAccess` (deletes the token; the access cascades; works without the module) are shared by the profile's **AI agents** tab (`Profile\AgentAccesses`) and `php artisan jarvis:mcp-token {email} --name=` (an access to everything; `--revoke` deletes it). The token shows once. Deactivating the user deletes it with every other token, and the access with it.

## Install instructions and the conversation prompt
`send-message` takes files as base64 (`files: [{name, content_base64, mime_type?}]`, up to `MAX_FILES`, `MAX_FILE_BYTES` each), written once to temporary files for every conversation and deleted in `finally`; the type comes from `finfo` when not given. Never fetch a file from a URL an agent gives (it would let an agent make the server request any address).

`McpClientGuide` holds the per-client snippets the AI agents tab shows (Claude Code, Claude Desktop connector, Cursor, VS Code, Codex, Gemini CLI, Windsurf), taken from each client's docs; check them there before changing one. `ConversationAgentPrompt` writes, for one conversation, the prompt an agent needs (server, `send-message`, the id, the channel's formatting from `ChatCapabilities::$formatting`); the inbox shows it from the conversation menu. Slack links go as bare URLs because `SlackMessageFormat::outgoing()` escapes `<` and `>`.

## Tests
`tests/Feature/McpServerTest.php`: call tools as an access, `JarvisServer::actingAs($user->withAccessToken($access->token))->tool(Tool::class, [...])` (`McpAccess::factory()->onProviders([...])->forConversations([...])`) and assert with `assertOk()`, `assertSee()`, `assertHasErrors([...])`; cover the HTTP auth once with a real token on `/mcp`. Fake providers as the chats tests do (`FakeEvolutionApi::install(); FakeSlackApi::alongside();`).
`tests/Feature/McpAccessTest.php` covers the Actions, the AI agents tab, the conversation prompt and the migration's backfill.
