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
use OrganiseYou\LlmGateway\Contract\Stream\StreamFinished;
use OrganiseYou\LlmGateway\Contract\Stream\TextDelta;
use OrganiseYou\LlmGateway\Contract\Stream\UsageReported;
use OrganiseYou\LlmGateway\Contract\Support;
use OrganiseYou\LlmGateway\Contract\ToolChoice;
use OrganiseYou\LlmGateway\GatewayConfig;
use OrganiseYou\LlmGateway\GatewayFactory;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Testing\ContractFixture;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Presets\Stackit;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletions;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletionsFixtures;
use OrganiseYou\LlmGateway\Tests\Support\FixedTokenSupplier;
use OrganiseYou\LlmGateway\Tests\Support\PresetProof;
use OrganiseYou\LlmGateway\Tests\Support\RecordingObserver;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

// The entry `stackit` (docs/design/adapters.md, section 9, row 16), defined under tests/Presets (decision G140).
// Every value is checked against the design and docs/providers/stackit.md; the answers are the adapter's own fixtures
// of the default set: the provider shows no answer shape of its own and says it follows the OpenAI format.

const STACKIT_MODEL = 'openai/gpt-oss-120b';

const STACKIT_BASE_URL = 'https://api.openai-compat.model-serving.eu01.onstackit.cloud/v1';

function stackitRequest(Message ...$messages): Request
{
    return new Request(STACKIT_MODEL, $messages === [] ? [Message::user('Say hello.')] : array_values($messages), 30.0);
}

function stackitFixtures(): ChatCompletionsFixtures
{
    return new ChatCompletionsFixtures(ChatCompletionsFixtures::PLAIN);
}

/**
 * The provider file with its white space as single spaces and without its code marks (decision G143 (3)).
 */
function stackitFile(): string
{
    return (string) preg_replace('/\s+/', ' ', str_replace('`', '', PresetProof::providerFile('stackit')));
}

