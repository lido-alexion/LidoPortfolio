#!/usr/bin/env python3
"""Run one fixed PR496 MySQL test with a PHPUnit execution-phase positive control."""
from __future__ import annotations

import hashlib
import json
import os
from pathlib import Path
import re
import signal
import subprocess
import sys
import tempfile
import threading
import xml.etree.ElementTree as ET
from dataclasses import dataclass

from ci_test_diagnostics import (
    CHILD_PROCESS_CLASSES, EXCEPTION_CLASSES, MAX_CAPTURE_BYTES, category_for_exception,
    classify_failure, classify_phpunit_startup, evidence_line, exact_exception_class,
    safe_exception_class, safe_first_location, safe_location,
)


EXPECTED_SOURCE = "8bd0e92db1c1b18f65387a59472fccd574e9f1ac"
EXPECTED_REPOSITORY = "lido-alexion/LidoPortfolio"
WORKFLOW_PATH = ".github/workflows/ci482-native-mysql-diagnostic.yml"
TARGET_FILE = "tests/Feature/ScreenerVersionAllocationConcurrencyTest.php"
TARGET_CLASS = r"Tests\Feature\ScreenerVersionAllocationConcurrencyTest"
CONTROL_CLASS = r"Tests\Feature\SyntheticDiagnosticPositiveControlTest"
MAX_RUNTIME_SECONDS = 120
MAX_JUNIT_BYTES = 2 * 1024 * 1024
MAX_EVENT_BYTES = 512 * 1024
PHPUNIT_COMMAND = ["php", "-d", "memory_limit=512M", "vendor/bin/phpunit"]
CHILD_ENV_KEYS = (
    "PATH", "HOME", "TMPDIR", "TEMP", "TMP", "SYSTEMROOT", "COMSPEC", "LANG", "LC_ALL", "CI",
    "COMPOSER_HOME", "COMPOSER_CACHE_DIR", "APP_ENV", "APP_KEY", "APP_DEBUG", "DB_CONNECTION",
    "DB_HOST", "DB_PORT", "DB_DATABASE", "DB_USERNAME", "DB_PASSWORD", "DB_URL", "DB_SOCKET",
    "CACHE_STORE", "QUEUE_CONNECTION", "MAIL_MAILER", "SESSION_DRIVER", "BROADCAST_CONNECTION",
)


@dataclass(frozen=True)
class DiagnosticResult:
    category: str
    sqlstate: str | None
    stage: str
    timeout: bool
    location: str | None
    junit_identity: str
    exception_class: str | None = None
    exit_code: int | None = None
    capture_truncated: bool | None = None
    phpunit_event: str | None = None
    target_discovery: str | None = None
    runner_stage: str | None = None
    control_status: str = "not_run"
    failure_phase: str | None = None
    child_process: bool | None = None


def child_environment(env: dict[str, str]) -> dict[str, str]:
    """Allow only runtime and the validated ephemeral service settings into PHP."""
    return {key: env[key] for key in CHILD_ENV_KEYS if key in env}


def validate_hosted_identity(env: dict[str, str]) -> None:
    workflow_ref = env.get("GITHUB_WORKFLOW_REF", "")
    workflow_sha = env.get("GITHUB_WORKFLOW_SHA", "")
    event_sha = env.get("GITHUB_SHA", "")
    pr_ref = env.get("GITHUB_REF", "")
    expected_prefix = f"{EXPECTED_REPOSITORY}/{WORKFLOW_PATH}@refs/pull/"
    valid = (
        env.get("GITHUB_ACTIONS") == "true"
        and env.get("RUNNER_ENVIRONMENT") == "github-hosted"
        and env.get("GITHUB_EVENT_NAME") == "pull_request"
        and env.get("GITHUB_REPOSITORY") == EXPECTED_REPOSITORY
        and re.fullmatch(r"refs/pull/[1-9][0-9]*/merge", pr_ref) is not None
        and workflow_ref.startswith(expected_prefix)
        and workflow_ref.endswith("/merge")
        and workflow_ref.removeprefix(expected_prefix).removesuffix("/merge") == pr_ref.removeprefix("refs/pull/").removesuffix("/merge")
        and re.fullmatch(r"[0-9a-f]{40}", workflow_sha) is not None
        and workflow_sha == event_sha
        and env.get("STOX_DIAGNOSTIC_SOURCE_SHA") == EXPECTED_SOURCE
    )
    if not valid:
        raise ValueError("hosted_identity")


