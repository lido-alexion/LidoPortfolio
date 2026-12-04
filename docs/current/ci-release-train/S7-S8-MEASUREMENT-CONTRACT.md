# #482 S7/S8 attempt-bound measurement contract

`scripts/ci_batch_metrics.py` is an offline projection over supplied evidence. Each
`project_attempt_metrics` call accepts one candidate SHA, provider run ID, and positive
run attempt. It never pools attempts. `compare_attempt_metrics` retains separate
baseline and after projections, requires distinct `(run_id, run_attempt)` identities,
and reports `after - baseline` observations without a causal or savings claim.

## Measurements and evidence sources

| Measurement | Projection input | Missing or ambiguous evidence |
| --- | --- | --- |
| First attempt vs retry | `run_attempt`; optional complete `attempt_history[]` | The provider attempt ordinal gives the retry count (`run_attempt - 1`). First-attempt success is available from attempt 1's observed runner/provider outcome, or from a complete bound history; it stays unavailable when a retry has incomplete history. Duplicate history records are rejected. |
| Queue wait | `queue.enqueued_at`, `queue.claimed_at` | Unavailable if either timestamp is absent; reversed or timezone-naive timestamps are rejected. |
| Setup duration | `setup_duration_seconds` | Unavailable unless explicitly supplied. The current PHPUnit runner does not emit a separate setup duration. |
| Execution group duration | Existing runner `groups[]` partition duration and `functional_group(s)` | Duration is attributed only when the partition has one unambiguous functional group. Mixed group partitions remain unavailable for each affected group. Distinct partition durations in one attempt are summed by group. |
| Merge-to-acceptance duration | `merged_at`, accepted artifact `accepted_at`, and `acceptance_status=accepted` | Unavailable until acceptance is explicitly established and both timezone-aware timestamps exist. Reversed timestamps are rejected. |
| Backlog age | `backlog.oldest_pending_at`, `backlog.observed_at` | Unavailable without both timestamps. This is the age of the oldest pending item at the supplied snapshot. |
| Backlog count | `backlog.pending_count` | Unavailable when the authoritative snapshot count is absent; invalid or negative counts are rejected. |
| Failure categories | `runner_summary.failure_categories` | Unavailable when categories are absent. When supplied, category names and non-negative integer counts are retained; malformed counts are rejected. |
| Release slot occupancy snapshot | `release_slots.occupied`, `release_slots.capacity` | A point-in-time ratio only. Unavailable without a snapshot or when capacity is zero. Zero occupied of positive capacity is an available zero ratio. Impossible counts are rejected. |
| Release slot occupancy time | `release_slots.occupancy_intervals[]` with occupied count and start/end timestamps | Reported as slot-seconds, distinct from the snapshot ratio. Unavailable without intervals; malformed or over-capacity intervals and reversed times are rejected. |
| Acceptance and evidence | Existing artifact `acceptance_status`, `provider_job_conclusion`, `evidence_validation.valid` | Each field is reported independently. Missing provider conclusion stays unavailable; `not-established` remains an explicit observed acceptance status. |

The root identity and each supplied runner, artifact, or attempt-history receipt must bind
the same positive run ID, positive run attempt, and full candidate SHA. `candidate_sha`
and `commit_sha` are accepted as aliases only when every supplied alias is valid and
normalizes to the same SHA. A nested receipt with a partial or absent binding, an outer
binding that disagrees with its nested binding, or duplicate shard/partition records is
rejected so mismatched evidence cannot be combined or durations double-counted. A
partition with no shard identity leaves its group duration unavailable.

An unavailable observation has `value: null` and a reason. Numeric zero is retained as
an available value. A comparison change is available only when both sides have that
measurement. Changes are descriptive arithmetic and do not say that batching caused
the difference or saved time.

## Local historical evidence and limits

The local checkpoint records runner policy limits of 300 discovered cases per PHP
process and `memory_limit=512M`; these are safety bounds, not measured throughput or
capacity. The runner's existing summary and uploaded artifact schema expose an overall
`duration_seconds` and per-partition `duration_seconds`, but this checkout contains no
archived hosted attempt artifact values from which to create a historical timing
baseline. The local checkpoint also records no queue wait, separate setup duration,
backlog-age snapshot, release-slot occupancy, or completed provider acceptance result.
It explicitly describes flake classification as requiring separately evidenced retry
comparison and does not infer it from one attempt.

The historical test/contract pass counts in the checkpoint demonstrate validation
activity, not release throughput or time saved. No numeric baseline has been invented.
Queue, merge/acceptance, backlog, and slot observations require the future coordinator
adapter or hosted provider evidence to supply authoritative timestamps/counts. The
current pre-upload artifact does not carry final provider acceptance timestamps,
coordinator backlog snapshots, or slot occupancy intervals. Missing observations remain
explicitly unavailable with a reason. A point-in-time occupancy ratio is not occupancy
time. This projection validates field shape, identity consistency, and arithmetic only;
it does not establish evidence provenance, coordinator adoption, hosted CI performance,
causation, or time saved.

## Offline acceptance

Run `PYTHONPATH=scripts python3 -m unittest test_ci_batch_metrics`. Synthetic fixtures
cover complete nested receipt binding and SHA aliases, conflicting/partial/missing
identity, duplicate shards and attempts, retry history, merge-to-acceptance timing,
failure categories, backlog count, occupancy snapshots vs slot-seconds, zero vs missing,
missing provider evidence, independent baseline/after changes, and invalid timestamps or
counts. These tests do not modify the workflow or release policy.

## Accepted baseline capture anchor

