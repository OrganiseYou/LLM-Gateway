<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Contract;

use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Testing\AdapterSubject;
use OrganiseYou\LlmGateway\Testing\ContractSubject;
use OrganiseYou\LlmGateway\Testing\ContractTestCase;
use OrganiseYou\LlmGateway\Tests\Presets\KimiCn;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletionsFixtures;

/**
 * The shared test set on a gateway built from the definition under tests/Presets (decision G140), with the
 * fixtures of the reasoning set, which were written to the shapes of docs/providers/kimi.md: the reasoning beside
 * the answer, an empty string as the content beside tool calls, the usage of a stream in two places, an error body
 * with a type and no code, and every stream closed by `data: [DONE]`, which this entry requires (decision G280).
 */
final class KimiCnPresetContractTest extends ContractTestCase
{
    protected function subject(RetryPolicy $retry): ContractSubject
    {
        return new AdapterSubject(
            KimiCn::preset(),
            new BearerKey(self::MARKER_KEY),
            new ChatCompletionsFixtures(ChatCompletionsFixtures::REASONING),
            'kimi-k3',
            $retry,
        );
    }
}
