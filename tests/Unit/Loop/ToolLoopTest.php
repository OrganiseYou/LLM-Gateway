<?php

declare(strict_types=1);

use OrganiseYou\LlmGateway\Adapter\Shared\StructuredOutputEmulation;
use OrganiseYou\LlmGateway\Contract\Answer;
use OrganiseYou\LlmGateway\Contract\Capabilities;
use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\FinishReason;
use OrganiseYou\LlmGateway\Contract\Gateway;
use OrganiseYou\LlmGateway\Contract\GatewayException;
use OrganiseYou\LlmGateway\Contract\JsonSchema;
use OrganiseYou\LlmGateway\Contract\Message;
use OrganiseYou\LlmGateway\Contract\OpaquePart;
use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\ResponseFormat;
use OrganiseYou\LlmGateway\Contract\Role;
use OrganiseYou\LlmGateway\Contract\Stream\StreamFailed;
use OrganiseYou\LlmGateway\Contract\Stream\StreamFinished;
use OrganiseYou\LlmGateway\Contract\Stream\TextDelta;
use OrganiseYou\LlmGateway\Contract\Stream\ToolCallCompleted;
use OrganiseYou\LlmGateway\Contract\Stream\ToolCallStarted;
use OrganiseYou\LlmGateway\Contract\Stream\UsageReported;
use OrganiseYou\LlmGateway\Contract\StructuredIssue;
use OrganiseYou\LlmGateway\Contract\StructuredIssueKind;
use OrganiseYou\LlmGateway\Contract\StructuredResult;
use OrganiseYou\LlmGateway\Contract\Support;
use OrganiseYou\LlmGateway\Contract\ToolCall;
use OrganiseYou\LlmGateway\Contract\ToolChoice;
use OrganiseYou\LlmGateway\Contract\ToolChoiceMode;
use OrganiseYou\LlmGateway\Contract\ToolDefinition;
use OrganiseYou\LlmGateway\Contract\Usage;
use OrganiseYou\LlmGateway\Contract\WrongUse;
use OrganiseYou\LlmGateway\Loop\LoopEvent;
use OrganiseYou\LlmGateway\Loop\LoopFinished;
use OrganiseYou\LlmGateway\Loop\LoopLimits;
use OrganiseYou\LlmGateway\Loop\LoopResult;
use OrganiseYou\LlmGateway\Loop\LoopStatus;
use OrganiseYou\LlmGateway\Loop\RoundFinished;
use OrganiseYou\LlmGateway\Loop\RoundKind;
use OrganiseYou\LlmGateway\Loop\RoundStarted;
use OrganiseYou\LlmGateway\Loop\RoundText;
use OrganiseYou\LlmGateway\Loop\ToolCallRequested;
use OrganiseYou\LlmGateway\Loop\ToolLoop;
use OrganiseYou\LlmGateway\Loop\ToolResult;
use OrganiseYou\LlmGateway\Loop\ToolResultReady;
use OrganiseYou\LlmGateway\Loop\ToolResultSource;
use OrganiseYou\LlmGateway\Testing\FakeGateway;
use OrganiseYou\LlmGateway\Tests\Support\ScriptedExecutor;

// LG-22: the tool loop, on the fake gateway only. Design: docs/design/loop.md, section 11 names these tests.

const LOOP_CITY_SCHEMA = '{"type":"object","properties":{"city":{"type":"string"}},"required":["city"]}';

function loopTool(string $name = 'lookup'): ToolDefinition
{
    return new ToolDefinition($name, 'Looks something up.', JsonSchema::fromJson('{"type":"object"}'));
}

function loopFormat(string $schema = LOOP_CITY_SCHEMA): ResponseFormat
{
    return new ResponseFormat(JsonSchema::fromJson($schema), 'trip', 'The city of the trip.');
}

/**
 * @param list<ToolDefinition>|null $tools null: the one tool "lookup"
 * @param list<Message>|null $messages null: one user message
 */
function loopRequest(
    ?array $tools = null,
    ?ResponseFormat $format = null,
    ?ToolChoice $choice = null,
    ?float $temperature = null,
    ?string $traceId = 'trace-1',
    ?array $messages = null,
): Request {
    return new Request(
        'model-a',
        $messages ?? [Message::user('Plan my trip.')],
        30.0,
        $tools ?? [loopTool()],
        $choice ?? ToolChoice::auto(),
        $format,
        null,
        $temperature,
        $traceId,
    );
}

/**
 * @param array<string, mixed> $arguments
 */
function loopCall(string $id, string $name = 'lookup', array $arguments = ['city' => 'Paris']): ToolCall
{
    return ToolCall::decoded($id, $name, $arguments, (string) json_encode($arguments));
}

function loopAnswer(
    string $text,
    FinishReason $finish = FinishReason::Stop,
    ?Usage $usage = null,
    ?OpaquePart $opaque = null,
    string $traceId = 'trace-1',
    int $attempts = 1,
    ToolCall ...$calls,
): Answer {
    return new Answer($text, null, array_values($calls), $finish, 'model-a', $usage ?? new Usage(null, null), 5, $attempts, $traceId, $opaque);
}

function loopCapabilities(
    Support $tools = Support::Native,
    Support $forced = Support::Native,
    Support $structured = Support::Native,
    Support $both = Support::Native,
    Support $temperature = Support::Native,
): Capabilities {
    return new Capabilities($tools, $forced, $tools, $structured, $both, Support::Native, Support::Native, null, $temperature);
}

function loopLimits(int $rounds = 10, int $toolCalls = 10): LoopLimits
{
    return new LoopLimits($rounds, $toolCalls);
}

/**
 * Reads every event, and checks that the keys count up from 0 and that the last event, and only that one, is a
 * LoopFinished.
 *
 * @param iterable<int, LoopEvent> $run
 * @return list<LoopEvent>
 */
function loopEvents(iterable $run): array
{
    $events = [];
    foreach ($run as $key => $event) {
        expect($key)->toBe(count($events));
        $events[] = $event;
    }

    $finished = array_values(array_filter($events, static fn(LoopEvent $event): bool => $event instanceof LoopFinished));
    expect($finished)->toHaveCount(1)
        ->and($events[count($events) - 1])->toBeInstanceOf(LoopFinished::class);

    return $events;
}

/**
 * @param list<LoopEvent> $events
 */
function loopResultOf(array $events): LoopResult
{
    $last = $events[count($events) - 1];
    if (! $last instanceof LoopFinished) {
        throw new LogicException('The run did not end with its last event.');
    }

    return $last->result;
}

/**
 * The short class names of the events.
 *
 * @param list<LoopEvent> $events
 * @return list<string>
 */
function loopShape(array $events): array
{
    return array_map(static fn(LoopEvent $event): string => (new ReflectionClass($event))->getShortName(), $events);
}

/**
 * Every event as plain words, with the RoundText events left out: what must be the same streamed and not.
 *
 * @param list<LoopEvent> $events
 * @return list<string>
 */
function loopWithoutText(array $events): array
{
    $plain = [];
    foreach ($events as $event) {
        $plain[] = match (true) {
            $event instanceof RoundStarted => 'started ' . $event->round . ' ' . $event->kind->value,
            $event instanceof RoundFinished => 'finished ' . $event->round . ' ' . $event->answer->text . ' ' . count($event->answer->toolCalls),
            $event instanceof ToolCallRequested => 'requested ' . $event->round . ' ' . $event->call->id,
            $event instanceof ToolResultReady => 'ready ' . $event->round . ' ' . $event->call->id . ' ' . $event->source->value . ' ' . $event->result->text,
            $event instanceof LoopFinished => 'end ' . $event->result->status->value . ' ' . $event->result->rounds . ' ' . $event->result->toolCalls,
            default => null,
        };
    }

    return array_values(array_filter($plain, static fn(?string $line): bool => $line !== null));
}

/**
 * The joined text of the RoundText events of one round.
 *
 * @param list<LoopEvent> $events
 */
function loopTextOfRound(array $events, int $round): string
{
    $text = '';
    foreach ($events as $event) {
        if ($event instanceof RoundText && $event->round === $round) {
            $text .= $event->text;
        }
    }

    return $text;
}

