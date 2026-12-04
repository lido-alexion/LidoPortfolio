from __future__ import annotations

import hashlib
import hmac
import json
import os
import sys
import subprocess
import tempfile
import unittest
from contextlib import redirect_stderr, redirect_stdout
from io import StringIO
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).parent))
import ci482_independent_inventory as collector


RUN, ATTEMPT, PR = "47204628323", "1", "492"
HEAD = "d0c301e3bc9de8b6c507ec09f2964de08916223e"
MERGE = "91dd92cdc06c7b39ca724ae881015873733c97da"
KEY = bytes(range(32))
RAW_A, RAW_B, RAW_C = "Tests\\Feature\\HealthTest::testWorks", "Tests\\Feature\\HealthTest::testProvider with 0", "Tests\\Unit\\FormatTest::testFormat"
HASHES = [hmac.new(KEY, value.encode(), hashlib.sha256).hexdigest() for value in (RAW_A, RAW_B, RAW_C)]


def fixture():
    receipt = {"run_id": RUN, "run_attempt": ATTEMPT, "commit_sha": MERGE,
               "acceptance_status": "not-established", "provider_job_conclusion": None,
               "inventory": {"files": [
                   {"path": "Feature/HealthTest.php", "case_count": 2,
                    "case_identities": [{"hmac_sha256": HASHES[0]}, {"hmac_sha256": HASHES[1]}]},
                   {"path": "Unit/FormatTest.php", "case_count": 1,
                    "case_identities": [{"hmac_sha256": HASHES[2]}]},
               ]}}
    digest = hashlib.sha256(json.dumps(receipt, sort_keys=True, separators=(",", ":")).encode()).hexdigest()
    sidecar = {"schema_version": 1, "collector": collector.COLLECTOR, "run_id": RUN,
               "run_attempt": ATTEMPT, "pull_request": PR, "head_sha": HEAD,
               "tested_merge_sha": MERGE, "receipt_sha256": digest,
               "identity_scheme": "attempt-hmac-sha256",
               "discovery_environment": collector.DISCOVERY_ENVIRONMENT, "sources": [
                   {"path": "Feature/HealthTest.php", "case_count": 2, "case_hmacs": sorted(HASHES[:2])},
                   {"path": "Unit/FormatTest.php", "case_count": 1, "case_hmacs": [HASHES[2]]},
               ]}
    return receipt, sidecar, digest


def reconcile(receipt, sidecar, digest):
    return collector.reconcile(receipt, sidecar, receipt_digest=digest, run_id=RUN, attempt=ATTEMPT,
                               pull_request=PR, head_sha=HEAD, tested_merge_sha=MERGE)


