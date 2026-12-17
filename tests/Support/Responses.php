<?php

declare(strict_types=1);

namespace OrganiseYou\LlmGateway\Tests\Support;

use OrganiseYou\LlmGateway\Adapter\OpenAiResponses\ResponsesAdapter;
use OrganiseYou\LlmGateway\Contract\Answer;
use OrganiseYou\LlmGateway\Contract\Credentials\BearerKey;
use OrganiseYou\LlmGateway\Contract\Credentials\CredentialKind;
use OrganiseYou\LlmGateway\Contract\Credentials\Credentials;
use OrganiseYou\LlmGateway\Contract\Gateway;
use OrganiseYou\LlmGateway\Contract\JsonSchema;
use OrganiseYou\LlmGateway\Contract\Message;
use OrganiseYou\LlmGateway\Contract\OpaquePart;
use OrganiseYou\LlmGateway\Contract\Request;
use OrganiseYou\LlmGateway\Contract\ResponseFormat;
use OrganiseYou\LlmGateway\Contract\RetryPolicy;
use OrganiseYou\LlmGateway\Contract\Stream\StreamEvent;
use OrganiseYou\LlmGateway\Contract\ToolCall;
use OrganiseYou\LlmGateway\Contract\ToolDefinition;
use OrganiseYou\LlmGateway\GatewayConfig;
use OrganiseYou\LlmGateway\GatewayFactory;
use OrganiseYou\LlmGateway\Preset\BaseUrlRule;
use OrganiseYou\LlmGateway\Preset\ModelOverride;
use OrganiseYou\LlmGateway\Preset\Preset;
use OrganiseYou\LlmGateway\Preset\PresetField;
use OrganiseYou\LlmGateway\Testing\FakeClock;
use OrganiseYou\LlmGateway\Testing\FakeTransport;
use OrganiseYou\LlmGateway\Transport\AttemptObserver;
use OrganiseYou\LlmGateway\Transport\HttpResponse;
use OrganiseYou\LlmGateway\Transport\NullAttemptObserver;
use SensitiveParameter;

/**
 * Builds what the tests of the Responses adapter need: a preset on a made-up address, a gateway on it, requests,
 * and the bodies and events a server of the format gives. Everything here is made up: ids, model names and text.
 */
final class Responses
{
    public const string BASE_URL = 'https://llm.example.test/v1';

    public const string MODEL = 'example-reasoner-1';

    /** The options of the entries `openai` and `openai-eu` (docs/design/adapters.md, 4.4.1). */
    public const array OPENAI_OPTIONS = ['max_output_tokens_minimum' => 16];

    /** The options of the entry `azure-openai`. */
    public const array AZURE_OPTIONS = ['tool_strict' => 'false', 'strict_subset' => 'narrow', 'model_listing' => 'none'];

    /** The options of the entry `grok`. */
    public const array GROK_OPTIONS = ['tool_strict' => 'omit', 'json_schema_strict' => 'omit', 'tools_with_structured_output' => 'native'];

    /** The two settings of the test preset that are sent as headers, filled in. */
    public const array HEADER_SETTINGS = ['organization' => 'org-example01', 'project' => 'proj_example01'];

    /** Every top-level field the adapter may ever send, in its order. */
    public const array FIELDS = ['model', 'input', 'tools', 'tool_choice', 'parallel_tool_calls', 'text', 'max_output_tokens', 'temperature', 'include', 'store', 'stream'];

    /** The line one provider sends after the last event of a stream, and the others do not. */
    public const string DONE_LINE = "data: [DONE]\n\n";

    public const array USAGE = ['input_tokens' => 3, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 2, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 5];

