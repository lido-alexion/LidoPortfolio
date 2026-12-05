from __future__ import annotations

from pathlib import Path
import sys
import tempfile
import subprocess
import unittest
from unittest.mock import patch
import xml.etree.ElementTree as ET


ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "scripts"))
import ci482_native_mysql_diagnostic as diagnostic
import ci_test_diagnostics as contract


def hosted_env():
    return {
        "GITHUB_ACTIONS": "true", "RUNNER_ENVIRONMENT": "github-hosted",
        "GITHUB_EVENT_NAME": "pull_request", "GITHUB_REPOSITORY": diagnostic.EXPECTED_REPOSITORY,
        "GITHUB_REF": "refs/pull/501/merge",
        "GITHUB_WORKFLOW_REF": f"{diagnostic.EXPECTED_REPOSITORY}/{diagnostic.WORKFLOW_PATH}@refs/pull/501/merge",
        "GITHUB_WORKFLOW_SHA": "a" * 40, "GITHUB_SHA": "a" * 40,
        "STOX_DIAGNOSTIC_SOURCE_SHA": diagnostic.EXPECTED_SOURCE,
        "APP_ENV": "testing", "DB_CONNECTION": "mysql", "DB_HOST": "127.0.0.1",
        "DB_PORT": "3306", "DB_DATABASE": "lidoportfolio_ci", "DB_USERNAME": "root",
        "DB_PASSWORD": "root", "DB_URL": "", "DB_SOCKET": "",
    }


def junit(*, classname=None, skipped=False, failed=False, tests=1):
    classname = classname or diagnostic.TARGET_CLASS
    root = ET.Element("testsuite", tests=str(tests), failures=str(int(failed)), errors="0", skipped=str(int(skipped)))
    for index in range(tests):
        case = ET.SubElement(root, "testcase", classname=classname, name=f"testCase{index}")
        if skipped:
            ET.SubElement(case, "skipped")
        if failed:
            ET.SubElement(case, "failure", message="synthetic")
    return ET.tostring(root)


