<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Adapter\OpenAiCompatible\ChatCompletionsAdapter;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerToken;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Contract\Credentials\HeaderKey;
use OrganiseYou\LlmGateway\Contract\Credentials\NoCredentials;
use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\GatewayException;
use OrganiseYou\LlmGateway\Contract\Message;
use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Contract\Support;
use OrganiseYou\LlmGateway\Contract\ToolChoice;
use OrganiseYou\LlmGateway\GatewayConfig;
use OrganiseYou\LlmGateway\GatewayFactory;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Preset\Preset;
use OrganiseYou\LlmGateway\Testing\ContractFixture;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Presets\Kimi;
use OrganiseYou\LlmGateway\Tests\Presets\KimiCn;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletions;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletionsFixtures;
use OrganiseYou\LlmGateway\Tests\Support\FixedTokenSupplier;
use OrganiseYou\LlmGateway\Tests\Support\PresetProof;
use OrganiseYou\LlmGateway\Tests\Support\RecordingObserver;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

// The two entries `kimi` and `kimi-cn` (docs/design/adapters.md, section 9, rows 18 and 19), defined under
// tests/Presets (decision G140): two platforms of one provider, on two hosts under different companies and law (G73).
// Every value is checked against the design and docs/providers/kimi.md; the answers are the adapter's own fixtures of
// the reasoning set, which were written to the shapes of that file.

const KIMI_MODEL = 'kimi-k3';

const KIMI_HOSTS = ['kimi' => 'https://api.moonshot.ai/v1', 'kimi-cn' => 'https://api.moonshot.cn/v1'];

/**
 * @return array<string, array{Preset, string}> the entry and its base URL, by id
 */
function kimiEntries(): array
{
    return [
        'kimi' => [Kimi::preset(), KIMI_HOSTS['kimi']],
        'kimi-cn' => [KimiCn::preset(), KIMI_HOSTS['kimi-cn']],
    ];
}

function kimiRequest(Message ...$messages): Request
{
    return new Request(KIMI_MODEL, $messages === [] ? [Message::user('Say hello.')] : array_values($messages), 30.0, [ChatCompletions::lookup()]);
}

function kimiFixtures(): ChatCompletionsFixtures
{
    return new ChatCompletionsFixtures(ChatCompletionsFixtures::REASONING);
}

/**
 * The provider file with its white space as single spaces and without its code marks (decision G143 (3)).
 */
function kimiFile(): string
{
    return (string) preg_replace('/\s+/', ' ', str_replace('`', '', PresetProof::providerFile('kimi')));
}

