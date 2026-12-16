# Fixtures of the model lists

One answer of a model list per row of the table in `docs/design/adapters.md`, section 10, for the test
`tests/Unit/Presets/ModelListTest.php`, which runs every entry defined under `tests/Presets` through it.
`tests/Support/ModelListFixtures.php` reads them.

Every file was written by hand from the shape the provider file under `docs/providers/` records for that list (the
heading named in the table's "Source" column). Nothing was captured from an account: ids, names, dates and numbers
are made up. Every card holds a member `example_unknown_member` that no provider documents, and so does the list
itself where it is an object; the test adds more of them to every card.

| File | Row | Shape | What it holds besides plain cards |
|---|---|---|---|
| `openai.json` | `openai`, `openai-eu` | `data[]` with `id` (`openai.md`) | an announced `shutdown_date`; a card without an id |
| `grok.json` | `grok` | `data[]` with `id`, `aliases`, `context_length` (may be null) (`grok.md`, "Model list endpoints") | capabilities and prices, which no field of a model takes |
| `kimi.json` | `kimi`, `kimi-cn` | `data[]` with `id`, `context_length` and three flags (`kimi.md`, "The model list") | |
| `mistral.json` | `mistral`, `mistral-eu` | `data[]` as the schema of `mistral.md` | `deprecation` set on one; `capabilities.completion_chat: false` on one (not for chat) |
| `mistral-bare.json` | `mistral`, `mistral-eu` | a bare list with the key `TYPE`, as the page's own example | the same three cards |
| `stackit.json` | `stackit` | **not confirmed**: the provider shows no answer; the OpenAI shape | an embedding model, which no documented mark tells apart |
| `aleph-alpha.json` | `aleph-alpha` | a bare list of the `/model-settings` cards (`aleph-alpha.md`; the wrapper is **not confirmed**, G201 (4)) | `chat: false` on one, `status: "unavailable"` on one, a card without `chat` (kept, G322 (3)), a card without a name |
| `lighton.json` | `lighton` | a bare list of `/instance/models` with `technical_name` (`lighton.md`) | `enabled: false` on one, a card without `technical_name`; `id` is a uuid, not the model |
| `lm-studio.json` | `lm-studio` | **not confirmed**: the page shows no answer; the OpenAI shape | |
| `customer-server.json` | `silo-ai`, `pleias`, `openai-compatible` | the customer's server; the OpenAI shape (**not confirmed**) | |
| `claude.json` | `claude` | `data[]` with `id`, `display_name`, `max_input_tokens`; `has_more` true (`anthropic.md`) | a next page announced |
| `gemini.json` | `gemini` | `models[]` with `name` (`models/{id}`), `inputTokenLimit`, `supportedGenerationMethods` (`gemini.md`) | a model without `generateContent` (not for chat); `nextPageToken` |
| `cohere.json` | `cohere` | `models[]` with `name`, `endpoints`, `context_length`, `is_deprecated` (`cohere.md`) | `is_deprecated` on one; endpoints without `chat` on one (not for chat); `tokenizer_url` on another host; `next_page_token` |

The rows `vertex-ai`, `vertex-ai-eu` and `azure-openai` request no list and have no file. `azure-openai` is not yet
defined under `tests/Presets` (decision G170).
