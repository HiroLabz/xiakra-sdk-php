# Xiakra PHP SDK

PHP client for the Xiakra platform API (formerly Hiro AI). Every operation in the API's OpenAPI
spec is generated as a typed method (OpenAPI Generator 7.25.0, `php` generator, Guzzle 7); a
hand-written layer in `src/Hiro` adds what a generator cannot: incremental SSE streaming, typed
agent signals, chat chunks, typed errors, retries with idempotency keys, webhook verification,
an agent facade and a raw escape hatch.

- Composer package: `hirolabz/xiakra-sdk` (PHP 8.1+, `ext-json`, `ext-mbstring`)
- PHP namespace: `HiroAi` (generated: `HiroAi\Api`, `HiroAi\Model`; hand-written: `HiroAi\Hiro`)
- Repository: https://github.com/HiroLabz/xiakra-sdk-php

## Install

The package is not on Packagist. Install it from the Git repository:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/HiroLabz/xiakra-sdk-php" }
    ],
    "require": {
        "hirolabz/xiakra-sdk": "^0.1"
    }
}
```

```sh
composer update hirolabz/xiakra-sdk
```

## Configure

| Variable | Meaning | Default |
|---|---|---|
| `HIRO_API_KEY` | API key or session token, sent as `Authorization: Bearer …` | required |
| `HIRO_API_BASE` | API root, such as `https://api.example.com` | **none**: the client refuses to build without one, so a key is never sent to a host you did not name |
| `HIRO_PRODUCT` | Product slug, sent as `product` in run bodies | `hiro-console` |

```php
use HiroAi\Hiro\Config;
use HiroAi\Hiro\HiroClient;

$client = HiroClient::fromEnv();
// or: new HiroClient(new Config(apiKey: $key, baseUrl: 'https://api.example.com', timeout: 30.0));
```

`Config` options: `apiKey`, `baseUrl`, `product`, `timeout` (seconds, default 60),
`streamIdleTimeout` (seconds, default 60), `maxRetries` (3), `retryBaseDelayMs` (250),
`headers` (sent on every request).

The key is readable with `$config->apiKey()` and nowhere else: `var_dump`, `print_r`,
`var_export`, `(array)` casts, `json_encode` and string casts show `[redacted]` or nothing, and
`serialize()` refuses. Every request carries `Authorization`, `User-Agent:
xiakra-sdk-php/0.1.0 php/<version>`, `X-Hiro-Lang: php`, `X-Hiro-Package-Version` and
`X-Hiro-Runtime`.

## Agent facade

```php
$agent = $client->agent('3f1a6c22-0f4e-4b5a-9c3d-2e6f8a1b4c5d');   // an id, never a slug
$result = $agent->run('Summarise my week', ['user' => 'end-user-42', 'conversation' => $conversationId]);
$output = $agent->ask('Summarise my week');                       // output, or null when paused
$agent->resume($result['conversation_id'], $result['thread_id'], 'the second file');

$stream = $agent->stream('Write the report');
foreach ($stream as $frame) {                // status, token, tool, result, done ...
    if ($tooLong) { $stream->stop(); }       // POST /v1/agent/stream/{run_id}/stop, keeps reading
}
$stream->result();                           // the result frame (status "stopped" after a stop)
$agent->stopStream($runId);
```

Request bodies mirror TypeScript `agent.ts` (`agent_id`, `product`, `message`, `principal`,
`conversation_id`, `session_id`, `new_conversation`, `store`, `module`, `output_schema` /
`output_schema_inline`, `capabilities`, `knowledge`, `model`, `temperature`, `system_prompt`,
`attachments`), and every facade request carries `X-Hiro-Agent-Id`.
`$client->isolatedAgent($id)` refuses a run without `user` before sending it.

## Calling any operation

Every generated API class comes from `$client->api()`, which wires it to the SDK transport (auth, headers, retries, typed errors):

```php
use HiroAi\Api\AgentsApi;

$agents = $client->api(AgentsApi::class);        // any generated API class
foreach ($agents->listAgentsV1AgentsGet() as $agent) {
    echo $agent->getName(), "\n";
}
```

