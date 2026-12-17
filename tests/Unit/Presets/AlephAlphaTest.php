<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Adapter\OpenAiCompatible\ChatCompletionsAdapter;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerToken;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Contract\Credentials\HeaderKey;
use OrganiseYou\LlmGateway\Contract\Credentials\NoCredentials;
use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\FinishReason;
use OrganiseYou\LlmGateway\Contract\GatewayException;
use OrganiseYou\LlmGateway\Contract\Message;
use OrganiseYou\LlmGateway\Contract\ModelInfo;
use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Contract\Support;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Testing\ContractFixture;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Presets\AlephAlpha;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletions;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletionsFixtures;
use OrganiseYou\LlmGateway\Tests\Support\FixedTokenSupplier;
use OrganiseYou\LlmGateway\Tests\Support\PresetProof;
use OrganiseYou\LlmGateway\Tests\Support\RecordingObserver;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

// The entry `aleph-alpha` (docs/design/adapters.md, section 9, row 9; section 7), defined under tests/Presets
// (decision G140). Every value is checked against the design and docs/providers/aleph-alpha.md; the answers are the
// adapter's own fixtures of the plain set, and the addresses of the installation are made up.

const ALEPH_MODEL = 'example-chat-model';

const ALEPH_WITH_PREFIX = 'https://inference.customer.example.test/v1';

const ALEPH_WITHOUT_PREFIX = 'https://inference.customer.example.test';

function alephRequest(Message ...$messages): Request
{
    return new Request(ALEPH_MODEL, $messages === [] ? [Message::user('Say hello.')] : array_values($messages), 30.0);
}

function alephPlain(): HttpResponse
{
    return PresetProof::fixture(new ChatCompletionsFixtures(), ContractFixture::PlainAnswer);
}

/**
 * @return array<string, array{string}> the two forms of the address the provider's pages show
 */
function alephAddresses(): array
{
    return ['with /v1' => [ALEPH_WITH_PREFIX], 'without /v1' => [ALEPH_WITHOUT_PREFIX]];
}

