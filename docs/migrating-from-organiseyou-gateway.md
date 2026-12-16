# Migrating from the OrganiseYou gateway

How the classes of the OrganiseYou application's own gateway (`App\AI\Gateway`) map to this library. Read the
[README](../README.md) first: it shows every class named here with a sample that runs.

The application calls one provider today, through `MistralGateway`, with the platform's key. After the move it calls
the same provider through `Contract\Gateway`, built from the worked definition `mistral` (`tests/Presets/Mistral.php`,
copied into the application with its own namespace), and no class of the application names the provider outside the
place where it builds its list of presets (LR-44).

## 1. Building the gateway

| Today | With the library |
|---|---|
| `MistralGateway`, built by the container | `GatewayFactory::create($preset, $credentials, $transport, $config)`, once per preset and key, in the container. It sends nothing. |
| The platform key from the configuration | `new Credentials\BearerKey($key)`. The library reads no configuration and no environment: the application hands the key over. |
| `MistralConnector`, a Saloon `Connector` that sends with its `GuzzleSender` (base URL, bearer key, `timeout` and `connect_timeout`) | `new Transport\Psr18Transport($client, $factory, $factory)` on a Guzzle client set as the README says (no redirects, no error exceptions, `stream` true, `timeout` and `read_timeout`). The address and the sign-in come from the preset and the credentials; the connector's `Accept` header is the adapter's work. |
| The connector's `OutboundUrlGuard` middleware (`$guard->middleware('ai')` on the `GuzzleSender`) | A `Transport` of the application that wraps the PSR-18 bridge and asks the guard before it sends, as `ApprovedHostsTransport` in the README does, throwing `TransportException(TransportFailure::Blocked)` for a refused address: the call then fails as `not_configured` and is not tried again. **Without this the host check is lost.** The guard's middleware could also go on the handler stack of the Guzzle client, but then a refusal is an exception of the client, which the bridge reports as a lost connection (`unavailable`, decision G40) and the retry policy tries again. |
| The connector's rate-limit plugin (`HasRateLimits`, one platform-wide ceiling per minute, counted in the Laravel cache) | Stays in the application, around the calls of the gateway: count and refuse before `complete()`, `stream()` or a run of the tool loop, with the application's own reason. Not in a `Transport` wrapper: there it would count every retry and every request of `check()`, and its only refusal, `blocked`, is reported as `not_configured`, which says something else. |
| The retry settings of the configuration (`ai.retry.*`; the backoff in milliseconds) | `new RetryPolicy($waitsSeconds, $maxProviderWaitSeconds)`, required, no default: the list of waits is the backoff **in seconds** (divide the milliseconds by 1000), its length the number of retries. The largest wait the application accepts from a `Retry-After` (`max_retry_after_seconds` today) is `$maxProviderWaitSeconds`. |
| The tracer that writes an envelope per HTTP call | A `Transport\AttemptObserver` in `GatewayConfig::$observer`. It hears every attempt, retries and `check()` included, with the preset id, the operation, the trace id, the request (`toArray()` masks the secret headers), the response, the outcome and the duration. |
| `AiModels::current()`, the platform's model | Stays in the application. Its value goes into `Request::$model`, which is now required. |
| The per-organization limits and the audit entry | Stay in the application, before and after the call. The library has no limit of its own. |

The observer receives the request body as sent and the provider's response body unchanged. The application's rule
that a trace keeps a placeholder in place of a value that must not be written down (`AiMessage::$traced`) now lives in
the application's observer: replace those values there before the trace is written.

## 2. `AiRequest` → `Contract\Request`

