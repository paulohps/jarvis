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
                @include('livewire.profile.partials.mcp-client-instructions', ['client' => $client])
            </div>
        </details>
    @endforeach
</div>
