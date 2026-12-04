from __future__ import annotations

import importlib.machinery
import importlib.util
import json
import sys
import tempfile
import unittest
from contextlib import redirect_stdout
from io import StringIO
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).parent))
import ci482_receipt_acceptance as acceptance

ROOT = Path(__file__).resolve().parents[1]
RUNNER_PATH = ROOT / "scripts/run-ci-phpunit-partitioned.py"
LOADER = importlib.machinery.SourceFileLoader("ci482_runner_fixture", str(RUNNER_PATH))
SPEC = importlib.util.spec_from_loader(LOADER.name, LOADER)
runner = importlib.util.module_from_spec(SPEC)
sys.modules[LOADER.name] = runner
LOADER.exec_module(runner)

RUN_ID = "47183452243"
ATTEMPT = "2"
COMMIT = "ee78d931b7af2af350a49c5086e779da43ef2405"
ARTIFACT = "phpunit-evidence-47183452243-2"


def runner_receipt(*, case_id=None, events=("Finished",), source="Feature/HealthCheckTest.php"):
    """Ask the actual published runner serializer to emit sanitized schema-2 fixtures."""
    with tempfile.TemporaryDirectory(prefix="ci482-runner-receipt-") as temp:
        root = Path(temp)
        app = root / "app"
        source = app / "tests" / source
        source.parent.mkdir(parents=True)
        source.write_text("<?php // synthetic fixture only\n")
        work = root / "attempt"
        work.mkdir()
        case_ids = ((case_id,) if case_id is not None else
                    ("HealthCheckTest::test_health data set #0", "HealthCheckTest::test_health data set #1"))
        item = runner.TestFile(source.resolve(), "Feature", case_ids)
        group = runner.functional_group(item, app)
        matched_groups, tokens = runner.functional_mapping_evidence(item, app)
        mapping = {"rule": "whole-path-name-tokens-v1", "tokens": tokens, "matched_groups": matched_groups}
        inventory = {
            "source_files": 1, "discovered_files": 1, "case_count": len(case_ids),
            "groups": {group: [str(source.resolve())]},
            "files": [{"path": str(source.resolve()), "suite": "Feature", "functional_group": group,
                       "case_count": len(case_ids), "case_ids": list(case_ids), "mapping_evidence": mapping}],
        }
        (work / "phpunit-functional-inventory.json").write_text(json.dumps(inventory))
        outcomes = {identity: list(events) if case_id is not None else ["Finished"] for identity in case_ids}
        partition = runner._partition_record([item], 1, list(case_ids), outcomes, 0, None, 0.02,
                                             work / "events.txt", app_dir=app)
        partition["functional_groups"] = [group]
        partition["functional_group"] = group
        summary = {
            "status": "passed", "exit_code": 0, "attempt_identity": {"run_id": RUN_ID,
                "run_attempt": ATTEMPT, "commit_sha": COMMIT}, "failure_class": None,
            "duration_seconds": 0.03, "cases": len(case_ids), "partitions": 1, "completed_partitions": 1,
            "case_results": {"passed": len(case_ids) if case_id is None else int(events == ("Finished",)), "skipped": 0 if case_id is None else int(events[0] == "Skipped"), "failed": 0, "missing": 0, "invalid": 0,
                             "unexpected": 0}, "groups": [partition],
        }
        (work / "phpunit-run-summary.json").write_text(json.dumps(summary))
        with patch.object(runner, "source_inventory", return_value=[source.resolve()]):
            status = runner._write_artifact_evidence(work, app, RUN_ID, ATTEMPT, COMMIT, "success")
        if status != 0:
            raise AssertionError("runner serializer rejected valid synthetic receipt: " +
                                 repr(json.loads((work / "artifact-evidence.json").read_text()).get("evidence_validation")))
        return json.loads((work / "artifact-evidence.json").read_text())


