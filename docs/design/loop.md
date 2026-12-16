# The tool loop: design

Task LG-22. Written 2026-12-16. Requirement ids (LR-nn) are in `docs/requirements.md`, decision ids (Gn) in
`docs/plan/decisions.md`. Words as in `docs/design/contract.md`. "Throws" means `Contract\InvalidValue` from the
constructor unless another class is named (contract 7.4).

## 1. Overview

```
ToolLoop(Gateway)
  ── complete(Request, ToolExecutor, LoopLimits): LoopResult          rounds through Gateway::complete, no events
  ── run(Request, ToolExecutor, LoopLimits): iterable<LoopEvent>       rounds through Gateway::complete
  ── stream(Request, ToolExecutor, LoopLimits): iterable<LoopEvent>    rounds through Gateway::stream
```

- The caller gives the request (model, messages, tools, optional response format), its executor and its limits. The
  loop calls the model, hands each tool call to the executor, feeds the results back, and stops at an answer or a
  limit (LR-15). It never runs a tool itself (LR-14).
- Events are yielded, not pushed: the iterable ends with exactly one `LoopFinished`, which carries the `LoopResult`
  (G145). `complete()` reads `run()` to its end and returns that result.
- Nothing is thrown for a provider failure, a limit, a refusal or an unusable structured answer. Each is a
  `LoopStatus` (G146). What is thrown: `InvalidValue` for a malformed argument, an `\Error` of the executor (G147),
  `WrongUse` when the gateway breaks a stream rule.
- Namespace `OrganiseYou\LlmGateway\Loop`, folder `src/Loop/`. No provider name, no wire word anywhere in it (LR-04).

| Class | Kind | Meets |
|---|---|---|
| `ToolLoop` | `final readonly class` | LR-14, LR-15, LR-17, G16 |
| `ToolExecutor` | interface | LR-14, LR-15 |
| `ToolResult` | value | LR-14, LR-17 |
| `LoopLimits` | value | LR-15 |
| `LoopStatus` | enum | LR-15, LR-33 |
| `LoopResult` | value | LR-15, LR-33 |
| `LoopEvent` | marker interface | LR-16 |
| `RoundKind`, `ToolResultSource` | enums | LR-16, LR-17 |
| `RoundStarted`, `RoundText`, `RoundFinished`, `ToolCallRequested`, `ToolResultReady`, `LoopFinished` | values, implement `LoopEvent` | LR-16 |

## 2. `ToolExecutor` (interface)

```php
namespace OrganiseYou\LlmGateway\Loop;

interface ToolExecutor
{
    public function execute(ToolCall $call): ToolResult;
}
```

- The one seam through which a tool runs. The name is the one `tests/Architecture/NoCallerCodeTest.php` reserves.
- The loop calls it only for a call whose name is one of the request's tools and whose arguments are readable
  (`ToolCall::isReadable()`). So `$call->arguments` is never null here. The executor checks the arguments against its
  own schema; the loop does not.
- Calls run one after another, in the order of the answer. A caller may run them in parallel on its side; the loop
  does not.
- What it throws (G147):
  - an `\Exception` (any subclass, also `GatewayException`): caught. The model gets the fixed text
    `ToolLoop::TOOL_FAILED`; the event says `ExecutorFailed`. The exception's message, class and trace are not copied
    anywhere and the object is dropped at once (`unset`). Why: the message of a caller's exception may hold a
    connection string, a key or customer data (LR-26), and the loop cannot tell. An executor that wants the model to
    read the reason returns `ToolResult::error($text)` itself.
  - an `\Error`: not caught. It is a fault in code, as `ForeignFault` is (contract 7.4). The loop ends; the caller
    loses this run's result.

## 3. `ToolResult` (value)

| Field | Type | Validation |
|---|---|---|
| `text` | `string` | throws when not valid UTF-8. May be empty. Sent to the model as the tool message. |
| `isError` | `bool` | Not sent separately: the contract's tool message has no error flag. Shown in the event. |

```php
public static function success(string $text): self;   // isError false
public static function error(string $text): self;     // isError true
```

## 4. `LoopLimits` (value)

| Field | Type | Validation |
|---|---|---|
| `maxRounds` | `int` | throws below 1. No default. |
| `maxToolCalls` | `int` | throws below 1. No default. |

