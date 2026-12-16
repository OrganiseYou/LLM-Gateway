<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\JsonSchema;
use OrganiseYou\LlmGateway\Contract\Message;
use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\ResponseFormat;
use OrganiseYou\LlmGateway\Contract\Role;
use OrganiseYou\LlmGateway\Contract\ToolCall;
use OrganiseYou\LlmGateway\Contract\ToolChoice;
use OrganiseYou\LlmGateway\Contract\ToolDefinition;
use OrganiseYou\LlmGateway\Preset\ModelOverride;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Support\Responses;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

// The request of the Responses adapter (docs/design/adapters.md, 4.4.2; decisions G171 to G174, G182): a closed list
// of fields in a fixed order, `store: false` and the `include` value on every request, the whole transcript as input
// items, and nothing that keeps state at the provider, whatever the options say.

/**
 * Every value of every option of the adapter, one option at a time, and the four entries of the design.
 *
 * @return array<string, array{array<string, bool|int|string>}>
 */
function responsesEveryOption(): array
{
    $options = [
        'the defaults' => [[]],
        'the entry openai' => [Responses::OPENAI_OPTIONS],
        'the entry azure-openai' => [Responses::AZURE_OPTIONS],
        'the entry grok' => [Responses::GROK_OPTIONS],
    ];
    foreach (['tool_strict', 'json_schema_strict'] as $name) {
        foreach (['when_fits', 'false', 'omit'] as $value) {
            $options[$name . ': ' . $value] = [[$name => $value]];
        }
        $options[$name . ': the boolean false'] = [[$name => false]];
    }
    $options['strict_subset: narrow'] = [['strict_subset' => 'narrow']];
    $options['max_output_tokens_minimum: 16'] = [['max_output_tokens_minimum' => 16]];
    foreach (['structured_output' => 'emulated', 'streaming' => 'emulated', 'tools_with_structured_output' => 'native', 'parallel_tool_calls' => 'none', 'forced_tool_call' => 'none', 'temperature' => 'accepted'] as $name => $value) {
        $options[$name . ': ' . $value] = [[$name => $value]];
    }

    return $options;
}

/**
 * A request that uses everything the contract has: system text, a transcript with a tool round built from its
 * neutral fields and one replayed from a kept output list (a reasoning item and a call), tools, a forced tool, a
 * response format, a maximum and a temperature.
 */
function responsesFullRequest(): Request
{
    $call = ToolCall::decoded('call_1', 'lookup', ['city' => 'Paris'], '{"city":"Paris"}');
    $replayed = ToolCall::decoded('call_2', 'lookup', ['city' => 'Rome'], '{"city":"Rome"}');
    $kept = Responses::json([Responses::reasoning('gAAAA-replayed', 'rs_replayed'), Responses::call('{"city":"Rome"}', 'call_2', id: 'fc_replayed')]);

    return new Request(
        Responses::MODEL,
        [
            Message::system('You are a travel desk.'),
            Message::user('Where to?'),
            Message::assistant('Let me look.', $call),
            Message::toolResult('call_1', 'lookup', '{"degrees":18}'),
            new Message(Role::Assistant, [Responses::madePart($kept, '', $replayed)], [$replayed]),
            Message::toolResult('call_2', 'lookup', '{"degrees":21}'),
            Message::user('And now?'),
        ],
        30.0,
        [Responses::lookup()],
        ToolChoice::tool('lookup'),
        Responses::trip(),
        64,
        0.5,
        'trace-1',
    );
}

