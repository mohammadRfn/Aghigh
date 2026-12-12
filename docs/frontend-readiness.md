# Frontend readiness (additive API changes)

Small, backward-compatible additions the web client needs. Nothing in the deploy tooling (`compose.prod.yml`,
`ansible/`, `scripts/deploy/`, `docs/deploy/`, `.github/`) changed.

| Change | Where | Deploy safety |
|---|---|---|
| `GET /api/v1/admin/products` (any status; `status`, `category`, `q`, `per_page`, `cursor`) | `Catalog` `AdminProductIndexController` | New route and controller only. The cached public list and its benchmarks are untouched. |
| `GET /api/v1/admin/users` (`q`, `role`, `per_page`, `cursor`; admin only) | `Identity` `AdminUserController` | New route and controller only. |
| `order_items.product_name` (nullable) and `product_name` on every order line of the API | `Ordering` migration `2026_11_29_000001`, `ProductPrice::$name` | **Expand phase** (docs/migration-policy.md): the previous release neither reads nor writes the column and keeps working; old rows and replayed idempotent responses simply have no `product_name` (clients treat it as optional). Deploys run `migrate` before the new containers start, so the new `PlaceOrder` always finds the column. A rollback needs no `migrate:rollback`. |
| `AUTH_VERIFY_REDIRECT` (default `false`) | `Identity` middleware `RedirectVerifyToFrontend` | Off by default: identical behaviour until the variable is set. When `true`, a browser opening the e-mailed verify link (`Accept: text/html`) is redirected to `AUTH_FRONTEND_URL/verify-email?status=success\|invalid`. JSON clients are unchanged. |
| `php artisan identity:make-staff <email> --role=admin\|support_agent` | `Identity` console | Creates a verified account (password policy applies) or promotes an existing one; audit logged with ids only. |

Run it in the stack: `docker compose --env-file .env.docker exec app php artisan identity:make-staff boss@example.com --role=admin`
(it asks for the password; do not pass `--password` outside tests, arguments land in the shell history).

Not changed on purpose: public stock/availability, chat participant names, a waiting-queue listing for agents, the
Notification module. They touch cached or benchmarked paths or the chat wire protocol and need their own task.
