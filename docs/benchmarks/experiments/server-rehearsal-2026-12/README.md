# Server rehearsal of the zero-downtime deploy (2026-12-21 and 2026-12-22)

One run of the deploy pipeline against a real VPS. It is a rehearsal, not a benchmark: nothing here is a capacity
figure, and the numbers hold only for this host, this load and these commits. Times are UTC.

## Environment

| Item | Value |
|---|---|
| Server | ParsPack VPS in Iran, 4 vCPU, 7935 MB RAM, no swap, 96 GB disk, Ubuntu 26.04.1 LTS |
| Software | Docker CE 29.10.2, Compose v5.8.1, buildx 0.39.1, PgBouncer 1.26.1, PostgreSQL 18.7, pgBackRest 2.60.1 |
| TLS | Let's Encrypt **staging** certificate, HTTP-01; probes and smoke test ran without certificate verification |
| Mirrors | Docker CE from `mirrors.ustc.edu.cn`, registry mirror `docker.arvancloud.ir` |
| Scale | one `app` and one `reverb` replica, observability profile off, no systemd timers |
| Load | probe only: 5 requests/s to `/up` and 1 request/s to the catalog (configured rates) |

## What the probe showed

`scripts/zero-downtime-check.sh`, HTTP only. A failure is any non-2xx answer, connection error or timeout.
"Runner" is the GitHub-hosted runner, "server" is the VPS itself.

| Workflow run | Event | Runner probe (requests / seconds / failed) | Server probe (requests / seconds / failed) |
|---|---|---|---|
| 50896758375 | rolling deploy 8de16de to 59bbb29 | 1105 / 188 / 0 | 1509 / 268 / 0 |
| 50898392385 | manual rollback to 8de16de | 1138 / 193 / 0 | 1474 / 262 / 0 |
| 51024496085 | rolling deploy to 6632e4c | 895 / 152 / 0 | not run (empty ssh-agent) |
| 51027741008 | deploy of 4b01c31, smoke test failed on purpose, automatic rollback to 6632e4c | 1674 / 284 / 0 | 2468 / 438 / 0 |

The first deploy on the empty server (run 50894609548: 499 requests, 414 connection errors) is not zero-downtime
evidence: nothing listened on port 443 until Traefik started.

## What may be claimed

In two rolling deploys, one manual rollback and one deliberately failed deploy with automatic rollback, the HTTP
probe recorded no failed request under this light load (runner probe in all four, server probe in three).

Not covered: WebSocket reconnection, changes to Traefik, Postgres, PgBouncer or Redis, the queue pause while
Horizon restarts, automatic rollback after a failed migration or healthcheck, pruning beyond 5 releases, backup
and restore, capacity, a production CA certificate.

## Durations (workflow logs)

| What | Duration |
|---|---|
| First deploy, `deploy.sh` | about 56 s |
| Deploy to 59bbb29, `deploy.sh` | 2 min 38 s (app roll 37 s, reverb roll 38 s) |
| Manual rollback | 2 min 48 s |
| Deploy to 6632e4c, `deploy.sh` | about 1 min 55 s |
| Failed deploy, whole event | 4 min 6 s, of which automatic rollback about 2 min |

The scheduler step took between 3 s and 59 s across five releases (46, 59, 3, 10 and 12 s); the cause of the
spread was not investigated. Retention removed the failed image (4b01c31) from the server once.

## Connections during a release

Sampled every 2 s on the server; a shorter peak can be missed. `pg_total` includes the sampler's own `psql`
session. The column positions of `SHOW POOLS` were checked against the header of PgBouncer 1.26.1.

| Release | `cl_active` | `cl_waiting` | `sv_active` | app backends | `pg_total` |
|---|---|---|---|---|---|
| deploy to 59bbb29 | 3 | 0 | 0 | 1 | 2 |
| manual rollback to 8de16de | 3 | 0 | 0 | 1 | 2 |
| deploy to 6632e4c | 2 | 0 | 0 | 2 | 3 |
| deploy of 4b01c31 (failed) | 2 | 0 | 0 | 1 | 2 |
| automatic rollback to 6632e4c | 3 | 0 | 0 | 1 | 2 |

