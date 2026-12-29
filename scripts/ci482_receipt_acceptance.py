#!/usr/bin/env python3
"""Offline consistency checks for the sanitized S1/S2 runner receipt (schema 2).

This validates what the runner emitted. It cannot establish hosted artifact
provenance or independent PHPUnit expanded-inventory correctness.
"""
from __future__ import annotations

import argparse
import json
import math
import re
import sys
from pathlib import Path
from typing import Any


HEX64 = re.compile(r"[0-9a-f]{64}\Z")
SHA40 = re.compile(r"[0-9a-f]{40}\Z")
SAFE_PATH = re.compile(r"(?:Unit|Feature)/[A-Za-z0-9_./-]+\Z")
METHOD = re.compile(r"[A-Za-z_][A-Za-z0-9_]*\Z")
GROUPS = {
    "accounts-authentication", "portfolios-holdings-transactions", "cash-funds-charges",
    "kite-import-sync-reconciliation", "strategies-screeners-artifacts",
    "universe-pricing-corporate-actions", "fundamentals-ml-ai",
    "admin-notifications-operations", "shared-core-integration",
}
RESULTS = {"passed", "skipped", "failed", "missing", "invalid", "unexpected"}
FAILURE_CLASSES = {None, "timeout", "cancelled", "signal", "assertion", "fixture-error", "test-error",
                   "infrastructure-or-setup", "infrastructure-or-runner-exception", "runner-exception",
                   "missing-or-invalid-results", "missing-or-invalid-inventory",
                   "artifact-evidence-reconciliation", "not-run-after-global-cancellation", "unknown"}
VALIDATION_ERROR_CODES = {
    "attempt-cancellation-state-mismatch", "backend-success-without-passed-runner",
    "case-result-event-mismatch", "case-result-totals-do-not-reconcile", "completed-partition-count-mismatch",
    "duplicate-inventory-case-identity", "duplicate-inventory-file", "duplicate-summary-case-identity",
    "empty-case-inventory", "invalid-attempt-cancellation-state", "invalid-case-domain-attribution",
    "invalid-case-duration", "invalid-commit-sha", "invalid-inventory-domain", "invalid-inventory-evidence",
    "invalid-inventory-file-totals", "invalid-partition-case-evidence", "invalid-partition-domain-attribution",
    "invalid-partition-duration", "invalid-partition-evidence", "invalid-partition-failure-class",
    "invalid-partition-status", "invalid-pre-upload-backend-status", "invalid-run-attempt", "invalid-summary",
    "invalid-summary-classification", "invalid-summary-duration", "invalid-summary-scalar",
    "invalid-summary-status", "invalid-terminal-event-sequence", "invalid-unexpected-case-evidence",
    "inventory-case-count-mismatch", "inventory-domain-attribution-mismatch", "inventory-file-count-mismatch",
    "inventory-mapping-evidence-mismatch", "missing-inventory-evidence", "missing-summary",
    "optional-skip-evidence-invalid", "partition-attribution-or-count-mismatch", "partition-count-mismatch",
    "partition-domain-summary-mismatch", "passed-case-event-sequence-invalid",
    "passed-partition-has-unsuccessful-case", "passed-summary-has-unsuccessful-partition",
    "source-inventory-path-mismatch", "summary-attempt-identity-mismatch", "summary-case-attribution-mismatch",
    "summary-case-total-mismatch", "summary-inventory-case-hash-mismatch", "summary-status-exit-code-mismatch",
    "unexpected-summary-case-identity",
}
EVENTS = {"Finished", "Skipped", "Failed", "Errored", "Marked Incomplete",
          "Considered Risky", "Risky"}
FAILURE_EVENTS = {"Failed", "Errored", "Marked Incomplete", "Considered Risky", "Risky"}
# The receipt intentionally omits full expanded IDs. These path/method pairs are
# the sanitized projection of the runner's explicit optional-skip allowlist.
OPTIONAL_SKIP_CASES = {
    ("Unit/ViteAssetPathTest.php", "test_vite_entry_urls_are_root_relative_for_subdirectory_deploy"),
    ("Feature/V8/MlBoundedTrainingCampaignTest.php",
     "test_real_adapter_campaign_completes_each_horizon_with_persisted_evidence"),
}


