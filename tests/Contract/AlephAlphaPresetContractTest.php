<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Contract;

use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Testing\AdapterSubject;
use OrganiseYou\LlmGateway\Testing\ContractSubject;
use OrganiseYou\LlmGateway\Testing\ContractTestCase;
use OrganiseYou\LlmGateway\Tests\Presets\AlephAlpha;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletionsFixtures;
use OrganiseYou\LlmGateway\Tests\Support\FixturesWithout;

/**
 * The shared test set on a gateway built from the definition under tests/Presets (decision G140), at a made-up
 * address of the customer's installation, with the fixtures of the plain set: the provider documents a stream that
 * reports its usage when asked, in a chunk of its own. The reference documents no refusal field, and its
 * `content_filter` means "not understood", not withheld output, so those two cases do not apply.
 */
final class AlephAlphaPresetContractTest extends ContractTestCase
{
    protected function subject(RetryPolicy $retry): ContractSubject
    {
        return new AdapterSubject(
            AlephAlpha::preset(),
            new BearerKey(self::MARKER_KEY),
            new FixturesWithout(new ChatCompletionsFixtures(ChatCompletionsFixtures::PLAIN), [
                'refused' => 'the provider\'s reference documents no field for a refusal of the model',
                'withheld' => 'on this server the finish reason content_filter means a reason the API did not understand, not withheld output',
            ]),
            'example-chat-model',
            $retry,
            baseUrl: 'https://inference.customer.example.test/v1',
        );
    }
}
