<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Contract\Answer;
use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\FinishReason;
use OrganiseYou\LlmGateway\Contract\GatewayException;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Contract\Stream\StreamFailed;
use OrganiseYou\LlmGateway\Contract\Stream\ToolCallCompleted;
use OrganiseYou\LlmGateway\Contract\Stream\ToolCallStarted;
use OrganiseYou\LlmGateway\Contract\ToolCall;
use OrganiseYou\LlmGateway\Contract\Usage;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Support\Responses;
use OrganiseYou\LlmGateway\Tests\Support\Talk;
use OrganiseYou\LlmGateway\Transport\HttpResponse;

// Reading a whole answer of the Responses format (docs/design/adapters.md, 4.4.3; decision G179): the text, the tool
// calls, the finish reason from the status, the usage as given, and the statuses that are no answer.

/**
 * The answer to the plain request with tools, given these output items.
 *
 * @param array<mixed> $output
 * @param array<string, mixed> $more
 */
function responsesAnswerOf(array $output, string $status = 'completed', array $more = []): Answer
{
    return Responses::answerTo(Responses::answered(array_values($output), $status, $more), [], Responses::request()->withTools([Responses::lookup()]));
}

/**
 * The calls of an answer, as id, name, arguments or the reason they cannot be read, and the raw arguments.
 *
 * @param list<ToolCall> $calls
 * @return list<array{string, string, mixed, string}>
 */
function responsesCallsOf(array $calls): array
{
    return array_map(fn(ToolCall $call): array => [$call->id, $call->name, $call->arguments ?? $call->argumentsError, $call->rawArguments], $calls);
}

