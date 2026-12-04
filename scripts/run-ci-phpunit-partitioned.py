#!/usr/bin/env python3
"""Run the complete PHPUnit inventory in bounded, sequential PHP processes."""

from __future__ import annotations

import contextlib
from dataclasses import dataclass
import hmac
import json
import math
import os
from pathlib import Path
import re
import selectors
from types import SimpleNamespace
import signal
import subprocess
import sys
import tempfile
import time
import xml.etree.ElementTree as ET


MAX_CASES_PER_PROCESS = 300
MEMORY_LIMIT = "512M"
PARTITION_TIMEOUT_SECONDS = 3600
PHPUNIT = "vendor/bin/phpunit"
PHPUNIT_NAMESPACE = "https://xml.phpunit.de/testSuite"
ALLOWED_SUITES = {"Unit", "Feature"}
FUNCTIONAL_GROUPS = (
    "accounts-authentication", "portfolios-holdings-transactions", "cash-funds-charges",
    "kite-import-sync-reconciliation", "strategies-screeners-artifacts",
    "universe-pricing-corporate-actions", "fundamentals-ml-ai",
    "admin-notifications-operations", "shared-core-integration",
)


def functional_group(test_file: "TestFile", app_dir: Path | None = None) -> str:
    """Assign by whole path/name tokens; ambiguous/new areas broaden to shared."""
    matches, _ = functional_mapping_evidence(test_file, app_dir)
    return matches[0] if len(matches) == 1 else "shared-core-integration"


def functional_mapping_evidence(test_file: "TestFile", app_dir: Path | None = None) -> tuple[list[str], list[str]]:
    """Return heuristic matches and normalized path tokens for review evidence."""
    path = test_file.path
    if app_dir is not None:
        try:
            path = path.resolve().relative_to((app_dir / "tests").resolve())
        except ValueError:
            pass
    # Split CamelCase and punctuation so `AuthLoginTest` matches, while `Catalog`
    # cannot accidentally match `cat` or `AiService` cannot match `ai` in `mail`.
    value = re.sub(r"([a-z0-9])([A-Z])", r"\1 \2", str(path))
    tokens = set(re.findall(r"[a-z0-9]+", value.lower()))
    rules = (
        ({"auth", "authentication", "account", "accounts", "totp", "login", "user", "users", "session"}, "accounts-authentication"),
        ({"portfolio", "portfolios", "holding", "holdings", "transaction", "transactions", "position", "positions"}, "portfolios-holdings-transactions"),
        ({"cash", "fund", "funds", "charge", "charges", "lending", "deposit", "withdraw"}, "cash-funds-charges"),
        ({"kite", "zerodha", "reconciliation", "sync"}, "kite-import-sync-reconciliation"),
        ({"strategy", "strategies", "screener", "screeners", "artifact", "artifacts", "backtest"}, "strategies-screeners-artifacts"),
        ({"universe", "pricing", "corporateaction", "marketdata", "pricehistory", "bhavcopy"}, "universe-pricing-corporate-actions"),
        ({"fundamental", "fundamentals", "ml", "ai", "model", "training", "benchmark"}, "fundamentals-ml-ai"),
        ({"admin", "notification", "notifications", "operation", "operations", "ops", "v8", "v9"}, "admin-notifications-operations"),
    )
    matches = {group for names, group in rules if tokens.intersection(names)}
    if {"corporate", "action"}.issubset(tokens) or {"market", "data"}.issubset(tokens) or {"price", "history"}.issubset(tokens):
        matches.add("universe-pricing-corporate-actions")
    return sorted(matches), sorted(tokens)


def validate_functional_inventory(files: list["TestFile"], app_dir: Path | None = None) -> dict[str, list[str]]:
    """Return a total file-to-group mapping, rejecting empty/duplicate case inventory."""
    if not files:
        raise ValueError("functional inventory is empty")
    seen: set[str] = set()
    groups: dict[str, list[str]] = {group: [] for group in FUNCTIONAL_GROUPS}
    for item in files:
        if not item.case_ids:
            raise ValueError(f"functional inventory contains zero-case file: {item.path}")
        if len(set(item.case_ids)) != len(item.case_ids):
            duplicate = next(case_id for case_id in item.case_ids if item.case_ids.count(case_id) > 1)
            raise ValueError(f"functional inventory contains duplicate case: {duplicate}")
        overlap = seen.intersection(item.case_ids)
        if overlap:
            raise ValueError(f"functional inventory contains duplicate case: {sorted(overlap)[0]}")
        seen.update(item.case_ids)
        group = functional_group(item, app_dir)
        groups[group].append(str(item.path))
    return {group: paths for group, paths in groups.items() if paths}


def source_inventory(app_dir: Path) -> list[Path]:
    """Enumerate PHP test files in the suites selected by app/phpunit.xml."""
    root = (app_dir / "tests").resolve()
    config = ET.parse(app_dir / "phpunit.xml").getroot()
    configured = {}
    for suite in config.findall("./testsuites/testsuite"):
        name = suite.get("name")
        directories = [node.text.strip() for node in suite.findall("directory") if node.text and node.text.strip()]
        if name in configured or len(directories) != 1:
            raise ValueError("PHPUnit suite configuration is ambiguous")
        configured[name] = directories[0]
    if configured != {"Unit": "tests/Unit", "Feature": "tests/Feature"}:
        raise ValueError("PHPUnit suites differ from the supported Unit/Feature inventory")
    paths = []
    for relative in configured.values():
        suite_root = (app_dir / relative).resolve()
        try:
            suite_root.relative_to(root)
        except ValueError as error:
            raise ValueError("PHPUnit suite directory is outside app/tests") from error
        paths.extend(path.resolve() for path in suite_root.rglob("*.php")
                     if path.is_file() and path.name.endswith(("Test.php", "Tests.php")))
    return sorted(paths)


def validate_source_inventory(files: list["TestFile"], app_dir: Path) -> dict[str, object]:
    """Require exact PHPUnit/source coverage; labels remain heuristic diagnostics."""
    source_files = source_inventory(app_dir)
    discovered = {item.path.resolve() for item in files}
    source = set(source_files)
    missing = sorted(str(path) for path in source - discovered)
    unexpected = sorted(str(path) for path in discovered - source)
    if missing or unexpected:
        raise ValueError(
            f"PHPUnit/source inventory mismatch: undiscovered={missing[:20]} "
            f"unexpected={unexpected[:20]} (source_files={len(source)}, discovered_files={len(discovered)})"
        )
    groups = validate_functional_inventory(files, app_dir)
    return {
        "source_files": len(source_files), "discovered_files": len(discovered),
        "case_count": sum(len(item.case_ids) for item in files), "groups": groups,
        "semantic_accuracy": "unverified; requires hosted expanded PHPUnit inventory review",
        "files": [
            {"path": str(item.path.resolve()), "suite": item.suite,
             "functional_group": functional_group(item, app_dir),
             "mapping_evidence": {
                 "rule": "whole-path-name-tokens-v1",
                 "tokens": functional_mapping_evidence(item, app_dir)[1],
                 "matched_groups": functional_mapping_evidence(item, app_dir)[0],
             },
             "case_count": len(item.case_ids),
             "case_ids": list(item.case_ids)}
            for item in files
        ],
    }


@dataclass(frozen=True)
class TestFile:
    path: Path
    suite: str
    case_ids: tuple[str, ...]


def load_inventory(xml_path: Path, app_dir: Path) -> list[TestFile]:
    """Read PHPUnit's full discovered case inventory, including data sets."""
    tests_root = (app_dir / "tests").resolve()
    files: dict[Path, tuple[str, list[str]]] = {}
    all_ids: set[str] = set()

    root = ET.parse(xml_path).getroot()
    for test_class in root.findall(f".//{{{PHPUNIT_NAMESPACE}}}testClass"):
        raw_path = test_class.get("file")
        class_name = test_class.get("name", "")
        if not raw_path or not class_name:
            raise ValueError("PHPUnit inventory contains a test class without a file or name")

        candidate = Path(raw_path)
        path = (candidate if candidate.is_absolute() else app_dir / candidate).resolve()
        try:
            relative = path.relative_to(tests_root)
        except ValueError as error:
            raise ValueError(f"PHPUnit inventory references a file outside app/tests: {path}") from error
        if not path.is_file() or len(relative.parts) < 2 or relative.parts[0] not in ALLOWED_SUITES:
            raise ValueError(f"PHPUnit inventory references an unsupported test file: {path}")

        suite = relative.parts[0]
        existing = files.get(path)
        if existing is None:
            ids: list[str] = []
            files[path] = (suite, ids)
        else:
            previous_suite, ids = existing
            if previous_suite != suite:
                raise ValueError(f"Test file is assigned to multiple suites: {path}")

        methods = test_class.findall(f"{{{PHPUNIT_NAMESPACE}}}testMethod")
        if not methods:
            raise ValueError(f"PHPUnit inventory contains a test class with no test cases: {class_name}")
        for method in methods:
            case_id = method.get("id")
            if not case_id:
                raise ValueError(f"PHPUnit inventory contains a test case without an id: {class_name}")
            if case_id in all_ids:
                raise ValueError(f"PHPUnit inventory contains a duplicate test case id: {case_id}")
            all_ids.add(case_id)
            ids.append(case_id)

    if not files:
        raise ValueError("PHPUnit discovered no test cases; refusing an empty green run")

    return [TestFile(path, suite, tuple(ids)) for path, (suite, ids) in files.items()]


