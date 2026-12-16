<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Loop;

use OrganiseYou\LlmGateway\Contract\Answer;
use OrganiseYou\LlmGateway\Contract\InvalidValue;

/**
 * The answer of a round arrived. Its usage is in the answer.
 */
final readonly class RoundFinished implements LoopEvent
{
    /**
     * @param int $round from 1
     */
    public function __construct(
        public int $round,
        public Answer $answer,
    ) {
        if ($round < 1) {
            throw new InvalidValue('The round of an event must be 1 or more.');
        }
    }
}
