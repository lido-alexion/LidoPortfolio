# API Documentation

Base URL: `/api`

**Private ChatGPT schedules:** `GET /admin/chatgpt-supervisor`, `POST /admin/chatgpt-supervisor/schedules`, `PUT|DELETE /admin/chatgpt-supervisor/schedules/{id}`, `POST /admin/chatgpt-supervisor/schedules/{id}/{start|stop|run}`, `POST /admin/chatgpt-supervisor/schedules/{id}/reconcile`, `POST /admin/chatgpt-supervisor/stop-all`, and `POST /admin/chatgpt-supervisor/control/{open|close|frame|input|reset}` require the configured owner admin's stateful browser session and CSRF protection. Control calls except `open` require an expiring `X-Chatgpt-Control` token. The internal `GET /internal/chatgpt/runs/{id}/guard` requires the private companion service token and is never a user API. Full contract: [`openapi/chatgpt-supervisor.json`](openapi/chatgpt-supervisor.json); operations: [`docs/current/chatgpt-supervisor.md`](../docs/current/chatgpt-supervisor.md).

**`/api/v1` machine-readable contract (V4-FEAT-025):** [`openapi/v1.json`](openapi/v1.json) (OpenAPI 3.0.3). Regenerated with `php artisan openapi:v1`. A copy is also at [`public/docs/openapi-v1.json`](public/docs/openapi-v1.json). This file remains the human notes for legacy `/api` (non-v1) routes.

**TOS list pagination (V4-FEAT-028):** `GET /api/v1/securities`, `/price-bars`, `/recommendations`, `/orders`, `/transactions`, `/notifications`, `/reviews` accept `page` (default 1) and `pageSize` (alias `per_page`). Response `meta` includes `{page, pageSize, total, lastPage}`. Max page size 200 (price-bars 500). Candidates, evaluations, positions, and pending-execution are not paginated.

**V4-SPEC-004 cash-ledger LOAN / RECALL / BRIDGE (2026-08-28):** `GET /cash/ledger` `entry_type` may be `loan`, `recall`, or `bridge` in addition to `deposit`, `withdrawal`, `adjustment`, `buy`, `sell`. Amount is signed (positive = cash in, negative = cash out). Intra-strategy transfers post both signs so physical cash is unchanged. Delayed Proceeds from Stock Sale post as `recall` or `bridge`, not `deposit`. No new cash mutation endpoints.

**Cash statement pagination:** `GET /cash/statement` accepts `page`, `per_page` (1–100), and optional `order=asc|desc`. `asc` remains the default for API compatibility; `desc` sorts by effective date, creation timestamp and ID newest-first. Running balances are always computed chronologically. The Cash Management page requests `desc` and exposes 25/50/100 rows per page.

**Kite cash provenance:** `GET /cash/kite-funds` includes the user's connected Kite account identifiers for explicit attribution in the cash form. `POST /cash/deposit`, `/cash/withdraw`, and updates to deposit/withdrawal entries accept optional nullable `broker_account_id`; omitted/null remains unattributed and is never inferred from the currently connected account. Newly selected identifiers must belong to a Kite connection on the authenticated user. Existing provenance remains editable after that connection is removed. Adjustments cannot carry broker provenance. Cash statement rows return the stored `broker_account_id`. Same-account/date manual flows are compared with that account's snapshot; untagged activity remains review-required.

**Advanced broker orders (V4-FEAT-002):** `GET/POST /api/v1/protections`, `GET /api/v1/protections/{id}`, `POST /api/v1/protections/{id}/cancel`, `POST /api/v1/protections/{id}/reconcile`. One open GTT Target **or** Stop-Loss per Strategy position. Place/cancel are Semi-Automatic attended actions (existing automated-execution entitlement + TOTP + Kite). Prices are Strategy-derived (`target_amount / quantity` or OD-13 stop). Does not write ledger/cash/capital/lending. OpenAPI: [`openapi/v1.json`](openapi/v1.json).

