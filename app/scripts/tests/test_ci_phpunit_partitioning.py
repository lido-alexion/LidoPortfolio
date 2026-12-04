"""Regression coverage for exact PHPUnit inventory partitioning."""

from collections import Counter
from pathlib import Path
import contextlib
import io
import importlib.util
import sys
import subprocess
import tempfile
import unittest
from types import SimpleNamespace
from unittest.mock import patch
import xml.etree.ElementTree as ET

partitioner_path = Path(__file__).resolve().parents[3] / "scripts/run-ci-phpunit-partitioned.py"
partitioner_spec = importlib.util.spec_from_file_location("run_ci_phpunit_partitioned", partitioner_path)
assert partitioner_spec is not None and partitioner_spec.loader is not None
partitioner = importlib.util.module_from_spec(partitioner_spec)
sys.modules[partitioner_spec.name] = partitioner
partitioner_spec.loader.exec_module(partitioner)
PHPUNIT_NAMESPACE = partitioner.PHPUNIT_NAMESPACE
TestFile = partitioner.TestFile
_run_batch = partitioner._run_batch
case_outcomes = partitioner.case_outcomes
load_inventory = partitioner.load_inventory
partition_inventory = partitioner.partition_inventory
run_partitioned = partitioner.run_partitioned
run_inventory = partitioner._run_inventory
validate_functional_inventory = partitioner.validate_functional_inventory
validate_source_inventory = partitioner.validate_source_inventory
validate_case_outcomes = partitioner.validate_case_outcomes
source_inventory = partitioner.source_inventory


