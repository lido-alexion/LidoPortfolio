# Fix #509: keep Sell preparation free of application database writes

Sell now prepares Add Transaction from the loaded holding without account-data
GETs or application diagnostic writes. Cancel returns a clearly stale local
snapshot; refresh serves a session-free shell and requires explicit verification.
Save/Retry retain the exact pending payload and idempotency key, and execution
venue confirmation is required before submission. Fees remain server-authoritative.

Admission, shared polling and diagnostics honor the Sell boundary. Earlier ordinary
GETs may finish independently; writes/session transitions retain admission guards.
The request subscription lives below Holdings table cells, preserving open AI
insights, prompt recovery, focus and position menus across request activity. Optional reports
remain bounded and fail open; reports deferred during Sell resume after Finish.
The legacy cookie/CSRF-protected `/api/auth/sell-resume` endpoint preserves session
revocation, identity, role and rate-limit checks. Ordinary non-application-data
technical traces are permitted. Independent jobs queued before Sell are attributed
to their original requests. This PR does not promise global database quiescence.

Includes strict diagnostic browser fixtures and a minimal concurrency-test polling
correction: 250 ms between lock-wait observations, retaining both-worker contention,
deadlines and every financial assertion. No financial writer or migration changed.

## Validation

Subsequent hosted frontend failures and the local correction are recorded in
[the CI regression handoff](ci-regression-handoff.md), including current evidence,
remaining host browser commands and sandbox limitations. The supplied results
below predate that regression follow-up.

- Supplied rev10 host runs: Chromium **24 passed**; Vitest **778 passed / 112 files**.
- Supplied disposable MariaDB: **73 tests / 679 assertions**, no skips; real-cookie
  Sell/Cancel/refresh/resume/lost-response retry with unchanged browsing snapshots,
  zero refresh-boundary application DML and exactly one transaction/receipt.
- Original MariaDB concurrency test timed out twice; three temporary 250 ms probes
  passed **16 assertions each**. An independent observer confirmed both real row-lock
  waits while the queried lock-wait snapshot remained empty.
- Current offline checks: **95 focused Vitest tests / 13 files**, seven Node contract
  files, typecheck, static docs/assistant corpus, PHP syntax and unchanged concurrency
  assertion/deadline comparison passed. Git whitespace check passed.

## Limitations before merge

The probes slowed both readiness and lock polling; this patch slows only lock
polling. The exact final test needs an isolated MariaDB rerun (Docker access denied
here), plus canonical MySQL and integrated simultaneous sale-retry/competing-sale
coverage. The supplied DB browser journey used a copied source snapshot, one desktop
viewport, disabled reporter/collector export and no worker. It is not full enabled-
telemetry/termination-race acceptance or exact-commit CI certification.

Full CI-parity, hosted checks, remote-master reconciliation and exact-SHA production
acceptance remain required. This preparation was offline: nothing was fetched,
published or deployed, and no existing database was touched. #509 remains open.
See [current audit](README.md) for source provenance, endpoint contract and gaps.

## ACTION REQUIRED FROM YOU

**None for this local preparation.** Publication remains on hold at your request.
