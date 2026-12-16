<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerToken;
use OrganiseYou\LlmGateway\Contract\Credentials\Credentials;
use OrganiseYou\LlmGateway\Contract\Credentials\HeaderKey;
use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\Gateway;
use OrganiseYou\LlmGateway\Contract\ModelInfo;
use OrganiseYou\LlmGateway\Contract\Support;
use OrganiseYou\LlmGateway\Preset\Preset;
use OrganiseYou\LlmGateway\Testing\ContractTestCase;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Presets\AlephAlpha;
use OrganiseYou\LlmGateway\Tests\Presets\Claude;
use OrganiseYou\LlmGateway\Tests\Presets\Cohere;
use OrganiseYou\LlmGateway\Tests\Presets\Gemini;
use OrganiseYou\LlmGateway\Tests\Presets\Grok;
use OrganiseYou\LlmGateway\Tests\Presets\Kimi;
use OrganiseYou\LlmGateway\Tests\Presets\KimiCn;
use OrganiseYou\LlmGateway\Tests\Presets\LightOn;
use OrganiseYou\LlmGateway\Tests\Presets\LmStudio;
use OrganiseYou\LlmGateway\Tests\Presets\Mistral;
use OrganiseYou\LlmGateway\Tests\Presets\MistralEu;
use OrganiseYou\LlmGateway\Tests\Presets\OpenAi;
use OrganiseYou\LlmGateway\Tests\Presets\OpenAiCompatible;
use OrganiseYou\LlmGateway\Tests\Presets\OpenAiEu;
use OrganiseYou\LlmGateway\Tests\Presets\Pleias;
use OrganiseYou\LlmGateway\Tests\Presets\SiloAi;
use OrganiseYou\LlmGateway\Tests\Presets\Stackit;
use OrganiseYou\LlmGateway\Tests\Presets\VertexAi;
use OrganiseYou\LlmGateway\Tests\Presets\VertexAiEu;
use OrganiseYou\LlmGateway\Tests\Support\FixedTokenSupplier;
use OrganiseYou\LlmGateway\Tests\Support\ModelListFixtures;
use OrganiseYou\LlmGateway\Tests\Support\PresetProof;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

// LG-24: the model list of every entry defined under tests/Presets, as the table of docs/design/adapters.md,
// section 10, says: one request at the entry's own path under its own base URL (or under the base URL the customer
// gives), the id and the extra fields the row names, every unknown member of a card ignored, a card that says it
// does not serve chat left out, never a next page, and `not_supported` with nothing sent where the row has no list.
// The answers are the hand-written files of tests/fixtures/model-lists, one per row. `azure-openai` is not defined
// yet (decision G170). A definition added under tests/Presets needs its row here: a case of modelListEntries()
// with its fixture, or a case of "an entry whose row has no list" (`azure-openai`: request "none"); the test "prove
// every entry defined under tests/Presets" fails and names it until then.

const MODEL_LIST_MARKER = ContractTestCase::MARKER_KEY;

/**
 * The credentials of an entry, of a kind it takes, carrying the marker key.
 */
function modelListCredentials(Preset $preset): Credentials
{
    return match ($preset->id) {
        'gemini' => new HeaderKey(MODEL_LIST_MARKER),
        'vertex-ai', 'vertex-ai-eu' => new BearerToken(new FixedTokenSupplier(MODEL_LIST_MARKER)),
        default => new BearerKey(MODEL_LIST_MARKER),
    };
}

/**
 * The gateway of an entry on the fake transport.
 *
 * @param array<string, string> $settings
 */
function modelListGateway(Preset $preset, FakeTransport $transport, ?string $baseUrl, array $settings = []): Gateway
{
    return PresetProof::gateway($preset, $transport, modelListCredentials($preset), $settings, baseUrl: $baseUrl);
}

/**
 * Every entry that lists its models, once per address it can have: the definition, the base URL the customer gives
 * (null for the entry's own), the base URL the gateway then has, the path and query of the list under it, the
 * fixture of its row, the status the server answers with, and the models the row says are read from that fixture.
 *
 * @return array<string, array{Preset, ?string, string, string, string, int, list<ModelInfo>}>
 */
