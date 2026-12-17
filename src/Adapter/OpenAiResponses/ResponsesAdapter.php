<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Adapter\OpenAiResponses;

use Generator;
use JsonException;
use OrganiseYou\LlmGateway\Adapter\OpenAiCompatible\ModelList;
use OrganiseYou\LlmGateway\Adapter\OpenAiCompatible\StrictSubset;
use OrganiseYou\LlmGateway\Adapter\Shared\AbstractAdapter;
use OrganiseYou\LlmGateway\Adapter\Shared\RawJson;
use OrganiseYou\LlmGateway\Adapter\Shared\StructuredOutputEmulation;
use OrganiseYou\LlmGateway\Contract\Answer;
use OrganiseYou\LlmGateway\Contract\Capabilities;
use OrganiseYou\LlmGateway\Contract\ErrorReason;
use OrganiseYou\LlmGateway\Contract\GatewayException;
use OrganiseYou\LlmGateway\Contract\JsonSchema;
use OrganiseYou\LlmGateway\Contract\Message;
use OrganiseYou\LlmGateway\Contract\OpaquePart;
use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\ResponseFormat;
use OrganiseYou\LlmGateway\Contract\Role;
use OrganiseYou\LlmGateway\Contract\Stream\StreamFinished;
use OrganiseYou\LlmGateway\Contract\Stream\TextDelta;
use OrganiseYou\LlmGateway\Contract\Stream\ToolCallCompleted;
use OrganiseYou\LlmGateway\Contract\Stream\ToolCallStarted;
use OrganiseYou\LlmGateway\Contract\Stream\UsageReported;
use OrganiseYou\LlmGateway\Contract\Support;
use OrganiseYou\LlmGateway\Contract\ToolCall;
use OrganiseYou\LlmGateway\Contract\ToolChoiceMode;
use OrganiseYou\LlmGateway\Contract\Usage;
use OrganiseYou\LlmGateway\Transport\HttpRequest;
use OrganiseYou\LlmGateway\Transport\HttpResponse;
use SensitiveParameter;

/**
 * The adapter for the Responses format: `POST {base}/responses` with the transcript as `input` items and the answer
 * as `output` items, and a stream of named events (`docs/design/adapters.md`, 4.4; decisions G170 to G183).
 *
 * The format can keep a conversation at the provider. This adapter never lets it: every request carries
 * `store: false`, none carries `previous_response_id`, `conversation`, `background`, `instructions` or an item
 * reference, and every request holds the whole transcript. What the provider asks back with an answer (reasoning
 * items with their encrypted content, messages with their phase, function calls with their ids) travels in the
 * opaque part of the answer and goes back as those items, in their order. No option can change any of this.
 *
 * What it sends is a closed list, in this order: `model`, `input`, `tools` and `tool_choice`, `parallel_tool_calls`
 * (only with tools, when the request gives it), `text`, `max_output_tokens`, `temperature`, `include`, `store`,
 * `stream`. Nothing else, ever.
 */
