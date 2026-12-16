<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Contract;

use OrganiseYou\LlmGateway\Contract\Credentials\HeaderKey;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Testing\AdapterSubject;
use OrganiseYou\LlmGateway\Testing\ContractSubject;
use OrganiseYou\LlmGateway\Testing\ContractTestCase;
use OrganiseYou\LlmGateway\Tests\Presets\Gemini;
use OrganiseYou\LlmGateway\Tests\Support\GenerateContent;
use OrganiseYou\LlmGateway\Tests\Support\GenerateContentFixtures;

/**
 * The shared test set on a gateway built from the definition under tests/Presets (decision G140), at its own
 * address, with the fixtures of the generate-content adapter in the shapes of the way in with a key: the key travels
 * in the header of the entry.
 */
final class GeminiPresetContractTest extends ContractTestCase
{
    protected function subject(RetryPolicy $retry): ContractSubject
    {
        return new AdapterSubject(
            Gemini::preset(),
            new HeaderKey(self::MARKER_KEY),
            new GenerateContentFixtures(GenerateContentFixtures::KEY_IN_A_HEADER),
            GenerateContent::MODEL,
            $retry,
        );
    }

    /**
     * The format gives a tool call an id or none, and the neutral call cannot say which: the parts of every answer
     * with a tool call travel in its opaque part.
     */
    protected function keepsDataWithEveryToolCall(): bool
    {
        return true;
    }
}
