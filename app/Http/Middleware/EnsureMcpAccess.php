<?php

namespace App\Http\Middleware;

use App\Models\McpAccess;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets into the MCP server only the token of an agent's access (McpAccess):
 * a token of the apps or the browser, though the user's, is refused, so an
 * agent never gets more than its access gives.
 */
class EnsureMcpAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || McpAccess::ofUser($user) === null) {
            return response()->json(['message' => __('This token is not an agent access. Create one under Profile → AI agents.')], 403);
        }

        return $next($request);
    }
}
