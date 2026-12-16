# Microsoft Copilot / Azure OpenAI

Read on 2026-11-27. Hosted text chat API: yes for Azure OpenAI (Azure OpenAI in Microsoft Foundry Models); no model
API for Microsoft Copilot (see "Microsoft Copilot" below). The section "The Responses format", and the corrections
marked "(corrected 2026-12-16)", were read on 2026-12-16.

Every fact below was read on 2026-11-27 on the linked page of Microsoft's own documentation. "Not confirmed" means it
was not found on a page opened that day. Short names for the pages used most:

- [v1 guide]: https://learn.microsoft.com/en-us/azure/foundry/openai/api-version-lifecycle (page dated 2026-05-13)
- [chat reference]: https://learn.microsoft.com/en-us/rest/api/microsoft-foundry/azureopenai/chat (API version v1, page dated 2026-05-27)
- [models reference]: https://learn.microsoft.com/en-us/rest/api/microsoft-foundry/azureopenai/models (page dated 2026-05-27)
- [dated reference]: https://learn.microsoft.com/en-us/azure/foundry/openai/reference (page dated 2026-05-19)
- [function calling]: https://learn.microsoft.com/en-us/azure/foundry/openai/how-to/function-calling (page dated 2026-05-13)
- [structured outputs]: https://learn.microsoft.com/en-us/azure/foundry/openai/how-to/structured-outputs (page dated 2026-08-24)
- [reasoning models]: https://learn.microsoft.com/en-us/azure/foundry/openai/how-to/reasoning (page dated 2026-11-20)
- [responses guide]: https://learn.microsoft.com/en-us/azure/foundry/openai/how-to/responses
- [content filter]: https://learn.microsoft.com/en-us/azure/foundry-classic/foundry-models/concepts/content-filter (page dated 2026-08-04; marked "classic")
- [filter annotations]: https://learn.microsoft.com/en-us/azure/foundry-classic/openai/concepts/content-filter-annotations (page dated 2026-01-15; marked "classic")
- [content streaming]: https://learn.microsoft.com/en-us/azure/foundry/openai/concepts/content-streaming (page dated 2026-09-08)
- [quota]: https://learn.microsoft.com/en-us/azure/foundry/openai/how-to/quota (page dated 2026-05-04)
- [limits]: https://learn.microsoft.com/en-us/azure/foundry/openai/quotas-limits (page dated 2026-08-20)
- [deployment types]: https://learn.microsoft.com/en-us/azure/foundry/foundry-models/concepts/deployment-types (page dated 2026-08-06)
- [data privacy]: https://learn.microsoft.com/en-us/azure/foundry/responsible-ai/openai/data-privacy (page dated 2026-05-18, change log entry 17 November 2026)
- [abuse monitoring]: https://learn.microsoft.com/en-us/azure/foundry/openai/concepts/abuse-monitoring (page dated 2026-05-13)
- [Copilot Chat API]: https://learn.microsoft.com/en-us/microsoft-365/copilot/extensibility/api/ai-services/chat/overview (page dated 2026-06-18)

## Reaching it

- Base URL and the chat path, newer "v1" form: `https://YOUR-RESOURCE-NAME.openai.azure.com/openai/v1/` with
  `POST .../openai/v1/chat/completions`. The same guide says the base URL may also be
  `https://YOUR-RESOURCE-NAME.services.ai.azure.com/openai/v1/`. The resource name is the customer's own; there is no
  shared host. ([v1 guide], [chat reference])
- Base URL and the chat path, older dated form:
  `POST https://YOUR_RESOURCE_NAME.openai.azure.com/openai/deployments/YOUR_DEPLOYMENT_NAME/chat/completions?api-version=2024-06-01`
  (the example on the page). Here the deployment name is in the path and `api-version` is required. ([dated reference])
- Hosted by the vendor, run by the customer, or both: hosted by Microsoft in Azure, inside a resource the customer
  creates in its own Azure subscription. "Microsoft hosts the Models sold by Azure in Microsoft's Azure environment"
  and they do not interact with services operated by OpenAI. ([data privacy])
- API format: the OpenAI format (Chat Completions and the Responses API), with Azure additions (content-filter
  fields, `reasoning_content`, `user_security_context`). On v1 the plain OpenAI client is used with a changed base
  URL; the older form needed an Azure-specific client. ([v1 guide], [chat reference])
- API versions or dated headers a request must send:
  - v1: none. "`api-version` is no longer a required parameter with the v1 GA API." An optional query parameter
    `api-version` exists with the possible values `v1` and `preview`, default `v1`. ([v1 guide], [chat reference])
  - The two pages disagree in one place: the parameter table of the [chat reference] lists only `v1` and `preview`,
    but the example request on the same page is
    `POST {endpoint}/openai/v1/chat/completions?api-version=latest&azure-beta=v1=preview`. Build to the table (send
    nothing).
  - Preview features on v1 are switched on with a feature-specific request header or by a path segment such as
    `alpha`, not by a version. ([v1 guide])
  - Dated form: `api-version` in the `YYYY-MM-DD` shape is required. The page names `2024-10-21` as the GA release
    of the dated inference specification and its table now lists `v1` as the latest GA data-plane release and
    `v1 preview` as the latest preview. The last dated preview named in the change log is `2025-04-01-preview`.
    ([dated reference], [v1 guide])
  - A retirement date for the dated form: not confirmed (none on the pages read).
- How the neutral "model" maps: on v1 the body field `model` holds the **deployment name** the customer chose, not
  the base model name (the code comments read "Replace with your model deployment name"). The answer's `model` field
  holds the underlying model and version (example on the page: a deployment answers with `gpt-4o-2024-08-06`). On the
  dated form the deployment name is in the path. ([v1 guide], [structured outputs])
- The deployments page also describes "instant access (preview)", where supported models are called by name without
  creating a deployment. Not read further. ([deployment types])

