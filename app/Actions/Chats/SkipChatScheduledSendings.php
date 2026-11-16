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
 * Cancels the next `$count` sendings of a repeating scheduled message (up
 * to MAX): it goes on from the one after them. Refused for one that goes
 * once (cancel it), for one paused until resumed, and when fewer sendings
 * are left than those to skip (cancel it instead).
 */
final readonly class SkipChatScheduledSendings
{
    use ManagesChatScheduledMessages;

    public const int MAX = 100;

    public function __construct(private RecurrenceCalculator $calculator) {}

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function __invoke(User $actor, ChatScheduledMessage $scheduled, int $count): ChatScheduledMessage
    {
        $this->authorizeScheduled($actor, $scheduled);

        if (! $scheduled->repeats()) {
            throw ValidationException::withMessages(['scheduled' => __('Only a message that repeats has sendings to skip. Cancel it instead.')]);
        }

        if ($scheduled->isPausedUntilResumed()) {
            throw ValidationException::withMessages(['scheduled' => __('Resume the message first.')]);
        }

        if ($count < 1 || $count > self::MAX) {
            throw ValidationException::withMessages(['skip_count' => __('validation.between.numeric', ['attribute' => __('sendings'), 'min' => 1, 'max' => self::MAX])]);
        }

        return DB::transaction(function () use ($scheduled, $count): ChatScheduledMessage {
            /** @var Recurrence $rule */
            $rule = Recurrence::query()->whereKey($scheduled->recurrence->id)->lockForUpdate()->firstOrFail()->load('frequency', 'weekdays');
            $next = $rule->next_run_at === null ? null : CarbonImmutable::instance($rule->next_run_at);

            for ($skipped = 0; $skipped < $count && $next !== null; $skipped++) {
                $next = $this->calculator->nextRunAfter($rule, $next);
            }

            if ($next === null) {
                throw ValidationException::withMessages(['skip_count' => __('Fewer sendings are left than that. Cancel the message instead.')]);
            }

            $rule->update(['next_run_at' => $next]);

            return $scheduled->setRelation('recurrence', $rule);
        });
    }
}