**Artifact Library Bundle recovery:** `GET /api/v1/artifact-library/bundle-deployments/{uuid}` reads the exact deployment for the authenticated requester and active Portfolio. It returns only UUID, status, allowlisted failure code, and member artifact UUID/version/action/resulting revision ID. It does not apply or replay a plan. The deploy lookup also requires this same active Portfolio; a UUID belonging to another Portfolio is refused before any plan or member mutation. `POST .../{uuid}/deploy` remains an explicit mutation and completed plans are not idempotently replayed.

**Kite CNC trade review:** `GET /reconciliation/trades/review` lists unresolved review rows for the active Portfolio and currently connected Kite account (`status`, `trading_date`, `per_page` filters); `GET /reconciliation/trades/review/{item}` returns bounded evidence and exact existing-transaction candidates. `POST /reconciliation/trades/review/{item}/resolve` accepts `action=acknowledge_unresolved` or `match_existing`, plus `idempotency_key` and the displayed `evidence_key`; `match_existing` also requires `transaction_id`. Review resolutions are account-bound and manual matching requires the same stock, venue, side, date, quantity, and price. Acknowledgment preserves unresolved status; neither action writes a broker order or creates a transaction. These routes require authenticated session access and portfolio read/write token scopes respectively.

## Auth (session cookies — no Bearer token)

Uses Laravel Sanctum SPA mode. Browser must send cookies (`credentials: include`). Call `GET /sanctum/csrf-cookie` before login.

Browser requests select a session with `X-Stox-Auth-Context: investor` or `X-Stox-Auth-Context: admin`. Omit it for the existing investor/native login context. The admin context uses its own HttpOnly session and remember-me cookies; role mismatch fails closed. Send the selected context on `/sanctum/csrf-cookie`, `/api/auth/csrf-token`, login, API calls, and logout. The SPA exposes the admin entry from Login as **Administrator sign-in** (`/login?auth_context=admin`).

- `POST /auth/transition` — body: a random 64-character hex `transition_id` shared by this browser's tabs. Returns that ID, the next `transition_generation`, a server-authenticated `transition_lease_expires` Unix timestamp, and role-bound `transition_lease_signature`; requires the session CSRF token and is limited to 20 requests per minute per IP. The lease lasts 401 days (one day longer than Laravel's 400-day remember recaller).
- Browser clients send `X-Stox-Session-Selector: v2.<transition_id>.<lease_expiry>.<lease_signature>.<transition_generation>` after a transition is issued. The server checks the HMAC, role, expiry, and current database row before selecting generation-specific session and remember-me cookies. Cookie aliases include the lease expiry, so pruning and recreating an ID cannot select old cookies. Expired namespaces require a fresh transition and sign-in. Expired transition rows are pruned after a one-day grace both on transition issuance and by the daily `auth:prune-expired-transition-state` scheduler task. A late older response cannot replace the newer generation. Headerless native clients continue using the legacy investor cookie names and need no selector or transition fields.
- The selector tracks the latest attempt. Ordinary API calls and logout continue loading the last successfully activated session during a pending or failed login; login, Google challenge, and transition-mode CSRF bootstrap use the attempt alias. Failed credentials therefore leave an existing active session usable.
- `POST /auth/login` — modern browser body includes `email`, `password`, optional `remember`, and all transition fields (`transition_id`, `transition_generation`, `transition_lease_expires`, `transition_lease_signature`) from `/auth/transition`. Headerless native clients may omit them. If email has a pending invite, returns `422` with `invite_setup_required: true` and `invite_token` (redirect user to `/invite/{token}`).
- `GET /auth/google/config` — reports whether optional Google sign-in is fully configured; client ID is returned only while enabled.
- `POST /auth/google/challenge` — guest body: all latest transition fields; authenticated linking requires the one-use `link_authorization` returned by password verification. Creates a one-use session/role-bound OIDC nonce. Guest login must first call `/auth/transition`, select that generation, and bootstrap CSRF on its session. Requires the stateful session CSRF token; disabled installations return `{enabled:false}`.
- `POST /auth/google/login` — body: Google GIS `credential` ID token, `challenge_id` and all transition fields, optional `remember`, and, for first-time identity linking, the existing account `password`. Verified mapped provider subject signs into its existing user; matching email alone never creates a user or grants a role. An older ticket is rejected if another tab has started a newer login/logout.
- `GET /auth/google/identity` — authenticated user's linked Google email, if any.
- `POST /auth/google/link/verify` — authenticated body: `password`. Verifies the current account password server-side and returns a random, five-minute, one-use authorization bound to the exact account, browser session and role context. The password is never retained by the UI after this response.
- `POST /auth/google/link` — authenticated account linking; body: `credential`, `challenge_id`, `link_authorization`. Consumes the authorization and its matching OIDC nonce once; verified Google email must equal the StoX account email. A stale, expired, replayed, cancelled or context-mismatched proof is rejected.
- `DELETE /auth/google/link/authorization` — authenticated cancellation; body: `link_authorization` and optional `challenge_id`. Revokes pending proof and its matching OIDC challenge.
- `DELETE /auth/google/link` — authenticated unlink; body: `password`. Requires password reauthentication; native password login remains available.
- `POST /auth/logout` (session) — modern browser body includes all latest transition fields from `/auth/transition`; it advances only the selected role context and rejects older in-flight auth completions. Headerless native clients may omit both fields and retain legacy logout behavior.
- Remember-me migration — the first successful versioned login/logout for an account retires its shared pre-upgrade remember token once. Existing active session IDs remain valid except the exact legacy session being migrated/logged out; other remembered devices must authenticate again. New remember cookies use per-device random selectors and hashed secrets, rotate atomically on use, expire at the configured remember-me lifetime, and are revoked with their session through session management. Headerless callers continue to use the same cookie names and login/logout API; Google remains disabled by default.
- `GET /auth/me` (session) — authenticated session returns `200` with `user.is_admin` (boolean) and `user.default_portfolio_id`. Headerless/native and legacy callers retain `200 {"user":null}` for a guest probe. A caller that sends a valid `X-Stox-Session-Selector` opts into the versioned transition contract: missing or role-mismatched session returns `401` with `user: null`. `X-Stox-Auth-Context` alone does not opt in.