| `AiRequest` | `Request` | Note |
|---|---|---|
| (none: the gateway chose the model) | `model` | Required. |
| (none: the timeout was configuration) | `timeoutSeconds` | Required, no default. One deadline for the whole call: every attempt and every wait between attempts. |
| `messages` (`list<AiMessage>`) | `messages` (`list<Message>`) | See section 3. System messages come first. |
| `responseFormat` (`JsonSchemaFormat`) | `responseFormat` (`ResponseFormat`) | `new ResponseFormat(JsonSchema::fromArray($schema), $name, $description ?? '')`. `strict` has no counterpart: whether a strict flag is sent is an option of the preset (`json_schema_strict`). **A change in behaviour:** today `strict` is true by default and is sent; the `mistral` definition leaves the option at its default, `omit`, so no strict flag is sent. The answer is always checked against the whole schema. |
| `temperature`, default 0.2 | `temperature`, default `null` | `null` is the provider's default. Give 0.2 to keep today's behaviour. A model that takes no temperature refuses the request as `not_supported` before anything is sent; ask `capabilities($model)->temperature`. |
| `maxTokens` | `maxOutputTokens` | The cap of the configuration stays in the application: lower the value before you build the request. |
| `tools` (`list<AiToolDefinition>`) | `tools` (`list<ToolDefinition>`) | `new ToolDefinition($name, $description, JsonSchema::fromArray($parameters))`. `strict` has no counterpart: it is the preset option `tool_strict`. **A change in behaviour:** today `strict` is true by default and is sent; the `mistral` definition leaves `tool_strict` at its default, `omit`, so no strict flag is sent on a tool. |
| `toolChoice` (`auto`, `none`, `any`, `required`) | `toolChoice` (`ToolChoice`) | `ToolChoice::auto()`, `ToolChoice::none()`; both `any` and `required` are `ToolChoice::required()`: the preset says which word the provider takes (the `mistral` definition sends `any`). New: `ToolChoice::tool($name)` forces one named tool where `capabilities()->forcedToolCall` allows it. |
| `parallelToolCalls` | (none) | The library sends no such flag. `capabilities($model)->parallelToolCalls` says whether one answer can hold several calls. |
| (the rule "tools and a response format never together") | (allowed) | Both may go in one request where `capabilities()->toolsWithStructuredOutput` is not `none`. The tool loop asks for a final structured answer itself (section 7), so the application no longer needs to ask for it as a function call. |
| (none) | `traceId` | Optional. Give the application's own id to find the call in the trace; without one the library makes one. |

## 3. `AiMessage` → `Contract\Message`

| `AiMessage` | `Message` |
|---|---|
| `AiMessage::system($content)` | `Message::system($text)` |
| `AiMessage::user($content, $traced)` | `Message::user($text)`; `traced` has no counterpart (section 1) |
| `AiMessage::assistant($content)` | `Message::assistant($text)` |
| `AiMessage::assistantToolCalls($toolCalls, $content)` | `$answer->toMessage()`, the assistant message of the answer as it came. Build `Message::assistant($text, ...$toolCalls)` only for a message the application writes itself. |
| `AiMessage::tool($toolCallId, $name, $content)` | `Message::toolResult($toolCallId, $toolName, $text)` |
| `$message->content` | `$message->text()` |

Use `$answer->toMessage()` for the next round, and store the messages as they are: an assistant message can carry a
`Contract\OpaquePart`, data of the provider that must go back unchanged. The `mistral` definition uses one for the
reasoning entries of an answer (`reasoning_carrier: content_entries`). Skip such a part when you read a message;
keep it when you store or send one.

## 4. `AiResponse` → `Contract\Answer`

