from __future__ import annotations

from pathlib import Path
import subprocess
import unittest
from unittest.mock import patch

import ci482_hosted_python_coverage as coverage
from ci_release_contract import classify


SHA = "a" * 40


class HostedPythonCoverageTests(unittest.TestCase):
    def test_suite_is_exactly_the_package_and_runner_contract_modules(self):
        self.assertEqual(coverage.TEST_MODULES, (
            "test_ci482_inert_publication",
            "test_ci_batch_policy",
            "test_ci482_s4_workflow_contract",
            "test_ci482_s7_s5_preflight",
            "test_ci482_artifact_reconcile",
            "test_ci482_receipt_acceptance",
            "test_ci_batch_metrics",
            "test_ci482_hosted_python_coverage",
        ))
        for module_name in coverage.TEST_MODULES:
            with self.subTest(module=module_name):
                self.assertTrue(classify([f"scripts/{module_name}.py"])["backend"])

    def test_candidate_binding_rejects_short_malformed_and_mismatched_sha(self):
        for candidate in ("a" * 39, "A" * 40, "g" * 40, ""):
            with self.subTest(candidate=candidate), self.assertRaisesRegex(ValueError, "full lowercase"):
                coverage.load_suite(candidate)
        with patch.object(coverage.subprocess, "run", return_value=subprocess.CompletedProcess(
                args=["git"], returncode=0, stdout="b" * 40 + "\n", stderr="")):
            with self.assertRaisesRegex(ValueError, "differs"):
                coverage.load_suite(SHA)

    def test_missing_candidate_identity_fails_closed(self):
        with patch.object(coverage.subprocess, "run", return_value=subprocess.CompletedProcess(
                args=["git"], returncode=128, stdout="", stderr="not a git checkout")):
            with self.assertRaisesRegex(ValueError, "could not identify"):
                coverage.load_suite(SHA)

    def test_missing_or_empty_test_module_fails_closed(self):
        with patch.object(coverage.subprocess, "run", return_value=subprocess.CompletedProcess(
                args=["git"], returncode=0, stdout=SHA + "\n", stderr="")):
            with self.assertRaisesRegex(ValueError, "missing"):
                coverage.load_suite(SHA, root=Path("/tmp/ci482-absent-fixture"))

    def test_main_rejects_test_failures_and_skips(self):
        class FailedResult:
            skipped = ()

            @staticmethod
            def wasSuccessful():
                return False

        class SkippedResult:
            skipped = [(object(), "skip reason")]

            @staticmethod
            def wasSuccessful():
                return True

        for result in (FailedResult(), SkippedResult()):
            with self.subTest(result=type(result).__name__), \
                    patch.object(coverage, "load_suite", return_value=unittest.TestSuite()), \
                    patch.object(coverage.unittest, "TextTestRunner") as runner:
                runner.return_value.run.return_value = result
                self.assertEqual(coverage.main([SHA]), 1)

    def test_main_rejects_invalid_invocation_and_identity_errors(self):
        with patch.object(coverage, "load_suite", side_effect=ValueError("wrong candidate")):
            self.assertEqual(coverage.main([]), 2)
            self.assertEqual(coverage.main([SHA]), 1)


if __name__ == "__main__":
    unittest.main()