The constructor has no defaults and there is no named constructor with defaults (LR-15). How each is counted (G148):

- A **round** is one call of the gateway: every tool round, and the extra structured-answer round of section 7.3. The
  loop checks the limit before a round starts.
- A **tool call** counts when it is handed to the executor, also when the executor throws. A call to an unknown tool,
  a call with unreadable arguments and a call that is not run do not count: the round limit stops a model that keeps
  garbling.

## 5. `LoopStatus` (enum) and `LoopResult` (value)

`LoopStatus`:

| Case | Value | When |
|---|---|---|
| `Answered` | `answered` | An answer without tool calls; when a response format was given, its structured result is usable. |
| `StructuredUnusable` | `structured_unusable` | A response format was given and the final structured result is not usable (LR-33, G52, G53). |
| `RoundLimit` | `round_limit` | Another round was needed and `maxRounds` were used. |
| `ToolCallLimit` | `tool_call_limit` | An answer asked for a call beyond `maxToolCalls`. |
| `Refused` | `refused` | An answer ended with `FinishReason::Refusal`. |
| `ContentFiltered` | `content_filtered` | An answer ended with `FinishReason::ContentFilter`. |
| `Failed` | `failed` | The gateway threw `GatewayException`, a stream ended with `StreamFailed`, or the structured check threw `rejected` (G146). |

An answer cut off at the token limit (`Length`) without tool calls is `Answered` without a response format (the caller
reads `answer->finishReason`) and `StructuredUnusable` with one (the check says "cut off").

`LoopResult`:

| Field | Type | Meaning |
|---|---|---|
| `status` | `LoopStatus` | |
| `messages` | `list<Message>` | The whole transcript: the request's messages and every message the loop added, in order. Every tool call in it has its tool message (section 8), so `$request->withMessages($result->messages)` is a valid next request. It also holds the messages the loop put into a structured-answer round: the `FINAL_ANSWER_PROMPT` user message (or the instructions in its place), and the instructions system message when that round is the first; not on `Failed`, nor on `RoundLimit` before that round (G154). |
| `answer` | `?Answer` | The last answer received. Null only when the first round failed. |
| `structured` | `?StructuredResult` | The final structured result (section 7). Null when no response format was given or the loop ended before a final answer. |
| `usage` | `Usage` | Summed over every answer received. A field is null when any answer did not report it (G151); both are null when no answer was received (G154). |
| `rounds` | `int` | Rounds started. |
| `toolCalls` | `int` | Calls handed to the executor. |
| `error` | `?GatewayException` | Only for `Failed`. |

Validation, each throws:

1. `messages` is empty, not a list, or holds a value that is not a `Message`.
2. `error` is null while `status` is `Failed`, or not null while it is not.
3. `answer` is null while `status` is not `Failed`.
4. `structured` is null or usable while `status` is `StructuredUnusable`; not null and not usable while `status` is
   `Answered`; not null while `status` is another case.
5. `rounds` below 1; `toolCalls` below 0.

## 6. Events

`LoopEvent` is a marker interface, as `Stream\StreamEvent` is. The six classes are values.

| Class | Fields | When |
|---|---|---|
| `RoundStarted` | `int $round`, `RoundKind $kind`, `Request $request` | Before a round's gateway call. `request` is exactly what is sent. |
| `RoundText` | `int $round`, `string $text` (throws when empty) | Text of the answer. Streamed: one per `TextDelta`. Not streamed: one with the whole text, when not empty. |
| `RoundFinished` | `int $round`, `Answer $answer` | The round's answer arrived. Its usage is in the answer. |
| `ToolCallRequested` | `int $round`, `ToolCall $call` | Per tool call of the answer, in order, before its result. |
| `ToolResultReady` | `int $round`, `ToolCall $call`, `ToolResult $result`, `ToolResultSource $source` | The result the model gets for that call. |
| `LoopFinished` | `LoopResult $result` | Always the last event, exactly once. |

`round` throws below 1 in every class. `RoundKind`: `Tools = 'tools'`, `StructuredAnswer = 'structured_answer'`.