/**
 * The kind of every round, in order.
 *
 * @param list<LoopEvent> $events
 * @return list<string>
 */
function loopKinds(array $events): array
{
    $kinds = [];
    foreach ($events as $event) {
        if ($event instanceof RoundStarted) {
            $kinds[] = $event->kind->value;
        }
    }

    return $kinds;
}

/**
 * The answer of every round, in order.
 *
 * @param list<LoopEvent> $events
 * @return list<Answer>
 */
function loopAnswers(array $events): array
{
    $answers = [];
    foreach ($events as $event) {
        if ($event instanceof RoundFinished) {
            $answers[] = $event->answer;
        }
    }

    return $answers;
}

/**
 * The results the events say the model got, as "id: source".
 *
 * @param list<LoopEvent> $events
 * @return list<string>
 */
function loopSources(array $events): array
{
    $sources = [];
    foreach ($events as $event) {
        if ($event instanceof ToolResultReady) {
            $sources[] = $event->call->id . ': ' . $event->source->value;
        }
    }

    return $sources;
}

/**
 * The text of the tool message for this call in a transcript; null when it has none.
 *
 * @param list<Message> $messages
 */
function loopToolMessage(array $messages, string $callId): ?string
{
    foreach ($messages as $message) {
        if ($message->role === Role::Tool && $message->toolCallId === $callId) {
            return $message->text();
        }
    }

    return null;
}

/**
 * Fails when a tool call of an assistant message has no tool message after it, before the next assistant message.
 *
 * @param list<Message> $messages
 */
function expectEveryCallAnswered(array $messages): void
{
    $open = [];
    foreach ($messages as $message) {
        if ($message->role === Role::Assistant) {
            expect($open)->toBe([], 'a tool call has no tool message before the next assistant message');
            foreach ($message->toolCalls as $call) {
                $open[$call->id] = true;
            }
        } elseif ($message->role === Role::Tool) {
            unset($open[(string) $message->toolCallId]);
        }
    }

    expect($open)->toBe([], 'a tool call has no tool message');
}

describe('an answer without tools', function (): void {
    it('ends answered after one round, with the events of one round and the answer in the transcript', function (): void {
        $fake = (new FakeGateway())->willAnswerText('Paris is lovely in spring.');
        $executor = new ScriptedExecutor();
        $request = loopRequest(tools: []);

        $events = loopEvents((new ToolLoop($fake))->run($request, $executor, loopLimits()));
        $result = loopResultOf($events);

        expect(loopShape($events))->toBe(['RoundStarted', 'RoundText', 'RoundFinished', 'LoopFinished'])
            ->and($result->status)->toBe(LoopStatus::Answered)
            ->and($result->rounds)->toBe(1)
            ->and($result->toolCalls)->toBe(0)
            ->and($result->structured)->toBeNull()
            ->and($result->error)->toBeNull()
            ->and($result->answer?->text)->toBe('Paris is lovely in spring.')
            ->and($result->messages)->toEqual([Message::user('Plan my trip.'), Message::assistant('Paris is lovely in spring.')])
            ->and($executor->calls)->toBe([])
            ->and($fake->requests())->toHaveCount(1);

        $started = $events[0];
        expect($started)->toBeInstanceOf(RoundStarted::class);
        if ($started instanceof RoundStarted) {
            expect($started->round)->toBe(1)
                ->and($started->kind)->toBe(RoundKind::Tools)
                ->and($started->request)->toBe($fake->requests()[0]);
        }
    });

    it('gives the same result through complete()', function (): void {
        $fake = (new FakeGateway())->willAnswerText('Paris.');

        $result = (new ToolLoop($fake))->complete(loopRequest(tools: []), new ScriptedExecutor(), loopLimits());

        expect($result->status)->toBe(LoopStatus::Answered)
            ->and($result->answer?->text)->toBe('Paris.');
    });

    it('sends nothing before the caller iterates', function (): void {
        $fake = (new FakeGateway())->willAnswerText('Paris.');

        $loop = new ToolLoop($fake);
        $loop->run(loopRequest(), new ScriptedExecutor(), loopLimits());
        $loop->stream(loopRequest(), new ScriptedExecutor(), loopLimits());

        expect($fake->requests())->toBe([])
            ->and($fake->remaining())->toBe(1);
    });

    it('gives no RoundText for an answer without text, and ends answered when it was cut off without a format', function (): void {
        $fake = (new FakeGateway())->willAnswer(loopAnswer('', FinishReason::Length));

        $events = loopEvents((new ToolLoop($fake))->run(loopRequest(), new ScriptedExecutor(), loopLimits()));
        $result = loopResultOf($events);

        expect(loopShape($events))->toBe(['RoundStarted', 'RoundFinished', 'LoopFinished'])
            ->and($result->status)->toBe(LoopStatus::Answered)
            ->and($result->answer?->finishReason)->toBe(FinishReason::Length)
            ->and($result->messages)->toEqual([Message::user('Plan my trip.')]);
    });
});

describe('two rounds', function (): void {
    it('hands the call to the executor and sends back the answer from toMessage() with its opaque part and the tool message', function (): void {
        $call = loopCall('call-1');
        $first = loopAnswer('', FinishReason::ToolCalls, null, new OpaquePart('opaque-data-1'), 'trace-1', 1, $call);
        $fake = (new FakeGateway())->willAnswer($first)->willAnswerText('It is sunny in Paris.');
        $executor = new ScriptedExecutor(['lookup' => ToolResult::success('sunny, 21 degrees')]);

        $events = loopEvents((new ToolLoop($fake))->run(loopRequest(), $executor, loopLimits()));
        $result = loopResultOf($events);
        $second = $fake->requests()[1];

        expect($result->status)->toBe(LoopStatus::Answered)
            ->and($result->rounds)->toBe(2)
            ->and($result->toolCalls)->toBe(1)
            ->and($executor->calls)->toBe([$call])
            ->and($second->messages)->toHaveCount(3)
            ->and($second->messages[1])->toEqual($first->toMessage())
            ->and($second->messages[1]->parts)->toContainEqual(new OpaquePart('opaque-data-1'))
            ->and($second->messages[2])->toEqual(Message::toolResult('call-1', 'lookup', 'sunny, 21 degrees'))
            ->and($result->messages)->toEqual([...$second->messages, Message::assistant('It is sunny in Paris.')])
            ->and(loopShape($events))->toBe([
                'RoundStarted', 'RoundFinished', 'ToolCallRequested', 'ToolResultReady',
                'RoundStarted', 'RoundText', 'RoundFinished', 'LoopFinished',
            ]);

        $ready = $events[3];
        expect($ready)->toBeInstanceOf(ToolResultReady::class);
        if ($ready instanceof ToolResultReady) {
            expect($ready->round)->toBe(1)
                ->and($ready->call)->toBe($call)
                ->and($ready->result)->toEqual(ToolResult::success('sunny, 21 degrees'))
                ->and($ready->source)->toBe(ToolResultSource::Executor);
        }
    });

    it('sends the error text of a result the executor marks as an error, and goes on', function (): void {
        $fake = (new FakeGateway())->willCallTools(loopCall('call-1'))->willAnswerText('I could not find it.');
        $executor = new ScriptedExecutor(['lookup' => ToolResult::error('no such city')]);

        $events = loopEvents((new ToolLoop($fake))->run(loopRequest(), $executor, loopLimits()));

        expect(loopResultOf($events)->status)->toBe(LoopStatus::Answered)
            ->and(loopToolMessage($fake->requests()[1]->messages, 'call-1'))->toBe('no such city')
            ->and(loopSources($events))->toBe(['call-1: executor']);
    });
});