## Active portfolio (multi-portfolio)

Portfolio-scoped endpoints (transactions, holdings, dashboard, alerts, settings personal keys, analytics, rebuild-history) operate on the **active portfolio** resolved by middleware:

- Header **`X-Profile-Id`**: portfolio id (integer). Also accepts legacy `X-Portfolio-Id`.
- Query `portfolio_id` (optional alternative)
- If omitted, the user's **default** portfolio is used (`portfolio_profiles.is_default`)

Active portfolio is **per browser tab** on the SPA (`sessionStorage` key `portfolio_active_id`); the server does not store active portfolio in either authentication session. Existing `X-Profile-Id` selection and server-side portfolio ownership checks remain in force.

### Portfolios (user-scoped)

- `GET /portfolios` (auth) — list user's portfolios (`id`, `name`, `is_default`)
- `POST /portfolios` (auth) — body: `name`
- `GET /portfolios/{portfolio}` (auth)
- `PUT /portfolios/{portfolio}` (auth) — rename
- `DELETE /portfolios/{portfolio}` (auth) — soft-deletes portfolio (`deleted_at`); purges related transactions, holdings, snapshots, alerts, and profile settings. Not allowed for the **default** portfolio, if it is the user's only portfolio, or if `X-Profile-Id` matches the portfolio being deleted (active in the requesting tab). No restore API — deleted data is not recoverable via the app. Creating a portfolio with the same name as a deleted one inserts a **new** row (new id); it does not link to the soft-deleted profile or its data. **SPA stale tab:** other tabs with a deleted portfolio id recover automatically (cross-tab `BroadcastChannel`, API 404 retry, tab focus refresh).
- `POST /portfolios/{portfolio}/set-default` (auth)

Account routes (`/profile`, auth sessions, admin users/invites) ignore portfolio header.

- `GET /auth/sessions` (session) — active devices
- `POST /auth/sessions/logout-others` (session)
- `DELETE /auth/sessions/{sessionId}` (session)

