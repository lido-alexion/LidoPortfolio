#!/usr/bin/env python3
"""Offline reconciliation for synthetic expanded PHPUnit artifact evidence.

This helper is an acceptance fixture only. It has no workflow, provider, registry,
or coordinator integration and never reads credentials or hosted services.
"""
from __future__ import annotations

import argparse
import csv
import hashlib
import json
import re
import sys
from pathlib import Path
from typing import Any


def canonical_digest(value: Any) -> str:
    encoded = json.dumps(value, sort_keys=True, separators=(",", ":"), ensure_ascii=False).encode()
    return hashlib.sha256(encoded).hexdigest()


def reconcile(inventory: dict[str, Any], artifact: dict[str, Any], *,
              expected_commit: str, expected_run_id: str, expected_attempt: str,
              expected_artifact_name: str,
              expected_sources: dict[str, str]) -> list[str]:
    """Return deterministic fail-closed errors for one inventory/artifact pair."""
    errors: list[str] = []
    if inventory.get("schema_version") != 1 or inventory.get("commit_sha") != expected_commit:
        errors.append("inventory-commit-or-schema-mismatch")
    if not re.fullmatch(r"[0-9a-f]{40}", expected_commit):
        errors.append("invalid-expected-commit")
    sources = inventory.get("sources")
    expected: dict[str, tuple[str, str]] = {}
    source_paths: set[str] = set()
    if not isinstance(sources, list) or not sources:
        errors.append("missing-source-inventory")
        sources = []
    for source in sources:
        if not isinstance(source, dict):
            errors.append("invalid-source-record")
            continue
        path, digest, cases = source.get("path"), source.get("sha256"), source.get("cases")
        if (not isinstance(path, str) or not path.startswith("app/tests/")
                or not re.fullmatch(r"[0-9a-f]{64}", str(digest)) or not isinstance(cases, list)):
            errors.append("invalid-source-record")
            continue
        if path in source_paths:
            errors.append("duplicate-source-path")
        source_paths.add(path)
        for case in cases:
            if not isinstance(case, dict):
                errors.append("invalid-expanded-case")
                continue
            identity, method = case.get("identity"), case.get("method")
            if (not isinstance(identity, str) or not identity
                    or not isinstance(method, str) or not re.fullmatch(r"[A-Za-z_][A-Za-z0-9_]*", method)):
                errors.append("invalid-expanded-case")
                continue
            if identity in expected:
                errors.append("duplicate-inventory-case")
            expected[identity] = (path, method)

    claimed_inventory_digest = inventory.get("inventory_sha256")
    inventory_body = {key: value for key, value in inventory.items() if key != "inventory_sha256"}
    if claimed_inventory_digest != canonical_digest(inventory_body):
        errors.append("inventory-digest-mismatch")
    actual_sources = {source.get("path"): source.get("sha256") for source in sources
                      if isinstance(source, dict)}
    if actual_sources != expected_sources:
        errors.append("exact-source-inventory-mismatch")
    identity = artifact.get("attempt_identity") if isinstance(artifact, dict) else None
    expected_identity = {"run_id": expected_run_id, "run_attempt": expected_attempt,
                         "commit_sha": expected_commit}
    if identity != expected_identity:
        errors.append("artifact-attempt-identity-mismatch")
    if artifact.get("artifact_name") != expected_artifact_name:
        errors.append("artifact-name-mismatch")
    artifact_body = {key: value for key, value in artifact.items() if key != "artifact_id"}
    if artifact.get("artifact_id") != canonical_digest(artifact_body):
        errors.append("artifact-id-mismatch")
    if artifact.get("inventory_sha256") != claimed_inventory_digest:
        errors.append("artifact-inventory-binding-mismatch")

    results = artifact.get("case_results")
    observed: set[str] = set()
    if not isinstance(results, list):
        errors.append("missing-case-results")
        results = []
    statuses = {"passed", "skipped", "failed", "cancelled", "not-run"}
    failures = 0
    cancelled = False
    for result in results:
        if not isinstance(result, dict):
            errors.append("invalid-case-result")
            continue
        case_id, status = result.get("identity"), result.get("status")
        if not isinstance(case_id, str) or status not in statuses:
            errors.append("invalid-case-result")
            continue
        if case_id in observed:
            errors.append("duplicate-observed-case")
        observed.add(case_id)
        if case_id not in expected:
            errors.append("unknown-observed-case")
        elif result.get("source") != expected[case_id][0] or result.get("method") != expected[case_id][1]:
            errors.append("case-source-or-method-mismatch")
        if status == "failed":
            failures += 1
            if not isinstance(result.get("failure_class"), str) or not result["failure_class"]:
                errors.append("failed-case-classification-missing")
        if status in {"cancelled", "not-run"}:
            cancelled = True
    missing = set(expected) - observed
    if missing:
        errors.append("missing-expanded-cases")
    outcome = artifact.get("outcome")
    if outcome not in {"passed", "failed", "cancelled"}:
        errors.append("invalid-attempt-outcome")
    elif outcome == "passed" and (failures or cancelled or missing):
        errors.append("green-outcome-with-failure-or-incomplete-cases")
    elif outcome == "failed" and not failures:
        errors.append("failed-outcome-without-failure-evidence")
    elif outcome == "cancelled" and not cancelled:
        errors.append("cancelled-outcome-without-cancellation-evidence")
    elif outcome != "cancelled" and cancelled:
        errors.append("cancellation-evidence-outcome-mismatch")
    exit_code = artifact.get("exit_code")
    if type(exit_code) is not int:
        errors.append("invalid-attempt-exit-code")
    elif exit_code == 0 and outcome != "passed":
        errors.append("zero-exit-for-nonpassing-outcome")
    elif outcome == "passed" and exit_code != 0:
        errors.append("passing-outcome-with-nonzero-exit")
    return sorted(set(errors))


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("inventory", type=Path)
    parser.add_argument("artifact", type=Path)
    parser.add_argument("--commit", required=True)
    parser.add_argument("--run-id", required=True)
    parser.add_argument("--attempt", required=True)
    parser.add_argument("--artifact-name", required=True)
    parser.add_argument("--source-inventory-csv", type=Path, required=True,
                        help="validated MASTER-PIN-DOMAIN-INVENTORY.csv for the pinned commit")
    args = parser.parse_args(argv)
    try:
        inventory = json.loads(args.inventory.read_text())
        artifact = json.loads(args.artifact.read_text())
        from validate_ci_master_inventory import PIN
        if args.commit != PIN:
            raise ValueError("requested commit is not the exact pinned source inventory revision")
        with args.source_inventory_csv.open(newline="", encoding="utf-8") as stream:
            expected_sources = {row["file"]: row["pin_source_sha256"] for row in csv.DictReader(stream)}
        errors = reconcile(inventory, artifact, expected_commit=args.commit,
                           expected_run_id=args.run_id, expected_attempt=args.attempt,
                           expected_artifact_name=args.artifact_name,
                           expected_sources=expected_sources)
    except (OSError, ValueError, json.JSONDecodeError) as error:
        print(f"invalid synthetic evidence input: {type(error).__name__}", file=sys.stderr)
        return 2
    if errors:
        print("reconciliation failed: " + ", ".join(errors), file=sys.stderr)
        return 1
    print("synthetic expanded PHPUnit evidence reconciled; hosted acceptance not established")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