## Signing in

- Method, key: header `api-key: <key>`. The [chat reference] lists a second key scheme, the key in the
  `authorization` header (what the plain OpenAI client sends as a bearer token). Any one of the three methods is
  accepted. ([chat reference], [dated reference])
- Method, Microsoft Entra ID: header `Authorization: Bearer <token>`. ([dated reference], [v1 guide])
- The scope the token needs: **two values are documented, record both.**
  - `https://ai.azure.com/.default` in the code of the [v1 guide], [function calling] and [structured outputs].
  - `https://cognitiveservices.azure.com/.default` as the OAuth scope in the [chat reference] and
    [models reference]; the [reasoning models] page gets a token for the resource
    `https://cognitiveservices.azure.com`.
  - Which of the two a given resource accepts: not confirmed. The preset must let the token supplier choose.
- The identity needs the role `Cognitive Services OpenAI User` on the resource. ([v1 guide]) Entra ID sign-in needs a
  custom subdomain on the resource. ([function calling])
- What the customer must create at the provider, in plain words: an Azure subscription; a Foundry resource or an
  Azure OpenAI resource in a region; at least one model deployment with a name and a deployment type; then either
  one of the resource's keys, or an identity with the role above. The customer gives: the resource address, the
  deployment name, and the key or a token. ([v1 guide])

## What a request can do

Chat Completions unless stated. All read on 2026-11-27.

| | Supported | How (field names) | Link |
|---|---|---|---|
| Tool calling | yes, per model. **On the newest models it is limited or absent on Chat Completions** (see "Newest models" below) | `tools: [{type: "function", function: {name, description, parameters, strict}}]`; `functions` and `function_call` are deprecated; at most 128 tools; descriptions at most 1,024 characters | [chat reference], [function calling], [limits] |
| Forced tool call | yes | `tool_choice`: `none`, `auto`, `required`, or `{"type": "function", "function": {"name": "..."}}`; default `none` without tools, `auto` with tools | [chat reference], [function calling] |
| Parallel tool calls | yes, per model; no on the o-series; no when `reasoning_effort` is `minimal`; not on `gpt-5.4-mini` and `gpt-5.1-codex-mini` | `parallel_tool_calls` (boolean, default true); several entries in `tool_calls`, each with its own `id` | [chat reference], [reasoning models] |
| Structured output with a JSON Schema | yes, on listed models (gpt-4o 2024-08-06 and later, gpt-4.1, o-series, gpt-5 family; the GPT-6 rows of the reasoning page mark it supported) | `response_format: {type: "json_schema", json_schema: {name, strict: true, schema}}`; `json_object` is the older JSON mode. Refused or unsupported: string `minLength`, `maxLength`, `pattern`, `format`; number `minimum`, `maximum`, `multipleOf`; object `patternProperties`, `unevaluatedProperties`, `propertyNames`, `minProperties`, `maxProperties`; array `unevaluatedItems`, `contains`, `minContains`, `maxContains`, `minItems`, `maxItems`, `uniqueItems`. Every property must be in `required` (optional is a union with `null`); `additionalProperties: false` on every object; root may not be `anyOf`; at most 100 properties and five levels of nesting; `$defs`, `$ref` and recursion are supported | [structured outputs], [reasoning models] |
| Tools together with structured output | strict tool arguments: yes (`strict: true` on the function). With either form: "Structured outputs are not supported with parallel function calls", so send `parallel_tool_calls: false`. A sentence that `response_format` with a schema and `tools` may be sent in one request: not confirmed | `strict`, `parallel_tool_calls: false` | [structured outputs] |
| Streaming (and whether usage arrives in the stream) | yes, server-sent events, `data: {...}` lines ended by `data: [DONE]`. Usage arrives only when asked: `stream_options: {include_usage: true}` adds a last chunk with `usage` and an empty `choices` list | `stream: true`, `stream_options.include_usage` | [chat reference], [content streaming] |
| System instructions | a role. `system`, and `developer` for o1 and newer; "functionally the same". Do not send both in one request | `messages[].role` | [chat reference], [reasoning models] |
| Listing models | an endpoint exists: `GET {endpoint}/openai/v1/models` and `GET .../models/{model}`, same sign-in as chat. Whether it returns the customer's deployments, the base models, or both: not confirmed (the page only says "currently available models"). Items carry `id`, `object`, `created`, `owned_by` | - | [models reference] |

### Newest models: Chat Completions or the Responses API

- Microsoft's general advice: "For Azure OpenAI models we recommend using the Responses API"; Chat Completions on v1
  stays available, also for other vendors' models in Foundry. ([v1 guide])
- Both APIs are documented for the newest models: the GPT-6 rows (`gpt-6-astra` 2026-09-03 up to `gpt-6.2-sol`
  2026-11-17) mark Chat Completions, the Responses API and streaming as supported. ([reasoning models])
