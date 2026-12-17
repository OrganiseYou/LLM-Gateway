<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Adapter\Cohere\ChatV2Adapter;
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
use OrganiseYou\LlmGateway\Testing\ContractFixture;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Presets\Cohere;
use OrganiseYou\LlmGateway\Tests\Support\ChatV2;
use OrganiseYou\LlmGateway\Tests\Support\ChatV2Fixtures;
use OrganiseYou\LlmGateway\Tests\Support\FixedTokenSupplier;
use OrganiseYou\LlmGateway\Tests\Support\PresetProof;
use OrganiseYou\LlmGateway\Tests\Support\RecordingObserver;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

// The entry `cohere` (docs/design/adapters.md, section 9, row 8), defined under tests/Presets (decision G140).
// Every value is checked against the design and docs/providers/cohere.md; the answers are the adapter's own fixtures
// under tests/fixtures/cohere, which were written for the defaults of the format that the entry keeps.

const COHERE_MODEL = 'example-chat-1';

const COHERE_OWN = 'https://api.cohere.com';

/** The endpoint URL of a Model Vault, which the customer gives: it takes the same key and the same paths. */
const COHERE_VAULT = 'https://vault.customer.example.test';

function cohereRequest(): Request
{
    return new Request(COHERE_MODEL, [Message::user('Say hello.')], 30.0);
}

function cohereFixture(ContractFixture $case): HttpResponse
{
    return PresetProof::fixture(new ChatV2Fixtures(), $case);
}

/**
 * @return array<string, array{string|null, string}> the base URL the customer gives, and the address used
 */
function cohereAddresses(): array
{
    return ['Cohere\'s own' => [null, COHERE_OWN], 'a Model Vault of the customer' => [COHERE_VAULT, COHERE_VAULT]];
}

