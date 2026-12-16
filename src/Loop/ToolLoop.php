<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Loop;

use Exception;
use Generator;
use OrganiseYou\LlmGateway\Adapter\Shared\StructuredAnswerChecker;
use OrganiseYou\LlmGateway\Adapter\Shared\StructuredOutputEmulation;
use OrganiseYou\LlmGateway\Contract\Answer;
use OrganiseYou\LlmGateway\Contract\Capabilities;
use OrganiseYou\LlmGateway\Contract\FinishReason;
use OrganiseYou\LlmGateway\Contract\Gateway;
use OrganiseYou\LlmGateway\Contract\GatewayException;
use OrganiseYou\LlmGateway\Contract\Message;
use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\ResponseFormat;
use OrganiseYou\LlmGateway\Contract\Role;
use OrganiseYou\LlmGateway\Contract\Stream\StreamFailed;
use OrganiseYou\LlmGateway\Contract\Stream\StreamFinished;
use OrganiseYou\LlmGateway\Contract\Stream\TextDelta;
use OrganiseYou\LlmGateway\Contract\StructuredIssue;
use OrganiseYou\LlmGateway\Contract\StructuredIssueKind;
use OrganiseYou\LlmGateway\Contract\StructuredResult;
use OrganiseYou\LlmGateway\Contract\Support;
use OrganiseYou\LlmGateway\Contract\ToolChoice;
use OrganiseYou\LlmGateway\Contract\ToolChoiceMode;
use OrganiseYou\LlmGateway\Contract\ToolDefinition;
use OrganiseYou\LlmGateway\Contract\Usage;
use OrganiseYou\LlmGateway\Contract\WrongUse;

/**
 * The tool loop: it calls the model, hands each tool call to the caller's executor, feeds the results back, and
 * stops at an answer or at the caller's limits. It never runs a tool itself.
 *
 * Nothing is thrown for a failure of the gateway, a limit, a refusal or an unusable structured answer: each is a
 * LoopStatus of the result. What is thrown: an \Error of the executor, and WrongUse when the gateway breaks a rule
 * of a stream.
 *
 * It holds only the caller's gateway: everything of a run lives in that run, so two runs share nothing.
 */