it('runs parallel calls one after another in their order, and sends all their results in one further request', function (): void {
    $fake = (new FakeGateway())
        ->willCallTools(loopCall('call-1'), loopCall('call-2', 'weather'))
        ->willAnswerText('Paris, and sunny.');
    $executor = new ScriptedExecutor(['lookup' => ToolResult::success('Paris'), 'weather' => ToolResult::success('sunny')]);

    $result = (new ToolLoop($fake))->complete(loopRequest(tools: [loopTool(), loopTool('weather')]), $executor, loopLimits());
    $second = $fake->requests()[1];

    expect($result->status)->toBe(LoopStatus::Answered)
        ->and($result->toolCalls)->toBe(2)
        ->and(array_map(static fn(ToolCall $call): string => $call->id, $executor->calls))->toBe(['call-1', 'call-2'])
        ->and($fake->requests())->toHaveCount(2)
        ->and($second->messages)->toHaveCount(4)
        ->and($second->messages[2])->toEqual(Message::toolResult('call-1', 'lookup', 'Paris'))
        ->and($second->messages[3])->toEqual(Message::toolResult('call-2', 'weather', 'sunny'));
});

describe('a limit is reached', function (): void {
    it('ends at the round limit with a status, not an exception, and the transcript ends with the tool message', function (): void {
        $fake = (new FakeGateway())->willCallTools(loopCall('call-1'))->willAnswerText('never asked for');
        $executor = new ScriptedExecutor();

        $result = (new ToolLoop($fake))->complete(loopRequest(), $executor, loopLimits(rounds: 1));

        expect($result->status)->toBe(LoopStatus::RoundLimit)
            ->and($result->rounds)->toBe(1)
            ->and($result->toolCalls)->toBe(1)
            ->and($result->structured)->toBeNull()
            ->and($fake->requests())->toHaveCount(1)
            ->and($fake->remaining())->toBe(1)
            ->and($result->messages[count($result->messages) - 1]->role)->toBe(Role::Tool)
            ->and($result->messages[count($result->messages) - 1]->toolCallId)->toBe('call-1');
        expectEveryCallAnswered($result->messages);
    });

    it('ends at the tool-call limit: the calls beyond it are not run, every call has its tool message, and nothing more is sent', function (): void {
        $fake = (new FakeGateway())->willCallTools(loopCall('call-1'), loopCall('call-2'), loopCall('call-3', 'nope'))->willAnswerText('never asked for');
        $executor = new ScriptedExecutor();

        $events = loopEvents((new ToolLoop($fake))->stream(loopRequest(), $executor, loopLimits(toolCalls: 1)));
        $result = loopResultOf($events);

        expect($result->status)->toBe(LoopStatus::ToolCallLimit)
            ->and($result->toolCalls)->toBe(1)
            ->and($result->rounds)->toBe(1)
            ->and($executor->calls)->toHaveCount(1)
            ->and($executor->calls[0]->id)->toBe('call-1')
            ->and($fake->requests())->toHaveCount(1)
            ->and(loopSources($events))->toBe(['call-1: executor', 'call-2: not_run', 'call-3: not_run'])
            ->and(loopToolMessage($result->messages, 'call-2'))->toBe(ToolLoop::NOT_RUN_LIMIT)
            ->and(loopToolMessage($result->messages, 'call-3'))->toBe(ToolLoop::NOT_RUN_LIMIT)
            ->and($result->messages[count($result->messages) - 1]->role)->toBe(Role::Tool);
        expectEveryCallAnswered($result->messages);
    });

    it('counts the tool calls over the rounds, and does not count unknown or unreadable ones', function (): void {
        $fake = (new FakeGateway())
            ->willCallTools(loopCall('call-1'), loopCall('call-2', 'nope'), ToolCall::unreadable('call-3', 'lookup', 'not JSON', '{'))
            ->willCallTools(loopCall('call-4'), loopCall('call-5'))
            ->willAnswerText('never asked for');
        $executor = new ScriptedExecutor();

        $result = (new ToolLoop($fake))->complete(loopRequest(), $executor, loopLimits(toolCalls: 2));

        expect($result->status)->toBe(LoopStatus::ToolCallLimit)
            ->and($result->toolCalls)->toBe(2)
            ->and(array_map(static fn(ToolCall $call): string => $call->id, $executor->calls))->toBe(['call-1', 'call-4'])
            ->and(loopToolMessage($result->messages, 'call-5'))->toBe(ToolLoop::NOT_RUN_LIMIT)
            ->and($fake->requests())->toHaveCount(2);
    });

    it('needs both limits, at least 1 each', function (int $rounds, int $toolCalls): void {
        expect(fn() => new LoopLimits($rounds, $toolCalls))->toThrow(InvalidArgumentException::class);
    })->with([
        'no rounds' => [0, 1],
        'negative rounds' => [-1, 1],
        'no tool calls' => [1, 0],
        'negative tool calls' => [1, -3],
    ]);
});

describe('an executor that throws', function (): void {
    it('gives the model a fixed text, copies nothing of the exception anywhere, and goes on', function (): void {
        $fake = (new FakeGateway())->willCallTools(loopCall('call-1'))->willAnswerText('The lookup failed, sorry.');
        $executor = new ScriptedExecutor(['lookup' => new RuntimeException('connection to db failed with ' . LEAK_MARKER)]);

        $events = loopEvents((new ToolLoop($fake))->run(loopRequest(), $executor, loopLimits()));
        $result = loopResultOf($events);

        expect($result->status)->toBe(LoopStatus::Answered)
            ->and($result->toolCalls)->toBe(1)
            ->and(loopSources($events))->toBe(['call-1: executor_failed'])
            ->and(loopToolMessage($result->messages, 'call-1'))->toBe(ToolLoop::TOOL_FAILED)
            ->and(loopToolMessage($fake->requests()[1]->messages, 'call-1'))->toBe(ToolLoop::TOOL_FAILED);

        foreach ($events as $event) {
            expectNoMarker(valueForms($event));
        }
        expectNoMarker(valueForms($result));
        foreach ($fake->requests() as $request) {
            expectNoMarker(valueForms($request));
        }
    });

    it('catches a gateway exception of the executor too', function (): void {
        $fake = (new FakeGateway())->willCallTools(loopCall('call-1'))->willAnswerText('done');
        $executor = new ScriptedExecutor(['lookup' => new GatewayException(ErrorReason::Timeout, 'trace-tool')]);

        $result = (new ToolLoop($fake))->complete(loopRequest(), $executor, loopLimits());

        expect($result->status)->toBe(LoopStatus::Answered)
            ->and(loopToolMessage($result->messages, 'call-1'))->toBe(ToolLoop::TOOL_FAILED);
    });

    it('lets an \Error pass: it is a fault in code', function (): void {
        $fake = (new FakeGateway())->willCallTools(loopCall('call-1'))->willAnswerText('never asked for');
        $executor = new ScriptedExecutor(['lookup' => new Error('broken tool code')]);

        expect(fn() => (new ToolLoop($fake))->complete(loopRequest(), $executor, loopLimits()))
            ->toThrow(Error::class, 'broken tool code');
        expect($fake->requests())->toHaveCount(1);
    });
});

