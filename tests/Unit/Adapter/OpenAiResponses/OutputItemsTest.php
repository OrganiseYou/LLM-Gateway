<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Adapter\OpenAiResponses\OutputItems;
use OrganiseYou\LlmGateway\Contract\Answer;
use OrganiseYou\LlmGateway\Contract\Message;
use OrganiseYou\LlmGateway\Contract\Role;
use OrganiseYou\LlmGateway\Contract\TextPart;
use OrganiseYou\LlmGateway\Contract\ToolCall;
use OrganiseYou\LlmGateway\Testing\ContractFixture;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Support\Responses;
use OrganiseYou\LlmGateway\Tests\Support\ResponsesFixtures;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

// The opaque part of the Responses adapter (docs/design/adapters.md, 4.4.4; decision G175): the output list of an
// answer, kept as JSON text in one spelling, within the limits of a part, and sent back in place of its message only
// when it is exactly what the adapter keeps and says what the message says.

/**
 * One round and the next: the gateway answers with this response (whole, or as a stream of these chunks), and then
 * sends the message of that answer with a result for each of its calls.
 *
 * @param HttpResponse|list<string> $first
 * @param (callable(Message): Message)|null $alter changes the message before it is sent back
 * @return array{Answer, array<string, mixed>, string} the first answer, and the body of the second request decoded and as text
 */
function responsesRounds(HttpResponse|array $first, ?callable $alter = null): array
{
    $transport = new FakeTransport();
    if ($first instanceof HttpResponse) {
        $transport->willReturn($first);
    } else {
        $transport->willStream(200, [], ...$first);
    }
    $transport->willReturn(Responses::answered());
    $gateway = Responses::gateway($transport);
    $request = Responses::request()->withTools([Responses::lookup()]);

    $answer = $first instanceof HttpResponse ? $gateway->complete($request) : Talk::finishedIn(Talk::events($gateway->stream($request)))->answer;
    $message = $alter === null ? $answer->toMessage() : $alter($answer->toMessage());
    $messages = [...$request->messages, $message];
    foreach ($message->toolCalls as $toolCall) {
        $messages[] = Message::toolResult($toolCall->id, $toolCall->name, 'ok');
    }
    $gateway->complete($request->withMessages($messages));

    return [$answer, Responses::sent($transport, 1), $transport->requests()[1]->body];
}

/**
 * The second request after an assistant message that holds this made part, the text and the calls.
 *
 * @return array<string, mixed>
 */
function responsesSentWithMadePart(string $output, string $text = '', ?ToolCall $call = null): array
{
    $call ??= ToolCall::decoded('call_example01', 'lookup', ['city' => 'Paris'], '{"city":"Paris"}');
    $parts = [Responses::madePart($output, $text, $call)];
    if ($text !== '') {
        $parts[] = new TextPart($text);
    }
    $request = Responses::request(Message::user('Where?'), new Message(Role::Assistant, $parts, [$call]), Message::toolResult($call->id, 'lookup', 'ok'))->withTools([Responses::lookup()]);

    return Responses::bodyFor($request);
}

/**
 * A list of this many reasoning items with an empty summary (two containers each) and one call (one container): with
 * the list itself, 2 * $reasoning + 2 objects and lists.
 *
 * @return list<array<string, mixed>>
 */
function responsesListOfContainers(int $reasoning, bool $oneMore = false): array
{
    $items = [];
    for ($at = 0; $at < $reasoning; $at++) {
        $items[] = ['type' => 'reasoning', 'id' => 'rs_' . $at, 'summary' => $oneMore && $at === 0 ? [['type' => 'summary_text', 'text' => 'x']] : []];
    }
    $items[] = Responses::call();

    return $items;
}

