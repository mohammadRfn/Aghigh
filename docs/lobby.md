# Public lobby and live status

A site-wide group chat for every signed-in user plus a public, read-only panel that shows how loaded the server and
the WebSocket layer are. Both exist to make the system's behaviour visible; neither is a source of truth.

## Lobby

- `GET /api/v1/lobby/messages` (`auth:api`, `chat-read`): newest messages ascending (`limit`, default 50, max 200) or
  `?after_seq=N` gap-fill (repeat while `meta.has_more`). `meta.you` is the caller's own handle and role.
- `POST /api/v1/lobby/messages` (`auth:api`, `lobby-messages` 20/min per user, fails closed): body 1..500 characters
  (after trim, counted in characters), `client_message_id` 16..64 URL-safe characters. Returns 201 with the message.
  There is no server-side idempotency: the id is echoed so a client can match its optimistic message to the broadcast.
- Channel `private-lobby` (`POST /api/broadcasting/auth`, any signed-in role, same per-user connection cap), event
  `lobby.message` (queue `broadcasts`). Best effort: clients order and dedupe by `seq` and gap-fill after a reconnect.
- Storage: Redis only, through `ChatState` (`chat:lobby:seq`, `chat:lobby:messages`), newest `chat.lobby.keep` (200)
  messages. A Redis flush empties the room; nothing else is lost. Postgres is not involved.
- Privacy: senders appear as `HMAC(user id, APP_KEY)` (first 4 hex characters) plus their role. No name, email or id is
  ever sent. Rotating `APP_KEY` re-rolls every handle.

## Live status

`GET /api/v1/status/live` is public (no token), per-IP limited (`status-live`, 90/min, fails open) and cached on the
`metrics` Redis db for 2 seconds, so any number of open panels costs one computation per window.

| key | source | null when |
|---|---|---|
| `cpu.load1/cores` | `sys_getloadavg()` (load of the whole host, informational), cgroup `cpu.max` or `/proc/cpuinfo` | unreadable |
| `cpu.pct` | delta of `usage_usec` in cgroup v2 `cpu.stat` between two samples, divided by wall time x `cores` (this container only, 100 = all its cores busy) | no cgroup v2 `cpu.stat`, no previous sample, window < 0.5 s or > 120 s, counter reset |
| `memory.used_mb/limit_mb/pct` | cgroup v2/v1 of the container, else `/proc/meminfo` | unreadable |
| `latency.redis_ms/database_ms` | one `PING` on `state`, one `select 1` through PgBouncer | the probe failed |
| `http.rps/error_rate/p95_ms` | delta of `aghigh_http_requests_total` and the duration histogram between two samples | no previous sample, window < 0.5 s or > 120 s, counter reset, metrics driver `null` |
| `queue.*` | `QueueMetrics::snapshot()` (backlog, pending per queue, oldest age, Horizon wait estimate, failed) | unreadable (`estimated_wait_seconds` is Horizon's estimate) |
| `websocket.up/connections` | the same signed Pusher API call as `reverb_pusher_api_connections` (channel-subscribed connections, not all sockets) | `websocket` is null when Reverb is not configured |

The endpoint's own requests are excluded from the HTTP numbers, so watching the panel does not add to them.
`p95_ms` is interpolated inside histogram buckets, so it is an estimate. Nothing here is a benchmark.
