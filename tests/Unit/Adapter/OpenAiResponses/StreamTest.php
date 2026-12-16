<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\FinishReason;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Contract\Stream\StreamFailed;
use OrganiseYou\LlmGateway\Contract\Stream\StreamFinished;
use OrganiseYou\LlmGateway\Contract\Stream\TextDelta;
use OrganiseYou\LlmGateway\Contract\Stream\ToolCallCompleted;
use OrganiseYou\LlmGateway\Contract\Stream\UsageReported;
use OrganiseYou\LlmGateway\Contract\Usage;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Tests\Support\Responses;
use OrganiseYou\LlmGateway\Tests\Support\Talk;

// A stream of the Responses format (docs/design/adapters.md, 4.4.5; decision G177): named events whose data repeats
// the type, four terminal events, `data: [DONE]` read past wherever it comes, both shapes of the error event.

/**
 * The texts of the text events of a stream.
 *
 * @param list<object> $events
 * @return list<string>
 */
function responsesTexts(array $events): array
{
    $texts = [];
    foreach ($events as $event) {
        if ($event instanceof TextDelta) {
            $texts[] = $event->text;
        }
    }

    return $texts;
}

describe('a stream of the Responses format', function (): void {
    it('gives the text in its pieces, the usage once from the last event, and the answer', function (): void {
        $events = Responses::eventsOf(Responses::streamOf([Responses::message('Hello there.')]));
        $finished = Talk::finishedIn($events);

        expect(responsesTexts($events))->toBe(['Hello ', 'there.'])
            ->and(array_values(array_filter($events, fn(object $event): bool => $event instanceof UsageReported)))->toEqual([new UsageReported(new Usage(3, 2))])
            ->and($finished->answer->text)->toBe('Hello there.')
            ->and($finished->answer->finishReason)->toBe(FinishReason::Stop)
            ->and($finished->answer->model)->toBe('example-reasoner-1-2026-01-01');
    });

    it('takes the type of an event from its data, and from the name line when the data has none', function (): void {
        $delta = "event: response.output_text.delta\ndata: {\"output_index\":0,\"delta\":\"Hi.\"}\n\n";
        $named = "event: something.else\ndata: {\"type\":\"response.output_text.delta\",\"output_index\":0,\"delta\":\"Ho.\"}\n\n";
        $done = Responses::event('response.completed', ['response' => Responses::body([Responses::message('Hi.Ho.')])]);

        expect(responsesTexts(Responses::eventsOf([$delta, $named, $done])))->toBe(['Hi.', 'Ho.']);
    });

    it('reads data: [DONE] past wherever it comes, and nothing after the last event', function (): void {
        $stream = Responses::streamOf([Responses::message('Hello.')]);
        $events = Responses::eventsOf([Responses::DONE_LINE, ...$stream, Responses::DONE_LINE, Responses::event('response.output_text.delta', ['output_index' => 0, 'delta' => 'After.']), Responses::event('error', ['code' => 'server_error'])]);

        expect(Talk::finishedIn($events)->answer->text)->toBe('Hello.')
            ->and(responsesTexts($events))->toBe(['Hel', 'lo.']);
    });

    it('fails a stream that ends without its last event, also one with only [DONE], with the text and the calls that arrived', function (array $chunks, string $text, int $calls): void {
        $events = Responses::eventsOf($chunks, [], Responses::request()->withTools([Responses::lookup()]));
        $failed = Talk::failedIn($events);

        expect($failed->error->reason)->toBe(ErrorReason::ProviderError)
            ->and($failed->error->detail)->toBe('the stream ended without its last event')
            ->and($failed->textSoFar)->toBe($text)
            ->and($failed->toolCallsSoFar)->toHaveCount($calls);
    })->with([
        'only [DONE]' => [[Responses::DONE_LINE], '', 0],
        'nothing' => [[": a comment\n\n"], '', 0],
        'text, then [DONE]' => [[...array_slice(Responses::streamOf([Responses::message('Hello.')]), 0, -1), Responses::DONE_LINE], 'Hello.', 0],
        'a call that was done' => [array_slice(Responses::streamOf([Responses::call(), Responses::message('More.')]), 0, -5), '', 1],
    ]);

    it('gives a message item whose text never arrived as deltas as one piece at its done event', function (): void {
        $events = Responses::eventsOf([
            Responses::event('response.output_item.done', ['output_index' => 0, 'item' => Responses::message('Whole.')]),
            Responses::event('response.output_text.delta', ['output_index' => 1, 'delta' => 'Pie']),
            Responses::event('response.output_text.delta', ['output_index' => 1, 'delta' => 'ces.']),
            Responses::event('response.output_item.done', ['output_index' => 1, 'item' => Responses::message('Pieces.', 'msg_2')]),
            Responses::event('response.completed', ['response' => Responses::body([Responses::message('Whole.'), Responses::message('Pieces.', 'msg_2')])]),
        ]);

        expect(responsesTexts($events))->toBe(['Whole.', 'Pie', 'ces.'])
            ->and(Talk::finishedIn($events)->answer->text)->toBe('Whole.Pieces.');
    });

    it('gives a refusal as one piece at the end, and only when no other text arrived', function (): void {
        $refused = Responses::eventsOf(Responses::streamOf([Responses::refusal('I cannot help with that.')]));
        $both = Responses::eventsOf(Responses::streamOf([['type' => 'message', 'id' => 'msg_1', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Partly.', 'annotations' => []], ['type' => 'refusal', 'refusal' => 'No more.']]]]));
        $empty = Responses::eventsOf(Responses::streamOf([Responses::refusal('')]));

        expect(responsesTexts($refused))->toBe(['I cannot help with that.'])
            ->and(Talk::finishedIn($refused)->answer->finishReason)->toBe(FinishReason::Refusal)
            ->and(responsesTexts($both))->toBe(['Par', 'tly.'])
            ->and(Talk::finishedIn($both)->answer->finishReason)->toBe(FinishReason::Refusal)
            // A refusal part without text: an answer that ends as a refusal, not a provider error.
            ->and(responsesTexts($empty))->toBe([])
            ->and(Talk::finishedIn($empty)->answer->finishReason)->toBe(FinishReason::Refusal);
    });

    it('joins the argument pieces per output index, and takes the arguments of the done item when it has them', function (): void {
        $pieces = fn(int $index, string $piece): string => Responses::event('response.function_call_arguments.delta', ['output_index' => $index, 'item_id' => 'fc_' . $index, 'delta' => $piece]);
        $added = fn(int $index, string $callId): string => Responses::event('response.output_item.added', ['output_index' => $index, 'item' => [...Responses::call('', $callId, id: 'fc_' . $index), 'status' => 'in_progress']]);
        $done = fn(int $index, string $callId, ?string $arguments): string => Responses::event('response.output_item.done', ['output_index' => $index, 'item' => [...Responses::call($arguments, $callId, id: 'fc_' . $index)]]);

        $events = Responses::eventsOf([
            $added(0, 'call_a'), $added(1, 'call_b'),
            $pieces(0, '{"city":'), $pieces(1, '{"city":"Ro'), $pieces(0, '"Paris"}'), $pieces(1, 'me"}'),
            $done(0, 'call_a', null), $done(1, 'call_b', '{"city":"Roma"}'),
            Responses::event('response.completed', ['response' => Responses::body([])]),
        ], [], Responses::request()->withTools([Responses::lookup()]));

        $calls = Talk::finishedIn($events)->answer->toolCalls;
        expect(array_map(fn($call): array => [$call->id, $call->arguments], $calls))->toBe([['call_a', ['city' => 'Paris']], ['call_b', ['city' => 'Roma']]]);
    });

    it('completes a call that never had its done event with its item in the last response, or with the pieces that arrived', function (): void {
        $added = Responses::event('response.output_item.added', ['output_index' => 0, 'item' => [...Responses::call(''), 'status' => 'in_progress']]);
        $piece = Responses::event('response.function_call_arguments.delta', ['output_index' => 0, 'delta' => '{"city":"Pa']);

        $fromTheResponse = Responses::eventsOf([$added, $piece, Responses::event('response.completed', ['response' => Responses::body([Responses::call('{"city":"Paris"}')])])]);
        $fromThePieces = Responses::eventsOf([$added, $piece, Responses::event('response.completed', ['response' => Responses::body([])])]);

        expect(Talk::finishedIn($fromTheResponse)->answer->toolCalls[0]->arguments)->toBe(['city' => 'Paris'])
            ->and(Talk::finishedIn($fromThePieces)->answer->toolCalls[0]->rawArguments)->toBe('{"city":"Pa')
            ->and(Talk::finishedIn($fromThePieces)->answer->toolCalls[0]->isReadable())->toBeFalse()
            ->and(array_filter($fromThePieces, fn(object $event): bool => $event instanceof ToolCallCompleted))->toHaveCount(1);
    });

    it('ends an incomplete stream as the whole answer does', function (string $reason, FinishReason $finish, array $output): void {
        $events = Responses::eventsOf(Responses::streamOf($output, 'incomplete', more: ['incomplete_details' => ['reason' => $reason]]));

        expect(Talk::finishedIn($events)->answer->finishReason)->toBe($finish);
    })->with([
        'cut off' => ['max_output_tokens', FinishReason::Length, [Responses::message('Hel')]],
        'withheld' => ['content_filter', FinishReason::ContentFilter, []],
        'another reason, with text' => ['max_messages', FinishReason::Other, [Responses::message('Hel')]],
    ]);

    it('reads the status of an incomplete event without a status as incomplete', function (): void {
        $body = Responses::body([], 'incomplete', ['incomplete_details' => ['reason' => 'content_filter']]);
        unset($body['status']);
        $events = Responses::eventsOf([Responses::event('response.incomplete', ['response' => $body])]);

        expect(Talk::finishedIn($events)->answer->finishReason)->toBe(FinishReason::ContentFilter);
    });

    it('fails an incomplete stream with nothing in it, with the reason as code', function (): void {
        $failed = Talk::failedIn(Responses::eventsOf(Responses::streamOf([], 'incomplete', more: ['incomplete_details' => ['reason' => 'max_messages']])));

        expect($failed->error->reason)->toBe(ErrorReason::ProviderError)
            ->and($failed->error->providerCode)->toBe('max_messages');
    });
});

describe('the errors inside a stream', function (): void {
    it('reads both shapes of the error event, and gives its reason from its code or type, never retried', function (array $data, ErrorReason $reason, ?string $code): void {
        $transport = (new FakeTransport())->willStream(200, [], ...[...array_slice(Responses::streamOf([Responses::message('Hello.')]), 0, 4), Responses::event('error', $data)]);
        $events = Talk::events(Responses::gateway($transport, retry: new RetryPolicy([1.0], 60.0))->stream(Responses::request()));
        $failed = Talk::failedIn($events);

        expect($failed->error->reason)->toBe($reason)
            ->and($failed->error->providerCode)->toBe($code)
            ->and($failed->error->retryAfterSeconds)->toBeNull()
            ->and($failed->textSoFar)->toBe('Hel')
            ->and($transport->requests())->toHaveCount(1);
    })->with([
        'nested, a rate limit by its type' => [['error' => ['type' => 'too_many_requests', 'code' => 'no_capacity', 'message' => 'x', 'param' => null]], ErrorReason::RateLimited, 'no_capacity'],
        'nested, a server error' => [['error' => ['type' => 'server_error', 'code' => null, 'message' => 'x']], ErrorReason::Unavailable, 'server_error'],
        'nested, forbidden' => [['error' => ['type' => 'forbidden', 'message' => 'x']], ErrorReason::CredentialsRejected, 'forbidden'],
        'nested, a user error' => [['error' => ['type' => 'user_error', 'message' => 'x']], ErrorReason::Rejected, 'user_error'],
        'nested, a word not known' => [['error' => ['type' => 'odd_error', 'message' => 'x']], ErrorReason::ProviderError, 'odd_error'],
        'flat, a rate limit' => [['code' => 'rate_limit_exceeded', 'message' => 'x', 'param' => null], ErrorReason::RateLimited, 'rate_limit_exceeded'],
        'flat, slow down' => [['code' => 'slow_down', 'message' => 'x'], ErrorReason::RateLimited, 'slow_down'],
        'flat, a content filter' => [['code' => 'content_filter', 'message' => 'x'], ErrorReason::Rejected, 'content_filter'],
        'flat, an invalid prompt' => [['code' => 'invalid_prompt', 'message' => 'x'], ErrorReason::Rejected, 'invalid_prompt'],
        'flat, no credit' => [['code' => 'insufficient_quota', 'message' => 'x'], ErrorReason::Rejected, 'insufficient_quota'],
        'flat, a spend limit' => [['code' => 'project_spend_limit_exceeded', 'message' => 'x'], ErrorReason::Rejected, 'project_spend_limit_exceeded'],
        'flat, a code that is a number' => [['code' => '500', 'message' => 'x'], ErrorReason::ProviderError, null],
        'flat, no code' => [['message' => 'x'], ErrorReason::ProviderError, null],
    ]);

    it('fails at a failed event with the reason and code of a failed response, after the text and the completed calls', function (string $code, ErrorReason $reason): void {
        $stream = Responses::streamOf([Responses::call(), Responses::message('Hello.')], 'failed', more: ['error' => ['code' => $code, 'message' => 'x']]);
        $failed = Talk::failedIn(Responses::eventsOf($stream, [], Responses::request()->withTools([Responses::lookup()])));

        expect($failed->error->reason)->toBe($reason)
            ->and($failed->error->providerCode)->toBe($code)
            ->and($failed->textSoFar)->toBe('Hello.')
            ->and($failed->toolCallsSoFar)->toHaveCount(1);
    })->with([
        'a server error' => ['server_error', ErrorReason::ProviderError],
        'a refused prompt' => ['invalid_prompt', ErrorReason::Rejected],
    ]);

    it('fails a completed event whose response says it failed, was cancelled or is not finished', function (string $status, ErrorReason $reason): void {
        $events = Responses::eventsOf([Responses::event('response.completed', ['response' => Responses::body([Responses::message()], $status)])]);

        expect(Talk::failedIn($events)->error->reason)->toBe($reason);
    })->with([
        'failed' => ['failed', ErrorReason::ProviderError],
        'cancelled' => ['cancelled', ErrorReason::ProviderError],
        'queued' => ['queued', ErrorReason::ProviderError],
    ]);

    it('ends the stream with the failed event and nothing after it', function (): void {
        $events = Responses::eventsOf([Responses::event('error', ['code' => 'server_error']), ...Responses::streamOf([Responses::message()])]);

        expect($events)->toHaveCount(1)
            ->and($events[0])->toBeInstanceOf(StreamFailed::class)
            ->and(array_filter($events, fn(object $event): bool => $event instanceof StreamFinished))->toBe([]);
    });
});
