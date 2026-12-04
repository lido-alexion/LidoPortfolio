from datetime import datetime, timezone
import unittest

from ci_release_contract import classify
from ci_batch_policy import (AcceptedAncestryEvidence,
                             ArtifactBinding, CandidateSelection,
                             AuthoritativeHistorySnapshot, FailureObservation, HistoryCommit,
                             FinalProviderSuccess, ProviderVerificationAttempt,
                             CheckpointProjection, VerificationEvidence,
                             admit_backlog, candidate_identity, converge_receipt,
                             account_authoritative_history, due_trigger, failed_batch_decision,
                             admit_repair_lane, project_accepted_checkpoint,
                             project_verified_checkpoint)
from ci_batch_policy import (AggregateSuiteResult, route_aggregate_failure, route_failure,
                             route_verification_attempt)
import ci_batch_policy


def verification(selection, artifact, ancestry_commits, ancestry_attested=True, *,
                 provider_commit_sha=None, provider_artifact_sha256=None):
    provider = FinalProviderSuccess(
        run_id="9001", run_attempt="2",
        commit_sha=provider_commit_sha or selection.candidate_sha,
        artifact_sha256=provider_artifact_sha256 or artifact.artifact_sha256,
        conclusion="success")
    return VerificationEvidence(selection, artifact, ancestry_commits, ancestry_attested, provider)


class TriggerPolicyTests(unittest.TestCase):
    def test_manual_threshold_and_daily_cutoff_are_injected(self):
        now = datetime(2026, 12, 2, 18, tzinfo=timezone.utc)
        cutoff = datetime(2026, 12, 2, 17, 30, tzinfo=timezone.utc)  # 23:00 Asia/Kolkata
        self.assertEqual(due_trigger(merged_pr_count=2, unresolved_changes=False, now=now, manual=True).reason, "manual")
        self.assertEqual(due_trigger(merged_pr_count=3, unresolved_changes=False, now=now).reason, "merge-threshold")
        self.assertEqual(due_trigger(merged_pr_count=0, unresolved_changes=True, now=now,
                                     configured_cutoff=cutoff).reason, "daily-cutoff")

    def test_no_schedule_no_change_before_cutoff_and_threshold_range(self):
        now = datetime(2026, 12, 2, 12, tzinfo=timezone.utc)
        cutoff = datetime(2026, 12, 2, 17, 30, tzinfo=timezone.utc)
        self.assertFalse(due_trigger(merged_pr_count=2, unresolved_changes=True, now=now).due)
        self.assertFalse(due_trigger(merged_pr_count=0, unresolved_changes=False, now=now,
                                     configured_cutoff=cutoff).due)
        self.assertFalse(hasattr(ci_batch_policy, "DEFAULT_BACKLOG_CAP"))
        with self.assertRaises(ValueError):
            due_trigger(merged_pr_count=0, threshold=6, unresolved_changes=True, now=now)

    def test_rejects_bool_integer_substitutions_and_naive_or_invalid_times(self):
        aware = datetime(2026, 12, 2, 12, tzinfo=timezone.utc)
        for kwargs in (
            {"merged_pr_count": True},
            {"threshold": True},
            {"unresolved_changes": 1},
            {"manual": 0},
        ):
            args = {"merged_pr_count": 0, "unresolved_changes": True, "now": aware}
            args.update(kwargs)
            with self.subTest(kwargs=kwargs), self.assertRaises(ValueError):
                due_trigger(**args)
        with self.assertRaisesRegex(ValueError, "timezone-aware"):
            due_trigger(merged_pr_count=0, unresolved_changes=True, now=datetime(2026, 12, 2, 12))
        with self.assertRaisesRegex(ValueError, "timezone-aware"):
            due_trigger(merged_pr_count=0, unresolved_changes=True, now=aware,
                        configured_cutoff=datetime(2026, 12, 2, 17))

    def test_daily_cutoff_uses_injected_asia_kolkata_boundary_and_requires_unresolved_work(self):
        from datetime import timedelta
        from zoneinfo import ZoneInfo
        local = ZoneInfo("Asia/Kolkata")
        cutoff = datetime(2026, 12, 3, 23, 0, tzinfo=local)
        self.assertFalse(due_trigger(merged_pr_count=0, unresolved_changes=True,
                                    now=cutoff - timedelta(microseconds=1), configured_cutoff=cutoff).due)
        self.assertEqual(due_trigger(merged_pr_count=0, unresolved_changes=True,
                                     now=cutoff, configured_cutoff=cutoff).reason, "daily-cutoff")
        self.assertEqual(due_trigger(merged_pr_count=0, unresolved_changes=True,
                                     now=cutoff + timedelta(hours=3), configured_cutoff=cutoff).reason,
                         "daily-cutoff")
        self.assertFalse(due_trigger(merged_pr_count=0, unresolved_changes=False,
                                     now=cutoff + timedelta(hours=3), configured_cutoff=cutoff).due)

    def test_trigger_selection_is_deterministic_when_multiple_conditions_are_true(self):
        now = datetime(2026, 12, 3, 17, tzinfo=timezone.utc)  # 22:30 Asia/Kolkata
        cutoff = datetime(2026, 12, 3, 16, 30, tzinfo=timezone.utc)  # 22:00 Asia/Kolkata
        args = {"merged_pr_count": 3, "unresolved_changes": True, "now": now,
                "configured_cutoff": cutoff}
        self.assertEqual(due_trigger(**args).reason, "merge-threshold")
        self.assertEqual(due_trigger(**(args | {"manual": True})).reason, "manual")
        self.assertEqual(due_trigger(**(args | {"merged_pr_count": 0})).reason, "daily-cutoff")


