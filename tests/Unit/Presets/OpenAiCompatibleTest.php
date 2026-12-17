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
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Testing\ContractFixture;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Presets\LightOn;
use OrganiseYou\LlmGateway\Tests\Presets\LmStudio;
use OrganiseYou\LlmGateway\Tests\Presets\OpenAiCompatible;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletions;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletionsFixtures;
use OrganiseYou\LlmGateway\Tests\Support\FixedTokenSupplier;
use OrganiseYou\LlmGateway\Tests\Support\PresetProof;
use OrganiseYou\LlmGateway\Tests\Support\RecordingObserver;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

// The entry `openai-compatible` (docs/design/adapters.md, section 9, row 21; decision G15, LR-21), defined under
// tests/Presets (decision G140). There is no provider file: every value is checked against the design. The answers
// are the adapter's own fixtures of the plain set, and the customer's servers are made up.

const OTHER_MODEL = 'example-chat-1';

const OTHER_SERVER = 'https://llm.customer.example.test/v1';

const OTHER_LOCAL = 'http://10.0.0.5:8000';

function otherPlain(): HttpResponse
{
    return PresetProof::fixture(new ChatCompletionsFixtures(), ContractFixture::PlainAnswer);
}

function otherRequest(): Request
{
    return new Request(OTHER_MODEL, [Message::user('Say hello.')], 30.0);
}

describe('what the entry says', function (): void {
    it('names its adapter, no address of its own, no key or a bearer key, no fields, and no option not to store', function (): void {
        $preset = OpenAiCompatible::preset();

        expect([$preset->id, $preset->label])->toBe(['openai-compatible', 'Other, OpenAI-compatible'])
            ->and($preset->adapter)->toBe(ChatCompletionsAdapter::class)
            ->and($preset->baseUrlRule)->toBe(BaseUrlRule::CustomerMust)
            ->and($preset->defaultBaseUrl)->toBeNull()
            ->and($preset->credentialKinds)->toBe([CredentialKind::None, CredentialKind::BearerKey])
            ->and($preset->keyHeader)->toBeNull()
            ->and($preset->fields)->toBe([])
            ->and($preset->sendsNoStoreOption)->toBeFalse()
            ->and($preset->modelOverrides)->toBe([])
            // Row 21: only what differs from the defaults of the adapter.
            ->and($preset->adapterOptions)->toBe([
                'max_tokens_field' => 'max_tokens',
                'named_tool_choice' => 'unsupported',
                'parallel_tool_calls' => 'none',
                'structured_output' => 'emulated',
                'streaming' => 'emulated',
                'stream_usage' => 'unasked',
            ])
            ->and(array_key_exists('store_field', $preset->adapterOptions))->toBeFalse();
    });

    // The texts are data a customer reads: a change to one of them must be deliberate, so each is pinned whole.
    it('says exactly this, and links to no provider, because there is none', function (): void {
        $preset = OpenAiCompatible::preset();

        expect($preset->description)->toBe('Any server you choose that speaks the OpenAI chat-completions format, for example one you run yourself with a model of your choice: give its address, a key if the server asks for one, and the name of the model it serves; until a check shows the server can do more, a structured answer is asked for in the system text and a stream arrives as one whole answer.')
            ->and($preset->dataLocation)->toBe('Wherever the address you gave points to: no provider states it, because the server is your choice; an address you give may be a third party\'s service, which then receives what you send.')
            ->and($preset->dataLocationSource)->toBeNull()
            ->and($preset->storageNote)->toBe('Nothing to send: no request option against storing is sent, and storing and logging are settings of the server you chose.')
            ->and($preset->storageNoteSource)->toBeNull();
    });

    it('asks for what G15 names: a base URL, an optional key and a model name', function (): void {
        $preset = OpenAiCompatible::preset();

        expect($preset->baseUrlRule)->toBe(BaseUrlRule::CustomerMust)
            ->and($preset->credentialKinds)->toContain(CredentialKind::None)
            ->and($preset->description)->toContain('give its address, a key if the server asks for one, and the name of the model it serves');
    });

    it('names no header that carries a credential at the provider', function (): void {
        expect(OpenAiCompatible::preset()->keyHeader)->toBeNull()
            ->and(OpenAiCompatible::preset()->fields)->toBe([]);
    });
});

