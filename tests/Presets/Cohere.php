<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Presets;

use OrganiseYou\LlmGateway\Adapter\Cohere\ChatV2Adapter;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Preset\Preset;

/**
 * The entry `cohere` of docs/design/adapters.md, section 9, row 8: Cohere's own Chat API v2 at the host of its API
 * reference. The customer may give another base URL: a Model Vault is called at the vault's own endpoint URL with
 * the same key and the same paths (design section 9, note 2).
 *
 * The library ships no presets (decision G140). This file is the worked definition the tests prove, written so that
 * a host can copy it as it is. Every value comes from docs/providers/cohere.md (read on 2026-11-27) and the design.
 * A package that copies this file gives it its own namespace.
 */
final readonly class Cohere
{
    /**
     * Row 8 sets no option: the defaults of the format are this provider's (one named tool and tools beside a
     * response format emulated, the schema under `json_schema`, which is not confirmed: design 4.3).
     */
    public const array OPTIONS = [];

    public static function preset(): Preset
    {
        return new Preset(
            id: 'cohere',
            label: 'Cohere',
            description: 'Cohere\'s own Chat API at api.cohere.com, or at the endpoint URL of your Model Vault for a Cohere model in it, with the same key and paths: you need an API key from the dashboard (dashboard.cohere.com/api-keys), either a free trial key, which is limited, or a paid production key, which an organisation admin makes.',
            adapter: ChatV2Adapter::class,
            baseUrlRule: BaseUrlRule::CustomerMay,
            defaultBaseUrl: 'https://api.cohere.com',
            credentialKinds: [CredentialKind::BearerKey],
            keyHeader: null,
            fields: [],
            dataLocation: 'Not stated in Cohere\'s documentation for the shared API; its Trust Center\'s sub-processor list names Google Cloud as "Infrastructure Service Provider" with processing location "USA"; an EU option exists only through a Model Vault, where by Cohere\'s Model Vault pages you pick the United States, the European Union or Canada and "every model in the vault runs in that region".',
            dataLocationSource: 'https://trustcenter.cohere.com/subprocessors',
            sendsNoStoreOption: false,
            adapterOptions: self::OPTIONS,
            storageNote: 'No request option against storing: on the shared API, logged prompts and answers are deleted "after 30 days", with exceptions for legal duties, contracts and flagged misuse; zero data retention is only for enterprise customers who make extra commitments, on request to Cohere\'s support, after which Cohere "does not log any customer prompts or generations"; by Cohere\'s Model Vault pages, in a vault zero data retention "is on by default"; and a training opt-out is a toggle under Settings, Data Controls in the dashboard, whose default the page does not state.',
            storageNoteSource: 'https://cohere.com/enterprise-data-commitments',
        );
    }
}