describe('what the entry says', function (): void {
    it('names its adapter, its fixed address, the bearer key, no fields, and no option not to store', function (): void {
        $preset = Stackit::preset();

        expect($preset->id)->toBe('stackit')
            ->and($preset->label)->toBe('STACKIT')
            ->and($preset->adapter)->toBe(ChatCompletionsAdapter::class)
            ->and($preset->baseUrlRule)->toBe(BaseUrlRule::Fixed)
            ->and($preset->defaultBaseUrl)->toBe(STACKIT_BASE_URL)
            ->and($preset->credentialKinds)->toBe([CredentialKind::BearerKey])
            ->and($preset->keyHeader)->toBeNull()
            ->and($preset->fields)->toBe([])
            ->and($preset->sendsNoStoreOption)->toBeFalse()
            ->and($preset->modelOverrides)->toBe([])
            // Row 16: only what differs from the defaults of the adapter.
            ->and($preset->adapterOptions)->toBe([
                'named_tool_choice' => 'unsupported',
                'parallel_tool_calls' => 'none',
                'structured_output' => 'emulated',
                'streaming' => 'emulated',
                'stream_usage' => 'unasked',
            ]);
    });

    it('has the base URL the provider file reads', function (): void {
        expect(PresetProof::providerFile('stackit'))->toContain('Base URL and the chat path: `' . STACKIT_BASE_URL . '`');
    });

    it('has a description, a data location and a storage note, with links on the provider\'s documented domain', function (): void {
        $preset = Stackit::preset();
        foreach ([$preset->description, $preset->dataLocation, $preset->storageNote] as $text) {
            expect(trim($text))->not->toBe('');
        }
        foreach ([$preset->dataLocationSource, $preset->storageNoteSource] as $link) {
            expect($link)->toBeString()
                ->and(parse_url((string) $link, PHP_URL_SCHEME))->toBe('https')
                ->and(PresetProof::host((string) $link))->toBe('docs.stackit.cloud')
                // The link is one the provider file records.
                ->and(PresetProof::providerFile('stackit'))->toContain((string) $link);
        }
    });

    // The texts are data a customer reads: a change to one of them must be deliberate, so each is pinned whole.
    it('says exactly this, with exactly these links', function (): void {
        $preset = Stackit::preset();

        expect($preset->description)->toBe('STACKIT AI Model Serving: open-weight models that STACKIT runs and shares among its customers, at one address in region eu01; you need an AI Model Serving auth token, made in the STACKIT portal in your project under "AI Model Serving" with "Create token", which is shown once and expires only if you gave it a lifetime, and a model id as STACKIT lists it, for example openai/gpt-oss-120b.')
            ->and($preset->dataLocation)->toBe('Region eu01, whose code the address holds; the platform\'s region page says "STACKIT hosts all regions exclusively in Germany (eu01) and Austria (eu02).", which places eu01 in Germany; no page of AI Model Serving itself names the country.')
            ->and($preset->dataLocationSource)->toBe('https://docs.stackit.cloud/platform/regions/')
            ->and($preset->storageNote)->toBe('No request option, because nothing is stored: "We do not store any customer data from the requests." and "We do not train any models using your data."; how long operational logs or usage counts are kept is not stated.')
            ->and($preset->storageNoteSource)->toBe('https://docs.stackit.cloud/products/data-and-ai/ai-model-serving/faq/');
    });

    it('quotes the provider file word for word', function (string $text, string $quote): void {
        expect(stackitFile())->toContain($quote)
            ->and($text)->toContain('"' . $quote . '"');
    })->with([
        'data location' => [Stackit::preset()->dataLocation, 'STACKIT hosts all regions exclusively in Germany (eu01) and Austria (eu02).'],
        'storage' => [Stackit::preset()->storageNote, 'We do not store any customer data from the requests.'],
        'training' => [Stackit::preset()->storageNote, 'We do not train any models using your data.'],
        'the portal' => [Stackit::preset()->description, 'AI Model Serving'],
        'the button' => [Stackit::preset()->description, 'Create token'],
    ]);

    it('says in its own words what the provider file says', function (string $text, string $words, string $inFile): void {
        expect($text)->toContain($words)
            ->and(stackitFile())->toContain($inFile);
    })->with([
        'the service names no country' => [Stackit::preset()->dataLocation, 'no page of AI Model Serving itself names the country', 'No page of AI Model Serving itself names the country'],
        'logs' => [Stackit::preset()->storageNote, 'how long operational logs or usage counts are kept is not stated', 'How long operational logs or usage counts are kept is not stated.'],
        'shared models' => [Stackit::preset()->description, 'shares among its customers', 'the models are shared by all customers'],
        'shown once' => [Stackit::preset()->description, 'which is shown once', 'The token is shown once'],
        'lifetime' => [Stackit::preset()->description, 'expires only if you gave it a lifetime', 'Does it expire: **only if a lifetime was set.**'],
        'a model id' => [Stackit::preset()->description, 'openai/gpt-oss-120b', '| openai/gpt-oss-120b | supported |'],
    ]);

    it('carries no condensed-reading mark: the provider file read the pages themselves', function (): void {
        expect(PresetProof::providerFile('stackit'))->not->toContain('extracted text')
            ->and(PresetProof::providerFile('stackit'))->not->toContain('condense')
            ->and(Stackit::preset()->dataLocation . Stackit::preset()->storageNote)->not->toContain('condensed reading');
    });

    it('names no header that carries a credential at the provider, and none with an underscore', function (): void {
        foreach (Stackit::preset()->fields as $field) {
            expect(strtolower((string) $field->header))->not->toBe('authorization')
                ->and((string) $field->header)->not->toContain('_');
        }
        expect(Stackit::preset()->keyHeader)->toBeNull();
    });
});

