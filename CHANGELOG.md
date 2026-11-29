# Changelog

## 0.1.0 (unreleased)

First version, generated from hiro-ai-api staging `a2594d4f` (682 operations, 511 paths).

- Generated client for every operation (OpenAPI Generator 7.25.0, `php` generator, Guzzle 7),
  with the C# SDK's spec preparation; PATCH bodies omit unset fields; the generator's dropped
  namespace separators are repaired in `generate.py`.
- Hand-written layer in `src/Hiro`: `Config` (env, no default host, redacted key), Guzzle
  middleware for auth, SDK headers, retries and idempotency keys, the `ApiError` hierarchy and
  `HiroErrorCodes`, incremental SSE streaming for all nine streaming endpoints with idle
  timeouts and cancellation, `HiroSignal`, `ChatCompletionChunk` and `HiroCompletionSignals`,
  webhook verification, the agent facade (`run`, `ask`, `resume`, `stream`, `stop`) and `raw`.
- Offline PHPUnit suite, including an operation coverage test.
