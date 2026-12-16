<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Loop;

use OrganiseYou\LlmGateway\Contract\InvalidValue;

/**
 * The caller's limits of one run of the tool loop. There are no defaults: the caller chooses both.
 *
 * A round is one call of the gateway, the extra round for a structured answer included; the limit is checked
 * before a round starts. A tool call counts when it is handed to the executor, also when the executor throws; a call
 * to an unknown tool, a call with unreadable arguments and a call that is not run do not count.
 */
final readonly class LoopLimits
{
    public function __construct(
        public int $maxRounds,
        public int $maxToolCalls,
    ) {
        if ($maxRounds < 1) {
            throw new InvalidValue('The maximum of rounds must be 1 or more.');
        }
        if ($maxToolCalls < 1) {
            throw new InvalidValue('The maximum of tool calls must be 1 or more.');
        }
    }
}
