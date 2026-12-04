# #482 hosted Python coverage proposal

Disposition: local review slice only. This proposal is not activated, published,
or evidence of a hosted Actions run. The original 16-path inert package and its
manifest remain unchanged and reproducible over master
`8be4839a9bda5e9c56ee12fa240c7c7a512e4f8c`.

## Architecture

Run the seven frozen package test modules and the runner's own adversarial test
module as a mandatory step in the existing `PHPUnit (PHP 8.4)` backend job. The existing classifier already marks every
`scripts/**` change as backend-applicable, and the backend result already feeds
both master package release validation and PR readiness validation. This keeps
the test result inside the existing exact-candidate gate without adding a new
check context or changing branch protection.

The backend job already checks out `github.sha`. PHP setup and the canonical
backend verifier run first. Their existing pre-upload status binder records the
PHP/backend result before the #482 runner starts, so a Python-only failure
cannot contaminate that PHPUnit status. The runner step uses `if: always()` and
still runs after earlier backend failures, preserving an independent Python
result; its failure still fails the backend job and blocks downstream gates.
The job remains pending on the runner outcome, so readiness cannot use a stale
pre-run status. The runner receives that SHA and independently compares it
with `git rev-parse HEAD` before loading tests.
It loads only the seven frozen package modules by a fixed list, requires every
module to exist and contain tests, and fails for any test failure or skip. The
step has no conditional skip of its own. Existing job conditions limit PR
execution to non-draft candidates and master execution to master pushes or
explicit master dispatches. A draft PR can defer the backend job under the
existing rule; the existing readiness gate still rejects draft readiness.

The seven frozen package modules are:

1. `test_ci482_inert_publication`
2. `test_ci_batch_policy`
3. `test_ci482_s4_workflow_contract`
4. `test_ci482_s7_s5_preflight`
5. `test_ci482_artifact_reconcile`
6. `test_ci482_receipt_acceptance`
7. `test_ci_batch_metrics`

The proposal-only eighth module is `test_ci482_hosted_python_coverage`. It
exercises malformed, missing, and mismatched candidate identity, missing or
empty modules, failures, skips, and invalid invocation against the runner.

## Separate review slice

These are the complete proposal paths. None is added to the inert package's
overlay list.

- `.github/workflows/ci.yml` — invokes the runner in the existing backend job.
- `scripts/ci482_hosted_python_coverage.py` — exact SHA binding and fixed suite.
- `scripts/test_ci482_hosted_python_coverage.py` — adversarial runner contracts.
- `scripts/test_ci_workflow_graph.py` — workflow wiring and gate contract.
- `docs/current/ci-release-train/S3-S8-HOSTED-PYTHON-COVERAGE-PROPOSAL.md` — this
  proposal and its limits.

## Local evidence and limits

The runner passed all 88 original package tests against the current checkout.
The original inert verifier also passed all 88 tests over a clean archive of
the pinned master plus exactly its original 16 overlay paths. Offline workflow
and release-gate contracts passed. The proposal runner's own adversarial tests
are additional to those 88 package tests and are now part of its hosted suite.
The frozen inert package's no-coverage assertion is historical: it inspects the
pinned base workflow and confirms that the original package tests were not
scheduled there. The separate proposal adds their runner to the existing
backend job; it does not revise the original 16-path package manifest.

No hosted Actions run was possible or attempted: this worktree is intentionally
inert, and activation, commit, push, PR creation, and workflow dispatch were
explicitly out of scope. The proposal does not establish hosted acceptance.
Review and normal owner-controlled publication are prerequisites before a
hosted run can validate the integration. Any required-check or branch-protection
adoption remains outside this proposal; existing release protections are left
unchanged.

**ACTION REQUIRED FROM YOU**

None for local review. A separate decision to publish/activate this review
slice is required before hosted evidence can exist; no such action was taken.