class NativeMysqlDiagnosticTests(unittest.TestCase):
    def test_pr_workflow_provenance_and_fixed_hosted_database_are_required(self):
        diagnostic.validate_hosted_identity(hosted_env())
        diagnostic.validate_database_environment(hosted_env())
        for key, value in (("RUNNER_ENVIRONMENT", "self-hosted"),
                           ("GITHUB_EVENT_NAME", "workflow_dispatch"),
                           ("GITHUB_REF", "refs/heads/attacker"),
                           ("GITHUB_WORKFLOW_REF", "attacker.yml@refs/pull/501/merge"),
                           ("GITHUB_WORKFLOW_SHA", "b" * 40),
                           ("STOX_DIAGNOSTIC_SOURCE_SHA", "b" * 40)):
            env = hosted_env()
            env[key] = value
            with self.subTest(key=key), self.assertRaisesRegex(ValueError, "hosted_identity"):
                diagnostic.validate_hosted_identity(env)
        for key, value in (("DB_HOST", "localhost"), ("DB_DATABASE", "external"),
                           ("DB_URL", "mysql://outside/db"), ("DB_SOCKET", "/tmp/mysql.sock"),
                           ("DB_PASSWORD", "")):
            env = hosted_env()
            env[key] = value
            with self.subTest(key=key), self.assertRaisesRegex(ValueError, "database_guard"):
                diagnostic.validate_database_environment(env)

    def test_child_process_gets_only_allowlisted_ephemeral_settings(self):
        env = hosted_env() | {"GITHUB_TOKEN": "secret", "ACTIONS_RUNTIME_TOKEN": "runtime",
                              "PRIVATE_SECRET": "no", "GITHUB_WORKFLOW_REF": "workflow"}
        child = diagnostic.child_environment(env)
        self.assertEqual(child["DB_PASSWORD"], "root")
        for forbidden in ("GITHUB_TOKEN", "ACTIONS_RUNTIME_TOKEN", "PRIVATE_SECRET", "GITHUB_WORKFLOW_REF"):
            self.assertNotIn(forbidden, child)

    def test_tracked_source_snapshot_detects_tracked_file_edits(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            subprocess.run(["git", "init", "-q"], cwd=root, check=True)
            subprocess.run(["git", "config", "user.name", "Diagnostic Test"], cwd=root, check=True)
            subprocess.run(["git", "config", "user.email", "diagnostic@example.invalid"], cwd=root, check=True)
            target = root / "app" / diagnostic.TARGET_FILE
            target.parent.mkdir(parents=True)
            target.write_text("<?php // pinned synthetic test source\n")
            subprocess.run(["git", "add", "."], cwd=root, check=True)
            subprocess.run(["git", "commit", "-qm", "fixture"], cwd=root, check=True)
            source_sha = subprocess.run(["git", "rev-parse", "HEAD"], cwd=root, check=True,
                                        capture_output=True, text=True).stdout.strip()
            digest = diagnostic.tracked_source_digest(root)
            with patch.object(diagnostic, "EXPECTED_SOURCE", source_sha):
                self.assertEqual(diagnostic.validate_source(root), digest)
                target.write_text("<?php // changed tracked test source\n")
                with self.assertRaisesRegex(ValueError, "source_identity"):
                    diagnostic.validate_source(root, digest)

    def test_junit_case_identity_and_terminal_outcome_establish_success(self):
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / "result.xml"
            path.write_bytes(junit(tests=3))
            self.assertEqual(diagnostic.parse_junit(path), ("passed", True))
            path.write_bytes(junit(skipped=True))
            self.assertEqual(diagnostic.parse_junit(path), ("test_skipped", False))
            path.write_bytes(junit(failed=True))
            self.assertEqual(diagnostic.parse_junit(path), ("assertion_failure", False))
            path.write_bytes(junit(classname="Tests\\Feature\\OtherTest"))
            self.assertEqual(diagnostic.parse_junit(path), ("unknown", False))
            path.write_bytes(junit(tests=0))
            self.assertEqual(diagnostic.parse_junit(path), ("unknown", False))
            path.write_text("<testsuite tests='1'")
            self.assertEqual(diagnostic.parse_junit(path), ("unknown", False))
            path.write_bytes(b"x" * (diagnostic.MAX_JUNIT_BYTES + 1))
            self.assertEqual(diagnostic.parse_junit(path), ("unknown", False))

    def test_sqlstate_category_stack_and_truncation_are_bounded(self):
        raw = "PDOException SQLSTATE[40001] at app/tests/Feature/ExampleTest.php:44 private query"
        self.assertEqual(contract.classify_failure(raw), ("database_exception", "40001"))
        self.assertIsNone(contract.safe_location(raw + "\napp/tests/Feature/OtherTest.php:9", ROOT))
        self.assertIsNone(contract.safe_location("SQLSTATE[40001] /etc/passwd:8", ROOT))
        exact_path = ROOT / "scripts/tests/test_ci482_native_mysql_diagnostic.py"
        self.assertEqual(contract.safe_location(f"at {exact_path}:44", ROOT),
                         "scripts/tests/test_ci482_native_mysql_diagnostic.py:44")
        self.assertEqual(contract.evidence_line(stage="test_process", category="database_exception",
                                                sqlstate="40001", timeout=False, location=None,
                                                test_identity="ScreenerVersionAllocationConcurrencyTest"),
                         "test=ScreenerVersionAllocationConcurrencyTest stage=test_process category=database_exception sqlstate=40001 timeout=false location=unknown")
        for output in ("SQLSTATE[40001] SQLSTATE[HY000]", "SQLSTATE[123]", "SQLSTATE[]"):
            self.assertIsNone(contract.classify_failure(output)[1])
        line = contract.evidence_line(stage="raw", category="secret", sqlstate="123",
                                      timeout=None, location="/tmp/private.php:1")
        self.assertEqual(line, "test=unknown stage=unknown category=unknown sqlstate=unknown timeout=unknown location=unknown")

    def test_capture_is_bounded_and_process_timeout_is_explicit(self):
        command = [sys.executable, "-c", "import sys; sys.stdout.write('x'*100); sys.stderr.write('y'*100)"]
        with patch.object(diagnostic, "MAX_CAPTURE_BYTES", 16):
            code, output, timeout, truncated = diagnostic._bounded_capture(command, ROOT, {}, 5)
        self.assertEqual(code, 0)
        self.assertTrue(truncated)
        self.assertEqual(output, "x" * 16 + "\n" + "y" * 16)
        _code, _output, timeout, _truncated = diagnostic._bounded_capture(
            [sys.executable, "-c", "import time; time.sleep(2)"], ROOT, {}, 0.05
        )
        self.assertTrue(timeout)

    def test_exact_test_command_is_fixed_and_no_source_change_is_accepted(self):
        source = Path("/isolated/source")
        with patch.object(diagnostic, "validate_hosted_identity"), patch.object(
            diagnostic, "validate_source", return_value="snapshot"
        ), patch.object(diagnostic, "validate_database_environment"), patch.object(
            diagnostic, "_prepare", return_value=None
        ), patch.object(diagnostic, "parse_junit", return_value=("passed", True)), patch.object(
            diagnostic, "_bounded_capture", return_value=(0, "arbitrary stdout", False, False)
        ) as execute:
            # Avoid a real temp directory path while exercising command construction.
            with patch.object(diagnostic.tempfile, "TemporaryDirectory") as temp_dir:
                temp_dir.return_value.__enter__.return_value = "/tmp"
                result = diagnostic.run(source, hosted_env())
        self.assertEqual(result, ("passed", None, "test_process", False, None))
        self.assertEqual(execute.call_args.args[0][-2:], [diagnostic.TARGET_FILE,
                                                         "--filter=ScreenerVersionAllocationConcurrencyTest"])


if __name__ == "__main__":
    unittest.main()
