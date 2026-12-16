<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Presets;

use OrganiseYou\LlmGateway\Adapter\OpenAiCompatible\ChatCompletionsAdapter;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Preset\Preset;

/**
 * The entry `stackit` of docs/design/adapters.md, section 9, row 16: STACKIT AI Model Serving, open-weight models run
 * by STACKIT behind one OpenAI-compatible address that holds the region `eu01` in its host.
 *
 * The library ships no presets (decision G140). This file is the worked definition the tests prove, written so that
 * a host can copy it as it is. Every value comes from docs/providers/stackit.md (read on 2026-11-27) and the design.
 * A package that copies this file gives it its own namespace.
 */
final readonly class Stackit
{
    /**
     * The options of row 16: what no page of the provider documents is reported as the value that cannot fail
     * (design section 6.3): no named tool forced, no parallel calls promised, a structured answer asked for in the
     * system text, a stream emulated by one plain request, and a stream that is not asked for its usage.
     */
    public const array OPTIONS = [
        'named_tool_choice' => 'unsupported',
        'parallel_tool_calls' => 'none',
        'structured_output' => 'emulated',
        'streaming' => 'emulated',
        'stream_usage' => 'unasked',
    ];

    public static function preset(): Preset
    {
        return new Preset(
            id: 'stackit',
            label: 'STACKIT',
            description: 'STACKIT AI Model Serving: open-weight models that STACKIT runs and shares among its customers, at one address in region eu01; you need an AI Model Serving auth token, made in the STACKIT portal in your project under "AI Model Serving" with "Create token", which is shown once and expires only if you gave it a lifetime, and a model id as STACKIT lists it, for example openai/gpt-oss-120b.',
            adapter: ChatCompletionsAdapter::class,
            baseUrlRule: BaseUrlRule::Fixed,
            defaultBaseUrl: 'https://api.openai-compat.model-serving.eu01.onstackit.cloud/v1',
            credentialKinds: [CredentialKind::BearerKey],
            keyHeader: null,
            fields: [],
            dataLocation: 'Region eu01, whose code the address holds; the platform\'s region page says "STACKIT hosts all regions exclusively in Germany (eu01) and Austria (eu02).", which places eu01 in Germany; no page of AI Model Serving itself names the country.',
            dataLocationSource: 'https://docs.stackit.cloud/platform/regions/',
            sendsNoStoreOption: false,
            adapterOptions: self::OPTIONS,
            storageNote: 'No request option, because nothing is stored: "We do not store any customer data from the requests." and "We do not train any models using your data."; how long operational logs or usage counts are kept is not stated.',
            storageNoteSource: 'https://docs.stackit.cloud/products/data-and-ai/ai-model-serving/faq/',
        );
    }
}
