# Aghigh: project overview

Aghigh is an API-only e-commerce backend built to be load-tested. Correctness under concurrency comes first: stock
reservation that cannot oversell, idempotent order placement, rate limiting, live support chat, and recorded
before/after measurements. This page is the map; each topic links to the document that owns it.

The web client lives in a separate repository, `Aghigh-frontend` (React 19, TypeScript, Persian-first).

## Stack

Laravel 13 on PHP 8.5 and FrankenPHP (Octane), PostgreSQL 18 behind PgBouncer (transaction pooling), Redis 8 with
separate roles, Horizon (queues), Reverb (WebSocket), JWT (EdDSA), Pest and Larastan, Docker Compose, Traefik.

## Conventions

- One versioned HTTP API under `/api/v1`; errors are RFC 9457 `problem+json`; every request carries `X-Request-Id`.
- Money is an integer in minor units plus an ISO currency code; IDs are UUIDv7 ([ADR 0001](adr/0001-ids-money-and-module-data.md)).
- Redis roles are never mixed: disposable `cache`, durable `queue`, `state` for anything correctness depends on
  ([ADR 0002](adr/0002-redis-roles.md)), and a dedicated database for metrics ([ADR 0010](adr/0010-metrics-redis-db-and-cardinality.md)).
- Behind PgBouncer there are no session-level locks and no session state; transactions stay short.

## Modules

Modules live in `Modules/*` (nwidart). A module may use another only through its Contracts, Events and DTOs, and
other modules' data is referenced by id only; `tests/Arch` enforces this.

| Module | Responsibility | Read |
|---|---|---|
| Shared | Kernel: errors, request id, limiter, metrics contract, logging, live status endpoint | [rate-limiting](rate-limiting.md), [observability](observability.md), [lobby](lobby.md) |
| Identity | Registration, login, EdDSA JWT, rotating refresh tokens, roles | [ADR 0003](adr/0003-identity-jwt-refresh.md), [api-identity](api-identity.md), [security](security.md) |
| Catalog | Products, categories, cached listing, a deliberately naive benchmark endpoint | [ADR 0004](adr/0004-catalog-cache-and-currency.md), [catalog-api](catalog-api.md), [performance-notes](performance-notes.md) |
| Inventory | Stock levels and reservations with three strategies | [ADR 0005](adr/0005-stock-strategies.md) |
| Ordering | Idempotent order placement, cancellation, payment saga | [ADR 0006](adr/0006-place-order-transaction.md), [ADR 0007](adr/0007-order-saga.md) |
| Payment | Simulated gateway and a signed webhook | [payments](payments.md) |
| Chat | Live support chat on Reverb and the public lobby | [ADR 0009](adr/0009-chat-sequencing-and-queue-claim.md), [chat-protocol](chat-protocol.md), [lobby](lobby.md) |
| Ticketing | Asynchronous support tickets for customers and staff | [ticketing](ticketing.md) |
| Notification | Reserved: only a ping route, no logic yet (mail jobs run on the `notifications` queue) | [queues](queues.md) |

## How the pieces fit

- **Edge:** Traefik routes `/api/v1` to the app and `/app` to Reverb; `/internal` and `/horizon` are denied on the
  public entrypoint. In the production compose model Traefik is the only service with published ports
  (`make prod-config` proves it).
- **Ordering:** `POST /orders` prices, reserves stock and creates the order in one transaction, then queues a payment
  saga (charge, confirm, notify) with compensation. See ADR 0006 and ADR 0007.
- **Queues:** Horizon runs four supervisors (`orders`, `broadcasts`, `notifications`, `default`); every job is
  idempotent. See [queues](queues.md).
- **Real time:** REST is the source of truth; WebSocket broadcasts only carry ids and clients gap-fill by sequence
  number. See [chat-protocol](chat-protocol.md).
- **Limits:** named limiters in `config/rate-limits.php`, a Lua sliding log for orders, explicit fail-open or
  fail-closed behaviour per limiter. See [rate-limiting](rate-limiting.md) and [ADR 0008](adr/0008-sliding-log-in-lua.md).

## Operating it

- **Observability:** Prometheus, Grafana (6 dashboards), Loki with Alloy, and GlitchTip, started with `make obs-up`.
  Alert rules are evaluated by Prometheus; no notification routing is configured. See
  [observability](observability.md) and [ADR 0010](adr/0010-metrics-redis-db-and-cardinality.md).
- **Load tests:** seven k6 scenarios with a versioned result schema; the README tables are generated from
  `docs/benchmarks/` by `make bench-report`. Read [limitations](limitations.md) before quoting any number: they come
  from one laptop and are regression guards, not capacity claims. Rules: [benchmarks](benchmarks/README.md).
- **Deployment:** digest-pinned production compose, a zero-downtime roll script with automatic rollback, Ansible host
  roles and pgBackRest backup scripts, all linted in CI. The [runbook](runbook.md) states exactly which parts have
  not been executed against a real host. Decision: [ADR 0011](adr/0011-zero-downtime-roll.md).
- **Migrations:** expand-only per release, checked in CI. See [migration-policy](migration-policy.md).

## How the work was staged

The documents refer to build stages as "Task N".

| Stage | Subject | Main document |
|---|---|---|
| before Task 3 | Skeleton, Docker stack, Shared kernel | AGENTS.md |
| Task 3 | Identity | ADR 0003 |
| Task 4 | Catalog | ADR 0004 |
| Task 5 | Ordering and Inventory | ADR 0005, ADR 0006 |
| Task 6 | Queues, payment saga, webhook | ADR 0007 |
| Task 7 | Rate limiting | ADR 0008 |
| Task 8 | Live chat | ADR 0009 |
| Task 9 | Observability | ADR 0010 |
| Task 10 | k6 load tests and baselines | benchmarks |
| Task 11 | Zero-downtime deployment | ADR 0011, runbook |
| Task 12 | Generated benchmark report and docs checks | README |
| after Task 12 | Frontend-readiness API, lobby and live status, ticketing | frontend-readiness, lobby, ticketing |

## Local development

`make init`, `make up`, `make test`; static checks with `make lint` and `make stan`; races and Lua with
`make test-int`. Everything runs in Docker; see AGENTS.md before running anything on the host.