final readonly class ToolLoop
{
    public const string UNKNOWN_TOOL = 'There is no tool with this name. Call one of these tools: %s.';
    public const string NO_TOOLS = 'There are no tools in this conversation.';
    public const string UNREADABLE_ARGUMENTS = 'The arguments of this call could not be read (%s). Call the tool again with arguments that are one JSON object matching its schema.';
    public const string TOOL_FAILED = 'The tool failed and gave no result.';
    public const string NOT_RUN_LIMIT = 'This tool call was not run: the limit of tool calls was reached.';
    public const string NOT_RUN_FINAL = 'This tool call was not run: the final answer was asked for.';
    public const string NOT_RUN_ENDED = 'This tool call was not run: the answer was refused or withheld.';
    public const string STRUCTURED_RECEIVED = 'The structured answer was received.';
    public const string FINAL_ANSWER_PROMPT = 'Give your final answer now, in the requested structured form.';

    /** How the extra round asks for the structured answer (design 7.3): a forced tool call. */
    private const string BY_FORCED_CALL = 'forced_call';

    /** The response format, without tools. */
    private const string BY_FORMAT = 'format';

    /** The instructions of the emulation, and the library's own check of the text. */
    private const string BY_INSTRUCTIONS = 'instructions';

    private const string CALLED_A_TOOL = 'not JSON: the model called a tool instead of giving the structured answer';

    /** In UNREADABLE_ARGUMENTS in place of a reason that is not valid UTF-8 (G153). */
    private const string REASON_NOT_TEXT = 'the reason is not valid text';

    public function __construct(private Gateway $gateway) {}

    /**
     * Runs the loop to its end through Gateway::complete() and returns how it ended.
     */
    public function complete(Request $request, ToolExecutor $executor, LoopLimits $limits): LoopResult
    {
        foreach ($this->run($request, $executor, $limits) as $event) {
            if ($event instanceof LoopFinished) {
                return $event->result;
            }
        }

        throw new WrongUse('The tool loop ended without its last event.');
    }

    /**
     * The loop as events, each round through Gateway::complete(). Nothing is sent before the caller iterates; a
     * caller that stops iterating stops the loop. The last event is one LoopFinished.
     *
     * @return iterable<int, LoopEvent>
     */
    public function run(Request $request, ToolExecutor $executor, LoopLimits $limits): iterable
    {
        return $this->rounds($request, $executor, $limits, false);
    }

    /**
     * The loop as events, each round through Gateway::stream(): the same events as run(), with one RoundText per
     * text delta. Nothing is sent before the caller iterates; a caller that stops iterating stops the loop.
     *
     * @return iterable<int, LoopEvent>
     */
    public function stream(Request $request, ToolExecutor $executor, LoopLimits $limits): iterable
    {
        return $this->rounds($request, $executor, $limits, true);
    }

    /**
     * Every event is given with a plain yield from this one generator, so the keys count up from 0.
     *
     * @return Generator<int, LoopEvent, mixed, void>
     */
    private function rounds(Request $request, ToolExecutor $executor, LoopLimits $limits, bool $streamed): Generator
    {
        $capabilities = $this->gateway->capabilities($request->model);
        $format = $request->responseFormat;
        $tools = $request->tools;
        $toolNames = array_map(static fn(ToolDefinition $tool): string => $tool->name, $tools);
        $formatInRequest = $format !== null && self::formatGoesInRequest($capabilities, $tools !== []);
        $way = self::wayOfTheStructuredRound($capabilities);

        $messages = $request->messages;
        $rounds = 0;
        $executed = 0;
        $usage = null;
        $answer = null;
        // Without tools and without the format in the request, the structured round is the first.
        $structuredRoundNext = $format !== null && ! $formatInRequest && $tools === [];
        $finalAnswer = null;

        while (true) {
            if ($rounds === $limits->maxRounds) {
                yield self::finished(LoopStatus::RoundLimit, $messages, $answer, null, $usage, $rounds, $executed);

                return;
            }
            $rounds++;

            if ($format !== null && $structuredRoundNext) {
                $roundMessages = self::messagesOfTheStructuredRound($messages, $format, $way, $finalAnswer !== null);
                $roundRequest = self::structuredRoundRequest($request, $roundMessages, $format, $way);
                $kind = RoundKind::StructuredAnswer;
            } else {
                $roundMessages = $messages;
                $roundRequest = self::toolRoundRequest($request, $messages, $rounds === 1, $formatInRequest);
                $kind = RoundKind::Tools;
            }

            $roundCall = $this->callModel($rounds, $kind, $roundRequest, $streamed);
            foreach ($roundCall as $event) {
                yield $event;
            }
            $outcome = $roundCall->getReturn();

            if ($outcome instanceof GatewayException) {
                yield self::finished(LoopStatus::Failed, $messages, $answer, null, $usage, $rounds, $executed, $outcome);

                return;
            }

            $answer = $outcome;
            yield new RoundFinished($rounds, $answer);
            $usage = self::addedUsage($usage, $answer->usage);

            $ended = match ($answer->finishReason) {
                FinishReason::Refusal => LoopStatus::Refused,
                FinishReason::ContentFilter => LoopStatus::ContentFiltered,
                default => null,
            };
            if ($ended !== null) {
                $messages = self::withAnswer($roundMessages, $answer);
                foreach ($answer->toolCalls as $toolCall) {
                    $notRun = ToolResult::error(self::NOT_RUN_ENDED);
                    yield new ToolCallRequested($rounds, $toolCall);
                    $messages[] = Message::toolResult($toolCall->id, $toolCall->name, $notRun->text);
                    yield new ToolResultReady($rounds, $toolCall, $notRun, ToolResultSource::NotRun);
                }
                yield self::finished($ended, $messages, $answer, null, $usage, $rounds, $executed);

                return;
            }

            if ($kind === RoundKind::StructuredAnswer) {
                try {
                    $structured = $this->structuredOfTheRound($answer, $format, $way);
                } catch (GatewayException $refused) {
                    yield self::finished(LoopStatus::Failed, $messages, $answer, null, $usage, $rounds, $executed, self::stamped($refused, $answer));

                    return;
                }

                $messages = self::withAnswer($roundMessages, $answer);
                $helperAnswered = false;
                foreach ($answer->toolCalls as $toolCall) {
                    if ($way === self::BY_FORCED_CALL && ! $helperAnswered && $toolCall->name === $format->name) {
                        // The helper call that carried the structured answer: no event, as it is no tool of the caller.
                        $helperAnswered = true;
                        $messages[] = Message::toolResult($toolCall->id, $toolCall->name, self::STRUCTURED_RECEIVED);

                        continue;
                    }
                    $notRun = ToolResult::error(self::NOT_RUN_FINAL);
                    yield new ToolCallRequested($rounds, $toolCall);
                    $messages[] = Message::toolResult($toolCall->id, $toolCall->name, $notRun->text);
                    yield new ToolResultReady($rounds, $toolCall, $notRun, ToolResultSource::NotRun);
                }

                $status = $structured->isUsable() ? LoopStatus::Answered : LoopStatus::StructuredUnusable;
                yield self::finished($status, $messages, $answer, $structured, $usage, $rounds, $executed);

                return;
            }

            if ($answer->toolCalls !== []) {
                $messages[] = $answer->toMessage();
                $limitHit = false;
                foreach ($answer->toolCalls as $toolCall) {
                    yield new ToolCallRequested($rounds, $toolCall);

                    if ($limitHit) {
                        $result = ToolResult::error(self::NOT_RUN_LIMIT);
                        $source = ToolResultSource::NotRun;
                    } elseif (! in_array($toolCall->name, $toolNames, true)) {
                        $result = ToolResult::error($toolNames === [] ? self::NO_TOOLS : sprintf(self::UNKNOWN_TOOL, implode(', ', $toolNames)));
                        $source = ToolResultSource::UnknownTool;
                    } elseif (! $toolCall->isReadable()) {
                        $result = ToolResult::error(sprintf(self::UNREADABLE_ARGUMENTS, self::readableReason((string) $toolCall->argumentsError)));
                        $source = ToolResultSource::UnreadableArguments;
                    } elseif ($executed === $limits->maxToolCalls) {
                        $limitHit = true;
                        $result = ToolResult::error(self::NOT_RUN_LIMIT);
                        $source = ToolResultSource::NotRun;
                    } else {
                        $executed++;
                        try {
                            $result = $executor->execute($toolCall);
                            $source = ToolResultSource::Executor;
                        } catch (Exception $failed) {
                            // Its text may hold a secret or customer data the loop cannot recognise: dropped unread.
                            unset($failed);
                            $result = ToolResult::error(self::TOOL_FAILED);
                            $source = ToolResultSource::ExecutorFailed;
                        }
                    }

                    $messages[] = Message::toolResult($toolCall->id, $toolCall->name, $result->text);
                    yield new ToolResultReady($rounds, $toolCall, $result, $source);
                }

                if ($limitHit) {
                    yield self::finished(LoopStatus::ToolCallLimit, $messages, $answer, null, $usage, $rounds, $executed);

                    return;
                }

                continue;
            }

            // An answer without tool calls: the final answer of the tool rounds.
            if ($format === null) {
                yield self::finished(LoopStatus::Answered, self::withAnswer($messages, $answer), $answer, null, $usage, $rounds, $executed);

                return;
            }

            if ($formatInRequest) {
                try {
                    $structured = $answer->structured ?? (new StructuredAnswerChecker())->check($answer->text, $format, $answer->finishReason);
                } catch (GatewayException $refused) {
                    yield self::finished(LoopStatus::Failed, $messages, $answer, null, $usage, $rounds, $executed, self::stamped($refused, $answer));

                    return;
                }

                $status = $structured->isUsable() ? LoopStatus::Answered : LoopStatus::StructuredUnusable;
                yield self::finished($status, self::withAnswer($messages, $answer), $answer, $structured, $usage, $rounds, $executed);

                return;
            }

            $messages = self::withAnswer($messages, $answer);
            $finalAnswer = $answer;
            $structuredRoundNext = true;
        }
    }

    /**
     * One call of the gateway: RoundStarted, then the round's text. Returns the answer, or the error that ends the
     * run.
     *
     * @return Generator<int, LoopEvent, mixed, Answer|GatewayException>
     */
    private function callModel(int $round, RoundKind $kind, Request $request, bool $streamed): Generator
    {
        yield new RoundStarted($round, $kind, $request);

        if (! $streamed) {
            try {
                $answer = $this->gateway->complete($request);
            } catch (GatewayException $failed) {
                return $failed;
            }
            if ($answer->text !== '') {
                yield new RoundText($round, $answer->text);
            }

            return $answer;
        }

        foreach ($this->gateway->stream($request) as $event) {
            if ($event instanceof TextDelta) {
                yield new RoundText($round, $event->text);
            } elseif ($event instanceof StreamFinished) {
                return $event->answer;
            } elseif ($event instanceof StreamFailed) {
                return $event->error;
            }
        }

        throw new WrongUse('A stream of the gateway ended without a finished or a failed event.');
    }

    /**
     * The structured result of the extra round, from where the way of asking put it.
     *
     * @throws GatewayException rejected, when the schema cannot be used
     */
    private function structuredOfTheRound(Answer $answer, ResponseFormat $format, string $way): StructuredResult
    {
        if ($way === self::BY_FORMAT) {
            if ($answer->toolCalls !== []) {
                return new StructuredResult(null, [new StructuredIssue(StructuredIssueKind::NotJson, self::CALLED_A_TOOL, null)]);
            }

            return $answer->structured ?? (new StructuredAnswerChecker())->check($answer->text, $format, $answer->finishReason);
        }

        $text = $answer->text;
        if ($way === self::BY_FORCED_CALL) {
            foreach ($answer->toolCalls as $toolCall) {
                if ($toolCall->name === $format->name) {
                    $text = $toolCall->rawArguments;

                    break;
                }
            }
        }

        return (new StructuredAnswerChecker())->check($text, $format, $answer->finishReason);
    }

    /**
     * Whether the response format goes with every round, so the adapter gives the structured result itself.
     */
    private static function formatGoesInRequest(Capabilities $capabilities, bool $hasTools): bool
    {
        return $capabilities->toolsWithStructuredOutput !== Support::None
            || (! $hasTools && $capabilities->structuredOutput !== Support::None);
    }

    /**
     * How the extra round asks for the structured answer: the first way the capabilities allow (design 7.3).
     */
    private static function wayOfTheStructuredRound(Capabilities $capabilities): string
    {
        return match (true) {
            $capabilities->forcedToolCall === Support::Native => self::BY_FORCED_CALL,
            $capabilities->structuredOutput !== Support::None => self::BY_FORMAT,
            $capabilities->forcedToolCall === Support::Emulated => self::BY_FORCED_CALL,
            default => self::BY_INSTRUCTIONS,
        };
    }

    /**
     * The caller's request for a tool round. The loop changes only the messages, the tool choice and the response
     * format; a forced choice of the caller goes out in the first round only.
     *
     * @param list<Message> $messages
     */
    private static function toolRoundRequest(Request $request, array $messages, bool $first, bool $formatInRequest): Request
    {
        $round = $request->withMessages($messages);
        if (! $first && in_array($request->toolChoice->mode, [ToolChoiceMode::Required, ToolChoiceMode::Tool], true)) {
            $round = $round->withToolChoice(ToolChoice::auto());
        }
        if (! $formatInRequest && $round->responseFormat !== null) {
            $round = $round->withResponseFormat(null);
        }

        return $round;
    }

    /**
     * The request of the extra round. The order of the withers keeps every request between them valid: the format
     * goes before a tool of its name comes, the choice is "auto" before the tools go.
     *
     * @param list<Message> $messages
     */
    private static function structuredRoundRequest(Request $request, array $messages, ResponseFormat $format, string $way): Request
    {
        $round = $request->withMessages($messages);

        return match ($way) {
            self::BY_FORCED_CALL => $round
                ->withResponseFormat(null)
                ->withTools([...$request->tools, new ToolDefinition($format->name, $format->description, $format->schema)])
                ->withToolChoice(ToolChoice::tool($format->name)),
            self::BY_FORMAT => $round
                ->withToolChoice(ToolChoice::auto())
                ->withTools([]),
            default => $round
                ->withResponseFormat(null)
                ->withToolChoice(ToolChoice::auto())
                ->withTools([]),
        };
    }

    /**
     * The messages of the extra round: after tool rounds, the transcript and a user message that asks for the final
     * answer; as the first round, the caller's messages, with the emulation's instructions as a system message
     * after the caller's leading ones when that is the way.
     *
     * @param list<Message> $messages
     * @return list<Message>
     */
    private static function messagesOfTheStructuredRound(array $messages, ResponseFormat $format, string $way, bool $afterTools): array
    {
        if ($afterTools) {
            $ask = $way === self::BY_INSTRUCTIONS ? (new StructuredOutputEmulation())->instructions($format) : self::FINAL_ANSWER_PROMPT;

            return [...$messages, Message::user($ask)];
        }
        if ($way !== self::BY_INSTRUCTIONS) {
            return $messages;
        }

        $leading = 0;
        while (isset($messages[$leading]) && $messages[$leading]->role === Role::System) {
            $leading++;
        }

        return [
            ...array_slice($messages, 0, $leading),
            Message::system((new StructuredOutputEmulation())->instructions($format)),
            ...array_slice($messages, $leading),
        ];
    }

    /**
     * The transcript with the answer as the assistant message, when it can be one: an answer without text and
     * without tool calls is left out.
     *
     * @param list<Message> $messages
     * @return list<Message>
     */
    private static function withAnswer(array $messages, Answer $answer): array
    {
        if ($answer->text !== '' || $answer->toolCalls !== []) {
            $messages[] = $answer->toMessage();
        }

        return $messages;
    }

    /**
     * The adapter's reason for unreadable arguments, or a fixed text when it is not valid UTF-8: the contract does
     * not require valid UTF-8 there, and a tool message must be.
     */
    private static function readableReason(string $reason): string
    {
        return preg_match('//u', $reason) === 1 ? $reason : self::REASON_NOT_TEXT;
    }

    /**
     * The usage so far with one more answer: a count stays null once an answer did not report it.
     */
    private static function addedUsage(?Usage $sum, Usage $added): Usage
    {
        if ($sum === null) {
            return $added;
        }

        return new Usage(
            $sum->inputTokens === null || $added->inputTokens === null ? null : $sum->inputTokens + $added->inputTokens,
            $sum->outputTokens === null || $added->outputTokens === null ? null : $sum->outputTokens + $added->outputTokens,
        );
    }

    /**
     * The check's refusal with the trace id and the attempts of the answer it was about.
     */
    private static function stamped(GatewayException $refused, Answer $answer): GatewayException
    {
        return new GatewayException(
            $refused->reason,
            $answer->traceId,
            null,
            $refused->providerCode,
            null,
            $answer->attempts,
            $refused->detail,
        );
    }

    /**
     * @param list<Message> $messages
     */
    private static function finished(
        LoopStatus $status,
        array $messages,
        ?Answer $answer,
        ?StructuredResult $structured,
        ?Usage $usage,
        int $rounds,
        int $executed,
        ?GatewayException $error = null,
    ): LoopFinished {
        return new LoopFinished(new LoopResult(
            $status,
            $messages,
            $answer,
            $structured,
            $usage ?? new Usage(null, null),
            $rounds,
            $executed,
            $error,
        ));
    }
}
