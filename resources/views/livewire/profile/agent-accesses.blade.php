{{--
    The profile's "AI agents" tab: the MCP server's address, the accesses
    given to AI agents (what each reaches, last use, edit, revoke), a new
    access's token shown once, how to connect each client, and the sheet
    to create or change an access.
--}}
@php
    $mcpUrl = url('/mcp');
@endphp

<div class="flex flex-col gap-6" data-agent-accesses>
    <x-ui.inset-grouped-list :header="__('MCP server')"
                             :footer="__('AI agents (Claude, Cursor, Codex…) connect here as you, with the token of one of the accesses below, and reach only what that access gives.')">
        <x-ui.list-row icon="server-stack" :title="$mcpUrl" data-mcp-url>
            <x-slot:trailing>
                <span x-data="{ copied: false }">
                    <x-button :text="__('Copy')" icon="clipboard-document" sm flat
                              x-on:click="navigator.clipboard.writeText(@js($mcpUrl)); copied = true; setTimeout(() => copied = false, 1500)" />
                    <span x-show="copied" x-cloak class="text-xs text-success">{{ __('Copied') }}</span>
                </span>
            </x-slot:trailing>
        </x-ui.list-row>
    </x-ui.inset-grouped-list>

    @if ($issuedToken !== null)
        <section class="flex flex-col gap-3 rounded-card bg-success/10 p-4 text-sm" role="status" data-mcp-issued>
            <p class="font-semibold text-label">{{ __('“:name” is ready. Copy its token now: it is not shown again.', ['name' => $issuedName]) }}</p>
            <div class="flex items-center gap-2 rounded-control bg-secondary-grouped-background px-3 py-2" x-data="{ copied: false }">
                <code class="min-w-0 flex-1 truncate font-mono text-xs text-label" data-mcp-token>{{ $issuedToken }}</code>
                <x-button :text="__('Copy')" icon="clipboard-document" sm flat
                          x-on:click="navigator.clipboard.writeText(@js($issuedToken)); copied = true; setTimeout(() => copied = false, 1500)" />
                <span x-show="copied" x-cloak class="text-xs text-success">{{ __('Copied') }}</span>
            </div>
            @php $installClients = $this->guide()->clients(); @endphp
            <div class="flex flex-col gap-2 rounded-control bg-secondary-grouped-background p-3" x-data="{ client: @js($installClients[0]['key']) }" data-mcp-install>
                <label for="mcp-install-client" class="text-sm font-semibold text-label">{{ __('Install on') }}</label>
                <select id="mcp-install-client" x-model="client" class="rounded-control border-separator bg-fill text-sm text-label focus:border-tint focus:ring-tint" data-mcp-install-client>
                    @foreach ($installClients as $installClient)
                        <option value="{{ $installClient['key'] }}">{{ $installClient['name'] }}</option>
                    @endforeach
                </select>
                @foreach ($installClients as $installClient)
                    <div class="flex flex-col gap-2 text-sm" x-show="client === @js($installClient['key'])" @if (! $loop->first) x-cloak @endif data-mcp-install-for="{{ $installClient['key'] }}">
                        @include('livewire.profile.partials.mcp-client-instructions', ['client' => $installClient])
                    </div>
                @endforeach
            </div>
            <p class="text-secondary-label">{{ __('Lost it? Revoke this access and create another.') }}</p>
            <div class="flex justify-end">
                <x-button :text="__('Done, I saved it')" icon="check" sm wire:click="forgetToken" data-mcp-issued-done />
            </div>
        </section>
    @endif

    @if ($this->accesses->isEmpty())
        <x-ui.empty-state icon="cpu-chip"
                          :title="__('No agent has access')"
                          :description="__('Create an access for each agent, with only the channels and conversations it needs.')" />
    @else
        <x-ui.inset-grouped-list :header="__('Accesses')"
                                 :footer="__('Revoking an access cuts its agent off at its next call.')"
                                 data-mcp-accesses>
            @foreach ($this->accesses as $access)
                <x-ui.list-row wire:key="mcp-access-{{ $access->friendly_id }}" icon="cpu-chip" :title="$access->name" data-mcp-access="{{ $access->friendly_id }}">
                    <p class="truncate text-[0.8125rem] text-secondary-label">
                        {{ $access->providers->pluck('name')->join(', ') }} ·
                        @if ($access->all_conversations)
                            {{ __('Every conversation') }}
                        @else
                            {{ $access->conversations->map(fn ($conversation) => $conversation->displayName())->join(', ') }}
                        @endif
                    </p>
                    <p class="truncate text-[0.8125rem] text-secondary-label">
                        @if ($access->token->last_used_at !== null)
                            {{ __('Last used') }} <x-ui.localized-date :value="$access->token->last_used_at" />
                        @else
                            {{ __('Never used') }}
                        @endif
                    </p>

                    <x-slot:trailing>
                        <div class="flex items-center gap-1">
                            <x-button :text="__('Edit')" icon="pencil" sm flat wire:click="edit('{{ $access->friendly_id }}')" data-mcp-access-edit="{{ $access->friendly_id }}" />
                            <x-ui.confirm-dialog :title="__('Revoke “:name”?', ['name' => $access->name])"
                                                 :description="__('Its agent can no longer reach Jarvis.')"
                                                 :confirm-label="__('Revoke')"
                                                 danger
                                                 wire:click="revoke('{{ $access->friendly_id }}')">
                                <x-slot:trigger>
                                    <x-button :text="__('Revoke')" icon="no-symbol" sm flat color="red" data-mcp-access-revoke="{{ $access->friendly_id }}" />
                                </x-slot:trigger>
                            </x-ui.confirm-dialog>
                        </div>
                    </x-slot:trailing>
                </x-ui.list-row>
            @endforeach
        </x-ui.inset-grouped-list>
    @endif

    <div class="flex justify-end">
        @if ($this->canCreate())
            <x-button :text="__('New access')" icon="plus" wire:click="create" data-mcp-access-new />
        @else
            <p class="text-sm text-secondary-label" data-mcp-unavailable>{{ __('Agents reach your chats today: ask the admin for the chats module and a channel.') }}</p>
        @endif
    </div>

    <section class="flex flex-col gap-1.5" data-mcp-connect>
        <h2 class="px-4 text-[0.8125rem] font-normal text-secondary-label uppercase">{{ __('Connect an agent') }}</h2>
        <p class="px-4 text-[0.8125rem] text-pretty text-secondary-label">
            {{ $issuedToken !== null ? __('With the token of “:name”.', ['name' => $issuedName]) : __('Replace <token> with the token of the access, shown when it was created.') }}
        </p>
        @include('livewire.profile.partials.mcp-client-guide', ['clients' => $this->guide()->clients()])
    </section>

    <x-modal wire="showForm" :title="$editingId === null ? __('New access') : __('Edit access')">
        <form wire:submit="save" class="flex flex-col gap-5" novalidate data-mcp-access-form>
            <x-input :label="__('Name')" id="mcp-access-name" wire:model="accessName" maxlength="{{ \App\Models\McpAccess::MAX_NAME_LENGTH }}"
                     :hint="__('What the agent does, e.g. “Flight alerts”.')" data-mcp-access-name />

            <fieldset class="flex flex-col gap-2" data-mcp-access-providers>
                <legend class="mb-1 text-sm font-medium text-label">{{ __('Channels') }}</legend>
                @foreach ($this->availableProviders as $provider)
                    <label class="flex items-center gap-2 text-sm text-label" wire:key="mcp-provider-{{ $provider->slug }}">
                        <input type="checkbox" wire:model.live="providers" value="{{ $provider->slug }}" class="size-4 rounded border-separator text-tint focus:ring-tint"
                               data-mcp-access-provider="{{ $provider->slug }}" />
                        <x-chats.provider-icon :provider="$provider->slug" class="size-4" />{{ $provider->name }}
                    </label>
                @endforeach
                @error('providers')<p role="alert" class="text-sm text-danger">{{ $message }}</p>@enderror
                @error('providers.*')<p role="alert" class="text-sm text-danger">{{ $message }}</p>@enderror
            </fieldset>

            <x-toggle wire:model.live="allConversations" :label="__('Every conversation of these channels')" data-mcp-access-all />

            @unless ($allConversations)
                <div class="flex flex-col gap-2" data-mcp-access-conversations>
                    <p class="text-sm font-medium text-label">{{ __('Only these conversations') }}</p>

                    @if ($this->pickedConversations->isNotEmpty())
                        <ul class="flex flex-wrap gap-1.5">
                            @foreach ($this->pickedConversations as $picked)
                                <li wire:key="mcp-picked-{{ $picked->friendly_id }}">
                                    <button type="button" wire:click="unpick('{{ $picked->friendly_id }}')"
                                            class="inline-flex items-center gap-1 rounded-full bg-tint-fill px-2.5 py-1 text-xs font-medium text-on-tint focus:outline-none focus-visible:ring-2 focus-visible:ring-tint"
                                            aria-label="{{ __('Remove :name', ['name' => $picked->displayName()]) }}" data-mcp-picked="{{ $picked->friendly_id }}">
                                        <x-chats.provider-icon :provider="$picked->provider->slug" class="size-3" />{{ $picked->displayName() }}
                                        <x-icon name="x-mark" class="size-3.5" aria-hidden="true" />
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    <x-ui.search-field name="mcp-conversation-search" :placeholder="__('Search by name')" wire:model.live.debounce.300ms="conversationSearch" data-mcp-conversation-search />

                    <ul class="flex max-h-56 flex-col overflow-y-auto rounded-control bg-fill" data-mcp-conversation-options>
                        @forelse ($this->conversationOptions as $option)
                            <li wire:key="mcp-option-{{ $option->friendly_id }}">
                                <button type="button" wire:click="pick('{{ $option->friendly_id }}')"
                                        class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-label hover:bg-fill-pressed focus:outline-none focus-visible:bg-fill-pressed"
                                        data-mcp-option="{{ $option->friendly_id }}">
                                    <x-chats.provider-icon :provider="$option->provider->slug" class="size-4" />
                                    <span class="min-w-0 flex-1 truncate">{{ $option->displayName() }}</span>
                                    <x-icon name="plus" class="size-4 text-secondary-label" aria-hidden="true" />
                                </button>
                            </li>
                        @empty
                            <li class="px-3 py-2 text-sm text-secondary-label">{{ __('No conversation found.') }}</li>
                        @endforelse
                    </ul>
                    @error('conversations')<p role="alert" class="text-sm text-danger">{{ $message }}</p>@enderror
                </div>
            @endunless

            <div class="flex justify-end gap-2">
                <x-button type="button" :text="__('Cancel')" flat color="secondary" x-on:click="show = false" />
                <x-button type="submit" :text="$editingId === null ? __('Create and show the token') : __('Save')" icon="check" loading="save" data-mcp-access-save />
            </div>
        </form>
    </x-modal>
</div>
