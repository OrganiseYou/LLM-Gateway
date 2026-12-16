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
use OrganiseYou\LlmGateway\Testing\ContractFixture;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Presets\Grok;
use OrganiseYou\LlmGateway\Tests\Support\FixedTokenSupplier;
use OrganiseYou\LlmGateway\Tests\Support\PresetProof;
use OrganiseYou\LlmGateway\Tests\Support\RecordingObserver;
use OrganiseYou\LlmGateway\Tests\Support\Responses;
use OrganiseYou\LlmGateway\Tests\Support\ResponsesFixtures;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

// The entry `grok` (docs/design/adapters.md, section 9, row 17), defined under tests/Presets (decision G140). Every
// value is checked against the design and docs/providers/grok.md; the answers are the Responses adapter's own
// fixtures of the set `whole-calls`, which were written for these options (G183).

const GROK_BASE_URL = 'https://api.x.ai/v1';

/**
 * What a request to this provider must never hold: its server-side tools and live search, and the fields that keep
 * state, identify a user or change sampling (docs/providers/grok.md, "The Responses format", 1 and 6;
 * docs/design/adapters.md, 4.4.2).
 */
const GROK_NEVER_SENT = [
    'search_parameters', 'web_search_options', 'max_turns', 'guidelines', 'min_p', 'top_k', 'top_p',
    'previous_response_id', 'conversation', 'background', 'instructions', 'metadata', 'truncation',
    'context_management', 'prompt_cache_key', 'safety_identifier', 'user', 'service_tier', 'reasoning',
    'reasoning_effort', 'parallel_tool_calls', 'stop', 'frequency_penalty', 'presence_penalty', 'logprobs',
    'top_logprobs', 'stream_options', 'deferred',
];

/** The type words of the server-side tools the provider file names. */
const GROK_SERVER_TOOLS = ['web_search', 'x_search', 'code_interpreter', 'code_execution', 'image_generation', 'collections_search', 'file_search', 'mcp'];

function grokFixtures(): ResponsesFixtures
{
    return new ResponsesFixtures(ResponsesFixtures::WHOLE_CALLS);
}

function grokPlain(): HttpResponse
{
    return PresetProof::fixture(grokFixtures(), ContractFixture::PlainAnswer);
}

/**
 * Requests of every kind a caller can send: plain, with tools and each tool choice, with a response format, with
 * both, with a maximum and a temperature, and a tool round that carries the output list back.
 *
 * @return array<string, Request>
 */
