<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Contract;

use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Testing\AdapterSubject;
use OrganiseYou\LlmGateway\Testing\ContractSubject;
use OrganiseYou\LlmGateway\Testing\ContractTestCase;
use OrganiseYou\LlmGateway\Tests\Presets\Cohere;
use OrganiseYou\LlmGateway\Tests\Support\ChatV2;
use OrganiseYou\LlmGateway\Tests\Support\ChatV2Fixtures;

/**
 * The shared test set on a gateway built from the definition under tests/Presets (decision G140), at its own
 * address, with the fixtures of the Chat v2 adapter, which were written for the defaults of the format that row 8
 * keeps. The key travels as a bearer.
 */
final class CoherePresetContractTest extends ContractTestCase
{
    protected function subject(RetryPolicy $retry): ContractSubject
    {
        return new AdapterSubject(
            Cohere::preset(),
            new BearerKey(self::MARKER_KEY),
            new ChatV2Fixtures(),
            ChatV2::MODEL,
            $retry,
        );
    }
}
