# The adapter map

Task LG-11. Date: 2026-11-27. This document says which API formats the fifteen providers of decision G3 speak, which
adapter serves which preset, what each preset holds, what each adapter can do, and what the contract of slice S1 must
still gain before the adapters can be built.

**Sources.** Every fact about a provider comes from its file under `docs/providers/`, read on 2026-11-27. A reference
such as (`kimi.md`, "Reasoning content") names the file and its section. Nothing here is from memory. Where a provider
file says "not confirmed", this map says **not confirmed** and means: to be established by the connection check
(LR-27) or the hand-run live check (LR-43). The contract described here is the contract as built in `src/`, not
`docs/design/contract.md`, which predates decisions G33 to G62.

**Update 2026-12-16 (LG-34, design step).** Section 3 is rewritten (G59 is decided), section 4.4 is new (A5, the
Responses format), and 1.2, 5.1, 5.2, 5.7, 5.9, 6, 9, 11, 12 and 13 gain what A5 changes. The facts for A5 come from
the sections "The Responses format" of `openai.md`, `azure-openai.md` and `grok.md`, read on 2026-12-16. Decisions
G170 to G183.

**Words.** "Preset entry" is one `Preset` value in the catalogue. "Option" is one entry of `Preset::$adapterOptions`.
"Until checked" marks a capability that no provider file confirms: the preset reports the value that cannot fail, and
a host raises it after the connection check (section 6.3).

## Contents

1. The formats and the adapters
2. The chat-completions format: dialect differences and options
3. The Responses format (decision G59, decided (a))
4. The other four adapters
5. Changes the contract needs
6. Capabilities per adapter and per preset
7. Providers without a hosted text chat API
8. The preset catalogue
9. The preset entries
10. Model lists
11. Data location and the option not to store
12. Requirement → where the map meets it
13. What a provider file says that this map does not place

---

## 1. The formats and the adapters

### 1.1 Formats found

| Format | Who speaks it as its main documented chat API | Source |
|---|---|---|
| Chat completions | OpenAI (its origin), Azure OpenAI, Grok, Kimi, STACKIT, Aleph Alpha, LightOn, LM Studio; the customer's server for Silo AI, Pleias and Kyutai; Mistral's native format is close to it | `overview.md` 3.1 |
| Messages | Claude | `anthropic.md`, "Reaching it" |
| Generate-content | Gemini, on both ways in | `gemini.md`, "Reaching it" |
| Chat v2 | Cohere | `cohere.md`, "Reaching it" |
| Responses | recommended or required at OpenAI, Azure OpenAI and Grok for their newest models | `overview.md` 3.1; decision G59 |

Formats that exist and are not built, with the reason:

| Not built | Why | Source |
|---|---|---|
| The OpenAI-compatible layers of Claude, the Gemini API, Google Cloud, Cohere and Mistral | Each provider calls its own format the fuller one; the layers are "not production-ready", beta, a preview, or without a stated status | `overview.md` 3.1 |
| The Interactions API of Gemini | Server-side state on by default (LR-01) | `gemini.md`, introduction |
| Threads and ask (LightOn), `/api/v1/chat` (LM Studio), the older endpoints and the stateful Responses API (Aleph Alpha) | Server-side state or server-run tools (LR-01, LR-14) | `lighton.md`, "Not to confuse with chat completions"; `lm-studio.md`, "Reaching it"; `aleph-alpha.md`, "Reaching it" |
| The Anthropic-compatible endpoints of Kimi, LM Studio and AMD's containers | A second way in to a server that already speaks chat completions | `overview.md` 3.1 |
| The older `functions` form of tool calling | Deprecated at its origin; the only documented user is LightOn (section 2.3) | `openai.md`, "What a request can do"; `lighton.md`, same section |
| The dated address form of Azure OpenAI | The v1 form needs no `api-version`; see 1.3 | `azure-openai.md`, "Reaching it" |

### 1.2 The adapters

One adapter per format (LR-20). Four are built by LG-12 to LG-16. The fifth, for the Responses format, is built by
LG-34: decision G59 is decided as option (a), 2026-11-27.

| # | Class | Folder | Format | Preset entries |
|---|---|---|---|---|
| A1 | `ChatCompletionsAdapter` | `src/Adapter/OpenAiCompatible` | chat completions | `kimi`, `kimi-cn`, `stackit`, `aleph-alpha`, `lighton`, `lm-studio`, `mistral`, `mistral-eu`, `silo-ai`, `pleias`, `openai-compatible` (`kyutai` is dropped, G62) |
| A2 | `MessagesAdapter` | `src/Adapter/Anthropic` | Messages | `claude` |
| A3 | `GenerateContentAdapter` | `src/Adapter/Gemini` | generate-content | `gemini`, `vertex-ai`, `vertex-ai-eu` |
| A4 | `ChatV2Adapter` | `src/Adapter/Cohere` | Chat v2 | `cohere` |
| A5 | `ResponsesAdapter` (LG-34) | `src/Adapter/OpenAiResponses` | Responses | `openai`, `openai-eu`, `azure-openai`, `grok` (section 4.4) |

A host can still reach OpenAI, Azure OpenAI or Grok on A1 with a preset of its own or with `openai-compatible`
(G34); the rows of those three providers in 2.4 stay for that case.

Every adapter extends `Adapter\Shared\AbstractAdapter`, is `final readonly`, and passes `Testing\ContractTestCase`.

### 1.3 Decisions on the formats

| Question | Decision | Why, with the evidence |
|---|---|---|
| Mistral: own adapter or options on A1 | **Options on A1** (decision G64). No `src/Adapter/Mistral`. | The differences (`mistral.md`, "Differences from the plain OpenAI chat-completions format") are of three kinds. Data: `max_tokens`, `tool_choice` `any`, `name` on a tool message, no `store`. Tolerant reading that other servers of this format need too: content as a string or a list, arguments as a string or a map, a flat error body. One carrier for reasoning that must go back (section 5.1), which Kimi needs in another form. None needs a second class. Its own OpenAI-compatible endpoint is a public preview with two documented addresses and is not used. |
| LightOn | A1 at `/api/v3`. Tool calling reported **none until checked**; the older `functions` form is not built. Structured output by the emulation of LG-08; `guided_json` is not sent. Model list by path and id field (section 10). | The reference lists only `functions` and `function_call`; `tools` is not confirmed. `guided_json` is in a guide only, on the deprecated v2 path (`lighton.md`, "What a request can do"). |
| Azure OpenAI: v1 or dated form | **v1 only** (decision G65): `https://{resource}.openai.azure.com/openai/v1`, the `model` of the request is the deployment name, no `api-version` is sent. No Azure variant class: it is a preset on A1. | "`api-version` is no longer a required parameter with the v1 GA API." The dated reference could not be read and its retirement date is not confirmed (`azure-openai.md`, "Reaching it", "Not confirmed"). |
| Azure OpenAI: key header or identity token | Both, and the key as bearer: `HeaderKey` in `api-key`, `BearerKey`, `BearerToken` from the caller's supplier. | "Any one of the three methods is accepted." Two token scopes are documented and which one a resource accepts is not confirmed; the supplier is the caller's, so the preset's description names both (`azure-openai.md`, "Signing in"). |
| Cohere | Its own adapter A4 on Chat v2. | The Compatibility API has no stated status, lists `parallel_tool_calls` as unsupported and does not mention `tool_choice` (`cohere.md`, "The Compatibility API"). |
| Gemini: both ways in | One adapter A3, three entries: a key (`gemini`), a Google Cloud region (`vertex-ai`), the EU multi-region (`vertex-ai-eu`). The path after the base URL is the same: `/models/{model}:generateContent`. | "the same `generateContent`" on both; the addresses and the sign-in differ (`gemini.md`, "Reaching it", "Signing in"). |
| Claude | Its own adapter A2 on the Messages format, API version `2026-10-21`. | (`anthropic.md`, "Reaching it") |

---

## 2. The chat-completions format: dialect differences and options

Adapter A1. The rule: a difference that is **data** becomes an option with a neutral name and a fixed list of values.
A difference that is a **shape** is read tolerantly by the one adapter, for every preset, without an option. Nothing
is decided by the id of a preset.

### 2.1 What A1 always does (no option)

| Rule | Why | Source |
|---|---|---|
| Sends only: `model`, `messages`, `tools`, `tool_choice`, `parallel_tool_calls` (0.2, the next row), `response_format`, the maximum-tokens field, `temperature`, `stream`, `stream_options`, `store`. Nothing else, ever. | Provider-only fields must not be sent: `search_parameters`, `partial`, `ttl`, `guided_json`, `steering_concepts`, `safe_prompt` and others | `grok.md`, "Server-side tools…"; `kimi.md`, "Provider-only fields…"; `lm-studio.md`, "Limits and shapes"; `aleph-alpha.md`, "Steering and guardrail fields…" |
| Leaves `tools` and `tool_choice` out when the request has no tools. Sends `tool_choice` only when it is not "auto". | An empty or `null` `tools` makes some models invent a call | `stackit.md`, "What a request can do" |
| Never sends `n`, `stop`, penalties, `seed`, `reasoning_effort`. Sends `parallel_tool_calls` only when the request gives `Request::$parallelToolCalls`, has tools, and the model's `singleToolCall` is native while its `parallelToolCalls` is not none (the option `single_tool_call: native`, 2.3; LG-35, G350); then as the boolean the request gives, after `tool_choice`. | The neutral request has none of the others; one server rejects `parallel_tool_calls` in any value and another documents no such field, so it is sent only where a preset says the server takes it | `aleph-alpha.md`, "The OpenAI format…"; `grok.md`, "Limits and shapes"; `kimi.md`, "Temperature and the other sampling fields" |
| Sets no header with an underscore in its name. | Such headers are dropped | `stackit.md`, "Reaching it" |
| Reads answer `content` as a string, `null`, or a list of entries; the text is the joined `text` entries. | | `mistral.md`, "Limits and shapes" |
| Reads tool-call `arguments` as a string holding JSON or as a map; a string that is not a JSON object is an unreadable call (LR-17), not an error. Checks nothing else: an integer that arrives as a string stays as it came. | | `mistral.md`, same; `openai.md`, "Limits and shapes"; `stackit.md`, same |
| Recognises a tool call by its presence. An answer that holds tool calls ends as "tool calls" unless it was cut off. | The finish reason does not always say so | `grok.md`, `aleph-alpha.md`, "Finish reasons…" |
| In a stream: joins argument pieces per `index`; also takes a call that arrives whole in one chunk; skips a chunk with empty `choices` unless it holds usage; ignores unknown fields (`obfuscation`, filter results, `stats`). Ends at `data: [DONE]` or at the end of the body (G46), unless `stream_end: done_line` (2.2, G280). | | `openai.md`, `azure-openai.md`, `grok.md`, `kimi.md`, `lm-studio.md`, stream sections |
| Reads usage wherever it arrives (top level of a chunk, or inside a choice); the last value seen wins; nothing is added up. | Two places on one page; a rising count per chunk on another | `kimi.md`, "Streaming"; `grok.md`, "What a request can do" |
| Reads `reasoning_content` and `reasoning` on a message or a delta and keeps them out of the text. | | `azure-openai.md`, `grok.md`, `kimi.md`, `lm-studio.md` |
| A non-null `message.refusal` ends the answer as "refusal" (section 5.2). | | `openai.md`, `azure-openai.md`, `grok.md` |
| Reads the provider code from, in this order: `error.code` when it is a word, `error.type`, a top-level `error` that is a string, a top-level `type`, a top-level `code`. A body that is not JSON gives no code. | Four body shapes and several servers with none | `openai.md`, `mistral.md`, `lighton.md`, `kimi.md`, error sections |
| Reads `retry-after-ms` (milliseconds) when `Retry-After` is absent. | | `azure-openai.md`, "Limits and shapes" |
| Refuses a tool name outside `^[A-Za-z0-9_-]{1,64}$` as `rejected` before sending. | The rule three files state; the widest rule that every documented server accepts | `openai.md`, `azure-openai.md`, `aleph-alpha.md` |

### 2.2 Dialect options of A1

These names are final: the README documents them as written here. An option that is left out has its default. A value
outside the list is `not_configured`, raised when the gateway is asked for capabilities or a call.

| Option | Values (default first) | What it changes | Why it exists |
|---|---|---|---|
| `max_tokens_field` | `max_completion_tokens`, `max_tokens` | the name of the maximum-tokens field | `overview.md` 3.3 |
| `system_role` | `system`, `developer` | the role a system message is sent with | `openai.md`: `developer` replaces `system` for newer models; whether they still take `system` is not confirmed |
| `system_messages` | `separate`, `joined` | one message per system message, or one message with the texts joined by a blank line | `aleph-alpha.md`: only one system message, first |
| `assistant_content_without_text` | `null`, `empty_string` | the `content` of an assistant message that holds only tool calls | `kimi.md`, `aleph-alpha.md`: `content` is required there |
| `required_word` | `required`, `any` | the `tool_choice` word for "must call some tool" | `mistral.md`: the guide documents `any` |
| `named_tool_choice` | `object`, `required_single`, `unsupported` | how one named tool is forced: the named-function object; or `required` with only that tool in `tools`; or not at all | `kimi.md`: the object form returns 400 with thinking on; `lm-studio.md`: not documented |
| `tool_strict` | `omit`, `false`, `true` (0.2, LG-36) | whether `strict` is written on every tool: not at all; `false`; or `true`, with the caller's schema as it is (G351) | `kimi.md`: `strict` defaults to `true` there and the schema dialect is unpublished; `mistral.md`: `strict` on a function, default `false`, no published subset |
| `tool_result_name` | `false`, `true` (boolean) | whether a tool message also carries `name` | `mistral.md`: every guide example sends both |
| `json_schema_strict` | `omit`, `false`, `when_fits`, `true` (0.2, LG-36) | the `strict` flag of `response_format`: not sent; always `false`; `true` only when the caller's schema already fits the subset of `strict_subset` (section 5.9); or always `true`, with the caller's schema as it is (G351) | `openai.md`, `azure-openai.md`, `kimi.md`; `mistral.md`: `strict` in `json_schema`, default `false`, no published subset |
| `strict_subset` | `standard`, `narrow` | which documented subset `when_fits` tests | `azure-openai.md`: a narrower subset than `openai.md` records |
| `json_schema_key` | `schema`, `schema_definition` | the key that holds the schema inside `json_schema` | `mistral.md`: guide against reference; not confirmed |
| `stream_usage` | `on_request`, `unasked` | whether `stream_options: {"include_usage": true}` is sent with a stream | `overview.md` 3.9: three servers do not document the field |
| `store_field` | `omit`, `false` | whether `store: false` is sent (LR-31) | `openai.md`, "Data" |
| `reasoning_carrier` | `none`, `message_field`, `content_entries` | whether reasoning that came with an assistant answer goes back with it, and where it sits (section 5.1) | `kimi.md`, "Reasoning content"; `mistral.md`, "Limits and shapes" |
| `inline_reasoning` | `keep`, `strip` | whether one leading `<think>…</think>` block is cut from the answer text; `strip` also cuts a block the chat template opened in the prompt, up to the first `</think>`, when the answer carries no reasoning in a field of its own (G220) | `pleias.md`, "What makes these models unlike a general chat model" |
| `finish_content_filter` | `withheld`, `unknown` | whether the finish reason `content_filter` means withheld output or "not understood" | `aleph-alpha.md`, "Finish reasons…" |
| `stream_end` | `end_of_body`, `done_line` | whether a stream that held chunks and ends without `data: [DONE]` is still an answer, or fails as `unavailable` with nothing more given (no tool call completed, no usage), retried as a lost connection only while nothing was passed on (contract 7.3); the finish word `error` stays `provider_error`, and a body that held no chunk of the format (`choices`, `usage` or `model`) stays `provider_error` | `kimi.md`, "Streaming": "A stream without `[DONE]` is incomplete even when a finish reason was already seen." (G280) |
| `models_path` | `/models`, or another path under the base URL | where the model list is | section 10 |
| `model_id_field` | `id`, or another field name | the field of a model entry that is put in a request's `model` | section 10 |

