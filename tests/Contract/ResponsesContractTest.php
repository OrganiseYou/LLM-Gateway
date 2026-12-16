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
 * A server of the Responses format with the options of the entries `openai` and `openai-eu` (docs/design/adapters.md,
 * 4.4.1), and both settings that are sent as headers filled in: none of the adapter's own headers may clash with
 * them. Its fixtures carry the arguments of a call in pieces, end a stream without `[DONE]`, and use the flat
 * `error` event (decision G183).
 */
final class ResponsesContractTest extends ContractTestCase
{
    protected function subject(RetryPolicy $retry): ContractSubject
    {
        return new AdapterSubject(
            Responses::preset(Responses::OPENAI_OPTIONS),
            new BearerKey(self::MARKER_KEY),
            new ResponsesFixtures(ResponsesFixtures::PIECES),
            Responses::MODEL,
            $retry,
            Responses::HEADER_SETTINGS,
        );
    }

    /**
     * Every answer with a tool call carries the output list back: the call items with their ids, which the neutral
     * call cannot hold (docs/design/adapters.md, 4.4.4).
     */
    protected function keepsDataWithEveryToolCall(): bool
    {
        return true;
    }
}