describe('what the entries say', function (): void {
    it('names its adapter, its fixed address, the bearer key, no fields, and no option not to store', function (Preset $preset, string $baseUrl): void {
        expect($preset->adapter)->toBe(ChatCompletionsAdapter::class)
            ->and($preset->baseUrlRule)->toBe(BaseUrlRule::Fixed)
            ->and($preset->defaultBaseUrl)->toBe($baseUrl)
            ->and($preset->credentialKinds)->toBe([CredentialKind::BearerKey])
            ->and($preset->keyHeader)->toBeNull()
            ->and($preset->fields)->toBe([])
            ->and($preset->sendsNoStoreOption)->toBeFalse()
            // Row 18, and row 19 "as 18": only what differs from the defaults of the adapter, with the end of a
            // stream of decision G280.
            ->and($preset->adapterOptions)->toBe([
                'temperature' => 'not_accepted',
                'named_tool_choice' => 'required_single',
                'tool_strict' => 'false',
                'json_schema_strict' => 'false',
                'assistant_content_without_text' => 'empty_string',
                'reasoning_carrier' => 'message_field',
                'stream_end' => 'done_line',
            ])
            ->and(array_key_exists('store_field', $preset->adapterOptions))->toBeFalse();
    })->with(kimiEntries());

    it('has its id and label', function (): void {
        expect([Kimi::preset()->id, Kimi::preset()->label])->toBe(['kimi', 'Kimi (Moonshot AI), international'])
            ->and([KimiCn::preset()->id, KimiCn::preset()->label])->toBe(['kimi-cn', 'Kimi (Moonshot AI), mainland China']);
    });

    it('has the base URL the provider file reads on the overview of its platform', function (Preset $preset, string $baseUrl): void {
        expect(PresetProof::providerFile('kimi'))->toContain('| Base URL, OpenAI format | `' . KIMI_HOSTS['kimi'] . '` [OVERVIEW] | `' . KIMI_HOSTS['kimi-cn'] . '` [CN-OVERVIEW] |')
            ->and($preset->defaultBaseUrl)->toBe($baseUrl);
    })->with(kimiEntries());

    it('has a description, a data location and a storage note, with links on the provider\'s documented domains', function (Preset $preset): void {
        foreach ([$preset->description, $preset->dataLocation, $preset->storageNote] as $text) {
            expect(trim($text))->not->toBe('');
        }
        // Each entry links the pages of its own platform.
        $domains = $preset->id === 'kimi' ? ['platform.kimi.ai'] : ['platform.kimi.com', 'www.kimi.com'];
        foreach ([$preset->dataLocationSource, $preset->storageNoteSource] as $link) {
            expect($link)->toBeString()
                ->and(parse_url((string) $link, PHP_URL_SCHEME))->toBe('https')
                ->and(PresetProof::host((string) $link))->toBeIn($domains)
                // The link is one the provider file records.
                ->and(PresetProof::providerFile('kimi'))->toContain((string) $link);
        }
    })->with(kimiEntries());

    // The texts are data a customer reads: a change to one of them must be deliberate, so each is pinned whole.
    it('says exactly this, with exactly these links', function (Preset $preset, string $description, string $dataLocation, string $dataSource, string $storageNote, string $storageSource): void {
        expect($preset->description)->toBe($description)
            ->and($preset->dataLocation)->toBe($dataLocation)
            ->and($preset->dataLocationSource)->toBe($dataSource)
            ->and($preset->storageNote)->toBe($storageNote)
            ->and($preset->storageNoteSource)->toBe($storageSource);
    })->with([
        'kimi' => [
            Kimi::preset(),
            'Kimi\'s international platform (platform.kimi.ai), "For users outside mainland China"; you need an API key made on the API Keys page of its console, and the account needs a top-up before the current models work; a key of the platform for mainland China does not work here.',
            'Not stated by the provider for the API: the privacy policy of the international platform names no country and says only "Your information may be transferred to and stored on servers located outside of your country of residence."; the terms of service are with Moonshot AI PTE. LTD. under Singapore law, and no statement of processing in the EU was found (condensed reading).',
            'https://platform.kimi.ai/docs/agreement/userprivacy.md',
            'No request option against storing: zero data retention is "a data protection mode available to enterprise customers", arranged through sales, and how long requests are kept without it is not stated; the terms of service say "Customer Content may be used for the foregoing purposes", which include improving the services, unless otherwise agreed in writing, so training is not documented as off by default (condensed reading).',
            'https://platform.kimi.ai/docs/guide/zero-data-retention.md',
        ],
        'kimi-cn' => [
            KimiCn::preset(),
            'Kimi\'s platform for mainland China (platform.kimi.com), whose terms are with a Beijing company under mainland China law; you need an API key made in the console of that platform; a key of the international platform does not work here.',
            'Not stated for the API; the privacy policy of the Beijing company says of personal information "我们将您的个人信息存储于中华人民共和国境内" (we store your personal information within the People\'s Republic of China) and that nothing is provided abroad without separate consent; the terms are under mainland China law, with another company than the international platform (condensed reading).',
            'https://platform.kimi.com/docs/agreement/userprivacy.md',
            'No request option against storing, and how long requests are kept is not stated; the pages disagree on training: the help centre says data sent through the API "不会被用于训练或改进 Kimi 的模型" (will not be used to train or improve Kimi\'s models), while the terms grant the provider the use of inputs, outputs and feedback "用于模型服务优化" (for optimising the model service), with no opt-out described (condensed reading).',
            'https://www.kimi.com/zh-cn/help/kimi-api/api-data-security',
        ],
    ]);

    it('quotes the provider file word for word', function (string $text, string $quote): void {
        expect(kimiFile())->toContain($quote)
            ->and($text)->toContain('"' . $quote . '"');
    })->with([
        'kimi, who it is for' => [Kimi::preset()->description, 'For users outside mainland China'],
        'kimi, data location' => [Kimi::preset()->dataLocation, 'Your information may be transferred to and stored on servers located outside of your country of residence.'],
        'kimi, zero data retention' => [Kimi::preset()->storageNote, 'a data protection mode available to enterprise customers'],
        'kimi, training' => [Kimi::preset()->storageNote, 'Customer Content may be used for the foregoing purposes'],
        'kimi-cn, data location' => [KimiCn::preset()->dataLocation, '我们将您的个人信息存储于中华人民共和国境内'],
        'kimi-cn, the help centre on training' => [KimiCn::preset()->storageNote, '不会被用于训练或改进 Kimi 的模型'],
        'kimi-cn, the terms on training' => [KimiCn::preset()->storageNote, '用于模型服务优化'],
    ]);

    it('says in its own words what the provider file says', function (string $text, string $words, string $inFile): void {
        expect($text)->toContain($words)
            ->and(kimiFile())->toContain($inFile);
    })->with([
        'kimi, the company and the law' => [Kimi::preset()->dataLocation, 'Moonshot AI PTE. LTD. under Singapore law', 'Moonshot AI PTE. LTD., Singapore law'],
        'kimi, no EU' => [Kimi::preset()->dataLocation, 'no statement of processing in the EU was found', 'No statement of processing in the EU was found.'],
        'kimi, retention not stated' => [Kimi::preset()->storageNote, 'how long requests are kept without it is not stated', 'The retention period without it is not stated'],
        'kimi-cn, the consent' => [KimiCn::preset()->dataLocation, 'nothing is provided abroad without separate consent', 'nothing is provided abroad without separate consent'],
        'kimi-cn, no opt-out' => [KimiCn::preset()->storageNote, 'with no opt-out described', 'with no opt-out described'],
        'kimi, the top-up' => [Kimi::preset()->description, 'needs a top-up before the current models work', 'The account needs a top-up before the current models work'],
        'both, the keys' => [Kimi::preset()->description . KimiCn::preset()->description, 'does not work here', 'Accounts and keys from different regional platforms are independent and cannot be mixed.'],
    ]);

    it('marks its quotes as a condensed reading, as the provider file read its pages as extracted text', function (Preset $preset): void {
        expect(PresetProof::providerFile('kimi'))->toContain('The pages were read as extracted text')
            ->and($preset->dataLocation)->toEndWith('(condensed reading).')
            ->and($preset->storageNote)->toEndWith('(condensed reading).');
    })->with(kimiEntries());

    it('names no header that carries a credential at the provider', function (Preset $preset): void {
        foreach ($preset->fields as $field) {
            expect(strtolower((string) $field->header))->not->toBe('authorization');
        }
        expect($preset->keyHeader)->toBeNull();
    })->with(kimiEntries());
});