def setup_failure_receipt(*, cancelled=False):
    with tempfile.TemporaryDirectory(prefix="ci482-runner-setup-") as temp:
        work = Path(temp)
        failure = "cancelled" if cancelled else "infrastructure-or-setup"
        exit_code = 130 if cancelled else 1
        summary = {"status": "failed", "stage": "pre-run-setup", "failure_class": failure,
                   "exit_code": exit_code, "duration_seconds": 0.0, "groups": [], "cases": 0,
                   "partitions": 0, "completed_partitions": 0, "cancellation_observed": cancelled,
                   "case_results": {name: 0 for name in ("passed", "skipped", "failed", "missing", "invalid", "unexpected")},
                   "attempt_identity": {"run_id": RUN_ID, "run_attempt": ATTEMPT, "commit_sha": COMMIT}}
        (work / "phpunit-run-summary.json").write_text(json.dumps(summary))
        status = runner._write_artifact_evidence(work, work / "app", RUN_ID, ATTEMPT, COMMIT,
                                                 "cancelled" if cancelled else "failure")
        if status != 0:
            raise AssertionError("runner serializer rejected valid diagnostic receipt")
        return json.loads((work / "artifact-evidence.json").read_text())


def provider(receipt):
    inventory = receipt["inventory"]
    return {"schema_version": 1, "artifact_name": ARTIFACT, "run_id": RUN_ID,
            "run_attempt": ATTEMPT, "commit_sha": COMMIT,
            "source_totals": [{"path": row["path"], "case_count": row["case_count"],
                               "case_hmacs": [case["hmac_sha256"] for case in row["case_identities"]]}
                              for row in inventory["files"]],
            "total_cases": inventory["case_count"], "identity_scheme": "attempt-hmac-sha256"}


def project_allowlisted_skip(receipt, path, method, events):
    """Project a passing fixture into the runner's sanitized skip allowlist shape."""
    inventory = receipt["inventory"]
    item = inventory["files"][0]
    group = "shared-core-integration"
    item.update(path=path, suite=path.split("/", 1)[0], functional_group=group)
    item["case_identities"][0]["method"] = method
    item["mapping_evidence"] = {"rule": "whole-path-name-tokens-v1", "tokens": [], "matched_groups": []}
    inventory["groups"] = {group: [path]}
    inventory["domain_totals"] = {group: {"file_count": 1, "case_count": inventory["case_count"]}}
    partition = receipt["partitions"][0]
    partition.update(suite=item["suite"], functional_group=group, functional_groups=[group])
    for case, identity in zip(partition["cases"], item["case_identities"]):
        case.update(file=path, suite=item["suite"], functional_group=group,
                    method=identity["method"])
    partition["cases"][0].update(result="skipped", observed_events=events)
    return receipt