- **Tool calling differs between the two.** "Use the Responses API when you combine reasoning with function or custom
  tools." On Chat Completions ([reasoning models]):

  | Models | `reasoning_effort` not sent | `none` | any other value |
  |---|---|---|---|
  | `gpt-5.6-sol`, `gpt-5.6-terra`, `gpt-5.6-luna` | works | works, without reasoning | fails |
  | `gpt-6-sol`, `gpt-6-luna`, `gpt-6.1-terra` | fails | works, without reasoning | fails |
  | `gpt-6-astra`, `gpt-6.1-sol`, `gpt-6.2-astra`, `gpt-6.2-sol`, `gpt-6.3-astra` | fails | fails | fails |

  For the last row function tools work only on the Responses API. (`gpt-6.3-astra`, version 2026-12-11, was added to
  this row on 2026-12-16 because the [reasoning models] page, dated 2026-12-16, now lists it there; see "The Responses
  format", item 7.) The failure is a rejected request whose message
  starts "Function tools with reasoning_effort are not supported for ..."; its status and code are not stated.
- Some models have no Chat Completions at all (Responses only): `gpt-5.4-pro`, `gpt-5.3-codex`, `gpt-5.2-codex`,
  `gpt-5.1-codex-max`, `gpt-5.1-codex`, `gpt-5.1-codex-mini`, `gpt-5-pro`, `gpt-5-codex`, `codex-mini`, `o3-pro`.
  ([reasoning models])
- Responses API tool calling uses another shape: tools with `type`, `name`, `description`, `parameters` at the top
  level; the answer holds `function_call` items with `call_id`, `name`, `arguments`; results go back as
  `function_call_output` items; structured output is `text.format` with `type`, `name`, `schema`, `strict` as
  siblings; the token limit is `max_output_tokens`. ([responses guide], read through a summary of the first half of
  the page, not the full text; [structured outputs]; [reasoning models])

## Limits and shapes

- Required fields a neutral request may lack: only `model` and `messages` are required. No maximum-tokens field is
  required. ([chat reference])
- Maximum-tokens field: `max_completion_tokens` (covers visible and reasoning tokens). `max_tokens` is deprecated
  and "not compatible with o1 series models"; "Reasoning models will only work with the `max_completion_tokens`
  parameter when using the Chat Completions API." ([chat reference], [reasoning models])
- Parameters reasoning models refuse: "Reasoning models other than GPT-6 Astra don't support" `temperature`,
  `top_p`, `presence_penalty`, `frequency_penalty`, `logprobs`, `top_logprobs`, `logit_bias`, `max_tokens`. The
  GPT-6 table on the same page marks `temperature` and `top_p` as supported for all seven GPT-6 models; the two
  statements do not fully agree. ([reasoning models])
- Temperature range: not confirmed (the v1 reference gives the type "number or null" without a range).
- Tool name rules: "a-z, A-Z, 0-9, or contain underscores and dashes, with a maximum length of 64". ([chat reference])
- Model name shape: a deployment name chosen by the customer. Its allowed characters and length: not confirmed.
- The shape of a tool call in an answer: `choices[].message.tool_calls[]` with `id`, `type: "function"`,
  `function.name`, `function.arguments` (a JSON string). In a stream: `delta.tool_calls[]` with `index` (required),
  and `id`, `type`, `function.name`, `function.arguments` in pieces. ([chat reference])
- The shape of a tool result in a request: a message with `role: "tool"`, `tool_call_id` and `content`; one message
  per call. ([chat reference], [function calling])
- Finish reasons: `stop`, `length`, `tool_calls`, `content_filter`, `function_call` (deprecated form).
  `content_filter` means part or all of the answer was withheld by the filter. ([chat reference], [content filter])
- Azure additions in an answer: `choices[].content_filter_results`, top-level `prompt_filter_results[]` (each with
  `prompt_index` and `content_filter_results`), `message.reasoning_content`, `message.refusal`. Response header
  `apim-request-id` is the request id for support. ([chat reference], [filter annotations])
- Token usage: `usage.prompt_tokens`, `completion_tokens`, `total_tokens`, with
  `completion_tokens_details.reasoning_tokens` and `prompt_tokens_details.cached_tokens`. ([chat reference])
- Error body shape:
  - The v1 reference describes the error as an object with `code` (string or null, required), `message` (required),
    `param`, `type` and `inner_error`. ([chat reference])
  - The filter page's example wraps it: `{"error": {"message": "...", "type": null, "param": "prompt", "code":
    "content_filter", "status": 400}}`. ([content filter])
  - The older annotations page reads the detail from `error.innererror.content_filter_results` (no underscore),
    the v1 reference names the field `inner_error`. Read both spellings. ([filter annotations], [chat reference])
- Content-filter refusals:
  - Prompt refused: HTTP 400, `error.code` `content_filter`, `param` `prompt`. Not to be retried. ([content filter])
  - Answer refused, no stream: HTTP 200, `finish_reason` `content_filter`, no content ("In rare cases with longer
    responses, a partial result can be returned"). ([content filter])
  - Answer refused in a stream: HTTP 200, the stream goes on until the filter hits, the last chunk for that choice
    has `finish_reason` `content_filter`. The prompt and completion tokens produced so far are billed.
    ([content filter], [content streaming])
  - Filter not run: HTTP 200 with `content_filter_results.error` (`code` `content_filter_error`). ([content filter])
  - Stream shape to tolerate: the first chunk can have empty `id`, `object` and `model`, an empty `choices` list
    and `prompt_filter_results`; with the asynchronous filter there are chunks whose choice has no `delta`, only
    `content_filter_results` and `content_filter_offsets`. The page's sample also shows the first field spelled
    `prompt_annotations` once. In default streaming, text arrives in buffered pieces, not token by token.
    ([content streaming])
  - Filter categories and severities (`hate`, `sexual`, `violence`, `self_harm` with `safe`/`low`/`medium`/`high`;
    `jailbreak`, `indirect_attack`, `profanity`, `protected_material_text`, `protected_material_code`, custom
    blocklists) are in the reference. Turning filters off needs Microsoft's approval. ([chat reference],
    [content filter])
- Unknown deployment: not confirmed. No reference page states the status and code; only forum threads were found,
  which are not a source.
- Wrong API version: not confirmed, same reason.
- Rate limit: HTTP 429. Header `retry-after-ms` (milliseconds) is "Included in 429 responses"; a note on the same
  page says the OpenAI client respects `retry-after`. Every answer carries `x-ratelimit-limit-requests`,
  `x-ratelimit-limit-tokens`, `x-ratelimit-remaining-requests`, `x-ratelimit-remaining-tokens`,
  `x-ratelimit-reset-requests`, `x-ratelimit-reset-tokens`. A 429 can mean the deployment's own limit (message
  contains "Rate limit is exceeded") or shared capacity ("temporarily unable to process your request"); both are to
  be retried after the wait. The `code` value in a 429 body: not confirmed. ([quota])
- Stream errors on the Responses API arrive as an `error` event inside an HTTP 200. ([responses guide], summary read)

## Data

- Where requests are processed, as the provider states it: it depends on the deployment type the customer chose.
  "**Data Zone** types: The service processes data only within the Microsoft-specified data zone (US, EU, or Asia
  Pacific (APAC))." ([deployment types])
  - Global (`GlobalStandard`, `GlobalProvisionedManaged`, `GlobalBatch`): any Azure region. Microsoft recommends
    this type as the default and new models arrive there first.
  - Data Zone (`DataZoneStandard`, `DataZoneProvisionedManaged`, `DataZoneBatch`): for the EU zone, within the
    Azure EU Data Boundary, which "can include" EFTA countries such as Norway and Switzerland. Microsoft may add
    regions to a zone without notice.
  - Regional (`Standard`, `ProvisionedManaged`): within the Azure geography of the resource, possibly between
    regions of that geography. These arrive last for a new model, with no guaranteed date.
  - Data at rest stays in the geography of the resource for every type. ([deployment types], [data privacy])
  - The type is a property of the deployment, not of the request: nothing in the request selects a region.
- Training: prompts and completions "are NOT used to train any generative AI foundation models without your
  permission or instruction", and are not available to OpenAI or to other customers. Off by default, no switch
  needed. ([data privacy])
- What is stored without the customer asking:
  - Nothing by the model or the content filter.
  - Abuse monitoring may store sampled prompts and completions for human review by Microsoft staff, in the
    geography of the resource. The number of days: not confirmed (not on the pages read). ([data privacy],
    [abuse monitoring])
  - The opt-out is "modified abuse monitoring": an application form, open only to customers who meet Microsoft's
    Limited Access criteria; when approved, the storing and the human review stop, automated review continues. It
    is set per subscription and shows as the capability `ContentLogging` with the value `false`. There is no
    request field for it. ([data privacy], [abuse monitoring])
  - Change dated 17 November 2026: for models made available on or after 1 November 2026 the opt-out "will no
    longer be available, beginning on a future date to be announced", also for customers already approved, with at
    least 30 days' notice per model. ([data privacy], [abuse monitoring])
  - (Corrected 2026-12-16.) The bullet above is out of date. The [data privacy] and [abuse monitoring] pages
    (change-log entry 15 December 2026, read 2026-12-16) now say modified abuse monitoring stays for "models made
    available before January 15, 2027" for approved customers, and "For models first made available on or after
    January 15, 2027, Modified Abuse Monitoring will no longer be available". The cut-off is 15 January 2027, not
    1 November 2026, and it is no longer "a future date to be announced". See "The Responses format", 6.
- The option not to store requests, per API:
  - Chat Completions: `store` (boolean or null) asks to keep the output "for use in model distillation or evals
    products". It is an opt-in; the default is not stated on the page. The feature's own guide is now under the
    "classic" documentation and titled deprecated (from a search summary; the page itself was not opened, its newer
    address returned 404). ([chat reference])
  - Responses API: stores by default; "By default, response data is retained for 30 days." `store: false` makes it
    stateless, and the caller then resends the earlier items itself. ([responses guide], summary read; [data privacy])

## Microsoft Copilot

- Microsoft Copilot is not a model API. What exists is the Microsoft 365 Copilot Chat API (preview) under Microsoft
  Graph: it starts and continues conversations with Microsoft 365 Copilot, grounded in the organisation's Microsoft
  365 content and web search, "all within the Microsoft 365 trust boundary". ([Copilot Chat API])
- It cannot serve as a chat model for this library: no model choice, no custom tools ("doesn't support tools such as
  code interpreter"), "only responds with textual responses", no structured output option on the page, conversations
  are kept by the service, and each user needs a Microsoft 365 Copilot add-on licence. It has a synchronous endpoint
  and a streamed one (server-sent events, `text/event-stream`). ([Copilot Chat API])
- Its sign-in (Graph permissions) and whether production use is allowed: not confirmed on the page read. A search
  summary of its reference page reports the endpoint `POST /beta/copilot/conversations` and a statement that
  production use is not supported.
- Consumer and Copilot Chat: a search summary of Microsoft's Copilot Chat FAQ reports "No, we don't offer an API".
  Not confirmed: the FAQ address (learn.microsoft.com/en-ca/copilot/faq) now leads to another article
  (https://learn.microsoft.com/en-us/copilot/plan/copilot-overview) that does not contain the sentence.
- So the preset named "Microsoft Copilot / Azure OpenAI" reaches Azure OpenAI only.

## The Responses format

Read on 2026-12-16, for task LG-34 (the Responses adapter). Every fact in this section was read that day on the linked
Microsoft page; where a page could only be read in part, the item says so. Pages used, with the date in each page's
own metadata:

- [responses guide]: https://learn.microsoft.com/en-us/azure/foundry/openai/how-to/responses (metadata 2026-08-18,
  although its model list already names a version dated 2026-12-11). Read: the second half (from character 100,000)
  as full text, including the whole "Encrypted reasoning" section and "Troubleshooting"; the first half through
  verbatim extracts of the streaming, guardrails, API-version, retention and supported-models parts, the rest of the
  first half (function calling, MCP, code interpreter) through a summary.
- [responses reference]: https://learn.microsoft.com/en-us/rest/api/microsoft-foundry/azureopenai/responses (API
  version v1, metadata 2026-07-09). Read in three parts; the request table, the error table and the components listed
  below were read as text.
- [reasoning models]: https://learn.microsoft.com/en-us/azure/foundry/openai/how-to/reasoning (metadata 2026-12-16).
- [structured outputs]: same address as above (metadata 2026-08-24).
- [function calling]: same address as above (metadata now 2026-08-25). It covers Chat Completions only and sends the
  reader to the [responses guide] for the Responses form.
- [data privacy]: same address as above (metadata 2026-12-15, change-log entry 15 December 2026).
- [abuse monitoring]: same address as above (metadata 2026-12-15).
- [content streaming]: same address as above (metadata 2026-12-16). It now covers Chat Completions only.
- [v1 guide]: same address as above (metadata 2026-06-05).

Every example below is synthetic.

### 1. Address, version, sign-in

- Create: `POST {endpoint}/openai/v1/responses`, where `{endpoint}` is the resource address, for example
  `https://YOUR-RESOURCE-NAME.openai.azure.com`. Other operations on the same path: `GET`, `DELETE`
  `.../responses/{response_id}`, `POST .../responses/{response_id}/cancel`, `GET .../responses/{response_id}/input_items`;
  the guide also shows `POST .../responses/compact`. ([responses reference], [responses guide])
