<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Adapter\Gemini\GenerateContentAdapter;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerToken;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Contract\Credentials\Credentials;
use OrganiseYou\LlmGateway\Contract\Credentials\HeaderKey;
use OrganiseYou\LlmGateway\Contract\Credentials\NoCredentials;
use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\GatewayException;
use OrganiseYou\LlmGateway\Contract\Message;
use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Contract\Support;
use OrganiseYou\LlmGateway\GatewayConfig;
use OrganiseYou\LlmGateway\GatewayFactory;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Preset\Preset;
use OrganiseYou\LlmGateway\Testing\ContractFixture;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Presets\Gemini;
use OrganiseYou\LlmGateway\Tests\Presets\VertexAi;
use OrganiseYou\LlmGateway\Tests\Presets\VertexAiEu;
use OrganiseYou\LlmGateway\Tests\Support\FixedTokenSupplier;
use OrganiseYou\LlmGateway\Tests\Support\GenerateContent;
use OrganiseYou\LlmGateway\Tests\Support\GenerateContentFixtures;
use OrganiseYou\LlmGateway\Tests\Support\PresetProof;
use OrganiseYou\LlmGateway\Tests\Support\RecordingObserver;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

// The three entries of the generate-content format, `gemini`, `vertex-ai` and `vertex-ai-eu`
// (docs/design/adapters.md, section 9, rows 4 to 6), defined under tests/Presets (decision G140). Every value is
// checked against the design and docs/providers/gemini.md; the answers are the adapter's own fixtures, of the set
// of the way in with a key for `gemini` and of the set of the way in with a token for the two Google Cloud entries.

const GOOGLE_MODEL = 'example-generate-1';

const GOOGLE_GEMINI = 'https://generativelanguage.googleapis.com/v1beta';

const GOOGLE_VERTEX = 'https://europe-west4-aiplatform.googleapis.com/v1/projects/example-project/locations/europe-west4/publishers/google';

const GOOGLE_VERTEX_EU = 'https://aiplatform.eu.rep.googleapis.com/v1/projects/example-project/locations/eu/publishers/google';

/** The global endpoint, which a customer of `vertex-ai` gives as a whole base URL: the region form cannot make it. */
const GOOGLE_VERTEX_GLOBAL = 'https://aiplatform.googleapis.com/v1/projects/example-project/locations/global/publishers/google';

const GOOGLE_CLOUD_STORAGE = 'No request option against storing: caching is on by default (in memory, at most 24 hours) and is switched off per project by a project admin; by Google\'s abuse-monitoring page, prompts may be logged when flagged, up to 90 days in the chosen region, customers with a Google Cloud Master Agreement are exempt by default, and the newest "Frontier" models log prompts and answers for up to 30 days; and "Google won\'t use your data to train or fine-tune any AI/ML models without your prior permission or instruction."';

/**
 * @return array<string, array{Preset, array<string, string>, string}> the entry, the settings of the test and the
 *                                                                      address they make, by id
 */
function googleEntries(): array
{
    return [
        'gemini' => [Gemini::preset(), [], GOOGLE_GEMINI],
        'vertex-ai' => [VertexAi::preset(), ['project' => 'example-project', 'location' => 'europe-west4'], GOOGLE_VERTEX],
        'vertex-ai-eu' => [VertexAiEu::preset(), ['project' => 'example-project'], GOOGLE_VERTEX_EU],
    ];
}

/**
 * The one kind of credentials an entry takes: a key in the header of `gemini`, a token from a supplier for the
 * Google Cloud entries.
 */