Method names keep the server's operation ids. A PATCH body sends only the fields you set; an explicit `0`, `false` or `null` is still sent.

## Streaming

`$client->streams()` opens the nine SSE endpoints with Guzzle `stream => true` and reads the
body incrementally: each frame is yielded as soon as its blank line arrives. Iteration ends on the
server's `done` frame (yielded, then the connection closes), on a chat stream's `data: [DONE]`,
or at EOF. Break out of the loop or call `cancel()` to close the connection; a cancelled
`Cancellation` raises `AbortError`; an idle gap longer than the limit raises `TimeoutError`.
A refused stream (402, 404, 429 …) throws the `ApiError` subclass, with `hiroCode` set, before
any frame. Streams are one attempt: never retried, never given an automatic idempotency key.

| Method | Endpoint | Yields |
|---|---|---|
| `agentStream($body, $idempotencyKey = null)` | `POST /v1/agent/stream` | `SseFrame` |
| `chatCompletions($request, $agentId)` | `POST /v1/chat/completions` (`stream: true` forced) | `ChatCompletionChunk` |
| `workflowStream($agentId, $body, $source = null)` | `POST /v1/agents/{agent_id}/workflow/stream` | `SseFrame` |
| `workflowExecutionStream($agentId, $executionId, $fromEventId = null)` | `GET /v1/agents/{agent_id}/workflow/executions/{execution_id}/stream` | `SseFrame` |
| `agentEvents($agentId, $lastEventId = null)` | `GET /v1/agents/{agent_id}/events/stream` | `SseFrame` |
| `events($lastEventId = null)` | `GET /v1/events/stream` | `SseFrame` |
| `planLedger($agentId, $planId)` | `GET /v1/agents/{agent_id}/plans/{plan_id}/ledger/stream` | `SseFrame` |
| `devSpaceChanges($devProjectId, $since = null)` | `GET /v1/dev-space/projects/{dev_project_id}/changes/stream` | `SseFrame` |
| `fleetPresence()` | `GET /v1/fleet/presence/stream` | `SseFrame` |
| `streamSignals($lastEventId = null)` | `GET /v1/events/stream` | `HiroSignal` |
| `streamAgentSignals($agentId, $lastEventId = null)` | `GET /v1/agents/{agent_id}/events/stream` | `HiroSignal` |

Every method also takes a trailing `?StreamOptions $options` (`idleTimeout`, `cancellation`,
`headers`). An `SseFrame` has `event` (`message` when unnamed), `data` (multi-line data joined
by `\n`), `id` (last event id), `json()` and `pair()`.

```php
foreach ($client->streams()->chatCompletions(['messages' => [['role' => 'user', 'content' => 'Hi']]], $agentId) as $chunk) {
    echo $chunk->content() ?? '';
    if ($signal = $chunk->signal()) {
        // activity, plan.updated, needs_input, approval.*, blocked, run.ended ...
    }
}
```

## Signals

`HiroSignal` reads one agent signal the same way from the two event streams, the list route
(`HiroSignal::fromEvent(AgentEventOut)`), a chat chunk (`$chunk->signal()`) and a buffered chat
answer (`HiroCompletionSignals::of($response)`, from `x_hiro.events`). Known types decode into
the generated models; unknown types, or data that no longer fits its model, keep `data` null and
stay readable through `type`, `rawData` and `getDataString()`; nothing throws.

```php
use HiroAi\Model\AgentEventType;
use HiroAi\Model\BudgetWarningData;

foreach ($client->streams()->streamAgentSignals($agentId) as $signal) {
    if ($signal->is(AgentEventType::BLOCKED) && $signal->getDataString('code') === HiroErrorCodes::BUDGET_EXCEEDED) { /* ... */ }
    $warning = $signal->dataAs(BudgetWarningData::class);   // ?BudgetWarningData
    $resumeFrom = $signal->seq;                              // pass as $lastEventId to reconnect
}
```

Envelope fields: `type`, `knownType`, `seq`, `id`, `occurredAt`, `livemode`, `agentId`, `runId`,
`rootRunId`, `conversationId`, `incidentId`, `data`, `rawData`, `raw`.

## Chat completions

