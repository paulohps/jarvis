<?php

namespace App\Actions\Mcp;

use App\Models\McpAccess;

/**
 * A new agent's access and its token in plain text, which is shown once
 * and never stored (Sanctum keeps only its hash).
 */
final readonly class IssuedMcpAccess
{
    public function __construct(
        public McpAccess $access,
        public string $plainTextToken,
    ) {}
}
