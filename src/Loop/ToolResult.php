<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Loop;

use OrganiseYou\LlmGateway\Contract\InvalidValue;

/**
 * What a tool gave: the text the model reads as the tool message, and whether it is an error.
 */
final readonly class ToolResult
{
    /**
     * @param string $text valid UTF-8; may be empty. Sent to the model as the tool message
     * @param bool $isError shown in the events; not sent apart, as a tool message has no error flag
     */
    public function __construct(
        public string $text,
        public bool $isError,
    ) {
        if (preg_match('//u', $text) !== 1) {
            throw new InvalidValue('The text of a tool result must be valid UTF-8.');
        }
    }

    public static function success(string $text): self
    {
        return new self($text, false);
    }

    public static function error(string $text): self
    {
        return new self($text, true);
    }
}
