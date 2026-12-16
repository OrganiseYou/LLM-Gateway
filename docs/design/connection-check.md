# The connection check: design

Task LG-23. Written 2026-12-16. Requirement ids (LR-nn) are in `docs/requirements.md`, decision ids (Gn) in
`docs/plan/decisions.md`. Words as in `docs/design/contract.md` (section 9 holds the value classes) and
`docs/design/adapters.md` (2.3 the capability options, 5.6 errors, 6.3 "until checked"). "Throws" means
`Contract\InvalidValue` unless another class is named (contract 7.4).

## 1. Overview

```
Gateway::check(string $model, float $timeoutSeconds, ?string $traceId = null): ConnectionReport
  └─ AbstractAdapter::check()  (final; the logic, G240)
       ├─ Adapter\Shared\Internal\ConnectionProbe   fixed texts, the probe requests, the judging (@internal)
       └─ a probe gateway: new static($preset->withAdapterOptions(<raised>), same config, credentials, transport)
            local to the call, dropped when it returns (G244)
```

- The entry point stays `Gateway::check()`, as LR-05 and contract section 2 fix it. No new public class, no new
  interface, no new namespace. A host's own adapter (G34) gets the check for free: `check()` is final in the base.
- Why not a class that takes a `Preset` + credentials + transport: the check must send through the base's private path
  (`owned()`, sign-in, retries, deadline, observer, credential filtering), which only `AbstractAdapter` can reach.
  Why not in `src/Contract`: the check reads adapter options (2.3), which are preset words, not contract words.
- `FakeGateway::check()` is unchanged: it returns the scripted report (G57 (5)).

| Class | Change | Meets |
|---|---|---|
| `Contract\CheckResult` | new field `?int $httpStatus` (G241) | LR-27, LR-32 |
| `Contract\CheckStatus`, `Contract\ConnectionReport` | none | LR-27 |
| `Adapter\Shared\AbstractAdapter` | `check()` built; two private seams take an `Operation` (section 7) | LR-27, LR-28, LR-30 |
| `Adapter\Shared\Internal\ConnectionProbe` | new, `@internal`, `final readonly`, no state | LR-27, LR-04 |

## 2. `CheckResult` (value, `Contract`)

Constructor: `new CheckResult(CheckStatus $status, ?ErrorReason $reason = null, #[\SensitiveParameter] ?string
$providerCode = null, ?int $httpStatus = null)`. The new parameter is last, so existing calls stay valid.

| Field | Type | Validation |
|---|---|---|
| `status` | `CheckStatus` | |
| `reason` | `?ErrorReason` | as now: throws when not null while `status` is not `No` |
| `providerCode` | `?string` | as now: `Rules::plainProviderCode()`; throws when not null while `status` is not `No` |
| `httpStatus` | `?int` | throws when not null while `status` is not `No`; throws outside 100 to 599 |

- `No` with `reason` null means: the provider answered, but not as the check asked (section 5). `No` with a reason is a
  failure, copied from the `GatewayException`: reason, provider code, HTTP status. Nothing else of the exception is
  copied: no detail, no attempts, no wait (G246).
- No field can hold provider text: an enum, an enum, a code already cleaned and filtered for credentials by the base
  (G44 (5)), an integer.
- `contract.md` section 9 gains the row for `httpStatus`; LG-23 writes it.

`ConnectionReport` is unchanged: five `CheckResult`, `traceId`, `allPassed()`.

## 3. `ConnectionProbe` (`Adapter\Shared\Internal`, `@internal`)

`final readonly class ConnectionProbe`, no constructor arguments, no state. Holds every fixed text of the check and
builds and judges the probe requests. No provider name, no wire word (G58 (1)).

### 3.1 Constants (the only text the check sends, LR-27, G247)

