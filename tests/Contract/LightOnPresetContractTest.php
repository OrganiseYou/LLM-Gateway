<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Contract;

use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Testing\AdapterSubject;
use OrganiseYou\LlmGateway\Testing\ContractSubject;
use OrganiseYou\LlmGateway\Testing\ContractTestCase;
use OrganiseYou\LlmGateway\Tests\Presets\LightOn;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletionsFixtures;

/**
 * The shared test set on a gateway built from the definition under tests/Presets (decision G140), at its own
 * address, with the fixtures of the set of a small server that streams and is not asked for the usage of a stream:
 * no tool calls, the flat error body the provider documents, and a stream without usage.
 */
final class LightOnPresetContractTest extends ContractTestCase
{
    protected function subject(RetryPolicy $retry): ContractSubject
    {
        return new AdapterSubject(
            LightOn::preset(),
            new BearerKey(self::MARKER_KEY),
            new ChatCompletionsFixtures(ChatCompletionsFixtures::STREAM_WITHOUT_USAGE),
            'example-model',
            $retry,
        );
    }

    protected function reportsUsage(bool $inAStream): bool
    {
        return ! $inAStream;
    }
}
