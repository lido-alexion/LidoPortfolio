# #482 S1/S2 independent PHPUnit inventory candidate

Date: 2026-12-04
Starting head: `d0c301e3bc9de8b6c507ec09f2964de08916223e`
Status: uncommitted local candidate; hosted acceptance not run

## Change

The PR backend job now runs a second PHPUnit `--list-tests-xml` discovery after
the existing runner receipt is finalized and before uploads. The new collector
parses the XML independently; it does not consume the runner's XML or functional
inventory JSON. It reads the private attempt HMAC key, creates a sanitized
source/count/HMAC sidecar, and requires exact per-source HMAC-set equality with
the runner receipt. The sidecar binds the receipt's original byte digest, run ID,
attempt, PR number, PR head SHA, and tested merge SHA. Raw case IDs and discovery
XML remain in the runner temporary directory; subprocess output is captured and
never emitted. The HMAC key is not copied or uploaded.

The sidecar is uploaded as a second 14-day artifact named with the same run and
attempt. Missing, malformed, mismatched, or stale evidence fails the required
backend job. Existing result reconciliation, optional-skip allowlist, and
required checks remain in place.

## Independent discovery environment hardening

The second invocation now creates its own mode-0700 temporary directory below
the private attempt directory and points `LIDO_ENV_PATH` at a mode-0600 testing
fixture. It explicitly selects `APP_ENV=testing`, a synthetic app key, SQLite
`:memory:`, an empty database URL, and array/sync mail, cache, queue, session,
and broadcast drivers. It supplies blank provider/API credential settings and
starts PHP with a minimal environment allowlist, so inherited CI, host, and
provider secrets are not passed into discovery. A private inert `DBConfig.php`
is selected first to prevent the app's ancestor search from loading a host
database config. The fixture, inert config, discovery XML, and subprocess
output are removed or kept private; only the HMAC sidecar is written for
upload. The collector also rejects an attempt directory whose permissions
would expose the attempt key.

The sidecar labels its context `isolated-sqlite-memory`. Canonical hosted
backend verification runs against the workflow's MySQL 8.4 service with
`DB_CONNECTION=mysql`; independent discovery deliberately does not inherit that
connection and uses in-memory SQLite. PHPUnit bootstrap code or data providers
could make inventory discovery environment-sensitive. Exact source and
per-source HMAC-set reconciliation therefore fails closed on any difference;
SQLite is not assumed equivalent to hosted MySQL. A passing exact-head hosted
backend job is required to show that both environments produced matching
inventories. A retry in the same attempt directory removes any prior sidecar
before discovery, so a failed retry cannot leave stale uploadable evidence.

Discovery is still only `php vendor/bin/phpunit --list-tests-xml`; test methods
are not executed. PHPUnit must load test classes and enumerate their data
providers to produce concrete cases, so provider code may run during discovery.
The isolated configuration, blank credentials, SQLite memory database, and
private inert DB config reduce access to inherited services, but do not prove
that arbitrary provider code has no external side effects. The subprocess has a
15-minute timeout, runs in its own process group, and is terminated/reaped on
timeout or cancellation. Failed discovery cannot publish the sidecar. Exact-head
hosted CI remains required to review provider behavior and validate the real
PHPUnit XML against the canonical MySQL run.

## Local verification

- `python3 scripts/test_ci482_independent_inventory.py` — 10 passed, including
  mocked independent collector invocation with hostile inherited environment,
  private SQLite fixture and inert DB config checks, exact equality, identity
  replay, altered/missing/extra/duplicate cases, unsafe source paths, failed
  discovery, timeout/cancellation cleanup, raw-field rejection, acceptance
  overstatement, sanitized diagnostics, and a real synthetic subprocess that
  parses XML, reconciles source/HMAC evidence, and rejects an extra provider case.
- `python3 scripts/test_ci_workflow_graph.py` — 15 passed, including PR-only
  collector/upload order, failure/cancellation handling, and exact attempt
  naming.
- `python3 app/scripts/tests/test_ci_phpunit_partitioning.py` — 51 passed.
- Python compilation — passed for the collector, its tests, the existing runner,
  and workflow graph contract.
- `git diff --check` — passed.

The follow-up remediation creates the runner attempt directory with mode `0700`
at creation, including the binder's setup-failure fallback. Its regression sets
umask `022` and checks both direct creation and binder-created evidence.

`app/vendor/bin/phpunit` is absent in this checkout, so an actual second
discovery invocation could not be exercised locally. Canonical backend
verification was not run because it requires the isolated MySQL/PHP CI service;
frontend/browser verification was not run because this change does not alter
frontend code and the local exact Playwright runtime is not established. Hosted
CI must prove the second invocation against the runner's real PHPUnit XML and
exercise the artifact uploads on the exact PR head.

## Independent review handoff

Review that PHPUnit's hosted `--list-tests-xml` output remains compatible with
the independent `testClass` / `testMethod id` parser; confirm its discovered IDs
match the runner's IDs and the attempt key is private in the hosted temp folder.
Then inspect both artifacts from the same exact PR run attempt and verify the
receipt digest, run/attempt/PR/head/tested-merge bindings, per-source HMAC-set
equality, 14-day retention, and absence of raw IDs, provider values, key
material, XML, and logs. Preserve `acceptance_status=not-established` and the
null provider conclusion in the runner receipt. The independent artifact proves
inventory equality only when its provenance and hosted job record are also
reviewed; local tests do not establish hosted acceptance.

**ACTION REQUIRED FROM YOU**

When the explicit publication hold is lifted, publish this exact candidate as
a PR. Then require exact-head hosted backend CI and inspect both same-attempt
artifacts, including MySQL-versus-SQLite inventory equality and provenance,
before accepting the S1/S2 evidence contract. Publication and hosted proof are
outside this local-only authorization scope.
