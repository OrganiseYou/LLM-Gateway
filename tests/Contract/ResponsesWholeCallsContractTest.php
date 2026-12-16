<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Contract;

use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Testing\AdapterSubject;
use OrganiseYou\LlmGateway\Testing\ContractSubject;
use OrganiseYou\LlmGateway\Testing\ContractTestCase;
use OrganiseYou\LlmGateway\Tests\Support\Responses;
use OrganiseYou\LlmGateway\Tests\Support\ResponsesFixtures;

/**
 * A server of the Responses format with the options of the entry `grok` (docs/design/adapters.md, 4.4.1): no `strict`
 * written, tools and a response format in one request. Its fixtures carry each call whole in its item, end a stream
 * with `data: [DONE]` after the last event, and use the nested `error` event (decision G183).
 */
final class ResponsesWholeCallsContractTest extends ContractTestCase
{
    protected function subject(RetryPolicy $retry): ContractSubject
    {
        return new AdapterSubject(
            Responses::preset(Responses::GROK_OPTIONS),
            new BearerKey(self::MARKER_KEY),
            new ResponsesFixtures(ResponsesFixtures::WHOLE_CALLS),
            Responses::MODEL,
            $retry,
        );
    }

    protected function keepsDataWithEveryToolCall(): bool
    {
        return true;
    }
}