**Registration is invite-only** — no public `POST /auth/register`.

### Invites (guest)

- `GET /invites/{token}` — validate invite; `410` if expired (row deleted); `409` if already accepted
- `POST /invites/accept` — body: `token`, `password`, `password_confirmation`, optional `name`, `remember`; creates user, marks invite accepted, establishes session
- `GET /reset-password/{token}` — validate admin-issued password reset link; `410` if expired (row deleted); `409` if already used
- `POST /reset-password/accept` — body: `token`, `password`, `password_confirmation`, optional `remember`; updates password, marks link used, establishes session

Responses return `user` only (no `token` field).

## Stocks

- `GET /stocks` (auth) — optional `?q=` filter
- `GET /stocks/search?q=inf&exchange=NSE&limit=20` (auth, throttled) — local master autocomplete, min 2 chars
- `POST /stocks/validate` (auth, throttled) — body: `{ "symbol", "exchange?", "name?", "check_only"? }`; persist when not `check_only` (transaction flow)
- `GET /stocks/{stock}` (auth)
- `POST /stocks` (auth, **admin**) — creates via validation pipeline
- `PUT /stocks/{stock}` (auth, **admin**)

Stock master sync (CLI): `php artisan stocks:sync` (weekly scheduled)

Universe OHLCV sync (CLI): `php artisan portfolio:sync-universe-prices` — `--mode=backfill|daily`, `--scope=all_equities|nifty500` (`all_nse` deprecated alias), `--all` for full-universe backfill.

Forward data operations (admin): `GET /forward-data/health` reports DATA-003 freshness, coverage, backlog and owner status; `GET /forward-data/work` provides paginated obligations with `dataset`/`state` filters; `POST /forward-data/dispatch`, `/retry`, `/pause`, and `/resume` provide bounded controls without starting training, promotion, lifecycle, or drift work.

## Transactions

- `GET /transactions` (auth) — paginated ledger; sell rows may include persisted `exit_reason` (`strategy_exit` | `stop_loss` | `trailing_stop` | `horizon_expiry`) copied from the recommendation primary attribution on fill; rows may include `owner_key` (`unmanaged` | `strategy:{id}`) when attribution is stored (V4-SPEC-005)
- `POST /transactions` (auth) — provide `stock_id` **or** `symbol` (optional `name`, `exchange`); unknown symbols create a stock master row automatically on buy. Sells accept optional `owner_key` (`unmanaged` | `strategy:{id}`) and/or `strategy_id`. When more than one owner holds the stock and the request does not identify the owner (no `owner_key` / `strategy_id` / `recommendation_id`, and it is not a single open lot), the API returns 422 — it does not guess. Quantity is checked against the selected owner's holding, not the portfolio total.
- `GET /transactions/{transaction}` (auth) — includes `exit_reason` when set
- `PUT /transactions/{transaction}` (auth) — same sell attribution rules as POST (`owner_key` / `strategy_id`)
- `DELETE /transactions/{transaction}` (auth)

## Exploratory Analytics

- `POST /analytics/explore` (auth, throttled) — analyze any symbol with cached history

```json
{
    "symbol": "INFY",
    "exchange": "NSE",
    "benchmark_symbol": "NIFTY50",
    "periods": [1, 3]
}
```

Returns growth %, relative strength vs benchmark, chart series, cache/fetch metadata.

## Holdings + Dashboard + Analytics

- `GET /holdings` (auth) — each item includes `stoploss_summary`:
    - `first_buy_date`, `highest_close_since_buy`, `highest_close_since_buy_date`
    - `trailing_stop_price` — from **portfolio trailing %** × peak raw close (owner-scoped episode)
    - `stop_loss_price` — from **portfolio stop-loss %** × weighted-average actual fill cost (current ownership episode)
    - `weighted_average_fill_cost`, `stoploss_percent`, `portfolio_trailing_percent`
    - `latest_close`, `price_row_count`, `has_price_history`, `latest_price_date`, `previous_price_date`, `daily_change_percent`
    - Portfolio trailing is **not** unrealized-%, **not** `default_stoploss_percent`, and **not** strategy `trailing_stop` JSON
    - OD-12 fields (strategy-owned lots): `target_amount`, `filled_amount` (actual invested cost), `remaining_target_amount` = max(0, target − filled)
    - Ownership: `owner_key`, `strategy_id`, `is_unmanaged`
