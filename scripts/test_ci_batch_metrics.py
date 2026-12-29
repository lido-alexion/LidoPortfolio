import unittest

from ci_batch_metrics import (compare_attempt_metrics, project_accepted_baseline_capture,
                              project_attempt_metrics)


def evidence(run_id="101", run_attempt=1):
    sha = "a" * 40
    identity = {"run_id": run_id, "run_attempt": run_attempt, "candidate_sha": sha}
    return {
        **identity,
        "merged_at": "2026-12-03T08:58:00+05:30",
        "run_id": run_id,
        "run_attempt": run_attempt,
        "runner_summary": {
            "attempt_identity": identity,
            "status": "passed",
            "duration_seconds": 15.0,
            "failure_categories": {"assertion": 0, "infrastructure": 0},
            "groups": [
                {"partition": 1, "functional_group": "accounts", "functional_groups": ["accounts"],
                 "duration_seconds": 4.0},
                {"partition": 2, "functional_group": "accounts", "functional_groups": ["accounts"],
                 "duration_seconds": 2.0},
                {"partition": 3, "functional_group": "shared", "functional_groups": ["shared", "cash"],
                 "duration_seconds": 9.0},
            ],
        },
        "queue": {"enqueued_at": "2026-12-03T09:00:00+05:30",
                  "claimed_at": "2026-12-03T09:00:12+05:30"},
        "setup_duration_seconds": 0,
        "backlog": {"oldest_pending_at": "2026-12-03T08:55:00+05:30",
                    "observed_at": "2026-12-03T09:00:00+05:30", "pending_count": 7},
        "release_slots": {"occupied": 0, "capacity": 4,
                          "occupancy_intervals": [{"occupied": 2,
                              "started_at": "2026-12-03T08:59:00+05:30",
                              "ended_at": "2026-12-03T09:00:00+05:30"}]},
        "artifact_evidence": {
            "attempt_identity": identity,
            "acceptance_status": "accepted",
            "provider_job_conclusion": None,
            "accepted_at": "2026-12-03T09:02:00+05:30",
            "evidence_validation": {"valid": True},
        },
    }


