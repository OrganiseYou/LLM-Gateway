# Fixtures of the connection check

The responses the tests of the connection check (`tests/Unit/Adapter/Shared/ConnectionCheckTest.php`) script on the
fake transport, in the chat-completions format of `Adapter\OpenAiCompatible\ChatCompletionsAdapter`.
`tests/Support/ConnectionCheckFixtures.php` reads them.

Every file was written by hand from the shapes recorded in `docs/providers/` and used by the fixtures under
`tests/fixtures/openai-compatible/default`. Nothing was captured from an account: ids, model names and text are made
up. `{{code}}` in `failed.json` is replaced by the provider code a test asks for.

- `models_with_the_model.json`, `models_without_the_model.json`: a model list that holds `example-chat-1`, and one
  that does not.
- `text_answer.json`: the answer "ok" to the plain question of the check.
- `tool_call.json`: a call of the check's tool `echo_word` with readable arguments.
- `structured_valid.json`, `structured_invalid.json`: a structured answer that fits the check's schema, and one that
  does not (its member has another name).
- `stream.sse`: the answer "ok" as a stream, with the usage in its own chunk.
- `stream_failed.sse`: a stream that breaks off with an error inside it after its first piece of text. The error
  object has the documented shape of the error body.
- `failed.json`: the error body of a failed request.