def _object(value: Any) -> bool:
    return isinstance(value, dict)


def _keys(value: dict, allowed: set[str], required: set[str], label: str, errors: list[str]) -> None:
    if set(value) - allowed:
        errors.append(f"{label}-unknown-fields")
    if required - set(value):
        errors.append(f"{label}-missing-fields")


def _validate_receipt(receipt: Any, *, run_id: str, attempt: str, commit_sha: str) -> list[str]:
    """Check schema, exact attempt identity, totals, HMAC uniqueness and privacy allowlist."""
    errors: list[str] = []
    if not _object(receipt):
        return ["receipt-not-object"]
    root_fields = {"schema_version", "run_id", "run_attempt", "commit_sha", "runner_status",
                   "pre_upload_backend_status", "runner_backend_status_relation", "acceptance_status",
                   "provider_job_conclusion", "provider_job_conclusion_observation", "status", "stage",
                   "failure_class", "exit_code", "cancellation_observed", "duration_seconds", "cases",
                   "completed_partitions", "partitions", "inventory", "evidence_validation", "disclosure"}
    _keys(receipt, root_fields, root_fields, "receipt", errors)
    if receipt.get("schema_version") != 2:
        errors.append("receipt-schema-version-mismatch")
    if (receipt.get("run_id"), receipt.get("run_attempt"), receipt.get("commit_sha")) != (run_id, attempt, commit_sha):
        errors.append("receipt-attempt-identity-mismatch")
    if not re.fullmatch(r"[1-9][0-9]*", run_id) or not re.fullmatch(r"[1-9][0-9]*", attempt) or not SHA40.fullmatch(commit_sha):
        errors.append("invalid-expected-identity")
    if receipt.get("acceptance_status") != "not-established" or receipt.get("provider_job_conclusion") is not None:
        errors.append("receipt-overstates-hosted-acceptance")
    if receipt.get("provider_job_conclusion_observation") != "unavailable-before-artifact-upload":
        errors.append("provider-conclusion-observation-invalid")
    if receipt.get("runner_status") not in {"passed", "failed"} or receipt.get("status") not in {"passed", "failed"}:
        errors.append("invalid-runner-status")
    if receipt.get("runner_status") != receipt.get("status"):
        errors.append("runner-status-mismatch")
    if receipt.get("runner_backend_status_relation") not in {"matches", "differs", "unavailable"}:
        errors.append("invalid-backend-status-relation")
    if receipt.get("pre_upload_backend_status") not in {None, "success", "failure", "cancelled"}:
        errors.append("invalid-pre-upload-backend-status")
    if receipt.get("stage") not in {None, "inventory", "runner", "pre-run-setup"}:
        errors.append("invalid-stage")
    if receipt.get("failure_class") not in FAILURE_CLASSES:
        errors.append("invalid-failure-class")
    backend = receipt.get("pre_upload_backend_status")
    expected_relation = ("matches" if (receipt.get("status") == "passed" and backend == "success"
                                       or receipt.get("status") == "failed" and backend in {"failure", "cancelled"})
                        else "differs" if backend is not None else "unavailable")
    if receipt.get("runner_backend_status_relation") != expected_relation:
        errors.append("backend-status-relation-mismatch")
    if type(receipt.get("exit_code")) is not int or (receipt.get("status") == "passed") != (receipt.get("exit_code") == 0):
        errors.append("status-exit-code-mismatch")
    if type(receipt.get("cancellation_observed")) is not bool:
        errors.append("invalid-cancellation-state")
    if receipt.get("cancellation_observed") and (receipt.get("status") != "failed" or receipt.get("exit_code") != 130
                                                   or receipt.get("failure_class") != "cancelled"):
        errors.append("cancellation-state-mismatch")
    if receipt.get("duration_seconds") is not None and (type(receipt["duration_seconds"]) not in {int, float}
                                                          or not math.isfinite(receipt["duration_seconds"])
                                                          or receipt["duration_seconds"] < 0):
        errors.append("invalid-duration")
    if type(receipt.get("cases")) is not int or receipt["cases"] < 0:
        errors.append("invalid-case-total")
    if type(receipt.get("completed_partitions")) is not int or receipt["completed_partitions"] < 0:
        errors.append("invalid-completed-partition-total")
    if receipt.get("disclosure") != "raw event logs, stdout/stderr and provider-expanded case IDs are excluded":
        errors.append("privacy-disclosure-invalid")

    inventory = receipt.get("inventory")
    inventory_fields = {"source_files", "discovered_files", "case_count", "groups", "domain_totals",
                        "semantic_accuracy", "files"}
    if not _object(inventory):
        errors.append("invalid-inventory")
        inventory = {}
    else:
        _keys(inventory, inventory_fields, inventory_fields, "inventory", errors)
    files: dict[str, dict] = {}
    all_hmacs: list[str] = []
    inventory_case_total = 0
    raw_files = inventory.get("files", [])
    if not isinstance(raw_files, list):
        errors.append("invalid-inventory-files")
        raw_files = []
    for item in raw_files:
        if not _object(item):
            errors.append("invalid-inventory-file")
            continue
        fields = {"path", "suite", "functional_group", "case_count", "case_identities", "mapping_evidence"}
        _keys(item, fields, fields, "inventory-file", errors)
        path = item.get("path")
        if not isinstance(path, str) or not SAFE_PATH.fullmatch(path) or ".." in Path(path).parts:
            errors.append("unsafe-source-path")
            continue
        if path in files:
            errors.append("duplicate-source-path")
        if item.get("suite") not in {"Unit", "Feature"} or path.split("/", 1)[0] != item.get("suite"):
            errors.append("source-suite-mismatch")
        if item.get("functional_group") not in GROUPS:
            errors.append("invalid-source-group")
        identities = item.get("case_identities")
        if not isinstance(identities, list):
            errors.append("invalid-source-identities")
            identities = []
        if type(item.get("case_count")) is not int or item.get("case_count") != len(identities):
            errors.append("source-case-total-mismatch")
        inventory_case_total += len(identities)
        for identity in identities:
            if not _object(identity):
                errors.append("invalid-inventory-identity")
                continue
            _keys(identity, {"hmac_sha256", "method"}, {"hmac_sha256", "method"}, "inventory-identity", errors)
            digest = identity.get("hmac_sha256")
            if not isinstance(digest, str) or not HEX64.fullmatch(digest):
                errors.append("invalid-inventory-hmac")
            else:
                all_hmacs.append(digest)
            if identity.get("method") is not None and (not isinstance(identity["method"], str)
                                                         or not METHOD.fullmatch(identity["method"])):
                errors.append("unsafe-method")
        mapping = item.get("mapping_evidence")
        if not _object(mapping):
            errors.append("invalid-mapping-evidence")
        else:
            _keys(mapping, {"rule", "tokens", "matched_groups"}, {"rule", "tokens", "matched_groups"},
                  "mapping-evidence", errors)
            if (mapping.get("rule") != "whole-path-name-tokens-v1" or not isinstance(mapping.get("tokens"), list)
                    or any(not isinstance(t, str) or not re.fullmatch(r"[a-z0-9]+", t)
                           for t in mapping.get("tokens", []))):
                errors.append("invalid-mapping-evidence")
            if not isinstance(mapping.get("matched_groups"), list) or any(group not in GROUPS for group in mapping.get("matched_groups", [])):
                errors.append("invalid-mapping-groups")
        files[path] = item
    if len(all_hmacs) != len(set(all_hmacs)):
        errors.append("duplicate-inventory-hmac")
    source_totals_available = type(inventory.get("source_files")) is int and type(inventory.get("discovered_files")) is int
    case_total_available = type(inventory.get("case_count")) is int
    empty_inventory_diagnostic = (
        receipt.get("status") == "failed"
        and receipt.get("stage") in {"inventory", "runner", "pre-run-setup"}
        and receipt.get("failure_class") in {
            "timeout", "cancelled", "signal", "infrastructure-or-setup",
            "infrastructure-or-runner-exception", "missing-or-invalid-inventory",
        }
        and not files and not raw_files and inventory_case_total == 0
        and inventory.get("source_files") is None
        and inventory.get("discovered_files") is None
        and inventory.get("case_count") is None and receipt.get("cases") == 0
        and receipt.get("completed_partitions") == 0
    )
    if source_totals_available:
        if inventory["source_files"] != len(files) or inventory["discovered_files"] != len(files):
            errors.append("source-file-totals-mismatch")
    elif not empty_inventory_diagnostic:
        errors.append("source-file-totals-missing")
    if case_total_available:
        if inventory["case_count"] != inventory_case_total or receipt.get("cases") != inventory_case_total:
            errors.append("inventory-case-totals-mismatch")
    elif not empty_inventory_diagnostic:
        errors.append("inventory-case-totals-missing")
    if inventory_case_total == 0 and not empty_inventory_diagnostic:
        errors.append("empty-case-inventory")
    if inventory.get("semantic_accuracy") != "unverified; requires hosted expanded PHPUnit inventory review":
        errors.append("semantic-accuracy-claim-invalid")
    expected_groups: dict[str, list[str]] = {}
    for path, item in files.items():
        expected_groups.setdefault(item.get("functional_group"), []).append(path)
    if inventory.get("groups") != expected_groups:
        errors.append("inventory-group-path-totals-mismatch")
    expected_totals = {group: {"file_count": len(paths), "case_count": sum(files[p]["case_count"] for p in paths)}
                       for group, paths in expected_groups.items()}
    if inventory.get("domain_totals") != expected_totals:
        errors.append("inventory-domain-totals-mismatch")

    partitions = receipt.get("partitions")
    if not isinstance(partitions, list):
        errors.append("invalid-partitions")
        partitions = []
    if empty_inventory_diagnostic and partitions:
        errors.append("empty-inventory-has-partition-evidence")
    if len(partitions) < receipt.get("completed_partitions", 0):
        errors.append("completed-partition-total-exceeds-list")
    if receipt.get("completed_partitions") != sum(
            1 for part in partitions if _object(part)
            and part.get("failure_class") != "not-run-after-global-cancellation"):
        errors.append("completed-partition-total-mismatch")
    observed: list[str] = []
    result_counts = {name: 0 for name in RESULTS}
    for pos, part in enumerate(partitions, 1):
        if not _object(part):
            errors.append("invalid-partition")
            continue
        fields = {"partition", "suite", "exit_code", "status", "failure_class", "duration_seconds",
                  "expected_cases", "observed_cases", "functional_group", "functional_groups", "cases"}
        _keys(part, fields, fields, "partition", errors)
        if type(part.get("partition")) is not int or part.get("partition") != pos \
                or part.get("suite") not in {"Unit", "Feature"}:
            errors.append("partition-identity-or-suite-mismatch")
        if part.get("failure_class") not in FAILURE_CLASSES:
            errors.append("invalid-partition-failure-class")
        if type(part.get("expected_cases")) is not int or type(part.get("observed_cases")) is not int:
            errors.append("invalid-partition-totals")
        duration = part.get("duration_seconds")
        if duration is not None and (type(duration) not in {int, float} or not math.isfinite(duration) or duration < 0):
            errors.append("invalid-partition-duration")
        part_cases = part.get("cases")
        if not isinstance(part_cases, list):
            errors.append("invalid-partition-cases")
            continue
        expected_in_partition = observed_in_partition = 0
        partition_groups: set[str] = set()
        for case in part_cases:
            if not _object(case):
                errors.append("invalid-case-evidence")
                continue
            case_fields = {"case_identity_hmac_sha256", "method", "file", "suite", "partition",
                           "functional_group", "expected", "observed_events", "result", "duration_seconds"}
            _keys(case, case_fields, case_fields, "case-evidence", errors)
            digest = case.get("case_identity_hmac_sha256")
            if not isinstance(digest, str) or not HEX64.fullmatch(digest):
                errors.append("invalid-observed-hmac")
            else:
                observed.append(digest)
            if type(case.get("expected")) is not bool or case.get("result") not in RESULTS:
                errors.append("invalid-case-state")
                continue
            result_counts[case["result"]] += 1
            if case["expected"]:
                expected_in_partition += 1
                source = case.get("file")
                if source not in files:
                    errors.append("case-source-not-in-inventory")
                else:
                    matching_identities = [row for row in files[source].get("case_identities", [])
                                           if _object(row) and row.get("hmac_sha256") == digest]
                    if not matching_identities:
                        errors.append("case-hmac-source-mismatch")
                    elif case.get("method") != matching_identities[0].get("method"):
                        errors.append("case-method-source-mismatch")
                    if case.get("functional_group") != files[source].get("functional_group"):
                        errors.append("case-source-group-mismatch")
                    if case.get("suite") != files[source].get("suite"):
                        errors.append("case-source-suite-mismatch")
                    source_group = files[source].get("functional_group")
                    if source_group in GROUPS:
                        partition_groups.add(source_group)
                if case.get("suite") != part.get("suite") or type(case.get("partition")) is not int \
                        or case.get("partition") != pos:
                    errors.append("case-partition-attribution-mismatch")
                if case.get("functional_group") not in GROUPS:
                    errors.append("invalid-case-group")
            elif case.get("file") is not None or case.get("method") is not None \
                    or case.get("functional_group") != "shared-core-integration":
                errors.append("unexpected-case-privacy-violation")
            case_duration = case.get("duration_seconds")
            if case_duration is not None and (type(case_duration) not in {int, float}
                                               or not math.isfinite(case_duration) or case_duration < 0):
                errors.append("invalid-case-duration")
            if case.get("method") is not None and (not isinstance(case["method"], str) or not METHOD.fullmatch(case["method"])):
                errors.append("unsafe-method")
            events = case.get("observed_events")
            if not isinstance(events, list) or any(event not in EVENTS for event in events):
                errors.append("invalid-case-events")
            else:
                valid_failure_sequence = (len(events) in {1, 2} and events[0] in FAILURE_EVENTS
                                          and (len(events) == 1 or events[1] == "Finished"))
                if len(set(events)) != len(events) or ("Finished" in events and events != ["Finished"]
                                                       and events != ["Skipped", "Finished"]
                                                       and not valid_failure_sequence):
                    errors.append("invalid-case-event-sequence")
                if events:
                    observed_in_partition += 1
                if case["result"] == "passed" and events != ["Finished"]:
                    errors.append("passed-case-event-sequence-invalid")
                elif case["result"] == "skipped":
                    if (not case["expected"] or case.get("file") is None
                            or (case.get("file"), case.get("method")) not in OPTIONAL_SKIP_CASES):
                        errors.append("optional-skip-case-not-allowlisted")
                    if events not in (["Skipped"], ["Skipped", "Finished"]):
                        errors.append("skipped-case-event-sequence-invalid")
                elif case["result"] == "failed" and not valid_failure_sequence:
                    errors.append("failed-case-event-sequence-invalid")
                elif case["result"] == "missing" and events:
                    errors.append("missing-case-has-events")
                elif case["result"] == "invalid" and (not events or events == ["Finished"]
                                                         or events in (["Skipped"], ["Skipped", "Finished"])
                                                         or valid_failure_sequence):
                    errors.append("invalid-case-result-has-valid-events")
                elif case["result"] == "unexpected" and (case["expected"] or not events):
                    errors.append("invalid-unexpected-case-evidence")
        if part.get("expected_cases") != expected_in_partition or part.get("observed_cases") != observed_in_partition:
            errors.append("partition-case-totals-mismatch")
        expected_partition_groups = sorted(partition_groups)
        expected_partition_group = (expected_partition_groups[0] if len(expected_partition_groups) == 1
                                    else "shared-core-integration")
        if part.get("functional_groups") != expected_partition_groups or part.get("functional_group") != expected_partition_group:
            errors.append("partition-source-groups-mismatch")
        if part.get("status") not in {"passed", "failed"} or type(part.get("exit_code")) is not int:
            errors.append("invalid-partition-outcome")
        elif (part["status"] == "passed") != (part["exit_code"] == 0):
            errors.append("partition-status-exit-mismatch")
        elif part["status"] == "passed" and any(
                _object(case) and case.get("expected") is True
                and case.get("result") not in {"passed", "skipped"} for case in part_cases):
            errors.append("passed-partition-has-unsuccessful-case")
    if len(observed) != len(set(observed)):
        errors.append("duplicate-observed-hmac")
    if set(observed) != set(all_hmacs):
        errors.append("inventory-observed-hmac-set-mismatch")
    if sum(result_counts.values()) != inventory_case_total + result_counts["unexpected"]:
        errors.append("case-result-total-mismatch")
    ev = receipt.get("evidence_validation")
    if not _object(ev):
        errors.append("invalid-evidence-validation")
    else:
        _keys(ev, {"valid", "errors"}, {"valid", "errors"}, "evidence-validation", errors)
        if type(ev.get("valid")) is not bool or not isinstance(ev.get("errors"), list):
            errors.append("invalid-evidence-validation")
        elif any(not isinstance(code, str) or code not in VALIDATION_ERROR_CODES for code in ev["errors"]):
            errors.append("unsafe-evidence-validation-error")
        elif ev["valid"] and ev["errors"]:
            errors.append("valid-evidence-has-errors")
        elif not ev["valid"]:
            errors.append("runner-receipt-reports-invalid-evidence")
    if receipt.get("status") == "passed" and (result_counts["failed"] or result_counts["missing"]
            or result_counts["invalid"] or result_counts["unexpected"] or any(p.get("status") != "passed" for p in partitions if _object(p))):
        errors.append("passed-receipt-has-unsuccessful-evidence")
    if receipt.get("status") == "passed" and receipt.get("failure_class") is not None:
        errors.append("passed-receipt-has-failure-class")
    if receipt.get("status") == "failed" and receipt.get("failure_class") is None:
        errors.append("failed-receipt-missing-failure-class")
    if receipt.get("status") == "passed" and receipt.get("stage") is not None:
        errors.append("passed-receipt-has-failure-stage")
    if receipt.get("status") == "passed" and receipt.get("cases") != inventory_case_total:
        errors.append("passed-receipt-case-total-mismatch")
    return sorted(set(errors))