`sv_active` 0 means no sample caught a server connection in use, not that none was used. The first deploy is left
out: its samples contain no application connection. `rollback.sh` runs `deploy.sh` for the target SHA, which
overwrites `conn-budget-<sha>.log`; copy the file before a rollback if you need it.

## Resources

Memory used was about 1.2 to 1.4 GB of 7935 MB with the stack running (the peak during a roll was not measured).
Disk used was about 5.8 GB.

## Failed attempts and findings

- Run 50770226015: the server could not reach `ghcr.io` (`no route to host`). Nothing changed on the server.
- Run 50881509959: timeout on a Redis blob from the registry mirror. Pulling the two pinned images by hand with
  retries got past it.
- Run 50882626199: on its first boot Postgres restarted once and `compose up --wait` reported it unhealthy. A
  second run succeeded. Cause unknown. Untested hypothesis: the `archive_mode` arguments reach the temporary
  init server.
- `mirror.arvancloud.ir/docker-ce` answers 301 to an HTML page. A check of the HTTP status alone (after following
  redirects) had wrongly passed it.
- The backup target was a placeholder: `archived_count` 0, `failed_count` 3366 at collection time, `pg_wal` 96 MB
  in 6 files. The `archive-push-queue-max` limit was never reached, so it is untested.
- Image tag `18-pgbackrest-1` was pushed twice, the second time by a queued workflow run that started about 34
  minutes late. Do not use it. The rehearsal used `18-pgbackrest-2`.
- Every dispatch of the same SHA rebuilds and re-pushes `aghigh-app:<sha>`, so the digest behind the tag changes.
- Both GHCR packages were pulled without a registry login.
- uid 1000 of the containers is the admin user `ops` on this host, so their files show as owned by `ops`.

## Raw files

`raw/` holds the probe summaries, the deploy step lines, `releases.log` and the connection samples. Workflow run
logs on GitHub expire.

## Addendum: production certificate, web client and login fix (after the rehearsal)

The sections above describe the rehearsal as run on 2026-12-21 and 2026-12-22. The same server was used afterwards.

- TLS: a Let's Encrypt **production** certificate now serves `raufian.ir` and `api.raufian.ir`.
- Web client: [Aghigh-frontend](https://github.com/mohammadRfn/Aghigh-frontend) 089a54a runs as a manually started container (`aghigh-web`) on the edge network. It has **no deploy pipeline**, so nothing in this report covers deploying it.

### Login answered 503

Login failed on the server with "Authentication is temporarily unavailable" (request id `2402fbf0-a534-4dbb-b447-8fdddd8d52b6`). Login needs `jwt/dummy.hash`, and nothing on the server created it. Neither the probe nor the smoke test attempts a login, so the deploys passed. Fixed in #87: `deploy.sh` now creates the file if it is missing. The author then logged in, created a category and a product, and used the lobby and chat by hand.

### Later runs

| Workflow run | Commit | Event | Result |
|---|---|---|---|
| 51179684693 | 8bab2cd | manual run, Traefik recreated and certificate changed | succeeded, but the probe recorded 1106 failures in 1192 requests |
| 51302914267 | d0346b5 | deploy without infrastructure recreation | succeeded; 1092 requests in 186 s, 0 failed |
| 51458476011 | 5ec5f4a | deploy while the lobby was in use | succeeded; 1192 requests in 203 s, 0 failed |

Run 51179684693 is **not** zero-downtime evidence. The failures were not broken down by cause.

During run 51458476011 the author sent lobby messages by hand from two accounts and all of them arrived. The number of messages, their timing against the Reverb roll and whether the clients reconnected were not recorded, so this does not show WebSocket reconnection. The support chat was not tested during a deploy.