class AdapterPolicyTests(unittest.TestCase):
    def test_policy_implementation_and_fixtures_are_non_deploying(self):
        self.assertFalse(classify(["scripts/test_ci_batch_policy.py"])['deployable'])
        self.assertFalse(classify(["scripts/ci_batch_policy.py"])['deployable'])
        self.assertTrue(classify([".github/workflows/ci.yml"])['deployable'])

    def test_candidate_receipts_converge_and_checkpoint_projections_stay_distinct(self):
        identity = candidate_identity(
            candidate_sha="45dfcb06d8f1904b52c49adf38f800788c21babe",
            previous_verified_sha="34dfcb06d8f1904b52c49adf38f800788c21babe",
            ordered_commits=("45dfcb06d8f1904b52c49adf38f800788c21babe",),
            pull_request_numbers=(444, 445),
            policy_sha256="a" * 64, workflow_sha256="b" * 64, config_sha256="c" * 64,
            dependency_sha256="d" * 64)
        key = identity.key
        same_history = candidate_identity(
            candidate_sha=identity.candidate_sha, previous_verified_sha=identity.previous_verified_sha,
            ordered_commits=identity.ordered_commits, pull_request_numbers=(444,),
            policy_sha256="a" * 64, workflow_sha256="b" * 64, config_sha256="c" * 64,
            dependency_sha256="d" * 64)
        self.assertNotEqual(same_history.key, key)
        self.assertEqual({converge_receipt(identity, trigger) for trigger in
                          ("manual", "daily-cutoff", "merge-threshold")}, {key})
        artifact = ArtifactBinding(key, "e" * 64)
        evidence = verification(identity, artifact, identity.ordered_commits)
        baseline = CheckpointProjection(verified_head_sha=identity.previous_verified_sha,
                                        accepted_head_sha=identity.previous_verified_sha)
        verified = project_verified_checkpoint(baseline, expected=None, evidence=evidence)
        self.assertEqual(verified.verified_candidate_key, key)
        self.assertEqual(verified.verified_head_sha, identity.candidate_sha)
        ancestry = AcceptedAncestryEvidence(identity.previous_verified_sha, identity.candidate_sha,
                                             identity.ordered_commits, True)
        accepted = project_accepted_checkpoint(verified, expected=None, evidence=evidence,
                                               verified_evidence=(evidence,), accepted_ancestry=ancestry)
        self.assertEqual((accepted.verified_candidate_key, accepted.accepted_candidate_key), (key, key))
        accepted_from_baseline = project_accepted_checkpoint(baseline, expected=None, evidence=evidence,
            verified_evidence=(evidence,), accepted_ancestry=ancestry)
        self.assertEqual(accepted_from_baseline.accepted_head_sha, identity.candidate_sha)
        with self.assertRaisesRegex(ValueError, "compare-and-set conflict"):
            project_verified_checkpoint(verified, expected=None, evidence=evidence)

    def test_concurrent_due_causes_share_frozen_candidate_while_later_merge_gets_new_key(self):
        first, later = "1" * 40, "2" * 40
        frozen = candidate_identity(candidate_sha=first, previous_verified_sha="0" * 40,
            ordered_commits=(first,), pull_request_numbers=(41,), policy_sha256="a" * 64,
            workflow_sha256="b" * 64, config_sha256="c" * 64, dependency_sha256="d" * 64)
        # The trigger calls race against the same coordinator-owned immutable snapshot.
        receipts = tuple(converge_receipt(frozen, cause) for cause in
                         ("manual", "daily-cutoff", "merge-threshold", "manual"))
        self.assertEqual(set(receipts), {frozen.key})

        # A merge arriving after selection creates a second identity; it cannot rewrite
        # the already-issued receipts or mutate the frozen ordered commit/PR tuples.
        queued = candidate_identity(candidate_sha=later, previous_verified_sha="0" * 40,
            ordered_commits=(first, later), pull_request_numbers=(41, 42),
            policy_sha256="a" * 64, workflow_sha256="b" * 64,
            config_sha256="c" * 64, dependency_sha256="d" * 64)
        self.assertNotEqual(queued.key, frozen.key)
        self.assertEqual((frozen.ordered_commits, frozen.pull_request_numbers), ((first,), (41,)))
        self.assertEqual(set(receipts), {frozen.key})

    def test_candidate_identity_rejects_mutable_or_incomplete_references(self):
        base = {"candidate_sha": "1" * 40, "previous_verified_sha": "0" * 40,
                "ordered_commits": ("1" * 40,), "pull_request_numbers": (444,),
                "policy_sha256": "a" * 64, "workflow_sha256": "b" * 64,
                "config_sha256": "c" * 64, "dependency_sha256": "d" * 64,
                }
        for changes in ({"ordered_commits": ["1" * 40]}, {"pull_request_numbers": (444, 444)},
                        {"workflow_sha256": "not-a-digest"}, {"candidate_sha": "2" * 40},
                        {"ordered_commits": ("0" * 40, "1" * 40)}):
            with self.subTest(changes=changes), self.assertRaises(ValueError):
                candidate_identity(**(base | changes))
        with self.assertRaisesRegex(ValueError, "immutable ordered tuple"):
            candidate_identity(**(base | {"pull_request_numbers": [444]}))

    def test_verification_requires_final_success_for_exact_attempt_candidate_and_artifact(self):
        baseline, head = "0" * 40, "1" * 40
        selection = candidate_identity(candidate_sha=head, previous_verified_sha=baseline,
            ordered_commits=(head,), pull_request_numbers=(), policy_sha256="a" * 64,
            workflow_sha256="b" * 64, config_sha256="c" * 64, dependency_sha256="d" * 64)
        artifact = ArtifactBinding(selection.key, "e" * 64)
        with self.assertRaises(TypeError):
            VerificationEvidence(selection, artifact, (head,), True)
        with self.assertRaisesRegex(ValueError, "conclusion must be success"):
            FinalProviderSuccess("9001", "2", head, "e" * 64, "failure")
        for provider in (
            FinalProviderSuccess("9001", "2", "2" * 40, "e" * 64, "success"),
            FinalProviderSuccess("9001", "2", head, "f" * 64, "success"),
        ):
            with self.subTest(provider=provider), self.assertRaisesRegex(ValueError, "does not bind"):
                VerificationEvidence(selection, artifact, (head,), True, provider)
        with self.assertRaisesRegex(ValueError, "exact positive run and attempt"):
            FinalProviderSuccess("9001", "0", head, "e" * 64, "success")
        evidence = verification(selection, artifact, (head,))
        self.assertEqual(evidence.final_provider_success.conclusion, "success")
        self.assertEqual(evidence.final_provider_success.artifact_sha256, artifact.artifact_sha256)

    def test_selection_canonicalizes_sha_case_preserves_order_and_allows_direct_only_reverts(self):
        baseline = "0" * 40
        one = "a" * 40
        head = "b" * 40
        base = {"candidate_sha": head, "previous_verified_sha": baseline,
                "ordered_commits": (one, head), "pull_request_numbers": (90, 12),
                "policy_sha256": "A" * 64, "workflow_sha256": "b" * 64,
                "config_sha256": "c" * 64, "dependency_sha256": "d" * 64}
        canonical = candidate_identity(**base)
        mixed = candidate_identity(**(base | {"candidate_sha": head.upper(),
            "ordered_commits": (one.upper(), head.upper()), "policy_sha256": "a" * 64}))
        self.assertEqual(canonical.key, mixed.key)
        reorder = candidate_identity(**(base | {"pull_request_numbers": (12, 90)}))
        self.assertNotEqual(canonical.key, reorder.key)
        direct_revert = candidate_identity(**(base | {"pull_request_numbers": ()}))
        self.assertEqual(direct_revert.pull_request_numbers, ())
        self.assertNotEqual(canonical.key, direct_revert.key)
        with self.assertRaisesRegex(ValueError, "immutable tuple"):
            candidate_identity(**(base | {"ordered_commits": [one, head]}))

    def test_artifact_binding_and_checkpoint_require_frozen_ancestry_and_fresh_baseline(self):
        baseline, head = "0" * 40, "1" * 40
        selection = candidate_identity(candidate_sha=head, previous_verified_sha=baseline,
            ordered_commits=(head,), pull_request_numbers=(), policy_sha256="a" * 64,
            workflow_sha256="b" * 64, config_sha256="c" * 64, dependency_sha256="d" * 64)
        with self.assertRaisesRegex(ValueError, "different selection"):
            verification(selection, ArtifactBinding("f" * 64, "e" * 64), (head,))
        with self.assertRaisesRegex(ValueError, "exactly match"):
            verification(selection, ArtifactBinding(selection.key, "e" * 64), ("2" * 40,))
        with self.assertRaisesRegex(ValueError, "affirmative coordinator ancestry"):
            verification(selection, ArtifactBinding(selection.key, "e" * 64), (head,), False)
        evidence = verification(selection, ArtifactBinding(selection.key, "e" * 64), (head,))
        stale = CheckpointProjection(verified_candidate_key="f" * 64, verified_head_sha="2" * 40)
        with self.assertRaisesRegex(ValueError, "baseline does not match"):
            project_verified_checkpoint(stale, expected="f" * 64, evidence=evidence)
        current = CheckpointProjection(verified_candidate_key="f" * 64, verified_head_sha="2" * 40,
                                       accepted_head_sha=baseline)
        ancestry = AcceptedAncestryEvidence(baseline, head, (head,), True)
        with self.assertRaisesRegex(ValueError, "exact artifact-bound verification"):
            project_accepted_checkpoint(current, expected=None, evidence=evidence,
                                        verified_evidence=(), accepted_ancestry=ancestry)
        accepted_older = project_accepted_checkpoint(current, expected=None, evidence=evidence,
                                                     verified_evidence=(evidence,), accepted_ancestry=ancestry)
        self.assertEqual(accepted_older.accepted_candidate_key, selection.key)
        self.assertEqual(accepted_older.accepted_head_sha, head)

    def test_acceptance_rejects_key_only_replay_rollback_wrong_identity_and_stale_baseline(self):
        p, a, b = "0" * 40, "1" * 40, "2" * 40
        def verified(sha, previous, digest):
            selection = candidate_identity(candidate_sha=sha, previous_verified_sha=previous,
                ordered_commits=(sha,), pull_request_numbers=(), policy_sha256="a" * 64,
                workflow_sha256="b" * 64, config_sha256="c" * 64, dependency_sha256="d" * 64)
            return verification(selection, ArtifactBinding(selection.key, digest * 64), (sha,))
        evidence_a, evidence_b = verified(a, p, "e"), verified(b, a, "f")
        # B is verified later, but A remains acceptable from the accepted P baseline.
        with_b_verified = CheckpointProjection(evidence_b.selection.key, None, b, p)
        proof_p_to_a = AcceptedAncestryEvidence(p, a, (a,), True)
        accepted_a = project_accepted_checkpoint(with_b_verified, expected=None, evidence=evidence_a,
            verified_evidence=(evidence_a, evidence_b), accepted_ancestry=proof_p_to_a)
        self.assertEqual(accepted_a.accepted_head_sha, a)
        self.assertEqual(accepted_a.verified_head_sha, b)
        accepted_b = project_accepted_checkpoint(accepted_a, expected=evidence_a.selection.key,
            evidence=evidence_b, verified_evidence=(evidence_a, evidence_b),
            accepted_ancestry=AcceptedAncestryEvidence(a, b, (b,), True))
        self.assertEqual(accepted_b.accepted_candidate_key, evidence_b.selection.key)
        self.assertEqual(accepted_b.accepted_head_sha, b)
        with self.assertRaisesRegex(ValueError, "compare-and-set conflict"):
            project_accepted_checkpoint(accepted_b, expected=evidence_a.selection.key,
                evidence=evidence_b, verified_evidence=(evidence_a, evidence_b),
                accepted_ancestry=AcceptedAncestryEvidence(a, b, (b,), True))

        with self.assertRaisesRegex(ValueError, "exact artifact-bound verification"):
            project_accepted_checkpoint(with_b_verified, expected=None, evidence=evidence_a,
                verified_evidence=(evidence_b,), accepted_ancestry=proof_p_to_a)
        wrong_artifact = verification(evidence_a.selection,
            ArtifactBinding(evidence_a.selection.key, "9" * 64), evidence_a.ancestry_commits)
        wrong_policy_selection = candidate_identity(candidate_sha=a, previous_verified_sha=p,
            ordered_commits=(a,), pull_request_numbers=(), policy_sha256="9" * 64,
            workflow_sha256="b" * 64, config_sha256="c" * 64, dependency_sha256="d" * 64)
        wrong_policy = verification(wrong_policy_selection,
            ArtifactBinding(wrong_policy_selection.key, "e" * 64), (a,))
        for substitute in (wrong_artifact, wrong_policy):
            with self.subTest(substitute=substitute), self.assertRaisesRegex(
                    ValueError, "exact artifact-bound verification"):
                project_accepted_checkpoint(with_b_verified, expected=None, evidence=evidence_a,
                    verified_evidence=(substitute,), accepted_ancestry=proof_p_to_a)
        with self.assertRaisesRegex(ValueError, "accepted ancestry identifies"):
            project_accepted_checkpoint(with_b_verified, expected=None, evidence=evidence_a,
                verified_evidence=(evidence_a,), accepted_ancestry=AcceptedAncestryEvidence(p, b, (b,), True))
        with self.assertRaisesRegex(ValueError, "baseline does not match"):
            project_accepted_checkpoint(accepted_a, expected=evidence_a.selection.key, evidence=evidence_a,
                verified_evidence=(evidence_a,), accepted_ancestry=AcceptedAncestryEvidence(p, a, (a,), True))
        with self.assertRaisesRegex(ValueError, "ordered commits after"):
            AcceptedAncestryEvidence(a, a, (a,), True)
        with self.assertRaisesRegex(ValueError, "affirmative adapter attestation"):
            AcceptedAncestryEvidence(p, a, (a,), False)

    def test_backlog_admission_uses_injected_capacity_and_cumulative_snapshot(self):
        decision = admit_backlog(authoritative_pending=4, requested=5, capacity=6)
        self.assertEqual((decision.admitted, decision.deferred, decision.projected_pending), (2, 3, 6))
        over_cap = admit_backlog(authoritative_pending=8, requested=2, capacity=6)
        self.assertEqual((over_cap.admitted, over_cap.deferred, over_cap.projected_pending), (0, 2, 8))
        for kwargs in ({"authoritative_pending": True, "requested": 1, "capacity": 2},
                       {"authoritative_pending": 0, "requested": -1, "capacity": 2},
                       {"authoritative_pending": 0, "requested": 1, "capacity": True}):
            with self.subTest(kwargs=kwargs), self.assertRaises(ValueError):
                admit_backlog(**kwargs)

    def test_repair_admission_has_separate_capacity_under_normal_backlog_and_failure(self):
        normal = admit_backlog(authoritative_pending=9, requested=3, capacity=9)
        self.assertEqual((normal.admitted, normal.deferred), (0, 3))
        repair = admit_repair_lane(authoritative_repair_pending=1, requested=3,
                                   repair_capacity=4)
        self.assertEqual((repair.admitted, repair.deferred, repair.projected_repair_pending),
                         (3, 0, 4))
        saturated = admit_repair_lane(authoritative_repair_pending=4, requested=2,
                                      repair_capacity=4)
        self.assertEqual((saturated.admitted, saturated.deferred,
                          saturated.projected_repair_pending), (0, 2, 4))
        for kwargs in ({"authoritative_repair_pending": True, "requested": 1, "repair_capacity": 2},
                       {"authoritative_repair_pending": 0, "requested": -1, "repair_capacity": 2},
                       {"authoritative_repair_pending": 0, "requested": 1, "repair_capacity": False}):
            with self.subTest(kwargs=kwargs), self.assertRaises(ValueError):
                admit_repair_lane(**kwargs)

    def test_failed_batch_repair_and_root_cause_dedup_use_explicit_keys(self):
        decision = failed_batch_decision(batch_status="failed", evidence_complete=True,
                                         root_cause_keys=("phpunit:db-deadlock", "phpunit:db-deadlock",
                                                          "backend:setup"))
        self.assertEqual(decision.action, "review-failed-batch")
        self.assertTrue(decision.repair_required)
        self.assertEqual(decision.unique_root_cause_keys, ("backend:setup", "phpunit:db-deadlock"))
        incomplete = failed_batch_decision(batch_status="passed", evidence_complete=False, root_cause_keys=())
        self.assertEqual(incomplete.action, "repair-evidence")
        self.assertTrue(incomplete.repair_required)
        complete = failed_batch_decision(batch_status="passed", evidence_complete=True, root_cause_keys=())
        self.assertEqual(complete.action, "complete")
        self.assertFalse(complete.repair_required)
        with self.assertRaises(ValueError):
            failed_batch_decision(batch_status="failed", evidence_complete=True,
                                  root_cause_keys=(" ",))

    def test_failed_batch_policy_rejects_non_authoritative_or_malformed_inputs(self):
        for kwargs in (
            {"batch_status": "unknown", "evidence_complete": True, "root_cause_keys": ()},
            {"batch_status": "failed", "evidence_complete": 1, "root_cause_keys": ()},
            {"batch_status": "failed", "evidence_complete": True, "root_cause_keys": ["adapter:key"]},
            {"batch_status": "failed", "evidence_complete": True, "root_cause_keys": (None,)},
        ):
            with self.subTest(kwargs=kwargs), self.assertRaises(ValueError):
                failed_batch_decision(**kwargs)

    def test_disposable_admission_repair_sequence_keeps_policy_separate_from_ownership(self):
        # This fixture exercises the adapter projections over an explicit snapshot. It
        # intentionally does not persist receipts, claim work, or model coordinator state.
        admission = admit_backlog(authoritative_pending=5, requested=3, capacity=5)
        self.assertEqual((admission.admitted, admission.deferred, admission.projected_pending), (0, 3, 5))
        repair = failed_batch_decision(batch_status="incomplete", evidence_complete=False,
                                       root_cause_keys=("backend:inventory", "backend:inventory"))
        self.assertEqual(repair.action, "repair-evidence")
        self.assertEqual(repair.unique_root_cause_keys, ("backend:inventory",))
        self.assertTrue(repair.repair_required)
        reviewed = failed_batch_decision(batch_status="failed", evidence_complete=True,
                                         root_cause_keys=("backend:assertion",))
        self.assertEqual(reviewed.action, "review-failed-batch")
        self.assertTrue(reviewed.repair_required)

    def test_s3_s6_adapter_projection_sequence_uses_only_coordinator_snapshots(self):
        # The documented #5 coordinator remains authoritative for selection, pending
        # work and root-cause evidence. This fixture checks only the adapter projections
        # over those supplied values; it does not implement or simulate its lifecycle.
        head, baseline = "a" * 40, "b" * 40
        selection = candidate_identity(candidate_sha=head, previous_verified_sha=baseline,
            ordered_commits=(head,), pull_request_numbers=(42,), policy_sha256="c" * 64,
            workflow_sha256="d" * 64, config_sha256="e" * 64, dependency_sha256="f" * 64)
        receipts = {converge_receipt(selection, trigger) for trigger in
                    ("manual", "daily-cutoff", "merge-threshold")}
        self.assertEqual(receipts, {selection.key})

        # `authoritative_pending` is a snapshot supplied by the coordinator adapter;
        # the pure policy returns only quantities and never selects or reserves work.
        admission = admit_backlog(authoritative_pending=3, requested=4, capacity=5)
        self.assertEqual((admission.admitted, admission.deferred, admission.projected_pending), (2, 2, 5))
        repair = failed_batch_decision(batch_status="failed", evidence_complete=True,
            root_cause_keys=("backend:phpunit", "backend:phpunit"))
        self.assertEqual(repair.action, "review-failed-batch")
        self.assertEqual(repair.unique_root_cause_keys, ("backend:phpunit",))
        self.assertTrue(repair.repair_required)
        self.assertEqual(selection.key, next(iter(receipts)))

    def test_candidate_from_stale_verified_history_cannot_advance_checkpoint(self):
        baseline, candidate_a, candidate_b = "0" * 40, "1" * 40, "2" * 40
        selection_a = candidate_identity(candidate_sha=candidate_a, previous_verified_sha=baseline,
            ordered_commits=(candidate_a,), pull_request_numbers=(10,), policy_sha256="a" * 64,
            workflow_sha256="b" * 64, config_sha256="c" * 64, dependency_sha256="d" * 64)
        selection_b = candidate_identity(candidate_sha=candidate_b, previous_verified_sha=candidate_a,
            ordered_commits=(candidate_b,), pull_request_numbers=(11,), policy_sha256="a" * 64,
            workflow_sha256="b" * 64, config_sha256="c" * 64, dependency_sha256="d" * 64)
        evidence_a = verification(selection_a, ArtifactBinding(selection_a.key, "e" * 64),
                                  selection_a.ordered_commits)
        evidence_b = verification(selection_b, ArtifactBinding(selection_b.key, "f" * 64),
                                  selection_b.ordered_commits)
        after_b = project_verified_checkpoint(
            CheckpointProjection(verified_head_sha=baseline), expected=None, evidence=evidence_a)
        after_b = project_verified_checkpoint(after_b, expected=selection_a.key, evidence=evidence_b)
        with self.assertRaisesRegex(ValueError, "baseline does not match"):
            project_verified_checkpoint(after_b, expected=selection_b.key, evidence=evidence_a)