- `POST /holdings/{id}/adopt` (auth) — body `{ "strategy_id": int }`. Explicit unmanaged → one strategy (§10.4 / V4-SPEC-001).
    - When the destination does **not** already own the stock: initializes `target_amount` / `filled_amount` from invested cost so remaining BUY/INCREASE is 0
    - When the destination **already** owns the stock: merges into **one** Strategy position (combined quantity and total cost; final average cost to 2 decimal places, half-up). Destination `target_amount` is unchanged (OD-12)
    - Preserves destination ownership episode / entry history (OD-15) via HOLD_POSITION attribution (does **not** start OD-11 BUY cooldown)
    - Idempotent when the holding is already owned by that strategy
    - **422** for invalid strategy, already strategy-owned holding adopted into a *different* strategy, or zero quantity — not for same-stock merge
- `POST /corporate-actions/preview` (auth) — body `{ action_type: split|bonus, ratio_from, ratio_to, ex_date, notes?, split_scope? }`. Preview ledger/OHLCV restatement. **422** if `action_type` is a rights issue (V4-SPEC-002: not a CA type; record exercised shares as a normal purchase).
- `POST /corporate-actions` (auth) — apply. Split restates in-place qty/price; bonus inserts ₹0 `SOURCE_BONUS` rows (no cash). V4-SPEC-003: Strategy position qty/cost/average/stop/trailing restated; OD-12 `target_amount` (rupees) preserved. Same stock+type+ex-date already applied is idempotent (no second mutation). **422** for rights (`action_type` rights / rights_issue), invalid ratio/type/date, or blocking preview errors. Holdings, cash, OHLCV, and the CA table are unchanged on a rights rejection.
- `GET /corporate-actions` (auth) — applied history; optional `stock_id`
- `GET /stocks/{stock}/prices` (auth) — OHLCV rows for held stocks with `range=all|since_buy`
    - `range=all` (default): all available cached history for the instrument (OD-17)
    - `range=since_buy`: current position episode history (legacy since-buy view)
- `GET /stocks/{stock}/market-prices` (auth) — all cached OHLCV rows from `portfolio_stock_prices` (no holding required; used by Watchlist)
- `GET /dashboard` (auth) — `portfolio_growth` uses transaction-aware rebuilt snapshots (up to 365 trading days); `alerts` = active alerts for the portfolio (policy-generated and any legacy rows)

## Watchlist (active portfolio)

- `GET /watchlist` (auth) — list items with `stock`, optional `note`, `latest_close`, `price_count`, `has_price_history`
- `POST /watchlist` (auth) — body `{ "stock_id": int, "note"?: string }` (max 100 items per profile)
- `PUT /watchlist/{id}` (auth) — update `note`
- `DELETE /watchlist/{id}` (auth) — remove item

## Knowledge Board (active portfolio)

Stock-market notes, tags, and relationships — scoped per active portfolio (`profile_id`).

### Notes

- `GET /knowledge-board/notes` (auth) — query: `q` (title/content/tag name), `archived` (bool, default false), `tag_ids[]`, `tag_match` (`any`|`all`|`exclude`), `sort` (`updated_at`|`created_at`|`title`|`pinned_first`)
- `POST /knowledge-board/notes` (auth) — body: `title` (required), `content_json`, `content_html`, optional `tag_ids`, `is_pinned`, `is_favorite`, `is_archived`
- `GET /knowledge-board/notes/{id}` (auth)
- `PUT /knowledge-board/notes/{id}` (auth) — partial update of note fields and `tag_ids`
- `DELETE /knowledge-board/notes/{id}` (auth)
- `POST /knowledge-board/notes/{id}/duplicate` (auth)
- `POST /knowledge-board/notes/bulk` (auth) — body: `action` (`archive`|`delete`), `note_ids` (array of ints)

