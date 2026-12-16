<?php

use App\Mcp\Servers\JarvisServer;
use Laravel\Mcp\Facades\Mcp;

/*
 * Jarvis's MCP server, for AI agents acting as the user (a scheduled agent,
 * Claude, an IDE): `POST /mcp` with the header `Authorization: Bearer
 * <token>`, a Sanctum token issued by `php artisan jarvis:mcp-token`.
 * Throttled like the API (60 calls a minute per user).
 */
Mcp::web('/mcp', JarvisServer::class)
    ->middleware(['auth:sanctum', 'throttle:api'])
    ->name('mcp');