`ToolResultSource`: `Executor = 'executor'` (the executor returned it, success or error), `ExecutorFailed =
'executor_failed'`, `UnknownTool = 'unknown_tool'`, `UnreadableArguments = 'unreadable_arguments'`, `NotRun =
'not_run'`.

Order of one round: `RoundStarted`, `RoundText`…, `RoundFinished`, then per tool call `ToolCallRequested` and
`ToolResultReady`. After the last round: `LoopFinished`. A failed round: `RoundStarted`, `RoundText`… (streamed, what
arrived), `LoopFinished`.

**Streamed and not streamed give the same events apart from `RoundText`.** The loop yields tool-call events only from
the finished `Answer`, never from `ToolCallStarted`/`ToolCallCompleted`; it ignores `UsageReported` (the answer holds
it). The text of all `RoundText` of a round equals `answer->text` in both variants.

No event holds a credential: they hold the caller's request, the answer, tool calls and tool results, none of which
carries a secret (contract 11.2, LR-26). The helper call of the forced route (7.3) has no events, as an adapter's
helper call is not in `Answer::$toolCalls` (contract 4.4). That holds for a forced round that gives its structured answer; when that round ends as `Refusal` or `ContentFilter`, every call of it, the helper call included, gets `ToolCallRequested` and `ToolResultReady` with source `NotRun` and the text `NOT_RUN_ENDED` (G153).

## 7. `ToolLoop`

```php
final readonly class ToolLoop
{
    public const string UNKNOWN_TOOL = 'There is no tool with this name. Call one of these tools: %s.';
    public const string NO_TOOLS = 'There are no tools in this conversation.';
    public const string UNREADABLE_ARGUMENTS = 'The arguments of this call could not be read (%s). Call the tool again with arguments that are one JSON object matching its schema.';
    public const string TOOL_FAILED = 'The tool failed and gave no result.';
    public const string NOT_RUN_LIMIT = 'This tool call was not run: the limit of tool calls was reached.';
    public const string NOT_RUN_FINAL = 'This tool call was not run: the final answer was asked for.';
    public const string NOT_RUN_ENDED = 'This tool call was not run: the answer was refused or withheld.';   // G153
    public const string STRUCTURED_RECEIVED = 'The structured answer was received.';
    public const string FINAL_ANSWER_PROMPT = 'Give your final answer now, in the requested structured form.';

    public function __construct(Gateway $gateway);

    public function complete(Request $request, ToolExecutor $executor, LoopLimits $limits): LoopResult;
    /** @return iterable<int, LoopEvent> */
    public function run(Request $request, ToolExecutor $executor, LoopLimits $limits): iterable;
    /** @return iterable<int, LoopEvent> */
    public function stream(Request $request, ToolExecutor $executor, LoopLimits $limits): iterable;
}
```

`UNKNOWN_TOOL`'s `%s` is the request's tool names joined with `, `; with no tools, `NO_TOOLS` is used. The garbled
name is never echoed: it may be invalid UTF-8 or empty (G118 (3)). `UNREADABLE_ARGUMENTS`'s `%s` is
`ToolCall::$argumentsError`, which the adapter wrote; the contract does not require it to be valid UTF-8, so a reason that is not is replaced by the fixed text "the reason is not valid text" (G153), and the run still ends with `LoopFinished`.

`run()` and `stream()` are lazy (generators): nothing is sent before the caller iterates, as `Gateway::stream`. A
caller that stops iterating stops the loop; no further round and no further executor call happen.

### 7.1 One run, step by step

At the start: `$caps = $gateway->capabilities($request->model)` (sends nothing, G27). `$tools = $request->tools`.
Choose the structured route (7.3). `$messages = $request->messages`.

1. If `rounds === maxRounds`: end `RoundLimit`.
2. Build the round's request (7.2), yield `RoundStarted`, call the gateway.
   - `run`: `complete()`; yield one `RoundText` when the text is not empty. A `GatewayException`: end `Failed`.
   - `stream`: map `TextDelta` to `RoundText`; `StreamFinished` gives the answer; `StreamFailed`: end `Failed` with
     its `error`. A stream that ends without either: `WrongUse`.