describe('a call the loop cannot hand to the executor', function (): void {
    it('tells the model the tool names for an unknown or an empty name, without calling the executor, and goes on', function (): void {
        $fake = (new FakeGateway())->willCallTools(loopCall('call-1', 'nope'), loopCall('call-2', ''))->willAnswerText('Sorry.');
        $executor = new ScriptedExecutor();
        $request = loopRequest(tools: [loopTool(), loopTool('weather')]);

        $events = loopEvents((new ToolLoop($fake))->run($request, $executor, loopLimits()));
        $result = loopResultOf($events);
        $expected = sprintf(ToolLoop::UNKNOWN_TOOL, 'lookup, weather');

        expect($result->status)->toBe(LoopStatus::Answered)
            ->and($result->rounds)->toBe(2)
            ->and($result->toolCalls)->toBe(0)
            ->and($executor->calls)->toBe([])
            ->and($expected)->toBe('There is no tool with this name. Call one of these tools: lookup, weather.')
            ->and(loopSources($events))->toBe(['call-1: unknown_tool', 'call-2: unknown_tool'])
            ->and(loopToolMessage($fake->requests()[1]->messages, 'call-1'))->toBe($expected)
            ->and(loopToolMessage($fake->requests()[1]->messages, 'call-2'))->toBe($expected);
    });

    it('says there are no tools when the request has none', function (): void {
        $fake = (new FakeGateway())->willCallTools(loopCall('call-1'))->willAnswerText('Sorry.');

        $result = (new ToolLoop($fake))->complete(loopRequest(tools: []), new ScriptedExecutor(), loopLimits());

        expect(loopToolMessage($result->messages, 'call-1'))->toBe(ToolLoop::NO_TOOLS);
    });

    it('gives the model the reason for arguments that could not be read, also for a call that went back as an empty input (LR-17)', function (): void {
        $call = ToolCall::unreadable('call-1', 'lookup', 'the arguments are not JSON: Syntax error', '{"city": "Par');
        $fake = (new FakeGateway())->willCallTools($call)->willCallTools(loopCall('call-2'))->willAnswerText('Paris.');
        $executor = new ScriptedExecutor();

        $events = loopEvents((new ToolLoop($fake))->run(loopRequest(), $executor, loopLimits()));
        $result = loopResultOf($events);
        $expected = 'The arguments of this call could not be read (the arguments are not JSON: Syntax error). Call the tool again with arguments that are one JSON object matching its schema.';

        expect($result->status)->toBe(LoopStatus::Answered)
            ->and($result->rounds)->toBe(3)
            ->and(loopSources($events))->toBe(['call-1: unreadable_arguments', 'call-2: executor'])
            ->and(array_map(static fn(ToolCall $call): string => $call->id, $executor->calls))->toBe(['call-2'])
            ->and(loopToolMessage($fake->requests()[1]->messages, 'call-1'))->toBe($expected)
            ->and($fake->requests()[1]->messages[1]->toolCalls)->toBe([$call]);
    });

    it('gives a fixed reason when the adapter wrote one that is not valid UTF-8, after a call already ran, and ends with every call answered', function (): void {
        $fake = (new FakeGateway())
            ->willCallTools(loopCall('c1'), ToolCall::unreadable('c2', 'lookup', "\xFF", '{'))
            ->willAnswerText('Done.');
        $executor = new ScriptedExecutor();

        $events = loopEvents((new ToolLoop($fake))->run(loopRequest(), $executor, loopLimits()));
        $result = loopResultOf($events);

        expect($result->status)->toBe(LoopStatus::Answered)
            ->and(loopShape($events)[count($events) - 1])->toBe('LoopFinished')
            ->and(array_map(static fn(ToolCall $call): string => $call->id, $executor->calls))->toBe(['c1'])
            ->and(loopSources($events))->toBe(['c1: executor', 'c2: unreadable_arguments'])
            ->and(loopToolMessage($result->messages, 'c2'))->toBe(sprintf(ToolLoop::UNREADABLE_ARGUMENTS, 'the reason is not valid text'));
        expectEveryCallAnswered($result->messages);
    });
});

describe('streamed and not streamed', function (): void {
    it('give the same events apart from RoundText, and per round the same text', function (): void {
        $call = loopCall('call-1');
        $first = loopAnswer('Let me look that up.', FinishReason::ToolCalls, new Usage(4, 3), null, 'trace-1', 1, $call);
        $second = loopAnswer('It is sunny in Paris.', FinishReason::Stop, new Usage(9, 5));

        $plain = (new FakeGateway())->willAnswer($first)->willAnswer($second);
        $streamed = (new FakeGateway())
            ->willStream(
                new TextDelta('Let me '),
                new TextDelta('look that '),
                new TextDelta('up.'),
                new ToolCallStarted(0, 'call-1', 'lookup'),
                new ToolCallCompleted(0, $call),
                new UsageReported(new Usage(4, 3)),
                new StreamFinished($first),
            )
            ->willStream(new TextDelta('It is '), new TextDelta('sunny in Paris.'), new StreamFinished($second));

        $notStreamedEvents = loopEvents((new ToolLoop($plain))->run(loopRequest(), new ScriptedExecutor(), loopLimits()));
        $streamedEvents = loopEvents((new ToolLoop($streamed))->stream(loopRequest(), new ScriptedExecutor(), loopLimits()));

        $texts = static fn(array $events): int => count(array_filter($events, static fn(LoopEvent $event): bool => $event instanceof RoundText));

        expect(loopWithoutText($streamedEvents))->toBe(loopWithoutText($notStreamedEvents))
            ->and(loopWithoutText($streamedEvents))->toHaveCount(7)
            ->and($texts($notStreamedEvents))->toBe(2)
            ->and($texts($streamedEvents))->toBe(5)
            ->and(loopTextOfRound($streamedEvents, 1))->toBe('Let me look that up.')
            ->and(loopTextOfRound($notStreamedEvents, 1))->toBe('Let me look that up.')
            ->and(loopTextOfRound($streamedEvents, 2))->toBe('It is sunny in Paris.')
            ->and(loopTextOfRound($notStreamedEvents, 2))->toBe('It is sunny in Paris.')
            ->and(loopResultOf($streamedEvents))->toEqual(loopResultOf($notStreamedEvents))
            ->and($streamed->requests())->toEqual($plain->requests());
    });

    it('gives the text that arrived before a stream failed, then the end', function (): void {
        $error = new GatewayException(ErrorReason::Unavailable, 'trace-1', 503);
        $fake = (new FakeGateway())->willStream(new TextDelta('Partly'), new StreamFailed($error, 'Partly', []));

        $events = loopEvents((new ToolLoop($fake))->stream(loopRequest(), new ScriptedExecutor(), loopLimits()));
        $result = loopResultOf($events);

        expect(loopShape($events))->toBe(['RoundStarted', 'RoundText', 'LoopFinished'])
            ->and($result->status)->toBe(LoopStatus::Failed)
            ->and($result->error?->reason)->toBe(ErrorReason::Unavailable)
            ->and($result->answer)->toBeNull()
            ->and($result->messages)->toEqual([Message::user('Plan my trip.')]);
    });

    it('refuses a gateway whose stream ends without a finished or a failed event', function (): void {
        $fake = new FakeGateway();
        $broken = new class ($fake) implements Gateway {
            public function __construct(private readonly FakeGateway $fake) {}

            public function complete(Request $request): Answer
            {
                return $this->fake->complete($request);
            }

            public function stream(Request $request): iterable
            {
                return [new TextDelta('half')];
            }

            public function models(float $timeoutSeconds, ?string $traceId = null): array
            {
                return $this->fake->models($timeoutSeconds, $traceId);
            }

            public function capabilities(string $model): Capabilities
            {
                return $this->fake->capabilities($model);
            }

            public function check(string $model, float $timeoutSeconds, ?string $traceId = null): \OrganiseYou\LlmGateway\Contract\ConnectionReport
            {
                return $this->fake->check($model, $timeoutSeconds, $traceId);
            }
        };

        expect(fn() => loopEvents((new ToolLoop($broken))->stream(loopRequest(), new ScriptedExecutor(), loopLimits())))
            ->toThrow(WrongUse::class);
    });
});

