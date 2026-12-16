<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Contract;

use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Testing\AdapterSubject;
use OrganiseYou\LlmGateway\Testing\ContractSubject;
use OrganiseYou\LlmGateway\Testing\ContractTestCase;
use OrganiseYou\LlmGateway\Tests\Presets\OpenAiCompatible;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletionsFixtures;

/**
 * The shared test set on a gateway built from the definition under tests/Presets (decision G140), at a made-up
 * address of the customer's server, with a key. The server is unknown, so the fixtures are those of the plain set,
 * with everything the format can hold; the entry asks no stream of it, so only its whole answers are used.
 */
final class OpenAiCompatiblePresetContractTest extends ContractTestCase
{
    protected function subject(RetryPolicy $retry): ContractSubject
    {
        return new AdapterSubject(
            OpenAiCompatible::preset(),
            new BearerKey(self::MARKER_KEY),
            new ChatCompletionsFixtures(ChatCompletionsFixtures::PLAIN),
            'example-chat-1',
            $retry,
            baseUrl: 'https://llm.customer.example.test/v1',
        );
    }
}
