<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Live;

/**
 * What the environment gave for one preset: a plan when everything is there and valid, otherwise the names of the
 * variables that are missing and the problems with those that are set. Never a value.
 */
final readonly class Reading
{
    /**
     * @param list<string> $missing the names of the variables to set
     * @param list<string> $problems one sentence each, naming the variable, never its value
     */
    public function __construct(
        public ?Plan $plan,
        public array $missing,
        public array $problems,
    ) {}
}
