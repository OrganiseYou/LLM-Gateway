<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Loop;

use OrganiseYou\LlmGateway\Contract\InvalidValue;
use OrganiseYou\LlmGateway\Contract\ToolCall;

/**
 * The result the model gets for a tool call, and where it came from.
 */
final readonly class ToolResultReady implements LoopEvent
{
    /**
     * @param int $round from 1
     */
    public function __construct(
        public int $round,
        public ToolCall $call,
        public ToolResult $result,
        public ToolResultSource $source,
    ) {
        if ($round < 1) {
            throw new InvalidValue('The round of an event must be 1 or more.');
        }
    }
}
