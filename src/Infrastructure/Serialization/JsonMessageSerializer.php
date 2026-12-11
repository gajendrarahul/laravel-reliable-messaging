<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Infrastructure\Serialization;

use Gajendrarahul\ReliableMessaging\Contracts\MessageSerializer;
use Gajendrarahul\ReliableMessaging\Domain\Message\MessageRecord;
use Gajendrarahul\ReliableMessaging\Domain\Message\PayloadPolicy;
use Gajendrarahul\ReliableMessaging\Domain\Shared\Exception\InvalidOutboxableEvent;

/** The canonical encoding of ADR-017 and the envelope of transport-contracts.md. */
final class JsonMessageSerializer implements MessageSerializer
{
    private const FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(
        private readonly bool $includeTenantId = false,
    ) {}

    public function serializePayload(array $payload, string $field = 'payload'): string
    {
        if ($payload === []) {
            return '{}';
        }

        if (array_is_list($payload)) {
            throw InvalidOutboxableEvent::field($field, 'must be an object with string keys, not a list.');
        }

        try {
            return json_encode($this->normalize($payload, $field, 1), self::FLAGS, PayloadPolicy::MAX_DEPTH);
        } catch (\JsonException $e) {
            // json's messages describe the problem without quoting the data.
            throw InvalidOutboxableEvent::field($field, 'cannot be encoded as JSON: '.$e->getMessage().'.');
        }
    }

    public function envelope(MessageRecord $message): string
    {
        $head = [
            'id' => $message->id->value,
            'type' => $message->eventType,
            'schema_version' => $message->schemaVersion,
            'occurred_at' => $message->occurredAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'aggregate' => ['type' => $message->aggregateType, 'id' => $message->aggregateId],
            'correlation_id' => $message->correlationId,
            'causation_id' => $message->causationId,
        ];

        if ($this->includeTenantId) {
            $head['tenant_id'] = $message->tenantId;
        }

        // The stored payload is spliced in untouched, so its bytes match the hash.
        return substr(json_encode($head, self::FLAGS), 0, -1).',"data":'.$message->payload.'}';
    }

    /**
     * Replaces JsonSerializable objects with their data and rejects every other
     * object, which json_encode would silently turn into something else.
     *
     * @param  bool  $serialized  the value came from jsonSerialize(), where stdClass means "JSON object"
     */
    private function normalize(mixed $value, string $field, int $depth, bool $serialized = false): mixed
    {
        // Also stops self-referencing structures.
        if ($depth > PayloadPolicy::MAX_DEPTH + 1) {
            throw InvalidOutboxableEvent::field($field, 'is nested deeper than '.PayloadPolicy::MAX_DEPTH.' levels.');
        }

        if ($value instanceof \JsonSerializable) {
            $data = $value->jsonSerialize();

            return $data === $value
                ? $value
                : $this->normalize($data, $field, $depth, true);
        }

        if ($serialized && $value instanceof \stdClass) {
            return (object) $this->normalizeItems((array) $value, $field, $depth, true);
        }

        if (is_object($value) || is_resource($value)) {
            throw InvalidOutboxableEvent::field($field, 'may contain only scalars, arrays, null and JsonSerializable objects.');
        }

        return is_array($value) ? $this->normalizeItems($value, $field, $depth, $serialized) : $value;
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array<array-key, mixed>
     */
    private function normalizeItems(array $items, string $field, int $depth, bool $serialized): array
    {
        $normalized = [];

        foreach ($items as $key => $item) {
            $normalized[$key] = $this->normalize($item, $field, $depth + 1, $serialized);
        }

        return $normalized;
    }
}