function grokRequests(): array
{
    $plain = new Request(Responses::MODEL, [Message::system('Be brief.'), Message::user('Say hello.')], 30.0);
    $tools = $plain->withTools([Responses::lookup(), Responses::lookup('weather')]);
    $first = PresetProof::gateway(Grok::preset(), (new FakeTransport())->willReturn(PresetProof::fixture(grokFixtures(), ContractFixture::ToolCallWithOpaqueData)), new BearerKey('key-of-the-test'))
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

/**
 * The body every kind of request sends, through complete() and as a stream.
 *
 * @return array<string, array<string, mixed>> by kind and operation
 */
function grokBodiesSent(): array
{
    $bodies = [];
    foreach (grokRequests() as $kind => $request) {
        $whole = (new FakeTransport())->willReturn(grokPlain());
        PresetProof::gateway(Grok::preset(), $whole, new BearerKey('key-of-the-test'))->complete($request);
        $streamed = (new FakeTransport())->willStream(200, ['Content-Type' => 'text/event-stream'], ...grokFixtures()->stream(ContractFixture::PlainAnswer));
        Talk::finishedIn(Talk::events(PresetProof::gateway(Grok::preset(), $streamed, new BearerKey('key-of-the-test'))->stream($request)));

        foreach (['complete' => $whole, 'stream' => $streamed] as $operation => $transport) {
            expect($transport->requests()[0]->url)->toBe(GROK_BASE_URL . '/responses');
            $body = Responses::sent($transport);
            if ($kind === 'a tool round') {
                // The kept output list goes back as it came, its item ids with it, after the system and user
                // message and before the result of the call.
                $kept = grokKept();
                $replayed = array_slice($body['input'], 2, count($kept));
                expect($replayed)->toBe($kept, $operation)
                    ->and(array_column($replayed, 'id'))->toBe(array_column($kept, 'id'), $operation)
                    ->and(array_column($replayed, 'id'))->not->toBe([], $operation)
                    ->and($body['input'][2 + count($kept)]['type'] ?? null)->toBe('function_call_output', $operation);
            }
            $bodies[$kind . ', ' . $operation] = $body + ['(raw)' => $transport->requests()[0]->body];
        }
    }

    return $bodies;
}

/**
 * The output list of the answer with reasoning and a call, as the fixture holds it: what a tool round sends back.
 *
 * @return list<array<string, mixed>>
 */
function grokKept(): array
{
    return json_decode(PresetProof::fixture(grokFixtures(), ContractFixture::ToolCallWithOpaqueData)->body, true)['output'];
}

/**
 * The plain answer as a stream, with `data: [DONE]` after its last event.
 *
 * @return list<string>
 */
function grokPlainStream(): array
{
    return grokFixtures()->stream(ContractFixture::PlainAnswer);
}

/**
 * What each of a number of streams of the same request ended in: "answer", or the reason it failed with.
 *
 * @return list<string>
 */
function grokStreamOutcomes(Gateway $gateway, Request $request, int $calls): array
{
    $outcomes = [];
    for ($call = 0; $call < $calls; $call++) {
        $events = Talk::events($gateway->stream($request));
        $last = $events[count($events) - 1] ?? null;
        $outcomes[] = $last instanceof StreamFailed ? $last->error->reason->value : 'answer';
    }

    return $outcomes;
}

describe('what the entry says', function (): void {
    it('names its adapter, its fixed address, the bearer key, no fields, and its option not to store', function (): void {
        $preset = Grok::preset();

        expect($preset->id)->toBe('grok')
            ->and($preset->label)->toBe('Grok (xAI)')
            ->and($preset->adapter)->toBe(ResponsesAdapter::class)
            ->and($preset->baseUrlRule)->toBe(BaseUrlRule::Fixed)
            ->and($preset->defaultBaseUrl)->toBe(GROK_BASE_URL)
            ->and($preset->credentialKinds)->toBe([CredentialKind::BearerKey])
            ->and($preset->keyHeader)->toBeNull()
            ->and($preset->fields)->toBe([])
            ->and($preset->sendsNoStoreOption)->toBeTrue()
            ->and($preset->modelOverrides)->toBe([])
            // Row 17: only what differs from the defaults of the adapter (4.4.1).
            ->and($preset->adapterOptions)->toBe([
                'tool_strict' => 'omit',
                'json_schema_strict' => 'omit',
                'tools_with_structured_output' => 'native',
            ])
            // The options the adapter was proven with in its own contract test of this set.
            ->and($preset->adapterOptions)->toBe(Responses::GROK_OPTIONS);
    });

    it('has a description, a data location and a storage note, with links the provider file records', function (): void {
        $preset = Grok::preset();

        foreach ([$preset->description, $preset->dataLocation, $preset->storageNote] as $text) {
            expect(trim($text))->not->toBe('');
        }
        foreach ([$preset->dataLocationSource, $preset->storageNoteSource] as $link) {
            expect($link)->toBeString()
                ->and(parse_url((string) $link, PHP_URL_SCHEME))->toBe('https')
                // The provider's pages moved to docs.grok.com; the older addresses redirect there (provider file).
                ->and(PresetProof::host((string) $link))->toBeIn(['docs.x.ai', 'docs.grok.com'])
                ->and(PresetProof::providerFile('grok'))->toContain((string) $link);
        }
    });

    // The texts are data a customer reads: a change to one of them must be deliberate, so each is pinned whole.
    it('says exactly this, with exactly these links', function (): void {
        $preset = Grok::preset();

        expect($preset->description)->toBe('Grok through xAI\'s API at its global address, in the Responses format; you need an API key of your team, made on the "API Keys" page of the xAI Console (console.x.ai).')
            ->and($preset->dataLocation)->toBe('No processing location is promised on this address: "SpaceXSI may route requests between regions for capacity or reliability, so the processing location is not guaranteed."; xAI documents no EU address and no EU processing option (condensed reading).')
            ->and($preset->dataLocationSource)->toBe('https://docs.x.ai/developers/regions')
            ->and($preset->storageNote)->toBe('The request option store: false is sent on every request, which keeps the request and the answer from being stored "for later retrieval" (xAI\'s Responses reference); it does not end the abuse auditing: "all API requests and responses are stored on our servers (encrypted at rest) for 30 days" and then deleted, and only Zero Data Retention, a setting of the whole team that a team admin switches on in the xAI Console, ends that storage; "SpaceXSI never trains on your API inputs or outputs without your explicit permission." (condensed reading).')
            ->and($preset->storageNoteSource)->toBe('https://docs.grok.com/developers/faq/security');
    });

    // The provider file read its pages through a reader that shortens long quotes (its top note): every text that
    // quotes it ends with the mark (G310).
    it('quotes the provider file word for word', function (string $field, string $quote): void {
        $preset = Grok::preset();
        $file = (string) preg_replace('/\s+/', ' ', str_replace('`', '', PresetProof::providerFile('grok')));
        $text = $field === 'dataLocation' ? $preset->dataLocation : $preset->storageNote;

        expect($file)->toContain($quote)
            ->and($text)->toContain($quote)
            ->and($text)->toEndWith('(condensed reading).')
            ->and($file)->toContain('shortens long quotes');
    })->with([
        'the processing location' => ['dataLocation', 'SpaceXSI may route requests between regions for capacity or reliability, so the processing location is not guaranteed.'],
        'what store: false keeps' => ['storageNote', 'for later retrieval'],
        'the abuse auditing' => ['storageNote', 'all API requests and responses are stored on our servers (encrypted at rest) for 30 days'],
        'the training' => ['storageNote', 'SpaceXSI never trains on your API inputs or outputs without your explicit permission.'],
    ]);

    it('says in its storage note that store: false does not end the 30-day audit storage, and what does', function (): void {
        $note = Grok::preset()->storageNote;

        expect($note)->toContain('store: false is sent on every request')
            ->and($note)->toContain('it does not end the abuse auditing')
            ->and($note)->toContain('for 30 days')
            ->and($note)->toContain('only Zero Data Retention')
            ->and(PresetProof::providerFile('grok'))->toContain('`store: false` does not end the 30-day audit storage');
    });

    it('names no header that carries a credential at the provider', function (): void {
        expect(Grok::preset()->fields)->toBe([])
            ->and(Grok::preset()->keyHeader)->toBeNull();
    });
});

describe('a gateway built from the entry', function (): void {
    it('reports the capabilities of section 6.2, field by field', function (): void {
        $capabilities = PresetProof::gateway(Grok::preset(), new FakeTransport(), new BearerKey('key-of-the-test'))->capabilities(Responses::MODEL);

        expect(PresetProof::fields($capabilities))->toBe([
            'toolCalling' => Support::Native,
            'forcedToolCall' => Support::Native,
            'parallelToolCalls' => Support::Native,
            'structuredOutput' => Support::Native,
            'toolsWithStructuredOutput' => Support::Native,
            'streaming' => Support::Native,
            'modelListing' => Support::Native,
            'contextLength' => null,
            'temperature' => Support::Native,
            'singleToolCall' => Support::Native,
        ]);
    });

    it('sends to its own address with the bearer key, and gets an answer, whole and streamed', function (): void {
        $transport = (new FakeTransport())
            ->willReturn(grokPlain())
            ->willStream(200, ['Content-Type' => 'text/event-stream'], ...grokFixtures()->stream(ContractFixture::PlainAnswer));
        $gateway = PresetProof::gateway(Grok::preset(), $transport, new BearerKey('key-of-the-test'));

        $answer = $gateway->complete(Responses::request());
        $finished = Talk::finishedIn(Talk::events($gateway->stream(Responses::request())));

        expect($answer->text)->toBe('Hello.')
            ->and($finished->answer->text)->toBe('Hello.');
        foreach ($transport->requests() as $sent) {
            expect($sent->method)->toBe('POST')
                ->and($sent->url)->toBe(GROK_BASE_URL . '/responses')
                ->and($sent->allHeaders()['Authorization'] ?? null)->toBe('Bearer key-of-the-test')
                ->and(array_keys($sent->secretHeaders))->toBe(['Authorization']);
        }
    });

    it('sends store: false and never previous_response_id, on every request, whole and streamed', function (): void {
        foreach (grokBodiesSent() as $case => $body) {
            expect($body['store'] ?? null)->toBeFalse($case)
                ->and($body['include'] ?? null)->toBe(['reasoning.encrypted_content'], $case)
                ->and(array_key_exists('previous_response_id', $body))->toBeFalse($case);
        }
    });

    it('never enables a server-side tool or live search, whole and streamed', function (): void {
        foreach (grokBodiesSent() as $case => $body) {
            $raw = $body['(raw)'];
            unset($body['(raw)']);

            expect(array_diff(array_keys($body), Responses::FIELDS))->toBe([], $case)
                ->and(array_intersect(array_keys($body), GROK_NEVER_SENT))->toBe([], $case);
            foreach ($body['tools'] ?? [] as $tool) {
                expect($tool['type'] ?? null)->toBe('function', $case);
            }
            foreach (GROK_SERVER_TOOLS as $word) {
                expect($raw)->not->toContain('"' . $word . '"', $case);
            }
            expect(is_array($body['tool_choice'] ?? null) ? $body['tool_choice']['type'] : 'function')->toBe('function', $case);
        }
        // Each word the test looks for is one the provider file names.
        foreach (['search_parameters', 'web_search_options', 'max_turns', 'web_search', 'x_search', 'code_interpreter'] as $word) {
            expect(PresetProof::providerFile('grok'))->toContain('`' . $word . '`');
        }
    });

    it('writes no strict on a tool or on the response format, and sends tools with a response format in one request', function (): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(grokFixtures(), ContractFixture::StructuredValid));
        $request = Responses::request()->withTools([Responses::lookup()])->withResponseFormat(Responses::trip());

        PresetProof::gateway(Grok::preset(), $transport, new BearerKey('key-of-the-test'))->complete($request);
        $body = Responses::sent($transport);

        expect($body['tools'][0])->not->toHaveKey('strict')
            ->and($body['text']['format']['type'] ?? null)->toBe('json_schema')
            ->and($body['text']['format'])->not->toHaveKey('strict');
    });

    it('sends any maximum of output tokens the caller gives', function (): void {
        $transport = (new FakeTransport())->willReturn(grokPlain());

        PresetProof::gateway(Grok::preset(), $transport, new BearerKey('key-of-the-test'))->complete(new Request(Responses::MODEL, [Message::user('Hi.')], 30.0, maxOutputTokens: 1));

        expect(Responses::sent($transport)['max_output_tokens'] ?? null)->toBe(1);
    });

    it('lists its models at its own address, with their context length and aliases', function (): void {
        $transport = (new FakeTransport())->willReturn(new HttpResponse(200, [], '{"object":"list","data":[{"id":"example-grok-1","aliases":["example-grok-latest"],"created":1790000000,"object":"model","owned_by":"example-owner","context_length":256000}]}'));

        $models = PresetProof::gateway(Grok::preset(), $transport, new BearerKey('key-of-the-test'))->models(10.0);

        expect($models[0]->id)->toBe('example-grok-1')
            ->and($models[0]->contextLength)->toBe(256000)
            ->and($models[0]->aliases)->toBe(['example-grok-latest'])
            ->and($transport->requests()[0]->method)->toBe('GET')
            ->and($transport->requests()[0]->url)->toBe(GROK_BASE_URL . '/models');
    });

    // The provider says a 400 can mean an incorrect key; without a documented body nothing tells it apart (G71).
    it('reads a 400 as rejected and a 401 as credentials_rejected', function (): void {
        $transport = (new FakeTransport())
            ->willReturn(grokFixtures()->failed(400, 'invalid_argument'))
            ->willReturn(grokFixtures()->failed(401, 'unauthorized'));

        expect(PresetProof::outcomes(PresetProof::gateway(Grok::preset(), $transport, new BearerKey('key-of-the-test')), Responses::request(), 2))
            ->toBe(['rejected', 'credentials_rejected']);
    });

    it('takes no other credentials, and no base URL of the customer', function (): void {
        foreach ([new HeaderKey('key-of-the-test'), new BearerToken(new FixedTokenSupplier('token-of-the-test')), new NoCredentials()] as $credentials) {
            expect(fn() => PresetProof::gateway(Grok::preset(), new FakeTransport(), $credentials))
                ->toThrow(GatewayException::class);
        }

        // A made-up host, its own host, its US address and the host of another provider: none can be given.
        foreach (['https://elsewhere.example.test/v1', GROK_BASE_URL, 'https://us.api.x.ai/v1', 'https://api.openai.com/v1'] as $baseUrl) {
            try {
                GatewayFactory::resolveBaseUrl(Grok::preset(), new GatewayConfig(RetryPolicy::none(), $baseUrl));
                $reason = null;
            } catch (GatewayException $refusal) {
                $reason = $refusal->reason;
            }
            expect($reason)->toBe(ErrorReason::NotConfigured, $baseUrl);
        }
    });
});

