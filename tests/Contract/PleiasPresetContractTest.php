<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Contract;

use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Testing\AdapterSubject;
use OrganiseYou\LlmGateway\Testing\ContractSubject;
use OrganiseYou\LlmGateway\Testing\ContractTestCase;
use OrganiseYou\LlmGateway\Tests\Presets\Pleias;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletionsFixtures;

/**
 * The shared test set on a gateway built from the definition under tests/Presets (decision G140), at a made-up
 * address of the customer's own server, with the fixtures of the minimal set, written for a server without tools
 * and without a stream. Its answers hold no thinking trace, so `inline_reasoning: strip` leaves them as they are.
 */
final class PleiasPresetContractTest extends ContractTestCase
{
    protected function subject(RetryPolicy $retry): ContractSubject
    {
        return new AdapterSubject(
            Pleias::preset(),
            new BearerKey(self::MARKER_KEY),
            new ChatCompletionsFixtures(ChatCompletionsFixtures::MINIMAL),
            'PleIAs/baguettotron-600m',
            $retry,
            [],
            'https://inference.example.test/v1',
        );
    }
}