function googleCredentials(Preset $preset, #[SensitiveParameter] string $secret = 'key-of-the-test'): Credentials
{
    return $preset->keyHeader !== null ? new HeaderKey($secret) : new BearerToken(new FixedTokenSupplier($secret));
}

/**
 * The fixtures in the shapes of the way in the entry takes.
 */
function googleFixtures(Preset $preset): GenerateContentFixtures
{
    return new GenerateContentFixtures($preset->id === 'gemini' ? GenerateContentFixtures::KEY_IN_A_HEADER : GenerateContentFixtures::TOKEN);
}

function googleRequest(string $model = GOOGLE_MODEL): Request
{
    return new Request($model, [Message::user('Say hello.')], 30.0);
}

/**
 * The reason the base URL of a gateway cannot be resolved, or null when it can.
 *
 * @param array<string, string> $settings
 */
function googleResolution(Preset $preset, array $settings, ?string $baseUrl = null): ?ErrorReason
{
    try {
        GatewayFactory::resolveBaseUrl($preset, new GatewayConfig(RetryPolicy::none(), $baseUrl, $settings));

        return null;
    } catch (GatewayException $refusal) {
        return $refusal->reason;
    }
}

describe('what the entries say', function (): void {
    it('names its adapter, its address, its sign-in, its fields, its option not to store and its options', function (Preset $preset, BaseUrlRule $rule, string $baseUrl, CredentialKind $kind, ?string $keyHeader, array $fields, bool $noStore, array $options): void {
        expect($preset->adapter)->toBe(GenerateContentAdapter::class)
            ->and($preset->baseUrlRule)->toBe($rule)
            ->and($preset->defaultBaseUrl)->toBe($baseUrl)
            ->and($preset->credentialKinds)->toBe([$kind])
            ->and($preset->keyHeader)->toBe($keyHeader)
            ->and(array_map(fn($field): array => [$field->key, $field->required, $field->pattern, $field->header], $preset->fields))->toBe($fields)
            ->and($preset->sendsNoStoreOption)->toBe($noStore)
            ->and($preset->modelOverrides)->toBe([])
            // Only what differs from the defaults of the adapter (section 9).
            ->and($preset->adapterOptions)->toBe($options);
    })->with([
        'gemini' => [Gemini::preset(), BaseUrlRule::Fixed, GOOGLE_GEMINI, CredentialKind::HeaderKey, 'x-goog-api-key', [], true, ['store_field' => 'false']],
        'vertex-ai' => [
            VertexAi::preset(),
            BaseUrlRule::CustomerMay,
            'https://{location}-aiplatform.googleapis.com/v1/projects/{project}/locations/{location}/publishers/google',
            CredentialKind::BearerToken,
            null,
            // Not required: a customer may give a whole base URL instead (section 9, note 1).
            [['project', false, '[A-Za-z0-9._-]+', null], ['location', false, '[a-z]+-[a-z]+[0-9]+', null]],
            false,
            ['model_listing' => 'none', 'tools_with_structured_output' => 'emulated'],
        ],
        'vertex-ai-eu' => [
            VertexAiEu::preset(),
            BaseUrlRule::Fixed,
            'https://aiplatform.eu.rep.googleapis.com/v1/projects/{project}/locations/eu/publishers/google',
            CredentialKind::BearerToken,
            null,
            [['project', true, '[A-Za-z0-9._-]+', null]],
            false,
            ['model_listing' => 'none', 'tools_with_structured_output' => 'emulated'],
        ],
    ]);

    it('has the options the adapter was proven with for its way in', function (): void {
        expect(Gemini::preset()->adapterOptions)->toBe(GenerateContent::KEY_ENTRY)
            ->and(VertexAi::preset()->adapterOptions)->toBe(GenerateContent::TOKEN_ENTRY)
            ->and(VertexAiEu::preset()->adapterOptions)->toBe(GenerateContent::TOKEN_ENTRY);
    });

    it('has its id and label', function (): void {
        expect([Gemini::preset()->id, Gemini::preset()->label])->toBe(['gemini', 'Gemini (Gemini API)'])
            ->and([VertexAi::preset()->id, VertexAi::preset()->label])->toBe(['vertex-ai', 'Gemini (Google Cloud / Vertex AI)'])
            ->and([VertexAiEu::preset()->id, VertexAiEu::preset()->label])->toBe(['vertex-ai-eu', 'Gemini (Google Cloud / Vertex AI), EU multi-region']);
    });

    it('differs from the other two only in base URL, sign-in, options and texts', function (): void {
        $same = fn(Preset $preset): array => [$preset->adapter, $preset->modelOverrides];

        expect($same(VertexAi::preset()))->toBe($same(Gemini::preset()))
            ->and($same(VertexAiEu::preset()))->toBe($same(Gemini::preset()))
            // The field for a structured answer is the adapter's default on all three; it is not confirmed (4.2).
            ->and(array_key_exists('structured_output_field', Gemini::preset()->adapterOptions))->toBeFalse()
            ->and(array_key_exists('structured_output_field', VertexAi::preset()->adapterOptions))->toBeFalse()
            ->and(array_key_exists('structured_output_field', VertexAiEu::preset()->adapterOptions))->toBeFalse();
    });

    it('has a description, a data location and a storage note, with links the provider file records', function (Preset $preset): void {
        foreach ([$preset->description, $preset->dataLocation, $preset->storageNote] as $text) {
            expect(trim($text))->not->toBe('');
        }
        foreach ([$preset->dataLocationSource, $preset->storageNoteSource] as $link) {
            expect($link)->toBeString()
                ->and(parse_url((string) $link, PHP_URL_SCHEME))->toBe('https')
                ->and(PresetProof::host((string) $link))->toBeIn(['aistudio.google.com', 'docs.cloud.google.com'])
                ->and(PresetProof::providerFile('gemini'))->toContain((string) $link);
        }
    })->with(googleEntries());

    // The texts are data a customer reads: a change to one of them must be deliberate, so each is pinned whole.
    it('says exactly this, with exactly these links', function (Preset $preset, string $description, string $dataLocation, string $dataLocationSource, string $storageNote, string $storageNoteSource): void {
        expect($preset->description)->toBe($description)
            ->and($preset->dataLocation)->toBe($dataLocation)
            ->and($preset->dataLocationSource)->toBe($dataLocationSource)
            ->and($preset->storageNote)->toBe($storageNote)
            ->and($preset->storageNoteSource)->toBe($storageNoteSource);
    })->with([
        'gemini' => [
            Gemini::preset(),
            'Google\'s Gemini API at its one global address, with no region to choose: you need an API key from the API-keys page of Google AI Studio, whose project is a Google Cloud project underneath and must be on paid billing for use with people in the EEA, Switzerland or the UK; the model is a bare id such as gemini-<version>-<tier>.',
            'No region can be chosen and none is promised: Google\'s terms say "This data may be stored transiently or cached in any country in which Google or its agents maintain facilities."',
            'https://aistudio.google.com/docs/terms.md',
            'Every request sends store: false, which "takes precedence over the project-level" setting of developer logs, which are on by default for projects created on or after 2026-10-26 and kept up to 55 days; it does not cover abuse monitoring, which keeps prompts and outputs for 55 days by Google\'s usage-policies page and "a limited period" by the Gemini API terms, with no opt-out described; by those terms prompts are not used for training on paid use but are on the unpaid tier, with human review, while for users in the EEA, Switzerland and the UK the paid terms apply to all use; for guaranteed zero retention Google points to Google Cloud.',
            'https://aistudio.google.com/docs/logs-policy.md',
        ],
        'vertex-ai' => [
            VertexAi::preset(),
            'Gemini through Google Cloud in the region you choose: you need a Google Cloud project with billing and the API switched on, its project id, a region such as europe-west3, and an access token of a service account that may call the models (the permission aiplatform.endpoints.predict), which your application supplies and which lasts one hour by default; for the global endpoint or the us multi-region give that whole base URL instead of the region; the model is a bare id such as gemini-<version>-<tier>.',
            'The region you choose: a regional endpoint keeps machine-learning processing within that region\'s country or multi-region jurisdiction, and stored data "remains at rest in that location"; which Gemini model runs in which region is per model; and of the global endpoint, if you give it as the base URL, Google\'s locations page says: "Don\'t use the global endpoint if you have ML processing requirements, because you can\'t control or know which region your ML processing requests are sent to."',
            'https://docs.cloud.google.com/vertex-ai/generative-ai/docs/learn/data-residency',
            GOOGLE_CLOUD_STORAGE,
            'https://docs.cloud.google.com/vertex-ai/generative-ai/docs/data-governance',
        ],
        'vertex-ai-eu' => [
            VertexAiEu::preset(),
            'Gemini through Google Cloud at the endpoint of the EU multi-region: you need a Google Cloud project with billing and the API switched on, its project id, and an access token of a service account that may call the models (the permission aiplatform.endpoints.predict), which your application supplies and which lasts one hour by default; which Gemini models the EU multi-region serves is per model; the model is a bare id such as gemini-<version>-<tier>.',
            'The EU multi-region: multi-region endpoints "let you ensure that machine learning processing of Customer Data by the service stays within a specific jurisdictional boundary, such as the United States or the European Union"; by Google\'s data-residency page the eu multi-region covers EU member states and excludes the United Kingdom and Switzerland, and its table lists most Gemini models, not all, under it.',
            'https://docs.cloud.google.com/vertex-ai/generative-ai/docs/learn/locations',
            GOOGLE_CLOUD_STORAGE,
            'https://docs.cloud.google.com/vertex-ai/generative-ai/docs/data-governance',
        ],
    ]);

    it('quotes the provider file word for word', function (Preset $preset, string $field, string $quote): void {
        // The provider file writes a value as code; the page's words are the same without the marks of code.
        $file = (string) preg_replace('/\s+/', ' ', str_replace('`', '', PresetProof::providerFile('gemini')));

        expect($file)->toContain($quote)
            ->and($field === 'dataLocation' ? $preset->dataLocation : $preset->storageNote)->toContain($quote);
    })->with([
        'gemini, the terms' => [Gemini::preset(), 'dataLocation', 'This data may be stored transiently or cached in any country in which Google or its agents maintain facilities.'],
        'gemini, the store field' => [Gemini::preset(), 'storageNote', 'takes precedence over the project-level'],
        'gemini, abuse monitoring' => [Gemini::preset(), 'storageNote', 'a limited period'],
        'vertex-ai, at rest' => [VertexAi::preset(), 'dataLocation', 'remains at rest in that location'],
        'vertex-ai, the global endpoint' => [VertexAi::preset(), 'dataLocation', 'Don\'t use the global endpoint if you have ML processing requirements, because you can\'t control or know which region your ML processing requests are sent to.'],
        'vertex-ai, frontier models' => [VertexAi::preset(), 'storageNote', 'Frontier'],
        'vertex-ai, training' => [VertexAi::preset(), 'storageNote', 'Google won\'t use your data to train or fine-tune any AI/ML models without your prior permission or instruction.'],
        'vertex-ai-eu, the boundary' => [VertexAiEu::preset(), 'dataLocation', 'let you ensure that machine learning processing of Customer Data by the service stays within a specific jurisdictional boundary, such as the United States or the European Union'],
        'vertex-ai-eu, training' => [VertexAiEu::preset(), 'storageNote', 'Google won\'t use your data to train or fine-tune any AI/ML models without your prior permission or instruction.'],
    ]);

    it('says in its texts what the provider file says of the key, the token, the region and the model name', function (Preset $preset, string $phrase, string $inFile): void {
        $file = (string) preg_replace('/\s+/', ' ', str_replace('`', '', PresetProof::providerFile('gemini')));

        expect($preset->description)->toContain($phrase)
            ->and($file)->toContain($inFile);
    })->with([
        'gemini, paid billing' => [Gemini::preset(), 'EEA, Switzerland or the UK', 'For use with people in the EEA, Switzerland or the UK the project must be on paid billing'],
        'gemini, the model' => [Gemini::preset(), 'gemini-<version>-<tier>', 'a bare id such as gemini-<version>-<tier>'],
        'vertex-ai, the permission' => [VertexAi::preset(), 'aiplatform.endpoints.predict', 'aiplatform.endpoints.predict'],
        'vertex-ai, the token' => [VertexAi::preset(), 'one hour by default', 'By default, service account access tokens last for 1 hour'],
        'vertex-ai, the model' => [VertexAi::preset(), 'gemini-<version>-<tier>', 'a bare id such as gemini-<version>-<tier>'],
        'vertex-ai-eu, the permission' => [VertexAiEu::preset(), 'aiplatform.endpoints.predict', 'aiplatform.endpoints.predict'],
        'vertex-ai-eu, per model' => [VertexAiEu::preset(), 'per model', 'Which Gemini model runs where is per model'],
    ]);

    it('names no header that carries a credential at the provider in a field', function (Preset $preset): void {
        // No field of these entries travels as a header at all.
        expect(array_map(fn($field): ?string => $field->header, $preset->fields))->each->toBeNull()
            ->and($preset->keyHeader)->toBe($preset->id === 'gemini' ? 'x-goog-api-key' : null);
    })->with(googleEntries());
});

describe('a gateway built from an entry', function (): void {
    it('reports the capabilities of section 6.2, field by field', function (Preset $preset, array $settings, string $baseUrl, Support $modelListing): void {
        $capabilities = PresetProof::gateway($preset, new FakeTransport(), googleCredentials($preset), $settings)->capabilities(GOOGLE_MODEL);

        expect(PresetProof::fields($capabilities))->toBe([
            'toolCalling' => Support::Native,
            'forcedToolCall' => Support::Native,
            'parallelToolCalls' => Support::Native,
            'structuredOutput' => Support::Native,
            'toolsWithStructuredOutput' => Support::Emulated,
            'streaming' => Support::Native,
            'modelListing' => $modelListing,
            'contextLength' => null,
            'temperature' => Support::Native,
            'singleToolCall' => Support::None,
        ]);
    })->with([
        'gemini' => [...googleEntries()['gemini'], Support::Native],
        'vertex-ai' => [...googleEntries()['vertex-ai'], Support::None],
        'vertex-ai-eu' => [...googleEntries()['vertex-ai-eu'], Support::None],
    ]);

    it('sends to its own address with its sign-in, and gets an answer', function (Preset $preset, array $settings, string $baseUrl): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(googleFixtures($preset), ContractFixture::PlainAnswer));

        $answer = PresetProof::gateway($preset, $transport, googleCredentials($preset), $settings)->complete(googleRequest());
        $sent = $transport->requests()[0];
        [$header, $value] = $preset->keyHeader !== null ? ['x-goog-api-key', 'key-of-the-test'] : ['Authorization', 'Bearer key-of-the-test'];

        expect($answer->text)->toBe('Hello.')
            ->and($sent->method)->toBe('POST')
            ->and($sent->url)->toBe($baseUrl . '/models/' . GOOGLE_MODEL . ':generateContent')
            ->and(array_keys($sent->secretHeaders))->toBe([$header])
            ->and($sent->allHeaders()[$header] ?? null)->toBe($value)
            // The key is never in the address.
            ->and(parse_url($sent->url, PHP_URL_QUERY))->toBeNull();
    })->with(googleEntries());

    it('streams at its own address', function (Preset $preset, array $settings, string $baseUrl): void {
        $transport = (new FakeTransport())->willStream(200, ['Content-Type' => 'text/event-stream'], ...(array) googleFixtures($preset)->stream(ContractFixture::PlainAnswer));

        $events = Talk::events(PresetProof::gateway($preset, $transport, googleCredentials($preset), $settings)->stream(googleRequest()));

        expect(Talk::finishedIn($events)->answer->text)->toBe('Hello.')
            ->and($transport->requests()[0]->url)->toBe($baseUrl . '/models/' . GOOGLE_MODEL . ':streamGenerateContent?alt=sse');
    })->with(googleEntries());

    it('sends store: false only for gemini', function (Preset $preset, array $settings, string $baseUrl, bool $store): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(googleFixtures($preset), ContractFixture::PlainAnswer));

        PresetProof::gateway($preset, $transport, googleCredentials($preset), $settings)->complete(googleRequest());
        $body = GenerateContent::sent($transport);

        expect(array_key_exists('store', $body))->toBe($store)
            ->and($body['store'] ?? null)->toBe($store ? false : null);
    })->with([
        'gemini' => [...googleEntries()['gemini'], true],
        'vertex-ai' => [...googleEntries()['vertex-ai'], false],
        'vertex-ai-eu' => [...googleEntries()['vertex-ai-eu'], false],
    ]);

    it('asks for a structured answer in the field of the adapter\'s default, which is not confirmed', function (Preset $preset, array $settings): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(googleFixtures($preset), ContractFixture::StructuredValid));
        $request = new Request(GOOGLE_MODEL, [Message::user('Plan a trip.')], 30.0, responseFormat: GenerateContent::trip());

        $answer = PresetProof::gateway($preset, $transport, googleCredentials($preset), $settings)->complete($request);
        $config = GenerateContent::sent($transport)['generationConfig'] ?? [];

        expect($answer->structured?->isUsable())->toBeTrue()
            ->and($config['responseMimeType'] ?? null)->toBe('application/json')
            ->and(array_key_exists('responseJsonSchema', $config))->toBeTrue()
            ->and(array_key_exists('responseFormat', $config))->toBeFalse();
    })->with(googleEntries());

    it('refuses a model name that is not a bare id, before anything is sent', function (Preset $preset, array $settings, string $baseUrl, string $model): void {
        $transport = new FakeTransport();

        expect(PresetProof::outcomes(PresetProof::gateway($preset, $transport, googleCredentials($preset), $settings), googleRequest($model), 1))->toBe(['rejected'])
            ->and($transport->requests())->toBe([]);
    })->with(function (): array {
        $cases = [];
        foreach (googleEntries() as $id => $entry) {
            foreach (['the resource form' => 'models/' . GOOGLE_MODEL, 'the publisher form' => 'google/' . GOOGLE_MODEL, 'another method' => GOOGLE_MODEL . ':countTokens', 'a whole address' => 'https://elsewhere.example.test/x'] as $name => $model) {
                $cases[$id . ', ' . $name] = [...$entry, $model];
            }
        }

        return $cases;
    });

    it('lists the models of gemini at its own address', function (): void {
        $transport = (new FakeTransport())->willReturn(new HttpResponse(200, ['Content-Type' => 'application/json'], GenerateContent::json([
            'models' => [['name' => 'models/' . GOOGLE_MODEL, 'inputTokenLimit' => 32768, 'supportedGenerationMethods' => ['generateContent']]],
        ])));

        $models = PresetProof::gateway(Gemini::preset(), $transport, new HeaderKey('key-of-the-test'))->models(10.0);

        expect($models[0]->id)->toBe(GOOGLE_MODEL)
            ->and($transport->requests()[0]->method)->toBe('GET')
            ->and($transport->requests()[0]->url)->toBe(GOOGLE_GEMINI . '/models?pageSize=1000');
    });

    it('lists no models on Google Cloud, and sends nothing for it', function (Preset $preset, array $settings): void {
        $transport = new FakeTransport();

        try {
            PresetProof::gateway($preset, $transport, googleCredentials($preset), $settings)->models(10.0);
            $reason = null;
        } catch (GatewayException $refusal) {
            $reason = $refusal->reason;
        }

        expect($reason)->toBe(ErrorReason::NotSupported)
            ->and($transport->requests())->toBe([]);
    })->with([
        'vertex-ai' => [VertexAi::preset(), ['project' => 'example-project', 'location' => 'europe-west4']],
        'vertex-ai-eu' => [VertexAiEu::preset(), ['project' => 'example-project']],
    ]);

    it('takes no other kind of credentials', function (Preset $preset, array $settings): void {
        $others = $preset->keyHeader !== null
            ? [new BearerKey('key-of-the-test'), new BearerToken(new FixedTokenSupplier('token-of-the-test')), new NoCredentials()]
            : [new BearerKey('key-of-the-test'), new HeaderKey('key-of-the-test'), new NoCredentials()];
        foreach ($others as $credentials) {
            $transport = new FakeTransport();
            expect(fn() => PresetProof::gateway($preset, $transport, $credentials, $settings))->toThrow(GatewayException::class);
            expect($transport->requests())->toBe([]);
        }
    })->with(googleEntries());

    it('takes a key that the provider calls invalid as credentials_rejected', function (): void {
        $transport = (new FakeTransport())->willReturn(GenerateContent::failed(400, 'INVALID_ARGUMENT', 'API_KEY_INVALID'));

        expect(PresetProof::outcomes(PresetProof::gateway(Gemini::preset(), $transport, new HeaderKey('key-of-the-test')), googleRequest(), 1))->toBe(['credentials_rejected']);
    });
});