3. Yield `RoundFinished`. Add the answer's usage.
4. `Refusal`: append the answer (section 8), end `Refused`. `ContentFilter`: the same, end `ContentFiltered`. No tool call of such an answer is run: each gets `ToolCallRequested`, the tool message `NOT_RUN_ENDED` and `ToolResultReady` with source `NotRun` (G153).
5. The answer has tool calls: append `$answer->toMessage()` (so the opaque part goes back, adapters 5.1). For each
   call in order, yield `ToolCallRequested`, choose its result, append `Message::toolResult($call->id, $call->name,
   $result->text)`, yield `ToolResultReady`:

   | Condition, checked in this order | Result | Source |
   |---|---|---|
   | The tool-call limit was hit earlier in this answer | `error(NOT_RUN_LIMIT)` | `NotRun` |
   | `$call->name` is not the name of a tool of the request | `error(UNKNOWN_TOOL / NO_TOOLS)` | `UnknownTool` |
   | `! $call->isReadable()` | `error(UNREADABLE_ARGUMENTS)` | `UnreadableArguments` |
   | `toolCalls === maxToolCalls` | `error(NOT_RUN_LIMIT)`; the limit is hit | `NotRun` |
   | otherwise | `$executor->execute($call)`; on `\Exception`, `error(TOOL_FAILED)` | `Executor` / `ExecutorFailed` |

   When the limit was hit: end `ToolCallLimit`. Otherwise go to 1.
6. No tool calls: the final answer. Go to 7.3 for its structured result, or end `Answered` when there is no response
   format.

Unknown and unreadable calls do not end the loop: the model reads the error next round (LR-17). The case of a call
the adapter sent back as an empty input (LG-14) is the `UnreadableArguments` row: the model still gets the error.

### 7.2 The request of a round

Built from the caller's request with its withers, so it is validated as any request. The loop never sets, changes or
drops `model`, `maxOutputTokens`, `temperature`, `timeoutSeconds` or `traceId` (G150).

| Value | Round 1 | Later tool rounds |
|---|---|---|
| `messages` | `$messages` | `$messages` |
| `tools` | the caller's | the caller's |
| `toolChoice` | the caller's | `Auto` when the caller's was `Required` or `Tool`; else the caller's (`Auto`, `None`) |
| `responseFormat` | the caller's on the in-request route, else null | the same |

- **Temperature.** The caller's value goes on every round. For a model whose `temperature` capability is `None` the
  gateway refuses it as `not_supported` before sending (contract 5.2); the loop ends `Failed`. The loop adds no
  temperature of its own and never drops one (LR-08).
- **G144.** The loop never puts `ToolChoice::required()` in a request, and puts `ToolChoice::tool()` only where
  `forcedToolCall` is not `None` (7.3). A `Required` the caller gave goes out once, in round 1, unchanged; whether a
  model without a forced call takes it is the gateway's answer (today `rejected` from the provider; after G144 maybe
  `not_supported`), either way the loop ends `Failed`. So this design works with both outcomes of G144.
- **Timeout.** `timeoutSeconds` is per round (LR-36). The loop has no total deadline and no clock; the caller bounds a
  run with the limits.
- **Trace id.** The caller's, given to every round; when null each round gets its own from the gateway.

### 7.3 The final structured answer (G16, G149)

Only when `$request->responseFormat` is not null. Chosen once, at the start, from `$caps`:

