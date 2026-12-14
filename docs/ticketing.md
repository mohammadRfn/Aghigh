# Support tickets

Asynchronous support for customers and administrators: a requester opens a ticket, the support team answers, either side
closes it. It is separate from the live chat (`docs/chat-protocol.md`), which is unchanged. Module: `Modules/Ticketing`.

## Roles

| role | may |
|---|---|
| `customer`, `admin` | open tickets; read, answer, close, reopen and rate **their own** tickets (a requester acts as requester even when they are an administrator) |
| `support_agent`, `admin` | see every ticket they did not open; answer, post internal notes, change status, priority and category, close, reopen; take or release tickets. Only an `admin` assigns other people or takes over |
| `support_agent` | cannot open tickets |

Unknown, malformed and foreign ids all answer the same `404 not-found` (no existence leak). Wrong role is `403 forbidden`.

## Lifecycle

`open` (waiting for support) -> `pending` (waiting for the requester) -> `resolved` (answered, reopenable) -> `closed` (final).

- Opening a ticket: `open`. A staff reply moves it to `pending` (or to the `status` sent with the reply: `open`, `pending`,
  `resolved`). A requester reply moves `pending` and `resolved` back to `open` (`reopened` event for `resolved`).
- Either side may close at any time (`closed_by` is `customer`, `admin`, `support_agent` or `system`). A closed ticket takes
  no more replies, changes or assignments; open a new ticket instead.
- A `resolved` ticket the requester does not answer is closed by the scheduler (`CloseStaleResolvedTickets`, hourly,
  pushed as a job on `default`) after `TICKETING_AUTO_CLOSE_DAYS` (7; `0` = never).
- The requester may rate once (1..5 and an optional comment) when the ticket is `resolved` or `closed`.
- Priorities `low`, `normal`, `high`, `urgent`; a customer picks `low`..`high`, `urgent` is for staff and administrators.
  Categories: `order`, `payment`, `account`, `product`, `technical`, `other`.
- First-response target by priority (`ticketing.first_response_minutes`, configuration, not a promise): staff see
  `first_response_due_at` and `overdue` (no staff answer yet, still active, past the target).

## Endpoints (all `auth:api`, `Cache-Control: private, no-store`)

| method and path | limiter | notes |
|---|---|---|
| `GET /api/v1/tickets` | `ticket-read` | `scope` = `mine` (default for customers and admins), `assigned`, `queue` (unassigned, active; default for agents), `all` (staff). Filters `status`, `priority`, `category`, `overdue=1` (staff), `q` (subject; staff also e-mail; `#123` or `123` = ticket number; matched literally). Keyset pagination: `per_page` (max 50), `cursor`, `meta.next_cursor`. Newest first |
| `POST /api/v1/tickets` | `ticket-create` | `subject` 1..200, `body` 1..5000 (characters, after trim), `category`, optional `priority`, `client_request_id` 16..64 URL-safe characters. `201`; the same id with the same content answers `200` with the existing ticket; other content is `409 client-request-id-reuse`. `409 ticket-limit-reached` above `TICKETING_OPEN_PER_REQUESTER_MAX` (20) active tickets |
| `GET /api/v1/tickets/summary` | `ticket-read` | `data.mine` counts by status; `data.desk` (staff, else null): counts plus `queue`, `assigned_to_me`, `overdue` |
| `GET /api/v1/tickets/staff-members` | `ticket-read` | staff only: `[{id, name, email, role}]`, the assignee picker |
| `GET /api/v1/tickets/{id}` | `ticket-read` | ticket plus `can` (what the caller may do now) |
| `PATCH /api/v1/tickets/{id}` | `ticket-manage` | staff: any of `priority`, `category`, `status` (`open`, `pending`, `resolved`) |
| `POST /api/v1/tickets/{id}/assign` | `ticket-manage` | `agent_id`: a staff user id, `"me"` or `null` (key required). An agent takes a free ticket or releases their own; an admin assigns anyone |
| `POST /api/v1/tickets/{id}/close` | `ticket-manage` | optional `reason` (<= 500), shown to both sides |
| `POST /api/v1/tickets/{id}/reopen` | `ticket-manage` | `resolved` only, either side |
| `POST /api/v1/tickets/{id}/rating` | `ticket-manage` | requester: `rating` 1..5, optional `comment` (<= 500). `409 already-rated`, `409 not-rateable` |
| `GET /api/v1/tickets/{id}/entries` | `ticket-read` | the timeline ascending: `limit` (default 50, max 200, above = 422), `after_seq` to page forward while `meta.has_more` |
| `POST /api/v1/tickets/{id}/entries` | `ticket-reply` | `body`, `client_message_id` (same rules and replay semantics as `client_request_id`), staff only: `internal` (note) and `status` |
| `GET /api/v1/ticketing/ping` | none | module health |

Problem types (`type` ends with): `not-found`, `forbidden`, `ticket-closed`, `invalid-ticket-transition`,
`ticket-limit-reached`, `already-rated`, `not-rateable`, `client-request-id-reuse`, `client-message-id-reuse`; validation
errors are the usual 422 with an `errors` object.

## Timeline entries

`kind` is `message` (both sides), `note` (staff only) or `event` (status, assignment, priority, category, close, rating).
Requesters receive messages and **public** events only (`status_changed`, `reopened`, `closed`); notes and the internal
events (`assigned`, `unassigned`, `priority_changed`, `category_changed`, `rated`) carry `is_internal` and never leave the
staff side. Every entry carries `from_requester` (the author is the person who opened the ticket), so a requester can tell
their own lines from the team's without learning anybody's id; staff also see `internal` and `author_id`. `seq` is gapless per ticket (`UPDATE ... RETURNING` inside the
writing transaction, same technique as Chat); clients order and dedupe by `seq` and by `client_message_id`.

## Privacy and logging

- The requester's e-mail address is snapshotted at creation for staff (list search and display); requesters never see it
  and never learn which agent answered (`assigned_agent_*` is staff-only).
- Subjects, bodies, notes, reasons and e-mail addresses are never logged. Audit lines carry fixed messages
  (`ticket_opened`, `ticket_reply_added`, `ticket_note_added`, `ticket_updated`, `ticket_assigned`, `ticket_closed`,
  `ticket_auto_closed`, `ticket_reopened`, `ticket_rated`) and HMAC-hashed ids only.

## Storage

Tables `tickets`, `ticket_entries`, `ticket_counters` (migration `2026_12_13_000001`). Ids of other modules are plain indexed
uuid columns without foreign keys (ADR 0001); only `ticket_entries.ticket_id` references `tickets`. Ticket numbers come from
the single `ticket_counters` row incremented in the creating transaction (serializes creators, no gaps; fine at this write
rate). On Postgres, CHECK constraints guard status, priority, category, role, rating and `closed_at`.

## Not in this version

No attachments, no e-mail or push notifications for new replies, no live push (clients poll the ticket and its timeline),
no SLA pause/business hours, no merge or split, no tags, no per-agent group queues. Each is additive.

## Settings

`TICKETING_BODY_MAX_CHARS`, `TICKETING_OPEN_PER_REQUESTER_MAX`, `TICKETING_AUTO_CLOSE_DAYS`, and the limiters
`TICKET_READ_RATE` (120/min, fails open), `TICKET_CREATE_RATE` (5), `TICKET_REPLY_RATE` (30), `TICKET_MANAGE_RATE` (60), all
per user and failing closed except reads. Tests: `make test` (`Modules/Ticketing/tests`, `tests/Arch/TicketingBoundaryTest.php`).
