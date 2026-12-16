<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Contract;

use OrganiseYou\LlmGateway\Contract\Credentials\BearerToken;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Testing\AdapterSubject;
use OrganiseYou\LlmGateway\Testing\ContractSubject;
use OrganiseYou\LlmGateway\Testing\ContractTestCase;
use OrganiseYou\LlmGateway\Tests\Presets\VertexAi;
use OrganiseYou\LlmGateway\Tests\Support\FixedTokenSupplier;
use OrganiseYou\LlmGateway\Tests\Support\GenerateContent;
use OrganiseYou\LlmGateway\Tests\Support\GenerateContentFixtures;

/**
 * The shared test set on a gateway built from the definition under tests/Presets (decision G140), at the address its
 * project and region make, with a token from a supplier and the fixtures of the generate-content adapter in the
 * shapes of the way in with a token.
 */
final class VertexAiPresetContractTest extends ContractTestCase
{
    protected function subject(RetryPolicy $retry): ContractSubject
    {
        return new AdapterSubject(
            VertexAi::preset(),
            new BearerToken(new FixedTokenSupplier(self::MARKER_KEY)),
            new GenerateContentFixtures(GenerateContentFixtures::TOKEN),
            GenerateContent::MODEL,
            $retry,
            ['project' => 'example-project', 'location' => 'europe-west4'],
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
