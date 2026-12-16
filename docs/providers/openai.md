# OpenAI Platform (ChatGPT)

Read on 2026-11-27. Hosted text chat API: yes. The section "The Responses format", and the corrections marked
"(corrected 2026-12-16)", were read on 2026-12-16.

Every fact below was read on 2026-11-27 on the page linked next to it, unless it says otherwise. Only OpenAI's own pages were used. Long pages
were read in parts; where a part could not be read the cell says "not confirmed". Model names are written as the
pages give them. All examples are synthetic.

Short names for the pages:

- [REF-CREATE]: https://developers.openai.com/api/reference/resources/chat/subresources/completions/methods/create
- [REF-CHAT]: https://developers.openai.com/api/reference/resources/chat
- [REF-OVERVIEW]: https://developers.openai.com/api/reference/overview
- [REF-MODELS]: https://developers.openai.com/api/reference/resources/models/methods/list
- [G-MIGRATE]: https://developers.openai.com/api/docs/guides/migrate-to-responses
- [G-STRUCT]: https://developers.openai.com/api/docs/guides/structured-outputs.md
- [G-FUNC]: https://developers.openai.com/api/docs/guides/function-calling
- [G-REASON]: https://developers.openai.com/api/docs/guides/reasoning
- [G-TEXT]: https://developers.openai.com/api/docs/guides/text
- [G-ERRORS]: https://developers.openai.com/api/docs/guides/error-codes
- [G-RATE]: https://developers.openai.com/api/docs/guides/rate-limits
- [G-DATA]: https://developers.openai.com/api/docs/guides/your-data
- [G-RESIDENCY]: https://developers.openai.com/api/docs/guides/data-residency

## Which API OpenAI recommends, and what it means for this library

- OpenAI recommends the Responses API (`POST /v1/responses`) over Chat Completions. "While Chat Completions remains
  supported, Responses is recommended for all new projects." [G-MIGRATE]. The Chat Completions reference page carries
  the same advice [REF-CREATE], and the text guide calls Chat Completions "the older Chat Completions API" [G-TEXT].
- Chat Completions is not marked deprecated and no end date is given on the pages read [G-MIGRATE]. (The Assistants
  API, a different API, was shut down on 2026-08-26 [G-MIGRATE].)
- **Tool calling on Chat Completions no longer works on OpenAI's newest models.** [G-MIGRATE] says: "Starting with
  GPT-5.4, Chat Completions does not support tool calling with `reasoning_effort` values other than `none`", and that
  GPT-6 Astra and GPT-6.1 Sol "require the Responses API for tool calling". [G-REASON] repeats it: "Chat Completions
  does not support function calling with GPT-6 Astra or GPT-6.1 Sol." [G-REASON] also says that on GPT-6 Astra, and
  on GPT-6.2 Astra and GPT-6.2 Sol, setting `reasoning_effort` to `none` returns HTTP 400. Read together: on those
  models tool calling through Chat Completions is not available at all.
- The differences between the two APIs [G-MIGRATE]: `messages` in and `choices[].message` out, against `input` in
  and a typed `output` list out; `response_format` against `text.format`; a tool definition nested under a `function`
  key against a flat one; the caller resends the transcript, against optional server-side state
  (`previous_response_id`); different storage defaults (see Data).
- What this means for a library that implements the Chat Completions format because many other servers speak it:
  1. The Chat Completions adapter still reaches OpenAI for plain answers, streaming and structured output, and for
     tool calling on models where the page above does not exclude it.
  2. Tool calling, and so the forced tool call the application relies on, is a per-model capability on this preset,
     not a per-provider one. For the models named above it is absent through this adapter.
  3. Full coverage of OpenAI's newest models with tools needs a second adapter for the Responses format. That is a
     new API format in the sense of LR-20 and LR-23, not preset data.
  4. The Responses format keeps conversation state at the provider when asked (`previous_response_id`) and stores by
     default; an adapter for it would have to send `store: false` and resend the transcript to stay inside LR-01,
     LR-09 and LR-31.

## Reaching it

- Base URL and the chat path: `https://api.openai.com/v1`, chat at `POST /chat/completions`. The reference gives the
  path as `/chat/completions` and its examples use `https://api.openai.com/v1/chat/completions` [REF-CREATE]. No page
  read states the base URL as a sentence; it is taken from the examples [REF-OVERVIEW].
- Regional addresses for projects with data residency: `us.api.openai.com`, `eu.api.openai.com`, `au.`, `jp.`,
  `in.`, `ae.`, `ca.`, `sg.`, `kr.`, `gb.api.openai.com` [G-RESIDENCY]. See Data.
- Hosted by the vendor, run by the customer, or both: hosted by the vendor. No page read describes a way for a
  customer to run these models.
- API format: its own. The Chat Completions format is the one other servers copy ("the OpenAI format"); the Responses
  API is OpenAI's own newer format and the fuller one (see the section above).
- API versions or dated headers a request must send: none. The REST API is `v1` in the path. The answer carries an
  `openai-version` header (the page shows `2020-10-01`); it is a response header, not something to send
  [REF-OVERVIEW]. No beta header is mentioned on the pages read.
- Headers a request sends: `Authorization: Bearer <key>` and `Content-Type: application/json` (the body is
  `application/json`) [REF-OVERVIEW], [REF-CREATE]. Optional: `OpenAI-Organization`, `OpenAI-Project`,
  `X-Client-Request-Id` (ASCII, at most 512 characters, otherwise a 400) [REF-OVERVIEW]. All request headers together
  should stay under 64 KiB [REF-OVERVIEW].