describe('the text of a whole answer', function (): void {
    it('joins every output_text part of every message item in order, without a separator, and reads output_message too', function (): void {
        $answer = responsesAnswerOf([
            Responses::reasoning(),
            ['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'One, ', 'annotations' => []], ['type' => 'output_text', 'text' => 'two, ']]],
            ['type' => 'web_search_call', 'id' => 'ws_1', 'status' => 'completed'],
            'not an object',
            ['type' => 'output_message', 'id' => 'msg_2', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'three.']]],
        ]);

        expect($answer->text)->toBe('One, two, three.')
            ->and($answer->finishReason)->toBe(FinishReason::Stop);
    });

    it('reads a refusal part as a refusal, its text the answer when there is no other, also with an empty text', function (array $content, string $text): void {
        $answer = responsesAnswerOf([['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'content' => $content]]);

        expect($answer->finishReason)->toBe(FinishReason::Refusal)
            ->and($answer->text)->toBe($text)
            ->and($answer->toolCalls)->toBe([]);
    })->with([
        'with text' => [[['type' => 'refusal', 'refusal' => 'I cannot help with that.']], 'I cannot help with that.'],
        // The part is the sign: a refusal without text is an answer, not a provider error.
        'without text' => [[['type' => 'refusal', 'refusal' => '']], ''],
        'with an output text beside it' => [[['type' => 'output_text', 'text' => 'Partly.'], ['type' => 'refusal', 'refusal' => 'No more.']], 'Partly.'],
    ]);

    it('takes the model that answered, and the request\'s model when the body names none', function (): void {
        expect(responsesAnswerOf([Responses::message()])->model)->toBe('example-reasoner-1-2026-01-01')
            ->and(responsesAnswerOf([Responses::message()], 'completed', ['model' => 7])->model)->toBe(Responses::MODEL);
    });

    it('reads the usage as given, each count only when it is a whole number of 0 or more, and adds nothing up', function (mixed $usage, Usage $read): void {
        expect(responsesAnswerOf([Responses::message()], 'completed', ['usage' => $usage])->usage)->toEqual($read);
    })->with([
        'both' => [['input_tokens' => 3, 'output_tokens' => 2, 'total_tokens' => 99], new Usage(3, 2)],
        'one negative' => [['input_tokens' => -1, 'output_tokens' => 2], new Usage(null, 2)],
        'one a string' => [['input_tokens' => '3', 'output_tokens' => 2], new Usage(null, 2)],
        // The largest whole number: nothing is added to it, so nothing overflows.
        'very large' => [['input_tokens' => PHP_INT_MAX, 'output_tokens' => PHP_INT_MAX], new Usage(PHP_INT_MAX, PHP_INT_MAX)],
        'the field names of chat completions' => [['prompt_tokens' => 3, 'completion_tokens' => 2], new Usage(null, null)],
        'none' => [null, new Usage(null, null)],
    ]);
});

describe('the finish reason of a whole answer', function (): void {
    it('comes from the status, the reason of an incomplete answer, the calls and a refusal part, in that order', function (array $output, string $status, ?string $reason, FinishReason $finish): void {
        $more = $reason === null ? [] : ['incomplete_details' => ['reason' => $reason]];

        expect(responsesAnswerOf($output, $status, $more)->finishReason)->toBe($finish);
    })->with([
        'completed' => [[Responses::message()], 'completed', null, FinishReason::Stop],
        'completed with a call' => [[Responses::call()], 'completed', null, FinishReason::ToolCalls],
        'completed with a call and a refusal' => [[Responses::refusal(), Responses::call()], 'completed', null, FinishReason::ToolCalls],
        'cut off' => [[Responses::message('Hel')], 'incomplete', 'max_output_tokens', FinishReason::Length],
        'cut off with a call' => [[Responses::call('{"city":')], 'incomplete', 'max_output_tokens', FinishReason::Length],
        'cut off without output' => [[], 'incomplete', 'max_output_tokens', FinishReason::Length],
        'withheld' => [[], 'incomplete', 'content_filter', FinishReason::ContentFilter],
        'withheld with a call' => [[Responses::call()], 'incomplete', 'content_filter', FinishReason::ToolCalls],
        'incomplete for another reason, with text' => [[Responses::message('Hel')], 'incomplete', 'max_messages', FinishReason::Other],
        'incomplete without a reason, with text' => [[Responses::message('Hel')], 'incomplete', null, FinishReason::Other],
        'a status not known, with text' => [[Responses::message()], 'paused', null, FinishReason::Other],
        'a refusal' => [[Responses::refusal()], 'completed', null, FinishReason::Refusal],
    ]);

    it('reads an answer without a status as completed', function (): void {
        $body = Responses::body([Responses::message()]);
        unset($body['status']);

        expect(Responses::answerTo(new HttpResponse(200, [], Responses::json($body)))->finishReason)->toBe(FinishReason::Stop);
    });

    it('fails an incomplete answer that holds nothing and gives no reason that explains it, with the reason as code', function (?string $reason, ?string $code): void {
        $more = ['incomplete_details' => $reason === null ? null : ['reason' => $reason]];
        $error = Talk::errorOf(fn() => responsesAnswerOf([], 'incomplete', $more));

        expect($error->reason)->toBe(ErrorReason::ProviderError)
            ->and($error->providerCode)->toBe($code);
    })->with([
        'max_messages' => ['max_messages', 'max_messages'],
        'steered' => ['steered', 'steered'],
        'reasoning_deadline_exceeded' => ['reasoning_deadline_exceeded', 'reasoning_deadline_exceeded'],
        'no reason' => [null, null],
    ]);
});

describe('the statuses that are no answer', function (): void {
    it('fails them under a status of 200, with one attempt and no retry', function (string $status, ?array $error, ErrorReason $reason, ?string $code): void {
        $transport = (new FakeTransport())->willReturn(Responses::answered([], $status, ['error' => $error]));
        $thrown = Talk::errorOf(fn() => Responses::gateway($transport, retry: new RetryPolicy([1.0, 1.0], 60.0))->complete(Responses::request()));

        expect($thrown->reason)->toBe($reason)
            ->and($thrown->providerCode)->toBe($code)
            ->and($thrown->httpStatus)->toBe(200)
            ->and($thrown->attempts)->toBe(1)
            ->and($transport->requests())->toHaveCount(1);
    })->with([
        'failed' => ['failed', ['code' => 'server_error', 'message' => 'The model failed.'], ErrorReason::ProviderError, 'server_error'],
        'failed for a rate limit' => ['failed', ['code' => 'rate_limit_exceeded', 'message' => 'Slow.'], ErrorReason::ProviderError, 'rate_limit_exceeded'],
        'failed for a refused prompt' => ['failed', ['code' => 'invalid_prompt', 'message' => 'No.'], ErrorReason::Rejected, 'invalid_prompt'],
        'failed for a biology policy' => ['failed', ['code' => 'bio_policy', 'message' => 'No.'], ErrorReason::Rejected, 'bio_policy'],
        'failed for a misalignment policy' => ['failed', ['code' => 'misalignment_policy_violation', 'message' => 'No.'], ErrorReason::Rejected, 'misalignment_policy_violation'],
        'failed without an error' => ['failed', null, ErrorReason::ProviderError, null],
        'cancelled' => ['cancelled', null, ErrorReason::ProviderError, 'cancelled'],
        'in progress' => ['in_progress', null, ErrorReason::ProviderError, null],
        'queued' => ['queued', null, ErrorReason::ProviderError, null],
    ]);

    it('fails a body that is no JSON object, and an error object beside no output, with the code of the error', function (string $body, ?string $code): void {
        $error = Talk::errorOf(fn() => Responses::answerTo(new HttpResponse(200, [], $body)));

        expect($error->reason)->toBe(ErrorReason::ProviderError)
            ->and($error->providerCode)->toBe($code);
    })->with([
        'a list' => ['[1,2]', null],
        'no JSON' => ['Hello.', null],
        'an error and no output' => ['{"error":{"code":"server_error","message":"x"},"output":[]}', 'server_error'],
        'an error and an output that is no list' => ['{"error":{"type":"server_error"},"output":{"a":1}}', 'server_error'],
        'nothing' => ['{}', null],
    ]);

    it('reads an answer beside an error object that is empty or null', function (): void {
        expect(responsesAnswerOf([Responses::message()], 'completed', ['error' => []])->text)->toBe('Hello.')
            ->and(responsesAnswerOf([Responses::message()], 'completed', ['error' => null])->text)->toBe('Hello.');
    });
});

describe('the tool calls of an answer, whole and streamed', function (): void {
    /**
     * The calls a whole answer and a stream make of the same items, each arriving whole in its done event.
     *
     * @param array<array<string, mixed>> $items
     * @return array{list<array{string, string, mixed, string}>|string, list<array{string, string, mixed, string}>|string}
     */
    function responsesBothReadings(array $items): array
    {
        $request = Responses::request()->withTools([Responses::lookup()]);
        try {
            $whole = responsesCallsOf(Responses::answerTo(Responses::answered($items), [], $request)->toolCalls);
        } catch (GatewayException $error) {
            $whole = $error->reason->value . ': ' . $error->detail;
        }
        $events = Responses::eventsOf(Responses::streamOf($items, argumentsInPieces: false), [], $request);
        $last = $events[count($events) - 1];
        $streamed = $last instanceof StreamFailed
            ? $last->error->reason->value . ': ' . $last->error->detail
            : responsesCallsOf(Talk::finishedIn($events)->answer->toolCalls);

        return [$whole, $streamed];
    }

    it('reads every odd shape of a call the same way in a whole answer and in a stream', function (array $items, mixed $expected): void {
        [$whole, $streamed] = responsesBothReadings($items);

        expect($whole)->toBe($expected)
            ->and($streamed)->toBe($expected);
    })->with([
        'a plain call' => [[Responses::call()], [['call_example01', 'lookup', ['city' => 'Paris'], '{"city":"Paris"}']]],
        'arguments as an object' => [[Responses::call(['city' => 'Paris'])], [['call_example01', 'lookup', ['city' => 'Paris'], '{"city":"Paris"}']]],
        'arguments as an empty object' => [[Responses::call([])], [['call_example01', 'lookup', [], '{}']]],
        'arguments as a number' => [[Responses::call(5)], [['call_example01', 'lookup', 'the arguments are not a JSON object', '5']]],
        'arguments as a list' => [[Responses::call('[1,2]')], [['call_example01', 'lookup', 'the arguments are not a JSON object', '[1,2]']]],
        'arguments with numbered names' => [[Responses::call('{"0":"a","1":"b"}')], [['call_example01', 'lookup', 'the names of the arguments are the numbers of a list', '{"0":"a","1":"b"}']]],
        'arguments null' => [[Responses::call(null)], [['call_example01', 'lookup', 'the arguments are not a JSON object', '']]],
        'no call id' => [[Responses::call('{}', null)], [['call_0', 'lookup', [], '{}']]],
        'an empty call id' => [[Responses::call('{}', '')], [['call_0', 'lookup', [], '{}']]],
        'a call id that is a number' => [[[...Responses::call('{}'), 'call_id' => 7]], [['call_0', 'lookup', [], '{}']]],
        'a free id that another call has' => [[Responses::call('{}', null), Responses::call('{}', 'call_1', id: 'fc_2'), Responses::call('{}', null, id: 'fc_3')], [['call_0', 'lookup', [], '{}'], ['call_1', 'lookup', [], '{}'], ['call_2', 'lookup', [], '{}']]],
        'a server id an earlier call took' => [[Responses::call('{}', null), Responses::call('{}', 'call_0', id: 'fc_2')], [['call_0', 'lookup', [], '{}'], ['call_0_2', 'lookup', [], '{}']]],
        'a free id taken by an earlier call' => [[Responses::call('{}', 'call_1'), Responses::call('{}', null, id: 'fc_2')], [['call_1', 'lookup', [], '{}'], ['call_1_2', 'lookup', [], '{}']]],
        'no name' => [[Responses::call('{}', 'call_1', null)], 'provider_error: a tool call of the answer names no tool'],
        'an empty name' => [[Responses::call('{}', 'call_1', '')], 'provider_error: a tool call of the answer names no tool'],
        'a message beside the call' => [[Responses::message('One moment.'), Responses::call()], [['call_example01', 'lookup', ['city' => 'Paris'], '{"city":"Paris"}']]],
    ]);

    it('gives many calls without an id each its own id, as many as there are, without walking the answer again per call', function (): void {
        $items = [];
        for ($at = 0; $at < 2000; $at++) {
            // Every third call has an id the server gave, which a free id must not take.
            $items[] = Responses::call('{}', $at % 3 === 0 ? 'call_' . ($at + 1) : null, id: 'fc_' . $at);
        }

        [$whole, $streamed] = responsesBothReadings($items);
        $ids = is_array($whole) ? array_column($whole, 0) : [];

        expect($ids)->toHaveCount(2000)
            ->and(array_unique($ids))->toHaveCount(2000)
            ->and($streamed)->toBe($whole);
    });

    it('announces a streamed call at its added event only with the server\'s id and name, otherwise at its done event', function (): void {
        $withId = Responses::eventsOf(Responses::streamOf([Responses::call()]));
        $withoutId = Responses::eventsOf(Responses::streamOf([Responses::call('{"city":"Paris"}', null)], argumentsInPieces: false));

        $order = fn(array $events): array => array_values(array_map(fn(object $event): string => $event::class, array_filter($events, fn(object $event): bool => $event instanceof ToolCallStarted || $event instanceof ToolCallCompleted)));

        expect($order($withId))->toBe([ToolCallStarted::class, ToolCallCompleted::class])
            ->and($withId[0])->toBeInstanceOf(ToolCallStarted::class)
            ->and($order($withoutId))->toBe([ToolCallStarted::class, ToolCallCompleted::class])
            ->and(array_values(array_filter($withoutId, fn(object $event): bool => $event instanceof ToolCallStarted))[0]->id)->toBe('call_0');
    });

    it('places a streamed call by its output index, not by the moment it first appears, as the whole answer does', function (?string $firstId, bool $kept): void {
        $first = Responses::call('{"city":"Paris"}', $firstId, 'lookup', 'fc_a');
        $second = Responses::call('{"city":"Rome"}', 'call_b', 'lookup', 'fc_b');
        $request = Responses::request()->withTools([Responses::lookup()]);

        // The first call's added item has no id and no name; the second, whole, arrives before the first is done.
        $chunks = [
            Responses::event('response.output_item.added', ['output_index' => 0, 'item' => ['type' => 'function_call', 'id' => 'fc_a', 'arguments' => '', 'status' => 'in_progress']]),
            Responses::event('response.output_item.added', ['output_index' => 1, 'item' => [...$second, 'arguments' => '', 'status' => 'in_progress']]),
            Responses::event('response.function_call_arguments.delta', ['output_index' => 1, 'item_id' => 'fc_b', 'delta' => '{"city":"Rome"}']),
            Responses::event('response.output_item.done', ['output_index' => 1, 'item' => $second]),
            Responses::event('response.function_call_arguments.delta', ['output_index' => 0, 'item_id' => 'fc_a', 'delta' => '{"city":"Paris"}']),
            Responses::event('response.output_item.done', ['output_index' => 0, 'item' => $first]),
            Responses::event('response.completed', ['response' => Responses::body([$first, $second])]),
        ];

        $whole = Responses::answerTo(Responses::answered([$first, $second]), [], $request);
        $events = Responses::eventsOf($chunks, [], $request);
        $streamed = Talk::finishedIn($events)->answer;
        $announced = array_values(array_map(fn(ToolCallStarted $event): array => [$event->index, $event->id], array_filter($events, fn(object $event): bool => $event instanceof ToolCallStarted)));

        expect(responsesCallsOf($streamed->toolCalls))->toBe(responsesCallsOf($whole->toolCalls))
            ->and(array_column(responsesCallsOf($whole->toolCalls), 0))->toBe([$firstId ?? 'call_0', 'call_b'])
            ->and($announced)->toBe([[0, $firstId ?? 'call_0'], [1, 'call_b']])
            ->and($whole->opaque !== null)->toBe($kept)
            ->and($streamed->opaque?->data)->toBe($whole->opaque?->data);
    })->with([
        'the first call has a server id' => ['call_a', true],
        // Without its server id the first call is no item that is kept, in both readings.
        'the first call has none' => [null, false],
    ]);

    it('gives a server id that an earlier call took a suffix, in both readings, and keeps no list that would no longer agree', function (): void {
        $items = [Responses::call('{"city":"Paris"}', null, id: 'fc_1'), Responses::call('{"city":"Rome"}', 'call_0', id: 'fc_2')];
        $request = Responses::request()->withTools([Responses::lookup()]);

        $whole = Responses::answerTo(Responses::answered($items), [], $request);
        $streamed = Talk::finishedIn(Responses::eventsOf(Responses::streamOf($items, argumentsInPieces: false), [], $request))->answer;

        expect(array_column(responsesCallsOf($whole->toolCalls), 0))->toBe(['call_0', 'call_0_2'])
            ->and(array_column(responsesCallsOf($streamed->toolCalls), 0))->toBe(['call_0', 'call_0_2'])
            ->and($whole->opaque)->toBeNull()
            ->and($streamed->opaque)->toBeNull();

        // The call goes back from its neutral fields, and its result names the same suffixed id.
        $transport = (new FakeTransport())->willReturn(Responses::answered());
        $message = $whole->toMessage();
        $results = array_map(fn(ToolCall $call): OrganiseYou\LlmGateway\Contract\Message => OrganiseYou\LlmGateway\Contract\Message::toolResult($call->id, $call->name, 'ok'), $message->toolCalls);
        Responses::gateway($transport)->complete($request->withMessages([...$request->messages, $message, ...$results]));
        $input = Responses::sent($transport)['input'];

        expect(array_column($input, 'call_id'))->toBe(['call_0', 'call_0_2', 'call_0', 'call_0_2'])
            ->and(array_column($input, 'type'))->toBe(['message', 'function_call', 'function_call', 'function_call_output', 'function_call_output']);
    });
});