describe('a gateway built from the entry', function (): void {
    it('reports the capabilities of section 6.2, field by field', function (): void {
        $capabilities = PresetProof::gateway(OpenAiCompatible::preset(), new FakeTransport(), new NoCredentials(), baseUrl: OTHER_SERVER)->capabilities(OTHER_MODEL);

        expect(PresetProof::fields($capabilities))->toBe([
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
        ]);
    });

    it('sends to the address the customer gave, with a key or without one, and gets an answer', function (string $baseUrl, ?string $key): void {
        $transport = (new FakeTransport())->willReturn(otherPlain());
        $credentials = $key === null ? new NoCredentials() : new BearerKey($key);

        $answer = PresetProof::gateway(OpenAiCompatible::preset(), $transport, $credentials, baseUrl: $baseUrl)->complete(otherRequest());
        $sent = $transport->requests()[0];

        expect($answer->text)->toBe('Hello.')
            ->and($sent->method)->toBe('POST')
            ->and($sent->url)->toBe($baseUrl . '/chat/completions')
            ->and($sent->allHeaders()['Authorization'] ?? null)->toBe($key === null ? null : 'Bearer ' . $key)
            ->and(array_keys($sent->secretHeaders))->toBe($key === null ? [] : ['Authorization']);
    })->with([
        'a hosted server with a key' => [OTHER_SERVER, 'key-of-the-test'],
        'a local server without a key' => [OTHER_LOCAL, null],
    ]);

    it('fails as not_configured without an address, before any request', function (): void {
        expect(PresetProof::refusal(OpenAiCompatible::preset(), new NoCredentials()))->toBe(ErrorReason::NotConfigured)
            ->and(PresetProof::refusal(OpenAiCompatible::preset(), new BearerKey('key-of-the-test')))->toBe(ErrorReason::NotConfigured)
            ->and(PresetProof::refusal(OpenAiCompatible::preset(), new NoCredentials(), OTHER_SERVER))->toBeNull();
    });

    it('takes no other credentials', function (): void {
        foreach ([new HeaderKey('key-of-the-test'), new BearerToken(new FixedTokenSupplier('token-of-the-test'))] as $credentials) {
            expect(PresetProof::refusal(OpenAiCompatible::preset(), $credentials, OTHER_SERVER))->toBe(ErrorReason::NotConfigured);
        }
    });

    it('sends max_tokens, the tools, and the schema in the system text; no response format and no store field', function (): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(new ChatCompletionsFixtures(), ContractFixture::StructuredValid));
        $request = new Request(OTHER_MODEL, [Message::user('Plan a trip.')], 30.0, [ChatCompletions::lookup()], responseFormat: ChatCompletions::trip(), maxOutputTokens: 100);

        $answer = PresetProof::gateway(OpenAiCompatible::preset(), $transport, new NoCredentials(), baseUrl: OTHER_SERVER)->complete($request);
        $body = ChatCompletions::sent($transport);

        expect($answer->structured?->isUsable())->toBeTrue()
            ->and($body['max_tokens'] ?? null)->toBe(100)
            ->and($body['messages'][0]['role'] ?? null)->toBe('system')
            ->and(array_keys($body))->toBe(['model', 'messages', 'tools', 'max_tokens']);
    });

    it('refuses a named tool before anything is sent', function (): void {
        $transport = new FakeTransport();
        $request = new Request(OTHER_MODEL, [Message::user('Where to?')], 30.0, [ChatCompletions::lookup()], ToolChoice::tool('lookup'));

        expect(PresetProof::outcomes(PresetProof::gateway(OpenAiCompatible::preset(), $transport, new NoCredentials(), baseUrl: OTHER_SERVER), $request, 1))->toBe(['not_supported'])
            ->and($transport->requests())->toBe([]);
    });

    it('gives a stream as the events of one whole answer, asked for without stream', function (): void {
        $transport = (new FakeTransport())->willReturn(otherPlain());

        $events = Talk::events(PresetProof::gateway(OpenAiCompatible::preset(), $transport, new NoCredentials(), baseUrl: OTHER_SERVER)->stream(otherRequest()));
        $body = ChatCompletions::sent($transport);

        expect(Talk::finishedIn($events)->answer->text)->toBe('Hello.')
            ->and(array_key_exists('stream', $body))->toBeFalse()
            ->and(array_key_exists('stream_options', $body))->toBeFalse();
    });

    it('lists the models at /models under the address the customer gave', function (): void {
        $transport = (new FakeTransport())->willReturn(new HttpResponse(200, [], '{"object":"list","data":[{"id":"example-chat-1","object":"model"}]}'));

        $models = PresetProof::gateway(OpenAiCompatible::preset(), $transport, new NoCredentials(), baseUrl: OTHER_SERVER)->models(10.0);

        expect($models[0]->id)->toBe('example-chat-1')
            ->and($transport->requests()[0]->url)->toBe(OTHER_SERVER . '/models');
    });
});

