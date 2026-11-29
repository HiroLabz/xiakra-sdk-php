---
name: update-sdk
description: Update this PHP SDK from hiro-ai-api's latest spec. Use when asked to update, sync or regenerate the SDK.
version: 1.0.0
metadata:
  tags: [php, sdk, openapi, xiakra]
  repository: https://github.com/HiroLabz/xiakra-sdk-php
---

# Update the SDK from hiro-ai-api

Run every command from the repository root. The **report** is the output of
`scripts/diff-spec.py`; each step below either reads it or makes it come back clean.

## Prerequisites

A `hiro-ai-api` checkout beside this one (or `HIRO_API_DIR`); `gh` logged in with access to
HiroLabz's private repositories; `uv`; Python 3.12+, Java 11+, PHP 8.1+ and Composer.

| Script | What it does |
|---|---|
| `scripts/export-spec.sh [branch]` | Exports the spec from `hiro-ai-api`, prints the report, replaces `openapi.json` |
| `scripts/run-export.sh` | The export itself, run by `export-spec.sh` (inside WSL on Windows) |
| `scripts/diff-spec.py <sdk-root> <spec>` | Prints the report: operation and model changes, and every streaming endpoint's wrapper status |

## Instructions

### 1. Export the spec

```sh
bash .claude/skills/update-sdk/scripts/export-spec.sh          # newest of staging/main
bash .claude/skills/update-sdk/scripts/export-spec.sh main     # or a branch the user names
```

Done when the report prints. Only a report ending in `Spec unchanged` means nothing to update:
say so and stop. Model changes alone still need steps 2-6.

### 2. Regenerate

```sh
python3 generate.py
composer install
composer analyse
```

`generate.py` verifies the pinned generator jar (7.25.0, SHA-256 in the script), prepares the
spec exactly as the C# SDK does, generates `src/Api`, `src/Model` and `src/*.php`, applies its
patches (namespace repair, PATCH omit-unset) and rewrites `generated-files.json`. It fails
loudly when a patch no longer matches the generator's output: fix the patch in `generate.py`,
never the generated file. Analysis errors land in `src/Hiro` only:

- **WRAPPER ORPHANED**: the endpoint is gone. Delete its method from `src/Hiro/Streaming/Streams.php`
  and its assertion in `tests/SseTest.php`.
- **CHECK WRAPPER**: compare the wrapper's parameters with the new spec and update it.
- A generated model a hand-written file used is gone (`HiroSignal::KNOWN_TYPES`, for example):
  follow the API's replacement.

Done when `composer analyse` reports no errors.

### 3. Wrap new streaming endpoints

For every **NEEDS WRAPPER** line, add a method to `src/Hiro/Streaming/Streams.php` that calls
`open()` with the verb, path, query and headers the spec declares, and name the route in its
docblock as `` `GET /v1/...` `` (that is what `diff-spec.py` reads). Add the call to
`testAllNineStreamingEndpoints` in `tests/SseTest.php`. A new signal type in `AgentEventType`
needs a `HiroSignal::KNOWN_TYPES` entry and a fixture in `tests/SignalTest.php` (the test fails
until it has one).

Done when `diff-spec.py . openapi.json` lists every streaming endpoint as `wrapped`.

### 4. Run the tests

```sh
composer test
```

Done when PHPUnit reports OK and prints `PASS <ops> operations, <paths> paths`.

### 5. Refresh the docs

- `README.md`: the streaming table lists every wrapper; "Coverage" carries the counts from the
  `PASS` line; "Known gaps" describes what still differs from the contract.
- `CHANGELOG.md`: one entry naming the source branch and commit and the operation counts.

### 6. Commit

Make one commit only when the user asks. Push or publish only when the user asks.

## Troubleshooting

| Error | Cause | Fix |
|---|---|---|
| `Generated <Model> changed shape; update generate.py` | The generator's template moved | Update the anchor strings in `omit_unset_fields` |
| `<file>: unknown model \HiroAiModelX` | The namespace bug hit a model the prune removed | Check `prepare()` keeps the model |
| `Missing operations: <METHOD> <path>` in CoverageTest | A probe reached another route | Check the route ordering in `tests/CoverageTest.php` |
| `Required parameter` in CoverageTest | A new parameter type the sampler does not know | Extend `CoverageTest::sample()` |

## Limitations

The tests run against a Guzzle MockHandler: nothing here calls a live API. Say so when reporting.