def tracked_source_digest(root: Path) -> str:
    """Hash every tracked regular file so source immutability covers file content."""
    listing = subprocess.run(["git", "ls-files", "-z"], cwd=root, capture_output=True,
                             check=True, timeout=10).stdout
    paths = sorted(path for path in listing.split(b"\0") if path)
    digest = hashlib.sha256()
    for raw_path in paths:
        path = root / os.fsdecode(raw_path)
        if not path.is_file() or path.is_symlink():
            raise ValueError("source_manifest")
        content = path.read_bytes()
        digest.update(len(raw_path).to_bytes(4, "big"))
        digest.update(raw_path)
        digest.update(hashlib.sha256(content).digest())
    return digest.hexdigest()


def validate_source(root: Path, expected_digest: str | None = None) -> str:
    try:
        head = subprocess.run(["git", "rev-parse", "HEAD"], cwd=root, capture_output=True,
                              text=True, check=True, timeout=5).stdout.strip()
        status = subprocess.run(["git", "status", "--porcelain=v1", "--untracked-files=all"],
                                cwd=root, capture_output=True, check=True, timeout=10).stdout
        digest = tracked_source_digest(root)
    except (OSError, subprocess.SubprocessError, ValueError):
        raise ValueError("source_identity") from None
    if (head != EXPECTED_SOURCE or status or not (root / "app" / TARGET_FILE).is_file()
            or expected_digest is not None and digest != expected_digest):
        raise ValueError("source_identity")
    return digest


def validate_database_environment(env: dict[str, str]) -> None:
    expected = {
        "APP_ENV": "testing", "DB_CONNECTION": "mysql", "DB_HOST": "127.0.0.1",
        "DB_PORT": "3306", "DB_DATABASE": "lidoportfolio_ci", "DB_USERNAME": "root",
        "DB_PASSWORD": "root", "DB_URL": "", "DB_SOCKET": "",
    }
    if any(env.get(key) != value for key, value in expected.items()):
        raise ValueError("database_guard")


