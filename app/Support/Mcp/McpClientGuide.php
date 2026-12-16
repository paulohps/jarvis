<?php

namespace App\Support\Mcp;

/**
 * How to plug Jarvis's MCP server into the main AI clients, with the
 * server's URL and an access's token filled in (or `<token>` when it is
 * no longer known). Each entry is a command to run, a file to edit or
 * steps in an app, as each client's own docs gave them (checked in
 * December 2026; Cursor's and Windsurf's docs were moving, so their file
 * is the one their app opens).
 */
final readonly class McpClientGuide
{
    public const string SERVER_NAME = 'jarvis';

    public const string TOKEN_PLACEHOLDER = '<token>';

    public const string TOKEN_ENV = 'JARVIS_MCP_TOKEN';

    public function __construct(
        private string $url,
        private ?string $token = null,
    ) {}

    /**
     * @return list<array{key: string, name: string, kind: 'command'|'file'|'steps', where: string|null, snippet: string|null, steps: list<string>, note: string|null}>
     */
    public function clients(): array
    {
        $url = $this->url;
        $token = $this->token ?? self::TOKEN_PLACEHOLDER;
        $name = self::SERVER_NAME;
        $env = self::TOKEN_ENV;
        $json = fn (array $value): string => (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            [
                'key' => 'claude-code',
                'name' => 'Claude Code',
                'kind' => 'command',
                'where' => __('In a terminal'),
                'snippet' => "claude mcp add --transport http --scope user {$name} {$url} --header \"Authorization: Bearer {$token}\"",
                'steps' => [],
                'note' => __('`--scope user` makes it available in every project. Scheduled tasks of the Claude app on your computer use it too.'),
            ],
            [
                'key' => 'claude-desktop',
                'name' => 'Claude Desktop / claude.ai',
                'kind' => 'steps',
                'where' => null,
                'snippet' => null,
                'steps' => [
                    __('Settings → Connectors → “Add custom connector”.'),
                    __('Name: :name. URL: :url', ['name' => 'Jarvis', 'url' => $url]),
                    __('Sign-in method: “API key”. Paste the token and send it as “Authorization: Bearer”.'),
                ],
                'note' => __('The connector is called from Anthropic’s cloud: Jarvis must be reachable on the internet over HTTPS.'),
            ],
            [
                'key' => 'cursor',
                'name' => 'Cursor',
                'kind' => 'file',
                'where' => '~/.cursor/mcp.json',
                'snippet' => $json(['mcpServers' => [$name => ['url' => $url, 'headers' => ['Authorization' => "Bearer {$token}"]]]]),
                'steps' => [],
                'note' => __('Use .cursor/mcp.json in a project to keep it to that project.'),
            ],
            [
                'key' => 'vscode',
                'name' => 'VS Code (Copilot)',
                'kind' => 'file',
                'where' => __('Command “MCP: Open User Configuration”, or .vscode/mcp.json'),
                'snippet' => $json([
                    'inputs' => [['type' => 'promptString', 'id' => 'jarvis-token', 'description' => 'Jarvis MCP token', 'password' => true]],
                    'servers' => [$name => ['type' => 'http', 'url' => $url, 'headers' => ['Authorization' => 'Bearer ${input:jarvis-token}']]],
                ]),
                'steps' => [],
                'note' => __('VS Code asks for the token once and keeps it, so it never sits in the file.'),
            ],
            [
                'key' => 'codex',
                'name' => 'Codex CLI',
                'kind' => 'file',
                'where' => '~/.codex/config.toml',
                'snippet' => "[mcp_servers.{$name}]\nurl = \"{$url}\"\nbearer_token_env_var = \"{$env}\"",
                'steps' => [],
                'note' => __('Codex reads the token from :env: add export :env=":token" to your shell profile.', ['env' => $env, 'token' => $token]),
            ],
            [
                'key' => 'gemini',
                'name' => 'Gemini CLI',
                'kind' => 'command',
                'where' => __('In a terminal'),
                'snippet' => "gemini mcp add -s user --transport http --header \"Authorization: Bearer {$token}\" {$name} {$url}",
                'steps' => [],
                'note' => __('It is saved in ~/.gemini/settings.json (httpUrl and headers).'),
            ],
            [
                'key' => 'windsurf',
                'name' => 'Windsurf',
                'kind' => 'file',
                'where' => __('Cascade → MCP → open the config file'),
                'snippet' => $json(['mcpServers' => [$name => ['serverUrl' => $url, 'headers' => ['Authorization' => "Bearer {$token}"]]]]),
                'steps' => [],
                'note' => null,
            ],
            [
                'key' => 'other',
                'name' => __('Other clients'),
                'kind' => 'steps',
                'where' => null,
                'snippet' => null,
                'steps' => [
                    __('Transport: Streamable HTTP. URL: :url', ['url' => $url]),
                    __('Header: Authorization: Bearer :token', ['token' => $token]),
                ],
                'note' => __('Clients that only connect with OAuth are not supported yet.'),
            ],
        ];
    }
}
