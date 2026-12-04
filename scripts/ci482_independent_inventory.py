#!/usr/bin/env python3
"""Collect and reconcile a second same-attempt PHPUnit discovery inventory.

The collector runs PHPUnit discovery itself, parses its own XML output, and
compares attempt-keyed identities with the runner receipt. Raw test IDs, XML,
and the HMAC key stay in the private runner temporary directory.
"""
from __future__ import annotations

import argparse
import hashlib
import hmac
import json
import os
from pathlib import Path, PurePosixPath
import re
import signal
import subprocess
import sys
import tempfile
import xml.etree.ElementTree as ET

SHA40 = re.compile(r"[0-9a-f]{40}\Z")
HEX64 = re.compile(r"[0-9a-f]{64}\Z")
POSITIVE = re.compile(r"[1-9][0-9]*\Z")
SAFE_PATH = re.compile(r"(?:Unit|Feature)/[A-Za-z0-9_./-]+\Z")
SCHEMA = 1
COLLECTOR = "stox-independent-phpunit-discovery-v1"
DISCOVERY_ENVIRONMENT = "isolated-sqlite-memory"
XML_NS = "https://xml.phpunit.de/testSuite"
DISCOVERY_TIMEOUT_SECONDS = 900


def _json_bytes(value: object) -> bytes:
    return (json.dumps(value, sort_keys=True, separators=(",", ":"), ensure_ascii=True) + "\n").encode()


def _reject_constant(value: str):
    raise ValueError(f"invalid JSON constant: {value}")


