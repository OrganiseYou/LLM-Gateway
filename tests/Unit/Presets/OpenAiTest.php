<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Adapter\OpenAiResponses\ResponsesAdapter;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerToken;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Contract\Credentials\HeaderKey;
use OrganiseYou\LlmGateway\Contract\Credentials\NoCredentials;
use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\Gateway;
use OrganiseYou\LlmGateway\Contract\GatewayException;
use OrganiseYou\LlmGateway\Contract\Message;
use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Contract\Stream\StreamFailed;
use OrganiseYou\LlmGateway\Contract\Support;
use OrganiseYou\LlmGateway\Contract\ToolChoice;
use OrganiseYou\LlmGateway\GatewayConfig;
use OrganiseYou\LlmGateway\GatewayFactory;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Preset\Preset;
use OrganiseYou\LlmGateway\Preset\PresetField;
use OrganiseYou\LlmGateway\Testing\ContractFixture;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Presets\OpenAi;
use OrganiseYou\LlmGateway\Tests\Presets\OpenAiEu;
use OrganiseYou\LlmGateway\Tests\Support\FixedTokenSupplier;
use OrganiseYou\LlmGateway\Tests\Support\PresetProof;
use OrganiseYou\LlmGateway\Tests\Support\RecordingObserver;
use OrganiseYou\LlmGateway\Tests\Support\Responses;
use OrganiseYou\LlmGateway\Tests\Support\ResponsesFixtures;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

// The two entries `openai` and `openai-eu` (docs/design/adapters.md, section 9, rows 1 and 2), defined under
// tests/Presets (decision G140). Every value is checked against the design and docs/providers/openai.md; the
// answers are the Responses adapter's own fixtures of the set `pieces`, which were written for these options (G183).

const OPENAI_STORAGE = 'The request option store: false is sent on every request, so no response is kept for later retrieval; abuse-monitoring logs are still kept up to 30 days whatever store says, unless the organization or project has Zero Data Retention or Modified Abuse Monitoring, both only with OpenAI\'s approval through its sales team; "data sent to the OpenAI API is not used to train or improve OpenAI models" unless you opt in; and OpenAI\'s data-residency guide counts the schema of a structured answer as system data, not customer content.';

/**
 * @return array<string, array{Preset, string}> the entry and its base URL, by id
 */
function openAiEntries(): array
{
    return [
        'openai' => [OpenAi::preset(), 'https://api.openai.com/v1'],
        'openai-eu' => [OpenAiEu::preset(), 'https://eu.api.openai.com/v1'],
    ];
}

function openAiFixtures(): ResponsesFixtures
{
    return new ResponsesFixtures(ResponsesFixtures::PIECES);
}

function openAiPlain(): HttpResponse
{
    return PresetProof::fixture(openAiFixtures(), ContractFixture::PlainAnswer);
}

/**
 * The plain answer as a stream.
 *
 * @return list<string>
 */
function openAiPlainStream(): array
{
    return openAiFixtures()->stream(ContractFixture::PlainAnswer);
}

/**
 * The output list of the answer with reasoning and a call, as the fixture holds it: what a tool round sends back.
 *
 * @return list<array<string, mixed>>
 */
function openAiKept(): array
{
    return json_decode(PresetProof::fixture(openAiFixtures(), ContractFixture::ToolCallWithOpaqueData)->body, true)['output'];
}

/**
 * What each of a number of streams of the same request ended in: "answer", or the reason it failed with.
 *
 * @return list<string>
 */
function openAiStreamOutcomes(Gateway $gateway, Request $request, int $calls): array
{
    $outcomes = [];
    for ($call = 0; $call < $calls; $call++) {
        $events = Talk::events($gateway->stream($request));
        $last = $events[count($events) - 1] ?? null;
        $outcomes[] = $last instanceof StreamFailed ? $last->error->reason->value : 'answer';
    }

    return $outcomes;
}

/**
 * Requests of every kind a caller can send: plain, with tools and each tool choice, with a response format, with
 * both, with a maximum and a temperature, and a tool round that carries the output list back.
 *
 * @return array<string, Request>
 */