describe('the host of the entry', function (): void {
    it('never sends to another host, also after a 401 and after a redirect', function (string $other): void {
        $transport = (new FakeTransport())
            ->willReturn(grokFixtures()->failed(401, 'unauthorized'))
            ->willReturn(grokPlain())
            ->willReturn(new HttpResponse(307, ['Location' => $other . '/responses'], ''))
            ->willReturn(new HttpResponse(301, ['Location' => $other . '/responses'], ''))
            ->willReturn(grokPlain());
        $gateway = PresetProof::gateway(Grok::preset(), $transport, new BearerKey('key-of-the-test'), retry: new RetryPolicy([1.0, 1.0], 5.0));

        // A redirect is never followed and never retried: it fails as unavailable, and the next call goes to the
        // same address as before.
        expect(PresetProof::outcomes($gateway, Responses::request(), 4))->toBe(['credentials_rejected', 'answer', 'unavailable', 'unavailable'])
            ->and($transport->remaining())->toBe(1);
        foreach (PresetProof::urls($transport) as $url) {
            expect(PresetProof::host($url))->toBe('api.x.ai')
                ->and($url)->toBe(GROK_BASE_URL . '/responses');
        }
        expect(count($transport->requests()))->toBe(4);
    })->with([
        'its US address' => ['https://us.api.x.ai/v1'],
        'a host on the status site' => ['https://eu-west-1.api.x.ai/v1'],
        'another provider' => ['https://api.openai.com/v1'],
    ]);

    it('never streams from another host, also after a 401 and after a redirect', function (string $other): void {
        $transport = (new FakeTransport())
            ->willReturn(grokFixtures()->failed(401, 'unauthorized'))
            ->willStream(200, ['Content-Type' => 'text/event-stream'], ...grokPlainStream())
            ->willReturn(new HttpResponse(307, ['Location' => $other . '/responses'], ''))
            ->willReturn(new HttpResponse(301, ['Location' => $other . '/responses'], ''))
            ->willStream(200, ['Content-Type' => 'text/event-stream'], ...grokPlainStream());
        $gateway = PresetProof::gateway(Grok::preset(), $transport, new BearerKey('key-of-the-test'), retry: new RetryPolicy([1.0, 1.0], 5.0));

        expect(grokStreamOutcomes($gateway, Responses::request(), 4))->toBe(['credentials_rejected', 'answer', 'unavailable', 'unavailable'])
            ->and($transport->remaining())->toBe(1);
        foreach (PresetProof::urls($transport) as $url) {
            expect($url)->toBe(GROK_BASE_URL . '/responses');
        }
        expect(count($transport->requests()))->toBe(4);
    })->with([
        'its US address' => ['https://us.api.x.ai/v1'],
        'a host on the status site' => ['https://eu-west-1.api.x.ai/v1'],
        'another provider' => ['https://api.openai.com/v1'],
    ]);
});