def _bounded_capture(command: list[str], cwd: Path, env: dict[str, str],
                     timeout_seconds: int) -> tuple[int | None, str, bool, bool]:
    try:
        process = subprocess.Popen(command, cwd=cwd, env=env, stdout=subprocess.PIPE,
                                   stderr=subprocess.PIPE, start_new_session=(os.name == "posix"))
    except OSError:
        return None, "", False, False
    buffers = [bytearray(), bytearray()]
    truncated = [False, False]

    def drain(stream, buffer: bytearray, index: int) -> None:
        while True:
            chunk = stream.read(8192)
            if not chunk:
                return
            remaining = MAX_CAPTURE_BYTES - len(buffer)
            if remaining > 0:
                buffer.extend(chunk[:remaining])
            if len(chunk) > remaining:
                truncated[index] = True

    assert process.stdout is not None and process.stderr is not None
    readers = [threading.Thread(target=drain, args=(process.stdout, buffers[0], 0), daemon=True),
               threading.Thread(target=drain, args=(process.stderr, buffers[1], 1), daemon=True)]
    for reader in readers:
        reader.start()
    timed_out = False
    try:
        returncode = process.wait(timeout=timeout_seconds)
    except subprocess.TimeoutExpired:
        timed_out = True
        if os.name == "posix":
            try:
                os.killpg(process.pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
        else:
            process.kill()
        process.wait()
        returncode = None
    for reader in readers:
        reader.join(timeout=2)
    output = buffers[0].decode("utf-8", errors="replace") + "\n" + buffers[1].decode("utf-8", errors="replace")
    process.stdout.close()
    process.stderr.close()
    return returncode, output, timed_out, any(truncated)


def _verify_database(app_dir: Path, env: dict[str, str]) -> DiagnosticResult | None:
    """Require the configured connection to reach only the disposable MySQL 8.4 schema."""
    probe = (
        '$pdo=new PDO("mysql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT").'
        '";dbname=".getenv("DB_DATABASE"),getenv("DB_USERNAME"),getenv("DB_PASSWORD"));'
        '$row=$pdo->query("SELECT VERSION(), DATABASE()")->fetch(PDO::FETCH_NUM);'
        'if(!preg_match("/^8\\\\.4\\\\./",(string)$row[0])||$row[1]!=="lidoportfolio_ci"){'
        'fwrite(STDERR,"database_guard");exit(65);} echo "database_ok\\n";'
    )
    code, captured, timed_out, truncated = _bounded_capture(["php", "-r", probe], app_dir, env, 15)
    if timed_out:
        return DiagnosticResult("process_timeout", None, "preflight", True, None, "missing",
                                exit_code=code, capture_truncated=truncated)
    if code is None:
        return DiagnosticResult("process_start_failed", None, "preflight", False, None, "missing")
    if truncated:
        _category, state = classify_failure(captured)
        return DiagnosticResult("unknown", state, "preflight", False, None, "missing",
                                safe_exception_class(captured), code, True)
    if code != 0:
        category, state = classify_failure(captured)
        if category in {"unknown", "unclassified_exception"}:
            category = "preflight_failed"
        return DiagnosticResult(category, state, "preflight", False, None, "missing",
                                safe_exception_class(captured), code, False)
    if captured.strip() != "database_ok":
        return DiagnosticResult("preflight_failed", None, "preflight", False, None, "missing",
                                exit_code=code, capture_truncated=False)
    return None


def _prepare(app_dir: Path, env: dict[str, str]) -> DiagnosticResult | None:
    example = app_dir / ".env.example"
    if not example.is_file():
        return DiagnosticResult("preflight_failed", None, "preflight", False, None, "missing")
    db_error = _verify_database(app_dir, env)
    if db_error is not None:
        return db_error
    (app_dir / ".env").write_bytes(example.read_bytes())
    commands = (
        (["composer", "check-platform-reqs", "--no-dev"], "dependency_setup", 120),
        (["composer", "install", "--no-interaction", "--prefer-dist", "--no-progress"], "dependency_setup", 240),
        (["php", "artisan", "key:generate", "--force"], "schema_setup", 60),
        (["php", "artisan", "config:clear"], "schema_setup", 60),
        (["php", "artisan", "migrate:fresh", "--seed", "--force"], "schema_setup", 240),
    )
    for command, stage, timeout_seconds in commands:
        code, captured, timed_out, truncated = _bounded_capture(command, app_dir, env, timeout_seconds)
        if timed_out:
            return DiagnosticResult("process_timeout", None, stage, True, None, "missing",
                                    exit_code=code, capture_truncated=truncated)
        if truncated:
            _category, state = classify_failure(captured)
            return DiagnosticResult("unknown", state, stage, False, None, "missing",
                                    safe_exception_class(captured), code, True)
        if code is None:
            return DiagnosticResult("process_start_failed", None, stage, False, None, "missing")
        if code != 0:
            category, state = classify_failure(captured)
            return DiagnosticResult(category, state, stage, False, safe_location(captured, app_dir.parent),
                                    "missing", safe_exception_class(captured), code, False)
    return None


def _junit_suites(root: ET.Element) -> list[ET.Element]:
    return list(root.iter("testsuite")) if root.tag in {"testsuite", "testsuites"} else []


def _junit_counts_match(suites: list[ET.Element], attribute: str, case_tag: str | None = None) -> bool:
    # PHPUnit rolls child-suite totals into parent suites. Validate each subtree
    # separately rather than summing overlapping aggregates.
    try:
        return bool(suites) and all(
            int(suite.get(attribute, "-1")) == sum(
                case_tag is None or case.find(case_tag) is not None
                for case in suite.iter("testcase")
            ) for suite in suites
        )
    except ValueError:
        return False


def _junit_case_identity(case: ET.Element, classname: str) -> str:
    """PHPUnit 12.5 writes dotted ``classname`` and PHP-qualified ``class``.

    Compare the exact expected encoding, not a suffix or arbitrary separator
    normalization. Conflicting identity fields must never authorize extraction.
    """
    if case.get("classname") == classname.replace("\\", "."):
        return "target" if case.get("class") in {None, classname} else "ambiguous"
    if case.get("class") == classname or case.get("classname") == classname:
        return "ambiguous"
    return "missing"


def parse_junit(path: Path) -> tuple[str, str]:
    """Establish actual case outcomes from PHPUnit's XML, never a stdout phrase."""
    try:
        if not path.is_file():
            return "unknown", "missing"
        if path.stat().st_size > MAX_JUNIT_BYTES:
            return "unknown", "ambiguous"
        root = ET.parse(path).getroot()
    except (OSError, ET.ParseError):
        return "unknown", "ambiguous"
    suites = _junit_suites(root)
    cases = [case for suite in suites for case in suite.findall("testcase")]
    if not cases:
        return "unknown", "missing"
    if not _junit_counts_match(suites, "tests"):
        return "unknown", "ambiguous"
    identities = [_junit_case_identity(case, TARGET_CLASS) for case in cases]
    if "ambiguous" in identities:
        return "unknown", "ambiguous"
    if "target" not in identities:
        return "unknown", "missing"
    if any(identity != "target" for identity in identities):
        return "unknown", "ambiguous"
    if any(case.find("skipped") is not None for case in cases):
        return "test_skipped", "target"
    if any(case.find("failure") is not None or case.find("error") is not None for case in cases):
        return "assertion_failure", "target"
    return "passed", "target"


def _junit_control(path: Path, expected_class: str) -> tuple[str, str, str | None]:
    """Require one exact synthetic failing case and return only its safe identity."""
    try:
        if not path.is_file() or path.stat().st_size > MAX_JUNIT_BYTES:
            return "unknown", "missing", None
        root = ET.parse(path).getroot()
    except (OSError, ET.ParseError):
        return "unknown", "ambiguous", None
    suites = _junit_suites(root)
    cases = [case for suite in suites for case in suite.findall("testcase")]
    if not _junit_counts_match(suites, "tests"):
        return "unknown", "ambiguous", None
    if (len(cases) != 1
            or _junit_case_identity(cases[0], expected_class) != "target"
            or cases[0].get("name") != "testKnownFailure"):
        return "unknown", "ambiguous", None
    error = cases[0].find("error")
    if (error is None or cases[0].find("failure") is not None
            or cases[0].find("skipped") is not None):
        return "not_captured", "target", None
    if not all(_junit_counts_match(suites, attribute, tag) for attribute, tag in
               (("errors", "error"), ("failures", "failure"), ("skipped", "skipped"))):
        return "unknown", "ambiguous", None
    # Exercise the same structured extraction as the native target. A separate
    # prose parser would let a passing control conceal a broken target parser.
    exception, state, _location, _category = _junit_failure_evidence(path, path.parent, expected_class)
    if exception != "PDOException" or state != "40001":
        return "identity_unknown", "target", None
    return "captured", "target", "PDOException"


def _runner_stage(events: str) -> str:
    """Derive lifecycle stage only from PHPUnit 12.5 event records."""
    if re.search(r"(?m)^Test Runner Execution Started \([0-9]+ tests?\)$", events):
        return "test_execution"
    if (re.search(r"(?m)^Bootstrap Finished$", events)
            or re.search(r"(?m)^Test Suite Loaded \([0-9]+ tests?\)$", events)):
        return "discovery"
    if re.search(r"(?m)^Test Runner Configured$", events):
        return "bootstrap"
    if re.search(r"(?m)^PHPUnit Started \(PHPUnit 12\.5\.[^\n]+\)$", events):
        return "runner"
    return "unknown"


def _event_confirms_target(events: str, classname: str) -> bool:
    return re.search(rf"(?m)^Test Suite Started \({re.escape(classname)}, [0-9]+ tests?\)$", events) is not None or re.search(
        rf"(?m)^Test (?:Preparation Started|Prepared|Errored|Failed|Passed) \({re.escape(classname)}::[A-Za-z_][A-Za-z0-9_]*\)$", events
    ) is not None


def _read_bounded(path: Path, limit: int) -> tuple[str, bool]:
    try:
        oversized = path.stat().st_size > limit
        with path.open("rb") as stream:
            raw = stream.read(limit + 1)
    except OSError:
        return "", False
    return raw[:limit].decode("utf-8", errors="replace"), oversized or len(raw) > limit


def _positive_control(app_dir: Path, env: dict[str, str], temp: Path) -> tuple[bool, DiagnosticResult]:
    """Prove PHPUnit's real execution events and JUnit capture a known SQL exception."""
    control_class = CONTROL_CLASS
    test_file = temp / "SyntheticDiagnosticPositiveControlTest.php"
    junit = temp / "control-junit.xml"
    events = temp / "control-events.txt"
    test_file.write_text(
        "<?php\nnamespace Tests\\Feature;\nuse PHPUnit\\Framework\\TestCase;\n"
        "final class SyntheticDiagnosticPositiveControlTest extends TestCase { public function testKnownFailure(): void "
        "{ throw new \\PDOException('SQLSTATE[40001] diagnostic positive control'); } }\n",
        encoding="utf-8",
    )
    command = [*PHPUNIT_COMMAND, "--no-coverage", "--configuration", "phpunit.xml",
               "--log-junit", str(junit), "--log-events-text", str(events), str(test_file),
               "--filter=SyntheticDiagnosticPositiveControlTest"]
    code, captured, timed_out, truncated = _bounded_capture(command, app_dir, env, 30)
    event_text, event_truncated = _read_bounded(events, MAX_EVENT_BYTES)
    stage = _runner_stage(event_text)
    if timed_out:
        return False, DiagnosticResult("process_timeout", None, "test_process", True, None, "unknown",
                                       exit_code=code, capture_truncated=truncated or event_truncated,
                                       phpunit_event="test_execution", runner_stage=stage,
                                       control_status="failed")
    outcome, identity, exception = _junit_control(junit, control_class)
    execution_started = re.search(r"(?m)^Test Runner Execution Started \(1 test\)$", event_text) is not None
    suite_started = re.search(
        rf"(?m)^Test Suite Started \({re.escape(control_class)}, 1 test\)$", event_text
    ) is not None
    errored_event = re.search(
        rf"(?m)^Test Errored \({re.escape(control_class)}::testKnownFailure\)$",
        event_text,
    ) is not None
    valid = (code == 2 and not truncated and not event_truncated and outcome == "captured"
             and identity == "target" and stage == "test_execution"
             and execution_started and suite_started and errored_event
             and event_text.index("Test Runner Execution Started") < event_text.index("Test Suite Started")
             and event_text.index("Test Suite Started") < event_text.index("Test Errored"))
    if valid:
        return True, DiagnosticResult("passed", None, "test_process", False, None, "target",
                                      exception_class=exception, exit_code=code, capture_truncated=False,
                                      phpunit_event="test_execution", runner_stage=stage,
                                      control_status="passed")
    details = junit_failure_details_for_class(junit, control_class)
    combined = captured + "\n" + details
    category, state = classify_failure(combined)
    if code is None:
        category = "process_start_failed"
    elif code == 2 and stage in {"runner", "bootstrap", "unknown"}:
        category = "phpunit_bootstrap_error" if stage == "bootstrap" else "phpunit_cli_error"
    else:
        category = "unknown"
    return False, DiagnosticResult(category, state, "test_process", False, None,
                                   identity if identity in {"target", "missing", "ambiguous"} else "unknown",
                                   safe_exception_class(combined), code, truncated or event_truncated,
                                   "test_execution", "unknown", stage, "failed")


def junit_failure_details_for_class(path: Path, classname: str) -> str:
    try:
        if not path.is_file() or path.stat().st_size > MAX_JUNIT_BYTES:
            return ""
        root = ET.parse(path).getroot()
    except (OSError, ET.ParseError):
        return ""
    suites = _junit_suites(root)
    cases = [case for suite in suites for case in suite.findall("testcase")]
    if len(cases) != 1 or _junit_case_identity(cases[0], classname) != "target":
        return ""
    nodes = [cases[0].find("failure"), cases[0].find("error")]
    return "\n".join("\n".join((node.get("type", ""), node.get("message", ""), node.text or ""))
                     for node in nodes if node is not None)[:MAX_CAPTURE_BYTES]


def junit_failure_details(path: Path) -> str:
    """Read bounded failure fields only; callers must keep this text private."""
    try:
        if not path.is_file() or path.stat().st_size > MAX_JUNIT_BYTES:
            return ""
        root = ET.parse(path).getroot()
    except (OSError, ET.ParseError):
        return ""
    suites = _junit_suites(root)
    cases = [case for suite in suites for case in suite.findall("testcase")]
    if not cases or any(_junit_case_identity(case, TARGET_CLASS) != "target" for case in cases):
        return ""
    pieces: list[str] = []
    for case in cases:
        for node in (case.find("failure"), case.find("error")):
            if node is None:
                continue
            pieces.extend((node.get("type", ""), node.get("message", ""), node.text or ""))
    return "\n".join(pieces)[:MAX_CAPTURE_BYTES]


def target_junit_failure_evidence(path: Path, repository_root: Path) -> tuple[str | None, str | None, str | None, str]:
    """Read class, SQLSTATE and first frame only from pinned-target JUnit nodes."""
    return _junit_failure_evidence(path, repository_root, TARGET_CLASS)


def _junit_failure_evidence(path: Path, repository_root: Path, classname: str) -> tuple[str | None, str | None, str | None, str]:
    """Shared target/control extraction; all cases must have consistent identity."""
    try:
        if not path.is_file() or path.stat().st_size > MAX_JUNIT_BYTES:
            return None, None, None, ""
        root = ET.parse(path).getroot()
    except (OSError, ET.ParseError):
        return None, None, None, ""
    suites = _junit_suites(root)
    cases = [case for suite in suites for case in suite.findall("testcase")]
    if (not cases or any(_junit_case_identity(case, classname) != "target" for case in cases)
            or not _junit_counts_match(suites, "tests")
            or not all(_junit_counts_match(suites, attribute, tag) for attribute, tag in
                       (("errors", "error"), ("failures", "failure"), ("skipped", "skipped")))):
        return None, None, None, ""
    nodes = [node for case in cases for tag in ("error", "failure")
             if (node := case.find(tag)) is not None]
    if not nodes:
        return None, None, None, ""
    classes = [exact_exception_class(node.get("type", "")) for node in nodes]
    exception_class = classes[0] if classes and classes[0] is not None and all(
        candidate == classes[0] for candidate in classes
    ) else None
    private_fields = ["\n".join((node.get("message", ""), node.text or ""))[:MAX_CAPTURE_BYTES]
                      for node in nodes]
    private_text = "\n".join(private_fields)[:MAX_CAPTURE_BYTES]
    _text_category, sqlstate = classify_failure(private_text)
    category = category_for_exception(exception_class, private_text)
    location = safe_first_location(private_text, repository_root)
    return exception_class, sqlstate, location, category


def target_failure_phase(events: str) -> str:
    """Return one terminal event marker for the exact target suite, if unambiguous."""
    terminal = re.findall(
        rf"(?m)^Test (Errored|Failed|Skipped|Passed) \({re.escape(TARGET_CLASS)}::[A-Za-z_][A-Za-z0-9_]*\)$",
        events,
    )
    phases = {value.casefold() for value in terminal}
    return next(iter(phases)) if len(phases) == 1 else "unknown"


def _target_was_discovered(output: str) -> bool:
    """Accept only PHPUnit's test-list entries for the pinned class."""
    class_token = re.escape(TARGET_CLASS)
    return re.search(rf"(?m)^\s*-\s+{class_token}::[A-Za-z_][A-Za-z0-9_]*\s*$", output) is not None


def _phpunit_discovery(app_dir: Path, env: dict[str, str]) -> DiagnosticResult | None:
    """Exercise PHPUnit config/bootstrap and confirm its filter selects this class."""
    command = [*PHPUNIT_COMMAND, "--no-coverage", "--configuration", "phpunit.xml",
               "--list-tests", TARGET_FILE, "--filter=ScreenerVersionAllocationConcurrencyTest"]
    code, captured, timed_out, truncated = _bounded_capture(command, app_dir, env, 30)
    if timed_out:
        return DiagnosticResult("process_timeout", None, "preflight", True, None, "missing",
                                exit_code=code, capture_truncated=truncated,
                                phpunit_event="target_discovery", target_discovery="unknown")
    if code is None:
        return DiagnosticResult("process_start_failed", None, "preflight", False, None, "missing",
                                phpunit_event="target_discovery", target_discovery="unknown")
    if truncated:
        return DiagnosticResult("unknown", None, "preflight", False, None, "missing",
                                safe_exception_class(captured), code, True,
                                "target_discovery", "unknown")
    discovered = _target_was_discovered(captured)
    if code != 0 or not discovered:
        startup_category = classify_phpunit_startup(captured)
        category = startup_category or ("test_discovery_error" if code == 0 else "phpunit_cli_error")
        return DiagnosticResult(category, None, "preflight", False, None, "missing",
                                safe_exception_class(captured), code, False,
                                "target_discovery", "confirmed" if discovered else "missing")
    return None


def run(source_root: Path, env: dict[str, str] | None = None) -> DiagnosticResult:
    environment = dict(os.environ if env is None else env)
    validate_hosted_identity(environment)
    source_digest = validate_source(source_root)
    validate_database_environment(environment)
    test_env = child_environment(environment)
    app_dir = source_root / "app"
    prepared = _prepare(app_dir, test_env)
    validate_source(source_root, source_digest)
    if prepared is not None:
        return prepared
    with tempfile.TemporaryDirectory(prefix="stox-ci482-junit-") as temp_dir:
        temp = Path(temp_dir)
        control_ok, control_result = _positive_control(app_dir, test_env, temp)
        validate_source(source_root, source_digest)
        if not control_ok:
            return control_result
        discovery_error = _phpunit_discovery(app_dir, test_env)
        validate_source(source_root, source_digest)
        if discovery_error is not None:
            return DiagnosticResult(
                discovery_error.category, discovery_error.sqlstate, discovery_error.stage,
                discovery_error.timeout, discovery_error.location, discovery_error.junit_identity,
                discovery_error.exception_class, discovery_error.exit_code,
                discovery_error.capture_truncated, discovery_error.phpunit_event,
                discovery_error.target_discovery, discovery_error.runner_stage, "passed",
            )
        junit = temp / "native-junit.xml"
        events = temp / "native-events.txt"
        command = [*PHPUNIT_COMMAND, "--no-coverage", "--configuration", "phpunit.xml",
                   "--log-junit", str(junit), "--log-events-text", str(events), TARGET_FILE,
                   "--filter=ScreenerVersionAllocationConcurrencyTest"]
        code, captured, timed_out, truncated = _bounded_capture(command, app_dir, test_env, MAX_RUNTIME_SECONDS)
        event_text, event_truncated = _read_bounded(events, MAX_EVENT_BYTES)
        runner_stage = _runner_stage(event_text)
        if event_truncated:
            truncated = True
        validate_source(source_root, source_digest)
        if timed_out:
            return DiagnosticResult("process_timeout", None, "test_process", True, None, "unknown",
                                    exit_code=code, capture_truncated=truncated,
                                    phpunit_event="test_execution", target_discovery="confirmed",
                                    runner_stage=runner_stage, control_status="passed")
        event_identity = _event_confirms_target(event_text, TARGET_CLASS)
        if code is None:
            return DiagnosticResult("process_start_failed", None, "test_process", False, None,
                                    "missing", exit_code=code, phpunit_event="test_execution",
                                    target_discovery="confirmed", runner_stage=runner_stage,
                                    control_status="passed")
        if truncated:
            outcome, identity = parse_junit(junit)
            if identity == "missing" and event_identity:
                identity = "target"
            exception_class = state = location = None
            child_process = None
            if identity == "target":
                exception_class, state, location, _category = target_junit_failure_evidence(junit, source_root)
                child_process = (exception_class in CHILD_PROCESS_CLASSES
                                if exception_class is not None else None)
            return DiagnosticResult("unknown", state, "test_process", False, location,
                                    identity if event_identity or identity != "target" else "unknown",
                                    exception_class, code, True,
                                    "test_execution", "confirmed", runner_stage, "passed",
                                    target_failure_phase(event_text) if identity == "target" else "unknown",
                                    child_process)
        outcome, identity = parse_junit(junit)
        if identity == "missing" and event_identity:
            identity = "target"
        if identity == "target" and not event_identity and outcome == "unknown":
            identity = "unknown"
        if code == 0 and identity == "target" and outcome == "passed":
            return DiagnosticResult("passed", None, "test_process", False, None, identity,
                                    exit_code=code, capture_truncated=False,
                                    phpunit_event="test_execution", target_discovery="confirmed",
                                    runner_stage=runner_stage, control_status="passed",
                                    failure_phase="passed", child_process=False)
        if identity == "target":
            exception_class, state, location, category = target_junit_failure_evidence(junit, source_root)
            if outcome == "test_skipped":
                category = "test_skipped"
            elif outcome == "assertion_failure" and category == "unknown":
                category = "assertion_failure"
            failure_phase = target_failure_phase(event_text)
            child_process = (exception_class in CHILD_PROCESS_CLASSES
                            if exception_class is not None else None)
            return DiagnosticResult(category, state, "test_process", False, location, identity,
                                    exception_class, code, False, "test_execution", "confirmed",
                                    runner_stage, "passed", failure_phase, child_process)
        category, state = classify_failure(captured) if identity == "missing" else ("unknown", None)
        startup_category = classify_phpunit_startup(captured) if identity == "missing" else None
        if startup_category is not None:
            category = startup_category
        return DiagnosticResult(category, state, "test_process", False, None, identity,
                                safe_exception_class(captured) if identity == "missing" else None,
                                code, False, "test_execution", "confirmed", runner_stage,
                                "passed", "unknown", None)


def write_artifact(path: Path, result: DiagnosticResult) -> None:
    """Write only fixed-vocabulary, sanitized evidence; never raw child output."""
    record = {
        "schema": "stox-ci482-diagnostic-v2",
        "stage": result.stage if result.stage in {"preflight", "dependency_setup", "schema_setup", "test_process"} else "unknown",
        "runner_stage": result.runner_stage if result.runner_stage in {"unknown", "runner", "bootstrap", "discovery", "test_execution"} else "unknown",
        "category": result.category if result.category in {"passed", "unknown", "assertion_failure", "database_exception", "validation_exception", "deadlock", "lock_wait_timeout", "process_timeout", "test_skipped", "child_process_exception", "unclassified_exception", "preflight_failed", "process_start_failed", "phpunit_cli_error", "phpunit_configuration_error", "phpunit_bootstrap_error", "test_discovery_error"} else "unknown",
        "exception": result.exception_class if result.exception_class in set(EXCEPTION_CLASSES.values()) else "unknown",
        "sqlstate": result.sqlstate if result.sqlstate and re.fullmatch(r"[0-9A-Z]{5}", result.sqlstate.upper()) else "unknown",
        "timeout": result.timeout,
        "truncated": result.capture_truncated,
        "exit_code": result.exit_code if isinstance(result.exit_code, int) and -255 <= result.exit_code <= 255 else None,
        "junit_identity": result.junit_identity if result.junit_identity in {"target", "missing", "ambiguous", "unknown"} else "unknown",
        "target_discovery": result.target_discovery if result.target_discovery in {"confirmed", "missing", "unknown"} else "unknown",
        "control_status": result.control_status if result.control_status in {"not_run", "passed", "failed"} else "failed",
        "failure_phase": result.failure_phase if result.failure_phase in {"errored", "failed", "skipped", "passed", "unknown"} else "unknown",
        "child_process": True if result.child_process is True else False if result.child_process is False else None,
        "positive_control_exception": "PDOException" if result.control_status == "passed" else "unknown",
        "positive_control_sqlstate": "40001" if result.control_status == "passed" else "unknown",
        "positive_control_runner_stage": "test_execution" if result.control_status == "passed" else "unknown",
    }
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(record, sort_keys=True) + "\n", encoding="utf-8")


