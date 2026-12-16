<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Presets;

use OrganiseYou\LlmGateway\Adapter\OpenAiCompatible\ChatCompletionsAdapter;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Preset\ModelOverride;
use OrganiseYou\LlmGateway\Preset\Preset;

/**
 * The entry `kimi` of docs/design/adapters.md, section 9, row 18: the international platform of Kimi (Moonshot AI).
 * A second entry, `kimi-cn`, is the platform for mainland China: another host, another company and another law, so
 * one address cannot state the data location of both (decision G73), and a setting must never choose the host (G43).
 * Keys of the two platforms are not shared; a 401 is never a reason to try the other host.
 *
 * The library ships no presets (decision G140). This file is the worked definition the tests prove, written so that
 * a host can copy it as it is. Every value comes from docs/providers/kimi.md (read on 2026-11-27) and the design.
 * A package that copies this file gives it its own namespace.
 */
final readonly class Kimi
{
    /**
     * The options of row 18: no temperature, which is fixed per model; one named tool forced as "required" with only
     * that tool, because the named-function form fails while thinking is on; `strict: false` on tools and on a
     * response format, because the schema dialect is the provider's own and unpublished; an empty string as the
     * content of an assistant message with only tool calls; the reasoning beside an answer sent back with it; and,
     * by decision G280, a stream that is complete only with its closing line `data: [DONE]`.
     */
    /**
     * The deprecated models on which `tool_choice: "required"` "returns an error" (docs/providers/kimi.md, "What a
     * request can do", and the table under "Temperature and the other sampling fields"): no tool can be forced on
     * them. Each id is exact, without `*`. Decision G282.
     */
    public const array WITHOUT_FORCED_TOOL_CALL = ['kimi-k2.6', 'kimi-k2.7-code', 'kimi-k2.7-code-highspeed'];

    public const array OPTIONS = [
        'temperature' => 'not_accepted',
        'named_tool_choice' => 'required_single',
        'tool_strict' => 'false',
        'json_schema_strict' => 'false',
        'assistant_content_without_text' => 'empty_string',
        'reasoning_carrier' => 'message_field',
        'stream_end' => 'done_line',
    ];

    public static function preset(): Preset
    {
        return new Preset(
            id: 'kimi',
            label: 'Kimi (Moonshot AI), international',
            description: 'Kimi\'s international platform (platform.kimi.ai), "For users outside mainland China"; you need an API key made on the API Keys page of its console, and the account needs a top-up before the current models work; a key of the platform for mainland China does not work here.',
            adapter: ChatCompletionsAdapter::class,
            baseUrlRule: BaseUrlRule::Fixed,
            defaultBaseUrl: 'https://api.moonshot.ai/v1',
            credentialKinds: [CredentialKind::BearerKey],
            keyHeader: null,
            fields: [],
            dataLocation: 'Not stated by the provider for the API: the privacy policy of the international platform names no country and says only "Your information may be transferred to and stored on servers located outside of your country of residence."; the terms of service are with Moonshot AI PTE. LTD. under Singapore law, and no statement of processing in the EU was found (condensed reading).',
            dataLocationSource: 'https://platform.kimi.ai/docs/agreement/userprivacy.md',
            sendsNoStoreOption: false,
            adapterOptions: self::OPTIONS,
            modelOverrides: array_map(
                fn(string $model): ModelOverride => new ModelOverride($model, ['forced_tool_call' => 'none']),
                self::WITHOUT_FORCED_TOOL_CALL,
            ),
            storageNote: 'No request option against storing: zero data retention is "a data protection mode available to enterprise customers", arranged through sales, and how long requests are kept without it is not stated; the terms of service say "Customer Content may be used for the foregoing purposes", which include improving the services, unless otherwise agreed in writing, so training is not documented as off by default (condensed reading).',
            storageNoteSource: 'https://platform.kimi.ai/docs/guide/zero-data-retention.md',
        );
    }
}
