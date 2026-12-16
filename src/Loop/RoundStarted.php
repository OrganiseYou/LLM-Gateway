<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Loop;

use OrganiseYou\LlmGateway\Contract\InvalidValue;
use OrganiseYou\LlmGateway\Contract\Request;

/**
 * A round starts: the request is exactly what goes to the gateway.
 */
final readonly class RoundStarted implements LoopEvent
{
    /**
     * @param int $round from 1
     */
    public function __construct(
        public int $round,
        public RoundKind $kind,
        public Request $request,
    ) {
        if ($round < 1) {
            throw new InvalidValue('The round of an event must be 1 or more.');
        }
    }
}