describe('what the entry says', function (): void {
    it('names its adapter, its address that the customer may replace, the bearer key, no fields, no option not to store and no options', function (): void {
        $preset = Cohere::preset();

        expect($preset->id)->toBe('cohere')
            ->and($preset->label)->toBe('Cohere')
            ->and($preset->adapter)->toBe(ChatV2Adapter::class)
            // M: a Model Vault is called at its own address with the same key and paths (section 9, note 2).
            ->and($preset->baseUrlRule)->toBe(BaseUrlRule::CustomerMay)
            ->and($preset->defaultBaseUrl)->toBe('https://api.cohere.com')
            ->and($preset->credentialKinds)->toBe([CredentialKind::BearerKey])
            ->and($preset->keyHeader)->toBeNull()
            ->and($preset->fields)->toBe([])
            ->and($preset->sendsNoStoreOption)->toBeFalse()
            ->and($preset->modelOverrides)->toBe([])
            // Row 8: no option; the schema key stays the adapter's default, which is not confirmed (4.3).
            ->and($preset->adapterOptions)->toBe([]);
    });

    it('has the host of the provider\'s API reference, not the host of its compatibility guide', function (): void {
        expect(PresetProof::providerFile('cohere'))->toContain('`POST https://api.cohere.com/v2/chat`')
            ->and(PresetProof::host((string) Cohere::preset()->defaultBaseUrl))->toBe('api.cohere.com');
    });

    it('has a description, a data location and a storage note, with links the provider file records', function (): void {
        $preset = Cohere::preset();

        foreach ([$preset->description, $preset->dataLocation, $preset->storageNote] as $text) {
            expect(trim($text))->not->toBe('');
        }
        foreach ([$preset->dataLocationSource, $preset->storageNoteSource] as $link) {
            expect($link)->toBeString()
                ->and(parse_url((string) $link, PHP_URL_SCHEME))->toBe('https')
                ->and(PresetProof::host((string) $link))->toBeIn(['cohere.com', 'trustcenter.cohere.com', 'docs.cohere.com'])
                ->and(PresetProof::providerFile('cohere'))->toContain((string) $link);
        }
    });

    // The texts are data a customer reads: a change to one of them must be deliberate, so each is pinned whole.
    it('says exactly this, with exactly these links', function (): void {
        $preset = Cohere::preset();

        expect($preset->description)->toBe('Cohere\'s own Chat API at api.cohere.com, or at the endpoint URL of your Model Vault for a Cohere model in it, with the same key and paths: you need an API key from the dashboard (dashboard.cohere.com/api-keys), either a free trial key, which is limited, or a paid production key, which an organisation admin makes.')
            ->and($preset->dataLocation)->toBe('Not stated in Cohere\'s documentation for the shared API; its Trust Center\'s sub-processor list names Google Cloud as "Infrastructure Service Provider" with processing location "USA"; an EU option exists only through a Model Vault, where by Cohere\'s Model Vault pages you pick the United States, the European Union or Canada and "every model in the vault runs in that region".')
            ->and($preset->dataLocationSource)->toBe('https://trustcenter.cohere.com/subprocessors')
            ->and($preset->storageNote)->toBe('No request option against storing: on the shared API, logged prompts and answers are deleted "after 30 days", with exceptions for legal duties, contracts and flagged misuse; zero data retention is only for enterprise customers who make extra commitments, on request to Cohere\'s support, after which Cohere "does not log any customer prompts or generations"; by Cohere\'s Model Vault pages, in a vault zero data retention "is on by default"; and a training opt-out is a toggle under Settings, Data Controls in the dashboard, whose default the page does not state.')
            ->and($preset->storageNoteSource)->toBe('https://cohere.com/enterprise-data-commitments');
    });

    it('quotes the provider file word for word', function (string $field, string $quote): void {
        $file = (string) preg_replace('/\s+/', ' ', str_replace('`', '', PresetProof::providerFile('cohere')));
        $preset = Cohere::preset();

        expect($file)->toContain($quote)
            ->and($field === 'dataLocation' ? $preset->dataLocation : $preset->storageNote)->toContain($quote);
    })->with([
        'the sub-processor' => ['dataLocation', 'Infrastructure Service Provider'],
        'its location' => ['dataLocation', '"USA"'],
        'the vault region' => ['dataLocation', 'every model in the vault runs in that region'],
        'the deletion' => ['storageNote', 'after 30 days'],
        'zero data retention' => ['storageNote', 'does not log any customer prompts or generations'],
        'the vault' => ['storageNote', 'is on by default'],
        'the opt-out' => ['storageNote', 'Settings, Data Controls'],
    ]);

    it('says in its description what the provider file says of the key and the vault', function (string $phrase, string $inFile): void {
        $file = (string) preg_replace('/\s+/', ' ', str_replace('`', '', PresetProof::providerFile('cohere')));

        expect(Cohere::preset()->description)->toContain($phrase)
            ->and($file)->toContain($inFile);
    })->with([
        'the dashboard' => ['dashboard.cohere.com/api-keys', 'dashboard.cohere.com/api-keys'],
        'the production key' => ['organisation admin', 'must be made by an organisation admin'],
        'the vault' => ['Model Vault', 'Cohere models accept /v2/*'],
    ]);

    it('names no header that carries a credential at the provider', function (): void {
        expect(Cohere::preset()->fields)->toBe([])
            ->and(Cohere::preset()->keyHeader)->toBeNull();
    });
});