def partition_inventory(files: list[TestFile], max_cases: int = MAX_CASES_PER_PROCESS) -> list[list[TestFile]]:
    """Group complete test files in discovery order, never mixing suites."""
    if not files:
        raise ValueError("PHPUnit inventory contains no test files; refusing an empty green run")
    if max_cases < 1:
        raise ValueError("max_cases must be positive")

    batches: list[list[TestFile]] = []
    current: list[TestFile] = []
    current_count = 0
    current_suite: str | None = None

    for test_file in files:
        count = len(test_file.case_ids)
        if count > max_cases:
            raise ValueError(
                f"A single test file exceeds the {max_cases}-case process limit: "
                f"{test_file.path} ({count} cases)"
            )
        if current and (current_suite != test_file.suite or current_count + count > max_cases):
            batches.append(current)
            current = []
            current_count = 0
        current.append(test_file)
        current_count += count
        current_suite = test_file.suite

    if current:
        batches.append(current)
    return batches


CASE_EVENT = re.compile(r"^Test (Finished|Skipped|Failed|Errored|Marked Incomplete|Considered Risky|Risky) \((.+)\)$")
EXPECTED_OPTIONAL_SKIP_CASES = {
    "Tests\\Unit\\ViteAssetPathTest::test_vite_entry_urls_are_root_relative_for_subdirectory_deploy",
    "Tests\\Feature\\V8\\MlBoundedTrainingCampaignTest::test_real_adapter_campaign_completes_each_horizon_with_persisted_evidence",
}


def case_outcomes(event_log: Path) -> dict[str, list[str]]:
    """Collect PHPUnit's terminal lifecycle events for each case."""
    outcomes: dict[str, list[str]] = {}
    if not event_log.is_file():
        return outcomes
    for line in event_log.read_text(errors="replace").splitlines():
        match = CASE_EVENT.fullmatch(line)
        if match:
            event, case_id = match.groups()
            outcomes.setdefault(case_id, []).append(event)
    return outcomes


def validate_case_outcomes(
    expected: list[str],
    outcomes: dict[str, list[str]],
    expected_optional_skips: set[str],
) -> list[str]:
    """Require one complete, successful PHPUnit lifecycle for every inventory case."""
    expected_ids = set(expected)
    actual_ids = set(outcomes)
    missing = sorted(expected_ids - actual_ids)
    unexpected = sorted(actual_ids - expected_ids)
    invalid = []
    failed = 0
    for case_id, events in outcomes.items():
        if case_id not in expected_ids:
            continue
        sequence = tuple(events)
        if sequence == ("Finished",):
            continue
        # PHPUnit emits a case failure event before its final Finished event.
        # That is a legitimate failed test lifecycle, not malformed evidence.
        if (len(sequence) in {1, 2} and sequence[0] in {
                "Failed", "Errored", "Marked Incomplete", "Considered Risky", "Risky"}
                and (len(sequence) == 1 or sequence[1] == "Finished")):
            failed += 1
            continue
        if case_id in expected_optional_skips and sequence in {
            ("Skipped",),
            ("Skipped", "Finished"),
        }:
            continue
        invalid.append((case_id, sequence))
    invalid.sort()
    issues = []
    if missing:
        issues.append(f"missing_cases={len(missing)}")
    if unexpected:
        issues.append(f"unexpected_cases={len(unexpected)}")
    if invalid:
        issues.append(f"invalid_terminal_sequences={len(invalid)}")
    if failed:
        issues.append(f"failed_cases={failed}")
    return issues


class _ExecutionCancelled(Exception):
    pass


def _terminate_process_group(process: subprocess.Popen) -> None:
    """Boundedly stop only the session created for this child and reap it."""
    try:
        os.killpg(process.pid, signal.SIGTERM)
    except ProcessLookupError:
        pass
    try:
        process.wait(timeout=0.5)
    except subprocess.TimeoutExpired:
        pass
    try:
        os.killpg(process.pid, 0)
    except ProcessLookupError:
        pass
    else:
        try:
            os.killpg(process.pid, signal.SIGKILL)
        except ProcessLookupError:
            pass
    if process.poll() is None:
        try:
            process.wait(timeout=1.0)
        except subprocess.TimeoutExpired as error:
            raise RuntimeError("owned subprocess could not be reaped after SIGKILL") from error


def _bounded_subprocess(command: list[str], cwd: Path):
    """Capture bounded tails without waiting indefinitely on inherited pipes."""
    limit = 16_384
    process = subprocess.Popen(command, cwd=cwd, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                               start_new_session=True)
    tails = {"stdout": bytearray(), "stderr": bytearray()}
    selector = selectors.DefaultSelector()
    for name, pipe in (("stdout", process.stdout), ("stderr", process.stderr)):
        selector.register(pipe, selectors.EVENT_READ, name)
    deadline = time.monotonic() + PARTITION_TIMEOUT_SECONDS
    exited_at = None
    try:
        while selector.get_map() or process.poll() is None:
            now = time.monotonic()
            if now >= deadline:
                _terminate_process_group(process)
                raise subprocess.TimeoutExpired(command, PARTITION_TIMEOUT_SECONDS,
                                                bytes(tails["stdout"]), bytes(tails["stderr"]))
            status = process.poll()
            if status is not None:
                exited_at = exited_at or now
                # A descendant must not outlive a successful command, even if
                # it closed both inherited pipes. Give it a short exit grace.
                if now - exited_at >= 1.0:
                    _terminate_process_group(process)
                    raise subprocess.SubprocessError("owned subprocess group survived its leader")
            for key, _ in selector.select(min(0.1, max(0.0, deadline - now))):
                try:
                    chunk = os.read(key.fileobj.fileno(), 4096)
                except OSError:
                    chunk = b""
                if not chunk:
                    selector.unregister(key.fileobj)
                    continue
                tail = tails[key.data]
                tail.extend(chunk)
                if len(tail) > limit:
                    del tail[:-limit]
        try:
            returncode = process.wait(timeout=max(0.0, deadline - time.monotonic()))
        except subprocess.TimeoutExpired:
            _terminate_process_group(process)
            raise subprocess.TimeoutExpired(command, PARTITION_TIMEOUT_SECONDS,
                                            bytes(tails["stdout"]), bytes(tails["stderr"]))
        try:
            os.killpg(process.pid, 0)
        except ProcessLookupError:
            pass
        else:
            _terminate_process_group(process)
            raise subprocess.SubprocessError("owned subprocess group survived its leader")
        return SimpleNamespace(returncode=returncode,
                               stdout=bytes(tails["stdout"]).decode(errors="replace"),
                               stderr=bytes(tails["stderr"]).decode(errors="replace"))
    except (_ExecutionCancelled, KeyboardInterrupt):
        _terminate_process_group(process)
        raise _ExecutionCancelled("runner interrupted")
    except BaseException:
        _terminate_process_group(process)
        raise
    finally:
        selector.close()
        for pipe in (process.stdout, process.stderr):
            if pipe is not None:
                pipe.close()


def _execute(command: list[str], app_dir: Path, run):
    if run is subprocess.run:
        return _bounded_subprocess(command, app_dir)
    # Injected runners are used by deterministic offline contracts.
    return run(command, cwd=app_dir, check=False, capture_output=True, text=True,
               timeout=PARTITION_TIMEOUT_SECONDS)


def _failure_class(events: dict[str, list[str]], result, failure_detail: str | None) -> str:
    all_events = {event for sequence in events.values() for event in sequence}
    if "Failed" in all_events:
        return "assertion"
    if "Errored" in all_events:
        text = f"{result.stdout or ''}\n{result.stderr or ''}".lower()
        if any(word in text for word in ("setup", "teardown", "fixture", "data provider", "database seed")):
            return "fixture-error"
        return "test-error"
    if failure_detail == "timeout":
        return "timeout"
    return "infrastructure-or-setup"