final readonly class ResponsesAdapter extends AbstractAdapter
{
    protected const string OPAQUE_FORMAT = 'a5';

    /** The rule for a tool name and the name of a response format (decision G182). */
    private const string NAME = '/^[A-Za-z0-9_-]{1,64}$/D';

    private const int JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** Where a streamed call without an output index is placed: after every call with one, in the order it came. */
    private const int WITHOUT_INDEX = 1 << 40;

    // ---------------------------------------------------------------------------------------------------------
    // Capabilities.
    // ---------------------------------------------------------------------------------------------------------

    protected function modelCapabilities(string $model): Capabilities
    {
        $this->options($model);

        // The format has one way to force a tool, the named function: it cannot emulate one (decision G172).
        if ($this->option('forced_tool_call', $model) === 'emulated') {
            throw $this->failure(ErrorReason::NotConfigured, 'the option forced_tool_call of the preset has a value outside its list');
        }

        // The defaults of the format: everything native, except tools with a response format in one request, which
        // two of the three provider files do not confirm (decision G180).
        return $this->capabilitiesFromOptions($model, new Capabilities(
            toolCalling: Support::Native,
            forcedToolCall: Support::Native,
            parallelToolCalls: Support::Native,
            structuredOutput: Support::Native,
            toolsWithStructuredOutput: Support::Emulated,
            streaming: Support::Native,
            modelListing: Support::Native,
            contextLength: null,
            singleToolCall: Support::Native,
        ));
    }

    // ---------------------------------------------------------------------------------------------------------
    // The request.
    // ---------------------------------------------------------------------------------------------------------

    protected function completionRequest(#[SensitiveParameter] Request $request, bool $stream): HttpRequest
    {
        $options = $this->options($request->model);
        $can = $this->modelCapabilities($request->model);

        if ($request->maxOutputTokens !== null && $request->maxOutputTokens < $options->leastOutputTokens) {
            throw $this->failure(ErrorReason::Rejected, 'the maximum of output tokens is below the least this preset accepts');
        }
        foreach ($request->tools as $tool) {
            if (preg_match(self::NAME, $tool->name) !== 1) {
                throw $this->failure(ErrorReason::Rejected, 'a tool name is not one this format carries: letters, digits, underscores and hyphens, at most 64');
            }
        }

        // The response format goes to the provider as it is when the model takes one, and into the system text
        // when it takes none, or takes none beside tools.
        $format = $request->responseFormat;
        $asAField = $format !== null
            && $can->structuredOutput === Support::Native
            && ($request->tools === [] || $can->toolsWithStructuredOutput === Support::Native);
        if ($format !== null && $asAField && preg_match(self::NAME, $format->name) !== 1) {
            throw $this->failure(ErrorReason::Rejected, 'the name of the response format is not one this format carries: letters, digits, underscores and hyphens, at most 64');
        }
        $instructions = $format !== null && ! $asAField ? (new StructuredOutputEmulation())->instructions($format) : null;

        try {
            // Member by member, in this order and nothing else: the input may hold kept items, which are text.
            $members = [
                'model' => json_encode($request->model, self::JSON),
                'input' => RawJson::list($this->input($request, $instructions)),
            ];
            if ($request->tools !== []) {
                $members += $this->toolFields($request, $options);
            }
            $parallelToolCalls = $this->parallelToolCallsToSend($request, $can);
            if ($parallelToolCalls !== null) {
                $members['parallel_tool_calls'] = $parallelToolCalls ? 'true' : 'false';
            }
            if ($format !== null && $asAField) {
                $members['text'] = json_encode(['format' => self::textFormat($format, $options)], self::JSON);
            }
            if ($request->maxOutputTokens !== null) {
                $members['max_output_tokens'] = json_encode($request->maxOutputTokens, self::JSON);
            }
            if ($request->temperature !== null) {
                $members['temperature'] = json_encode($request->temperature, self::JSON);
            }
            // Always: encrypted reasoning comes back with the answer, and nothing is stored at the provider.
            $members['include'] = '["reasoning.encrypted_content"]';
            $members['store'] = 'false';
            if ($stream) {
                $members['stream'] = 'true';
            }
            $json = RawJson::object($members);
        } catch (JsonException) {
            throw $this->failure(ErrorReason::Rejected, 'the request holds a value that cannot be written as JSON');
        }

        return new HttpRequest('POST', $this->url('/responses'), ['Content-Type' => 'application/json'], [], $request->timeoutSeconds, $json);
    }

    /**
     * The transcript as input items, each as JSON text, in its order. The instructions for a structured answer,
     * when there are any, are one more system message after the last system message.
     *
     * @return list<string>
     * @throws JsonException when a message holds a value that cannot be written as JSON
     */
    private function input(#[SensitiveParameter] Request $request, #[SensitiveParameter] ?string $instructions): array
    {
        $items = [];
        $afterTheLastSystemMessage = 0;
        foreach ($request->messages as $message) {
            $written = match ($message->role) {
                Role::System => [self::message('system', $message->text())],
                Role::User => [self::message('user', $message->text())],
                Role::Assistant => $this->itemsThatCameWith($message) ?? self::assistantItems($message),
                // The name of the tool is not sent: the call id links the result to its call.
                Role::Tool => [json_encode(['type' => 'function_call_output', 'call_id' => (string) $message->toolCallId, 'output' => $message->text()], self::JSON)],
            };
            foreach ($written as $item) {
                $items[] = $item;
            }
            if ($message->role === Role::System) {
                $afterTheLastSystemMessage = count($items);
            }
        }
        if ($instructions !== null) {
            array_splice($items, $afterTheLastSystemMessage, 0, [self::message('system', $instructions)]);
        }

        return $items;
    }

    /**
     * @throws JsonException when the text cannot be written as JSON
     */
    private static function message(string $role, #[SensitiveParameter] string $text): string
    {
        return json_encode(['type' => 'message', 'role' => $role, 'content' => $text], self::JSON);
    }

    /**
     * An assistant message built from its neutral fields: its text as a message item, when it has text or no tool
     * call, and one function call item per tool call, in order, without an id, a status or a phase.
     *
     * @return list<string>
     * @throws JsonException when the message holds a value that cannot be written as JSON
     */
    private static function assistantItems(#[SensitiveParameter] Message $message): array
    {
        $items = [];
        $text = $message->text();
        if ($text !== '' || $message->toolCalls === []) {
            $items[] = self::message('assistant', $text);
        }
        foreach ($message->toolCalls as $toolCall) {
            $items[] = json_encode([
                'type' => 'function_call',
                'call_id' => $toolCall->id,
                'name' => $toolCall->name,
                'arguments' => OutputItems::sentArguments($toolCall),
            ], self::JSON);
        }

        return $items;
    }

    /**
     * The output items this adapter kept with this message, each as JSON text, or null: no part, a part of another
     * adapter, a message that was changed since, a part that is not exactly the text this adapter keeps, or a part
     * that does not say what the message says. Only one member is taken from the part, a string, and it stands in
     * place of this one message: nothing else of the request comes from it.
     *
     * @return list<string>|null
     */
    private function itemsThatCameWith(#[SensitiveParameter] Message $message): ?array
    {
        $sealed = $this->unseal($message);
        if ($sealed === null || array_keys($sealed) !== ['output'] || ! is_string($sealed['output'])) {
            return null;
        }

        // Measured and checked as text before it is decoded; then it must agree with the message, all or nothing.
        $list = $sealed['output'];
        if (OutputItems::kept($list) !== $list) {
            return null;
        }
        $decoded = json_decode($list, true);
        if (! is_array($decoded) || ! array_is_list($decoded) || ! OutputItems::holdsWhatGoesBack($decoded)
            || ! OutputItems::agrees($list, $message->text(), $message->toolCalls)) {
            return null;
        }

        return RawJson::items($list);
    }

    /**
     * `tools`, and `tool_choice` when it is not "auto", each as JSON text. Asked only for a request that has tools.
     *
     * @return array<string, string>
     * @throws JsonException when a tool holds a value that cannot be written as JSON
     */
    private function toolFields(#[SensitiveParameter] Request $request, Options $options): array
    {
        $tools = [];
        foreach ($request->tools as $tool) {
            $entry = ['type' => 'function', 'name' => $tool->name, 'description' => $tool->description, 'parameters' => $tool->parameters->toObject()];
            $strict = self::strictFlag($options->toolStrict, $tool->parameters, $options->narrowSubset);
            if ($strict !== null) {
                $entry['strict'] = $strict;
            }
            $tools[] = $entry;
        }

        $choice = $request->toolChoice;
        $fields = ['tools' => json_encode($tools, self::JSON)];
        $toolChoice = match ($choice->mode) {
            ToolChoiceMode::Auto => null,
            ToolChoiceMode::None => 'none',
            ToolChoiceMode::Required => 'required',
            ToolChoiceMode::Tool => ['type' => 'function', 'name' => (string) $choice->toolName],
        };
        if ($toolChoice !== null) {
            $fields['tool_choice'] = json_encode($toolChoice, self::JSON);
        }

        return $fields;
    }

    /**
     * The response format as `text.format` takes it: the caller's schema as it is, with `strict` by the option.
     *
     * @return array<string, mixed>
     */
    private static function textFormat(ResponseFormat $format, Options $options): array
    {
        $written = ['type' => 'json_schema', 'name' => $format->name];
        if (trim($format->description) !== '') {
            $written['description'] = $format->description;
        }
        $written['schema'] = $format->schema->toObject();
        $strict = self::strictFlag($options->schemaStrict, $format->schema, $options->narrowSubset);
        if ($strict !== null) {
            $written['strict'] = $strict;
        }

        return $written;
    }

    /**
     * A `strict` flag: true only when the schema already fits the documented subset (its keywords, its shape and
     * the limits on names and enum values), false, or null for "not written".
     */
    private static function strictFlag(StrictFlag $flag, JsonSchema $schema, bool $narrow): ?bool
    {
        return match ($flag) {
            StrictFlag::Omit => null,
            StrictFlag::AlwaysFalse => false,
            StrictFlag::WhenFits => (new StrictSubset())->fits($schema, $narrow),
        };
    }

    // ---------------------------------------------------------------------------------------------------------
    // The answer.
    // ---------------------------------------------------------------------------------------------------------

    protected function readCompletion(#[SensitiveParameter] HttpResponse $response, #[SensitiveParameter] Request $request): Answer
    {
        $this->options($request->model);

        $body = ErrorBody::decoded($response->body);
        if ($body === null || array_is_list($body)) {
            throw $this->failure(ErrorReason::ProviderError, 'the body is not a JSON object');
        }

        $status = Reading::status($body);
        $this->refuseAnUnfinishedStatus($status, $body);

        $items = Reading::list($body, 'output');
        if (ErrorBody::isIn($body) && $items === []) {
            throw $this->failure(ErrorReason::ProviderError, 'the response holds an error', ErrorBody::code($body));
        }

        [$text, $refused] = Reading::text($items);

        $calls = [];
        $taken = [];
        foreach ($items as $item) {
            if (! Reading::isCall($item)) {
                continue;
            }
            /** @var array<mixed> $item */
            $calls[] = $this->toolCallOf($item, count($calls), $taken, $item['arguments'] ?? null);
        }

        $reason = Reading::incompleteReason($body);
        $finishReason = Reading::finishReason($status, $reason, $calls !== [], $refused);
        $this->refuseAnIncompleteAnswerWithNothing($status, $reason, $text, $calls);

        return $this->answer(
            $request,
            $text,
            $calls,
            $finishReason,
            Reading::usage($body) ?? new Usage(null, null),
            Reading::string($body, 'model'),
            null,
            $this->sealedOutput($text, $calls, $response->body, $items),
        );
    }

    protected function readStream(#[SensitiveParameter] iterable $events, #[SensitiveParameter] Request $request): iterable
    {
        $this->options($request->model);

        $text = '';
        $refused = false;
        $refusal = '';
        $model = '';
        // The output indexes whose text, and whose refusal, arrived as deltas.
        $textAt = [];
        $refusalAt = [];
        // The argument pieces per output index.
        $pieces = [];
        // The calls that are not complete yet, by their place in the output: a call takes its neutral index and its
        // made id from that place, not from the moment it first appears, so a stream reads them as a whole answer.
        $waiting = [];
        $withoutIndex = 0;
        $next = 0;
        $taken = [];
        $toolCalls = [];
        // The finished items, kept for the opaque part as long as they keep the rule and the limits.
        $kept = OutputItems::none();
        $terminal = null;
        $terminalType = '';

        foreach ($events as $event) {
            $data = json_decode($event->data, true);
            if (! is_array($data) || array_is_list($data)) {
                // `data: [DONE]` and anything else that is no JSON object.
                continue;
            }
            $type = is_string($data['type'] ?? null) ? $data['type'] : (string) $event->event;
            $index = is_int($data['output_index'] ?? null) ? $data['output_index'] : null;
            if (Reading::string(Reading::members($data, 'response'), 'model') !== '') {
                $model = Reading::string(Reading::members($data, 'response'), 'model');
            }

            if ($type === 'response.completed' || $type === 'response.incomplete') {
                $terminal = Reading::members($data, 'response');
                $terminalType = $type;

                break;
            }
            if ($type === 'response.failed') {
                throw $this->failedResponse(Reading::members($data, 'response'));
            }
            if ($type === 'error') {
                throw $this->failure(ErrorBody::reasonOfEvent($data), 'the stream holds an error', ErrorBody::codeOfEvent($data));
            }

            if ($type === 'response.output_text.delta') {
                $delta = Reading::string($data, 'delta');
                if ($delta !== '') {
                    $text .= $delta;
                    $textAt[$index ?? -1] = true;

                    yield new TextDelta($delta);
                }
            } elseif ($type === 'response.refusal.delta') {
                $refused = true;
                $refusal .= Reading::string($data, 'delta');
                $refusalAt[$index ?? -1] = true;
            } elseif ($type === 'response.function_call_arguments.delta' && $index !== null) {
                $pieces[$index] = ($pieces[$index] ?? '') . Reading::string($data, 'delta');
            } elseif ($type === 'response.output_item.added') {
                // A call waits for its place; it is announced here only with the server's id and its name, and only
                // when no call before it in the output still waits.
                $item = Reading::members($data, 'item');
                $key = $index ?? self::WITHOUT_INDEX + $withoutIndex++;
                if (Reading::isCall($item) && ! isset($waiting[$key]) && ($index === null || ! isset($toolCalls[$index]))) {
                    $waiting[$key] = ['index' => $index, 'item' => $item, 'arguments' => null, 'done' => false, 'id' => null, 'name' => '', 'position' => null];
                    yield from $this->releasedCalls($waiting, $taken, $next, $toolCalls);
                }
            } elseif ($type === 'response.output_item.done') {
                $item = Reading::members($data, 'item');
                // Cut out as text, with a longest length, and measured before it is decoded once more.
                OutputItems::add($kept, $index, RawJson::at($event->data, ['item'], OutputItems::LIMIT_BYTES));

                if (Reading::isMessage($item)) {
                    [$itemText, $itemRefused, $itemRefusal] = Reading::message($item);
                    if ($itemText !== '' && ! isset($textAt[$index ?? -1])) {
                        $text .= $itemText;

                        yield new TextDelta($itemText);
                    }
                    if ($itemRefused) {
                        $refused = true;
                        $refusal .= isset($refusalAt[$index ?? -1]) ? '' : $itemRefusal;
                    }
                } elseif (Reading::isCall($item)) {
                    $key = $index ?? self::WITHOUT_INDEX + $withoutIndex++;
                    $known = $waiting[$key] ?? null;
                    // A second done item for a call that is complete, or that is done already, is read past.
                    if (($index !== null && isset($toolCalls[$index])) || ($known !== null && $known['done'])) {
                        continue;
                    }
                    $waiting[$key] = [
                        ...($known ?? ['index' => $index, 'id' => null, 'name' => '', 'position' => null]),
                        'item' => $item,
                        'arguments' => ($item['arguments'] ?? null) !== null ? $item['arguments'] : ($pieces[$index ?? -1] ?? ''),
                        'done' => true,
                    ];
                    yield from $this->releasedCalls($waiting, $taken, $next, $toolCalls);
                }
            }
        }

        if ($terminal === null) {
            // The adapter base fails the stream: it ended without its last event.
            return;
        }

        $status = $terminal === [] || ! array_key_exists('status', $terminal)
            ? ($terminalType === 'response.incomplete' ? 'incomplete' : 'completed')
            : Reading::status($terminal);
        $this->refuseAnUnfinishedStatus($status, $terminal);

        // A call that never had its done event: its item in the whole response when that holds it, with what
        // arrived of its arguments otherwise.
        $finalItems = Reading::list($terminal, 'output');
        foreach ($waiting as $key => $call) {
            if ($call['done']) {
                continue;
            }
            $final = $call['index'] === null ? null : ($finalItems[$call['index']] ?? null);
            $final = Reading::isCall($final) && is_array($final) ? $final : null;
            $waiting[$key] = [
                ...$call,
                'item' => $final ?? $call['item'],
                'arguments' => ($final['arguments'] ?? null) !== null ? $final['arguments'] : ($pieces[$call['index'] ?? -1] ?? ''),
                'done' => true,
            ];
        }
        yield from $this->releasedCalls($waiting, $taken, $next, $toolCalls);
        ksort($toolCalls);
        $toolCalls = array_values($toolCalls);

        // A refusal is the text only when no other text arrived, given at the end as one piece.
        if ($text === '' && $refusal !== '') {
            $text = $refusal;

            yield new TextDelta($refusal);
        }

        $reason = Reading::incompleteReason($terminal);
        $finishReason = Reading::finishReason($status, $reason, $toolCalls !== [], $refused);
        $this->refuseAnIncompleteAnswerWithNothing($status, $reason, $text, $toolCalls);

        $usage = Reading::usage($terminal);
        if ($usage !== null) {
            yield new UsageReported($usage);
        }

        // The last event names the whole output: when it holds another number of items than arrived as done items,
        // items are missing (or the server sent more), and the list is not kept.
        $list = OutputItems::written($kept);
        $output = $terminal['output'] ?? null;
        if ($list !== null && is_array($output) && array_is_list($output) && count($output) !== OutputItems::count($kept)) {
            $list = null;
        }

        yield new StreamFinished($this->answer(
            $request,
            $text,
            $toolCalls,
            $finishReason,
            $usage ?? new Usage(null, null),
            $model,
            null,
            $list === null ? null : $this->sealedList($text, $toolCalls, $list),
        ));
    }

    /**
     * The events of the calls of a stream that can be given now, in the order of their place in the output: a call
     * is announced when every call before it is complete and its id and name are known (the server's id and a name
     * in its added item, or its done item), and completed when its done item arrived. The first call that cannot go
     * on stops the ones after it, so the neutral index and a made id are those a whole answer gives.
     *
     * @param array<int, array{index: int|null, item: array<mixed>, arguments: mixed, done: bool, id: string|null, name: string, position: int|null}> $waiting
     * @param array<array-key, true> $taken
     * @param array<int, ToolCall> $toolCalls the complete calls, by their place in the output
     * @return Generator<int, ToolCallStarted|ToolCallCompleted, mixed, void>
     * @throws GatewayException provider_error, when a call names no tool
     */
    private function releasedCalls(
        #[SensitiveParameter]
        array &$waiting,
        #[SensitiveParameter]
        array &$taken,
        int &$next,
        #[SensitiveParameter]
        array &$toolCalls,
    ): Generator {
        ksort($waiting);
        foreach ($waiting as $key => $call) {
            if ($call['id'] === null) {
                $knownNow = Reading::string($call['item'], 'call_id') !== '' && Reading::nameOf($call['item']) !== '';
                if (! $knownNow && ! $call['done']) {
                    return;
                }
                $made = $this->toolCallOf($call['item'], $next, $taken, null);
                $call = [...$call, 'id' => $made->id, 'name' => $made->name, 'position' => $next++];
                $waiting[$key] = $call;

                yield new ToolCallStarted((int) $call['position'], $made->id, $made->name);
            }
            if (! $call['done']) {
                return;
            }

            $toolCalls[$key] = Reading::toolCall((string) $call['id'], $call['name'], $call['arguments']);
            unset($waiting[$key]);

            yield new ToolCallCompleted((int) $call['position'], $toolCalls[$key]);
        }
    }

    /**
     * A tool call of a function call item, the same for a whole answer and a stream: its id (the server's, or one
     * no other call of the answer has), its name, and its arguments. A call that names no tool is no call.
     *
     * @param array<mixed> $item
     * @param array<array-key, true> $taken the ids taken so far; the id of this call is added
     * @param mixed $arguments the arguments as they arrived
     * @throws GatewayException provider_error, when the item names no tool
     */
    private function toolCallOf(
        #[SensitiveParameter]
        array $item,
        int $position,
        #[SensitiveParameter]
        array &$taken,
        #[SensitiveParameter]
        mixed $arguments,
    ): ToolCall {
        $name = Reading::nameOf($item);
        if ($name === '') {
            throw $this->failure(ErrorReason::ProviderError, 'a tool call of the answer names no tool');
        }
        $id = Reading::idOf($item, $position, $taken);
        $taken[$id] = true;

        return Reading::toolCall($id, $name, $arguments);
    }

    /**
     * A response that holds no answer to read: it failed, was cancelled, or is not finished. All of them arrive
     * with a successful status and are never tried again.
     *
     * @param array<mixed> $response
     * @throws GatewayException
     */
    private function refuseAnUnfinishedStatus(string $status, #[SensitiveParameter] array $response): void
    {
        match ($status) {
            'failed' => throw $this->failedResponse($response),
            'cancelled' => throw $this->failure(ErrorReason::ProviderError, 'the provider cancelled the response', 'cancelled'),
            // This adapter never asks for background work: a response that is not finished is no answer.
            'in_progress', 'queued' => throw $this->failure(ErrorReason::ProviderError, 'the response is not finished'),
            default => null,
        };
    }

    /**
     * The error of a response that failed: provider_error with its code, or rejected when the code says the prompt
     * itself was refused.
     *
     * @param array<mixed> $response
     */
    private function failedResponse(#[SensitiveParameter] array $response): GatewayException
    {
        $code = ErrorBody::code(['error' => Reading::members($response, 'error')]);

        return ErrorBody::refusesThePrompt($code)
            ? $this->failure(ErrorReason::Rejected, 'the provider refused the prompt', $code)
            : $this->failure(ErrorReason::ProviderError, 'the provider says it could not make the answer', $code);
    }

    /**
     * An incomplete answer for a reason that explains no missing output, with neither text nor a call: no answer.
     *
     * @param list<ToolCall> $toolCalls
     * @throws GatewayException
     */
    private function refuseAnIncompleteAnswerWithNothing(
        string $status,
        ?string $reason,
        #[SensitiveParameter]
        string $text,
        #[SensitiveParameter]
        array $toolCalls,
    ): void {
        if ($status === 'incomplete' && $reason !== 'max_output_tokens' && $reason !== 'content_filter' && $text === '' && $toolCalls === []) {
            throw $this->failure(ErrorReason::ProviderError, 'the response ended incomplete without an answer', $reason);
        }
    }

    /**
     * The output list of a whole answer as its opaque part, or null: nothing in it must go back, it is over a
     * limit, it does not keep the rule, or its text is not the list that was read.
     *
     * The list is cut out of the body as text, with a longest length so that a list over the limit is not copied:
     * decoded, an empty object would come back as an empty list and a number in another spelling.
     *
     * @param list<ToolCall> $toolCalls
     * @param list<mixed> $items the output list, decoded
     */
    private function sealedOutput(
        #[SensitiveParameter]
        string $text,
        #[SensitiveParameter]
        array $toolCalls,
        #[SensitiveParameter]
        string $body,
        #[SensitiveParameter]
        array $items,
    ): ?OpaquePart {
        if (! OutputItems::holdsWhatGoesBack($items)) {
            return null;
        }

        $list = RawJson::at($body, ['output'], OutputItems::LIMIT_BYTES);
        $kept = $list === null ? null : OutputItems::kept($list);
        if ($kept === null || json_decode($kept, true) !== $items) {
            return null;
        }

        return $this->sealedList($text, $toolCalls, $kept);
    }

    /**
     * A list of output items as an opaque part: one string that holds its JSON text. Null when it is not a list
     * this adapter keeps, holds nothing that must go back, or does not say what the answer says.
     *
     * @param list<ToolCall> $toolCalls
     */
    private function sealedList(
        #[SensitiveParameter]
        string $text,
        #[SensitiveParameter]
        array $toolCalls,
        #[SensitiveParameter]
        string $list,
    ): ?OpaquePart {
        $kept = OutputItems::kept($list);
        $decoded = $kept === null ? null : json_decode($kept, true);
        if ($kept === null || ! is_array($decoded) || ! array_is_list($decoded) || ! OutputItems::holdsWhatGoesBack($decoded)
            || ! OutputItems::agrees($kept, $text, $toolCalls)) {
            return null;
        }

        return $this->seal($text, $toolCalls, ['output' => $kept]);
    }

    // ---------------------------------------------------------------------------------------------------------
    // The model list.
    // ---------------------------------------------------------------------------------------------------------

    protected function modelsRequest(float $timeoutSeconds): ?HttpRequest
    {
        // The list is one of the gateway, not of a model: the options of the preset itself say whether it exists.
        $this->options(null);

        $listing = $this->option('model_listing') ?? 'native';
        if ($listing === 'none') {
            return null;
        }
        if ($listing !== 'native') {
            throw $this->failure(ErrorReason::NotConfigured, 'the option model_listing of the preset has a value outside its list');
        }

        return new HttpRequest('GET', $this->url('/models'), ['Accept' => 'application/json'], [], $timeoutSeconds);
    }

    protected function readModels(#[SensitiveParameter] HttpResponse $response): array
    {
        $body = ErrorBody::decoded($response->body);
        if ($body === null) {
            throw $this->failure(ErrorReason::ProviderError, 'the body is not JSON');
        }
        // Decoded once more, as it was written: only so can an empty object be told from an empty list.
        $isAList = is_array(json_decode($response->body, false));
        if (! $isAList && ErrorBody::isIn($body) && ! is_array($body['data'] ?? null) && ! is_array($body['models'] ?? null)) {
            throw $this->failure(ErrorReason::ProviderError, 'the response holds an error', ErrorBody::code($body));
        }

        $models = ModelList::read($body, $isAList, 'id');
        if ($models === null) {
            throw $this->failure(ErrorReason::ProviderError, 'the response holds no model list');
        }

        return $models;
    }

    // ---------------------------------------------------------------------------------------------------------
    // A failed response.
    // ---------------------------------------------------------------------------------------------------------

    protected function providerCode(#[SensitiveParameter] HttpResponse $response): ?string
    {
        return ErrorBody::code(ErrorBody::decoded($response->body));
    }

    /**
     * A 429 that says the account is out of credit or over a spend limit is a refusal that waiting does not lift;
     * a 403 that names a policy refusal is a refusal of the content, not of the sign-in.
     */
    protected function refineReason(#[SensitiveParameter] HttpResponse $response, ErrorReason $reason): ErrorReason
    {
        return match (true) {
            $response->status === 429 && ErrorBody::saysNoCredit(ErrorBody::decoded($response->body)) => ErrorReason::Rejected,
            $response->status === 403 && ErrorBody::saysPolicyRefusal(ErrorBody::decoded($response->body)) => ErrorReason::Rejected,
            default => $reason,
        };
    }

    /**
     * The wait of the `Retry-After` header; without one, the wait of `retry-after-ms`, which is in milliseconds.
     */
    protected function retryAfterSeconds(#[SensitiveParameter] HttpResponse $response): ?float
    {
        $seconds = parent::retryAfterSeconds($response);
        if ($seconds !== null) {
            return $seconds;
        }

        $milliseconds = trim((string) $response->header('retry-after-ms'));

        return preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $milliseconds) === 1 ? (float) $milliseconds / 1000.0 : null;
    }

    // ---------------------------------------------------------------------------------------------------------
    // The options.
    // ---------------------------------------------------------------------------------------------------------

    /**
     * The options as they are for a model, or as the preset itself has them when no model is given.
     *
     * @throws GatewayException not_configured, when an option has a name this adapter does not know, or holds a
     *                          value outside its list; the detail names a known option, never a value
     */
    private function options(?string $model): Options
    {
        $options = $model === null ? $this->preset->adapterOptions : $this->preset->optionsFor($model);

        // The name is whatever the preset wrote: it is not repeated.
        if (Options::hasAnUnknownOption($options)) {
            throw $this->failure(ErrorReason::NotConfigured, 'the preset has an adapter option this adapter does not know');
        }
        $wrong = Options::optionOutsideItsList($options);
        if ($wrong !== null) {
            throw $this->failure(ErrorReason::NotConfigured, 'the option ' . $wrong . ' of the preset has a value outside its list');
        }

        return new Options($options);
    }
}
