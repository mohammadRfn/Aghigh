# ADR 0006: POST /orders in one short transaction with a database-backed idempotency key

Status: accepted (Task 5). Recorded retroactively in Task 12 from `PlaceOrder` and its tests; the code already
refers to this number. The payment that follows is a saga and is decided in ADR 0007.

## Context

Placing an order must price the items on the server, reserve stock, create the order and stay safe when a client
retries or two identical requests arrive at once. PgBouncer runs in transaction mode, so a transaction must be short
and must never wait on the network. Redis is allowed to lose data (see ADR 0002), so it cannot be the only
idempotency record.

## Decision

`Modules\Ordering\Actions\PlaceOrder` runs the whole placement in ONE database transaction:

1. `SET LOCAL lock_timeout` (`ordering.idempotency_lock_timeout_ms`, default 3000 ms), then
   `INSERT ... ON CONFLICT DO NOTHING` into `idempotency_keys` (unique per `user_id` and `key`, status `in_progress`).
2. `SET LOCAL lock_timeout` back to `ordering.lock_timeout_ms` (default 0, the server default) for the stock step.
3. Price the items with the `Catalog` `ProductPricing` contract. The client never sends money. All items must share
   one currency, be active, and stay under `ordering.max_total_minor`; otherwise 422.
4. Create the order (`pending`, `expires_at` = now + `ordering.reservation_ttl_seconds`, default 900) and its items.
5. `StockReservations::reserve` (ADR 0005). Out of stock throws 409 and rolls everything back.
6. Transition to `reserved` with a conditional `UPDATE` and an outbox row `OrderReserved`.
7. Queue the payment saga with `afterCommit`, so nothing is pushed if the transaction rolls back (ADR 0007).
8. Store the 201 response in the idempotency row and mark it `completed`.

Idempotency rules:

- A completed response is first looked up in the `state` Redis (`ordering.idempotency_cache_ttl_seconds`, default
  86400 s). This is a fast path only; the database row is the truth, and cache failures are ignored.
- The same key with a different payload hash is rejected with 422 `idempotency-key-reuse`.
- A concurrent duplicate blocks on the unique index. After the first request commits it replays the stored response;
  after a rollback it executes itself; if `lock_timeout` expires it gets 409 `idempotency-in-progress` with
  `Retry-After: 1`. A row that is not `completed` is never guessed at.
- `SET LOCAL` lives and dies with the transaction, so it is safe behind PgBouncer in transaction mode.
- The business budget `OrderRateBudget` (orders per minute per user) is consumed after the replay check and outside
  the transaction: replays are free, a rolled-back attempt (for example 409 out of stock) is not refunded.

## Alternatives rejected

- Idempotency only in Redis: an eviction or outage would allow a second order.
- Separate transactions for key, order and stock: a crash between them leaves a half-placed order.
- One transaction that also calls the payment gateway: it would pin a PgBouncer server connection for the gateway's
  latency and could not undo a capture (ADR 0007).

## Evidence

- Every recorded `order-flood` run replays 30 % of its keys (45 replays per run in the official series): replay
  mismatches 0 and orders created twice 0 in all runs (README, "Replays inside the official order-flood series").
- Tests: `Modules/Ordering/tests/Feature/IdempotencyCacheTest.php`, `IdempotencyCacheFailureTest.php` and
  `Modules/Ordering/tests/Concurrency/HttpRacesTest.php`.

## Consequences

- A duplicate that arrives while the first request is running waits at most `idempotency_lock_timeout_ms`.
- The stock step has no lock timeout by default (`lock_timeout_ms` = 0), so with the `locking` strategy a waiter
  waits for the row lock as long as the holder's transaction lasts.
- Not measured: the behaviour of the 409 `idempotency-in-progress` path under load.