| Constant | Value |
|---|---|
| `TEXT_PROMPT` | `Reply with the single word ok.` |
| `TOOL_NAME` | `echo_word` |
| `TOOL_DESCRIPTION` | `Gives back the word it is called with.` |
| `TOOL_SCHEMA` | `{"type":"object","properties":{"word":{"type":"string"}},"required":["word"],"additionalProperties":false}` |
| `TOOL_PROMPT` | `Call the tool echo_word with the word ok.` |
| `FORMAT_NAME` | `check_answer` |
| `FORMAT_SCHEMA` | `{"type":"object","properties":{"status":{"type":"string"}},"required":["status"],"additionalProperties":false}` |
| `FORMAT_PROMPT` | `Answer with a JSON object whose member status is the word ok.` |
| `MAX_OUTPUT_TOKENS` | `1024` (int) |

Why these shapes: both schemas have root `object` (G23), one required string property, a closed object, no
constraint keyword, no `description`, depth 1. That fits every native subset of adapters 5.9 (A1 strict standard and
narrow, A2, A3, A4), so no adapter falls back to the emulation for it (5.9 rule 4) and the structured probe really
takes the native route. `echo_word` and `check_answer` fit every tool-name rule recorded (letters, digits, underscore).

### 3.2 Methods

```php
public function textRequest(string $model, float $timeoutSeconds, string $traceId): Request;
public function toolRequest(string $model, float $timeoutSeconds, string $traceId, bool $forced): Request;
public function structuredRequest(string $model, float $timeoutSeconds, string $traceId): Request;
public function judgeTool(Answer $answer): CheckResult;
public function judgeStructured(Answer $answer): CheckResult;
/** @param iterable<StreamEvent> $events read to its end */
public function judgeStream(iterable $events): CheckResult;
public function failed(GatewayException $error): CheckResult;
/** @param list<ModelInfo> $models */
public function isListed(array $models, string $model): bool;
```

Every request: one user message (no system message), `maxOutputTokens` = `MAX_OUTPUT_TOKENS`, no temperature,
`timeoutSeconds` as given, `traceId` the check's.

| Method | Messages | Tools | Tool choice | Response format |
|---|---|---|---|---|
| `textRequest` | `TEXT_PROMPT` | none | auto | none |
| `toolRequest` | `TOOL_PROMPT` | one: `TOOL_NAME`, `TOOL_DESCRIPTION`, `TOOL_SCHEMA` | `ToolChoice::tool(TOOL_NAME)` when `$forced`, else `ToolChoice::auto()`; never `required()` (G245, G144) | none |
| `structuredRequest` | `FORMAT_PROMPT` | none | auto | `FORMAT_SCHEMA`, name `FORMAT_NAME`, description `''` |

The stream probe sends `textRequest` through the stream path.

`failed()` gives `No` with the exception's `reason`, `providerCode` and `httpStatus`. `isListed()`: true when a
`ModelInfo` has `id === $model` or `$model` among its `aliases` (exact, case-sensitive).

## 4. The order of the probes and the stop rules

`check()` first runs `assertModel`, `assertTimeout`, `assertTraceId` (throws `InvalidValue`), makes the trace id
(contract 8.5) and reads `capabilities($model)` of the gateway as built ("built" below). A `GatewayException` there
(`not_configured` from a preset option) is thrown, nothing is sent (G249). Then:

| Step | Request | When sent |
|---|---|---|
| 1 | model list (`modelsRequest()`) | `built->modelListing` is `Native` |
| 2 | `textRequest`, completion | step 1 was not sent, the model is not in the list, or the list failed for another reason than a refused sign-in or an unreachable server (below) |
| 3 | `toolRequest`, completion, on the probe gateway | sign-in and model exist are `Yes`, and the probe gateway reports `toolCalling` `Native` |
| 4 | `structuredRequest`, completion, on the probe gateway | same, `structuredOutput` `Native` |
| 5 | `textRequest`, stream, on the probe gateway | same, `streaming` `Native` |

At most five requests (plus retries), at least one. Steps 3 to 5 are independent: a `No` of one does not stop the next.

**Sign-in** is decided by the model list when it gives a list, refuses the credentials or cannot reach the server,
and otherwise by step 2 (G242, G243 as revised):

