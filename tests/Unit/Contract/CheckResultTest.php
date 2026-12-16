<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Contract\CheckResult;
use OrganiseYou\LlmGateway\Contract\CheckStatus;
use OrganiseYou\LlmGateway\Contract\ErrorReason;

// G241: the HTTP status of a failed check answer.

describe('CheckResult::$httpStatus', function (): void {
    it('is kept with the status no, with and without a reason', function (?ErrorReason $reason, int $status): void {
        $result = new CheckResult(CheckStatus::No, $reason, null, $status);

        expect($result->httpStatus)->toBe($status)
            ->and($result->reason)->toBe($reason);
    })->with([
        'a refusal at 400' => [ErrorReason::Rejected, 400],
        'a sign-in failure at 401' => [ErrorReason::CredentialsRejected, 401],
        'the lowest' => [ErrorReason::ProviderError, 100],
        'the highest' => [ErrorReason::Unavailable, 599],
        'without a reason' => [null, 200],
    ]);

    it('is null when it is not given, so the calls of before stay valid', function (): void {
        expect((new CheckResult(CheckStatus::Yes))->httpStatus)->toBeNull()
            ->and((new CheckResult(CheckStatus::No, ErrorReason::Timeout))->httpStatus)->toBeNull();
    });

    it('is refused with any status but no', function (CheckStatus $status): void {
        expect(fn() => new CheckResult($status, null, null, 400))
            ->toThrow(InvalidArgumentException::class, 'An HTTP status goes only with the status no.');
    })->with([
        'yes' => [CheckStatus::Yes],
        'not supported' => [CheckStatus::NotSupported],
        'not run' => [CheckStatus::NotRun],
    ]);

    it('is refused outside 100 to 599', function (int $status): void {
        expect(fn() => new CheckResult(CheckStatus::No, ErrorReason::Rejected, null, $status))
            ->toThrow(InvalidArgumentException::class, 'The HTTP status must be between 100 and 599.');
    })->with([[99], [600], [0], [-1]]);
});