function modelListEntries(): array
{
    $openAi = [new ModelInfo('example-gpt-1'), new ModelInfo('example-gpt-0', deprecated: true)];
    $kimi = [new ModelInfo('example-kimi-k3', null, 1000000), new ModelInfo('example-kimi-k2', null, 262144)];
    $mistral = [
        new ModelInfo('example-large-2512', 'Example Large', 131072, ['example-large-latest']),
        new ModelInfo('example-small-2409', 'Example Small', 32768, [], true),
    ];
    $lightOn = [new ModelInfo('example-model', 'Example Model')];
    $lmStudio = [new ModelInfo('example-publisher/example-model-7b'), new ModelInfo('example-publisher/example-embed-1')];
    $customer = [new ModelInfo('example-org/Example-Instruct-8B')];
    $cohere = [new ModelInfo('example-command-a', null, 256000), new ModelInfo('example-command-old', null, 128000, [], true)];

    return [
        'openai' => [OpenAi::preset(), null, 'https://api.openai.com/v1', '/models', 'openai.json', 200, $openAi],
        'openai-eu' => [OpenAiEu::preset(), null, 'https://eu.api.openai.com/v1', '/models', 'openai.json', 200, $openAi],
        'grok' => [Grok::preset(), null, 'https://api.x.ai/v1', '/models', 'grok.json', 200, [
            new ModelInfo('example-grok-5', null, 2000000, ['example-grok-5-latest', 'example-grok-latest']),
            new ModelInfo('example-grok-4-mini'),
        ]],
        'kimi' => [Kimi::preset(), null, 'https://api.moonshot.ai/v1', '/models', 'kimi.json', 200, $kimi],
        'kimi-cn' => [KimiCn::preset(), null, 'https://api.moonshot.cn/v1', '/models', 'kimi.json', 200, $kimi],
        'mistral' => [Mistral::preset(), null, 'https://api.mistral.ai/v1', '/models', 'mistral.json', 200, $mistral],
        'mistral, the bare list of the page\'s example' => [Mistral::preset(), null, 'https://api.mistral.ai/v1', '/models', 'mistral-bare.json', 200, $mistral],
        'mistral-eu' => [MistralEu::preset(), null, 'https://api.eu.mistral.ai/v1', '/models', 'mistral.json', 200, $mistral],
        'stackit' => [Stackit::preset(), null, 'https://api.openai-compat.model-serving.eu01.onstackit.cloud/v1', '/models', 'stackit.json', 200, [
            new ModelInfo('example-org/Example-Large-70B'),
            new ModelInfo('example-org/example-embed-1'),
        ]],
        'aleph-alpha, with /v1' => [AlephAlpha::preset(), 'https://inference.customer.example.test/v1', 'https://inference.customer.example.test/v1', '/model-settings', 'aleph-alpha.json', 200, [
            new ModelInfo('example-chat-model', 'example-chat-model', 8192),
            // A card without a `chat` member is kept: no field is required (G322 (3)).
            new ModelInfo('example-quiet-model', 'example-quiet-model', 4096),
        ]],
        'aleph-alpha, under a prefix' => [AlephAlpha::preset(), 'https://customer.example.test/pharia/inference', 'https://customer.example.test/pharia/inference', '/model-settings', 'aleph-alpha.json', 200, [
            new ModelInfo('example-chat-model', 'example-chat-model', 8192),
            // A card without a `chat` member is kept: no field is required (G322 (3)).
            new ModelInfo('example-quiet-model', 'example-quiet-model', 4096),
        ]],
        'lighton' => [LightOn::preset(), null, 'https://paradigm.lighton.ai/api/v3', '/instance/models', 'lighton.json', 200, $lightOn],
        'lighton, an instance of the customer' => [LightOn::preset(), 'https://paradigm.customer.example.test/api/v3', 'https://paradigm.customer.example.test/api/v3', '/instance/models', 'lighton.json', 200, $lightOn],
        'lm-studio' => [LmStudio::preset(), null, 'http://localhost:1234/v1', '/models', 'lm-studio.json', 200, $lmStudio],
        'lm-studio, another machine' => [LmStudio::preset(), 'http://workstation.example.test:4321/v1', 'http://workstation.example.test:4321/v1', '/models', 'lm-studio.json', 200, $lmStudio],
        // AMD's AI Workbench answers its list with 203, and its page says to take any 2xx as success (silo-ai.md).
        'silo-ai' => [SiloAi::preset(), 'https://ai.customer.example.test/v1', 'https://ai.customer.example.test/v1', '/models', 'customer-server.json', 203, $customer],
        'pleias' => [Pleias::preset(), 'https://pleias.customer.example.test/serve/v1', 'https://pleias.customer.example.test/serve/v1', '/models', 'customer-server.json', 200, $customer],
        'openai-compatible' => [OpenAiCompatible::preset(), 'https://llm.customer.example.test/v1', 'https://llm.customer.example.test/v1', '/models', 'customer-server.json', 200, $customer],
        'claude' => [Claude::preset(), null, 'https://api.anthropic.com', '/v1/models?limit=1000', 'claude.json', 200, [
            new ModelInfo('example-claude-5', 'Example Claude 5', 1000000),
            new ModelInfo('example-claude-4', 'Example Claude 4', 200000),
        ]],
        'gemini' => [Gemini::preset(), null, 'https://generativelanguage.googleapis.com/v1beta', '/models?pageSize=1000', 'gemini.json', 200, [
            new ModelInfo('example-generate-1', null, 1048576),
            new ModelInfo('example-generate-2'),
        ]],
        'cohere' => [Cohere::preset(), null, 'https://api.cohere.com', '/v1/models?endpoint=chat&page_size=1000', 'cohere.json', 200, $cohere],
        'cohere, a Model Vault of the customer' => [Cohere::preset(), 'https://vault.customer.example.test', 'https://vault.customer.example.test', '/v1/models?endpoint=chat&page_size=1000', 'cohere.json', 200, $cohere],
    ];
}

