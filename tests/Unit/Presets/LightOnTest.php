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
use OrganiseYou\LlmGateway\Contract\ModelInfo;
use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Contract\Support;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Testing\ContractFixture;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Presets\LightOn;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletions;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletionsFixtures;
use OrganiseYou\LlmGateway\Tests\Support\FixedTokenSupplier;
use OrganiseYou\LlmGateway\Tests\Support\PresetProof;
use OrganiseYou\LlmGateway\Tests\Support\RecordingObserver;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

// The entry `lighton` (docs/design/adapters.md, section 9, row 11), defined under tests/Presets (decision G140).
// Every value is checked against the design and docs/providers/lighton.md; the answers are the adapter's own
// fixtures of the set of a small server that streams without usage, whose flat error body is the provider's.

const LIGHTON_MODEL = 'example-model';

const LIGHTON_OWN = 'https://paradigm.lighton.ai/api/v3';

const LIGHTON_INSTANCE = 'https://paradigm.customer.example.test/api/v3';

function lightOnFixtures(): ChatCompletionsFixtures
{
    return new ChatCompletionsFixtures(ChatCompletionsFixtures::STREAM_WITHOUT_USAGE);
}

function lightOnRequest(): Request
{
    return new Request(LIGHTON_MODEL, [Message::user('Say hello.')], 30.0);
}

/**
 * @return array<string, array{string|null, string}> the base URL the customer gives, and the address used
 */
function lightOnAddresses(): array
{
    return ['LightOn\'s own' => [null, LIGHTON_OWN], 'an instance of the customer\'s' => [LIGHTON_INSTANCE, LIGHTON_INSTANCE]];
}