An external supervisor report identifies PR492 on
`master38a3d3c0f159b19ac8b6bfc98f49e4e2fe13b32a`, provider run `47258859853`,
attempt `1` as the accepted baseline anchor. This package does not include the
separate `S7-S8-BASELINE-EVIDENCE-v1.json` or the underlying provider artifacts,
so the report and anchor are not independently verifiable from this package.
The anchor only selects which attempt a future capture may use; it does not
supply the attempt-bound measurement payload. Local absence is `unknown`, not
zero and not a failed acceptance.

The executable `project_accepted_baseline_capture(evidence)` validator requires:

```json
{
  "candidate_sha": "38a3d3c0f159b19ac8b6bfc98f49e4e2fe13b32a",
  "run_id": "47258859853",
  "run_attempt": 1,
  "runner_summary": {
    "attempt_identity": {
      "candidate_sha": "<same full SHA>",
      "run_id": "47258859853",
      "run_attempt": 1
    }
  },
  "artifact_evidence": {
    "attempt_identity": {
      "candidate_sha": "<same full SHA>",
      "run_id": "47258859853",
      "run_attempt": 1
    }
  }
}
```

The runner and artifact sections are optional if no such measurement is present;
their values then remain unavailable. Any supplied nested receipt must carry the
complete matching identity. The validator returns the ordinary measurement
projection and labels the baseline reference as identity-matched while keeping
payload provenance `not-established-by-offline-validator`. Thus it checks the
supervisor's attempt anchor and payload consistency, but cannot authenticate an
artifact or manufacture coordinator timestamps, queue/backlog/slot observations,
or a final provider result. A valid invocation with no observations is a valid
baseline capture with unknown measurements. The executable compares the full
40-character SHA; sharing only the `38a3d3c0` prefix is rejected.

## Acceptance matrix and staged cutover/rollback record

| Acceptance area | Existing offline evidence | Current disposition | Gate before any switch |
| --- | --- | --- | --- |
| S1 inventory and S2 bounded result collection | Frozen PR492 runner/workflow candidate and independent receipt/inventory validators | Supervisor-authenticated hosted acceptance supplied; local artifact measurements remain unknown | Preserve exact accepted SHA/run/attempt association and inspect any later evidence against it |
| S3 candidate and trigger identity | Pure candidate selection, cutoff/threshold policy and cause convergence fixtures | Projection behavior covered; coordinator durability/provenance not established | Adopted coordinator must prove durable same-candidate idempotency and changed-candidate isolation |
| S4 check graph and rollout intent | Inert fast-PR/full-batch graph contract, gate pinning, candidate compatibility fixture | Proposal only; no active workflow, branch protection or deploy mapping | Separately review hosted check names, required contexts, triggers, permissions, deploy intent and exact-SHA/post-deploy gates |
| S5 verified versus accepted state | Separate checkpoint projections and typed evidence adapter tests | Adapter fails closed without authoritative artifact and ancestry snapshots | Coordinator fixture must prove artifact-bound verification, accepted ancestry and persisted CAS/recovery |
| S6 event/aggregate and repair routing | Signed event replay/quarantine and aggregate/repair projections; pinned coordinator fixture | Offline projection and disposable fixture only; no live observer, fairness, lease or dispatch proof | Coordinator must prove immutable snapshots, ownership, bounded retries, repair fairness and stale-claim recovery |
| S7 measurement | Attempt-bound projections, exact accepted baseline anchor validator | Arithmetic and identity contract covered; PR492 numeric measurement payload unavailable locally | Supply exact full SHA and same-attempt runner/artifact/provider receipts; preserve unavailable fields |
| S8 cutover and recovery | This staged checklist | No policy switch authorized or performed by this slice | All evidence gates above, owner release review, and exact rollback target documented before a separately authorized change |

Staged operator checklist (record evidence and decision at each stage):

1. **Capture baseline:** retrieve the accepted PR492 run `47258859853`, attempt `1`
   evidence from the authenticated acceptance source; record the full SHA beginning
   `38a3d3c0`, artifact name/digest and source reference. Validate with
   `project_accepted_baseline_capture`. Keep all absent measurements unavailable.
2. **Pre-cutover review:** require the adopted #5 API/schema and disposable fixture,
   coordinator-owned candidate/event/aggregate snapshots, verified and accepted CAS
   outcomes, repair/recovery evidence, and approved hosted check/deploy mapping. Confirm
   the frozen four-file S1/S2 publication boundary and existing workflow protections.
3. **Dry-run readiness:** evaluate the proposed candidate and checks in a non-dispatching
   disposable fixture. Record candidate SHA, baseline SHA, policy/workflow/config/
   dependency digests, expected checks and explicit `no-deploy` intent. A fixture result
   is not hosted adoption evidence.
4. **Cutover decision:** supervisor/release owner records approval, exact candidate SHA,
   scope, start point, monitoring evidence, abort thresholds and rollback target. This
   offline slice neither grants that approval nor changes policy.
5. **Rollback trigger and action:** on a failed required check, stale/mismatched evidence,
   lost coordinator ownership/state, unexpected dispatch/deploy intent, or breach of an
   approved monitoring threshold, stop the staged rollout, restore the recorded prior
   workflow/policy revision through the normal protected release path, and verify the
   exact restored SHA plus required checks and post-deploy health. Preserve attempt
   receipts and coordinator state for review; do not rewrite history or infer acceptance
   from a local projection.
6. **Closeout:** compare separately identified before/after attempts; report unknowns as
   unknown and arithmetic deltas as descriptive only. Supervisor records accept, hold,
   or rollback against the evidence references.

No measurement, coordinator adoption, branch-protection change, active policy switch,
publication, or production action is claimed here.
