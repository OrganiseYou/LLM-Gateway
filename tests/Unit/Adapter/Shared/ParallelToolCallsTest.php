<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\Message;
use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\Support;
use OrganiseYou\LlmGateway\Contract\ToolChoice;
use OrganiseYou\LlmGateway\Preset\ModelOverride;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Support\ChatCompletions;
use OrganiseYou\LlmGateway\Tests\Support\ChatV2;
use OrganiseYou\LlmGateway\Tests\Support\GenerateContent;
use OrganiseYou\LlmGateway\Tests\Support\Messages;
use OrganiseYou\LlmGateway\Tests\Support\Responses;
use OrganiseYou\LlmGateway\Tests\Support\Talk;

// One tool call per answer at most (LG-35; docs/design/contract.md 3.9 and 5.2, docs/design/adapters.md 2.1, 2.3 and
// 4.1 to 4.4): what each adapter sends for Request::$parallelToolCalls, and what it refuses.

/**
 * A request with one tool, the given choice and the given switch.
 */
function requestWithTheSwitch(string $model, ?bool $parallel, ?ToolChoice $choice = null, bool $tools = true): Request
{
    return new Request(
        $model,
        [Message::user('Where to?')],
        30.0,
        $tools ? [ChatCompletions::lookup()] : [],
        $choice ?? ToolChoice::auto(),
        parallelToolCalls: $parallel,
    );
}

describe('the chat-completions adapter', function (): void {
    it('sends parallel_tool_calls as given, after tool_choice, where the preset says the server takes it', function (?bool $parallel): void {
        $options = ['single_tool_call' => 'native'];
        $body = ChatCompletions::bodyFor(requestWithTheSwitch(ChatCompletions::MODEL, $parallel, ToolChoice::required()), $options);
        $streamed = ChatCompletions::bodyFor(requestWithTheSwitch(ChatCompletions::MODEL, $parallel, ToolChoice::required()), $options, true);

        expect(array_keys($body))->toBe(['model', 'messages', 'tools', 'tool_choice', 'parallel_tool_calls'])
            ->and($body['parallel_tool_calls'])->toBe($parallel)
            ->and($streamed['parallel_tool_calls'])->toBe($parallel);
    })->with([[false], [true]]);

    it('sends nothing for null, and nothing without tools, whatever the preset says', function (array $options): void {
        expect(ChatCompletions::bodyFor(requestWithTheSwitch(ChatCompletions::MODEL, null), $options))->not->toHaveKey('parallel_tool_calls')
            ->and(ChatCompletions::bodyFor(requestWithTheSwitch(ChatCompletions::MODEL, false, tools: false), $options))->not->toHaveKey('parallel_tool_calls')
            ->and(ChatCompletions::bodyFor(requestWithTheSwitch(ChatCompletions::MODEL, true, tools: false), $options))->not->toHaveKey('parallel_tool_calls');
    })->with([
        'the defaults' => [[]],
        'a server that takes the switch' => [['single_tool_call' => 'native']],
    ]);

    it('refuses one call at most by default, before anything is sent, and sends nothing for several', function (): void {
        $transport = new FakeTransport();
        $gateway = ChatCompletions::gateway($transport);

        $error = Talk::errorOf(fn() => $gateway->complete(requestWithTheSwitch(ChatCompletions::MODEL, false)));
        $events = Talk::events($gateway->stream(requestWithTheSwitch(ChatCompletions::MODEL, false)));

        expect($gateway->capabilities(ChatCompletions::MODEL)->singleToolCall)->toBe(Support::None)
            ->and($error->reason)->toBe(ErrorReason::NotSupported)
            ->and($error->detail)->toBe('this model cannot be limited to one tool call per answer')
            ->and($error->attempts)->toBe(0)
            ->and(Talk::failedIn($events)->error->reason)->toBe(ErrorReason::NotSupported)
            ->and($transport->requests())->toBe([])
            ->and(ChatCompletions::bodyFor(requestWithTheSwitch(ChatCompletions::MODEL, true)))->not->toHaveKey('parallel_tool_calls');
    });

    it('sends nothing and refuses nothing where an answer holds one call at most anyway', function (): void {
        $options = ['parallel_tool_calls' => 'none'];
        $transport = (new FakeTransport())->willReturn(ChatCompletions::answered());

        expect(ChatCompletions::gateway($transport, $options)->capabilities(ChatCompletions::MODEL)->singleToolCall)->toBe(Support::Native)
            ->and(ChatCompletions::bodyFor(requestWithTheSwitch(ChatCompletions::MODEL, false), $options))->not->toHaveKey('parallel_tool_calls')
            ->and(ChatCompletions::bodyFor(requestWithTheSwitch(ChatCompletions::MODEL, false), $options + ['single_tool_call' => 'native']))->not->toHaveKey('parallel_tool_calls');
    });

    it('says none without tool calling, and refuses a value outside the list as not_configured', function (): void {
        $noTools = ChatCompletions::gateway(new FakeTransport(), ['tool_calling' => 'none', 'single_tool_call' => 'native']);
        $wrong = ChatCompletions::gateway(new FakeTransport(), ['single_tool_call' => 'emulated']);

        expect($noTools->capabilities(ChatCompletions::MODEL)->singleToolCall)->toBe(Support::None)
            ->and(Talk::errorOf(fn() => $wrong->capabilities(ChatCompletions::MODEL))->reason)->toBe(ErrorReason::NotConfigured)
            ->and(Talk::errorOf(fn() => $wrong->capabilities(ChatCompletions::MODEL))->detail)->toBe('the option single_tool_call of the preset has a value outside its list');
    });

    it('sends the switch for the models of a model override only', function (): void {
        $overrides = [new ModelOverride('example-chat-*', ['single_tool_call' => 'native'])];

        expect(ChatCompletions::bodyFor(requestWithTheSwitch(ChatCompletions::MODEL, false), [], false, $overrides)['parallel_tool_calls'])->toBeFalse()
            ->and(Talk::errorOf(fn() => ChatCompletions::gateway(new FakeTransport(), [])->complete(requestWithTheSwitch('other-model', false)))->reason)->toBe(ErrorReason::NotSupported);
    });
});

