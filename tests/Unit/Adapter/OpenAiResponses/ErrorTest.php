<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Testing\FakeClock;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Support\Responses;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

// The errors of the Responses adapter (docs/design/adapters.md, 4.4.6; decision G178): the reason from the status, a
// no-credit 429 and a policy 403 refined by their words, the code from the documented places, the wait from
// Retry-After or retry-after-ms.

describe('a failed response of the Responses format', function (): void {
    it('has the reason of its status and the provider\'s code', function (int $status, array|string $body, ErrorReason $reason, ?string $code): void {
        $error = Talk::errorOf(fn() => Responses::answerTo(Responses::failed($status, $body)));

        expect($error->reason)->toBe($reason)
            ->and($error->httpStatus)->toBe($status)
            ->and($error->providerCode)->toBe($code);
    })->with([
        '400' => [400, Responses::error('invalid_value'), ErrorReason::Rejected, 'invalid_value'],
        '400, a prompt that was filtered' => [400, Responses::error('content_filter'), ErrorReason::Rejected, 'content_filter'],
        '400, encrypted content that was changed' => [400, Responses::error('invalid_encrypted_content'), ErrorReason::Rejected, 'invalid_encrypted_content'],
        '400 without a body' => [400, '', ErrorReason::Rejected, null],
        '401' => [401, Responses::error('invalid_api_key', 'invalid_request_error'), ErrorReason::CredentialsRejected, 'invalid_api_key'],
        '403' => [403, Responses::error('unsupported_country_region_territory'), ErrorReason::CredentialsRejected, 'unsupported_country_region_territory'],
        '403 for a policy' => [403, Responses::error('misalignment_policy_violation'), ErrorReason::Rejected, 'misalignment_policy_violation'],
        '403 for a policy, flat' => [403, ['code' => 'misalignment_policy_violation'], ErrorReason::Rejected, 'misalignment_policy_violation'],
        '404' => [404, Responses::error('model_not_found'), ErrorReason::Rejected, 'model_not_found'],
        '405' => [405, '', ErrorReason::Rejected, null],
        '415' => [415, '', ErrorReason::Rejected, null],
        '422' => [422, '', ErrorReason::Rejected, null],
        '500' => [500, Responses::error(null, 'server_error'), ErrorReason::Unavailable, 'server_error'],
        '503' => [503, Responses::error('server_is_overloaded', 'service_unavailable_error'), ErrorReason::Unavailable, 'server_is_overloaded'],
        '503 with a page that is no JSON' => [503, '<html>busy</html>', ErrorReason::Unavailable, null],
    ]);

    it('takes the code from error.code when it is a word, error.type, a top-level code when it is a word, a top-level type', function (array $body, ?string $code): void {
        expect(Talk::errorOf(fn() => Responses::answerTo(Responses::failed(400, $body)))->providerCode)->toBe($code);
    })->with([
        'error.code' => [['error' => ['code' => 'bad_one', 'type' => 'invalid_request_error']], 'bad_one'],
        'error.code that is a number' => [['error' => ['code' => '1234', 'type' => 'invalid_request_error']], 'invalid_request_error'],
        'error.type' => [['error' => ['code' => null, 'type' => 'invalid_request_error']], 'invalid_request_error'],
        'a top-level code' => [['code' => 'slow_down', 'message' => 'Wait.'], 'slow_down'],
        'a top-level code that is a number' => [['code' => 429, 'type' => 'rate_limit_error'], 'rate_limit_error'],
        'a top-level type' => [['type' => 'invalid_request_error'], 'invalid_request_error'],
        'nothing but a message' => [['message' => 'No.', 'param' => 'model'], null],
        'an inner error only' => [['error' => ['inner_error' => ['code' => 'ResponsibleAIPolicyViolation']]], null],
    ]);
});