describe('a gateway built from the entry', function (): void {
    it('reports the capabilities of section 6.2, field by field', function (): void {
        $capabilities = PresetProof::gateway(Stackit::preset(), new FakeTransport(), new BearerKey('key-of-the-test'))->capabilities(STACKIT_MODEL);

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

    it('sends to its own address with the bearer key, and gets an answer', function (): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(stackitFixtures(), ContractFixture::PlainAnswer));

        $answer = PresetProof::gateway(Stackit::preset(), $transport, new BearerKey('key-of-the-test'))->complete(stackitRequest());
        $sent = $transport->requests()[0];

        expect($answer->text)->toBe('Hello.')
            ->and($sent->method)->toBe('POST')
            ->and($sent->url)->toBe(STACKIT_BASE_URL . '/chat/completions')
            ->and($sent->allHeaders()['Authorization'] ?? null)->toBe('Bearer key-of-the-test')
            ->and(array_keys($sent->secretHeaders))->toBe(['Authorization']);
        // No header with an underscore in its name: the service drops them.
        foreach (array_keys($sent->allHeaders()) as $name) {
            expect($name)->not->toContain('_');
        }
    });

    it('sends the documented fields: max_completion_tokens and temperature, no store, no tools when there are none', function (): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(stackitFixtures(), ContractFixture::PlainAnswer));
        $request = new Request(STACKIT_MODEL, [Message::system('You are a helpful assistant.'), Message::user('Say hello.')], 30.0, maxOutputTokens: 250, temperature: 0.1);

        PresetProof::gateway(Stackit::preset(), $transport, new BearerKey('key-of-the-test'))->complete($request);
        $body = json_decode($transport->requests()[0]->body, true);

        expect($body['max_completion_tokens'] ?? null)->toBe(250)
            ->and($body['temperature'] ?? null)->toBe(0.1)
            ->and($body['messages'][0])->toBe(['role' => 'system', 'content' => 'You are a helpful assistant.'])
            ->and(array_keys($body))->toBe(['model', 'messages', 'max_completion_tokens', 'temperature']);
    });

    it('sends tools without tool_choice when the caller leaves the choice to the model, and refuses a forced tool before sending', function (): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(stackitFixtures(), ContractFixture::ToolCall));
        $gateway = PresetProof::gateway(Stackit::preset(), $transport, new BearerKey('key-of-the-test'));

        $answer = $gateway->complete(new Request(STACKIT_MODEL, [Message::user('Where to?')], 30.0, [ChatCompletions::lookup()]));
        $forced = Talk::errorOf(fn() => $gateway->complete(new Request(STACKIT_MODEL, [Message::user('Where to?')], 30.0, [ChatCompletions::lookup()], ToolChoice::tool('lookup'))));
        $body = json_decode($transport->requests()[0]->body, true);

        expect($answer->toolCalls[0]->name)->toBe('lookup')
            ->and(array_key_exists('tool_choice', $body))->toBeFalse()
            ->and($body['tools'][0]['function']['name'])->toBe('lookup')
            ->and($forced->reason)->toBe(ErrorReason::NotSupported)
            ->and(count($transport->requests()))->toBe(1);
    });

    it('asks a structured answer in the system text, without response_format', function (): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(stackitFixtures(), ContractFixture::StructuredValid));
        $request = new Request(STACKIT_MODEL, [Message::user('Plan a trip.')], 30.0, responseFormat: ChatCompletions::trip());

        PresetProof::gateway(Stackit::preset(), $transport, new BearerKey('key-of-the-test'))->complete($request);
        $body = json_decode($transport->requests()[0]->body, true);

        expect(array_key_exists('response_format', $body))->toBeFalse()
            ->and($body['messages'][0]['role'])->toBe('system');
    });

    it('streams by one plain request, without stream and without stream_options', function (): void {
        $transport = (new FakeTransport())->willReturn(PresetProof::fixture(stackitFixtures(), ContractFixture::PlainAnswer));

        $events = Talk::events(PresetProof::gateway(Stackit::preset(), $transport, new BearerKey('key-of-the-test'))->stream(stackitRequest()));
        $body = json_decode($transport->requests()[0]->body, true);

        expect(array_map(fn(object $event): string => $event::class, $events))->toBe([TextDelta::class, UsageReported::class, StreamFinished::class])
            ->and(Talk::finishedIn($events)->answer->text)->toBe('Hello.')
            ->and(array_key_exists('stream', $body))->toBeFalse()
            ->and(array_key_exists('stream_options', $body))->toBeFalse();
    });

    it('lists its models at its own address', function (): void {
        $transport = (new FakeTransport())->willReturn(new HttpResponse(200, [], '{"object":"list","data":[{"id":"example-publisher/example-model-1","object":"model"}]}'));

        $models = PresetProof::gateway(Stackit::preset(), $transport, new BearerKey('key-of-the-test'))->models(10.0);

        expect($models[0]->id)->toBe('example-publisher/example-model-1')
            ->and($transport->requests()[0]->url)->toBe(STACKIT_BASE_URL . '/models');
    });

    it('fails a wrong model as rejected, and a rate limit as rate_limited', function (int $status, ErrorReason $reason): void {
        $transport = (new FakeTransport())->willReturn(new HttpResponse($status, [], ''));

        expect(Talk::errorOf(fn() => PresetProof::gateway(Stackit::preset(), $transport, new BearerKey('key-of-the-test'))->complete(stackitRequest()))->reason)->toBe($reason);
    })->with([
        '404, a wrong model' => [404, ErrorReason::Rejected],
        '429' => [429, ErrorReason::RateLimited],
    ]);

    it('takes no other credentials, and no base URL of the customer', function (): void {
        foreach ([new HeaderKey('key-of-the-test'), new NoCredentials(), new BearerToken(new FixedTokenSupplier('token-of-the-test'))] as $credentials) {
            expect(fn() => PresetProof::gateway(Stackit::preset(), new FakeTransport(), $credentials))
                ->toThrow(GatewayException::class);
        }

        // A made-up host, a guessed address of the other region, its own address, and the management API's host.
        foreach (['https://elsewhere.example.test/v1', 'https://api.openai-compat.model-serving.eu02.onstackit.cloud/v1', STACKIT_BASE_URL, 'https://model-serving.api.stackit.cloud/v1'] as $baseUrl) {
            try {
                GatewayFactory::resolveBaseUrl(Stackit::preset(), new GatewayConfig(RetryPolicy::none(), $baseUrl));
                $reason = null;
            } catch (GatewayException $refusal) {
                $reason = $refusal->reason;
            }
            expect($reason)->toBe(ErrorReason::NotConfigured, $baseUrl);
        }
    });
});