describe('the host', function (): void {
    it('is only the one the customer gave: never another entry\'s, also after a 401 and after a redirect to it', function (string $other): void {
        $transport = (new FakeTransport())
            ->willReturn(new HttpResponse(401, ['Content-Type' => 'application/json'], '{"error":{"message":"Invalid key.","type":"invalid_request_error","code":"invalid_api_key"}}'))
            ->willReturn(otherPlain())
            ->willReturn(new HttpResponse(307, ['Location' => $other . '/chat/completions'], ''))
            ->willReturn(new HttpResponse(301, ['Location' => $other . '/chat/completions'], ''))
            ->willReturn(otherPlain());
        $gateway = PresetProof::gateway(OpenAiCompatible::preset(), $transport, new BearerKey('key-of-the-test'), retry: new RetryPolicy([1.0, 1.0], 5.0), baseUrl: OTHER_SERVER);

        expect(PresetProof::outcomes($gateway, otherRequest(), 4))->toBe(['credentials_rejected', 'answer', 'unavailable', 'unavailable'])
            ->and($transport->remaining())->toBe(1)
            ->and(PresetProof::urls($transport))->toBe(array_fill(0, 4, OTHER_SERVER . '/chat/completions'));
    })->with([
        'the address of lighton' => [(string) LightOn::preset()->defaultBaseUrl],
        'the address of lm-studio' => [(string) LmStudio::preset()->defaultBaseUrl],
        'another server' => ['https://elsewhere.example.test/v1'],
    ]);
});

describe('the key', function (): void {
    it('is in no output of the entry, of a gateway built from it, of its answer or of its failure', function (): void {
        $observer = new RecordingObserver();
        $transport = (new FakeTransport())
            ->willReturn(otherPlain())
            ->willReturn(new HttpResponse(401, ['X-Echo' => LEAK_MARKER], '{"error":{"message":"Invalid key ' . LEAK_MARKER . '"}}'));
        $gateway = PresetProof::gateway(OpenAiCompatible::preset(), $transport, new BearerKey(LEAK_MARKER), observer: $observer, baseUrl: OTHER_SERVER);

        $answer = $gateway->complete(otherRequest());
        $failure = null;
        try {
            $gateway->complete(otherRequest());
        } catch (GatewayException $thrown) {
            $failure = $thrown;
        }

        expect($failure)->not->toBeNull();
        expectNoMarker([
            'var_export of the entry' => var_export(OpenAiCompatible::preset(), true),
            'json_encode of the entry' => (string) json_encode(OpenAiCompatible::preset()),
            ...valueForms($gateway),
            ...valueForms($answer),
            ...exceptionForms($failure ?? new RuntimeException()),
            ...array_merge(...array_map(fn($report): array => valueForms($report->request), $observer->started)),
        ]);
    });
});
