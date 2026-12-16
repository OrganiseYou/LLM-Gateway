<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\ModelInfo;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Support\Responses;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

// The model list of the Responses adapter (docs/design/adapters.md, 4.4.7 and 10; decision G181): GET {base}/models,
// read by the reader of the chat-completions format with the id field `id`.

describe('the model list of the Responses adapter', function (): void {
    it('is one GET of the models under the base URL, asking for JSON, with the settings sent as headers', function (): void {
        $transport = (new FakeTransport())->willReturn(new HttpResponse(200, [], '{"object":"list","data":[{"id":"example-reasoner-1","object":"model","created":1790000000,"owned_by":"system"}]}'));

        $models = Responses::gateway($transport, settings: Responses::HEADER_SETTINGS)->models(10.0);
        $sent = $transport->requests()[0];

        expect($models)->toEqual([new ModelInfo('example-reasoner-1', null, null, [], false)])
            ->and($sent->method)->toBe('GET')
            ->and($sent->url)->toBe(Responses::BASE_URL . '/models')
            ->and($sent->headers)->toBe(['Accept' => 'application/json', 'OpenAI-Organization' => 'org-example01', 'OpenAI-Project' => 'proj_example01'])
            ->and($sent->body)->toBe('');
    });

    it('reads the context length and the aliases where a provider gives them, and skips an entry without a usable id', function (): void {
        $body = '{"data":[{"id":"example-reasoner-2","context_length":256000,"aliases":["example-latest"]},{"name":"no id"},"text",{"id":""}]}';
        $models = Responses::gateway((new FakeTransport())->willReturn(new HttpResponse(200, [], $body)))->models(10.0);

        expect($models)->toEqual([new ModelInfo('example-reasoner-2', null, 256000, ['example-latest'], false)]);
    });

    it('fails a body without a list as a provider error', function (string $body): void {
        $error = Talk::errorOf(fn() => Responses::gateway((new FakeTransport())->willReturn(new HttpResponse(200, [], $body)))->models(10.0));

        expect($error->reason)->toBe(ErrorReason::ProviderError);
    })->with([
        'an object without a list' => ['{"object":"list"}'],
        'no JSON' => ['models'],
    ]);

    it('is not asked for where the preset says the models cannot be listed', function (): void {
        $transport = new FakeTransport();
        $error = Talk::errorOf(fn() => Responses::gateway($transport, Responses::AZURE_OPTIONS)->models(10.0));

        expect($error->reason)->toBe(ErrorReason::NotSupported)
            ->and($transport->requests())->toBe([]);
    });
});