def main() -> int:
    if len(sys.argv) != 2:
        raise SystemExit("usage: ci482_native_mysql_diagnostic.py SOURCE_ROOT")
    try:
        result = run(Path(sys.argv[1]))
        print(evidence_line(stage=result.stage, category=result.category, sqlstate=result.sqlstate,
                            timeout=result.timeout, location=result.location,
                            test_identity="ScreenerVersionAllocationConcurrencyTest",
                            junit_identity=result.junit_identity,
                            exception_class=result.exception_class, exit_code=result.exit_code,
                            capture_truncated=result.capture_truncated,
                            phpunit_event=result.phpunit_event,
                            target_discovery=result.target_discovery,
                            runner_stage=result.runner_stage,
                            failure_phase=result.failure_phase,
                            child_process=result.child_process))
        artifact = os.environ.get("STOX_DIAGNOSTIC_EVIDENCE_PATH")
        if artifact:
            write_artifact(Path(artifact), result)
        return 0 if result.category == "passed" else 1
    except Exception:
        result = DiagnosticResult("preflight_failed", None, "preflight", False, None, "missing")
        print(evidence_line(stage="preflight", category="preflight_failed", sqlstate=None,
                            timeout=False, location=None,
                            test_identity="ScreenerVersionAllocationConcurrencyTest",
                            junit_identity="missing"))
        artifact = os.environ.get("STOX_DIAGNOSTIC_EVIDENCE_PATH")
        if artifact:
            write_artifact(Path(artifact), result)
        return 2


if __name__ == "__main__":
    raise SystemExit(main())
