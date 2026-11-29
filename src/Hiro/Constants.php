<?php

declare(strict_types=1);

namespace HiroAi\Hiro;

/**
 * Every literal the hand-written layer depends on, in one place.
 *
 * Values mirror the TypeScript SDK's `constants.ts` (the parity contract's source of truth for
 * retries, idempotency and headers), so the SDKs cannot drift apart silently.
 */
final class Constants
{
    public const SDK_VERSION = '0.1.0';
    public const SDK_LANGUAGE = 'php';
    public const SDK_PRODUCT = 'xiakra-sdk-php';

    public const API_KEY_ENV = 'HIRO_API_KEY';
    public const API_BASE_ENV = 'HIRO_API_BASE';
    public const PRODUCT_ENV = 'HIRO_PRODUCT';
    public const DEFAULT_PRODUCT = 'hiro-console';

    public const REQUEST_TIMEOUT_S = 60.0;
    /** A stream is idle when nothing arrives for this long, not when it has run this long. */
    public const STREAM_IDLE_TIMEOUT_S = 60.0;
    public const MAX_RETRIES = 3;
    public const RETRY_BASE_DELAY_MS = 250;
    public const MAX_RETRY_DELAY_MS = 20_000;
    public const RETRYABLE_STATUSES = [429, 500, 502, 503, 504];
    public const REPLAYABLE_METHODS = ['GET', 'HEAD'];

    public const AUTH_HEADER = 'Authorization';
    public const AUTH_SCHEME = 'Bearer';
    public const ACCEPT_HEADER = 'Accept';
    public const CONTENT_TYPE_HEADER = 'Content-Type';
    public const IDEMPOTENCY_HEADER = 'Idempotency-Key';
    public const RETRY_AFTER_HEADER = 'Retry-After';
    public const AGENT_SELECTOR_HEADER = 'X-Hiro-Agent-Id';
    public const LAST_EVENT_ID_HEADER = 'Last-Event-ID';
    public const USER_AGENT_HEADER = 'User-Agent';
    public const CLIENT_LANG_HEADER = 'X-Hiro-Lang';
    public const CLIENT_VERSION_HEADER = 'X-Hiro-Package-Version';
    public const CLIENT_RUNTIME_HEADER = 'X-Hiro-Runtime';
    public const JSON_CONTENT_TYPE = 'application/json';
    public const SSE_CONTENT_TYPE = 'text/event-stream';
    /** Read in order: the header the API stamps, then the spelling a proxy may use. */
    public const REQUEST_ID_HEADERS = ['x-request-id', 'request-id'];
    /** `core/errors.ConcurrencyLimitError` repeats its `Retry-After` under this details key. */
    public const RETRY_AFTER_DETAIL = 'retry_after_seconds';

    public const TRANSPORT_ERROR_CODE = 'transport_error';
    public const TIMEOUT_ERROR_CODE = 'timeout';
    public const ABORT_ERROR_CODE = 'request_cancelled';
    public const DEFAULT_ERROR_CODE = 'http_error';
    public const TRANSPORT_ERROR_STATUS = 0;

    public const WEBHOOK_TOLERANCE_S = 300;
    public const SIGNATURE_PREFIX = 'sha256=';
    public const SIGNATURE_HEADER = 'x-hiro-signature';
    public const TIMESTAMP_HEADER = 'x-hiro-timestamp';

    public const INVOKE_PATH = '/v1/agent/invoke';
    public const STREAM_PATH = '/v1/agent/stream';
    public const RESUME_PATH = '/v1/agent/resume';
    public const EXTRACT_PATH = '/v1/documents/extract';
    public const CHAT_COMPLETIONS_PATH = '/v1/chat/completions';

    /**
     * The non-streaming routes stamped with an `Idempotency-Key` and retried: each answers a
     * repeat of the same key with the stored result, so a re-send cannot run or bill twice.
     * `POST /v1/agents/{id}/workflow/execute` is matched by WORKFLOW_EXECUTE_PATTERN.
     */
    public const IDEMPOTENT_PATHS = [self::INVOKE_PATH, self::RESUME_PATH, self::EXTRACT_PATH];
    public const WORKFLOW_EXECUTE_PATTERN = '#^/v1/agents/[^/]+/workflow/execute$#';
    /** A run body with `store: false` keeps nothing; the API refuses a replay key beside it. */
    public const STORE_FIELD = 'store';

    public const SSE_DONE_EVENT = 'done';
    public const SSE_DEFAULT_EVENT = 'message';
    public const CHAT_DONE_DATA = '[DONE]';

    /** What an agent id looks like (any UUID version, as the API parses it). */
    public const UUID_PATTERN = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i';
    public const DEFAULT_PRINCIPAL_KIND = 'user';

    private function __construct()
    {
    }
}
