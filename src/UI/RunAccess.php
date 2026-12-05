<?php

declare(strict_types=1);

namespace Pandora\UI;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Pandora\Conversations\Conversation;
use Pandora\Runs\Run;

/**
 * Who may look at, and who may stop, one particular run.
 *
 * `pandora.access` says a person may open the control center. It does not say
 * they may read every run in it: a run started from a conversation carries
 * that conversation's content, and the chat page already refuses a
 * conversation to anyone who is not its creator or a participant. A run page
 * that answered to `access` alone was a second door into the same room.
 *
 * The rule, in order:
 *
 * - `pandora.runs.trace.view` sees every run. It is the administrative trace
 *   ability, and an operator investigating an incident needs the whole set.
 * - The run's own actor sees it -- the person the agent was acting for.
 * - A run with no conversation (an automation, an API call, a webhook) is
 *   visible to any `access` holder, exactly as the runs list shows it.
 * - A run in a conversation is visible to that conversation's creator and
 *   participants, the same rule `Chat` applies.
 *
 * Cancelling is narrower than seeing: the run's own actor, as on the chat
 * page, or a holder of `pandora.runs.trace.view`. Being able to read that a
 * run exists is not authority to stop somebody else's work.
 */
final class RunAccess
{
    public static function canView(Run $run): bool
    {
        if (PandoraGate::allows('runs.trace.view') || self::isOwnRun($run)) {
            return true;
        }

        if ($run->conversation_id === null) {
            return true;
        }

        $user = self::user();

        if ($user === null) {
            return false;
        }

        [$type, $id] = $user;

        return Conversation::query()
            ->whereKey($run->conversation_id)
            ->where(static function ($query) use ($type, $id): void {
                $query->where(static fn ($own) => $own
                    ->where('created_by_type', $type)
                    ->where('created_by_id', $id))
                    ->orWhereHas('participants', static fn ($participant) => $participant
                        ->where('participant_type', $type)
                        ->where('participant_id', $id));
            })
            ->exists();
    }

    public static function canCancel(Run $run): bool
    {
        return self::isOwnRun($run) || PandoraGate::allows('runs.trace.view');
    }

    public static function isOwnRun(Run $run): bool
    {
        $user = self::user();

        return $user !== null
            && $run->actor_type === $user[0]
            && $run->actor_id === $user[1];
    }

    /**
     * The signed-in user as the [type, id] pair runs and conversations record.
     *
     * The same shape `ActorContext::forUser()` produces, read from the guard
     * Pandora is configured to use.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function user(): ?array
    {
        $user = auth(config('pandora.auth.guard'))->user();

        if (! $user instanceof Authorizable) {
            return null;
        }

        return [$user::class, (string) $user->getAuthIdentifier()];
    }
}