    /**
     * @param array<string, bool|int|string> $options
     * @param list<ModelOverride> $overrides
     */
    public static function preset(array $options = [], array $overrides = []): Preset
    {
        return new Preset(
            id: 'responses-test',
            label: 'Responses (test)',
            description: 'A made-up server for the tests.',
            adapter: ResponsesAdapter::class,
            baseUrlRule: BaseUrlRule::CustomerMay,
            defaultBaseUrl: self::BASE_URL,
            credentialKinds: [CredentialKind::BearerKey, CredentialKind::HeaderKey, CredentialKind::BearerToken],
            keyHeader: 'api-key',
            fields: [
                new PresetField('organization', 'Organization', false, 'org-[A-Za-z0-9]+', 'OpenAI-Organization'),
                new PresetField('project', 'Project', false, 'proj_[A-Za-z0-9]+', 'OpenAI-Project'),
            ],
            dataLocation: 'not stated by the provider',
            dataLocationSource: null,
            sendsNoStoreOption: true,
            adapterOptions: $options,
            modelOverrides: $overrides,
        );
    }

    /**
     * @param array<string, bool|int|string> $options
     * @param array<string, string> $settings
     * @param list<ModelOverride> $overrides
     */
    public static function gateway(
        FakeTransport $transport,
        array $options = [],
        ?RetryPolicy $retry = null,
        ?FakeClock $clock = null,
        #[SensitiveParameter]
        ?Credentials $credentials = null,
        ?AttemptObserver $observer = null,
        array $settings = [],
        array $overrides = [],
    ): Gateway {
        return GatewayFactory::create(
            self::preset($options, $overrides),
            $credentials ?? new BearerKey('key-of-the-test'),
            $transport,
            new GatewayConfig(
                retry: $retry ?? RetryPolicy::none(),
                settings: $settings,
                observer: $observer ?? new NullAttemptObserver(),
                clock: $clock ?? new FakeClock(),
            ),
        );
    }

    public static function request(Message ...$messages): Request
    {
        return new Request(self::MODEL, $messages === [] ? [Message::user('Say hello.')] : array_values($messages), 30.0, traceId: 'trace-1');
    }

    public static function lookup(string $name = 'lookup'): ToolDefinition
    {
        return new ToolDefinition($name, 'Looks up a city.', JsonSchema::fromJson('{"type":"object","properties":{"city":{"type":"string"}},"required":["city"]}'));
    }

    public static function trip(): ResponseFormat
    {
        return new ResponseFormat(
            JsonSchema::fromJson('{"type":"object","properties":{"city":{"type":"string"},"days":{"type":"integer"}},"required":["city","days"],"additionalProperties":false}'),
            'trip',
            'A trip to one city.',
        );
    }