describe('what the entry says', function (): void {
    it('names its adapter, no address of its own, the bearer key, no fields, and no option not to store', function (): void {
        $preset = AlephAlpha::preset();

        expect([$preset->id, $preset->label])->toBe(['aleph-alpha', 'Aleph Alpha (PhariaAI)'])
            ->and($preset->adapter)->toBe(ChatCompletionsAdapter::class)
            ->and($preset->baseUrlRule)->toBe(BaseUrlRule::CustomerMust)
            ->and($preset->defaultBaseUrl)->toBeNull()
            ->and($preset->credentialKinds)->toBe([CredentialKind::BearerKey])
            ->and($preset->keyHeader)->toBeNull()
            ->and($preset->fields)->toBe([])
            ->and($preset->sendsNoStoreOption)->toBeFalse()
            ->and($preset->modelOverrides)->toBe([])
            // Row 9: only what differs from the defaults of the adapter.
            ->and($preset->adapterOptions)->toBe([
                'max_tokens_field' => 'max_tokens',
                'system_messages' => 'joined',
                'assistant_content_without_text' => 'empty_string',
                'finish_content_filter' => 'unknown',
                'parallel_tool_calls' => 'none',
                'models_path' => '/model-settings',
                'model_id_field' => 'name',
            ])
            ->and(array_key_exists('store_field', $preset->adapterOptions))->toBeFalse();
    });

    it('has a description, a data location and a storage note, with links on the provider\'s documented domain', function (): void {
        $preset = AlephAlpha::preset();

        foreach ([$preset->description, $preset->dataLocation, $preset->storageNote] as $text) {
            expect(trim($text))->not->toBe('');
        }
        foreach ([$preset->dataLocationSource, $preset->storageNoteSource] as $link) {
            expect($link)->toBeString()
                ->and(parse_url((string) $link, PHP_URL_SCHEME))->toBe('https')
                ->and(PresetProof::host((string) $link))->toBe('docs.aleph-alpha.com')
                ->and(PresetProof::providerFile('aleph-alpha'))->toContain((string) $link);
        }
    });

    // The texts are data a customer reads: a change to one of them must be deliberate, so each is pinned whole.
    it('says exactly this, with exactly these links', function (): void {
        $preset = AlephAlpha::preset();

        expect($preset->description)->toBe('PhariaAI runs on your own cluster: give the address of its inference API exactly as your administrator gave it, with or without /v1, and a bearer token, which an administrator makes for a service account in PhariaOS or you copy from your profile in PhariaStudio; a hosted access exists by invitation only, at an address sent to you by mail, and its keys end after 30 days; any model your administrator enabled for chat works, and an administrator can set a model to forward its requests to another provider.')
            ->and($preset->dataLocation)->toBe('In your own installation, on your premises or in your own cloud, as you choose: "We do not currently provide a SaaS offering for PhariaAI."; an administrator can configure a model to forward its requests to another provider\'s API, which the API does not show; for the hosted access by invitation the location is not stated by the provider.')
            ->and($preset->dataLocationSource)->toBe('https://docs.aleph-alpha.com/phariaai-install-config-guide/latest/installation/before-you-start/deployment-options.html')
            ->and($preset->storageNote)->toBe('No request option against storing, and none to send: the chat endpoint has no such field and no page says it stores chat requests; PhariaAI is "a self-hosted product", and logging, monitoring and backups are yours in the provider\'s shared-responsibility table; whether the provider trains on requests is not addressed on the pages read.')
            ->and($preset->storageNoteSource)->toBe('https://docs.aleph-alpha.com/phariaai-install-config-guide/latest/installation/before-you-start/shared-responsibility-model.html');
    });

    it('quotes the provider file word for word', function (string $field, string $quote): void {
        $preset = AlephAlpha::preset();
        $file = (string) preg_replace('/\s+/', ' ', PresetProof::providerFile('aleph-alpha'));

        expect($file)->toContain($quote)
            ->and($field === 'dataLocation' ? $preset->dataLocation : $preset->storageNote)->toContain($quote);
    })->with([
        'no SaaS' => ['dataLocation', 'We do not currently provide a SaaS offering for PhariaAI.'],
        'self-hosted' => ['storageNote', 'a self-hosted product'],
    ]);

    it('says in its description what the provider file says of the address, the token and the hosted access', function (string $phrase, string $inFile): void {
        $file = (string) preg_replace('/\s+/', ' ', PresetProof::providerFile('aleph-alpha'));

        expect(AlephAlpha::preset()->description)->toContain($phrase)
            ->and($file)->toContain($inFile);
    })->with([
        'with or without /v1' => ['with or without /v1', 'The preset should take the base address from the customer exactly as given (ending in `/v1` or not)'],
        'thirty days' => ['its keys end after 30 days', 'API keys are valid for 30 days and bound to you personally'],
        'service account' => ['a service account in PhariaOS', 'An administrator creates a service account in PhariaOS'],
        'by mail' => ['at an address sent to you by mail', 'an address the customer receives by mail'],
    ]);

    it('names no header that carries a credential at the provider', function (): void {
        expect(AlephAlpha::preset()->keyHeader)->toBeNull()
            ->and(AlephAlpha::preset()->fields)->toBe([]);
    });
});