- `api-version`: optional query parameter, values `v1` or `preview`, "`v1` if not otherwise specified". The example
  request on the reference page still carries `?api-version=v1`; the guide's and the [v1 guide]'s REST examples send
  none. Build to the table: send nothing. ([responses reference], [v1 guide])
- The guide asks the reader to "confirm that your resource region supports the Responses API" and lists 32 regions.
  A request to a resource in another region: its status and code are not stated. ([responses guide])
- Sign-in on this endpoint: the reference accepts "any one" of `api-key: <key>`, the key in the `authorization`
  header, or OAuth 2.0 with scope `https://cognitiveservices.azure.com/.default`. The guide's REST examples use
  `api-key` and `Authorization: Bearer <token>`, and its code uses the scope `https://ai.azure.com/.default`; its
  troubleshooting part says, for a 401 or 403 with Entra ID, verify the token "is scoped for
  `https://ai.azure.com/.default`". The two scopes stay as recorded under "Signing in". ([responses reference],
  [responses guide])
- `model` holds the deployment name: "404: Confirm `model` matches your deployment name." ([responses guide])
- Response header: `apim-request-id`, "A request ID used for troubleshooting purposes", on success and on error. No
  other response header is listed for this operation. ([responses reference])
- Preview features are reached by a header, for example the guide's image-generation sample sends
  `x-ms-oai-image-generation-deployment` and `api_version: preview` as headers. Not needed for text chat.
  ([responses guide])

