<?php

namespace App\Actions\Chats;

use App\Actions\Recurrences\ResumeRecurrence;
use App\Models\ChatScheduledMessage;
use App\Models\User;
use App\Services\Recurrences\RecurrenceCalculator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Resumes a paused scheduled message now, whether paused until resumed or
 * until a date: the next sending is the first one from now on (the ones
 * missed while paused are not sent). Resuming one that is not paused
 * changes nothing.
 */
final readonly class ResumeChatScheduledMessage
{
    use ManagesChatScheduledMessages;

    public function __construct(
        private ResumeRecurrence $resumeRecurrence,
        private RecurrenceCalculator $calculator,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(User $actor, ChatScheduledMessage $scheduled): ChatScheduledMessage
    {
        $this->authorizeScheduled($actor, $scheduled);

        $rule = $scheduled->recurrence;

        if ($rule === null || ! $scheduled->isPaused()) {
            return $scheduled;
        }

        DB::transaction(function () use ($scheduled, $rule): void {
            if ($rule->is_paused) {
                ($this->resumeRecurrence)($rule);
            } else {
                $rule->update(['next_run_at' => $this->calculator->nextRunAfter($rule, now()->toImmutable())]);
            }

            $scheduled->forceFill(['paused_until' => null])->save();
        });

        return $scheduled;
    }
}