describe('what every request of the Responses adapter holds, and never holds', function (): void {
    it('carries store: false and the include value, and never a field that keeps state, for every operation and every option', function (array $options): void {
        $transport = new FakeTransport();
        $gateway = Responses::gateway($transport, $options, settings: Responses::HEADER_SETTINGS);
        $streams = ($options['streaming'] ?? 'native') === 'native';

        $full = responsesFullRequest();
        if (($options['forced_tool_call'] ?? null) === 'none') {
            $full = $full->withToolChoice(ToolChoice::required());
        }

        // A whole answer, a stream (native or emulated), a plain request and the full one.
        foreach ([Responses::request(), $full] as $request) {
            $transport->willReturn(Responses::answered());
            $gateway->complete($request);
            if ($streams) {
                $transport->willStream(200, [], ...Responses::streamOf([Responses::message()]));
            } else {
                $transport->willReturn(Responses::answered());
            }
            Talk::finishedIn(Talk::events($gateway->stream($request)));
        }

        // The model list: a GET without a body and without a query, where the preset has one.
        if (($options['model_listing'] ?? 'native') === 'native') {
            $transport->willReturn(new HttpResponse(200, [], '{"object":"list","data":[]}'));
            $gateway->models(10.0);
            $list = $transport->requests()[4];
            expect($list->method)->toBe('GET')
                ->and($list->url)->toBe(Responses::BASE_URL . '/models')
                ->and($list->body)->toBe('');
        }

        expect(array_slice($transport->requests(), 0, 4))->toHaveCount(4);
        foreach (array_slice($transport->requests(), 0, 4) as $at => $sent) {
            $body = json_decode($sent->body, true, 512, JSON_THROW_ON_ERROR);
            // The full request goes out with the replayed output list in place of its message: the replay path is
            // held to the same rules.
            if ($at >= 2) {
                expect(array_column($body['input'], 'id'))->toBe(['rs_replayed', 'fc_replayed'], 'request ' . $at . ': the kept items are replayed');
            }

            expect($sent->url)->toBe(Responses::BASE_URL . '/responses', 'request ' . $at)
                ->and($sent->method)->toBe('POST')
                ->and($body['store'] ?? null)->toBe(false, 'request ' . $at . ': store: false on every request')
                ->and($body['include'] ?? null)->toBe(['reasoning.encrypted_content'], 'request ' . $at . ': the include value on every request')
                ->and(array_diff(array_keys($body), Responses::FIELDS))->toBe([], 'request ' . $at . ': only the closed list of fields')
                // Searched as text too, so that no field can hide one inside another member.
                ->and(preg_match('/"(?:previous_response_id|conversation|background|instructions|item_reference|truncation|parallel_tool_calls|reasoning|prompt_cache_key|metadata|safety_identifier|user|service_tier)"\s*:/', $sent->body))->toBe(0, 'request ' . $at);
        }
    })->with(responsesEveryOption());

    it('writes the fields in their order: model, input, tools, tool_choice, text, max_output_tokens, temperature, include, store, stream', function (): void {
        $native = responsesFullRequest()->withToolChoice(ToolChoice::required());

        $whole = Responses::bodyFor($native, Responses::GROK_OPTIONS);
        $streamed = Responses::bodyFor($native, Responses::GROK_OPTIONS, true);

        expect(array_keys($whole))->toBe(['model', 'input', 'tools', 'tool_choice', 'text', 'max_output_tokens', 'temperature', 'include', 'store'])
            ->and(array_keys($streamed))->toBe(['model', 'input', 'tools', 'tool_choice', 'text', 'max_output_tokens', 'temperature', 'include', 'store', 'stream'])
            ->and($streamed['stream'])->toBeTrue()
            ->and(array_keys(Responses::bodyFor(Responses::request())))->toBe(['model', 'input', 'include', 'store']);
    });

    it('sends only Content-Type of its own, so a setting sent as a header never clashes; the address has no query', function (): void {
        $transport = (new FakeTransport())->willReturn(Responses::answered())->willStream(200, [], ...Responses::streamOf([Responses::message()]));
        $gateway = Responses::gateway($transport, Responses::OPENAI_OPTIONS, settings: Responses::HEADER_SETTINGS);

        $gateway->complete(Responses::request());
        Talk::finishedIn(Talk::events($gateway->stream(Responses::request())));

        foreach ($transport->requests() as $sent) {
            expect($sent->headers)->toBe(['Content-Type' => 'application/json', 'OpenAI-Organization' => 'org-example01', 'OpenAI-Project' => 'proj_example01'])
                ->and($sent->url)->not->toContain('?')
                ->and($sent->url)->not->toContain('api-version');
        }
    });
});