The buffered `ChatCompletionResponse::getXHiro()` carries `status`, `interrupt`, `conversation_id`,
`thread_id` and `cache`; the streamed `ChatCompletionChunk` has `id`, `object`, `created`,
`model`, `choices` (`delta.role`, `delta.content`, `finishReason`), `error` (`code`, `message`,
`type`) and `xHiro` (`event`, `status`, `interrupt`, `toInterrupt()`, `cache`, ids).

Stream a chat with `$client->streams()->chatCompletions($request, $agentId)` (see Streaming).

## Errors

Every failed call throws `HiroAi\Hiro\Errors\ApiError`, which extends the generated
`HiroAi\ApiException` (so existing `catch (ApiException $e)` blocks still work):

| Property | Meaning |
|---|---|
| `status` / `getCode()` | HTTP status; `0` when no answer arrived |
| `hiroCode` | The API's code (`budget_exceeded`, `not_found` …); `http_error` when the body had none |
| `getMessage()` | The API's message, verbatim |
| `details`, `requestId` (`x-request-id`), `retryAfterSeconds` (header or `details.retry_after_seconds`) | Context |
| `getHeaders()`, `rawBody`, `getResponseObject()` | The response (the generated 422 model is still attached) |

`(string) $e` gives `NotFoundError [404 not_found request req_abc]: No such agent.`

Subclasses: `AuthError` (401, 403), `PaymentRequiredError` (402), `NotFoundError` (404),
`ValidationError` (422), `RateLimitError` (429), `TimeoutError` (code `timeout`),
`AbortError` (code `request_cancelled`). Connection failures are a plain `ApiError` with code
`transport_error` and the cause in `getCause()`. Local checks raise `ValidationError` subclasses
before any request (`AgentIdError`, `IsolationError`, `StreamNotStartedError`).
`HiroErrorCodes` lists the refusal codes (`BUDGET_EXCEEDED`, `INSUFFICIENT_CREDITS`,
`SPEND_FROZEN`, `TEAM_BUDGET_EXCEEDED`, `TEAM_BUDGET_SOFT_LIMIT`, `RATE_LIMIT_EXCEEDED`,
`CONCURRENCY_LIMIT_EXCEEDED`, `AGENTS_PAUSED`, `AGENT_NOT_ACTIVE`).

## Retries and idempotency

Same rules as the TypeScript SDK's `http.ts`:

- Retried statuses: 429, 500, 502, 503, 504, plus connection failures (not timeouts).
- Up to 3 retries, backoff `250ms × 2^attempt` capped at 20s; a numeric `Retry-After` wins
  (also capped at 20s).
- Only replayable calls are retried: reads (`GET`, `HEAD`) and writes to the four routes that
  replay a stored result for a repeated key (`POST /v1/agent/invoke`, `/v1/agent/resume`,
  `/v1/documents/extract`, `/v1/agents/{id}/workflow/execute`).
- Those four get one `Idempotency-Key` per call (the same on every attempt) unless the caller
  passed one; a run body with `store: false` gets none (the API refuses it) and so is not
  retried. Any other write is sent once.
- Streams are never retried; a caller's key is forwarded on `POST /v1/agent/stream` and
  `/v1/chat/completions`.

## Timeouts and cancellation

Generated methods take no options argument, so per-call knobs go on a derived client:

```php
use HiroAi\Hiro\Cancellation;

$cancel = new Cancellation();
$client->withOptions(timeout: 5.0, cancellation: $cancel)
    ->api(AgentsApi::class)
    ->getAgentV1AgentsAgentIdGet($id);
```

`raw()` and the agent facade take `timeout` and `cancellation` in their options array; streams
take a `StreamOptions`. A stream's timeout is **idle** (the gap between frames, keep-alive
comments included), never total.

## Webhooks

```php
use HiroAi\Hiro\Webhooks\Webhooks;

$event = Webhooks::constructEvent(
    payload: file_get_contents('php://input'),          // the raw body, not re-serialized
    signature: $_SERVER['HTTP_X_HIRO_SIGNATURE'] ?? null,
    timestamp: $_SERVER['HTTP_X_HIRO_TIMESTAMP'] ?? null,
    secret: getenv('HIRO_WEBHOOK_SECRET') ?: null,
);                                                       // tolerance defaults to 300s
$event->id; $event->eventType; $event->payload; $event->livemode;
```