describe('the host of the entry', function (): void {
    it('never sends to another host, also after a 401 and after a redirect', function (): void {
        $elsewhere = 'https://api.openai-compat.model-serving.eu02.onstackit.cloud/v1/chat/completions';
        $plain = PresetProof::fixture(stackitFixtures(), ContractFixture::PlainAnswer);
        $transport = (new FakeTransport())
            ->willReturn(new HttpResponse(401, [], ''))
            ->willReturn($plain)
            ->willReturn(new HttpResponse(307, ['Location' => $elsewhere], ''))
            ->willReturn(new HttpResponse(301, ['Location' => $elsewhere], ''))
            ->willReturn($plain);
        $gateway = PresetProof::gateway(Stackit::preset(), $transport, new BearerKey('key-of-the-test'), retry: new RetryPolicy([1.0, 1.0], 5.0));

        expect(PresetProof::outcomes($gateway, stackitRequest(), 4))->toBe(['credentials_rejected', 'answer', 'unavailable', 'unavailable'])
            ->and($transport->remaining())->toBe(1)
            ->and(PresetProof::urls($transport))->toBe(array_fill(0, 4, STACKIT_BASE_URL . '/chat/completions'));
    });
});

describe('the key', function (): void {
    it('is in no output of the entry, of a gateway built from it, of its answer or of its failure', function (): void {
        $preset = Stackit::preset();
        $observer = new RecordingObserver();
        $transport = (new FakeTransport())
            ->willReturn(PresetProof::fixture(stackitFixtures(), ContractFixture::PlainAnswer))
            ->willReturn(new HttpResponse(401, ['X-Echo' => LEAK_MARKER], '{"error":"' . LEAK_MARKER . '","message":"Unauthorized"}'));
        $gateway = PresetProof::gateway($preset, $transport, new BearerKey(LEAK_MARKER), observer: $observer);

        $answer = $gateway->complete(stackitRequest());
        $failure = null;
        try {
            $gateway->complete(stackitRequest());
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
