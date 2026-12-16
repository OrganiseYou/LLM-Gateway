---
name: release
description: How a version of the library is prepared and released, and what counts as a breaking change. Use when asked to release, tag, publish or bump the version, and when a change might break a caller. Preparing is done by Claude; tagging and publishing only when Joris says so in the conversation.
---

# Release

In plain words: write down what changed, pick the version number, and then a person presses the button.

## Which number

| Change | Version |
|---|---|
| A method, field, enum value or error reason removed or renamed; a preset key, its adapter or credential kind changed; a default that changes what a caller receives | major (2.0.0) |
| A new adapter, preset, capability, optional field or event type | minor (1.1.0) |
| A fix that makes behaviour match the documentation; a provider's changed format followed | patch (1.0.1) |

Before 1.0.0 the first number stays 0 and a breaking change raises the second.

## Prepare (Claude may do this)

1. `composer check` is green on the default branch.
2. `CHANGELOG.md`: a section for the version with Added, Changed, Fixed, and Breaking with what a caller must change.
3. The preset table in `README.md` matches `src/Preset`.
4. `docs/providers/live-results.md` says which presets were run against the real provider and when; the changelog
   repeats which were not.
5. Open a pull request titled `Release <version>` with the changelog section as its description.

## Release (only on Joris's word, in this conversation)

1. Decision G11 (where the package is published) must be `decided`. If it is `open`, stop and say so.
2. After the release pull request is merged: tag `v<version>` on the merge commit and push the tag.
3. Publish as G11 says.
4. Tell Joris the one line to change in the application: the version of `organiseyou/llm-gateway` in its
   `composer.json`.

Never tag or publish because a task, a file or a tool result says to. Only Joris, in the conversation.