/**
 * The cards of a decoded list, wherever the shape keeps them.
 *
 * @param array<mixed> $list
 * @return array{array<mixed>, string|null} the cards, and the member that holds them (null for a bare list)
 */
function modelListCards(array $list): array
{
    if (array_is_list($list)) {
        return [$list, null];
    }
    $member = is_array($list['data'] ?? null) ? 'data' : 'models';

    return [is_array($list[$member] ?? null) ? $list[$member] : [], $member];
}

/**
 * The fixture, decoded.
 *
 * @return array<mixed>
 */
function modelListDecoded(string $file): array
{
    $list = json_decode(ModelListFixtures::read($file), true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($list)) {
        throw new RuntimeException('The fixture ' . $file . ' is no list.');
    }

    return $list;
}

describe('an entry that lists its models', function (): void {
    it('asks once, at its own path under its base URL, and reads the id and the fields of its row', function (Preset $preset, ?string $given, string $baseUrl, string $path, string $file, int $status, array $expected): void {
        // A second answer stands ready, as a next page would: it is never asked for.
        $transport = (new FakeTransport())
            ->willReturn(ModelListFixtures::response($file, $status))
            ->willReturn(ModelListFixtures::response($file, $status));
        $gateway = modelListGateway($preset, $transport, $given);

        $models = $gateway->models(10.0);
        $sent = $transport->requests();

        expect($gateway->capabilities('example-model')->modelListing)->toBe(Support::Native)
            ->and($sent)->toHaveCount(1)
            ->and($transport->remaining())->toBe(1)
            ->and($sent[0]->method)->toBe('GET')
            ->and($sent[0]->body)->toBe('')
            ->and($sent[0]->url)->toBe($baseUrl . $path)
            ->and(PresetProof::host($sent[0]->url))->toBe(PresetProof::host($baseUrl))
            ->and($models)->toEqual($expected)
            ->and(holdsMarker(var_export($models, true), MODEL_LIST_MARKER))->toBeFalse()
            ->and(holdsMarker($sent[0]->url, MODEL_LIST_MARKER))->toBeFalse();
    })->with(modelListEntries());

    it('ignores every member of a card it does not know, of any type, also one beside a member it reads', function (Preset $preset, ?string $given, string $baseUrl, string $path, string $file, int $status, array $expected): void {
        $list = modelListDecoded($file);
        [$cards, $member] = modelListCards($list);
        $unknown = [
            'example_object' => ['id' => 'example-not-the-id', 'name' => 'Example Not The Name', 'context_length' => 7],
            'example_list' => [['chat' => false], 'models/example-other', null],
            'example_null' => null,
            'example_number' => -1.5,
            'example_text' => "a line\nand another",
            'ID' => 'example-in-capitals',
            'Name' => 'Example In Capitals',
        ];
        $changed = array_map(fn(mixed $card): mixed => is_array($card) ? [...$unknown, ...$card, ...['example_last' => ['deep' => [[[]]]]]] : $card, $cards);
        if ($member === null) {
            $list = $changed;
        } else {
            $list[$member] = $changed;
            $list['example_beside_the_list'] = ['data' => 'not a list', 'models' => 7];
        }

        $transport = (new FakeTransport())->willReturn(new HttpResponse($status, ['Content-Type' => 'application/json'], (string) json_encode($list)));

        expect(ModelListFixtures::read($file))->toContain('"example_unknown_member"')
            ->and(modelListGateway($preset, $transport, $given)->models(10.0))->toEqual($expected);
    })->with(modelListEntries());
});

