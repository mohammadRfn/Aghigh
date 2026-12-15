# ADR 0005: Stock reservation strategies (atomic by default, locking, deliberately broken naive)

Status: accepted (Task 5). Recorded retroactively in Task 12 from the code and from the recorded Task 10 results;
the code already referred to this number (`StockStrategy`, `LockingStockStrategy`, `inventory.strategy`).

## Context

Many orders can race for the last units of one product. Reserving stock must never reserve more than exists,
must not deadlock when two orders list the same products in opposite order, and must work behind PgBouncer in
transaction pooling mode (no session state, no session-level advisory locks). The project is also meant to be
load-tested, so the unsafe behaviour has to be reproducible, not only described.

## Decision

`Modules\Inventory\Contracts\StockStrategy` has three implementations, selected by `STOCK_STRATEGY`
(`config/inventory.strategy`):

| Strategy | What it does | Status |
|---|---|---|
| `atomic` | One conditional `UPDATE stock_items SET available = available - ?, reserved = reserved + ? WHERE product_id = ? AND available >= ?` per product; rows affected decides. | **Default** |
| `locking` | `SELECT ... WHERE product_id IN (...) ORDER BY product_id FOR UPDATE`, check in PHP, then write. | Safe alternative |
| `naive` | Read without a lock, check in PHP, write absolute values (lost update). | Deliberately broken; refused outside `local`, `testing` and `loadtest` |

- `atomic` makes the check and the write one statement. Under `READ COMMITTED`, a writer that waited for the row
  lock re-evaluates the `WHERE` clause against the latest committed row version, so two requests cannot both take
  the last unit. No lock outlives the statement and the short enclosing order transaction.
- `locking` takes row locks in ascending `product_id` order in a single statement, which rules out deadlocks between
  orders that list the same products in opposite order. The locks are held until the end of the order transaction.
- `naive` is kept so that the race is demonstrable. `STOCK_NAIVE_DELAY_MS` widens the read-to-write window in the
  Concurrency suite (a test aid, never a latency figure).
- Reservations are rows (`stock_reservations`) with an expiry; `orders:verify-invariants` checks the result.

## Evidence (recorded, one laptop, see docs/limitations.md)

Scenario `order-flood`, 150 users, stock 50, 3 runs per strategy on one commit (README, "Race conditions"):

| Measurement | `naive` | `locking` | `atomic` |
|---|---|---|---|
| Units reserved or sold beyond the initial stock | 50 / 42 / 27 | 0 / 0 / 0 | 0 / 0 / 0 |
| Violations found by `orders:verify-invariants` | 1 / 1 / 1 | 0 / 0 / 0 | 0 / 0 / 0 |
| HTTP p95, main phase (ms) | 11674 (4551 to 12311) | 1482 (1465 to 1499) | 1454 (1400 to 1497) |

The p95 ranges of `locking` and `atomic` overlap, so no latency difference between them is claimed. `atomic` is the
default because it holds no lock beyond one statement, not because it was measured faster.

## Consequences

- Correctness does not depend on the strategy chosen between `atomic` and `locking`; only `naive` violates the
  invariant, and it cannot be enabled in production-like environments.
- `StockStrategy` is an extension point. A Redis/Lua flash-sale strategy is mentioned in the contract's comment and is
  not implemented.
- Not measured: behaviour with many products per order or with very hot rows beyond the `order-flood` load above.