    /**
     * An assistant message item of the format.
     *
     * @param array<string, mixed> $more members beside the usual ones
     * @return array<string, mixed>
     */
    public static function message(string $text = 'Hello.', string $id = 'msg_example01', array $more = []): array
    {
        return ['type' => 'message', 'id' => $id, 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]], ...$more];
    }

    /**
     * A message item that refuses.
     *
     * @return array<string, mixed>
     */
    public static function refusal(string $refusal = 'I cannot help with that.'): array
    {
        return ['type' => 'message', 'id' => 'msg_example02', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'refusal', 'refusal' => $refusal]]];
    }

    /**
     * A function call item of the format.
     *
     * @return array<string, mixed>
     */
    public static function call(mixed $arguments = '{"city":"Paris"}', ?string $callId = 'call_example01', ?string $name = 'lookup', string $id = 'fc_example01'): array
    {
        $item = ['type' => 'function_call', 'id' => $id];
        if ($callId !== null) {
            $item['call_id'] = $callId;
        }
        if ($name !== null) {
            $item['name'] = $name;
        }
        $item['arguments'] = $arguments;
        $item['status'] = 'completed';

        return $item;
    }

    /**
     * A reasoning item of the format.
     *
     * @return array<string, mixed>
     */
    public static function reasoning(string $encrypted = 'gAAAA-example-reasoning', string $id = 'rs_example01'): array
    {
        return ['type' => 'reasoning', 'id' => $id, 'summary' => [], 'encrypted_content' => $encrypted];
    }

    /**
     * A response object with these output items.
     *
     * @param array<mixed> $output
     * @param array<string, mixed> $more top-level fields beside the usual ones, or in place of them
     * @return array<string, mixed>
     */
    public static function body(array $output, string $status = 'completed', array $more = []): array
    {
        return [
            'id' => 'resp_example01',
            'object' => 'response',
            'created_at' => 1790000000,
            'status' => $status,
            'error' => null,
            'incomplete_details' => null,
            'model' => 'example-reasoner-1-2026-01-01',
            'output' => array_values($output),
            'store' => false,
            'usage' => self::USAGE,
            ...$more,
        ];
    }

    /**
     * A successful answer of the format with these output items.
     *
     * @param array<mixed>|null $output null: one message item "Hello."
     * @param array<string, mixed> $more
     */
    public static function answered(?array $output = null, string $status = 'completed', array $more = []): HttpResponse
    {
        return new HttpResponse(200, ['Content-Type' => 'application/json'], self::json(self::body($output ?? [self::message()], $status, $more)));
    }

    /**
     * A failed response of the format.
     *
     * @param array<string, mixed>|string $body
     * @param array<string, string> $headers
     */
    public static function failed(int $status, array|string $body = '', array $headers = []): HttpResponse
    {
        return new HttpResponse($status, $headers, is_array($body) ? self::json($body) : $body);
    }

    /**
     * The error body of the format.
     *
     * @return array<string, mixed>
     */
    public static function error(?string $code, ?string $type = 'invalid_request_error', string $message = 'No.'): array
    {
        return ['error' => ['message' => $message, 'type' => $type, 'param' => null, 'code' => $code]];
    }

    /**
     * One event of a stream: an event line with its type and a data line whose JSON repeats the type.
     *
     * @param array<string, mixed> $data
     */
    public static function event(string $type, array $data = [], ?int $sequence = null): string
    {
        return 'event: ' . $type . "\ndata: " . self::json(['type' => $type, ...$data, ...($sequence === null ? [] : ['sequence_number' => $sequence])]) . "\n\n";
    }

    /**
     * The events of a whole stream for these output items, in the documented order: created, then per item its
     * added event, its deltas (text in pieces, arguments in pieces when asked) and its done event, then the
     * terminal event with the whole response.
     *
     * @param array<array<string, mixed>> $output
     * @param bool $argumentsInPieces true: the arguments of a call arrive as deltas and the added item has none
     * @param array<string, mixed> $more top-level fields of the response beside the usual ones
     * @return list<string>
     */
    public static function streamOf(array $output, string $status = 'completed', bool $argumentsInPieces = true, array $more = []): array
    {
        $body = self::body($output, $status, $more);
        $begun = [...$body, 'status' => 'in_progress', 'output' => [], 'usage' => null];
        $events = [self::event('response.created', ['response' => $begun]), self::event('response.in_progress', ['response' => $begun])];
        foreach (array_values($output) as $index => $item) {
            $type = $item['type'] ?? null;
            if ($type === 'message') {
                $events[] = self::event('response.output_item.added', ['output_index' => $index, 'item' => [...$item, 'status' => 'in_progress', 'content' => []]]);
                foreach ($item['content'] as $part => $content) {
                    if (($content['type'] ?? null) === 'output_text') {
                        foreach (self::halves($content['text']) as $piece) {
                            $events[] = self::event('response.output_text.delta', ['item_id' => $item['id'], 'output_index' => $index, 'content_index' => $part, 'delta' => $piece]);
                        }
                    } elseif (($content['type'] ?? null) === 'refusal') {
                        foreach (self::halves($content['refusal']) as $piece) {
                            $events[] = self::event('response.refusal.delta', ['item_id' => $item['id'], 'output_index' => $index, 'content_index' => $part, 'delta' => $piece]);
                        }
                    }
                }
            } elseif ($type === 'function_call' && $argumentsInPieces && is_string($item['arguments'] ?? null)) {
                $events[] = self::event('response.output_item.added', ['output_index' => $index, 'item' => [...$item, 'status' => 'in_progress', 'arguments' => '']]);
                foreach (self::halves($item['arguments']) as $piece) {
                    $events[] = self::event('response.function_call_arguments.delta', ['item_id' => $item['id'] ?? '', 'output_index' => $index, 'delta' => $piece]);
                }
            } else {
                $events[] = self::event('response.output_item.added', ['output_index' => $index, 'item' => $item]);
            }
            $events[] = self::event('response.output_item.done', ['output_index' => $index, 'item' => $item]);
        }
        $terminal = match ($status) {
            'incomplete' => 'response.incomplete',
            'failed' => 'response.failed',
            default => 'response.completed',
        };
        $events[] = self::event($terminal, ['response' => $body]);

        return $events;
    }

    /**
     * The body of the request the transport received, decoded.
     *
     * @return array<string, mixed>
     */
    public static function sent(FakeTransport $transport, int $at = 0): array
    {
        /** @var array<string, mixed> $body */
        $body = json_decode($transport->requests()[$at]->body, true, 512, JSON_THROW_ON_ERROR);

        return $body;
    }

    /**
     * The body the adapter sends for a request to a server with these options: the request goes to a transport
     * that answers "Hello.", through complete() or as a stream, and what the transport received is given.
     *
     * @param array<string, bool|int|string> $options
     * @param list<ModelOverride> $overrides
     * @return array<string, mixed>
     */
    public static function bodyFor(Request $request, array $options = [], bool $stream = false, array $overrides = []): array
    {
        $transport = new FakeTransport();
        $gateway = self::gateway($transport, $options, overrides: $overrides);

        if ($stream) {
            $transport->willStream(200, [], ...self::streamOf([self::message()]));
            Talk::finishedIn(Talk::events($gateway->stream($request)));
        } else {
            $transport->willReturn(self::answered());
            $gateway->complete($request);
        }

        return self::sent($transport);
    }

    /**
     * The answer of a server with these options to the plain request, given this response.
     *
     * @param array<string, bool|int|string> $options
     */
    public static function answerTo(HttpResponse $response, array $options = [], ?Request $request = null): Answer
    {
        $transport = (new FakeTransport())->willReturn($response);

        return self::gateway($transport, $options)->complete($request ?? self::request());
    }

    /**
     * The events of a stream of a server with these options, given these chunks.
     *
     * @param array<array-key, string> $chunks
     * @param array<string, bool|int|string> $options
     * @return list<StreamEvent>
     */
    public static function eventsOf(array $chunks, array $options = [], ?Request $request = null): array
    {
        $transport = (new FakeTransport())->willStream(200, ['Content-Type' => 'text/event-stream'], ...array_values($chunks));

        return Talk::events(self::gateway($transport, $options)->stream($request ?? self::request()));
    }

    /**
     * A part with the mark and the hash the adapter writes for a message with this text and these calls, holding
     * this output text: a part someone made to fit a message, or the one the adapter would have kept.
     */
    public static function madePart(string $output, string $text, ToolCall ...$calls): OpaquePart
    {
        $hash = hash_init('sha256');
        $fields = [$text];
        foreach ($calls as $call) {
            $fields = [...$fields, $call->id, $call->name, $call->rawArguments];
        }
        foreach ($fields as $field) {
            hash_update($hash, strlen($field) . ':' . $field);
        }

        return new OpaquePart('{"f":"a5","m":"' . hash_final($hash) . '","c":{"output":' . json_encode($output, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '}}');
    }

    /**
     * @param array<mixed> $data
     */
    public static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * A text in two pieces, or one when it is too short; none when it is empty.
     *
     * @return list<string>
     */
    private static function halves(string $text): array
    {
        $characters = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($characters === false || count($characters) < 2) {
            return $text === '' ? [] : [$text];
        }
        $half = intdiv(count($characters), 2);

        return [implode('', array_slice($characters, 0, $half)), implode('', array_slice($characters, $half))];
    }
}