def validate_receipt(receipt: Any, *, run_id: str, attempt: str, commit_sha: str) -> list[str]:
    try:
        return _validate_receipt(receipt, run_id=run_id, attempt=attempt, commit_sha=commit_sha)
    except (TypeError, ValueError, KeyError, OSError):
        return ["malformed-receipt-value"]


def _validate_provider_metadata(metadata: Any, receipt: dict[str, Any], *, run_id: str,
                               attempt: str, commit_sha: str, artifact_name: str) -> list[str]:
    """Compare supplied sanitized metadata. A match is consistency, not independent proof."""
    errors: list[str] = []
    if not _object(metadata):
        return ["provider-metadata-not-object"]
    fields = {"schema_version", "artifact_name", "run_id", "run_attempt", "commit_sha", "source_totals",
              "total_cases", "identity_scheme"}
    required = {"schema_version", "artifact_name", "run_id", "run_attempt", "commit_sha", "source_totals", "total_cases"}
    _keys(metadata, fields, required, "provider-metadata", errors)
    expected_identity = (run_id, attempt, commit_sha, artifact_name)
    actual_identity = (metadata.get("run_id"), metadata.get("run_attempt"), metadata.get("commit_sha"), metadata.get("artifact_name"))
    if type(metadata.get("schema_version")) is not int or metadata.get("schema_version") != 1 \
            or actual_identity != expected_identity:
        errors.append("provider-metadata-attempt-identity-mismatch")
    if "identity_scheme" in metadata and metadata.get("identity_scheme") != "attempt-hmac-sha256":
        errors.append("provider-identity-scheme-mismatch")
    totals = metadata.get("source_totals")
    if not isinstance(totals, list):
        errors.append("provider-source-totals-invalid")
        totals = []
    normalized: dict[str, int] = {}
    source_hashes: dict[str, list[str]] = {}
    hash_fields_seen = 0
    for item in totals:
        if not _object(item) or set(item) not in ({"path", "case_count"}, {"path", "case_count", "case_hmacs"}):
            errors.append("provider-source-total-invalid")
            continue
        path, count = item.get("path"), item.get("case_count")
        if not isinstance(path, str) or not SAFE_PATH.fullmatch(path) or ".." in Path(path).parts or type(count) is not int or count < 0:
            errors.append("provider-source-total-invalid")
            continue
        if path in normalized:
            errors.append("provider-duplicate-source-total")
        normalized[path] = count
        if "case_hmacs" in item:
            hash_fields_seen += 1
            hashes = item["case_hmacs"]
            if not isinstance(hashes, list) or any(not isinstance(value, str) or not HEX64.fullmatch(value)
                                                   for value in hashes):
                errors.append("provider-source-hmacs-invalid")
            else:
                source_hashes[path] = hashes
    expected = {item["path"]: item["case_count"] for item in receipt.get("inventory", {}).get("files", [])
                if _object(item) and isinstance(item.get("path"), str) and type(item.get("case_count")) is int}
    if normalized != expected:
        errors.append("provider-source-totals-mismatch")
    if type(metadata.get("total_cases")) is not int or metadata["total_cases"] != sum(expected.values()):
        errors.append("provider-total-cases-mismatch")
    if hash_fields_seen:
        if metadata.get("identity_scheme") != "attempt-hmac-sha256":
            errors.append("provider-identity-scheme-mismatch")
        if hash_fields_seen != len(totals) or set(source_hashes) != set(expected):
            errors.append("provider-source-hmacs-incomplete")
        all_hashes = [value for values in source_hashes.values() for value in values]
        if len(all_hashes) != len(set(all_hashes)):
            errors.append("provider-duplicate-hmac")
        expected_hashes = {item["path"]: {entry["hmac_sha256"] for entry in item.get("case_identities", [])
                                          if _object(entry)}
                           for item in receipt.get("inventory", {}).get("files", []) if _object(item)}
        for path, hashes in source_hashes.items():
            if len(hashes) != normalized.get(path) or set(hashes) != expected_hashes.get(path, set()):
                errors.append("provider-source-hmac-set-mismatch")
    return sorted(set(errors))