describe('a gateway built from the entry', function (): void {
    it('reports the capabilities of section 6.2, field by field', function (): void {
        $capabilities = PresetProof::gateway(AlephAlpha::preset(), new FakeTransport(), new BearerKey('key-of-the-test'), baseUrl: ALEPH_WITH_PREFIX)->capabilities(ALEPH_MODEL);

        expect(PresetProof::fields($capabilities))->toBe([
            'toolCalling' => Support::Native,
            'forcedToolCall' => Support::Native,
            'parallelToolCalls' => Support::None,
            'structuredOutput' => Support::Native,
            'toolsWithStructuredOutput' => Support::Emulated,
            'streaming' => Support::Native,
            'modelListing' => Support::Native,
            'contextLength' => null,
            'temperature' => Support::Native,
            'singleToolCall' => Support::Native,
        ]);
    });

    it('sends to the address exactly as the customer gave it, with the bearer key, and gets an answer', function (string $baseUrl): void {
        $transport = (new FakeTransport())->willReturn(alephPlain());

        $answer = PresetProof::gateway(AlephAlpha::preset(), $transport, new BearerKey('key-of-the-test'), baseUrl: $baseUrl)->complete(alephRequest());
        $sent = $transport->requests()[0];

        expect($answer->text)->toBe('Hello.')
            ->and($sent->method)->toBe('POST')
            ->and($sent->url)->toBe($baseUrl . '/chat/completions')
            ->and($sent->allHeaders()['Authorization'] ?? null)->toBe('Bearer key-of-the-test')
            ->and(array_keys($sent->secretHeaders))->toBe(['Authorization']);
    })->with(alephAddresses());

    it('fails as not_configured without an address, before any request', function (): void {
        expect(PresetProof::refusal(AlephAlpha::preset(), new BearerKey('key-of-the-test')))->toBe(ErrorReason::NotConfigured)
            ->and(PresetProof::refusal(AlephAlpha::preset(), new BearerKey('key-of-the-test'), ALEPH_WITH_PREFIX))->toBeNull();
    });

    it('takes no other credentials', function (): void {
        foreach ([new HeaderKey('key-of-the-test'), new BearerToken(new FixedTokenSupplier('token-of-the-test')), new NoCredentials()] as $credentials) {
            expect(PresetProof::refusal(AlephAlpha::preset(), $credentials, ALEPH_WITH_PREFIX))->toBe(ErrorReason::NotConfigured);
        }
    });

    it('sends max_tokens, one system message first, and no field the provider rejects or does not list', function (): void {
        $transport = (new FakeTransport())->willReturn(alephPlain());
        $request = new Request(ALEPH_MODEL, [Message::system('Be brief.'), Message::system('Answer in English.'), Message::user('Say hello.')], 30.0, [ChatCompletions::lookup()], maxOutputTokens: 100);

        PresetProof::gateway(AlephAlpha::preset(), $transport, new BearerKey('key-of-the-test'), baseUrl: ALEPH_WITH_PREFIX)->complete($request);
        $body = ChatCompletions::sent($transport);

        expect($body['max_tokens'] ?? null)->toBe(100)
            ->and($body['messages'][0])->toBe(['role' => 'system', 'content' => "Be brief.\n\nAnswer in English."])
            ->and(array_column($body['messages'], 'role'))->toBe(['system', 'user'])
            // "This parameter is unsupported and will be rejected."
            ->and(array_key_exists('parallel_tool_calls', $body))->toBeFalse()
            ->and(array_key_exists('max_completion_tokens', $body))->toBeFalse()
            ->and(array_key_exists('store', $body))->toBeFalse();
    });

    it('sends an empty text with an assistant message that holds only tool calls', function (): void {
        $transport = (new FakeTransport())
            ->willReturn(PresetProof::fixture(new ChatCompletionsFixtures(), ContractFixture::ToolCall))
            ->willReturn(alephPlain());
        $gateway = PresetProof::gateway(AlephAlpha::preset(), $transport, new BearerKey('key-of-the-test'), baseUrl: ALEPH_WITH_PREFIX);
        $tools = [ChatCompletions::lookup()];

        $first = $gateway->complete(new Request(ALEPH_MODEL, [Message::user('Where to?')], 30.0, $tools));
        $call = $first->toolCalls[0];
        $gateway->complete(new Request(ALEPH_MODEL, [Message::user('Where to?'), $first->toMessage(), Message::toolResult($call->id, $call->name, '{"degrees":18}')], 30.0, $tools));
        $sent = ChatCompletions::sent($transport, 1)['messages'];

        expect($sent[1]['content'] ?? null)->toBe('')
            ->and($sent[1]['tool_calls'][0]['id'] ?? null)->toBe($call->id)
            ->and($sent[2])->toBe(['role' => 'tool', 'tool_call_id' => $call->id, 'content' => '{"degrees":18}']);
    });

    it('reads content_filter as a reason the API did not understand, not as withheld output', function (): void {
        $transport = (new FakeTransport())
            ->willReturn(ChatCompletions::answered(['role' => 'assistant', 'content' => 'Hel'], 'content_filter'))
            ->willReturn(PresetProof::fixture(new ChatCompletionsFixtures(), ContractFixture::Withheld));
        $gateway = PresetProof::gateway(AlephAlpha::preset(), $transport, new BearerKey('key-of-the-test'), baseUrl: ALEPH_WITH_PREFIX);

        $answer = $gateway->complete(alephRequest());

        // Without text it is not a withheld answer either, but an answer with nothing in it: a provider error.
        expect($answer->finishReason)->toBe(FinishReason::Other)
            ->and($answer->text)->toBe('Hel')
            ->and(PresetProof::outcomes($gateway, alephRequest(), 1))->toBe(['provider_error']);
    });
});