describe('the Messages adapter', function (): void {
    it('writes disable_parallel_tool_use inside tool_choice for one call at most', function (ToolChoice $choice, array $expected): void {
        $body = Messages::bodyFor(requestWithTheSwitch(Messages::MODEL, false, $choice));

        expect($body['tool_choice'] ?? null)->toBe($expected)
            ->and(Messages::bodyFor(requestWithTheSwitch(Messages::MODEL, false, $choice), stream: true)['tool_choice'] ?? null)->toBe($expected);
    })->with([
        'auto, written out' => [ToolChoice::auto(), ['type' => 'auto', 'disable_parallel_tool_use' => true]],
        'required' => [ToolChoice::required(), ['type' => 'any', 'disable_parallel_tool_use' => true]],
        'one named tool' => [ToolChoice::tool('lookup'), ['type' => 'tool', 'name' => 'lookup', 'disable_parallel_tool_use' => true]],
    ]);

    it('adds nothing to a choice of none, and nothing for several calls, for null or without tools', function (): void {
        expect(Messages::bodyFor(requestWithTheSwitch(Messages::MODEL, false, ToolChoice::none()))['tool_choice'])->toBe(['type' => 'none'])
            ->and(Messages::bodyFor(requestWithTheSwitch(Messages::MODEL, true)))->not->toHaveKey('tool_choice')
            ->and(Messages::bodyFor(requestWithTheSwitch(Messages::MODEL, null)))->not->toHaveKey('tool_choice')
            ->and(Messages::bodyFor(requestWithTheSwitch(Messages::MODEL, true, ToolChoice::required()))['tool_choice'])->toBe(['type' => 'any'])
            ->and(json_encode(Messages::bodyFor(requestWithTheSwitch(Messages::MODEL, false, tools: false))))->not->toContain('disable_parallel_tool_use');
    });

    it('is native by default, and refuses one call at most where the preset says none', function (): void {
        $transport = new FakeTransport();
        $gateway = Messages::gateway($transport, Messages::EARLIER_VERSION + ['single_tool_call' => 'none']);

        expect(Messages::gateway(new FakeTransport())->capabilities(Messages::MODEL)->singleToolCall)->toBe(Support::Native)
            ->and(Talk::errorOf(fn() => $gateway->complete(requestWithTheSwitch(Messages::MODEL, false)))->reason)->toBe(ErrorReason::NotSupported)
            ->and($transport->requests())->toBe([]);
    });
});

