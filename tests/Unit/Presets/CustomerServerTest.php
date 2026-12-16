<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Adapter\OpenAiCompatible\ChatCompletionsAdapter;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerToken;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Contract\Credentials\Credentials;
use OrganiseYou\LlmGateway\Contract\Credentials\HeaderKey;
use OrganiseYou\LlmGateway\Contract\Credentials\NoCredentials;
use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\Gateway;
use OrganiseYou\LlmGateway\Contract\GatewayException;
use OrganiseYou\LlmGateway\Contract\Message;
use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Contract\Stream\StreamFinished;
use OrganiseYou\LlmGateway\Contract\Stream\TextDelta;
use OrganiseYou\LlmGateway\Contract\Support;
use OrganiseYou\LlmGateway\Contract\ToolChoice;
use OrganiseYou\LlmGateway\GatewayConfig;
use OrganiseYou\LlmGateway\GatewayFactory;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Preset\Preset;
use OrganiseYou\LlmGateway\Testing\ContractFixture;
use OrganiseYou\LlmGateway\Testing\FakeClock;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Presets\Pleias;
use OrganiseYou\LlmGateway\Tests\Presets\SiloAi;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletions;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletionsFixtures;
use OrganiseYou\LlmGateway\Tests\Support\FixedTokenSupplier;
use OrganiseYou\LlmGateway\Tests\Support\PresetProof;
use OrganiseYou\LlmGateway\Tests\Support\RecordingObserver;
use OrganiseYou\LlmGateway\Transport\HttpResponse;
use OrganiseYou\LlmGateway\Transport\NullAttemptObserver;

// The two entries `silo-ai` and `pleias` (docs/design/adapters.md, section 9, rows 10 and 12; section 7), defined
// under tests/Presets (decision G140): providers without a hosted chat API, whose open models the customer runs on its
// own server (G9). There is no `kyutai` entry (G62). Every value is checked against the design and the provider files
// docs/providers/silo-ai.md and pleias.md; the answers are the adapter's own fixtures of the set that fits the options
// of each entry, the default set for `silo-ai` (tools) and the minimal set for `pleias` (no tools).

/** The address of the customer's own server: made up. */
const CUSTOMER_SERVER = 'https://inference.example.test/v1';

/**
 * @return array<string, array{Preset, string, string}> the entry, the provider file and a model it suggests, by id
 */
function customerServerEntries(): array
{
    return [
        'silo-ai' => [SiloAi::preset(), 'silo-ai', 'LumiOpen/Llama-Poro-2-8B-Instruct'],
        'pleias' => [Pleias::preset(), 'pleias', 'PleIAs/baguettotron-600m'],
    ];
}

function customerServerFixtures(Preset $preset): ChatCompletionsFixtures
{
    return new ChatCompletionsFixtures($preset->id === 'pleias' ? ChatCompletionsFixtures::MINIMAL : ChatCompletionsFixtures::PLAIN);
}

function customerServerRequest(string $model, Message ...$messages): Request
{
    return new Request($model, $messages === [] ? [Message::user('Say hello.')] : array_values($messages), 30.0);
}

/**
 * A gateway built from the entry on the fake transport, at the customer's address unless another (or none) is given.
 */
