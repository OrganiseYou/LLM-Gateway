<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Contract\Capabilities;
use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\Support;
use OrganiseYou\LlmGateway\Preset\ModelOverride;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Support\Responses;
use OrganiseYou\LlmGateway\Tests\Support\Talk;

// The options of the Responses adapter (docs/design/adapters.md, 4.4.1 and 6; decisions G172, G180): a closed list,
// checked for every operation, and the capabilities of the format and of the four entries.

describe('the options of the Responses adapter', function (): void {
    it('refuse a name the adapter does not know, and a value outside its list, for capabilities, a call, a stream and the model list, and send nothing', function (array $options, string $detail): void {
        $transport = new FakeTransport();
        $gateway = Responses::gateway($transport, $options);

        $errors = [
            Talk::errorOf(fn() => $gateway->capabilities(Responses::MODEL)),
            Talk::errorOf(fn() => $gateway->complete(Responses::request())),
            Talk::failedIn(Talk::events($gateway->stream(Responses::request())))->error,
            Talk::errorOf(fn() => $gateway->models(10.0)),
        ];

        foreach ($errors as $error) {
            expect($error->reason)->toBe(ErrorReason::NotConfigured)
                ->and($error->detail)->toBe($detail);
        }
        expect($transport->requests())->toBe([]);
    })->with([
        'a name it does not know' => [['store' => 'true'], 'the preset has an adapter option this adapter does not know'],
        'an option of another adapter' => [['store_field' => 'false'], 'the preset has an adapter option this adapter does not know'],
        'tool_strict' => [['tool_strict' => 'true'], 'the option tool_strict of the preset has a value outside its list'],
        'tool_strict as true' => [['tool_strict' => true], 'the option tool_strict of the preset has a value outside its list'],
        'json_schema_strict' => [['json_schema_strict' => 'always'], 'the option json_schema_strict of the preset has a value outside its list'],
        'strict_subset' => [['strict_subset' => 'wide'], 'the option strict_subset of the preset has a value outside its list'],
        'max_output_tokens_minimum of 0' => [['max_output_tokens_minimum' => 0], 'the option max_output_tokens_minimum of the preset has a value outside its list'],
        'max_output_tokens_minimum as text' => [['max_output_tokens_minimum' => '16'], 'the option max_output_tokens_minimum of the preset has a value outside its list'],
        'max_output_tokens_minimum as a boolean' => [['max_output_tokens_minimum' => true], 'the option max_output_tokens_minimum of the preset has a value outside its list'],
    ]);

    it('refuse a forced tool call that is emulated: the format has no other way to force a tool', function (): void {
        $transport = new FakeTransport();
        $error = Talk::errorOf(fn() => Responses::gateway($transport, ['forced_tool_call' => 'emulated'])->capabilities(Responses::MODEL));

        expect($error->reason)->toBe(ErrorReason::NotConfigured)
            ->and($error->detail)->toBe('the option forced_tool_call of the preset has a value outside its list')
            ->and(Responses::gateway($transport, ['forced_tool_call' => 'none'])->capabilities(Responses::MODEL)->forcedToolCall)->toBe(Support::None);
    });

    it('never repeat the value or the unknown name in the error', function (): void {
        $error = Talk::errorOf(fn() => Responses::gateway(new FakeTransport(), ['tool_strict' => 'secret-word-7'])->complete(Responses::request()));
        $unknown = Talk::errorOf(fn() => Responses::gateway(new FakeTransport(), ['secret-name-7' => 'x'])->complete(Responses::request()));

        expect($error->getMessage() . json_encode($error))->not->toContain('secret-word-7')
            ->and($unknown->getMessage() . json_encode($unknown))->not->toContain('secret-name-7');
    });

    it('are read for the model of the request, so a model override sets them', function (): void {
        $overrides = [new ModelOverride('example-strict-*', ['tool_strict' => 'omit', 'forced_tool_call' => 'none'])];
        $request = Responses::request()->withTools([Responses::lookup()]);

        $other = Responses::bodyFor($request, [], false, $overrides);
        $matched = Responses::bodyFor(new OrganiseYou\LlmGateway\Contract\Request('example-strict-1', $request->messages, 30.0, $request->tools), [], false, $overrides);

        expect($other['tools'][0])->toHaveKey('strict')
            ->and($matched['tools'][0])->not->toHaveKey('strict')
            ->and(Responses::gateway(new FakeTransport(), overrides: $overrides)->capabilities('example-strict-1')->forcedToolCall)->toBe(Support::None);
    });
});

describe('the capabilities of the Responses adapter', function (): void {
    it('are those of the format and of each entry, and asking sends nothing', function (array $options, Capabilities $expected): void {
        $transport = new FakeTransport();

        expect(Responses::gateway($transport, $options)->capabilities(Responses::MODEL))->toEqual($expected)
            ->and($transport->requests())->toBe([]);
    })->with([
        'the format' => [[], new Capabilities(Support::Native, Support::Native, Support::Native, Support::Native, Support::Emulated, Support::Native, Support::Native, null, Support::Native, Support::Native)],
        'openai' => [Responses::OPENAI_OPTIONS, new Capabilities(Support::Native, Support::Native, Support::Native, Support::Native, Support::Emulated, Support::Native, Support::Native, null, Support::Native, Support::Native)],
        'azure-openai' => [Responses::AZURE_OPTIONS, new Capabilities(Support::Native, Support::Native, Support::Native, Support::Native, Support::Emulated, Support::Native, Support::None, null, Support::Native, Support::Native)],
        'grok' => [Responses::GROK_OPTIONS, new Capabilities(Support::Native, Support::Native, Support::Native, Support::Native, Support::Native, Support::Native, Support::Native, null, Support::Native, Support::Native)],
    ]);
});