function openAiRequests(): array
{
    $plain = new Request(Responses::MODEL, [Message::system('Be brief.'), Message::user('Say hello.')], 30.0);
    $tools = $plain->withTools([Responses::lookup()]);
    $first = PresetProof::gateway(OpenAi::preset(), (new FakeTransport())->willReturn(PresetProof::fixture(openAiFixtures(), ContractFixture::ToolCallWithOpaqueData)), new BearerKey('key-of-the-test'))
        ->complete($tools);
    $call = $first->toolCalls[0];

    return [
        'plain' => $plain,
        'tools' => $tools,
        'a required tool call' => $tools->withToolChoice(ToolChoice::required()),
        'a named tool' => $tools->withToolChoice(ToolChoice::tool('lookup')),
        'no tool call' => $tools->withToolChoice(ToolChoice::none()),
        'a response format' => $plain->withResponseFormat(Responses::trip()),
        'tools and a response format' => $tools->withResponseFormat(Responses::trip()),
        'a maximum and a temperature' => new Request(Responses::MODEL, [Message::user('Say hello.')], 30.0, maxOutputTokens: 100, temperature: 0.5),
        'a tool round' => $tools->withMessages([...$tools->messages, $first->toMessage(), Message::toolResult($call->id, $call->name, '{"degrees":18}')]),
    ];
}

