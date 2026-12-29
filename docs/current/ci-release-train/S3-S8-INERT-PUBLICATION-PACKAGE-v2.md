# #482 S3/S4/S6/S7/S8 inert package — v2

Disposition: inert local candidate for final publication review on exact base
`8be4839a9bda5e9c56ee12fa240c7c7a512e4f8c`. Nothing has been published or
adopted.

The proposed path list in
[`S3-S8-INERT-PUBLICATION-MANIFEST-v2.json`](S3-S8-INERT-PUBLICATION-MANIFEST-v2.json)
is also the complete clean-archive overlay. The verifier copies no candidate-only
evidence. The included code consists of pure S3 policy, S4 workflow value
contracts, S6 attempt/artifact/receipt reconciliation, and S7 metric projections;
the S8 measurement contract describes additional evidence needed for later
acceptance. Tests create synthetic values locally. Receipt tests use the
partitioned PHPUnit runner already present at the pinned base to exercise its
sanitized serializer; no PHP service or PHPUnit installation is required.

## Boundary correction

The prior v1 manifest marked 25 paths publishable but overlaid 10 candidate-only
evidence paths as well. It is retained unchanged as a prior output. This v2
manifest fixes the overlay to equal its proposed publish paths. It narrows the
package by excluding the prior coordinator adapter and its fixture: that adapter
uses protocol methods not established by the separately QA-reviewed source
fixture, and a local test double cannot establish an adopted API. The PR492 log
baseline and its validators are also excluded; they depend on supervisor-reported
evidence. The remaining tests use portable synthetic inputs and do not import the
separate verification-snapshot fixture API.

The included S4 and S7 code remains inert projection/contract code. No workflow,
branch protection, required context, schedule, deploy intent, coordinator
integration, provider, or production state is changed. Do not infer hosted
acceptance, durable coordinator authority, history provenance, artifact
authenticity, checkpoint acceptance, measurement causality, or savings.

## Frozen S1/S2 provenance and public references

The unchanged S1/S2 reference resolves to the original owned workspace's frozen
`docs/current/ci-release-train/S1-S2-PUBLICATION-MANIFEST.json`. Its SHA-256 was
recomputed there as
`236bf57a70f464c76402526f8c07edbfe38c4172f092893a6a68434dff7285f1`. The
source manifest identifies base `06c29ecbd837f0d4d4ad853c319bb26ed0ecf6ad`
and candidate `78f194b555000ed7f70f1afda3d157c58a24145c`; both are present as
local Git objects and the base is an ancestor of the candidate. The frozen file
is absent from that candidate commit, so it has no public source-file URL. The
[candidate commit](https://github.com/lido-alexion/LidoPortfolio/commit/78f194b555000ed7f70f1afda3d157c58a24145c)
is provided as public context only; the SHA-256 identifies the verified local
review-manifest bytes.

That file is a local review manifest, not published acceptance evidence. Its
path dispositions explicitly include mixed review ledgers, candidate tooling,
and owner-review material. It is therefore referenced by digest and immutable
source commit, but not copied into this package or represented as proof of
hosted acceptance. The S1/S2 inventory candidate report also remains distinct
from this frozen source manifest. The source content, hash, and provenance
classification are recorded in the companion JSON manifest.

The local graph confirms PR492 head
[`f90912fa671522f9ea5694651fef8b531203fc1d`](https://github.com/lido-alexion/LidoPortfolio/commit/f90912fa671522f9ea5694651fef8b531203fc1d)
as a parent of merge
[`38a3d3c0f159b19ac8b6bfc98f49e4e2fe13b32a`](https://github.com/lido-alexion/LidoPortfolio/commit/38a3d3c0f159b19ac8b6bfc98f49e4e2fe13b32a).
The supervisor-provided #482 acceptance reports are issue comments
[#issuecomment-7400053289](https://github.com/lido-alexion/LidoPortfolio/issues/482#issuecomment-7400053289)
and [#issuecomment-7402339666](https://github.com/lido-alexion/LidoPortfolio/issues/482#issuecomment-7402339666).
Those comments identify master Actions run
[47258859853](https://github.com/lido-alexion/LidoPortfolio/actions/runs/47258859853),
PR492 head `f90912fa671522f9ea5694651fef8b531203fc1d`, and merge
`38a3d3c0f159b19ac8b6bfc98f49e4e2fe13b32a`. The comment IDs are not Actions
run IDs. These values are supervisor-reported references; this worker did not
retrieve or authenticate GitHub provider records independently.

## Reproduction

From the implementation workspace, run:

```sh
python3 scripts/verify_ci482_inert_publication.py
```

It archives the exact base object, overlays only the proposed paths in a
temporary directory under this workspace, and executes the seven listed Python
test files there. It removes the temporary directory at exit. It uses no
network, external service, registry, credential, database, or dependency
installation.

The prior supervisor-reported exact-base run passed **87 tests**: package boundary and provenance (7),
S3 policy (36), S4 contracts (6), S5 preflight (4), S6 artifact reconciliation
(6), S1/S2 receipt acceptance (10), and S7 metrics (18). Counts are validation
activity, not hosted acceptance evidence. This publication-readiness attempt
reruns the clean archive suite below; its result is reported separately. The
clean archive uses only the 16 proposed overlay paths; all test inputs are
synthetic, including receipt serialization through the base runner.

## Hosted test coverage boundary

The pinned `.github/workflows/ci.yml` classifies `scripts/**` changes into its
backend and frontend scopes. Those jobs run `verify-ci.sh --backend` and
`verify-ci.sh --frontend`; neither command executes the seven package Python
test files. The existing Python discovery jobs target `ops/vps-health/tests`,
`ops/ci-followup-watcher/tests`, and `ops/issue-reporting/tests`, not `scripts/`.
Therefore the canonical hosted workflow does not execute these seven tests, and
separate test execution is needed for hosted coverage. This inert candidate does
not add a workflow, required check, or protection change. Verify locally and
safely with the clean-archive command above; any later hosted test check requires
a separately reviewed workflow/protection change.

## Evidence retained separately

The source-manifest and patch provenance for QA run `7414813307` is recorded in
the candidate-only `S3-S8-SOURCE-MANIFEST-EVIDENCE-v1.md`. The patched fixture's
stale `RELEASE_INVENTORY.sha256` remains a known limitation; this package does
not describe that fixture as a published or verified release.

**ACTION REQUIRED FROM YOU**

None to reproduce this offline candidate. Supervisor staging and independent
review remain external release gates; no publish, push, PR, merge, or deployment
was performed.