describe('a refusal and withheld output', function (): void {
    it('ends refused or content filtered with the answer, and leaves out an empty one', function (FinishReason $finish, string $text, LoopStatus $status, int $messages): void {
        $fake = (new FakeGateway())->willCallTools(loopCall('call-1'))->willAnswer(loopAnswer($text, $finish));

        $result = (new ToolLoop($fake))->complete(loopRequest(), new ScriptedExecutor(), loopLimits());

        expect($result->status)->toBe($status)
            ->and($result->answer?->finishReason)->toBe($finish)
            ->and($result->structured)->toBeNull()
            ->and($result->rounds)->toBe(2)
            ->and($result->messages)->toHaveCount($messages);
        expectEveryCallAnswered($result->messages);
    })->with([
        'refused with text' => [FinishReason::Refusal, 'I will not help with that.', LoopStatus::Refused, 4],
        'refused without text' => [FinishReason::Refusal, '', LoopStatus::Refused, 3],
        'withheld with text' => [FinishReason::ContentFilter, 'Part of the', LoopStatus::ContentFiltered, 4],
        'withheld without text' => [FinishReason::ContentFilter, '', LoopStatus::ContentFiltered, 3],
    ]);

    it('ends refused with a structured format too, without a structured result', function (): void {
        $fake = (new FakeGateway())->willAnswer(loopAnswer('No.', FinishReason::Refusal));

        $result = (new ToolLoop($fake))->complete(loopRequest(format: loopFormat()), new ScriptedExecutor(), loopLimits());

        expect($result->status)->toBe(LoopStatus::Refused)
            ->and($result->structured)->toBeNull();
    });

    it('runs no tool call of a refused answer, and still gives each one its tool message', function (): void {
        $fake = (new FakeGateway())->willAnswer(loopAnswer('No.', FinishReason::Refusal, null, null, 'trace-1', 1, loopCall('call-1')));
        $executor = new ScriptedExecutor();

        $events = loopEvents((new ToolLoop($fake))->run(loopRequest(), $executor, loopLimits()));
        $result = loopResultOf($events);

        expect($result->status)->toBe(LoopStatus::Refused)
            ->and($executor->calls)->toBe([])
            ->and(loopSources($events))->toBe(['call-1: not_run'])
            ->and(loopToolMessage($result->messages, 'call-1'))->toBe(ToolLoop::NOT_RUN_ENDED);
        expectEveryCallAnswered($result->messages);
    });
});

describe('a failure of the gateway', function (): void {
    it('ends failed with the error and the transcript of the rounds before, and throws nothing', function (bool $streamed): void {
        $error = new GatewayException(ErrorReason::RateLimited, 'trace-1', 429, null, 20, 1);
        $fake = (new FakeGateway())->willCallTools(loopCall('call-1'))->willFail($error);
        $loop = new ToolLoop($fake);

        $events = loopEvents($streamed
            ? $loop->stream(loopRequest(), new ScriptedExecutor(), loopLimits())
            : $loop->run(loopRequest(), new ScriptedExecutor(), loopLimits()));
        $result = loopResultOf($events);

        expect($result->status)->toBe(LoopStatus::Failed)
            ->and($result->error)->toBe($error)
            ->and($result->rounds)->toBe(2)
            ->and($result->toolCalls)->toBe(1)
            ->and($result->answer?->toolCalls)->toHaveCount(1)
            ->and($result->messages)->toHaveCount(3)
            ->and($result->messages[2]->toolCallId)->toBe('call-1')
            ->and(array_slice(loopShape($events), -2))->toBe(['RoundStarted', 'LoopFinished']);
    })->with(['not streamed' => [false], 'streamed' => [true]]);

    it('has no answer when the first round fails', function (): void {
        $fake = (new FakeGateway())->willFail(new GatewayException(ErrorReason::CredentialsRejected, 'trace-1', 401));

        $result = (new ToolLoop($fake))->complete(loopRequest(), new ScriptedExecutor(), loopLimits());

        expect($result->status)->toBe(LoopStatus::Failed)
            ->and($result->answer)->toBeNull()
            ->and($result->rounds)->toBe(1)
            ->and($result->usage)->toEqual(new Usage(null, null))
            ->and($result->messages)->toEqual([Message::user('Plan my trip.')]);
    });
});

describe('a structured answer in the request', function (): void {
    it('is answered with a usable result, and only the final answer has one (G53)', function (): void {
        $fake = (new FakeGateway())->willCallTools(loopCall('call-1'))->willAnswerText('{"city":"Paris"}');

        $events = loopEvents((new ToolLoop($fake))->run(loopRequest(format: loopFormat()), new ScriptedExecutor(), loopLimits()));
        $result = loopResultOf($events);
        $answers = loopAnswers($events);

        expect($result->status)->toBe(LoopStatus::Answered)
            ->and($result->structured?->isUsable())->toBeTrue()
            ->and($result->structured?->data)->toBe(['city' => 'Paris'])
            ->and($result->rounds)->toBe(2)
            ->and($answers)->toHaveCount(2)
            ->and($answers[0]->structured)->toBeNull()
            ->and($answers[1]->structured?->isUsable())->toBeTrue()
            ->and($fake->requests()[0]->responseFormat)->toEqual(loopFormat())
            ->and($fake->requests()[1]->responseFormat)->toEqual(loopFormat())
            ->and(loopKinds($events))->toBe(['tools', 'tools']);
    });

    it('ends structured_unusable with the reasons for an answer that does not match, and returns it', function (): void {
        $fake = (new FakeGateway())->willAnswerText('{"city":3}');

        $result = (new ToolLoop($fake))->complete(loopRequest(tools: [], format: loopFormat()), new ScriptedExecutor(), loopLimits());

        expect($result->status)->toBe(LoopStatus::StructuredUnusable)
            ->and($result->structured?->isUsable())->toBeFalse()
            ->and($result->structured?->reasons())->not->toBe([])
            ->and($result->error)->toBeNull()
            ->and($result->messages[count($result->messages) - 1])->toEqual(Message::assistant('{"city":3}'));
    });

    it('ends structured_unusable for a check that went over its limits, not with an exception (G52)', function (): void {
        $format = loopFormat('{"type":"object","properties":{"next":{"allOf":[{"$ref":"#"},{"$ref":"#"}]}}}');
        $text = str_repeat('{"next":', 30) . '{}' . str_repeat('}', 30);
        $fake = (new FakeGateway())->willAnswerText($text);

        $result = (new ToolLoop($fake))->complete(loopRequest(tools: [], format: $format), new ScriptedExecutor(), loopLimits());

        expect($result->status)->toBe(LoopStatus::StructuredUnusable)
            ->and($result->structured?->reasons())->toBe(['/: could not be checked against the schema within the limits of one check']);
    });

    it('ends structured_unusable for an answer cut off at the token limit', function (): void {
        $fake = (new FakeGateway())->willAnswer(loopAnswer('{"city":"Pa', FinishReason::Length));

        $result = (new ToolLoop($fake))->complete(loopRequest(tools: [], format: loopFormat()), new ScriptedExecutor(), loopLimits());

        expect($result->status)->toBe(LoopStatus::StructuredUnusable)
            ->and($result->structured?->issues[0]->kind)->toBe(StructuredIssueKind::CutOff);
    });
});