describe('what the entry says', function (): void {
    it('names its adapter, its address that the customer may replace, the bearer key, no fields, and no option not to store', function (): void {
        $preset = LightOn::preset();

        expect([$preset->id, $preset->label])->toBe(['lighton', 'LightOn (Paradigm)'])
            ->and($preset->adapter)->toBe(ChatCompletionsAdapter::class)
            ->and($preset->baseUrlRule)->toBe(BaseUrlRule::CustomerMay)
            ->and($preset->defaultBaseUrl)->toBe(LIGHTON_OWN)
            ->and($preset->credentialKinds)->toBe([CredentialKind::BearerKey])
            ->and($preset->keyHeader)->toBeNull()
            ->and($preset->fields)->toBe([])
            ->and($preset->sendsNoStoreOption)->toBeFalse()
            ->and($preset->modelOverrides)->toBe([])
            // Row 11: only what differs from the defaults of the adapter.
            ->and($preset->adapterOptions)->toBe([
                'max_tokens_field' => 'max_tokens',
                'tool_calling' => 'none',
                'structured_output' => 'emulated',
                'stream_usage' => 'unasked',
                'models_path' => '/instance/models',
                'model_id_field' => 'technical_name',
            ])
            ->and(array_key_exists('store_field', $preset->adapterOptions))->toBeFalse();
    });

    it('has the address of the provider\'s reference', function (): void {
        $file = (string) preg_replace('/\s+/', ' ', PresetProof::providerFile('lighton'));

        expect($file)->toContain('A base URL for a preset is therefore `' . LightOn::preset()->defaultBaseUrl . '`');
    });

    it('has a description, a data location and a storage note, with links on the provider\'s documented domain', function (): void {
        $preset = LightOn::preset();

        foreach ([$preset->description, $preset->dataLocation, $preset->storageNote] as $text) {
            expect(trim($text))->not->toBe('');
        }
        foreach ([$preset->dataLocationSource, $preset->storageNoteSource] as $link) {
            expect($link)->toBeString()
                ->and(parse_url((string) $link, PHP_URL_SCHEME))->toBe('https')
                ->and(PresetProof::host((string) $link))->toBe('docs.lighton.ai')
                ->and(PresetProof::providerFile('lighton'))->toContain((string) $link);
        }
    });

    // The texts are data a customer reads: a change to one of them must be deliberate, so each is pinned whole.
    it('says exactly this, with exactly these links', function (): void {
        $preset = LightOn::preset();

        expect($preset->description)->toBe('LightOn\'s Paradigm at LightOn\'s address, or at the address of your own instance with the same path ending in /api/v3; you need an API key, made in Paradigm from your profile menu under "API Keys" or by an administrator in the admin panel, and the model\'s technical name as your instance lists it; tool calls are not offered, because the provider documents only an older form of them, and a model your instance marks "External" is served by another provider.')
            ->and($preset->dataLocation)->toBe('Where LightOn runs Paradigm, its infrastructure is "hosted within the European Union", without naming the cloud provider or the country of the inference nodes, and LightOn\'s privacy policy adds that data "may be transferred to third parties operating outside the European Union"; in a hybrid set-up your data is stored with you and the computation runs on GPU nodes under LightOn\'s control; on an instance of your own, on your own infrastructure; a model of deployment type "External" on an instance is served by that other provider (condensed reading).')
            ->and($preset->dataLocationSource)->toBe('https://docs.lighton.ai/en/support-legal/legal-and-compliance/terms-of-use.md')
            ->and($preset->storageNote)->toBe('No request option against storing: by LightOn\'s terms of use, inference run by LightOn is stateless, and input "is not stored persistently on the servers or compute nodes" beyond the time needed to answer; LightOn\'s privacy policy adds that technical logs, which exclude prompts and completions, are kept up to 90 days, and that LightOn "does not use the input and output data (prompts and completions)" for training unless you ask in writing; on an instance of your own, storage is your configuration (condensed reading).')
            ->and($preset->storageNoteSource)->toBe('https://docs.lighton.ai/en/support-legal/legal-and-compliance/terms-of-use.md');
    });

    it('quotes the provider file word for word', function (string $field, string $quote): void {
        $preset = LightOn::preset();
        $file = (string) preg_replace('/\s+/', ' ', PresetProof::providerFile('lighton'));

        expect($file)->toContain($quote)
            ->and($field === 'dataLocation' ? $preset->dataLocation : $preset->storageNote)->toContain($quote);
    })->with([
        'in the EU' => ['dataLocation', 'hosted within the European Union'],
        'not stored' => ['storageNote', 'is not stored persistently on the servers or compute nodes'],
        'no training' => ['storageNote', 'does not use the input and output data (prompts and completions)'],
        'outside the EU' => ['dataLocation', 'may be transferred to third parties operating outside the European Union'],
    ]);

    it('says in its texts what the provider file says of the key, the model name and external models', function (string $text, string $phrase, string $inFile): void {
        $file = (string) preg_replace('/\s+/', ' ', PresetProof::providerFile('lighton'));

        expect($text)->toContain($phrase)
            ->and($file)->toContain($inFile);
    })->with([
        'the key' => [LightOn::preset()->description, 'under "API Keys"', '("API Keys", then "Add API Key")'],
        'the technical name' => [LightOn::preset()->description, 'the model\'s technical name', 'the model\'s technical name as configured on their instance'],
        'external models' => [LightOn::preset()->dataLocation, 'deployment type "External"', 'a model on an instance can be of deployment type "External"'],
        '90 days' => [LightOn::preset()->storageNote, 'kept up to 90 days', 'which exclude prompts and completions, are kept up to 90 days'],
        'hybrid' => [LightOn::preset()->dataLocation, 'the computation runs on GPU nodes under LightOn\'s control', 'computation on LightOn-controlled GPU nodes'],
        'condensed' => [LightOn::preset()->storageNote, '(condensed reading)', 'the content condensed'],
        'condensed, location' => [LightOn::preset()->dataLocation, '(condensed reading)', 'the content condensed'],
    ]);

    it('names no header that carries a credential at the provider', function (): void {
        expect(LightOn::preset()->keyHeader)->toBeNull()
            ->and(LightOn::preset()->fields)->toBe([]);
    });
});