def _run_batch(
    batch: list[TestFile],
    index: int,
    total: int,
    event_log: Path,
    app_dir: Path,
    run=subprocess.run,
    time_binary: str = "/usr/bin/time",
    expected_optional_skips: set[str] = EXPECTED_OPTIONAL_SKIP_CASES,
    result_records: list[dict[str, object]] | None = None,
) -> int:
    expected = [case_id for test_file in batch for case_id in test_file.case_ids]
    command = [
        time_binary,
        "-v",
        "php",
        "-d",
        f"memory_limit={MEMORY_LIMIT}",
        PHPUNIT,
        "-c",
        "phpunit.xml",
        *(str(test_file.path) for test_file in batch),
        "--log-events-text",
        str(event_log),
    ]
    case_count = len(expected)
    suite = batch[0].suite
    print(f"PHPUnit partition {index}/{total}: suite={suite}, discovered_cases={case_count}")
    started = time.monotonic()
    result = None
    failure_class = None
    failure_detail = None
    try:
        result = _execute(command, app_dir, run)
        status = int(result.returncode)
        if status != 0:
            events = case_outcomes(event_log)
            if any("Failed" in values or "Errored" in values for values in events.values()):
                failure_class = _failure_class(events, result, failure_detail)
            elif status < 0:
                failure_class = "signal"
                try:
                    failure_detail = signal.Signals(-status).name
                except ValueError:
                    failure_detail = f"signal {-status}"
            else:
                failure_class = "infrastructure-or-setup"
    except subprocess.TimeoutExpired as error:
        status, failure_class = 124, "timeout"
        failure_detail = f"timeout after {error.timeout}s" if error.timeout is not None else "process timed out"
        stdout = error.stdout.decode(errors="replace") if isinstance(error.stdout, bytes) else (error.stdout or "")
        stderr = error.stderr.decode(errors="replace") if isinstance(error.stderr, bytes) else (error.stderr or "")
        result = SimpleNamespace(returncode=status, stdout=stdout, stderr=stderr)
    except (_ExecutionCancelled, KeyboardInterrupt) as error:
        status, failure_class, failure_detail = 130, "cancelled", "runner interrupted"
        result = SimpleNamespace(returncode=status, stdout="", stderr="")
    except Exception as error:
        status, failure_class = 1, "infrastructure-or-runner-exception"
        failure_detail = f"{type(error).__name__}: {error}"
        result = SimpleNamespace(returncode=status, stdout="", stderr="")
    elapsed = round(time.monotonic() - started, 6)
    outcomes = case_outcomes(event_log)
    if status != 0:
        diagnostic_path = event_log.with_suffix(".diagnostics.txt")
        stdout = result.stdout or ""
        stderr = result.stderr or ""
        limit = 16_384
        diagnostic_path.write_text(
            f"failure_class={failure_class}\nexit_code={status}\nelapsed_seconds={elapsed}\n"
            f"detail={failure_detail or ''}\nstdout_tail:\n{stdout[-limit:]}\nstderr_tail:\n{stderr[-limit:]}"
        )
        print(f"PHPUnit partition {index}/{total} exited with status {result.returncode}; last recorded events:", file=sys.stderr)
        print("Raw PHPUnit output and event details are retained only in runner-local evidence.", file=sys.stderr)
        if result_records is not None:
            result_records.append(_partition_record(batch, index, expected, outcomes, status,
                                                    failure_class or "unknown", elapsed, diagnostic_path,
                                                    expected_optional_skips, app_dir))
        return status

    issues = validate_case_outcomes(expected, outcomes, expected_optional_skips)
    if issues:
        diagnostic_path = event_log.with_suffix(".diagnostics.txt")
        event_class = _failure_class(outcomes, result, None) if any(
            event in {"Failed", "Errored"}
            for sequence in outcomes.values() for event in sequence
        ) else "missing-or-invalid-results"
        diagnostic_path.write_text((f"failure_class={event_class}\n" +
                                    "issues=" + " ".join(issues) + "\n" +
                                    "event_tail:\n" + "\n".join(event_log.read_text(errors="replace").splitlines()[-100:])
                                    if event_log.is_file() else "failure_class=missing-or-invalid-results\n" +
                                    "issues=" + " ".join(issues) + "\n")[-16_384:])
        # Event identities can contain arbitrary provider data. Keep raw details
        # in the private attempt directory and publish only bounded counts.
        print(f"PHPUnit partition {index}/{total} terminal outcome inventory mismatch: "
              f"expected_cases={len(expected)} observed_cases={len(outcomes)} " + " ".join(issues),
              file=sys.stderr)
        if result_records is not None:
            result_records.append(_partition_record(batch, index, expected, outcomes, 1,
                                                    event_class, elapsed, diagnostic_path,
                                                    expected_optional_skips, app_dir))
        return 1
    skipped = sum("Skipped" in events for events in outcomes.values())
    print(
        f"PHPUnit partition {index}/{total}: inventory verified "
        f"({len(outcomes)} terminal cases, {skipped} skipped)"
    )
    if result_records is not None:
        result_records.append(_partition_record(batch, index, expected, outcomes, 0, None, elapsed, event_log,
                                                expected_optional_skips, app_dir))
    return 0


def _partition_record(batch, index, expected, outcomes, exit_code, failure_class, elapsed, evidence_path,
                      expected_optional_skips=frozenset(), app_dir: Path | None = None):
    expected_set = set(expected)
    case_files = {case_id: item for item in batch for case_id in item.case_ids}
    cases = []
    for case_id in expected:
        events = outcomes.get(case_id, [])
        if events == ["Finished"]:
            result = "passed"
        elif case_id in expected_optional_skips and events in (["Skipped"], ["Skipped", "Finished"]):
            result = "skipped"
        elif not events:
            result = "missing"
        elif any(event in events for event in ("Failed", "Errored", "Marked Incomplete", "Risky", "Considered Risky")):
            result = "failed"
        else:
            result = "invalid"
        source = case_files.get(case_id)
        source_file = str(source.path) if source is not None else None
        source_group = functional_group(source, app_dir) if source is not None else "shared-core-integration"
        cases.append({"case_id": case_id, "file": source_file,
                      "functional_group": source_group, "expected": True, "observed_events": events,
                      "result": result, "duration_seconds": None})
    for case_id in sorted(set(outcomes) - expected_set):
        cases.append({"case_id": case_id, "file": None,
                      "functional_group": "shared-core-integration", "expected": False,
                      "observed_events": outcomes[case_id],
                      "result": "unexpected", "duration_seconds": None})
    return {"partition": index, "suite": batch[0].suite, "exit_code": exit_code,
            "status": "passed" if exit_code == 0 else "failed", "failure_class": failure_class,
            "functional_group": next(iter({functional_group(item, app_dir) for item in batch}))
                if len({functional_group(item, app_dir) for item in batch}) == 1 else "shared-core-integration",
            "functional_groups": sorted({functional_group(item, app_dir) for item in batch}),
            "duration_seconds": elapsed, "expected_cases": len(expected),
            "observed_cases": len(outcomes), "evidence": str(evidence_path), "cases": cases}


def _write_cancelled_inventory_summary(work_dir: Path, app_dir: Path) -> int:
    """Write a truthful all-unstarted aggregate if cancellation follows inventory."""
    try:
        inventory = json.loads((work_dir / "phpunit-functional-inventory.json").read_text())
        files = [TestFile((app_dir / item["path"]).resolve(), item["suite"], tuple(item["case_ids"]))
                 for item in inventory["files"]]
        batches = partition_inventory(files)
    except (OSError, ValueError, KeyError, TypeError, json.JSONDecodeError):
        return _write_inventory_failure(work_dir, 130, "cancelled", "", "runner interrupted",
                                        0.0, stage="runner")
    groups = []
    for index, batch in enumerate(batches, start=1):
        failure_class = "cancelled" if index == 1 else "not-run-after-global-cancellation"
        expected = [case_id for item in batch for case_id in item.case_ids]
        record = _partition_record(batch, index, expected, {}, 130, failure_class, 0,
                                   work_dir / f"phpunit-events-{index:03d}.txt", app_dir=app_dir)
        record["functional_groups"] = sorted({functional_group(item, app_dir) for item in batch})
        record["functional_group"] = (record["functional_groups"][0]
            if len(record["functional_groups"]) == 1 else "shared-core-integration")
        groups.append(record)
    cases = sum(len(item.case_ids) for item in files)
    summary = {
        "status": "failed", "stage": "runner", "failure_class": "cancelled", "exit_code": 130,
        "cancellation_observed": True,
        "cases": cases, "partitions": len(batches), "completed_partitions": min(1, len(batches)),
        "case_results": {name: (cases if name == "missing" else 0)
                         for name in ("passed", "skipped", "failed", "missing", "invalid", "unexpected")},
        "failures": groups[:1], "groups": groups,
        "semantic_accuracy": "unverified; requires hosted expanded PHPUnit inventory review",
    }
    (work_dir / "phpunit-run-summary.json").write_text(json.dumps(summary, indent=2) + "\n")
    return 130