class BatchMetricsTests(unittest.TestCase):
    def test_accepted_baseline_capture_requires_supervisor_attempt_anchor(self):
        capture = evidence("47258859853", 1)
        sha = "38a3d3c0f159b19ac8b6bfc98f49e4e2fe13b32a"
        capture["candidate_sha"] = sha
        capture["runner_summary"]["attempt_identity"]["candidate_sha"] = sha
        capture["artifact_evidence"]["attempt_identity"]["candidate_sha"] = sha
        result = project_accepted_baseline_capture(capture)
        self.assertEqual(result["baseline_reference"]["status"], "accepted-attempt-identity-matched")
        self.assertEqual(result["identity"]["run_attempt"], 1)
        self.assertEqual(result["metrics"]["queue_wait_seconds"]["value"], 12)
        self.assertEqual(result["baseline_reference"]["candidate_sha"], sha)
        self.assertEqual(result["baseline_reference"]["payload_provenance"],
                         "not-established-by-offline-validator")

    def test_accepted_baseline_capture_rejects_wrong_run_attempt_or_sha_anchor(self):
        for run_id, attempt, sha in (("1", 1, "38a3d3c0f159b19ac8b6bfc98f49e4e2fe13b32a"),
                                     ("47258859853", 2, "38a3d3c0f159b19ac8b6bfc98f49e4e2fe13b32a"),
                                     ("47258859853", 1, "b" * 40),
                                     # Same eight-character prefix, different full commit.
                                     ("47258859853", 1, "38a3d3c0" + "b" * 32)):
            capture = evidence(run_id, attempt)
            capture["candidate_sha"] = sha
            capture["runner_summary"]["attempt_identity"].update(
                {"run_id": run_id, "run_attempt": attempt, "candidate_sha": sha})
            capture["artifact_evidence"]["attempt_identity"].update(
                {"run_id": run_id, "run_attempt": attempt, "candidate_sha": sha})
            with self.subTest(run_id=run_id, attempt=attempt, sha=sha):
                with self.assertRaisesRegex(ValueError, "baseline capture"):
                    project_accepted_baseline_capture(capture)

    def test_accepted_baseline_without_payload_keeps_measurements_unknown(self):
        capture = {
            "run_id": "47258859853",
            "run_attempt": 1,
            "candidate_sha": "38a3d3c0f159b19ac8b6bfc98f49e4e2fe13b32a",
        }
        result = project_accepted_baseline_capture(capture)
        self.assertEqual(result["baseline_reference"]["candidate_sha"], capture["candidate_sha"])
        self.assertEqual(result["metrics"]["retry_count"]["value"], 0)
        self.assertEqual(result["metrics"]["retry_count"]["availability"], "available")
        for name, observation in result["metrics"].items():
            if name == "retry_count":
                continue
            if isinstance(observation, dict) and "availability" in observation:
                self.assertEqual(observation["availability"], "unavailable")
        self.assertEqual(result["acceptance_evidence"]["acceptance_status"]["availability"],
                         "unavailable")

    def test_projects_attempt_bound_metrics_and_exact_runner_group_shape(self):
        result = project_attempt_metrics(evidence())
        self.assertEqual(result["identity"], {
            "candidate_sha": "a" * 40, "run_id": "101", "run_attempt": 1,
            "attempt_kind": "first-attempt",
        })
        metrics = result["metrics"]
        self.assertEqual(metrics["queue_wait_seconds"]["value"], 12)
        self.assertEqual(metrics["setup_duration_seconds"]["value"], 0)
        self.assertEqual(metrics["runner_duration_seconds"]["value"], 15)
        self.assertEqual(metrics["execution_group_duration_seconds"]["accounts"]["value"], 6)
        self.assertEqual(metrics["execution_group_duration_seconds"]["shared"]["availability"], "unavailable")
        self.assertEqual(metrics["execution_group_duration_seconds"]["cash"]["availability"], "unavailable")
        self.assertEqual(metrics["backlog_age_seconds"]["value"], 300)
        self.assertEqual(metrics["release_slot_occupancy_snapshot_ratio"]["value"], 0)
        self.assertEqual(metrics["release_slot_occupancy_slot_seconds"]["value"], 120)
        self.assertEqual(metrics["merge_to_acceptance_seconds"]["value"], 240)
        self.assertEqual(metrics["backlog_pending_count"]["value"], 7)
        self.assertEqual(metrics["failure_categories"]["value"], {"assertion": 0, "infrastructure": 0})
        self.assertEqual(metrics["retry_count"]["value"], 0)
        self.assertEqual(metrics["first_attempt_success"]["value"], True)

    def test_unobserved_values_are_unavailable_and_zero_remains_available(self):
        result = project_attempt_metrics({"commit_sha": "b" * 40, "run_id": 8, "run_attempt": 2,
                                         "setup_duration_seconds": 0,
                                         "release_slots": {"occupied": 0, "capacity": 4}})
        self.assertEqual(result["identity"]["attempt_kind"], "retry")
        metrics = result["metrics"]
        self.assertEqual(metrics["setup_duration_seconds"]["availability"], "available")
        self.assertEqual(metrics["setup_duration_seconds"]["value"], 0)
        self.assertEqual(metrics["queue_wait_seconds"]["availability"], "unavailable")
        self.assertEqual(metrics["backlog_age_seconds"]["availability"], "unavailable")
        self.assertEqual(metrics["release_slot_occupancy_snapshot_ratio"]["value"], 0)
        self.assertEqual(metrics["release_slot_occupancy_slot_seconds"]["availability"], "unavailable")
        self.assertEqual(metrics["backlog_pending_count"]["availability"], "unavailable")
        self.assertEqual(metrics["failure_categories"]["availability"], "unavailable")
        self.assertEqual(metrics["merge_to_acceptance_seconds"]["availability"], "unavailable")
        self.assertEqual(result["acceptance_evidence"]["missing_fields"], [
            "acceptance_status", "provider_job_conclusion", "evidence_validation"])

    def test_preserves_explicit_not_established_and_missing_provider_result(self):
        item = evidence()
        item["artifact_evidence"]["acceptance_status"] = "not-established"
        acceptance = project_attempt_metrics(item)["acceptance_evidence"]
        self.assertEqual(acceptance["acceptance_status"]["value"], "not-established")
        self.assertEqual(acceptance["acceptance_status"]["availability"], "available")
        self.assertEqual(acceptance["provider_job_conclusion"]["availability"], "unavailable")
        self.assertEqual(acceptance["evidence_valid"]["value"], True)
        self.assertEqual(acceptance["missing_fields"], ["provider_job_conclusion"])

    def test_attempt_comparison_is_separate_and_does_not_claim_savings(self):
        before = evidence("101", 1)
        after = evidence("202", 2)
        after["queue"]["claimed_at"] = "2026-12-03T09:00:08+05:30"
        after["runner_summary"]["duration_seconds"] = 11
        result = compare_attempt_metrics(before, after)
        self.assertEqual(result["baseline"]["identity"]["run_id"], "101")
        self.assertEqual(result["after"]["identity"]["run_id"], "202")
        comparison = result["comparison"]
        self.assertFalse(comparison["pooled_attempts"])
        self.assertFalse(comparison["savings_claimed"])
        self.assertEqual(comparison["numeric_changes"]["queue_wait_seconds"][
            "change_after_minus_baseline"], -4)
        self.assertEqual(comparison["numeric_changes"]["runner_duration_seconds"][
            "change_after_minus_baseline"], -4)
        self.assertEqual(comparison["execution_group_duration_changes"]["accounts"][
            "change_after_minus_baseline"], 0)
        self.assertEqual(comparison["execution_group_duration_changes"]["shared"]["availability"],
                         "unavailable")
        self.assertEqual(comparison["failure_category_count_changes"]["assertion"], 0)
        self.assertEqual(comparison["first_attempt_success_change"]["availability"], "unavailable")

    def test_comparison_marks_missing_side_instead_of_coercing_to_zero(self):
        before = evidence("101", 1)
        after = {"candidate_sha": "c" * 40, "run_id": "202", "run_attempt": 1}
        result = compare_attempt_metrics(before, after)["comparison"]["numeric_changes"]
        self.assertEqual(result["queue_wait_seconds"], {
            "availability": "unavailable", "change_after_minus_baseline": None,
            "missing_from": ["after"],
        })

    def test_rejects_same_attempt_comparison_and_malformed_measurement_identity(self):
        with self.assertRaisesRegex(ValueError, "distinct run attempts"):
            compare_attempt_metrics(evidence("101", 1), evidence("101", 1))
        with self.assertRaisesRegex(ValueError, "positive integer"):
            project_attempt_metrics({"candidate_sha": "a" * 40, "run_id": "1", "run_attempt": True})

    def test_rejects_negative_elapsed_time_and_impossible_slot_snapshot(self):
        invalid_queue = evidence()
        invalid_queue["queue"]["claimed_at"] = "2026-12-03T08:59:59+05:30"
        with self.assertRaisesRegex(ValueError, "out of order"):
            project_attempt_metrics(invalid_queue)
        invalid_slots = evidence()
        invalid_slots["release_slots"] = {"occupied": 3, "capacity": 2}
        with self.assertRaisesRegex(ValueError, "cannot exceed"):
            project_attempt_metrics(invalid_slots)

    def test_rejects_nested_runner_or_artifact_evidence_from_another_attempt(self):
        wrong_runner = evidence()
        wrong_runner["runner_summary"]["attempt_identity"] = {
            "run_id": "101", "run_attempt": "2", "commit_sha": "a" * 40}
        with self.assertRaisesRegex(ValueError, "runner summary attempt identity"):
            project_attempt_metrics(wrong_runner)
        wrong_artifact = evidence()
        wrong_artifact["artifact_evidence"]["run_id"] = "202"
        wrong_artifact["artifact_evidence"]["run_attempt"] = 1
        wrong_artifact["artifact_evidence"]["commit_sha"] = "a" * 40
        with self.assertRaisesRegex(ValueError, "artifact evidence attempt identity"):
            project_attempt_metrics(wrong_artifact)

    def test_rejects_conflicting_sha_aliases_at_root_and_in_nested_receipts(self):
        root_conflict = evidence()
        root_conflict["commit_sha"] = "b" * 40
        with self.assertRaisesRegex(ValueError, "aliases conflict"):
            project_attempt_metrics(root_conflict)
        nested_conflict = evidence()
        nested_conflict["runner_summary"]["attempt_identity"]["commit_sha"] = "b" * 40
        with self.assertRaisesRegex(ValueError, "aliases conflict"):
            project_attempt_metrics(nested_conflict)
        matching_aliases = evidence()
        matching_aliases["commit_sha"] = "a" * 40
        matching_aliases["runner_summary"]["attempt_identity"]["commit_sha"] = "a" * 40
        matching_aliases["runner_summary"]["attempt_identity"].pop("candidate_sha")
        self.assertEqual(project_attempt_metrics(matching_aliases)["identity"]["candidate_sha"], "a" * 40)

    def test_rejects_partial_or_missing_nested_receipt_identity(self):
        for identity in ({"run_id": "101", "run_attempt": 1},
                         {"run_id": "101", "candidate_sha": "a" * 40}, {}):
            with self.subTest(identity=identity):
                item = evidence()
                item["artifact_evidence"]["attempt_identity"] = identity
                with self.assertRaisesRegex(ValueError, "partial or missing"):
                    project_attempt_metrics(item)

    def test_rejects_duplicate_shard_records_without_double_counting(self):
        item = evidence()
        item["runner_summary"]["groups"][1]["partition"] = 1
        with self.assertRaisesRegex(ValueError, "duplicate runner summary shard"):
            project_attempt_metrics(item)
        item = evidence()
        item["runner_summary"]["groups"][0].pop("partition")
        self.assertEqual(project_attempt_metrics(item)["metrics"][
            "execution_group_duration_seconds"]["accounts"]["availability"], "unavailable")

    def test_projects_retry_history_only_when_every_attempt_is_bound_and_observed(self):
        item = evidence(run_attempt=2)
        item["artifact_evidence"]["provider_job_conclusion"] = "success"
        item["attempt_history"] = [
            {"run_id": "101", "run_attempt": 1, "candidate_sha": "a" * 40, "status": "failure"},
            {"run_id": "101", "run_attempt": 2, "candidate_sha": "a" * 40, "status": "success"},
        ]
        metrics = project_attempt_metrics(item)["metrics"]
        self.assertEqual(metrics["retry_count"]["value"], 1)
        self.assertEqual(metrics["first_attempt_success"]["value"], False)
        item["attempt_history"].pop(0)
        self.assertEqual(project_attempt_metrics(item)["metrics"]["first_attempt_success"]["availability"],
                         "unavailable")

    def test_rejects_duplicate_attempt_history_and_bad_occupancy_intervals(self):
        item = evidence(run_attempt=2)
        row = {"run_id": "101", "run_attempt": 1, "candidate_sha": "a" * 40, "status": "failure"}
        item["attempt_history"] = [row, dict(row),
            {"run_id": "101", "run_attempt": 2, "candidate_sha": "a" * 40, "status": "success"}]
        with self.assertRaisesRegex(ValueError, "duplicate attempt history"):
            project_attempt_metrics(item)
        item = evidence()
        item["release_slots"]["occupancy_intervals"][0]["occupied"] = 5
        with self.assertRaisesRegex(ValueError, "exceeds release slot capacity"):
            project_attempt_metrics(item)

    def test_requires_observed_acceptance_for_merge_duration_and_rejects_bad_counts(self):
        item = evidence()
        item["artifact_evidence"]["acceptance_status"] = "not-established"
        result = project_attempt_metrics(item)["metrics"]["merge_to_acceptance_seconds"]
        self.assertEqual(result["availability"], "unavailable")
        self.assertEqual(result["reason"], "acceptance-not-established")
        item = evidence()
        item["merged_at"] = "2026-12-03T09:03:00+05:30"
        with self.assertRaisesRegex(ValueError, "out of order"):
            project_attempt_metrics(item)
        item = evidence()
        item["backlog"]["pending_count"] = True
        with self.assertRaisesRegex(ValueError, "pending_count"):
            project_attempt_metrics(item)
        item = evidence()
        item["runner_summary"]["failure_categories"] = {"assertion": True}
        with self.assertRaisesRegex(ValueError, "failure categories"):
            project_attempt_metrics(item)

    def test_nonterminal_attempt_outcome_remains_unknown(self):
        item = evidence()
        item["runner_summary"]["status"] = "queued"
        observation = project_attempt_metrics(item)["metrics"]["first_attempt_success"]
        self.assertEqual(observation["availability"], "unavailable")
        self.assertEqual(observation["reason"], "first-attempt-outcome-not-observed")


if __name__ == "__main__":
    unittest.main()