describe('a gateway built from the entry', function (): void {
    it('reports the capabilities of section 6.2, field by field', function (): void {
        $capabilities = PresetProof::gateway(LightOn::preset(), new FakeTransport(), new BearerKey('key-of-the-test'))->capabilities(LIGHTON_MODEL);

        expect(PresetProof::fields($capabilities))->toBe([
            'toolCalling' => Support::None,
            'forcedToolCall' => Support::None,
            'parallelToolCalls' => Support::None,
            'structuredOutput' => Support::Emulated,
            'toolsWithStructuredOutput' => Support::None,
            'streaming' => Support::Native,
            'modelListing' => Support::Native,
            'contextLength' => null,
            'temperature' => Support::Native,
            'singleToolCall' => Support::None,
        ]);
    });

    it('sends to its own address or to the customer\'s instance, with the bearer key, and gets an answer', function (?string $given, string $baseUrl): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(lightOnFixtures(), ContractFixture::PlainAnswer));

        $answer = PresetProof::gateway(LightOn::preset(), $transport, new BearerKey('key-of-the-test'), baseUrl: $given)->complete(lightOnRequest());
        $sent = $transport->requests()[0];

        expect($answer->text)->toBe('Hello.')
            ->and($sent->method)->toBe('POST')
            ->and($sent->url)->toBe($baseUrl . '/chat/completions')
            ->and($sent->allHeaders()['Authorization'] ?? null)->toBe('Bearer key-of-the-test')
            ->and(array_keys($sent->secretHeaders))->toBe(['Authorization']);
    })->with(lightOnAddresses());

    it('takes no other credentials', function (): void {
        foreach ([new HeaderKey('key-of-the-test'), new BearerToken(new FixedTokenSupplier('token-of-the-test')), new NoCredentials()] as $credentials) {
            expect(PresetProof::refusal(LightOn::preset(), $credentials))->toBe(ErrorReason::NotConfigured);
        }
    });

    it('refuses tools before anything is sent', function (): void {
        $transport = new FakeTransport();
        $request = new Request(LIGHTON_MODEL, [Message::user('Where to?')], 30.0, [ChatCompletions::lookup()]);

        expect(PresetProof::outcomes(PresetProof::gateway(LightOn::preset(), $transport, new BearerKey('key-of-the-test')), $request, 1))->toBe(['not_supported'])
            ->and($transport->requests())->toBe([]);
    });

    it('sends max_tokens, asks for a structured answer in the system text, and sends no field the reference does not list', function (): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(lightOnFixtures(), ContractFixture::StructuredValid));
        $request = new Request(LIGHTON_MODEL, [Message::user('Plan a trip.')], 30.0, responseFormat: ChatCompletions::trip(), maxOutputTokens: 100);

        $answer = PresetProof::gateway(LightOn::preset(), $transport, new BearerKey('key-of-the-test'))->complete($request);
        $body = ChatCompletions::sent($transport);

        expect($answer->structured?->isUsable())->toBeTrue()
            ->and($body['max_tokens'] ?? null)->toBe(100)
            ->and($body['messages'][0]['role'] ?? null)->toBe('system')
            ->and(array_keys($body))->toBe(['model', 'messages', 'max_tokens']);
    });

    it('streams without asking for the usage of the stream', function (): void {
        $transport = (new FakeTransport())->willStream(200, ['Content-Type' => 'text/event-stream'], ...(array) lightOnFixtures()->stream(ContractFixture::PlainAnswer));

        $events = Talk::events(PresetProof::gateway(LightOn::preset(), $transport, new BearerKey('key-of-the-test'))->stream(lightOnRequest()));
        $body = ChatCompletions::sent($transport);

        expect(Talk::finishedIn($events)->answer->text)->toBe('Hello.')
            ->and($body['stream'] ?? null)->toBeTrue()
            ->and(array_key_exists('stream_options', $body))->toBeFalse();
    });
});