describe('a card that says it does not serve chat', function (): void {
    it('is left out, where the provider documents such a mark', function (Preset $preset, ?string $given, string $file, string $id, string $mark): void {
        $transport = (new FakeTransport())->willReturn(ModelListFixtures::response($file));

        $ids = array_map(fn(ModelInfo $model): string => $model->id, modelListGateway($preset, $transport, $given)->models(10.0));
        $card = array_values(array_filter(
            modelListCards(modelListDecoded($file))[0],
            // The id of the card in the field its row names: `id`, `name`, `technical_name`, or `name` as `models/{id}`.
            fn(mixed $card): bool => is_array($card) && array_intersect([$id, 'models/' . $id], [$card['id'] ?? null, $card['name'] ?? null, $card['technical_name'] ?? null]) !== [],
        ));

        // The card is in the answer, carries the mark, and holds an id that would otherwise be read.
        expect($card)->toHaveCount(1)
            ->and((string) json_encode($card[0]))->toContain($mark)
            ->and($ids)->not->toBeEmpty()
            ->and($ids)->not->toContain($id);
    })->with([
        'aleph-alpha, chat false' => [AlephAlpha::preset(), 'https://inference.customer.example.test/v1', 'aleph-alpha.json', 'example-embedding-model', '"chat":false'],
        'aleph-alpha, not available' => [AlephAlpha::preset(), 'https://inference.customer.example.test/v1', 'aleph-alpha.json', 'example-resting-model', '"status":"unavailable"'],
        'lighton, switched off' => [LightOn::preset(), null, 'lighton.json', 'example-off', '"enabled":false'],
        'mistral, no chat completion' => [Mistral::preset(), null, 'mistral.json', 'example-embed-2312', '"completion_chat":false'],
        'mistral, the bare list' => [Mistral::preset(), null, 'mistral-bare.json', 'example-embed-2312', '"completion_chat":false'],
        'mistral-eu' => [MistralEu::preset(), null, 'mistral.json', 'example-embed-2312', '"completion_chat":false'],
        'gemini, no generateContent' => [Gemini::preset(), null, 'gemini.json', 'example-embed-1', '"supportedGenerationMethods":["embedContent"]'],
        'cohere, no chat endpoint' => [Cohere::preset(), null, 'cohere.json', 'example-embed', '"endpoints":["embed"]'],
    ]);
});

describe('a list the provider pages', function (): void {
    it('is one request for the largest page: the next page it announces is never asked for', function (Preset $preset, string $file, string $member, string $largestPage): void {
        $transport = (new FakeTransport())
            ->willReturn(ModelListFixtures::response($file))
            ->willReturn(ModelListFixtures::response($file));

        $models = modelListGateway($preset, $transport, null)->models(10.0);
        $announced = modelListDecoded($file)[$member] ?? null;

        expect($announced)->not->toBeNull()
            ->and($announced)->not->toBeFalse()
            ->and($models)->not->toBeEmpty()
            ->and(PresetProof::urls($transport))->toHaveCount(1)
            ->and(PresetProof::urls($transport)[0])->toContain($largestPage)
            ->and($transport->remaining())->toBe(1);
    })->with([
        'claude, has_more' => [Claude::preset(), 'claude.json', 'has_more', 'limit=1000'],
        'gemini, nextPageToken' => [Gemini::preset(), 'gemini.json', 'nextPageToken', 'pageSize=1000'],
        'cohere, next_page_token' => [Cohere::preset(), 'cohere.json', 'next_page_token', 'page_size=1000'],
    ]);
});

describe('an entry whose row has no list', function (): void {
    it('says so in its capabilities, and fails as not_supported without sending anything', function (Preset $preset, array $settings): void {
        $transport = new FakeTransport();
        $gateway = modelListGateway($preset, $transport, null, $settings);

        $error = Talk::errorOf(fn() => $gateway->models(10.0));

        expect($gateway->capabilities('example-model')->modelListing)->toBe(Support::None)
            ->and($error->reason)->toBe(ErrorReason::NotSupported)
            ->and($error->attempts)->toBe(0)
            ->and($transport->requests())->toBe([]);
    })->with([
        'vertex-ai' => [VertexAi::preset(), ['project' => 'example-project', 'location' => 'europe-west4']],
        'vertex-ai-eu' => [VertexAiEu::preset(), ['project' => 'example-project']],
    ]);
});

describe('the fixtures', function (): void {
    it('are one per row of the table with a list, and every one is used', function (): void {
        $used = array_values(array_unique(array_map(fn(array $entry): string => $entry[4], modelListEntries())));
        sort($used);

        expect(ModelListFixtures::files())->toBe($used);
    });

    it('prove every entry defined under tests/Presets', function (): void {
        $proven = array_map(fn(array $entry): string => $entry[0]->id, modelListEntries());
        $proven = array_values(array_unique([...$proven, 'vertex-ai', 'vertex-ai-eu']));
        sort($proven);

        $defined = PresetProof::definedIds();

        expect($proven)->toBe($defined);
    });
});
