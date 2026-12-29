from __future__ import annotations

import copy
import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))
import ci482_artifact_reconcile as seam


COMMIT = "15e6ab6ad10f7600d127b3968c7b0b9a954ce2d2"
ARTIFACT_NAME = "phpunit-evidence-7001-2"
SOURCES = {"app/tests/Feature/KiteCurrentAccountEvidenceCommandTest.php": "a" * 64}


def fixture():
    inventory = {
        "schema_version": 1,
        "commit_sha": COMMIT,
        "sources": [{
            "path": "app/tests/Feature/KiteCurrentAccountEvidenceCommandTest.php",
            "sha256": "a" * 64,
            "cases": [
                {"identity": "case-hmac-01", "method": "test_provider_timeout_is_classified"},
                {"identity": "case-hmac-02", "method": "test_provider_identity_is_redacted"},
            ],
        }],
    }
    inventory["inventory_sha256"] = seam.canonical_digest(inventory)
    artifact = {
        "artifact_name": ARTIFACT_NAME,
        "attempt_identity": {"run_id": "7001", "run_attempt": "2", "commit_sha": COMMIT},
        "inventory_sha256": inventory["inventory_sha256"],
        "outcome": "passed",
        "exit_code": 0,
        "case_results": [
            {"identity": "case-hmac-01", "source": inventory["sources"][0]["path"],
             "method": "test_provider_timeout_is_classified", "status": "passed"},
            {"identity": "case-hmac-02", "source": inventory["sources"][0]["path"],
             "method": "test_provider_identity_is_redacted", "status": "passed"},
        ],
    }
    artifact["artifact_id"] = seam.canonical_digest(artifact)
    return inventory, artifact


def reseal(artifact):
    artifact.pop("artifact_id", None)
    artifact["artifact_id"] = seam.canonical_digest(artifact)


class SyntheticArtifactReconciliationTests(unittest.TestCase):
    def check(self, inventory, artifact):
        return seam.reconcile(inventory, artifact, expected_commit=COMMIT,
                              expected_run_id="7001", expected_attempt="2",
                              expected_artifact_name=ARTIFACT_NAME, expected_sources=SOURCES)

    def test_complete_expanded_inventory_and_attempt_bound_artifact_pass(self):
        inventory, artifact = fixture()
        self.assertEqual(self.check(inventory, artifact), [])

    def test_missing_duplicate_and_unknown_expanded_case_evidence_fail(self):
        inventory, artifact = fixture()
        artifact["case_results"].pop()
        reseal(artifact)
        self.assertIn("missing-expanded-cases", self.check(inventory, artifact))

        inventory, artifact = fixture()
        artifact["case_results"].append(copy.deepcopy(artifact["case_results"][0]))
        reseal(artifact)
        self.assertIn("duplicate-observed-case", self.check(inventory, artifact))

        inventory, artifact = fixture()
        artifact["case_results"].append({"identity": "foreign-case", "source": inventory["sources"][0]["path"],
                                         "method": "test_foreign", "status": "passed"})
        reseal(artifact)
        self.assertIn("unknown-observed-case", self.check(inventory, artifact))

    def test_duplicate_inventory_identity_and_source_mismatch_fail(self):
        inventory, artifact = fixture()
        inventory["sources"][0]["cases"].append(copy.deepcopy(inventory["sources"][0]["cases"][0]))
        inventory["inventory_sha256"] = seam.canonical_digest({k: v for k, v in inventory.items() if k != "inventory_sha256"})
        artifact["inventory_sha256"] = inventory["inventory_sha256"]
        reseal(artifact)
        self.assertIn("duplicate-inventory-case", self.check(inventory, artifact))

        inventory, artifact = fixture()
        inventory["sources"][0]["sha256"] = "b" * 64
        inventory["inventory_sha256"] = seam.canonical_digest(
            {k: v for k, v in inventory.items() if k != "inventory_sha256"})
        artifact["inventory_sha256"] = inventory["inventory_sha256"]
        reseal(artifact)
        self.assertIn("exact-source-inventory-mismatch", self.check(inventory, artifact))

        inventory, artifact = fixture()
        artifact["case_results"][0]["source"] = "app/tests/Unit/UnknownTest.php"
        reseal(artifact)
        self.assertIn("case-source-or-method-mismatch", self.check(inventory, artifact))

    def test_cross_attempt_commit_inventory_and_artifact_replay_fail(self):
        inventory, artifact = fixture()
        artifact["attempt_identity"]["run_attempt"] = "1"
        reseal(artifact)
        self.assertIn("artifact-attempt-identity-mismatch", self.check(inventory, artifact))

        inventory, artifact = fixture()
        artifact["attempt_identity"]["commit_sha"] = "0" * 40
        reseal(artifact)
        self.assertIn("artifact-attempt-identity-mismatch", self.check(inventory, artifact))

        inventory, artifact = fixture()
        artifact["artifact_name"] = "phpunit-evidence-7001-1"
        reseal(artifact)
        self.assertIn("artifact-name-mismatch", self.check(inventory, artifact))

        inventory, artifact = fixture()
        artifact["outcome"] = "failed"  # stale artifact ID also detects mutation/replay
        self.assertIn("artifact-id-mismatch", self.check(inventory, artifact))

    def test_failure_and_cancellation_evidence_cannot_be_reported_green(self):
        inventory, artifact = fixture()
        artifact["case_results"][1]["status"] = "failed"
        artifact["case_results"][1]["failure_class"] = "assertion"
        artifact["outcome"] = "failed"
        artifact["exit_code"] = 1
        reseal(artifact)
        self.assertEqual(self.check(inventory, artifact), [])

        inventory, artifact = fixture()
        artifact["case_results"][1]["status"] = "failed"
        artifact["case_results"][1]["failure_class"] = "assertion"
        reseal(artifact)
        self.assertIn("green-outcome-with-failure-or-incomplete-cases", self.check(inventory, artifact))

        inventory, artifact = fixture()
        artifact["case_results"][1]["status"] = "cancelled"
        artifact["case_results"][0]["status"] = "not-run"
        artifact["outcome"] = "cancelled"
        artifact["exit_code"] = 130
        reseal(artifact)
        self.assertEqual(self.check(inventory, artifact), [])
        artifact["outcome"] = "passed"
        artifact["exit_code"] = 0
        reseal(artifact)
        self.assertIn("green-outcome-with-failure-or-incomplete-cases", self.check(inventory, artifact))

    def test_nonpassing_outcomes_require_an_integer_exit_code(self):
        for outcome, statuses in (("failed", ("passed", "failed")),
                                  ("cancelled", ("cancelled", "not-run"))):
            for invalid_exit_code in (None, "1", True):
                inventory, artifact = fixture()
                artifact["case_results"][0]["status"] = statuses[0]
                artifact["case_results"][1]["status"] = statuses[1]
                if outcome == "failed":
                    artifact["case_results"][1]["failure_class"] = "assertion"
                artifact["outcome"] = outcome
                if invalid_exit_code is not None:
                    artifact["exit_code"] = invalid_exit_code
                else:
                    artifact.pop("exit_code")
                reseal(artifact)
                with self.subTest(outcome=outcome, exit_code=invalid_exit_code):
                    self.assertIn("invalid-attempt-exit-code", self.check(inventory, artifact))

        inventory, artifact = fixture()
        artifact["case_results"][1]["status"] = "failed"
        artifact["case_results"][1]["failure_class"] = "assertion"
        artifact["outcome"] = "failed"
        artifact["exit_code"] = 1
        reseal(artifact)
        self.assertEqual(self.check(inventory, artifact), [])


if __name__ == "__main__":
    unittest.main()
