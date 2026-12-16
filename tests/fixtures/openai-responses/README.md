# Fixtures of the Responses format

The responses of servers that speak the Responses format, for `Adapter\OpenAiResponses\ResponsesAdapter`.
`tests/Support/ResponsesFixtures.php` hands them to the shared test set (decision G183).

Every file was written from the shapes recorded in the sections "The Responses format" of `docs/providers/openai.md`,
`docs/providers/azure-openai.md` and `docs/providers/grok.md` (read 2026-12-16). Nothing was captured from an account:
ids (`resp_synthetic…`, `msg_synthetic…`, `fc_synthetic…`, `rs_synthetic…`, `call_synthetic…`), model names,
encrypted content and text are made up. `{{echo}}` in an error body is replaced by the text the test set asks to
repeat.

- `<case>.json`: the whole response object for one case of `Testing\ContractFixture`, with the request settings a
  server echoes back beside it (`reasoning`, `text`, `tools`, `truncation`, `store` and others), which the adapter
  reads past.
- `<case>.sse`: the same answer as a stream: `response.created`, `response.in_progress`, per item its
  `response.output_item.added`, its deltas and its `response.output_item.done`, then the terminal event with the whole
  response. Every event has an `event:` line and a `data:` line whose JSON repeats the type and carries
  `sequence_number`. The test support cuts a chunk after every delta and every finished item.
- `failed.json`: the error body of a failed request. `error_in_body.json`: an error under a status 200.
  `error_in_stream.sse`: an `error` event as the first event of a stream.

There are two sets, one folder each, and one contract test class runs on each. They differ in the shapes that differ
between the three providers; every other shape is the same in both.

## `pieces`

`tests/Contract/ResponsesContractTest.php`, on the options of the entries `openai` and `openai-eu`, with both settings
that are sent as headers filled in.

- A call arrives with its `call_id` and `name` in its added item and its arguments in
  `response.function_call_arguments.delta` pieces, joined per `output_index`.
- A text arrives in `response.output_text.delta` pieces, with `obfuscation` beside them; the content part events
  (`response.content_part.added`/`.done`, `response.output_text.done`) are read past.
- The stream ends with the terminal event, without `data: [DONE]`.
- `failed.json`: the documented `{"error": {"message", "type", "param", "code"}}`.
- `error_in_body.json`: a response with `status: "failed"` and an `error` with a `code`.
- `error_in_stream.sse`: the flat `error` event, `{"type": "error", "code", "message", "param"}`.

## `whole-calls`

`tests/Contract/ResponsesWholeCallsContractTest.php`, on the options of the entry `grok`.

- A call arrives whole, with its arguments, in its added and its done item; there are no argument deltas. Its members
  stand in the order of the provider's example (`call_id`, `name`, `arguments`, `type`, `id`, `status`).
- The usage has the provider's own fields beside the standard ones (`cost_in_usd_ticks`, `num_sources_used`,
  `server_side_tool_usage_details`), which the adapter reads past.
- The stream ends with the terminal event and then `data: [DONE]`.
- `failed.json`: a flat body with a top-level `code`, the one place the provider names a code (place not stated).
- `error_in_body.json`: a response without a `status`, with an `error` object and an empty `output`.
- `error_in_stream.sse`: the nested `error` event, `{"type": "error", "error": {"type", "code", "message", "param"}}`.

## The cases in both sets

- `tool_call_with_opaque_data.*`: a `reasoning` item (with a summary and `encrypted_content`) before the call. Both
  hold the words `opaque-tracer`; the text and the call do not. The adapter keeps the whole output list as the opaque
  part, and the stream gives the same part, byte for byte, as the whole answer.
- Every other answer with a call has an opaque part too: the call item with its ids goes back as it came.
- `refused.*`: a message item with a `refusal` part; in a stream its text arrives as `response.refusal.delta` pieces.
- `withheld.*`: `status: "incomplete"` with `incomplete_details.reason: "content_filter"` and no output.
- `cut_off.*`: `status: "incomplete"` with `incomplete_details.reason: "max_output_tokens"`.
- `empty_answer.*`: a message item with an empty text (`pieces`), or an empty output (`whole-calls`).
- The answers without a call hold no reasoning item and no message with a `phase`: an answer of plain text has no
  opaque part, and the shared test set checks that.
