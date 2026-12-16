{{--
    How to plug the MCP server into each AI client, one disclosure per
    client: a command, a file or steps, with a copy button.

    Expects: $clients (McpClientGuide::clients()).
--}}
<div class="flex flex-col gap-2" data-mcp-guide>
    @foreach ($clients as $client)
        <details wire:key="mcp-client-{{ $client['key'] }}" class="group rounded-card bg-secondary-grouped-background shadow-soft" data-mcp-client="{{ $client['key'] }}">
            <summary class="flex cursor-pointer list-none items-center gap-3 px-4 py-3 text-[0.9375rem] text-label focus:outline-none focus-visible:ring-2 focus-visible:ring-tint">
                <x-icon :name="match ($client['kind']) { 'command' => 'command-line', 'file' => 'document-text', default => 'list-bullet' }" class="size-5 text-secondary-label" aria-hidden="true" />
                <span class="flex-1 font-medium">{{ $client['name'] }}</span>
                <x-icon name="chevron-down" class="size-4 text-secondary-label transition-transform group-open:rotate-180" aria-hidden="true" />
            </summary>

            <div class="flex flex-col gap-2 border-t border-separator px-4 py-3 text-sm">
                @if (filled($client['where']))
                    <p class="text-secondary-label">{{ $client['where'] }}</p>
                @endif

                @if ($client['snippet'] !== null)
                    <div class="relative" x-data="{ copied: false }">
                        <pre class="overflow-x-auto rounded-control bg-fill p-3 pr-12 font-mono text-xs leading-relaxed whitespace-pre text-label" data-mcp-snippet>{{ $client['snippet'] }}</pre>
                        <button type="button" class="absolute top-2 right-2 grid size-8 place-items-center rounded-full bg-secondary-grouped-background text-secondary-label shadow-soft hover:text-label focus:outline-none focus-visible:ring-2 focus-visible:ring-tint"
                                x-on:click="navigator.clipboard.writeText(@js($client['snippet'])); copied = true; setTimeout(() => copied = false, 1500)"
                                x-tooltip="{{ __('Copy') }}" aria-label="{{ __('Copy') }}">
                            <x-icon name="clipboard-document" class="size-4" x-show="! copied" aria-hidden="true" />
                            <x-icon name="check" class="size-4 text-success" x-show="copied" x-cloak aria-hidden="true" />
                        </button>
                    </div>
                @endif

                @if ($client['steps'] !== [])
                    <ol class="list-decimal space-y-1 pl-5 text-label">
                        @foreach ($client['steps'] as $step)
                            <li class="break-words">{{ $step }}</li>
                        @endforeach
                    </ol>
                @endif

                @if (filled($client['note']))
                    <p class="text-[0.8125rem] text-pretty text-secondary-label">{{ $client['note'] }}</p>
                @endif
            </div>
        </details>
    @endforeach
</div>
