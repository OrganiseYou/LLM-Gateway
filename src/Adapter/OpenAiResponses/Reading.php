<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Adapter\OpenAiResponses;

use OrganiseYou\LlmGateway\Contract\FinishReason;
use OrganiseYou\LlmGateway\Contract\ToolCall;
use OrganiseYou\LlmGateway\Contract\Usage;
use SensitiveParameter;

/**
 * The tolerant reading of the items of an answer in the Responses format, the same for a whole response and for a
 * stream (`docs/design/adapters.md`, 4.4.3; decision G179). A field that is missing, null or of another type than
 * expected is read as "not there": nothing here throws.
 *
 * @internal
 */
final readonly class Reading
{
    private const string NOT_AN_OBJECT = 'the arguments are not a JSON object';

    private const string NUMBERED_NAMES = 'the names of the arguments are the numbers of a list';

    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR;

    /** The two type words of an assistant message item: the reference of one provider uses both. */
    private const array MESSAGE_TYPES = ['message', 'output_message'];

    /**
     * The value under a name when it is a string, otherwise an empty string.
     *
     * @param array<mixed> $holder
     */
    public static function string(#[SensitiveParameter] array $holder, string $name): string
    {
        return is_string($holder[$name] ?? null) ? $holder[$name] : '';
    }

    /**
     * The value under a name when it is an object or a list, otherwise an empty array.
     *
     * @param array<mixed> $holder
     * @return array<mixed>
     */
    public static function members(#[SensitiveParameter] array $holder, string $name): array
    {
        return is_array($holder[$name] ?? null) ? $holder[$name] : [];
    }

    /**
     * The entries of a list under a name; an object or anything else under it is no list.
     *
     * @param array<mixed> $holder
     * @return list<mixed>
     */
    public static function list(#[SensitiveParameter] array $holder, string $name): array
    {
        $value = $holder[$name] ?? null;

        return is_array($value) && array_is_list($value) ? $value : [];
    }

    /**
     * Whether an entry of the output is an assistant message item: `message` or `output_message`, with the role
     * `assistant` or without a role.
     */
    public static function isMessage(#[SensitiveParameter] mixed $item): bool
    {
        return is_array($item)
            && in_array($item['type'] ?? null, self::MESSAGE_TYPES, true)
            && in_array($item['role'] ?? 'assistant', ['assistant'], true);
    }

    /**
     * Whether an entry of the output is a function call item.
     */
    public static function isCall(#[SensitiveParameter] mixed $item): bool
    {
        return is_array($item) && ($item['type'] ?? null) === 'function_call';
    }

    /**
     * What one message item says: the `text` of its `output_text` parts joined, whether it holds a `refusal` part
     * (also one with an empty text: the part is the sign), and the texts of its refusal parts joined.
     *
     * @param array<mixed> $item
     * @return array{string, bool, string} the text, whether it refuses, the refusal text
     */
    public static function message(#[SensitiveParameter] array $item): array
    {
        $text = '';
        $refused = false;
        $refusal = '';
        foreach (self::list($item, 'content') as $part) {
            if (! is_array($part)) {
                continue;
            }
            $type = $part['type'] ?? null;
            if ($type === 'output_text') {
                $text .= self::string($part, 'text');
            } elseif ($type === 'refusal') {
                $refused = true;
                $refusal .= self::string($part, 'refusal');
            }
        }

        return [$text, $refused, $refusal];
    }

    /**
     * What the message items of an output list say together: the text of every `output_text` part joined in order
     * without a separator, and, when there is none and a refusal part exists, the refusal texts joined.
     *
     * @param list<mixed> $items
     * @return array{string, bool} the text of the answer, and whether it holds a refusal part
     */
    public static function text(#[SensitiveParameter] array $items): array
    {
        $text = '';
        $refused = false;
        $refusal = '';
        foreach ($items as $item) {
            if (! self::isMessage($item)) {
                continue;
            }
            /** @var array<mixed> $item */
            [$itemText, $itemRefused, $itemRefusal] = self::message($item);
            $text .= $itemText;
            $refused = $refused || $itemRefused;
            $refusal .= $itemRefusal;
        }

        return [$text === '' ? $refusal : $text, $refused];
    }

    /**
     * The id of a call item: its `call_id` when it is a string that is not empty; otherwise `call_<position>`. Either
     * gets `_2`, `_3`, … after it when an earlier call of the answer has that id already, so every call of an answer
     * has its own id, in a whole answer and in a stream alike (as G123 (6) does for the Chat v2 adapter).
     *
     * @param array<mixed> $item a function call item
     * @param int $position the place of the call among the calls of the answer, from 0
     * @param array<array-key, true> $taken the ids of the earlier calls, as the names of a set: asking it costs the
     *                                      same however many calls an answer holds
     */
    public static function idOf(#[SensitiveParameter] array $item, int $position, #[SensitiveParameter] array $taken): string
    {
        $given = self::string($item, 'call_id');
        $base = $given !== '' ? $given : 'call_' . $position;

        $id = $base;
        for ($suffix = 2; isset($taken[$id]); $suffix++) {
            $id = $base . '_' . $suffix;
        }

        return $id;
    }

    /**
     * The name of a call item; an empty string when it has none that is a string.
     *
     * @param array<mixed> $item
     */
    public static function nameOf(#[SensitiveParameter] array $item): string
    {
        return self::string($item, 'name');
    }

    /**
     * The usage of a response object, or null when it reports none: `usage.input_tokens` and
     * `usage.output_tokens`, each only when it is a whole number of 0 or more. Nothing is added up.
     *
     * @param array<mixed> $response
     */
    public static function usage(#[SensitiveParameter] array $response): ?Usage
    {
        $usage = $response['usage'] ?? null;
        if (! is_array($usage)) {
            return null;
        }

        $input = is_int($usage['input_tokens'] ?? null) && $usage['input_tokens'] >= 0 ? $usage['input_tokens'] : null;
        $output = is_int($usage['output_tokens'] ?? null) && $usage['output_tokens'] >= 0 ? $usage['output_tokens'] : null;

        return $input === null && $output === null ? null : new Usage($input, $output);
    }

    /**
     * The status of a response object: its word, `completed` when it has none (one provider documents only three
     * words), and an empty string for a value that is no word.
     *
     * @param array<mixed> $response
     */
    public static function status(#[SensitiveParameter] array $response): string
    {
        $status = $response['status'] ?? null;
        if ($status === null) {
            return 'completed';
        }

        return is_string($status) ? $status : '';
    }

    /**
     * The reason an incomplete response gives, or null.
     *
     * @param array<mixed> $response
     */
    public static function incompleteReason(#[SensitiveParameter] array $response): ?string
    {
        $reason = self::members($response, 'incomplete_details')['reason'] ?? null;

        return is_string($reason) && $reason !== '' ? $reason : null;
    }

    /**
     * What the end of an answer means, in this order: an answer with tool calls ends for them unless it was cut
     * off; `incomplete` for `max_output_tokens` is cut off and for `content_filter` withheld; a refusal part is a
     * refusal; `incomplete` for any other or no reason is "other"; `completed` is a stop; any other word is "other".
     * Asked only for a status that is not thrown (failed, cancelled, in_progress, queued).
     */
    public static function finishReason(string $status, ?string $incompleteReason, bool $hasToolCalls, bool $refused): FinishReason
    {
        $incomplete = $status === 'incomplete';
        $cutOff = $incomplete && $incompleteReason === 'max_output_tokens';

        return match (true) {
            $cutOff => FinishReason::Length,
            $hasToolCalls => FinishReason::ToolCalls,
            $incomplete && $incompleteReason === 'content_filter' => FinishReason::ContentFilter,
            $refused => FinishReason::Refusal,
            $status === 'completed' => FinishReason::Stop,
            default => FinishReason::Other,
        };
    }

    /**
     * A tool call from what a server wrote. The arguments are a string that holds a JSON object, or an object; a
     * missing value, and anything else, is a call whose arguments cannot be read, which is a value and not an
     * error. Nothing more is checked: a whole number that arrives as a string stays a string.
     *
     * @param string $id not empty
     * @param mixed $arguments as they arrived: a string, a decoded object, null when there were none, or anything else
     */
    public static function toolCall(
        #[SensitiveParameter]
        string $id,
        #[SensitiveParameter]
        string $name,
        #[SensitiveParameter]
        mixed $arguments,
    ): ToolCall {
        if (is_string($arguments)) {
            // Decoded twice: as objects to see that the text is an object and not a list, as arrays for the caller.
            $decoded = is_object(json_decode($arguments, false)) ? json_decode($arguments, true) : null;

            return is_array($decoded)
                ? self::readable($id, $name, $decoded, $arguments)
                : ToolCall::unreadable($id, $name, self::NOT_AN_OBJECT, $arguments);
        }
        if ($arguments === []) {
            // A decoded body cannot tell an empty object from an empty list: an empty map of arguments it is.
            return ToolCall::decoded($id, $name, [], '{}');
        }

        $raw = $arguments === null ? '' : (string) json_encode($arguments, self::JSON);

        return is_array($arguments) && ! array_is_list($arguments)
            ? self::readable($id, $name, $arguments, $raw)
            : ToolCall::unreadable($id, $name, self::NOT_AN_OBJECT, $raw);
    }

    /**
     * A call with the arguments of a JSON object. PHP keeps the names "0", "1", … of an object as the numbers of a
     * list, and a tool call cannot hold a list: such arguments are given as they arrived, as not readable.
     *
     * @param array<mixed> $arguments the members of a JSON object
     */
    private static function readable(
        #[SensitiveParameter]
        string $id,
        #[SensitiveParameter]
        string $name,
        #[SensitiveParameter]
        array $arguments,
        #[SensitiveParameter]
        string $raw,
    ): ToolCall {
        if ($arguments !== [] && array_is_list($arguments)) {
            return ToolCall::unreadable($id, $name, self::NUMBERED_NAMES, $raw);
        }

        /** @var array<string, mixed> $arguments */
        return ToolCall::decoded($id, $name, $arguments, $raw);
    }
}