Manual card order is **client-only** (`localStorage`); not stored via API.

### Tags

- `GET /knowledge-board/tags` (auth)
- `POST /knowledge-board/tags` (auth) — body: `name`, optional `color`
- `PUT /knowledge-board/tags/{id}` (auth) — rename / recolor
- `DELETE /knowledge-board/tags/{id}` (auth)
- `POST /knowledge-board/tags/merge` (auth) — body: `source_id`, `target_id` (moves note links, deletes source)

## Dashboard + Analytics (continued)

- `POST /portfolio/rebuild-history` (auth) — manual snapshot rebuild; body `{ "from_date": "YYYY-MM-DD", "to_date": "YYYY-MM-DD" }` (both optional)
- `GET /analytics/portfolio` (auth)
- `GET /analytics/stocks/{stock}` (auth)

## Alerts

- `GET /alerts` (auth) — active alerts for the active portfolio (`profile_id`, `expired_at` is null).
- `POST /alerts/expire-all` (auth) — expire all active alerts for the active portfolio (`expiration_reason`: `manual_all`).
- `POST /alerts/{id}/acknowledge` (auth) — expire one alert owned by the active portfolio (`acknowledged`).

Automatic expiration (`AlertExpirationService`):

| Reason           | Trigger                                                                           |
| ---------------- | --------------------------------------------------------------------------------- |
| `manual_all`     | Dashboard **Clear all**                                                           |
| `acknowledged`   | Per-row **Acknowledge**                                                           |
| `max_age_100h`   | Hourly `portfolio:expire-alerts`                                                  |
| `data_refresh`   | Successful daily sync when latest portfolio price date advances (new trading day) |
| `holding_closed` | Profile fully sells — no open holding left for that profile/stock                 |

Policy-generated alerts (`alert_type=policy`) include `condition_display`, `action_suggested`, `context_json`, and `instance_key` (`user_id-profile_id-stock_id-policy_id`) for deduplication.

## Alert policies (active portfolio)

- `GET /alert-policies/meta` (auth) — column list, operators, compare types, action types
- `GET /alert-policies` (auth) — list policies for active portfolio
- `POST /alert-policies` (auth) — create (`name` unique per portfolio)
- `GET /alert-policies/{id}` (auth)
- `PUT /alert-policies/{id}` (auth)
- `DELETE /alert-policies/{id}` (auth)
- `POST /alert-policies/evaluate` (auth) — run enabled policies against holdings (also after daily sync)

## Settings

- `GET /settings` (auth) — admins receive merged global + active portfolio settings; non-admins receive active portfolio settings plus read-only `cron_timezone`. Portfolio risk keys include independent `default_stoploss_percent` (Portfolio Stop-Loss %) and `portfolio_trailing_percent` (Portfolio Trailing Stop %, default/seed **15%** — OD-22). Trailing is not derived from stop-loss % or strategy JSON.
- `PUT /settings` (auth) — personal keys (stop-loss %, trailing %, Telegram, notification times, cash reserve, etc.) for the active portfolio; global keys (cron, fees, NSE retry, Alpha Vantage key, log level, sync log retention) **admin only** (403 if non-admin sends global fields)
- `POST /settings/test-telegram` (auth) — body: `telegram_bot_token`, `telegram_chat_id`; sends **active portfolio's** alerts digest or `No active alerts at this time`; does not require `notifications_enabled`

## Users (admin only)

- `GET /users` (auth, admin) — list accounts (`id`, `name`, `email`, `is_admin`, `created_at`)
- `PUT /users/{user}/admin` (auth, admin) — body: `is_admin` (boolean); cannot change own role
- `GET /invites` (auth, admin) — list invites with status, expiry, `invite_url`, `invite_message`
- `POST /invites` (auth, admin) — body: `email`; creates 72h invite
- `POST /invites/{invite}/regenerate` (auth, admin) — new token and 72h expiry
- `DELETE /invites/{invite}` (auth, admin) — revoke pending invite
- `GET /password-reset-links` (auth, admin) — list reset links with status, expiry, `reset_url`, `reset_message`
- `POST /password-reset-links` (auth, admin) — body: `user_id`; creates 72h link for existing user (one pending per user)
- `POST /password-reset-links/{id}/regenerate` (auth, admin) — new token and 72h expiry
- `DELETE /password-reset-links/{id}` (auth, admin) — revoke pending reset link

