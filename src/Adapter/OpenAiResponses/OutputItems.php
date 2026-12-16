<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Adapter\OpenAiResponses;

use OrganiseYou\LlmGateway\Adapter\Shared\RawJson;
use OrganiseYou\LlmGateway\Contract\ToolCall;
use SensitiveParameter;
use stdClass;

/**
 * The `output` list of a response, kept as the opaque part of its answer and sent back in place of the assistant
 * message it came with (`docs/design/adapters.md`, 4.4.4; decision G175). All three providers of the format ask a
 * stateless caller for every item of each output back, in its order and unchanged: reasoning items with their
 * encrypted content, messages with their phase, function calls with their ids.
 *
 * The list is kept as JSON text in one spelling (RawJson::plain()), never as decoded values, so what goes back is
 * what came. Only a list whose every item is one of three kinds, with exactly the members of 4.4.4 and of the type
 * listed there, is kept; anything else (another kind of item, another member, an annotation, a name twice in an
 * object or in an argument text) means nothing is kept. The text and the calls of the answer are read all the same.
 *
 * A list is measured as text before anything decodes it or cuts it, in both directions, with the limits of an
 * opaque part: at most 1 MiB, and at most 10,000 objects and lists outside strings. Sealed as one string, the list
 * is one string to the adapter base, which cannot count for it. A stream counts per done item, exactly as the bytes
 * and the containers of the joined list will be, and lets the list go as soon as it passes a limit.
 *
 * @phpstan-type Pieces array{items: array<int, string>, bytes: int, containers: int, open: bool, reasoning: int, calls: int, phased: int}
 *
 * @internal
 */