class AdapterEvidenceAcceptanceTests(unittest.TestCase):
    def test_authoritative_history_accounts_ordered_commits_and_real_prs(self):
        baseline, first, head = "a" * 40, "b" * 40, "c" * 40
        snapshot = AuthoritativeHistorySnapshot(
            baseline, head,
            (HistoryCommit(first, (73,), "pull-request"), HistoryCommit(head, (74,), "pull-request")),
            (73, 74), True)
        self.assertEqual(account_authoritative_history(snapshot, expected_baseline_sha=baseline),
                         ((first, head), (73, 74)))

    def test_history_unknown_rewrite_ambiguous_and_misaligned_evidence_fails_closed(self):
        baseline, first, head = "a" * 40, "b" * 40, "c" * 40
        valid = AuthoritativeHistorySnapshot(
            baseline, head, (HistoryCommit(first, (73,), "pull-request"),
                             HistoryCommit(head, (74,), "pull-request")),
            (73, 74), True)
        bad_snapshots = (
            AuthoritativeHistorySnapshot(baseline, head, valid.commits, valid.known_pull_request_numbers, False),
            AuthoritativeHistorySnapshot(baseline, head, valid.commits, valid.known_pull_request_numbers, True, True),
            AuthoritativeHistorySnapshot(baseline, head, valid.commits, (73, 75), True),
            AuthoritativeHistorySnapshot(baseline, head,
                (HistoryCommit(first, (73, 74), "pull-request"),
                 HistoryCommit(head, (74,), "pull-request")), (73, 74), True),
            AuthoritativeHistorySnapshot(baseline, "d" * 40, valid.commits,
                                         valid.known_pull_request_numbers, True),
            AuthoritativeHistorySnapshot(baseline, head, valid.commits,
                                         valid.known_pull_request_numbers, True,
                                         ambiguous_commit_shas=(first,)),
            AuthoritativeHistorySnapshot("e" * 40, head, valid.commits,
                                         valid.known_pull_request_numbers, True),
        )
        for snapshot in bad_snapshots:
            with self.subTest(snapshot=snapshot), self.assertRaises(ValueError):
                account_authoritative_history(snapshot, expected_baseline_sha=baseline)

    def test_history_rejects_reverts_unknown_provenance_and_mixed_direct_pr_commits(self):
        baseline, first, head = "a" * 40, "b" * 40, "c" * 40
        cases = (
            (HistoryCommit(first, (), "revert"), HistoryCommit(head, (), "revert")),
            (HistoryCommit(first, (), "direct"), HistoryCommit(head, (74,), "pull-request")),
            (HistoryCommit(first, (), "unknown"), HistoryCommit(head, (), "unknown")),
            (HistoryCommit(first, (73,), "direct"), HistoryCommit(head, (73,), "direct")),
        )
        for commits in cases:
            snapshot = AuthoritativeHistorySnapshot(baseline, head, commits, (73, 74), True)
            with self.subTest(commits=commits), self.assertRaises(ValueError):
                account_authoritative_history(snapshot, expected_baseline_sha=baseline)
        direct_only = AuthoritativeHistorySnapshot(baseline, head,
            (HistoryCommit(first, (), "direct"), HistoryCommit(head, (), "direct")), (), True)
        self.assertEqual(account_authoritative_history(direct_only, expected_baseline_sha=baseline),
                         ((first, head), ()))

    def test_infrastructure_retry_is_bounded_and_preserves_duplicate_evidence(self):
        key = "f" * 64
        observations = (
            FailureObservation(key, "9001", 1, "infra:network", "receipt://original/one"),
            FailureObservation(key, "9001", 1, "infra:network", "receipt://original/two"),
            FailureObservation(key, "9001", 1, "infra:setup", "receipt://original/three"),
        )
        retry = route_failure(candidate_key=key, run_id="9001", run_attempt=1,
            failure_class="infrastructure", observations=observations, max_attempts=2)
        self.assertEqual(retry.action, "retry-infrastructure")
        self.assertEqual(retry.next_attempt, 2)
        self.assertEqual(retry.unique_root_cause_keys, ("infra:network", "infra:setup"))
        self.assertEqual(retry.original_evidence_references,
                         tuple(item.evidence_reference for item in observations))
        exhausted = route_failure(candidate_key=key, run_id="9001", run_attempt=2,
            failure_class="infrastructure", observations=tuple(
                FailureObservation(key, "9001", 2, item.root_cause_key, item.evidence_reference)
                for item in observations), max_attempts=2)
        self.assertEqual((exhausted.action, exhausted.next_attempt), ("review-failure", None))

    def test_provider_verification_failure_and_cancellation_never_advance_verified_checkpoint(self):
        baseline, head, key_digest = "0" * 40, "1" * 40, "e" * 64
        selection = candidate_identity(candidate_sha=head, previous_verified_sha=baseline,
            ordered_commits=(head,), pull_request_numbers=(74,), policy_sha256="a" * 64,
            workflow_sha256="b" * 64, config_sha256="c" * 64, dependency_sha256="d" * 64)
        artifact = ArtifactBinding(selection.key, key_digest)
        current = CheckpointProjection(verified_head_sha=baseline)
        policy, environment = "b" * 64, "c" * 64
        binding = {"generation_id": "generation-41", "owner_id": "owner-1",
                   "policy_sha256": policy, "environment_sha256": environment}

        def aggregate(outcomes=("passed", "passed")):
            return tuple(AggregateSuiteResult(selection.key, "9001", 1, "generation-41", "owner-1",
                policy, environment, suite, outcome, None, None,
                f"receipt://aggregate/{suite}")
                for suite, outcome in zip(("backend", "frontend"), outcomes))

        def route(observation, **kwargs):
            return route_verification_attempt(selection=selection, artifact=artifact,
                run_id="9001", run_attempt=1, observation=observation,
                max_attempts=2, **(binding | kwargs))

        def attempt(conclusion, failure_class=None, *, number=1):
            return ProviderVerificationAttempt(selection.key, "9001", number, head,
                key_digest, conclusion, failure_class, f"receipt://provider/{number}/{conclusion}",
                "generation-41", "owner-1", policy, environment)

        failed = route(attempt("failure", "infrastructure"))
        cancelled = route(attempt("cancelled"))
        self.assertEqual((failed.action, failed.next_attempt), ("retry-verification", 2))
        self.assertEqual((cancelled.action, cancelled.next_attempt),
                         ("repair-verification-evidence", None))
        self.assertFalse(failed.may_advance_verified_checkpoint)
        self.assertFalse(cancelled.may_advance_verified_checkpoint)
        self.assertEqual(current.verified_head_sha, baseline)

        passed = route(attempt("success"), expected_suites=("backend", "frontend"),
                       aggregate_observations=aggregate())
        self.assertTrue(passed.may_advance_verified_checkpoint)
        evidence = verification(selection, artifact, (head,))
        verified = project_verified_checkpoint(current, expected=None, evidence=evidence)
        self.assertEqual(verified.verified_head_sha, head)

        wrong_attempt = attempt("success", number=2)
        with self.assertRaisesRegex(ValueError, "candidate, artifact, authority"):
            route(wrong_attempt)
        wrong_artifact = ProviderVerificationAttempt(selection.key, "9001", 1, head,
            "f" * 64, "success", None, "receipt://provider/wrong-artifact",
            "generation-41", "owner-1", policy, environment)
        with self.assertRaisesRegex(ValueError, "candidate, artifact, authority"):
            route(wrong_artifact)

        for altered in (
            ProviderVerificationAttempt(selection.key, "9001", 1, head, key_digest,
                "success", None, "receipt://stale-generation", "old-generation", "owner-1",
                policy, environment),
            ProviderVerificationAttempt(selection.key, "9001", 1, head, key_digest,
                "success", None, "receipt://stale-owner", "generation-41", "owner-2",
                policy, environment),
            ProviderVerificationAttempt(selection.key, "9001", 1, head, key_digest,
                "success", None, "receipt://stale-policy", "generation-41", "owner-1",
                "d" * 64, environment),
            ProviderVerificationAttempt(selection.key, "9001", 1, head, key_digest,
                "success", None, "receipt://stale-environment", "generation-41", "owner-1",
                policy, "e" * 64),
        ):
            with self.subTest(altered=altered), self.assertRaisesRegex(ValueError, "authority"):
                route(altered, expected_suites=("backend", "frontend"),
                      aggregate_observations=aggregate())

        with self.assertRaisesRegex(ValueError, "conflicts|every expected suite"):
            route(attempt("success"), expected_suites=("backend", "frontend"),
                  aggregate_observations=aggregate(("passed", "failed")))
        with self.assertRaisesRegex(ValueError, "complete expected-suite aggregate"):
            route(attempt("success"), expected_suites=("backend", "frontend"),
                  aggregate_observations=aggregate(("passed",)))
        malformed_aggregate = (aggregate()[0], AggregateSuiteResult(None, "9001", 1,
            "generation-41", "owner-1", policy, environment, "frontend", "passed",
            None, None, "receipt://aggregate/malformed"))
        with self.assertRaisesRegex(ValueError, "conflicts"):
            route(attempt("success"), expected_suites=("backend", "frontend"),
                  aggregate_observations=malformed_aggregate)
        duplicate_aggregate = aggregate()[:1] + (aggregate()[0],)
        with self.assertRaisesRegex(ValueError, "conflicts"):
            route(attempt("success"), expected_suites=("backend", "frontend"),
                  aggregate_observations=duplicate_aggregate)

    def test_failure_retry_rejects_wrong_candidate_run_attempt_and_unbounded_policy(self):
        key = "f" * 64
        for observation, max_attempts in (
            (FailureObservation("0" * 64, "9001", 1, "infra", "receipt://x"), 2),
            (FailureObservation(key, "9002", 1, "infra", "receipt://x"), 2),
            (FailureObservation(key, "9001", 2, "infra", "receipt://x"), 2),
        ):
            with self.subTest(observation=observation), self.assertRaisesRegex(ValueError, "different candidate or attempt"):
                route_failure(candidate_key=key, run_id="9001", run_attempt=1,
                    failure_class="infrastructure", observations=(observation,), max_attempts=max_attempts)
        with self.assertRaisesRegex(ValueError, "max_attempts"):
            route_failure(candidate_key=key, run_id="9001", run_attempt=1,
                failure_class="infrastructure",
                observations=(FailureObservation(key, "9001", 1, "infra", "receipt://x"),),
                max_attempts=0)

    def test_incomplete_or_unknown_failure_routes_to_repair_or_review_without_retry(self):
        key = "f" * 64
        observation = FailureObservation(key, "9001", 1, "evidence:missing", "receipt://original")
        incomplete = route_failure(candidate_key=key, run_id="9001", run_attempt=1,
            failure_class="incomplete", observations=(observation,), max_attempts=3)
        unknown = route_failure(candidate_key=key, run_id="9001", run_attempt=1,
            failure_class="unknown", observations=(observation,), max_attempts=3)
        self.assertEqual((incomplete.action, incomplete.next_attempt), ("repair-evidence", None))
        self.assertEqual((unknown.action, unknown.next_attempt), ("review-failure", None))

    def test_aggregate_accepts_one_failed_suite_with_other_suites_passing(self):
        key, policy, environment = "a" * 64, "b" * 64, "c" * 64
        def result(suite, outcome, cause=None, classification=None, ref=None):
            return AggregateSuiteResult(key, "9001", 1, "generation-41", "owner-1",
                policy, environment, suite, outcome, classification, cause,
                ref or f"receipt://attempt/1/{suite}")
        rows = (result("backend", "failed", "test:assertion", "test"),
                result("frontend", "passed"), result("python", "passed"))
        routed = route_aggregate_failure(candidate_key=key, run_id="9001", run_attempt=1,
            generation_id="generation-41", owner_id="owner-1", policy_sha256=policy,
            environment_sha256=environment, expected_suites=("backend", "frontend", "python"),
            observations=rows, max_attempts=3)
        self.assertEqual((routed.action, routed.next_attempt), ("review-failed-aggregate", None))
        self.assertEqual(routed.original_observations, rows)
        self.assertEqual(routed.unique_root_cause_keys, ("test:assertion",))

    def test_aggregate_retries_only_infrastructure_and_retains_every_retry_result(self):
        key, policy, environment = "a" * 64, "b" * 64, "c" * 64
        def result(attempt, suite, outcome, cause=None, classification=None):
            return AggregateSuiteResult(key, "9001", attempt, "generation-41", "owner-1",
                policy, environment, suite, outcome, classification, cause,
                f"receipt://attempt/{attempt}/{suite}")
        old = (result(1, "backend", "failed", "infra:mysql", "infrastructure"),
               result(1, "frontend", "passed"))
        current = (result(2, "backend", "passed"),
                   result(2, "frontend", "failed", "infra:browser", "infrastructure"))
        routed = route_aggregate_failure(candidate_key=key, run_id="9001", run_attempt=2,
            generation_id="generation-41", owner_id="owner-1", policy_sha256=policy,
            environment_sha256=environment, expected_suites=("backend", "frontend"),
            observations=old + current, max_attempts=3)
        self.assertEqual((routed.action, routed.next_attempt), ("retry-failed-aggregate", 3))
        self.assertEqual(routed.original_observations, old + current)
        self.assertEqual(routed.unique_root_cause_keys, ("infra:browser", "infra:mysql"))
        exhausted = route_aggregate_failure(candidate_key=key, run_id="9001", run_attempt=2,
            generation_id="generation-41", owner_id="owner-1", policy_sha256=policy,
            environment_sha256=environment, expected_suites=("backend", "frontend"),
            observations=old + current, max_attempts=2)
        self.assertEqual((exhausted.action, exhausted.next_attempt), ("review-failed-aggregate", None))

    def test_aggregate_restart_dedup_keeps_prior_receipts_and_rejects_receipt_reuse(self):
        key, policy, environment = "a" * 64, "b" * 64, "c" * 64
        def result(attempt, suite, outcome, cause=None, classification=None, reference=None):
            return AggregateSuiteResult(key, "9001", attempt, "generation-41", "owner-1",
                policy, environment, suite, outcome, classification, cause,
                reference or f"receipt://attempt/{attempt}/{suite}")
        retry_rows = (
            result(1, "backend", "failed", "infra:mysql", "infrastructure"),
            result(1, "frontend", "passed"),
            result(2, "backend", "failed", "infra:mysql", "infrastructure"),
            result(2, "frontend", "passed"),
        )
        route = route_aggregate_failure(candidate_key=key, run_id="9001", run_attempt=2,
            generation_id="generation-41", owner_id="owner-1", policy_sha256=policy,
            environment_sha256=environment, expected_suites=("backend", "frontend"),
            observations=retry_rows, max_attempts=3)
        self.assertEqual(route.action, "retry-failed-aggregate")
        self.assertEqual(route.next_attempt, 3)
        self.assertEqual(route.unique_root_cause_keys, ("infra:mysql",))
        self.assertEqual(route.original_observations, retry_rows)

        reused_receipt = retry_rows[:-1] + (result(2, "frontend", "passed",
            reference=retry_rows[0].evidence_reference),)
        with self.assertRaisesRegex(ValueError, "duplicate aggregate evidence reference"):
            route_aggregate_failure(candidate_key=key, run_id="9001", run_attempt=2,
                generation_id="generation-41", owner_id="owner-1", policy_sha256=policy,
                environment_sha256=environment, expected_suites=("backend", "frontend"),
                observations=reused_receipt, max_attempts=3)

    def test_aggregate_routes_missing_skipped_cancelled_and_blocked_results_to_repair(self):
        key, policy, environment = "a" * 64, "b" * 64, "c" * 64
        for status in ("missing", "skipped", "cancelled", "blocked"):
            rows = (
                AggregateSuiteResult(key, "9001", 1, "g1", "owner", policy, environment,
                    "backend", "failed", "infrastructure", "infra:boot", "receipt://backend"),
                AggregateSuiteResult(key, "9001", 1, "g1", "owner", policy, environment,
                    "frontend", status, "incomplete", f"incomplete:{status}", "receipt://frontend"),
            )
            routed = route_aggregate_failure(candidate_key=key, run_id="9001", run_attempt=1,
                generation_id="g1", owner_id="owner", policy_sha256=policy,
                environment_sha256=environment, expected_suites=("backend", "frontend", "python"),
                observations=rows, max_attempts=3)
            self.assertEqual((routed.action, routed.next_attempt), ("repair-evidence", None))
            self.assertEqual(routed.missing_suite_results, ((1, "python"),))

    def test_aggregate_rejects_binding_drift_duplicate_contradiction_and_bad_membership(self):
        key, policy, environment = "a" * 64, "b" * 64, "c" * 64
        first = AggregateSuiteResult(key, "9001", 1, "g1", "owner", policy, environment,
            "backend", "failed", "test", "failure:a", "receipt://a")
        second = AggregateSuiteResult(key, "9001", 1, "g1", "owner", policy, environment,
            "frontend", "passed", None, None, "receipt://b")
        args = {"candidate_key": key, "run_id": "9001", "run_attempt": 1,
                "generation_id": "g1", "owner_id": "owner", "policy_sha256": policy,
                "environment_sha256": environment, "expected_suites": ("backend", "frontend"),
                "observations": (first, second), "max_attempts": 2}
        for changes in (
            {"owner_id": "owner-2"}, {"policy_sha256": "d" * 64},
            {"environment_sha256": "e" * 64}, {"candidate_key": "f" * 64},
            {"run_id": "9002"}, {"generation_id": "g2"},
            {"expected_suites": ("backend", "backend")},
            {"expected_suites": ("backend",)},
            {"observations": (first, first)},
            {"observations": (first, AggregateSuiteResult(key, "9001", 1, "g1", "owner",
                policy, environment, "backend", "passed", None, None, "receipt://contradiction"))},
            {"observations": (first, AggregateSuiteResult(key, "9001", 1, "g1", "owner",
                policy, environment, "other", "passed", None, None, "receipt://other"))},
            {"observations": (first, AggregateSuiteResult(key, "9001", 1, "g1", "owner",
                policy, environment, "frontend", "passed", None, None, "receipt://a"))},
            {"expected_suites": ("backend", " frontend ")},
        ):
            with self.subTest(changes=changes), self.assertRaises(ValueError):
                route_aggregate_failure(**(args | changes))

    def test_aggregate_rejects_attempt_gaps_and_contradictory_classification(self):
        key, policy, environment = "a" * 64, "b" * 64, "c" * 64
        row = AggregateSuiteResult(key, "9001", 2, "g1", "owner", policy, environment,
            "backend", "failed", "test", "failure", "receipt://backend")
        with self.assertRaisesRegex(ValueError, "every attempt"):
            route_aggregate_failure(candidate_key=key, run_id="9001", run_attempt=2,
                generation_id="g1", owner_id="owner", policy_sha256=policy,
                environment_sha256=environment, expected_suites=("backend",),
                observations=(row,), max_attempts=3)
        for bad in (
            AggregateSuiteResult(key, "9001", 1, "g1", "owner", policy, environment,
                "backend", "passed", "test", None, "receipt://bad"),
            AggregateSuiteResult(key, "9001", 1, "g1", "owner", policy, environment,
                "backend", "failed", "incomplete", "failure", "receipt://bad"),
        ):
            with self.subTest(bad=bad), self.assertRaises(ValueError):
                route_aggregate_failure(candidate_key=key, run_id="9001", run_attempt=1,
                    generation_id="g1", owner_id="owner", policy_sha256=policy,
                    environment_sha256=environment, expected_suites=("backend",),
                    observations=(bad,), max_attempts=3)

    def test_aggregate_requires_a_real_current_failure_and_preserves_failed_retry_history(self):
        key, policy, environment = "a" * 64, "b" * 64, "c" * 64
        def result(attempt, suite, outcome, classification=None, cause=None):
            return AggregateSuiteResult(key, "9001", attempt, "g1", "owner", policy,
                environment, suite, outcome, classification, cause,
                f"receipt://{attempt}/{suite}")
        all_pass = (result(1, "backend", "passed"), result(1, "frontend", "passed"))
        with self.assertRaisesRegex(ValueError, "no failing or incomplete"):
            route_aggregate_failure(candidate_key=key, run_id="9001", run_attempt=1,
                generation_id="g1", owner_id="owner", policy_sha256=policy,
                environment_sha256=environment, expected_suites=("backend", "frontend"),
                observations=all_pass, max_attempts=3)
        retry_all_pass = all_pass + (result(2, "backend", "failed", "test", "test:x"),
                                     result(2, "frontend", "passed"))
        with self.assertRaisesRegex(ValueError, "prior retry history"):
            route_aggregate_failure(candidate_key=key, run_id="9001", run_attempt=2,
                generation_id="g1", owner_id="owner", policy_sha256=policy,
                environment_sha256=environment, expected_suites=("backend", "frontend"),
                observations=retry_all_pass, max_attempts=3)

    def test_mixed_infrastructure_and_test_failures_do_not_trigger_retry(self):
        key, policy, environment = "a" * 64, "b" * 64, "c" * 64
        rows = (
            AggregateSuiteResult(key, "9001", 1, "g1", "owner", policy, environment,
                "backend", "failed", "infrastructure", "infra:mysql", "receipt://backend"),
            AggregateSuiteResult(key, "9001", 1, "g1", "owner", policy, environment,
                "frontend", "failed", "test", "test:assertion", "receipt://frontend"),
        )
        routed = route_aggregate_failure(candidate_key=key, run_id="9001", run_attempt=1,
            generation_id="g1", owner_id="owner", policy_sha256=policy,
            environment_sha256=environment, expected_suites=("backend", "frontend"),
            observations=rows, max_attempts=3)
        self.assertEqual((routed.action, routed.next_attempt), ("review-failed-aggregate", None))

    def test_retry_that_changes_from_infrastructure_to_test_preserves_both_failure_receipts(self):
        key, policy, environment = "a" * 64, "b" * 64, "c" * 64
        rows = (
            AggregateSuiteResult(key, "9001", 1, "g1", "owner", policy, environment,
                "backend", "failed", "infrastructure", "infra:bootstrap", "receipt://attempt/1/backend"),
            AggregateSuiteResult(key, "9001", 1, "g1", "owner", policy, environment,
                "frontend", "passed", None, None, "receipt://attempt/1/frontend"),
            AggregateSuiteResult(key, "9001", 2, "g1", "owner", policy, environment,
                "backend", "failed", "test", "test:assertion", "receipt://attempt/2/backend"),
            AggregateSuiteResult(key, "9001", 2, "g1", "owner", policy, environment,
                "frontend", "passed", None, None, "receipt://attempt/2/frontend"),
        )
        routed = route_aggregate_failure(candidate_key=key, run_id="9001", run_attempt=2,
            generation_id="g1", owner_id="owner", policy_sha256=policy,
            environment_sha256=environment, expected_suites=("backend", "frontend"),
            observations=rows, max_attempts=3)
        self.assertEqual((routed.action, routed.next_attempt), ("review-failed-aggregate", None))
        self.assertEqual(routed.original_observations, rows)
        self.assertEqual(routed.unique_root_cause_keys, ("infra:bootstrap", "test:assertion"))
        self.assertEqual(tuple(item.evidence_reference for item in routed.original_observations),
            ("receipt://attempt/1/backend", "receipt://attempt/1/frontend",
             "receipt://attempt/2/backend", "receipt://attempt/2/frontend"))


if __name__ == "__main__":
    unittest.main()