describe('the transcript as input items', function (): void {
    it('writes every message in its order: system and user as message items, a tool result as a function call output', function (): void {
        $sent = Responses::bodyFor(responsesFullRequest()->withResponseFormat(null)->withToolChoice(ToolChoice::auto()));

        expect($sent['input'])->toBe([
            ['type' => 'message', 'role' => 'system', 'content' => 'You are a travel desk.'],
            ['type' => 'message', 'role' => 'user', 'content' => 'Where to?'],
            ['type' => 'message', 'role' => 'assistant', 'content' => 'Let me look.'],
            ['type' => 'function_call', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{"city":"Paris"}'],
            // The name of the tool is not sent.
            ['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => '{"degrees":18}'],
            // The replayed round: the kept items in place of the message, then its result.
            Responses::reasoning('gAAAA-replayed', 'rs_replayed'),
            Responses::call('{"city":"Rome"}', 'call_2', id: 'fc_replayed'),
            ['type' => 'function_call_output', 'call_id' => 'call_2', 'output' => '{"degrees":21}'],
            ['type' => 'message', 'role' => 'user', 'content' => 'And now?'],
        ]);
    });

    it('keeps one system message per system message, in order, and puts the instructions of the emulation after the last one', function (): void {
        $request = Responses::request(Message::system('First.'), Message::system('Second.'), Message::user('Hi.'), Message::user('Now.'))
            ->withResponseFormat(Responses::trip());

        $input = Responses::bodyFor($request, ['structured_output' => 'emulated'])['input'];

        expect(array_column($input, 'role'))->toBe(['system', 'system', 'system', 'user', 'user'])
            ->and(array_column($input, 'content'))->toContain('First.', 'Second.')
            ->and($input[1]['content'])->toBe('Second.')
            ->and($input[2]['content'])->toContain('trip')
            ->and(array_column($input, 'type'))->toBe(['message', 'message', 'message', 'message', 'message']);

        // Without a system message the instructions come first.
        $first = Responses::bodyFor(Responses::request()->withResponseFormat(Responses::trip()), ['structured_output' => 'emulated'])['input'];
        expect(array_column($first, 'role'))->toBe(['system', 'user']);
    });

    it('writes an assistant message that holds only tool calls without a message item, and one without anything as an empty message', function (): void {
        $calls = [ToolCall::decoded('call_1', 'lookup', ['city' => 'Paris'], '{"city":"Paris"}'), ToolCall::decoded('call_2', 'lookup', ['city' => 'Rome'], '{"city":"Rome"}')];
        $onlyCalls = Responses::bodyFor(Responses::request(Message::user('Where?'), Message::assistant('', ...$calls)))['input'];
        $empty = Responses::bodyFor(Responses::request(Message::user('Where?'), Message::assistant('')))['input'];

        expect(array_column($onlyCalls, 'type'))->toBe(['message', 'function_call', 'function_call'])
            ->and($onlyCalls[1])->toBe(['type' => 'function_call', 'call_id' => 'call_1', 'name' => 'lookup', 'arguments' => '{"city":"Paris"}'])
            // A transcript that ends with an assistant message is sent as it is.
            ->and($empty[1])->toBe(['type' => 'message', 'role' => 'assistant', 'content' => '']);
    });

    it('sends the arguments of a call that goes back as they arrived, unless a member name stands twice in them', function (ToolCall $call, string $sent): void {
        $body = Responses::bodyFor(Responses::request(Message::user('Where?'), Message::assistant('', $call), Message::toolResult('call_1', 'lookup', 'ok')));

        expect($body['input'][1]['arguments'])->toBe($sent);
    })->with([
        'readable, as they arrived' => [ToolCall::decoded('call_1', 'lookup', ['city' => 'Paris'], '{ "city" : "Paris" }'), '{ "city" : "Paris" }'],
        'unreadable, as they arrived' => [ToolCall::unreadable('call_1', 'lookup', 'cut off', '{"city": "Par'), '{"city": "Par'],
        // A hand-built text with a name twice is not sent verbatim: the decoded arguments, written again.
        'a name twice' => [ToolCall::decoded('call_1', 'lookup', ['city' => 'Rome'], '{"city":"Paris","city":"Rome"}'), '{"city":"Rome"}'],
        'a name twice, deeper' => [ToolCall::decoded('call_1', 'lookup', ['where' => ['city' => 'Rome']], '{"where":{"city":"Paris","city":"Rome"}}'), '{"where":{"city":"Rome"}}'],
        'a name twice, written with an escape' => [ToolCall::decoded('call_1', 'lookup', ['city' => 'Rome'], '{"city":"Paris","city":"Rome"}'), '{"city":"Rome"}'],
        'no raw text: the decoded arguments' => [ToolCall::decoded('call_1', 'lookup', ['city' => 'Paris'], ''), '{"city":"Paris"}'],
        'no raw text and no arguments' => [ToolCall::decoded('call_1', 'lookup', [], ''), '{}'],
        'no raw text and unreadable' => [new ToolCall('call_1', 'lookup', null, 'lost', ''), '{}'],
    ]);
});

describe('tools and the tool choice', function (): void {
    it('writes a function tool flat, with its description also when empty and the caller\'s schema as it is', function (): void {
        $tool = new ToolDefinition('lookup', '', JsonSchema::fromJson('{"type":"object","properties":{},"additionalProperties":false,"$defs":{}}'));
        $transport = (new FakeTransport())->willReturn(Responses::answered());
        Responses::gateway($transport, ['tool_strict' => 'omit'])->complete(Responses::request()->withTools([$tool]));

        expect($transport->requests()[0]->body)->toContain('"tools":[{"type":"function","name":"lookup","description":"","parameters":{"type":"object","properties":{},"additionalProperties":false,"$defs":{}}}]');
    });

    it('writes strict on every tool by the option, judged per tool against the subset', function (array $options, array $strict): void {
        $fits = new ToolDefinition('fits', 'Fits.', JsonSchema::fromJson('{"type":"object","properties":{"city":{"type":"string","minLength":1}},"required":["city"],"additionalProperties":false}'));
        $open = Responses::lookup('open');

        $tools = Responses::bodyFor(Responses::request()->withTools([$fits, $open]), $options)['tools'];

        expect(array_map(fn(array $tool): ?bool => $tool['strict'] ?? null, $tools))->toBe($strict);
    })->with([
        // minLength is in the standard subset (G173) and not in the narrow one.
        'when_fits, the default' => [[], [true, false]],
        'when_fits, narrow' => [['strict_subset' => 'narrow'], [false, false]],
        'false' => [['tool_strict' => 'false'], [false, false]],
        'the boolean false' => [['tool_strict' => false], [false, false]],
        'omit' => [['tool_strict' => 'omit'], [null, null]],
        'the entry azure-openai' => [Responses::AZURE_OPTIONS, [false, false]],
        'the entry grok' => [Responses::GROK_OPTIONS, [null, null]],
    ]);

    it('maps the tool choice: auto left out, none, required, one named function flat', function (ToolChoice $choice, mixed $sent): void {
        $body = Responses::bodyFor(Responses::request()->withTools([Responses::lookup()])->withToolChoice($choice));

        expect($body['tool_choice'] ?? null)->toBe($sent);
    })->with([
        'auto' => [ToolChoice::auto(), null],
        'none' => [ToolChoice::none(), 'none'],
        'required' => [ToolChoice::required(), 'required'],
        'one tool' => [ToolChoice::tool('lookup'), ['type' => 'function', 'name' => 'lookup']],
    ]);

    it('leaves tools and the tool choice out without tools', function (): void {
        expect(Responses::bodyFor(Responses::request()))->not->toHaveKey('tools')
            ->and(Responses::bodyFor(Responses::request()))->not->toHaveKey('tool_choice');
    });

    it('refuses a tool name outside the rule before anything is sent', function (string $name): void {
        $transport = new FakeTransport();
        $error = Talk::errorOf(fn() => Responses::gateway($transport)->complete(Responses::request()->withTools([Responses::lookup($name)])));

        expect($error->reason)->toBe(ErrorReason::Rejected)
            ->and($error->attempts)->toBe(0)
            ->and($transport->requests())->toBe([]);
    })->with(['65 letters' => [str_repeat('n', 65)], 'a dot' => ['look.up'], 'a slash' => ['look/up']]);

    it('lets the base refuse a named tool where the preset says the model cannot be forced, and still sends required', function (): void {
        $transport = new FakeTransport();
        $gateway = Responses::gateway($transport, ['forced_tool_call' => 'none']);
        $error = Talk::errorOf(fn() => $gateway->complete(Responses::request()->withTools([Responses::lookup()])->withToolChoice(ToolChoice::tool('lookup'))));

        expect($error->reason)->toBe(ErrorReason::NotSupported)
            ->and($transport->requests())->toBe([])
            ->and(Responses::bodyFor(Responses::request()->withTools([Responses::lookup()])->withToolChoice(ToolChoice::required()), ['forced_tool_call' => 'none'])['tool_choice'])->toBe('required');
    });
});

describe('the response format', function (): void {
    it('goes out as text.format with the schema as it is, the description when there is one, and strict by the option', function (array $options, ?bool $strict): void {
        $format = new ResponseFormat(JsonSchema::fromJson('{"type":"object","properties":{"city":{"type":"string","maxLength":40}},"required":["city"],"additionalProperties":false}'), 'trip', 'A trip.');

        $text = Responses::bodyFor(Responses::request()->withResponseFormat($format), $options)['text'];

        expect(array_keys($text))->toBe(['format'])
            ->and($text['format']['type'])->toBe('json_schema')
            ->and($text['format']['name'])->toBe('trip')
            ->and($text['format']['description'])->toBe('A trip.')
            ->and($text['format']['schema'])->toBe($format->schema->toArray())
            ->and($text['format']['strict'] ?? null)->toBe($strict);
    })->with([
        'when_fits and fits' => [[], true],
        'when_fits, narrow, and does not fit' => [['strict_subset' => 'narrow'], false],
        'false' => [['json_schema_strict' => 'false'], false],
        'omit' => [['json_schema_strict' => 'omit'], null],
    ]);

    it('writes strict false for a schema whose root is a choice, or whose names and enum values are over the limits of the page', function (string $schema): void {
        $format = new ResponseFormat(JsonSchema::fromJson($schema), 'trip');

        expect(Responses::bodyFor(Responses::request()->withResponseFormat($format))['text']['format']['strict'])->toBeFalse();
    })->with([
        'a choice at the root' => ['{"type":"object","anyOf":[{"type":"object","properties":{},"additionalProperties":false}]}'],
        'more than 1000 enum values' => ['{"type":"object","properties":{"n":{"type":"integer","enum":[' . implode(',', range(1, 1001)) . ']}},"required":["n"],"additionalProperties":false}'],
        'names and values longer than 120000 characters' => ['{"type":"object","properties":{"' . str_repeat('a', 60000) . '":{"type":"string"},"' . str_repeat('b', 60001) . '":{"type":"string"}},"required":["' . str_repeat('a', 60000) . '","' . str_repeat('b', 60001) . '"],"additionalProperties":false}'],
    ]);

    it('leaves the description out when it is empty', function (): void {
        $format = new ResponseFormat(Responses::trip()->schema, 'trip');

        expect(Responses::bodyFor(Responses::request()->withResponseFormat($format))['text']['format'])->not->toHaveKey('description');
    });

    it('sends tools and the format together only where the preset says so; otherwise the schema goes into the system text', function (): void {
        $request = Responses::request()->withTools([Responses::lookup()])->withResponseFormat(Responses::trip());

        $together = Responses::bodyFor($request, Responses::GROK_OPTIONS);
        $apart = Responses::bodyFor($request, Responses::OPENAI_OPTIONS);

        expect($together)->toHaveKey('text')
            ->and($together['input'])->toHaveCount(1)
            ->and($apart)->not->toHaveKey('text')
            ->and($apart['input'][0]['role'])->toBe('system')
            ->and($apart['input'][0]['content'])->toContain('trip');
    });

    it('refuses a name of the format outside the rule on the native route only', function (): void {
        $format = new ResponseFormat(Responses::trip()->schema, 'a.trip');
        $transport = new FakeTransport();
        $error = Talk::errorOf(fn() => Responses::gateway($transport)->complete(Responses::request()->withResponseFormat($format)));

        expect($error->reason)->toBe(ErrorReason::Rejected)
            ->and($transport->requests())->toBe([])
            ->and(Responses::bodyFor(Responses::request()->withResponseFormat($format), ['structured_output' => 'emulated']))->not->toHaveKey('text');
    });
});

describe('the maximum of output tokens and the temperature', function (): void {
    it('refuses a maximum below the least the preset accepts before anything is sent, and sends one at it', function (): void {
        $transport = new FakeTransport();
        $request = new Request(Responses::MODEL, [Message::user('Hi.')], 30.0, maxOutputTokens: 15);

        $error = Talk::errorOf(fn() => Responses::gateway($transport, Responses::OPENAI_OPTIONS)->complete($request));
        $streamed = Talk::failedIn(Talk::events(Responses::gateway($transport, Responses::OPENAI_OPTIONS)->stream($request)));

        expect($error->reason)->toBe(ErrorReason::Rejected)
            ->and($error->detail)->toBe('the maximum of output tokens is below the least this preset accepts')
            ->and($error->attempts)->toBe(0)
            ->and($streamed->error->reason)->toBe(ErrorReason::Rejected)
            ->and($transport->requests())->toBe([])
            ->and(Responses::bodyFor(new Request(Responses::MODEL, [Message::user('Hi.')], 30.0, maxOutputTokens: 16), Responses::OPENAI_OPTIONS)['max_output_tokens'])->toBe(16)
            // Without the option every value of 1 or more goes out.
            ->and(Responses::bodyFor($request)['max_output_tokens'])->toBe(15);
    });

    it('takes the minimum from a model override', function (): void {
        $overrides = [new ModelOverride('example-*', ['max_output_tokens_minimum' => 32])];
        $transport = new FakeTransport();
        $request = new Request(Responses::MODEL, [Message::user('Hi.')], 30.0, maxOutputTokens: 20);

        expect(Talk::errorOf(fn() => Responses::gateway($transport, overrides: $overrides)->complete($request))->reason)->toBe(ErrorReason::Rejected);
    });

    it('sends the temperature as the same number when it is given', function (): void {
        $request = new Request(Responses::MODEL, [Message::user('Hi.')], 30.0, temperature: 0.3);

        expect(Responses::bodyFor($request)['temperature'])->toBe(0.3)
            ->and(Responses::bodyFor(Responses::request()))->not->toHaveKey('temperature');
    });
});
