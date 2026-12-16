<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Contract;

use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Testing\AdapterSubject;
use OrganiseYou\LlmGateway\Testing\ContractSubject;
use OrganiseYou\LlmGateway\Testing\ContractTestCase;
use OrganiseYou\LlmGateway\Tests\Presets\Grok;
use OrganiseYou\LlmGateway\Tests\Support\Responses;
use OrganiseYou\LlmGateway\Tests\Support\ResponsesFixtures;

/**
 * The shared test set on a gateway built from the definition under tests/Presets (decision G140), with the
 * fixtures of the set `whole-calls` of the Responses adapter, which were written to these options: calls whole in
 * their item, `data: [DONE]` after the last event, the nested `error` event (decision G183). The refusal and the
 * withheld answer of that set are in the shapes the adapter reads for every entry (G184 (6)).
 */
final class GrokPresetContractTest extends ContractTestCase
{
    protected function subject(RetryPolicy $retry): ContractSubject
    {
        return new AdapterSubject(
            Grok::preset(),
            new BearerKey(self::MARKER_KEY),
            new ResponsesFixtures(ResponsesFixtures::WHOLE_CALLS),
            Responses::MODEL,
            $retry,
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
