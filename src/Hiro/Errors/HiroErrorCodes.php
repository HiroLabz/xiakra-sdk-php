<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Errors;

/**
 * The error codes the API answers a refused call with, for {@see ApiError::$hiroCode}.
 *
 * Copied from the C# SDK's `ApiException.Hiro.cs`. Not exhaustive: the server may add codes,
 * so treat an unknown one as a generic failure.
 */
final class HiroErrorCodes
{
    /** 402: the agent spent its own budget for the window. */
    public const BUDGET_EXCEEDED = 'budget_exceeded';

    /** 402: the workspace has no credits left. */
    public const INSUFFICIENT_CREDITS = 'insufficient_credits';

    /** 402: an admin froze platform-billed spend in the workspace. */
    public const SPEND_FROZEN = 'spend_frozen';

    /** 402: the agent's team spent its budget for the window. */
    public const TEAM_BUDGET_EXCEEDED = 'team_budget_exceeded';

    /** 402: the team passed its soft limit and no overage is approved. */
    public const TEAM_BUDGET_SOFT_LIMIT = 'team_budget_soft_limit';

    /** 429: too many requests or tokens per minute for the agent. */
    public const RATE_LIMIT_EXCEEDED = 'rate_limit_exceeded';

    /** 429: too many runs of the agent at once. */
    public const CONCURRENCY_LIMIT_EXCEEDED = 'concurrency_limit_exceeded';

    /** 409: an admin paused every agent in the workspace. */
    public const AGENTS_PAUSED = 'agents_paused';

    /** 409: the agent is not active (paused or archived). */
    public const AGENT_NOT_ACTIVE = 'agent_not_active';

    private function __construct()
    {
    }
}
