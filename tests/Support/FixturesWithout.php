<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Support;

use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Testing\AdapterFixtures;
use OrganiseYou\LlmGateway\Testing\ContractFixture;
use OrganiseYou\LlmGateway\Testing\NotApplicable;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

/**
 * A set of fixtures of a format, less the cases a server that one preset stands for does not document: those give
 * NotApplicable with the reason, whole and as a stream alike. Only the cases that may not apply to a format can be
 * left out (a refusal, a withheld answer, opaque data); the shared test set refuses any other.
 */
final readonly class FixturesWithout implements AdapterFixtures
{
    /**
     * @param array<string, string> $reasons why each case left out does not apply, by the value of the case
     */
    public function __construct(private AdapterFixtures $fixtures, private array $reasons) {}

    public function answer(ContractFixture $fixture): HttpResponse|NotApplicable|null
    {
        return $this->leftOut($fixture) ?? $this->fixtures->answer($fixture);
    }

    public function stream(ContractFixture $fixture): array|NotApplicable|null
    {
        return $this->leftOut($fixture) ?? $this->fixtures->stream($fixture);
    }

    public function failed(int $status, string $echo): HttpResponse
    {
        return $this->fixtures->failed($status, $echo);
    }

    public function retryForbidden(HttpResponse $failed): HttpResponse|NotApplicable
    {
        return $this->fixtures->retryForbidden($failed);
    }

    public function errorInBody(string $echo): HttpResponse|NotApplicable
    {
        return $this->fixtures->errorInBody($echo);
    }

    public function errorInStream(string $echo): array|NotApplicable
    {
        return $this->fixtures->errorInStream($echo);
    }

    public function requestTheFormatCannotCarry(Request $request): Request|NotApplicable
    {
        return $this->fixtures->requestTheFormatCannotCarry($request);
    }

    private function leftOut(ContractFixture $fixture): ?NotApplicable
    {
        $reason = $this->reasons[$fixture->value] ?? null;

        return $reason === null ? null : new NotApplicable($reason);
    }
}
