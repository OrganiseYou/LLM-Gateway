<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Adapter\OpenAiCompatible\InlineReasoning;

// The option `inline_reasoning: strip` on its own: the whole text, and the same text in pieces, cut at every place.

/**
 * The text a stream gives when it arrives in these pieces.
 *
 * @param list<string> $pieces
 * @param bool $reasoningApart whether reasoning in a field of its own arrived before the text
 */
function inlineReasoningStreamed(array $pieces, bool $reasoningApart = false): string
{
    $state = InlineReasoning::UNDECIDED;
    $held = '';
    $given = '';
    foreach ($pieces as $piece) {
        [$state, $held, $out] = InlineReasoning::feed($state, $held, $piece, $reasoningApart);
        $given .= $out;
    }

    return $given . InlineReasoning::rest($state, $held);
}

/**
 * @return array<string, array{string, string}> the text and what is left of it
 */
function inlineReasoningTexts(): array
{
    return [
        'a block that opens with its mark' => ["<think>\nA thought.\n</think>\n\nHello.", 'Hello.'],
        'a block that opens with its mark, after white space' => ["\n <think>A thought.</think> Hello.", 'Hello.'],
        'a block the prompt opened' => ["A thought.\n</think>\n\nHello.", 'Hello.'],
        'a block the prompt opened, after white space' => ["\n\tA thought.</think>Hello.", 'Hello.'],
        'a block the prompt opened, empty' => ['</think>Hello.', 'Hello.'],
        'a block the prompt opened, and nothing after it' => ["A thought.</think>\n", ''],
        'only the first closing mark ends a block the prompt opened' => ['A.</think>B.</think>C.', 'B.</think>C.'],
        'only the first block is cut' => ['<think>one</think><think>two</think>Hello.', '<think>two</think>Hello.'],
        'no mark at all' => ['Hello, how are you?', 'Hello, how are you?'],
        'white space only' => ["  \n", "  \n"],
        'nothing' => ['', ''],
        'an opening mark that never closes' => ['<think>A thought without an end', '<think>A thought without an end'],
        'an opening mark later, and its closing mark' => ['Hello. <think>later</think> bye.', 'Hello. <think>later</think> bye.'],
        'an opening mark later, never closed' => ['Hello. <think>later', 'Hello. <think>later'],
        'a text that only begins like the mark' => ['<thing>Hello.</thing>', '<thing>Hello.</thing>'],
        'a closing mark that is not whole' => ['A thought.</think Hello.', 'A thought.</think Hello.'],
    ];
}

describe('the whole text', function (): void {
    it('is cut as the option says', function (string $text, string $left): void {
        expect(InlineReasoning::stripped($text))->toBe($left);
    })->with(inlineReasoningTexts());
});

describe('a stream', function (): void {
    it('gives, joined, what the whole text gives, wherever it is cut in two', function (string $text, string $left): void {
        for ($at = 0; $at <= strlen($text); $at++) {
            expect(inlineReasoningStreamed([substr($text, 0, $at), substr($text, $at)]))->toBe($left, 'cut at ' . $at);
        }
    })->with(inlineReasoningTexts());

    it('gives, joined, what the whole text gives, one byte at a time', function (string $text, string $left): void {
        expect(inlineReasoningStreamed(str_split($text)))->toBe($left);
    })->with(inlineReasoningTexts());

    it('gives the text after a block the prompt opened as it comes, once the block is closed', function (): void {
        [$state, $held, $out] = InlineReasoning::feed(InlineReasoning::UNDECIDED, '', 'A thought.');
        expect([$state, $out])->toBe([InlineReasoning::UNOPENED, '']);

        [$state, $held, $out] = InlineReasoning::feed($state, $held, "</think>\n");
        expect([$state, $held, $out])->toBe([InlineReasoning::AFTER, '', '']);

        [$state, $held, $out] = InlineReasoning::feed($state, $held, 'Hel');
        expect([$state, $out])->toBe([InlineReasoning::TEXT, 'Hel']);

        [, , $out] = InlineReasoning::feed($state, $held, 'lo.');
        expect($out)->toBe('lo.');
    });

    it('holds a text without an opening mark until its end, and then gives all of it', function (): void {
        [$state, $held, $out] = InlineReasoning::feed(InlineReasoning::UNDECIDED, '', 'Hello, ');
        [$state, $held, $more] = InlineReasoning::feed($state, $held, 'there.');

        expect($out . $more)->toBe('')
            ->and(InlineReasoning::rest($state, $held))->toBe('Hello, there.');
    });

    it('gives the held text at once when an opening mark comes before any closing mark', function (): void {
        [$state, $held] = InlineReasoning::feed(InlineReasoning::UNDECIDED, '', 'Hello. ');
        [$state, $held, $out] = InlineReasoning::feed($state, $held, '<think>');

        expect([$state, $held, $out])->toBe([InlineReasoning::TEXT, '', 'Hello. <think>']);
    });
});

describe('an answer that carries its reasoning in a field of its own', function (): void {
    // The sentence of the review: an answer that only mentions the closing mark.
    $mentions = 'Close the block with </think> and the parser moves the trace aside.';

    it('keeps a text that mentions the closing mark, whole and at every split of a stream', function () use ($mentions): void {
        expect(InlineReasoning::stripped($mentions, true))->toBe($mentions);
        for ($at = 0; $at <= strlen($mentions); $at++) {
            expect(inlineReasoningStreamed([substr($mentions, 0, $at), substr($mentions, $at)], true))->toBe($mentions, 'cut at ' . $at);
        }
        expect(inlineReasoningStreamed(str_split($mentions), true))->toBe($mentions);
    });

    it('cuts the same text up to the closing mark when no reasoning came in a field of its own', function () use ($mentions): void {
        expect(InlineReasoning::stripped($mentions))->toBe('and the parser moves the trace aside.')
            ->and(inlineReasoningStreamed(str_split($mentions)))->toBe('and the parser moves the trace aside.');
    });

    it('gives, joined, what the whole text gives, wherever it is cut in two', function (string $text): void {
        $left = InlineReasoning::stripped($text, true);
        for ($at = 0; $at <= strlen($text); $at++) {
            expect(inlineReasoningStreamed([substr($text, 0, $at), substr($text, $at)], true))->toBe($left, 'cut at ' . $at);
        }
        expect(inlineReasoningStreamed(str_split($text), true))->toBe($left);
    })->with(fn(): array => array_map(fn(array $case): array => [$case[0]], inlineReasoningTexts()));

    it('still cuts a block that opens with its mark', function (): void {
        expect(InlineReasoning::stripped("<think>A thought.</think>\nHello.", true))->toBe('Hello.')
            ->and(inlineReasoningStreamed(['<think>A tho', 'ught.</think>', "\nHello."], true))->toBe('Hello.');
    });

    it('gives a text that begins without the opening mark as it comes, not at the end', function (): void {
        [$state, $held, $out] = InlineReasoning::feed(InlineReasoning::UNDECIDED, '', 'Hello, ', true);
        [$state, $held, $more] = InlineReasoning::feed($state, $held, 'there.', true);

        expect([$out, $more, $state, $held])->toBe(['Hello, ', 'there.', InlineReasoning::TEXT, '']);
    });

    it('releases the held text as it stands when the reasoning field arrives after it', function (): void {
        [$state, $held, $out] = InlineReasoning::feed(InlineReasoning::UNDECIDED, '', 'Hello, ');
        [$state, $held, $more] = InlineReasoning::feed($state, $held, '', true);

        expect([$out, $more, $state, $held])->toBe(['', 'Hello, ', InlineReasoning::TEXT, '']);
    });
});
