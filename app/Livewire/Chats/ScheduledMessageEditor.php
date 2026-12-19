<?php

namespace App\Livewire\Chats;

use App\Actions\Chats\CancelChatScheduledMessage;
use App\Actions\Chats\PauseChatScheduledMessage;
use App\Actions\Chats\ResumeChatScheduledMessage;
use App\Actions\Chats\SkipChatScheduledSendings;
use App\Actions\Chats\UpdateChatScheduledMessage;
use App\Exceptions\AiProviderNotConfigured;
use App\Livewire\Forms\RecurrencePicker;
use App\Models\ChatScheduledMessage;
use App\Models\RecurrenceFrequency;
use App\Models\User;
use App\Services\Recurrences\RecurrenceCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The dialog of one scheduled message of the chat screen, opened with
 * `chat-scheduled-edit` (`scheduledId`) from the scheduled messages screen
 * or from the conversation: its next sendings, its text or the AI's prompt
 * (a poll's stays as it is) and when it goes, changed (UpdateChatScheduledMessage); a repeating one
 * paused for a while, until a date or until resumed, resumed, or its next
 * sendings skipped; any cancelled. What changes is announced with
 * `chat-scheduled-changed`, for the screen under it to reload.
 *
 * @property-read ChatScheduledMessage|null $scheduled
 * @property-read list<CarbonImmutable> $upcoming
 */
class ScheduledMessageEditor extends Component
{
    public const int UPCOMING_SHOWN = 5;

    /**
     * The pauses offered, by how long they last (`until` takes a date,
     * `resume` lasts until resumed).
     *
     * @var array<string, string>
     */
    public const array PAUSES = [
        '1d' => '+1 day',
        '3d' => '+3 days',
        '1w' => '+1 week',
        '2w' => '+2 weeks',
        '1m' => '+1 month',
    ];

    public bool $show = false;

    #[Locked]
    public ?string $scheduledId = null;

    public bool $withAi = false;

    public string $body = '';

    public string $prompt = '';

    public RecurrencePicker $recurrence;

    public int|string $skipCount = 1;

    /** A key of PAUSES, `until` or `resume`. */
    public string $pauseFor = '1w';

    /** The end of a pause `until` a date (`Y-m-d\TH:i`, the user's time). */
    public string $pauseUntil = '';

    public ?string $notice = null;

    #[On('chat-scheduled-edit')]
    public function open(string $scheduledId): void
    {
        $this->resetValidation();
        $this->reset('notice', 'skipCount', 'pauseFor', 'pauseUntil');
        $this->scheduledId = $scheduledId;
        unset($this->scheduled, $this->upcoming);

        $scheduled = $this->scheduled;

        if ($scheduled === null) {
            return;
        }

        $this->withAi = $scheduled->writesWithAi();
        $this->body = (string) $scheduled->body;
        $this->prompt = (string) $scheduled->ai_prompt;
        $this->recurrence->load($this->user()->timezone, $scheduled->recurrence);

        if ($scheduled->recurrence === null) {
            $this->recurrence->frequency = RecurrenceFrequency::ONCE;
            $this->recurrence->starts_at = $scheduled->send_at?->setTimezone($this->recurrence->timezone)->format(RecurrencePicker::INPUT_DATETIME_FORMAT) ?? '';
        }

        $this->show = true;
    }

    /**
     * The message, while still the user's and pending.
     */
    #[Computed]
    public function scheduled(): ?ChatScheduledMessage
    {
        if ($this->scheduledId === null) {
            return null;
        }

        $scheduled = ChatScheduledMessage::query()
            ->where('user_id', $this->user()->id)
            ->byFriendlyId($this->scheduledId)
            ->with(['conversation.provider', 'recurrence.frequency', 'recurrence.weekdays', 'user'])
            ->first();

        return $scheduled?->isPending() ? $scheduled : null;
    }

    /**
     * Its next sendings, the first one included; none while paused until
     * resumed.
     *
     * @return list<CarbonImmutable>
     */
    #[Computed]
    public function upcoming(): array
    {
        $scheduled = $this->scheduled;
        $next = $scheduled?->nextSendAt();

        if ($next === null) {
            return [];
        }

        $first = CarbonImmutable::instance($next);

        if ($scheduled->recurrence === null || ! $scheduled->repeats()) {
            return [$first];
        }

        return [$first, ...app(RecurrenceCalculator::class)->nextRuns($scheduled->recurrence, $first, self::UPCOMING_SHOWN - 1)];
    }

    /**
     * A repeating message starts at once: the date the single sending had
     * would skip the runs before it.
     */
    public function updatedRecurrence(mixed $value, string $key): void
    {
        if ($key === 'frequency' && $value !== RecurrenceFrequency::ONCE) {
            $this->recurrence->starts_at = '';
        }
    }

    public function save(UpdateChatScheduledMessage $update): void
    {
        $scheduled = $this->scheduled;

        if ($scheduled === null) {
            return;
        }

        $this->resetValidation();

        if (! $scheduled->sendsPoll()) {
            $this->validate(
                [$this->withAi ? 'prompt' : 'body' => [$scheduled->sendsFiles() && ! $this->withAi ? 'nullable' : 'required', 'string']],
                attributes: ['prompt' => __('prompt'), 'body' => __('message')],
            );
        }

        try {
            $update($this->user(), $scheduled, [
                'body' => $this->withAi ? null : $this->body,
                'ai_prompt' => $this->withAi ? $this->prompt : null,
                'recurrence' => $this->recurrence->data(),
            ]);
        } catch (AiProviderNotConfigured) {
            $this->addError('prompt', __('No AI provider is set up. Ask the administrator.'));

            return;
        } catch (ValidationException $exception) {
            $errors = [];

            foreach ($exception->errors() as $field => $messages) {
                $errors[match (true) {
                    str_starts_with($field, 'recurrence.') => $field,
                    $field === 'ai_prompt' => 'prompt',
                    $field === 'body' => $this->withAi ? 'prompt' : 'body',
                    default => 'scheduled',
                }] = $messages;
            }

            throw ValidationException::withMessages($errors);
        }

        $this->changed(__('Scheduled message saved.'));
    }

    public function skip(SkipChatScheduledSendings $skip): void
    {
        $this->resetValidation();
        $count = filter_var($this->skipCount, FILTER_VALIDATE_INT);

        $this->run(fn (ChatScheduledMessage $scheduled) => $skip($this->user(), $scheduled, $count === false ? 0 : $count), trans_choice('{1} The next sending was cancelled.|[2,*] The next :count sendings were cancelled.', (int) $count, ['count' => (int) $count]));
    }

    public function pause(PauseChatScheduledMessage $pause): void
    {
        $this->resetValidation();
        $until = match (true) {
            $this->pauseFor === 'resume' => null,
            $this->pauseFor === 'until' => blank($this->pauseUntil) ? false : CarbonImmutable::parse($this->pauseUntil, $this->user()->timezone)->utc(),
            isset(self::PAUSES[$this->pauseFor]) => now()->toImmutable()->modify(self::PAUSES[$this->pauseFor]),
            default => false,
        };

        if ($until === false) {
            $this->addError('pause_until', __('validation.required', ['attribute' => __('date and time')]));

            return;
        }

        $this->run(fn (ChatScheduledMessage $scheduled) => $pause($this->user(), $scheduled, $until), $until === null
            ? __('Paused until you resume it.')
            : __('Paused until :date.', ['date' => $until->setTimezone($this->user()->timezone)->isoFormat('lll')]));
    }

    public function resume(ResumeChatScheduledMessage $resume): void
    {
        $this->resetValidation();
        $this->run(fn (ChatScheduledMessage $scheduled) => $resume($this->user(), $scheduled), __('Resumed.'));
    }

    public function cancel(CancelChatScheduledMessage $cancel): void
    {
        $this->resetValidation();

        if ($this->run(fn (ChatScheduledMessage $scheduled) => $cancel($this->user(), $scheduled), __('Scheduled message cancelled.'))) {
            $this->show = false;
        }
    }

    public function render(): View
    {
        return view('livewire.chats.scheduled-message-editor');
    }

    /**
     * Runs the change on the message, its errors shown in the dialog.
     *
     * @param  callable(ChatScheduledMessage): mixed  $change
     */
    private function run(callable $change, string $notice): bool
    {
        $scheduled = $this->scheduled;

        if ($scheduled === null) {
            return false;
        }

        try {
            $change($scheduled);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError($field, (string) ($messages[0] ?? ''));
            }

            return false;
        } catch (AuthorizationException $exception) {
            $this->addError('scheduled', $exception->getMessage());

            return false;
        }

        $this->changed($notice);

        return true;
    }

    private function changed(string $notice): void
    {
        $this->notice = $notice;
        unset($this->scheduled, $this->upcoming);
        $this->dispatch('chat-scheduled-changed');
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