describe('the base URL', function (): void {
    it('of vertex-ai is made from the project and the region', function (string $project, string $location, string $expected): void {
        expect(GatewayFactory::resolveBaseUrl(VertexAi::preset(), new GatewayConfig(RetryPolicy::none(), null, ['project' => $project, 'location' => $location])))->toBe($expected);
    })->with([
        'Netherlands' => ['example-project', 'europe-west4', GOOGLE_VERTEX],
        'Frankfurt' => ['example-project-2', 'europe-west3', 'https://europe-west3-aiplatform.googleapis.com/v1/projects/example-project-2/locations/europe-west3/publishers/google'],
        'Madrid' => ['example.project_3', 'europe-southwest1', 'https://europe-southwest1-aiplatform.googleapis.com/v1/projects/example.project_3/locations/europe-southwest1/publishers/google'],
    ]);

    it('of vertex-ai is one the customer gives, for an endpoint the region form cannot make, and every request goes there', function (string $given): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(new GenerateContentFixtures(GenerateContentFixtures::TOKEN), ContractFixture::PlainAnswer));

        $answer = PresetProof::gateway(VertexAi::preset(), $transport, googleCredentials(VertexAi::preset()), baseUrl: $given)->complete(googleRequest());

        expect($answer->text)->toBe('Hello.')
            ->and($transport->requests()[0]->url)->toBe($given . '/models/' . GOOGLE_MODEL . ':generateContent');
    })->with([
        'the global endpoint' => [GOOGLE_VERTEX_GLOBAL],
        'the us multi-region' => ['https://aiplatform.us.rep.googleapis.com/v1/projects/example-project/locations/us/publishers/google'],
    ]);

    it('of vertex-ai is not_configured without a base URL and without the project and the region, before anything is sent', function (array $settings): void {
        $transport = new FakeTransport();

        expect(googleResolution(VertexAi::preset(), $settings))->toBe(ErrorReason::NotConfigured)
            ->and(fn() => PresetProof::gateway(VertexAi::preset(), $transport, googleCredentials(VertexAi::preset()), $settings))->toThrow(GatewayException::class)
            ->and($transport->requests())->toBe([]);
    })->with([
        'nothing' => [[]],
        'only the project' => [['project' => 'example-project']],
        'only the region' => [['location' => 'europe-west4']],
    ]);

    it('of vertex-ai refuses a region or a project that could move the host or the path', function (array $settings): void {
        expect(googleResolution(VertexAi::preset(), $settings))->toBe(ErrorReason::NotConfigured);
    })->with([
        // `eu` and `global` have hosts of their own: the region form cannot make them, and must not.
        'the eu multi-region' => [['project' => 'example-project', 'location' => 'eu']],
        'the global location' => [['project' => 'example-project', 'location' => 'global']],
        'a region with a domain' => [['project' => 'example-project', 'location' => 'europe-west4.elsewhere.example.test']],
        'a region with a path' => [['project' => 'example-project', 'location' => 'europe-west4/x']],
        'a project with a path' => [['project' => 'example/project', 'location' => 'europe-west4']],
        'a project that is a dot segment' => [['project' => '..', 'location' => 'europe-west4']],
        'a setting that is no field' => [['project' => 'example-project', 'location' => 'europe-west4', 'quota_project' => 'example-project']],
    ]);

    it('of vertex-ai, for every region the field accepts, is on a host under aiplatform.googleapis.com that is not another entry\'s', function (string $location): void {
        $host = PresetProof::host(GatewayFactory::resolveBaseUrl(VertexAi::preset(), new GatewayConfig(RetryPolicy::none(), null, ['project' => 'example-project', 'location' => $location])));

        expect($host)->toBe($location . '-aiplatform.googleapis.com')
            ->and($host)->not->toBe(PresetProof::host(GOOGLE_VERTEX_EU))
            ->and($host)->not->toBe(PresetProof::host(GOOGLE_GEMINI));
    })->with(['europe-west1', 'europe-west4', 'europe-west9', 'europe-north1', 'europe-central2', 'us-central1']);

    it('of vertex-ai-eu is made from the project, with the location eu, and is required', function (): void {
        $transport = new FakeTransport();

        expect(GatewayFactory::resolveBaseUrl(VertexAiEu::preset(), new GatewayConfig(RetryPolicy::none(), null, ['project' => 'example-project'])))->toBe(GOOGLE_VERTEX_EU)
            ->and(googleResolution(VertexAiEu::preset(), []))->toBe(ErrorReason::NotConfigured)
            ->and(googleResolution(VertexAiEu::preset(), ['project' => 'example/project']))->toBe(ErrorReason::NotConfigured)
            ->and(googleResolution(VertexAiEu::preset(), ['project' => 'example-project', 'location' => 'europe-west4']))->toBe(ErrorReason::NotConfigured)
            ->and(fn() => PresetProof::gateway(VertexAiEu::preset(), $transport, googleCredentials(VertexAiEu::preset())))->toThrow(GatewayException::class)
            ->and($transport->requests())->toBe([]);
    });

    it('of gemini and vertex-ai-eu is fixed: no base URL of the customer, also not the host of another entry', function (Preset $preset, array $settings): void {
        foreach (['https://elsewhere.example.test/v1', GOOGLE_GEMINI, GOOGLE_VERTEX, GOOGLE_VERTEX_EU, GOOGLE_VERTEX_GLOBAL] as $baseUrl) {
            expect(googleResolution($preset, $settings, $baseUrl))->toBe(ErrorReason::NotConfigured, $baseUrl);
        }
    })->with([
        'gemini' => [Gemini::preset(), []],
        'vertex-ai-eu' => [VertexAiEu::preset(), ['project' => 'example-project']],
    ]);
});