describe('a gateway built from an entry', function (): void {
    it('reports the capabilities of section 6.2, field by field, with no forced tool on the deprecated models', function (Preset $preset, string $baseUrl, string $model, Support $forced): void {
        $capabilities = PresetProof::gateway($preset, new FakeTransport(), new BearerKey('key-of-the-test'))->capabilities($model);

        expect(PresetProof::fields($capabilities))->toBe([
            'toolCalling' => Support::Native,
            'forcedToolCall' => $forced,
            'parallelToolCalls' => Support::Native,
            'structuredOutput' => Support::Native,
            'toolsWithStructuredOutput' => Support::Emulated,
            'streaming' => Support::Native,
            'modelListing' => Support::Native,
            'contextLength' => null,
            'temperature' => Support::None,
            'singleToolCall' => Support::None,
        ]);
    })->with(kimiEntries())->with([
        'a current model' => [KIMI_MODEL, Support::Emulated],
        'kimi-k2.6' => ['kimi-k2.6', Support::None],
        'kimi-k2.7-code' => ['kimi-k2.7-code', Support::None],
        'kimi-k2.7-code-highspeed' => ['kimi-k2.7-code-highspeed', Support::None],
        // An id is exact: a longer name is no named model.
        'a name that only starts with one' => ['kimi-k2.6-preview', Support::Emulated],
    ]);

    it('carries an override for exactly the three deprecated models the provider file names', function (Preset $preset): void {
        $models = array_map(fn($override): string => $override->pattern, $preset->modelOverrides);

        expect($models)->toBe(['kimi-k2.6', 'kimi-k2.7-code', 'kimi-k2.7-code-highspeed']);
        foreach ($preset->modelOverrides as $override) {
            expect($override->adapterOptions)->toBe(['forced_tool_call' => 'none'])
                ->and(PresetProof::providerFile('kimi'))->toContain('`' . $override->pattern . '`');
        }
        expect(kimiFile())->toContain('"required" works on the K3 series only; on kimi-k2.7-code and kimi-k2.6 it "returns an error"')
            ->and(kimiFile())->toContain('kimi-k2.7-code (and -highspeed)');
    })->with(kimiEntries());

    it('refuses a named tool on a deprecated model as not_supported, and sends nothing', function (Preset $preset, string $baseUrl, string $model): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(kimiFixtures(), ContractFixture::ToolCall));
        $gateway = PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'));

        $refused = Talk::errorOf(fn() => $gateway->complete(new Request($model, [Message::user('Where to?')], 30.0, [ChatCompletions::lookup()], ToolChoice::tool('lookup'))));

        expect($refused->reason)->toBe(ErrorReason::NotSupported)
            ->and($transport->requests())->toBe([]);
    })->with(kimiEntries())->with(['kimi-k2.6', 'kimi-k2.7-code', 'kimi-k2.7-code-highspeed']);

    it('sends to its own address with the bearer key, and gets an answer', function (Preset $preset, string $baseUrl): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(kimiFixtures(), ContractFixture::PlainAnswer));

        $answer = PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'))->complete(kimiRequest());
        $sent = $transport->requests()[0];

        expect($answer->text)->toBe('Hello.')
            ->and($sent->method)->toBe('POST')
            ->and($sent->url)->toBe($baseUrl . '/chat/completions')
            ->and($sent->allHeaders()['Authorization'] ?? null)->toBe('Bearer key-of-the-test')
            ->and(array_keys($sent->secretHeaders))->toBe(['Authorization']);
    })->with(kimiEntries());

    it('sends the maximum of output tokens as max_completion_tokens, and no store field', function (Preset $preset): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(kimiFixtures(), ContractFixture::PlainAnswer));
        $request = new Request(KIMI_MODEL, [Message::user('Say hello.')], 30.0, maxOutputTokens: 16000);

        PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'))->complete($request);
        $body = json_decode($transport->requests()[0]->body, true);

        expect($body['max_completion_tokens'] ?? null)->toBe(16000)
            ->and(array_key_exists('max_tokens', $body))->toBeFalse()
            ->and(array_key_exists('store', $body))->toBeFalse();
    })->with(kimiEntries());

    it('refuses a temperature as not_supported and sends nothing, and never sends one', function (Preset $preset): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(kimiFixtures(), ContractFixture::PlainAnswer));
        $gateway = PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'));

        $refused = Talk::errorOf(fn() => $gateway->complete(new Request(KIMI_MODEL, [Message::user('Say hello.')], 30.0, temperature: 0.2)));
        $gateway->complete(kimiRequest());

        expect($refused->reason)->toBe(ErrorReason::NotSupported)
            ->and(count($transport->requests()))->toBe(1)
            ->and(array_key_exists('temperature', json_decode($transport->requests()[0]->body, true)))->toBeFalse();
    })->with(kimiEntries());

    it('lists its models at its own address, with the context length the list tells', function (Preset $preset, string $baseUrl): void {
        $transport = (new FakeTransport())->willReturn(new HttpResponse(200, [], '{"object":"list","data":[{"id":"example-k-1","object":"model","created":0,"owned_by":"example","context_length":1000000,"supports_image_in":true,"supports_video_in":false,"supports_reasoning":true}]}'));

        $models = PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'))->models(10.0);

        expect($models[0]->id)->toBe('example-k-1')
            ->and($models[0]->contextLength)->toBe(1000000)
            ->and($transport->requests()[0]->url)->toBe($baseUrl . '/models');
    })->with(kimiEntries());

    it('tells the three meanings of a 429 apart by the error type', function (Preset $preset, string $type, ErrorReason $reason, int $requests): void {
        $transport = (new FakeTransport())
            ->willReturn(new HttpResponse(429, ['Content-Type' => 'application/json'], '{"error":{"type":"' . $type . '","message":"A made-up message."}}'))
            ->willReturn(PresetProof::fixture(kimiFixtures(), ContractFixture::PlainAnswer));
        $gateway = PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'), retry: new RetryPolicy([1.0], 5.0));

        $outcome = PresetProof::outcomes($gateway, kimiRequest(), 1)[0];

        expect($outcome)->toBe($reason === ErrorReason::RateLimited || $reason === ErrorReason::Unavailable ? 'answer' : $reason->value)
            ->and(count($transport->requests()))->toBe($requests);
    })->with([
        'kimi, a rate limit: tried again' => [Kimi::preset(), 'rate_limit_reached_error', ErrorReason::RateLimited, 2],
        'kimi, overloaded: tried again' => [Kimi::preset(), 'engine_overloaded_error', ErrorReason::Unavailable, 2],
        'kimi, no balance: not tried again' => [Kimi::preset(), 'exceeded_current_quota_error', ErrorReason::Rejected, 1],
        'kimi-cn, no balance: not tried again' => [KimiCn::preset(), 'exceeded_current_quota_error', ErrorReason::Rejected, 1],
    ]);

    it('takes no other credentials, and no base URL of the customer', function (Preset $preset): void {
        foreach ([new HeaderKey('key-of-the-test'), new NoCredentials(), new BearerToken(new FixedTokenSupplier('token-of-the-test'))] as $credentials) {
            expect(fn() => PresetProof::gateway($preset, new FakeTransport(), $credentials))
                ->toThrow(GatewayException::class);
        }

        // A made-up host, the host of either entry, and the Anthropic-format address of the provider: none can be given.
        foreach (['https://elsewhere.example.test/v1', KIMI_HOSTS['kimi'], KIMI_HOSTS['kimi-cn'], 'https://api.moonshot.ai/anthropic'] as $baseUrl) {
            try {
                GatewayFactory::resolveBaseUrl($preset, new GatewayConfig(RetryPolicy::none(), $baseUrl));
                $reason = null;
            } catch (GatewayException $refusal) {
                $reason = $refusal->reason;
            }
            expect($reason)->toBe(ErrorReason::NotConfigured, $baseUrl);
        }
    })->with(kimiEntries());
});

