<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Loop;

use OrganiseYou\LlmGateway\Contract\InvalidValue;

/**
 * Text of a round's answer: one per text delta when streamed, the whole text once when not. The text of all of a
 * round's events is the text of its answer.
 */
final readonly class RoundText implements LoopEvent
{
    /**
     * @param int $round from 1
     * @param string $text not empty
     */
    public function __construct(
        public int $round,
        public string $text,
    ) {
        if ($round < 1) {
            throw new InvalidValue('The round of an event must be 1 or more.');
        }
        if ($text === '') {
            throw new InvalidValue('The text of a round text event must not be empty.');
        }
    }
}