describe('the output list of a whole answer', function (): void {
    it('is kept as the JSON text of the list in one spelling, and goes back as those items, in their order, before the results', function (): void {
        $body = '{"id":"resp_1","status":"completed","model":"example-reasoner-1","output": [ {"type":"reasoning","id":"rs_1","summary":[ ],"encrypted_content":"café\/x"}, {"type":"function_call","id":"fc_1","call_id":"call_1","name":"lookup","arguments":"{\"where\":{}}","status":"completed"} ],"usage":{"input_tokens":3,"output_tokens":2}}';
        [$answer, $sent, $text] = responsesRounds(new HttpResponse(200, [], $body));

        $kept = '[{"type":"reasoning","id":"rs_1","summary":[],"encrypted_content":"café/x"},{"type":"function_call","id":"fc_1","call_id":"call_1","name":"lookup","arguments":"{\"where\":{}}","status":"completed"}]';
        expect($answer->opaque?->data)->toContain(substr((string) json_encode($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1, -1))
            ->and($answer->toolCalls[0]->rawArguments)->toBe('{"where":{}}')
            // An empty list stays a list and an empty object in an argument text stays an object.
            ->and($text)->toContain('"input":[{"type":"message","role":"user","content":"Say hello."},' . substr($kept, 1, -1) . ',{"type":"function_call_output","call_id":"call_1","output":"ok"}]')
            ->and($sent['store'])->toBeFalse();
    });

    it('is kept with a reasoning item, a call or a message with a phase, and not for messages alone', function (array $output, bool $kept): void {
        expect(Responses::answerTo(Responses::answered($output), [], Responses::request()->withTools([Responses::lookup()]))->opaque !== null)->toBe($kept);
    })->with([
        'a reasoning item and a message' => [[Responses::reasoning(), Responses::message()], true],
        'a message with a phase' => [[Responses::message('Hello.', 'msg_1', ['phase' => 'final_answer'])], true],
        'a call' => [[Responses::call()], true],
        'a message and a call after it' => [[Responses::message('One moment.', 'msg_1', ['phase' => 'commentary']), Responses::call()], true],
        'a message without a phase' => [[Responses::message()], false],
        'two messages without a phase' => [[Responses::message('A.'), Responses::message('B.', 'msg_2')], false],
    ]);

    it('is not kept when an item breaks the rule, and the text and the calls are read all the same', function (array $output): void {
        $answer = Responses::answerTo(Responses::answered([...$output, Responses::call()]), [], Responses::request()->withTools([Responses::lookup()]));

        expect($answer->opaque)->toBeNull()
            ->and($answer->toolCalls)->not->toBe([]);
    })->with([
        'an item of another kind' => [[['type' => 'web_search_call', 'id' => 'ws_1', 'status' => 'completed']]],
        'an entry that is no object' => [['text']],
        'a member no page names on a reasoning item' => [[[...Responses::reasoning(), 'extra' => 1]]],
        'a reasoning item without an id' => [[['type' => 'reasoning', 'summary' => []]]],
        'a reasoning item with an empty id' => [[['type' => 'reasoning', 'id' => '', 'summary' => []]]],
        'a summary entry of another type' => [[[...Responses::reasoning(), 'summary' => [['type' => 'other', 'text' => 'x']]]]],
        'a summary entry with another member' => [[[...Responses::reasoning(), 'summary' => [['type' => 'summary_text', 'text' => 'x', 'n' => 1]]]]],
        'encrypted content that is no string' => [[[...Responses::reasoning(), 'encrypted_content' => 7]]],
        'a status that is a number' => [[[...Responses::reasoning(), 'status' => 1]]],
        'reasoning content of another type' => [[[...Responses::reasoning(), 'content' => [['type' => 'summary_text', 'text' => 'x']]]]],
        'annotations that are not empty' => [[Responses::message('Hi.', 'msg_1', ['content' => [['type' => 'output_text', 'text' => 'Hi.', 'annotations' => [['type' => 'url_citation']]]]])]],
        'annotations missing' => [[Responses::message('Hi.', 'msg_1', ['content' => [['type' => 'output_text', 'text' => 'Hi.']]])]],
        'log probabilities that are not empty' => [[Responses::message('Hi.', 'msg_1', ['content' => [['type' => 'output_text', 'text' => 'Hi.', 'annotations' => [], 'logprobs' => [['token' => 'Hi']]]]])]],
        'a content part of another type' => [[Responses::message('Hi.', 'msg_1', ['content' => [['type' => 'input_text', 'text' => 'Hi.']]])]],
        'a message of the user' => [[Responses::message('Hi.', 'msg_1', ['role' => 'user'])]],
        'a phase that is no string' => [[Responses::message('Hi.', 'msg_1', ['phase' => 1])]],
        'a call with a caller' => [[[...Responses::call('{}', 'call_2', id: 'fc_2'), 'caller' => ['type' => 'x']]]],
        'a call with an async that is a string' => [[[...Responses::call('{}', 'call_2', id: 'fc_2'), 'async' => 'yes']]],
        'a call with an empty id' => [[[...Responses::call('{}', 'call_2', id: '')]]],
    ]);

    it('is not kept when an object anywhere, or an argument text, holds a member name twice', function (string $body): void {
        $answer = Responses::answerTo(new HttpResponse(200, [], $body), [], Responses::request()->withTools([Responses::lookup()]));

        expect($answer->opaque)->toBeNull()
            ->and($answer->toolCalls)->toHaveCount(1);
    })->with([
        'an item' => ['{"status":"completed","output":[{"type":"reasoning","id":"rs_1","id":"rs_2","summary":[]},{"type":"function_call","call_id":"call_1","name":"lookup","arguments":"{}"}]}'],
        'an argument text' => ['{"status":"completed","output":[{"type":"function_call","call_id":"call_1","name":"lookup","arguments":"{\"city\":\"Paris\",\"city\":\"Rome\"}"}]}'],
    ]);

    it('keeps a list of 10,000 objects and lists and not one of 10,001, measured as text', function (): void {
        $request = Responses::request()->withTools([Responses::lookup()]);

        $at = Responses::answerTo(Responses::answered(responsesListOfContainers(4999)), [], $request);
        $over = Responses::answerTo(Responses::answered(responsesListOfContainers(4999, true)), [], $request);

        expect($at->opaque)->not->toBeNull()
            ->and($over->opaque)->toBeNull()
            ->and($over->toolCalls)->toHaveCount(1);
    });

    it('keeps no list over 1 MiB, and reads the answer all the same', function (): void {
        $answer = Responses::answerTo(Responses::answered([Responses::reasoning(str_repeat('x', 1_048_576)), Responses::call()]), [], Responses::request()->withTools([Responses::lookup()]));

        expect($answer->opaque)->toBeNull()
            ->and($answer->toolCalls)->toHaveCount(1);
    });

    it('drops a list that holds a credential of the gateway, and keeps the answer', function (): void {
        $answer = Responses::answerTo(Responses::answered([Responses::reasoning('the key is Key-Of-The-Test'), Responses::call()]), [], Responses::request()->withTools([Responses::lookup()]));

        expect($answer->opaque)->toBeNull()
            ->and($answer->toolCalls)->toHaveCount(1);
    });
});

describe('the output list of a stream', function (): void {
    it('is the same part, byte for byte, as the whole answer of the same fixture', function (string $set): void {
        $fixtures = new ResponsesFixtures($set);
        $request = Responses::request()->withTools([Responses::lookup()]);
        $whole = Responses::answerTo($fixtures->answer(ContractFixture::ToolCallWithOpaqueData), [], $request);
        $streamed = Talk::finishedIn(Responses::eventsOf((array) $fixtures->stream(ContractFixture::ToolCallWithOpaqueData), [], $request))->answer;

        expect($whole->opaque)->not->toBeNull()
            ->and($streamed->opaque?->data)->toBe($whole->opaque?->data);
    })->with([ResponsesFixtures::PIECES, ResponsesFixtures::WHOLE_CALLS]);

    it('counts what is kept per kind: a call before a message without a phase still keeps the list', function (): void {
        $events = Responses::eventsOf(Responses::streamOf([Responses::call(), Responses::message('Done.')]), [], Responses::request()->withTools([Responses::lookup()]));
        $text = Responses::eventsOf(Responses::streamOf([Responses::message('Done.'), Responses::message('More.', 'msg_2')]));

        expect(Talk::finishedIn($events)->answer->opaque)->not->toBeNull()
            ->and(Talk::finishedIn($text)->answer->opaque)->toBeNull();
    });

    it('lets the list go at a gap, at a second item for an index, and at an item that breaks the rule, and keeps no later item', function (array $chunks): void {
        $answer = Talk::finishedIn(Responses::eventsOf($chunks, [], Responses::request()->withTools([Responses::lookup()])))->answer;

        expect($answer->opaque)->toBeNull()
            ->and($answer->toolCalls)->not->toBe([]);
    })->with([
        'a gap' => [[
            Responses::event('response.output_item.done', ['output_index' => 0, 'item' => Responses::reasoning()]),
            Responses::event('response.output_item.done', ['output_index' => 2, 'item' => Responses::call()]),
            Responses::event('response.completed', ['response' => Responses::body([])]),
        ]],
        'a second item for an index' => [[
            Responses::event('response.output_item.done', ['output_index' => 0, 'item' => Responses::reasoning()]),
            Responses::event('response.output_item.done', ['output_index' => 0, 'item' => Responses::reasoning('other', 'rs_2')]),
            Responses::event('response.output_item.done', ['output_index' => 1, 'item' => Responses::call()]),
            Responses::event('response.completed', ['response' => Responses::body([])]),
        ]],
        'an item of another kind first' => [[
            Responses::event('response.output_item.done', ['output_index' => 0, 'item' => ['type' => 'web_search_call', 'id' => 'ws_1']]),
            Responses::event('response.output_item.done', ['output_index' => 1, 'item' => Responses::call()]),
            Responses::event('response.completed', ['response' => Responses::body([])]),
        ]],
        'an item without an index' => [[
            Responses::event('response.output_item.done', ['item' => Responses::call()]),
            Responses::event('response.completed', ['response' => Responses::body([])]),
        ]],
        'one item over 1 MiB' => [Responses::streamOf([Responses::reasoning(str_repeat('x', 1_048_576)), Responses::call()])],
    ]);

    it('keeps no list when the last event names another number of items than arrived as done items', function (array $final, bool $kept): void {
        $items = [Responses::reasoning(), Responses::call()];
        $chunks = [
            Responses::event('response.output_item.done', ['output_index' => 0, 'item' => $items[0]]),
            Responses::event('response.output_item.done', ['output_index' => 1, 'item' => $items[1]]),
            Responses::event('response.completed', ['response' => Responses::body($final)]),
        ];
        $answer = Talk::finishedIn(Responses::eventsOf($chunks, [], Responses::request()->withTools([Responses::lookup()])))->answer;

        expect($answer->opaque !== null)->toBe($kept)
            ->and($answer->toolCalls)->toHaveCount(1);
    })->with([
        'the same items' => [[Responses::reasoning(), Responses::call()], true],
        'a trailing item that never had its done event' => [[Responses::reasoning(), Responses::call(), Responses::message('Done.', 'msg_9', ['phase' => 'final_answer'])], false],
        'fewer items' => [[Responses::call()], false],
    ]);

    it('keeps a list of 10,000 objects and lists and not one of 10,001, counted per item', function (): void {
        $request = Responses::request()->withTools([Responses::lookup()]);

        $at = Talk::finishedIn(Responses::eventsOf(Responses::streamOf(responsesListOfContainers(4999)), [], $request))->answer;
        $over = Talk::finishedIn(Responses::eventsOf(Responses::streamOf(responsesListOfContainers(4999, true)), [], $request))->answer;

        expect($at->opaque)->not->toBeNull()
            ->and($over->opaque)->toBeNull()
            ->and($over->toolCalls)->toHaveCount(1);
    });

    it('counts the bytes of the joined list exactly: 1 MiB is kept, one byte more is not', function (): void {
        $item = fn(int $length, string $id): string => '{"type":"reasoning","id":"' . $id . '","summary":[],"encrypted_content":"' . str_repeat('x', $length) . '"}';
        $first = $item(1000, 'rs_1');
        // `[`, the first item, a comma, the second item, `]`.
        $rest = OutputItems::LIMIT_BYTES - 3 - strlen($first) - strlen($item(0, 'rs_2'));

        foreach ([[$rest, true], [$rest + 1, false]] as [$length, $kept]) {
            $pieces = OutputItems::none();
            OutputItems::add($pieces, 0, $first);
            OutputItems::add($pieces, 1, $item($length, 'rs_2'));
            $written = OutputItems::written($pieces);

            expect($written !== null)->toBe($kept, 'a second item of ' . $length . ' bytes of content')
                ->and($written === null ? 0 : strlen($written))->toBe($kept ? OutputItems::LIMIT_BYTES : 0)
                ->and($written === null || OutputItems::kept($written) === $written)->toBeTrue();
        }
    });

    it('counts the objects and lists of the joined list exactly, and keeps nothing after a limit was passed', function (): void {
        $empty = '{"type":"reasoning","id":"rs_1","summary":[]}';
        $pieces = OutputItems::none();
        for ($at = 0; $at < 4999; $at++) {
            OutputItems::add($pieces, $at, $empty);
        }
        // 1 + 2 * 4999 = 9999: one more container is the limit.
        $atTheLimit = $pieces;
        OutputItems::add($atTheLimit, 4999, '{"type":"function_call","call_id":"c","name":"n","arguments":"{}"}');
        $overTheLimit = $pieces;
        OutputItems::add($overTheLimit, 4999, $empty);
        OutputItems::add($overTheLimit, 5000, '{"type":"function_call","call_id":"c","name":"n","arguments":"{}"}');

        expect(OutputItems::written($atTheLimit))->not->toBeNull()
            ->and(OutputItems::written($overTheLimit))->toBeNull();
    });

    it('measures one item as text before it decodes it', function (): void {
        $pieces = OutputItems::none();
        OutputItems::add($pieces, 0, '[' . str_repeat('[', 10_001) . str_repeat(']', 10_001) . ']');

        expect($pieces['open'])->toBeFalse();
    });
});

describe('the output list on the way back', function (): void {
    it('is used when it is the text the adapter keeps and says what the message says', function (): void {
        $output = Responses::json([Responses::reasoning(), Responses::call()]);

        expect(responsesSentWithMadePart($output)['input'][1])->toBe(Responses::reasoning());
    });

    it('is not used, and the message is built from its fields, when it does not agree with the message or is not what the adapter keeps', function (string $output, string $text): void {
        $input = responsesSentWithMadePart($output, $text)['input'];

        expect(array_column($input, 'type'))->toBe(['message', ...($text === '' ? [] : ['message']), 'function_call', 'function_call_output'])
            ->and(array_column($input, 'id'))->toBe([]);
    })->with([
        'another call id' => [Responses::json([Responses::reasoning(), Responses::call('{"city":"Paris"}', 'call_other')]), ''],
        'another name' => [Responses::json([Responses::reasoning(), Responses::call('{"city":"Paris"}', 'call_example01', 'other')]), ''],
        'other arguments' => [Responses::json([Responses::reasoning(), Responses::call('{"city":"Rome"}')]), ''],
        'the arguments in another spelling' => [Responses::json([Responses::reasoning(), Responses::call('{ "city": "Paris" }')]), ''],
        'one call more' => [Responses::json([Responses::reasoning(), Responses::call(), Responses::call('{}', 'call_2', id: 'fc_2')]), ''],
        'no call' => [Responses::json([Responses::reasoning()]), ''],
        'a text the message does not have' => [Responses::json([Responses::message('Other.'), Responses::call()]), ''],
        'another text than the message' => [Responses::json([Responses::message('Other.'), Responses::call()]), 'Mine.'],
        'not in one spelling' => [' ' . Responses::json([Responses::reasoning(), Responses::call()]), ''],
        'an item that breaks the rule' => [Responses::json([[...Responses::reasoning(), 'extra' => true], Responses::call()]), ''],
        'an object, not a list' => [Responses::json(['a' => Responses::call()]), ''],
        'no JSON' => ['[{"type":"reasoning"', ''],
        // Nothing that points at a stored item can reach a request, whoever made the part.
        'an item reference' => [Responses::json([['type' => 'item_reference', 'id' => 'rs_1'], Responses::call()]), ''],
    ]);

    it('is used with a text the message has, cut over several message items', function (): void {
        $output = Responses::json([Responses::message('Mi', 'msg_1', ['phase' => 'commentary']), Responses::message('ne.', 'msg_2'), Responses::call()]);

        expect(array_column(responsesSentWithMadePart($output, 'Mine.')['input'], 'id'))->toBe(['msg_1', 'msg_2', 'fc_example01']);
    });

    it('is used at 10,000 objects and lists and not at 10,001, measured as text before it is decoded', function (): void {
        $at = responsesSentWithMadePart(Responses::json(responsesListOfContainers(4999)))['input'];
        $over = responsesSentWithMadePart(Responses::json(responsesListOfContainers(4999, true)))['input'];

        expect($at)->toHaveCount(1 + 5000 + 1)
            ->and(array_column($over, 'type'))->toBe(['message', 'function_call', 'function_call_output']);
    });

    it('measures the list as text on the way back too: 1 MiB is kept, one byte more is not', function (): void {
        $call = Responses::json(Responses::call());
        $item = fn(int $length): string => '{"type":"reasoning","id":"rs_1","summary":[],"encrypted_content":"' . str_repeat('x', $length) . '"}';
        $length = OutputItems::LIMIT_BYTES - 3 - strlen($call) - strlen($item(0));

        expect(OutputItems::kept('[' . $item($length) . ',' . $call . ']'))->not->toBeNull()
            ->and(OutputItems::kept('[' . $item($length + 1) . ',' . $call . ']'))->toBeNull();
    });

    it('goes back after a stream as after a whole answer', function (): void {
        [$answer, $sent] = responsesRounds(Responses::streamOf([Responses::reasoning(), Responses::call()]));

        expect($answer->opaque)->not->toBeNull()
            ->and(array_column($sent['input'], 'type'))->toBe(['message', 'reasoning', 'function_call', 'function_call_output'])
            ->and($sent['input'][2]['id'])->toBe('fc_example01');
    });
});