describe('the model list', function (): void {
    it('is read from /model-settings under the address as given, with name as the id', function (string $baseUrl): void {
        $transport = (new FakeTransport())->willReturn(new HttpResponse(200, ['Content-Type' => 'application/json'], ChatCompletions::json([
            ['name' => 'example-chat-model', 'status' => 'available', 'chat' => true, 'max_context_size' => 8192, 'maximum_completion_tokens' => 4096, 'multimodal' => false, 'aligned' => true, 'description' => 'A made-up model.'],
            ['name' => 'example-embedding-model', 'status' => 'available', 'chat' => false, 'max_context_size' => 2048],
            ['name' => 'example-resting-model', 'status' => 'unavailable', 'chat' => true, 'max_context_size' => 8192],
            ['status' => 'available', 'chat' => true],
        ])));

        $models = PresetProof::gateway(AlephAlpha::preset(), $transport, new BearerKey('key-of-the-test'), baseUrl: $baseUrl)->models(10.0);

        expect($transport->requests()[0]->method)->toBe('GET')
            ->and($transport->requests()[0]->url)->toBe($baseUrl . '/model-settings')
            ->and($models)->toEqual([new ModelInfo('example-chat-model', 'example-chat-model', 8192)]);
    })->with(alephAddresses());
});

describe('the host', function (): void {
    it('is only the customer\'s: never another, also after a 401 and after a redirect', function (): void {
        $other = 'https://api.aleph-alpha.com';
        $transport = (new FakeTransport())
            ->willReturn(new HttpResponse(401, ['Content-Type' => 'text/plain'], 'Unauthorized'))
            ->willReturn(alephPlain())
            ->willReturn(new HttpResponse(307, ['Location' => $other . '/chat/completions'], ''))
            ->willReturn(new HttpResponse(301, ['Location' => $other . '/v1/chat/completions'], ''))
            ->willReturn(alephPlain());
        $gateway = PresetProof::gateway(AlephAlpha::preset(), $transport, new BearerKey('key-of-the-test'), retry: new RetryPolicy([1.0, 1.0], 5.0), baseUrl: ALEPH_WITH_PREFIX);

        expect(PresetProof::outcomes($gateway, alephRequest(), 4))->toBe(['credentials_rejected', 'answer', 'unavailable', 'unavailable'])
            ->and($transport->remaining())->toBe(1)
            ->and(PresetProof::urls($transport))->toBe(array_fill(0, 4, ALEPH_WITH_PREFIX . '/chat/completions'));
    });
});

describe('the key', function (): void {
    it('is in no output of the entry, of a gateway built from it, of its answer or of its failure', function (): void {
        $observer = new RecordingObserver();
        $transport = (new FakeTransport())
            ->willReturn(alephPlain())
            ->willReturn(new HttpResponse(401, ['X-Echo' => LEAK_MARKER], 'Unauthorized: ' . LEAK_MARKER));
        $gateway = PresetProof::gateway(AlephAlpha::preset(), $transport, new BearerKey(LEAK_MARKER), observer: $observer, baseUrl: ALEPH_WITH_PREFIX);

        $answer = $gateway->complete(alephRequest());
        $failure = null;
        try {
            $gateway->complete(alephRequest());
        } catch (GatewayException $thrown) {
            $failure = $thrown;
        }

        expect($failure)->not->toBeNull();
        expectNoMarker([
            'var_export of the entry' => var_export(AlephAlpha::preset(), true),
            'json_encode of the entry' => (string) json_encode(AlephAlpha::preset()),
            ...valueForms($gateway),
            ...valueForms($answer),
            ...exceptionForms($failure ?? new RuntimeException()),
            ...array_merge(...array_map(fn($report): array => valueForms($report->request), $observer->started)),
        ]);
    });
});
