#!/usr/bin/env python3
"""Run the frozen #482 Python package suite on the exact hosted checkout."""
from __future__ import annotations

import re
import subprocess
import sys
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SCRIPTS = ROOT / "scripts"
TEST_MODULES = (
    "test_ci482_inert_publication",
    "test_ci_batch_policy",
    "test_ci482_s4_workflow_contract",
    "test_ci482_s7_s5_preflight",
    "test_ci482_artifact_reconcile",
    "test_ci482_receipt_acceptance",
    "test_ci_batch_metrics",
    "test_ci482_hosted_python_coverage",
)
FULL_SHA = re.compile(r"[0-9a-f]{40}\Z")


def load_suite(expected_sha: str, *, root: Path = ROOT) -> unittest.TestSuite:
    """Load the fixed package and runner suites after binding the checkout SHA."""
    if not FULL_SHA.fullmatch(expected_sha):
        raise ValueError("expected candidate must be a full lowercase commit SHA")
    observed = subprocess.run(
        ["git", "rev-parse", "HEAD"], cwd=root, text=True,
        stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False,
    )
    if observed.returncode != 0:
        raise ValueError("could not identify the checked-out candidate")
    if observed.stdout.strip() != expected_sha:
        raise ValueError("checked-out candidate SHA differs from the hosted event SHA")

    sys.path.insert(0, str(root / "scripts"))
    loader = unittest.TestLoader()
    suites = []
    for module_name in TEST_MODULES:
        test_path = root / "scripts" / f"{module_name}.py"
        if not test_path.is_file():
            raise ValueError(f"required hosted test module is missing: {module_name}")
        module_suite = loader.loadTestsFromName(module_name)
        if module_suite.countTestCases() == 0:
            raise ValueError(f"required hosted test module contains no tests: {module_name}")
        suites.append(module_suite)
    return unittest.TestSuite(suites)


def main(argv: list[str] | None = None) -> int:
    args = sys.argv[1:] if argv is None else argv
    if len(args) != 1:
        print("usage: ci482_hosted_python_coverage.py EXPECTED_FULL_SHA", file=sys.stderr)
        return 2
    try:
        suite = load_suite(args[0])
    except (OSError, ValueError) as error:
        print(f"#482 hosted Python coverage blocked: {error}", file=sys.stderr)
        return 1

    result = unittest.TextTestRunner(verbosity=2).run(suite)
    skipped = getattr(result, "skipped", ())
    if not result.wasSuccessful() or skipped:
        if skipped:
            print(f"#482 hosted Python coverage rejects {len(skipped)} skipped test(s)", file=sys.stderr)
        return 1
    print("#482 hosted Python coverage passed on the exact checked-out candidate")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