describe('a structured answer after the tools', function (): void {
    it('asks for it with a forced call where that is native, and reads it from the call (row a)', function (): void {
        $fake = (new FakeGateway())
            ->withCapabilities(loopCapabilities(both: Support::None))
            ->willCallTools(loopCall('call-1'))
            ->willAnswerText('I have what I need.')
            ->willCallTools(ToolCall::decoded('call-9', 'trip', ['city' => 'Paris'], '{"city":"Paris"}'));
        $executor = new ScriptedExecutor();
        $request = loopRequest(format: loopFormat());

        $events = loopEvents((new ToolLoop($fake))->run($request, $executor, loopLimits()));
        $result = loopResultOf($events);
        [$first, $second, $third] = $fake->requests();

        expect($result->status)->toBe(LoopStatus::Answered)
            ->and($result->rounds)->toBe(3)
            ->and($result->toolCalls)->toBe(1)
            ->and($result->structured?->data)->toBe(['city' => 'Paris'])
            ->and($first->responseFormat)->toBeNull()
            ->and($second->responseFormat)->toBeNull()
            ->and($third->responseFormat)->toBeNull()
            ->and($third->tools)->toEqual([loopTool(), new ToolDefinition('trip', 'The city of the trip.', loopFormat()->schema)])
            ->and($third->toolChoice)->toEqual(ToolChoice::tool('trip'))
            ->and($third->messages[count($third->messages) - 1])->toEqual(Message::user(ToolLoop::FINAL_ANSWER_PROMPT))
            ->and($third->messages[count($third->messages) - 2])->toEqual(Message::assistant('I have what I need.'))
            ->and(loopToolMessage($result->messages, 'call-9'))->toBe(ToolLoop::STRUCTURED_RECEIVED)
            ->and($result->messages[count($result->messages) - 1])->toEqual(Message::toolResult('call-9', 'trip', ToolLoop::STRUCTURED_RECEIVED))
            ->and($result->messages)->toEqual([...$third->messages, $result->answer?->toMessage(), Message::toolResult('call-9', 'trip', ToolLoop::STRUCTURED_RECEIVED)])
            ->and($result->messages[count($result->messages) - 3])->toEqual(Message::user(ToolLoop::FINAL_ANSWER_PROMPT))
            ->and(loopSources($events))->toBe(['call-1: executor'])
            ->and(array_slice(loopShape($events), -3))->toBe(['RoundStarted', 'RoundFinished', 'LoopFinished']);

        expect(loopKinds($events))->toBe(['tools', 'tools', 'structured_answer']);
        expectEveryCallAnswered($result->messages);
    });

    it('reads a forced call whose arguments do not match as unusable, and does not run another call of that answer', function (): void {
        $fake = (new FakeGateway())
            ->withCapabilities(loopCapabilities(both: Support::None))
            ->willAnswerText('Done.')
            ->willCallTools(ToolCall::decoded('call-9', 'trip', ['town' => 'Paris'], '{"town":"Paris"}'), loopCall('call-10'));
        $executor = new ScriptedExecutor();

        $events = loopEvents((new ToolLoop($fake))->run(loopRequest(format: loopFormat()), $executor, loopLimits()));
        $result = loopResultOf($events);

        expect($result->status)->toBe(LoopStatus::StructuredUnusable)
            ->and($result->structured?->data)->toBe(['town' => 'Paris'])
            ->and($executor->calls)->toBe([])
            ->and(loopSources($events))->toBe(['call-10: not_run'])
            ->and(loopToolMessage($result->messages, 'call-10'))->toBe(ToolLoop::NOT_RUN_FINAL)
            ->and(loopToolMessage($result->messages, 'call-9'))->toBe(ToolLoop::STRUCTURED_RECEIVED);
        expectEveryCallAnswered($result->messages);
    });

    it('checks the text when the forced round brings no call of that name', function (): void {
        $fake = (new FakeGateway())
            ->withCapabilities(loopCapabilities(both: Support::None))
            ->willAnswerText('Done.')
            ->willAnswerText('Paris, I think.');

        $result = (new ToolLoop($fake))->complete(loopRequest(format: loopFormat()), new ScriptedExecutor(), loopLimits());

        expect($result->status)->toBe(LoopStatus::StructuredUnusable)
            ->and($result->structured?->issues[0]->kind)->toBe(StructuredIssueKind::NotJson);
    });

    it('asks with the response format and no tools where a forced call is not available (row b)', function (): void {
        $fake = (new FakeGateway())
            ->withCapabilities(loopCapabilities(forced: Support::None, both: Support::None))
            ->willCallTools(loopCall('call-1'))
            ->willAnswerText('Done.')
            ->willAnswerText('{"city":"Paris"}');

        $result = (new ToolLoop($fake))->complete(loopRequest(format: loopFormat()), new ScriptedExecutor(), loopLimits());
        $third = $fake->requests()[2];

        expect($result->status)->toBe(LoopStatus::Answered)
            ->and($result->structured?->data)->toBe(['city' => 'Paris'])
            ->and($third->tools)->toBe([])
            ->and($third->toolChoice->mode)->toBe(ToolChoiceMode::Auto)
            ->and($third->responseFormat)->toEqual(loopFormat())
            ->and($third->messages[count($third->messages) - 1])->toEqual(Message::user(ToolLoop::FINAL_ANSWER_PROMPT))
            ->and($result->messages)->toEqual([...$third->messages, Message::assistant('{"city":"Paris"}')]);
    });

    it('gives every call of a refused forced round, the helper call too, a not-run tool message and its events (G153)', function (): void {
        $helper = ToolCall::decoded('call-9', 'trip', ['city' => 'Paris'], '{"city":"Paris"}');
        $fake = (new FakeGateway())
            ->withCapabilities(loopCapabilities(both: Support::None))
            ->willAnswerText('Done.')
            ->willAnswer(loopAnswer('I will not answer that.', FinishReason::Refusal, null, null, 'trace-1', 1, $helper, loopCall('call-10')));
        $executor = new ScriptedExecutor();

        $events = loopEvents((new ToolLoop($fake))->run(loopRequest(format: loopFormat()), $executor, loopLimits()));
        $result = loopResultOf($events);

        expect($result->status)->toBe(LoopStatus::Refused)
            ->and($result->structured)->toBeNull()
            ->and($executor->calls)->toBe([])
            ->and(loopKinds($events))->toBe(['tools', 'structured_answer'])
            ->and(loopSources($events))->toBe(['call-9: not_run', 'call-10: not_run'])
            ->and(loopToolMessage($result->messages, 'call-9'))->toBe(ToolLoop::NOT_RUN_ENDED)
            ->and(loopToolMessage($result->messages, 'call-10'))->toBe(ToolLoop::NOT_RUN_ENDED)
            ->and($result->messages[count($result->messages) - 4])->toEqual(Message::user(ToolLoop::FINAL_ANSWER_PROMPT));
        expectEveryCallAnswered($result->messages);
    });

    it('reads an answer with tool calls in the format round as not JSON, and runs none of them (row b)', function (): void {
        $fake = (new FakeGateway())
            ->withCapabilities(loopCapabilities(forced: Support::None, both: Support::None))
            ->willAnswerText('Done.')
            ->willCallTools(loopCall('call-2'));
        $executor = new ScriptedExecutor();

        $events = loopEvents((new ToolLoop($fake))->run(loopRequest(format: loopFormat()), $executor, loopLimits()));
        $result = loopResultOf($events);

        expect($result->status)->toBe(LoopStatus::StructuredUnusable)
            ->and($result->structured?->reasons())->toBe(['not JSON: the model called a tool instead of giving the structured answer'])
            ->and($executor->calls)->toBe([])
            ->and(loopToolMessage($result->messages, 'call-2'))->toBe(ToolLoop::NOT_RUN_FINAL);
        expectEveryCallAnswered($result->messages);
    });

    it('asks with the instructions and checks the text itself where nothing else is available (row d)', function (): void {
        $fake = (new FakeGateway())
            ->withCapabilities(loopCapabilities(forced: Support::None, structured: Support::None, both: Support::None))
            ->willCallTools(loopCall('call-1'))
            ->willAnswerText('Done.')
            ->willAnswerText('{"city":"Paris"}');

        $result = (new ToolLoop($fake))->complete(loopRequest(format: loopFormat()), new ScriptedExecutor(), loopLimits());
        $third = $fake->requests()[2];

        expect($result->status)->toBe(LoopStatus::Answered)
            ->and($result->structured?->data)->toBe(['city' => 'Paris'])
            ->and($third->tools)->toBe([])
            ->and($third->responseFormat)->toBeNull()
            ->and($third->messages[count($third->messages) - 1])->toEqual(Message::user((new StructuredOutputEmulation())->instructions(loopFormat())))
            ->and($result->messages)->toEqual([...$third->messages, Message::assistant('{"city":"Paris"}')]);
        expectEveryCallAnswered($result->messages);
    });

    it('asks in the first round with the instructions after the leading system messages when there are no tools (row d)', function (): void {
        $fake = (new FakeGateway())
            ->withCapabilities(loopCapabilities(tools: Support::None, forced: Support::None, structured: Support::None, both: Support::None))
            ->willAnswerText('{"city":3}');
        $messages = [Message::system('Be brief.'), Message::system('Be kind.'), Message::user('Where to?')];

        $events = loopEvents((new ToolLoop($fake))->run(loopRequest(tools: [], format: loopFormat(), messages: $messages), new ScriptedExecutor(), loopLimits()));
        $result = loopResultOf($events);
        $sent = $fake->requests()[0];

        expect($result->status)->toBe(LoopStatus::StructuredUnusable)
            ->and($result->rounds)->toBe(1)
            ->and($result->structured?->data)->toBe(['city' => 3])
            ->and($sent->responseFormat)->toBeNull()
            ->and($sent->messages)->toEqual([
                Message::system('Be brief.'),
                Message::system('Be kind.'),
                Message::system((new StructuredOutputEmulation())->instructions(loopFormat())),
                Message::user('Where to?'),
            ])
            ->and($events[0] instanceof RoundStarted ? $events[0]->kind : null)->toBe(RoundKind::StructuredAnswer)
            ->and($result->messages)->toEqual([...$sent->messages, Message::assistant('{"city":3}')])
            ->and($result->messages[2])->toEqual(Message::system((new StructuredOutputEmulation())->instructions(loopFormat())));
    });

    it('puts the instructions first when there is no system message', function (): void {
        $fake = (new FakeGateway())
            ->withCapabilities(loopCapabilities(tools: Support::None, forced: Support::None, structured: Support::None, both: Support::None))
            ->willAnswerText('{"city":"Paris"}');

        $result = (new ToolLoop($fake))->complete(loopRequest(tools: [], format: loopFormat()), new ScriptedExecutor(), loopLimits());

        expect($result->status)->toBe(LoopStatus::Answered)
            ->and($fake->requests()[0]->messages[0])->toEqual(Message::system((new StructuredOutputEmulation())->instructions(loopFormat())))
            ->and($fake->requests()[0]->messages[1])->toEqual(Message::user('Plan my trip.'));
    });

    it('asks with an emulated forced call where neither a native one nor structured output is there (row c)', function (): void {
        $fake = (new FakeGateway())
            ->withCapabilities(loopCapabilities(forced: Support::Emulated, structured: Support::None, both: Support::None))
            ->willAnswerText('Done.')
            ->willCallTools(ToolCall::decoded('call-9', 'trip', ['city' => 'Paris'], '{"city":"Paris"}'));

        $result = (new ToolLoop($fake))->complete(loopRequest(format: loopFormat()), new ScriptedExecutor(), loopLimits());

        expect($result->status)->toBe(LoopStatus::Answered)
            ->and($fake->requests()[1]->toolChoice)->toEqual(ToolChoice::tool('trip'));
    });

    it('counts the structured round as a round: without one left it ends at the round limit with the final answer', function (): void {
        $fake = (new FakeGateway())
            ->withCapabilities(loopCapabilities(both: Support::None))
            ->willCallTools(loopCall('call-1'))
            ->willAnswerText('Done.');

        $result = (new ToolLoop($fake))->complete(loopRequest(format: loopFormat()), new ScriptedExecutor(), loopLimits(rounds: 2));

        expect($result->status)->toBe(LoopStatus::RoundLimit)
            ->and($result->structured)->toBeNull()
            ->and($result->answer?->text)->toBe('Done.')
            ->and($result->messages[count($result->messages) - 1])->toEqual(Message::assistant('Done.'))
            ->and($fake->requests())->toHaveCount(2);
    });

    it('ends failed with the trace id and the attempts of the answer when the schema cannot be used', function (): void {
        $fake = (new FakeGateway())
            ->withCapabilities(loopCapabilities(tools: Support::None, forced: Support::None, structured: Support::None, both: Support::None))
            ->willAnswer(loopAnswer('{"city":"Paris"}', FinishReason::Stop, null, null, 'answer-trace-7', 3));
        $format = loopFormat('{"type":"object","$ref":"#"}');

        $result = (new ToolLoop($fake))->complete(loopRequest(tools: [], format: $format, traceId: null), new ScriptedExecutor(), loopLimits());

        expect($result->status)->toBe(LoopStatus::Failed)
            ->and($result->error?->reason)->toBe(ErrorReason::Rejected)
            ->and($result->error?->traceId)->toBe('answer-trace-7')
            ->and($result->error?->attempts)->toBe(3)
            ->and($result->answer?->traceId)->toBe('answer-trace-7')
            ->and($result->messages)->toEqual([Message::user('Plan my trip.')]);
    });
});

