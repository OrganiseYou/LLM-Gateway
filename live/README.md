# The live check

`php live/check.php <preset>` runs the connection check and one tiny completion against the **real** provider of one
preset, with **your** key, through the library's PSR-18 bridge and Guzzle, and prints what came back.

> **Warning.** This sends real requests to a real provider with a real key. They may cost money (at most six requests
> per run: up to five for the check, one completion, each with at most 1024 output tokens). Only a person runs it,
> by hand. The test suite, `composer check` and CI never run anything in this folder, and an agent must not run it.

What the script does, in order:

1. Reads the variables of the preset from the environment (nothing else: no file, no `.env`).
2. When one is missing or unusable: prints which variables, by name, and stops with exit code 2. **Nothing is sent**:
   no HTTP client, transport or gateway is built.
3. Otherwise builds Guzzle (no redirects, no proxy, timeouts, no cookies), the PSR-18 bridge and the gateway, prints
   the capabilities the preset reports for the model, runs `Gateway::check()` and prints its five answers.
4. When sign-in and the model passed: sends one completion, "Reply with the single word ok.", and prints the start of
   the text and the finish reason.
5. Names the notes of task LG-27 (`docs/plan/tasks.md`) that list what is not confirmed for this preset.

It never prints a key, a token, a header or a provider's raw body; the address is shown as scheme and host only.
Exit codes: `0` all five answers passed and the completion answered, `1` something failed after sending started, `2`
not run (missing settings, unknown preset).

## Before the first run

```bash
composer install      # with the dev dependencies: Guzzle and the preset definitions under tests/Presets
```

PHP 8.4 or later. Without PHP on the machine, the same through
Docker, passing only the variables you need (never write them into a file in the repository):

```bash
docker run --rm -it -v "$PWD":/app -w /app -e LG_KEY_MISTRAL -e LG_MODEL_MISTRAL php:8.4-cli php live/check.php mistral
```

## The variables

`<ID>` is the preset id in capitals with `-` as `_`: `vertex-ai-eu` becomes `VERTEX_AI_EU`. An empty variable counts
as not set.

| Variable | For |
|---|---|
| `LG_KEY_<ID>` | the key; for `vertex-ai` and `vertex-ai-eu` the access token |
| `LG_NO_KEY_<ID>=1` | only for a preset that accepts a server without sign-in, instead of the key |
| `LG_KEY_KIND_<ID>` | only for `claude`: `bearer_key` (default) or `header_key` |
| `LG_MODEL_<ID>` | the model to check, always required |
| `LG_BASE_URL_<ID>` | the address, where the customer gives one |
| `LG_FIELD_<ID>_<FIELD>` | a setting of the preset |
| `LG_TIMEOUT` | seconds per request, for every preset; default 60, at most 600 |

Run `php live/check.php <preset>` without the variables to see the list for that preset: it sends nothing.

A key in the shell history is a key on the disk. Prefer `read -s LG_KEY_MISTRAL && export LG_KEY_MISTRAL`, or your
password manager's command line, and `unset` the variables after the run.

## Per preset

Where to find each value is taken from the preset's description (`tests/Presets/*.php`) and its provider file under
`docs/providers/`.

### `openai` and `openai-eu` (OpenAI Platform)

