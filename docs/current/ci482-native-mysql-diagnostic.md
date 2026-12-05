# CI #441 / #482 native MySQL diagnostic

This is a non-gating, non-deploying pull request check for one fresh reproduction
of `ScreenerVersionAllocationConcurrencyTest` from the fixed reviewed source
commit `8bd0e92db1c1b18f65387a59472fccd574e9f1ac`. It does not change canonical
CI, release policy, or the production deploy workflow. A fresh reproduction is
not a reconstruction of the discarded exception from any earlier run.

## Why this route can run before merge

The route uses `pull_request`, not `workflow_dispatch`. GitHub runs the
`pull_request` workflow definition from the pull request merge commit, so this
dedicated check can run while the proposed workflow is still under review.
`workflow_dispatch` requires the workflow file to exist on the default branch,
which would require a merge first. See GitHub's [workflow event reference](https://docs.github.com/en/actions/reference/workflows-and-actions/events-that-trigger-workflows)
and [workflow security guidance](https://docs.github.com/en/actions/reference/security/securely-using-pull_request_target).

The workflow contains no `workflow_dispatch`, `pull_request_target`, arbitrary
ref input, write permission, secret, artifact upload, packaging, or deploy job.
It grants only `contents: read`. The check uses a fresh GitHub-hosted runner
with a disposable MySQL 8.4 service, a 20-minute job timeout, and a dedicated
diagnostic concurrency group. It is independent of the production deploy
concurrency group. The test source is checked out separately at the one fixed
SHA; the diagnostic PR itself contains only diagnostic workflow, helper,
contract, tests, and documentation changes.
Both external actions are pinned to full reviewed commit SHAs.

## Execution and evidence boundary

Preparation follows the backend CI sequence: Composer platform check and
install, `.env.example` copy, key generation, config clear, then
`migrate:fresh --seed --force`. The helper runs only the fixed test file with
the fixed class filter. It checks the checked-out commit and SHA-256 manifest
of every tracked source file before preparation, before PHPUnit, and after
PHPUnit. Dirty tracked files or unexpected untracked files fail the run.

Success comes from PHPUnit JUnit XML: at least one case must be reported, the
declared and parsed case counts must agree, each case must belong to the exact
target class, and there must be no skipped, failed, or errored case. Stdout
phrases never establish success.

The test subprocess receives only an allowlist of runtime and disposable DB
variables. Raw output stays in bounded process buffers and is never printed or
uploaded. A failure emits one fixed-vocabulary line:

```text
test=ScreenerVersionAllocationConcurrencyTest stage=<allowlist|unknown> category=<allowlist|unknown> sqlstate=<five chars|unknown> timeout=<true|false|unknown> location=<safe repo path:line|unknown>
```

If capture truncates, JUnit is missing, malformed, oversized, empty, or
ambiguous, the affected result is `unknown`. SQLSTATE is emitted only when
exactly one valid value exists. A stack location is emitted only when exactly
one captured location points to an existing repository source file. No raw
exception, SQL, test data, credential, hostname, absolute path, or environment
value is logged.

## Downstream QA contract map

| Contract | This diagnostic provides | Remaining evidence / reuse |
| --- | --- | --- |
| Exact candidate | Fixed test source SHA `8bd0e92db1c1b18f65387a59472fccd574e9f1ac`; workflow candidate SHA is recorded by the provider | Does not qualify the PR merge candidate or current master for release |
| Test policy | Fixed MySQL 8.4 service and one test class | Diagnostic policy is scoped only to reproduction; canonical policy remains authoritative |
| Inventory | JUnit records the exact executed cases for the target class | Reuse canonical #482 `artifact-evidence.json` and independent same-attempt inventory artifacts for full PHPUnit inventory; this route does not regenerate or replace them |
| Provider run | GitHub records this check's run, job, SHA, and attempt | Keep run/job/attempt identity when reporting the result; this check has no `workflow_run` collector or provider API access |
| Release artifact | None; this workflow uploads no artifact | Canonical CI's exact-SHA release artifact and release gate remain required |
| Production smoke | None | Existing deployment workflow's exact-SHA post-deploy health check and production smoke remain required |

The diagnostic is supplemental debugging evidence only. Its success cannot
make a PR merge-ready, satisfy a canonical required check, authorize a release,
or establish production acceptance.

## Local verification boundary

Offline tests cover workflow shape and permissions, source and DB identity
guards, child environment filtering, JUnit outcome parsing, bounded diagnostic
classification, and missing/truncated/ambiguous evidence. They do not connect
to MySQL. Hosted execution is intentionally left to the parent review after
this diagnostic-only diff is accepted for review.