| Request ends with | `signIn` | `modelExists` | the other three |
|---|---|---|---|
| step 1: a model list | `Yes` | `Yes` when `isListed()`; else step 2 decides | probed |
| step 1: `credentials_rejected` (401, 403, or a failed token supplier with 0 attempts) | `No`, `failed()` | `NotRun` | `NotRun` |
| step 1: no response after an attempt (`httpStatus` null: a timeout, a connection that failed, a transport that refused the request) | `No`, `failed()` | `NotRun` | `NotRun` |
| step 1: any other failure (a 404 of a server without a list, another 4xx, a 5xx or 429 after its retries, an unreadable list, `not_supported` with 0 attempts) | — | — | step 2 decides sign-in, as if step 1 had not been sent |
| step 2, deciding sign-in: an answer | `Yes` | `Yes` | probed |
| step 2, deciding sign-in: a `GatewayException` of any reason, after an attempt or before one | `No`, `failed()` | `NotRun` | `NotRun` |
| step 2, deciding sign-in: `rejected` or `not_supported` with 0 attempts (the adapter refused the model before sending, G113; G251) | `NotRun` | `No`, `failed()` | `NotRun` |

So a 401 or a 403 at the list, a timeout or a refused connection at the list, and any failure of the plain question
that decides sign-in (a 400 for a wrong key, adapters 5.6, a 429, …) give sign-in `No` with their reason and status;
nothing else is sent (the acceptance of LG-23). A server that speaks the format but has no model list (a 404 there)
is still checked by the plain question.

**Model exists** when step 2 runs after a successful list: an answer gives `Yes` (any answer: also one cut off, refused
or withheld; it came from that model); a `GatewayException` gives `No`, `failed()`, and the other three are `NotRun`,
nothing more is sent (G242).

## 5. Judging steps 3 to 5

A probe whose capability is not `Native` on the probe gateway is `NotSupported`, no request (G244). A
`GatewayException` from the call is `failed()`. Otherwise:

| Probe | `Yes` when | `No` without reason when |
|---|---|---|
| tool call | the answer holds at least one `ToolCall` whose `name === TOOL_NAME` and `isReadable()` | the answer holds no such call: text only, another name, unreadable arguments, cut off |
| structured answer | `$answer->structured !== null && $answer->structured->isUsable()` | the structured result is null or not usable (not JSON, schema mismatch, cut off) |
| stream | the events end with `StreamFinished` and at least one `TextDelta` came before it | `StreamFinished` without a text event before it |

A stream that ends with `StreamFailed` is `failed($event->error)`. The stream is read to its last event; nothing of
its text is kept. The arguments of the tool call are not checked against `TOOL_SCHEMA`: the question is "does a tool
call come back" (LR-27), not "does the model fill it well".

## 6. "Probe the native route whatever the preset reports" (G244)

- `raised` = for each of `tool_calling`, `structured_output`, `streaming` whose capability on `built` is not `Native`:
  that option set to `'native'`. Nothing else is raised: not `forced_tool_call` (G90 would make A1 `not_configured`,
  and G141 records a documented refusal), not `parallel_tool_calls`, `tools_with_structured_output` or
  `model_listing` (G77: a list elsewhere is never requested).
- `raised` empty: the probe gateway is `$this`. Otherwise it is `new static($this->preset->withAdapterOptions($raised),
  $this->config, $this->credentials, $this->transport)`: the same class, base URL, settings, credentials, clock,
  observer and retry policy. It is a local variable of `check()` and is dropped when `check()` returns. The preset
  the host gave is not changed (`withAdapterOptions()` returns a copy) and nothing is kept (LR-01).
- When `capabilities($model)` of the probe gateway throws, the probe gateway is `$this` (a host adapter of G34 that
  refuses the option names).
- A model override still wins over `withAdapterOptions()` (G87 (3)). So an override `tool_calling: none` leaves the
  probe gateway at `None`, and the tool probe is `NotSupported`; the same for a host adapter that ignores the options.
  This replaces the contract 9 rule "a capability that is `None` gives `NotSupported` without a request": it is read
  on the probe gateway, not on `built`.