def _unique_object(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise ValueError("duplicate JSON field")
        result[key] = value
    return result


def _valid_source(path: str) -> bool:
    pure = PurePosixPath(path)
    return (bool(SAFE_PATH.fullmatch(path)) and not pure.is_absolute()
            and ".." not in pure.parts and len(pure.parts) >= 2
            and pure.parts[0] in {"Unit", "Feature"}
            and pure.name.endswith(("Test.php", "Tests.php")))


def _load_discovery(xml_path: Path, app_dir: Path) -> list[tuple[str, list[str]]]:
    root = ET.parse(xml_path).getroot()
    tests_root = (app_dir / "tests").resolve()
    found: dict[str, list[str]] = {}
    seen: set[str] = set()
    for test_class in root.iter(f"{{{XML_NS}}}testClass"):
        classname, filename = test_class.get("name"), test_class.get("file")
        if not classname or not filename:
            raise ValueError("discovery test class lacks class or file")
        absolute = Path(filename)
        if not absolute.is_absolute():
            absolute = app_dir / absolute
        absolute = absolute.resolve()
        relative = absolute.relative_to(tests_root).as_posix()
        if not _valid_source(relative) or not absolute.is_file():
            raise ValueError("discovery contains unsupported source attribution")
        methods = list(test_class.findall(f"{{{XML_NS}}}testMethod"))
        if not methods:
            raise ValueError("discovery test class contains no test methods")
        for method in methods:
            case_id = method.get("id")
            if not case_id or "::" not in case_id or case_id in seen:
                raise ValueError("discovery contains missing or duplicate case identity")
            seen.add(case_id)
            found.setdefault(relative, []).append(case_id)
    if not found or not seen:
        raise ValueError("discovery inventory is empty")
    return [(path, ids) for path, ids in sorted(found.items())]


def _write_testing_environment(work_dir: Path) -> dict[str, str]:
    """Build a private sterile PHPUnit discovery environment, independent of CI step env."""
    work_dir.mkdir(parents=True, exist_ok=True)
    env_dir = Path(tempfile.mkdtemp(prefix="stox-ci482-testing-", dir=work_dir))
    env_file = env_dir / "testing.env"
    db_config = env_dir / "DBConfig.php"
    env_file.write_text("\n".join((
        "APP_ENV=testing",
        "APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=",
        "APP_DEBUG=false",
        "DB_CONNECTION=sqlite",
        "DB_DATABASE=:memory:",
        "DB_URL=",
        "DB_CONFIG_PATH=" + str(db_config),
        "CACHE_STORE=array",
        "QUEUE_CONNECTION=sync",
        "MAIL_MAILER=array",
        "SESSION_DRIVER=array",
        "BROADCAST_CONNECTION=null",
        "PULSE_ENABLED=false",
        "TELESCOPE_ENABLED=false",
        "NIGHTWATCH_ENABLED=false",
        "KITE_API_KEY=",
        "KITE_API_SECRET=",
        "STOX_AI_RUNTIME_SHARED_SECRET=",
        "FUNDAMENTALS_AI_GEMINI_API_KEY=",
        "FUNDAMENTALS_AI_CODEX_API_KEY=",
        "STOX_GITHUB_TOKEN=",
        "POSTMARK_API_KEY=",
        "RESEND_API_KEY=",
        "AWS_ACCESS_KEY_ID=",
        "AWS_SECRET_ACCESS_KEY=",
        "TURNSTILE_SECRET_KEY=",
        "",
    )))
    # The app searches ancestor directories for DBConfig.php. Point it at a
    # private inert file first so discovery cannot load a host-level config.
    db_config.write_text("<?php\n// Private inert config used only during PHPUnit discovery.\n")
    os.chmod(env_dir, 0o700)
    os.chmod(env_file, 0o600)
    os.chmod(db_config, 0o600)
    child_env = {
        "PATH": os.defpath,
        "HOME": str(env_dir),
        "TMPDIR": str(env_dir),
        "TMP": str(env_dir),
        "TEMP": str(env_dir),
        "LIDO_ENV_PATH": str(env_file),
    }
    if os.environ.get("PATH"):
        child_env["PATH"] = os.environ["PATH"]
    if os.name == "nt" and os.environ.get("SystemRoot"):
        child_env["SystemRoot"] = os.environ["SystemRoot"]
    return child_env


def _terminate_process_group(process: subprocess.Popen) -> None:
    if process.poll() is not None:
        return
    try:
        if os.name == "nt":
            process.terminate()
        else:
            os.killpg(process.pid, signal.SIGTERM)
        process.communicate(timeout=2)
    except (OSError, subprocess.TimeoutExpired):
        try:
            if os.name == "nt":
                process.kill()
            else:
                os.killpg(process.pid, signal.SIGKILL)
        except OSError:
            pass
        process.communicate()


def _run_discovery(command: list[str], app_dir: Path, env: dict[str, str], xml_path: Path) -> None:
    process = subprocess.Popen(command, cwd=app_dir, env=env, stdout=subprocess.PIPE,
                               stderr=subprocess.PIPE, start_new_session=(os.name != "nt"))
    try:
        stdout, stderr = process.communicate(timeout=DISCOVERY_TIMEOUT_SECONDS)
    except subprocess.TimeoutExpired:
        _terminate_process_group(process)
        raise subprocess.TimeoutExpired(command, DISCOVERY_TIMEOUT_SECONDS) from None
    except BaseException:
        _terminate_process_group(process)
        raise
    # Keep output private and unused. In particular, neither PHPUnit errors nor
    # discovered identities are forwarded to logs or public diagnostics.
    del stdout, stderr
    if process.returncode != 0 or not xml_path.is_file():
        raise ValueError("independent PHPUnit discovery failed")


def collect(app_dir: Path, work_dir: Path, *, run_id: str, attempt: str,
            pull_request: str, head_sha: str, tested_merge_sha: str,
            receipt_path: Path) -> dict[str, object]:
    if (not POSITIVE.fullmatch(run_id) or not POSITIVE.fullmatch(attempt)
            or not POSITIVE.fullmatch(pull_request)):
        raise ValueError("provider run, attempt, and PR identities must be positive integers")
    if (not SHA40.fullmatch(head_sha) or not SHA40.fullmatch(tested_merge_sha)
            or head_sha == tested_merge_sha):
        raise ValueError("PR head and tested merge identities are invalid or conflated")
    if not work_dir.is_dir() or work_dir.stat().st_mode & 0o077:
        raise ValueError("attempt evidence directory is absent or not private")
    output = work_dir / "independent-expanded-inventory.json"
    # Never let a prior invocation's sidecar survive a failed retry in this
    # attempt directory and be mistaken for the current discovery result.
    output.unlink(missing_ok=True)
    key_path = work_dir / "case-identity.key"
    key = key_path.read_bytes()
    if len(key) != 32 or key_path.stat().st_mode & 0o077:
        raise ValueError("attempt HMAC key is absent or not private")
    receipt_bytes = receipt_path.read_bytes()
    receipt = json.loads(receipt_bytes, parse_constant=_reject_constant, object_pairs_hook=_unique_object)
    if not isinstance(receipt, dict):
        raise ValueError("runner receipt is not an object")
    if (receipt.get("run_id"), receipt.get("run_attempt"), receipt.get("commit_sha")) != (
            run_id, attempt, tested_merge_sha):
        raise ValueError("runner receipt provider identity does not match this attempt")
    if receipt.get("acceptance_status") != "not-established" or receipt.get("provider_job_conclusion") is not None:
        raise ValueError("runner receipt must not claim hosted acceptance")
    receipt_inventory = receipt.get("inventory")
    if not isinstance(receipt_inventory, dict) or not isinstance(receipt_inventory.get("files"), list):
        raise ValueError("runner receipt lacks an expanded case inventory")

    # Independent invocation and parser: do not read the runner's XML or JSON inventory.
    with tempfile.TemporaryDirectory(prefix="stox-ci482-discovery-", dir=work_dir) as temp:
        xml_path = Path(temp) / "independent-list-tests.xml"
        child_env = _write_testing_environment(Path(temp))
        command = ["php", "-d", "memory_limit=512M", "vendor/bin/phpunit", "-c", "phpunit.xml",
                   "--list-tests-xml", str(xml_path)]
        _run_discovery(command, app_dir, child_env, xml_path)
        discovery = _load_discovery(xml_path, app_dir)

    rows = []
    for source, raw_ids in discovery:
        hashes = [hmac.new(key, case_id.encode("utf-8"), hashlib.sha256).hexdigest() for case_id in raw_ids]
        if len(hashes) != len(set(hashes)):
            raise ValueError("independent discovery contains duplicate HMAC identity")
        rows.append({"path": source, "case_count": len(hashes), "case_hmacs": sorted(hashes)})
    receipt_digest = hashlib.sha256(receipt_bytes).hexdigest()
    sidecar = {"schema_version": SCHEMA, "collector": COLLECTOR, "run_id": run_id,
               "run_attempt": attempt, "pull_request": pull_request, "head_sha": head_sha,
               "tested_merge_sha": tested_merge_sha, "receipt_sha256": receipt_digest,
               "identity_scheme": "attempt-hmac-sha256",
               "discovery_environment": DISCOVERY_ENVIRONMENT, "sources": rows}
    errors = reconcile(receipt, sidecar, receipt_digest=receipt_digest, run_id=run_id, attempt=attempt,
                       pull_request=pull_request, head_sha=head_sha, tested_merge_sha=tested_merge_sha)
    if errors:
        raise ValueError("independent inventory reconciliation failed: " + ",".join(errors))
    descriptor = os.open(output, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    try:
        with os.fdopen(descriptor, "wb") as stream:
            stream.write(_json_bytes(sidecar))
            stream.flush()
            os.fsync(stream.fileno())
    except BaseException:
        try:
            output.unlink()
        except FileNotFoundError:
            pass
        raise
    return sidecar


def reconcile(receipt: object, sidecar: object, *, receipt_digest: str, run_id: str,
              attempt: str, pull_request: str, head_sha: str, tested_merge_sha: str) -> list[str]:
    errors: list[str] = []
    if not isinstance(receipt, dict) or not isinstance(sidecar, dict):
        return ["evidence-not-object"]
    if not HEX64.fullmatch(receipt_digest):
        errors.append("receipt-digest-invalid")
    expected_fields = {"schema_version", "collector", "run_id", "run_attempt", "pull_request", "head_sha",
                       "tested_merge_sha", "receipt_sha256", "identity_scheme", "discovery_environment", "sources"}
    if set(sidecar) != expected_fields:
        errors.append("sidecar-fields-invalid")
    if type(sidecar.get("schema_version")) is not int or sidecar.get("schema_version") != SCHEMA \
            or sidecar.get("collector") != COLLECTOR or sidecar.get("identity_scheme") != "attempt-hmac-sha256" \
            or sidecar.get("discovery_environment") != DISCOVERY_ENVIRONMENT:
        errors.append("sidecar-version-invalid")
    if (not isinstance(sidecar.get("run_id"), str) or not POSITIVE.fullmatch(sidecar["run_id"])
            or not isinstance(sidecar.get("run_attempt"), str) or not POSITIVE.fullmatch(sidecar["run_attempt"])
            or not isinstance(sidecar.get("pull_request"), str) or not POSITIVE.fullmatch(sidecar["pull_request"])):
        errors.append("sidecar-provider-identity-invalid")
    if (not isinstance(sidecar.get("head_sha"), str) or not SHA40.fullmatch(sidecar["head_sha"])
            or not isinstance(sidecar.get("tested_merge_sha"), str)
            or not SHA40.fullmatch(sidecar["tested_merge_sha"])
            or sidecar.get("head_sha") == sidecar.get("tested_merge_sha")):
        errors.append("sidecar-head-merge-identity-invalid")
    if sidecar.get("receipt_sha256") != receipt_digest:
        errors.append("receipt-digest-mismatch")
    expected_binding = (run_id, attempt, pull_request, head_sha, tested_merge_sha)
    observed_binding = (sidecar.get("run_id"), sidecar.get("run_attempt"), sidecar.get("pull_request"),
                        sidecar.get("head_sha"), sidecar.get("tested_merge_sha"))
    if observed_binding != expected_binding:
        errors.append("provider-event-binding-mismatch")
    if (receipt.get("run_id"), receipt.get("run_attempt"), receipt.get("commit_sha")) != (
            sidecar.get("run_id"), sidecar.get("run_attempt"), sidecar.get("tested_merge_sha")):
        errors.append("provider-attempt-mismatch")
    if receipt.get("acceptance_status") != "not-established" or receipt.get("provider_job_conclusion") is not None:
        errors.append("receipt-acceptance-overstatement")
    inventory = receipt.get("inventory")
    if not isinstance(inventory, dict) or not isinstance(inventory.get("files"), list) or not inventory["files"]:
        return errors + ["receipt-inventory-missing-or-empty"]
    expected: dict[str, set[str]] = {}
    for row in inventory["files"]:
        if not isinstance(row, dict) or not isinstance(row.get("path"), str) or not _valid_source(row["path"]):
            errors.append("receipt-source-invalid")
            continue
        values = row.get("case_identities")
        count = row.get("case_count")
        if type(count) is not int or count <= 0 or not isinstance(values, list):
            errors.append("receipt-source-cases-invalid")
            continue
        hashes = [value.get("hmac_sha256") if isinstance(value, dict) else None for value in values]
        if any(not isinstance(value, str) or not HEX64.fullmatch(value) for value in hashes):
            errors.append("receipt-hmac-invalid")
            continue
        if len(hashes) != count or len(set(hashes)) != count or row["path"] in expected:
            errors.append("receipt-hmac-set-invalid")
        expected[row["path"]] = set(hashes)
    sources = sidecar.get("sources")
    if not isinstance(sources, list) or not sources:
        return errors + ["sidecar-sources-missing-or-empty"]
    actual: dict[str, set[str]] = {}
    for row in sources:
        if not isinstance(row, dict) or set(row) != {"path", "case_count", "case_hmacs"}:
            errors.append("sidecar-source-invalid")
            continue
        path, count, hashes = row["path"], row["case_count"], row["case_hmacs"]
        if not isinstance(path, str) or not _valid_source(path) or type(count) is not int or count <= 0 \
                or not isinstance(hashes, list):
            errors.append("sidecar-source-invalid")
            continue
        if any(not isinstance(value, str) or not HEX64.fullmatch(value) for value in hashes):
            errors.append("sidecar-hmac-invalid")
            continue
        if len(hashes) != count or len(set(hashes)) != count or path in actual:
            errors.append("sidecar-hmac-set-invalid")
        actual[path] = set(hashes)
    if expected != actual:
        errors.append("independent-case-inventory-mismatch")
    flat = [value for group in actual.values() for value in group]
    if len(flat) != len(set(flat)):
        errors.append("sidecar-duplicate-case-hmac")
    return sorted(set(errors))


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--app-dir", type=Path, required=True)
    parser.add_argument("--work-dir", type=Path, required=True)
    parser.add_argument("--receipt", type=Path, required=True)
    parser.add_argument("--run-id", required=True)
    parser.add_argument("--attempt", required=True)
    parser.add_argument("--pull-request", required=True)
    parser.add_argument("--head", required=True)
    parser.add_argument("--tested-merge", required=True)
    args = parser.parse_args(argv)
    if hasattr(signal, "SIGTERM"):
        def cancel(signum, frame):
            raise KeyboardInterrupt
        signal.signal(signal.SIGTERM, cancel)
    try:
        sidecar = collect(args.app_dir.resolve(), args.work_dir.resolve(), run_id=args.run_id,
                          attempt=args.attempt, pull_request=args.pull_request, head_sha=args.head,
                          tested_merge_sha=args.tested_merge, receipt_path=args.receipt.resolve())
    except (OSError, ValueError, ET.ParseError, subprocess.SubprocessError, json.JSONDecodeError,
            KeyboardInterrupt) as error:
        print(f"independent PHPUnit inventory collection failed ({type(error).__name__})", file=sys.stderr)
        return 1
    print(f"Independent PHPUnit inventory reconciled: {len(sidecar['sources'])} sources; "
          f"{sum(row['case_count'] for row in sidecar['sources'])} cases")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
