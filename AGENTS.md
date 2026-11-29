# Xiakra PHP SDK: agent notes

Composer package `hirolabz/xiakra-sdk`, PHP namespace `HiroAi` (kept from the generator config
shared with the other SDKs). Repository: https://github.com/HiroLabz/xiakra-sdk-php. The parity
contract is `../_sdk-parity/PARITY.md`; the C# and TypeScript SDKs are the reference.

## Layout

| Path | What | Edited by |
|---|---|---|
| `src/Api`, `src/Model`, `src/*.php` | OpenAPI Generator 7.25.0 `php` (Guzzle) output, listed in `generated-files.json` | `generate.py` only |
| `src/Hiro/` | Hand-written layer: config, middleware, errors, SSE, signals, chat chunks, webhooks, agent facade, raw | hand |
| `tests/` | PHPUnit, offline (Guzzle MockHandler + history) | hand |
| `openapi.json` | The spec (682 operations, 511 paths) | `update-sdk` skill |

Never edit a generated file. A generator problem is fixed by a patch in `generate.py` (see
`fix_namespaces` and `omit_unset_fields`), which fails loudly when the output changes shape.

## Regenerate

```sh
python3 generate.py      # needs Java 11+; verifies the pinned jar's SHA-256 in .generator-cache/
composer install
composer test            # PHPUnit; prints PASS <ops> operations, <paths> paths
composer analyse         # PHPStan: src/Hiro at level 8, tests at level 6
```

To pull a newer spec from hiro-ai-api, follow `.claude/skills/update-sdk/SKILL.md`.

## Rules

- No live API calls in tests or while developing; everything runs against fake transports.
- Do not commit, push, tag or publish to Packagist unless the user asks.
- Keep retry, idempotency, header and error semantics identical to TypeScript `http.ts` /
  `errors.ts`; record any deliberate difference under "Known gaps" in README.md.
