from __future__ import annotations

from pathlib import Path
import json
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
        case = ET.SubElement(root, "testcase", classname=classname.replace("\\", "."), name=f"testCase{index}")
        if skipped:
            ET.SubElement(case, "skipped")
        if failed:
            ET.SubElement(case, "failure", message="synthetic")
    return ET.tostring(root)


class NativeMysqlDiagnosticTests(unittest.TestCase):
    def test_fixed_test_source_is_exact_pr496_commit(self):
        self.assertEqual(diagnostic.EXPECTED_SOURCE, "8bd0e92db1c1b18f65387a59472fccd574e9f1ac")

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

    def test_nested_junit_rollup_is_counted_once_and_malformed_totals_rejected(self):
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / "nested.xml"
            root = ET.Element("testsuites")
            outer = ET.SubElement(root, "testsuite", tests="1", errors="0", failures="0", skipped="0")
            inner = ET.SubElement(outer, "testsuite", tests="1", errors="0", failures="0", skipped="0")
            case = ET.SubElement(inner, "testcase", classname=diagnostic.TARGET_CLASS.replace("\\", "."), name="testKnownFailure")
            path.write_bytes(ET.tostring(root))
            self.assertEqual(diagnostic.parse_junit(path), ("passed", "target"))
            outer.set("tests", "2")
            path.write_bytes(ET.tostring(root))
            self.assertEqual(diagnostic.parse_junit(path), ("unknown", "ambiguous"))
            outer.set("tests", "1")
            case.set("classname", "SyntheticDiagnosticPositiveControlTest")
            ET.SubElement(case, "error", type="PDOException").text = "SQLSTATE[40001] diagnostic positive control"
            for suite in (outer, inner):
                suite.set("errors", "1")
            path.write_bytes(ET.tostring(root))
            self.assertEqual(diagnostic._junit_control(path, "SyntheticDiagnosticPositiveControlTest"), ("captured", "target", "PDOException"))
            outer.set("errors", "0")
            path.write_bytes(ET.tostring(root))
            self.assertEqual(diagnostic._junit_control(path, "SyntheticDiagnosticPositiveControlTest"), ("unknown", "ambiguous", None))

    def test_junit_case_identity_and_terminal_outcome_establish_success(self):
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / "result.xml"
            path.write_bytes(junit(tests=3))
            self.assertEqual(diagnostic.parse_junit(path), ("passed", "target"))
            path.write_bytes(junit(skipped=True))
            self.assertEqual(diagnostic.parse_junit(path), ("test_skipped", "target"))
            path.write_bytes(junit(failed=True))
            self.assertEqual(diagnostic.parse_junit(path), ("assertion_failure", "target"))
            path.write_bytes(junit(classname="Tests\\Feature\\OtherTest"))
            self.assertEqual(diagnostic.parse_junit(path), ("unknown", "missing"))
            path.write_bytes(junit(tests=0))
            self.assertEqual(diagnostic.parse_junit(path), ("unknown", "missing"))
            mixed = ET.Element("testsuite", tests="2")
            ET.SubElement(mixed, "testcase", classname=diagnostic.TARGET_CLASS.replace("\\", "."), name="target")
            ET.SubElement(mixed, "testcase", classname="Tests\\Feature\\OtherTest", name="other")
            path.write_bytes(ET.tostring(mixed))
            self.assertEqual(diagnostic.parse_junit(path), ("unknown", "ambiguous"))
            path.write_text("<testsuite tests='1'")
            self.assertEqual(diagnostic.parse_junit(path), ("unknown", "ambiguous"))
            path.write_bytes(b"x" * (diagnostic.MAX_JUNIT_BYTES + 1))
            self.assertEqual(diagnostic.parse_junit(path), ("unknown", "ambiguous"))
            path.unlink()
            self.assertEqual(diagnostic.parse_junit(path), ("unknown", "missing"))

    def test_junit_exception_details_are_read_only_for_the_confirmed_target(self):
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / "result.xml"
            root = ET.Element("testsuite", tests="1")
            case = ET.SubElement(root, "testcase", classname=diagnostic.TARGET_CLASS.replace("\\", "."), name="case")
            ET.SubElement(case, "error", type="PDOException", message="SQLSTATE[HY000] secret=hidden")
            path.write_bytes(ET.tostring(root))
            details = diagnostic.junit_failure_details(path)
            self.assertIn("PDOException", details)
            self.assertIn("SQLSTATE[HY000]", details)
            self.assertNotIn("secret=hidden", contract.evidence_line(
                stage="test_process", category="database_exception", sqlstate="HY000",
                timeout=False, location=None, junit_identity="target",
                exception_class=contract.safe_exception_class(details), exit_code=1,
            ))
            case.set("classname", "Tests\\Feature\\OtherTest")
            path.write_bytes(ET.tostring(root))
            self.assertEqual(diagnostic.junit_failure_details(path), "")

    def test_target_structured_failure_class_frames_phase_and_child_marker(self):
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / "result.xml"
            root = ET.Element("testsuite", tests="1", errors="1", failures="0", skipped="0")
            case = ET.SubElement(root, "testcase", classname=diagnostic.TARGET_CLASS.replace("\\", "."), name="testTarget")
            ET.SubElement(case, "error", type="Error", message=(
                "control says PDOException /home/runner/private.php:12\n"
                "at /outside/vendor.php:4\n"
                f"at {ROOT / 'scripts/tests/test_ci482_native_mysql_diagnostic.py'}:23\n"
                f"at {ROOT / 'scripts/tests/test_ci482_native_mysql_diagnostic.py'}:24"
            ))
            path.write_bytes(ET.tostring(root))
            exception, state, location, category = diagnostic.target_junit_failure_evidence(path, ROOT)
            self.assertEqual(exception, "Error")
            self.assertIsNone(state)
            self.assertEqual(location, "scripts/tests/test_ci482_native_mysql_diagnostic.py:23")
            self.assertEqual(category, "unclassified_exception")

            case.find("error").set("type", "Exception")
            path.write_bytes(ET.tostring(root))
            exception, state, _location, category = diagnostic.target_junit_failure_evidence(path, ROOT)
            self.assertEqual(exception, "Exception")
            self.assertEqual(category, "unclassified_exception")
            self.assertIsNone(state)

            case.find("error").set(
                "type", "Symfony\\Component\\Process\\Exception\\ProcessFailedException"
            )
            path.write_bytes(ET.tostring(root))
            exception, state, location, category = diagnostic.target_junit_failure_evidence(path, ROOT)
            self.assertEqual(exception, "ProcessFailedException")
            self.assertEqual(category, "child_process_exception")
            self.assertIsNone(state)
            self.assertEqual(location, "scripts/tests/test_ci482_native_mysql_diagnostic.py:23")

            self.assertEqual(diagnostic.target_failure_phase(
                f"Test Errored ({diagnostic.TARGET_CLASS}::testTarget)\n"
                "Test Errored (SyntheticDiagnosticPositiveControlTest::testKnownFailure)"
            ), "errored")
            self.assertEqual(contract.exact_exception_class("\\Exception"), "Exception")
            self.assertEqual(contract.exact_exception_class("\\Error"), "Error")
            for suffix, label in (
                ("ProcessFailedException", "ProcessFailedException"),
                ("ProcessTimedOutException", "ProcessTimedOutException"),
                ("ProcessSignaledException", "ProcessSignaledException"),
                ("ProcessStartFailedException", "ProcessStartFailedException"),
                ("RuntimeException", "ProcessRuntimeException"),
                ("LogicException", "ProcessLogicException"),
                ("InvalidArgumentException", "ProcessInvalidArgumentException"),
            ):
                fqcn = "Symfony\\Component\\Process\\Exception\\" + suffix
                self.assertEqual(contract.exact_exception_class(fqcn), label)
                self.assertIn(label, contract.CHILD_PROCESS_CLASSES)
            self.assertIsNone(contract.exact_exception_class("SecretLeakingException"))

    def test_native_target_receipt_ignores_control_like_stdout_for_class_and_sqlstate(self):
        def native_process(command, *_args):
            junit_path = Path(command[command.index("--log-junit") + 1])
            root = ET.Element("testsuite", tests="1", errors="1", failures="0", skipped="0")
            case = ET.SubElement(root, "testcase", classname=diagnostic.TARGET_CLASS.replace("\\", "."), name="testTarget")
            ET.SubElement(case, "error", type="Error", message="target-side failure without SQLSTATE")
            junit_path.write_bytes(ET.tostring(root))
            return 2, "PDOException SQLSTATE[40001] control-only contamination", False, False

        events = f"Test Errored ({diagnostic.TARGET_CLASS}::testTarget)"
        with patch.object(diagnostic, "validate_hosted_identity"), patch.object(
            diagnostic, "validate_source", return_value="snapshot"
        ), patch.object(diagnostic, "validate_database_environment"), patch.object(
            diagnostic, "_prepare", return_value=None
        ), patch.object(diagnostic, "_positive_control", return_value=(True, diagnostic.DiagnosticResult(
            "passed", None, "test_process", False, None, "target", control_status="passed"
        ))), patch.object(diagnostic, "_phpunit_discovery", return_value=None), patch.object(
            diagnostic, "_read_bounded", return_value=(events, False)
        ), patch.object(diagnostic, "_bounded_capture", side_effect=native_process):
            result = diagnostic.run(Path("/isolated/source"), hosted_env())
        self.assertEqual(result.junit_identity, "target")
        self.assertEqual(result.exception_class, "Error")
        self.assertIsNone(result.sqlstate)
        self.assertEqual(result.category, "unclassified_exception")
        self.assertEqual(result.failure_phase, "errored")
        self.assertFalse(result.child_process)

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
                                                test_identity="ScreenerVersionAllocationConcurrencyTest",
                                                junit_identity="missing", exception_class="PDOException",
                                                exit_code=255, capture_truncated=False),
                         "test=ScreenerVersionAllocationConcurrencyTest identity=missing stage=test_process "
                         "category=database_exception exception=PDOException sqlstate=40001 timeout=false "
                         "truncated=false exit_code=255 location=unknown phpunit_event=unknown "
                         "target_discovery=unknown runner_stage=unknown failure_phase=unknown child_process=unknown")
        for output in ("SQLSTATE[40001] SQLSTATE[HY000]", "SQLSTATE[123]", "SQLSTATE[]"):
            self.assertIsNone(contract.classify_failure(output)[1])
        line = contract.evidence_line(stage="raw", category="secret", sqlstate="123",
                                      timeout=None, location="/tmp/private.php:1",
                                      test_identity="KnownClass", junit_identity="ambiguous",
                                      exception_class="SecretLeakingException", exit_code=999)
        self.assertEqual(line, "test=KnownClass identity=ambiguous stage=unknown category=unknown "
                         "exception=unknown sqlstate=unknown timeout=unknown truncated=unknown "
                         "exit_code=unknown location=unknown phpunit_event=unknown target_discovery=unknown "
                         "runner_stage=unknown failure_phase=unknown child_process=unknown")

    def test_phpunit_startup_categories_and_event_fields_are_allowlisted(self):
        samples = (
            ("PHPUnit Unknown option --bad-option secret=token", "phpunit_cli_error"),
            ("Could not read configuration file /private/path/phpunit.xml secret=token",
             "phpunit_configuration_error"),
            ("Error while loading bootstrap file: auth-token=hidden", "phpunit_bootstrap_error"),
            ("Test file not found /runner/private/Test.php", "test_discovery_error"),
        )
        for raw, expected in samples:
            with self.subTest(expected=expected):
                self.assertEqual(contract.classify_phpunit_startup(raw), expected)
                receipt = contract.evidence_line(
                    stage="preflight", category=expected, sqlstate=None, timeout=False,
                    location=None, test_identity="ScreenerVersionAllocationConcurrencyTest",
                    junit_identity="missing", exit_code=2, phpunit_event="target_discovery",
                    target_discovery="missing",
                )
                self.assertNotIn("token", receipt)
                self.assertNotIn("hidden", receipt)
                self.assertNotIn("/private", receipt)
                self.assertIn("phpunit_event=target_discovery", receipt)
                self.assertIn("target_discovery=missing", receipt)

        with patch.object(diagnostic, "_bounded_capture", return_value=(
            2, "Could not read configuration file /private/phpunit.xml token=hidden", False, False
        )):
            result = diagnostic._phpunit_discovery(Path("/isolated/app"), {})
        self.assertEqual(result.category, "phpunit_configuration_error")
        self.assertEqual(result.exit_code, 2)
        self.assertEqual(result.junit_identity, "missing")
        receipt = contract.evidence_line(
            stage=result.stage, category=result.category, sqlstate=result.sqlstate,
            timeout=result.timeout, location=result.location, junit_identity=result.junit_identity,
            exit_code=result.exit_code, phpunit_event=result.phpunit_event,
            target_discovery=result.target_discovery,
        )
        self.assertNotIn("/private", receipt)
        self.assertNotIn("hidden", receipt)

    def test_discovery_requires_the_pinned_class_test_list_entry(self):
        expected = " - " + diagnostic.TARGET_CLASS + "::test_synthetic\n"
        self.assertTrue(diagnostic._target_was_discovered("Available tests:\n" + expected))
        self.assertFalse(diagnostic._target_was_discovered(
            "Available tests:\n - Tests\\Feature\\OtherTest::test_synthetic\n"))
        self.assertFalse(diagnostic._target_was_discovered(
            "secret=" + diagnostic.TARGET_CLASS + "::test_synthetic\n"))

    def test_exit_two_without_junit_stays_missing_and_never_persists_raw_output(self):
        raw = "PHPUnit Unknown option --private-option secret=not-for-artifact"
        with tempfile.TemporaryDirectory() as temp:
            class RetainedTemporaryDirectory:
                def __init__(self, **_kwargs):
                    pass

                def __enter__(self):
                    return temp

                def __exit__(self, *_args):
                    return False

            with patch.object(diagnostic, "validate_hosted_identity"), patch.object(
                diagnostic, "validate_source", return_value="snapshot"
            ), patch.object(diagnostic, "validate_database_environment"), patch.object(
                diagnostic, "_prepare", return_value=None
            ), patch.object(diagnostic, "_positive_control", return_value=(True, diagnostic.DiagnosticResult(
                "passed", None, "test_process", False, None, "target", control_status="passed"
            ))), patch.object(diagnostic, "_phpunit_discovery", return_value=None
            ), patch.object(diagnostic.tempfile, "TemporaryDirectory", RetainedTemporaryDirectory), patch.object(
                diagnostic, "_bounded_capture", side_effect=[
                    (2, raw, False, False),
                ]
            ):
                result = diagnostic.run(Path("/isolated/source"), hosted_env())
            self.assertEqual(result.category, "phpunit_cli_error")
            self.assertEqual(result.exit_code, 2)
            self.assertEqual(result.junit_identity, "missing")
            self.assertEqual(result.target_discovery, "confirmed")
            receipt = contract.evidence_line(
                stage=result.stage, category=result.category, sqlstate=result.sqlstate,
                timeout=result.timeout, location=result.location, junit_identity=result.junit_identity,
                exit_code=result.exit_code, phpunit_event=result.phpunit_event,
                target_discovery=result.target_discovery,
            )
            self.assertNotIn("not-for-artifact", receipt)
            self.assertEqual([path for path in Path(temp).rglob("*") if path.is_file()], [])

    def test_adversarial_startup_output_becomes_safe_structured_receipt(self):
        secret = "db-password=super-secret"
        startup = ("PHP Fatal error: Uncaught PDOException: SQLSTATE[HY000] " + secret
                   + " in /home/runner/work/private/app/bootstrap.php:12")
        self.assertEqual(contract.safe_exception_class(startup), "PDOException")
        category, state = contract.classify_failure(startup)
        self.assertEqual((category, state), ("database_exception", "HY000"))
        line = contract.evidence_line(
            stage="test_process", category=category, sqlstate=state, timeout=False,
            location=None, test_identity="ScreenerVersionAllocationConcurrencyTest",
            junit_identity="missing", exception_class=contract.safe_exception_class(startup),
            exit_code=255, capture_truncated=False,
        )
        self.assertIn("identity=missing", line)
        self.assertIn("exception=PDOException", line)
        self.assertIn("sqlstate=HY000", line)
        self.assertIn("exit_code=255", line)
        self.assertNotIn(secret, line)
        self.assertNotIn("runner/work", line)

        ambiguous = "PDOException: SQLSTATE[40001] then SQLSTATE[HY000] token=other-secret"
        category, state = contract.classify_failure(ambiguous)
        self.assertIsNone(state)
        safe = contract.evidence_line(
            stage="test_process", category=category, sqlstate=state, timeout=False,
            location=None, test_identity="ScreenerVersionAllocationConcurrencyTest",
            junit_identity="ambiguous",
            exception_class=contract.safe_exception_class(ambiguous), exit_code=1,
            capture_truncated=False,
        )
        self.assertNotIn("other-secret", safe)
        self.assertIn("identity=ambiguous", safe)
        self.assertIn("sqlstate=unknown", safe)

        arbitrary = "Uncaught SecretLeakingException: auth-token=top-secret"
        self.assertIsNone(contract.safe_exception_class(arbitrary))
        self.assertNotIn("top-secret", contract.evidence_line(
            stage="test_process", category="unknown", sqlstate=None, timeout=False, location=None,
            junit_identity="missing", exception_class=contract.safe_exception_class(arbitrary),
            exit_code=255,
        ))

    def test_phpunit_early_startup_failure_keeps_classification_without_junit(self):
        raw = "Uncaught PDOException: SQLSTATE[HY000] password=secret-value"
        with tempfile.TemporaryDirectory() as temp:
            class RetainedTemporaryDirectory:
                def __init__(self, **_kwargs):
                    pass

                def __enter__(self):
                    return temp

                def __exit__(self, *_args):
                    return False

            with patch.object(diagnostic, "validate_hosted_identity"), patch.object(
                diagnostic, "validate_source", return_value="snapshot"
            ), patch.object(diagnostic, "validate_database_environment"), patch.object(
                diagnostic, "_prepare", return_value=None
            ), patch.object(diagnostic, "_positive_control", return_value=(True, diagnostic.DiagnosticResult(
                "passed", None, "test_process", False, None, "target", control_status="passed"
            ))), patch.object(diagnostic, "_phpunit_discovery", return_value=None
            ), patch.object(diagnostic.tempfile, "TemporaryDirectory", RetainedTemporaryDirectory), patch.object(
                diagnostic, "_bounded_capture", side_effect=[
                    (255, raw, False, False),
                ]
            ):
                result = diagnostic.run(Path("/isolated/source"), hosted_env())
            retained_files = [path for path in Path(temp).rglob("*") if path.is_file()]
            self.assertEqual(retained_files, [])
        self.assertEqual(result.category, "database_exception")
        self.assertEqual(result.sqlstate, "HY000")
        self.assertEqual(result.junit_identity, "missing")
        self.assertEqual(result.exception_class, "PDOException")
        self.assertEqual(result.exit_code, 255)
        self.assertEqual(result.phpunit_event, "test_execution")
        self.assertEqual(result.target_discovery, "confirmed")
        receipt = contract.evidence_line(
            stage=result.stage, category=result.category, sqlstate=result.sqlstate,
            timeout=result.timeout, location=result.location, junit_identity=result.junit_identity,
            exception_class=result.exception_class, exit_code=result.exit_code,
        )
        self.assertNotIn("secret-value", receipt)

    def test_database_probe_requires_approved_mysql_version_and_schema(self):
        with patch.object(diagnostic, "_bounded_capture", return_value=(0, "database_ok\n", False, False)) as probe:
            self.assertIsNone(diagnostic._verify_database(Path("/isolated/app"), hosted_env()))
        command = probe.call_args.args[0]
        self.assertEqual(command[:2], ["php", "-r"])
        self.assertIn("VERSION()", command[2])
        self.assertIn("lidoportfolio_ci", command[2])
        with patch.object(diagnostic, "_bounded_capture", return_value=(65, "secret host", False, False)):
            result = diagnostic._verify_database(Path("/isolated/app"), hosted_env())
        line = contract.evidence_line(
            stage=result.stage, category=result.category, sqlstate=result.sqlstate,
            timeout=result.timeout, location=result.location, junit_identity=result.junit_identity,
            exception_class=result.exception_class, exit_code=result.exit_code,
        )
        self.assertNotIn("secret host", line)
        self.assertEqual(result.category, "preflight_failed")
        with patch.object(diagnostic, "_bounded_capture",
                          return_value=(255, "PDOException SQLSTATE[HY000] db-password=hidden", False, False)):
            result = diagnostic._verify_database(Path("/isolated/app"), hosted_env())
        receipt = contract.evidence_line(
            stage=result.stage, category=result.category, sqlstate=result.sqlstate,
            timeout=result.timeout, location=result.location, junit_identity=result.junit_identity,
            exception_class=result.exception_class, exit_code=result.exit_code,
        )
        self.assertEqual(result.category, "database_exception")
        self.assertEqual(result.sqlstate, "HY000")
        self.assertEqual(result.exception_class, "PDOException")
        self.assertNotIn("db-password", receipt)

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

    def test_phpunit_125_execution_lifecycle_and_exact_target_identity(self):
        self.assertEqual(diagnostic._runner_stage(""), "unknown")
        self.assertEqual(diagnostic._runner_stage("PHPUnit Started\nTest Runner Configured"), "bootstrap")
        self.assertEqual(diagnostic._runner_stage("Bootstrap Finished\nTest Suite Loaded"), "discovery")
        self.assertEqual(diagnostic._runner_stage("Test Suite Loaded (1 test)"), "discovery")
        self.assertEqual(diagnostic._runner_stage("Test Runner Execution Started (1 test)"), "test_execution")
        self.assertTrue(diagnostic._event_confirms_target(
            f"Test Suite Started ({diagnostic.TARGET_CLASS}, 1 test)", diagnostic.TARGET_CLASS
        ))
        self.assertFalse(diagnostic._event_confirms_target(
            "Test Suite Started (Tests\\Feature\\OtherTest, 1 test)", diagnostic.TARGET_CLASS
        ))

    def test_positive_control_must_capture_expected_exception_in_junit_and_events(self):
        with tempfile.TemporaryDirectory() as directory:
            temp = Path(directory)

            def control_process(command, _cwd, _env, _timeout):
                junit_path = Path(command[command.index("--log-junit") + 1])
                event_path = Path(command[command.index("--log-events-text") + 1])
                root = ET.Element("testsuite", tests="1", errors="1", failures="0", skipped="0")
                case = ET.SubElement(root, "testcase", classname="Tests.Feature.SyntheticDiagnosticPositiveControlTest",
                                     name="testKnownFailure")
                ET.SubElement(case, "error", type="PDOException", message="SQLSTATE[40001] synthetic")
                junit_path.write_bytes(ET.tostring(root))
                event_path.write_text(
                    "PHPUnit Started\nTest Runner Configured\nBootstrap Finished\n"
                    "Test Runner Execution Started (1 test)\n"
                    f"Test Suite Started ({diagnostic.CONTROL_CLASS}, 1 test)\n"
                    f"Test Errored ({diagnostic.CONTROL_CLASS}::testKnownFailure)\n",
                    encoding="utf-8",
                )
                return 2, "", False, False

            with patch.object(diagnostic, "_bounded_capture", side_effect=control_process):
                passed, result = diagnostic._positive_control(Path("/isolated/app"), {}, temp)
            self.assertTrue(passed)
            self.assertEqual(result.control_status, "passed")
            self.assertEqual(result.exception_class, "PDOException")
            self.assertEqual(result.runner_stage, "test_execution")

    def test_control_stage_failure_fails_closed_and_artifact_excludes_raw_output(self):
        with tempfile.TemporaryDirectory() as directory:
            temp = Path(directory)
            secret_output = "PHPUnit bootstrap fatal secret=never-upload-this"

            def failed_control(command, _cwd, _env, _timeout):
                event_path = Path(command[command.index("--log-events-text") + 1])
                event_path.write_text("PHPUnit Started\nTest Runner Configured\n", encoding="utf-8")
                return 2, secret_output, False, False

            with patch.object(diagnostic, "_bounded_capture", side_effect=failed_control):
                passed, result = diagnostic._positive_control(Path("/isolated/app"), {}, temp)
            self.assertFalse(passed)
            self.assertEqual(result.control_status, "failed")
            self.assertEqual(result.runner_stage, "bootstrap")
            self.assertEqual(result.exit_code, 2)
            artifact = temp / "evidence.json"
            diagnostic.write_artifact(artifact, result)
            receipt = artifact.read_text(encoding="utf-8")
            self.assertIn('"control_status": "failed"', receipt)
            self.assertIn('"runner_stage": "bootstrap"', receipt)
            self.assertIn('"positive_control_exception": "unknown"', receipt)
            self.assertIn('"failure_phase": "unknown"', receipt)
            self.assertIn('"child_process": null', receipt)
            self.assertNotIn("never-upload-this", receipt)

            passed = diagnostic.DiagnosticResult(
                "unknown", None, "test_process", False, None, "unknown", control_status="passed"
            )
            diagnostic.write_artifact(artifact, passed)
            receipt = artifact.read_text(encoding="utf-8")
            self.assertIn('"positive_control_exception": "PDOException"', receipt)
            self.assertIn('"positive_control_sqlstate": "40001"', receipt)
            self.assertIn('"positive_control_runner_stage": "test_execution"', receipt)

            target_failure = diagnostic.DiagnosticResult(
                "child_process_exception", None, "test_process", False, None, "target",
                exception_class="ProcessFailedException", control_status="passed",
                failure_phase="errored", child_process=True,
            )
            diagnostic.write_artifact(artifact, target_failure)
            receipt = artifact.read_text(encoding="utf-8")
            self.assertIn('"category": "child_process_exception"', receipt)
            self.assertIn('"failure_phase": "errored"', receipt)
            self.assertIn('"child_process": true', receipt)

    def test_control_rejects_missing_or_malformed_junit_and_wrong_exception(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "control.xml"
            self.assertEqual(diagnostic._junit_control(path, "SyntheticDiagnosticPositiveControlTest"),
                             ("unknown", "missing", None))
            path.write_text("<testsuite tests='1'", encoding="utf-8")
            self.assertEqual(diagnostic._junit_control(path, "SyntheticDiagnosticPositiveControlTest"),
                             ("unknown", "ambiguous", None))
            root = ET.Element("testsuite", tests="1", errors="1", failures="0", skipped="0")
            case = ET.SubElement(root, "testcase", classname="SyntheticDiagnosticPositiveControlTest",
                                 name="testKnownFailure")
            ET.SubElement(case, "error", type="SecretException", message="password=hidden")
            path.write_bytes(ET.tostring(root))
            self.assertEqual(diagnostic._junit_control(path, "SyntheticDiagnosticPositiveControlTest"),
                             ("identity_unknown", "target", None))

    def test_positive_control_timeout_is_a_failed_control(self):
        with tempfile.TemporaryDirectory() as directory, patch.object(
            diagnostic, "_bounded_capture", return_value=(None, "", True, False)
        ):
            passed, result = diagnostic._positive_control(Path("/isolated/app"), {}, Path(directory))
        self.assertFalse(passed)
        self.assertTrue(result.timeout)
        self.assertEqual(result.control_status, "failed")
        self.assertEqual(result.junit_identity, "unknown")

    def test_positive_control_rejects_failure_exit_one_even_with_similar_receipts(self):
        with tempfile.TemporaryDirectory() as directory:
            temp = Path(directory)

            def failure_process(command, _cwd, _env, _timeout):
                junit_path = Path(command[command.index("--log-junit") + 1])
                event_path = Path(command[command.index("--log-events-text") + 1])
                root = ET.Element("testsuite", tests="1", errors="0", failures="1", skipped="0")
                case = ET.SubElement(root, "testcase", classname="Tests.Feature.SyntheticDiagnosticPositiveControlTest",
                                     name="testKnownFailure")
                ET.SubElement(case, "failure", type="PDOException", message="SQLSTATE[40001] synthetic")
                junit_path.write_bytes(ET.tostring(root))
                event_path.write_text(
                    "PHPUnit Started (PHPUnit 12.5.34 using PHP 8.5.10 (cli) on Linux)\n"
                    "Test Runner Configured\nBootstrap Finished\n"
                    "Test Runner Execution Started (1 test)\n"
                    f"Test Suite Started ({diagnostic.CONTROL_CLASS}, 1 test)\n"
                    f"Test Failed ({diagnostic.CONTROL_CLASS}::testKnownFailure)\n",
                    encoding="utf-8",
                )
                return 1, "", False, False

            with patch.object(diagnostic, "_bounded_capture", side_effect=failure_process):
                passed, result = diagnostic._positive_control(Path("/isolated/app"), {}, temp)
            self.assertFalse(passed)
            self.assertEqual(result.control_status, "failed")

    def test_failed_positive_control_prevents_discovery_and_native_execution(self):
        failure = diagnostic.DiagnosticResult(
            "phpunit_bootstrap_error", None, "test_process", False, None, "missing",
            exit_code=2, phpunit_event="test_execution", runner_stage="bootstrap",
            control_status="failed",
        )
        with patch.object(diagnostic, "validate_hosted_identity"), patch.object(
            diagnostic, "validate_source", return_value="snapshot"
        ), patch.object(diagnostic, "validate_database_environment"), patch.object(
            diagnostic, "_prepare", return_value=None
        ), patch.object(diagnostic, "_positive_control", return_value=(False, failure)), patch.object(
            diagnostic, "_phpunit_discovery"
        ) as discovery, patch.object(diagnostic, "_bounded_capture") as native:
            result = diagnostic.run(Path("/isolated/source"), hosted_env())
        self.assertEqual(result.control_status, "failed")
        discovery.assert_not_called()
        native.assert_not_called()

    def test_exact_test_command_is_fixed_and_no_source_change_is_accepted(self):
        source = Path("/isolated/source")
        with patch.object(diagnostic, "validate_hosted_identity"), patch.object(
            diagnostic, "validate_source", return_value="snapshot"
        ), patch.object(diagnostic, "validate_database_environment"), patch.object(
            diagnostic, "_prepare", return_value=None
        ), patch.object(diagnostic, "_positive_control", return_value=(True, diagnostic.DiagnosticResult(
            "passed", None, "test_process", False, None, "target", control_status="passed"
        ))), patch.object(diagnostic, "_phpunit_discovery", return_value=None
        ), patch.object(diagnostic, "parse_junit", return_value=("passed", "target")), patch.object(
            diagnostic, "_bounded_capture", side_effect=[
                (0, "arbitrary stdout", False, False),
            ]
        ) as execute:
            # Avoid a real temp directory path while exercising command construction.
            with patch.object(diagnostic.tempfile, "TemporaryDirectory") as temp_dir:
                temp_dir.return_value.__enter__.return_value = "/tmp"
                result = diagnostic.run(source, hosted_env())
        self.assertEqual(result, diagnostic.DiagnosticResult(
            "passed", None, "test_process", False, None, "target", exit_code=0,
            capture_truncated=False, phpunit_event="test_execution", target_discovery="confirmed",
            runner_stage="unknown", control_status="passed", failure_phase="passed",
            child_process=False,
        ))
        command = execute.call_args_list[0].args[0]
        self.assertEqual(command[:4], diagnostic.PHPUNIT_COMMAND)
        self.assertEqual(command[-2:], [diagnostic.TARGET_FILE,
                                        "--filter=ScreenerVersionAllocationConcurrencyTest"])
        self.assertNotIn("--list-tests", command)
        self.assertEqual(execute.call_count, 1)


class PhpunitJunitEncodingRegressionTests(unittest.TestCase):
    # PHPUnit 12.5.28 JunitXmlLogger::createTestCase writes BOTH fields, with
    # different encodings. Keep this fixture literal, independent of the parser.
    TARGET_XML = r'''<testsuites><testsuite tests="1" errors="1" failures="0" skipped="0">
      <testcase name="test_screener_service_update_serializes_after_an_earlier_repeatable_read_snapshot"
        class="Tests\Feature\ScreenerVersionAllocationConcurrencyTest"
        classname="Tests.Feature.ScreenerVersionAllocationConcurrencyTest">
        <error type="Illuminate\Validation\ValidationException">Unknown indicator on right: private-synthetic-value</error>
      </testcase>
    </testsuite></testsuites>'''

    def test_real_phpunit_namespace_encoding_retains_validation_failure_without_sqlstate(self):
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder) / "junit.xml"
            path.write_text(self.TARGET_XML)
            self.assertEqual(diagnostic.parse_junit(path), ("assertion_failure", "target"))
            self.assertEqual(diagnostic.target_junit_failure_evidence(path, ROOT),
                             ("ValidationException", None, None, "validation_exception"))
            self.assertIn("Unknown indicator on right", diagnostic.junit_failure_details(path))

    def test_validation_database_and_worker_assertion_are_distinct(self):
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder) / "junit.xml"
            for exception, message, expected in (
                (r"Illuminate\Validation\ValidationException", "Unknown indicator on right: ",
                 ("ValidationException", None, None, "validation_exception")),
                (r"Illuminate\Database\QueryException", "SQLSTATE[40001] Deadlock found",
                 ("QueryException", "40001", None, "deadlock")),
                (r"Illuminate\Database\QueryException", "SQLSTATE[HY000] Lock wait timeout exceeded",
                 ("QueryException", "HY000", None, "lock_wait_timeout")),
                (r"PHPUnit\Framework\AssertionFailedError",
                 r"Illuminate\Validation\ValidationException: Unknown indicator on right: ",
                 ("AssertionFailedError", None, None, "assertion_failure")),
                (r"Symfony\Component\Process\Exception\ProcessTimedOutException", "synthetic worker timeout",
                 ("ProcessTimedOutException", None, None, "child_process_exception")),
                ("PrivateUnknownException", "PDOException control-like prose",
                 (None, None, None, "unknown")),
            ):
                with self.subTest(exception=exception, message=message):
                    root = ET.fromstring(self.TARGET_XML)
                    node = root.find(".//error")
                    node.set("type", exception)
                    node.text = message
                    if expected[0] == "AssertionFailedError":
                        node.tag = "failure"
                        root.find("testsuite").set("errors", "0")
                        root.find("testsuite").set("failures", "1")
                    path.write_bytes(ET.tostring(root))
                    self.assertEqual(diagnostic.target_junit_failure_evidence(path, ROOT), expected)

    def test_identity_conflicts_suffixes_and_mixed_separator_names_fail_closed(self):
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder) / "junit.xml"
            for raw_class, encoded in (
                ("Tests\\Feature\\OtherTest", "Tests.Feature.ScreenerVersionAllocationConcurrencyTest"),
                (diagnostic.TARGET_CLASS, "Tests.Feature.OtherTest"),
                (None, "ScreenerVersionAllocationConcurrencyTest"),
                (None, "Tests.Feature\\ScreenerVersionAllocationConcurrencyTest"),
                (None, diagnostic.TARGET_CLASS),
                (None, "Other.Tests.Feature.ScreenerVersionAllocationConcurrencyTest"),
            ):
                with self.subTest(raw_class=raw_class, encoded=encoded):
                    root = ET.fromstring(self.TARGET_XML)
                    case = root.find(".//testcase")
                    case.attrib.pop("class")
                    if raw_class is not None:
                        case.set("class", raw_class)
                    case.set("classname", encoded)
                    path.write_bytes(ET.tostring(root))
                    self.assertNotEqual(diagnostic.parse_junit(path)[1], "target")
                    self.assertEqual(diagnostic.target_junit_failure_evidence(path, ROOT),
                                     (None, None, None, ""))
                    self.assertEqual(diagnostic.junit_failure_details(path), "")

    def test_namespaced_control_uses_target_extractor_and_rejects_prose_spoofing(self):
        with tempfile.TemporaryDirectory() as folder:
            temp = Path(folder)

            def capture(command, _cwd, _env, _timeout):
                source = Path(command[-2]).read_text()
                self.assertIn("namespace Tests\\Feature;", source)
                self.assertEqual(command[-1], "--filter=SyntheticDiagnosticPositiveControlTest")
                xml = self.TARGET_XML.replace("ScreenerVersionAllocationConcurrencyTest",
                                              "SyntheticDiagnosticPositiveControlTest")
                xml = xml.replace("test_screener_service_update_serializes_after_an_earlier_repeatable_read_snapshot",
                                  "testKnownFailure")
                xml = xml.replace(r"Illuminate\Validation\ValidationException", "PDOException")
                xml = xml.replace("Unknown indicator on right: private-synthetic-value",
                                  "PDOException: SQLSTATE[40001] synthetic")
                Path(command[command.index("--log-junit") + 1]).write_text(xml)
                Path(command[command.index("--log-events-text") + 1]).write_text(
                    "Test Runner Execution Started (1 test)\n"
                    f"Test Suite Started ({diagnostic.CONTROL_CLASS}, 1 test)\n"
                    f"Test Errored ({diagnostic.CONTROL_CLASS}::testKnownFailure)\n"
                )
                return 2, "", False, False

            with patch.object(diagnostic, "_bounded_capture", side_effect=capture):
                self.assertTrue(diagnostic._positive_control(ROOT / "app", {}, temp)[0])
                with patch.object(diagnostic, "_junit_failure_evidence", return_value=(None, None, None, "")):
                    self.assertFalse(diagnostic._positive_control(ROOT / "app", {}, temp)[0])

            path = temp / "control-junit.xml"
            root = ET.parse(path).getroot()
            root.find(".//error").set("type", "PrivateUnknownException")
            path.write_bytes(ET.tostring(root))
            # A valid-looking PDOException in prose cannot override the type field.
            self.assertEqual(diagnostic._junit_control(path, diagnostic.CONTROL_CLASS),
                             ("identity_unknown", "target", None))

    def test_full_target_pipeline_preserves_real_encoding_and_sanitizes_artifact(self):
        def native_process(command, _cwd, _env, _timeout):
            Path(command[command.index("--log-junit") + 1]).write_text(self.TARGET_XML)
            Path(command[command.index("--log-events-text") + 1]).write_text(
                "Test Runner Execution Started (1 test)\n"
                f"Test Suite Started ({diagnostic.TARGET_CLASS}, 1 test)\n"
                f"Test Errored ({diagnostic.TARGET_CLASS}::testTarget)\n"
            )
            return 2, "PDOException: SQLSTATE[40001] unrelated-secret", False, False

        with patch.object(diagnostic, "validate_hosted_identity"), patch.object(
            diagnostic, "validate_source", return_value="snapshot"
        ), patch.object(diagnostic, "validate_database_environment"), patch.object(
            diagnostic, "_prepare", return_value=None
        ), patch.object(diagnostic, "_positive_control", return_value=(True, diagnostic.DiagnosticResult(
            "passed", None, "test_process", False, None, "target", control_status="passed"
        ))), patch.object(diagnostic, "_phpunit_discovery", return_value=None), patch.object(
            diagnostic, "_bounded_capture", side_effect=native_process
        ):
            result = diagnostic.run(ROOT, hosted_env())
        self.assertEqual(result.junit_identity, "target")
        self.assertEqual(result.exception_class, "ValidationException")
        self.assertEqual(result.category, "validation_exception")
        self.assertEqual(result.failure_phase, "errored")
        self.assertIsNone(result.sqlstate)
        self.assertFalse(result.timeout)
        self.assertFalse(result.child_process)
        with tempfile.TemporaryDirectory() as folder:
            artifact = Path(folder) / "evidence.json"
            diagnostic.write_artifact(artifact, result)
            receipt = json.loads(artifact.read_text())
            self.assertEqual(receipt["exception"], "ValidationException")
            self.assertEqual(receipt["category"], "validation_exception")
            self.assertEqual(receipt["sqlstate"], "unknown")
            self.assertNotIn("private-synthetic-value", artifact.read_text())
            self.assertNotIn("unrelated-secret", artifact.read_text())


if __name__ == "__main__":
    unittest.main()