final readonly class OutputItems
{
    /** The most bytes of a list that is kept: the limit of an opaque part. */
    public const int LIMIT_BYTES = 1_048_576;

    /** The most objects and lists in a list that is kept: the limit of an opaque part. */
    public const int LIMIT_CONTAINERS = 10_000;

    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * The list as it is kept and as it is sent back: in one spelling, and only when it is a list, within the
     * limits, with no name twice in any object, and every item fits the rule of 4.4.4. Null for anything else.
     */
    public static function kept(#[SensitiveParameter] string $json): ?string
    {
        // Measured as text first: what follows decodes it and makes a string per item.
        if (! self::isWithinTheLimits($json)) {
            return null;
        }
        if (! json_validate($json) || ($json[strspn($json, " \t\n\r")] ?? '') !== '[') {
            return null;
        }
        // An object that holds a name twice is read by its last value here and may be read by its first there.
        if (RawJson::hasRepeatedName($json)) {
            return null;
        }

        $list = RawJson::plain($json);
        $items = $list === null ? null : json_decode($list, false);
        if ($list === null || ! is_array($items)) {
            return null;
        }
        foreach ($items as $item) {
            if (! self::fits($item)) {
                return null;
            }
        }

        return $list;
    }

    /**
     * Whether a list, as text, is within the limits of what is kept: its bytes, and its objects and lists.
     */
    public static function isWithinTheLimits(#[SensitiveParameter] string $json): bool
    {
        return strlen($json) <= self::LIMIT_BYTES && RawJson::containers($json, self::LIMIT_CONTAINERS) <= self::LIMIT_CONTAINERS;
    }

    /**
     * Whether an output list holds something that must go back: a reasoning item, a function call, or a message
     * with a phase. Counted per kind: a list of message items without a phase is the text of the answer and
     * nothing more, and has no part.
     *
     * @param list<mixed> $items the decoded list
     */
    public static function holdsWhatGoesBack(#[SensitiveParameter] array $items): bool
    {
        [$reasoning, $calls, $phased] = [0, 0, 0];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $type = $item['type'] ?? null;
            $reasoning += $type === 'reasoning' ? 1 : 0;
            $calls += $type === 'function_call' ? 1 : 0;
            $phased += in_array($type, ['message', 'output_message'], true) && array_key_exists('phase', $item) ? 1 : 0;
        }

        return $reasoning + $calls + $phased > 0;
    }

    /**
     * Whether a kept list says what a message says: the text of its message items (read as a whole answer reads
     * it) is the text of the message, and its function calls are the tool calls of the message, one by one and in
     * order, with the same id and name and the argument text this adapter sends for that call, compared as strings.
     *
     * @param string $kept a list as kept() gives it
     * @param list<ToolCall> $toolCalls
     */
    public static function agrees(
        #[SensitiveParameter]
        string $kept,
        #[SensitiveParameter]
        string $text,
        #[SensitiveParameter]
        array $toolCalls,
    ): bool {
        $items = json_decode($kept, true);
        if (! is_array($items) || ! array_is_list($items)) {
            return false;
        }
        if (Reading::text($items)[0] !== $text) {
            return false;
        }

        $at = 0;
        foreach ($items as $item) {
            if (! Reading::isCall($item)) {
                continue;
            }
            /** @var array<mixed> $item */
            $call = $toolCalls[$at++] ?? null;
            if (! $call instanceof ToolCall
                || Reading::string($item, 'call_id') !== $call->id
                || Reading::string($item, 'name') !== $call->name
                || ! is_string($item['arguments'] ?? null)
                || $item['arguments'] !== self::sentArguments($call)) {
                return false;
            }
        }

        return $at === count($toolCalls);
    }

    /**
     * The text this adapter sends for the arguments of a call that goes back: the raw arguments as they arrived,
     * also when they could not be read; a raw JSON text with a member name twice is not sent as it is but as the
     * decoded arguments written again, or `{}`; a call without raw arguments sends its decoded arguments, or `{}`.
     */
    public static function sentArguments(#[SensitiveParameter] ToolCall $call): string
    {
        $raw = $call->rawArguments;
        if ($raw !== '' && ! (json_validate($raw) && RawJson::hasRepeatedName($raw))) {
            return $raw;
        }
        if ($call->arguments === null || $call->arguments === []) {
            return '{}';
        }

        $written = json_encode($call->arguments, self::JSON);

        return $written === false ? '{}' : $written;
    }

    /**
     * The items of a stream before the first one: none, and an empty list as the count.
     *
     * @return Pieces
     */
    public static function none(): array
    {
        return ['items' => [], 'bytes' => 2, 'containers' => 1, 'open' => true, 'reasoning' => 0, 'calls' => 0, 'phased' => 0];
    }

    /**
     * Adds the finished item of a stream, placed by its output index, in whatever order the items finish. The
     * keeping ends, and every item kept so far is let go, when the index is no whole number of 0 or more, when an
     * item for that index came already, when the item fails the rule, or when the list would then pass a limit.
     * Nothing is kept after that. A gap is found when the list is written.
     *
     * The count is exact: the bytes the joined list will take (`[`, the items as written, a comma before every
     * later item, `]`) and its objects and lists, each item measured as text before it is decoded.
     *
     * @param Pieces $pieces
     * @param string|null $item the JSON text of the item, cut out of the event; null when there was none or it was
     *                          longer than the limit
     */
    public static function add(#[SensitiveParameter] array &$pieces, #[SensitiveParameter] mixed $outputIndex, #[SensitiveParameter] ?string $item): void
    {
        if (! $pieces['open']) {
            return;
        }

        $placed = is_int($outputIndex) && $outputIndex >= 0 && ! isset($pieces['items'][$outputIndex]);
        $kept = $item !== null && $placed ? self::keptItem($item) : null;
        if ($kept === null) {
            self::letGo($pieces);

            return;
        }

        $bytes = $pieces['bytes'] + strlen($kept) + ($pieces['items'] === [] ? 0 : 1);
        $containers = $pieces['containers'] + RawJson::containers($kept, self::LIMIT_CONTAINERS);
        if ($bytes > self::LIMIT_BYTES || $containers > self::LIMIT_CONTAINERS) {
            self::letGo($pieces);

            return;
        }

        // What it is, counted per kind: whether the list holds something that must go back does not depend on
        // which item came last.
        $decoded = (array) json_decode($kept, true);
        $type = $decoded['type'] ?? null;
        $pieces['items'][(int) $outputIndex] = $kept;
        $pieces['bytes'] = $bytes;
        $pieces['containers'] = $containers;
        $pieces['reasoning'] += $type === 'reasoning' ? 1 : 0;
        $pieces['calls'] += $type === 'function_call' ? 1 : 0;
        $pieces['phased'] += $type !== 'reasoning' && $type !== 'function_call' && array_key_exists('phase', $decoded) ? 1 : 0;
    }

    /**
     * How many finished items of a stream are kept; 0 once the keeping ended.
     *
     * @param Pieces $pieces
     */
    public static function count(#[SensitiveParameter] array $pieces): int
    {
        return count($pieces['items']);
    }

    /**
     * The items of a stream as one list in JSON text, in the order of their output index, or null when nothing is
     * kept, nothing there must go back, or an index between 0 and the last is missing.
     *
     * @param Pieces $pieces
     */
    public static function written(#[SensitiveParameter] array $pieces): ?string
    {
        if (! $pieces['open'] || $pieces['reasoning'] + $pieces['calls'] + $pieces['phased'] === 0) {
            return null;
        }

        $items = $pieces['items'];
        ksort($items);
        if (array_keys($items) !== range(0, count($items) - 1)) {
            return null;
        }

        return RawJson::list(array_values($items));
    }

    /**
     * One item as it is kept, in one spelling, or null: over a limit as text, a name twice, or not of the rule.
     */
    private static function keptItem(#[SensitiveParameter] string $item): ?string
    {
        if (! self::isWithinTheLimits($item) || ! json_validate($item) || RawJson::hasRepeatedName($item)) {
            return null;
        }

        $plain = RawJson::plain($item);

        return $plain !== null && str_starts_with($plain, '{') && self::fits(json_decode($plain, false)) ? $plain : null;
    }

    /**
     * @param Pieces $pieces
     */
    private static function letGo(#[SensitiveParameter] array &$pieces): void
    {
        $pieces = [...self::none(), 'open' => false];
    }

    /**
     * Whether a decoded item is one of the three kinds that are kept, with exactly the members of 4.4.4, each of
     * the type listed there.
     */
    private static function fits(#[SensitiveParameter] mixed $item): bool
    {
        if (! $item instanceof stdClass) {
            return false;
        }
        $members = get_object_vars($item);

        return match ($members['type'] ?? null) {
            'reasoning' => self::isReasoning($members),
            'message', 'output_message' => self::isMessage($members),
            'function_call' => self::isCall($members),
            default => false,
        };
    }

    /**
     * @param array<array-key, mixed> $members
     */
    private static function isReasoning(#[SensitiveParameter] array $members): bool
    {
        return self::hasOnly($members, ['type', 'id', 'summary'], ['content', 'encrypted_content', 'status'])
            && self::isName($members['id'])
            && self::isListOfTexts($members['summary'], 'summary_text')
            && (! array_key_exists('content', $members) || self::isListOfTexts($members['content'], 'reasoning_text'))
            && (! array_key_exists('encrypted_content', $members) || is_string($members['encrypted_content']))
            && self::isStringOrNull($members, 'status');
    }

    /**
     * @param array<array-key, mixed> $members
     */
    private static function isMessage(#[SensitiveParameter] array $members): bool
    {
        if (! self::hasOnly($members, ['type', 'id', 'role', 'content'], ['status', 'phase'])
            || ! self::isName($members['id'])
            || $members['role'] !== 'assistant'
            || ! is_array($members['content'])
            || ! self::isStringOrNull($members, 'status')
            || (array_key_exists('phase', $members) && ! is_string($members['phase']))) {
            return false;
        }

        foreach ($members['content'] as $part) {
            $part = $part instanceof stdClass ? get_object_vars($part) : [];
            $fits = match ($part['type'] ?? null) {
                // No annotation and no log probabilities: this adapter asks for neither and runs no server tool.
                'output_text' => self::hasOnly($part, ['type', 'text', 'annotations'], ['logprobs'])
                    && is_string($part['text'])
                    && $part['annotations'] === []
                    && (! array_key_exists('logprobs', $part) || $part['logprobs'] === []),
                'refusal' => self::hasOnly($part, ['type', 'refusal'], []) && is_string($part['refusal']),
                default => false,
            };
            if (! $fits) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<array-key, mixed> $members
     */
    private static function isCall(#[SensitiveParameter] array $members): bool
    {
        return self::hasOnly($members, ['type', 'call_id', 'name', 'arguments'], ['id', 'status', 'namespace', 'caller', 'async'])
            && self::isName($members['call_id'])
            && self::isName($members['name'])
            && is_string($members['arguments'])
            // An argument text that two readers can read differently is not kept, and not sent back.
            && ! (json_validate($members['arguments']) && RawJson::hasRepeatedName($members['arguments']))
            && (! array_key_exists('id', $members) || self::isName($members['id']))
            && self::isStringOrNull($members, 'status')
            && self::isStringOrNull($members, 'namespace')
            && (! array_key_exists('caller', $members) || $members['caller'] === null)
            && (! array_key_exists('async', $members) || $members['async'] === null || is_bool($members['async']));
    }

    /**
     * Whether the members are the required ones and no others than the optional ones.
     *
     * @param array<array-key, mixed> $members
     * @param list<string> $required
     * @param list<string> $optional
     */
    private static function hasOnly(#[SensitiveParameter] array $members, array $required, array $optional): bool
    {
        foreach ($required as $name) {
            if (! array_key_exists($name, $members)) {
                return false;
            }
        }
        foreach (array_keys($members) as $name) {
            if (! in_array((string) $name, $required, true) && ! in_array((string) $name, $optional, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A list of objects that are exactly `{"type": <the type>, "text": <a string>}`.
     */
    private static function isListOfTexts(#[SensitiveParameter] mixed $list, string $type): bool
    {
        if (! is_array($list)) {
            return false;
        }
        foreach ($list as $entry) {
            $entry = $entry instanceof stdClass ? get_object_vars($entry) : null;
            if ($entry === null || ! self::hasOnly($entry, ['type', 'text'], []) || $entry['type'] !== $type || ! is_string($entry['text'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * A string that is not empty.
     */
    private static function isName(#[SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && $value !== '';
    }

    /**
     * Whether an optional member is absent, a string or null.
     *
     * @param array<array-key, mixed> $members
     */
    private static function isStringOrNull(#[SensitiveParameter] array $members, string $name): bool
    {
        return ! array_key_exists($name, $members) || $members[$name] === null || is_string($members[$name]);
    }
}