| `AiResponse` | `Answer` | Note |
|---|---|---|
| `content` | `text` | |
| `data` | `structured?->data` | `null` without a response format and for an answer with tool calls. |
| `outputErrors` | `structured?->reasons()` | One line per reason: `not JSON …`, a schema mismatch as `/path: message`, or cut off at the token limit. |
| `isValid()` | `structured?->isUsable()` | An unusable answer is still returned, never thrown, as today. |
| `model` | `model` | |
| `finishReason` (the provider's word) | `finishReason` (`FinishReason`) | One of `stop`, `tool_calls`, `length`, `content_filter`, `refusal`, `other`, the same for every provider. An answer without text and without a tool call is returned only with `length`, `content_filter` or `refusal`: look at the finish reason before you use the text. |
| `promptTokens`, `completionTokens` (`int`) | `usage->inputTokens`, `usage->outputTokens` (`?int`) | `null` when the provider did not report it. Decide in the audit entry what `null` writes. |
| `latencyMs`, `attempts` | `latencyMs`, `attempts` | The latency covers the whole call, every attempt and every wait. |
| `traceId` (`?string`) | `traceId` (`string`) | Always set. |
| `toolCalls` (`list<AiToolCall>`) | `toolCalls` (`list<ToolCall>`) | Section 5. |

## 5. `AiToolCall` → `Contract\ToolCall`

| `AiToolCall` | `ToolCall` |
|---|---|
| `id`, `name` | `id`, `name` (the name as the model wrote it: check it against your tools) |
| `arguments` (`?array`) | `arguments` (`?array`) |
| `argumentsError` (`?string`) | `argumentsError` (`?string`); `isReadable()` is true when the arguments could be read |
| `fromProvider($id, $name, $arguments)` | Done by the adapter. `ToolCall::decoded()` and `ToolCall::unreadable()` build one by hand, for a test. |
| (none) | `rawArguments`: the arguments as they arrived, sent back with the call in the next round |

As today, arguments that cannot be read are a value, not an exception: tell the model, and do not throw.

## 6. `AiGatewayException` → `Contract\GatewayException`

`GatewayException::$reason` is the enum `ErrorReason`. Its eight reasons are the same for every provider.

| `AiGatewayException::$reason` | `ErrorReason` | Note |
|---|---|---|
| `not_configured` | `NotConfigured` | A missing setting, credentials the preset does not accept, or the application's transport refused the address. A key that is missing in the application's configuration is the application's own check now, before the gateway is built. |
| `rate_limited` | `RateLimited` | Only the provider's 429, after the retries; `retryAfterSeconds` as today. The application's own per-minute ceiling stays in the application, with its own reason. |
| `unavailable` | `Unavailable` | A 5xx, a 408 or a lost connection after the retries, and a redirect, which is never followed. |
| (part of `unavailable`) | `Timeout` | New: the deadline of the call ran out. Treat it as `unavailable` where the application falls back (the template picker, the normal builders). |
| `rejected` | `Rejected` | The provider refused the request: an unknown model, an invalid schema, a value out of range, an account out of credit (with the provider's code). |
| (part of `rejected`: a 401 or 403) | `CredentialsRejected` | New: the provider refused the key. |
| `provider_error` | `ProviderError` | |
| (none) | `NotSupported` | New: the model cannot do what the request asks (tools, a forced tool, a response format, a temperature). Nothing was sent; ask `capabilities()` first. |
| `tools_unreachable` | (none) | The provider no longer calls the application's tools: the application runs them itself (section 7). A tool that fails becomes a tool message the model reads, not an exception. |
| `limit_reached` | (none) | The organization's daily limit stays in the application, checked before the call. |

| `AiGatewayException` | `GatewayException` |
|---|---|
| `status` | `httpStatus` |
| `retryAfterSeconds` | `retryAfterSeconds` |
| `traceId` | `traceId` (always set) |
| `providerCode` | `providerCode` (the provider's code when it is a plain word, in small letters) |
| the message, written per case | `getMessage()`, built by the library from the reason, the status, the code and `detail`; never text of the provider, never a key |
| `previous` | none: nothing is chained |
| (none) | `attempts`, `detail` |

`stream()` never throws a `GatewayException`: a failure is its last event, `StreamFailed`, with the text that arrived
before it.

## 7. `converse()` → `Loop\ToolLoop`

The library has no conversation operation and no connector on the provider's side (decision G4). A builder-chat turn
is a run of the tool loop: the application's own executor runs the tools, and the provider keeps nothing.

| Today (`AiConversation`, `AiConversationTurn`, `AiConversationEvent`) | With the library |
|---|---|
| `converse($conversation)` | `(new ToolLoop($gateway))->stream($request, $executor, $limits)`, read to its `LoopFinished`. |
| `inputs` (the provider's `message.input` and `message.output` entries) | `Request::$messages`: `Message::user()` and the assistant messages of earlier turns. A session stored in the provider's entry format is converted once by the application. |
| `instructions` | The first message, `Message::system($instructions)`. |
| `connectorId`, `toolToken` | None. The provider never calls the application: the application's `ToolExecutor` runs each call itself, so no tool credential leaves the application. |
| `toolInclude` (the tools the user may use) | `Request::$tools`: one `ToolDefinition` per tool the user may use, with the tool's name, description and input schema. A call to any other tool never reaches the executor: the model gets a fixed tool message. |
| `temperature`, `maxTokens` | `Request::$temperature`, `Request::$maxOutputTokens`, as in section 2. |
| `onEvent` (a closure) | The events of `stream()`, in a `foreach`. No callable is handed to the library. |
| `AiConversationEvent::messageDelta($text)` | `Loop\RoundText` (one per piece of text). |
| `AiConversationEvent::toolExecution($tool)` | `Loop\ToolCallRequested`, then `Loop\ToolResultReady` with the result and its source. |
| `AiConversationEvent::turnCompleted($usage)` | `Loop\LoopFinished` whose `result->status` is not `failed`; `result->usage` sums every round. |
| `AiConversationEvent::turnFailed($message)` | `Loop\LoopFinished` with the status `failed`; `result->error` is the `GatewayException`. Show its reason, never a provider's text. |
| (the appended rounds for a wrong function call) | None. A call to a tool that is not in the request goes back to the model as a fixed tool message, within the same run. `Loop\LoopLimits` bounds the rounds and the tool calls. |
| The per-connector lock on concurrent turns (`Cache::lock` on the connector id; a turn that waits too long fails as `rate_limited`, "Another chat turn … still running") | Goes away with the connector: it exists because the provider calls the application's tools with the connector's one credential, so two turns at once could run tools with each other's token and user. With the loop each turn runs its tools in its own executor, with its own user, so turns need no lock. If the application wants one turn at a time per organization for another reason, that lock stays in the application, around the run. |
| `AiConversationTurn::$conversationId` | None: nothing is stored at the provider. |
| `AiConversationTurn::$outputs` | `LoopResult::$messages`: the whole transcript, the request's messages first. Store the messages after the request's as the turn. Every tool call in it has its tool message, so it is a valid next request. |
| `messageText()` | `$result->answer?->text`, or the joined text of the `RoundText` events of the last round. |
| `functionCallIds()` | The `ToolResultReady` events whose source is `unknown_tool`. |
| `model` | `$result->answer?->model` |
| `promptTokens`, `completionTokens` | `$result->usage->inputTokens`, `$result->usage->outputTokens` (`null` when a round did not report it) |
| `latencyMs`, `attempts` | Summed by the application over the answers of the `Loop\RoundFinished` events. |
| `rounds` | `$result->rounds` counts every call of the gateway, the first included. |
| `traceId` | Give one in `Request::$traceId`: every round carries it. |

A turn that ends at a limit, refused or withheld is a status of the result, not an exception: `round_limit`,
`tool_call_limit`, `refused`, `content_filtered`.

## 8. The rest

| Today | With the library |
|---|---|
| `AiGateway::complete()` | `Gateway::complete()`. `Gateway::stream()` gives the same answer as events. |
| `AiModelCatalog::models()` | `Gateway::models($timeoutSeconds)`, with the customer's or the platform's credentials. |
| `AiModelInfo` | `ModelInfo`: `id`, `name`, `contextLength` (`?int`, in place of `maxContextLength`), `aliases`, `deprecated` (`bool`, in place of the `deprecation` text). A model that does not serve chat is left out of the list, so `chat` has no counterpart. `functionCalling` has no counterpart either: the library never reads a capability from a model card. `capabilities($id)->toolCalling` answers from the preset, its model overrides and the defaults of the format; where a card says a model cannot call tools, add a `ModelOverride` with `'tool_calling' => 'none'` for it. |
| `AiModelInfo::fromMistralCard()` | Done by the adapter. |
| `FakeAiGateway` | `Testing\FakeGateway`: script answers, tool calls, streams and failures in order; `requests()` shows what the application sent. A builder-chat test scripts the rounds of a loop run, as the README shows. |
| `JsonSchemaFormat` | `ResponseFormat` with a `JsonSchema` (section 2). |
| `AiToolDefinition` | `ToolDefinition` with a `JsonSchema` (section 2). |

A new check the application did not have: `Gateway::check($model, $timeoutSeconds)` answers whether the settings of a
provider work (sign-in, model, tool call, structured answer, stream) before the first real call.
