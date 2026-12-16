<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Adapter\OpenAiCompatible;

use SensitiveParameter;

/**
 * Cuts one leading block of reasoning, `<think>…</think>`, from the text of an answer, for a server that writes its
 * reasoning into the text (the option `inline_reasoning: strip`).
 *
 * Two ways a text can begin with such a block. (1) The text begins, after white space, with the opening mark: the
 * block is cut when it is closed; a text that opens a block and never closes it is left as it is. (2) The server's
 * chat template wrote the opening mark into the prompt, so the text begins inside the block, without it: the text up
 * to the first closing mark is cut, when that mark comes before any opening mark; a text without a closing mark, or
 * with an opening mark before it, is left as it is. The white space after the block goes with it.
 *
 * Way (2) applies only to an answer that carries no reasoning in a field of its own: a server that moves the
 * reasoning there has taken the block out of the text, and a closing mark left in the text is then words of the
 * answer. Without such a field, an answer whose own words hold a closing mark before any opening mark is cut there.
 *
 * A stream is cut the same way, piece by piece, with feed() and rest(): what a stream gives in pieces is, joined,
 * what stripped() gives of the whole text. A text that begins without the opening mark is held until its closing
 * mark, an opening mark, reasoning in a field of its own, or its end, since until then it may still be inside a block.
 */
final readonly class InlineReasoning
{
    /** Nothing but white space arrived yet, or the start of what may become the opening mark. */
    public const int UNDECIDED = 0;

    /** Inside a block that opened with its mark: nothing is given until it closes. */
    public const int INSIDE = 1;

    /** The block closed: the white space after it is dropped. */
    public const int AFTER = 2;

    /** The text of the answer: every piece is given as it comes. */
    public const int TEXT = 3;

    /** The text began without the opening mark: it may be inside a block the prompt opened, and is held. */
    public const int UNOPENED = 4;

    private const string OPEN = '<think>';

    private const string CLOSE = '</think>';

    private const string WHITE_SPACE = " \t\n\r";

    /**
     * @param bool $reasoningApart whether the answer carries reasoning in a field of its own
     */
    public static function stripped(#[SensitiveParameter] string $text, bool $reasoningApart = false): string
    {
        $from = ltrim($text, self::WHITE_SPACE);
        $closed = strpos($from, self::CLOSE);
        if ($closed === false) {
            return $text;
        }
        if (! str_starts_with($from, self::OPEN)) {
            if ($reasoningApart) {
                return $text;
            }
            // A block the prompt opened ends at the first closing mark, and holds no opening mark of its own.
            $opened = strpos($from, self::OPEN);
            if ($opened !== false && $opened < $closed) {
                return $text;
            }
        }

        return ltrim(substr($from, $closed + strlen(self::CLOSE)), self::WHITE_SPACE);
    }

    /**
     * Takes the next piece of a streamed text.
     *
     * @param int $state where the stream is: one of the constants; UNDECIDED at the start
     * @param string $held what arrived and was not given yet
     * @param bool $reasoningApart whether reasoning in a field of its own arrived in the stream so far
     * @return array{int, string, string} the new state, what is held now, and the text to give now (may be empty)
     */
    public static function feed(
        int $state,
        #[SensitiveParameter]
        string $held,
        #[SensitiveParameter]
        string $piece,
        bool $reasoningApart = false,
    ): array {
        if ($state === self::TEXT) {
            return [self::TEXT, '', $piece];
        }
        if ($state === self::UNOPENED && $reasoningApart) {
            // The reasoning came in its own field: the held text is the answer as it stands.
            return [self::TEXT, '', $held . $piece];
        }
        if ($state === self::AFTER) {
            $piece = ltrim($piece, self::WHITE_SPACE);

            return [$piece === '' ? self::AFTER : self::TEXT, '', $piece];
        }

        // Only what is new is searched, with the few bytes before it that a mark could have begun in: a long block
        // costs its own length once, however many pieces it arrives in.
        $before = strlen($held);
        $held .= $piece;

        if ($state === self::UNDECIDED) {
            // All that was held is white space and at most the first bytes of the opening mark.
            $from = max(0, $before - strlen(self::OPEN));
            $from += strspn($held, self::WHITE_SPACE, $from);
            $probe = substr($held, $from, strlen(self::OPEN));

            if (strlen($probe) < strlen(self::OPEN) && str_starts_with(self::OPEN, $probe)) {
                return [self::UNDECIDED, $held, ''];
            }
            if ($probe === self::OPEN) {
                // The block begins here: its end is looked for from here on.
                $state = self::INSIDE;
                $before = $from + strlen(self::CLOSE);
            } elseif ($reasoningApart) {
                // The text begins here, and the reasoning came in its own field: no block is in the text.
                return [self::TEXT, '', $held];
            } else {
                // The text begins here, perhaps inside a block: both marks are looked for from here on.
                $state = self::UNOPENED;
                $before = $from + strlen(self::CLOSE);
            }
        }

        $closed = strpos($held, self::CLOSE, max(0, $before - strlen(self::CLOSE)));
        if ($state === self::UNOPENED) {
            $opened = strpos($held, self::OPEN, max(0, $before - strlen(self::CLOSE)));
            if ($opened !== false && ($closed === false || $opened < $closed)) {
                return [self::TEXT, '', $held];
            }
        }
        if ($closed === false) {
            return [$state, $held, ''];
        }

        $after = ltrim(substr($held, $closed + strlen(self::CLOSE)), self::WHITE_SPACE);

        return [$after === '' ? self::AFTER : self::TEXT, '', $after];
    }

    /**
     * What is still to give when the stream ends: what was held while it could become a block and did not.
     */
    public static function rest(
        int $state,
        #[SensitiveParameter]
        string $held,
    ): string {
        return $state === self::UNDECIDED || $state === self::INSIDE || $state === self::UNOPENED ? $held : '';
    }
}