describe('what the entries say', function (): void {
    it('names its adapter, its fixed address, the bearer key, the two optional settings, and its option not to store', function (Preset $preset, string $baseUrl): void {
        expect($preset->adapter)->toBe(ResponsesAdapter::class)
            ->and($preset->baseUrlRule)->toBe(BaseUrlRule::Fixed)
            ->and($preset->defaultBaseUrl)->toBe($baseUrl)
            ->and($preset->credentialKinds)->toBe([CredentialKind::BearerKey])
            ->and($preset->keyHeader)->toBeNull()
            ->and($preset->sendsNoStoreOption)->toBeTrue()
            ->and($preset->modelOverrides)->toBe([])
            // Rows 1 and 2: only what differs from the defaults of the adapter (4.4.1).
            ->and($preset->adapterOptions)->toBe(['max_output_tokens_minimum' => 16])
            // The options the adapter was proven with in its own contract test of this set.
            ->and($preset->adapterOptions)->toBe(Responses::OPENAI_OPTIONS)
            // A5 sends store: false without an option (G171 (2)): the option of A1 has no place here.
            ->and(array_key_exists('store_field', $preset->adapterOptions))->toBeFalse();

        $fields = array_map(fn(PresetField $field): array => [$field->key, $field->label, $field->required, $field->pattern, $field->header], $preset->fields);
        expect($fields)->toBe([
            ['organization', 'Organization id', false, '[A-Za-z0-9_-]{1,128}', 'OpenAI-Organization'],
            ['project', 'Project id', false, '[A-Za-z0-9_-]{1,128}', 'OpenAI-Project'],
        ]);
    })->with(openAiEntries());

    it('has its id and label', function (): void {
        expect([OpenAi::preset()->id, OpenAi::preset()->label])->toBe(['openai', 'OpenAI Platform (ChatGPT)'])
            ->and([OpenAiEu::preset()->id, OpenAiEu::preset()->label])->toBe(['openai-eu', 'OpenAI Platform (ChatGPT), Europe']);
    });

    // There is no catalogue (G140): what "both entries are in the catalogue" asked is that both are built, and that
    // they are two entries, not one with a setting (G73, G300).
    it('is built twice, as two entries that differ in their address and in what they say of it', function (): void {
        $global = OpenAi::preset();
        $europe = OpenAiEu::preset();

        expect($global->id)->not->toBe($europe->id)
            ->and($global->label)->not->toBe($europe->label)
            ->and(PresetProof::host((string) $global->defaultBaseUrl))->not->toBe(PresetProof::host((string) $europe->defaultBaseUrl))
            ->and($global->description)->not->toBe($europe->description)
            ->and($global->dataLocation)->not->toBe($europe->dataLocation)
            // The rest is the same: one provider, one format, one sign-in.
            ->and($europe->adapter)->toBe($global->adapter)
            ->and($europe->adapterOptions)->toBe($global->adapterOptions)
            ->and($europe->credentialKinds)->toBe($global->credentialKinds)
            ->and($europe->fields)->toEqual($global->fields)
            ->and($europe->storageNote)->toBe($global->storageNote)
            ->and($europe->storageNoteSource)->toBe($global->storageNoteSource)
            ->and($europe->dataLocationSource)->toBe($global->dataLocationSource);
    });

    it('has a description, a data location and a storage note, with links the provider file records', function (Preset $preset): void {
        foreach ([$preset->description, $preset->dataLocation, $preset->storageNote] as $text) {
            expect(trim($text))->not->toBe('');
        }
        foreach ([$preset->dataLocationSource, $preset->storageNoteSource] as $link) {
            expect($link)->toBeString()
                ->and(parse_url((string) $link, PHP_URL_SCHEME))->toBe('https')
                ->and(PresetProof::host((string) $link))->toBe('developers.openai.com')
                ->and(PresetProof::providerFile('openai'))->toContain((string) $link);
        }
    })->with(openAiEntries());

    // The texts are data a customer reads: a change to one of them must be deliberate, so each is pinned whole.
    it('says exactly this, with exactly these links', function (Preset $preset, string $description, string $dataLocation): void {
        expect($preset->description)->toBe($description)
            ->and($preset->dataLocation)->toBe($dataLocation)
            ->and($preset->dataLocationSource)->toBe('https://developers.openai.com/api/docs/guides/data-residency')
            ->and($preset->storageNote)->toBe(OPENAI_STORAGE)
            ->and($preset->storageNoteSource)->toBe('https://developers.openai.com/api/docs/guides/your-data');
    })->with([
        'openai' => [
            OpenAi::preset(),
            'OpenAI\'s API at its global address, in the Responses format; you need an API key of a project in your organization on the OpenAI Platform, and the organization and project ids only when you belong to more than one organization or use a legacy user key.',
            'No processing region is promised on this address: OpenAI\'s data-residency guide marks a request to the default address "No processing constraint"; processing in Europe is promised only on the Europe address, with the key of a project that allows residency in Europe.',
        ],
        'openai-eu' => [
            OpenAiEu::preset(),
            'OpenAI\'s API at its Europe address (eu.api.openai.com), in the Responses format; you need an API key of a project on the OpenAI Platform that allows residency in Europe, for which OpenAI\'s sales team must first make the organization eligible, and the organization and project ids only when you belong to more than one organization or use a legacy user key.',
            'Europe (EEA and Switzerland): storage and processing in the region, with the key of a project that allows residency in Europe: "Use that project\'s API key with the regional domain prefix listed in the table below, such as eu.api.openai.com for Europe." Eligibility differs per model, and models released on or after 2026-03-05 cost 10% more on this address; residency does not cover account data, usage data, billing, the schema of a structured answer or third-party services reached through OpenAI, and where a feature has no regional processing, content may be processed and kept for a time outside the region.',
        ],
    ]);

    // The provider file read its pages in parts, not condensed (its top note): its quotes carry no mark (G302).
    it('quotes the provider file word for word', function (Preset $preset, string $field, string $quote): void {
        $file = (string) preg_replace('/\s+/', ' ', str_replace('`', '', PresetProof::providerFile('openai')));

        expect($file)->toContain($quote)
            ->and($field === 'dataLocation' ? $preset->dataLocation : $preset->storageNote)->toContain($quote)
            ->and($preset->dataLocation . $preset->storageNote)->not->toContain('(condensed reading)');
    })->with([
        'openai, no constraint' => [OpenAi::preset(), 'dataLocation', 'No processing constraint'],
        'openai-eu, the regional address' => [OpenAiEu::preset(), 'dataLocation', 'Use that project\'s API key with the regional domain prefix listed in the table below, such as eu.api.openai.com for Europe.'],
        'openai-eu, the region' => [OpenAiEu::preset(), 'dataLocation', 'Europe (EEA and Switzerland): storage and processing in the region'],
        'openai-eu, outside the region' => [OpenAiEu::preset(), 'dataLocation', 'content may be processed and kept for a time outside the region'],
        'openai-eu, third parties' => [OpenAiEu::preset(), 'dataLocation', 'third-party services reached through OpenAI'],
        'openai-eu, per model' => [OpenAiEu::preset(), 'dataLocation', 'Eligibility differs per model'],
        'openai, training' => [OpenAi::preset(), 'storageNote', 'data sent to the OpenAI API is not used to train or improve OpenAI models'],
        'openai-eu, training' => [OpenAiEu::preset(), 'storageNote', 'data sent to the OpenAI API is not used to train or improve OpenAI models'],
    ]);

    it('says on the Europe entry which host it uses and what the customer must have for it', function (): void {
        $europe = OpenAiEu::preset();
        $file = (string) preg_replace('/\s+/', ' ', PresetProof::providerFile('openai'));

        expect($file)->toContain('`eu.api.openai.com`')
            ->and($europe->description)->toContain('eu.api.openai.com')
            ->and($europe->dataLocation)->toContain('eu.api.openai.com')
            // The file documents two ways: a project created with the Europe region, and a "Global" project that
            // allows residency per request. The texts say only what both share, so neither is excluded.
            ->and($europe->description)->toContain('a project on the OpenAI Platform that allows residency in Europe')
            ->and($europe->dataLocation)->toContain('a project that allows residency in Europe')
            ->and($file)->toContain('a project created with the Europe region')
            ->and($file)->toContain('A "Global" project can instead allow residency per request')
            ->and($europe->description . $europe->dataLocation)->not->toContain('created with the Europe region')
            ->and($europe->description)->toContain('OpenAI\'s sales team')
            ->and(OpenAi::preset()->description)->not->toContain('eu.api.openai.com');
    });

    it('names no header that carries a credential at the provider in a field', function (Preset $preset): void {
        foreach ($preset->fields as $field) {
            expect(strtolower((string) $field->header))->not->toBe('authorization')
                // Both headers are documented as saying which organization and project a request counts for.
                ->and(PresetProof::providerFile('openai'))->toContain('`' . $field->header . '`');
        }
        expect($preset->keyHeader)->toBeNull();
    })->with(openAiEntries());
});