- The tool probe is forced (`$forced = true`) when `built->forcedToolCall` is `Native` or `Emulated`. With `None` it
  goes with tool choice auto, so `required` is never sent where a forced call is refused (G144, open, works either
  way).
- A `Yes` means: this route, natively, works for this model with these credentials now. Sending steps 3 to 5 on the
  probe gateway sends exactly what a gateway built from the raised preset would send, so the host's next gateway
  repeats a tested request.

## 7. Sending, time, retries, events

- Every request goes through the base's own path: `owned()` (setting headers added and checked, LG-31 note), `signed()`
  (sign-in, time left), `exchange()` or the stream loop (retries, deadline, credential filters, observer). The check
  calls the private methods of the probe gateway; they are declared in `AbstractAdapter`, so that is allowed for
  another instance of the class.
- Two private seams take the operation instead of fixing it: the stream generator (`events(Request, Operation)`) and
  the list (`modelList(float $timeoutSeconds, string $traceId, Operation)`), which `models()` now calls with
  `Operation::Models`. `completion()` already takes it. Every attempt of the check is reported with
  `Operation::Check`, with the check's trace id (G248). Public `stream()` and `models()` behave as before.
- Time: every request has its own deadline of `$timeoutSeconds` (the `Gateway::check()` docblock); the whole check can
  take up to five times that plus the waits inside each deadline.
- Retries: the `RetryPolicy` of the `GatewayConfig`, per request, as contract 8.2 says for "each request of check". No
  policy of the check's own. A stream is not retried after its first event (LR-35).
- What `check()` throws: `InvalidValue` for its arguments; `GatewayException` only from the capabilities of the
  gateway as built, before any request: the `not_configured` of section 4 (G249), or whatever the
  `modelCapabilities()` of a host adapter raises there; `WrongUse` and `ForeignFault` as every operation (a fault in code); an exception of a
  host transport that is no `TransportException` passes, as G45 says. Never a `GatewayException` for a provider or
  transport failure.

## 8. What the host does with the report

The library keeps no result and gives no helper that writes options (G250). The host decides, per model or for the
preset, and builds its next gateway from `$preset->withAdapterOptions([...])` (adapters 5.5, 6.3), or from its own
`ModelOverride` when the answer holds for one model only.

| Check | `Yes` | `No` | `NotSupported` |
|---|---|---|---|
| `toolCall` | `tool_calling` → `native` | keep; `none` only if the host knows more | nothing to raise |
| `structuredAnswer` | `structured_output` → `native` | keep `emulated` | nothing to raise |
| `stream` | `streaming` → `native` | keep `emulated` | nothing to raise |
| `signIn`, `modelExists` | nothing | show the reason, status and code to the person who entered the settings | — |

A raised option that a model override of the preset contradicts has no effect for that model (G87 (3)).

## 9. Tests (LG-23)

All on `Testing\FakeTransport` with the A1 adapter (`tests/Support/ChatCompletions.php`) unless named, in
`tests/Unit/Adapter/Shared/ConnectionCheckTest.php`. Responses are synthetic files under
`tests/fixtures/connection-check/` (an answer, a tool call named `echo_word`, a structured answer, a stream, a model
list with and without the model), written from the documented A1 shapes. `tests/Architecture/NoConnectionTest.php`
lists the new support file if one reads fixtures.

