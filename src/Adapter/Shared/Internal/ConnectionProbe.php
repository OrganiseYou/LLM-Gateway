<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Adapter\Shared\Internal;

use OrganiseYou\LlmGateway\Contract\Answer;
use OrganiseYou\LlmGateway\Contract\CheckResult;
use OrganiseYou\LlmGateway\Contract\CheckStatus;
use OrganiseYou\LlmGateway\Contract\GatewayException;
use OrganiseYou\LlmGateway\Contract\JsonSchema;
use OrganiseYou\LlmGateway\Contract\Message;
use OrganiseYou\LlmGateway\Contract\ModelInfo;
use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\ResponseFormat;
use OrganiseYou\LlmGateway\Contract\Stream\StreamEvent;
use OrganiseYou\LlmGateway\Contract\Stream\StreamFailed;
use OrganiseYou\LlmGateway\Contract\Stream\StreamFinished;
use OrganiseYou\LlmGateway\Contract\Stream\TextDelta;
use OrganiseYou\LlmGateway\Contract\ToolChoice;
use OrganiseYou\LlmGateway\Contract\ToolDefinition;
use SensitiveParameter;

/**
 * The requests of the connection check and how their answers are judged. Every text the check sends is a constant
 * here: no text of a caller ever goes into a request of the check.
 *
 * Both schemas have an object at the root, one required string property, no other keyword and no description: they
 * fit every subset of JSON Schema a format takes natively, so the structured request really takes the native route.
 *
 * @internal the connection check of the adapter base; not a part of the contract
 */
final readonly class ConnectionProbe
{
    public const string TEXT_PROMPT = 'Reply with the single word ok.';

    public const string TOOL_NAME = 'echo_word';

    public const string TOOL_DESCRIPTION = 'Gives back the word it is called with.';

    public const string TOOL_SCHEMA = '{"type":"object","properties":{"word":{"type":"string"}},"required":["word"],"additionalProperties":false}';

    public const string TOOL_PROMPT = 'Call the tool echo_word with the word ok.';

    public const string FORMAT_NAME = 'check_answer';

    public const string FORMAT_SCHEMA = '{"type":"object","properties":{"status":{"type":"string"}},"required":["status"],"additionalProperties":false}';

    public const string FORMAT_PROMPT = 'Answer with a JSON object whose member status is the word ok.';

    /** Room for a model that reasons before it answers. */
    public const int MAX_OUTPUT_TOKENS = 1024;

    /**
     * One plain question: for the sign-in and the model when there is no model list, and for the stream.
     */
    public function textRequest(string $model, float $timeoutSeconds, string $traceId): Request
    {
        return $this->request($model, self::TEXT_PROMPT, $timeoutSeconds, $traceId);
    }

    /**
     * @param bool $forced true: the one tool is named in the tool choice; false: the tool choice is auto. Never
     *                     "required"
     */
    public function toolRequest(string $model, float $timeoutSeconds, string $traceId, bool $forced): Request
    {
        $tool = new ToolDefinition(self::TOOL_NAME, self::TOOL_DESCRIPTION, JsonSchema::fromJson(self::TOOL_SCHEMA));

        return $this->request($model, self::TOOL_PROMPT, $timeoutSeconds, $traceId)
            ->withTools([$tool])
            ->withToolChoice($forced ? ToolChoice::tool(self::TOOL_NAME) : ToolChoice::auto());
    }

    public function structuredRequest(string $model, float $timeoutSeconds, string $traceId): Request
    {
        return $this->request($model, self::FORMAT_PROMPT, $timeoutSeconds, $traceId)
            ->withResponseFormat(new ResponseFormat(JsonSchema::fromJson(self::FORMAT_SCHEMA), self::FORMAT_NAME, ''));
    }

    /**
     * Yes when the answer calls the tool of the check with readable arguments; otherwise no, without a reason. The
     * arguments are not held against the schema: the question is whether a tool call comes back.
     */
    public function judgeTool(#[SensitiveParameter] Answer $answer): CheckResult
    {
        foreach ($answer->toolCalls as $toolCall) {
            if ($toolCall->name === self::TOOL_NAME && $toolCall->isReadable()) {
                return new CheckResult(CheckStatus::Yes);
            }
        }

        return new CheckResult(CheckStatus::No);
    }

    /**
     * Yes when the answer holds a usable structured answer; otherwise no, without a reason.
     */
    public function judgeStructured(#[SensitiveParameter] Answer $answer): CheckResult
    {
        return new CheckResult($answer->structured !== null && $answer->structured->isUsable() ? CheckStatus::Yes : CheckStatus::No);
    }

    /**
     * Reads the stream to its last event and keeps nothing of its text. Yes when it finished after at least one
     * piece of text; no with the failure when it failed; no without a reason when it finished without text or ended
     * without a last event.
     *
     * @param iterable<StreamEvent> $events
     */
    public function judgeStream(#[SensitiveParameter] iterable $events): CheckResult
    {
        $text = false;
        $result = new CheckResult(CheckStatus::No);
        foreach ($events as $event) {
            if ($event instanceof TextDelta && $event->text !== '') {
                $text = true;
            } elseif ($event instanceof StreamFinished) {
                $result = new CheckResult($text ? CheckStatus::Yes : CheckStatus::No);
            } elseif ($event instanceof StreamFailed) {
                $result = $this->failed($event->error);
            }
        }

        return $result;
    }

    /**
     * No, with the reason, the provider code and the HTTP status of the failure; nothing else of it.
     */
    public function failed(#[SensitiveParameter] GatewayException $error): CheckResult
    {
        return new CheckResult(CheckStatus::No, $error->reason, $error->providerCode, $error->httpStatus);
    }

    /**
     * Whether the model is in the list: as the id of an entry or as one of its aliases, exactly as written.
     *
     * @param list<ModelInfo> $models
     */
    public function isListed(array $models, string $model): bool
    {
        foreach ($models as $info) {
            if ($info->id === $model || in_array($model, $info->aliases, true)) {
                return true;
            }
        }

        return false;
    }

    private function request(string $model, string $prompt, float $timeoutSeconds, string $traceId): Request
    {
        return new Request(
            $model,
            [Message::user($prompt)],
            $timeoutSeconds,
            maxOutputTokens: self::MAX_OUTPUT_TOKENS,
            traceId: $traceId,
        );
    }
}
