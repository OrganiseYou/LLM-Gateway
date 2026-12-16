<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Presets;

use OrganiseYou\LlmGateway\Adapter\OpenAiResponses\ResponsesAdapter;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Preset\Preset;

/**
 * The entry `grok` of docs/design/adapters.md, section 9, row 17: xAI's API at its global address, on the Responses
 * adapter (decision G59, decided (a)).
 *
 * The library ships no presets (decision G140). This file is the worked definition the tests prove, written so that
 * a host can copy it as it is. Every value comes from docs/providers/grok.md (read on 2026-11-27, its section "The
 * Responses format" on 2026-12-16) and the design. A package that copies this file gives it its own namespace.
 */
final readonly class Grok
{
    /**
     * The options of row 17 (4.4.1): no `strict` on a tool, because none is documented and tool arguments are
     * "implicitly always `true`"; none on `text.format`, shown only in SDK examples; and tools together with a
     * response format, which the provider's structured-output guide sends in one request (decisions G172, G180).
     */
    public const array OPTIONS = [
        'tool_strict' => 'omit',
        'json_schema_strict' => 'omit',
        'tools_with_structured_output' => 'native',
    ];

    public static function preset(): Preset
    {
        return new Preset(
            id: 'grok',
            label: 'Grok (xAI)',
            description: 'Grok through xAI\'s API at its global address, in the Responses format; you need an API key of your team, made on the "API Keys" page of the xAI Console (console.x.ai).',
            adapter: ResponsesAdapter::class,
            baseUrlRule: BaseUrlRule::Fixed,
            defaultBaseUrl: 'https://api.x.ai/v1',
            credentialKinds: [CredentialKind::BearerKey],
            keyHeader: null,
            fields: [],
            dataLocation: 'No processing location is promised on this address: "SpaceXSI may route requests between regions for capacity or reliability, so the processing location is not guaranteed."; xAI documents no EU address and no EU processing option (condensed reading).',
            dataLocationSource: 'https://docs.x.ai/developers/regions',
            sendsNoStoreOption: true,
            adapterOptions: self::OPTIONS,
            storageNote: 'The request option store: false is sent on every request, which keeps the request and the answer from being stored "for later retrieval" (xAI\'s Responses reference); it does not end the abuse auditing: "all API requests and responses are stored on our servers (encrypted at rest) for 30 days" and then deleted, and only Zero Data Retention, a setting of the whole team that a team admin switches on in the xAI Console, ends that storage; "SpaceXSI never trains on your API inputs or outputs without your explicit permission." (condensed reading).',
            storageNoteSource: 'https://docs.grok.com/developers/faq/security',
        );
    }
}