def validate_provider_metadata(metadata: Any, receipt: dict[str, Any], *, run_id: str,
                               attempt: str, commit_sha: str, artifact_name: str) -> list[str]:
    try:
        return _validate_provider_metadata(metadata, receipt, run_id=run_id, attempt=attempt,
                                            commit_sha=commit_sha, artifact_name=artifact_name)
    except (TypeError, ValueError, KeyError, OSError):
        return ["malformed-provider-metadata-value"]


def _read_json(path: Path) -> Any:
    return json.loads(path.read_text(encoding="utf-8"), parse_constant=lambda _: (_ for _ in ()).throw(ValueError("non-finite JSON")))


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("receipt", type=Path)
    parser.add_argument("--run-id", required=True)
    parser.add_argument("--attempt", required=True)
    parser.add_argument("--commit", required=True)
    parser.add_argument("--provider-metadata", type=Path)
    parser.add_argument("--artifact-name", default="")
    args = parser.parse_args(argv)
    try:
        receipt = _read_json(args.receipt)
        errors = validate_receipt(receipt, run_id=args.run_id, attempt=args.attempt, commit_sha=args.commit)
        provider_errors = []
        if args.provider_metadata:
            metadata = _read_json(args.provider_metadata)
            provider_errors = validate_provider_metadata(metadata, receipt,
                run_id=args.run_id, attempt=args.attempt, commit_sha=args.commit, artifact_name=args.artifact_name)
    except (OSError, ValueError, json.JSONDecodeError) as error:
        print(f"malformed acceptance input: {type(error).__name__}", file=sys.stderr)
        return 2
    if errors or provider_errors:
        print("receipt errors: " + ", ".join(errors or ["none"]), file=sys.stderr)
        if args.provider_metadata:
            print("provider metadata errors: " + ", ".join(provider_errors or ["none"]), file=sys.stderr)
        return 1
    print("runner receipt internally consistent; independent expanded-case proof and hosted acceptance not established")
    if args.provider_metadata:
        rows = metadata.get("source_totals") if isinstance(metadata, dict) else None
        if isinstance(rows, list) and any(_object(row) and "case_hmacs" in row for row in rows):
            print("supplied provider metadata is identity/source-total/HMAC consistent; independent provenance not established")
        else:
            print("supplied provider metadata identity/source totals are consistent; case-HMAC join unavailable")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
