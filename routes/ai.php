<?php

use App\Http\Middleware\EnsureMcpAccess;
use App\Mcp\Servers\JarvisServer;
use Laravel\Mcp\Facades\Mcp;

/*
 * Jarvis's MCP server, for AI agents acting as the user (a scheduled agent,
 * Claude, an IDE): `POST /mcp` with the header `Authorization: Bearer
 * <token>`, the token of an agent's access (McpAccess), created under
 * Profile → AI agents or by `php artisan jarvis:mcp-token`. Throttled like
 * the API (60 calls a minute per user).
 */
Mcp::web('/mcp', JarvisServer::class)
    ->middleware(['auth:sanctum', EnsureMcpAccess::class, 'throttle:api'])
    ->name('mcp');
