<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Contract;

use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Testing\AdapterSubject;
use OrganiseYou\LlmGateway\Testing\ContractSubject;
use OrganiseYou\LlmGateway\Testing\ContractTestCase;
use OrganiseYou\LlmGateway\Tests\Presets\Stackit;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletionsFixtures;
use OrganiseYou\LlmGateway\Tests\Support\FixturesWithout;

/**
 * The shared test set on a gateway built from the definition under tests/Presets (decision G140), with the fixtures
 * of the plain set: the provider documents no answer shape of its own and says it follows the OpenAI format, its
 * models call tools, and since streaming is emulated a whole answer is given as the events of a stream. It documents
 * no refusal field and no finish reason for withheld output, so those two cases do not apply.
 */
final class StackitPresetContractTest extends ContractTestCase
{
    protected function subject(RetryPolicy $retry): ContractSubject
    {
        return new AdapterSubject(
            Stackit::preset(),
            new BearerKey(self::MARKER_KEY),
            new FixturesWithout(new ChatCompletionsFixtures(ChatCompletionsFixtures::PLAIN), [
                'refused' => 'the provider documents no field for a refusal of the model',
                'withheld' => 'the provider documents no finish reason for withheld output',
            ]),
            'openai/gpt-oss-120b',
            $retry,
        );
    }
}
