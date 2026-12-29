<?php

declare(strict_types=1);

namespace Pandora\Automation\Enums;

/**
 * Which policy turned an automation off.
 *
 * Both end in the same state -- disabled, unscheduled, an admin notified --
 * but they are different incidents. An exhausted autonomy budget means the
 * automation worked too often; a retry policy tripping means it failed too
 * often. An audit trail that called both "budget exhausted" sent whoever read
 * it at 3am looking in the wrong place.
 */
enum DisabledBy: string
{
    /** ADR-0009: too many occurrences became runs inside the window. */
    case AutonomyBudget = 'autonomy_budget';

    /** `retry_policy.disable_after_failures` consecutive dispatch failures. */
    case RetryPolicy = 'retry_policy';

    public function auditAction(): string
    {
        return match ($this) {
            self::AutonomyBudget => 'automation.budget_exhausted',
            self::RetryPolicy => 'automation.failure_limit_reached',
        };
    }
}
