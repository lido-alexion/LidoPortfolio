# Issue 509 — current local review handoff

For the latest local late-404 correction and verification, see
[the late-404 handoff](late-404-handoff.md).

For the preceding hosted frontend regression investigation and local fix, see
[the CI regression handoff](ci-regression-handoff.md).

Prepared 2026-12-29 on `codex/sell-readonly-scoped-20261229` for one local PR
candidate. Nothing was published. This record supersedes the historical revision
handoffs, including their pending trace decision, concurrent-edit warnings and
browser-rerun requests. Historical files remain preserved locally but are not
part of this PR; the former README is preserved as `revision-8-handoff.md`.
The unrelated issue-511 comment and raw SDK probe are also excluded.

## Scope and behavior

Sell uses the already loaded holding to prepare Add Transaction, including stock,
owner, quantity and finite positive latest-close price. The listing exchange is
only a suggestion: the investor must confirm the execution venue against their
contract note. Server settings remain authoritative for fees. Explicit Save and
Retry use the existing financial writer with the exact pending payload/key.
Cancel returns a labelled stale, non-actionable holdings snapshot. Finish resumes
ordinary reads. Unsaved drafts are memory-only; refresh restores only a previously
submitted, unconfirmed retry after explicit session verification.

Sell navigation and its GETs must cause no application database writes. Its public
HTML shell runs before session middleware, including the asset-failure response;
sealed failure diagnostics wait for explicit verification. Client admission waits
for outstanding writes/session transitions (earlier ordinary GETs may finish), pauses new reads and application
report dispatch, and preserves explicit emergency controls. Optional diagnostics
are bounded and fail open, preserving the frozen OPS-002 availability contract.

The owner permits ordinary technical traces that do not alter application data.
Jobs queued by independent requests before Sell are attributed to those requests,
not Sell. Client timeout/abort does not prove server completion. The older isolated
DB README's global-quiescence/design-decision blocker is superseded by this causal
requirement; application diagnostic writes caused by Sell GETs remain forbidden.
No broad GET-purity redesign, financial writer, migration, deployment, collector
configuration or V8 specification change is included.

## Legacy endpoint contract

`POST /api/auth/sell-resume` is outside `/api/v1` OpenAPI. Request body is `{}` or
`{shell_diagnostic: <sealed string, at most 12000 characters>}`. It requires the
browser session cookie, CSRF token, auth-context header and current session selector
when present; the rendered user identity is sent when known. Bearer authentication
is rejected. Existing revocation, transition, role and CSRF checks remain; the
pre-authentication limiter permits 30 requests/minute per IP.

Success returns `{user, portfolios, token}` with private/no-store caching and lists
only existing owned portfolios. This explicit action may renew session/security
state and persist validated diagnostics; it records no transaction. Failure statuses
include 400, 401, 403, 409, 419, 422 (invalid/expired diagnostic), 429 and normal 5xx.
There is no GET alias or automatic retry. Earlier revision-4 regeneration recorded
54 static topics and 255 v1 operations current; the v1 schema is unchanged. Current
static documentation and assistant-corpus checks pass.

## Evidence and provenance

Evidence below was read from supplied local files, not fetched from GitHub.

| Evidence | Result and scope |
|---|---|
| `issue509-rev9-independent-review.log` | No new reproducible runtime blocker; identified a missing diagnostic POST browser fixture and integration gaps. |
| `issue509-host-browser-rev10.log` | 24/24 Chromium cases passed, exit 0, after the explicit diagnostic fixture correction. Mobile/desktop mocks retain unexpected-501, report correlation/count/order, no-request and exact-retry assertions. |
| `issue509-host-vitest-rev10.log` | 112 files / 778 tests passed, exit 0. |
| Isolated DB evidence `sell-contracts.log` | 73 tests / 679 assertions passed, no skips, with full migrations on disposable MariaDB 10.11.19. |
| Isolated DB evidence real-cookie browser journey | Real local HTTP/CSRF/session flow; eight table snapshots unchanged across Sell/Cancel/return/refresh; zero application DML at refresh boundaries. Lost committed response then explicit resume/retry returned 201 then 200 with exactly one new transaction/receipt. |
| Current focused checks | 13 Vitest files / 95 tests; seven offline Node contract files; TypeScript; 54-topic static docs/assistant corpus; syntax of all 10 changed/new PHP files; unchanged concurrency assertions/deadlines comparison. All passed. |

