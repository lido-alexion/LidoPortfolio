#!/usr/bin/env python3
"""Run one fixed PR496 test class on an isolated disposable MySQL service."""
from __future__ import annotations

import hashlib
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
    MAX_CAPTURE_BYTES, classify_failure, classify_phpunit_startup, evidence_line,
    safe_exception_class, safe_location,
)


EXPECTED_SOURCE = "8bd0e92db1c1b18f65387a59472fccd574e9f1ac"
EXPECTED_REPOSITORY = "lido-alexion/LidoPortfolio"
WORKFLOW_PATH = ".github/workflows/ci482-native-mysql-diagnostic.yml"
TARGET_FILE = "tests/Feature/ScreenerVersionAllocationConcurrencyTest.php"
TARGET_CLASS = r"Tests\Feature\ScreenerVersionAllocationConcurrencyTest"
MAX_RUNTIME_SECONDS = 120
MAX_JUNIT_BYTES = 2 * 1024 * 1024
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
    suites = [root] if root.tag == "testsuite" else list(root.findall(".//testsuite"))
    cases = [case for suite in suites for case in suite.findall("testcase")]
    if not cases:
        return "unknown", "missing"
    try:
        declared = sum(int(suite.get("tests", "-1")) for suite in suites)
    except ValueError:
        return "unknown", "ambiguous"
    classes = [case.get("classname") for case in cases]
    if not any(classname == TARGET_CLASS for classname in classes):
        return "unknown", "missing"
    if declared != len(cases) or any(classname != TARGET_CLASS for classname in classes):
        return "unknown", "ambiguous"
    if any(case.find("skipped") is not None for case in cases):
        return "test_skipped", "target"
    if any(case.find("failure") is not None or case.find("error") is not None for case in cases):
        return "assertion_failure", "target"
    return "passed", "target"


def junit_failure_details(path: Path) -> str:
    """Read bounded failure fields only; callers must keep this text private."""
    try:
        if not path.is_file() or path.stat().st_size > MAX_JUNIT_BYTES:
            return ""
        root = ET.parse(path).getroot()
    except (OSError, ET.ParseError):
        return ""
    suites = [root] if root.tag == "testsuite" else list(root.findall(".//testsuite"))
    cases = [case for suite in suites for case in suite.findall("testcase")]
    if not cases or any(case.get("classname") != TARGET_CLASS for case in cases):
        return ""
    pieces: list[str] = []
    for case in cases:
        for node in (case.find("failure"), case.find("error")):
            if node is None:
                continue
            pieces.extend((node.get("type", ""), node.get("message", ""), node.text or ""))
    return "\n".join(pieces)[:MAX_CAPTURE_BYTES]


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
    discovery_error = _phpunit_discovery(app_dir, test_env)
    validate_source(source_root, source_digest)
    if discovery_error is not None:
        return discovery_error
    with tempfile.TemporaryDirectory(prefix="stox-ci482-junit-") as temp_dir:
        junit = Path(temp_dir) / "phpunit.xml"
        command = [*PHPUNIT_COMMAND, "--no-coverage", "--configuration", "phpunit.xml",
                   "--log-junit", str(junit), TARGET_FILE,
                   "--filter=ScreenerVersionAllocationConcurrencyTest"]
        code, captured, timed_out, truncated = _bounded_capture(command, app_dir, test_env, MAX_RUNTIME_SECONDS)
        validate_source(source_root, source_digest)
        if timed_out:
            return DiagnosticResult("process_timeout", None, "test_process", True, None, "unknown",
                                    exit_code=code, capture_truncated=truncated,
                                    phpunit_event="test_execution", target_discovery="confirmed")
        xml_details = junit_failure_details(junit)
        diagnostic_text = captured + "\n" + xml_details
        if code is None:
            return DiagnosticResult("process_start_failed", None, "test_process", False, None,
                                    "missing", exit_code=code, phpunit_event="test_execution",
                                    target_discovery="confirmed")
        if truncated:
            outcome, identity = parse_junit(junit)
            _category, state = classify_failure(diagnostic_text)
            return DiagnosticResult("unknown", state, "test_process", False, None, identity,
                                    safe_exception_class(diagnostic_text), code, True,
                                    "test_execution", "confirmed")
        outcome, identity = parse_junit(junit)
        if code == 0 and identity == "target" and outcome == "passed":
            return DiagnosticResult("passed", None, "test_process", False, None, identity,
                                    exit_code=code, capture_truncated=False,
                                    phpunit_event="test_execution", target_discovery="confirmed")
        category, state = classify_failure(diagnostic_text)
        startup_category = classify_phpunit_startup(diagnostic_text) if identity == "missing" else None
        if startup_category is not None:
            category = startup_category
        if outcome == "test_skipped":
            category = outcome
        elif outcome == "assertion_failure" and category == "unclassified_exception":
            category = "assertion_failure"
        location = safe_location(diagnostic_text, source_root)
        return DiagnosticResult(category, state, "test_process", False, location, identity,
                                safe_exception_class(diagnostic_text), code, False,
                                "test_execution", "confirmed")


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
                            target_discovery=result.target_discovery))
        return 0 if result.category == "passed" else 1
    except (ValueError, OSError):
        print(evidence_line(stage="preflight", category="preflight_failed", sqlstate=None,
                            timeout=False, location=None,
                            test_identity="ScreenerVersionAllocationConcurrencyTest",
                            junit_identity="missing"))
        return 2


if __name__ == "__main__":
    raise SystemExit(main())