- Headers in an answer worth keeping: `x-request-id` (OpenAI advises logging it), `openai-processing-ms`,
  `openai-organization`, `openai-version`, and the rate-limit headers below [REF-OVERVIEW].
- Compatibility promise: OpenAI may add resources, optional parameters, response properties and stream event types
  without calling it a breaking change [REF-OVERVIEW]. An adapter must ignore fields it does not know.

## Signing in

- Method: HTTP bearer, `Authorization: Bearer <API key>`. A short-lived access token from workload identity
  federation is accepted in the same place [REF-OVERVIEW].
- Organization and project: the headers `OpenAI-Organization` and `OpenAI-Project` say which organization and
  project a request counts for. They are needed for a person in more than one organization or with a legacy user
  key [REF-OVERVIEW].
- What the customer must create at the provider, in plain words: an OpenAI Platform account with an organization, a
  project in it, and an API key for that project. For processing in Europe: a project created with the Europe
  region, which needs OpenAI's sales team to make the organization eligible first, and a key of that project
  [G-RESIDENCY].

## What a request can do

All rows are for Chat Completions.

| | Supported | How (field names) | Link |
|---|---|---|---|
| Tool calling | yes, but not on every model: see "Which API OpenAI recommends" | `tools`: a list of `{"type":"function","function":{"name","description","parameters","strict"}}`; `parameters` is a JSON Schema; `strict` defaults to false. A second tool type `custom` (free-text input) exists. The older `functions` and `function_call` are deprecated. | [REF-CREATE], [G-MIGRATE], [G-REASON] |
| Forced tool call | yes | `tool_choice`: `"none"`, `"auto"`, `"required"`, a named function `{"type":"function","function":{"name":"..."}}`, or `allowed_tools` (a subset with mode `auto` or `required`). Default `none` without tools, `auto` with tools. | [REF-CREATE] |
| Parallel tool calls | yes, on by default | `parallel_tool_calls` (boolean, default true); false means zero or one call. For the snapshot `gpt-4.1-nano-2025-04-14` the guide advises switching it off. With a fine-tuned model, several calls in one turn switch strict mode off for those calls. | [REF-CREATE], [G-FUNC] |
| Structured output with a JSON Schema | yes | `response_format`: `{"type":"json_schema","json_schema":{"name","description","schema","strict"}}`; `strict` defaults to false; `name` follows the tool-name rule. Refused and accepted keywords: see "Structured output: the schema subset". The older `{"type":"json_object"}` gives valid JSON without a schema. | [REF-CREATE], [G-STRUCT] |
| Tools together with structured output | not confirmed | Neither the reference nor the guide says that `response_format` and `tools` can or cannot be sent together. | [REF-CREATE], [G-STRUCT] |
| Streaming | yes, server-sent events | `stream: true`. Each event is a `data:` line with a `chat.completion.chunk` object; the stream ends with `data: [DONE]`. Usage arrives only when `stream_options: {"include_usage": true}` is sent: one extra chunk before `[DONE]` with `usage` filled and an empty `choices` list. | [REF-CREATE], [REF-CHAT] |
| System instructions | a role | A message with role `developer` or `system`. The reference says that for o1 and newer models `developer` replaces `system`; `system` is described as the older equivalent. Whether newer models still accept `system`: not confirmed. | [REF-CREATE] |
| Listing models | yes | `GET /models` returns `{"object":"list","data":[...]}`; each model has `id`, `object` ("model"), `created`, `owned_by`, and an optional `shutdown_date`. No paging is documented. No context length and no capabilities are returned. | [REF-MODELS] |

### Structured output: the schema subset

With `strict: true` only a subset of JSON Schema is accepted, and a schema outside it is answered with an error
[REF-CREATE], [G-STRUCT]. The guide's examples use the Responses field `text.format`; the reference for Chat
Completions points to the same subset through the `strict` field.

- Types: string, number, boolean, integer, object, array, enum, `anyOf` [G-STRUCT].
- Accepted keywords: for strings `pattern` and `format` (`date-time`, `time`, `date`, `duration`, `email`,
  `hostname`, `ipv4`, `ipv6`, `uuid`); for numbers `multipleOf`, `maximum`, `exclusiveMaximum`, `minimum`,
  `exclusiveMinimum`; for arrays `minItems`, `maxItems`; `$defs` with `$ref`, also recursive (`"$ref": "#"`)
  [G-STRUCT].
- Refused keywords: `allOf`, `not`, `dependentRequired`, `dependentSchemas`, `if`, `then`, `else` [G-STRUCT].
- Refused on fine-tuned models as well: `minLength`, `maxLength`, `pattern`, `format`, `minimum`, `maximum`,
  `multipleOf`, `patternProperties`, `minItems`, `maxItems` [G-STRUCT]. (Corrected 2026-12-16: the guide now lists
  `minLength` and `maxLength` as supported string keywords on other models; see "Structured output on Responses".)
- Rules: the root must be an object and may not be an `anyOf`; every property must be listed in `required` (an
  optional field is written as a union with `null`); every object must set `additionalProperties: false` [G-STRUCT].
- Limits: 10 levels of nesting; 5,000 object properties in total; 120,000 characters for all property names,
  definition names, enum values and const values together; 1,000 enum values in total; one string enum with more
  than 250 values may hold 15,000 characters at most [G-STRUCT].