### 2. Request fields

All body fields are optional in the reference table. Many descriptions are blank there; defaults below come from the
response schema (which echoes the request) unless stated. ([responses reference])

| Field | What Microsoft documents | Link |
|---|---|---|
| `model` | string; the deployment name (see 1) | [responses reference], [responses guide] |
| `input` | a string or a list of input items (see 3) | [responses reference] |
| `instructions` | string or null; no description | [responses reference] |
| `store` | boolean or null; **no default stated in the reference**. The guide: "By default, response data is retained for 30 days." The [reasoning models] page shows a sample answer for a request without `store` that echoes `"store": true`. So: stored unless `false` is sent. `store=false` is "stateless mode" | [responses reference], [responses guide], [reasoning models] |
| `include` | list; values `file_search_call.results`, `web_search_call.results`, `web_search_call.action.sources`, `message.input_image.image_url`, `computer_call_output.output.image_url`, `code_interpreter_call.outputs`, `reasoning.encrypted_content`, `message.output_text.logprobs`. With `store=false`: "Stateless responses return encrypted content by default; the `include` parameter remains supported for compatibility." Microsoft's own stateless samples still send `include: ["reasoning.encrypted_content"]` | [responses reference], [responses guide], [reasoning models] |
| `previous_response_id` | string or null. With `store=false`: "Don't use `previous_response_id` for an unstored response." | [responses reference], [responses guide] |
| `conversation` | string or `{id}`; items of a stored conversation are prepended and the new items "automatically added". Stateful; never to be sent by this library | [responses reference] |
| `background` | boolean or null. "Background mode requires `store=true`. Stateless requests are not supported." Never to be sent | [responses guide] |
| `tools` | list of tools; a function tool is `{type: "function", name, description, parameters, strict}` at the top level. In the reference table `name`, `parameters` (object or null) and `strict` (boolean or null) are marked required, `description` optional; a further optional `defer_loading`. The default of `strict` is not stated. Other tool types listed: `code_interpreter`, `file_search`, `computer_use_preview`, `web_search`, `mcp`, `image_generation`, `local_shell`, `shell`, `custom`, `web_search_preview`, `apply_patch`, `computer`, `namespace`, `tool_search`; the reference notes twice "web_search is not yet available via Azure OpenAI" | [responses reference] |
| `tool_choice` | `none`, `auto`, `required`, or an object. Forcing one function: `{"type": "function", "name": "..."}` (name at the top level, not nested). Also `{"type": "allowed_tools", "mode": "auto"/"required", "tools": [...]}` | [responses reference] |
| `parallel_tool_calls` | boolean or null; default true in the response schema. "Azure OpenAI doesn't support parallel function calls with structured outputs, so set `parallel_tool_calls` to `false`." Not supported on the o-series rows and on `gpt-5.4-mini`, `gpt-5.1-codex-mini`, nor with `reasoning_effort` `minimal` | [responses reference], [structured outputs], [reasoning models] |
| `max_tool_calls` | integer or null; no description | [responses reference] |
| `text` | `{format, verbosity}`. `format` is `{type: "text"}` (default), `{type: "json_object"}` (older JSON mode), or `{type: "json_schema", name, schema, strict, description}` with `type`, `name`, `schema`, `strict` as siblings. `name`: "a-z, A-Z, 0-9, or contain underscores and dashes, with a maximum length of 64". `verbosity`: `low`, `medium`, `high` | [responses reference], [structured outputs] |
| `max_output_tokens` | integer or null; no range given. It covers "reasoning tokens, visible output tokens, and formatting tokens". GPT-6 models: at most 128,000 output tokens | [responses reference], [reasoning models] |
| `temperature`, `top_p` | number or null; both default 1 in the response schema; no range given. Reasoning models "other than GPT-6 Astra" do not support them, while the GPT-6 table marks both supported for all GPT-6 models (same conflict as recorded under "Limits and shapes") | [responses reference], [reasoning models] |
| `stream` | boolean or null; `stream_options` holds only `include_obfuscation` | [responses reference] |
| `reasoning` | `{effort, summary, generate_summary}` in the reference; effort values there `none`, `minimal`, `low`, `medium`, `high`, `xhigh`. The [reasoning models] page adds `max` (GPT-6 and GPT-5.6 on the Responses API only), `reasoning.context` (`auto`, `current_turn`, `all_turns`), `reasoning.mode` (`standard`, `pro`), `reasoning.experimental.persistent`. `gpt-6.3-astra` does not support `none`. `summary`: `auto`, `concise`, `detailed` ("gpt-5 series do not support concise") | [responses reference], [reasoning models] |
| `truncation` | string or null; no values listed for the request; default `disabled` in the response schema | [responses reference] |
| `metadata`, `prompt`, `prompt_cache_key`, `prompt_cache_retention`, `top_logprobs`, `context_management` | listed, mostly without description | [responses reference] |
| `user` | deprecated, replaced by `safety_identifier` and `prompt_cache_key` | [responses reference] |
| `safety_identifier` | a stable per-end-user id; maxLength 64 in the reference, "128 characters or fewer" on the [abuse monitoring] page (the two disagree). The latter page: "For some use cases of Foundry Models sold by Azure, the system blocks requests without safety identifiers", and it is required in the "Trusted Access Limited Access program" | [responses reference], [abuse monitoring] |
| `service_tier` | not listed for this operation | [responses reference] |

