<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Presets;

use OrganiseYou\LlmGateway\Adapter\OpenAiResponses\ResponsesAdapter;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Preset\Preset;

/**
 * The entry `openai-eu` of docs/design/adapters.md, section 9, row 2: the OpenAI Platform at its Europe address. A
 * second entry and not a setting of `openai`, because one address cannot state its data location truthfully
 * (decision G73), and a setting must never choose the host (G43).
 *
 * The library ships no presets (decision G140). This file is the worked definition the tests prove, written so that
 * a host can copy it as it is. Every value comes from docs/providers/openai.md (read on 2026-11-27, its section "The
 * Responses format" on 2026-12-16) and the design. A package that copies this file gives it its own namespace.
 */
final readonly class OpenAiEu
{
    /** The options of row 2: those of row 1. */
    public const array OPTIONS = OpenAi::OPTIONS;

    public static function preset(): Preset
    {
        return new Preset(
            id: 'openai-eu',
            label: 'OpenAI Platform (ChatGPT), Europe',
            description: 'OpenAI\'s API at its Europe address (eu.api.openai.com), in the Responses format; you need an API key of a project on the OpenAI Platform that allows residency in Europe, for which OpenAI\'s sales team must first make the organization eligible, and the organization and project ids only when you belong to more than one organization or use a legacy user key.',
            adapter: ResponsesAdapter::class,
            baseUrlRule: BaseUrlRule::Fixed,
            defaultBaseUrl: 'https://eu.api.openai.com/v1',
            credentialKinds: [CredentialKind::BearerKey],
            keyHeader: null,
            fields: OpenAi::fields(),
            dataLocation: 'Europe (EEA and Switzerland): storage and processing in the region, with the key of a project that allows residency in Europe: "Use that project\'s API key with the regional domain prefix listed in the table below, such as eu.api.openai.com for Europe." Eligibility differs per model, and models released on or after 2026-03-05 cost 10% more on this address; residency does not cover account data, usage data, billing, the schema of a structured answer or third-party services reached through OpenAI, and where a feature has no regional processing, content may be processed and kept for a time outside the region.',
            dataLocationSource: 'https://developers.openai.com/api/docs/guides/data-residency',
            sendsNoStoreOption: true,
            adapterOptions: self::OPTIONS,
            storageNote: OpenAi::STORAGE_NOTE,
            storageNoteSource: 'https://developers.openai.com/api/docs/guides/your-data',
        );
    }
}