describe('a tool round', function (): void {
    it('sends the output list of the answer back unchanged, before the result of the call', function (): void {
        $transport = (new FakeTransport())
            ->willReturn(PresetProof::fixture(grokFixtures(), ContractFixture::ToolCallWithOpaqueData))
            ->willReturn(grokPlain());
        $gateway = PresetProof::gateway(Grok::preset(), $transport, new BearerKey('key-of-the-test'));
        $request = Responses::request(Message::user('Where to?'))->withTools([Responses::lookup()]);

        $first = $gateway->complete($request);
        $call = $first->toolCalls[0];
        $second = $gateway->complete($request->withMessages([Message::user('Where to?'), $first->toMessage(), Message::toolResult($call->id, $call->name, '{"degrees":18}')]));
        $input = Responses::sent($transport, 1)['input'];
        $kept = json_decode(PresetProof::fixture(grokFixtures(), ContractFixture::ToolCallWithOpaqueData)->body, true)['output'];

        expect($first->opaque)->not->toBeNull()
            ->and($second->text)->toBe('Hello.')
            ->and(array_slice($input, 1, count($kept)))->toBe($kept)
            ->and($input[1 + count($kept)])->toBe(['type' => 'function_call_output', 'call_id' => $call->id, 'output' => '{"degrees":18}'])
            ->and(Responses::sent($transport, 1)['store'])->toBeFalse();
    });
});

describe('the key', function (): void {
    it('is in no output of the entry, of a gateway built from it, of its answer or of its failure', function (): void {
        $preset = Grok::preset();
        $observer = new RecordingObserver();
        $transport = (new FakeTransport())
            ->willReturn(grokPlain())
            ->willReturn(new HttpResponse(401, ['X-Echo' => LEAK_MARKER], '{"code":"' . LEAK_MARKER . '","error":"Incorrect API key provided: ' . LEAK_MARKER . '"}'));
        $gateway = PresetProof::gateway($preset, $transport, new BearerKey(LEAK_MARKER), observer: $observer);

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
    });
});