def run_partitioned(
    files: list[TestFile],
    app_dir: Path,
    work_dir: Path,
    run=subprocess.run,
    time_binary: str = "/usr/bin/time",
    keep_evidence: bool | None = None,
) -> int:
    work_dir.mkdir(parents=True, exist_ok=True)
    batches = partition_inventory(files)
    total_cases = sum(len(test_file.case_ids) for test_file in files)
    print(
        f"PHPUnit inventory verified: {total_cases} cases across {len(files)} files; "
        f"{len(batches)} sequential processes, at most {MAX_CASES_PER_PROCESS} cases each"
    )

    if keep_evidence is None:
        keep_evidence = os.environ.get("GITHUB_ACTIONS", "").lower() == "true"
    failures: list[dict[str, object]] = []
    partition_records: list[dict[str, object]] = []
    cancellation_observed = False
    try:
        for index, batch in enumerate(batches, start=1):
            event_log = work_dir / f"phpunit-events-{index:03d}.txt"
            records: list[dict[str, object]] = []
            status = _run_batch(batch, index, len(batches), event_log, app_dir, run, time_binary,
                                result_records=records)
            partition_record = records[0] if records else _partition_record(
                batch, index, [case_id for item in batch for case_id in item.case_ids], {}, status,
                                                    "unknown", 0, event_log, app_dir=app_dir)
            partition_record["functional_groups"] = sorted({functional_group(item, app_dir) for item in batch})
            partition_record["functional_group"] = (partition_record["functional_groups"][0]
                if len(partition_record["functional_groups"]) == 1 else "shared-core-integration")
            partition_records.append(partition_record)
            if status != 0:
                partition_record["files"] = [str(item.path) for item in batch]
                failures.append(partition_record)
                if status == 130 or partition_record.get("failure_class") == "cancelled":
                    for pending_index, pending_batch in enumerate(batches[index:], start=index + 1):
                        expected = [case_id for item in pending_batch for case_id in item.case_ids]
                        pending = _partition_record(pending_batch, pending_index, expected, {}, 130,
                                                    "not-run-after-global-cancellation", 0,
                                                    work_dir / f"phpunit-events-{pending_index:03d}.txt",
                                                    app_dir=app_dir)
                        pending["functional_groups"] = sorted({functional_group(item, app_dir) for item in pending_batch})
                        pending["functional_group"] = (pending["functional_groups"][0]
                            if len(pending["functional_groups"]) == 1 else "shared-core-integration")
                        partition_records.append(pending)
                    break
    except (_ExecutionCancelled, KeyboardInterrupt):
        cancellation_observed = True
        # A signal can arrive between child processes as well as while one is
        # being waited on. Retain completed partition records and mark every
        # remaining partition as not run, so hosted evidence remains truthful.
        first_pending_index = len(partition_records) + 1
        for pending_index in range(first_pending_index, len(batches) + 1):
            pending_batch = batches[pending_index - 1]
            expected = [case_id for item in pending_batch for case_id in item.case_ids]
            failure = "cancelled" if pending_index == first_pending_index else "not-run-after-global-cancellation"
            pending = _partition_record(pending_batch, pending_index, expected, {}, 130, failure, 0,
                                       work_dir / f"phpunit-events-{pending_index:03d}.txt", app_dir=app_dir)
            pending["functional_groups"] = sorted({functional_group(item, app_dir) for item in pending_batch})
            pending["functional_group"] = (pending["functional_groups"][0]
                if len(pending["functional_groups"]) == 1 else "shared-core-integration")
            partition_records.append(pending)
            failures.append(pending)
    cancellation_observed = cancellation_observed or any(
        item.get("failure_class") == "cancelled" for item in partition_records)
    summary = {"status": "failed" if failures or cancellation_observed else "passed", "partitions": len(batches),
               "cases": total_cases, "completed_partitions": sum(
                   1 for item in partition_records if item.get("failure_class") != "not-run-after-global-cancellation"),
               "cancellation_observed": cancellation_observed,
               "exit_code": 130 if cancellation_observed else (int(failures[0]["exit_code"]) if failures else 0),
               "failure_class": "cancelled" if cancellation_observed else (
                   failures[0].get("failure_class") if failures else None),
               "case_results": {result: sum(case["result"] == result for group in partition_records
                                             for case in group["cases"])
                                 for result in ("passed", "skipped", "failed", "missing", "invalid", "unexpected")},
               "failures": failures, "groups": partition_records,
               "semantic_accuracy": "unverified; requires hosted expanded PHPUnit inventory review"}
    summary_path = work_dir / "phpunit-run-summary.json"
    summary_path.write_text(json.dumps(summary, indent=2) + "\n")
    print(f"PHPUnit aggregate: {summary['status']}; completed {summary['completed_partitions']} of "
          f"{len(batches)} independent partitions")
    if failures:
        if keep_evidence:
            print(f"Failure evidence retained at {work_dir}", file=sys.stderr)
        return next((int(item["exit_code"]) for item in failures if int(item["exit_code"]) != 0), 1)
    return 0


def main() -> int:
    def cancel(signum, frame):
        raise _ExecutionCancelled(f"received {signal.Signals(signum).name}")

    signal.signal(signal.SIGTERM, cancel)
    signal.signal(signal.SIGINT, cancel)
    if sys.argv[1:] == ["--bind-preupload-backend-status"]:
        return _bind_preupload_backend_status_from_environment()
    app_dir = Path(__file__).resolve().parents[1] / "app"
    if Path.cwd().resolve() != app_dir.resolve():
        print(f"Run partitioned PHPUnit from app directory: {app_dir}", file=sys.stderr)
        return 64
    if not Path("/usr/bin/time").is_file():
        print("Hosted PHPUnit partitioning requires GNU /usr/bin/time", file=sys.stderr)
        return 1

    temp_root = Path(os.environ.get("RUNNER_TEMP") or tempfile.gettempdir())
    temp_root.mkdir(parents=True, exist_ok=True)
    keep_evidence = os.environ.get("GITHUB_ACTIONS", "").lower() == "true"
    if keep_evidence:
        run_id = os.environ.get("GITHUB_RUN_ID", "")
        attempt = os.environ.get("GITHUB_RUN_ATTEMPT", "")
        try:
            work_dir = _create_attempt_evidence_dir(temp_root, run_id, attempt)
        except ValueError as error:
            print(str(error), file=sys.stderr)
            return 1
        try:
            status = _run_inventory(app_dir, work_dir)
        except (_ExecutionCancelled, KeyboardInterrupt):
            # Cancellation can interrupt Python validation and summary writes,
            # not only owned child waits. Repair any partial record with signals
            # deferred, preserving a valid completed summary when one exists.
            status = 130
            with _defer_finalization_signals():
                _record_attempt_cancellation(work_dir, app_dir)
        sha = os.environ.get("GITHUB_SHA", "")
        try:
            evidence_status = _finalize_attempt(work_dir, app_dir, run_id, attempt, sha)
            # Keep the post-finalization read in the same cancellation boundary.
            # A signal here must invalidate any success receipt just published.
            summary = _read_summary(work_dir)
        except (_ExecutionCancelled, KeyboardInterrupt):
            status = 130
            with _defer_finalization_signals():
                _record_attempt_cancellation(work_dir, app_dir)
                try:
                    evidence_status = _finalize_attempt(work_dir, app_dir, run_id, attempt, sha)
                    summary = _read_summary(work_dir)
                except Exception as error:
                    _discard_artifact_receipt(work_dir)
                    evidence_status, summary = 1, _read_summary(work_dir)
                    print(f"Unable to publish cancelled PHPUnit evidence ({type(error).__name__})",
                          file=sys.stderr)
        except Exception as error:
            # Read/write failures cannot escape with a green process result. Best
            # effort is a failed receipt; the workflow upload still fails closed
            # when no valid receipt can be produced.
            status = 1
            print(f"Unable to finalize PHPUnit evidence ({type(error).__name__})", file=sys.stderr)
            with _defer_finalization_signals():
                _record_attempt_finalization_failure(work_dir, app_dir)
                try:
                    evidence_status = _finalize_attempt(work_dir, app_dir, run_id, attempt, sha)
                    summary = _read_summary(work_dir)
                except Exception:
                    _discard_artifact_receipt(work_dir)
                    evidence_status, summary = 1, None
        print(f"PHPUnit evidence directory: {work_dir}", file=sys.stderr)
        receipt_exit = summary.get("exit_code") if isinstance(summary, dict) else None
        if type(receipt_exit) is int and receipt_exit != 0:
            return receipt_exit
        return 0 if evidence_status == 0 and status == 0 else evidence_status or status or 1
    with tempfile.TemporaryDirectory(prefix="stox-phpunit-partitions-", dir=temp_root) as temporary:
        work_dir = Path(temporary)
        return _run_inventory(app_dir, work_dir)


def _mark_attempt_cancelled(summary: dict[str, object]) -> None:
    """Record cancellation at attempt level without rewriting completed partitions."""
    summary["status"] = "failed"
    summary["exit_code"] = 130
    summary["failure_class"] = "cancelled"
    summary["cancellation_observed"] = True


def _atomic_write_text(path: Path, content: str) -> None:
    """Publish one evidence file atomically within its attempt directory."""
    temporary_path: Path | None = None
    try:
        with tempfile.NamedTemporaryFile("w", encoding="utf-8", dir=path.parent,
                                         prefix=f".{path.name}.", suffix=".tmp",
                                         delete=False) as handle:
            temporary_path = Path(handle.name)
            handle.write(content)
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(temporary_path, path)
        temporary_path = None
    finally:
        if temporary_path is not None:
            temporary_path.unlink(missing_ok=True)


def _write_json_atomic(path: Path, value: object) -> None:
    _atomic_write_text(path, json.dumps(value, indent=2) + "\n")


def _discard_artifact_receipt(work_dir: Path) -> None:
    """Best-effort removal of any receipt whose finalization did not return."""
    try:
        (work_dir / "artifact-evidence.json").unlink(missing_ok=True)
    except OSError:
        # If the filesystem refuses removal, userspace recovery cannot guarantee
        # that a stale artifact is gone; the caller still returns nonzero.
        pass


def _read_summary(work_dir: Path) -> dict[str, object] | None:
    try:
        value = json.loads((work_dir / "phpunit-run-summary.json").read_text(),
                           parse_constant=_reject_nonfinite_json)
        return value if isinstance(value, dict) else None
    except (OSError, ValueError, json.JSONDecodeError):
        return None


@contextlib.contextmanager
def _defer_finalization_signals():
    previous = {sig: signal.signal(sig, signal.SIG_IGN) for sig in (signal.SIGINT, signal.SIGTERM)}
    try:
        yield
    finally:
        for sig, handler in previous.items():
            signal.signal(sig, handler)