| # | Test | Acceptance / rule |
|---|---|---|
| 1 | List holds the model: four requests (list, tool, structured, stream) in that order; all five `Yes`; `allPassed()` | each answer "yes" |
| 2 | List without the model, text probe answers: five requests; `modelExists` `Yes` | model exists |
| 3 | `model_listing: none`: first request is the text probe; it decides sign-in and model exists | sign-in, model exists |
| 4 | 401 at the first request: `signIn` `No`, `credentials_rejected`, status 401, code; the other four `NotRun`; `FakeTransport::requests()` has one entry and nothing else is asked | sign-in fails, no further request |
| 5 | 400 at the plain question that decides sign-in (`model_listing: none`): `signIn` `No`, `rejected`, status 400; four `NotRun`; one request. A 404, 400, 500 or unreadable answer at the list: the plain question is asked and decides (`Yes`/`Yes`, or `No` with a 401 there, two requests) | note from LG-11, G243 |
| 6 | Transport `TimedOut` / `ConnectionFailed` at the first request: `signIn` `No`, status null, four `NotRun` | stop rule |
| 7 | Token supplier fails: `signIn` `No`, `credentials_rejected`; zero requests sent | stop rule |
| 8 | Text probe 404 after a list without the model: `modelExists` `No` with status and code; three `NotRun`; two requests | G242 |
| 9 | Generate-content adapter, `model_listing` none, a model with `/`: `signIn` `NotRun`, `modelExists` `No` `rejected`; zero requests | G251 |
| 10 | Tool probe answers with text only: `toolCall` `No`, reason, code and status null; structured and stream still sent | G245, G246, independence |
| 11 | Tool probe 400: `toolCall` `No` `rejected` with status and code; next probes still sent | each answer "no" |
| 12 | `forced_tool_call` native: the tool request names the tool; on a preset whose forced call is none: tool choice auto, no `required` in the body | G144, G245 |
| 13 | Override `tool_calling: none` for the model: `toolCall` `NotSupported`, no tool request sent | "not supported" |
| 14 | Preset `structured_output: emulated`: the structured request carries the native response format; a usable answer gives `Yes`; an answer that fails the schema gives `No` without reason | G244, G246 |
| 15 | Preset `streaming: emulated`: a stream request (`stream: true`) is sent; `Yes`. A stream that ends in a failed event: `No` with its reason and status | G244 |
| 16 | After a check the preset's `adapterOptions` are unchanged; two checks in a row send byte-identical requests (trace id given) | LR-01, G244 |
| 17 | A preset field with a header, filled in: every request of the check carries the header | LG-31 note (`owned()`) |
| 18 | Every request body holds only the constants of `ConnectionProbe` and the model; no other text | LR-27 fixed text |
| 19 | Observer: every attempt reported with `Operation::Check` and the report's trace id; a given trace id is kept | LR-30, G248 |
| 20 | Retry: a 503 then success on the tool probe, with a policy of one retry: `Yes`, two attempts | G248 |
| 21 | `Testing\OutputForms` over the report and every observer report: no test key, also when the provider repeats it as its code | LR-26 |
| 22 | A preset option outside its list: `check()` throws `not_configured`, zero requests | G249 |
| 23 | Unit, `tests/Unit/Contract/CheckResultTest.php`: `httpStatus` refused with `Yes`, `NotSupported`, `NotRun` and outside 100 to 599; accepted with `No` | G241 |
| 24 | Unit, `ConnectionProbe`: `isListed()` by id and by alias, exact case; each judge on its table rows | sections 3, 5 |
| 25 | One gateway checked twice: equal reports, byte-identical requests, `capabilities()` unchanged | LR-01 |
| 26 | A host adapter whose capabilities refuse a raised option: the probes run on the gateway as built, the report is given | section 6, G252 |
| 27 | `tests/Unit/Adapter/Shared/ConnectionCheckAdaptersTest.php`: a whole check on every shipped adapter with its own fixtures (both Messages versions, generate-content, Chat v2, the three Responses option sets with `store: false` on every probe), all five `Yes` | LR-27 |

## 10. Requirement → where it is met

| Id | Where |
|---|---|
| LR-01 | probe gateway is local to the call; the preset is copied, never changed; no result kept (6) |
| LR-04 | `ConnectionProbe` texts are neutral; `ConnectionReport` holds no preset id (G28) |
| LR-05, LR-27 | `Gateway::check()`; five answers with status, reason, code, HTTP status; fixed text only (3.1) |
| LR-26 | `CheckResult` holds no text; codes filtered by the base; test 21 |
| LR-28, LR-29 | every request through `owned()`, `signed()`, the transport (7) |
| LR-30 | attempts reported as `Operation::Check` (7) |
| LR-32 | `failed()` copies the reason, code and status (2) |
| LR-34, LR-36 | the config's retry policy; a deadline per request (7) |