- Output keys come in the order of the schema [G-STRUCT]. The first request with a new schema is slower [G-STRUCT].
- Models: `json_schema` works from `gpt-4o-mini`, `gpt-4o-mini-2024-07-18` and `gpt-4o-2024-08-06` on; older
  models have JSON mode only [G-STRUCT].
- JSON mode (`json_object`) needs the word "JSON" in a message, otherwise the API returns an error [G-STRUCT].
- A refusal does not follow the schema; it arrives in `message.refusal` (see below) [G-STRUCT], [REF-CHAT].
- The same rules apply to a function tool with `strict: true` [G-FUNC]. Chat Completions is non-strict unless
  `strict` is sent [G-FUNC]; [G-MIGRATE] advises sending `strict` explicitly because the two APIs default differently.

## Limits and shapes

- Required fields a neutral request may lack: none. Only `model` and `messages` (at least one) are required
  [REF-CREATE]. There is no mandatory maximum-tokens field.
- Maximum output tokens: `max_completion_tokens` (visible output plus reasoning tokens). `max_tokens` is deprecated
  and "not compatible with o-series models" [REF-CREATE]. A reasoning model can reach the limit before any visible
  text is produced; the guide suggests leaving room of at least 25,000 tokens when starting out [G-REASON].
- Temperature range: 0 to 2, default 1 [REF-CREATE]. Whether reasoning models refuse `temperature`: not confirmed.
- `n`: default 1; the reference says newer models reject an explicit `n`, even `n=1`, so the adapter should not
  send it [REF-CREATE]. `stop` is not supported by `o3` and `o4-mini` [REF-CREATE].
- Tool name rules: letters a-z and A-Z, digits, underscores and dashes, at most 64 characters; the same rule for
  `response_format.json_schema.name` [REF-CREATE]. A maximum number of `tools`: not stated (the deprecated
  `functions` list allows 128) [REF-CREATE]; the guide advises fewer than 20 [G-FUNC].
- Model name shape: a free string such as `gpt-4o-2024-08-06`; undated aliases and dated snapshots both exist
  [REF-CREATE], [G-STRUCT].
- Message roles in a request: `developer`, `system`, `user`, `assistant`, `tool`, and the deprecated `function`
  [REF-CREATE]. `content` is a string or a list of parts; an assistant message may leave `content` out when it has
  `tool_calls` [REF-CREATE].
- The shape of a tool call in an answer [REF-CHAT]:

  ```json
  {"id": "call_example1", "type": "function",
   "function": {"name": "lookup_order", "arguments": "{\"order_id\":\"A-1\"}"}}
  ```

  `function.arguments` is a **string holding JSON**, not an object. The reference warns that it may be invalid JSON
  or hold parameters that are not in the schema, so it must be checked before use [REF-CHAT]. Tool calls sit in
  `choices[].message.tool_calls`; `message.content` may then be null.
- The shape of a tool result in a request [REF-CREATE]: the assistant message with its `tool_calls` is sent back
  unchanged, followed by one message per call:

  ```json
  {"role": "tool", "tool_call_id": "call_example1", "content": "{\"status\":\"shipped\"}"}
  ```

  `tool_call_id` is required and must equal the `id` of the call; `content` is a string or text parts.
- The answer [REF-CHAT]: `id`, `object` ("chat.completion"), `created`, `model`, `choices[]` (`index`, `message`,
  `finish_reason`, `logprobs`), `usage`, and optional fields such as `system_fingerprint` and `service_tier`.
  `message` has `role` ("assistant"), `content` (string or null), `refusal` (string or null), `tool_calls`.
- Finish reasons [REF-CHAT]: `stop` (a natural end or a stop sequence); `length` (the token limit was reached);
  `tool_calls` (the model called tools); `content_filter` (content was left out by a content filter);
  `function_call` (deprecated).
- Content refusal: not an HTTP error. The model's own refusal arrives as text in `message.refusal` (in a stream
  `delta.refusal`) inside a normal answer, and filtered content shows as finish reason `content_filter`
  [REF-CHAT], [G-STRUCT]. An HTTP status for a refused request: not confirmed.
- Usage [REF-CHAT]: `usage.prompt_tokens`, `usage.completion_tokens`, `usage.total_tokens`, with
  `completion_tokens_details` (among them `reasoning_tokens`) and `prompt_tokens_details` (among them
  `cached_tokens`). `usage` is optional in the object.
- A stream [REF-CHAT]: each chunk has `id`, `object` ("chat.completion.chunk"), `created`, `model`, `choices[]`
  with `index`, `delta` and `finish_reason` (null until the last content chunk). `delta` may hold `role`,
  `content`, `refusal` and `tool_calls`. A tool call in a delta has `index` (which call it belongs to), and
  optionally `id`, `type` and `function.name` / `function.arguments`; the argument string arrives in pieces that
  the adapter joins per `index`. `usage` is null on every chunk except the extra last one, and only with
  `include_usage`; if the stream breaks, that chunk may never come. A chunk may carry an `obfuscation` string of
  padding unless `stream_options.include_obfuscation` is false. How an error shows inside a running stream: not
  confirmed.
- Error body shape [G-ERRORS]: an `error` object with `message`, `type`, `param` and `code`. A full JSON example
  was not on the page read; the four field names are.
