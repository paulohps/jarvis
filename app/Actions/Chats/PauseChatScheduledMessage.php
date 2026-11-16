<?php

namespace App\Actions\Chats;

use App\Models\ChatScheduledMessage;
use App\Models\Recurrence;
use App\Models\User;
use App\Services\Recurrences\RecurrenceCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pauses a repeating scheduled message: until `$until` (the sendings due
 * before it are skipped, the next one is the first at or after it), or,
 * without it, until the user resumes it (ResumeChatScheduledMessage). A
 * pause replaces the one before. Refused for one that goes once (change
 * or cancel it), and when no sending would be left after the date.
 */
final readonly class PauseChatScheduledMessage
{
    use ManagesChatScheduledMessages;

    public function __construct(private RecurrenceCalculator $calculator) {}

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(User $actor, ChatScheduledMessage $scheduled, ?CarbonImmutable $until = null): ChatScheduledMessage
    {
        $this->authorizeScheduled($actor, $scheduled);

        if (! $scheduled->repeats()) {
            throw ValidationException::withMessages(['scheduled' => __('Only a message that repeats can be paused. Change its date or cancel it.')]);
        }

        if ($until !== null && $until->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages(['pause_until' => __('The date and time must be in the future.')]);
        }

        return DB::transaction(function () use ($scheduled, $until): ChatScheduledMessage {
            /** @var Recurrence $rule */
            $rule = Recurrence::query()->whereKey($scheduled->recurrence->id)->lockForUpdate()->firstOrFail()->load('frequency', 'weekdays');

            if ($until === null) {
                $rule->update(['is_paused' => true]);
                $scheduled->forceFill(['paused_until' => null])->save();

                return $scheduled->setRelation('recurrence', $rule);
            }

            $next = $this->calculator->nextRunAfter($rule, $until->subSecond());

            if ($next === null) {
                throw ValidationException::withMessages(['pause_until' => __('No sending is left after that date. Cancel the message instead.')]);
            }

            $rule->update(['is_paused' => false, 'next_run_at' => $next]);
            $scheduled->forceFill(['paused_until' => $until])->save();

            return $scheduled->setRelation('recurrence', $rule);
        });
    }
}