describe('a gateway built from an entry', function (): void {
    it('reports the capabilities of section 6.2, field by field', function (Preset $preset): void {
        $capabilities = PresetProof::gateway($preset, new FakeTransport(), new BearerKey('key-of-the-test'))->capabilities(Responses::MODEL);

        expect(PresetProof::fields($capabilities))->toBe([
            'toolCalling' => Support::Native,
            'forcedToolCall' => Support::Native,
            'parallelToolCalls' => Support::Native,
            'structuredOutput' => Support::Native,
            'toolsWithStructuredOutput' => Support::Emulated,
            'streaming' => Support::Native,
            'modelListing' => Support::Native,
            'contextLength' => null,
            'temperature' => Support::Native,
            'singleToolCall' => Support::Native,
        ]);
    })->with(openAiEntries());

    it('sends to its own address with the bearer key, and gets an answer', function (Preset $preset, string $baseUrl): void {
        $transport = (new FakeTransport())->willReturn(openAiPlain());

        $answer = PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'))->complete(Responses::request());
        $sent = $transport->requests()[0];
        $headers = array_change_key_case($sent->headers);

        expect($answer->text)->toBe('Hello.')
            ->and($sent->method)->toBe('POST')
            ->and($sent->url)->toBe($baseUrl . '/responses')
            ->and($sent->allHeaders()['Authorization'] ?? null)->toBe('Bearer key-of-the-test')
            ->and(array_keys($sent->secretHeaders))->toBe(['Authorization'])
            ->and(array_key_exists('openai-organization', $headers))->toBeFalse()
            ->and(array_key_exists('openai-project', $headers))->toBeFalse();
    })->with(openAiEntries());

    it('streams from its own address, and gets the answer', function (Preset $preset, string $baseUrl): void {
        $transport = (new FakeTransport())->willStream(200, ['Content-Type' => 'text/event-stream'], ...openAiFixtures()->stream(ContractFixture::PlainAnswer));

        $finished = Talk::finishedIn(Talk::events(PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'))->stream(Responses::request())));

        expect($finished->answer->text)->toBe('Hello.')
            ->and($transport->requests()[0]->url)->toBe($baseUrl . '/responses');
    })->with(openAiEntries());

    it('sends the organization and the project the customer filled in, each in its header', function (Preset $preset): void {
        $transport = (new FakeTransport())->willReturn(openAiPlain());

        PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'), ['organization' => 'org-example01', 'project' => 'proj_example01'])
            ->complete(Responses::request());
        $sent = $transport->requests()[0];

        expect(array_change_key_case($sent->headers)['openai-organization'] ?? null)->toBe('org-example01')
            ->and(array_change_key_case($sent->headers)['openai-project'] ?? null)->toBe('proj_example01')
            ->and(array_keys($sent->secretHeaders))->toBe(['Authorization']);
    })->with(openAiEntries());

    it('refuses a setting that is no header-safe word, before anything is sent', function (Preset $preset, string $field, string $value): void {
        $transport = new FakeTransport();

        $error = Talk::errorOf(fn() => PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'), [$field => $value]));

        expect($error->reason)->toBe(ErrorReason::NotConfigured)
            ->and($transport->requests())->toBe([]);
    })->with([
        'openai, a letter outside ASCII' => [OpenAi::preset(), 'organization', "org-\u{e9}xample"],
        'openai-eu, a line break at the end' => [OpenAiEu::preset(), 'project', "proj_example01\n"],
        'openai, a space' => [OpenAi::preset(), 'organization', 'org example'],
        'openai, a line break' => [OpenAi::preset(), 'project', "proj_1\r\nX-Other: 1"],
        'openai-eu, a colon' => [OpenAiEu::preset(), 'organization', 'org:1'],
        'openai-eu, too long' => [OpenAiEu::preset(), 'project', str_repeat('p', 129)],
    ]);

    it('sends store: false and never previous_response_id, on every request, whole and streamed', function (Preset $preset, string $baseUrl): void {
        foreach (openAiRequests() as $kind => $request) {
            $whole = (new FakeTransport())->willReturn(openAiPlain());
            PresetProof::gateway($preset, $whole, new BearerKey('key-of-the-test'))->complete($request);
            $streamed = (new FakeTransport())->willStream(200, ['Content-Type' => 'text/event-stream'], ...openAiFixtures()->stream(ContractFixture::PlainAnswer));
            Talk::finishedIn(Talk::events(PresetProof::gateway($preset, $streamed, new BearerKey('key-of-the-test'))->stream($request)));

            foreach (['complete' => $whole, 'stream' => $streamed] as $operation => $transport) {
                $body = Responses::sent($transport);
                expect($transport->requests()[0]->url)->toBe($baseUrl . '/responses', $kind . ', ' . $operation)
                    ->and($body['store'] ?? null)->toBeFalse($kind . ', ' . $operation)
                    ->and($body['include'] ?? null)->toBe(['reasoning.encrypted_content'], $kind . ', ' . $operation)
                    ->and(array_diff(array_keys($body), Responses::FIELDS))->toBe([], $kind . ', ' . $operation)
                    ->and(array_intersect(array_keys($body), ['previous_response_id', 'conversation', 'background', 'instructions']))->toBe([], $kind . ', ' . $operation);
                if ($kind === 'a tool round') {
                    // The kept output list goes back as it came, its item ids with it, after the system and user
                    // message and before the result of the call.
                    $kept = openAiKept();
                    $replayed = array_slice($body['input'], 2, count($kept));
                    expect($replayed)->toBe($kept, $operation)
                        ->and(array_column($replayed, 'id'))->toBe(array_column($kept, 'id'), $operation)
                        ->and(array_column($replayed, 'id'))->not->toBe([], $operation)
                        ->and($body['input'][2 + count($kept)]['type'] ?? null)->toBe('function_call_output', $operation);
                }
            }
        }
    })->with(openAiEntries());

    it('refuses a maximum of output tokens below 16 before anything is sent, and sends 16', function (Preset $preset): void {
        $transport = new FakeTransport();
        $below = new Request(Responses::MODEL, [Message::user('Hi.')], 30.0, maxOutputTokens: 15);

        $error = Talk::errorOf(fn() => PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'))->complete($below));

        $streamed = Talk::failedIn(Talk::events(PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'))->stream($below)));

        expect($error->reason)->toBe(ErrorReason::Rejected)
            ->and($error->attempts)->toBe(0)
            ->and($streamed->error->reason)->toBe(ErrorReason::Rejected)
            ->and($streamed->error->attempts)->toBe(0)
            ->and($transport->requests())->toBe([]);

        $at = new Request(Responses::MODEL, [Message::user('Hi.')], 30.0, maxOutputTokens: 16);
        $transport->willReturn(openAiPlain())->willStream(200, ['Content-Type' => 'text/event-stream'], ...openAiPlainStream());
        $gateway = PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'));
        $gateway->complete($at);
        Talk::finishedIn(Talk::events($gateway->stream($at)));

        expect(Responses::sent($transport)['max_output_tokens'] ?? null)->toBe(16)
            ->and(Responses::sent($transport, 1)['max_output_tokens'] ?? null)->toBe(16);
    })->with(openAiEntries());

    it('writes strict on every tool and on the response format: true only where the schema fits the subset', function (Preset $preset): void {
        $transport = (new FakeTransport())->willReturn(openAiPlain());
        $request = Responses::request()->withTools([Responses::lookup()]);

        PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'))->complete($request);
        $transport->willReturn(PresetProof::fixture(openAiFixtures(), ContractFixture::StructuredValid));
        PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'))->complete(Responses::request()->withResponseFormat(Responses::trip()));

        expect(Responses::sent($transport)['tools'][0]['strict'] ?? null)->toBeFalse()
            ->and(Responses::sent($transport, 1)['text']['format']['strict'] ?? null)->toBeTrue();
    })->with(openAiEntries());

    it('lists its models at its own address', function (Preset $preset, string $baseUrl): void {
        $transport = (new FakeTransport())->willReturn(new HttpResponse(200, [], '{"object":"list","data":[{"id":"example-reasoner-1","object":"model","created":1790000000,"owned_by":"example-owner"}]}'));

        $models = PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'))->models(10.0);

        expect($models[0]->id)->toBe('example-reasoner-1')
            ->and($transport->requests()[0]->method)->toBe('GET')
            ->and($transport->requests()[0]->url)->toBe($baseUrl . '/models');
    })->with(openAiEntries());

    it('takes no other credentials, and no base URL of the customer', function (Preset $preset): void {
        foreach ([new HeaderKey('key-of-the-test'), new BearerToken(new FixedTokenSupplier('token-of-the-test')), new NoCredentials()] as $credentials) {
            expect(fn() => PresetProof::gateway($preset, new FakeTransport(), $credentials))
                ->toThrow(GatewayException::class);
        }

        // A made-up host, the host of each entry, and the host of another provider: none can be given.
        foreach (['https://elsewhere.example.test/v1', 'https://api.openai.com/v1', 'https://eu.api.openai.com/v1', 'https://us.api.openai.com/v1', 'https://api.x.ai/v1'] as $baseUrl) {
            try {
                GatewayFactory::resolveBaseUrl($preset, new GatewayConfig(RetryPolicy::none(), $baseUrl));
                $reason = null;
            } catch (GatewayException $refusal) {
                $reason = $refusal->reason;
            }
            expect($reason)->toBe(ErrorReason::NotConfigured, $baseUrl);
        }
    })->with(openAiEntries());
});

describe('the host of each entry', function (): void {
    it('never sends to the host of the other entry, also after a 401 and after a redirect to it', function (Preset $preset, string $baseUrl): void {
        $other = PresetProof::host($baseUrl) === 'api.openai.com' ? 'https://eu.api.openai.com/v1' : 'https://api.openai.com/v1';
        $transport = (new FakeTransport())
            ->willReturn(openAiFixtures()->failed(401, 'Incorrect API key provided.'))
            ->willReturn(openAiPlain())
            ->willReturn(new HttpResponse(307, ['Location' => $other . '/responses'], ''))
            ->willReturn(new HttpResponse(301, ['Location' => $other . '/responses'], ''))
            ->willReturn(openAiPlain());
        $gateway = PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'), retry: new RetryPolicy([1.0, 1.0], 5.0));

        // A redirect is never followed and never retried: it fails as unavailable, and the next call goes to the
        // same address as before.
        expect(PresetProof::outcomes($gateway, Responses::request(), 4))->toBe(['credentials_rejected', 'answer', 'unavailable', 'unavailable'])
            ->and($transport->remaining())->toBe(1);
        foreach (PresetProof::urls($transport) as $url) {
            expect(PresetProof::host($url))->toBe(PresetProof::host($baseUrl))
                ->and($url)->toBe($baseUrl . '/responses');
        }
        expect(count($transport->requests()))->toBe(4);
    })->with(openAiEntries());

    it('never streams from the host of the other entry, also after a 401 and after a redirect to it', function (Preset $preset, string $baseUrl): void {
        $other = PresetProof::host($baseUrl) === 'api.openai.com' ? 'https://eu.api.openai.com/v1' : 'https://api.openai.com/v1';
        $transport = (new FakeTransport())
            ->willReturn(openAiFixtures()->failed(401, 'Incorrect API key provided.'))
            ->willStream(200, ['Content-Type' => 'text/event-stream'], ...openAiPlainStream())
            ->willReturn(new HttpResponse(307, ['Location' => $other . '/responses'], ''))
            ->willReturn(new HttpResponse(301, ['Location' => $other . '/responses'], ''))
            ->willStream(200, ['Content-Type' => 'text/event-stream'], ...openAiPlainStream());
        $gateway = PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'), retry: new RetryPolicy([1.0, 1.0], 5.0));

        expect(openAiStreamOutcomes($gateway, Responses::request(), 4))->toBe(['credentials_rejected', 'answer', 'unavailable', 'unavailable'])
            ->and($transport->remaining())->toBe(1);
        foreach (PresetProof::urls($transport) as $url) {
            expect($url)->toBe($baseUrl . '/responses');
        }
        expect(count($transport->requests()))->toBe(4);
    })->with(openAiEntries());

    it('has a host of its own', function (): void {
        expect(PresetProof::host((string) OpenAi::preset()->defaultBaseUrl))->toBe('api.openai.com')
            ->and(PresetProof::host((string) OpenAiEu::preset()->defaultBaseUrl))->toBe('eu.api.openai.com');
    });
});

describe('a tool round', function (): void {
    it('sends the output list of the answer back unchanged, before the result of the call', function (Preset $preset): void {
        $transport = (new FakeTransport())
            ->willReturn(PresetProof::fixture(openAiFixtures(), ContractFixture::ToolCallWithOpaqueData))
            ->willReturn(openAiPlain());
        $gateway = PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'));
        $request = Responses::request(Message::user('Where to?'))->withTools([Responses::lookup()]);

        $first = $gateway->complete($request);
        $call = $first->toolCalls[0];
        $second = $gateway->complete($request->withMessages([Message::user('Where to?'), $first->toMessage(), Message::toolResult($call->id, $call->name, '{"degrees":18}')]));
        $input = Responses::sent($transport, 1)['input'];
        $kept = json_decode(PresetProof::fixture(openAiFixtures(), ContractFixture::ToolCallWithOpaqueData)->body, true)['output'];

        expect($first->opaque)->not->toBeNull()
            ->and($second->text)->toBe('Hello.')
            ->and(array_slice($input, 1, count($kept)))->toBe($kept)
            ->and($input[1 + count($kept)])->toBe(['type' => 'function_call_output', 'call_id' => $call->id, 'output' => '{"degrees":18}'])
            ->and(Responses::sent($transport, 1)['store'])->toBeFalse();
    })->with(openAiEntries());
});

describe('the key', function (): void {
    it('is in no output of the entry, of a gateway built from it, of its answer or of its failure', function (Preset $preset): void {
        $observer = new RecordingObserver();
        $transport = (new FakeTransport())
            ->willReturn(openAiPlain())
            ->willReturn(new HttpResponse(401, ['X-Echo' => LEAK_MARKER], '{"error":{"message":"Incorrect API key provided: ' . LEAK_MARKER . '","type":"invalid_request_error","param":null,"code":"invalid_api_key"}}'));
        $gateway = PresetProof::gateway($preset, $transport, new BearerKey(LEAK_MARKER), ['organization' => 'org-example01', 'project' => 'proj_example01'], observer: $observer);

        $answer = $gateway->complete(Responses::request());
        $failure = null;
        try {
            $gateway->complete(Responses::request());
        } catch (GatewayException $thrown) {
            $failure = $thrown;
        }

        expect($failure)->not->toBeNull();
        expectNoMarker([
            'var_export of the entry' => var_export($preset, true),
            'json_encode of the entry' => (string) json_encode($preset),
            ...valueForms($gateway),
            ...valueForms($answer),
            ...exceptionForms($failure ?? new RuntimeException()),
            ...array_merge(...array_map(fn($report): array => valueForms($report->request), $observer->started)),
        ]);
    })->with(openAiEntries());
});