### 2.3 Capability options (every adapter)

Every adapter reads the same capability options. They take the words of `Contract\Support`, so the name in the README
(`'structured_output' => 'emulated'`) stays valid.

| Option | Values | Meaning for A1 |
|---|---|---|
| `tool_calling` | `native`, `none` | |
| `forced_tool_call` | `native`, `emulated`, `none` | must agree with `named_tool_choice`: `object` → native, `required_single` → emulated, `unsupported` → none; a preset sets `named_tool_choice` and the capability follows |
| `parallel_tool_calls` | `native`, `none` | nothing is sent; it is what the caller is told |
| `single_tool_call` (0.2, LG-35) | `native`, `none` | native: the server takes `parallel_tool_calls`, and the field is sent when a request gives `Request::$parallelToolCalls`; none: it is never sent, and a request that asks for one call at most is refused (contract 5.2). Default **none**: one server rejects the field (`aleph-alpha.md`), one documents none (`kimi.md`), others are not confirmed. Where `parallel_tool_calls` is none it reads native and nothing is sent (G350) |
| `structured_output` | `native`, `emulated`, `none` | native: `response_format` with `json_schema`; emulated: `StructuredOutputEmulation` |
| `tools_with_structured_output` | `native`, `emulated`, `none` | emulated: the tools are sent and the schema goes into the system text |
| `streaming` | `native`, `emulated` | emulated: one request without `stream`, the answer as the events of a stream |
| `model_listing` | `native`, `none` | |
| `temperature` | `accepted`, `not_accepted` | section 5.3 |
| `context_length` | an integer | only where a preset can state one for every model; no shipped preset does |

The defaults of A1, for a preset that sets nothing: every capability native, except `tools_with_structured_output`,
which is **emulated**, and `single_tool_call`, which is **none** (0.2). No provider file confirms tools and
`response_format` in one chat-completions request (`overview.md` 3.6), and the emulated route works wherever tools
work.

`single_tool_call` is read by every adapter (LG-35). Each format has its own default and list: A1 none (native or
none); A2 native (native or none); A3 and A4 none, and `native` is `not_configured` there, because neither format has a
switch to send (`gemini.md`, `cohere.md`: none documented); A5 native (native or none). On every adapter tool calling
none makes it none, and `parallel_tool_calls` none makes it native, whatever the option says: an answer that holds
one call at most needs no switch.

### 2.4 Every dialect difference, placed

The rows of OpenAI, Azure OpenAI and Grok describe those providers on chat completions; their shipped entries use A5
(4.4), and the rows hold for a host that reaches them on A1 (1.2).

| Provider | Difference (`overview.md` 3.1 and the provider file) | Placed as |
|---|---|---|
| OpenAI | `max_completion_tokens` | `max_tokens_field` |
| | role `developer` | `system_role` |
| | `message.refusal` | 2.1 |
| | newer models reject an explicit `n` | 2.1: never sent |
| | tool calling per model | section 3; `Preset::$modelOverrides` (5.4) |
| Azure OpenAI | `model` is the deployment name | nothing: the model is free text (G18) |
| | content-filter fields; 400 with code `content_filter` | 2.1 (ignored fields); the status gives `rejected` with the code |
| | a narrower schema subset | `strict_subset: narrow` |
| | `reasoning_content` | 2.1 |
| | `api-key` header or Entra token | credential kinds of the preset |
| | the dated form with `api-version` | not built (1.3) |
| Grok | `max_completion_tokens` counts visible output only | preset note (5.3) |
| | `stop` and penalties return 400 | 2.1: never sent |
| | finish reasons `stop`, `length`, `end_turn` | 2.1 and 5.2 |
| | tool-call JSON, `response_format` shape and error body not documented | built to the plain shape, **not confirmed**; `structured_output: emulated` until checked |
| | `search_parameters` | 2.1: never sent |
| Kimi | sampling fields must not be sent | `temperature: not_accepted` |
| | `max_completion_tokens` includes reasoning | preset note (5.3) |
| | `reasoning_content` must come back | `reasoning_carrier: message_field` |
| | no `parallel_tool_calls` | 2.1: never sent |
| | own schema dialect | `json_schema_strict: false`, `tool_strict: false` |
| | a content refusal is a 400 | the status gives `rejected` with the code |
| | two hosts | two preset entries (section 9) |
| | a stream without `data: [DONE]` is incomplete | `stream_end: done_line` (G280) |
| STACKIT | only `max_completion_tokens` shown | `max_tokens_field` |
| | empty or `null` `tools` | 2.1 |
| | headers with an underscore | 2.1 |
| | `tool_choice`, `response_format`, `stream` on no page | capabilities until checked (section 6) |
| Aleph Alpha | `max_tokens` only | `max_tokens_field` |
| | `parallel_tool_calls` rejected | 2.1: never sent |
| | `response_format` only as `json_schema` | the only form A1 sends |
| | one system message, first | `system_messages: joined` |
| | base address with or without `/v1` | the customer's base URL is used exactly as given (LR-29) |
| | no tool calls and no error body in the reference | 2.1 (presence; no code) |
| LightOn | only `functions` and `function_call` | not built; `tool_calling: none` until checked |
| | `guided_json` | not sent; `structured_output: emulated` |
| | a flat error body | 2.1 |
| | model list without `id` | `models_path`, `model_id_field` |
| | `/api/v3` in the path | part of the base URL |
| LM Studio | `max_tokens` | `max_tokens_field` |
| | no `json_object` | never sent by A1 |
| | `tool_choice` `required` on one engine only; a named function not documented | `named_tool_choice: unsupported` |
| | reasoning in `reasoning_content` or `reasoning` | 2.1 |
| | `ttl`, `draft_model`, `top_k`, `repeat_penalty` | 2.1: never sent |
| | no error body documented | 2.1: no code |
| Mistral | content as a string or a list | 2.1; `reasoning_carrier: content_entries` |
| | arguments as a map or a string | 2.1 |
| | `tool_choice` `any` | `required_word: any` |
| | `max_tokens` | `max_tokens_field` |
| | `random_seed` | 2.1: no seed is sent |
| | three error-body shapes | 2.1 |
| | no `store` | `store_field: omit` |
| | `parallel_tool_calls`, default `true` | `single_tool_call: native` in the entry (0.2, G350) |
| | `strict` on a tool and in `json_schema`, default `false`, no published subset | `tool_strict: true` and `json_schema_strict: true`, set by a host with `Preset::withAdapterOptions()`; the entries keep the defaults, so a 0.1 body does not change (0.2, G351) |

---

## 3. The Responses format (decision G59, decided (a))

**Decided by the owner, 2026-11-27: option (a).** A fifth adapter, A5, speaks the Responses format, and the entries
`openai`, `openai-eu`, `azure-openai` and `grok` use it; A1 stays for the other entries. The options weighed and the
reasons are in the row G59 of `docs/plan/decisions.md`; this section keeps only what led to it. The design of A5 is
section 4.4.

### 3.1 What the files said on 2026-11-27

| Provider | Statement | Source |
|---|---|---|
| OpenAI | From GPT-5.4 on, Chat Completions supports tool calling only with `reasoning_effort` `none`; GPT-6 Astra and GPT-6.1 Sol "require the Responses API for tool calling", and `none` returns 400 on GPT-6 Astra, GPT-6.2 Astra and GPT-6.2 Sol. Chat Completions is not deprecated and has no end date. | `openai.md`, "Which API OpenAI recommends…" |
| Azure OpenAI | The same, as a table of models; ten models have no Chat Completions at all. The `model` is a deployment name, so the library cannot see which model it reaches. | `azure-openai.md`, "Newest models…" |
| Grok | Responses is recommended; Chat Completions is called "deprecated" on two pages and not on the reference; no end date; fields are still added to it. No page says function calling is refused there for any model. | `grok.md`, "Which API xAI recommends…" |