function customerServerGateway(Preset $preset, FakeTransport $transport, #[SensitiveParameter] Credentials $credentials, ?string $baseUrl = CUSTOMER_SERVER, ?RetryPolicy $retry = null, ?RecordingObserver $observer = null): Gateway
{
    return GatewayFactory::create(
        $preset,
        $credentials,
        $transport,
        new GatewayConfig($retry ?? RetryPolicy::none(), $baseUrl, [], $observer ?? new NullAttemptObserver(), new FakeClock()),
    );
}

describe('what the entries say', function (): void {
    it('names its adapter, no address of its own, no key or a bearer key, no fields, and no option not to store', function (Preset $preset): void {
        expect($preset->adapter)->toBe(ChatCompletionsAdapter::class)
            ->and($preset->baseUrlRule)->toBe(BaseUrlRule::CustomerMust)
            ->and($preset->defaultBaseUrl)->toBeNull()
            ->and($preset->credentialKinds)->toBe([CredentialKind::None, CredentialKind::BearerKey])
            ->and($preset->keyHeader)->toBeNull()
            ->and($preset->fields)->toBe([])
            ->and($preset->sendsNoStoreOption)->toBeFalse()
            ->and($preset->modelOverrides)->toBe([])
            ->and(array_key_exists('store_field', $preset->adapterOptions))->toBeFalse();
    })->with(customerServerEntries());

    it('has the options of its row of section 9, and only those', function (): void {
        expect(SiloAi::preset()->adapterOptions)->toBe([
            'max_tokens_field' => 'max_tokens',
            'named_tool_choice' => 'unsupported',
            'parallel_tool_calls' => 'none',
            'structured_output' => 'emulated',
            'streaming' => 'emulated',
            'stream_usage' => 'unasked',
        ])
            ->and(Pleias::preset()->adapterOptions)->toBe([
                'max_tokens_field' => 'max_tokens',
                'tool_calling' => 'none',
                'structured_output' => 'emulated',
                'streaming' => 'emulated',
                'stream_usage' => 'unasked',
                'inline_reasoning' => 'strip',
            ])
            // The minimal set of fixtures was written for the options of `pleias` without the inline reasoning.
            ->and(array_diff_key(Pleias::preset()->adapterOptions, ['inline_reasoning' => true]))
            ->toEqualCanonicalizing(['tool_calling' => 'none', 'structured_output' => 'emulated', 'streaming' => 'emulated', 'stream_usage' => 'unasked', 'max_tokens_field' => 'max_tokens']);
    });

    it('has its id and label, and the dropped provider has no entry', function (): void {
        expect([SiloAi::preset()->id, SiloAi::preset()->label])->toBe(['silo-ai', 'Silo AI (AMD)'])
            ->and([Pleias::preset()->id, Pleias::preset()->label])->toBe(['pleias', 'Pleias'])
            // G62: Kyutai is dropped; no definition is written for it.
            ->and(glob(dirname(__DIR__, 2) . '/Presets/*.php'))->not->toContain(dirname(__DIR__, 2) . '/Presets/Kyutai.php');
    });

    it('has a description, a data location and a storage note, the location with a link the provider file records', function (Preset $preset, string $file): void {
        foreach ([$preset->description, $preset->dataLocation, $preset->storageNote] as $text) {
            expect(trim($text))->not->toBe('');
        }
        expect(parse_url((string) $preset->dataLocationSource, PHP_URL_SCHEME))->toBe('https')
            ->and(PresetProof::host((string) $preset->dataLocationSource))->toBeIn(['huggingface.co', 'pleias.ai'])
            ->and(PresetProof::providerFile($file))->toContain((string) $preset->dataLocationSource)
            // No page of the provider states what it keeps of a request: there is no request to it (decision G221).
            ->and($preset->storageNoteSource)->toBeNull();
    })->with(customerServerEntries());

    // The texts are data a customer reads: a change to one of them must be deliberate, so each is pinned whole.
    it('says exactly this, with exactly this link', function (Preset $preset, string $description, string $dataLocation, string $source, string $storageNote): void {
        expect($preset->description)->toBe($description)
            ->and($preset->dataLocation)->toBe($dataLocation)
            ->and($preset->dataLocationSource)->toBe($source)
            ->and($preset->storageNote)->toBe($storageNote)
            ->and($preset->storageNoteSource)->toBeNull();
    })->with([
        'silo-ai' => [
            SiloAi::preset(),
            'You need one of Silo AI\'s open models running on your own server that speaks the OpenAI chat-completions format, for example vLLM, at an address you give and with the key you set on that server, if it asks for one, because Silo AI and AMD offer no hosted chat API; suggested models are LumiOpen/Llama-Poro-2-8B-Instruct, LumiOpen/Llama-Poro-2-70B-Instruct, LumiOpen/Llama-Poro-2-8B-Long-Instruct and LumiOpen/Poro-34B-chat, while Viking is published as base models only and is not a chat model.',
            'Wherever you run the model: no request goes to Silo AI or AMD, neither states a processing location for chat requests, and each model\'s page says "This model isn\'t deployed by any Inference Provider."',
            'https://huggingface.co/LumiOpen/Llama-Poro-2-8B-Instruct',
            'No request option against storing, and none is needed: no request reaches Silo AI or AMD, and storing and logging are settings of your own server.',
        ],
        'pleias' => [
            Pleias::preset(),
            'You need one of Pleias\'s open models running behind your own OpenAI-compatible server, for example vLLM or llama.cpp, at an address you give and with the key you set on that server, if it asks for one, because Pleias offers no hosted chat API; suggested models are PleIAs/Baguettotron, PleIAs/baguettotron-600m, PleIAs/Baguettotron-MoE, PleIAs/Monad (one turn only) and PleIAs/Pleias-SLM-RAG, which are trained without a system message, call no tools and have small windows (2,048 tokens for prompt, reasoning and answer on the 600M and MoE models), while the Pleias-RAG models have no chat template and do not work here.',
            'On your own machines, because you run the model: Pleias says its stack "Can run entirely on your own infrastructure - on-premise or on-device", and no page names a Pleias data centre for inference.',
            'https://pleias.ai/about',
            'No request option against storing, and none is needed: Pleias is not in the path of a request to a model you run, and storing and logging are settings of your own server.',
        ],
    ]);

    it('quotes the provider file word for word', function (Preset $preset, string $file, string $quote): void {
        $text = (string) preg_replace('/\s+/', ' ', PresetProof::providerFile($file));

        expect($text)->toContain($quote)
            ->and($preset->dataLocation)->toContain($quote);
    })->with([
        'silo-ai, data location' => [SiloAi::preset(), 'silo-ai', 'This model isn\'t deployed by any Inference Provider.'],
        'silo-ai, where' => [SiloAi::preset(), 'silo-ai', 'Silo AI or AMD'],
        'pleias, data location' => [Pleias::preset(), 'pleias', 'Can run entirely on your own infrastructure - on-premise or on-device'],
    ]);

    it('names in its description the models the provider file suggests, and no other repository', function (Preset $preset, string $file, string $suggested, array $models): void {
        $text = PresetProof::providerFile($file);
        preg_match_all('/\b(?:LumiOpen|PleIAs)\/[A-Za-z0-9._-]*[A-Za-z0-9]/', $preset->description, $named);

        expect($named[0])->toBe($models)
            ->and($models)->toContain($suggested);
        foreach ($models as $model) {
            expect($text)->toContain('`' . $model . '`');
        }
    })->with([
        'silo-ai' => [SiloAi::preset(), 'silo-ai', 'LumiOpen/Llama-Poro-2-8B-Instruct', [
            'LumiOpen/Llama-Poro-2-8B-Instruct',
            'LumiOpen/Llama-Poro-2-70B-Instruct',
            'LumiOpen/Llama-Poro-2-8B-Long-Instruct',
            'LumiOpen/Poro-34B-chat',
        ]],
        'pleias' => [Pleias::preset(), 'pleias', 'PleIAs/baguettotron-600m', [
            'PleIAs/Baguettotron',
            'PleIAs/baguettotron-600m',
            'PleIAs/Baguettotron-MoE',
            'PleIAs/Monad',
            'PleIAs/Pleias-SLM-RAG',
        ]],
    ]);

    it('says in its description that there is no hosted chat API and what must be running', function (Preset $preset): void {
        expect($preset->description)->toStartWith('You need one of ')
            ->and($preset->description)->toContain('running ')
            ->and($preset->description)->toContain('offer')
            ->and($preset->description)->toContain('no hosted chat API')
            ->and($preset->description)->toContain('at an address you give');
    })->with(customerServerEntries());

    it('names no header that carries a credential at the provider', function (Preset $preset): void {
        foreach ($preset->fields as $field) {
            expect(strtolower((string) $field->header))->not->toBe('authorization');
        }
        expect($preset->keyHeader)->toBeNull();
    })->with(customerServerEntries());
});

describe('a gateway built from an entry', function (): void {
    it('reports the capabilities of section 6.2, field by field', function (Preset $preset, string $file, string $model, array $expected): void {
        $capabilities = customerServerGateway($preset, new FakeTransport(), new NoCredentials())->capabilities($model);

        expect(PresetProof::fields($capabilities))->toBe($expected);
    })->with([
        // Tools N*, forced –*, parallel –, structured E*, tools with structured E, streaming E*, model list N.
        'silo-ai' => [SiloAi::preset(), 'silo-ai', 'LumiOpen/Llama-Poro-2-8B-Instruct', [
            'toolCalling' => Support::Native,
            'forcedToolCall' => Support::None,
            'parallelToolCalls' => Support::None,
            'structuredOutput' => Support::Emulated,
            'toolsWithStructuredOutput' => Support::Emulated,
            'streaming' => Support::Emulated,
            'modelListing' => Support::Native,
            'contextLength' => null,
            'temperature' => Support::Native,
            'singleToolCall' => Support::Native,
        ]],
        // Tools –, forced –, parallel –, structured E, tools with structured –, streaming E*, model list N*.
        'pleias' => [Pleias::preset(), 'pleias', 'PleIAs/baguettotron-600m', [
            'toolCalling' => Support::None,
            'forcedToolCall' => Support::None,
            'parallelToolCalls' => Support::None,
            'structuredOutput' => Support::Emulated,
            'toolsWithStructuredOutput' => Support::None,
            'streaming' => Support::Emulated,
            'modelListing' => Support::Native,
            'contextLength' => null,
            'temperature' => Support::Native,
            'singleToolCall' => Support::None,
        ]],
    ]);

    it('sends to the customer\'s address with the bearer key, and gets an answer', function (Preset $preset, string $file, string $model): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(customerServerFixtures($preset), ContractFixture::PlainAnswer));

        $answer = customerServerGateway($preset, $transport, new BearerKey('key-of-the-test'))->complete(customerServerRequest($model));
        $sent = $transport->requests()[0];

        expect($answer->text)->toBe('Hello.')
            ->and($sent->method)->toBe('POST')
            ->and($sent->url)->toBe(CUSTOMER_SERVER . '/chat/completions')
            ->and($sent->allHeaders()['Authorization'] ?? null)->toBe('Bearer key-of-the-test')
            ->and(array_keys($sent->secretHeaders))->toBe(['Authorization'])
            ->and(json_decode($sent->body, true)['model'] ?? null)->toBe($model);
    })->with(customerServerEntries());

    it('sends to the customer\'s address without any sign-in when the server asks none, and gets an answer', function (Preset $preset, string $file, string $model): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(customerServerFixtures($preset), ContractFixture::PlainAnswer));

        $answer = customerServerGateway($preset, $transport, new NoCredentials(), 'http://localhost:8000/v1')->complete(customerServerRequest($model));
        $sent = $transport->requests()[0];

        expect($answer->text)->toBe('Hello.')
            ->and($sent->url)->toBe('http://localhost:8000/v1/chat/completions')
            ->and(array_change_key_case($sent->allHeaders()))->not->toHaveKey('authorization')
            ->and($sent->secretHeaders)->toBe([]);
    })->with(customerServerEntries());

    it('sends the maximum of output tokens as max_tokens, no store field, and asks no usage of a stream', function (Preset $preset, string $file, string $model): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(customerServerFixtures($preset), ContractFixture::PlainAnswer));
        $request = new Request($model, [Message::user('Say hello.')], 30.0, maxOutputTokens: 100);

        $events = iterator_to_array(customerServerGateway($preset, $transport, new NoCredentials())->stream($request), false);
        $body = json_decode($transport->requests()[0]->body, true);

        // Streaming is emulated: one plain request, the whole answer as the events of a stream.
        expect($body['max_tokens'] ?? null)->toBe(100)
            ->and(array_key_exists('max_completion_tokens', $body))->toBeFalse()
            ->and(array_key_exists('store', $body))->toBeFalse()
            ->and(array_key_exists('stream', $body))->toBeFalse()
            ->and(array_key_exists('stream_options', $body))->toBeFalse()
            ->and($events[count($events) - 1])->toBeInstanceOf(StreamFinished::class);
    })->with(customerServerEntries());

    it('lists the models of the customer\'s server at its address', function (Preset $preset, string $file, string $model): void {
        $transport = (new FakeTransport())->willReturn(new HttpResponse(200, [], '{"object":"list","data":[{"id":"' . $model . '","object":"model"}]}'));

        $models = customerServerGateway($preset, $transport, new NoCredentials())->models(10.0);

        expect($models[0]->id)->toBe($model)
            ->and($transport->requests()[0]->url)->toBe(CUSTOMER_SERVER . '/models');
    })->with(customerServerEntries());

    it('takes no other credentials', function (Preset $preset): void {
        foreach ([new HeaderKey('key-of-the-test'), new BearerToken(new FixedTokenSupplier('token-of-the-test'))] as $credentials) {
            $reason = null;
            try {
                customerServerGateway($preset, new FakeTransport(), $credentials);
            } catch (GatewayException $refusal) {
                $reason = $refusal->reason;
            }
            expect($reason)->toBe(ErrorReason::NotConfigured, $credentials::class);
        }
    })->with(customerServerEntries());

    it('fails as not_configured without a base URL from the customer, before any request is sent', function (Preset $preset, string $file, string $model): void {
        $transport = new FakeTransport();

        $reason = null;
        try {
            customerServerGateway($preset, $transport, new BearerKey('key-of-the-test'), null)->complete(customerServerRequest($model));
        } catch (GatewayException $refusal) {
            $reason = $refusal->reason;
        }

        expect($reason)->toBe(ErrorReason::NotConfigured)
            ->and($transport->requests())->toBe([])
            ->and(fn() => GatewayFactory::resolveBaseUrl($preset, new GatewayConfig(RetryPolicy::none())))->toThrow(GatewayException::class)
            ->and(GatewayFactory::resolveBaseUrl($preset, new GatewayConfig(RetryPolicy::none(), CUSTOMER_SERVER)))->toBe(CUSTOMER_SERVER);
    })->with(customerServerEntries());
});

