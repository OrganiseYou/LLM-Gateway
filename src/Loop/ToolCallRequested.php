<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Loop;

use OrganiseYou\LlmGateway\Contract\InvalidValue;
use OrganiseYou\LlmGateway\Contract\ToolCall;

/**
 * A tool call of a round's answer, in the order of the answer, before its result.
 */
final readonly class ToolCallRequested implements LoopEvent
{
    /**
     * @param int $round from 1
     */
    public function __construct(
        public int $round,
        public ToolCall $call,
    ) {
        if ($round < 1) {
            throw new InvalidValue('The round of an event must be 1 or more.');
        }
    }
}
