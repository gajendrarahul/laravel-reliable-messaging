# ADR-011: Transactional Inbox with durable deduplication

| Field | Value |
|---|---|
| Number | ADR-011 |
| Title | Transactional Inbox with durable deduplication |
| Status | Accepted |
| Date | 2026-12-11 |

## Context

Senders retry. Processing synchronously in the webhook request risks partial effects and timeouts.

## Problem statement

How should LRM acknowledge, deduplicate and process inbound webhooks so that business effects happen once?

## Options considered

- A. Verify, then store (unique key), commit, return 202, then process asynchronously in a transaction that includes the business writes and the processed mark
- B. Process synchronously, then return 200
- C. Store, then dispatch a queued job

## Decision

Option A. Dedup on `(tenant_id, source, idempotency_key)`. Processing runs in T8 with a lease check under `FOR UPDATE`. Processors must write on the provided connection. Duplicates get 202 and are never reprocessed.

## Detailed technical reasoning

Returning 202 after a durable commit turns the sender's retry into a cheap no-op. Holding the inbox row lock during processing plus SKIP LOCKED in recovery prevents double processing by a live worker. Committing business writes together with `status='processed'` makes database effects effectively once. Queued jobs (C) reintroduce the dual-write problem between the inbox row and the queue.

## Advantages

- Fast acknowledgement
- Effective-once database effects
- Durable audit of inbound traffic

## Disadvantages

- External side effects in processors are not covered (documented, with the outbox as the mitigation)
- Rows are locked during processing

## Operational consequences

Inbox retention must exceed the senders' retry horizons. Processor runtime is bounded by the lease guidance.

## Security implications

Nothing unverified is stored. Responses are generic. The tenant comes from routing data only.

## Database implications

Upsert with `duplicate_count`. Claim and lease columns mirror deliveries.

## Alternatives rejected

- Synchronous processing
- Queue dispatch

## Related ADRs

- ADR-002
- ADR-010
- ADR-019
