<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Loop;

/**
 * The run ended. Always the last event of a run, exactly once.
 */
final readonly class LoopFinished implements LoopEvent
{
    public function __construct(public LoopResult $result) {}
}
