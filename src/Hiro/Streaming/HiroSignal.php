<?php

declare(strict_types=1);

namespace HiroAi\Hiro\Streaming;

use HiroAi\Model;
use HiroAi\Model\AgentEventOut;
use HiroAi\Model\AgentEventType;
use HiroAi\Model\ModelInterface;
use HiroAi\ObjectSerializer;

/**
 * One agent signal, read the same way from every place the API sends one: the per-agent stream
 * (`/v1/agents/{agent_id}/events/stream`), the company stream (`/v1/events/stream`), the list
 * route (`/v1/events`) and a chat chunk's `x_hiro.event` (C# `HiroSignal.cs`).
 *
 * {@see $data} is the generated model for the signal's type ({@see Model\BlockedData},
 * {@see Model\BudgetWarningData}, {@see Model\RunEndedData} ...); use {@see dataAs()}. A type this
 * SDK does not know yet, or data that does not fit its model, keeps `$data` null and still has
 * `$type` and `$rawData`, so a new server signal never throws. Fields a model does not declare
 * (a blocked signal's `code`) are read with {@see getDataString()}.
 *
 * Chat signals carry no `seq`, `livemode`, `root_run_id` or `incident_id`; those are null there.
 */
final class HiroSignal
{
    /** Wire type => generated data model. */
    public const KNOWN_TYPES = [
        AgentEventType::RUN_STARTED => Model\RunStartedData::class,
        AgentEventType::RUN_ENDED => Model\RunEndedData::class,
        AgentEventType::ACTIVITY => Model\ActivityData::class,
        AgentEventType::PLAN_UPDATED => Model\PlanUpdatedData::class,
        AgentEventType::NEEDS_INPUT => Model\NeedsInputData::class,
        AgentEventType::APPROVAL_NEEDED => Model\ApprovalData::class,
        AgentEventType::APPROVAL_RESOLVED => Model\ApprovalData::class,
        AgentEventType::APPROVAL_EXPIRED => Model\ApprovalData::class,
        AgentEventType::BLOCKED => Model\BlockedData::class,
        AgentEventType::INTEGRATION_STATUS => Model\IntegrationStatusData::class,
        AgentEventType::SECURITY => Model\SecurityData::class,
        AgentEventType::AGENT_LIFECYCLE => Model\AgentLifecycleData::class,
        AgentEventType::INCIDENT_CONTROL => Model\IncidentControlData::class,
        AgentEventType::AGENT_STATUS => Model\AgentStatusData::class,
        AgentEventType::AGENT_HEALTH => Model\AgentHealthData::class,
        AgentEventType::AGENT_CONFIG => Model\AgentConfigData::class,
        AgentEventType::BUDGET_WARNING => Model\BudgetWarningData::class,
        AgentEventType::EVAL_FINISHED => Model\EvalFinishedData::class,
    ];

    /**
     * @param array<string, mixed> $rawData
     * @param array<string, mixed> $raw
     */
    private function __construct(
        /** The wire type, such as `blocked` or `budget.warning`; never null. */
        public readonly string $type,
        /** The type when this SDK knows it (an {@see AgentEventType} constant), else null. */
        public readonly ?string $knownType,
        /** The stream position, the SSE id to resume after; null on chat signals. */
        public readonly ?int $seq,
        public readonly ?string $id,
        public readonly ?\DateTimeImmutable $occurredAt,
        /** Whether the signal is from live (not test) traffic; null on chat signals. */
        public readonly ?bool $livemode,
        public readonly ?string $agentId,
        public readonly ?string $runId,
        /** The first run of a handoff chain; null on chat signals. */
        public readonly ?string $rootRunId,
        public readonly ?string $conversationId,
        public readonly ?string $incidentId,
        /** The typed data model, or null (unknown type, or data that does not fit). */
        public readonly ?ModelInterface $data,
        /** The signal's `data` object as sent; never null. */
        public readonly array $rawData,
        /** The whole signal as sent; never null. */
        public readonly array $raw,
    ) {
    }

    /** True when the known type equals `$type` (an {@see AgentEventType} constant). */
    public function is(string $type): bool
    {
        return $this->knownType === $type;
    }

    /**
     * {@see $data} as `$class`, or null when it is not one.
     *
     * @template T of ModelInterface
     * @param class-string<T> $class
     * @return T|null
     */
    public function dataAs(string $class): ?ModelInterface
    {
        return $this->data instanceof $class ? $this->data : null;
    }

    /** A string field of {@see $rawData}, e.g. a blocked signal's `code`. */
    public function getDataString(string $key): ?string
    {
        $value = $this->rawData[$key] ?? null;
        return is_string($value) ? $value : null;
    }

    /** Parses one signal's JSON; null when it is not a JSON object with a string `type`. */
    public static function parse(?string $json): ?self
    {
        if ($json === null || trim($json) === '') {
            return null;
        }
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($decoded) ? self::fromArray($decoded) : null;
    }

    /**
     * Reads one decoded signal object; null when it has no string `type`.
     *
     * @param array<mixed>|null $signal
     */
    public static function fromArray(?array $signal): ?self
    {
        if ($signal === null || ($signal !== [] && array_is_list($signal))) {
            return null;
        }
        $type = $signal['type'] ?? null;
        if (!is_string($type)) {
            return null;
        }
        $rawData = is_array($signal['data'] ?? null) && ($signal['data'] === [] || !array_is_list($signal['data']))
            ? $signal['data']
            : [];
        $class = self::KNOWN_TYPES[$type] ?? null;
        return new self(
            $type,
            $class === null ? null : $type,
            is_int($signal['seq'] ?? null) ? $signal['seq'] : null,
            self::uuid($signal['id'] ?? null),
            self::date($signal['occurred_at'] ?? null),
            is_bool($signal['livemode'] ?? null) ? $signal['livemode'] : null,
            self::uuid($signal['agent_id'] ?? null),
            self::uuid($signal['run_id'] ?? null),
            self::uuid($signal['root_run_id'] ?? null),
            self::uuid($signal['conversation_id'] ?? null),
            self::uuid($signal['incident_id'] ?? null),
            $class === null ? null : TypeFit::model($rawData, $class),
            $rawData,
            $signal,
        );
    }

    /** Reads a signal from the list route (`GET /v1/events`). */
    public static function fromEvent(?AgentEventOut $event): ?self
    {
        if ($event === null) {
            return null;
        }
        $plain = ObjectSerializer::sanitizeForSerialization($event);
        $array = json_decode(json_encode($plain, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        return is_array($array) ? self::fromArray($array) : null;
    }

    private static function uuid(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $value) === 1
            ? strtolower($value)
            : null;
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }
}