describe('the host of each entry', function (): void {
    it('never sends to the host of the other entry, also after a 401 and after a redirect to it', function (Preset $preset, string $baseUrl): void {
        $other = $baseUrl === KIMI_HOSTS['kimi'] ? KIMI_HOSTS['kimi-cn'] : KIMI_HOSTS['kimi'];
        $plain = PresetProof::fixture(kimiFixtures(), ContractFixture::PlainAnswer);
        $transport = (new FakeTransport())
            // A key of the other platform: the documented 401.
            ->willReturn(new HttpResponse(401, ['Content-Type' => 'application/json'], '{"error":{"type":"invalid_authentication_error","message":"A made-up message."}}'))
            ->willReturn($plain)
            ->willReturn(new HttpResponse(307, ['Location' => $other . '/chat/completions'], ''))
            ->willReturn(new HttpResponse(301, ['Location' => $other . '/chat/completions'], ''))
            ->willReturn($plain);
        $gateway = PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'), retry: new RetryPolicy([1.0, 1.0], 5.0));

        $outcomes = PresetProof::outcomes($gateway, kimiRequest(), 4);

        // A 401 is not tried again, and never at the other host; a redirect is never followed and never retried: it
        // fails as unavailable, and the next call goes to the same address as before.
        expect($outcomes)->toBe(['credentials_rejected', 'answer', 'unavailable', 'unavailable'])
            ->and($transport->remaining())->toBe(1);
        foreach (PresetProof::urls($transport) as $url) {
            expect(PresetProof::host($url))->toBe(PresetProof::host($baseUrl))
                ->and($url)->toBe($baseUrl . '/chat/completions');
        }
        expect(count($transport->requests()))->toBe(4);
    })->with(kimiEntries());

    it('never asks the model list of the other entry, also after a 401', function (Preset $preset, string $baseUrl): void {
        $transport = (new FakeTransport())
            ->willReturn(new HttpResponse(401, ['Content-Type' => 'application/json'], '{"error":{"type":"incorrect_api_key_error","message":"A made-up message."}}'))
            ->willReturn(new HttpResponse(200, [], '{"object":"list","data":[{"id":"example-k-1"}]}'));
        $gateway = PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'), retry: new RetryPolicy([1.0], 5.0));

        expect(Talk::errorOf(fn() => $gateway->models(10.0))->reason)->toBe(ErrorReason::CredentialsRejected)
            ->and($gateway->models(10.0)[0]->id)->toBe('example-k-1')
            ->and(PresetProof::urls($transport))->toBe([$baseUrl . '/models', $baseUrl . '/models']);
    })->with(kimiEntries());

    it('has a host of its own, under another company', function (): void {
        expect(PresetProof::host((string) Kimi::preset()->defaultBaseUrl))->toBe('api.moonshot.ai')
            ->and(PresetProof::host((string) KimiCn::preset()->defaultBaseUrl))->toBe('api.moonshot.cn')
            ->and(kimiFile())->toContain('Moonshot AI PTE. LTD., Singapore law [TERMS] | 北京月之暗面科技股份有限公司 (Beijing Moonshot), mainland China law [CN-TERMS]');
    });
});

