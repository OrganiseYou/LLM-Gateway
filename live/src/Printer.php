<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Live;

use OrganiseYou\LlmGateway\Contract\CheckResult;
use OrganiseYou\LlmGateway\Contract\CheckStatus;
use OrganiseYou\LlmGateway\Contract\GatewayException;

/**
 * Writes the lines of the live check. Takes only values that cannot hold a secret, a header or a raw provider body:
 * enums, numbers, the provider code the library already filtered, the library's own sentences, and the model's answer
 * text, cut short and without control characters (decision G346).
 */
final readonly class Printer
{
    private const int TEXT_CHARACTERS = 200;

    /**
     * @param resource $out
     */
    public function __construct(private mixed $out) {}

    public function line(string $text = ''): void
    {
        fwrite($this->out, $text . "\n");
    }

    public function answer(string $question, CheckResult $result, string $meaning): void
    {
        $facts = [];
        if ($result->reason !== null) {
            $facts[] = 'reason ' . $result->reason->value;
        }
        if ($result->httpStatus !== null) {
            $facts[] = 'HTTP ' . $result->httpStatus;
        }
        if ($result->providerCode !== null) {
            $facts[] = 'code ' . $result->providerCode;
        }
        if ($result->status === CheckStatus::No && $result->reason === null) {
            $facts[] = 'the provider answered, but not as asked';
        }

        $this->line(sprintf('  %-18s %-14s %s', $question, $result->status->value, implode(', ', $facts)));
        $this->line(sprintf('  %-18s %s', '', '-> ' . $meaning));
    }

    public function failure(GatewayException $error): void
    {
        $this->line('  failed:        ' . $error->reason->value);
        $this->line('  HTTP status:   ' . ($error->httpStatus === null ? '-' : (string) $error->httpStatus));
        $this->line('  provider code: ' . ($error->providerCode ?? '-'));
        $this->line('  attempts:      ' . $error->attempts);
        if ($error->detail !== null) {
            $this->line('  detail:        ' . self::plain($error->detail));
        }
        $this->line('  trace id:      ' . $error->traceId);
    }

    /**
     * A text from outside, made safe for a terminal: control characters become a space, and it is cut after 200
     * characters.
     */
    public static function plain(string $text): string
    {
        if (preg_match('//u', $text) !== 1) {
            return '(not valid UTF-8, ' . strlen($text) . ' bytes)';
        }
        $clean = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $text);
        if (preg_match('/^.{0,' . self::TEXT_CHARACTERS . '}/us', $clean, $start) !== 1) {
            return '(not shown)';
        }

        return $start[0] === $clean ? $clean : $start[0] . ' […]';
    }
}