Host/review logs are under `/home/nitty/stox-batch-20261229/`. Isolated evidence is
under `/tmp/issue509-verification-evidence-z9lwygdm/`. Current focused logs use
`/tmp/issue509-local-prep-{vitest,node,typecheck,docs}.log`. Raw logs, screenshots,
traces, runtime outputs and credentials are not committed.

Of 2165 non-artifact entries in `/tmp/stox-sell-rev10-source-final.sha256`, all
matched before the polling correction; the only subsequent mismatch is that test.
The manifest also contains 56 generated browser-artifact entries, deliberately
excluded from source comparison. All six other hashes in the isolated DB
`source-provenance.json` still match. Its browser fixture predates rev10; that
integration result is evidence for its recorded copied snapshot, not a final
whole-tree or exact-commit certification.

## Concurrency timeout and minimal correction

The original bearer-authenticated BUY concurrency test failed twice with zero
assertions after 20 seconds waiting for two `innodb_lock_waits` entries. Independent
`SHOW ENGINE INNODB STATUS` observation showed both workers actually waiting for
exclusive record locks on the same portfolio row while that table was empty.
Three temporary probes changing both 20 ms polls to 250 ms passed all 16 assertions
(in 3.950, 4.949 and 12.508 seconds). This supports a lock-observation polling problem;
it does not establish the precise MariaDB internal cache/scheduling cause.

The durable correction changes only the database lock-observation poll to 250 ms.
The filesystem readiness poll remains 20 ms. Both 20-second deadlines, worker
limits, SQL, two-simultaneous-wait gate and all assertions remain unchanged. A
source comparison verified that this is the only executable change to the test.
Assertions still require matching 200/201 responses, one transaction, receipt,
cash debit and enrichment job, and executed recommendation state.

The passing probes changed two polls; the final one-poll patch has syntax/static
verification only. It still requires a fresh isolated MariaDB run. Docker socket
access is denied in this sandbox; no existing database was used as a fallback.
This BUY test is infrastructure coverage, not simultaneous full-sale retry proof.

## Remaining verification and release limitations

- Freshly run the corrected concurrency test against disposable MariaDB and the
  canonical MySQL environment. Add/execute integrated simultaneous full-sale retry
  and competing-sale checks for owner-lot isolation and single cash/fee effects.
- The real-cookie journey used one desktop viewport, disabled asynchronous reporter
  export/collector export, no queue worker and a temporary build omitting remote
  fonts. Broader PHP tests blocked 192 outbound attempts; they did not verify those
  services. Enabled reporter worker characterization attributes earlier jobs
  separately. Missing-asset/termination races and enabled collector-to-application
  persistence behavior still need integrated acceptance.
- Full backend/frontend CI-parity, canonical hosted checks and exact-SHA production
  acceptance remain outstanding. Focused checks and supplied results do not replace
  these gates. The shared verifier installs dependencies/browsers and the backend
  runs `migrate:fresh`; it was not run against existing services in this sandbox.
- Local HEAD and cached `origin/master` were both
  `6dbc11f60ddf260d3ad5f80b5e1945b7eaa17342` (zero divergence). Fetch/reconciliation
  with current remote master was deliberately not attempted under the no-GitHub
  instruction. No push, PR creation, merge, deployment, production or Lido action
  is authorized by this local preparation. Issue 509 is not closed.

## ACTION REQUIRED FROM YOU

**None for local preparation.** Publication remains on hold as requested. Release
closure requires the outstanding isolated/integrated verification and canonical
checks above once work beyond this offline preparation is authorized.
