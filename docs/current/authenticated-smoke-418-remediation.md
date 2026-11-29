# #418 authenticated production smoke remediation

## Finding

PR #420 is active at `757426d689b363a4fb8e3211a7548c3d7e47b7a3`; public health passed and production smoke run `141311737026` failed with `other_write` during login. The browser login flow calls `beginAuthTransition()` before `/api/auth/login`. That call POSTs `/api/auth/transition` with exactly `{ transition_id: <64 lowercase hex characters> }`. The production smoke policy admitted `/api/auth/login` during its login phase but rejected this transition bootstrap, causing the harness to abort before the credential login request.

This is evidence of a smoke harness mismatch, not evidence that production login or authentication transition is defective. The actual transition protocol is required by the frozen authentication upgrade contract for generation and session lease handling. The fix allows that real same-origin request through to the server; it does not mock or fulfill it locally.

## Bounded change

The general request allowlist remains unchanged. A separate one-use gate admits only a POST to the exact same-origin `/api/auth/transition` URL with no query or fragment, while the smoke's login phase is active, with a JSON object containing only a valid 64-character lowercase hexadecimal `transition_id`. Repeated, late, malformed, cross-origin, extra-field, and unrelated requests remain blocked. No credential values are printed or recorded by this change.

## Local evidence

- `node --test tests/js/productionSmokePolicy.test.mjs tests/js/productionSmokeDiagnostics.test.mjs`: passed, 2 test files; positive and negative transition cases included.
- `node --check tests/e2e/productionSmokePolicy.js` and `node --check tests/e2e/authenticatedProductionSmoke.mjs`: passed.
- `git diff --check`: passed.
- The wider `authenticatedProductionSmoke.test.mjs` could not spawn its child process in this sandbox (`EPERM`); no child output or secrets were exposed. The authenticated production smoke was not run, consistent with the offline-only scope.

## Remaining verification

Run the canonical frontend verifier and hosted exact-head frontend CI, including the synthetic/browser journeys required by CI. The production smoke can be rerun only through the existing authenticated deployment workflow after the remediation is reviewed and merged; this local task made no production requests and did not push or deploy.

## Supervisor review and verification (29 November 2026)

Tightened the gate to require a string (rejecting coercible arrays), and arm it only immediately before native Login submission, not on initial navigation. Independent local Node tests (policy, diagnostics and smoke child-process contract): 27/27 passed; release contract: 31/31 passed; workflow graph: 11/11 passed; syntax and diff checks passed. Full frontend verifier is not appropriate on this production host in this fresh worktree: dependencies are absent, free disk is limited and its Playwright installer may install system packages. Mandatory hosted frontend/browser and candidate-readiness checks remain required; no production smoke was executed locally.
