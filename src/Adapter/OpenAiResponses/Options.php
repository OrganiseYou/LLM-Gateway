<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Adapter\OpenAiResponses;

use OrganiseYou\LlmGateway\Contract\InvalidValue;
use SensitiveParameter;

/**
 * The options of the Responses adapter as they are for one model, read once and checked against their lists. The
 * names and the values are those of the adapter map (`docs/design/adapters.md`, 4.4.1; decision G172):
 *
 * - `tool_strict` (`when_fits`, `false`, `omit`): the `strict` of every function tool;
 * - `json_schema_strict` (`when_fits`, `false`, `omit`): the `strict` of `text.format`;
 * - `strict_subset` (`standard`, `narrow`): which documented subset `when_fits` tests;
 * - `max_output_tokens_minimum` (a whole number of 1 or more, default 1): a neutral maximum below it is refused.
 *
 * Beside them the ten capability options every adapter reads; `forced_tool_call` may not be `emulated` here,
 * which the adapter checks. An option that is left out has its default. The word `false` may be written as the
 * string or as the boolean.
 *
 * What is not an option, on purpose (G171): `store: false`, the `include` value, the fields that are never sent,
 * and the reading of every documented shape. An option there could only make a request store or keep state, or
 * fail to read what a provider documents.
 *
 * @internal
 */
final readonly class Options
{
    /** The options whose value is one word of a list, the default first. */
    private const array WORDS = [
        'tool_strict' => ['when_fits', 'false', 'omit'],
        'json_schema_strict' => ['when_fits', 'false', 'omit'],
        'strict_subset' => ['standard', 'narrow'],
    ];

    private const string MINIMUM = 'max_output_tokens_minimum';

    /** The capability options every adapter reads; the adapter base checks their values. */
    private const array CAPABILITY_OPTIONS = [
        'tool_calling', 'forced_tool_call', 'parallel_tool_calls', 'structured_output', 'tools_with_structured_output',
        'streaming', 'model_listing', 'temperature', 'single_tool_call', 'context_length',
    ];

    public StrictFlag $toolStrict;

    public StrictFlag $schemaStrict;

    /** Whether `when_fits` tests the narrower of the two documented subsets. */
    public bool $narrowSubset;

    /** The least maximum of output tokens the provider takes. */
    public int $leastOutputTokens;

    /**
     * @param array<string, bool|int|string> $options the adapter options of a preset, as they are for one model
     * @throws InvalidValue when an option has a name this adapter does not know or holds a value outside its list;
     *                      ask hasAnUnknownOption() and optionOutsideItsList() first
     */
    public function __construct(array $options)
    {
        if (self::hasAnUnknownOption($options)) {
            throw new InvalidValue('The options hold a name the Responses adapter does not know.');
        }
        $wrong = self::optionOutsideItsList($options);
        if ($wrong !== null) {
            throw new InvalidValue('The option ' . $wrong . ' has a value outside its list.');
        }

        $this->toolStrict = StrictFlag::from(self::word($options, 'tool_strict'));
        $this->schemaStrict = StrictFlag::from(self::word($options, 'json_schema_strict'));
        $this->narrowSubset = self::word($options, 'strict_subset') === 'narrow';
        $minimum = $options[self::MINIMUM] ?? 1;
        $this->leastOutputTokens = is_int($minimum) ? $minimum : 1;
    }

    /**
     * The name of the first of the adapter's own options that holds a value outside its list, or null. Only the
     * name: the value is never repeated. The value of a capability option is the adapter base's to judge, except
     * `forced_tool_call: emulated`, which the adapter refuses itself.
     *
     * @param array<string, bool|int|string> $options
     */
    public static function optionOutsideItsList(array $options): ?string
    {
        foreach (self::WORDS as $name => $words) {
            if (array_key_exists($name, $options) && self::wordOf($options[$name], $words) === null) {
                return $name;
            }
        }
        if (array_key_exists(self::MINIMUM, $options) && (! is_int($options[self::MINIMUM]) || $options[self::MINIMUM] < 1)) {
            return self::MINIMUM;
        }

        return null;
    }

    /**
     * Whether the options hold a name this adapter does not know: neither its own nor a capability option. A name
     * that is written wrongly would otherwise leave its option at the default without a word.
     *
     * @param array<string, bool|int|string> $options
     */
    public static function hasAnUnknownOption(array $options): bool
    {
        foreach (array_keys($options) as $name) {
            if (! isset(self::WORDS[$name]) && $name !== self::MINIMUM && ! in_array($name, self::CAPABILITY_OPTIONS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, bool|int|string> $options
     */
    private static function word(array $options, string $name): string
    {
        $words = self::WORDS[$name];

        return array_key_exists($name, $options) ? (self::wordOf($options[$name], $words) ?? $words[0]) : $words[0];
    }

    /**
     * The value as a word of the list, or null when it is none. The boolean false stands for the word `false`.
     *
     * @param list<string> $words
     */
    private static function wordOf(#[SensitiveParameter] bool|int|string $value, array $words): ?string
    {
        if ($value === false) {
            $value = 'false';
        }

        return is_string($value) && in_array($value, $words, true) ? $value : null;
    }
}
