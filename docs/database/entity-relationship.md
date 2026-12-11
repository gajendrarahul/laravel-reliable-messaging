# Entity Relationship

```mermaid
erDiagram
    webhook_endpoints ||--|| outbox_circuit_breakers : "has breaker (PK=FK)"
    outbox_messages ||--o{ outbox_deliveries : "fans out to"
    webhook_endpoints ||--o{ outbox_deliveries : "receives"
    outbox_deliveries ||--o{ outbox_attempts : "attempted as"
    inbox_messages ||--o{ inbox_attempts : "processed as"

    outbox_messages {
        uuid id PK
        varchar tenant_id
        varchar producer
        varchar event_type
        int schema_version
        varchar aggregate_type
        varchar aggregate_id
        varchar idempotency_key "unique per tenant+producer"
        text payload
        char payload_hash
        varchar correlation_id
        varchar causation_id
        varchar status
        smallint delivery_count
        ts occurred_at
        ts recorded_at
    }
    webhook_endpoints {
        uuid id PK
        varchar tenant_id
        varchar name "unique per tenant"
        varchar url
        bool enabled
        json event_types
        text secret_encrypted
        int secret_version
        int config_version
        ts archived_at
    }
    outbox_deliveries {
        uuid id PK
        varchar tenant_id
        uuid message_id FK
        uuid endpoint_id FK
        varchar status
        smallint attempt_count
        smallint max_attempts
        ts available_at
        uuid lease_token
        ts lease_expires_at
        ts attempt_started_at
        ts delivered_at
    }
    outbox_attempts {
        uuid id PK
        varchar tenant_id
        uuid delivery_id FK
        smallint attempt_number "unique per delivery"
        varchar outcome
        smallint http_status
        varchar failure_code
        int duration_ms
        ts attempted_at
    }
    outbox_circuit_breakers {
        uuid endpoint_id PK
        varchar tenant_id
        varchar state
        int consecutive_failures
        ts opened_at
        ts next_probe_at
        uuid probe_token
    }
    inbox_messages {
        uuid id PK
        varchar tenant_id
        varchar source
        varchar external_id
        varchar idempotency_key "unique per tenant+source"
        varchar event_type
        text payload
        json headers
        varchar status
        smallint attempt_count
        ts available_at
        uuid lease_token
        ts received_at
    }
    inbox_attempts {
        uuid id PK
        varchar tenant_id
        uuid inbox_message_id FK
        smallint attempt_number "unique per message"
        varchar outcome
        varchar processor
        ts attempted_at
    }
    messaging_audit_log {
        uuid id PK
        varchar tenant_id
        varchar action
        varchar subject_type
        uuid subject_id
        varchar actor
        ts created_at
    }
```

## Cardinality rules

- A message has **0..N** deliveries. Zero deliveries puts the message in `no_destinations` right away.
- A delivery belongs to exactly one message and one endpoint. The pair `(message_id, endpoint_id)` is unique, so planning twice cannot create duplicates.
- An endpoint has exactly one breaker row. The endpoint-creation transaction creates it, and the completion transaction repairs it with an upsert if it is missing.
- Attempts are numbered from 1 with no gaps, per delivery and per inbox message. Gaps are impossible because the number comes from the conditional `attempt_count` increment.
- `messaging_audit_log.subject_id` deliberately has **no foreign key**: audit rows must outlive pruned subjects.
- Every child row's `tenant_id` equals its parent's `tenant_id`. The repositories enforce this because LRM never takes `tenant_id` from caller input for child rows. It copies it from the parent. Integration tests verify it (see [tenant-isolation](../tenancy/tenant-isolation.md)).