describe('the host the customer gave', function (): void {
    it('is the only host, also after a 401 and after a redirect to another', function (Preset $preset, string $file, string $model): void {
        $plain = PresetProof::fixture(customerServerFixtures($preset), ContractFixture::PlainAnswer);
        $transport = (new FakeTransport())
            ->willReturn(new HttpResponse(401, ['Content-Type' => 'application/json'], '{"error":{"message":"Invalid key","type":"authentication_error","code":"invalid_api_key"}}'))
            ->willReturn($plain)
            ->willReturn(new HttpResponse(307, ['Location' => 'https://elsewhere.example.test/v1/chat/completions'], ''))
            ->willReturn(new HttpResponse(301, ['Location' => 'https://elsewhere.example.test/v1/chat/completions'], ''))
            ->willReturn($plain);
        $gateway = customerServerGateway($preset, $transport, new BearerKey('key-of-the-test'), retry: new RetryPolicy([1.0, 1.0], 5.0));

        $reasons = [];
        foreach (range(1, 4) as $call) {
            try {
                $gateway->complete(customerServerRequest($model));
                $reasons[] = 'answer';
            } catch (GatewayException $failure) {
                $reasons[] = $failure->reason->value;
            }
        }

        // A redirect is never followed and never retried: it fails as unavailable, and the next call goes to the
        // same address as before.
        expect($reasons)->toBe(['credentials_rejected', 'answer', 'unavailable', 'unavailable'])
            ->and($transport->remaining())->toBe(1)
            ->and(count($transport->requests()))->toBe(4);
        foreach (PresetProof::urls($transport) as $url) {
            expect(PresetProof::host($url))->toBe('inference.example.test')
                ->and($url)->toBe(CUSTOMER_SERVER . '/chat/completions');
        }
    })->with(customerServerEntries());
});