### 3. Input and output items

- Input items (discriminator `type`): `message` (the "easy input message": `role` `user`, `assistant`, `system` or
  `developer`; `content` a string or a content list; optional `phase`, `status`), `function_call`,
  `function_call_output`, `reasoning`, `item_reference`, `compaction`, and the tool-specific items; plus an Azure
  item `tool_approval_response`. The reference marks `type: "message"` required on a message; Microsoft's samples send
  `{"role": "user", "content": "..."}` without it. ([responses reference], [responses guide])
- Output items: `function_call`, `reasoning`, `compaction`, the tool-specific items, an Azure item
  `tool_approval_request`, and the assistant message. **The reference disagrees with itself on the message type:** the
  output discriminator lists `output_message`, the message schema says `type` is "Always `message`", and Microsoft's
  structured-outputs sample filters `item.type === "message"`. Read `message` and accept `output_message`.
  ([responses reference], [structured outputs])
- Assistant message: `{type: "message", id, role: "assistant", status, content: [...], phase}`; content parts
  `{type: "output_text", text, annotations, logprobs}` and `{type: "refusal", refusal}`. ([responses reference])
- `phase`: `commentary` or `final_answer`. "For models like `gpt-5.3-codex` and beyond, when sending follow-up
  requests, preserve and resend phase on all assistant messages — dropping it can degrade performance."
  ([responses reference], [reasoning models])
- Function call (output and input alike): `{type: "function_call", id, call_id, name, arguments, status, namespace}`;
  `arguments` is a JSON string; `id` (read-only) and `call_id` are both marked required, also on the input form.
  ([responses reference])
- Function result: `{type: "function_call_output", call_id, output}`; `call_id` 1 to 64 characters; `output` a string
  or a list of text, image or file parts. ([responses reference], [responses guide])
- Reasoning: `{type: "reasoning", id, summary: [{type: "summary_text", text}], content, encrypted_content, status}`;
  `id` and `summary` are marked required. Sample from the reasoning page: `{"id": "rs_…", "type": "reasoning",
  "summary": [], "encrypted_content": "…", "status": null}`. ([responses reference], [reasoning models])
- How a stateless caller continues, as Microsoft writes it ([responses guide], "Encrypted reasoning"):
  1. "Set `store=false`."
  2. "Preserve all returned output items in their original order, including reasoning items with an
     `encrypted_content` property."
  3. "On the next call, include those items with the other relevant conversation items in `input`, and continue to
     set `store=false`."
  The samples append every output item as returned (`model_dump`), then the `function_call_output` items with the
  matching `call_id`. "Keep encrypted reasoning items intact; don't attempt to read or modify their encrypted
  contents." For tool calls: "send every reasoning item, function call item, and function call output item since the
  last user message"; "keep everything between the last user message and your function call output intact".
  ([responses guide], [reasoning models])
- `reasoning.context`: whether earlier turns' reasoning is used depends on it; `all_turns` (default on GPT-5.6 and
  GPT-6) renders replayed compatible reasoning items, `current_turn` (default on GPT-5.4 and GPT-5.5) does not. The
  answer reports the mode it used in `reasoning.context`. ([reasoning models])
- Replay through a gateway: "If the service returns `invalid_encrypted_content`, inspect the error and the resource
  routing". Its status is not stated. ([responses guide])

### 4. Streaming

- `stream: true` gives server-sent events. The reference's event list includes `response.created`,
  `response.in_progress`, `response.queued`, `response.output_item.added`, `response.output_item.done`,
  `response.content_part.added`, `response.content_part.done`, `response.output_text.delta` (`delta`, `item_id`,
  `output_index`, `content_index`), `response.output_text.done` (`text`), `response.refusal.delta`/`.done`,
  `response.function_call_arguments.delta` (`delta`, `item_id`, `output_index`),
  `response.function_call_arguments.done` (`arguments`, `name`, `item_id`), `response.reasoning_summary_*`,
  `response.reasoning_text.*`, `response.completed`, `response.incomplete`, `response.failed`, `error`, and the
  events of the built-in tools. Every event has `sequence_number`. ([responses reference])
