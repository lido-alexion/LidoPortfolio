# CI #441 / #482 native MySQL diagnostic

This is a non-gating, non-deploying pull request check for one fresh reproduction
of `ScreenerVersionAllocationConcurrencyTest` from the fixed reviewed PR496
source commit `b326f7373c9d62b1b61700c5f127016a6469e485`. The pull request merge
commit that supplies this workflow is the diagnostic candidate identity. GitHub
records it separately; it is never used as the tested source. This check does
not change canonical CI, release policy, or the production deploy workflow. A
fresh reproduction is not a reconstruction of the discarded exception from any
earlier run.

The preceding exact-source diagnostic against `8bd0e92db1c1b18f65387a59472fccd574e9f1ac` confirmed a fixture `ValidationException`. This successor is pinned to the corrected PR496 head to localize the remaining assertion failure. It preserves the same positive control, private capture, and sanitized source-frame evidence boundary.

The local #441 investigation and proposed owner handoff are recorded in
[the 2026-12-06 root-cause report](ci441-pr496-native-mysql-root-cause-20261206.md).
That report separates the deterministic malformed fixture from the JUnit
identity defect that concealed its exception. Neither is native concurrency
acceptance.

## Why this route can run before merge

The route uses `pull_request`, not `workflow_dispatch`. GitHub runs the
`pull_request` workflow definition from the pull request merge commit, so this
dedicated check can run while the proposed workflow is still under review.
`workflow_dispatch` requires the workflow file to exist on the default branch,
which would require a merge first. See GitHub's [workflow event reference](https://docs.github.com/en/actions/reference/workflows-and-actions/events-that-trigger-workflows)
and [workflow security guidance](https://docs.github.com/en/actions/reference/security/securely-using-pull_request_target).

The workflow contains no `workflow_dispatch`, `pull_request_target`, arbitrary
ref input, write permission, secret, release packaging, or deploy job. It grants
only `contents: read` and uploads only the sanitized diagnostic JSON artifact.
The check uses a fresh GitHub-hosted runner
with a disposable MySQL 8.4 service, a 20-minute job timeout, and a dedicated
diagnostic concurrency group. It is independent of the production deploy
concurrency group. The test source is checked out separately at the one fixed
SHA; the diagnostic PR itself contains only diagnostic workflow, helper,
contract, tests, and documentation changes.
Both external actions are pinned to full commit SHAs. The upload pin is the
verified `actions/upload-artifact` v4.6.2 release commit.

## Execution and evidence boundary

Preparation follows the backend CI sequence: Composer platform check and
install, `.env.example` copy, key generation, config clear, then
`migrate:fresh --seed --force`. Before setup writes to the database, a PDO
probe verifies that the fixed disposable schema is actually served by MySQL
8.4. After the synthetic control, the native reproduction runs only the fixed
test file with the fixed class filter. The helper checks the checked-out commit
and SHA-256 manifest of every tracked source file
before preparation, before PHPUnit, and after PHPUnit. Dirty tracked files or
unexpected untracked files fail the run.

The canonical backend path in `scripts/verify-ci.sh` runs
`scripts/run-ci-phpunit.sh`; on hosted CI that delegates the complete test
inventory to `scripts/run-ci-phpunit-partitioned.py`. The partitioned runner
uses the same 512 MiB limit and PHPUnit text event log, executes bounded batches,
and reconciles per-case terminal events against the discovered inventory. This
diagnostic intentionally invokes PHPUnit directly for one fixed class because
the canonical inventory/partition runner would expand the test scope. It keeps
the same configuration and memory limit, and adds a JUnit receipt plus a
separate bounded process capture. Raw output and event details remain private;
only the fixed-vocabulary receipt and sanitized artifact are publishable.

Before target discovery or the native test, the helper runs a generated,
temporary namespaced positive-control test through the same pinned PHPUnit
binary and configuration. The control throws a known `PDOException` with
SQLSTATE 40001 and uses the same structured failure extractor as the target.
The helper requires PHPUnit 12.5's event stream to reach `Test Runner
Execution Started` and record `Test Errored` for that control, and requires a
single matching JUnit error with the expected exception class and SQLSTATE.
The control must exit with PHPUnit's error code 2 and produce an error record,
not an assertion failure.
Any missing, malformed, truncated, timed out, or mismatched control evidence
fails closed and prevents the native test from running. The control source and
all raw output stay in the temporary directory/process buffers.

After the control passes, the existing bounded `--list-tests` preflight proves
selection of the pinned target class. The native invocation uses the same
configuration, fixed file, and class filter, with temporary JUnit and PHPUnit
12.5 `--log-events-text` receipts. Lifecycle events distinguish runner,
bootstrap, discovery, and execution stages; target identity is confirmed by
JUnit or an exact target suite/test event. Missing or ambiguous identity stays
unknown. Both control and native invocations use PHP's canonical 512 MiB CLI
memory limit and select only their respective fixed test.

Success comes from PHPUnit JUnit XML: at least one case must be reported, the
declared and parsed case counts must agree, each case must belong to the exact
target class, and there must be no skipped, failed, or errored case. Stdout
phrases never establish success.

The test subprocess receives only an allowlist of runtime and disposable DB
variables. Raw output stays in bounded process buffers and temporary event/JUnit
files and is never printed or uploaded. The runner writes a sanitized,
fixed-vocabulary JSON artifact even when the positive control fails; the
workflow uploads it with `if: always()`. A result also emits one fixed-vocabulary line:

```text
test=ScreenerVersionAllocationConcurrencyTest identity=<target|missing|ambiguous|unknown> stage=<allowlist|unknown> category=<allowlist|unknown> exception=<allowlisted class|unknown> sqlstate=<five chars|unknown> timeout=<true|false|unknown> truncated=<true|false|unknown> exit_code=<integer|unknown> location=<safe repo path:line|unknown> phpunit_event=<target_discovery|test_execution|unknown> target_discovery=<confirmed|missing|unknown> runner_stage=<runner|bootstrap|discovery|test_execution|unknown> failure_phase=<errored|failed|skipped|passed|unknown> child_process=<true|false|unknown>
```

The receipt also includes `failure_phase=<errored|failed|skipped|passed|unknown>`
and `child_process=<true|false|unknown>`. These markers come from an exact
target terminal PHPUnit event and an exact allowlisted Symfony Process
exception class, respectively. They remain `unknown` when evidence is absent or
ambiguous.

The `test` field identifies the requested fixed class. `identity` separately
reports whether JUnit or the existing exact target-event fallback confirmed the
target class, found no target cases, found ambiguous/malformed evidence, or
could not establish identity. An event-confirmed identity alone does not prove
that a JUnit failure node was accepted. A missing JUnit
file no longer erases a recognizable startup exception category. For a
confirmed target failure, class labels come only from the structured JUnit
`type` field on error/failure nodes belonging to the pinned target class. Bare
PHP `Error` and `Exception`, the allowlisted PHPUnit/Laravel classes, and
Symfony Process exception classes map to fixed labels; arbitrary class names
stay unknown. Laravel `ValidationException` has a distinct `validation_exception`
category and does not require a SQLSTATE. Target SQLSTATE and the first existing allowlisted repository
frame come from those same target JUnit nodes. Multiple target frames no longer
erase the first safe frame. Stdout and unrelated event text cannot supply a
target exception class or SQLSTATE. SQLSTATE is emitted only when exactly one
valid value exists across target failure nodes, and the child exit code is
retained. Incomplete, mixed-class, or malformed evidence falls back to unknown.
`target_discovery=confirmed` means PHPUnit selected the class during preflight;
`identity=target` can also come from an exact target event. Exception extraction
always requires matching JUnit case identity and consistent suite counts.
PHPUnit 12.5.28 writes dotted `testcase@classname` and backslash-qualified
`testcase@class`. The parser compares the exact dotted encoding and rejects a
conflicting `class` field when present; suffix matches and mixed separators
never establish identity. The control is namespaced to exercise this boundary.
The capture truncation flag distinguishes incomplete output from a missing or
ambiguous JUnit receipt. JUnit error fields, event records, and process output
stay private and bounded. A stack location is emitted only when a target
failure node contains a frame pointing to an existing repository source file;
the first such safe frame is retained even when later frames also exist. No raw
exception, SQL, test data,
credential, hostname, absolute path, or environment value is logged.

## Downstream QA contract map

| Contract | This diagnostic provides | Remaining evidence / reuse |
| --- | --- | --- |
| Exact candidate | Fixed tested source SHA `b326f7373c9d62b1b61700c5f127016a6469e485`; diagnostic PR merge SHA is recorded separately by the provider | Does not qualify the PR merge candidate or current master for release |
| Test policy | Fixed MySQL 8.4 service and one test class | Diagnostic policy is scoped only to reproduction; canonical policy remains authoritative |
| Inventory | JUnit records the exact executed cases for the target class | Reuse canonical #482 `artifact-evidence.json` and independent same-attempt inventory artifacts for full PHPUnit inventory; this route does not regenerate or replace them |
| Provider run | GitHub records this check's run, job, SHA, and attempt | Keep run/job/attempt identity when reporting the result; this check has no `workflow_run` collector or provider API access |
| Release artifact | None; the workflow artifact is diagnostic evidence only | Canonical CI's exact-SHA release artifact and release gate remain required |
| Production smoke | None | Existing deployment workflow's exact-SHA post-deploy health check and production smoke remain required |

The diagnostic is supplemental debugging evidence only. Its success cannot
make a PR merge-ready, satisfy a canonical required check, authorize a release,
or establish production acceptance.

## Local verification boundary

Offline tests cover workflow shape and permissions, source and DB identity
guards, child environment filtering, JUnit outcome and identity parsing,
positive-control pass/failure behavior including PHPUnit error exit code 2,
PHPUnit runner/bootstrap/discovery/execution stage parsing,
CLI/configuration/bootstrap/discovery failures without JUnit,
exit-2/no-JUnit, malformed or missing outputs, timeout, secrets, and artifact
retention attempts. Adversarial target receipts cover bare PHP classes,
allowlisted child-process exceptions, multiple stack frames, control-like
stdout contamination, real PHPUnit namespace encoding, conflicting class
attributes, and validation versus worker-assertion/database failures. The database-version
probe is tested with synthetic process results; these tests do not connect to
MySQL. Hosted execution is intentionally left to the parent review after this
diagnostic-only diff is accepted for review.