describe('tools', function (): void {
    it('go to a server of silo-ai, one forced by name is refused before sending', function (): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(customerServerFixtures(SiloAi::preset()), ContractFixture::ToolCall));
        $gateway = customerServerGateway(SiloAi::preset(), $transport, new NoCredentials());
        $model = 'LumiOpen/Llama-Poro-2-8B-Instruct';

        $answer = $gateway->complete(new Request($model, [Message::user('Where to?')], 30.0, [ChatCompletions::lookup()]));
        $reason = null;
        try {
            $gateway->complete(new Request($model, [Message::user('Where to?')], 30.0, [ChatCompletions::lookup()], ToolChoice::tool('lookup')));
        } catch (GatewayException $refusal) {
            $reason = $refusal->reason;
        }

        expect($answer->toolCalls)->toHaveCount(1)
            ->and($reason)->toBe(ErrorReason::NotSupported)
            ->and($transport->requests())->toHaveCount(1)
            ->and(array_key_exists('parallel_tool_calls', json_decode($transport->requests()[0]->body, true)))->toBeFalse();
    });

    it('are refused for pleias before sending', function (): void {
        $transport = new FakeTransport();

        $reason = null;
        try {
            customerServerGateway(Pleias::preset(), $transport, new NoCredentials())
                ->complete(new Request('PleIAs/baguettotron-600m', [Message::user('Where to?')], 30.0, [ChatCompletions::lookup()]));
        } catch (GatewayException $refusal) {
            $reason = $refusal->reason;
        }

        expect($reason)->toBe(ErrorReason::NotSupported)
            ->and($transport->requests())->toBe([]);
    });
});