describe('the host of each entry', function (): void {
    it('is never another entry\'s, also after a 401 and after a redirect to each of the others', function (Preset $preset, array $settings, string $baseUrl, ?string $given = null): void {
        // The two other entries; for the global endpoint of `vertex-ai`, the hosts of `vertex-ai-eu` and `gemini`.
        $others = array_values(array_filter([GOOGLE_VERTEX_EU, GOOGLE_GEMINI, GOOGLE_VERTEX], fn(string $url): bool => PresetProof::host($url) !== PresetProof::host($baseUrl)));
        [$first, $second] = $others + ['', ''];
        $plain = PresetProof::fixture(googleFixtures($preset), ContractFixture::PlainAnswer);
        $transport = (new FakeTransport())
            ->willReturn(GenerateContent::failed(401, 'UNAUTHENTICATED'))
            ->willReturn($plain)
            ->willReturn(new HttpResponse(307, ['Location' => $first . '/models/' . GOOGLE_MODEL . ':generateContent'], ''))
            ->willReturn(new HttpResponse(301, ['Location' => $second . '/models/' . GOOGLE_MODEL . ':generateContent'], ''))
            ->willReturn($plain);
        $gateway = PresetProof::gateway($preset, $transport, googleCredentials($preset), $settings, new RetryPolicy([1.0, 1.0], 5.0), baseUrl: $given);

        // A redirect is never followed and never retried: it fails as unavailable, and the next call goes to the
        // same address as before.
        expect(count($others))->toBe($given === null ? 2 : 3)
            ->and(PresetProof::outcomes($gateway, googleRequest(), 4))->toBe(['credentials_rejected', 'answer', 'unavailable', 'unavailable'])
            ->and($transport->remaining())->toBe(1)
            ->and(PresetProof::urls($transport))->toBe(array_fill(0, 4, $baseUrl . '/models/' . GOOGLE_MODEL . ':generateContent'));
    })->with([
        ...googleEntries(),
        'vertex-ai, at the global endpoint the customer gave' => [VertexAi::preset(), [], GOOGLE_VERTEX_GLOBAL, GOOGLE_VERTEX_GLOBAL],
    ]);

    it('has a host of its own', function (): void {
        expect(PresetProof::host(GOOGLE_GEMINI))->toBe('generativelanguage.googleapis.com')
            ->and(PresetProof::host(GOOGLE_VERTEX))->toBe('europe-west4-aiplatform.googleapis.com')
            ->and(PresetProof::host(GOOGLE_VERTEX_EU))->toBe('aiplatform.eu.rep.googleapis.com')
            ->and(PresetProof::host((string) Gemini::preset()->defaultBaseUrl))->toBe('generativelanguage.googleapis.com')
            ->and(PresetProof::host((string) VertexAiEu::preset()->defaultBaseUrl))->toBe('aiplatform.eu.rep.googleapis.com');
    });
});