describe('the tool choice (G144, G150)', function (): void {
    it('never sends a required or a named choice where a forced call is not available', function (): void {
        $fake = (new FakeGateway())
            ->withCapabilities(loopCapabilities(forced: Support::None, both: Support::None))
            ->willCallTools(loopCall('call-1'))
            ->willAnswerText('Done.')
            ->willAnswerText('{"city":"Paris"}');

        (new ToolLoop($fake))->complete(loopRequest(format: loopFormat()), new ScriptedExecutor(), loopLimits());

        $modes = array_map(static fn(Request $request): ToolChoiceMode => $request->toolChoice->mode, $fake->requests());
        expect($modes)->toHaveCount(3)
            ->and($modes)->not->toContain(ToolChoiceMode::Required)
            ->and($modes)->not->toContain(ToolChoiceMode::Tool);
    });

    it('sends a forced choice of the caller in the first round only, and auto after', function (ToolChoice $choice): void {
        $fake = (new FakeGateway())->willCallTools(loopCall('call-1'))->willCallTools(loopCall('call-2'))->willAnswerText('Done.');

        (new ToolLoop($fake))->complete(loopRequest(choice: $choice), new ScriptedExecutor(), loopLimits());

        expect(array_map(static fn(Request $request): ToolChoice => $request->toolChoice, $fake->requests()))
            ->toEqual([$choice, ToolChoice::auto(), ToolChoice::auto()]);
    })->with([
        'required' => [ToolChoice::required()],
        'named' => [ToolChoice::tool('lookup')],
    ]);

    it('keeps a choice of auto or none in every round', function (ToolChoice $choice): void {
        $fake = (new FakeGateway())->willCallTools(loopCall('call-1'))->willAnswerText('Done.');

        (new ToolLoop($fake))->complete(loopRequest(choice: $choice), new ScriptedExecutor(), loopLimits());

        expect(array_map(static fn(Request $request): ToolChoice => $request->toolChoice, $fake->requests()))->toEqual([$choice, $choice]);
    })->with([
        'auto' => [ToolChoice::auto()],
        'none' => [ToolChoice::none()],
    ]);

    it('changes nothing of the request but the messages, the tool choice, the tools and the format', function (): void {
        $fake = (new FakeGateway())
            ->withCapabilities(loopCapabilities(both: Support::None))
            ->willCallTools(loopCall('call-1'))
            ->willAnswerText('Done.')
            ->willCallTools(ToolCall::decoded('call-9', 'trip', ['city' => 'Paris'], '{"city":"Paris"}'));
        $request = new Request('model-a', [Message::user('Go.')], 12.5, [loopTool()], ToolChoice::auto(), loopFormat(), 300, 0.4, 'trace-keep');

        (new ToolLoop($fake))->complete($request, new ScriptedExecutor(), loopLimits());

        foreach ($fake->requests() as $sent) {
            expect($sent->model)->toBe('model-a')
                ->and($sent->timeoutSeconds)->toBe(12.5)
                ->and($sent->maxOutputTokens)->toBe(300)
                ->and($sent->temperature)->toBe(0.4)
                ->and($sent->traceId)->toBe('trace-keep');
        }
    });
});

describe('the temperature', function (): void {
    it('goes unchanged with every round', function (): void {
        $fake = (new FakeGateway())->willCallTools(loopCall('call-1'))->willAnswerText('Done.');

        (new ToolLoop($fake))->complete(loopRequest(temperature: 0.3), new ScriptedExecutor(), loopLimits());

        expect(array_map(static fn(Request $request): ?float => $request->temperature, $fake->requests()))->toBe([0.3, 0.3]);
    });

    it('ends failed as not supported for a model that takes none, and runs no tool', function (): void {
        $fake = (new FakeGateway())->withCapabilities(loopCapabilities(temperature: Support::None))->willCallTools(loopCall('call-1'));
        $executor = new ScriptedExecutor();

        $result = (new ToolLoop($fake))->complete(loopRequest(temperature: 0.3), $executor, loopLimits());

        expect($result->status)->toBe(LoopStatus::Failed)
            ->and($result->error?->reason)->toBe(ErrorReason::NotSupported)
            ->and($executor->calls)->toBe([])
            ->and($fake->remaining())->toBe(1);
    });
});

