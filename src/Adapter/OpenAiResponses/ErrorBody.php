<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Adapter\OpenAiResponses;

use OrganiseYou\LlmGateway\Contract\ErrorReason;
use SensitiveParameter;

/**
 * Reads the errors of the Responses format (`docs/design/adapters.md`, 4.4.6 and 4.4.5; decisions G177, G178): the
 * body of a failed response, the `error` of a response object, and the `error` event of a stream in both documented
 * shapes, nested (`{"type":"error","error":{…}}`) and flat (`{"type":"error","code":…}`).
 *
 * Only words are taken from a body: never its message, its `param` or an inner error.
 *
 * @internal
 */
final readonly class ErrorBody
{
    /** The type of a 429 that means "no credit": waiting does not help, so it is no rate limit. */
    private const string NO_CREDIT_TYPE = 'insufficient_quota';

    /** The codes of a 429 that mean a spend or usage limit of the account. */
    private const array NO_CREDIT_CODES = [
        'credit_balance_exhausted', 'organization_spend_limit_exceeded', 'project_spend_limit_exceeded',
        'api_key_spend_limit_exceeded', 'organization_usage_limit_exceeded',
    ];

    /** The code of a 403 that is a refusal of the content, not of the sign-in. */
    private const string POLICY_REFUSAL = 'misalignment_policy_violation';

    /** The codes of a failed response that say the prompt itself was refused. */
    private const array REFUSED_PROMPT = ['invalid_prompt', 'bio_policy', 'misalignment_policy_violation'];

    /** The words of an `error` event of a stream, and the reason each gives. A word not here gives provider_error. */
    private const array STREAM_WORDS = [
        'too_many_requests' => ErrorReason::RateLimited,
        'rate_limit_exceeded' => ErrorReason::RateLimited,
        'slow_down' => ErrorReason::RateLimited,
        'server_error' => ErrorReason::Unavailable,
        'forbidden' => ErrorReason::CredentialsRejected,
        'user_error' => ErrorReason::Rejected,
        'invalid_request_error' => ErrorReason::Rejected,
        'content_filter' => ErrorReason::Rejected,
        'invalid_prompt' => ErrorReason::Rejected,
        'insufficient_quota' => ErrorReason::Rejected,
        'credit_balance_exhausted' => ErrorReason::Rejected,
        'organization_spend_limit_exceeded' => ErrorReason::Rejected,
        'project_spend_limit_exceeded' => ErrorReason::Rejected,
        'api_key_spend_limit_exceeded' => ErrorReason::Rejected,
        'organization_usage_limit_exceeded' => ErrorReason::Rejected,
    ];

    /**
     * The body as an array, or null when it is not a JSON object or a JSON list.
     *
     * @return array<mixed>|null
     */
    public static function decoded(#[SensitiveParameter] string $body): ?array
    {
        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Whether a body holds an `error` that is an object and not empty.
     *
     * @param array<mixed> $body
     */
    public static function isIn(#[SensitiveParameter] array $body): bool
    {
        return is_array($body['error'] ?? null) && $body['error'] !== [];
    }

    /**
     * The provider's own code, from the first place that has one: `error.code` when it is a word, `error.type`, a
     * top-level `code` when it is a word, a top-level `type`.
     *
     * @param array<mixed>|null $body
     */
    public static function code(#[SensitiveParameter] ?array $body): ?string
    {
        if ($body === null) {
            return null;
        }

        $error = $body['error'] ?? null;
        if (is_array($error)) {
            if (self::isWord($error['code'] ?? null)) {
                return $error['code'];
            }
            if (self::isText($error['type'] ?? null)) {
                return $error['type'];
            }
        }
        if (self::isWord($body['code'] ?? null)) {
            return $body['code'];
        }

        return self::isText($body['type'] ?? null) ? $body['type'] : null;
    }

    /**
     * Whether the body of a 429 says the account is out of credit or over a spend limit: type `insufficient_quota`,
     * or one of the five codes of a spend or usage limit.
     *
     * @param array<mixed>|null $body
     */
    public static function saysNoCredit(#[SensitiveParameter] ?array $body): bool
    {
        if ($body === null) {
            return false;
        }

        foreach (self::words($body) as [$code, $type]) {
            if ($type === self::NO_CREDIT_TYPE || in_array($code, self::NO_CREDIT_CODES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the body of a 403 says the content was refused by a policy, not the sign-in.
     *
     * @param array<mixed>|null $body
     */
    public static function saysPolicyRefusal(#[SensitiveParameter] ?array $body): bool
    {
        if ($body === null) {
            return false;
        }

        foreach (self::words($body) as [$code]) {
            if ($code === self::POLICY_REFUSAL) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the code of a failed response says the prompt was refused, which is `rejected` and not a fault.
     */
    public static function refusesThePrompt(?string $code): bool
    {
        return in_array($code, self::REFUSED_PROMPT, true);
    }

    /**
     * The code of an `error` event of a stream: of the nested shape `error.code` when a word, else `error.type`;
     * of the flat shape `code` when a word.
     *
     * @param array<mixed> $event
     */
    public static function codeOfEvent(#[SensitiveParameter] array $event): ?string
    {
        $error = $event['error'] ?? null;
        if (is_array($error)) {
            if (self::isWord($error['code'] ?? null)) {
                return $error['code'];
            }

            return self::isWord($error['type'] ?? null) ? $error['type'] : null;
        }

        return self::isWord($event['code'] ?? null) ? $event['code'] : null;
    }

    /**
     * The reason of an `error` event of a stream: from its code, else from its type; provider_error for a word
     * this table does not hold.
     *
     * @param array<mixed> $event
     */
    public static function reasonOfEvent(#[SensitiveParameter] array $event): ErrorReason
    {
        $error = $event['error'] ?? null;
        $words = is_array($error) ? [$error['code'] ?? null, $error['type'] ?? null] : [$event['code'] ?? null];
        foreach ($words as $word) {
            if (is_string($word) && isset(self::STREAM_WORDS[$word])) {
                return self::STREAM_WORDS[$word];
            }
        }

        return ErrorReason::ProviderError;
    }

    /**
     * The code and the type of an error body, nested and flat: the places a word that decides a reason can stand.
     *
     * @param array<mixed> $body
     * @return list<array{mixed, mixed}>
     */
    private static function words(#[SensitiveParameter] array $body): array
    {
        $error = $body['error'] ?? null;
        $words = [[$body['code'] ?? null, $body['type'] ?? null]];
        if (is_array($error)) {
            array_unshift($words, [$error['code'] ?? null, $error['type'] ?? null]);
        }

        return $words;
    }

    /**
     * @phpstan-assert-if-true non-empty-string $value
     */
    private static function isText(#[SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && $value !== '';
    }

    /**
     * A word: letters, digits and `_ . -`, with a letter in it. A number written as a string is no word.
     *
     * @phpstan-assert-if-true non-empty-string $value
     */
    private static function isWord(#[SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && preg_match('/^(?=.*[A-Za-z])[A-Za-z0-9_.-]{1,64}$/D', $value) === 1;
    }
}
