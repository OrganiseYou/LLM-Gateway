---
name: add-preset
description: Steps and checks for adding or changing a provider preset - the data that says how one named provider is reached through an existing adapter. Use for every task under src/Preset, when a provider is added to the list, and when a provider changes its address, sign-in or data location.
---

# Add a preset

A preset is data. If you are writing an `if` about a provider, it belongs in an adapter option, not here.

## A preset says

| Field | Rule |
|---|---|
| Key | lowercase, stable, never renamed after a release (callers store it) |
| Label | the provider's name as the customer knows it |
| Adapter and its options | from `docs/design/adapters.md` |
| Base URL | the provider's documented address, or "the customer gives one" for a server the customer runs. Never a guess |
| Credential kind | one of the kinds in the contract |
| Fields the customer fills in | each with a plain label, whether it is secret, and one sentence on where to find it at the provider |
| Data location | what the provider's documentation states, with the link; "not stated by the provider" when it is not |
| No-store option | whether the adapter sends one for this provider |
| Capabilities override | only where this provider differs from the adapter's default, with the link that says so |
| Description | one plain sentence; for a customer-run model, what must be running and reachable |

## Steps

1. Read the provider's file under `docs/providers/`. Missing or older than three months: run `provider-research`
   first.
2. Add the preset and register it in the preset list.
3. Test: a gateway built from the preset with the fake transport sends its request to the expected address with the
   expected sign-in header, and returns an answer; a preset that needs a base URL fails as `not_configured` without
   one, before any request.
4. Add the provider's row to the preset table in `README.md`.

## Checks

- Every provider in decision G3 has a preset; none is removed or merged without a `decided` row saying so.
- The data location is the provider's statement, not an inference from where the company is based.
- No secret field has a default value.
- Changing a preset's key, adapter or credential kind after a release is a breaking change: see the `release` skill.