- End of a stream: `response.completed`, `response.incomplete` and `response.failed` carry the whole response object
  (with `status`, `output`, `usage`, `incomplete_details`, `error`, `content_filters`). Whether a `data: [DONE]` line
  or `event:` lines are sent: not stated on any page read. ([responses reference])
- Usage: `usage.input_tokens`, `input_tokens_details.cached_tokens`, `output_tokens`,
  `output_tokens_details.reasoning_tokens`, `total_tokens`; in a stream it arrives inside the final response object.
  No `include_usage` switch exists. ([responses reference], [reasoning models])
- Errors inside a stream: "the HTTP response code is 200 (success), but the error event in the stream includes
  details". Error types `server_error` (as 500), `too_many_requests` (429), `forbidden` (403), `user_error` (400). "You
  aren't charged for tokens generated during failed streaming responses." **Two shapes are documented:** the guide's
  sample nests it, `{"type": "error", "error": {"type": "too_many_requests", "code": "no_capacity", "message": "…",
  "param": null, "headers": {…}}}`; the reference's `error` event is flat, `{type: "error", code, message, param,
  sequence_number}`. Read both. ([responses guide], [responses reference])
- A dropped stream can be resumed only for stored background responses (`GET …?stream=true&starting_after=n`), so
  not in stateless use. ([responses guide])
- The [content streaming] page (default and asynchronous filter) now describes Chat Completions only; how the
  asynchronous filter behaves in a Responses stream is not stated.

### 5. Errors and content filters

- Error body (status `default`): `{code (string or null, required), message (required), param, type, inner_error}`.
  The guide's content-filter example wraps it in `{"error": {…}}`. Status codes per case are not listed in the
  reference. ([responses reference], [responses guide])
- Answer statuses: `completed`, `failed`, `in_progress`, `cancelled`, `queued`, `incomplete`.
  `incomplete_details.reason`: `max_output_tokens` or `content_filter`. `error` (on a failed response): `{code,
  message}`, codes `server_error`, `rate_limit_exceeded`, `invalid_prompt`, `vector_store_timeout` and image codes.
  "Check `status` on every response"; an incomplete answer can come "before the model produces any visible output".
  ([responses reference], [reasoning models])
- Prompt blocked: HTTP 400, `error.code` `content_filter`, example message "The response was filtered due to the prompt
  triggering content management policy." ([responses guide])
- Filter results on an answer: "Instead of the `prompt_filter_results` and `content_filter_results` fields that chat
  completions return, the response object includes a top-level `content_filters` array", a "Microsoft Foundry
  extension". Each entry: `blocked`, `source_type` (`prompt` or `completion`), `content_filter_results` (`hate`,
  `sexual`, `violence`, `self_harm` with `filtered` and `severity` `safe`/`low`/`medium`/`high`; `jailbreak`,
  `indirect_attack`, `profanity`, `protected_material_text`, `protected_material_code`, `task_adherence`,
  `personally_identifiable_information`, `ungrounded_material`, `custom_blocklists`, `custom_topics`, and `error` with
  an integer `code` when filtering could not run), `content_filter_offsets` (`check_offset`, `start_offset`,
  `end_offset`), optional `tool_call_id`. In annotation mode `blocked` and `filtered` stay false.
  ([responses guide], [responses reference])
- Answer blocked: the reference allows `status: "incomplete"` with `incomplete_details.reason: "content_filter"`. A page
  saying which HTTP status and which `content_filters` content come with it: not found (only forum threads, which are
  not a source).
- Astra models: the service can end a Responses "session" and return "a safety annotation code
  misalignment-enforcement"; "the given session is unable to be resumed". Where the code appears in the answer, and
  what a session is under `store=false`: not stated. ([responses guide])
- Other statuses stated: 401/403 (key or token scope), 404 (`model` is not a deployment name). ([responses guide])
- Retry headers on this endpoint: none listed in the reference. The 429 headers recorded under "Limits and shapes"
  come from the [quota] page, which does not name an API; whether they are sent on `/responses`: not confirmed.

### 6. Data: `store: false` at Azure

- Stored by default: "By default, response data is retained for 30 days. Delete a stored response by ID."
  ([responses guide])
- Where stored data lives: in the Foundry resource "within the same geography as the resource", encrypted at rest
  (Microsoft keys by default, customer-managed key optional), deletable by the customer. The Responses API "stores
  message history and other content related to message history". ([data privacy])
- Stateless use with encrypted reasoning is documented and supported: the guide's "Encrypted reasoning" section and the
  reasoning page's "Preserve reasoning without stored responses" both describe it, with samples for a follow-up turn
  and for a tool loop. "**Your application is responsible for retaining it securely and passing it back on a
  subsequent request.**" ([responses guide], [reasoning models])
- What `store: false` does not cover: "Setting `store=false` isn't a blanket guarantee of zero retention across every
  service process. For service-side storage and abuse-monitoring details, see" the [data privacy] page.
  ([responses guide]) Abuse monitoring applies to Responses requests as to any other: sampled prompts and answers may be
  stored for human review in the resource's geography, unless the subscription is approved for modified abuse
  monitoring. The number of days is still not stated on either page. ([data privacy], [abuse monitoring])
- **Changed since 2026-11-27:** the [data privacy] and [abuse monitoring] pages (change-log entry 15 December 2026) now
  say modified abuse monitoring stays for "models made available before January 15, 2027" for approved customers, and
  "For models first made available on or after January 15, 2027, Modified Abuse Monitoring will no longer be
  available". This replaces the 1 November 2026 cut-off and the "future date to be announced" recorded under "Data"
  above, which is now out of date.
- Training: unchanged; prompts and completions are not used to train foundation models without the customer's
  permission. ([data privacy])

### 7. Models

- The [reasoning models] tables (dated 2026-12-16) mark the Responses API supported for every reasoning model listed,
  and Chat Completions absent for the same ten as before: `gpt-5.4-pro`, `gpt-5.3-codex`, `gpt-5.2-codex`,
  `gpt-5.1-codex-max`, `gpt-5.1-codex`, `gpt-5.1-codex-mini`, `gpt-5-pro`, `gpt-5-codex`, `codex-mini`, `o3-pro`. No
  change to that list.
- New since 2026-11-27: `gpt-6.3-astra` (version 2026-12-11). Chat Completions, Responses and streaming are marked
  supported, but function tools work "only on the Responses API", and it "doesn't support `none`" as an effort. The
  table under "Newest models" was updated for this. Asking `none` on these models is refused with
  "Unsupported value: 'reasoning_effort' does not support 'none' with this model." (status not stated).
  ([reasoning models])
- The [responses guide]'s "Supported models" list starts with `gpt-6.3-astra` 2026-12-11 and runs back to `gpt-4o`,
  `gpt-4.1` and the o-series. ([responses guide])
- Structured output on the Responses API uses the same schema subset and limits as recorded for Chat Completions
  ("apply to both the Chat Completions API and Responses API"). ([structured outputs])

### Differences from OpenAI's Responses API that Microsoft's pages state

The comparison is limited to what Microsoft writes as Azure-specific and to what `openai.md` records; OpenAI's own
Responses reference was not read for this section.

- `model` is a deployment name; the address is the customer's resource; sign-in by `api-key` or an Entra token; an
  optional `api-version` query parameter.
- `content_filters` on the response object, and HTTP 400 `content_filter` for a blocked prompt; the Azure output and
  input items `tool_approval_request` and `tool_approval_response`.
- Mid-stream errors arrive as an `error` event inside HTTP 200, with the four Azure error types.
- "web_search is not yet available via Azure OpenAI"; image generation has no streaming in Responses; PDF upload with
  `purpose="user_data"` is not supported.
- Background mode needs `store=true`.
- "Azure OpenAI doesn't support parallel function calls with structured outputs."
- With `store=false`, encrypted reasoning is returned without asking; `include` is kept "for compatibility".
- The Astra "misalignment-enforcement" monitor runs on the Responses API and not on Chat Completions.

## Not confirmed

- Which Entra ID scope a resource accepts (`https://ai.azure.com/.default` or
  `https://cognitiveservices.azure.com/.default`); both are documented.
