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
use OrganiseYou\LlmGateway\Tests\Presets\LmStudio;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletions;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletionsFixtures;
use OrganiseYou\LlmGateway\Tests\Support\FixedTokenSupplier;
use OrganiseYou\LlmGateway\Tests\Support\PresetProof;
use OrganiseYou\LlmGateway\Tests\Support\RecordingObserver;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

// The entry `lm-studio` (docs/design/adapters.md, section 9, row 20; section 7), defined under tests/Presets
// (decision G140). Every value is checked against the design and docs/providers/lm-studio.md; the answers are the
// adapter's own fixtures of the plain set, and the other machine of the customer is made up.

const LM_STUDIO_MODEL = 'example-publisher/example-model-7b';

const LM_STUDIO_DEFAULT = 'http://localhost:1234/v1';

const LM_STUDIO_OTHER_MACHINE = 'http://workstation.example.test:4321/v1';

function lmStudioPlain(): HttpResponse
{
    return PresetProof::fixture(new ChatCompletionsFixtures(), ContractFixture::PlainAnswer);
}

function lmStudioRequest(): Request
{
    return new Request(LM_STUDIO_MODEL, [Message::user('Say hello.')], 30.0);
}

/**
 * @return array<string, array{string|null, string}> the base URL the customer gives, and the address used
 */
function lmStudioAddresses(): array
{
    return ['the default' => [null, LM_STUDIO_DEFAULT], 'another port on another machine' => [LM_STUDIO_OTHER_MACHINE, LM_STUDIO_OTHER_MACHINE]];
}

describe('what the entry says', function (): void {
    it('names its adapter, its suggested address, no key or a token, no fields, and no option not to store', function (): void {
        $preset = LmStudio::preset();

        expect([$preset->id, $preset->label])->toBe(['lm-studio', 'LM Studio'])
            ->and($preset->adapter)->toBe(ChatCompletionsAdapter::class)
            ->and($preset->baseUrlRule)->toBe(BaseUrlRule::CustomerMay)
            ->and($preset->defaultBaseUrl)->toBe(LM_STUDIO_DEFAULT)
            ->and($preset->credentialKinds)->toBe([CredentialKind::None, CredentialKind::BearerKey])
            ->and($preset->keyHeader)->toBeNull()
            ->and($preset->fields)->toBe([])
            ->and($preset->sendsNoStoreOption)->toBeFalse()
            ->and($preset->modelOverrides)->toBe([])
            // Row 20: only what differs from the defaults of the adapter.
            ->and($preset->adapterOptions)->toBe([
                'max_tokens_field' => 'max_tokens',
                'named_tool_choice' => 'unsupported',
            ])
            ->and(array_key_exists('store_field', $preset->adapterOptions))->toBeFalse();
    });

    it('suggests the address of the provider\'s pages', function (): void {
        expect(PresetProof::providerFile('lm-studio'))->toContain('Base URL and the chat path: `' . LmStudio::preset()->defaultBaseUrl . '`');
    });

    it('has a description, a data location and a storage note, with links on the provider\'s documented domain', function (): void {
        $preset = LmStudio::preset();

        foreach ([$preset->description, $preset->dataLocation, $preset->storageNote] as $text) {
            expect(trim($text))->not->toBe('');
        }
        foreach ([$preset->dataLocationSource, $preset->storageNoteSource] as $link) {
            expect($link)->toBeString()
                ->and(parse_url((string) $link, PHP_URL_SCHEME))->toBe('https')
                ->and(PresetProof::host((string) $link))->toBe('lmstudio.ai')
                ->and(PresetProof::providerFile('lm-studio'))->toContain((string) $link);
        }
    });

    // The texts are data a customer reads: a change to one of them must be deliberate, so each is pinned whole.
    it('says exactly this, with exactly these links', function (): void {
        $preset = LmStudio::preset();

        expect($preset->description)->toBe('LM Studio on your own machine: start its local server (the "Start server" switch in the Developer tab, or lms server start) and give its address, by default http://localhost:1234/v1; any chat model you downloaded in it works, and the first request to a model that is not loaded takes longer; no key is needed unless you switched on "Require Authentication" in the server settings, and then you give a token made there under "Manage Tokens".')
            ->and($preset->dataLocation)->toBe('On your own machine: the provider says that requests to the local server "stay local" and that "Nothing you enter into LM Studio when chatting with LLMs leaves your device."; with LM Link the model may run on another device of yours, and whether that traffic passes the provider\'s servers is not stated (condensed reading).')
            ->and($preset->dataLocationSource)->toBe('https://lmstudio.ai/docs/app/offline')
            ->and($preset->storageNote)->toBe('Nothing to send: the chat-completions endpoint keeps no conversation; the local log (lms log stream) shows the text sent to the model and its output to anyone with access to your machine, and how long the application keeps logs is not stated; the application\'s privacy policy does not speak of training for local use.')
            ->and($preset->storageNoteSource)->toBe('https://lmstudio.ai/docs/developer/rest');
    });

    it('quotes the provider file word for word', function (string $quote): void {
        $file = (string) preg_replace('/\s+/', ' ', PresetProof::providerFile('lm-studio'));

        expect($file)->toContain($quote)
            ->and(LmStudio::preset()->dataLocation)->toContain($quote);
    })->with([
        'stay local' => ['stay local'],
        'nothing leaves' => ['Nothing you enter into LM Studio when chatting with LLMs leaves your device.'],
    ]);

    it('says in its texts what the provider file says of starting the server, the token and the log', function (string $text, string $phrase, string $inFile): void {
        $file = (string) preg_replace('/\s+/', ' ', PresetProof::providerFile('lm-studio'));

        expect($text)->toContain($phrase)
            ->and($file)->toContain($inFile);
    })->with([
        'start the server' => [LmStudio::preset()->description, '"Start server" switch in the Developer tab', 'the "Start server" switch in the Developer tab'],
        'the token' => [LmStudio::preset()->description, '"Require Authentication"', 'switches on "Require Authentication"'],
        'manage tokens' => [LmStudio::preset()->description, '"Manage Tokens"', '"Manage Tokens", "Create Token"'],
        'the log' => [LmStudio::preset()->storageNote, 'lms log stream', '`lms log stream` shows the text sent to the model and its output'],
        'LM Link' => [LmStudio::preset()->dataLocation, 'with LM Link the model may run on another device of yours', 'with LM Link the model may run on another device of the same customer'],
        'condensed' => [LmStudio::preset()->dataLocation, '(condensed reading)', 'The pages were read as extracted text, so the short quotes are as the extraction gave them'],
        'training' => [LmStudio::preset()->storageNote, 'privacy policy does not speak of training for local use', 'the policy does not speak of training for local use'],
    ]);

    it('names no header that carries a credential at the provider', function (): void {
        expect(LmStudio::preset()->keyHeader)->toBeNull()
            ->and(LmStudio::preset()->fields)->toBe([]);
    });
});