describe('a tool round', function (): void {
    it('forces one named tool with "required" and only that tool, with strict: false on it', function (Preset $preset): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(kimiFixtures(), ContractFixture::ToolCall));
        $request = new Request(KIMI_MODEL, [Message::user('Where to?')], 30.0, [ChatCompletions::lookup(), ChatCompletions::lookup('book')], ToolChoice::tool('lookup'));

        PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'))->complete($request);
        $body = json_decode($transport->requests()[0]->body, true);

        expect($body['tool_choice'] ?? null)->toBe('required')
            ->and(array_column(array_column($body['tools'], 'function'), 'name'))->toBe(['lookup'])
            ->and($body['tools'][0]['function']['strict'] ?? null)->toBeFalse();
    })->with(kimiEntries());

    it('sends a response format with strict: false', function (Preset $preset): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(kimiFixtures(), ContractFixture::StructuredValid));
        $request = new Request(KIMI_MODEL, [Message::user('Plan a trip.')], 30.0, responseFormat: ChatCompletions::trip());

        PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'))->complete($request);
        $format = json_decode($transport->requests()[0]->body, true)['response_format'] ?? null;

        expect($format['type'] ?? null)->toBe('json_schema')
            ->and($format['json_schema']['strict'] ?? null)->toBeFalse();
    })->with(kimiEntries());

    it('sends the reasoning of the answer back beside it, with an empty string as its content', function (Preset $preset): void {
        $transport = (new FakeTransport())
            ->willReturn(PresetProof::fixture(kimiFixtures(), ContractFixture::ToolCallWithOpaqueData))
            ->willReturn(PresetProof::fixture(kimiFixtures(), ContractFixture::PlainAnswer));
        $gateway = PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'));

        $first = $gateway->complete(kimiRequest(Message::user('Where to?')));
        $call = $first->toolCalls[0];
        $second = $gateway->complete(kimiRequest(Message::user('Where to?'), $first->toMessage(), Message::toolResult($call->id, $call->name, '{"degrees":18}')));
        $sent = json_decode($transport->requests()[1]->body, true)['messages'];

        expect($first->opaque)->not->toBeNull()
            ->and($first->text)->toBe('')
            ->and($second->text)->toBe('Hello.')
            ->and($sent[1]['role'])->toBe('assistant')
            ->and($sent[1]['content'])->toBe('')
            ->and($sent[1]['reasoning_content'] ?? null)->toBe('The user asks about one city, so the lookup tool is the way: opaque-tracer.')
            ->and($sent[1]['tool_calls'])->toBe([['id' => 'call_example_1', 'type' => 'function', 'function' => ['name' => 'lookup', 'arguments' => '{"city":"Paris"}']]])
            ->and($sent[2])->toBe(['role' => 'tool', 'tool_call_id' => 'call_example_1', 'content' => '{"degrees":18}']);
    })->with(kimiEntries());
});