describe('the key and the token', function (): void {
    it('are in no output of the entry, of a gateway built from it, of its answer or of its failure', function (Preset $preset, array $settings): void {
        $observer = new RecordingObserver();
        $transport = (new FakeTransport())
            ->willReturn(PresetProof::fixture(googleFixtures($preset), ContractFixture::PlainAnswer))
            ->willReturn(new HttpResponse(401, ['X-Echo' => LEAK_MARKER], GenerateContent::errorBody(401, 'UNAUTHENTICATED', null, 'Invalid ' . LEAK_MARKER)));
        $gateway = PresetProof::gateway($preset, $transport, googleCredentials($preset, LEAK_MARKER), $settings, observer: $observer);

        $answer = $gateway->complete(googleRequest());
        $failure = null;
        try {
            $gateway->complete(googleRequest());
        } catch (GatewayException $thrown) {
            $failure = $thrown;
        }

        expect($failure)->not->toBeNull()
            ->and($observer->finished)->not->toBe([]);
        expectNoMarker([
            'var_export of the entry' => var_export($preset, true),
            'json_encode of the entry' => (string) json_encode($preset),
            ...valueForms($gateway),
            ...valueForms($answer),
            ...exceptionForms($failure ?? new RuntimeException()),
            ...array_merge(...array_map(fn($report): array => valueForms($report->request), $observer->started)),
            // The request of every finished attempt too; its response is the provider's own bytes, which echo the key here.
            ...array_merge([], ...array_map(fn($report): array => valueForms($report->request), $observer->finished)),
        ]);
    })->with(googleEntries());
});
