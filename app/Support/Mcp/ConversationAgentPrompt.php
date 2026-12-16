<?php

namespace App\Support\Mcp;

use App\Actions\Chats\SendChatMessage;
use App\Models\ChatConversation;
use App\Services\Chats\ChatCapabilities;

/**
 * The instructions an AI agent needs to message one conversation through
 * Jarvis's MCP server, in the user's language, ready to paste into the
 * agent's prompt: which server and tool, the conversation's id, and how
 * the text is formatted on that channel (ChatCapabilities::$formatting).
 *
 * Slack links go as bare URLs: Jarvis escapes `<` and `>` in what it
 * sends (SlackMessageFormat::outgoing), so `<url|text>` would show as is.
 */
final readonly class ConversationAgentPrompt
{
    public function __construct(
        private ChatConversation $conversation,
        private ChatCapabilities $capabilities,
    ) {}

    public function text(): string
    {
        $lines = [
            __('To send a message on :channel to :name, use the `:tool` tool of the `:server` MCP server with:', [
                'channel' => $this->conversation->provider->name,
                'name' => $this->conversation->displayName(),
                'tool' => 'send-message',
                'server' => McpClientGuide::SERVER_NAME,
            ]),
            '- conversation_ids: ["'.$this->conversation->friendly_id.'"]',
            '- text: '.__('the message, up to :max characters', ['max' => SendChatMessage::MAX_LENGTH]),
            '',
            __('The message goes from my own account, so write it as I would, in the language of the conversation.'),
            '',
            ...$this->formattingLines(),
        ];

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private function formattingLines(): array
    {
        return match ($this->capabilities->formatting) {
            'whatsapp' => [
                __('Formatting on WhatsApp (in the text itself; Markdown like **bold**, # titles or [text](link) shows as typed):'),
                '- '.__('bold: *text*'),
                '- '.__('italic: _text_'),
                '- '.__('strikethrough: ~text~'),
                '- '.__('monospace: ```text```; inline code: `text`'),
                '- '.__('lists: a line starting with "- " or "1. "; quote: a line starting with "> "'),
                '- '.__('links: paste the full address (https://…); WhatsApp shows a preview of the first one'),
                '- '.__('line breaks are kept: use them to separate the parts'),
            ],
            'mrkdwn' => [
                __('Formatting on Slack (in the text itself; Markdown like **bold**, # titles or [text](link) shows as typed):'),
                '- '.__('bold: *text*'),
                '- '.__('italic: _text_'),
                '- '.__('strikethrough: ~text~'),
                '- '.__('code: `text`; code block: ```text```'),
                '- '.__('quote: a line starting with "> "'),
                '- '.__('links: paste the full address (https://…); Slack links it by itself'),
                '- '.__('mention someone: @Name'),
            ],
            default => [
                __('This channel takes plain text: no formatting. Paste links as the full address (https://…).'),
            ],
        };
    }
}