describe('a gateway built from the entry', function (): void {
    it('reports the capabilities of section 6.2, field by field', function (): void {
        $capabilities = PresetProof::gateway(LmStudio::preset(), new FakeTransport(), new NoCredentials())->capabilities(LM_STUDIO_MODEL);

        expect(PresetProof::fields($capabilities))->toBe([
            'toolCalling' => Support::Native,
            'forcedToolCall' => Support::None,
            'parallelToolCalls' => Support::Native,
            'structuredOutput' => Support::Native,
            'toolsWithStructuredOutput' => Support::Emulated,
            'streaming' => Support::Native,
            'modelListing' => Support::Native,
            'contextLength' => null,
            'temperature' => Support::Native,
            'singleToolCall' => Support::None,
        ]);
    });

    it('sends without a key by default, and gets an answer', function (?string $given, string $baseUrl): void {
        $transport = (new FakeTransport())->willReturn(lmStudioPlain());

        $answer = PresetProof::gateway(LmStudio::preset(), $transport, new NoCredentials(), baseUrl: $given)->complete(lmStudioRequest());
        $sent = $transport->requests()[0];

        expect($answer->text)->toBe('Hello.')
            ->and($sent->method)->toBe('POST')
            ->and($sent->url)->toBe($baseUrl . '/chat/completions')
            ->and(array_key_exists('Authorization', $sent->allHeaders()))->toBeFalse()
            ->and($sent->secretHeaders)->toBe([]);
    })->with(lmStudioAddresses());

    it('sends a token as a bearer key when authentication is on, and gets an answer', function (?string $given, string $baseUrl): void {
        $transport = (new FakeTransport())->willReturn(lmStudioPlain());

        $answer = PresetProof::gateway(LmStudio::preset(), $transport, new BearerKey('token-of-the-test'), baseUrl: $given)->complete(lmStudioRequest());
        $sent = $transport->requests()[0];

        expect($answer->text)->toBe('Hello.')
            ->and($sent->url)->toBe($baseUrl . '/chat/completions')
            ->and($sent->allHeaders()['Authorization'] ?? null)->toBe('Bearer token-of-the-test')
            ->and(array_keys($sent->secretHeaders))->toBe(['Authorization']);
    })->with(lmStudioAddresses());

    it('takes no other credentials', function (): void {
        foreach ([new HeaderKey('key-of-the-test'), new BearerToken(new FixedTokenSupplier('token-of-the-test'))] as $credentials) {
            expect(PresetProof::refusal(LmStudio::preset(), $credentials))->toBe(ErrorReason::NotConfigured);
        }
    });

    it('sends max_tokens and no field the provider does not document', function (): void {
        $transport = (new FakeTransport())->willReturn(lmStudioPlain());
        $request = new Request(LM_STUDIO_MODEL, [Message::user('Say hello.')], 30.0, [ChatCompletions::lookup()], maxOutputTokens: 100);

        PresetProof::gateway(LmStudio::preset(), $transport, new NoCredentials())->complete($request);
        $body = ChatCompletions::sent($transport);

        expect($body['max_tokens'] ?? null)->toBe(100)
            ->and(array_keys($body))->toBe(['model', 'messages', 'tools', 'max_tokens']);
    });

    it('refuses a named tool before anything is sent, and asks "required" for some tool', function (): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(new ChatCompletionsFixtures(), ContractFixture::ToolCall));
        $gateway = PresetProof::gateway(LmStudio::preset(), $transport, new NoCredentials());
        $request = new Request(LM_STUDIO_MODEL, [Message::user('Where to?')], 30.0, [ChatCompletions::lookup()]);

        expect(PresetProof::outcomes($gateway, $request->withToolChoice(ToolChoice::tool('lookup')), 1))->toBe(['not_supported'])
            ->and($transport->requests())->toBe([])
            ->and(PresetProof::outcomes($gateway, $request->withToolChoice(ToolChoice::required()), 1))->toBe(['answer'])
            ->and(ChatCompletions::sent($transport)['tool_choice'] ?? null)->toBe('required');
    });

    it('streams and asks for the usage of the stream', function (): void {
        $transport = (new FakeTransport())->willStream(200, ['Content-Type' => 'text/event-stream'], ...(array) (new ChatCompletionsFixtures())->stream(ContractFixture::PlainAnswer));

        $events = Talk::events(PresetProof::gateway(LmStudio::preset(), $transport, new NoCredentials())->stream(lmStudioRequest()));
        $body = ChatCompletions::sent($transport);

        expect(Talk::finishedIn($events)->answer->text)->toBe('Hello.')
            ->and($body['stream'] ?? null)->toBeTrue()
            ->and($body['stream_options'] ?? null)->toBe(['include_usage' => true]);
    });

    it('lists its models at /models under its address', function (?string $given, string $baseUrl): void {
        $transport = (new FakeTransport())->willReturn(new HttpResponse(200, [], '{"object":"list","data":[{"id":"example-publisher/example-model-7b","object":"model"}]}'));

        $models = PresetProof::gateway(LmStudio::preset(), $transport, new NoCredentials(), baseUrl: $given)->models(10.0);

        expect($models[0]->id)->toBe('example-publisher/example-model-7b')
            ->and($transport->requests()[0]->url)->toBe($baseUrl . '/models');
    })->with(lmStudioAddresses());
});