def _record_attempt_cancellation(work_dir: Path, app_dir: Path) -> None:
    # A signal can arrive immediately after a green receipt was atomically
    # installed. Remove it before recording cancellation so a failed retry can
    # never leave a success-shaped artifact visible to the upload step.
    (work_dir / "artifact-evidence.json").unlink(missing_ok=True)
    summary_path = work_dir / "phpunit-run-summary.json"
    summary = _read_summary(work_dir)
    if summary is None:
        if (work_dir / "phpunit-functional-inventory.json").is_file():
            _write_cancelled_inventory_summary(work_dir, app_dir)
        else:
            _write_inventory_failure(work_dir, 130, "cancelled", "", "runner interrupted during finalization",
                                     0.0, stage="runner")
        summary = _read_summary(work_dir) or {}
    _mark_attempt_cancelled(summary)
    _write_json_atomic(summary_path, summary)


def _record_attempt_finalization_failure(work_dir: Path, app_dir: Path) -> None:
    (work_dir / "artifact-evidence.json").unlink(missing_ok=True)
    summary = _read_summary(work_dir)
    if summary is None:
        _write_inventory_failure(work_dir, 1, "artifact-evidence-reconciliation", "",
                                 "runner finalization failed", 0.0, stage="runner")
        summary = _read_summary(work_dir) or {}
    summary["status"] = "failed"
    summary["exit_code"] = 1
    summary["failure_class"] = "artifact-evidence-reconciliation"
    summary["cancellation_observed"] = False
    _write_json_atomic(work_dir / "phpunit-run-summary.json", summary)


def _finalize_attempt(work_dir: Path, app_dir: Path, run_id: str, attempt: str, sha: str) -> int:
    summary_path = work_dir / "phpunit-run-summary.json"
    summary = _read_summary(work_dir)
    if summary is not None:
        summary["attempt_identity"] = {"run_id": run_id, "run_attempt": attempt, "commit_sha": sha}
        _write_json_atomic(summary_path, summary)
    return _write_artifact_evidence(work_dir, app_dir, run_id, attempt, sha)


def _bind_preupload_backend_status_from_environment() -> int:
    """Record the point-in-time backend status before evidence upload begins."""
    temp_root = Path(os.environ.get("RUNNER_TEMP") or tempfile.gettempdir())
    run_id = os.environ.get("GITHUB_RUN_ID", "")
    attempt = os.environ.get("GITHUB_RUN_ATTEMPT", "")
    sha = os.environ.get("GITHUB_SHA", "")
    backend_status = os.environ.get("STOX_PRE_UPLOAD_BACKEND_STATUS", "")
    if not re.fullmatch(r"[1-9][0-9]*", run_id) or not re.fullmatch(r"[1-9][0-9]*", attempt):
        print("Invalid run identity for pre-upload backend evidence", file=sys.stderr)
        return 1
    work_dir = temp_root / f"stox-phpunit-evidence-{run_id}-{attempt}"
    try:
        # The runner's earlier receipt is not yet bound to this backend status.
        # Remove it before binder work so failure or cancellation cannot expose it.
        (work_dir / "artifact-evidence.json").unlink(missing_ok=True)
        if backend_status not in {"success", "failure", "cancelled"}:
            print("Missing or invalid pre-upload backend status", file=sys.stderr)
            return 1
        # Setup can fail before the partitioned runner creates its attempt
        # directory. Preserve a small, sanitized receipt for that attempt too.
        if not work_dir.exists():
            work_dir = _create_attempt_evidence_dir(temp_root, run_id, attempt)
        summary_path = work_dir / "phpunit-run-summary.json"
        if not summary_path.is_file():
            _write_json_atomic(summary_path, {
                "status": "failed", "stage": "pre-run-setup",
                "failure_class": "infrastructure-or-setup", "exit_code": 1,
                "duration_seconds": None, "groups": [], "cases": 0,
                "partitions": 0, "completed_partitions": 0,
                "case_results": {name: 0 for name in
                                  ("passed", "skipped", "failed", "missing", "invalid", "unexpected")},
                "attempt_identity": {"run_id": run_id, "run_attempt": attempt, "commit_sha": sha},
            })
        status = _write_artifact_evidence(work_dir, Path(__file__).resolve().parents[1] / "app",
                                          run_id, attempt, sha, pre_upload_backend_status=backend_status)
        return status
    except (_ExecutionCancelled, KeyboardInterrupt):
        # Defer another signal while publishing a truthful failed receipt. If
        # publication itself fails, the old unbound artifact is already gone.
        with _defer_finalization_signals():
            try:
                summary_path = work_dir / "phpunit-run-summary.json"
                summary = _read_summary(work_dir)
                if summary is None:
                    summary = {
                        "status": "failed", "stage": "runner", "failure_class": "cancelled",
                        "exit_code": 130, "duration_seconds": None, "groups": [], "cases": 0,
                        "partitions": 0, "completed_partitions": 0, "cancellation_observed": True,
                        "case_results": {name: 0 for name in
                                         ("passed", "skipped", "failed", "missing", "invalid", "unexpected")},
                    }
                _mark_attempt_cancelled(summary)
                _write_json_atomic(summary_path, summary)
                _write_artifact_evidence(work_dir, Path(__file__).resolve().parents[1] / "app",
                                         run_id, attempt, sha,
                                         pre_upload_backend_status=backend_status
                                         if backend_status in {"success", "failure", "cancelled"} else None)
            except Exception:
                _discard_artifact_receipt(work_dir)
        return 130
    except Exception as error:
        # A wrapper or post-publication operation may fail after the atomic
        # replace has installed a receipt. Treat every exceptional binder exit
        # as an invalid publication boundary and remove that receipt before the
        # workflow's unconditional upload step can observe it.
        _discard_artifact_receipt(work_dir)
        print(f"Unable to bind pre-upload backend status ({type(error).__name__})", file=sys.stderr)
        return 1


def _create_attempt_evidence_dir(temp_root: Path, run_id: str, attempt: str) -> Path:
    if not re.fullmatch(r"[1-9][0-9]*", run_id) or not re.fullmatch(r"[1-9][0-9]*", attempt):
        raise ValueError("Hosted PHPUnit evidence requires numeric run id and attempt")
    work_dir = temp_root / f"stox-phpunit-evidence-{run_id}-{attempt}"
    try:
        # The attempt directory contains the HMAC key and raw inventory. Keep
        # it private from creation, including the binder's pre-run setup path.
        work_dir.mkdir(mode=0o700)
    except FileExistsError as error:
        raise ValueError(f"Refusing stale or duplicate PHPUnit evidence directory: {work_dir}") from error
    return work_dir


def _reject_nonfinite_json(token: str):
    raise ValueError(f"non-finite JSON number is forbidden: {token}")


def _safe_case_method(case_id: str) -> str | None:
    """Expose only a source method identifier; omit provider labels and data values."""
    if not isinstance(case_id, str) or "::" not in case_id:
        return None
    class_name, suffix = case_id.split("::", 1)
    if not re.fullmatch(r"(?:[A-Za-z_][A-Za-z0-9_]*\\)*[A-Za-z_][A-Za-z0-9_]*", class_name):
        return None
    # PHPUnit's provider labels vary by version and may not use a fixed phrase.
    # Keep only the leading PHP identifier; the remainder is never projected.
    match = re.fullmatch(r"([A-Za-z_][A-Za-z0-9_]*)(?:(?:\s+.*)|(?:#[0-9]+))?", suffix)
    return match.group(1) if match else None