The signature is `sha256=` + hex HMAC-SHA256 of `<timestamp>.<raw body>`, compared with
`hash_equals`. A blank secret, a missing header, a stale or non-numeric timestamp, or a
mismatch throws `SignatureVerificationError`; answer it with a 400.
`Webhooks::constructEventFromHeaders($payload, $headers, $secret)` reads the two headers from
a header map.

## Raw escape hatch

```php
$client->raw()->get('/v1/agents?status=active');
$client->raw()->post('/v1/some/new/route', ['field' => 1], ['timeout' => 10.0]);
```

`get`, `post`, `patch`, `put`, `delete` (and `send()` for the response object) go through the
same auth, retry, idempotency and error pipeline.

## Coverage and tests

```text
PASS 682 operations, 511 paths
```

`tests/CoverageTest.php` calls every generated operation method (684 methods: two operations are
tagged into two API classes each) through the real middleware against a recording fake
transport and asserts the verb and path template of all 682 operations on 511 paths. The suite
(PHPUnit, 69 tests, offline, Guzzle `MockHandler` + history middleware) also covers the SSE
parser (multi-line data, comments, CRLF and lone CR, chunks split mid-line and mid-CRLF, `done`,
EOF without `done`, idle timeout, cancellation, refused streams), all nine stream wrappers,
signals (the C# SDK's fixtures), errors, key redaction, retries, webhooks (the TypeScript SDK's
vectors), PATCH omit-unset, the agent facade and raw.

```sh
composer install
composer test       # PHPUnit
composer analyse    # PHPStan: src/Hiro at level 8, tests at level 6
```

## Regenerating

`python3 generate.py` regenerates `src/Api`, `src/Model` and `src/*.php` from `openapi.json` with
no API server (Java 11+; the pinned jar's SHA-256 is checked). Generated files are listed in
`generated-files.json`; the hand-written layer in `src/Hiro` is never touched. To pull a newer
spec, see `.claude/skills/update-sdk/SKILL.md` and `AGENTS.md`.

## Known gaps

- **A buffered request already on the wire cannot be interrupted.** PHP runs one call at a
  time, and Guzzle's cURL handler ignores an exception thrown from its progress callback (tried:
  the transfer ran to the end). `Cancellation` is checked before each attempt and after each
  retry backoff, so a cancelled call sends nothing more; the request in flight is bounded by its
  timeout. Streams are cancellable between reads.
- **Per-call options for generated methods** go through `withOptions()`, because the generated
  method signatures take no options argument.
- **No product header.** The contract lists one, but TypeScript `http.ts` sends none: the product
  travels as `product` in run bodies, which is what this SDK does too.
- **Connection-reset retries** follow the contract (connection failures of replayable calls are
  retried). TypeScript `hiroFetch` as written retries statuses only; timeouts are retried by
  neither.
- **Incremental streaming needs `allow_url_fopen`** (Guzzle routes `stream => true` to its PHP
  stream handler). The idle timeout is armed on that stream precisely, because Guzzle's own
  `read_timeout` scales fractions of a second by 10× too little. Verified against a local
  `php -S` server, not against the API.
- **Generated docblocks type enum values as their enum class** (`setStatus()` is documented `@param AgentStatus|null`)
  although the values are strings (`AgentStatus::PAUSED`); static analysis of caller code may
  flag them. Passing `['status' => AgentStatus::PAUSED]` to the constructor avoids it.
- **An SSE event with no `data:` line is not dispatched**, per the SSE spec, so a bare
  `event: done` without data does not end a stream (EOF still does). The API sends data on its
  `done` frames.
- **The agent facade is the core subset** (`run`, `ask`, `resume`, `stream`, `stop`,
  `stopStream`); the TypeScript resource collections, chat controls and developer tooling are
  reached through the generated APIs instead.
- `Config` cannot be cloned or serialized (it would lose or leak the key); build a new one.

## License

Apache License 2.0. See [LICENSE](LICENSE).
