# LLM gateway — guide for Claude

`organiseyou/llm-gateway` is a PHP library that talks to LLM providers through one interface. A caller gives a
provider preset, a model, credentials and a request in one neutral shape; the library translates it to the provider's
own API, sends it through a transport the caller supplies, and returns the answer in the same neutral shape.

Read first: [docs/requirements.md](docs/requirements.md) (LR-01 to LR-45), then
[docs/plan/decisions.md](docs/plan/decisions.md), then [docs/plan/tasks.md](docs/plan/tasks.md).

## Stack

PHP 8.4, no framework. Pest 4 for tests, PHPStan level 8, Pint for style, `opis/json-schema` for checking structured
answers, PSR-7/17/18 interfaces for HTTP (no HTTP client in `require`; Guzzle only in `require-dev`).

## Layout

```
src/Contract/      the interface and its value objects (no provider name anywhere)
src/Adapter/<Format>/   one adapter per API format (OpenAiCompatible, Anthropic, Gemini, Cohere, Mistral, …)
src/Preset/        the provider presets: data, no logic
src/Transport/     the Transport interface and the PSR-18 bridge
src/Loop/          the tool loop
src/Testing/       the fake gateway and the shared contract test set
tests/Contract/    runs the shared test set against every adapter
tests/Unit/        value objects, schema checks, error mapping
tests/Architecture/  the rules below, as tests
tests/fixtures/<format>/   synthetic provider answers
docs/providers/<provider>.md   what the provider's documentation says, with links and the date read
live/              the hand-run check with real keys; never run by the test suite
```

## Rules that are easy to break

- **No provider name outside its adapter and its preset.** Not in `src/Contract`, `src/Loop`, `src/Testing`, not in an
  error reason, not in an event. `tests/Architecture` fails on it. A caller asks capabilities, never "which provider".
- **The library opens no connection.** Every request goes through `Transport`. No `curl_*`, `file_get_contents` on a
  URL, `fopen` on a URL, or `new Client` in `src/` outside `src/Transport`.
- **Never follow a redirect and never change the host** of a request the caller approved.
- **No secret anywhere it can be read.** Credentials are marked `#[\SensitiveParameter]`, never appear in an exception
  message, an event, `__toString`, `jsonSerialize` or `var_export`. Every adapter has a test that greps all its output
  for the test key.
- **No state.** Nothing is kept between two calls; no static caches, no files written, no environment read in `src/`.
- **The library never runs a tool.** It hands tool calls to the caller's executor.
- **An unusable structured answer is not an exception.** It is returned with its reasons. Exceptions are for
  transport and provider failures, with one of the fixed reasons in LR-32.
- **Tests never reach a provider.** Every test uses the fake transport and synthetic fixtures. No real key, account
  name or customer text in the repository. Fixtures are written by hand from the documented shapes, not captured from
  a real account.
- **Facts about a provider come from its documentation**, read now, recorded in `docs/providers/<provider>.md` with
  the link and the date. Not from memory. If the documentation cannot be read, write "not confirmed" and build to the
  documented part only.

## Commands

```bash
composer test                 # Pest: the whole suite (it is small and has no network)
vendor/bin/pest <file>        # one file, while iterating
composer stan                 # PHPStan level 8
composer style                # Pint, fixes
composer style:check          # Pint, as CI checks it
composer check                # style:check + stan + test: run once per task, before the commit
php live/check.php <preset>   # real provider, real key from the environment; only a person runs this
```

### Without PHP on the machine

PHP and Composer are not installed here; run them in Docker from the project folder. The `composer:2` image carries
Composer and a current PHP (8.5 when this was written); `composer.json` resolves packages as for PHP 8.4.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer install
docker run --rm -v "$PWD":/app -w /app composer:2 composer check
docker run --rm -v "$PWD":/app -w /app composer:2 vendor/bin/pest <file>     # one file, while iterating
# the same checks on PHP 8.4, the lowest supported version (after the install above):
docker run --rm -v "$PWD":/app -w /app php:8.4-cli sh -c 'vendor/bin/pint --test && vendor/bin/phpstan analyse --no-progress --memory-limit=1G && vendor/bin/pest'
```

## How to work

- One task at a time with `/execute-task <id>` or `/execute-task next`. A task is done when its acceptance criteria
  are met and `composer check` is green.
- One commit per task, titled `LG-07: Add the OpenAI-compatible adapter`. No `Co-Authored-By` or "generated with"
  lines. One branch and one pull request per slice (`slice/s1-contract`, …); never commit to the default branch.
- Design before code: for a task that adds a public class, write its shape in `docs/design/` first (the
  `library-architect` agent), then implement.
- A provider task starts with the `provider-research` skill; an adapter with `add-adapter`; a preset with
  `add-preset`.
- When a choice comes up that the requirements and decisions do not settle, choose the option that keeps the contract
  neutral and the library stateless, write it in `docs/plan/decisions.md` as `proposed` with one line of why, and go
  on. Do not ask.
- `declare(strict_types=1);` in every file, `final readonly` value objects, constructor validation with
  `InvalidArgumentException`, no arrays where a value object exists.
- Say when unsure about a provider's or a library's current API and read its documentation instead of guessing.

## When to stop

Go on to the next task without asking, except:

1. The task is marked `needs-joris`. Skip it, say so, continue with tasks that do not depend on it.
2. A provider's documentation contradicts a requirement and no decision covers it. Write the finding in
   `docs/plan/decisions.md` as `open`, mark that provider's task `blocked`, continue with the others.
3. The same task failed `composer check` three times. Mark it `blocked` with what failed, continue with the others.
4. No open task is left that you may do. Then write the status: done, blocked, `needs-joris`, and what a person must
   do next.

Never, in any case: create a repository, publish to a package index, push a tag, use a real key, run `live/`, or edit
`docs/requirements.md` (propose the change in `docs/plan/decisions.md`).