def _case_identity_key(work_dir: Path) -> bytes:
    """Load or create an attempt-local HMAC key that is never included in uploads."""
    key_path = work_dir / "case-identity.key"
    try:
        descriptor = os.open(key_path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    except FileExistsError:
        key = key_path.read_bytes()
    else:
        key = os.urandom(32)
        with os.fdopen(descriptor, "wb") as target:
            target.write(key)
    if len(key) != 32:
        raise ValueError("attempt-local case identity key is invalid")
    return key


def _case_identity_digest(key: bytes, case_id: str) -> str:
    return hmac.new(key, case_id.encode(), "sha256").hexdigest()


def _run_inventory(app_dir: Path, work_dir: Path) -> int:
    inventory_path = work_dir / "phpunit-inventory.xml"
    command = [
        "php",
        "-d",
        f"memory_limit={MEMORY_LIMIT}",
        PHPUNIT,
        "-c",
        "phpunit.xml",
        "--list-tests-xml",
        str(inventory_path),
    ]
    started = time.monotonic()
    try:
        inventory_result = _bounded_subprocess(command, app_dir)
    except subprocess.TimeoutExpired as error:
        stdout = error.stdout.decode(errors="replace") if isinstance(error.stdout, bytes) else (error.stdout or "")
        stderr = error.stderr.decode(errors="replace") if isinstance(error.stderr, bytes) else (error.stderr or "")
        return _write_inventory_failure(work_dir, 124, "timeout", stdout, stderr, time.monotonic() - started)
    except (_ExecutionCancelled, KeyboardInterrupt) as error:
        return _write_inventory_failure(work_dir, 130, "cancelled", "", "runner interrupted",
                                        time.monotonic() - started)
    except Exception as error:
        return _write_inventory_failure(work_dir, 1, "infrastructure-or-runner-exception", "",
                                        f"{type(error).__name__}: {error}", time.monotonic() - started)
    if inventory_result.returncode != 0:
        print(f"PHPUnit inventory command failed with status {inventory_result.returncode}", file=sys.stderr)
        _write_inventory_failure(work_dir, inventory_result.returncode, "infrastructure-or-setup",
                                 inventory_result.stdout or "", inventory_result.stderr or "",
                                 time.monotonic() - started)
        return inventory_result.returncode
    try:
        files = load_inventory(inventory_path, app_dir)
        source_evidence = validate_source_inventory(files, app_dir)
        (work_dir / "phpunit-functional-inventory.json").write_text(json.dumps(source_evidence, indent=2) + "\n")
    except (ET.ParseError, OSError, ValueError) as error:
        print(f"Unable to validate PHPUnit inventory ({type(error).__name__})", file=sys.stderr)
        _write_inventory_failure(work_dir, 1, "missing-or-invalid-inventory", "", str(error),
                                 time.monotonic() - started)
        return 1
    return run_partitioned(files, app_dir, work_dir)


def _write_artifact_evidence(work_dir: Path, app_dir: Path, run_id: str, attempt: str, sha: str,
                             pre_upload_backend_status: str | None = None) -> int:
    """Create reconciled, attempt-bound evidence without uploading raw case IDs."""
    case_identity_key = _case_identity_key(work_dir)
    summary_path = work_dir / "phpunit-run-summary.json"
    inventory_path = work_dir / "phpunit-functional-inventory.json"
    validation_errors = []
    if not re.fullmatch(r"[1-9][0-9]*", run_id) or not re.fullmatch(r"[1-9][0-9]*", attempt):
        validation_errors.append("invalid-run-attempt")
    if not re.fullmatch(r"[0-9a-fA-F]{40}", sha):
        validation_errors.append("invalid-commit-sha")
    if not summary_path.is_file():
        summary = {"status": "failed", "stage": "runner", "failure_class": "artifact-evidence-reconciliation",
                   "exit_code": 1, "groups": [], "cases": 0, "partitions": 0,
                   "completed_partitions": 0,
                   "case_results": {name: 0 for name in
                                    ("passed", "skipped", "failed", "missing", "invalid", "unexpected")}}
        validation_errors.append("missing-summary")
    else:
        try:
            summary = json.loads(summary_path.read_text(), parse_constant=_reject_nonfinite_json)
            if not isinstance(summary, dict):
                raise ValueError("summary is not an object")
        except (OSError, ValueError, json.JSONDecodeError):
            summary = {"status": "failed", "stage": "runner", "failure_class": "artifact-evidence-reconciliation",
                       "exit_code": 1, "groups": [], "cases": 0, "partitions": 0,
                       "completed_partitions": 0,
                       "case_results": {name: 0 for name in
                                        ("passed", "skipped", "failed", "missing", "invalid", "unexpected")}}
            validation_errors.append("invalid-summary")
    if (pre_upload_backend_status is not None
            and pre_upload_backend_status not in {"success", "failure", "cancelled"}):
        validation_errors.append("invalid-pre-upload-backend-status")
    identity = {"run_id": run_id, "run_attempt": attempt, "commit_sha": sha}
    if summary.get("attempt_identity") != identity:
        validation_errors.append("summary-attempt-identity-mismatch")
    if not isinstance(summary.get("status"), str) or summary.get("status") not in {"passed", "failed"}:
        validation_errors.append("invalid-summary-status")
    safe_failure_classes = {"timeout", "cancelled", "signal", "assertion", "fixture-error", "test-error",
                            "infrastructure-or-setup", "infrastructure-or-runner-exception",
                            "runner-exception", "missing-or-invalid-results", "missing-or-invalid-inventory",
                            "artifact-evidence-reconciliation",
                            "unknown", None}
    safe_stages = {"inventory", "runner", "pre-run-setup", None}
    failure_class_value = summary.get("failure_class")
    stage_value = summary.get("stage")
    if ((failure_class_value is not None and (not isinstance(failure_class_value, str)
                                              or failure_class_value not in safe_failure_classes))
            or (stage_value is not None and (not isinstance(stage_value, str) or stage_value not in safe_stages))):
        validation_errors.append("invalid-summary-classification")
    for key in ("exit_code", "cases", "completed_partitions"):
        value = summary.get(key)
        if value is not None and type(value) is not int:
            validation_errors.append("invalid-summary-scalar")
    duration = summary.get("duration_seconds")
    if duration is not None and (type(duration) not in {int, float}
                                 or not math.isfinite(duration) or duration < 0):
        validation_errors.append("invalid-summary-duration")
    safe_inventory = {"source_files": None, "discovered_files": None, "case_count": None, "groups": {},
                      "domain_totals": {},
                      "semantic_accuracy": "unverified; requires hosted expanded PHPUnit inventory review",
                      "files": []}
    inventory = None
    expected_cases = {}
    expected_files = {}
    expected_partitions = {}
    expected_partition_details = {}
    inventory_stage_failure = (stage_value in {"inventory", "runner", "pre-run-setup"}
                               and summary.get("status") == "failed"
                               and failure_class_value in {
                                   "timeout", "cancelled", "signal", "infrastructure-or-setup",
                                   "infrastructure-or-runner-exception", "missing-or-invalid-inventory"})
    if not inventory_path.is_file():
        if not inventory_stage_failure:
            validation_errors.append("missing-inventory-evidence")
    else:
        try:
            inventory = json.loads(inventory_path.read_text(), parse_constant=_reject_nonfinite_json)
            if not isinstance(inventory, dict) or not isinstance(inventory.get("files"), list):
                raise ValueError("inventory is not a valid object")
            if not isinstance(inventory.get("groups"), dict):
                raise ValueError("inventory groups are not an object")
            safe_inventory.update({key: inventory.get(key) if type(inventory.get(key)) is int else None
                                   for key in ("source_files", "discovered_files", "case_count")})
            tests_root = (app_dir / "tests").resolve()
            actual_source_files = set(source_inventory(app_dir))
            computed_groups = {group: [] for group in FUNCTIONAL_GROUPS}
            for item in inventory.get("files", []):
                if not isinstance(item, dict) or not isinstance(item.get("path"), str):
                    raise ValueError("invalid inventory file")
                path = Path(item["path"]).resolve()
                relative = path.relative_to(tests_root)
                suite = item.get("suite")
                group = item.get("functional_group")
                ids = item.get("case_ids")
                mapping = item.get("mapping_evidence")
                if (suite not in ALLOWED_SUITES or len(relative.parts) < 2 or relative.parts[0] != suite
                        or not path.is_file() or not path.name.endswith(("Test.php", "Tests.php"))
                        or not isinstance(group, str) or group not in FUNCTIONAL_GROUPS
                        or not isinstance(ids, list) or not ids
                        or any(not isinstance(value, str) or not value for value in ids)
                        or type(item.get("case_count")) is not int or item["case_count"] != len(ids)):
                    raise ValueError("invalid inventory attribution")
                matched_groups, mapping_tokens = functional_mapping_evidence(TestFile(path, suite, ()), app_dir)
                expected_mapping = {"rule": "whole-path-name-tokens-v1", "tokens": mapping_tokens,
                                    "matched_groups": matched_groups}
                if mapping != expected_mapping:
                    validation_errors.append("inventory-mapping-evidence-mismatch")
                if functional_group(TestFile(path, suite, tuple(ids)), app_dir) != group:
                    validation_errors.append("inventory-domain-attribution-mismatch")
                if path in expected_files:
                    validation_errors.append("duplicate-inventory-file")
                expected_files[path] = {"suite": suite, "group": group, "ids": ids,
                                        "relative": relative.as_posix()}
                computed_groups[group].append(str(path))
                for case_id in ids:
                    if case_id in expected_cases:
                        validation_errors.append("duplicate-inventory-case-identity")
                    expected_cases[case_id] = {"path": path, "suite": suite, "group": group}
                safe_inventory["files"].append({
                    "path": relative.as_posix(), "suite": suite, "functional_group": group,
                    "case_count": len(ids),
                    "case_identities": [{"hmac_sha256": _case_identity_digest(case_identity_key, value),
                                         "method": _safe_case_method(value)} for value in ids],
                    "mapping_evidence": expected_mapping,
                })
            computed_groups = {name: paths for name, paths in computed_groups.items() if paths}
            safe_inventory["groups"] = {name: [Path(path).relative_to(tests_root).as_posix() for path in paths]
                                         for name, paths in computed_groups.items()}
            safe_inventory["domain_totals"] = {
                name: {"file_count": len(paths), "case_count": sum(
                    len(expected_files[Path(path)]["ids"]) for path in paths)}
                for name, paths in computed_groups.items()
            }
            recorded_groups = inventory["groups"]
            normalized_groups = {name: [Path(value).resolve() for value in paths]
                                 for name, paths in recorded_groups.items()
                                 if isinstance(name, str) and isinstance(paths, list)
                                 and all(isinstance(value, str) for value in paths)}
            if normalized_groups != {name: [Path(path) for path in paths]
                                     for name, paths in computed_groups.items()}:
                validation_errors.append("inventory-domain-attribution-mismatch")
            if set(recorded_groups) - set(FUNCTIONAL_GROUPS):
                validation_errors.append("invalid-inventory-domain")
            if type(inventory.get("source_files")) is not int or type(inventory.get("discovered_files")) is not int:
                validation_errors.append("invalid-inventory-file-totals")
            elif (inventory["source_files"] != inventory["discovered_files"]
                  or inventory["discovered_files"] != len(expected_files)):
                validation_errors.append("inventory-file-count-mismatch")
            if set(expected_files) != actual_source_files:
                validation_errors.append("source-inventory-path-mismatch")
            if type(inventory.get("case_count")) is not int or inventory["case_count"] != len(expected_cases):
                validation_errors.append("inventory-case-count-mismatch")
            if not expected_cases:
                validation_errors.append("empty-case-inventory")
            ordered_files = [TestFile(path, value["suite"], tuple(value["ids"]))
                             for path, value in expected_files.items()]
            for partition_number, batch in enumerate(partition_inventory(ordered_files), start=1):
                expected_partition_details[partition_number] = {
                    "suite": batch[0].suite,
                    "groups": sorted({functional_group(item, app_dir) for item in batch}),
                }
                for file_item in batch:
                    for case_id in file_item.case_ids:
                        expected_partitions[case_id] = partition_number
        except (OSError, ValueError, KeyError, TypeError, json.JSONDecodeError):
            inventory = None
            expected_cases = {}
            expected_files = {}
            validation_errors.append("invalid-inventory-evidence")
    safe_groups = []
    raw_groups = summary.get("groups")
    if not isinstance(raw_groups, list):
        raw_groups = []
        validation_errors.append("invalid-partition-evidence")
    observed_cases = {}
    recomputed_results = {name: 0 for name in ("passed", "skipped", "failed", "missing", "invalid", "unexpected")}
    for expected_partition, partition in enumerate(raw_groups, start=1):
        if not isinstance(partition, dict) or not isinstance(partition.get("cases"), list):
            validation_errors.append("invalid-partition-evidence")
            continue
        partition_duration = partition.get("duration_seconds")
        if partition_duration is not None and (type(partition_duration) not in {int, float}
                                                or not math.isfinite(partition_duration)
                                                or partition_duration < 0):
            validation_errors.append("invalid-partition-duration")
        safe_partition = {
            "partition": partition.get("partition") if type(partition.get("partition")) is int else None,
            "suite": partition.get("suite") if isinstance(partition.get("suite"), str)
                and partition.get("suite") in ALLOWED_SUITES else None,
            "exit_code": partition.get("exit_code") if type(partition.get("exit_code")) is int else None,
            "status": partition.get("status") if isinstance(partition.get("status"), str)
                and partition.get("status") in {"passed", "failed"} else "failed",
            "failure_class": partition.get("failure_class") if partition.get("failure_class") is None
                or isinstance(partition.get("failure_class"), str) and partition.get("failure_class") in {
                    "timeout", "cancelled", "signal", "assertion", "fixture-error", "test-error",
                    "infrastructure-or-setup", "infrastructure-or-runner-exception", "runner-exception",
                    "missing-or-invalid-results", "not-run-after-global-cancellation", "unknown"} else None,
            "duration_seconds": partition_duration if type(partition_duration) in {int, float}
                and math.isfinite(partition_duration) and partition_duration >= 0 else None,
            "expected_cases": partition.get("expected_cases") if type(partition.get("expected_cases")) is int else None,
            "observed_cases": partition.get("observed_cases") if type(partition.get("observed_cases")) is int else None,
            "functional_group": partition.get("functional_group") if isinstance(partition.get("functional_group"), str)
                and partition.get("functional_group") in FUNCTIONAL_GROUPS else None,
            "functional_groups": [group for group in partition.get("functional_groups", [])
                if isinstance(group, str) and group in FUNCTIONAL_GROUPS]
                if isinstance(partition.get("functional_groups"), list) else [],
        }
        safe_groups.append(safe_partition)
        safe_cases = []
        expected_in_partition = 0
        observed_in_partition = set()
        for case in partition.get("cases", []):
            try:
                if not isinstance(case, dict) or not isinstance(case.get("case_id"), str) or not case["case_id"]:
                    raise ValueError
                case_hash = _case_identity_digest(case_identity_key, case["case_id"])
                is_expected = case.get("expected")
                result = case.get("result")
                events = case.get("observed_events")
                if type(is_expected) is not bool or not isinstance(result, str) or result not in recomputed_results \
                        or not isinstance(events, list) \
                        or any(not isinstance(event, str) or event not in {"Finished", "Skipped", "Failed", "Errored",
                            "Marked Incomplete", "Considered Risky", "Risky"} for event in events):
                    raise ValueError
                failure_events = {"Failed", "Errored", "Marked Incomplete", "Considered Risky", "Risky"}
                valid_failure_sequence = (len(events) in {1, 2} and events[0] in failure_events
                                          and (len(events) == 1 or events[1] == "Finished"))
                # PHPUnit may emit both Test Skipped and Test Finished for a
                # runtime skip. The runner accepts this lifecycle for the two
                # explicitly allowlisted optional skips; reconciliation must
                # apply the same narrow rule instead of rejecting its own
                # successful aggregate.
                valid_optional_skip_sequence = (
                    case.get("case_id") in EXPECTED_OPTIONAL_SKIP_CASES
                    and events == ["Skipped", "Finished"]
                )
                if len(set(events)) != len(events) or (
                        "Finished" in events and events != ["Finished"] and not valid_failure_sequence
                        and not valid_optional_skip_sequence):
                    validation_errors.append("invalid-terminal-event-sequence")
                case_duration = case.get("duration_seconds")
                if case_duration is not None and (type(case_duration) not in {int, float}
                                                   or not math.isfinite(case_duration)
                                                   or case_duration < 0):
                    validation_errors.append("invalid-case-duration")
                case_group = case.get("functional_group")
                if not isinstance(case_group, str) or case_group not in FUNCTIONAL_GROUPS:
                    validation_errors.append("invalid-case-domain-attribution")
                if is_expected:
                    if case["case_id"] in observed_cases:
                        validation_errors.append("duplicate-summary-case-identity")
                    expected_in_partition += 1
                    observed_cases[case["case_id"]] = expected_partition
                    attribution = expected_cases.get(case["case_id"])
                    if attribution is None:
                        validation_errors.append("unexpected-summary-case-identity")
                        source_path = None
                    else:
                        source_path = (Path(case["file"]).resolve().relative_to((app_dir / "tests").resolve())
                                       if isinstance(case.get("file"), str) else None)
                        if (source_path != attribution["path"].relative_to((app_dir / "tests").resolve())
                                or partition.get("suite") != attribution["suite"]
                                or case.get("functional_group") != attribution["group"]
                                or expected_partitions.get(case["case_id"]) != expected_partition):
                            validation_errors.append("summary-case-attribution-mismatch")
                    allowed_skip = case["case_id"] in EXPECTED_OPTIONAL_SKIP_CASES
                    if events == ["Finished"]:
                        derived_result = "passed"
                    elif allowed_skip and events in (["Skipped"], ["Skipped", "Finished"]):
                        derived_result = "skipped"
                    elif not events:
                        derived_result = "missing"
                    elif any(event in events for event in ("Failed", "Errored", "Marked Incomplete",
                                                            "Considered Risky", "Risky")):
                        derived_result = "failed"
                    else:
                        derived_result = "invalid"
                    if result != derived_result:
                        validation_errors.append("case-result-event-mismatch")
                else:
                    source_path = None
                    if (result != "unexpected" or case.get("file") is not None
                            or case_group != "shared-core-integration" or not events):
                        validation_errors.append("invalid-unexpected-case-evidence")
                # Count case IDs actually represented by raw terminal event records.
                # Inventory rows with no events are missing; unexpected IDs count too.
                if events:
                    observed_in_partition.add(case["case_id"])
                recomputed_results[result] += 1
                safe_cases.append({"case_identity_hmac_sha256": case_hash,
                    # Only inventory-joined identities have a trusted method name.
                    # Unexpected/malformed identities can encode provider data in
                    # their apparent method suffix and are therefore omitted.
                    "method": _safe_case_method(case["case_id"]) if is_expected and attribution is not None else None,
                    "file": source_path.as_posix() if source_path is not None else None,
                    "suite": safe_partition["suite"], "partition": expected_partition,
                    "functional_group": case_group if isinstance(case_group, str)
                        and case_group in FUNCTIONAL_GROUPS else None, "expected": is_expected,
                    "observed_events": events, "result": result,
                    "duration_seconds": case_duration if type(case_duration) in {int, float}
                        and math.isfinite(case_duration) and case_duration >= 0 else None})
            except (KeyError, TypeError, ValueError, OSError):
                validation_errors.append("invalid-partition-case-evidence")
        safe_partition["cases"] = safe_cases
        if (type(partition.get("partition")) is not int or partition["partition"] != expected_partition
                or not isinstance(partition.get("suite"), str) or partition.get("suite") not in ALLOWED_SUITES
                or type(partition.get("expected_cases")) is not int
                or partition["expected_cases"] != expected_in_partition
                or type(partition.get("observed_cases")) is not int
                or partition["observed_cases"] != len(observed_in_partition)):
            validation_errors.append("partition-attribution-or-count-mismatch")
        if partition.get("functional_group") not in FUNCTIONAL_GROUPS \
                or not isinstance(partition.get("functional_groups"), list) \
                or any(group not in FUNCTIONAL_GROUPS for group in partition.get("functional_groups", [])):
            validation_errors.append("invalid-partition-domain-attribution")
        expected_detail = expected_partition_details.get(expected_partition)
        if expected_detail is not None and (
                partition.get("suite") != expected_detail["suite"]
                or partition.get("functional_groups") != expected_detail["groups"]
                or partition.get("functional_group") != (expected_detail["groups"][0]
                    if len(expected_detail["groups"]) == 1 else "shared-core-integration")):
            validation_errors.append("partition-domain-summary-mismatch")
        if (type(partition.get("exit_code")) is not int or not isinstance(partition.get("status"), str)
                or partition.get("status") not in {"passed", "failed"}
                or (partition.get("status") == "passed") != (partition.get("exit_code") == 0)):
            validation_errors.append("invalid-partition-status")
        if partition.get("status") == "passed":
            for case in safe_cases:
                if case["expected"] is True:
                    if case["result"] == "passed" and case["observed_events"] != ["Finished"]:
                        validation_errors.append("passed-case-event-sequence-invalid")
                    elif case["result"] not in {"passed", "skipped"}:
                        validation_errors.append("passed-partition-has-unsuccessful-case")
        elif partition.get("failure_class") is not None and (
                not isinstance(partition.get("failure_class"), str) or partition.get("failure_class") not in {
                    "timeout", "cancelled", "signal", "assertion", "fixture-error", "test-error",
                    "infrastructure-or-setup", "infrastructure-or-runner-exception", "runner-exception",
                    "missing-or-invalid-results", "not-run-after-global-cancellation", "unknown"}):
            validation_errors.append("invalid-partition-failure-class")
        for case in safe_cases:
            if case["expected"] is True and case["result"] == "skipped" and (
                    case["case_identity_hmac_sha256"] not in {
                        _case_identity_digest(case_identity_key, value)
                        for value in EXPECTED_OPTIONAL_SKIP_CASES}
                    or case["observed_events"] not in (["Skipped"], ["Skipped", "Finished"])):
                validation_errors.append("optional-skip-evidence-invalid")
    if inventory is not None and set(observed_cases) != set(expected_cases):
        validation_errors.append("summary-inventory-case-hash-mismatch")
    if len(raw_groups) != summary.get("partitions") or type(summary.get("partitions")) is not int:
        validation_errors.append("partition-count-mismatch")
    if type(summary.get("completed_partitions")) is not int or summary.get("completed_partitions") != sum(
            group.get("failure_class") != "not-run-after-global-cancellation" for group in raw_groups
            if isinstance(group, dict)):
        validation_errors.append("completed-partition-count-mismatch")
    case_results = summary.get("case_results")
    result_names = tuple(recomputed_results)
    if (not isinstance(case_results, dict) or any(type(case_results.get(name)) is not int
                                                   or case_results[name] < 0 for name in result_names)
            or any(case_results.get(name) != recomputed_results[name] for name in result_names)):
        validation_errors.append("case-result-totals-do-not-reconcile")
    expected_total = len(expected_cases)
    if type(summary.get("cases")) is not int or summary.get("cases") != expected_total \
            or sum(recomputed_results.values()) != sum(len(group.get("cases", [])) for group in safe_groups):
        validation_errors.append("summary-case-total-mismatch")
    if summary.get("status") == "passed" and (not raw_groups or any(
            not isinstance(group, dict) or group.get("status") != "passed" or group.get("exit_code") != 0
            for group in raw_groups) or any(recomputed_results[name] for name in ("failed", "missing", "invalid", "unexpected"))):
        validation_errors.append("passed-summary-has-unsuccessful-partition")
    original_status = summary.get("status")
    original_failure_class = summary.get("failure_class")
    # A successful backend observation is only possible when the runner produced
    # a successful, reconciled attempt. A failed or absent runner receipt can be
    # retained for diagnosis, but it must not be bound as a successful backend
    # outcome. In particular, setup failures and empty attempt directories are
    # not equivalent to a successful PHPUnit run.
    if pre_upload_backend_status == "success" and original_status != "passed":
        validation_errors.append("backend-success-without-passed-runner")
    reconciled_failure_class = original_failure_class
    cancellation_observed = summary.get("cancellation_observed", original_failure_class == "cancelled")
    if type(cancellation_observed) is not bool:
        validation_errors.append("invalid-attempt-cancellation-state")
        cancellation_observed = False
    if cancellation_observed and (original_status != "failed" or summary.get("exit_code") != 130
                                  or original_failure_class != "cancelled"):
        validation_errors.append("attempt-cancellation-state-mismatch")
    exit_code = summary.get("exit_code")
    if ((original_status == "passed" and exit_code != 0)
            or (original_status == "failed" and (type(exit_code) is not int or exit_code == 0))):
        validation_errors.append("summary-status-exit-code-mismatch")
    if validation_errors:
        summary["status"] = "failed"
        # Keep a real execution failure visible; only replace a would-be green result
        # whose evidence cannot be trusted.
        if (original_status != "failed" or not isinstance(original_failure_class, str)
                or original_failure_class not in safe_failure_classes):
            reconciled_failure_class = "artifact-evidence-reconciliation"
            summary["failure_class"] = reconciled_failure_class
        if cancellation_observed:
            summary["exit_code"] = 130
            summary["failure_class"] = reconciled_failure_class = "cancelled"
        elif type(exit_code) is not int or exit_code == 0:
            summary["exit_code"] = 1
        summary["attempt_identity"] = identity
        summary["evidence_validation"] = {"valid": False, "errors": validation_errors}
    evidence = {
        "schema_version": 2, "run_id": run_id, "run_attempt": attempt, "commit_sha": sha,
        "runner_status": summary.get("status") if summary.get("status") in {"passed", "failed"} else "unknown",
        "pre_upload_backend_status": pre_upload_backend_status,
        "runner_backend_status_relation": (
            "matches" if (summary.get("status") == "passed" and pre_upload_backend_status == "success"
                          or summary.get("status") == "failed" and pre_upload_backend_status in {"failure", "cancelled"})
            else "differs" if pre_upload_backend_status is not None else "unavailable"),
        "acceptance_status": "not-established",
        # The provider conclusion is produced after this file is uploaded. It is
        # intentionally absent; this receipt never claims final acceptance.
        "provider_job_conclusion": None,
        "provider_job_conclusion_observation": "unavailable-before-artifact-upload",
        "status": summary.get("status") if isinstance(summary.get("status"), str)
            and summary.get("status") in {"passed", "failed"} else "failed",
        "stage": stage_value if stage_value is None or isinstance(stage_value, str)
            and stage_value in safe_stages else None,
        "failure_class": reconciled_failure_class if reconciled_failure_class is None
            or isinstance(reconciled_failure_class, str) and reconciled_failure_class in safe_failure_classes else None,
        "exit_code": summary.get("exit_code") if type(summary.get("exit_code")) is int else None,
        "cancellation_observed": cancellation_observed,
        "duration_seconds": duration if type(duration) in {int, float}
            and math.isfinite(duration) and duration >= 0 else None,
        "cases": summary.get("cases") if type(summary.get("cases")) is int else None,
        "completed_partitions": summary.get("completed_partitions")
            if type(summary.get("completed_partitions")) is int else None,
        "partitions": safe_groups,
        "inventory": safe_inventory,
        "evidence_validation": {"valid": not validation_errors, "errors": validation_errors},
        "disclosure": "raw event logs, stdout/stderr and provider-expanded case IDs are excluded",
    }
    # Make the summary fail closed before the artifact can become visible. The
    # artifact itself is replaced atomically so cancellation or disk failure can
    # never expose a truncated success-shaped receipt.
    if validation_errors:
        _write_json_atomic(summary_path, summary)
    _write_json_atomic(work_dir / "artifact-evidence.json", evidence)
    if validation_errors:
        return 1
    return 0


def _write_inventory_failure(work_dir: Path, exit_code: int, failure_class: str, stdout: str, stderr: str,
                             elapsed: float, stage: str = "inventory") -> int:
    diagnostic = work_dir / "phpunit-inventory.diagnostics.txt"
    diagnostic.write_text(f"failure_class={failure_class}\nexit_code={exit_code}\n"
                          f"duration_seconds={elapsed:.6f}\nstdout_bytes={len(stdout.encode(errors='replace'))}\n"
                          f"stderr_bytes={len(stderr.encode(errors='replace'))}\n"
                          "captured_output=omitted\n")
    (work_dir / "phpunit-run-summary.json").write_text(json.dumps({
        "status": "failed", "stage": stage, "failure_class": failure_class,
        "exit_code": exit_code, "duration_seconds": round(elapsed, 6), "groups": [],
        "cases": 0, "partitions": 0, "completed_partitions": 0,
        "case_results": {name: 0 for name in ("passed", "skipped", "failed", "missing", "invalid", "unexpected")},
        "diagnostics": diagnostic.name,
    }, indent=2) + "\n")
    return exit_code

if __name__ == "__main__":
    raise SystemExit(main())