## Recommendations (Trading OS v1)

- `GET /v1/recommendations` / `GET /v1/recommendations/{id}` (auth) — EXIT rows may include:
    - `primary_exit_reason` — canonical §13.2 value: `strategy_exit` | `stop_loss` | `trailing_stop` | `horizon_expiry`
    - `exit_attribution` — persisted attribution object (also under `evidence` / `execution_plan`)
    - When multiple mechanisms are true, only the highest-precedence reason is the primary attribution
- OPEN/INCREASE rows may include OD-12 staggered-entry fields:
    - `position_target_amount` — persisted conviction target (not reduced by partial funding)
    - `this_cycle_amount` — first-entry % of target or remaining after filled
    - `position_filled_amount`, `remaining_target_amount`, `is_first_entry`
    - Allocator / lending still use this-cycle amounts; WS4 `actual_execution_amount` remains authoritative for what can execute
- Executed sells may expose `execution.exit_reason` from `portfolio_transactions.exit_reason` (persisted copy; not recalculated)
- BUY cooldown (OD-11): 1 calendar day per `(stock, strategy)` from recommendation `generated_at`; does not affect REDUCE/EXIT

## Frontend Logs

- `POST /logs/frontend` (auth) — accept important SPA warn/error logs (written to `storage/logs/frontend-*.log`)

Request body:

```json
{
    "level": "error",
    "message": "Failed to fetch holdings",
    "url": "/dashboard",
    "userAgent": "Mozilla/5.0 ...",
    "timestamp": "2026-05-28T12:00:00.000Z",
    "requestId": "uuid-from-x-request-id",
    "extra": { "category": "API", "api": "/api/holdings" }
}
```

- Returns `202` on success; `422` if validation fails or payload too large (body >8KB, `extra` JSON >4KB)
- Send header `X-Request-ID` on all API calls (frontend generates UUID per request)

## Sync

- `POST /sync/daily` (auth, **admin**) — body/query `force` (boolean)
- `POST /sync/backfill/{stock}` (auth, **admin**) — force fetch from user's buy date
- `GET /universe-price-sync/status` (auth, **admin**) — query `scope` (`all_equities`|`all_nse` deprecated|`nifty500`); progress, coverage, cursor, `rate_limits.likely_rate_limited`, `rate_limits.recent_issues`
- `POST /universe-price-sync/outcomes/{stock}/reprobe` (auth, **admin**, throttle 12/min) — clear a temporary no-data cooldown, audit the manual reprobe, and check it on the next daily bulk run
- `POST /universe-price-sync/run` (auth, **admin**, throttle 12/min) — body: `mode` (`daily`|`backfill`), `scope`, `batch` (1–200), `reset_cursor`, `process_all` (avoid on cPanel — may timeout)
- `POST /universe-price-sync/stock-master` (auth, **admin**, throttle 12/min) — NSE equity master CSV import
- `GET /sync-logs`, `GET /sync-logs/runs`, `GET /sync-logs/export` (auth, **admin**)
- Settings `notification_schedules` — per active portfolio; global `cron_time` is admin-only
- `portfolio:send-notifications` — per-profile Telegram digests at scheduled times

## Response Rules

- JSON responses only
- Proper HTTP status codes
- Validation errors return 422 with field messages

## Tested Smoke Flow

- Admin invite -> Accept invite -> Login -> Create Transaction -> Holdings
- Dashboard + Portfolio Analytics + Stock Analytics + Alerts

Run via:

`PowerShell -ExecutionPolicy Bypass -File tests/Feature/api_smoke.ps1`


## Documentation assistant (V9-AI-001)

Both endpoints use the authenticated Laravel session and CSRF boundary; neither exposes the private AI runtime.