describe('a stream', function (): void {
    it('is an answer when it ends with data: [DONE]', function (Preset $preset): void {
        $transport = (new FakeTransport())->willStream(200, ['Content-Type' => 'text/event-stream'], ...(array) kimiFixtures()->stream(ContractFixture::PlainAnswer));

        $answer = Talk::finishedIn(Talk::events(PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'))->stream(kimiRequest())))->answer;

        expect($answer->text)->toBe('Hello.')
            ->and($answer->usage->inputTokens)->toBe(3)
            ->and(json_decode($transport->requests()[0]->body, true)['stream_options'] ?? null)->toBe(['include_usage' => true]);
    })->with(kimiEntries());

    // docs/providers/kimi.md, "Streaming": "A stream without [DONE] is incomplete even when a finish reason was
    // already seen." (decision G280)
    it('fails as unavailable when it ends without data: [DONE], even after a finish reason, and is not tried again', function (Preset $preset): void {
        $chunks = (array) kimiFixtures()->stream(ContractFixture::PlainAnswer);
        array_pop($chunks);
        expect(kimiFile())->toContain('A stream without [DONE] is incomplete even when a finish reason was already seen.');

        $transport = (new FakeTransport())->willStream(200, ['Content-Type' => 'text/event-stream'], ...$chunks);
        $failed = Talk::failedIn(Talk::events(PresetProof::gateway($preset, $transport, new BearerKey('key-of-the-test'), retry: new RetryPolicy([1.0], 5.0))->stream(kimiRequest())));

        expect($failed->error->reason)->toBe(ErrorReason::Unavailable)
            ->and($failed->textSoFar)->toBe('Hello.')
            ->and(count($transport->requests()))->toBe(1);
    })->with(kimiEntries());
});

describe('the key', function (): void {
    it('is in no output of the entry, of a gateway built from it, of its answer or of its failure', function (Preset $preset): void {
        $observer = new RecordingObserver();
        $transport = (new FakeTransport())
            ->willReturn(PresetProof::fixture(kimiFixtures(), ContractFixture::PlainAnswer))
            ->willReturn(new HttpResponse(401, ['X-Echo' => LEAK_MARKER], '{"error":{"type":"invalid_authentication_error","message":"Invalid key ' . LEAK_MARKER . '"}}'));
        $gateway = PresetProof::gateway($preset, $transport, new BearerKey(LEAK_MARKER), observer: $observer);

        $answer = $gateway->complete(kimiRequest());
        $failure = null;
        try {
            $gateway->complete(kimiRequest());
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
    })->with(kimiEntries());
});