describe('the model list', function (): void {
    it('is read from /instance/models, a bare list, with technical_name as the id and not the uuid', function (?string $given, string $baseUrl): void {
        $transport = (new FakeTransport())->willReturn(new HttpResponse(200, ['Content-Type' => 'application/json'], ChatCompletions::json([
            ['id' => '00000000-0000-4000-8000-000000000001', 'name' => 'Example Model', 'technical_name' => 'example-model', 'model_type' => 'Large Language Model', 'enabled' => true, 'health' => 'healthy'],
            ['id' => '00000000-0000-4000-8000-000000000002', 'name' => 'Example Off', 'technical_name' => 'example-off', 'model_type' => 'Large Language Model', 'enabled' => false],
            ['id' => '00000000-0000-4000-8000-000000000003', 'name' => 'Without a technical name', 'enabled' => true],
        ])));

        $models = PresetProof::gateway(LightOn::preset(), $transport, new BearerKey('key-of-the-test'), baseUrl: $given)->models(10.0);

        expect($transport->requests()[0]->method)->toBe('GET')
            ->and($transport->requests()[0]->url)->toBe($baseUrl . '/instance/models')
            ->and($models)->toEqual([new ModelInfo('example-model', 'Example Model')]);
    })->with(lightOnAddresses());
});

describe('the host', function (): void {
    it('never sends to the provider\'s other API host, also after a 401 and after a redirect to it', function (?string $given, string $baseUrl): void {
        // `api.lighton.ai` is the server of the deprecated v2 pages and of the Console API, another product.
        $other = 'https://api.lighton.ai/api/v2';
        $plain = PresetProof::fixture(lightOnFixtures(), ContractFixture::PlainAnswer);
        $transport = (new FakeTransport())
            ->willReturn(lightOnFixtures()->failed(401, 'unauthorized'))
            ->willReturn($plain)
            ->willReturn(new HttpResponse(307, ['Location' => $other . '/chat/completions'], ''))
            ->willReturn(new HttpResponse(301, ['Location' => $other . '/chat/completions'], ''))
            ->willReturn($plain);
        $gateway = PresetProof::gateway(LightOn::preset(), $transport, new BearerKey('key-of-the-test'), retry: new RetryPolicy([1.0, 1.0], 5.0), baseUrl: $given);

        expect(PresetProof::outcomes($gateway, lightOnRequest(), 4))->toBe(['credentials_rejected', 'answer', 'unavailable', 'unavailable'])
            ->and($transport->remaining())->toBe(1)
            ->and(PresetProof::urls($transport))->toBe(array_fill(0, 4, $baseUrl . '/chat/completions'));
    })->with(lightOnAddresses());
});

describe('the key', function (): void {
    it('is in no output of the entry, of a gateway built from it, of its answer or of its failure', function (): void {
        $observer = new RecordingObserver();
        $transport = (new FakeTransport())
            ->willReturn(PresetProof::fixture(lightOnFixtures(), ContractFixture::PlainAnswer))
            ->willReturn(new HttpResponse(401, ['X-Echo' => LEAK_MARKER], lightOnFixtures()->failed(401, LEAK_MARKER)->body));
        $gateway = PresetProof::gateway(LightOn::preset(), $transport, new BearerKey(LEAK_MARKER), observer: $observer);

        $answer = $gateway->complete(lightOnRequest());
        $failure = null;
        try {
            $gateway->complete(lightOnRequest());
        } catch (GatewayException $thrown) {
            $failure = $thrown;
        }

        expect($failure)->not->toBeNull();
        expectNoMarker([
            'var_export of the entry' => var_export(LightOn::preset(), true),
            'json_encode of the entry' => (string) json_encode(LightOn::preset()),
            ...valueForms($gateway),
            ...valueForms($answer),
            ...exceptionForms($failure ?? new RuntimeException()),
            ...array_merge(...array_map(fn($report): array => valueForms($report->request), $observer->started)),
        ]);
    });
});