describe('the thinking trace of a pleias answer', function (): void {
    // pleias.md, "What makes these models unlike a general chat model": "The template opens the assistant's turn
    // with `<think>`, so every answer begins with a reasoning trace that the model closes with `</think>` before the
    // answer." Without a reasoning parser on the server the trace is part of the text, whether or not the server
    // repeats the opening mark; both come back without it (decision G220).

    $answers = [
        'the block opens with <think>' => ["<think>\nGreeting. The user says hello; answer in kind.\n</think>\n\nHello."],
        'the text begins inside the block and ends it at </think>' => ["Greeting. The user says hello; answer in kind.\n</think>\n\nHello."],
    ];

    it('comes back without the trace in a whole answer', function (string $content): void {
        $transport = (new FakeTransport())->willReturn(ChatCompletions::answered(['role' => 'assistant', 'content' => $content]));

        $answer = customerServerGateway(Pleias::preset(), $transport, new NoCredentials())->complete(customerServerRequest('PleIAs/baguettotron-600m'));

        expect($answer->text)->toBe('Hello.')
            ->and($answer->opaque)->toBeNull();
    })->with($answers);

    it('comes back without the trace in the events of the emulated stream', function (string $content): void {
        $transport = (new FakeTransport())->willReturn(ChatCompletions::answered(['role' => 'assistant', 'content' => $content]));

        $events = iterator_to_array(customerServerGateway(Pleias::preset(), $transport, new NoCredentials())->stream(customerServerRequest('PleIAs/baguettotron-600m')), false);
        $joined = implode('', array_map(fn(object $event): string => $event instanceof TextDelta ? $event->text : '', $events));
        $last = $events[count($events) - 1];

        expect($joined)->toBe('Hello.')
            ->and($last)->toBeInstanceOf(StreamFinished::class)
            ->and($last instanceof StreamFinished ? $last->answer->text : null)->toBe('Hello.');
    })->with($answers);

    it('comes back without the trace in a native stream, when a host found the server streams', function (string $content): void {
        $chunks = array_map(fn(string $piece): string => ChatCompletions::chunk(['content' => $piece]), str_split($content, 5));
        $transport = (new FakeTransport())->willStream(200, ['Content-Type' => 'text/event-stream'], ...[...$chunks, ChatCompletions::chunk([], 'stop'), ChatCompletions::DONE]);
        $preset = Pleias::preset()->withAdapterOptions(['streaming' => 'native']);

        $events = iterator_to_array(customerServerGateway($preset, $transport, new NoCredentials())->stream(customerServerRequest('PleIAs/baguettotron-600m')), false);
        $joined = implode('', array_map(fn(object $event): string => $event instanceof TextDelta ? $event->text : '', $events));

        expect($joined)->toBe('Hello.')
            ->and(json_decode($transport->requests()[0]->body, true)['stream'] ?? null)->toBeTrue();
    })->with($answers);

    it('leaves an answer alone whose trace the server moved to a field of its own', function (): void {
        $transport = (new FakeTransport())->willReturn(ChatCompletions::answered(['role' => 'assistant', 'content' => 'Hello.', 'reasoning' => 'Greeting. The user says hello.']));

        $answer = customerServerGateway(Pleias::preset(), $transport, new NoCredentials())->complete(customerServerRequest('PleIAs/baguettotron-600m'));

        // The reasoning is not answer text (LR-07), and no reasoning carrier is set, so nothing of it is kept.
        expect($answer->text)->toBe('Hello.')
            ->and($answer->opaque)->toBeNull();
    });

    it('keeps an answer that only mentions the closing mark when the trace came in a field of its own, whole and in a native stream', function (): void {
        $text = 'Close the block with </think> and the parser moves the trace aside.';
        $transport = (new FakeTransport())
            ->willReturn(ChatCompletions::answered(['role' => 'assistant', 'content' => $text, 'reasoning' => 'Greeting.']))
            ->willStream(200, ['Content-Type' => 'text/event-stream'], ChatCompletions::chunk(['role' => 'assistant', 'reasoning' => 'Greeting.']), ...[...array_map(fn(string $piece): string => ChatCompletions::chunk(['content' => $piece]), str_split($text, 9)), ChatCompletions::chunk([], 'stop'), ChatCompletions::DONE]);
        $gateway = customerServerGateway(Pleias::preset()->withAdapterOptions(['streaming' => 'native']), $transport, new NoCredentials());

        $answer = $gateway->complete(customerServerRequest('PleIAs/baguettotron-600m'));
        $events = iterator_to_array($gateway->stream(customerServerRequest('PleIAs/baguettotron-600m')), false);
        $deltas = array_values(array_filter($events, fn(object $event): bool => $event instanceof TextDelta));

        expect($answer->text)->toBe($text)
            ->and(implode('', array_map(fn(TextDelta $delta): string => $delta->text, $deltas)))->toBe($text)
            // Given as it came, one event per piece, not held until the stream ended.
            ->and($deltas)->toHaveCount(count(str_split($text, 9)));
    });

    it('is not cut where the text holds no closing mark', function (): void {
        $transport = (new FakeTransport())->willReturn(ChatCompletions::answered(['role' => 'assistant', 'content' => 'Hello, without a trace.']));

        $answer = customerServerGateway(Pleias::preset(), $transport, new NoCredentials())->complete(customerServerRequest('PleIAs/baguettotron-600m'));

        expect($answer->text)->toBe('Hello, without a trace.');
    });
});

describe('the key', function (): void {
    it('is in no output of the entry, of a gateway built from it, of its answer or of its failure', function (Preset $preset, string $file, string $model): void {
        $observer = new RecordingObserver();
        $transport = (new FakeTransport())
            ->willReturn(PresetProof::fixture(customerServerFixtures($preset), ContractFixture::PlainAnswer))
            ->willReturn(new HttpResponse(401, ['X-Echo' => LEAK_MARKER], '{"error":"Invalid key ' . LEAK_MARKER . '"}'));
        $gateway = customerServerGateway($preset, $transport, new BearerKey(LEAK_MARKER), observer: $observer);

        $answer = $gateway->complete(customerServerRequest($model));
        $failure = null;
        try {
            $gateway->complete(customerServerRequest($model));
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
    })->with(customerServerEntries());
});
