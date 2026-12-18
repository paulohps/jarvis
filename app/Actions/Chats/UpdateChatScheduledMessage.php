<?php

namespace App\Actions\Chats;

use App\Actions\Recurrences\SaveRecurrence;
use App\Exceptions\AiProviderNotConfigured;
use App\Models\ChatScheduledMessage;
use App\Models\User;
use App\Services\Recurrences\RecurrenceCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes a pending scheduled message: its text (`body`, or `ai_prompt`
 * for the AI to write at each sending; a poll keeps its own, the input's
 * text ignored) and when it goes (`recurrence`, the
 * input of SaveRecurrence; once or repeating). One scheduled before the
 * recurrences came gets one. A pause stays: until resumed, or until its
 * date, the next sending coming after it; going once, there is nothing to
 * pause and the pause until a date is dropped.
 *
 * Errors come under the input's keys (`body`, `ai_prompt`,
 * `recurrence.starts_at`…).
 */
final readonly class UpdateChatScheduledMessage
{
    use ManagesChatScheduledMessages;

    public function __construct(
        private SaveRecurrence $saveRecurrence,
        private RecurrenceCalculator $calculator,
    ) {}

    /**
     * @param  array{body?: mixed, ai_prompt?: mixed, recurrence?: mixed}  $input
     *
     * @throws AuthorizationException
     * @throws AiProviderNotConfigured
     * @throws ValidationException
     */
    public function __invoke(User $actor, ChatScheduledMessage $scheduled, array $input): ChatScheduledMessage
    {
        $this->authorizeScheduled($actor, $scheduled);
        $text = $scheduled->sendsPoll() ? [] : $this->validatedText($input, $scheduled->sendsFiles());

        if (! is_array($input['recurrence'] ?? null)) {
            throw ValidationException::withMessages(['recurrence.frequency' => __('validation.required', ['attribute' => __('recurrence')])]);
        }

        /** @var array<string, mixed> $recurrence */
        $recurrence = $input['recurrence'];

        return DB::transaction(function () use ($scheduled, $text, $recurrence, $actor): ChatScheduledMessage {
            $scheduled->forceFill([...$text, 'send_at' => null])->save();
            $scheduled->setRelation('user', $actor);

            try {
                $rule = ($this->saveRecurrence)($scheduled, $recurrence);
            } catch (ValidationException $exception) {
                $errors = [];

                foreach ($exception->errors() as $key => $messages) {
                    $errors['recurrence.'.$key] = $messages;
                }

                throw ValidationException::withMessages($errors);
            }

            $rule->load('frequency', 'weekdays');
            $scheduled->setRelation('recurrence', $rule);

            if (! $scheduled->repeats()) {
                $rule->update(['is_paused' => false]);
                $scheduled->forceFill(['paused_until' => null])->save();
            } elseif ($scheduled->isPausedForAWhile()) {
                $rule->update(['next_run_at' => $this->calculator->nextRunAfter($rule, CarbonImmutable::instance($scheduled->paused_until)->subSecond())]);
            }

            return $scheduled->load('recurrence.frequency');
        });
    }
}
