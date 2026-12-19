{{--
    The dialog of one scheduled message (ScheduledMessageEditor): its next
    sendings and whether it is paused; for a repeating one, its next
    sendings skipped, a pause (for a while, until a date or until resumed)
    or resuming it; its text or the AI's prompt and when it goes, changed;
    and cancelling it.
--}}
@php
    $scheduledMessage = $this->scheduled;
    $timezone = auth()->user()->timezone;
@endphp
<div>
    <x-modal wire="show" :title="__('Scheduled message')">
        @if ($scheduledMessage === null)
            <p class="text-sm text-secondary-label" data-chat-scheduled-gone>{{ __('This message was already sent or cancelled.') }}</p>
        @else
            <div class="flex flex-col gap-5" data-chat-scheduled-editor="{{ $scheduledMessage->friendly_id }}">
                <div class="flex items-center gap-2 text-sm text-secondary-label">
                    <x-chats.provider-icon :provider="$scheduledMessage->conversation->provider->slug" :title="$scheduledMessage->conversation->provider->name" class="size-4 shrink-0" />
                    <a href="{{ route('chats.chat', ['conversation' => $scheduledMessage->conversation->friendly_id]) }}" wire:navigate class="min-w-0 flex-1 truncate text-tint hover:underline">{{ $scheduledMessage->conversation->displayName() }}</a>
                    @if ($scheduledMessage->repeats())
                        <span class="inline-flex shrink-0 items-center gap-1"><x-icon name="arrow-path" class="size-3.5" aria-hidden="true" />{{ __('Repeats') }}</span>
                    @endif
                </div>

                @if (filled($notice))
                    <p role="status" class="rounded-control bg-success/10 px-3 py-2 text-sm text-success" data-chat-scheduled-editor-notice>{{ $notice }}</p>
                @endif

                @error('scheduled')
                    <p role="alert" class="rounded-control bg-danger/10 px-3 py-2 text-sm text-danger" data-chat-scheduled-editor-error>{{ $message }}</p>
                @enderror

                {{-- When it goes, and the pause. --}}
                <section class="flex flex-col gap-2">
                    @if ($scheduledMessage->isPausedUntilResumed())
                        <div class="flex items-center gap-3 rounded-control bg-warning/10 px-3 py-2 text-sm text-label" data-chat-scheduled-paused>
                            <x-icon name="pause" class="size-5 shrink-0 text-warning" aria-hidden="true" />
                            <span class="flex-1">{{ __('Paused until you resume it.') }}</span>
                            <x-button :text="__('Resume')" icon="play" sm wire:click="resume" loading="resume" data-chat-scheduled-resume />
                        </div>
                    @elseif ($scheduledMessage->isPausedForAWhile())
                        <div class="flex items-center gap-3 rounded-control bg-warning/10 px-3 py-2 text-sm text-label" data-chat-scheduled-paused>
                            <x-icon name="pause" class="size-5 shrink-0 text-warning" aria-hidden="true" />
                            <span class="flex-1">{{ __('Paused until :date.', ['date' => $scheduledMessage->paused_until->setTimezone($timezone)->isoFormat('lll')]) }}</span>
                            <x-button :text="__('Resume now')" icon="play" sm flat wire:click="resume" loading="resume" data-chat-scheduled-resume />
                        </div>
                    @endif

                    @if ($this->upcoming !== [])
                        <p class="text-sm font-medium text-label">{{ __('Next sendings') }}</p>
                        <ol class="flex flex-col gap-1 text-sm text-secondary-label" data-chat-scheduled-upcoming>
                            @foreach ($this->upcoming as $sending)
                                <li class="flex items-center gap-2">
                                    <x-icon name="clock" class="size-4 shrink-0" aria-hidden="true" />{{ $sending->setTimezone($timezone)->isoFormat('ddd, lll') }}
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </section>

                @if ($scheduledMessage->repeats())
                    <section class="flex flex-col gap-3 rounded-card bg-fill p-3">
                        @unless ($scheduledMessage->isPausedUntilResumed())
                            <form wire:submit="skip" class="flex items-end gap-2" data-chat-scheduled-skip-form>
                                <div class="min-w-0 flex-1">
                                    <x-input type="number" min="1" max="{{ \App\Actions\Chats\SkipChatScheduledSendings::MAX }}" :label="__('Cancel the next sendings')"
                                             wire:model="skipCount" data-chat-scheduled-skip-count />
                                </div>
                                <x-button type="submit" :text="__('Cancel them')" color="secondary" loading="skip" data-chat-scheduled-skip />
                            </form>
                            @error('skip_count') <p class="-mt-2 text-sm text-danger">{{ $message }}</p> @enderror
                        @endunless

                        <form wire:submit="pause" class="flex flex-col gap-2" data-chat-scheduled-pause-form>
                            <div class="flex items-end gap-2">
                                <div class="min-w-0 flex-1">
                                    <x-select.native :label="__('Pause')" wire:model.live="pauseFor" data-chat-scheduled-pause-for>
                                        <option value="1d">{{ __('For 1 day') }}</option>
                                        <option value="3d">{{ __('For 3 days') }}</option>
                                        <option value="1w">{{ __('For 1 week') }}</option>
                                        <option value="2w">{{ __('For 2 weeks') }}</option>
                                        <option value="1m">{{ __('For 1 month') }}</option>
                                        <option value="until">{{ __('Until a date') }}</option>
                                        <option value="resume">{{ __('Until I resume it') }}</option>
                                    </x-select.native>
                                </div>
                                <x-button type="submit" :text="__('Pause')" icon="pause" color="secondary" loading="pause" data-chat-scheduled-pause />
                            </div>
                            @if ($pauseFor === 'until')
                                <x-input type="datetime-local" :label="__('Paused until')" wire:model="pauseUntil" data-chat-scheduled-pause-until />
                            @endif
                            @error('pause_until') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                        </form>
                    </section>
                @endif

                {{-- What it says and when it goes. --}}
                <form wire:submit="save" class="flex flex-col gap-5" novalidate data-chat-scheduled-edit-form>
                    @if ($scheduledMessage->sendsPoll())
                        <div class="rounded-card bg-fill p-3 text-sm text-label" data-chat-scheduled-edit-poll>
                            <p class="font-medium">📊 {{ $scheduledMessage->body }}</p>
                            <ul class="mt-1 list-inside list-disc text-secondary-label">
                                @foreach ($scheduledMessage->poll['options'] ?? [] as $option)
                                    <li>{{ $option }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @elseif ($scheduledMessage->sendsFiles())
                        <ul class="flex flex-wrap gap-2 text-sm" data-chat-scheduled-edit-files>
                            @foreach ($scheduledMessage->files as $file)
                                <li class="flex max-w-full items-center gap-1 rounded-control bg-fill px-2 py-1 text-label">
                                    <x-icon name="paper-clip" class="size-4 shrink-0" aria-hidden="true" />
                                    <span class="truncate">{{ $file['name'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <x-toggle wire:model.live="withAi" :label="__('Written by the AI when it goes out')" data-chat-scheduled-edit-ai />
                    @endif

                    @if ($scheduledMessage->sendsPoll())
                    @elseif ($withAi)
                        <x-textarea wire:model="prompt" :label="__('What the AI should write')" rows="4" maxlength="{{ \App\Models\ChatScheduledMessage::MAX_AI_PROMPT_LENGTH }}"
                                    :hint="__('At each sending the AI writes a new message in your style, reading the latest messages of the conversation.')"
                                    data-chat-scheduled-edit-prompt />
                    @else
                        <x-textarea :label="$scheduledMessage->sendsFiles() ? __('Caption (optional)') : __('Message')" wire:model="body" rows="4" maxlength="{{ \App\Models\ChatScheduledMessage::MAX_BODY_LENGTH }}" data-chat-scheduled-edit-body />
                    @endif

                    <x-ui.recurrence-picker :form="$recurrence" />

                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <x-ui.confirm-dialog :title="__('Cancel this scheduled message?')"
                                             :description="$scheduledMessage->repeats() ? __('It stops repeating; what was sent stays in the history.') : __('It is not sent.')"
                                             :confirm-label="__('Cancel message')"
                                             wire:click="cancel">
                            <x-slot:trigger>
                                <x-button type="button" :text="__('Cancel message')" icon="x-mark" flat color="red" data-chat-scheduled-cancel-message />
                            </x-slot:trigger>
                        </x-ui.confirm-dialog>
                        <div class="flex gap-2">
                            <x-button type="button" :text="__('Close')" flat color="secondary" x-on:click="show = false" />
                            <x-button type="submit" :text="__('Save')" icon="check" loading="save" data-chat-scheduled-save />
                        </div>
                    </div>
                </form>
            </div>
        @endif
    </x-modal>
</div>
