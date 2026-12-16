<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Presets;

use OrganiseYou\LlmGateway\Adapter\OpenAiCompatible\ChatCompletionsAdapter;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Preset\Preset;

/**
 * The entry `aleph-alpha` of docs/design/adapters.md, section 9, row 9: the inference API of a PhariaAI
 * installation. PhariaAI is installed and run by the customer, so the customer must give the address (section 7);
 * it is used exactly as given, with or without `/v1`, because the provider's pages show both.
 *
 * The library ships no presets (decision G140). This file is the worked definition the tests prove, written so that
 * a host can copy it as it is. Every value comes from docs/providers/aleph-alpha.md (read on 2026-11-27) and the
 * design. A package that copies this file gives it its own namespace.
 */
final readonly class AlephAlpha
{
    /**
     * The options of row 9: the field `max_tokens`; one system message, so several are joined; a `content` on an
     * assistant message that holds only tool calls; `content_filter` as "the reason was not understood"; no claim of
     * several calls in one answer; and the provider's own model list, `/model-settings`, whose id is `name`.
     */
    public const array OPTIONS = [
        'max_tokens_field' => 'max_tokens',
        'system_messages' => 'joined',
        'assistant_content_without_text' => 'empty_string',
        'finish_content_filter' => 'unknown',
        'parallel_tool_calls' => 'none',
        'models_path' => '/model-settings',
        'model_id_field' => 'name',
    ];

    public static function preset(): Preset
    {
        return new Preset(
            id: 'aleph-alpha',
            label: 'Aleph Alpha (PhariaAI)',
            description: 'PhariaAI runs on your own cluster: give the address of its inference API exactly as your administrator gave it, with or without /v1, and a bearer token, which an administrator makes for a service account in PhariaOS or you copy from your profile in PhariaStudio; a hosted access exists by invitation only, at an address sent to you by mail, and its keys end after 30 days; any model your administrator enabled for chat works, and an administrator can set a model to forward its requests to another provider.',
            adapter: ChatCompletionsAdapter::class,
            baseUrlRule: BaseUrlRule::CustomerMust,
            defaultBaseUrl: null,
            credentialKinds: [CredentialKind::BearerKey],
            keyHeader: null,
            fields: [],
            dataLocation: 'In your own installation, on your premises or in your own cloud, as you choose: "We do not currently provide a SaaS offering for PhariaAI."; an administrator can configure a model to forward its requests to another provider\'s API, which the API does not show; for the hosted access by invitation the location is not stated by the provider.',
            dataLocationSource: 'https://docs.aleph-alpha.com/phariaai-install-config-guide/latest/installation/before-you-start/deployment-options.html',
            sendsNoStoreOption: false,
            adapterOptions: self::OPTIONS,
            storageNote: 'No request option against storing, and none to send: the chat endpoint has no such field and no page says it stores chat requests; PhariaAI is "a self-hosted product", and logging, monitoring and backups are yours in the provider\'s shared-responsibility table; whether the provider trains on requests is not addressed on the pages read.',
            storageNoteSource: 'https://docs.aleph-alpha.com/phariaai-install-config-guide/latest/installation/before-you-start/shared-responsibility-model.html',
        );
    }
}