The Responses format stores by default and can keep the conversation at the provider (`previous_response_id`). An
adapter for it sends `store: false`, never sends `previous_response_id`, and resends the whole transcript (`openai.md`,
`azure-openai.md`, `grok.md`, same sections). The pages read on 2026-12-16 say the same, and Azure adds
`gpt-6.3-astra` to the models whose function tools work only on the Responses format (`azure-openai.md`, "The
Responses format", 7).

### 3.2 What made (a) the choice

- Option (b), chat completions only, loses tool calling, and so the forced tool call the application relies on
  (G16), on the newest models of OpenAI and Azure OpenAI, with no way to tell beforehand at Azure, where the model of
  a request is a deployment name. Ten Azure models have no chat completions at all.
- Option (c) doubles the entries and hands the customer a choice it cannot judge.
- The price of (a): LR-01, LR-09 and LR-31 hold only by discipline (`store: false` on every request, never
  `previous_response_id`), so A5 has no option that could switch either off, and a test holds each (4.4). The opaque
  part of 5.1 carries the reasoning items the caller resends; no change to the interface (LR-23).

What the build did before the decision (A1 first, `grok` and `azure-openai` on A1, `openai` waiting) is history: the
four entries now name A5 (section 9).

---

## 4. The other four adapters

### 4.1 A2, the Messages format

Source for every row: `anthropic.md`, the section named.

| Topic | Design | Section |
|---|---|---|
| Address | `POST {base}/v1/messages`; the list at `GET {base}/v1/models`. | Reaching it |
| Headers | `anthropic-version` from the option `api_version` (the shipped preset: `2026-10-21`); always sent. `content-type: application/json`. The setting `workspace_id` is sent as `anthropic-workspace-id` when the customer filled it in (`PresetField::$header`, 5.5). | Reaching it; Signing in |
| System text | The texts of the system messages, joined by a blank line, in the top-level `system`. | What a request can do |
| Messages | Roles `user` and `assistant`. Neighbouring neutral messages that map to the same role become one message. | The shape of a request |
| Tool results | Every neutral tool message that follows one assistant message becomes one `tool_result` block; together they are one `user` message, the blocks first. An unreadable or failed result is the caller's text; `is_error` is not sent (the contract has no such flag). | The shape of a tool call… |
| Tool calls | `tool_use` blocks; `input` is an object, so a call is always readable (see G107); the raw arguments are its JSON. | same |
| Tool choice | auto → left out; none → `{"type":"none"}`; required → `{"type":"any"}`; one tool → `{"type":"tool","name":…}`. | What a request can do |
| One call at most (0.2, LG-35) | `Request::$parallelToolCalls = false` with `single_tool_call` native (the default): `"disable_parallel_tool_use": true` inside `tool_choice`; for auto the adapter then writes `{"type":"auto","disable_parallel_tool_use":true}`; for none nothing is added (no call can come). `true` and null: nothing (parallel use is on by default). The format has no top-level field. | Parallel tool calls |
| Maximum tokens | Required by the format. The neutral value when given; otherwise the option `default_max_output_tokens` (5.3). | Limits and shapes |
| Temperature | Never sent (see G105); the capability says "not accepted" (5.3). | Reaching it |
| Thinking | The adapter never asks for it. `thinking` and `redacted_thinking` blocks that arrive are kept in the opaque part and go back unchanged (5.1). | Limits and shapes |
| Structured output | Native: `output_config.format` with `json_schema`. The schema policy of 5.9. | Structured output |
| Stream | Named events; text from `text_delta`; a tool call starts at `content_block_start` and completes at `content_block_stop`; usage from `message_start` and the last `message_delta` (cumulative, so the last value wins); unknown events are skipped; an `error` event is thrown as a failure with its type as code: `overloaded_error` → `unavailable`, `rate_limit_error` → `rate_limited`, any other → `provider_error`. A stream without `message_stop` is a broken stream. | Streaming |
| Usage | Input: `input_tokens` plus the two cache counts. Output: `output_tokens` (thinking included). | Usage fields |
| Finish reasons | 5.2. | Finish reasons… |
| Errors | Code: `error.details.error_code` when present, else `error.type`. A 429 with `enforced_spend_limit_reached` is `rejected`. `x-should-retry: false` stops the retry (5.6). 529 is `unavailable` by its status. | Error body shape… |
| Tool names | Outside `^[a-zA-Z0-9_-]{1,128}$`: `rejected` before sending. | Temperature range; tool name rules… |
| Not sent | `inference_geo`, `metadata`, `service_tier`, `thinking`, `stop_sequences`, a prefilled last assistant message (a transcript that ends with an assistant message is refused as `rejected`: the format reads it as a prefill, which current models reject). | The shape of a request |

### 4.2 A3, the generate-content format

Source for every row: `gemini.md`, the section named.

| Topic | Design | Section |
|---|---|---|
| Address | `POST {base}/models/{model}:generateContent`; a stream at `:streamGenerateContent` with the query `alt=sse`. The base URL of the entry carries everything before `/models` (section 9). A model name that cannot stand in a path is `rejected` before sending. | Reaching it |
| Field names | camelCase, as the references give them. | Limits and shapes |
| System text | `systemInstruction.parts[].text`, the system texts joined by a blank line. | What a request can do |
| Messages | Roles `user` and `model`. A tool result is a `functionResponse` part in a `user` content: all results of one round together, in the order of the calls, each with `name`, with `id` when the call had one, and `response: {"output": <text>}`. | Limits and shapes, "Answer" |
| Tool calls | `functionCall` parts, anywhere in the parts; `args` is an object. A call without an `id` gets one from the adapter (`call-0`, `call-1`, by position in the answer); such an id is not sent back. | same |
| Tools | `functionDeclarations` with `parametersJsonSchema` (plain JSON Schema). | Schema dialect |
| Tool choice | auto → `AUTO`; none → `NONE`; required → `ANY`; one tool → `ANY` with `allowedFunctionNames`. | What a request can do |
| One call at most (0.2, LG-35) | No switch is documented: `single_tool_call` is none, and `native` is `not_configured`. A request with `parallelToolCalls: false` and tools is refused as `not_supported` before sending; `true` sends nothing. | What a request can do; Not found |
| Thought signatures | Kept in the opaque part and sent back in the same part (5.1). For an assistant message the caller built by hand or changed, the documented value `skip_thought_signature_validator` is sent on the first call part. | Thought signatures |
| Structured output | Native. The option `structured_output_field`: `response_json_schema` (default: `responseMimeType: "application/json"` with `responseJsonSchema`) or `response_format` (`responseFormat.text` with `mimeType` and `schema`). **Not confirmed**: the pages give three forms; the live check must test this first. The OpenAPI-subset `responseSchema` is not built. | Schema dialect |
| Text | The `text` of the parts without `thought: true`. | Answer |
| Usage | Input: `promptTokenCount`. Output: `candidatesTokenCount` plus `thoughtsTokenCount`. In a stream the last value seen wins. | Usage |
| Finish reasons | Both spellings (with and without the `FINISH_REASON_` prefix). 5.2. | Finish reasons |
| A blocked prompt | A 200 without candidates and with `promptFeedback.blockReason`: thrown as `rejected` with the reason as code (5.2). | same |
| Errors | Code: the first `details[].reason`, else `status`, in lower case. 400 with reason `API_KEY_INVALID` is `credentials_rejected`. 402 is `rejected` by its status. No retry hint is documented. | Errors |
| `store` | The option `store_field` (`omit`, `false`): `gemini` sends `store: false`; the Google Cloud entries have no such field. | Data |
| Tool names | Outside `^[A-Za-z_][A-Za-z0-9_]{0,63}$`: `rejected` before sending. The form the file gives as safe for both ways in. | Limits and shapes |
| Not sent | `safetySettings`, `cachedContent`, `labels`, `serviceTier`, `streamFunctionCallArguments`, `?key=` in the address. | Request; Signing in |

### 4.3 A4, the Chat v2 format

Source for every row: `cohere.md`, the section named.

| Topic | Design | Section |
|---|---|---|
| Address | `POST {base}/v2/chat` (the stream on the same address, `stream` always sent explicitly); the list at `GET {base}/v1/models`. | Reaching it |
| Messages | Roles `system`, `user`, `assistant`, `tool`; a tool result is one `tool` message per call with `tool_call_id` and string content. | Messages |
| Tool calls | `message.tool_calls[]`; `arguments` is a string holding JSON and may be invalid (LR-17). `tool_plan` is not answer text: it is kept in the opaque part with `thinking` blocks and goes back with the assistant message (5.1). | The shape of a tool call… |
| Tool choice | auto → left out; none → `NONE`; required → `REQUIRED`; one tool → `REQUIRED` with only that tool in `tools` (emulated). | What a request can do |
| One call at most (0.2, LG-35) | No switch on the native API (the Compatibility API lists `parallel_tool_calls` as unsupported): `single_tool_call` is none, and `native` is `not_configured`. A request with `parallelToolCalls: false` and tools is refused as `not_supported` before sending; `true` sends nothing. | What a request can do |
| Structured output | Native: `response_format` of type `json_object` with the schema under the key of the option `schema_key` (`json_schema` default, or `schema`). **Not confirmed**: reference against guide. | same |
| Tools with a response format | The format refuses the pair. The adapter sends the tools and puts the schema in the system text (emulated). `strict_tools` is not sent (experimental). | same |
| Stream | Named events; text from `content-delta` of a text block; a call starts at `tool-call-start` and completes at `tool-call-end`; usage and finish reason in `message-end`; `delta.error` there is a `provider_error`. | The stream |
| Usage | `usage.tokens`; a number such as `12.0` is read as 12; a missing `usage` is "not reported". | Usage |
| Finish reasons | 5.2. | Finish reasons… |
| Errors | No code exists. 402 and 498 are `rejected` by their status. No retry hint is documented. | Error body shape… |
| Not sent | `safety_mode`, `documents`, `citation_options`, `thinking`, `priority`, `strict_tools`, `X-Client-Name`. | Request |

### 4.4 A5, the Responses format

Sources: the section "The Responses format" of `openai.md` (O), `azure-openai.md` (Z) and `grok.md` (X), read on
2026-12-16; a reference such as (O, "Streaming") names the file and its subsection. Decisions G170 to G183.

`final readonly class Adapter\OpenAiResponses\ResponsesAdapter extends AbstractAdapter`, opaque mark `a5`
(`OPAQUE_FORMAT`, G78). Its folder copies the structure of A1: `ResponsesAdapter`; `Options` (as `Dialect`: the options
of 4.4.1, read once per model and checked); `Reading` (the items of an answer, shared by the whole answer and the
stream); `ErrorBody`; `OutputItems` (the kept output list of 4.4.4). All but the adapter are `final readonly` and
`@internal`. It uses two classes of A1 as they are, and no other class of another adapter: `OpenAiCompatible\StrictSubset`
(the strict subset is documented as the same for both formats, G173) and `OpenAiCompatible\ModelList` (G181). Nothing
in `src/Contract`, `src/Loop`, `src/Testing` or `src/Adapter/Shared` changes for A5.

#### 4.4.1 Options

The closed list. A name the adapter does not know, and a value outside its list, is `not_configured` with a fixed
detail that never repeats the value or an unknown name, when the gateway is asked for capabilities, a call or the model
list; nothing is sent (G91 (5), G104 (3)). Options are read for the model of the request (`Preset::optionsFor()`), so
a `ModelOverride` can set them; `models()` reads the preset's own (G91 (4)). The word `false` is accepted as the string
and as the boolean (G91 (1)).

| Option | Values (default first) | What it changes | Why it exists |
|---|---|---|---|
| `tool_strict` | `when_fits`, `false`, `omit` | the `strict` of every function tool: `true` when that tool's schema fits the subset of `strict_subset`, else `false`; always `false`; or not written | O: left out, `strict` is "normalized … into strict mode when possible", so it is always written where it is documented (rule 3 of 5.9). Z: strict tools need `parallel_tool_calls: false`. X: no `strict` field on a tool is documented ("implicitly always `true`") |
| `json_schema_strict` | `when_fits`, `false`, `omit` | the `strict` of `text.format`, by the same rule | O and Z document it (default `false`); X shows it only in SDK examples: not confirmed |
| `strict_subset` | `standard`, `narrow` | which documented subset `when_fits` tests (the classes of 5.9) | Z documents a narrower subset, "the same for both APIs" (Z, 7) |
| `max_output_tokens_minimum` | `1`, or a whole number above 1 | a neutral maximum below it is refused before sending (4.4.2) | O: `max_output_tokens` has a "minimum 16"; Z and X state none |

Beside these, the capability options of 2.3 (ten from 0.2: `single_tool_call` is native by default on A5, `parallel_tool_calls` being a boolean request field in all three files, each in its section "The Responses format"). One rule of their own on A5: `forced_tool_call` takes `native` or
`none`; `emulated` is `not_configured`, because A5 has no other way to force a tool (G172).

**What is not an option, on purpose** (G171): `store: false`, the `include` value, the fields that are never sent,
reading `data: [DONE]`, reading both shapes of the `error` event, reading `output_message` as `message`. These are the
same for every entry; an option could only make a request store, keep state or fail to read a documented shape.

| Entry | Options (beside the defaults) |
|---|---|
| `openai`, `openai-eu` | `max_output_tokens_minimum: 16` |
| `azure-openai` | `tool_strict: false`, `strict_subset: narrow`, `model_listing: none` |
| `grok` | `tool_strict: omit`, `json_schema_strict: omit`, `tools_with_structured_output: native` |

#### 4.4.2 The request

| Topic | Design | Source |
|---|---|---|
| Address | `POST {base}/responses`, also for a stream. The list at `GET {base}/models`. No query: `api-version` is never sent (its documented default is `v1`). The other operations on that path (`GET`, `DELETE`, `/cancel`, `/compact`, `/input_items`) are never called. | O, "Endpoint…"; Z, 1; X, 1 |
| Headers | `Content-Type: application/json` on a completion and a stream; `Accept: application/json` on the model list; no other header of its own, so a setting sent as a header (`OpenAI-Organization`, `OpenAI-Project`, 5.5) never clashes. | O; Z, 1; X, 1 |
| Body | Written member by member (the kept items go in as text, G100 (3)), in this order, and nothing else, ever: `model`; `input`; `tools` and `tool_choice` (only with tools; `tool_choice` never for "auto"); `parallel_tool_calls` (0.2: only with tools, when the request gives `Request::$parallelToolCalls`, `single_tool_call` is native and `parallel_tool_calls` is not none; the boolean as given); `text` (only on the native structured route); `max_output_tokens` (only when the request gives one); `temperature` (only when given); `include: ["reasoning.encrypted_content"]` (always); `store: false` (always); `stream: true` (only for a stream). | G171 |
| Never sent | `previous_response_id`, `conversation`, `background`, `instructions`, `item_reference` (as an input item or anywhere), `parallel_tool_calls` (except as the row above says), `reasoning`, `reasoning_effort`, `truncation` (its default `disabled` makes a too-long input a 400, never a silent cut), `metadata`, `prompt`, `prompt_cache_key`, `prompt_cache_retention`, `safety_identifier`, `user`, `service_tier`, `top_p`, `top_logprobs`, `max_tool_calls`, `context_management`, `stream_options`, `text.verbosity`, `stop`, the penalties, `search_parameters`, `max_turns`, `guidelines`, `min_p`, `top_k`, a tool of any type but `function`. | O, "Endpoint…"; Z, 2; X, 1 and 6 |
| `include` | Always `["reasoning.encrypted_content"]`. O calls the value legacy and accepted, its persistent-reasoning page says to send it; Z keeps it "for compatibility" and its own stateless samples send it; X recommends it on every request. No file says a model refuses it. | O, "Keeping reasoning…"; Z, 2; X, 2 |
| `store` | Always `false`. O and X store by default; Z stores "by default … for 30 days". | O; Z, 2 and 6; X, 1 |

**Messages become input items** (G171):

| Neutral message | Input items |
|---|---|
| system | `{"type":"message","role":"system","content":"<text>"}`, one per system message, in order. The instructions of the emulated route (5.9, G51) are one more such item after the last system message. All three files list the role `system` in `input`; `developer` is not mentioned by X. |
| user | `{"type":"message","role":"user","content":"<text>"}`; the text as a string, also when empty. |
| assistant, with an opaque part A5 can use (4.4.4) | the items of the kept `output` list, as text, in their order, in place of everything in the next row |
| assistant, without | a message item `{"type":"message","role":"assistant","content":"<text>"}` when the text is not empty or the message has no tool call; then per tool call, in order, `{"type":"function_call","call_id":<id>,"name":<name>,"arguments":<text>}`. No `id`, `status` or `phase`: the neutral message has none. |
| tool | `{"type":"function_call_output","call_id":<tool call id>,"output":"<text>"}`, in the order of the transcript. The tool name (G30) is not sent. |

`type: "message"` is written because Z's reference marks it required; O says it may be left out; X's examples leave it
out and its reference does not name the variants: **not confirmed** for X. The `arguments` of a call that goes back
are the raw arguments as they arrived, also when they could not be read; a raw text with a member name twice is sent as
the decoded arguments written again, or `{}`; a call without raw arguments sends its decoded arguments, or `{}`
(G118 (3), G121 (3)). A function call built from neutral fields carries no `id`: O marks it optional, Z marks it
required (**not confirmed** whether Z refuses one without), X does not say. A transcript that ends with an assistant
message, or holds only system messages, is sent as it is: no file states a rule against either.

| Topic | Design | Source |
|---|---|---|
| Tools | `{"type":"function","name","description","parameters","strict"}`, flat; `description` also when empty; `parameters` the caller's schema as it is; `strict` by `tool_strict` (4.4.1), judged per tool. | O, "Endpoint…"; Z, 2; X, 1 |
| Tool choice | auto → left out; none → `"none"`; required → `"required"`; one tool → `{"type":"function","name":"<name>"}` (flat; X: "Each endpoint rejects the other's shape"). `allowed_tools` is never sent. No file names a model on this format that refuses `required` or a named tool, so no entry sets `forced_tool_call: none`. Where a host does, the base refuses the named form; `required` still goes out, as G144 leaves it for every adapter; when G144 is decided, A5 follows it. | O; Z, 2; X, 1 |
| Names | A tool name, and the name of a response format on the native route, outside `^[A-Za-z0-9_-]{1,64}$` is `rejected` before sending. O and Z state the rule for `text.format.name`, and for tool names on chat completions; X states none (G182). | O, "Endpoint…"; Z, 2 |
| Structured output | Native: `text: {"format": {"type":"json_schema","name","description","schema","strict"}}`; `description` only when not empty (X names `type`, `name`, `schema` only: not confirmed there); `schema` the caller's as it is; `strict` by `json_schema_strict`. Never the emulation because of the subset (5.9). With tools: the pair goes out together only where `tools_with_structured_output` is `native` (the `grok` entry); otherwise the tools go out and the schema goes into the system text. | O, "Structured output on Responses"; Z, 2 and 7; X, 1 |
| Maximum tokens | `max_output_tokens`, the neutral value when given, otherwise left out (the format requires none). A value below `max_output_tokens_minimum` is `rejected` before sending, with the detail "the maximum of output tokens is below the least this preset accepts", and no attempt (LR-08, G174). What it counts differs: reasoning included (O, Z), visible output only (X); 5.3 applies. | O; Z, 2; X, 1 |
| Temperature | The neutral value as the same number, when given and the capability says "accepted" (G22, 5.3). | O; Z, 2; X, 1 |

#### 4.4.3 Reading a whole answer

G179. The body is a response object (O, "The response object"; Z, 5; X, 3). A body that is no JSON object is
`provider_error`. A body whose `error` is an object that is not empty and whose `output` is no list or an empty one is
`provider_error` with the code of 4.4.6 (read defensively, G94 (1)).

| Topic | Design |
|---|---|
| Items | The `output` list, in order. `message` and `output_message` (Z's reference uses both) with role `assistant`: its `output_text` parts are text, its `refusal` parts are a refusal. `function_call`: a tool call. `reasoning`: never text, kept (4.4.4). Any other type, and an entry that is no object, is read past. |
| Text | The `text` of every `output_text` part, joined in order without a separator, across message items too. When there is none and a refusal part exists, the `refusal` texts, joined, are the text (as A1, 5.2). |
| Tool calls | One `Reading` method for the whole answer and the stream (note from LG-16). Id: `call_id`; missing or not a non-empty string → `call_<position>`, with `_2`, `_3` when taken; the taken ids kept as a set (G112 (3)). Name missing, empty or no string → `provider_error` "a tool call of the answer names no tool" (G114 (3)). `arguments` a string holding JSON is read as G94 (4) reads it (an object is readable; anything else, and an object with the names `"0"`, `"1"`, …, is not, with the text kept as raw arguments); an object, which no file documents, is read as that object; a missing value is a call that cannot be read with empty raw arguments (G119 (2)). |
| Model | `model`; the base replaces a name that holds a credential or a control character (G99). X's sample answer says `"latest"`: it is what the provider says. |
| Usage | `usage.input_tokens` and `usage.output_tokens`, each a whole number of 0 or more, else "not known" for that count. Nothing is added up. Whether `output_tokens` holds reasoning: yes at O and Z, not stated at X; reported as given. |
| Finish | 5.2, rows A5. In order: an answer with tool calls ends as `ToolCalls` unless cut off; `status: "incomplete"` with reason `max_output_tokens` → `Length`, with `content_filter` → `ContentFilter`; a refusal part (also with an empty `refusal`: the part is the sign) → `Refusal`; `incomplete` with any other or no reason → `Other`; `completed` → `Stop`; no `status` is read as `completed` (X documents three status words only); a status word not known → `Other`. An `incomplete` answer with `Other` and neither text nor a call is `provider_error` with the reason word as code. |
| Thrown | `status: "failed"`: `provider_error`, code from `error` (4.4.6), detail "the provider says it could not make the answer"; but `rejected` when the code says the prompt was refused (`invalid_prompt`, `bio_policy`, `misalignment_policy_violation`; 5.2 point 3). `cancelled` → `provider_error`, code `cancelled`. `in_progress` or `queued` → `provider_error`, "the response is not finished" (A5 never asks for background work). All with the status 200 and never retried (G44). |
| Ignored | `content_filters` (Z), `incomplete_details` beyond `reason`, the echoed settings, `reasoning`, `cost_in_usd_ticks` and the other own usage fields of X, `server_side_tool_usage_details`, `num_sources_used`. |

#### 4.4.4 The opaque part: the output list

O, Z and X say the same in their own words: with `store: false` the caller resends every item of each response's
`output`, in its original order and unchanged (reasoning items with `encrypted_content`, messages with `phase`,
function calls), and the `function_call_output` items after them (O, "Keeping reasoning…"; Z, 3; X, 2). G175.

| Rule | Design |
|---|---|
| When | An answer whose `output` holds a `reasoning` item, a `function_call` item, or a message item with `phase`. An answer of message items without `phase` has no part (5.1). So every answer with a tool call has one: the shared set's hook `keepsDataWithEveryToolCall()` is true for A5 (G118 (2)). |
| `c` | `{"output": "<the JSON text of the whole output list>"}`: one string, cut out of the body with `RawJson::at()` (with a longest length, so a list over the limit is not copied) and brought to one spelling (G100 (2)); kept only when its text decodes to the list that was read. |
| What a kept list may hold | Every item one of three kinds, with exactly these members, of this type (G109 (1)): **`reasoning`**: `type`, `id` (string, not empty), `summary` (a list of `{"type":"summary_text","text":<string>}`), and optionally `content` (a list of `{"type":"reasoning_text","text":<string>}`), `encrypted_content` (string), `status` (string or null). **`message`** or **`output_message`**: `type`, `id` (string, not empty), `role` (`"assistant"`), `content` (a list of `{"type":"output_text","text":<string>,"annotations":[]}` with optionally `"logprobs":[]`, or `{"type":"refusal","refusal":<string>}`), and optionally `status` (string or null), `phase` (string). **`function_call`**: `type`, `call_id` and `name` (strings, not empty), `arguments` (string), and optionally `id` (string, not empty), `status` (string or null), `namespace` (string or null), `caller` (null), `async` (boolean or null). Not kept: any other kind or member, another type, `annotations` or `logprobs` that are not empty (A5 asks for neither and runs no server tool), a `caller` that is not null, an object anywhere with a member name twice (G112 (1)), an `arguments` text with a member name twice. The text and the calls of the answer are read all the same. |
| Limits | 1 MiB and 10,000 objects and lists (G78 (4)), measured as text before anything decodes or cuts it: for a whole answer where the list stands in the body; on the way back on the string of the part before it is checked; in a stream per done item, as an exact running count of the bytes the joined list will take (`[`, the items as written, a comma before every later item, `]`) and of its containers (G123 (2)). A stream over a limit lets the list go and keeps no later item. The base's limit on the sealed part is the one that applies end to end (G120 (2)). |
| Way back | One member, `output`, a string, used only when it is exactly the text A5 would have kept (one spelling, the rule above, within the limits) **and it says what the message says**: the text computed as in 4.4.3 from its message items is the text of the message, and its `function_call` items are the tool calls of the message, one by one in order, with `call_id` equal to the call's id, the same `name`, and `arguments` equal to the text A5 would send for that call (4.4.2), compared as strings. Then its items stand in `input` in place of the message, as text; the tool messages that follow become `function_call_output` items after them. Otherwise the message is built from its neutral fields (4.4.2). All or nothing. |
| What a made part can still choose | The reasoning items (their number, place, ids, summaries, encrypted content), the ids, `status` and `phase` of the message and call items, and over how many message items and parts the text is cut. Nothing else: no other kind, member, text or call, and nothing outside that one message (G78 (5)). |
| Ids | Sent back as they came (`rs_…`, `msg_…`, `fc_…`). **Not confirmed** whether an id may or must be sent with `store: false`: no file finds a sentence; every stateless example of O, Z and X replays the output with its ids, and O and Z mark `id` required on a reasoning item. G176. |
| A stream | The list is the `item` of every `response.output_item.done`, placed by `output_index`; a gap, a second item for an index, or an item that fails the rule ends the keeping. The fixture pairs give the same part, byte for byte, for a whole answer and its stream. Whether a server sends items in a done event that differ from the terminal `response.output`: **not confirmed**; A5 reads the done events because O says the `encrypted_content` of the added event "may be incomplete". |
| When it is lost | A next round built from neutral fields: reasoning is dropped (X: answers 200, results can be worse; O: the API may drop reasoning; Z: "keep everything … intact"), and at Z a function call without `id` may be refused (not confirmed). Altered encrypted content is a 400 at X ("Could not decrypt the provided encrypted_content") and `invalid_encrypted_content` at Z: `rejected` (4.4.6). |
| A credential | A part that holds one, in any spelling, is dropped by the base (G79, G103). |

#### 4.4.5 A stream

Named events, an `event:` line and a `data:` line whose JSON repeats the type in `type` (O, "Streaming"; Z, 4; X, 4).
The type of an event is the `type` of its data, else the name line. G177.

| Event | A5 |
|---|---|
| `response.created`, `response.in_progress`, `response.queued` | read past |
| `response.output_item.added` | a `function_call` item with a usable `call_id` and `name`: `ToolCallStarted`. Otherwise nothing; the call is then announced at its done event, so the id is the server's in both readings. |
| `response.output_text.delta` | `TextDelta` with its `delta` (a string that is not empty) |
| `response.refusal.delta` | joined; given as one `TextDelta` at the end, and only when no other text arrived (G95 (5)) |
| `response.function_call_arguments.delta` | joined per `output_index` (O: pieces carry the `fc_` item id, not the `call_id`). X documents no such event: calls come whole. |
| `response.output_item.done` | the finished item: kept for the list (4.4.4). A `function_call`: `ToolCallStarted` if not yet given, then `ToolCallCompleted` with the item's `arguments` when it is a string, else the joined pieces. A message item whose text never arrived as deltas: its text as one `TextDelta` then. |
| `response.completed`, `response.incomplete` | terminal: the finish reason and the usage from its `response` (4.4.3); a call that started and never had its done event completes with what arrived, or with its item from `response.output` when that holds it; the usage event once, then finished. |
| `response.failed` | terminal: the failed event, with the reason and code of `status: "failed"` (4.4.3), after the text and the completed calls. |
| `error` | terminal: the failed event. Both documented shapes are read (Z, 4): nested `{"type":"error","error":{"type","code",…}}` and flat `{"type":"error","code",…}`. Code: the nested `error.code` when a word, else `error.type`; the flat `code` when a word. Reason: `too_many_requests`, `rate_limit_exceeded`, `slow_down` → `rate_limited`; `server_error` → `unavailable`; `forbidden` → `credentials_rejected`; `user_error`, `invalid_request_error`, `content_filter`, `invalid_prompt`, `insufficient_quota` and the five no-credit codes of 4.4.6 → `rejected`; anything else → `provider_error`. Never retried, no wait (G44, LR-35). |
| `data: [DONE]` | no JSON object: read past. O says there is none, X's two pages disagree, Z does not say; accepting it costs nothing. It is never a terminal event. |
| any other event, a line that is no JSON object, `response.content_part.*`, `response.*.done` other than the item, `response.reasoning_*` | read past (O: new event types may be added) |

Nothing after a terminal event is read. A stream that ends without one of the four terminal events (also after
`[DONE]`) is the base's `provider_error`, "the stream ended without its last event", with the text and the completed
calls that arrived (O: "treated as interrupted"). The neutral index of a call is its order among the calls. Usage comes
only in the terminal `response` (no switch exists); not confirmed for `response.incomplete` and `response.failed`.

#### 4.4.6 Errors

The body: an `error` object with `message`, `type`, `param`, `code` (O, Z; Z adds `inner_error`/`innererror` and
`status`); X documents no body, only `"code": "slow_down"` on a ramp-limit 429, place not stated. **Code**, the first
that is there: `error.code` when a word (G94 (5)), `error.type`, a top-level `code` when a word, a top-level `type`.
Never `message`, `param` or the inner error. G178.

| Case | Reason |
|---|---|
| 400 (also `content_filter` at Z, `invalid_encrypted_content`, X's "Could not decrypt", a too-long input, X's wrong key) | `rejected` by the status, with the code. X's 400 for a wrong key stays `rejected` (G71, recorded limit). |
| 401 | `credentials_rejected` |
| 403 | `credentials_rejected`; with code `misalignment_policy_violation` (O): `rejected`, a policy refusal and not a sign-in |
| 404 (`model_not_found` at O, a `model` that is no deployment at Z, an unknown model at X), 405, 415, 422 | `rejected` by the status |
| 429 with type `insufficient_quota`, or code `credit_balance_exhausted`, `organization_spend_limit_exceeded`, `project_spend_limit_exceeded`, `api_key_spend_limit_exceeded`, `organization_usage_limit_exceeded` | `rejected`, one attempt, no wait (G71; O: "Retrying billing, spend, or quota errors won't restore API access") |
| any other 429, also `slow_down` | `rate_limited`; the wait from `Retry-After` (O, X) or `retry-after-ms` when it is absent (Z, through `retryAfterSeconds()`) |
| 500, 503 (`server_is_overloaded`) | `unavailable` |
| 200 with `status: "failed"`, in a body or a stream | 4.4.3, 4.4.5 |

`retryAllowed()` is not overridden: no file documents a sign that forbids a retry; the fixtures answer `NotApplicable`
for `retryForbidden()` (G98). "A 429 that forbids a retry" is, here, the no-credit 429 above.

#### 4.4.7 The model list

`GET {base}/models` with `Accept: application/json`, read by `OpenAiCompatible\ModelList` with the id field `id`
(section 10): `data[]` with `id`, and `context_length` and `aliases` where X gives them. A body without a list is
`provider_error` (G97). The `azure-openai` entry reports none (section 10). G181.

#### 4.4.8 Fixtures and tests LG-34 needs

- One folder `tests/fixtures/openai-responses` (G111), two sets: `pieces/` (calls in argument pieces, no `[DONE]`,
  the flat `error` event) with `ResponsesContractTest` on the options of `openai` and both header settings filled in
  (note from LG-31); `whole-calls/` (each call whole in its item, `data: [DONE]` after `response.completed`, the
  nested `error` event) with `ResponsesWholeCallsContractTest` on the options of `grok`. G183.
- `Refused`: a message with a refusal part; `Withheld`: `incomplete` with `content_filter` and no output;
  `retryForbidden()`: `NotApplicable`; `requestTheFormatCannotCarry()`: a tool name of 65 letters.
- Unit tests of the adapter: no request without `store: false` or with `previous_response_id`, `conversation`,
  `background` or `instructions`, for every operation and option (the acceptance of LG-34); `include` always; the
  no-credit 429 by type and by each of the five codes (one attempt, no wait); a refusal part with an empty text (an
  answer, `Refusal`); `max_output_tokens` 15 against a minimum of 16 (nothing sent); `status: "failed"` under 200, and
  each of `cancelled`, `in_progress`; a stream without a terminal event, and one with only `[DONE]`; the kept list in
  both directions, at and over each limit (a boundary test per stream counter, note from LG-16); the agreement check;
  odd tool-call shapes read the same whole and streamed; a raw argument text with a member name twice; many call ids
  (count and uniqueness, no wall-clock bound).

---

## 5. Changes the contract needs

The package is unreleased, so a breaking change is allowed. Each change says whether it breaks what slice S1 built.
"Compatible" means: code written against S1 still compiles and behaves the same.

| # | Change | Classes | Breaks S1? | Task |
|---|---|---|---|---|
| 5.1 | The opaque part | new `Contract\OpaquePart`; `Message`, `Answer`, `AbstractAdapter::answer()`, the fake, the shared set | compatible | LG-29 |
| 5.2 | Finish reason "refusal"; an empty withheld answer is an answer; a refused prompt is `rejected` | `FinishReason`, the adapter base, the fake, the shared set | **one break**: a `match` over `FinishReason` without a default | LG-30 |
| 5.3 | Temperature as a capability | `Capabilities`, the adapter base, the fake | compatible | LG-30 |
| 5.4 | Options per model | new `Preset\ModelOverride`; `Preset`, `AbstractAdapter` | compatible | LG-31 |
| 5.5 | A setting sent as a header; a storage note; a preset with changed options | `PresetField`, `Preset`, the adapter base | compatible | LG-31 |
| 5.6 | "Do not retry" without changing the reason | `AbstractAdapter` (one new hook) | compatible | LG-30 |
| 5.9 | The schema helper | new `Adapter\Shared\SchemaShape` | compatible (new) | LG-32 |

A5 (4.4) needs none of its own: it uses 5.1, 5.2, 5.5 and 5.9 as they are built.

### 5.1 The opaque part

**What the files say.** Five providers return data with an assistant answer that must go back unchanged in the next
request of a tool loop (`overview.md` 3.5):

| Provider | The data | When it is missing |
|---|---|---|
| Claude | `thinking` blocks with `signature`, `redacted_thinking` blocks | altered blocks return 400; thinking cannot be switched off on several models |
| Gemini | `thoughtSignature` on a part | 400 on Gemini 3 and 4 models |
| Kimi | `reasoning_content` on the message | not stated |
| Mistral | `thinking` entries in the content | "significantly degrades output quality" |
| Cohere | `tool_plan`, `thinking` blocks | the documentation says to send the message back as it came |

**The change.** One new content part. `Message` content is already a list of parts (G10).

`final readonly class Contract\OpaquePart implements ContentPart`

| Field | Type | Validation |
|---|---|---|
| `data` | `string` | not empty; valid UTF-8; otherwise `InvalidArgumentException` |

Its docblock says: data that came with an answer and must go back with it, unchanged; it has no meaning in the
contract; do not read it, do not change it, do not show it.

| Class | Change |
|---|---|
| `Message` | An `OpaquePart` may stand only in an assistant message, at most once; otherwise `InvalidArgumentException`. `text()` is unchanged: it joins text parts only. |
| `Answer` | New last constructor parameter `?OpaquePart $opaque = null`. `toMessage()` builds the assistant message with the opaque part first, then the text part (left out when the text is empty and there are tool calls), and the tool calls. An answer without text and without tool calls still cannot become a message. |
| `AbstractAdapter` | `answer()` gets a new last parameter `?OpaquePart $opaque = null`, marked sensitive. Two new `final protected` helpers: `seal(string $text, array $toolCalls, array $content): OpaquePart` and `unseal(Message $message): ?array`. |
| `Stream\StreamFinished` | Unchanged: its answer carries the part. There is no stream event for reasoning. |

**How an adapter fills it.** `seal()` writes one JSON object:

| Key | Holds |
|---|---|
| `f` | a constant of the adapter class: two letters and a digit that name nothing (`a1`, `a2`, `a3`, `a4`) |
| `m` | the SHA-256 of the neutral answer it belongs to: the text, then per tool call its id, name and raw arguments |
| `c` | what the provider asks back, as the adapter chooses: the provider's own assistant content, verbatim |

The envelope holds no preset id, no class name and no provider name. `c` is the provider's own content, which the
provider wrote; the contract gives it no meaning. An adapter seals only when the answer held something that has no
neutral form; an answer of plain text and tool calls has no opaque part.

**How an adapter reads it.** For every assistant message of a request, `unseal()` returns `c` only when all three
hold: the part decodes as such an object, `f` is this adapter's constant, and `m` equals the hash of the message as it
is now. Then the adapter sends `c` in place of what it would build. In every other case it builds the message from the
neutral fields and sends nothing of the part. So a transcript that moves to another provider, or that the caller
edited, still goes out as a valid request.

| Adapter | `c` holds | Sent back as |
|---|---|---|
| A1, `reasoning_carrier: message_field` | the reasoning string | `reasoning_content` on the assistant message |
| A1, `reasoning_carrier: content_entries` | the answer's `content` list | the `content` of the assistant message |
| A1, `reasoning_carrier: none` | nothing is sealed | |
| A2 | the answer's `content` block list | the `content` of the assistant message |
| A3 | the candidate's `parts` list | the `parts` of the `model` content |
| A4 | `tool_plan` and the `content` block list | the same fields of the assistant message |
| A5 | the response's `output` list, as JSON text (reasoning items, messages with `phase`, function calls, with their ids) | those items in `input`, in order, before the `function_call_output` items (4.4.4) |

**What a caller must do.** Use `$answer->toMessage()` for the next round, or copy every part of that message. A caller
that builds `Message::assistant($answer->text, …)` by hand loses the part; where the provider insists (Claude, Gemini),
the next request is then `rejected` by the provider, with its code. A caller that stores a transcript stores
`$part->data` and rebuilds the part with `new OpaquePart($data)`. The docblock of `ContentPart` already tells a reader
to skip a part class it does not know; the README adds: skip it when reading, keep it when sending.

**What the fake does.** `FakeGateway` never invents an opaque part. A scripted answer may hold one; it then reaches
the caller in `Answer::$opaque` and in `toMessage()`. The requests the fake records hold the parts the caller sent, so
an application's test can assert that its loop carried the part into the next round.

**What the shared test set asserts.** A new case `ContractFixture::ToolCallWithOpaqueData`; `AdapterFixtures::answer()`
and `stream()` may give `NotApplicable` for it.

1. The answer's text and tool calls are those of `ToolCall`; the provider's opaque content is in neither.
2. `Answer::$opaque` is set and `toMessage()` holds it.
3. A second call with that message and a tool result sends a body that holds the marker text of the fixture
   (`opaque-marker`), read from the recorded attempt.
4. The same second call with the text of the assistant message changed sends a body without the marker, and is sent.
5. A message with an `OpaquePart` of made-up data (`{"f":"zz"}` and plain text that is no JSON) is sent without it.
6. The key is in no opaque part ("no credential in any output" covers the new field).
7. For the fake: a scripted opaque part arrives and is in the recorded request of the next round.

**LR-04.** The part's bytes are a provider's content inside a value object. Decision G66 reads LR-04 as: no provider
format that a caller can read or depend on. The alternative, keeping the data inside the library between two calls,
breaks LR-01. The owner should see this reading; it is named in the report of this task.

### 5.2 Finish reasons

**What the files say.** `overview.md` 3.7, and the finish-reason section of each provider file.

**The changes.**

1. `FinishReason` gains `Refusal = 'refusal'`: the model declined to answer. (`ContentFilter` already exists.)
2. An answer without text and without a tool call is returned as an answer when its finish reason is `Length`,
   `Refusal` or `ContentFilter`. This extends G47. With any other reason it stays `provider_error`.
3. A **refused prompt** is `rejected`, whatever the status: an HTTP error where the provider sends one, and a 200
   without an answer where it does not. A **withheld answer** is an answer with `ContentFilter`.
4. An answer that holds tool calls has the finish reason `ToolCalls`, unless it was cut off (`Length`). Every adapter
   follows this; it does not depend on the provider's finish reason.
5. A value an adapter does not know, and a missing value, is `Other`.

With a response format, a refusal needs no new issue kind: its text is not JSON, and the structured result says so.

| Provider value | Neutral | Adapter |
|---|---|---|
| `stop`, `end_turn`, `stop_sequence`, `COMPLETE`, `STOP_SEQUENCE`, `STOP` | `Stop` | all |
| `length`, `model_length`, `max_tokens`, `model_context_window_exceeded`, `MAX_TOKENS` | `Length` | all |
| `tool_calls`, `function_call`, `tool_use`, `TOOL_CALL` | `ToolCalls` | all |
| `refusal`; a non-null `message.refusal` (its text becomes the answer text when the content is empty) | `Refusal` | A2; A1 |
| `content_filter` | `ContentFilter`; `Other` with `finish_content_filter: unknown` | A1 |
| `SAFETY`, `RECITATION`, `BLOCKLIST`, `PROHIBITED_CONTENT`, `SPII`, `MODEL_ARMOR` | `ContentFilter` | A3 |
| `pause_turn`, `LANGUAGE`, `CONTINUATION`, `TOO_MANY_TOOL_CALLS`, `OTHER`, `FINISH_REASON_UNSPECIFIED`, anything unknown | `Other` | all |
| `error`; `ERROR`, `TIMEOUT`; `MALFORMED_FUNCTION_CALL`, `UNEXPECTED_TOOL_CALL`, `MALFORMED_RESPONSE`, `MISSING_THOUGHT_SIGNATURE` | thrown: `provider_error`, the value in lower case as code | A1; A4; A3 |
| a 200 without candidates and with `promptFeedback.blockReason` | thrown: `rejected`, the block reason in lower case as code | A3 |
| HTTP 400 with code or type `content_filter`; HTTP 498 | `rejected` by the status, with the code where one exists | A1; A4 |
| `content_filter_results.error` beside an answer (the filter did not run) | ignored; the answer is returned | A1 |
| a second field `stop_reason` | ignored | A1 |
| `status: "completed"` (also no `status`) | `Stop`; `ToolCalls` with a `function_call` item | A5 |
| `status: "incomplete"` with `incomplete_details.reason` `max_output_tokens` | `Length` | A5 |
| `status: "incomplete"` with `content_filter` | `ContentFilter` | A5 |
| a `refusal` content part, also with an empty text (not cut off, not withheld) | `Refusal`; its text is the answer text when there is no `output_text` | A5 |
| `status: "incomplete"` with `max_messages`, `steered`, `reasoning_deadline_exceeded`, another or no reason; a status word not known | `Other`; with neither text nor a call: thrown, `provider_error`, the reason word as code | A5 |
| `status: "failed"` with an `error` (HTTP 200, also `response.failed` in a stream) | thrown: `provider_error`, `error.code` as code; `rejected` for `invalid_prompt`, `bio_policy`, `misalignment_policy_violation` | A5 |
| `status: "cancelled"`; `in_progress`, `queued` | thrown: `provider_error` (code `cancelled`; none) | A5 |
| HTTP 400 with code `content_filter` (Azure); HTTP 403 with `misalignment_policy_violation` | `rejected`, with the code | A5 |

**Breaks S1?** One place: a `match` over `FinishReason` without a default arm. Change 2 turns some former
`provider_error` exceptions into answers.

**The shared set.** Two new cases, for which the fixtures may give `NotApplicable`: `Refused` (the text "I cannot help
with that.", finish reason `Refusal`) and `Withheld` (no text, finish reason `ContentFilter`). The fixture
`errorInBody()` stays as it is. `ContractFixture::ToolCall` gains the rule that a provider finish reason of "stop"
beside a tool call still gives `ToolCalls`; a format without a tool-call finish reason shows it in its own fixture.

### 5.3 Request values a provider refuses, fixes or ignores

LR-08: a value a provider cannot carry is refused with a typed error, never silently changed. So **nothing is
dropped**. What a caller can know beforehand is a capability.

**The change.** `Capabilities` gains a last constructor parameter `Support $temperature = Support::Native`. `Native`:
the temperature of a request is sent. `None`: the model takes none. `Emulated` is refused by the constructor. The
adapter base refuses a request that gives a temperature to a model whose capability is `None`, before anything is
sent, as `not_supported` with the detail "this model takes no temperature", in the same place where it refuses tools
for a model without tool calling. The fake does the same when it was given capabilities. Compatible: the parameter has
a default.

| Case | Decision | Source |
|---|---|---|
| Claude, API version `2026-10-21`: `temperature` returns 400 on every model | `temperature: not_accepted` on the preset → refused as `not_supported` | `anthropic.md`, "Reaching it" |
| Kimi: fixed per model, another value returns an error | `temperature: not_accepted` → refused as `not_supported` | `kimi.md`, "Temperature and the other sampling fields" |
| Gemini: "silently ignored" on Gemini 3.6 Flash and newer, 400 "in a future release" | Sent. A host that knows its model adds a `ModelOverride` (5.4). A later 400 is `rejected`. | `gemini.md`, "Limits and shapes" |
| Google Cloud: "greater than 0.0" on one page, 0 recommended on another | Sent as given, also 0. **Not confirmed.** | same |
| Grok: values above 1 are sampled at 1 | Sent; the neutral range ends at 1.0 (G22), so nothing is capped. | `grok.md`, "Limits and shapes" |
| OpenAI, Azure OpenAI: reasoning models refuse it (Azure: stated, with a table that disagrees; OpenAI: not confirmed) | Sent. Per model, so a `ModelOverride` where the model is known; otherwise the provider's 400 is `rejected`. | `azure-openai.md`, "Limits and shapes"; `openai.md`, "Not confirmed" |
| Ranges of 0 to 2 (OpenAI, Aleph Alpha, LightOn, Gemini); no range published (Mistral, Cohere, STACKIT, LM Studio) | Sent as the same number (G22). | `overview.md` 3.3 |
| A maximum of output tokens the format requires (Claude; "no documented default") | The neutral value when given, else the option `default_max_output_tokens` of the preset. The shipped value is **16000**: a choice of this library, not a number of the provider. It is under the lowest documented per-model maximum (64K), and large enough for an answer after thinking that cannot be switched off. It is preset data, so a host can ship another (G69). | `anthropic.md`, "Required fields a neutral request may lack" |
| A maximum that counts reasoning tokens (OpenAI, Azure OpenAI, Kimi, Claude); one that counts visible output only (Grok) | Sent as given. Not changed and not refused. A small value can end as `Length` with no text; that is returned as an answer (G47), and a structured result says "cut off". The preset's description says in one sentence that reasoning counts. | `overview.md` 3.3 |
| A maximum above what a model allows | Sent as given; the provider's refusal is `rejected`. (Cohere caps it, Kimi lowers it by itself.) | `cohere.md`, `kimi.md` |
| More than one system message where only one is allowed | `system_messages: joined` | `aleph-alpha.md`, "Messages" |
| A transcript that ends with an assistant message | A2 refuses it as `rejected` before sending (a prefill). A1 sends it, and never adds `partial` or `prefix`. | `anthropic.md`, "The shape of a request"; `kimi.md`, "Provider-only fields…" |
| A tool name the format cannot carry | `rejected` before sending (2.1, 4.1, 4.2) | |

### 5.4 Capabilities per model, without a model list and without a request

`capabilities()` sends nothing (G27) and no adapter keeps a closed list of models (G34). Three sources answer, in this
order; the first that speaks wins:

1. **A model override of the preset.** Documented exceptions for named models are preset data.
2. **The options of the preset.** What the provider documents for its current models.
3. **The defaults of the format.**

A model the preset does not know falls to 2 and 3, as G34 says. An override is not a closed list.

`final readonly class Preset\ModelOverride`

| Field | Type | Validation |
|---|---|---|
| `pattern` | `string` | not empty, no control character; `*` stands for any run of characters; compared with the whole model name, case-sensitive |
| `adapterOptions` | `array<string, bool\|int\|string>` | as `Preset::$adapterOptions` |

Method: `matches(string $model): bool`.

| Class | Change |
|---|---|
| `Preset` | New constructor parameter `array $modelOverrides = []` (`list<ModelOverride>`). New method `optionsFor(string $model): array<string, bool\|int\|string>`: the preset's options, overlaid by every override that matches, in list order, a later one over an earlier one. |
| `AbstractAdapter` | New `final protected function option(string $name, ?string $model = null): bool\|int\|string\|null`: from `optionsFor($model)` when a model is given, else from the preset's options; null when not set. New `final protected function capabilitiesFromOptions(string $model, Capabilities $formatDefaults): Capabilities`: reads the capability options of 2.3 over the defaults; a value outside its list is thrown as `not_configured`. Every adapter's `modelCapabilities()` ends with it. |

Compatible. The architecture test that lists the value classes of `src/Preset` gains `ModelOverride`.

| Per-model fact in a file | Where it goes |
|---|---|
| Claude: a forced tool call returns 400 on six named models (`anthropic.md`, "What a request can do") | overrides on `claude` with `forced_tool_call: none`. The file gives the display names and one id form (`claude-opus-5-5`); LG-21 first records the six ids in `anthropic.md`, then writes the patterns. |
| Kimi: `required` only on the K3 series; the K2 models are closed to new accounts and retire in December 2026 (`kimi.md`, "Temperature…", "Models and context sizes…") | no override: the preset describes the current series |
| OpenAI: tool calling absent on named models on chat completions (`openai.md`) | none needed: the entries use A5, where no model is named without it (G59, 4.4) |
| Azure OpenAI: per deployment (`azure-openai.md`) | tool calling is native on A5; parallel calls and structured output stay "per deployment" and are reported until checked. A host that knows its deployments builds its own preset with overrides. |
| Gemini: tools with structured output on the 3 and 4 series only (`gemini.md`) | emulated for every model on the shipped entries; a host may override |
| Aleph Alpha, LM Studio, the customer-run servers: per installation and per loaded model | reported until checked (section 6) |
| Mistral: `function_calling` flag per model in the model list (`mistral.md`) | not read into capabilities: that would be a request (G27) |

### 5.5 Small preset data

| Class | Change | Why |
|---|---|---|
| `PresetField` | New last parameter `?string $header = null`: the name of a request header this setting is sent in. An HTTP token, without an underscore. A field with a header must have a pattern. The adapter base adds the header to every request of the gateway when the setting is not empty; the value must be visible ASCII, otherwise `not_configured`. Not a secret: it is in the attempt report. | Claude's workspace id; OpenAI's organisation and project (`anthropic.md`, `openai.md`, "Signing in") |
| `Preset` | New parameters `string $storageNote = ''` and `?string $storageNoteSource = null`: one plain sentence on what the provider keeps of a request and how the customer arranges otherwise, and its link. | LR-31: "the preset says so"; most providers have no request option (section 11) |
| `Preset` | New method `withAdapterOptions(array $options): self`: a copy with these options laid over its own. | A host raises an "until checked" capability after the connection check without rebuilding the preset by hand (6.3) |

All compatible.

### 5.6 Errors

**Do the eight reasons of LR-32 suffice? Yes** (decision G71). No ninth reason is proposed.

| Finding (`overview.md` 3.8) | Decision |
|---|---|
| A 429 that means "no credit" or a spend limit (OpenAI type `insufficient_quota`; Claude `enforced_spend_limit_reached`; Kimi `exceeded_current_quota_error`) | `rejected`, with the code; not retried. It is not `rate_limited`: a caller that waits and tries again would never get through. An application tells its customer "your account at the provider is out of credit" from the status 429 together with the code. |
| 402 (Mistral, Claude, Cohere, the Gemini API) | `rejected` by its status; not retried. |
| A 429 that is not the customer's limit (Kimi `engine_overloaded_error`; Mistral `backend_out_of_capacity`) | `unavailable`; retried. |
| A 429 at Mistral for a monthly limit | cannot be told from a rate limit by a documented code; stays `rate_limited`. Recorded limit. |
| 400 for bad credentials: the Gemini API (reason `API_KEY_INVALID`) | `credentials_rejected` by the code. |
| 400 for bad credentials: Grok ("an incorrect API key", no documented body) | stays `rejected`: nothing documented tells the two apart. The connection check reports sign-in as "no" with the status. Recorded limit, **not confirmed**. |
| Unknown model: 400 (Mistral) or 404 (Cohere, Grok, STACKIT, Kimi); not confirmed elsewhere | `rejected` either way, by the status. No hook needed. |
| 529, 503, 504 (also with an HTML body), a 503 maintenance body | `unavailable` by the status; a body that cannot be read gives no code. |
| `retry-after-ms` in milliseconds (Azure OpenAI) | read by A1 through `retryAfterSeconds()`. |
| `Retry-After` with no unit stated (Mistral, Kimi) | read as the base reads it: seconds or a date. |
| Reset values with no stated format (STACKIT) | not read. |
| `x-should-retry: false` (Claude) | the new hook below. |
| No error code or no documented body (Cohere, Grok, STACKIT, Aleph Alpha, LM Studio) | no code; the status decides. |

**One new hook** on `AbstractAdapter`:

`protected function retryAllowed(#[\SensitiveParameter] HttpResponse $response, ErrorReason $reason): bool` — default
`true`. Asked only for a failed response whose reason is `rate_limited` or `unavailable`. `false`: the call is not
tried again and fails with that reason and no wait. An exception thrown in it counts as `true`. Compatible.

The words A1 knows, as a fixed table inside the adapter: types that mean "no credit" (`insufficient_quota`,
`exceeded_current_quota_error`) and types that mean "overloaded" (`engine_overloaded_error`,
`backend_out_of_capacity`). They are read from `error.type` or the flat `type`. A server with other words keeps the
reading of its status.

### 5.7 The option not to store, and what must never be sent

Section 11 has the table per preset. The rules:

- An adapter sends the provider's "do not store" option only through `store_field`, and the preset's
  `sendsNoStoreOption` is true exactly when that option is `false`. A5 is the one exception: it sends `store: false`
  on every request, with no option that could change it, so every A5 entry has `sendsNoStoreOption` true (4.4.2).
- A preset whose provider has only an arrangement on the account says so in `storageNote`.
- No adapter ever sends a field that switches on storing, training or sharing (LR-31): `store: true`,
  `previous_response_id`, `conversation`, `background`, `item_reference`, `deferred`, `cachedContent`,
  `prompt_cache_key`, `metadata.user_id`.
- What must never be sent is the closed field list of each adapter (2.1, 4.1 to 4.3).

### 5.8 Model lists and data location

No contract change. Sections 10 and 11.

### 5.9 Structured output per adapter, and where the schema is rewritten

**The policy** (decision G74), the same for every adapter:

1. The caller's `JsonSchema` is never changed, and the answer is always checked against it in full by the adapter base.
2. An adapter may send the provider a **looser copy**: constraint keywords the native mode refuses are taken out.
   Loosening is safe, because the full check follows.
3. An adapter never sends a copy that is **tighter in a way the caller's schema does not allow**. In particular it
   never makes an optional property required.
4. When the native mode still cannot take the schema (a structural keyword, a shape rule, a size limit), the adapter
   uses the emulation of LG-08 for that one request. The capability stays "native"; the result is checked the same.
5. A flag that promises exact adherence (`strict`) is sent as `true` only when the caller's schema fits the documented
   subset as it is. One exception (0.2, G351): on A1 the options `tool_strict: true` and `json_schema_strict: true`
   send `true` always, for a server that publishes no subset to test against; the host that sets them takes the
   provider's refusal of a schema (`rejected`) as its own. The schema is still sent as it is and the answer still
   checked in full; a tool call's arguments are not checked by the library, with or without the flag.

**Where the code lives.** A neutral helper in `src/Adapter/Shared`, without a provider name:

`final readonly class Adapter\Shared\SchemaShape`

| Method | Gives |
|---|---|
| `uses(JsonSchema $schema, array $keywords): list<string>` | which of these keywords stand at a place where a schema stands |
| `without(JsonSchema $schema, array $keywords): JsonSchema` | a copy without them |
| `isRecursive(JsonSchema $schema): bool` | whether a reference leads back to a schema that holds it |
| `everyPropertyIsRequired(JsonSchema $schema): bool` | |
| `everyObjectIsClosed(JsonSchema $schema): bool` | `additionalProperties: false` on every object |
| `everyObjectHasARequiredProperty(JsonSchema $schema): bool` | |
| `depth(JsonSchema $schema): int`, `propertyCount(JsonSchema $schema): int` | |
| `mayTighten(JsonSchema $schema, array $keywords): bool` (G89) | whether the schema can refuse an answer the caller's schema allows once these keywords are taken out, or `oneOf` among them is written as `anyOf`: a keyword under `not`, under `if`, in a branch of `oneOf`, under `contains` beside `maxContains`, and the other cases the class lists. True: the adapter does not send the copy and uses the emulation |
| `valuesOf(JsonSchema $schema, string $keyword): list<mixed>` (G89) | the value of a keyword at every place where a schema stands, for a rule on a value: `minItems` above 1, a `format` outside a list, the content of a `pattern`, an external `$ref`, a non-scalar `enum` value |
| `renamed(JsonSchema $schema, string $keyword, string $as): JsonSchema` (G89) | a copy with the keyword under another name (`oneOf` written as `anyOf`), under the rules of `without()` |

It walks only the places where a schema stands, as the structured check does (G55). Each adapter keeps its own keyword
lists, from its provider file, in its own folder.

| Adapter / preset | Native mode | Taken out of the copy | Falls back to emulation when | Source |
|---|---|---|---|---|
| A1, `json_schema_strict: when_fits`, `strict_subset: standard` | `response_format` `json_schema`; `strict: true` when the schema uses none of `allOf`, `not`, `dependentRequired`, `dependentSchemas`, `if`, `then`, `else`, every property is required, every object is closed, depth ≤ 10 and properties ≤ 5000; else `strict: false` (as built: the allow-list of G96; G173 adds `minLength` and `maxLength` to the standard subset) | nothing | never | `openai.md`, "Structured output: the schema subset" |
| A1, `strict_subset: narrow` | as above, and also none of the string, number, object and array limits the file lists, depth ≤ 5, properties ≤ 100 | nothing | never | `azure-openai.md`, "What a request can do" |
| A1, `json_schema_strict: omit` or `false` | `response_format` `json_schema`, the schema as it is | nothing (the accepted keywords are not published) | never | `mistral.md`, `kimi.md`, `aleph-alpha.md`, `lm-studio.md` |
| A1, `json_schema_strict: true` (0.2) | `response_format` `json_schema`, the schema as it is, `strict: true`; with `tool_strict: true` also `strict: true` on every tool | nothing | never | `mistral.md`, "What a request can do" (rule 5, G351) |
| A1, `structured_output: emulated` | none | | always | `grok.md`, `stackit.md`, `lighton.md`, the customer-run three |
| A2 | `output_config.format` | `minimum`, `maximum`, `multipleOf`, `minLength`, `maxLength`, `maxItems`, `minItems` above 1, `uniqueItems`; `oneOf` is written as `anyOf`; `not` is taken out | the schema is recursive, has an external `$ref`, a non-scalar `enum` value, or an object that is not closed (G110) | `anthropic.md`, "What a request can do", "Structured output" |
| A3 | the field of `structured_output_field` | nothing: unsupported keywords are ignored by the provider, not refused | never; a schema too large or too deep is the provider's 400, `rejected` | `gemini.md`, "Schema dialect" |
| A4 | `response_format` `json_object` with a schema | `minimum`, `maximum`, `minItems`, `maxItems`, `minLength`, `maxLength`, `uniqueItems`, a `format` other than `date-time`, `uuid`, `date`, `time`; `oneOf` is written as `anyOf`; `not` is taken out | the schema uses `allOf`, an object has no required property, a `pattern` holds `^`, `$`, `?=` or `?!`, or the request also has tools | `cohere.md`, "Structured output: schema rules" |
| A5, `json_schema_strict: when_fits`, `strict_subset: standard` | `text.format` `json_schema`, the schema as it is; `strict: true` when it fits the allow-list of `OpenAiCompatible\StrictSubset` (standard, with `minLength` and `maxLength` added, G173), else `strict: false`. The same test, per tool, for `strict` on a function tool (`tool_strict: when_fits`) | nothing | never | `openai.md`, "Structured output on Responses" |
| A5, `strict_subset: narrow` | as above with the narrow subset; the `azure-openai` entry writes `strict: false` on every tool (`tool_strict: false`): strict tools need parallel calls off | nothing | never | `azure-openai.md`, "The Responses format", 2 and 7 |
| A5, `json_schema_strict: omit`, `tool_strict: omit` | `text.format` `json_schema` without `strict`; tools without `strict`. The provider enforces its own subset on tool arguments ("implicitly always `true`") and ignores the keywords it does not enforce; the base checks the answer in full | nothing | never | `grok.md`, "Structured output: the schema subset"; "The Responses format", 1 |

Not guaranteed even with a schema (`overview.md` 3.6): the base's check covers it, also an answer wrapped in a code
fence (G51).

**A forced tool call as the route to a structured answer** is the loop's choice (G16), not an adapter's: no shipped
preset emulates structured output through a forced call.

---

## 6. Capabilities per adapter and per preset

### 6.1 The defaults of each format

| Capability | A1 | A2 | A3 | A4 | A5 |
|---|---|---|---|---|---|
| Tool calling | native | native | native | native | native |
| Forced tool call | native | native | native | emulated | native (`emulated` is outside its list, 4.4.1) |
| Parallel tool calls | native | native | native | native | native |
| Single tool call (0.2) | none | native | none | none | native |
| Structured output | native | native | native | native | native |
| Tools with structured output | emulated | native | emulated | emulated | emulated (not confirmed by two of its three files) |
| Streaming | native | native | native | native | native |
| Model listing | native | native | native | native | native |
| Temperature | accepted | accepted | accepted | accepted | accepted |
| Context length | not known without a request | same | same | same | same |

The context length is null for every shipped preset (G27). The model list gives it per model where the provider tells
it (section 10).

### 6.2 Per preset entry

N native, E emulated, – none. A star means **until checked**: the provider file does not confirm it.

| Entry | Tools | Forced | Parallel | Structured | Tools + structured | Streaming | Model list | Temperature |
|---|---|---|---|---|---|---|---|---|
| `openai`, `openai-eu` (A5) | N | N | N | N | E* | N | N | accepted* |
| `azure-openai` (A5) | N | N | N* per deployment | N* per deployment | E* | N | –* | accepted* |
| `grok` (A5) | N | N | N | N | N | N | N | accepted |
| `kimi`, `kimi-cn` | N | E; – on the three deprecated models (G282) | N | N | E | N | N | not accepted |
| `stackit` | N | –* | –* | E* | E | E* | N | accepted |
| `aleph-alpha` | N* per installation | N | –* | N* per installation | E | N | N | accepted |
| `lighton` | –* | – | – | E | – | N | N* | accepted |
| `lm-studio` | N* per model | – | N | N* per model | E | N | N | accepted |
| `mistral`, `mistral-eu` | N | N | N | N | E | N | N | accepted |
| `silo-ai` | N* | –* | – | E* | E | E* | N | accepted |
| `pleias` | – | – | – | E | – | E* | N* | accepted |
| `kyutai`, `openai-compatible` | N* | –* | –* | E* | E | E* | N* | accepted |
| `claude` | N | N; – on the six named models | N | N | N | N | N | not accepted |
| `gemini` | N | N | N | N | E | N | N | accepted |
| `vertex-ai`, `vertex-ai-eu` | N | N | N | N | E* | N | – | accepted |
| `cohere` | N | E | N | N | E | N | N | accepted |

One call at most (`singleToolCall`, 0.2, LG-35; not a column above): N for `claude`, `openai`, `openai-eu`, `azure-openai`,
`grok`, `mistral` and `mistral-eu` (the switch is sent); N without a switch where parallel calls are none (`stackit`,
`aleph-alpha`, `silo-ai`, `kyutai`, `openai-compatible`: nothing is sent); none for `kimi`,
`kimi-cn`, `lm-studio`, `gemini`, `vertex-ai`, `vertex-ai-eu` and `cohere` (no switch documented, or not confirmed), and for `lighton` and `pleias`, which call no tools.
`azure-openai`: the o-series and some named models have no parallel calls (`azure-openai.md`); a host sets
`parallel_tool_calls: none` for those deployments in a `ModelOverride`, and the field is then not sent to them.

Evidence for the cells that are not a format default:

| Cell | Source |
|---|---|
| `kimi` forced E | `kimi.md`, "What a request can do": a named function returns 400 with thinking on; `required` with one tool is the documented way; `required` returns an error on the three deprecated models, so none there (G282) |
| `stackit` forced, parallel, structured, streaming | `stackit.md`, same section: mentioned on no page |
| `aleph-alpha` parallel | `aleph-alpha.md`: not confirmed; every example reads one call |
| `lighton` tools | `lighton.md`: only the older form is documented |
| `lm-studio` forced | `lm-studio.md`: `required` on one engine only, a named function not documented |
| `silo-ai` parallel | `silo-ai.md`: the Poro 2 template refuses more than one call |
| `pleias` tools | `pleias.md`: not documented for any model; the chat template has no tools part |
| `azure-openai` model list | `azure-openai.md`: what the list returns is not confirmed, and a request's model is a deployment name |
| `vertex-ai` model list | `gemini.md`: only a catalogue list on another path version |
| `vertex-ai` tools + structured | `gemini.md`: one guide says it can be combined, with no model list |
| `cohere` forced, tools + structured | `cohere.md`, "What a request can do" |
| `claude` forced | `anthropic.md`, "What a request can do" |
| `openai`, `azure-openai` tools, forced | `openai.md`, `azure-openai.md`, "The Responses format": function tools and `tool_choice` with a named function are documented on this format; no model is named on which they fail there (G180) |
| `openai`, `azure-openai` tools + structured | `openai.md`, "Structured output on Responses": the guide tells the reader to choose one; not confirmed either way. `azure-openai.md`: not stated. Emulated until checked (6.3) |
| `openai`, `azure-openai` temperature | `openai.md`, "Not confirmed": whether reasoning models refuse it; `azure-openai.md`, "The Responses format", 2: two statements that disagree |
| `azure-openai` parallel, structured | `azure-openai.md`, "The Responses format", 2 and 7: per model, and the model is a deployment name |
| `grok` structured, tools + structured | `grok.md`, "The Responses format", 1: `text.format` with a schema, and the guide's example sends tools with it |

### 6.3 The rule for "until checked"

Where no provider file confirms a capability, the shipped preset reports the value that cannot fail (decision G70):

| Capability | Reported | Why it cannot fail |
|---|---|---|
| Structured output | emulated | text in, the same check |
| Tools with structured output | emulated | works wherever tools work |
| Streaming | emulated | one plain request |
| Forced tool call | none | the loop takes the structured route instead (G16) |
| Parallel tool calls | none | a caller that expects one call is not surprised; several calls that still arrive are returned |
| Model listing | native where a file names the path, else as the format | a failed list is one error on a settings screen |
| Tool calling | native | there is no safe value; `none` only where a file gives evidence against |

The connection check (LG-23) probes the **native** route for every starred capability, whatever the preset reports. A
host that sees "yes" builds its gateway from `$preset->withAdapterOptions(['streaming' => 'native'])`. The library
keeps no result of a check (LR-01).

---

## 7. Providers without a hosted text chat API

Decision G9 gives each a named preset that asks for the address of the customer's own server. All are A1 entries with
`BaseUrlRule::CustomerMust` (LM Studio: `CustomerMay`), the credential kinds `none` and `bearer_key`, and the data
location "at the customer". Each description is one plain sentence; the models are suggestions in that sentence, never
a list in code (G34).

| Entry | What the description says | What it asks | Source |
|---|---|---|---|
| `aleph-alpha` | PhariaAI runs on your own cluster; give the address of its inference API exactly as your administrator gave it, with or without `/v1`. A hosted access exists by invitation only, at an address sent by mail. Any model your administrator enabled for chat. | base URL (required); a bearer token (required: `bearer_key` only) | `aleph-alpha.md`, "Reaching it", "Signing in" |
| `silo-ai` | A Silo AI open model that you run yourself on a server that speaks the OpenAI chat-completions format, for example vLLM. Silo AI and AMD offer no hosted chat API. Suggested: `LumiOpen/Llama-Poro-2-8B-Instruct`, `LumiOpen/Llama-Poro-2-70B-Instruct`, `LumiOpen/Llama-Poro-2-8B-Long-Instruct`, `LumiOpen/Poro-34B-chat`. Viking is published as base models only and is not a chat model. | base URL; an optional key | `silo-ai.md`, "For the preset" |
| `pleias` | A Pleias open model that you run yourself behind an OpenAI-compatible server. Pleias offers no hosted chat API. Works through a chat request: `PleIAs/Baguettotron`, `PleIAs/baguettotron-600m`, `PleIAs/Baguettotron-MoE`, `PleIAs/Monad` (one turn), `PleIAs/Pleias-SLM-RAG`. They are trained without a system message, do not call tools, and have a window of about 2,000 tokens. The Pleias-RAG models have no chat template and do not work here. | base URL; an optional key | `pleias.md`, "What works through a plain chat request" |
| `kyutai` (G62) | A text chat model of your own choice that you run on a server that speaks the OpenAI chat-completions format. Kyutai offers no hosted API and publishes no chat model: its Helium text models do not follow instructions, and its other models are for speech. **No model is suggested.** | base URL; an optional key | `kyutai.md`, "For the preset" |
| `lm-studio` | LM Studio on your own machine; start its local server and give its address. Any chat model you downloaded in it. The first request to a model that is not loaded takes longer. | base URL (default `http://localhost:1234/v1`, may be replaced); an optional token | `lm-studio.md`, "Reaching it", "Signing in", "Limits and shapes" |
| `azure-openai`, labelled "Microsoft Copilot / Azure OpenAI" | Connects Azure OpenAI. Microsoft Copilot has no model API: its Chat API answers from an organisation's Microsoft 365 content, with no model choice and no custom tools. | section 9 | `azure-openai.md`, "Microsoft Copilot" |

`kyutai` holds the same options as `openai-compatible`; it differs in its id, label and description. It is kept
because G3 says no provider is dropped without the owner's word.

Two cautions the descriptions carry, from the files: an installation can forward a model to another provider
(`aleph-alpha.md`, "Data"; `lighton.md`, "Data"), and an address the customer gives may be a third party's service
(`kyutai.md`, "Data").

---

## 8. The preset catalogue

Decision G60 asks for `Preset\Presets`. Its shape (decision G75):

`final readonly class Preset\Presets` — only static methods, a private constructor, no state: every call builds its
values anew.

| Method | Gives |
|---|---|
| `Presets::all(): list<Preset>` | every shipped entry, in the order of section 9 |
| `Presets::find(string $id): ?Preset` | the entry with this id, or null |
| `Presets::ids(): list<string>` | the ids, in the same order |

An **entry** is a `Preset` value, nothing more. What a "choose a provider" screen needs is on it: `id`, `label`,
`description`, `fields` (each with its label, whether it is required, and its pattern), `credentialKinds`, `keyHeader`,
`baseUrlRule`, `defaultBaseUrl`, `dataLocation` with its source, `sendsNoStoreOption`, `storageNote` with its source.

Each entry is written in its own file `src/Preset/Catalogue/<Name>.php`: a `final readonly` class with one static
method `preset(): Preset` and no logic. `Presets::all()` calls them in order. Provider names may stand in these files
and in `Presets.php` (G58: preset data).

A project's own presets are not in the catalogue (G60). The names `Presets::all()` and `Presets::find()` are the ones
the README already uses as placeholders; they are now final.

---

## 9. The preset entries

Twenty-one entries for the fifteen providers and "other" (decision G73). A provider has more than one entry where one
address cannot state its data location truthfully (LR-19): an EU address the provider documents, a second host under
another company, or a second way in.

Columns: **Base URL** with its rule (F fixed, M the customer may replace it, C the customer must give it).
**Credentials** are kinds of `CredentialKind`; all four exist since LG-06. **Fields** are settings, never secrets.
**Options** list only what differs from the defaults of 2.2, 2.3 and section 4.

| # | Id | Label | Adapter | Base URL | Credentials | Fields | Options |
|---|---|---|---|---|---|---|---|
| 1 | `openai` | OpenAI Platform (ChatGPT) | A5 | `https://api.openai.com/v1` F | `bearer_key` | `organization` (header `OpenAI-Organization`), `project` (header `OpenAI-Project`); both optional, pattern `[A-Za-z0-9_-]{1,128}` (G301) | `max_output_tokens_minimum: 16` (4.4.1) |
| 2 | `openai-eu` | OpenAI Platform (ChatGPT), Europe | as 1 | `https://eu.api.openai.com/v1` F | as 1 | as 1 | as 1 |
| 3 | `claude` | Claude (Anthropic) | A2 | `https://api.anthropic.com` F | `bearer_key`, `header_key` in `x-api-key` | `workspace_id` (header `anthropic-workspace-id`, optional, pattern `wrkspc_[A-Za-z0-9_-]+`) | `api_version: 2026-10-21`, `default_max_output_tokens: 16000`, `temperature: not_accepted`; overrides for the six models (5.4) |
| 4 | `gemini` | Gemini (Gemini API) | A3 | `https://generativelanguage.googleapis.com/v1beta` F | `header_key` in `x-goog-api-key` | none | `store_field: false` |
| 5 | `vertex-ai` | Gemini (Google Cloud / Vertex AI) | A3 | `https://{location}-aiplatform.googleapis.com/v1/projects/{project}/locations/{location}/publishers/google` M | `bearer_token` | `project` (pattern `[A-Za-z0-9._-]+`), `location` (pattern `[a-z]+-[a-z]+[0-9]+`) | `model_listing: none`, `tools_with_structured_output: emulated` |
| 6 | `vertex-ai-eu` | Gemini (Google Cloud / Vertex AI), EU multi-region | A3 | `https://aiplatform.eu.rep.googleapis.com/v1/projects/{project}/locations/eu/publishers/google` F | `bearer_token` | `project` (required) | as 5 |
| 7 | `azure-openai` | Microsoft Copilot / Azure OpenAI | A5 | `https://{resource}.openai.azure.com/openai/v1` M | `header_key` in `api-key`, `bearer_key`, `bearer_token` | `resource` (pattern `[A-Za-z0-9-]+`) | `tool_strict: false`, `strict_subset: narrow`, `model_listing: none` (4.4.1) |
| 8 | `cohere` | Cohere | A4 | `https://api.cohere.com` M | `bearer_key` | none | none |
| 9 | `aleph-alpha` | Aleph Alpha (PhariaAI) | A1 | C | `bearer_key` | none | `max_tokens_field: max_tokens`, `system_messages: joined`, `assistant_content_without_text: empty_string`, `finish_content_filter: unknown`, `parallel_tool_calls: none`, `models_path: /model-settings`, `model_id_field: name` |
| 10 | `silo-ai` | Silo AI (AMD) | A1 | C | `none`, `bearer_key` | none | `max_tokens_field: max_tokens`, `named_tool_choice: unsupported`, `parallel_tool_calls: none`, `structured_output: emulated`, `streaming: emulated`, `stream_usage: unasked` |
| 11 | `lighton` | LightOn (Paradigm) | A1 | `https://paradigm.lighton.ai/api/v3` M | `bearer_key` | none | `max_tokens_field: max_tokens`, `tool_calling: none`, `structured_output: emulated`, `stream_usage: unasked`, `models_path: /instance/models`, `model_id_field: technical_name` |
| 12 | `pleias` | Pleias | A1 | C | `none`, `bearer_key` | none | `max_tokens_field: max_tokens`, `tool_calling: none`, `structured_output: emulated`, `streaming: emulated`, `stream_usage: unasked`, `inline_reasoning: strip` |
| 13 | `mistral` | Mistral | A1 | `https://api.mistral.ai/v1` F | `bearer_key` | none | `max_tokens_field: max_tokens`, `required_word: any`, `tool_result_name: true`, `reasoning_carrier: content_entries`, `stream_usage: unasked`, `single_tool_call: native` (0.2, `mistral.md`: `parallel_tool_calls`, default `true`; `false` "forces single tool calling") |
| 14 | `mistral-eu` | Mistral, Europe | A1 | `https://api.eu.mistral.ai/v1` F | as 13 | none | as 13 |
| 15 | `kyutai` | Kyutai | A1 | C | `none`, `bearer_key` | none | as 21 |
| 16 | `stackit` | STACKIT | A1 | `https://api.openai-compat.model-serving.eu01.onstackit.cloud/v1` F | `bearer_key` | none | `named_tool_choice: unsupported`, `parallel_tool_calls: none`, `structured_output: emulated`, `streaming: emulated`, `stream_usage: unasked` |
| 17 | `grok` | Grok (xAI) | A5 | `https://api.x.ai/v1` F | `bearer_key` | none | `tool_strict: omit`, `json_schema_strict: omit`, `tools_with_structured_output: native` (4.4.1) |
| 18 | `kimi` | Kimi (Moonshot AI), international | A1 | `https://api.moonshot.ai/v1` F | `bearer_key` | none | `temperature: not_accepted`, `named_tool_choice: required_single`, `tool_strict: false`, `json_schema_strict: false`, `assistant_content_without_text: empty_string`, `reasoning_carrier: message_field`, `stream_end: done_line` (G280); overrides `forced_tool_call: none` for `kimi-k2.6`, `kimi-k2.7-code`, `kimi-k2.7-code-highspeed` (G282) |
| 19 | `kimi-cn` | Kimi (Moonshot AI), mainland China | A1 | `https://api.moonshot.cn/v1` F | `bearer_key` | none | as 18 |
| 20 | `lm-studio` | LM Studio | A1 | `http://localhost:1234/v1` M | `none`, `bearer_key` | none | `max_tokens_field: max_tokens`, `named_tool_choice: unsupported` |
| 21 | `openai-compatible` | Other, OpenAI-compatible | A1 | C | `none`, `bearer_key` | none | `max_tokens_field: max_tokens`, `named_tool_choice: unsupported`, `parallel_tool_calls: none`, `structured_output: emulated`, `streaming: emulated`, `stream_usage: unasked` |

Notes on the table:

1. **Base URLs and decision G43.** Every placeholder in a host is followed by a fixed domain of two labels or more
   (`openai.azure.com`, `googleapis.com`). A field that fills a placeholder is not marked required where the customer
   may give a whole base URL instead (`azure-openai`: the second documented host `<resource>.services.ai.azure.com`;
   `vertex-ai`: the `global` and `us` endpoints). Without a base URL and without the setting, the factory answers
   `not_configured`, as built.
2. **`cohere` is M** because a Model Vault is called at the vault's own address with the same key and the same paths
   (`cohere.md`, "Reaching it").
3. **`max_tokens_field: max_tokens` on the customer-run entries**: the field the serving documents of those providers
   show (`silo-ai.md`, "Limits and shapes"; `pleias.md`, "What makes these models unlike…"; `lm-studio.md`). For
   `kyutai` and `openai-compatible` nothing is documented: **not confirmed**.
4. **`stream_usage: unasked`** where the field `stream_options` is on no page of the provider or the pages disagree
   (`stackit.md`, `lighton.md`, `mistral.md`). A stream may then report no usage; the adapter's test says so with
   `reportsUsage()`.
5. **No US entries.** OpenAI, Mistral and Grok document a US address (`overview.md` 3.12). They are not shipped; a
   project builds its own preset (G34).
6. **A Google Cloud API key** for Vertex AI is documented "for testing" and its header is known from a search summary
   only (`gemini.md`, "Signing in"). It is not a credential kind of entries 5 and 6.
7. **Credentials that stop by date** (`overview.md` 3.2) need nothing in a preset: an expired key is
   `credentials_rejected`. The description of `aleph-alpha` says that a key of the hosted access ends after 30 days.
8. **The model** is not a preset field: it is the `model` of the request, free text (G18). For `azure-openai` the
   description says it is the deployment name.
9. **The A5 entries** (`openai`, `openai-eu`, `azure-openai`, `grok`) have no `store_field`: A5 sends `store: false`
   on every request (4.4.2), so `sendsNoStoreOption` is true for all four. For `azure-openai` the description says
   that the resource must be in a region that offers the Responses format (`azure-openai.md`, "The Responses format",
   1: 32 regions are listed; what another region answers is not stated).

---

## 10. Model lists

LR-05.3. `AbstractAdapter` refuses a request whose address does not start with the gateway's base URL (G44). So a list
on **another host or outside the base path cannot be reached**, and that is how LR-29 is kept: the list is then "none",
never a second address.

Every list is one request with the largest page the provider documents. A provider that has more models than one page
gives only the first page; this is a recorded limit. An unknown field never breaks a list; an entry without a usable
id is skipped.

A1 reads `{"data":[…]}`, `{"models":[…]}` or a bare list. Per entry: the id from `model_id_field`; the name from
`name` or `display_name`; the context length from the first of `context_length`, `max_context_length`,
`max_context_size`; the aliases from `aliases`; deprecated when `deprecation` or `shutdown_date` is set or
`is_deprecated` is true. An entry that says `chat: false`, `enabled: false` or `status: "unavailable"` is left out.
So is an entry whose `capabilities.completion_chat` is exactly `false` (G320).

| Entry | Request | Shape | What it reports | Source |
|---|---|---|---|---|
| `openai` | `GET /models` (A5, 4.4.7) | `data[]` with `id` | ids only | `openai.md`, "What a request can do" |
| `azure-openai` | none | | the endpoint exists, but whether it lists deployments is **not confirmed** | `azure-openai.md` |
| `grok` | `GET /models` (A5, 4.4.7) | `data[]` | context length, aliases | `grok.md`, "Model list endpoints" |
| `kimi`, `kimi-cn` | `GET /models` | `data[]` | context length | `kimi.md`, "The model list" |
| `mistral`, `mistral-eu` | `GET /models` | `data[]` (the page's example shows a bare list; both are read) | context length, aliases, deprecation | `mistral.md`, "What a request can do" |
| `stackit` | `GET /models` | **not confirmed** (not shown) | ids | `stackit.md` |
| `aleph-alpha` | `GET /model-settings` | own shape; `name` is the id | context length; only entries with `chat: true` | `aleph-alpha.md`, "What a request can do" |
| `lighton` | `GET /instance/models` | a bare list; `technical_name` is the id | ids; **not confirmed** that it is what chat accepts | `lighton.md`, "What a request can do" |
| `lm-studio` | `GET /models` | **not confirmed** (not shown) | ids. The richer `/api/v1/models` is outside the base URL `…/v1` and is not reached. | `lm-studio.md`, "The model lists" |
| `silo-ai`, `pleias`, `kyutai`, `openai-compatible` | `GET /models` | the customer's server | ids; **not confirmed** | `silo-ai.md`; `pleias.md`; `kyutai.md` |
| `claude` | `GET /v1/models?limit=1000` | `data[]` with `id`, `display_name`, `max_input_tokens` | context length; paged, one page read | `anthropic.md`, "What a request can do" |
| `gemini` | `GET /models?pageSize=1000` | `models[]` with `name` (`models/{id}`), `inputTokenLimit`, `supportedGenerationMethods` | the id without `models/`; context length; only entries that support `generateContent` | `gemini.md`, same |
| `vertex-ai`, `vertex-ai-eu` | none | | only a catalogue on another path version, not what the credentials may call | `gemini.md`, same |
| `cohere` | `GET /v1/models?endpoint=chat&page_size=1000` | `models[]` with `name`, `context_length`, `is_deprecated` | context length. The path is `/v1` beside chat at `/v2`: both are under the base URL `https://api.cohere.com`. An entry whose `endpoints` name endpoints but not `chat` is left out (G321). | `cohere.md`, same |

No list reports structured-output support (except Claude's) or parallel calls (`overview.md` 3.10); `ModelInfo` has no
field for them and gains none.

---

## 11. Data location and the option not to store

`dataLocation` is the provider's own statement, shortened, with `dataLocationSource` as its link. "Not stated" is a
valid value. `storageNote` is 5.5. The exact wording is written in LG-18 to LG-21 from the "Data" section of each file;
a quote that carries weight is compared with the page first (`overview.md` 5).

| Entry | `dataLocation` (the substance) | Sends a no-store option | `storageNote` (the substance) | Source |
|---|---|---|---|---|
| `openai` | no region promised on this address | yes: `store: false` on every request (A5) | kept up to 30 days for abuse monitoring whatever `store` says, unless the account has Zero Data Retention or Modified Abuse Monitoring, both by the provider's approval; the structured-output schema counts as system data | `openai.md`, "Data"; "The Responses format", "Data on this endpoint" |
| `openai-eu` | Europe (EEA and Switzerland), with a key of a project created for that region; newer models cost 10% more | yes | as above | same |
| `claude` | "us" or "global" only; no EU-only option | no | no request option; deleted within 30 days (condensed reading); zero data retention per organisation through sales; a schema is cached up to 24 hours | `anthropic.md`, "Data" |
| `gemini` | no region can be chosen and none is promised | yes: `store: false`, for developer logs only | abuse monitoring keeps prompts with no opt-out described; the unpaid tier is used for training | `gemini.md`, "Data" |
| `vertex-ai` | the region the customer chose | no | caching is on by default and is switched off per project; flagged prompts may be logged | same |
| `vertex-ai-eu` | the EU multi-region: machine-learning processing stays in EU member states | no | as above | same |
| `azure-openai` | set by the deployment type: Global, Data Zone or Regional; nothing in a request selects it | yes: `store: false` on every request (A5); it does not cover abuse monitoring ("isn't a blanket guarantee of zero retention") | abuse monitoring may store sampled prompts and answers for human review in the resource's geography, for a number of days not stated; the opt-out (modified abuse monitoring) is by application, and is not available for models first made available on or after 15 January 2027 (page revision of 15 December 2026, which replaced the 1 November 2026 cut-off); for some use cases requests without a per-end-user safety identifier are blocked (G170, open) | `azure-openai.md`, "Data"; "The Responses format", 2 and 6 |
| `cohere` | not stated in the documentation; the sub-processor list gives "USA"; a Model Vault runs in the region the customer picked | no | logs deleted after 30 days; zero data retention for approved enterprise customers; a training opt-out in the dashboard, its default not confirmed | `cohere.md`, "Data" |
| `aleph-alpha` | in the customer's own installation; an administrator can forward a model elsewhere; the hosted access by invitation: not stated | no | nothing to send; logging is the customer's | `aleph-alpha.md`, "Data" |
| `silo-ai`, `pleias` | at the customer | no | nothing to send | `silo-ai.md`, `pleias.md`, "Data" |
| `kyutai`, `openai-compatible` | wherever the address the customer gave points to | no | nothing to send; the server is the customer's choice | `kyutai.md`, "Data" |
| `lighton` | LightOn-run: "hosted within the European Union", provider and country not named; an "External" model is served elsewhere; on-premises: the customer's | no | stateless by its terms; training only if the customer asks in writing | `lighton.md`, "Data" |
| `mistral` | "Mistral does not commit to a specific inference location" on this address | no | zero data retention on request, pay-as-you-go only; the free mode may be used for training unless switched off | `mistral.md`, "Data" |
| `mistral-eu` | data centres in EU and EFTA countries; 1.1 times the price; the account data is not regional | no | as above | same |
| `stackit` | region `eu01`, which the platform's region page places in Germany; no page of the service itself names the country | no | "We do not store any customer data from the requests." | `stackit.md`, "Data" |
| `grok` | "the processing location is not guaranteed"; no EU address is documented | yes: `store: false` on every request (A5); it only keeps the response from being stored for later retrieval | every request and answer is stored 30 days for abuse auditing, also with `store: false`; only Zero Data Retention, a team setting made by a team admin in the console, ends that storage | `grok.md`, "Data"; "The Responses format", 7 |
| `kimi` | not stated by the provider; terms under Singapore law; no statement of processing in the EU | no | zero data retention only as an enterprise arrangement; training is not documented as off by default | `kimi.md`, "Data" |
| `kimi-cn` | not stated for the API; personal information is stored in the People's Republic of China; another company and another law than `kimi` | no | the pages disagree on training | same |
| `lm-studio` | on the customer's own machine | no | nothing to send; the local log shows requests | `lm-studio.md`, "Data" |

A gateway built from `kimi` never sends a request to the host of `kimi-cn`, and the other way round: the base URL is
fixed per entry and a 401 changes nothing (LR-29; `kimi.md`, "Two platforms, two hosts").

---

## 12. Requirement → where the map meets it

| Requirement | Where |
|---|---|
| LR-18 the fifteen, each a named preset | section 9: every provider of G3 has one entry or more |
| LR-19 what a preset names | sections 8, 9 and 11; `storageNote` (5.5) |
| LR-20 one adapter per format | 1.2: five adapters; A5 serves four entries of three providers (section 3, 4.4) |
| LR-21 "other, OpenAI-compatible" | entry 21 |
| LR-22 providers without a hosted chat API | section 7 |
| LR-23 a new provider is a preset; a new format is one adapter | section 2: every dialect difference is an option or tolerant reading; `ModelOverride` and `withAdapterOptions()` (5.4, 5.5); A5 needs no change to the interface once 5.1 exists |
| LR-24 sign-in methods | section 9, column Credentials: bearer key, a key in the provider's header, a resource address with a deployment name (Azure: base URL and model), a Google Cloud project and region with a token from the supplier, a Microsoft Entra token, no key. The API version of Azure is not sent: the v1 form does not ask for one (G65). |
| LR-27 the connection check | 6.3: it probes the native route of every "until checked" capability; 5.6: a sign-in that fails with a 400 is reported with its status |
| LR-31 the option not to store | 5.7 and section 11; A5 sends `store: false` always, with no option (4.4.2) |
| LR-01, LR-09 no state | 1.1 (stateful APIs not built); 3.2; 4.4.2 (never `previous_response_id`, `conversation`, `background`, `item_reference`; the whole transcript every time, each held by a test); 5.1 and 4.4.4 (the opaque data travels with the caller's messages) |
| LR-04 no provider format in the contract | 5.1, with its reading (G66); option names and enum cases in sections 2 and 5 hold no provider name |
| LR-06, LR-08 request values | 5.3 |
| LR-07 the answer | 5.1 (reasoning is not answer text), 5.2, 5.9 |
| LR-10, LR-11 capabilities, emulation | section 6; 5.3 (temperature); 5.4 (per model) |
| LR-13 text only | reasoning, images and audio are not surfaced; 5.1 |
| LR-14, LR-15 the tool loop | 5.1 (`toMessage()` carries the part). For LG-22: every tool call of an answer gets a tool message before the next request, also when a limit stops the loop halfway (`kimi.md`, "The shape of a tool call…"; `anthropic.md`, same). |
| LR-17 garbled calls | 2.1; 4.3; a tool call that failed to parse and came back as text stays text (`lm-studio.md`) |
| LR-25 short-lived tokens | entries 5, 6, 7: `bearer_token` from the caller's supplier |
| LR-29 never another host | section 10 (a list elsewhere is "none"); section 9 (fixed hosts, two Kimi entries) |
| LR-32, LR-34 reasons and retries | 5.6 |

---

## 13. What a provider file says that this map does not place

| Finding | File | Why it is not placed |
|---|---|---|
| Two oddly named endpoints (`/v1/decisions`, `/v1/systemone`) | `lm-studio.md`, "Reaching it"; `overview.md` 5 | Not chat endpoints; nothing here names or uses them. They must be compared with the pages before any document does. |
| A tool result as `document` blocks, with citations | `cohere.md`, "The shape of a tool call…" | The contract has text results only (G10). |
| Tool names are normalised by the server | `lm-studio.md`, "Limits and shapes" | Whether the returned name is the original is not confirmed. A name that does not match is the loop's "unknown tool" (LR-17). |
| A stream is closed after 10 minutes without activity | `mistral.md`, "What a request can do" | The caller's timeout decides (G26). |
| A first request to a model that is not loaded takes longer; two presets on one server unload each other's model | `lm-studio.md`, "Limits and shapes" | A matter of the caller's timeout; in the description of the entry. |
| The Poro 2 chat template writes a fixed date into every system header | `silo-ai.md`, "Limits and shapes" | A matter of the caller's prompt. |
| Workload identity federation as a sign-in | `openai.md`, `anthropic.md`, "Signing in" | The token it yields is sent as a bearer; a host can supply it. No entry lists `bearer_token` for these two; a host that wants it builds its own preset. |
| Routing headers of AMD AI Workbench (`x-ai-eg-backend`, `x-ai-eg-model`) | `silo-ai.md`, "What Silo AI and AMD document…" | Optional and specific to one gateway product; not a field of `silo-ai`. |
| `x-zero-data-retention` on every answer | `grok.md`, "Reaching it" | An answer header; the host sees it in the attempt report (LR-30). |
| Statuses 203 for a model list | `silo-ai.md` | Already an answer for the adapter base: any status of 200 to 299. |
| The `inference_geo` field | `anthropic.md`, "Data" | "us" or "global" only, at another price; not an EU option. Not sent. |
| `safety_identifier`: a stable per-end-user id; at Azure "for some use cases … the system blocks requests without" one | `azure-openai.md`, "The Responses format", 2; also `openai.md`, `grok.md` | LR-01 and LR-06 have no such field. Not sent; decision G170 (open). A blocked request comes back as the provider's refusal, `rejected` with its code. |
| `content_filters` on an Azure response | `azure-openai.md`, "The Responses format", 5 | Read past; a withheld answer is `incomplete` with `content_filter` (4.4.3). |
| The Astra "misalignment-enforcement" code that ends a "session" | `azure-openai.md`, "The Responses format", 5 | Where it appears is not stated; a response that carries it is read by the rules of 4.4.3 and 4.4.6. |
| `x-zero-data-retention`, and that `search_parameters` defaults to `on` where it is sent | `grok.md`, "The Responses format", 6 and 7 | The header is in the attempt report (LR-30); `search_parameters` is never sent, and no page says a request without it searches (not confirmed). |
| A page that addresses a coding agent with instructions | `grok.md`, "The Responses format" | Recorded there as data; not followed. |