- Statuses and codes [G-ERRORS], [G-RATE]:

  | Status | Meaning | `type` / `code` named on the page | Retry |
  |---|---|---|---|
  | 400 | the request is refused (example given: a service tier that is not allowed) | `invalid_request_error` | no |
  | 401 | bad credentials: wrong, revoked or deleted key, wrong organization or project, no organization, IP not on the allow list | not named | no |
  | 403 | country, region or territory not supported | not named | no |
  | 429 | rate limit on requests or tokens | `rate_limit_error`, code `slow_down` for a too fast rise | yes |
  | 429 | no credit or a spend or usage limit reached | type `insufficient_quota`; codes `credit_balance_exhausted`, `organization_spend_limit_exceeded`, `project_spend_limit_exceeded`, `organization_usage_limit_exceeded`; on 2026-12-16 the page also lists `api_key_spend_limit_exceeded` | **no**: "Retrying billing, spend, or quota errors won't restore API access." |
  | 500 | error at OpenAI | not named | yes, after a short wait |
  | 503 | model overloaded | `service_unavailable_error`, code `server_is_overloaded` | yes |

  So 429 alone does not mean "wait and retry": the adapter must read `error.type` and `error.code`.
- Unknown model (corrected 2026-12-16): the error guide now lists it: HTTP 404 with code `model_not_found`
  ([G-ERRORS] as `.md`, https://developers.openai.com/api/docs/guides/error-codes.md, read 2026-12-16). On
  2026-11-27 the page did not list it. The guide does not say whether this holds for both APIs; it is not split by
  endpoint.
- Rate-limit headers [G-RATE]: `Retry-After` in seconds (the page's sample is `56`), a minimum wait, present on
  429 and 503 for temporary conditions and absent on quota and billing errors. Also
  `x-ratelimit-limit-requests`, `x-ratelimit-limit-tokens`, `x-ratelimit-remaining-requests`,
  `x-ratelimit-remaining-tokens`, `x-ratelimit-reset-requests`, `x-ratelimit-reset-tokens` (the reset values are
  durations such as `1s` and `6m0s`), and three `...-project-tokens` variants when a project limit applies. Without
  `Retry-After` OpenAI advises exponential backoff with jitter and a cap [G-RATE], [G-ERRORS].

## Data

- Where requests are processed, as the provider states it: by default no region is promised; the residency guide's
  own example marks a request to the default address as "No processing constraint" [G-RESIDENCY]. A sentence that
  names a default country was not found on the pages read. With a project in a region: "If the region supports
  regional processing, inference for your Customer Content also runs in that region." [G-RESIDENCY]
- Europe (EEA and Switzerland): storage and processing in the region, through `eu.api.openai.com` with a key of a
  project created with that region; `/v1/chat/completions` and `/v1/responses` are both covered [G-RESIDENCY].
  The region of a project cannot be changed later. An organization becomes eligible through OpenAI's sales team.
  A "Global" project can instead allow residency per request: the regional address is then used on the requests
  that need it [G-RESIDENCY].
- Other regions [G-RESIDENCY]: United States (storage and processing); Australia, Japan, India and the United Arab
  Emirates (storage and processing, for a limited set of models); Canada, Singapore, South Korea and the United
  Kingdom (storage only).
- What residency does not cover [G-RESIDENCY]: data other than customer content (account data, usage data, billing,
  and the structured-output schema itself, which counts as system data); third-party services reached through
  OpenAI; where a feature has no regional processing, content may be processed and kept for a time outside the
  region. Models released on or after 2026-03-05 cost 10% more on residency addresses.
- Training: off by default. "data sent to the OpenAI API is not used to train or improve OpenAI models" unless the
  customer opts in [G-DATA].
- Kept for abuse monitoring: up to 30 days by default for `/v1/chat/completions` [G-DATA]. Zero Data Retention and
  Modified Abuse Monitoring take customer content out of those logs; both need OpenAI's approval, asked through
  sales, and are then set per organization or project [G-DATA].
- The option not to store requests: the request field `store`. Two OpenAI pages disagree about its default on Chat
  Completions:
  - the reference gives `store` a default of `false` and describes it as storing the output for OpenAI's
    distillation and evals products [REF-CREATE];
  - the migration guide said on 2026-11-27: "Chat completions are stored by default for new accounts." [G-MIGRATE]
  - (corrected 2026-12-16) the migration guide now says the default follows the project's logging setting, and that
    "New organizations start with Enabled per call, so Chat Completions uses `false` when you omit `store`."
    (https://developers.openai.com/api/docs/guides/migrate-to-responses.md, read 2026-12-16). The two pages no longer
    disagree for new organizations; for older ones the default still depends on a setting the library cannot see.

  Because of this the adapter should always send `store: false` and not rely on the default. With Zero Data
  Retention `store` is always treated as false [G-DATA]. In regions other than the United States a chat completion
  cannot set `store` to true [G-RESIDENCY].
- For the Responses API: stored by default, kept at least 30 days when `store` is true or left out [G-DATA],
  [G-MIGRATE].

## The Responses format

Every fact in this section was read on **2026-12-16** on OpenAI's own pages listed here. The reference pages are very
long (the create reference about 610,000 characters, the streaming-events reference about 1.9 million) and were read
in parts; a fact from a part not read is "not confirmed" below. All examples are synthetic.

- [RS-CREATE]: https://developers.openai.com/api/reference/resources/responses/methods/create
- [RS-EVENTS]: https://developers.openai.com/api/reference/resources/responses/streaming-events.md
- [RS-FUNC]: https://developers.openai.com/api/docs/guides/function-calling.md
- [RS-STRUCT]: https://developers.openai.com/api/docs/guides/structured-outputs.md
- [RS-REASON]: https://developers.openai.com/api/docs/guides/reasoning.md (also read without `.md`)
- [RS-PERSIST]: https://developers.openai.com/api/docs/guides/persistent-reasoning.md
- [RS-STATE]: https://developers.openai.com/api/docs/guides/conversation-state.md
- [RS-STREAM]: https://developers.openai.com/api/docs/guides/streaming-responses (and its `.md` form)
- [RS-ERRORS]: https://developers.openai.com/api/docs/guides/error-codes.md
- [RS-MIGRATE]: https://developers.openai.com/api/docs/guides/migrate-to-responses.md
- [RS-RESIDENCY]: https://developers.openai.com/api/docs/guides/data-residency.md
- [RS-DATA]: https://developers.openai.com/api/docs/guides/your-data.md

### Endpoint, headers, request fields

- `POST https://api.openai.com/v1/responses`; the reference writes the path as `/responses` and its curl example uses
  the full address with `Content-Type: application/json` and `Authorization: Bearer <key>` [RS-CREATE]. The optional
  headers of "Reaching it" (`OpenAI-Organization`, `OpenAI-Project`) are the same for every endpoint
  [REF-OVERVIEW, read 2026-11-27].
- EU host: `eu.api.openai.com` covers `/v1/responses` with storage and processing in the region, with a key of a
  project created in the Europe region: "Use that project's API key with the regional domain prefix listed in the
  table below, such as `eu.api.openai.com` for Europe." [RS-RESIDENCY]. For `/v1/responses` the page's notes name
  only extended prompt caching; the "cannot set store=true in non-US regions" note stands under
  `/v1/chat/completions` only. Fast mode is not available with EU residency for GPT-6 Astra and GPT-6 Sol. Eligibility
  differs per model [RS-RESIDENCY].

Request fields the adapter may need [RS-CREATE] unless another page is named:

| Field | Shape and default |
|---|---|
| `model` | string. Marked "optional" in the reference (no default given); the adapter always sends it. |
| `input` | a string or a list of input items (next subsection). |
| `instructions` | optional string: "A system (or developer) message inserted into the model's context." Applies only to the request that carries it; not carried over by `previous_response_id` [RS-CREATE], [RS-STATE]. |
| `tools` | list. Function tool, flat: `{"type":"function","name","description","parameters","strict"}`; also optional `allowed_callers`, `async`, `defer_loading`, `output_schema`. |
| `strict` (on a function tool) | boolean or null; **no fixed default**: when left out, "Responses requests will attempt to normalize your schema into strict mode when possible", and fall back to non-strict when the schema cannot be made compatible; the tool in the answer then shows `strict: false`. To stay non-strict send `strict: false` [RS-FUNC], [RS-MIGRATE]. (Chat Completions is non-strict by default [RS-MIGRATE].) |
| `tool_choice` | `"none"`, `"auto"`, `"required"`; a named function `{"type":"function","name":"lookup_order"}` (flat, no `function` key); `{"type":"allowed_tools","mode":"auto"\|"required","tools":[{"type":"function","name":"..."}]}`; and forms for built-in tools [RS-CREATE], [RS-FUNC]. The reference states no default; the guide calls `auto` the default [RS-FUNC]. |
| `parallel_tool_calls` | boolean, default `true`; `false` gives zero or one tool call [RS-CREATE], [RS-FUNC]. |
| `text.format` | `{"type":"text"}` (default), `{"type":"json_schema","name","schema","description","strict"}`, or the older `{"type":"json_object"}`. `name`: "Must be a-z, A-Z, 0-9, or contain underscores and dashes, with a maximum length of 64." `strict` here defaults to `false` [RS-CREATE]. `text.verbosity`: `low`/`medium`/`high`, default `medium`. |
| `max_output_tokens` | optional integer, **minimum 16**; counts visible output and reasoning tokens [RS-CREATE], [RS-REASON]. |
| `temperature` | 0 to 2, default 1; `top_p` 0 to 1, default 1; "altering this or `top_p` but not both" is advised [RS-CREATE]. |
| `stream` | boolean, default `false`. `stream_options` holds only `include_obfuscation` (no usage switch) [RS-CREATE]. |
| `store` | boolean, **default `true`**: "Defaults to true when omitted." Stored data is kept "for at least 30 days" [RS-CREATE]. |
| `include` | list; allowed values include `reasoning.encrypted_content`, `message.output_text.logprobs` and several for built-in tools [RS-CREATE]. See "Reasoning" below on whether it is needed. |
| `reasoning` | `effort`: `none`, `minimal`, `low`, `medium`, `high`, `xhigh`, `max`, per model; the reference gives default `medium` [RS-CREATE], the guide gives defaults per model [RS-REASON]. `summary`: `auto`, `concise`, `detailed` [RS-CREATE]. `context`: `auto`, `current_turn`, `all_turns` (next subsection) [RS-REASON]. |
| `truncation` | `"auto"` or `"disabled"`, **default `disabled`**: "If the input size will exceed the context window size for a model, the request will fail with a 400 error." `auto` drops items from the start of the conversation. Not marked deprecated in [RS-CREATE]. |
| Fields that keep state or identify users | `previous_response_id`, `conversation` (they cannot be combined), `prompt_cache_key`, `metadata`, `safety_identifier`, `user` (being replaced by `safety_identifier` and `prompt_cache_key`), `background`, `context_management`, `service_tier` (default `auto`) [RS-CREATE]. |

### Input items

- Message item: `{"type":"message","role":...,"content":...}`; `type` may be left out. `content` is a string or a
  list of parts. Input parts: `input_text`, `input_image`, `input_file`, `input_audio` (user only) [RS-CREATE]. The
  reference lists `user`, `assistant`, `system` and `developer` as message roles; the stricter `Message` variant
  takes `user`, `system`, `developer`, and the easy form says "Messages with the `assistant` role are presumed to have
  been generated by the model in previous interactions" [RS-CREATE]. Standing rules go in a first `developer` message
  [RS-MIGRATE].
- Assistant output message item (as the model returns it, and as it is replayed): `id`, `type: "message"`,
  `role: "assistant"`, `status` (`in_progress`, `completed`, `incomplete`), `content` (parts `output_text` with
  `text`, `annotations`, `logprobs`; or `refusal` with `refusal`), and optional `phase` [RS-CREATE]. Which of these
  are required when the item is sent back: not confirmed.
- `phase` on an assistant message: `commentary` (an update before tool calls) or `final_answer`. "`phase` is optional
  at the API level, but OpenAI recommends using it." "If you replay assistant history manually, preserve each
  original `phase` value." Never on a user message [RS-REASON].
- `function_call` item: required `type`, `call_id`, `name`, `arguments` (a string holding JSON); optional `id`
  (`fc_…`), `status` (`in_progress`, `completed`, `incomplete`), `namespace`, `caller`, `async` [RS-CREATE], [RS-FUNC].
- `function_call_output` item: `{"type":"function_call_output","call_id":"call_example1","output":"..."}`. `output` is
  a string or a list of text, image or file parts; "should typically be a string" [RS-FUNC], [RS-CREATE]. The
  reference marks `call_id` optional, although it is what links the result to its call [RS-CREATE], [RS-MIGRATE].
- `reasoning` item: required `id`, `type: "reasoning"`, `summary` (list of `summary_text`); optional `content`
  (`reasoning_text`), `encrypted_content`, `status` [RS-CREATE].
- `item_reference`: `{"type":"item_reference","id":"..."}` points at a stored item [RS-CREATE]. Useless with
  `store: false`; the adapter does not send it.

### Keeping reasoning without storing (store: false)

- Stateless mode is "when `store` is `false` or when your organization uses Zero Data Retention" [RS-REASON].
- Encrypted reasoning now comes **by default**: "reasoning items in the response's `output` array include an
  `encrypted_content` property by default." The guide adds: "The API still accepts the legacy
  `reasoning.encrypted_content` value in `include` for compatibility" but does not require it [RS-REASON], also
  [RS-CREATE] and [RS-STATE].
- **Two pages disagree:** [RS-PERSIST] still says "Set `store: false` and add `reasoning.encrypted_content` to
  `include` from the first request." Sending the `include` value is accepted by both readings, so the adapter can
  send it.
- What goes back: with tool calls, "pass back the reasoning items returned with the function calls along with the
  tool outputs" [RS-REASON], [RS-FUNC]. For manual history, the original input and all output items of each response,
  in their original order, unchanged; "changes to the history preceding a reasoning item can cause the API to drop
  that reasoning" [RS-REASON]. [RS-STATE]: "Replaying the complete output keeps reasoning items and assistant `phase`
  values intact." [RS-PERSIST] names what to keep: timing items, encrypted reasoning, `phase` values, tool calls and
  results.
- `reasoning.context`: `all_turns` "Renders available, compatible reasoning items from earlier turns into the next
  sample"; default `all_turns` on the GPT-5.6 family, `current_turn` on earlier models; `auto` or left out means the
  model's default [RS-REASON].
- In a stream, take the reasoning item from `response.output_item.done`: "The `encrypted_content` in
  `response.output_item.added` may be incomplete." [RS-CREATE], [RS-EVENTS].
- Whether an item `id` (`rs_…`, `msg_…`, `fc_…`) may or must be sent back with `store: false`: **not confirmed**. The
  reference marks `id` required on a `reasoning` item [RS-CREATE], and the stateless examples replay
  `response.output` as returned, ids included [RS-STATE], [RS-REASON]; no page says ids are refused or ignored when
  nothing is stored.
- What this means for the adapter: the opaque part's `c` can hold the response's `output` list verbatim (reasoning
  items with `encrypted_content`, messages with `phase`, function calls with their ids), sent back in place of what
  the adapter would build, followed by the `function_call_output` items.

### The response object

- Fields: `id`, `object: "response"`, `created_at`, `completed_at`, `model`, `status`, `error`,
  `incomplete_details`, `output`, `usage`, and the request settings echoed back (`store`, `text`, `tools`, `truncation`
  and others) [RS-CREATE]. `output_text` is a convenience property of the SDKs, not something to rely on in the JSON
  [RS-CREATE].
- `status`: "One of `completed`, `failed`, `in_progress`, `cancelled`, `queued`, or `incomplete`." [RS-CREATE]
- `incomplete_details.reason`: `max_output_tokens`, `max_messages`, `content_filter`, `steered`,
  `reasoning_deadline_exceeded` [RS-CREATE]. `max_output_tokens` "might occur before any visible output tokens are
  produced" [RS-REASON]. [RS-STRUCT] checks `status == "incomplete"` with reason `max_output_tokens`, and a content
  filter reason, before reading content.
- `output` item types for this adapter: `message`, `function_call`, `reasoning`; others belong to built-in tools
  [RS-CREATE]. There is no finish reason field: the adapter derives it from `status`, `incomplete_details.reason`, the
  presence of `function_call` items and of a `refusal` part.
- Refusal: a content part `{"type":"refusal","refusal":"..."}` inside the assistant message, not an HTTP error
  [RS-CREATE], [RS-STRUCT].
- `usage`: `input_tokens`, `input_tokens_details.cached_tokens`, `input_tokens_details.cache_write_tokens`,
  `output_tokens`, `output_tokens_details.reasoning_tokens` (counted inside `output_tokens`), `total_tokens`
  [RS-CREATE], [RS-REASON].
- `error` (on a response, for example a failed one): `code`, `message`, `param`, `type`, `misalignment`. Codes
  named include `server_error`, `rate_limit_exceeded`, `invalid_prompt`, `data_residency_mismatch`, `bio_policy`,
  `misalignment_policy_violation`, `vector_store_timeout` and image codes [RS-CREATE].

### Streaming

- `stream: true` gives server-sent events [RS-STREAM]. The reference's raw example has an `event:` line with the type
  and a `data:` line with a JSON object that repeats the `type` and carries `sequence_number` [RS-CREATE]:

  ```text
  event: response.output_text.delta
  data: {"type":"response.output_text.delta","item_id":"msg_example1","output_index":0,"content_index":0,"delta":"Hi","sequence_number":4}
  ```

- **No `[DONE]` sentinel**: the example ends with the `response.completed` event, and neither the reference example,
  the streaming guide nor the migration guide mentions one [RS-CREATE], [RS-STREAM], [RS-MIGRATE].
- Order in the reference example: `response.created`, `response.in_progress`, `response.output_item.added`,
  `response.content_part.added`, `response.output_text.delta` (repeated), `response.output_text.done`,
  `response.content_part.done`, `response.output_item.done`, `response.completed` [RS-CREATE].
- Events and fields [RS-EVENTS]; every event has `type` and `sequence_number`:

  | Event | Fields beside `type`, `sequence_number` |
  |---|---|
  | `response.created`, `response.in_progress`, `response.queued` | `response` |
  | `response.completed` ("Emitted when the model response is complete.") | `response`, the full object with `usage` |
  | `response.incomplete` ("…when a response finishes as incomplete.") | `response` |
  | `response.failed` ("…when a response fails.") | `response` |
  | `response.output_item.added` / `.done` | `output_index`, `item` (`.done`: the finished item) |
  | `response.content_part.added` / `.done` | `item_id`, `output_index`, `content_index`, `part` |
  | `response.output_text.delta` / `.done` | `item_id`, `output_index`, `content_index`, `delta` / `text`, `logprobs` |
  | `response.refusal.delta` / `.done` | `item_id`, `output_index`, `content_index`, `delta` / `refusal` |
  | `response.function_call_arguments.delta` / `.done` | `item_id`, `output_index`, `delta` / `arguments` |
  | `response.reasoning_summary_part.added` / `.done` | `item_id`, `output_index`, `summary_index`, `part` |
  | `response.reasoning_summary_text.delta` / `.done` | `item_id`, `output_index`, `summary_index`, `delta` / `text` |
  | `response.reasoning_text.delta` / `.done` | `item_id`, `output_index`, `content_index`, `delta` / `text` |
  | `error` ("Emitted when an error occurs.") | `code`, `message`, `param` |

  Many more exist for built-in tools, audio, compaction and annotations; an adapter ignores unknown types
  (compatibility promise in "Reaching it").
- A function call in a stream: `output_item.added` brings the item with `call_id`, `name` and empty `arguments`; the
  argument pieces come in `function_call_arguments.delta` with the item's `item_id` (the `fc_…` id, not the
  `call_id`); join them per `output_index` [RS-FUNC].
- Usage arrives only inside the `response` of `response.completed` (and presumably of `response.incomplete`; that
  example was not read). There is no usage switch in `stream_options` [RS-CREATE].
- Ending: "Handle `response.incomplete`, `response.failed`, and `error` separately." A stream that ends with none of
  `response.completed`, `response.failed`, `response.incomplete` or a handled `error` is to be treated as interrupted
  [RS-STREAM].

### Errors

- HTTP error body: an `error` object with `message`, `type`, `param`, `code` [RS-ERRORS]. No full JSON example on the
  page.
- Statuses as in "Limits and shapes" above, which applies to this endpoint too: 400 `invalid_request_error`; 401;
  403 (unsupported country; code `misalignment_policy_violation` also named); **404 `model_not_found`**; 429 with type
  `rate_limit_error` (code `slow_down` for a too fast rise; `rate_limit_exceeded` named in the retry advice) against
  type `insufficient_quota` (codes `credit_balance_exhausted`, `organization_spend_limit_exceeded`,
  `project_spend_limit_exceeded`, `api_key_spend_limit_exceeded`, `organization_usage_limit_exceeded`), which must not
  be retried; 500; 503 `service_unavailable_error` / `server_is_overloaded` [RS-ERRORS].
- Retry: wait at least `Retry-After` when present (429, 503, `slow_down`); otherwise exponential backoff with jitter
  and a cap [RS-ERRORS].
- Context too long: with the default `truncation: disabled` "the request will fail with a 400 error" [RS-CREATE];
  the code is not given.
- WebSocket-only codes (`previous_response_not_found`, `websocket_connection_limit_reached`) do not concern this
  adapter [RS-ERRORS].
- A failed generation can also arrive as HTTP 200 with `status: "failed"` and a filled `error`, or in a stream as
  `response.failed` or `error` [RS-CREATE], [RS-EVENTS].

### Structured output on Responses

- `text.format` `{"type":"json_schema","name":"order_summary","schema":{...},"strict":true}` [RS-STRUCT],
  [RS-CREATE]. `strict` defaults to `false` on `text.format` [RS-CREATE]; the guide sets it in every example.
- The schema subset is the one in "Structured output: the schema subset" above, with one change read on 2026-12-16:
  the list of supported string keywords **now includes `minLength` and `maxLength`** besides `pattern` and `format`
  [RS-STRUCT]. Refused: `allOf`, `not`, `dependentRequired`, `dependentSchemas`, `if`, `then`, `else`; on fine-tuned
  models also the string, number and array constraints and `patternProperties`. Limits unchanged: 5,000 properties,
  10 levels, 120,000 characters, 1,000 enum values, 15,000 characters above 250 enum values [RS-STRUCT]. The page does
  not say that anything differs between the two APIs.
- Tools together with `text.format` in one request: **not confirmed**. [RS-STRUCT] tells the reader to choose:
  function calling for connecting the model to tools, `text.format` for the answer to the user. [RS-FUNC] and
  [RS-MIGRATE] say nothing either way.

### Which models need this API

- Unchanged since 2026-11-27: "Starting with GPT-5.4, Chat Completions does not support tool calling with
  `reasoning_effort` values other than `none`" [RS-MIGRATE]; "GPT-6 Astra and GPT-6.1 Sol require the Responses API
  for tool calling" [RS-FUNC]; `none` returns 400 on GPT-6 Astra, GPT-6.2 Astra and GPT-6.2 Sol, and GPT-6.1 Sol
  does not support `none` or `minimal` [RS-REASON]. The guides now name `gpt-6.3-astra` as the model to start with
  [RS-REASON], [RS-STRUCT]; whether it has tool calling on Chat Completions is not stated.

### Data on this endpoint

- Stored by default ("Defaults to true when omitted"), at least 30 days [RS-CREATE]; "Response objects are saved for
  30 days by default" [RS-STATE]. [RS-DATA]'s text says 30 days of application state by default, while its summary
  table lists "None, see below for exceptions" for `/v1/responses`; the two parts of that page disagree.
- `store: false` turns storage off [RS-STATE]; with Zero Data Retention `store` is always treated as `false`
  [RS-DATA], [RS-MIGRATE]. Abuse-monitoring logs are kept up to 30 days whatever `store` says, unless the account has
  ZDR or Modified Abuse Monitoring [RS-DATA]. Training: off by default [RS-DATA].

### Model list

- The pages read on 2026-12-16 say nothing new about `GET /v1/models`.

## Not confirmed

Responses format (tried on 2026-12-16; the pages named are the ones read):

- Whether item ids (`rs_…`, `msg_…`, `fc_…`) may or must be sent back when `store` is `false`: no sentence in
  [RS-CREATE] (parts read), [RS-REASON], [RS-PERSIST], [RS-STATE]; a search on OpenAI's site found none either.
- Which fields of an assistant output message are required when it is sent back as input (`id`, `status`): the
  part of [RS-CREATE] read names the type but not its required fields.
- Whether `include: ["reasoning.encrypted_content"]` is still needed: [RS-REASON] says no (legacy, accepted),
  [RS-PERSIST] says to send it.
- Tools together with `text.format` json_schema in one request.
- The error code for an input longer than the context window (only "a 400 error" is stated), and a full JSON
  example of the HTTP error body.
- Whether reasoning models refuse `temperature` or `top_p` on this endpoint: [RS-REASON] does not mention them.
- The `response.in_progress` and `response.output_item.added` sections of [RS-EVENTS], and a raw example of
  `response.incomplete` or `response.failed`: those parts of the 1.9-million-character page were not read. Fields of
  `output_item.added` are taken from [RS-FUNC]'s example.
- Whether usage is always present on `response.incomplete` and `response.failed`.
- The tool-calling status on Chat Completions of `gpt-6.3-astra`.

Chat Completions and general:

- Tools together with `response_format` in one Chat Completions request: no statement either way in [REF-CREATE]
  or [G-STRUCT].
- An HTTP status for a refused request; the pages read describe only `message.refusal` and `content_filter`.
- How an error is delivered inside a stream that already started: the streaming guide read
  (https://developers.openai.com/api/docs/guides/streaming-responses) covers the Responses API only.
- A complete JSON example of the error body, and the `type` and `code` values for 401, 403 and 500.
- Chat Completions examples for tool calling: [G-FUNC] says it has them, but the text read showed only the
  Responses form. The Chat Completions shapes above come from the reference [REF-CREATE], [REF-CHAT].
- Whether `system` messages are still accepted by the newest models, and whether reasoning models refuse
  `temperature` or other sampling fields: [G-REASON] and [G-TEXT] do not say for Chat Completions.
- The exact list of models on which tool calling still works through Chat Completions: the pages name the models
  where it does not, not a full list.
- A default country or region for processing without data residency.
- A maximum number of entries in `tools`, and the full format of the `x-ratelimit-reset-*` values.
- Paths of the stored-completions list and delete endpoints (that part of [REF-CHAT] was not read); the library
  does not use them.
- The base URL as a stated sentence: it is taken from the examples in the reference.
