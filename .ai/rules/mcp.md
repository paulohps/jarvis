---
paths:
  - 'routes/ai.php'
  - 'app/Mcp/**'
  - 'app/Console/Commands/IssueMcpToken.php'
  - 'tests/Feature/Mcp*.php'
---

# MCP server

## One server, tools per area
`routes/ai.php` registers `JarvisServer` at `POST /mcp` with `auth:sanctum` and `throttle:api` (Laravel MCP loads that file itself; do not add it to `bootstrap/app.php`). Tools live in `app/Mcp/Tools/<Area>/` and are listed in `JarvisServer::$tools`. Keep the server's `#[Instructions]` telling the agent how the tools chain (find ids first, then act).

## Tools are thin, like controllers
A tool validates its arguments with `$request->validate()` (messages written for the AI, saying what to send instead), takes the actor from `$request->user()` and calls the same Action as Livewire and the API. Never repeat a business rule in a tool. Look records up by `friendly_id` scoped to the user (`FindsChatConversations`); never accept numeric ids.

## Module gate twice
`shouldRegister()` hides a tool from users without its module (`can('access-module', Module::X)`), and the Action refuses again when called. Turn the Action's refusals (`ModelNotFoundException`, `AuthorizationException`, `ValidationException`, provider exceptions) into readable text; an answer where nothing happened is `Response::error()`. Return `Response::make(Response::text(...))->withStructuredContent([...])` so agents get both prose and data.

## Annotations
Mark read-only tools `#[IsReadOnly]` `#[IsIdempotent]`; tools that reach people or outside services `#[IsOpenWorld]` and `#[IsIdempotent(false)]`.

## Tokens
`php artisan jarvis:mcp-token {email} --name=` issues a Sanctum token named `mcp:<name>` (no Device row, so it is not listed on the profile's devices); `--revoke` deletes it. Deactivating the user deletes it with every other token.

## Tests
`tests/Feature/McpServerTest.php`: call tools with `JarvisServer::actingAs($user)->tool(Tool::class, [...])` and assert with `assertOk()`, `assertSee()`, `assertHasErrors([...])`; cover the HTTP auth once with a real token on `/mcp`. Fake providers as the chats tests do (`FakeEvolutionApi::install(); FakeSlackApi::alongside();`).