describe('the usage', function (): void {
    it('is summed over the answers', function (): void {
        $fake = (new FakeGateway())
            ->willAnswer(loopAnswer('', FinishReason::ToolCalls, new Usage(3, 2), null, 'trace-1', 1, loopCall('call-1')))
            ->willAnswerText('Done.', new Usage(5, 4));

        $result = (new ToolLoop($fake))->complete(loopRequest(), new ScriptedExecutor(), loopLimits());

        expect($result->usage)->toEqual(new Usage(8, 6));
    });

    it('has a null count when one answer did not report it', function (): void {
        $fake = (new FakeGateway())
            ->willAnswer(loopAnswer('', FinishReason::ToolCalls, new Usage(3, null), null, 'trace-1', 1, loopCall('call-1')))
            ->willAnswerText('Done.', new Usage(5, 4));

        $result = (new ToolLoop($fake))->complete(loopRequest(), new ScriptedExecutor(), loopLimits());

        expect($result->usage)->toEqual(new Usage(8, null));
    });

    it('is null in both counts when an answer reported none', function (): void {
        $fake = (new FakeGateway())
            ->willAnswer(loopAnswer('', FinishReason::ToolCalls, new Usage(3, 2), null, 'trace-1', 1, loopCall('call-1')))
            ->willAnswerText('Done.');

        $result = (new ToolLoop($fake))->complete(loopRequest(), new ScriptedExecutor(), loopLimits());

        expect($result->usage)->toEqual(new Usage(null, null));
    });
});

describe('no state', function (): void {
    it('gives two runs on one loop independent results', function (): void {
        $fake = (new FakeGateway())
            ->willCallTools(loopCall('call-1'))
            ->willAnswerText('First.', new Usage(1, 1))
            ->willAnswerText('Second.', new Usage(2, 2));
        $loop = new ToolLoop($fake);

        $first = $loop->complete(loopRequest(), new ScriptedExecutor(), loopLimits());
        $second = $loop->complete(loopRequest(messages: [Message::user('Again.')]), new ScriptedExecutor(), loopLimits());

        expect($first->rounds)->toBe(2)
            ->and($first->toolCalls)->toBe(1)
            ->and($first->answer?->text)->toBe('First.')
            ->and($second->rounds)->toBe(1)
            ->and($second->toolCalls)->toBe(0)
            ->and($second->usage)->toEqual(new Usage(2, 2))
            ->and($second->messages)->toEqual([Message::user('Again.'), Message::assistant('Second.')]);
    });

    it('sends nothing more and runs no tool when the caller stops iterating', function (bool $streamed): void {
        $fake = (new FakeGateway())->willCallTools(loopCall('call-1'))->willAnswerText('never asked for');
        $executor = new ScriptedExecutor();
        $loop = new ToolLoop($fake);

        $run = $streamed ? $loop->stream(loopRequest(), $executor, loopLimits()) : $loop->run(loopRequest(), $executor, loopLimits());
        foreach ($run as $event) {
            if ($event instanceof RoundFinished) {
                break;
            }
        }

        expect($fake->requests())->toHaveCount(1)
            ->and($fake->remaining())->toBe(1)
            ->and($executor->calls)->toBe([]);
    })->with(['not streamed' => [false], 'streamed' => [true]]);
});

describe('the values', function (): void {
    it('refuses a tool result that is not valid UTF-8', function (): void {
        expect(fn() => ToolResult::success("\xC3\x28"))->toThrow(InvalidArgumentException::class)
            ->and(fn() => ToolResult::error("\xFF"))->toThrow(InvalidArgumentException::class)
            ->and(ToolResult::success('')->isError)->toBeFalse()
            ->and(ToolResult::error('no')->isError)->toBeTrue();
    });

    it('refuses an event with a round below 1 and a round text that is empty', function (Closure $build): void {
        expect($build)->toThrow(InvalidArgumentException::class);
    })->with([
        'RoundStarted' => [fn() => new RoundStarted(0, RoundKind::Tools, loopRequest())],
        'RoundText round' => [fn() => new RoundText(0, 'a')],
        'RoundText empty' => [fn() => new RoundText(1, '')],
        'RoundFinished' => [fn() => new RoundFinished(0, loopAnswer('a'))],
        'ToolCallRequested' => [fn() => new ToolCallRequested(0, loopCall('c'))],
        'ToolResultReady' => [fn() => new ToolResultReady(0, loopCall('c'), ToolResult::success('a'), ToolResultSource::Executor)],
    ]);

    it('refuses a result that breaks one of its rules', function (Closure $build): void {
        expect($build)->toThrow(InvalidArgumentException::class);
    })->with([
        'no messages' => [fn() => new LoopResult(LoopStatus::Answered, [], loopAnswer('a'), null, new Usage(null, null), 1, 0)],
        'messages not a list' => [fn() => new LoopResult(LoopStatus::Answered, untyped([1 => Message::user('a')]), loopAnswer('a'), null, new Usage(null, null), 1, 0)],
        'a message that is none' => [fn() => new LoopResult(LoopStatus::Answered, untyped(['text']), loopAnswer('a'), null, new Usage(null, null), 1, 0)],
        'failed without error' => [fn() => new LoopResult(LoopStatus::Failed, [Message::user('a')], null, null, new Usage(null, null), 1, 0)],
        'error without failure' => [fn() => new LoopResult(LoopStatus::Answered, [Message::user('a')], loopAnswer('a'), null, new Usage(null, null), 1, 0, new GatewayException(ErrorReason::Timeout, 't'))],
        'no answer and not failed' => [fn() => new LoopResult(LoopStatus::RoundLimit, [Message::user('a')], null, null, new Usage(null, null), 1, 0)],
        'unusable without a result' => [fn() => new LoopResult(LoopStatus::StructuredUnusable, [Message::user('a')], loopAnswer('a'), null, new Usage(null, null), 1, 0)],
        'unusable with a usable result' => [fn() => new LoopResult(LoopStatus::StructuredUnusable, [Message::user('a')], loopAnswer('a'), new StructuredResult(['a' => 1], []), new Usage(null, null), 1, 0)],
        'answered with an unusable result' => [fn() => new LoopResult(LoopStatus::Answered, [Message::user('a')], loopAnswer('a'), new StructuredResult(null, [new StructuredIssue(StructuredIssueKind::NotJson, 'not JSON', null)]), new Usage(null, null), 1, 0)],
        'a result with another status' => [fn() => new LoopResult(LoopStatus::Refused, [Message::user('a')], loopAnswer('a'), new StructuredResult(['a' => 1], []), new Usage(null, null), 1, 0)],
        'no rounds' => [fn() => new LoopResult(LoopStatus::Answered, [Message::user('a')], loopAnswer('a'), null, new Usage(null, null), 0, 0)],
        'negative tool calls' => [fn() => new LoopResult(LoopStatus::Answered, [Message::user('a')], loopAnswer('a'), null, new Usage(null, null), 1, -1)],
    ]);

    it('takes a result that keeps its rules', function (): void {
        $failed = new LoopResult(LoopStatus::Failed, [Message::user('a')], null, null, new Usage(null, null), 1, 0, new GatewayException(ErrorReason::Timeout, 't'));
        $answered = new LoopResult(LoopStatus::Answered, [Message::user('a')], loopAnswer('a'), new StructuredResult(['a' => 1], []), new Usage(1, 1), 2, 1);

        expect($failed->error?->reason)->toBe(ErrorReason::Timeout)
            ->and($answered->structured?->isUsable())->toBeTrue();
    });

    it('has the string values the design names', function (): void {
        expect(array_map(static fn(LoopStatus $case): string => $case->value, LoopStatus::cases()))
            ->toBe(['answered', 'structured_unusable', 'round_limit', 'tool_call_limit', 'refused', 'content_filtered', 'failed'])
            ->and(array_map(static fn(RoundKind $case): string => $case->value, RoundKind::cases()))->toBe(['tools', 'structured_answer'])
            ->and(array_map(static fn(ToolResultSource $case): string => $case->value, ToolResultSource::cases()))
            ->toBe(['executor', 'executor_failed', 'unknown_tool', 'unreadable_arguments', 'not_run']);
    });
});