class PhpunitPartitioningTests(unittest.TestCase):
    def make_test_file(self, root: Path, suite: str, name: str, case_ids: list[str]) -> TestFile:
        path = root / suite / f"{name}Test.php"
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text("<?php // inventory fixture\n")
        app_dir = root.parent
        config = app_dir / "phpunit.xml"
        if not config.exists():
            config.write_text('<phpunit><testsuites><testsuite name="Unit"><directory>tests/Unit</directory>'
                              '</testsuite><testsuite name="Feature"><directory>tests/Feature</directory>'
                              '</testsuite></testsuites></phpunit>')
        return TestFile(path, suite, tuple(case_ids))

    def test_uploaded_method_projection_rejects_malformed_case_identity_suffixes(self):
        self.assertEqual(partitioner._safe_case_method("Tests\\Feature\\ProviderTest::test_row"), "test_row")
        self.assertEqual(partitioner._safe_case_method(
            "Tests\\Feature\\ProviderTest::test_row with data set SYNTHETIC_PRIVATE_MARKER"), "test_row")
        self.assertEqual(partitioner._safe_case_method(
            "Tests\\Feature\\ProviderTest::test_row SYNTHETIC_PRIVATE_MARKER"), "test_row")
        self.assertIsNone(partitioner._safe_case_method(
            "Tests\\Feature\\ProviderTest::malformed-method SYNTHETIC_PRIVATE_MARKER"))
        self.assertIsNone(partitioner._safe_case_method("malformed SYNTHETIC_PRIVATE_MARKER"))

    def write_inventory(self, path: Path, files: list[TestFile]) -> None:
        root = ET.Element(f"{{{PHPUNIT_NAMESPACE}}}testSuite")
        tests = ET.SubElement(root, f"{{{PHPUNIT_NAMESPACE}}}tests")
        for index, test_file in enumerate(files):
            test_class = ET.SubElement(
                tests,
                f"{{{PHPUNIT_NAMESPACE}}}testClass",
                {"name": f"Tests\\{test_file.suite}\\Fixture{index}Test", "file": str(test_file.path)},
            )
            for case_id in test_file.case_ids:
                name = case_id.split("::", 1)[1].split("#", 1)[0]
                ET.SubElement(test_class, f"{{{PHPUNIT_NAMESPACE}}}testMethod", {"id": case_id, "name": name})
        ET.ElementTree(root).write(path, encoding="utf-8", xml_declaration=True)

    def inventory_row(self, item: TestFile) -> dict:
        matches, tokens = partitioner.functional_mapping_evidence(item, item.path.parents[2])
        return {"path": str(item.path), "suite": item.suite,
                "functional_group": partitioner.functional_group(item, item.path.parents[2]),
                "mapping_evidence": {"rule": "whole-path-name-tokens-v1", "tokens": tokens,
                                     "matched_groups": matches},
                "case_count": len(item.case_ids), "case_ids": list(item.case_ids)}

    def test_inventory_expands_provider_cases_and_partitions_whole_files_in_order(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            tests = app / "tests"
            files = [
                self.make_test_file(tests, "Unit", "First", ["Tests\\Unit\\FirstTest::test_data#0", "Tests\\Unit\\FirstTest::test_data#1"]),
                self.make_test_file(tests, "Unit", "Second", [f"Tests\\Unit\\SecondTest::test_{n}" for n in range(2)]),
                self.make_test_file(tests, "Feature", "Third", [f"Tests\\Feature\\ThirdTest::test_{n}" for n in range(2)]),
            ]
            inventory_path = root / "inventory.xml"
            self.write_inventory(inventory_path, files)

            inventory = load_inventory(inventory_path, app)
            batches = partition_inventory(inventory, max_cases=3)

            self.assertEqual([item.path for item in inventory], [item.path for item in files])
            self.assertEqual([sum(len(item.case_ids) for item in batch) for batch in batches], [2, 2, 2])
            self.assertEqual([batch[0].suite for batch in batches], ["Unit", "Unit", "Feature"])
            actual_ids = [case_id for batch in batches for item in batch for case_id in item.case_ids]
            expected_ids = [case_id for item in files for case_id in item.case_ids]
            self.assertEqual(Counter(actual_ids), Counter(expected_ids))

    def test_partition_failure_collects_later_batches_and_preserves_phpunit_status(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            tests = root / "app" / "tests"
            unit_files = [
                self.make_test_file(tests, "Unit", f"Test{index}", [f"Tests\\Unit\\Test{index}::test_{case}" for case in range(151)])
                for index in range(3)
            ]
            feature_file = self.make_test_file(tests, "Feature", "Feature", ["Tests\\Feature\\FeatureTest::test_case"])
            files = [*unit_files, feature_file]
            calls = []

            def fake_run(command, cwd, check, **kwargs):
                calls.append(command)
                if "--log-events-text" in command:
                    event_path = Path(command[command.index("--log-events-text") + 1])
                if len(calls) == 1:
                    event_path.write_text("Test Prepared (intentional-diagnostic-failure)\n")
                    return SimpleNamespace(returncode=2, stdout="assert output", stderr="bounded diagnostic")
                start = command.index("phpunit.xml") + 1
                end = command.index("--log-events-text")
                selected = set(command[start:end])
                ids = [case_id for item in files if str(item.path) in selected for case_id in item.case_ids]
                event_path.write_text("".join(f"Test Finished ({case_id})\n" for case_id in ids))
                return SimpleNamespace(returncode=0, stdout=None, stderr=None)

            run_dir = root / "run"
            run_dir.mkdir()
            with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
                status = run_partitioned(files, root / "app", run_dir, run=fake_run, time_binary="fake-time")

            self.assertEqual(status, 2)
            self.assertEqual(len(calls), 4)
            self.assertTrue((run_dir / "phpunit-run-summary.json").is_file())
            self.assertTrue((run_dir / "phpunit-events-001.txt").is_file())
            import json
            summary = json.loads((run_dir / "phpunit-run-summary.json").read_text())
            self.assertEqual(summary["groups"][0]["failure_class"], "infrastructure-or-setup")
            self.assertEqual(summary["groups"][0]["duration_seconds"] >= 0, True)
            self.assertEqual(summary["groups"][0]["cases"][0]["result"], "missing")
            self.assertIn("bounded diagnostic", (run_dir / "phpunit-events-001.diagnostics.txt").read_text())
            for command in calls:
                self.assertIn("memory_limit=512M", command)
                self.assertIn("--log-events-text", command)

    def test_functional_inventory_assigns_every_case_file_and_unknowns_broaden(self):
        with tempfile.TemporaryDirectory() as temporary:
            tests = Path(temporary) / "app" / "tests"
            auth = self.make_test_file(tests, "Feature", "AuthLogin", ["Tests\\Feature\\AuthLogin::test_ok"])
            unknown = self.make_test_file(tests, "Unit", "NovelThing", ["Tests\\Unit\\NovelThing::test_ok"])
            groups = validate_functional_inventory([auth, unknown])
            self.assertEqual(sum(map(len, groups.values())), 2)
            self.assertIn(str(auth.path), groups["accounts-authentication"])
            self.assertIn(str(unknown.path), groups["shared-core-integration"])
            # Whole tokens prevent accidental substring routing (e.g. `ai` in `mail`).
            mail = self.make_test_file(tests, "Unit", "MailTransport", ["Tests\\Unit\\MailTransport::test_send"])
            self.assertEqual(partitioner.functional_group(mail), "shared-core-integration")
            noisy_root = Path(temporary) / "cash-auth-workspace"
            unrelated = self.make_test_file(noisy_root / "app" / "tests", "Unit", "NovelThing",
                                            ["Tests\\Unit\\NovelThing::test_ok"])
            self.assertEqual(partitioner.functional_group(unrelated, noisy_root / "app"),
                             "shared-core-integration")
            with self.assertRaisesRegex(ValueError, "zero-case"):
                validate_functional_inventory([TestFile(unknown.path, "Unit", ())])
            repeated = TestFile(unknown.path, "Unit", ("Tests\\Unit\\NovelThing::test_ok",) * 2)
            with self.assertRaisesRegex(ValueError, "duplicate case"):
                validate_functional_inventory([repeated])

    def test_mixed_partition_reports_shared_domain_and_explicit_case_file_identity(self):
        import json
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            auth = self.make_test_file(app / "tests", "Unit", "AuthSession",
                                       ["Tests\\Unit\\AuthSession::test_auth"])
            strategy = self.make_test_file(app / "tests", "Unit", "StrategyBacktest",
                                           ["Tests\\Unit\\StrategyBacktest::test_strategy"])

            def fake_run(command, **kwargs):
                event_path = Path(command[command.index("--log-events-text") + 1])
                event_path.write_text("".join(f"Test Finished ({case})\n"
                                               for item in (auth, strategy) for case in item.case_ids))
                return SimpleNamespace(returncode=0, stdout="", stderr="")

            work = root / "work"
            with contextlib.redirect_stdout(io.StringIO()):
                self.assertEqual(run_partitioned([auth, strategy], app, work, run=fake_run,
                                                 time_binary="fake-time", keep_evidence=True), 0)
            record = json.loads((work / "phpunit-run-summary.json").read_text())["groups"][0]
            self.assertEqual(record["functional_group"], "shared-core-integration")
            self.assertEqual(record["functional_groups"], ["accounts-authentication", "strategies-screeners-artifacts"])
            self.assertEqual([(case["file"], case["functional_group"]) for case in record["cases"]], [
                (str(auth.path), "accounts-authentication"),
                (str(strategy.path), "strategies-screeners-artifacts"),
            ])

    def test_source_inventory_must_match_all_phpunit_test_sources(self):
        with tempfile.TemporaryDirectory() as temporary:
            app = Path(temporary) / "app"
            discovered = self.make_test_file(app / "tests", "Unit", "Discovered",
                                             ["Tests\\Unit\\Discovered::test_ok"])
            self.make_test_file(app / "tests", "Feature", "Omitted",
                                ["Tests\\Feature\\Omitted::test_ok"])
            (app / "phpunit.xml").write_text("""<phpunit><testsuites>
                <testsuite name="Unit"><directory>tests/Unit</directory></testsuite>
                <testsuite name="Feature"><directory>tests/Feature</directory></testsuite>
                </testsuites></phpunit>""")
            with self.assertRaisesRegex(ValueError, "undiscovered=\\["):
                validate_source_inventory([discovered], app)
            complete = [discovered, TestFile(app / "tests/Feature/OmittedTest.php", "Feature",
                                             ("Tests\\Feature\\Omitted::test_ok",))]
            evidence = validate_source_inventory(complete, app)
            self.assertEqual(evidence["source_files"], 2)
            self.assertEqual(evidence["discovered_files"], 2)
            self.assertIn("unverified", evidence["semantic_accuracy"])

    def test_kite_suite_files_are_mandatory_but_worker_only_support_entrypoints_are_not_phpunit_inventory(self):
        with tempfile.TemporaryDirectory() as temporary:
            app = Path(temporary) / "app"
            unit = self.make_test_file(app / "tests", "Unit", "KiteNewPolicy",
                                       ["Tests\\Unit\\KiteNewPolicy::test_policy"])
            feature = self.make_test_file(app / "tests", "Feature", "KiteNewFlow",
                                          ["Tests\\Feature\\KiteNewFlow::test_flow"])
            support = app / "tests/Support"
            support.mkdir(parents=True)
            for entrypoint in ("KiteIntentVisibilityWorkerTest.php", "KiteReservationWorkerTest.php"):
                (support / entrypoint).write_text("<?php // worker-only entrypoint\\n")
            (app / "phpunit.xml").write_text("""<phpunit><testsuites>
                <testsuite name="Unit"><directory>tests/Unit</directory></testsuite>
                <testsuite name="Feature"><directory>tests/Feature</directory></testsuite>
                </testsuites></phpunit>""")

            inventory = source_inventory(app)
            self.assertEqual(inventory, sorted([unit.path.resolve(), feature.path.resolve()]))
            self.assertEqual(validate_source_inventory([unit, feature], app)["source_files"], 2)
            self.assertFalse(any(path.parent.name == "Support" for path in inventory))

    def test_global_cancellation_does_not_start_later_batches(self):
        import json
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            unit = self.make_test_file(app / "tests", "Unit", "UnitOne", ["Tests\\Unit\\UnitOne::test_ok"])
            feature = self.make_test_file(app / "tests", "Feature", "FeatureOne",
                                          ["Tests\\Feature\\FeatureOne::test_ok"])
            calls = []

            def cancel(*args, **kwargs):
                calls.append(args[0])
                raise KeyboardInterrupt()

            work = root / "work"
            with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
                self.assertEqual(run_partitioned([unit, feature], app, work, run=cancel,
                                                 time_binary="fake-time", keep_evidence=True), 130)
            self.assertEqual(len(calls), 1)
            summary = json.loads((work / "phpunit-run-summary.json").read_text())
            self.assertEqual(summary["completed_partitions"], 1)
            self.assertEqual(summary["groups"][1]["failure_class"], "not-run-after-global-cancellation")

    def test_hosted_artifact_evidence_hashes_case_ids_and_binds_attempt(self):
        import json
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            item = self.make_test_file(app / "tests", "Feature", "Provider",
                                       ["Tests\\Feature\\Provider::test_case with secret-value"])
            work = root / "work"
            work.mkdir()
            (work / "phpunit-functional-inventory.json").write_text(json.dumps({"files": [
                self.inventory_row(item)],
                "source_files": 1, "discovered_files": 1, "case_count": 1,
                "groups": {"shared-core-integration": [str(item.path)]}}))
            (work / "phpunit-run-summary.json").write_text(json.dumps({"status": "passed", "exit_code": 0, "cases": 1,
                "partitions": 1, "completed_partitions": 1,
                "case_results": {"passed": 1, "skipped": 0, "failed": 0, "missing": 0,
                                 "invalid": 0, "unexpected": 0},
                "attempt_identity": {"run_id": "1234", "run_attempt": "2", "commit_sha": "a" * 40},
                "groups": [{"partition": 1, "suite": "Feature", "exit_code": 0, "status": "passed",
                    "expected_cases": 1, "observed_cases": 1, "functional_group": "shared-core-integration",
                    "functional_groups": ["shared-core-integration"], "cases": [{"case_id": item.case_ids[0],
                    "file": str(item.path), "functional_group": "shared-core-integration", "expected": True,
                    "observed_events": ["Finished"], "result": "passed", "duration_seconds": None}]}]}))
            self.assertEqual(partitioner._write_artifact_evidence(
                work, app, "1234", "2", "a" * 40,
                pre_upload_backend_status="success"), 0)
            artifact = (work / "artifact-evidence.json").read_text()
            payload = json.loads(artifact)
            self.assertEqual(payload["pre_upload_backend_status"], "success")
            self.assertEqual(payload["runner_status"], "passed")
            self.assertEqual(payload["runner_backend_status_relation"], "matches")
            self.assertIsNone(payload["provider_job_conclusion"])
            self.assertEqual((payload["run_id"], payload["run_attempt"], payload["commit_sha"]),
                             ("1234", "2", "a" * 40))
            self.assertNotIn("secret-value", artifact)
            self.assertNotIn(str(root), artifact)
            self.assertIn("case_identities", artifact)
            self.assertIn('"method": "test_case"', artifact)
            self.assertNotIn("case-identity.key", artifact)
            summary = json.loads((work / "phpunit-run-summary.json").read_text())
            summary["groups"][0]["cases"][0]["case_id"] = "Tests\\Feature\\Provider::tampered"
            (work / "phpunit-run-summary.json").write_text(json.dumps(summary))
            self.assertEqual(partitioner._write_artifact_evidence(work, app, "1234", "2", "a" * 40), 1)
            tampered = json.loads((work / "artifact-evidence.json").read_text())
            self.assertEqual(tampered["status"], "failed")
            self.assertIn("summary-inventory-case-hash-mismatch", tampered["evidence_validation"]["errors"])

    def test_review_inventory_reconciles_mixed_domains_files_cases_and_case_hashes(self):
        import json
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            tests = app / "tests"
            auth = self.make_test_file(tests, "Feature", "AuthLogin", [
                "Tests\\Feature\\AuthLoginTest::test_login with private-dataset-value"])
            portfolio = self.make_test_file(tests, "Feature", "PortfolioHistory", [
                "Tests\\Feature\\PortfolioHistoryTest::test_history"])
            files = [auth, portfolio]
            source_inventory = validate_source_inventory(files, app)
            expected = [case for item in files for case in item.case_ids]
            events = {case: ["Finished"] for case in expected}
            partition = partitioner._partition_record(
                files, 1, expected, events, 0, None, 0.01, root / "events.txt", app_dir=app)
            partition["functional_groups"] = sorted({partitioner.functional_group(item, app) for item in files})
            partition["functional_group"] = "shared-core-integration"
            work = root / "work"
            work.mkdir()
            (work / "phpunit-functional-inventory.json").write_text(json.dumps(source_inventory))
            (work / "phpunit-run-summary.json").write_text(json.dumps({
                "status": "passed", "exit_code": 0, "cases": 2, "partitions": 1,
                "completed_partitions": 1,
                "case_results": {"passed": 2, "skipped": 0, "failed": 0, "missing": 0,
                                 "invalid": 0, "unexpected": 0},
                "attempt_identity": {"run_id": "1234", "run_attempt": "1", "commit_sha": "a" * 40},
                "groups": [partition]}))
            self.assertEqual(partitioner._write_artifact_evidence(work, app, "1234", "1", "a" * 40), 0)
            artifact_text = (work / "artifact-evidence.json").read_text()
            artifact = json.loads(artifact_text)
            inventory = artifact["inventory"]
            self.assertEqual(inventory["source_files"], 2)
            self.assertEqual(inventory["discovered_files"], 2)
            self.assertEqual(inventory["case_count"], 2)
            self.assertEqual(inventory["domain_totals"]["accounts-authentication"],
                             {"file_count": 1, "case_count": 1})
            self.assertEqual(inventory["domain_totals"]["portfolios-holdings-transactions"],
                             {"file_count": 1, "case_count": 1})
            self.assertEqual({item["path"] for item in inventory["files"]},
                             {"Feature/AuthLoginTest.php", "Feature/PortfolioHistoryTest.php"})
            self.assertEqual({identity["hmac_sha256"] for item in inventory["files"]
                              for identity in item["case_identities"]},
                             {partitioner._case_identity_digest(partitioner._case_identity_key(work), case)
                              for case in expected})
            self.assertEqual({identity["method"] for item in inventory["files"]
                              for identity in item["case_identities"]}, {"test_login", "test_history"})
            other_attempt = root / "other-attempt"
            other_attempt.mkdir()
            self.assertNotEqual(partitioner._case_identity_digest(partitioner._case_identity_key(other_attempt), expected[0]),
                                partitioner._case_identity_digest(partitioner._case_identity_key(work), expected[0]))
            self.assertNotIn("private-dataset-value", artifact_text)
            self.assertNotIn(expected[0], artifact_text)

    def test_schema2_reconciles_full_inventory_with_both_allowlisted_skip_lifecycles(self):
        """Match the hosted 12-partition case totals and PHPUnit skip event shapes."""
        import json
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            counts = [298, 284, 185, 273, 277, 294, 287, 295, 293, 279, 293, 133]
            skip_ids = iter(sorted(partitioner.EXPECTED_OPTIONAL_SKIP_CASES))
            files = []
            outcomes = {}
            for partition_index, count in enumerate(counts, start=1):
                case_ids = []
                for case_index in range(count):
                    if partition_index == 1 and case_index == 0:
                        case_id = next(skip_ids)
                    elif partition_index == 1 and case_index == 1:
                        case_id = next(skip_ids)
                    else:
                        case_id = f"Tests\\Feature\\Partition{partition_index:02d}Test::test_{case_index}"
                    case_ids.append(case_id)
                    outcomes[case_id] = (["Skipped"] if partition_index == 1 and case_index == 0
                                         else ["Skipped", "Finished"]
                                         if partition_index == 1 and case_index == 1 else ["Finished"])
                files.append(self.make_test_file(app / "tests", "Feature",
                                                 f"Partition{partition_index:02d}", case_ids))

            inventory = validate_source_inventory(files, app)
            batches = partition_inventory(files)
            self.assertEqual([sum(len(item.case_ids) for item in batch) for batch in batches], counts)
            groups = []
            for index, batch in enumerate(batches, start=1):
                expected = [case_id for item in batch for case_id in item.case_ids]
                batch_outcomes = {case_id: outcomes[case_id] for case_id in expected}
                group = partitioner._partition_record(batch, index, expected, batch_outcomes, 0, None,
                                                      0.01, root / f"events-{index:03d}.txt",
                                                      expected_optional_skips=partitioner.EXPECTED_OPTIONAL_SKIP_CASES,
                                                      app_dir=app)
                group["functional_groups"] = sorted({partitioner.functional_group(item, app) for item in batch})
                group["functional_group"] = group["functional_groups"][0]
                groups.append(group)
            case_results = {name: sum(case["result"] == name for group in groups for case in group["cases"])
                            for name in ("passed", "skipped", "failed", "missing", "invalid", "unexpected")}
            work = root / "work"
            work.mkdir()
            (work / "phpunit-functional-inventory.json").write_text(json.dumps(inventory))
            (work / "phpunit-run-summary.json").write_text(json.dumps({
                "status": "passed", "exit_code": 0, "cases": sum(counts), "partitions": len(counts),
                "completed_partitions": len(counts), "case_results": case_results,
                "attempt_identity": {"run_id": "1234", "run_attempt": "1", "commit_sha": "a" * 40},
                "groups": groups,
            }))

            result = partitioner._write_artifact_evidence(
                work, app, "1234", "1", "a" * 40, pre_upload_backend_status="success")
            self.assertEqual(result, 0, json.loads((work / "artifact-evidence.json").read_text())[
                "evidence_validation"]["errors"])
            receipt = json.loads((work / "artifact-evidence.json").read_text())
            self.assertTrue(receipt["evidence_validation"]["valid"])
            self.assertEqual(receipt["runner_backend_status_relation"], "matches")
            self.assertEqual(receipt["inventory"]["case_count"], sum(counts))
            self.assertEqual(receipt["partitions"][0]["cases"][0]["result"], "skipped")
            self.assertEqual(receipt["partitions"][0]["cases"][1]["result"], "skipped")

            # The same event order remains invalid for any case outside the
            # explicit skip allowlist.
            summary_path = work / "phpunit-run-summary.json"
            summary = json.loads(summary_path.read_text())
            summary["groups"][0]["cases"][2]["observed_events"] = ["Skipped", "Finished"]
            summary["groups"][0]["cases"][2]["result"] = "skipped"
            summary["case_results"]["passed"] -= 1
            summary["case_results"]["skipped"] += 1
            summary_path.write_text(json.dumps(summary))
            self.assertEqual(partitioner._write_artifact_evidence(work, app, "1234", "1", "a" * 40), 1)
            rejected = json.loads((work / "artifact-evidence.json").read_text())
            self.assertIn("invalid-terminal-event-sequence", rejected["evidence_validation"]["errors"])

    def test_actual_subprocess_failure_does_not_emit_or_upload_raw_diagnostics(self):
        import json
        import os
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            case_id = "Tests\\Feature\\ProviderTest::test_row with private-dataset-value"
            test_file = self.make_test_file(app / "tests", "Feature", "Provider", [case_id])
            fake_bin = root / "bin"
            fake_bin.mkdir()
            fake_php = fake_bin / "php"
            fake_php.write_text(
                "#!/usr/bin/env python3\n"
                "import os, sys\n"
                "args = sys.argv[1:]\n"
                "event_path = args[args.index('--log-events-text') + 1]\n"
                f"open(event_path, 'w').write({('Test Failed (' + case_id + ')\\n')!r})\n"
                "print('credential=private-secret')\n"
                "print('diagnostic=private-diagnostic', file=sys.stderr)\n"
                "raise SystemExit(1)\n")
            fake_php.chmod(0o755)
            work = root / "work"
            stderr = io.StringIO()
            with patch.dict(os.environ, {"PATH": f"{fake_bin}:{os.environ['PATH']}"}), \
                    contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(stderr):
                status = run_partitioned([test_file], app, work)
            self.assertEqual(status, 1)
            self.assertNotIn("private-secret", stderr.getvalue())
            self.assertNotIn("private-diagnostic", stderr.getvalue())
            self.assertNotIn(case_id, stderr.getvalue())
            summary_path = work / "phpunit-run-summary.json"
            summary = json.loads(summary_path.read_text())
            summary["attempt_identity"] = {"run_id": "1234", "run_attempt": "1", "commit_sha": "a" * 40}
            summary_path.write_text(json.dumps(summary))
            inventory = validate_source_inventory([test_file], app)
            (work / "phpunit-functional-inventory.json").write_text(json.dumps(inventory))
            self.assertEqual(partitioner._write_artifact_evidence(work, app, "1234", "1", "a" * 40), 0)
            artifact_text = (work / "artifact-evidence.json").read_text()
            self.assertNotIn("private-secret", artifact_text)
            self.assertNotIn("private-diagnostic", artifact_text)
            self.assertNotIn("private-dataset-value", artifact_text)
            self.assertNotIn(str(root), artifact_text)

    def test_actual_subprocess_setup_failure_keeps_only_bounded_classification(self):
        import json
        import os
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            test_file = self.make_test_file(app / "tests", "Feature", "Setup", [
                "Tests\\Feature\\SetupTest::test_database_fixture"])
            fake_bin = root / "bin"
            fake_bin.mkdir()
            fake_php = fake_bin / "php"
            fake_php.write_text("#!/usr/bin/env python3\n"
                                "print('credential=private-secret')\n"
                                "print('setup diagnostic=private-diagnostic', file=__import__('sys').stderr)\n"
                                "raise SystemExit(2)\n")
            fake_php.chmod(0o755)
            work = root / "work"
            stderr = io.StringIO()
            with patch.dict(os.environ, {"PATH": f"{fake_bin}:{os.environ['PATH']}"}), \
                    contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(stderr):
                status = run_partitioned([test_file], app, work)
            self.assertEqual(status, 2)
            self.assertNotIn("private-secret", stderr.getvalue())
            self.assertNotIn("private-diagnostic", stderr.getvalue())
            summary_path = work / "phpunit-run-summary.json"
            summary = json.loads(summary_path.read_text())
            self.assertEqual(summary["groups"][0]["failure_class"], "infrastructure-or-setup")
            summary["attempt_identity"] = {"run_id": "1234", "run_attempt": "1", "commit_sha": "a" * 40}
            summary_path.write_text(json.dumps(summary))
            (work / "phpunit-functional-inventory.json").write_text(
                json.dumps(validate_source_inventory([test_file], app)))
            self.assertEqual(partitioner._write_artifact_evidence(work, app, "1234", "1", "a" * 40), 0)
            artifact_text = (work / "artifact-evidence.json").read_text()
            self.assertNotIn("private-secret", artifact_text)
            self.assertNotIn("private-diagnostic", artifact_text)

    def test_successful_child_unexpected_dataset_identity_is_private_in_logs_and_upload(self):
        import json
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            expected = self.make_test_file(app / "tests", "Feature", "Provider", [
                "Tests\\Feature\\ProviderTest::test_expected"])
            unexpected_id = "Unknown\\ProviderTest::test_injected with data set SYNTHETIC_PRIVATE_MARKER"
            event_path = root / "phpunit-events.txt"

            def successful_child(command, cwd, check, **kwargs):
                event_path.write_text(f"Test Finished ({unexpected_id})\n")
                return SimpleNamespace(returncode=0, stdout="", stderr="")

            records = []
            stderr = io.StringIO()
            with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(stderr):
                status = _run_batch([expected], 1, 1, event_path, app, run=successful_child,
                                    time_binary="fake-time", result_records=records)
            self.assertEqual(status, 1)
            self.assertNotIn("SYNTHETIC_PRIVATE_MARKER", stderr.getvalue())
            self.assertIn("unexpected_cases=1", stderr.getvalue())
            record = records[0]
            unexpected_case = next(case for case in record["cases"] if case["result"] == "unexpected")
            self.assertEqual(unexpected_case["case_id"], unexpected_id)  # raw form stays private in memory

            work = root / "evidence"
            work.mkdir()
            (work / "phpunit-functional-inventory.json").write_text(json.dumps(
                validate_source_inventory([expected], app)))
            totals = {name: sum(case["result"] == name for case in record["cases"])
                      for name in ("passed", "skipped", "failed", "missing", "invalid", "unexpected")}
            (work / "phpunit-run-summary.json").write_text(json.dumps({
                "status": "failed", "failure_class": "missing-or-invalid-results", "exit_code": 1,
                "cases": 1, "partitions": 1, "completed_partitions": 1, "case_results": totals,
                "attempt_identity": {"run_id": "123", "run_attempt": "1", "commit_sha": "a" * 40},
                "groups": [record],
            }))
            self.assertEqual(partitioner._write_artifact_evidence(work, app, "123", "1", "a" * 40), 0)
            artifact_text = (work / "artifact-evidence.json").read_text()
            artifact = json.loads(artifact_text)
            uploaded_unexpected = next(case for case in artifact["partitions"][0]["cases"]
                                      if case["expected"] is False)
            self.assertIsNone(uploaded_unexpected["method"])
            self.assertNotIn("SYNTHETIC_PRIVATE_MARKER", artifact_text)
            self.assertNotIn("test_injected", artifact_text)

    def test_passed_summary_is_failed_when_inventory_or_identity_evidence_is_missing(self):
        import json
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            work = root / "work"
            app = root / "app"
            work.mkdir()
            (work / "phpunit-run-summary.json").write_text(json.dumps({"status": "passed", "case_results": {
                "passed": 0, "skipped": 0, "failed": 0, "missing": 0, "invalid": 0, "unexpected": 0},
                "groups": []}))
            self.assertEqual(partitioner._write_artifact_evidence(work, app, "123", "1", "f" * 40), 1)
            evidence = json.loads((work / "artifact-evidence.json").read_text())
            self.assertEqual(evidence["status"], "failed")
            self.assertFalse(evidence["evidence_validation"]["valid"])
            self.assertIn("missing-inventory-evidence", evidence["evidence_validation"]["errors"])
            self.assertEqual(evidence["failure_class"], "artifact-evidence-reconciliation")
            self.assertEqual(json.loads((work / "phpunit-run-summary.json").read_text())["status"], "failed")

    def test_artifact_reconciles_truthful_failed_cancelled_timeout_missing_and_unexpected_evidence(self):
        import copy
        import json
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            item = self.make_test_file(app / "tests", "Feature", "Provider",
                                       ["Tests\\Feature\\Provider::test_case"])
            inventory = {"files": [self.inventory_row(item)], "source_files": 1, "discovered_files": 1,
                "case_count": 1, "groups": {"shared-core-integration": [str(item.path)]}}
            identity = {"run_id": "1234", "run_attempt": "2", "commit_sha": "a" * 40}
            scenarios = [
                ("failed-with-unexpected", "assertion", 1, [(["Failed"], "failed", True),
                  (["Finished"], "unexpected", False)],
                 {"passed": 0, "skipped": 0, "failed": 1, "missing": 0, "invalid": 0, "unexpected": 1}, 2),
                ("cancelled", "cancelled", 130, [([], "missing", True)],
                 {"passed": 0, "skipped": 0, "failed": 0, "missing": 1, "invalid": 0, "unexpected": 0}, 0),
                ("timeout", "timeout", 124, [([], "missing", True)],
                 {"passed": 0, "skipped": 0, "failed": 0, "missing": 1, "invalid": 0, "unexpected": 0}, 0),
                ("missing", "missing-or-invalid-results", 1, [([], "missing", True)],
                 {"passed": 0, "skipped": 0, "failed": 0, "missing": 1, "invalid": 0, "unexpected": 0}, 0),
            ]
            for name, failure_class, exit_code, case_specs, totals, observed in scenarios:
                with self.subTest(name=name):
                    cases = []
                    for index, (events, result, expected) in enumerate(case_specs):
                        cases.append({"case_id": item.case_ids[0] if expected else "Unexpected::actual",
                            "file": str(item.path) if expected else None,
                            "functional_group": "shared-core-integration", "expected": expected,
                            "observed_events": events, "result": result, "duration_seconds": None})
                    work = root / name
                    work.mkdir()
                    (work / "phpunit-functional-inventory.json").write_text(json.dumps(copy.deepcopy(inventory)))
                    (work / "phpunit-run-summary.json").write_text(json.dumps({
                        "status": "failed", "exit_code": exit_code, "cases": 1,
                        "partitions": 1, "completed_partitions": 1, "attempt_identity": identity,
                        "failure_class": failure_class, "case_results": totals,
                        "groups": [{"partition": 1, "suite": "Feature", "exit_code": exit_code,
                            "status": "failed", "failure_class": failure_class, "expected_cases": 1,
                            "observed_cases": observed, "functional_group": "shared-core-integration",
                            "functional_groups": ["shared-core-integration"], "cases": cases}]}))
                    self.assertEqual(partitioner._write_artifact_evidence(
                        work, app, "1234", "2", "a" * 40), 0)
                    payload = json.loads((work / "artifact-evidence.json").read_text())
                    self.assertEqual(payload["status"], "failed")
                    self.assertTrue(payload["evidence_validation"]["valid"])
                    self.assertEqual(payload["partitions"][0]["observed_cases"], observed)

    def test_artifact_rejects_nonfinite_durations_and_mismatched_actual_source_inventory(self):
        import copy
        import json
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            item = self.make_test_file(app / "tests", "Feature", "Provider", ["Tests\\Feature\\Provider::test"])
            inventory = {"files": [self.inventory_row(item)], "source_files": 1, "discovered_files": 1,
                "case_count": 1, "groups": {"shared-core-integration": [str(item.path)]}}
            summary = {"status": "passed", "exit_code": 0, "cases": 1, "partitions": 1,
                "completed_partitions": 1, "case_results": {"passed": 1, "skipped": 0, "failed": 0,
                "missing": 0, "invalid": 0, "unexpected": 0},
                "attempt_identity": {"run_id": "1234", "run_attempt": "2", "commit_sha": "a" * 40},
                "groups": [{"partition": 1, "suite": "Feature", "exit_code": 0, "status": "passed",
                "expected_cases": 1, "observed_cases": 1, "functional_group": "shared-core-integration",
                "functional_groups": ["shared-core-integration"], "cases": [{"case_id": item.case_ids[0],
                "file": str(item.path), "functional_group": "shared-core-integration", "expected": True,
                "observed_events": ["Finished"], "result": "passed", "duration_seconds": None}]}]}
            for name, mutate in (("nan", lambda s, i: s["groups"][0].update(duration_seconds=float("nan"))),
                                 ("source", lambda s, i: i["files"].clear())):
                with self.subTest(name=name):
                    work = root / name
                    work.mkdir()
                    changed_inventory = copy.deepcopy(inventory)
                    changed_summary = copy.deepcopy(summary)
                    mutate(changed_summary, changed_inventory)
                    (work / "phpunit-functional-inventory.json").write_text(json.dumps(changed_inventory))
                    (work / "phpunit-run-summary.json").write_text(json.dumps(changed_summary))
                    self.assertEqual(partitioner._write_artifact_evidence(
                        work, app, "1234", "2", "a" * 40), 1)
                    errors = json.loads((work / "artifact-evidence.json").read_text())["evidence_validation"]["errors"]
                    self.assertTrue(errors)

    def test_artifact_evidence_rejects_mixed_attempts_and_tampered_attribution(self):
        import copy
        import json
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            item = self.make_test_file(app / "tests", "Feature", "Provider",
                                       ["Tests\\Feature\\Provider::test_case"])
            inventory = {"files": [self.inventory_row(item)], "source_files": 1, "discovered_files": 1,
                "case_count": 1, "groups": {"shared-core-integration": [str(item.path)]}}
            summary = {"status": "passed", "cases": 1, "partitions": 1, "completed_partitions": 1,
                "case_results": {"passed": 1, "skipped": 0, "failed": 0, "missing": 0,
                                 "invalid": 0, "unexpected": 0},
                "attempt_identity": {"run_id": "1234", "run_attempt": "2", "commit_sha": "a" * 40},
                "groups": [{"partition": 1, "suite": "Feature", "exit_code": 0, "status": "passed",
                    "expected_cases": 1, "observed_cases": 1, "functional_group": "shared-core-integration",
                    "functional_groups": ["shared-core-integration"], "cases": [{"case_id": item.case_ids[0],
                    "file": str(item.path), "functional_group": "shared-core-integration", "expected": True,
                    "observed_events": ["Finished"], "result": "passed", "duration_seconds": None}]}]}

            def tamper_suite(value):
                value["groups"][0]["suite"] = "Unit"

            def tamper_domain(value):
                value["groups"][0]["cases"][0]["functional_group"] = "accounts-authentication"

            def tamper_partition(value):
                value["groups"][0]["partition"] = 2

            def tamper_event(value):
                value["groups"][0]["cases"][0]["observed_events"] = ["Skipped"]

            def duplicate_terminal_event(value):
                value["groups"][0]["status"] = "failed"
                value["groups"][0]["exit_code"] = 1
                value["groups"][0]["failure_class"] = "assertion"
                value["groups"][0]["cases"][0]["observed_events"] = ["Failed", "Failed"]
                value["groups"][0]["cases"][0]["result"] = "failed"
                value["case_results"]["passed"] = 0
                value["case_results"]["failed"] = 1
                value["status"] = "failed"
                value["exit_code"] = 1
                value["failure_class"] = "assertion"

            def boolean_count(value):
                value["case_results"]["passed"] = True

            def boolean_status(value):
                value["status"] = True

            def duplicate_case(value):
                value["groups"][0]["cases"].append(copy.deepcopy(value["groups"][0]["cases"][0]))

            def mixed_attempt(value):
                value["attempt_identity"]["run_attempt"] = "1"

            for mutate in (tamper_suite, tamper_domain, tamper_partition, tamper_event, duplicate_terminal_event,
                           boolean_count, boolean_status, duplicate_case, mixed_attempt):
                with self.subTest(mutation=mutate.__name__):
                    work = root / mutate.__name__
                    work.mkdir()
                    (work / "phpunit-functional-inventory.json").write_text(json.dumps(copy.deepcopy(inventory)))
                    changed = copy.deepcopy(summary)
                    mutate(changed)
                    (work / "phpunit-run-summary.json").write_text(json.dumps(changed))
                    self.assertEqual(partitioner._write_artifact_evidence(
                        work, app, "1234", "2", "a" * 40), 1)
                    artifact = json.loads((work / "artifact-evidence.json").read_text())
                    self.assertEqual(artifact["status"], "failed")
                    self.assertFalse(artifact["evidence_validation"]["valid"])

    def test_attempt_identity_rejects_noncanonical_sha_and_zero_attempt(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            for run_id, attempt in (("0", "1"), ("12", "0"), ("+12", "1"), ("12", "1.0")):
                with self.subTest(run_id=run_id, attempt=attempt), self.assertRaisesRegex(ValueError, "numeric run id"):
                    partitioner._create_attempt_evidence_dir(root, run_id, attempt)
            work = root / "evidence"
            work.mkdir()
            self.assertEqual(partitioner._write_artifact_evidence(work, root / "app", "12", "1", "abc"), 1)
            payload = __import__("json").loads((work / "artifact-evidence.json").read_text())
            self.assertIn("invalid-commit-sha", payload["evidence_validation"]["errors"])

    def test_successful_parent_with_surviving_descendant_fails_closed(self):
        import time
        code = ("import subprocess,sys; "
                "subprocess.Popen([sys.executable,'-c','import time; time.sleep(30)']); ")
        started = time.monotonic()
        with self.assertRaisesRegex(subprocess.SubprocessError, "survived its leader"):
            partitioner._bounded_subprocess([sys.executable, "-c", code], Path.cwd())
        self.assertLess(time.monotonic() - started, 4)

    def test_closed_output_pipes_do_not_disable_the_subprocess_deadline(self):
        import time
        code = "import os,time; os.close(1); os.close(2); time.sleep(30)"
        started = time.monotonic()
        with patch.object(partitioner, "PARTITION_TIMEOUT_SECONDS", 0.15):
            with self.assertRaises(subprocess.TimeoutExpired):
                partitioner._bounded_subprocess([sys.executable, "-c", code], Path.cwd())
        self.assertLess(time.monotonic() - started, 3)

    def test_surviving_child_with_closed_pipes_fails_closed_and_is_terminated(self):
        import time
        code = ("import subprocess,sys; "
                "subprocess.Popen([sys.executable,'-c','import os,time; os.close(1); os.close(2); time.sleep(30)'])")
        started = time.monotonic()
        with self.assertRaisesRegex(subprocess.SubprocessError, "survived its leader"):
            partitioner._bounded_subprocess([sys.executable, "-c", code], Path.cwd())
        self.assertLess(time.monotonic() - started, 4)

    def test_cancellation_terminates_only_the_owned_subprocess_group(self):
        with patch.object(partitioner.selectors.DefaultSelector, "select", side_effect=KeyboardInterrupt):
            with self.assertRaises(partitioner._ExecutionCancelled):
                partitioner._bounded_subprocess(
                    [sys.executable, "-c", "import time; time.sleep(30)"], Path.cwd())

    def test_timeout_terminates_descendant_process_group_and_keeps_output_bounded(self):
        import time
        code = ("import subprocess,sys,time; ") + \
            ("child=subprocess.Popen([sys.executable,'-c','import time; time.sleep(30)']); ") + \
            ("print(child.pid,flush=True); time.sleep(30)")
        with patch.object(partitioner, "PARTITION_TIMEOUT_SECONDS", 0.15):
            with self.assertRaises(subprocess.TimeoutExpired) as caught:
                partitioner._bounded_subprocess([sys.executable, "-c", code], Path.cwd())
        child_pid = int(caught.exception.stdout.decode().strip())
        deadline = time.monotonic() + 2
        while time.monotonic() < deadline:
            try:
                state = Path(f"/proc/{child_pid}/stat").read_text().split()[2]
            except FileNotFoundError:
                break
            if state == "Z":  # The killed child is awaiting init's reap, not executing as an orphan.
                break
            time.sleep(0.02)
        else:
            self.fail("timed-out PHPUnit descendant remained alive")

    def test_subprocess_output_and_attempt_evidence_directory_are_bounded_and_fresh(self):
        result = partitioner._bounded_subprocess(
            [sys.executable, "-c", "print('x' * 50000); print('y' * 50000, file=__import__('sys').stderr)"],
            Path.cwd(),
        )
        self.assertEqual(len(result.stdout), 16_384)
        self.assertEqual(len(result.stderr), 16_384)
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            previous_umask = __import__("os").umask(0o022)
            try:
                first = partitioner._create_attempt_evidence_dir(root, "900", "1")
            finally:
                __import__("os").umask(previous_umask)
            self.assertEqual(first.stat().st_mode & 0o777, 0o700)
            second = partitioner._create_attempt_evidence_dir(root, "900", "2")
            self.assertEqual(second.stat().st_mode & 0o777, 0o700)
            self.assertNotEqual(first, second)
            with self.assertRaisesRegex(ValueError, "stale or duplicate"):
                partitioner._create_attempt_evidence_dir(root, "900", "1")
            with self.assertRaisesRegex(ValueError, "numeric run id"):
                partitioner._create_attempt_evidence_dir(root, "bad", "2")

    def test_inventory_rejects_external_test_files_and_empty_selection(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            outside = root / "outside" / "UnexpectedTest.php"
            outside.parent.mkdir()
            outside.write_text("<?php // must not enter PHPUnit selection\n")
            inventory_path = root / "inventory.xml"
            invalid = TestFile(outside, "Feature", ("Tests\\Feature\\UnexpectedTest::test_one",))
            self.write_inventory(inventory_path, [invalid])
            with self.assertRaisesRegex(ValueError, "outside app/tests"):
                load_inventory(inventory_path, app)

            self.write_inventory(inventory_path, [])
            with self.assertRaisesRegex(ValueError, "discovered no test cases"):
                load_inventory(inventory_path, app)

    def test_partition_refuses_to_split_an_oversized_test_file(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            test_file = self.make_test_file(
                root / "app" / "tests",
                "Unit",
                "Oversized",
                [f"Tests\\Unit\\OversizedTest::test_{index}" for index in range(4)],
            )
            with self.assertRaisesRegex(ValueError, "single test file exceeds"):
                partition_inventory([test_file], max_cases=3)

    def test_success_requires_exact_terminal_outcome_inventory(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            test_file = self.make_test_file(root / "app" / "tests", "Unit", "One", ["Tests\\Unit\\OneTest::test_one"])
            event_path = root / "events.txt"

            def check_events(events: str, expected_optional_skips: set[str] | None = None) -> int:
                def fake_run(command, cwd, check, **kwargs):
                    event_path.write_text(events)
                    return SimpleNamespace(returncode=0, stdout=None, stderr=None)

                with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
                    return _run_batch(
                        [test_file], 1, 1, event_path, root / "app",
                        run=fake_run, time_binary="fake-time",
                        expected_optional_skips=expected_optional_skips or set(),
                    )

            case_id = "Tests\\Unit\\OneTest::test_one"
            finished = f"Test Finished ({case_id})\n"
            skipped = f"Test Skipped ({case_id})\n"
            self.assertEqual(check_events(finished), 0)
            self.assertEqual(check_events(skipped, {case_id}), 0)  # Skip from setUp: no Test Finished event.
            self.assertEqual(check_events(skipped + finished, {case_id}), 0)  # Runtime skip emits both events.
            self.assertEqual(check_events(skipped), 1)  # New skips require an explicit CI policy entry.
            self.assertEqual(check_events(f"Test Prepared ({case_id})\n"), 1)
            self.assertEqual(check_events(finished + finished), 1)
            self.assertEqual(check_events(finished + f"Test Finished ({case_id}-unexpected)\n"), 1)
            self.assertEqual(check_events(f"Test Errored ({case_id})\n"), 1)
            self.assertIn("failed_cases=1", validate_case_outcomes(
                [case_id], {case_id: ["Failed", "Finished"]}, set()))

    def test_failed_mixed_partition_keeps_allowlisted_optional_skip_classification(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            failed_id = "Tests\\Unit\\FixtureTest::test_failure"
            skipped_id = next(iter(partitioner.EXPECTED_OPTIONAL_SKIP_CASES))
            failed = self.make_test_file(root / "app" / "tests", "Unit", "Failed", [failed_id])
            skipped = self.make_test_file(root / "app" / "tests", "Unit", "Skipped", [skipped_id])
            events = root / "events.txt"
            events.write_text(f"Test Failed ({failed_id})\nTest Finished ({failed_id})\n"
                              f"Test Skipped ({skipped_id})\n")

            def failed_child(*args, **kwargs):
                return SimpleNamespace(returncode=1, stdout="", stderr="")

            records = []
            with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
                status = _run_batch([failed, skipped], 1, 1, events, root / "app", run=failed_child,
                                    time_binary="fake-time", result_records=records)
            self.assertEqual(status, 1)
            cases = {case["case_id"]: case for case in records[0]["cases"]}
            self.assertEqual(cases[failed_id]["result"], "failed")
            self.assertEqual(cases[skipped_id]["result"], "skipped")

    def test_status_zero_mismatch_keeps_allowlisted_skip_in_failure_evidence(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            skipped_id = next(iter(partitioner.EXPECTED_OPTIONAL_SKIP_CASES))
            item = self.make_test_file(root / "app" / "tests", "Unit", "Skipped", [skipped_id])
            events = root / "events.txt"
            events.write_text(f"Test Skipped ({skipped_id})\nTest Finished (Unexpected::private-data)\n")
            records = []

            def successful_but_mismatched_child(*args, **kwargs):
                return SimpleNamespace(returncode=0, stdout="", stderr="")

            with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
                status = _run_batch([item], 1, 1, events, root / "app",
                                    run=successful_but_mismatched_child, time_binary="fake-time",
                                    result_records=records)
            self.assertEqual(status, 1)
            evidence_case = next(case for case in records[0]["cases"] if case["expected"])
            self.assertEqual(evidence_case["result"], "skipped")

    def test_terminal_outcome_parser_rejects_invalid_skip_lifecycle_sequences(self):
        with tempfile.TemporaryDirectory() as temporary:
            event_path = Path(temporary) / "events.txt"
            case_id = "Tests\\Feature\\FixtureTest::test_skip"
            event_path.write_text(
                f"Test Skipped ({case_id})\n"
                f"Test Finished ({case_id})\n"
                f"Test Errored ({case_id})\n"
            )
            outcomes = case_outcomes(event_path)
            self.assertEqual(outcomes[case_id], ["Skipped", "Finished", "Errored"])
            expected_skips = {case_id}
            self.assertTrue(validate_case_outcomes([case_id], outcomes, expected_skips))
            self.assertTrue(validate_case_outcomes([case_id, "Tests\\Feature\\Other::test_missing"], outcomes, expected_skips))
            self.assertTrue(validate_case_outcomes(
                [case_id],
                {**outcomes, "Tests\\Feature\\Other::test_extra": ["Finished"]},
                expected_skips,
            ))

    def test_failure_incomplete_and_risky_events_are_not_terminal_successes(self):
        with tempfile.TemporaryDirectory() as temporary:
            event_path = Path(temporary) / "events.txt"
            event_types = ["Failed", "Errored", "Marked Incomplete", "Considered Risky"]
            case_ids = [f"Tests\\Feature\\FixtureTest::test_{index}" for index in range(len(event_types))]
            event_path.write_text("".join(
                f"Test {event} ({case_id})\n"
                for event, case_id in zip(event_types, case_ids, strict=True)
            ))
            outcomes = case_outcomes(event_path)
            self.assertEqual([outcomes[case_id][0] for case_id in case_ids], event_types)
            self.assertTrue(validate_case_outcomes(case_ids, outcomes, set()))

    def test_runner_exception_timeout_and_cancellation_are_nonzero_classified_results(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            test_file = self.make_test_file(root / "app" / "tests", "Unit", "One", ["Tests\\Unit\\One::test_one"])
            for raised, expected in ((OSError("missing php"), "infrastructure-or-runner-exception"),
                                     (subprocess.TimeoutExpired("fake-time", 2), "timeout"),
                                     (KeyboardInterrupt(), "cancelled")):
                records = []
                def fail_run(*args, **kwargs):
                    raise raised
                with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
                    code = _run_batch([test_file], 1, 1, root / "events.txt", root / "app",
                                      run=fail_run, time_binary="fake-time", result_records=records)
                self.assertNotEqual(code, 0)
                self.assertEqual(records[0]["failure_class"], expected)

    def test_cancellation_between_child_processes_writes_truthful_remaining_partition_evidence(self):
        import json
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            unit = self.make_test_file(app / "tests", "Unit", "One", ["Tests\\Unit\\One::test_one"])
            feature = self.make_test_file(app / "tests", "Feature", "Two", ["Tests\\Feature\\Two::test_two"])
            third = self.make_test_file(app / "tests", "Feature", "Three", ["Tests\\Feature\\Three::test_three"])
            work = root / "work"
            invocation = 0

            def cancel_between_partitions(*args, **kwargs):
                nonlocal invocation
                invocation += 1
                if invocation == 2:
                    raise partitioner._ExecutionCancelled("cancel between processes")
                batch, index, _, event_path, app_dir = args[:5]
                expected = [case_id for item in batch for case_id in item.case_ids]
                kwargs["result_records"].append(partitioner._partition_record(
                    batch, index, expected, {expected[0]: ["Finished"]}, 0, None, 0,
                    event_path, app_dir=app_dir))
                return 0

            with patch.object(partitioner, "partition_inventory", return_value=[[unit], [feature], [third]]), \
                    patch.object(partitioner, "_run_batch", side_effect=cancel_between_partitions), \
                    contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
                status = run_partitioned([unit, feature, third], app, work)
            self.assertEqual(status, 130)
            summary = json.loads((work / "phpunit-run-summary.json").read_text())
            self.assertEqual(summary["status"], "failed")
            self.assertEqual(summary["completed_partitions"], 2)
            self.assertEqual(summary["case_results"]["passed"], 1)
            self.assertEqual(summary["case_results"]["missing"], 2)
            self.assertEqual(summary["groups"][1]["failure_class"], "cancelled")
            self.assertEqual(summary["groups"][1]["cases"][0]["result"], "missing")
            self.assertEqual(summary["groups"][2]["failure_class"], "not-run-after-global-cancellation")
            self.assertEqual(summary["groups"][2]["cases"][0]["result"], "missing")
            self.assertTrue(summary["cancellation_observed"])

    def test_cancellation_after_completed_summary_fails_receipt_without_rewriting_partitions(self):
        import json
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            item = self.make_test_file(app / "tests", "Unit", "One", ["Tests\\Unit\\One::test_one"])
            work = root / "work"
            work.mkdir()
            (work / "phpunit-functional-inventory.json").write_text(
                json.dumps(validate_source_inventory([item], app)))
            expected = item.case_ids

            def complete(*args, **kwargs):
                batch, index, _, event_path, app_dir = args[:5]
                kwargs["result_records"].append(partitioner._partition_record(
                    batch, index, expected, {expected[0]: ["Finished"]}, 0, None, 0,
                    event_path, app_dir=app_dir))
                return 0

            with patch.object(partitioner, "_run_batch", side_effect=complete), \
                    contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
                self.assertEqual(run_partitioned([item], app, work), 0)
            summary_path = work / "phpunit-run-summary.json"
            summary = json.loads(summary_path.read_text())
            partition_before = summary["groups"][0].copy()
            partitioner._mark_attempt_cancelled(summary)
            summary["attempt_identity"] = {"run_id": "123", "run_attempt": "1", "commit_sha": "a" * 40}
            summary_path.write_text(json.dumps(summary))
            self.assertEqual(partitioner._write_artifact_evidence(work, app, "123", "1", "a" * 40), 0)
            receipt = json.loads((work / "artifact-evidence.json").read_text())
            self.assertEqual(receipt["status"], "failed")
            self.assertEqual(receipt["failure_class"], "cancelled")
            self.assertTrue(receipt["cancellation_observed"])
            self.assertTrue(receipt["evidence_validation"]["valid"])
            self.assertEqual(receipt["partitions"][0]["status"], "passed")
            self.assertEqual(receipt["partitions"][0]["cases"][0]["result"], "passed")
            self.assertEqual(summary["groups"][0], partition_before)

    def test_cancellation_after_inventory_has_a_reconciled_failed_receipt(self):
        import json
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            item = self.make_test_file(app / "tests", "Unit", "One", ["Tests\\Unit\\One::test_one"])
            work = root / "work"
            work.mkdir()
            (work / "phpunit-functional-inventory.json").write_text(
                json.dumps(validate_source_inventory([item], app)))
            self.assertEqual(partitioner._write_cancelled_inventory_summary(work, app), 130)
            summary_path = work / "phpunit-run-summary.json"
            summary = json.loads(summary_path.read_text())
            summary["attempt_identity"] = {"run_id": "123", "run_attempt": "1", "commit_sha": "a" * 40}
            summary_path.write_text(json.dumps(summary))
            self.assertEqual(partitioner._write_artifact_evidence(work, app, "123", "1", "a" * 40), 0)
            receipt = json.loads((work / "artifact-evidence.json").read_text())
            self.assertTrue(receipt["evidence_validation"]["valid"])
            self.assertEqual(receipt["failure_class"], "cancelled")
            self.assertEqual(receipt["partitions"][0]["failure_class"], "cancelled")
            self.assertEqual(receipt["evidence_validation"]["errors"], [])

    def test_main_cancellation_while_reading_summary_after_successful_finalize_is_reconciled(self):
        import json
        import os
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = partitioner.Path(__file__).resolve().parents[3] / "app"
            runner_temp = root / "runner"
            runner_temp.mkdir()
            summary = {"status": "passed", "exit_code": 0, "failure_class": None,
                       "cancellation_observed": False, "stage": "runner", "cases": 1,
                       "partitions": 1, "completed_partitions": 1,
                       "case_results": {"passed": 1, "skipped": 0, "failed": 0,
                           "missing": 0, "invalid": 0, "unexpected": 0},
                       "groups": [{"partition": 1, "status": "passed", "exit_code": 0,
                           "failure_class": None, "cases": [{"result": "passed"}]}]}
            state = {"finalized": False, "interrupted": False}
            work = runner_temp / "stox-phpunit-evidence-123-1"

            def successful_run(_app, work_dir):
                (work_dir / "phpunit-run-summary.json").write_text(json.dumps(summary))
                return 0

            def finalize(*_args):
                state["finalized"] = True
                current = json.loads((work / "phpunit-run-summary.json").read_text())
                (work / "artifact-evidence.json").write_text(json.dumps({
                    "status": current["status"], "exit_code": current["exit_code"],
                    "failure_class": current["failure_class"],
                }))
                return 0

            original_read = partitioner._read_summary

            def cancel_once_after_finalize(work_dir):
                if state["finalized"] and not state["interrupted"]:
                    state["interrupted"] = True
                    raise partitioner._ExecutionCancelled("signal during post-finalize summary read")
                return original_read(work_dir)

            env = {"GITHUB_ACTIONS": "true", "GITHUB_RUN_ID": "123", "GITHUB_RUN_ATTEMPT": "1",
                   "GITHUB_SHA": "a" * 40, "RUNNER_TEMP": str(runner_temp)}
            with patch.dict(os.environ, env, clear=False), \
                    patch.object(partitioner.Path, "cwd", return_value=app), \
                    patch.object(partitioner, "_run_inventory", side_effect=successful_run), \
                    patch.object(partitioner, "_finalize_attempt", side_effect=finalize), \
                    patch.object(partitioner, "_read_summary", side_effect=cancel_once_after_finalize), \
                    contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
                self.assertEqual(partitioner.main(), 130)
            recovered = json.loads((work / "phpunit-run-summary.json").read_text())
            self.assertTrue(state["interrupted"])
            self.assertEqual((recovered["status"], recovered["exit_code"], recovered["failure_class"]),
                             ("failed", 130, "cancelled"))
            self.assertTrue(recovered["cancellation_observed"])
            self.assertEqual(recovered["groups"], summary["groups"])

    def test_main_finalization_io_failure_cannot_return_success(self):
        import json
        import os
        with tempfile.TemporaryDirectory() as temporary:
            runner_temp = Path(temporary)
            app = partitioner.Path(__file__).resolve().parents[3] / "app"
            work = runner_temp / "stox-phpunit-evidence-123-1"
            original_write = partitioner._write_inventory_failure

            def failed_inventory(_app, work_dir):
                return original_write(work_dir, 1, "infrastructure-or-setup", "", "fixture", 0,
                                      stage="runner")

            calls = {"finalize": 0}

            def fail_once(*_args):
                calls["finalize"] += 1
                if calls["finalize"] == 1:
                    raise OSError("synthetic receipt write failure")
                return original_finalize(*_args)

            original_finalize = partitioner._finalize_attempt
            env = {"GITHUB_ACTIONS": "true", "GITHUB_RUN_ID": "123", "GITHUB_RUN_ATTEMPT": "1",
                   "GITHUB_SHA": "a" * 40, "RUNNER_TEMP": str(runner_temp)}
            with patch.dict(os.environ, env, clear=False), \
                    patch.object(partitioner.Path, "cwd", return_value=app), \
                    patch.object(partitioner, "_run_inventory", side_effect=failed_inventory), \
                    patch.object(partitioner, "_finalize_attempt", side_effect=fail_once), \
                    contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
                self.assertNotEqual(partitioner.main(), 0)
            summary = json.loads((work / "phpunit-run-summary.json").read_text())
            self.assertEqual(summary["status"], "failed")
            self.assertNotEqual(summary["exit_code"], 0)

    def test_preupload_status_is_separate_from_runner_status_and_never_claims_provider_conclusion(self):
        import json
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            work, app = root / "work", root / "app"
            work.mkdir()
            item = self.make_test_file(app / "tests", "Unit", "LaterOpenapiFailure",
                                       ["Tests\\Unit\\LaterOpenapiFailure::test_passed"])
            row = self.inventory_row(item)
            group = row["functional_group"]
            inventory = {"files": [row], "source_files": 1,
                         "discovered_files": 1, "case_count": 1,
                         "groups": {group: [str(item.path)]}}
            (work / "phpunit-functional-inventory.json").write_text(json.dumps(inventory))
            case = {"case_id": item.case_ids[0], "file": str(item.path),
                    "functional_group": group, "expected": True,
                    "observed_events": ["Finished"], "result": "passed", "duration_seconds": None}
            summary = {"status": "passed", "exit_code": 0, "failure_class": None,
                "stage": "runner", "cases": 1, "partitions": 1, "completed_partitions": 1,
                "groups": [{"partition": 1, "suite": "Unit", "exit_code": 0, "status": "passed",
                    "expected_cases": 1, "observed_cases": 1, "functional_group": group,
                    "functional_groups": [group], "cases": [case]}],
                "case_results": {"passed": 1, "skipped": 0, "failed": 0, "missing": 0,
                                 "invalid": 0, "unexpected": 0},
                "attempt_identity": {"run_id": "123", "run_attempt": "1", "commit_sha": "a" * 40}}
            (work / "phpunit-run-summary.json").write_text(json.dumps(summary))
            for backend_status, relation in (("failure", "differs"), ("success", "matches"),
                                             ("cancelled", "differs")):
                with self.subTest(backend_status=backend_status):
                    result = partitioner._write_artifact_evidence(work, app, "123", "1", "a" * 40,
                        pre_upload_backend_status=backend_status)
                    receipt = json.loads((work / "artifact-evidence.json").read_text())
                    self.assertEqual(result, 0, receipt["evidence_validation"]["errors"])
                    self.assertEqual(receipt["runner_status"], "passed")
                    self.assertEqual(receipt["pre_upload_backend_status"], backend_status)
                    self.assertEqual(receipt["runner_backend_status_relation"], relation)
                    self.assertIsNone(receipt["provider_job_conclusion"])
                    self.assertEqual(receipt["acceptance_status"], "not-established")
                    self.assertEqual(receipt["provider_job_conclusion_observation"],
                                     "unavailable-before-artifact-upload")

            # A replayed or otherwise mismatched runner identity cannot be
            # upgraded into a successful backend receipt by the binder.
            summary["attempt_identity"]["run_attempt"] = "2"
            (work / "phpunit-run-summary.json").write_text(json.dumps(summary))
            self.assertEqual(partitioner._write_artifact_evidence(
                work, app, "123", "1", "a" * 40, pre_upload_backend_status="success"), 1)
            replayed = json.loads((work / "artifact-evidence.json").read_text())
            self.assertFalse(replayed["evidence_validation"]["valid"])
            self.assertIn("summary-attempt-identity-mismatch", replayed["evidence_validation"]["errors"])
            self.assertEqual(replayed["runner_status"], "failed")
            self.assertEqual(replayed["pre_upload_backend_status"], "success")
            self.assertEqual(replayed["runner_backend_status_relation"], "differs")

    def test_pre_run_setup_failure_gets_sanitized_attempt_bound_receipt(self):
        import json
        import os
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            runner_temp = root / "runner"
            runner_temp.mkdir()
            env = {"RUNNER_TEMP": str(runner_temp), "GITHUB_RUN_ID": "123",
                   "GITHUB_RUN_ATTEMPT": "2", "GITHUB_SHA": "b" * 40,
                   "STOX_PRE_UPLOAD_BACKEND_STATUS": "failure"}
            with patch.dict(os.environ, env, clear=False):
                previous_umask = os.umask(0o022)
                try:
                    self.assertEqual(partitioner._bind_preupload_backend_status_from_environment(), 0)
                finally:
                    os.umask(previous_umask)
            work = runner_temp / "stox-phpunit-evidence-123-2"
            self.assertEqual(work.stat().st_mode & 0o777, 0o700)
            summary = json.loads((work / "phpunit-run-summary.json").read_text())
            receipt = json.loads((work / "artifact-evidence.json").read_text())
            self.assertEqual(summary["stage"], "pre-run-setup")
            self.assertEqual(summary["failure_class"], "infrastructure-or-setup")
            self.assertEqual(summary["attempt_identity"], {"run_id": "123", "run_attempt": "2",
                                                              "commit_sha": "b" * 40})
            self.assertEqual(receipt["runner_status"], "failed")
            self.assertEqual(receipt["pre_upload_backend_status"], "failure")
            self.assertIsNone(receipt["provider_job_conclusion"])

    def test_empty_attempt_directory_cannot_bind_backend_success_without_runner_evidence(self):
        import json
        import os
        with tempfile.TemporaryDirectory() as temporary:
            runner_temp = Path(temporary)
            work = runner_temp / "stox-phpunit-evidence-123-2"
            work.mkdir()
            # A runner-finalized but not backend-bound receipt must not survive
            # a failed bind as an uploadable stale artifact.
            (work / "artifact-evidence.json").write_text('{"status":"passed"}\n')
            env = {"RUNNER_TEMP": str(runner_temp), "GITHUB_RUN_ID": "123",
                   "GITHUB_RUN_ATTEMPT": "2", "GITHUB_SHA": "b" * 40,
                   "STOX_PRE_UPLOAD_BACKEND_STATUS": "success"}
            with patch.dict(os.environ, env, clear=False):
                self.assertEqual(partitioner._bind_preupload_backend_status_from_environment(), 1)
            summary = json.loads((work / "phpunit-run-summary.json").read_text())
            receipt_path = work / "artifact-evidence.json"
            self.assertTrue(receipt_path.is_file(), "failed binding keeps sanitized diagnostic evidence")
            receipt = json.loads(receipt_path.read_text())
            self.assertEqual(summary["stage"], "pre-run-setup")
            self.assertEqual(receipt["runner_status"], "failed")
            self.assertEqual(receipt["pre_upload_backend_status"], "success")
            self.assertEqual(receipt["runner_backend_status_relation"], "differs")
            self.assertFalse(receipt["evidence_validation"]["valid"])
            self.assertIn("backend-success-without-passed-runner",
                          receipt["evidence_validation"]["errors"])
            self.assertEqual(receipt["status"], "failed")
            self.assertEqual(receipt["run_attempt"], "2")

    def test_binder_cancellation_replaces_unbound_receipt_with_failed_diagnostic(self):
        import json
        import os
        with tempfile.TemporaryDirectory() as temporary:
            runner_temp = Path(temporary)
            work = runner_temp / "stox-phpunit-evidence-123-2"
            work.mkdir()
            (work / "artifact-evidence.json").write_text('{"status":"passed"}\n')
            env = {"RUNNER_TEMP": str(runner_temp), "GITHUB_RUN_ID": "123",
                   "GITHUB_RUN_ATTEMPT": "2", "GITHUB_SHA": "b" * 40,
                   "STOX_PRE_UPLOAD_BACKEND_STATUS": "failure"}
            original_writer = partitioner._write_artifact_evidence
            calls = {"count": 0}

            def cancel_once(*args, **kwargs):
                calls["count"] += 1
                if calls["count"] == 1:
                    raise partitioner._ExecutionCancelled("synthetic binder cancellation")
                return original_writer(*args, **kwargs)

            with patch.dict(os.environ, env, clear=False), \
                    patch.object(partitioner, "_write_artifact_evidence", side_effect=cancel_once):
                self.assertEqual(partitioner._bind_preupload_backend_status_from_environment(), 130)
            receipt_path = work / "artifact-evidence.json"
            self.assertTrue(receipt_path.is_file())
            receipt = json.loads(receipt_path.read_text())
            summary = json.loads((work / "phpunit-run-summary.json").read_text())
            self.assertEqual(receipt["status"], "failed")
            self.assertEqual(receipt["exit_code"], 130)
            self.assertTrue(receipt["cancellation_observed"])
            self.assertTrue(receipt["evidence_validation"]["valid"])
            self.assertEqual(summary["failure_class"], "cancelled")
            self.assertNotEqual(receipt, {"status": "passed"})

    def test_binder_post_replace_cancellation_and_failed_retry_remove_valid_green_receipt(self):
        import json
        import os
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            runner_temp = root / "runner"
            runner_temp.mkdir()
            app = root / "app"
            item = self.make_test_file(app / "tests", "Feature", "AtomicPublish",
                                      ["Tests\\Feature\\AtomicPublish::test_passed"])
            work = runner_temp / "stox-phpunit-evidence-123-2"
            work.mkdir()
            group = self.inventory_row(item)["functional_group"]
            (work / "phpunit-functional-inventory.json").write_text(json.dumps({
                "files": [self.inventory_row(item)], "source_files": 1,
                "discovered_files": 1, "case_count": 1,
                "groups": {group: [str(item.path)]},
            }))
            case = {"case_id": item.case_ids[0], "file": str(item.path),
                    "functional_group": group, "expected": True,
                    "observed_events": ["Finished"], "result": "passed",
                    "duration_seconds": None}
            (work / "phpunit-run-summary.json").write_text(json.dumps({
                "status": "passed", "exit_code": 0, "failure_class": None,
                "stage": "runner", "cases": 1, "partitions": 1,
                "completed_partitions": 1,
                "case_results": {"passed": 1, "skipped": 0, "failed": 0,
                                  "missing": 0, "invalid": 0, "unexpected": 0},
                "attempt_identity": {"run_id": "123", "run_attempt": "2",
                                     "commit_sha": "b" * 40},
                "groups": [{"partition": 1, "suite": "Feature", "exit_code": 0,
                    "status": "passed", "expected_cases": 1, "observed_cases": 1,
                    "functional_group": group, "functional_groups": [group],
                    "cases": [case]}],
            }))
            env = {"RUNNER_TEMP": str(runner_temp), "GITHUB_RUN_ID": "123",
                   "GITHUB_RUN_ATTEMPT": "2", "GITHUB_SHA": "b" * 40,
                   "STOX_PRE_UPLOAD_BACKEND_STATUS": "success"}
            original_writer = partitioner._write_artifact_evidence
            calls = {"count": 0}

            def publish_then_cancel(*args, **kwargs):
                calls["count"] += 1
                if calls["count"] == 1:
                    result = original_writer(args[0], app, *args[2:], **kwargs)
                    self.assertEqual(result, 0)
                    published = json.loads((work / "artifact-evidence.json").read_text())
                    self.assertEqual(published["status"], "passed")
                    self.assertTrue(published["evidence_validation"]["valid"])
                    raise partitioner._ExecutionCancelled("cancel after atomic replace")
                raise OSError("synthetic retry write failure")

            with patch.dict(os.environ, env, clear=False), \
                    patch.object(partitioner, "_write_artifact_evidence", side_effect=publish_then_cancel), \
                    contextlib.redirect_stderr(io.StringIO()):
                self.assertEqual(partitioner._bind_preupload_backend_status_from_environment(), 130)

            self.assertEqual(calls["count"], 2)
            self.assertFalse((work / "artifact-evidence.json").exists(),
                             "a failed cancellation retry must not leave the prior valid green receipt")
            summary = json.loads((work / "phpunit-run-summary.json").read_text())
            self.assertEqual((summary["status"], summary["exit_code"], summary["failure_class"]),
                             ("failed", 130, "cancelled"))
            self.assertTrue(summary["cancellation_observed"])

    def test_binder_write_failure_cannot_leave_runner_unbound_artifact_for_upload(self):
        import os
        with tempfile.TemporaryDirectory() as temporary:
            runner_temp = Path(temporary)
            work = runner_temp / "stox-phpunit-evidence-123-2"
            work.mkdir()
            stale = work / "artifact-evidence.json"
            stale.write_text('{"status":"passed","pre_upload_backend_status":null}\n')
            env = {"RUNNER_TEMP": str(runner_temp), "GITHUB_RUN_ID": "123",
                   "GITHUB_RUN_ATTEMPT": "2", "GITHUB_SHA": "b" * 40,
                   "STOX_PRE_UPLOAD_BACKEND_STATUS": "failure"}
            with patch.dict(os.environ, env, clear=False), \
                    patch.object(partitioner, "_write_artifact_evidence", side_effect=OSError("disk full")), \
                    contextlib.redirect_stderr(io.StringIO()):
                self.assertEqual(partitioner._bind_preupload_backend_status_from_environment(), 1)
            self.assertFalse(stale.exists())

    def test_binder_generic_exception_after_atomic_replace_discards_receipt(self):
        import os
        with tempfile.TemporaryDirectory() as temporary:
            runner_temp = Path(temporary)
            env = {"RUNNER_TEMP": str(runner_temp), "GITHUB_RUN_ID": "123",
                   "GITHUB_RUN_ATTEMPT": "2", "GITHUB_SHA": "b" * 40,
                   "STOX_PRE_UPLOAD_BACKEND_STATUS": "failure"}
            original = partitioner._write_artifact_evidence

            def publish_then_fail(*args, **kwargs):
                self.assertEqual(original(*args, **kwargs), 0)
                self.assertTrue((args[0] / "artifact-evidence.json").is_file())
                raise RuntimeError("post-replace bookkeeping failed")

            with patch.dict(os.environ, env, clear=False), \
                    patch.object(partitioner, "_write_artifact_evidence", side_effect=publish_then_fail), \
                    contextlib.redirect_stderr(io.StringIO()):
                self.assertEqual(partitioner._bind_preupload_backend_status_from_environment(), 1)

            receipt = runner_temp / "stox-phpunit-evidence-123-2" / "artifact-evidence.json"
            self.assertFalse(receipt.exists(), "generic post-replace failures must not leave an uploadable receipt")

    def test_main_cancellation_during_identity_or_artifact_publication_is_reconciled(self):
        import json
        import os
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = partitioner.Path(__file__).resolve().parents[3] / "app"
            for interrupt_at in ("runner-partial-summary", "identity", "artifact", "artifact-after-commit"):
                with self.subTest(interrupt_at=interrupt_at):
                    runner_temp = root / interrupt_at
                    runner_temp.mkdir()
                    original_json_write = partitioner._write_json_atomic
                    original_atomic_write = partitioner._atomic_write_text
                    interrupted = False

                    def interrupt_identity(path, value):
                        nonlocal interrupted
                        if interrupt_at == "identity" and path.name == "phpunit-run-summary.json" and not interrupted:
                            interrupted = True
                            raise partitioner._ExecutionCancelled("synthetic signal during identity binding")
                        return original_json_write(path, value)

                    def interrupt_artifact(path, content):
                        nonlocal interrupted
                        if interrupt_at == "artifact" and path.name == "artifact-evidence.json" and not interrupted:
                            interrupted = True
                            raise partitioner._ExecutionCancelled("synthetic signal during artifact publication")
                        if (interrupt_at == "artifact-after-commit" and path.name == "artifact-evidence.json"
                                and not interrupted):
                            original_atomic_write(path, content)
                            interrupted = True
                            raise partitioner._ExecutionCancelled("synthetic signal after artifact replacement")
                        return original_atomic_write(path, content)

                    def fail_inventory(_app, work):
                        nonlocal interrupted
                        if interrupt_at == "runner-partial-summary":
                            (work / "phpunit-run-summary.json").write_text('{"status":')
                            interrupted = True
                            raise partitioner._ExecutionCancelled("synthetic signal during summary write")
                        return partitioner._write_inventory_failure(
                            work, 1, "infrastructure-or-setup", "", "synthetic inventory failure",
                            0.0, stage="runner")

                    env = {"GITHUB_ACTIONS": "true", "GITHUB_RUN_ID": "123",
                           "GITHUB_RUN_ATTEMPT": "2", "GITHUB_SHA": "a" * 40,
                           "RUNNER_TEMP": str(runner_temp)}
                    with patch.dict(os.environ, env, clear=False), \
                            patch.object(partitioner.Path, "cwd", return_value=app), \
                            patch.object(partitioner, "_run_inventory", side_effect=fail_inventory), \
                            patch.object(partitioner, "_write_json_atomic", side_effect=interrupt_identity), \
                            patch.object(partitioner, "_atomic_write_text", side_effect=interrupt_artifact), \
                            contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
                        self.assertEqual(partitioner.main(), 130)

                    work = runner_temp / "stox-phpunit-evidence-123-2"
                    summary = json.loads((work / "phpunit-run-summary.json").read_text())
                    receipt = json.loads((work / "artifact-evidence.json").read_text())
                    self.assertTrue(interrupted)
                    self.assertTrue(summary["cancellation_observed"])
                    self.assertEqual((summary["status"], summary["exit_code"], summary["failure_class"]),
                                     ("failed", 130, "cancelled"))
                    self.assertEqual((receipt["status"], receipt["exit_code"], receipt["failure_class"]),
                                     ("failed", 130, "cancelled"))
                    self.assertTrue(receipt["evidence_validation"]["valid"])

    def test_main_post_replace_cancellation_with_failed_retry_removes_receipt(self):
        import json
        import os
        with tempfile.TemporaryDirectory() as temporary:
            runner_temp = Path(temporary)
            app = partitioner.Path(__file__).resolve().parents[3] / "app"
            original_write = partitioner._write_inventory_failure

            def failed_inventory(_app, work_dir):
                return original_write(work_dir, 1, "infrastructure-or-setup", "", "fixture", 0,
                                      stage="runner")

            original_atomic_write = partitioner._atomic_write_text
            calls = {"artifact": 0}

            def replace_then_interrupt(path, content):
                if path.name == "artifact-evidence.json":
                    calls["artifact"] += 1
                    if calls["artifact"] == 1:
                        original_atomic_write(path, content)
                        raise partitioner._ExecutionCancelled("cancel immediately after receipt replace")
                    raise OSError("synthetic cancellation receipt retry failure")
                return original_atomic_write(path, content)

            env = {"GITHUB_ACTIONS": "true", "GITHUB_RUN_ID": "123",
                   "GITHUB_RUN_ATTEMPT": "1", "GITHUB_SHA": "a" * 40,
                   "RUNNER_TEMP": str(runner_temp)}
            with patch.dict(os.environ, env, clear=False), \
                    patch.object(partitioner.Path, "cwd", return_value=app), \
                    patch.object(partitioner, "_run_inventory", side_effect=failed_inventory), \
                    patch.object(partitioner, "_atomic_write_text", side_effect=replace_then_interrupt), \
                    contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
                self.assertEqual(partitioner.main(), 130)

            work = runner_temp / "stox-phpunit-evidence-123-1"
            summary = json.loads((work / "phpunit-run-summary.json").read_text())
            self.assertEqual(calls["artifact"], 2)
            self.assertEqual((summary["status"], summary["exit_code"], summary["failure_class"]),
                             ("failed", 130, "cancelled"))
            self.assertFalse((work / "artifact-evidence.json").exists())

    def test_invalid_artifact_evidence_cannot_leave_a_zero_exit_summary_or_receipt(self):
        import json
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            work, app = root / "work", root / "app"
            work.mkdir()
            (work / "phpunit-run-summary.json").write_text(json.dumps({
                "status": "passed", "exit_code": 0, "failure_class": None,
                "attempt_identity": {"run_id": "123", "run_attempt": "1", "commit_sha": "f" * 40},
                "groups": [], "cases": 0, "partitions": 0, "completed_partitions": 0,
                "case_results": {name: 0 for name in
                    ("passed", "skipped", "failed", "missing", "invalid", "unexpected")},
            }))
            self.assertEqual(partitioner._write_artifact_evidence(work, app, "123", "1", "f" * 40), 1)
            summary = json.loads((work / "phpunit-run-summary.json").read_text())
            receipt = json.loads((work / "artifact-evidence.json").read_text())
            self.assertEqual((summary["status"], summary["exit_code"]), ("failed", 1))
            self.assertEqual((receipt["status"], receipt["exit_code"]), ("failed", 1))
            self.assertFalse(receipt["evidence_validation"]["valid"])
            self.assertIn("missing-inventory-evidence", receipt["evidence_validation"]["errors"])

    def test_failure_classes_separate_assertions_fixture_errors_and_setup(self):
        result = SimpleNamespace(stdout="", stderr="SQLSTATE during setUp fixture", returncode=1)
        self.assertEqual(partitioner._failure_class({"case": ["Failed"]}, result, None), "assertion")
        self.assertEqual(partitioner._failure_class({"case": ["Errored"]}, result, None), "fixture-error")
        result.stderr = "domain exception"
        self.assertEqual(partitioner._failure_class({"case": ["Errored"]}, result, None), "test-error")
        self.assertEqual(partitioner._failure_class({}, result, None), "infrastructure-or-setup")

    def test_inventory_failure_writes_a_bounded_aggregate_record(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            app = root / "app"
            app.mkdir()
            work = root / "evidence"
            work.mkdir()
            failed = SimpleNamespace(returncode=2, stdout="secret stdout", stderr="setup failure with secret")
            stdout_log, stderr_log = io.StringIO(), io.StringIO()
            with patch.object(partitioner, "_bounded_subprocess", return_value=failed), \
                    contextlib.redirect_stdout(stdout_log), contextlib.redirect_stderr(stderr_log):
                self.assertEqual(run_inventory(app, work), 2)
            import json
            summary = json.loads((work / "phpunit-run-summary.json").read_text())
            self.assertEqual(summary["stage"], "inventory")
            self.assertEqual(summary["failure_class"], "infrastructure-or-setup")
            diagnostics = (work / "phpunit-inventory.diagnostics.txt").read_text()
            self.assertIn("captured_output=omitted", diagnostics)
            self.assertNotIn("setup failure", diagnostics)
            self.assertNotIn("secret", stdout_log.getvalue() + stderr_log.getvalue())
            self.assertEqual(summary["case_results"]["passed"], 0)
            self.assertEqual(summary["partitions"], 0)
            summary["attempt_identity"] = {"run_id": "123", "run_attempt": "1", "commit_sha": "f" * 40}
            (work / "phpunit-run-summary.json").write_text(json.dumps(summary))
            self.assertEqual(partitioner._write_artifact_evidence(work, app, "123", "1", "f" * 40), 0)
            receipt = json.loads((work / "artifact-evidence.json").read_text())
            self.assertTrue(receipt["evidence_validation"]["valid"])
            self.assertEqual(receipt["failure_class"], "infrastructure-or-setup")
            self.assertEqual(receipt["status"], "failed")

    def test_artifact_reconciliation_does_not_erase_original_failed_classification(self):
        import json
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            work, app = root / "work", root / "app"
            work.mkdir()
            (work / "phpunit-run-summary.json").write_text(json.dumps({
                "status": "failed", "stage": "runner", "failure_class": "assertion",
                "attempt_identity": {"run_id": "123", "run_attempt": "1", "commit_sha": "f" * 40},
                "groups": [], "cases": 0, "partitions": 0, "completed_partitions": 0,
                "case_results": {name: 0 for name in
                    ("passed", "skipped", "failed", "missing", "invalid", "unexpected")},
            }))
            self.assertEqual(partitioner._write_artifact_evidence(work, app, "123", "1", "f" * 40), 1)
            updated = json.loads((work / "phpunit-run-summary.json").read_text())
            evidence = json.loads((work / "artifact-evidence.json").read_text())
            self.assertEqual(updated["failure_class"], "assertion")
            self.assertEqual(evidence["failure_class"], "assertion")
            self.assertFalse(evidence["evidence_validation"]["valid"])


if __name__ == "__main__":
    unittest.main()