describe('the host', function (): void {
    it('is only the one given: never another, also after a 401 and after a redirect', function (?string $given, string $baseUrl): void {
        $other = 'https://lmstudio.ai/v1';
        $transport = (new FakeTransport())
            ->willReturn(new HttpResponse(401, [], ''))
            ->willReturn(lmStudioPlain())
            ->willReturn(new HttpResponse(307, ['Location' => $other . '/chat/completions'], ''))
            ->willReturn(new HttpResponse(301, ['Location' => $other . '/chat/completions'], ''))
            ->willReturn(lmStudioPlain());
        $gateway = PresetProof::gateway(LmStudio::preset(), $transport, new BearerKey('token-of-the-test'), retry: new RetryPolicy([1.0, 1.0], 5.0), baseUrl: $given);

        expect(PresetProof::outcomes($gateway, lmStudioRequest(), 4))->toBe(['credentials_rejected', 'answer', 'unavailable', 'unavailable'])
            ->and($transport->remaining())->toBe(1)
            ->and(PresetProof::urls($transport))->toBe(array_fill(0, 4, $baseUrl . '/chat/completions'));
    })->with(lmStudioAddresses());
});

describe('the key', function (): void {
    it('is in no output of the entry, of a gateway built from it, of its answer or of its failure', function (): void {
        $observer = new RecordingObserver();
        $transport = (new FakeTransport())
            ->willReturn(lmStudioPlain())
            ->willReturn(new HttpResponse(401, ['X-Echo' => LEAK_MARKER], 'The token ' . LEAK_MARKER . ' is not valid.'));
        $gateway = PresetProof::gateway(LmStudio::preset(), $transport, new BearerKey(LEAK_MARKER), observer: $observer);

        $answer = $gateway->complete(lmStudioRequest());
        $failure = null;
        try {
            $gateway->complete(lmStudioRequest());
        } catch (GatewayException $thrown) {
            $failure = $thrown;
        }

        expect($failure)->not->toBeNull();
        expectNoMarker([
            'var_export of the entry' => var_export(LmStudio::preset(), true),
            'json_encode of the entry' => (string) json_encode(LmStudio::preset()),
            ...valueForms($gateway),
            ...valueForms($answer),
            ...exceptionForms($failure ?? new RuntimeException()),
            ...array_merge(...array_map(fn($report): array => valueForms($report->request), $observer->started)),
        ]);
    });
});
