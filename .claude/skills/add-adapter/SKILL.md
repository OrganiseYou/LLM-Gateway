---
name: add-adapter
description: Steps and checks for adding or changing an adapter - the code that translates the neutral contract to one API format and back. Use for every task under src/Adapter, when a provider's format changes, and when an adapter fails the shared test set.
---

# Add an adapter

An adapter is for an API **format**, not for a provider. First check `docs/design/adapters.md`: if an existing adapter
speaks this format, the work is a preset (`add-preset`), not an adapter.

## Before code

- The provider files under `docs/providers/` for every preset that will use this adapter exist and are read.
- You can say, for each line of the capability list, whether this format has it natively, needs emulation, or lacks
  it. If you cannot, the research is not finished.

## Build in this order

1. **Fixtures** in `tests/fixtures/<format>/`, hand-written from the documented shapes: plain answer, answer with one
   tool call, with two parallel calls, with unreadable arguments, structured answer valid and invalid, cut off at the
   token limit, a stream of each, each error status with the provider's error body, an answer with unknown extra
   fields, an empty body.
2. **The contract test**: a class in `tests/Contract/` that extends the shared test set and supplies the fixtures.
   Run it; it fails.
3. **Request mapping**: neutral request to the provider's body, headers and path. System text where the format wants
   it. Tool definitions and tool results in the format's shape. Required fields the neutral request lacks get a
   documented default. Values outside the provider's range are mapped or refused as `rejected` before sending.
4. **Answer mapping**: text, tool calls (arguments decoded, or an arguments error), finish reason to the neutral
   enum, usage, the model that answered.
5. **Stream mapping**: the provider's events to the neutral events. Tool-call arguments that arrive in pieces are
   assembled before "tool call complete". No streaming in the format: return the whole answer as one event.
6. **Error mapping**: status and error body to the neutral reason and the provider code. Sign-in failures are
   `credentials_rejected`, not `rejected`.
7. **Capabilities**: exactly what the provider files confirm. Unconfirmed means "none" or "emulated", never "native".
8. **Emulation**, where the capability list says so, inside the adapter, using the shared helper for structured
   output. The caller must not be able to tell, except through capabilities.

## Checks before you say done

- The shared test set passes, including the search of all output for the marker key.
- An unknown field, a missing field and a wrong type in a provider answer end in a typed error or are ignored, never
  a PHP warning or `TypeError`.
- No class outside `src/Adapter/<Format>/` and `src/Preset/` mentions this format or its providers.
- The adapter builds every URL from the preset's base URL and fixed paths; nothing from a provider's answer becomes a
  URL.
- `composer check` is green.