- The status and error code for an unknown deployment and for a wrong `api-version`. Tried: the v1 chat reference,
  the dated reference, a search of learn.microsoft.com (only forum threads).
- The `code` value in a 429 body, and whether `retry-after` (seconds) is sent next to `retry-after-ms`.
- The status and code of the "Function tools with reasoning_effort are not supported" failure.
- Whether `GET /openai/v1/models` returns deployments, base models or both; a deployment list a data-plane key can
  call was not found (deployments are managed through the control plane at `management.azure.com`, which takes an
  Azure management token).
- The dated reference for chat (`?view=rest-microsoft-foundry-2024-10-21`): the address returned the v1 content, so
  the dated request and error schema were not read; a retirement date for dated versions was not found.
- Temperature range; deployment name rules.
- Whether `response_format` with a schema and `tools` may be sent in the same request.
- The default of `store` on Chat Completions; the stored-completions guide (404 at
  `/azure/foundry/openai/how-to/stored-completions`).
- How long abuse-monitoring data is kept.
- The Responses guide: re-read on 2026-12-16. Its second half was read in full and the parts of its first half used in
  "The Responses format" were read verbatim; the rest of the first half (function-calling, MCP and code-interpreter
  examples) only through a summary.
- Responses format, still open after 2026-12-16 (tried: the [responses guide], the [responses reference] in three
  parts, the [reasoning models], [structured outputs], [function calling], [content streaming], [data privacy],
  [abuse monitoring] and [v1 guide] pages, and a search of learn.microsoft.com, which found only forum threads):
  - the default of `store` as a stated value (only implied by the 30-day sentence and a sample answer);
  - the default of `strict` on a function tool, and whether a function tool without `strict` is accepted (the
    reference marks it required);
  - whether an input `function_call` item without `id`, or a `reasoning` item without `id`, is accepted (the
    reference marks both required; Microsoft's samples always replay the items as returned);
  - the allowed values of `truncation` in a request, and ranges for `temperature`, `top_p` and `max_output_tokens`;
  - whether a stream ends with `data: [DONE]` and whether `event:` lines are sent;
  - which of the two documented shapes the mid-stream `error` event has (nested `error` object or flat fields);
  - the HTTP status and the `content_filters` content when an answer is blocked (`incomplete_details.reason`
    `content_filter`), and how the asynchronous filter behaves in a Responses stream;
  - the status of `invalid_encrypted_content`, of the `none` effort refusal, and of a resource in a region without
    the Responses API;
  - where the Astra `misalignment-enforcement` code appears and what "session" means under `store=false`;
  - whether the 429 headers of the quota page are sent on `/responses`;
  - the maximum length of `safety_identifier` (64 in the reference, 128 on the abuse-monitoring page), and which use
    cases block requests without one;
  - a field-by-field comparison with OpenAI's own Responses reference (not read for this section; `openai.md` does
    not record it).
- The "Data" section above gave the 17 November 2026 cut-off for modified abuse monitoring; the pages read on
  2026-12-16 replace it with 15 January 2027 (see "The Responses format", item 6). Corrected 2026-12-16: the "Data"
  section now carries a correction bullet under the old one.
- The current content-filter and annotations pages are the "classic" ones; `/azure/foundry/openai/concepts/content-filter`
  returned 404.
- Copilot: the Graph permissions of the Chat API, its production-use statement, and the "no API" sentence for
  Copilot Chat.
