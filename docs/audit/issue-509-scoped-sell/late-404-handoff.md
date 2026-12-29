# #509 / PR #512 — late unrelated 404 recovery correction

Local-only continuation of `c7157d93`, on the existing
`codex/sell-readonly-scoped-20261229` branch. No fetch, push, GitHub, Lido,
production, deployment or database access. All pre-existing untracked handoffs
remain excluded and unchanged. This record supersedes the browser-count and
pending local-fix status in `ci-regression-handoff.md`.

## Cause and correction

The supplied independent review reproduced a late earlier GET 404 replacing
Sell with session recovery, which discards unsubmitted form edits. The interceptor
used status alone, without checking the resource or requested portfolio.

Earlier responses now require both the existing exact `Portfolio not found.`
contract and a dispatched `X-Profile-Id` matching the active portfolio to trigger
portfolio recovery during Sell. Ordinary missing resources, missing profile
headers and missing previous portfolios cannot replace the current draft or
start the automatic portfolio GET/retry pipeline while Sell is open. Current
identity 401/419 responses remain session-wide recovery signals, including when
the request originated in a previous portfolio. Explicit Sell submission
401/419/404 recovery remains conservative and unchanged. Existing stale-account
response rejection, revocation, pending payload/key, and diagnostic deferral
contracts remain in force. No backend or frozen specification changed.

## Coverage and exact local evidence

- New real Axios matrix: ordinary 404 in current/previous portfolio, missing old
  portfolio, missing profile header, genuinely missing active portfolio, and
  session-wide 401/419 across a portfolio switch. Asserts recovery reason/count,
  unauthorized/CSRF effects, no GET/retry/report dispatch during Sell, and one
  deferred diagnostic after Finish.
- Temporarily substituted only `c7157d93`'s API source against that matrix:
  **4 failed / 3 passed / 18 filtered tests**, exit 1. All four erroneous 404
  recovery events reproduced. Fixed source restored in `finally` before further
  checks. Log: `/tmp/issue509-late404-before.log`.
- Comprehensive relevant offline run: **20 files / 139 tests passed**, exit 0,
  no unhandled errors. Log: `/tmp/issue509-late404-offline.log`.
- Initial focused run: **58 passed / 1 failed**, exit 1. The unchanged Holdings
  stability case observed zero insight POSTs after clicking; isolated rerun
  passed and it also passed in the final 139-test run. No assertion or timeout
  was changed to obtain that pass. Logs: `/tmp/issue509-late404-focused.log` and
  `/tmp/issue509-late404-stability.log`. Its initial intermittent failure remains
  disclosed; this is not a claim that every attempted run was green.
- TypeScript passed, exit 0: `/tmp/issue509-late404-typecheck.log`.
- Auth redirect/session-context Node contracts: **2 files passed**, exit 0:
  `/tmp/issue509-late404-node.log`.
- Browser collection: **41 cases / four files**, exit 0:
  `/tmp/issue509-late404-collection.log`.
- Browser execution could not start the configured server, exit 1. Direct Vite
  invocation confirms `listen EPERM 127.0.0.1:4177`. Logs:
  `/tmp/issue509-late404-browser.log`, `/tmp/issue509-late404-bind.log`.
  No browser pass is claimed for this revision.
- `git diff --check` passed. Full CI parity was not run: it installs dependencies
  and browser system packages, and browser server binding is prohibited here.
  Relevant offline tests do not replace canonical browser/hosted gates.

The supplied host log for the previous revision had **35 passes / 2 failures**.
Both failures waited for the obsolete Preparing sale region on a pending GET.
The corrected mobile/desktop tests assert the immediate prefilled draft before
releasing the GET, edit quantity/price/notes/venue confirmation, wait for the actual
response, and require those edits plus enabled Save to survive ordinary 500/404
failures. A genuine active-portfolio 404 must instead show explicit recovery.
All six cases retain zero financial POSTs, zero new requests on late completion,
no diagnostics before Finish, then exactly one correlated failure report after
Finish. Existing diagnostic receipt/order and unexpected-501 checks remain.

## Reproducible verification commands

From `app`, offline tests used:

```bash
./node_modules/.bin/vitest run \
  tests/js/tos/local-sell-*.test.* tests/js/tos/auth-*.test.jsx \
  tests/js/tos/portfolio-deletion-recovery.test.jsx \
  tests/js/tos/portfolio-session-restore.test.jsx \
  tests/js/tos/portfolio-reconciliation.test.jsx \
  tests/js/tos/transaction-*.test.* tests/js/tos/holdings-*.test.jsx \
  tests/js/tos/browserErrorReporter.test.jsx
npm run typecheck
node --test tests/js/auth-redirect.test.mjs tests/js/auth-session-context.test.mjs
```

On a host that permits local server binding, run the same four browser files
against this revision (no production URL); require all **41** cases:

```bash
env -u STOX_E2E_BASE_URL -u STOX_PRODUCTION_BASE_URL CI=1 \
  ./node_modules/.bin/playwright test \
  tests/e2e/ai08-embedded-prompt-recovery.spec.js \
  tests/e2e/embedded-ai.spec.js \
  tests/e2e/holdings-portfolio-ownership.spec.js \
  tests/e2e/local-sell-navigation.spec.js \
  --config tests/e2e/playwright.config.js --project=chromium \
  --workers=1 --retries=0 --trace=on --reporter=list \
  --output=/tmp/issue509-late404-host-results
```

## ACTION REQUIRED FROM YOU

No approval is needed for the completed local fix. For browser acceptance, run
(or arrange a host run of) the 41 cases above: this sandbox cannot bind the test
server. Full frontend parity and canonical release gates remain outstanding.
Publication stays on HOLD; #509 / PR #512 are not closed or production-verified.