describe('the generate-content and Chat v2 adapters', function (): void {
    it('have no switch: one call at most is refused before anything is sent, several calls send nothing', function (string $adapter): void {
        /** @var class-string<GenerateContent|ChatV2> $adapter */
        $transport = new FakeTransport();
        $gateway = $adapter::gateway($transport);

        $error = Talk::errorOf(fn() => $gateway->complete(requestWithTheSwitch($adapter::MODEL, false)));

        expect($gateway->capabilities($adapter::MODEL)->singleToolCall)->toBe(Support::None)
            ->and($error->reason)->toBe(ErrorReason::NotSupported)
            ->and($error->attempts)->toBe(0)
            ->and($transport->requests())->toBe([])
            ->and($adapter::bodyFor(requestWithTheSwitch($adapter::MODEL, true)))->toBe($adapter::bodyFor(requestWithTheSwitch($adapter::MODEL, null)))
            ->and($adapter::bodyFor(requestWithTheSwitch($adapter::MODEL, false, tools: false)))->toBe($adapter::bodyFor(requestWithTheSwitch($adapter::MODEL, null, tools: false)));
    })->with([[GenerateContent::class], [ChatV2::class]]);

    it('take single_tool_call none, but native is not_configured', function (string $adapter): void {
        /** @var class-string<GenerateContent|ChatV2> $adapter */
        $native = Talk::errorOf(fn() => $adapter::gateway(new FakeTransport(), ['single_tool_call' => 'native'])->capabilities($adapter::MODEL));

        expect($native->reason)->toBe(ErrorReason::NotConfigured)
            ->and($native->detail)->toBe('the option single_tool_call of the preset has a value outside its list')
            ->and($adapter::gateway(new FakeTransport(), ['single_tool_call' => 'none'])->capabilities($adapter::MODEL)->singleToolCall)->toBe(Support::None);
    })->with([[GenerateContent::class], [ChatV2::class]]);

    it('answer one call at most where the preset says an answer holds one call at most anyway', function (string $adapter): void {
        /** @var class-string<GenerateContent|ChatV2> $adapter */
        $options = ['parallel_tool_calls' => 'none'];

        expect($adapter::gateway(new FakeTransport(), $options)->capabilities($adapter::MODEL)->singleToolCall)->toBe(Support::Native)
            ->and($adapter::bodyFor(requestWithTheSwitch($adapter::MODEL, false), $options))->toBe($adapter::bodyFor(requestWithTheSwitch($adapter::MODEL, null), $options));
    })->with([[GenerateContent::class], [ChatV2::class]]);
});

describe('the Responses adapter', function (): void {
    it('sends parallel_tool_calls as given, after tool_choice and before text', function (?bool $parallel): void {
        $request = requestWithTheSwitch(Responses::MODEL, $parallel, ToolChoice::required())->withResponseFormat(Responses::trip());
        $body = Responses::bodyFor($request, Responses::GROK_OPTIONS);

        expect(array_slice(array_keys($body), 2, 4))->toBe(['tools', 'tool_choice', 'parallel_tool_calls', 'text'])
            ->and($body['parallel_tool_calls'])->toBe($parallel)
            ->and(Responses::bodyFor($request, Responses::GROK_OPTIONS, true)['parallel_tool_calls'])->toBe($parallel);
    })->with([[false], [true]]);

    it('sends nothing for null or without tools, and refuses one call at most where the preset says none', function (): void {
        $transport = new FakeTransport();
        $gateway = Responses::gateway($transport, ['single_tool_call' => 'none']);

        expect(Responses::bodyFor(requestWithTheSwitch(Responses::MODEL, null)))->not->toHaveKey('parallel_tool_calls')
            ->and(Responses::bodyFor(requestWithTheSwitch(Responses::MODEL, false, tools: false)))->not->toHaveKey('parallel_tool_calls')
            ->and(Talk::errorOf(fn() => $gateway->complete(requestWithTheSwitch(Responses::MODEL, false)))->reason)->toBe(ErrorReason::NotSupported)
            ->and($transport->requests())->toBe([]);
    });
});