describe('a 429', function (): void {
    it('that says the account is out of credit or over a spend limit is a refusal, tried once, with no wait', function (array $body): void {
        $clock = new FakeClock();
        $transport = (new FakeTransport($clock))->willReturn(Responses::failed(429, $body, ['Retry-After' => '2']));
        $error = Talk::errorOf(fn() => Responses::gateway($transport, retry: new RetryPolicy([1.0, 1.0], 60.0), clock: $clock)->complete(Responses::request()));

        expect($error->reason)->toBe(ErrorReason::Rejected)
            ->and($error->httpStatus)->toBe(429)
            ->and($error->attempts)->toBe(1)
            ->and($error->retryAfterSeconds)->toBeNull()
            ->and($transport->requests())->toHaveCount(1)
            ->and($clock->sleeps())->toBe([]);
    })->with([
        'by its type' => [Responses::error(null, 'insufficient_quota')],
        'by its type, with another code' => [Responses::error('quota_exceeded', 'insufficient_quota')],
        'credit_balance_exhausted' => [Responses::error('credit_balance_exhausted', 'insufficient_quota')],
        'organization_spend_limit_exceeded' => [Responses::error('organization_spend_limit_exceeded', 'rate_limit_error')],
        'project_spend_limit_exceeded' => [Responses::error('project_spend_limit_exceeded', 'rate_limit_error')],
        'api_key_spend_limit_exceeded' => [Responses::error('api_key_spend_limit_exceeded', 'rate_limit_error')],
        'organization_usage_limit_exceeded' => [Responses::error('organization_usage_limit_exceeded', 'rate_limit_error')],
        'flat, by its code' => [['code' => 'credit_balance_exhausted']],
    ]);

    it('that is a rate limit is retried after the wait it asks for, in Retry-After or in retry-after-ms', function (array $headers, float $wait): void {
        $clock = new FakeClock();
        $transport = (new FakeTransport($clock))->willReturn(Responses::failed(429, ['code' => 'slow_down'], $headers))->willReturn(Responses::answered());

        $answer = Responses::gateway($transport, retry: new RetryPolicy([0.5], 60.0), clock: $clock)->complete(Responses::request());

        expect($answer->text)->toBe('Hello.')
            ->and($answer->attempts)->toBe(2)
            ->and($clock->sleeps())->toBe([$wait]);
    })->with([
        'Retry-After' => [['Retry-After' => '3'], 3.0],
        'retry-after-ms' => [['retry-after-ms' => '1500'], 1.5],
        'both: Retry-After wins' => [['Retry-After' => '2', 'retry-after-ms' => '9000'], 2.0],
        'neither: the policy' => [[], 0.5],
    ]);

    it('that is a rate limit has the reason rate_limited, with its code', function (array|string $body, ?string $code): void {
        $error = Talk::errorOf(fn() => Responses::answerTo(Responses::failed(429, $body)));

        expect($error->reason)->toBe(ErrorReason::RateLimited)
            ->and($error->providerCode)->toBe($code);
    })->with([
        'slow down' => [Responses::error('slow_down', 'rate_limit_error'), 'slow_down'],
        'a rate limit' => [Responses::error('rate_limit_exceeded', 'rate_limit_error'), 'rate_limit_exceeded'],
        'a page that is no JSON' => ['Too many.', null],
    ]);
});

describe('a refusal without text', function (): void {
    it('is an answer that ends as a refusal, in a whole answer and in a stream', function (): void {
        $whole = Responses::answerTo(Responses::answered([Responses::refusal('')]));
        $streamed = Talk::finishedIn(Responses::eventsOf(Responses::streamOf([Responses::refusal('')])))->answer;

        expect($whole->text)->toBe('')
            ->and($whole->finishReason->value)->toBe('refusal')
            ->and($streamed->text)->toBe('')
            ->and($streamed->finishReason->value)->toBe('refusal');
    });
});

describe('a response under a 200 that holds a model list error', function (): void {
    it('is a provider error with its code', function (): void {
        $error = Talk::errorOf(fn() => Responses::gateway((new FakeTransport())->willReturn(new HttpResponse(200, [], Responses::json(Responses::error('server_error')))))->models(10.0));

        expect($error->reason)->toBe(ErrorReason::ProviderError)
            ->and($error->providerCode)->toBe('server_error');
    });
});
