<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Presets;

use OrganiseYou\LlmGateway\Adapter\Gemini\GenerateContentAdapter;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Preset\Preset;
use OrganiseYou\LlmGateway\Preset\PresetField;

/**
 * The entry `vertex-ai-eu` of docs/design/adapters.md, section 9, row 6: Gemini through Google Cloud (Vertex AI) at
 * the endpoint of the EU multi-region. A second entry and not a setting of `vertex-ai`, because one address cannot
 * state its data location truthfully (decision G73), and a setting must never choose the host (G43). Its address is
 * fixed: only the project is filled in, and the location is `eu`. It carries the publisher path, so a model name is
 * a bare id (decision G113).
 *
 * The library ships no presets (decision G140). This file is the worked definition the tests prove, written so that
 * a host can copy it as it is. Every value comes from docs/providers/gemini.md (read on 2026-11-27) and the design.
 * A package that copies this file gives it its own namespace.
 */
final readonly class VertexAiEu
{
    /** The options of row 6: those of row 5. */
    public const array OPTIONS = [
        'model_listing' => 'none',
        'tools_with_structured_output' => 'emulated',
    ];

    public static function preset(): Preset
    {
        return new Preset(
            id: 'vertex-ai-eu',
            label: 'Gemini (Google Cloud / Vertex AI), EU multi-region',
            description: 'Gemini through Google Cloud at the endpoint of the EU multi-region: you need a Google Cloud project with billing and the API switched on, its project id, and an access token of a service account that may call the models (the permission aiplatform.endpoints.predict), which your application supplies and which lasts one hour by default; which Gemini models the EU multi-region serves is per model; the model is a bare id such as gemini-<version>-<tier>.',
            adapter: GenerateContentAdapter::class,
            baseUrlRule: BaseUrlRule::Fixed,
            defaultBaseUrl: 'https://aiplatform.eu.rep.googleapis.com/v1/projects/{project}/locations/eu/publishers/google',
            credentialKinds: [CredentialKind::BearerToken],
            keyHeader: null,
            fields: [
                new PresetField('project', 'Google Cloud project id', true, '[A-Za-z0-9._-]+'),
            ],
            dataLocation: 'The EU multi-region: multi-region endpoints "let you ensure that machine learning processing of Customer Data by the service stays within a specific jurisdictional boundary, such as the United States or the European Union"; by Google\'s data-residency page the eu multi-region covers EU member states and excludes the United Kingdom and Switzerland, and its table lists most Gemini models, not all, under it.',
            dataLocationSource: 'https://docs.cloud.google.com/vertex-ai/generative-ai/docs/learn/locations',
            sendsNoStoreOption: false,
            adapterOptions: self::OPTIONS,
            storageNote: 'No request option against storing: caching is on by default (in memory, at most 24 hours) and is switched off per project by a project admin; by Google\'s abuse-monitoring page, prompts may be logged when flagged, up to 90 days in the chosen region, customers with a Google Cloud Master Agreement are exempt by default, and the newest "Frontier" models log prompts and answers for up to 30 days; and "Google won\'t use your data to train or fine-tune any AI/ML models without your prior permission or instruction."',
            storageNoteSource: 'https://docs.cloud.google.com/vertex-ai/generative-ai/docs/data-governance',
        );
    }
}