- `POST /api/ai/assistant/stream` accepts `question` (required string, max 4000), optional `conversation` (up to six `{question, answer}` entries), and optional `page_context` with `route`, `topic`, `section` and up to 20 visible `{label, value}` pairs. Unknown page-context keys are rejected. User identity is resolved by Laravel, never from the input.
- The response is `text/event-stream`: `message.start`, `message.delta` (`text`), and `message.completed` or `error`. Terminal events carry safe request/grounding/status/source metadata. Errors normalize to `grounding_insufficient`, `read_only_scope`, `assistant_unavailable`, or transport-level `runtime_unavailable`. Source entries contain only ID, title, section, snippet and local documentation URL.
- `POST /api/ai/assistant/feedback` accepts `request_id` (UUID), `helpful` (boolean), and optional `comment` (max 500). It returns `{ "success": true }`. A request must identify the current user's `documentation_chat` inference record; otherwise Laravel returns 404. Feedback is upserted per user/answer and retains its link to private inference evidence.

The assistant has no mutation or independent account-read tools. Conversation memory is browser-session-only. Maintained journey help remains available during AI failures. See `docs/architecture/ai-runtime-private-contract.md` for the internal contract and deterministic evidence validation.

## Manual fundamentals fetch

`POST /api/v1/stocks/{stock}/fundamentals/manual-fetch` requests a bounded Yahoo-first update for one stock. The approved matching exchange feed is consulted only if Yahoo has no usable facts.

## Identity conflict quarantine (Admin)

Migration-recovered identity-conflict receipts with malformed exchange/session fields remain visible as unscoped `legacy_incomplete_scopes` markers; the system does not infer a stock from them.

All routes require Sanctum authentication and Admin authorization. `GET /api/admin/identity-conflict-quarantines` returns persistent conflict evidence, exact legacy receipt samples, append-only evidence reviews and resolution events, and unresolved `legacy_incomplete_scopes` markers. Truncated or unattributed legacy scopes remain visible and do not invent stock identities or expand to an exchange-wide stock block. For a receipt-only quarantine, `POST /api/admin/identity-conflict-quarantines/{quarantine}/legacy-evidence` accepts the original session CSV and one to five official-exchange HTTPS PDF references with uploaded bytes and expected digests, plus the authenticated Admin's explicit official-document review attestation. The source file is limited to 1,536 KiB, each PDF to 512 KiB, and combined raw source/PDF bytes to 1,500,000 bytes. This leaves multipart overhead under the verified 8 MiB PHP request limit; each upload is below the verified 2 MiB per-file limit, and each base64-expanded document remains well below the 16 MiB SQL packet limit. The server verifies exact file hash against the retained receipt and quarantine, runs the exchange parser, verifies the requested record number and raw-record digest, and binds the unique parsed row to the exact stock, exchange, and session. The byte-exact CSV and PDF documents are retained once by content digest; the Admin's review note, identity, document hashes, and evidence-package digest are appended separately. Corporate-action resolution reparses the retained original bytes and rejects source or document drift, stock-master drift, inactive or mismatched factors, and incomplete F042 snapshots. Evidence attachment does not resolve or unblock the quarantine; incomplete-scope markers remain unresolved. Resolution remains a separate authenticated Admin action after independently evidenced human DQ acceptance and completed F042 repair proof. The same authenticated Admin may perform the separately audited actions under the existing single-Admin policy; identity evidence, issue acceptance, repair proof, and resolution remain separate gates and audit records. There is no automatic release.

Browser clients must send `X-Stox-Auth-Context: admin` for these endpoints. Session selection occurs before cookie/session middleware; authenticated browser sessions are checked against the selected role, and requests carrying `X-Stox-Auth-User` are rejected when the selected session now belongs to a different account. Cookie-authenticated POSTs remain subject to the normal stateful Sanctum CSRF check and use the selected Admin session's CSRF token (`X-CSRF-TOKEN` for the SPA's in-memory token, or `X-XSRF-TOKEN` for the compatibility cookie). Explicit personal API tokens remain nonbrowser credentials and do not use browser-context or CSRF headers; they retain the existing route authorization semantics.