| Variable | Needed | Where you find it |
|---|---|---|
| `LG_KEY_OPENAI` / `LG_KEY_OPENAI_EU` | required | an API key of a project in your organization on the OpenAI Platform; for `openai-eu` a key of a project that allows residency in Europe (the organization must first be made eligible by OpenAI's sales team) |
| `LG_MODEL_OPENAI` / `LG_MODEL_OPENAI_EU` | required | a model id your project may use |
| `LG_FIELD_OPENAI_ORGANIZATION` / `LG_FIELD_OPENAI_EU_ORGANIZATION` | optional | the organization id, only when you belong to more than one organization or use a legacy user key |
| `LG_FIELD_OPENAI_PROJECT` / `LG_FIELD_OPENAI_EU_PROJECT` | optional | the project id, in the same cases |

```bash
php live/check.php openai
php live/check.php openai-eu
```

### `claude` (Anthropic)

| Variable | Needed | Where you find it |
|---|---|---|
| `LG_KEY_CLAUDE` | required | an API key from the "API keys" page of the Claude Console |
| `LG_KEY_KIND_CLAUDE` | optional | `bearer_key` (default: `Authorization: Bearer`) or `header_key` (the `x-api-key` header) |
| `LG_MODEL_CLAUDE` | required | a Claude API model id |
| `LG_FIELD_CLAUDE_WORKSPACE_ID` | optional | the workspace id (`wrkspc_…`), when the key is not tied to one workspace |

```bash
php live/check.php claude
```

### `gemini` (Gemini API)

| Variable | Needed | Where you find it |
|---|---|---|
| `LG_KEY_GEMINI` | required | an API key from the API-keys page of Google AI Studio (sent in `x-goog-api-key`) |
| `LG_MODEL_GEMINI` | required | a bare model id such as `gemini-<version>-<tier>` |

```bash
php live/check.php gemini
```

### `vertex-ai` and `vertex-ai-eu` (Gemini on Google Cloud)

| Variable | Needed | Where you find it |
|---|---|---|
| `LG_KEY_VERTEX_AI` / `LG_KEY_VERTEX_AI_EU` | required | a Google Cloud OAuth **access token** (scope `cloud-platform`) of a service account with the permission `aiplatform.endpoints.predict`. It is short-lived (one hour by default): make it just before the run. The script does not renew it; a token that runs out shows as a refused sign-in |
| `LG_MODEL_VERTEX_AI` / `LG_MODEL_VERTEX_AI_EU` | required | a bare model id such as `gemini-<version>-<tier>` |
| `LG_FIELD_VERTEX_AI_PROJECT` | required, unless `LG_BASE_URL_VERTEX_AI` is set | the Google Cloud project id (billing and the API switched on) |
| `LG_FIELD_VERTEX_AI_LOCATION` | required, unless `LG_BASE_URL_VERTEX_AI` is set | the region, such as `europe-west3` |
| `LG_BASE_URL_VERTEX_AI` | optional | a whole base URL ending in `/publishers/google`, for the `global` endpoint or the `us` multi-region |
| `LG_FIELD_VERTEX_AI_EU_PROJECT` | required | the Google Cloud project id, for the EU multi-region |

```bash
php live/check.php vertex-ai
php live/check.php vertex-ai-eu
```

### `cohere`

| Variable | Needed | Where you find it |
|---|---|---|
| `LG_KEY_COHERE` | required | an API key from the dashboard (dashboard.cohere.com/api-keys): a trial key is limited, a production key is made by an organisation admin |
| `LG_MODEL_COHERE` | required | a Cohere model id |
| `LG_BASE_URL_COHERE` | optional | the endpoint URL of your Model Vault, instead of `https://api.cohere.com` |

```bash
php live/check.php cohere
```

### `mistral` and `mistral-eu`

| Variable | Needed | Where you find it |
|---|---|---|
| `LG_KEY_MISTRAL` / `LG_KEY_MISTRAL_EU` | required | an API key made in the Studio console (console.mistral.ai) under "API Keys"; it has an expiry date |
| `LG_MODEL_MISTRAL` / `LG_MODEL_MISTRAL_EU` | required | a model id; for the EU address ask its model list, the models can differ per region |

```bash
php live/check.php mistral
php live/check.php mistral-eu
```

### `grok` (xAI)

| Variable | Needed | Where you find it |
|---|---|---|
| `LG_KEY_GROK` | required | an API key of your team, made on the "API Keys" page of the xAI Console (console.x.ai) |
| `LG_MODEL_GROK` | required | a Grok model id |

```bash
php live/check.php grok
```

### `kimi` and `kimi-cn` (Moonshot AI)

| Variable | Needed | Where you find it |
|---|---|---|
| `LG_KEY_KIMI` | required | an API key from the API Keys page of the international console (platform.kimi.ai); the account needs a top-up before the current models work |
| `LG_KEY_KIMI_CN` | required | an API key made in the console of the mainland China platform (platform.kimi.com); a key of one platform does not work on the other |
| `LG_MODEL_KIMI` / `LG_MODEL_KIMI_CN` | required | a Kimi model id |

```bash
php live/check.php kimi
php live/check.php kimi-cn
```

### `stackit`

| Variable | Needed | Where you find it |
|---|---|---|
| `LG_KEY_STACKIT` | required | an AI Model Serving auth token, made in the STACKIT portal in your project under "AI Model Serving" with "Create token" (shown once) |
| `LG_MODEL_STACKIT` | required | a model id as STACKIT lists it, for example `openai/gpt-oss-120b` |

```bash
php live/check.php stackit
```

### `lighton` (Paradigm)

| Variable | Needed | Where you find it |
|---|---|---|
| `LG_KEY_LIGHTON` | required | an API key made in Paradigm from your profile menu under "API Keys", or by an administrator in the admin panel |
| `LG_MODEL_LIGHTON` | required | the model's technical name as your instance lists it |
| `LG_BASE_URL_LIGHTON` | optional | the address of your own instance, ending in `/api/v3`, instead of `https://paradigm.lighton.ai/api/v3` |

```bash
php live/check.php lighton
```

### `aleph-alpha` (PhariaAI)

| Variable | Needed | Where you find it |
|---|---|---|
| `LG_KEY_ALEPH_ALPHA` | required | a bearer token an administrator makes for a service account in PhariaOS, or that you copy from your profile in PhariaStudio |
| `LG_MODEL_ALEPH_ALPHA` | required | a model your administrator enabled for chat |
| `LG_BASE_URL_ALEPH_ALPHA` | required | the address of the inference API exactly as your administrator gave it, with or without `/v1` |

```bash
php live/check.php aleph-alpha
```

### `lm-studio`, `openai-compatible`, `silo-ai`, `pleias` (a server you run)

| Variable | Needed | Where you find it |
|---|---|---|
| `LG_KEY_<ID>` | required, unless `LG_NO_KEY_<ID>=1` | the key or token you set on the server; for LM Studio a token made under "Manage Tokens" when "Require Authentication" is on |
| `LG_NO_KEY_<ID>` | optional | `1` when the server asks for no key |
| `LG_MODEL_<ID>` | required | the name of the model the server serves (`silo-ai`: for example `LumiOpen/Llama-Poro-2-8B-Instruct`; `pleias`: for example `PleIAs/Baguettotron`) |
| `LG_BASE_URL_<ID>` | `lm-studio`: optional (default `http://localhost:1234/v1`); the others: required | the address of the server |

`<ID>` is `LM_STUDIO`, `OPENAI_COMPATIBLE`, `SILO_AI` or `PLEIAS`. The server must be running and reachable.

```bash
php live/check.php lm-studio
php live/check.php openai-compatible
php live/check.php silo-ai
php live/check.php pleias
```

## Reading the answers

The five answers are those of `Gateway::check()` (`docs/design/connection-check.md`). Each line shows the status
(`yes`, `no`, `not_supported`, `not_run`), and for a `no` the reason, the HTTP status and the provider's code; a `no`
without a reason means the provider answered, but not as the check asked. What to do with each, by section 8 of that
design:

| Answer | `yes` | `no` | `not_supported` |
|---|---|---|---|
| sign-in | nothing | check the key, the token or the address; `credentials_rejected` is a refused key or token, no HTTP status means no response arrived (the server was not reached or timed out) | — |
| model exists | nothing | check the model name | — |
| tool call | where the preset reports `tool_calling` below native, a host may raise it to `native` for this model | keep the preset's value | nothing to raise: a model override keeps it below native |
| structured answer | the same for `structured_output` | keep `emulated` | nothing to raise |
| stream | the same for `streaming` | keep `emulated` | nothing to raise |

`not_run` means an earlier answer (sign-in or the model) failed, and nothing more was sent; sign-in itself is
`not_run` only when the model name was refused before anything was sent. The library keeps no result:
raising an option is the host's own `Preset::withAdapterOptions()` or model override.

The completion shows the start of the text (at most 200 characters), the finish reason, the model that answered, the
tokens, the attempts and the time. `length` as finish reason with an empty text usually means a thinking model used
the 1024 tokens before it answered.

## After the run

Write the outcome per preset in `docs/providers/live-results.md` (task LG-27): the date, the model, the five answers,
the completion's finish reason, and what you saw of the notes the script names. Copy no key, token, account name or
customer text into it; the trace ids are fine.