describe('a gateway built from the entry', function (): void {
    it('reports the capabilities of section 6.2, field by field', function (): void {
        $capabilities = PresetProof::gateway(Cohere::preset(), new FakeTransport(), new BearerKey('key-of-the-test'))->capabilities(COHERE_MODEL);

        expect(PresetProof::fields($capabilities))->toBe([
            'toolCalling' => Support::Native,
            'forcedToolCall' => Support::Emulated,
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

    it('sends to its own address or to the customer\'s Model Vault, with the bearer key, and gets an answer', function (?string $given, string $baseUrl): void {
        $transport = (new FakeTransport())->willReturn(cohereFixture(ContractFixture::PlainAnswer));

        $answer = PresetProof::gateway(Cohere::preset(), $transport, new BearerKey('key-of-the-test'), baseUrl: $given)->complete(cohereRequest());
        $sent = $transport->requests()[0];

        expect($answer->text)->toBe('Hello.')
            ->and($sent->method)->toBe('POST')
            ->and($sent->url)->toBe($baseUrl . '/v2/chat')
            ->and($sent->allHeaders()['Authorization'] ?? null)->toBe('Bearer key-of-the-test')
            ->and(array_keys($sent->secretHeaders))->toBe(['Authorization'])
            ->and(array_key_exists('x-client-name', array_change_key_case($sent->headers)))->toBeFalse();
    })->with(cohereAddresses());

    it('streams at the same address, and says so in the body', function (): void {
        $transport = (new FakeTransport())->willStream(200, ['Content-Type' => 'text/event-stream'], ...(array) (new ChatV2Fixtures())->stream(ContractFixture::PlainAnswer));

        $events = Talk::events(PresetProof::gateway(Cohere::preset(), $transport, new BearerKey('key-of-the-test'))->stream(cohereRequest()));

        expect(Talk::finishedIn($events)->answer->text)->toBe('Hello.')
            ->and($transport->requests()[0]->url)->toBe(COHERE_OWN . '/v2/chat')
            ->and(ChatV2::sent($transport)['stream'] ?? null)->toBeTrue();
    });

    it('forces one named tool by sending only that tool, as the provider file documents', function (): void {
        $transport = (new FakeTransport())->willReturn(cohereFixture(ContractFixture::ToolCall));
        $request = new Request(COHERE_MODEL, [Message::user('Where to?')], 30.0, [ChatV2::lookup(), ChatV2::lookup('other')], ToolChoice::tool('lookup'));

        PresetProof::gateway(Cohere::preset(), $transport, new BearerKey('key-of-the-test'))->complete($request);
        $body = ChatV2::sent($transport);

        expect($body['tool_choice'] ?? null)->toBe('REQUIRED')
            ->and(array_map(fn(array $tool): string => $tool['function']['name'], $body['tools'] ?? []))->toBe(['lookup']);
    });

    it('sends tools beside a response format as tools, with the schema in the system text', function (): void {
        $transport = (new FakeTransport())->willReturn(cohereFixture(ContractFixture::StructuredValid));
        $request = new Request(COHERE_MODEL, [Message::user('Plan a trip.')], 30.0, [ChatV2::lookup()], responseFormat: ChatV2::trip());

        PresetProof::gateway(Cohere::preset(), $transport, new BearerKey('key-of-the-test'))->complete($request);
        $body = ChatV2::sent($transport);

        expect(array_key_exists('response_format', $body))->toBeFalse()
            ->and($body['messages'][0]['role'] ?? null)->toBe('system')
            ->and(count($body['tools'] ?? []))->toBe(1);
    });

    it('lists its models at /v1/models under its address', function (?string $given, string $baseUrl): void {
        $transport = (new FakeTransport())->willReturn(new HttpResponse(200, ['Content-Type' => 'application/json'], ChatV2::json([
            'models' => [['name' => COHERE_MODEL, 'endpoints' => ['chat'], 'context_length' => 128000, 'is_deprecated' => false]],
        ])));

        $models = PresetProof::gateway(Cohere::preset(), $transport, new BearerKey('key-of-the-test'), baseUrl: $given)->models(10.0);

        expect($models[0]->id)->toBe(COHERE_MODEL)
            ->and($models[0]->contextLength)->toBe(128000)
            ->and($transport->requests()[0]->method)->toBe('GET')
            ->and($transport->requests()[0]->url)->toBe($baseUrl . '/v1/models?endpoint=chat&page_size=1000');
    })->with(cohereAddresses());

    it('takes no other kind of credentials', function (): void {
        foreach ([new HeaderKey('key-of-the-test'), new BearerToken(new FixedTokenSupplier('token-of-the-test')), new NoCredentials()] as $credentials) {
            expect(PresetProof::refusal(Cohere::preset(), $credentials))->toBe(ErrorReason::NotConfigured);
        }
    });

    it('takes a base URL of the customer, and is never refused for want of one', function (): void {
        expect(GatewayFactory::resolveBaseUrl(Cohere::preset(), new GatewayConfig(RetryPolicy::none())))->toBe(COHERE_OWN)
            ->and(GatewayFactory::resolveBaseUrl(Cohere::preset(), new GatewayConfig(RetryPolicy::none(), COHERE_VAULT)))->toBe(COHERE_VAULT)
            ->and(PresetProof::refusal(Cohere::preset(), new BearerKey('key-of-the-test')))->toBeNull();
    });
});

describe('the host', function (): void {
    it('never sends to the provider\'s other host, also after a 401 and after a redirect to it', function (?string $given, string $baseUrl): void {
        // `api.cohere.ai` is the host of the provider's compatibility guide; that it equals `api.cohere.com` is not
        // confirmed.
        $other = 'https://api.cohere.ai';
        $plain = cohereFixture(ContractFixture::PlainAnswer);
        $transport = (new FakeTransport())
            ->willReturn(ChatV2::failed(401, 'invalid api token'))
            ->willReturn($plain)
            ->willReturn(new HttpResponse(307, ['Location' => $other . '/v2/chat'], ''))
            ->willReturn(new HttpResponse(301, ['Location' => $other . '/v2/chat'], ''))
            ->willReturn($plain);
        $gateway = PresetProof::gateway(Cohere::preset(), $transport, new BearerKey('key-of-the-test'), retry: new RetryPolicy([1.0, 1.0], 5.0), baseUrl: $given);

        expect(PresetProof::outcomes($gateway, cohereRequest(), 4))->toBe(['credentials_rejected', 'answer', 'unavailable', 'unavailable'])
            ->and($transport->remaining())->toBe(1)
            ->and(PresetProof::urls($transport))->toBe(array_fill(0, 4, $baseUrl . '/v2/chat'));
    })->with(cohereAddresses());
});

describe('the key', function (): void {
    it('is in no output of the entry, of a gateway built from it, of its answer or of its failure', function (): void {
        $observer = new RecordingObserver();
        $transport = (new FakeTransport())
            ->willReturn(cohereFixture(ContractFixture::PlainAnswer))
            ->willReturn(new HttpResponse(401, ['X-Echo' => LEAK_MARKER], ChatV2::errorBody('invalid api token ' . LEAK_MARKER)));
        $gateway = PresetProof::gateway(Cohere::preset(), $transport, new BearerKey(LEAK_MARKER), observer: $observer);

        $answer = $gateway->complete(cohereRequest());
        $failure = null;
        try {
            $gateway->complete(cohereRequest());
        } catch (GatewayException $thrown) {
            $failure = $thrown;
        }

        expect($failure)->not->toBeNull()
            ->and($observer->finished)->not->toBe([]);
        expectNoMarker([
            'var_export of the entry' => var_export(Cohere::preset(), true),
            'json_encode of the entry' => (string) json_encode(Cohere::preset()),
            ...valueForms($gateway),
            ...valueForms($answer),
            ...exceptionForms($failure ?? new RuntimeException()),
            ...array_merge(...array_map(fn($report): array => valueForms($report->request), $observer->started)),
            // The request of every finished attempt too; its response is the provider's own bytes, which echo the key here.
            ...array_merge([], ...array_map(fn($report): array => valueForms($report->request), $observer->finished)),
        ]);
    });
});
