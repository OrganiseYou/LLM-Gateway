<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Contract;

use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Testing\AdapterSubject;
use OrganiseYou\LlmGateway\Testing\ContractSubject;
use OrganiseYou\LlmGateway\Testing\ContractTestCase;
use OrganiseYou\LlmGateway\Tests\Presets\OpenAiEu;
use OrganiseYou\LlmGateway\Tests\Support\Responses;
use OrganiseYou\LlmGateway\Tests\Support\ResponsesFixtures;

/**
 * The shared test set on a gateway built from the definition under tests/Presets (decision G140), with the
 * fixtures of the set `pieces` of the Responses adapter, which were written to these options (decision G183), and
 * both settings that are sent as headers filled in.
 */
final class OpenAiEuPresetContractTest extends ContractTestCase
{
    protected function subject(RetryPolicy $retry): ContractSubject
    {
        return new AdapterSubject(
            OpenAiEu::preset(),
            new BearerKey(self::MARKER_KEY),
            new ResponsesFixtures(ResponsesFixtures::PIECES),
            Responses::MODEL,
            $retry,
            Responses::HEADER_SETTINGS,
        );
    }

    /**
     * Every answer with a tool call carries the output list back (docs/design/adapters.md, 4.4.4).
     */
    protected function keepsDataWithEveryToolCall(): bool
    {
        return true;
    }
}
