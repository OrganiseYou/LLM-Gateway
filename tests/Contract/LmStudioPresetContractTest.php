<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Contract;

use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Testing\AdapterSubject;
use OrganiseYou\LlmGateway\Testing\ContractSubject;
use OrganiseYou\LlmGateway\Testing\ContractTestCase;
use OrganiseYou\LlmGateway\Tests\Presets\LmStudio;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletionsFixtures;
use OrganiseYou\LlmGateway\Tests\Support\FixturesWithout;

/**
 * The shared test set on a gateway built from the definition under tests/Presets (decision G140), at its default
 * address, with a token, as a server whose authentication is switched on. The fixtures are those of the plain set:
 * the provider documents a stream that reports its usage when asked. It documents no refusal field and no finish
 * reason for withheld output, so those two cases do not apply.
 */
final class LmStudioPresetContractTest extends ContractTestCase
{
    protected function subject(RetryPolicy $retry): ContractSubject
    {
        return new AdapterSubject(
            LmStudio::preset(),
            new BearerKey(self::MARKER_KEY),
            new FixturesWithout(new ChatCompletionsFixtures(ChatCompletionsFixtures::PLAIN), [
                'refused' => 'the provider documents no field for a refusal of the model',
                'withheld' => 'the provider documents no finish reason for withheld output',
            ]),
            'example-publisher/example-model-7b',
            $retry,
        );
    }
}