class ReceiptAcceptanceTests(unittest.TestCase):
    def check(self, receipt):
        return acceptance.validate_receipt(receipt, run_id=RUN_ID, attempt=ATTEMPT, commit_sha=COMMIT)

    def test_actual_runner_generated_success_receipt_is_consistent_and_privacy_limited(self):
        receipt = runner_receipt()
        self.assertEqual(self.check(receipt), [])
        serialized = json.dumps(receipt)
        self.assertNotIn("data set #0", serialized)
        self.assertNotIn("case-identity.key", serialized)
        self.assertEqual(receipt["acceptance_status"], "not-established")

    def test_identity_attempt_source_and_total_mismatches_fail(self):
        receipt = runner_receipt()
        receipt["run_attempt"] = "1"
        self.assertIn("receipt-attempt-identity-mismatch", self.check(receipt))
        receipt = runner_receipt()
        receipt["inventory"]["source_files"] = 7
        self.assertIn("source-file-totals-mismatch", self.check(receipt))
        receipt = runner_receipt()
        receipt["inventory"]["domain_totals"]["shared-core-integration"]["case_count"] = 9
        self.assertIn("inventory-domain-totals-mismatch", self.check(receipt))
        receipt = runner_receipt()
        receipt["inventory"]["files"].pop()
        self.assertIn("inventory-case-totals-mismatch", self.check(receipt))

    def test_missing_duplicate_and_inconsistent_hmacs_fail_closed(self):
        receipt = runner_receipt()
        receipt["partitions"][0]["cases"].pop()
        self.assertIn("inventory-observed-hmac-set-mismatch", self.check(receipt))
        receipt = runner_receipt()
        receipt["partitions"][0]["cases"][1]["case_identity_hmac_sha256"] = receipt["partitions"][0]["cases"][0]["case_identity_hmac_sha256"]
        errors = self.check(receipt)
        self.assertIn("duplicate-observed-hmac", errors)
        self.assertIn("inventory-observed-hmac-set-mismatch", errors)
        receipt = runner_receipt()
        receipt["inventory"]["files"][0]["case_identities"][1]["hmac_sha256"] = "0" * 64
        self.assertIn("case-hmac-source-mismatch", self.check(receipt))
        receipt = runner_receipt()
        receipt["inventory"]["files"][0]["case_identities"][1]["hmac_sha256"] = receipt["inventory"]["files"][0]["case_identities"][0]["hmac_sha256"]
        self.assertIn("duplicate-inventory-hmac", self.check(receipt))

    def test_only_exact_optional_skip_projections_and_both_phpunit_sequences_are_accepted(self):
        vite = runner_receipt()
        ml = runner_receipt()
        vite = project_allowlisted_skip(vite, "Unit/ViteAssetPathTest.php",
            "test_vite_entry_urls_are_root_relative_for_subdirectory_deploy", ["Skipped", "Finished"])
        ml = project_allowlisted_skip(ml, "Feature/V8/MlBoundedTrainingCampaignTest.php",
            "test_real_adapter_campaign_completes_each_horizon_with_persisted_evidence", ["Skipped"])
        self.assertEqual(self.check(vite), [])
        self.assertEqual(self.check(ml), [])
        arbitrary = project_allowlisted_skip(runner_receipt(), "Feature/HealthCheckTest.php",
                                             "test_health", ["Skipped"])
        self.assertIn("optional-skip-case-not-allowlisted", self.check(arbitrary))

    def test_contradictory_case_and_attempt_summaries_fail_closed(self):
        receipt = runner_receipt()
        receipt["partitions"][0]["cases"][0]["result"] = "missing"
        self.assertIn("missing-case-has-events", self.check(receipt))
        receipt = runner_receipt()
        receipt["partitions"][0]["cases"][0]["method"] = "test_other"
        self.assertIn("case-method-source-mismatch", self.check(receipt))
        receipt = runner_receipt()
        receipt["failure_class"] = "assertion"
        self.assertIn("passed-receipt-has-failure-class", self.check(receipt))

    def test_unallowlisted_fields_raw_data_and_malformed_privacy_projection_fail(self):
        receipt = runner_receipt()
        receipt["private_dataset_name"] = "SYNTHETIC_PRIVATE_MARKER"
        self.assertIn("receipt-unknown-fields", self.check(receipt))
        receipt = runner_receipt()
        receipt["partitions"][0]["cases"][0]["provider_label"] = "SYNTHETIC_PRIVATE_MARKER"
        self.assertIn("case-evidence-unknown-fields", self.check(receipt))
        receipt = runner_receipt()
        receipt["evidence_validation"]["errors"] = ["SYNTHETIC_PRIVATE_MARKER"]
        self.assertIn("unsafe-evidence-validation-error", self.check(receipt))
        receipt = runner_receipt()
        receipt["evidence_validation"]["errors"] = ["SYNTHETIC_PRIVATE_MARKER"]
        self.assertIn("unsafe-evidence-validation-error", self.check(receipt))
        receipt = runner_receipt()
        receipt["inventory"]["files"][0]["case_identities"][0]["method"] = "test_raw_label secret"
        self.assertIn("unsafe-method", self.check(receipt))
        receipt = runner_receipt()
        receipt["partitions"][0]["cases"][1]["file"] = "/tmp/private/Test.php"
        self.assertIn("case-source-not-in-inventory", self.check(receipt))

    def test_real_runner_setup_failure_and_cancellation_receipts_are_accepted_as_failed(self):
        for receipt in (setup_failure_receipt(), setup_failure_receipt(cancelled=True)):
            self.assertEqual(self.check(receipt), [])
            self.assertEqual(receipt["status"], "failed")
        receipt = setup_failure_receipt()
        receipt["stage"] = None
        self.assertIn("source-file-totals-missing", self.check(receipt))
        receipt = setup_failure_receipt()
        receipt["inventory"].update(source_files=0, discovered_files=0, case_count=0)
        self.assertIn("empty-case-inventory", self.check(receipt))

    def test_provider_metadata_checks_identity_totals_and_hmac_set_but_not_provenance(self):
        receipt = runner_receipt()
        metadata = provider(receipt)
        self.assertEqual(acceptance.validate_provider_metadata(metadata, receipt, run_id=RUN_ID,
            attempt=ATTEMPT, commit_sha=COMMIT, artifact_name=ARTIFACT), [])
        totals_only = provider(receipt)
        totals_only.pop("identity_scheme")
        for row in totals_only["source_totals"]:
            row.pop("case_hmacs")
        self.assertEqual(acceptance.validate_provider_metadata(totals_only, receipt, run_id=RUN_ID,
            attempt=ATTEMPT, commit_sha=COMMIT, artifact_name=ARTIFACT), [])
        metadata["run_attempt"] = "1"
        errors = acceptance.validate_provider_metadata(metadata, receipt, run_id=RUN_ID,
            attempt=ATTEMPT, commit_sha=COMMIT, artifact_name=ARTIFACT)
        self.assertIn("provider-metadata-attempt-identity-mismatch", errors)
        metadata = provider(receipt)
        metadata["source_totals"][0]["case_count"] += 1
        self.assertIn("provider-source-totals-mismatch", acceptance.validate_provider_metadata(
            metadata, receipt, run_id=RUN_ID, attempt=ATTEMPT, commit_sha=COMMIT, artifact_name=ARTIFACT))
        metadata = provider(receipt)
        metadata["source_totals"][0]["case_hmacs"].append(metadata["source_totals"][0]["case_hmacs"][0])
        self.assertIn("provider-duplicate-hmac", acceptance.validate_provider_metadata(
            metadata, receipt, run_id=RUN_ID, attempt=ATTEMPT, commit_sha=COMMIT, artifact_name=ARTIFACT))
        metadata = provider(receipt)
        metadata["identity_scheme"] = "unrecognized"
        self.assertIn("provider-identity-scheme-mismatch", acceptance.validate_provider_metadata(
            metadata, receipt, run_id=RUN_ID, attempt=ATTEMPT, commit_sha=COMMIT, artifact_name=ARTIFACT))
        metadata = provider(receipt)
        metadata["schema_version"] = True
        self.assertIn("provider-metadata-attempt-identity-mismatch", acceptance.validate_provider_metadata(
            metadata, receipt, run_id=RUN_ID, attempt=ATTEMPT, commit_sha=COMMIT, artifact_name=ARTIFACT))

    def test_cli_success_with_provider_metadata_reports_consistency(self):
        receipt = runner_receipt()
        metadata = provider(receipt)
        with tempfile.TemporaryDirectory(prefix="ci482-acceptance-cli-") as temp:
            receipt_path = Path(temp) / "receipt.json"
            metadata_path = Path(temp) / "provider.json"
            receipt_path.write_text(json.dumps(receipt), encoding="utf-8")
            metadata_path.write_text(json.dumps(metadata), encoding="utf-8")
            output = StringIO()
            with redirect_stdout(output):
                code = acceptance.main([str(receipt_path), "--run-id", RUN_ID, "--attempt", ATTEMPT,
                    "--commit", COMMIT, "--provider-metadata", str(metadata_path),
                    "--artifact-name", ARTIFACT])
        self.assertEqual(code, 0)
        self.assertIn("HMAC consistent", output.getvalue())

    def test_malformed_receipt_json_and_boolean_numeric_edge_cases_are_not_green(self):
        receipt = runner_receipt()
        receipt["cases"] = True
        self.assertIn("invalid-case-total", self.check(receipt))
        receipt = runner_receipt()
        receipt["evidence_validation"]["valid"] = False
        self.assertIn("runner-receipt-reports-invalid-evidence", self.check(receipt))
        receipt = runner_receipt()
        receipt["status"] = []
        self.assertIn("malformed-receipt-value", self.check(receipt))
        receipt = runner_receipt()
        receipt["partitions"][0]["partition"] = True
        self.assertIn("partition-identity-or-suite-mismatch", self.check(receipt))
        receipt = runner_receipt()
        receipt["duration_seconds"] = float("nan")
        self.assertIn("invalid-duration", self.check(receipt))
        with tempfile.TemporaryDirectory(prefix="ci482-malformed-json-") as temp:
            invalid = Path(temp) / "receipt.json"
            invalid.write_text("{not-json", encoding="utf-8")
            with self.assertRaises(json.JSONDecodeError):
                acceptance._read_json(invalid)


if __name__ == "__main__":
    unittest.main()