class IndependentInventoryTests(unittest.TestCase):
    def test_exact_attempt_source_and_case_hmac_sets_reconcile(self):
        receipt, sidecar, digest = fixture()
        self.assertEqual(reconcile(receipt, sidecar, digest), [])
        safe = json.dumps(sidecar)
        for raw in (RAW_A, RAW_B, RAW_C, "provider_dataset", "hmac_key"):
            self.assertNotIn(raw, safe)

    def test_run_attempt_merge_digest_and_acceptance_replays_fail(self):
        for field, changed, expected in (("run_id", "47204628322", "provider-event-binding-mismatch"),
                                         ("run_attempt", "2", "provider-event-binding-mismatch"),
                                         ("pull_request", "493", "provider-event-binding-mismatch"),
                                         ("head_sha", "e" * 40, "provider-event-binding-mismatch"),
                                         ("tested_merge_sha", HEAD, "provider-event-binding-mismatch"),
                                         ("receipt_sha256", "f" * 64, "receipt-digest-mismatch")):
            receipt, sidecar, digest = fixture()
            sidecar[field] = changed
            self.assertIn(expected, reconcile(receipt, sidecar, digest), field)
        receipt, sidecar, digest = fixture()
        receipt["provider_job_conclusion"] = "success"
        self.assertIn("receipt-acceptance-overstatement", reconcile(receipt, sidecar, digest))

    def test_missing_extra_duplicate_changed_and_malformed_rows_fail(self):
        mutators = (
            lambda rows: rows[0]["case_hmacs"].pop(),
            lambda rows: rows[0]["case_hmacs"].append("a" * 64),
            lambda rows: rows.append(dict(rows[0])),
            lambda rows: rows.pop(),
            lambda rows: rows[0].update(case_hmacs=["x" * 64, HASHES[1]]),
        )
        for mutate in mutators:
            receipt, sidecar, digest = fixture()
            mutate(sidecar["sources"])
            self.assertTrue(reconcile(receipt, sidecar, digest))

    def test_unknown_fields_unsafe_paths_boolean_counts_and_empty_inventory_fail(self):
        for field, value in (("raw_case_ids", ["sensitive"]), ("hmac_key", "secret"),
                             ("provider_dataset", "label")):
            receipt, sidecar, digest = fixture()
            sidecar[field] = value
            self.assertIn("sidecar-fields-invalid", reconcile(receipt, sidecar, digest))
        receipt, sidecar, digest = fixture()
        sidecar["sources"][0]["path"] = "Feature/../../private.php"
        self.assertTrue(reconcile(receipt, sidecar, digest))
        receipt, sidecar, digest = fixture()
        sidecar["sources"][0]["case_count"] = True
        self.assertTrue(reconcile(receipt, sidecar, digest))
        receipt, sidecar, digest = fixture()
        receipt["inventory"]["files"] = []
        self.assertIn("receipt-inventory-missing-or-empty", reconcile(receipt, sidecar, digest))

    def test_collector_runs_independent_phpunit_discovery_and_emits_only_hmac_sidecar(self):
        receipt, _, _ = fixture()
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            app = root / "app"
            tests = app / "tests"
            (tests / "Feature").mkdir(parents=True)
            (tests / "Unit").mkdir()
            (tests / "Feature/HealthTest.php").write_text("<?php")
            (tests / "Unit/FormatTest.php").write_text("<?php")
            work = root / "attempt"
            work.mkdir(mode=0o700)
            key_file = work / "case-identity.key"
            key_file.write_bytes(KEY)
            key_file.chmod(0o600)
            receipt_path = work / "artifact-evidence.json"
            receipt_path.write_text(json.dumps(receipt, sort_keys=True, separators=(",", ":")))
            xml = f'''<?xml version="1.0"?><testsuites xmlns="{collector.XML_NS}">
              <testsuite><testClass name="Tests\\Feature\\HealthTest" file="{tests / 'Feature/HealthTest.php'}">
              <testMethod id="{RAW_A}"/><testMethod id="{RAW_B}"/></testClass>
              <testClass name="Tests\\Unit\\FormatTest" file="{tests / 'Unit/FormatTest.php'}">
              <testMethod id="{RAW_C}"/></testClass></testsuite></testsuites>'''

            invocation = {}

            class Process:
                returncode = 0
                pid = 78901

                def poll(self):
                    return self.returncode

                def communicate(self, timeout):
                    self.assert_timeout = timeout
                    Path(invocation["command"][-1]).write_text(xml)
                    return b"private stdout", b"private stderr"

            def independent_phpunit(command_arg, **kwargs):
                invocation["command"] = command_arg
                self.assertIn("--list-tests-xml", command_arg)
                self.assertEqual(kwargs["cwd"], app)
                self.assertTrue(kwargs["start_new_session"])
                child_env = kwargs["env"]
                self.assertNotIn("SYNTHETIC_PROVIDER_TOKEN", child_env)
                self.assertNotIn("DB_PASSWORD", child_env)
                self.assertEqual(Path(child_env["HOME"]).stat().st_mode & 0o777, 0o700)
                env_file = Path(child_env["LIDO_ENV_PATH"])
                env_text = env_file.read_text()
                self.assertIn("APP_ENV=testing", env_text)
                self.assertIn("DB_CONNECTION=sqlite", env_text)
                self.assertIn("DB_DATABASE=:memory:", env_text)
                self.assertIn("DB_URL=\n", env_text)
                self.assertIn("KITE_API_KEY=", env_text)
                self.assertEqual(env_file.stat().st_mode & 0o777, 0o600)
                self.assertEqual(Path(env_text.split("DB_CONFIG_PATH=", 1)[1].splitlines()[0]).stat().st_mode & 0o777, 0o600)
                return Process()

            with patch.dict(os.environ, {"SYNTHETIC_PROVIDER_TOKEN": "private", "DB_PASSWORD": "private"}), \
                    patch.object(collector.subprocess, "Popen", side_effect=independent_phpunit) as invoked:
                result = collector.collect(app, work, run_id=RUN, attempt=ATTEMPT, pull_request=PR,
                                           head_sha=HEAD, tested_merge_sha=MERGE, receipt_path=receipt_path)
            self.assertEqual(invoked.call_count, 1)
            self.assertEqual(reconcile(receipt, result, hashlib.sha256(receipt_path.read_bytes()).hexdigest()), [])
            output = (work / "independent-expanded-inventory.json").read_text()
            for raw in (RAW_A, RAW_B, RAW_C, KEY.hex()):
                self.assertNotIn(raw, output)
            self.assertFalse(list(work.glob("stox-ci482-discovery-*/independent-list-tests.xml")))
            self.assertEqual((work / "independent-expanded-inventory.json").stat().st_mode & 0o777, 0o600)

    def test_real_synthetic_discovery_process_reconciles_and_rejects_extra_provider_case(self):
        receipt, _, _ = fixture()
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            app = root / "app"
            feature = app / "tests/Feature"
            unit = app / "tests/Unit"
            feature.mkdir(parents=True)
            unit.mkdir(parents=True)
            feature_file = feature / "HealthTest.php"
            unit_file = unit / "FormatTest.php"
            feature_file.write_text("<?php // synthetic PHPUnit source\n")
            unit_file.write_text("<?php // synthetic PHPUnit source\n")
            bin_dir = root / "bin"
            bin_dir.mkdir()

            def attempt(name: str, extra_case: bool) -> tuple[Path, Path]:
                work = root / name
                work.mkdir(mode=0o700)
                (work / "case-identity.key").write_bytes(KEY)
                (work / "case-identity.key").chmod(0o600)
                receipt_path = work / "artifact-evidence.json"
                receipt_path.write_text(json.dumps(receipt, sort_keys=True, separators=(",", ":")))
                extra = f'<testMethod id="{RAW_A} with synthetic provider marker"/>' if extra_case else ""
                xml = f'''<?xml version="1.0"?><testsuites xmlns="{collector.XML_NS}">
                  <testsuite><testClass name="Tests\\Feature\\HealthTest" file="{feature_file}">
                  <testMethod id="{RAW_A}"/><testMethod id="{RAW_B}"/>{extra}</testClass>
                  <testClass name="Tests\\Unit\\FormatTest" file="{unit_file}">
                  <testMethod id="{RAW_C}"/></testClass></testsuite></testsuites>'''
                fake_php = bin_dir / "php"
                fake_php.write_text(
                    f"#!{sys.executable}\nimport pathlib, sys\n"
                    f"pathlib.Path(sys.argv[-1]).write_text({xml!r})\n"
                )
                fake_php.chmod(0o755)
                return work, receipt_path

            original_path = os.environ.get("PATH", "")
            with patch.dict(os.environ, {"PATH": f"{bin_dir}:{original_path}"}, clear=False):
                good_work, good_receipt = attempt("good-attempt", False)
                result = collector.collect(app, good_work, run_id=RUN, attempt=ATTEMPT,
                                           pull_request=PR, head_sha=HEAD, tested_merge_sha=MERGE,
                                           receipt_path=good_receipt)
                actual_digest = hashlib.sha256(good_receipt.read_bytes()).hexdigest()
                self.assertEqual(reconcile(receipt, result, actual_digest), [])
                self.assertTrue((good_work / "independent-expanded-inventory.json").is_file())

                bad_work, bad_receipt = attempt("bad-attempt", True)
                stale_sidecar = bad_work / "independent-expanded-inventory.json"
                stale_sidecar.write_text('{"stale":true}\n')
                with self.assertRaisesRegex(ValueError, "reconciliation failed"):
                    collector.collect(app, bad_work, run_id=RUN, attempt=ATTEMPT,
                                      pull_request=PR, head_sha=HEAD, tested_merge_sha=MERGE,
                                      receipt_path=bad_receipt)
                self.assertFalse(stale_sidecar.exists())

    def test_discovery_failure_timeout_and_cancellation_fail_closed_and_reap_child(self):
        class Process:
            pid = 78901
            returncode = None
            interrupt = False

            def poll(self):
                return self.returncode

            def communicate(self, timeout):
                if self.interrupt:
                    raise KeyboardInterrupt
                raise subprocess.TimeoutExpired(["php"], timeout)

        process = Process()
        with patch.object(collector.subprocess, "Popen", return_value=process), \
                patch.object(collector, "_terminate_process_group") as terminate:
            with self.assertRaises(subprocess.TimeoutExpired):
                collector._run_discovery(["php"], Path("."), {}, Path("missing.xml"))
            terminate.assert_called_once_with(process)

        process = Process()
        process.interrupt = True
        with patch.object(collector.subprocess, "Popen", return_value=process), \
                patch.object(collector, "_terminate_process_group") as terminate:
            with self.assertRaises(KeyboardInterrupt):
                collector._run_discovery(["php"], Path("."), {}, Path("missing.xml"))
            terminate.assert_called_once_with(process)

    def test_failed_phpunit_exit_never_publishes_inventory(self):
        receipt, _, _ = fixture()
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            work = root / "attempt"
            work.mkdir(mode=0o700)
            key_file = work / "case-identity.key"
            key_file.write_bytes(KEY)
            key_file.chmod(0o600)
            receipt_path = work / "artifact-evidence.json"
            receipt_path.write_text(json.dumps(receipt, sort_keys=True, separators=(",", ":")))
            app = root / "app"
            app.mkdir()

            class FailedProcess:
                returncode = 1
                pid = 78901

                def poll(self):
                    return self.returncode

                def communicate(self, timeout):
                    return b"private failure", b"private provider data"

            with patch.object(collector.subprocess, "Popen", return_value=FailedProcess()):
                with self.assertRaisesRegex(ValueError, "discovery failed"):
                    collector.collect(app, work, run_id=RUN, attempt=ATTEMPT, pull_request=PR,
                                      head_sha=HEAD, tested_merge_sha=MERGE, receipt_path=receipt_path)
            self.assertFalse((work / "independent-expanded-inventory.json").exists())

    def test_non_private_attempt_directory_is_rejected_before_phpunit(self):
        receipt, _, _ = fixture()
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            work = root / "attempt"
            work.mkdir(mode=0o755)
            work.chmod(0o755)
            key_file = work / "case-identity.key"
            key_file.write_bytes(KEY)
            key_file.chmod(0o600)
            receipt_path = work / "artifact-evidence.json"
            receipt_path.write_text(json.dumps(receipt, sort_keys=True, separators=(",", ":")))
            with patch.object(collector.subprocess, "Popen") as invoked:
                with self.assertRaisesRegex(ValueError, "not private"):
                    collector.collect(root / "app", work, run_id=RUN, attempt=ATTEMPT,
                                      pull_request=PR, head_sha=HEAD, tested_merge_sha=MERGE,
                                      receipt_path=receipt_path)
            invoked.assert_not_called()

    def test_cli_diagnostics_do_not_echo_raw_collector_errors(self):
        out, err = StringIO(), StringIO()
        args = ["--app-dir", ".", "--work-dir", ".", "--receipt", "receipt.json",
                "--run-id", RUN, "--attempt", ATTEMPT, "--pull-request", PR,
                "--head", HEAD, "--tested-merge", MERGE]
        with patch.object(collector, "collect", side_effect=ValueError("SYNTHETIC_PRIVATE_MARKER")):
            with redirect_stdout(out), redirect_stderr(err):
                self.assertEqual(collector.main(args), 1)
        self.assertNotIn("SYNTHETIC_PRIVATE_MARKER", out.getvalue() + err.getvalue())
        self.assertIn("ValueError", err.getvalue())


if __name__ == "__main__":
    unittest.main()