**In-request route**, when `toolsWithStructuredOutput` is not `None`, or the request has no tools and
`structuredOutput` is not `None`. The response format goes with every round. The adapter picks native or its own
emulation. Answers with tool calls carry no structured result (G53). The final answer's `structured` is the result:
usable → `Answered`, else `StructuredUnusable`. An over-limit check is such an unusable result (G52), not an exception. When a gateway gives a final answer without a structured result on this route (a host's own gateway may), the loop runs `StructuredAnswerChecker` on its text itself, with the same re-stamping of `rejected` as below (G154).

**After-tools route**, otherwise. Tool rounds go without the response format. When a final answer arrives (7.1 step 6),
or at once as round 1 when the request has no tools, one round of kind `StructuredAnswer` follows. It counts as a round
(step 1 applies first: no round left ends `RoundLimit` with that answer). Its messages:

- after a tool round's final answer: `$messages` + that answer (section 8) + `Message::user(FINAL_ANSWER_PROMPT)`. The
  prompt is needed because one format refuses a transcript that ends with an assistant message (adapters 5.3);
- as round 1: `$messages` unchanged.

How it asks, the first that applies:

| # | Capability | Request of the round | Where the structured text comes from |
|---|---|---|---|
| a | `forcedToolCall` is `Native` | `withResponseFormat(null)`, then `withTools([...$tools, F])`, then `withToolChoice(ToolChoice::tool($format->name))` | the raw arguments of the answer's call named `$format->name` |
| b | `structuredOutput` is not `None` | `withToolChoice(auto)`, then `withTools([])`; the response format stays | `answer->structured`, as the adapter checked it |
| c | `forcedToolCall` is `Emulated` | as row a | as row a |
| d | otherwise | `withResponseFormat(null)`, `withToolChoice(auto)`, `withTools([])`; the text of `StructuredOutputEmulation::instructions($format)` is added: as round 1, a `Message::system` right after the last leading system message, or first when there is none (G24, G51); after tools, as the text of the final user message in place of `FINAL_ANSWER_PROMPT` | the answer's text |

`F` is `new ToolDefinition($format->name, $format->description, $format->schema)`. The wither order above is the order
that keeps every intermediate request valid (the format name may not equal a tool name; a named choice needs its
tool). Row a comes before b because it keeps the caller's tools in the request, so the transcript's tool calls still
have their definitions; whether every format accepts tool messages in a request without tools is **not confirmed** in
`docs/providers/`.

For rows a, c and d the loop checks the text with `Adapter\Shared\StructuredAnswerChecker::check($text, $format,
$answer->finishReason)` (a new instance per run; no state). Row a/c without a call of that name: the answer's text is
checked (it is then "not JSON" or matches by chance). Row b with tool calls in the answer (no structured result,
G53): the result is `new StructuredResult(null, [new StructuredIssue(NotJson, 'not JSON: the model called a tool
instead of giving the structured answer')])`. A `GatewayException` (`rejected`, schema not usable) from the checker
is re-stamped with the answer's `traceId` and `attempts`, and the loop ends `Failed`.

`Refusal` and `ContentFilter` in this round end as in 7.1 step 4. Otherwise: usable → `Answered`, else
`StructuredUnusable`. The answer is appended (section 8): the call named `$format->name` gets the tool message
`STRUCTURED_RECEIVED`; any other call gets `NOT_RUN_FINAL` (with `ToolCallRequested`/`ToolResultReady` events,
source `NotRun`).

## 8. The transcript stays valid (G152)

"Append an answer" means: append `$answer->toMessage()` when the text is not empty or there are tool calls (an empty
`Refusal`, `ContentFilter` or `Length` answer cannot become a message and is left out), then one tool message for
every tool call of it that has none yet. So on every status, `LoopResult::$messages` has a tool message for every
tool call (adapters 12: two providers refuse a partial set), and a `RoundLimit` or `ToolCallLimit` transcript ends
with tool messages, ready for the caller to continue. On `Failed` the transcript is what was complete before the
failed round. The tool message of a call in a refused or withheld answer is `NOT_RUN_ENDED` (G153).

## 9. No state, no secrets

- `ToolLoop` holds only the caller's `Gateway`. Everything of a run lives in local variables of its generator: the
  messages, the counters, the usage, the route. Two runs on one `ToolLoop` share nothing (LR-01).
- The loop keeps no text beyond the answers: streamed deltas are yielded, not collected; the answer of
  `StreamFinished` is used.
- No callable is taken: the executor is an interface (G58 (4)).
- The executor's exception is dropped (2). The loop never reads credentials.
- **From LG-15** (supplier token with a space or non-ASCII bytes reaches the sign-in header; one stream event has no
  size cap): the loop is not affected and does not fix either. It never touches credentials or raw bytes; the
  streamed loop consumes neutral events, so an oversized event costs the same memory with or without the loop. Both
  stay with the adapter base.

## 10. Architecture tests that change

- `tests/Architecture/NoCallerCodeTest.php`, `interfacesOfTheLibrary()`: add `Loop\LoopEvent => 'a marker: the
  events of the tool loop'`. Keep `Loop\ToolExecutor` (the name is unchanged). In "has no interface in src besides
  the listed ones", drop the tolerance for a missing `ToolExecutor`: the list and the found set must now be equal.
- "has nothing that can run a tool before the tool loop exists" stays as it is: only files under `src/Loop/` name
  `ToolExecutor`.
- `ClassShapesTest`: nothing to add; every new class is `final readonly` or an enum.

## 11. Tests (`tests/Unit/Loop/`, all on `Testing\FakeGateway`)

| # | Acceptance item / rule | Test |
|---|---|---|
| 1 | answer without tools | `willAnswerText('hi')`, no tools: `Answered`, `rounds` 1, events `RoundStarted, RoundText, RoundFinished, LoopFinished`, transcript = request + assistant message, executor never called. |
| 2 | two rounds | `willCallTools(call)`, `willAnswerText`: `Answered`, `rounds` 2, `toolCalls` 1; the second recorded request holds the assistant message from `toMessage()` (a scripted opaque part is in it) and the tool message with the executor's text. |
| 3 | parallel calls | one answer with two calls: both executed in order, two tool messages in that order, exactly one further request. |
| 4a | limit reached: rounds | `maxRounds` 1, model calls a tool: `RoundLimit`, no exception, transcript ends with the tool message, one request recorded. |
| 4b | limit reached: tool calls | `maxToolCalls` 1, answer with two calls: first executed, second `NOT_RUN_LIMIT` / `NotRun`, `ToolCallLimit`, no further request, both calls have tool messages. |
| 5 | executor throws | executor throws `RuntimeException` with a marker text: tool message is `TOOL_FAILED`, source `ExecutorFailed`, the loop goes on to `Answered`; the marker is in no event, message or result (`var_export`, `json_encode`, `print_r` of each). An `\Error` passes through. |
| 6 | unknown tool | call named `nope`, and one named `''`: `UNKNOWN_TOOL` with the tool list, source `UnknownTool`, executor not called, loop goes on. |
| 7 | unreadable arguments (LR-17, LG-14) | `ToolCall::unreadable(...)`: `UNREADABLE_ARGUMENTS` with the error, executor not called, loop goes on. |
| 8 | streamed = not streamed | the same script through `run()` and `stream()` (streamed with several `TextDelta`): with `RoundText` removed, the event classes, rounds, kinds, calls and results are equal; per round the joined `RoundText` equals the answer text in both. |
| 9 | refusal, content filter | scripted answers with those finish reasons (one empty): `Refused` / `ContentFiltered`; the empty one adds no message. |
| 10 | failure | `willFail(rate_limited)` in round 2: `Failed`, `error` set, transcript holds round 1 with its tool message; nothing thrown. Streamed: `StreamFailed` gives the same. |
| 11 | structured, in-request | usable answer → `Answered`, `structured` usable; mismatching answer → `StructuredUnusable` with its reasons; an answer with tool calls in between has no structured result (G53). |
| 12 | structured, after tools, row a | capabilities with `toolsWithStructuredOutput` `None`, `forcedToolCall` `Native`: tool rounds without format; extra round of kind `StructuredAnswer` with the forced tool and `FINAL_ANSWER_PROMPT`; result from the call's arguments; transcript has `STRUCTURED_RECEIVED`. |
| 13 | row b, row d | `forcedToolCall` `None`: response format without tools (b); with `structuredOutput` `None` too: instructions and text check (d); no tools at all: row d as round 1 with the system message after the leading ones. |
| 14 | G144 | `forcedToolCall` `None`: no recorded request has mode `Required` or `Tool`. A caller's `Required` is in round 1 only, `Auto` after. |
| 15 | temperature | the loop never changes `temperature`; with capability `None` and a temperature: `Failed`, `not_supported`, no executor call. |
| 16 | usage | two answers with usage → summed; one without → that field null. |
| 17 | no state | two runs on one `ToolLoop` with different scripts give independent results; stopping iteration after `RoundFinished` sends no further request and calls no executor. |
| 18 | values | `LoopLimits` below 1, `LoopResult` rules 1–5, `RoundText` empty, `round` below 1, `ToolResult` invalid UTF-8: each throws. |

## 12. Decisions this design adds

G145 to G154 in `docs/plan/decisions.md`, all `proposed` (G153 and G154 were added while the loop was built). None is `open`. G144 stays open; the loop does not depend on
its outcome (7.2).
