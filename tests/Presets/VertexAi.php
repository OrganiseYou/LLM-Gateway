<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Presets;

use OrganiseYou\LlmGateway\Adapter\Gemini\GenerateContentAdapter;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Preset\Preset;
use OrganiseYou\LlmGateway\Preset\PresetField;

/**
 * The entry `vertex-ai` of docs/design/adapters.md, section 9, row 5: Gemini through Google Cloud (Vertex AI) at the
 * regional endpoint of the region the customer chooses. The base URL is built from the project and the region, and
 * carries the publisher path, so a model name is a bare id (decision G113). The customer may give a whole base URL
 * instead, for an endpoint the region form cannot make (`global`, the `us` multi-region); the EU multi-region is the
 * entry `vertex-ai-eu`, whose address is fixed (decision G73).
 *
 * The library ships no presets (decision G140). This file is the worked definition the tests prove, written so that
 * a host can copy it as it is. Every value comes from docs/providers/gemini.md (read on 2026-11-27) and the design.
 * A package that copies this file gives it its own namespace.
 */
final readonly class VertexAi
{
    /**
     * The options of rows 5 and 6: no model list, because only a catalogue on another path version was found and
     * not what the credentials may call; and tools beside a structured answer emulated, because one guide says the
     * two can be combined without naming the models. No `store` field: the Google Cloud way in has none.
     */
    public const array OPTIONS = [
        'model_listing' => 'none',
        'tools_with_structured_output' => 'emulated',
    ];

    public static function preset(): Preset
    {
        return new Preset(
            id: 'vertex-ai',
            label: 'Gemini (Google Cloud / Vertex AI)',
            description: 'Gemini through Google Cloud in the region you choose: you need a Google Cloud project with billing and the API switched on, its project id, a region such as europe-west3, and an access token of a service account that may call the models (the permission aiplatform.endpoints.predict), which your application supplies and which lasts one hour by default; for the global endpoint or the us multi-region give that whole base URL instead of the region; the model is a bare id such as gemini-<version>-<tier>.',
            adapter: GenerateContentAdapter::class,
            baseUrlRule: BaseUrlRule::CustomerMay,
            defaultBaseUrl: 'https://{location}-aiplatform.googleapis.com/v1/projects/{project}/locations/{location}/publishers/google',
            credentialKinds: [CredentialKind::BearerToken],
            keyHeader: null,
            fields: [
                new PresetField('project', 'Google Cloud project id', false, '[A-Za-z0-9._-]+'),
                new PresetField('location', 'Region', false, '[a-z]+-[a-z]+[0-9]+'),
            ],
            dataLocation: 'The region you choose: a regional endpoint keeps machine-learning processing within that region\'s country or multi-region jurisdiction, and stored data "remains at rest in that location"; which Gemini model runs in which region is per model; and of the global endpoint, if you give it as the base URL, Google\'s locations page says: "Don\'t use the global endpoint if you have ML processing requirements, because you can\'t control or know which region your ML processing requests are sent to."',
            dataLocationSource: 'https://docs.cloud.google.com/vertex-ai/generative-ai/docs/learn/data-residency',
            sendsNoStoreOption: false,
            adapterOptions: self::OPTIONS,
            storageNote: 'No request option against storing: caching is on by default (in memory, at most 24 hours) and is switched off per project by a project admin; by Google\'s abuse-monitoring page, prompts may be logged when flagged, up to 90 days in the chosen region, customers with a Google Cloud Master Agreement are exempt by default, and the newest "Frontier" models log prompts and answers for up to 30 days; and "Google won\'t use your data to train or fine-tune any AI/ML models without your prior permission or instruction."',
            storageNoteSource: 'https://docs.cloud.google.com/vertex-ai/generative-ai/docs/data-governance',
        );
    }
}
