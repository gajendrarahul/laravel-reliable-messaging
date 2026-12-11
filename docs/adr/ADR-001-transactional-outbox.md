# ADR-001: Transactional Outbox for outbound messaging

| Field | Value |
|---|---|
| Number | ADR-001 |
| Title | Transactional Outbox for outbound messaging |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

Laravel applications commonly notify other systems after a database write, using direct HTTP calls or queued jobs. The business write and the notification go to two different systems, so they cannot be atomic.

## Problem statement

How can LRM guarantee that an outbound message exists if and only if the business transaction that produced it committed?

## Options considered

- A. Transactional Outbox: write the message rows in the same database transaction and on the same connection as the business data, and deliver asynchronously
- B. Dispatch a queued job with `afterCommit`
- C. Two-phase commit or XA between the database and a broker
- D. Change data capture (database log tailing) with an external tool

## Decision

Option A. `OutboxRecorder::record()` inserts the message and planned deliveries on the host's connection inside its open transaction. It throws `OutboxTransactionRequired` if that connection has no open transaction. `afterCommit` is used only to wake workers.

## Detailed technical reasoning

Atomicity is a property of a single database transaction on a single session. By inserting `outbox_messages` and `outbox_deliveries` through the same `Illuminate\Database\Connection` (the same PDO), LRM inherits the host's commit and rollback outcome exactly. Option B still loses the message if the process dies between commit and enqueue, or if the queue backend (often Redis) loses data. Option C is unavailable on typical Laravel stacks and is operationally heavy. Option D needs infrastructure (Debezium/Kafka) that the brief excludes. The `transactionLevel() > 0` guard turns the most common integration mistake (recording outside a transaction, or on a different connection) into an immediate exception instead of a silent loss of atomicity.

## Advantages

- Lost and phantom messages become impossible for committed transactions
- No infrastructure beyond the existing database
- Messages are queryable, auditable and replayable

## Disadvantages

- Extra writes inside every host transaction (1 message + N deliveries + 1 planning SELECT)
- Requires a running worker fleet
- Hosts must use the same connection for business data and LRM

## Operational consequences

Workers (`outbox:work`) must be supervised. Table growth requires pruning (ADR-015). Delivery latency depends on worker polling or wake-ups.

## Security implications

Payloads are stored at rest in the database and inherit its encryption-at-rest and access controls. Payload size is bounded (256 KiB) to limit abuse.

## Database implications

Two inserts per recorded message plus a planning SELECT. The tables must live in the same database as the business data, which in separate-tenancy mode means every tenant database (ADR-019).

## Alternatives rejected

- afterCommit queued jobs: not durable against crashes or queue data loss
- XA/2PC: not available or practical
- CDC: external infrastructure, out of scope

## Related ADRs

- ADR-002
- ADR-003
- ADR-006
- ADR-019
- ADR-021
