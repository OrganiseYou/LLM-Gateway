<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Contract;

use OrganiseYou\LlmGateway\Contract\Internal\Rules;
use SensitiveParameter;

/**
 * One answer of the connection check, with the reason, the provider's own code and the HTTP status when the answer is
 * "no".
 *
 * "No" without a reason: the provider answered, but not as the check asked (no call of the tool, an unusable
 * structured answer, a stream without text). "No" with a reason: the request failed; the reason, the code and the
 * status are those of the failure, and nothing else of it is kept.
 */
final readonly class CheckResult
{
    /** The provider's own code, lower-cased, when it is a plain word; otherwise null. */
    public ?string $providerCode;

    /**
     * @param ErrorReason|null $reason only with the status "no"
     * @param string|null $providerCode only with the status "no"; kept only when, lower-cased, it matches
     *                                  ^[a-z0-9_.-]{1,64}$
     * @param int|null $httpStatus only with the status "no"; 100 to 599. Null when no response arrived or no request
     *                             was sent
     */
    public function __construct(
        public CheckStatus $status,
        public ?ErrorReason $reason = null,
        #[SensitiveParameter]
        ?string $providerCode = null,
        public ?int $httpStatus = null,
    ) {
        if ($reason !== null && $status !== CheckStatus::No) {
            throw new InvalidValue('A reason goes only with the status no.');
        }
        if ($providerCode !== null && $status !== CheckStatus::No) {
            throw new InvalidValue('A provider code goes only with the status no.');
        }
        if ($httpStatus !== null && $status !== CheckStatus::No) {
            throw new InvalidValue('An HTTP status goes only with the status no.');
        }
        if ($httpStatus !== null && ($httpStatus < 100 || $httpStatus > 599)) {
            throw new InvalidValue('The HTTP status must be between 100 and 599.');
        }

        $this->providerCode = Rules::plainProviderCode($providerCode);
    }
}
