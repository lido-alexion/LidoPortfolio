#!/usr/bin/env python3
"""Privacy-safe evidence normalization for bounded test diagnostics."""
from __future__ import annotations

from pathlib import Path
import re


MAX_CAPTURE_BYTES = 256 * 1024
CATEGORIES = frozenset({
    "passed", "unknown", "assertion_failure", "database_exception", "deadlock",
    "lock_wait_timeout", "process_timeout", "test_skipped",
    "unclassified_exception", "preflight_failed", "process_start_failed",
    "phpunit_cli_error", "phpunit_configuration_error", "phpunit_bootstrap_error",
    "test_discovery_error",
})
STAGES = frozenset({"preflight", "dependency_setup", "schema_setup", "test_process", "unknown"})
SQLSTATE_RE = re.compile(r"(?i)SQLSTATE\s*(?:\[([^\]]*)\]|[:= ]+([A-Z0-9]{5})\b)")
LOCATION_RE = re.compile(r"(?:in\s+|at\s+)?([A-Za-z0-9_./\\-]+\.(?:php|py|js|jsx|ts|tsx))(?::|\s+line\s+)(\d+)")
CATEGORY_MARKERS = (
    ("lock wait timeout", "lock_wait_timeout"),
    ("deadlock found", "deadlock"),
    ("processtimedoutexception", "process_timeout"),
    ("assertionfailederror", "assertion_failure"),
    ("testskipped", "test_skipped"),
    ("pdoexception", "database_exception"),
    ("queryexception", "database_exception"),
)
EXCEPTION_CLASSES = {
    "pdoexception": "PDOException",
    "illuminate\\database\\queryexception": "QueryException",
    "illuminate\\database\\deadlockexception": "DeadlockException",
    "illuminate\\database\\lockwaittimeoutexception": "LockWaitTimeoutException",
    "typeerror": "TypeError",
    "error": "Error",
    "parseerror": "ParseError",
    "errorexception": "ErrorException",
    "reflectionexception": "ReflectionException",
    "phpunit\\framework\\assertionfailederror": "AssertionFailedError",
    "phpunit\\framework\\skippedtesterror": "SkippedTestError",
    "phpunit\\framework\\exception": "Exception",
    "symfony\\component\\errorhandler\\error\\fatalerror": "FatalError",
}
EXCEPTION_RE = re.compile(
    r"(?:(?:Uncaught|Caused by:)\s+)?"
    r"((?:[A-Za-z_][A-Za-z0-9_]*\\)*[A-Za-z_][A-Za-z0-9_]*(?:Exception|Error))(?=[:\s])"
)
SAFE_PATH_PREFIXES = ("app/tests/", "app/scripts/", "scripts/", "tests/", "ai-runtime/tests/")


def classify_failure(output: str) -> tuple[str, str | None]:
    if not output.strip():
        return "unknown", None
    folded = output.casefold()
    category = next((value for marker, value in CATEGORY_MARKERS if marker in folded), "unclassified_exception")
    states: set[str] = set()
    malformed = False
    for match in SQLSTATE_RE.finditer(output):
        candidate = (match.group(1) or match.group(2) or "").upper()
        if not re.fullmatch(r"[0-9A-Z]{5}", candidate):
            malformed = True
        else:
            states.add(candidate)
    return category, next(iter(states)) if len(states) == 1 and not malformed else None


def classify_phpunit_startup(output: str) -> str | None:
    """Classify known PHPUnit startup failures without retaining their messages."""
    folded = output.casefold()
    markers = (
        ("phpunit_cli_error", ("unknown option", "option does not exist", "too many arguments",
                               "not enough arguments", "invalid argument")),
        ("phpunit_configuration_error", ("cannot load configuration", "could not read configuration",
                                          "configuration file does not exist", "invalid configuration file",
                                          "not a valid phpunit configuration")),
        ("phpunit_bootstrap_error", ("error while loading bootstrap", "failed opening required",
                                     "failed to open stream", "bootstrap error")),
        ("test_discovery_error", ("no tests executed", "no tests found", "class not found",
                                  "test file not found", "does not exist", "cannot be found")),
    )
    for category, phrases in markers:
        if any(phrase in folded for phrase in phrases):
            return category
    return None


def safe_exception_class(output: str) -> str | None:
    """Return one allowlisted exception label, never a source-provided class name."""
    classes = {
        EXCEPTION_CLASSES[match.group(1).casefold()]
        for match in EXCEPTION_RE.finditer(output)
        if match.group(1).casefold() in EXCEPTION_CLASSES
    }
    return next(iter(classes)) if len(classes) == 1 else None


def safe_location(output: str, repository_root: Path) -> str | None:
    matches = list(LOCATION_RE.finditer(output))
    if len(matches) != 1:
        return None
    raw, raw_line = matches[0].groups()
    normalized = raw.replace("\\", "/")
    root = repository_root.resolve()
    root_prefix = root.as_posix().rstrip("/") + "/"
    if normalized.startswith(root_prefix):
        normalized = normalized[len(root_prefix):]
    if normalized.startswith("tests/"):
        normalized = "app/" + normalized
    if normalized.startswith("/") or any(part in {"", ".", ".."} for part in normalized.split("/")):
        return None
    if not normalized.startswith(SAFE_PATH_PREFIXES):
        return None
    line = int(raw_line)
    if not 1 <= line <= 1_000_000:
        return None
    candidate = (root / normalized).resolve()
    try:
        candidate.relative_to(root)
    except ValueError:
        return None
    return f"{normalized}:{line}" if candidate.is_file() else None


def evidence_line(*, stage: str | None, category: str | None, sqlstate: str | None,
                  timeout: bool | None, location: str | None, test_identity: str | None = None,
                  junit_identity: str | None = None, exception_class: str | None = None,
                  exit_code: int | None = None, capture_truncated: bool | None = None,
                  phpunit_event: str | None = None, target_discovery: str | None = None,
                  runner_stage: str | None = None) -> str:
    safe_stage = stage if stage in STAGES else "unknown"
    safe_category = category if category in CATEGORIES else "unknown"
    safe_test = test_identity if test_identity and re.fullmatch(r"[A-Za-z0-9_]{1,100}", test_identity) else "unknown"
    safe_identity = junit_identity if junit_identity in {"target", "missing", "ambiguous", "unknown"} else "unknown"
    safe_exception = exception_class if exception_class in set(EXCEPTION_CLASSES.values()) else "unknown"
    safe_state = sqlstate.upper() if sqlstate and re.fullmatch(r"[0-9A-Z]{5}", sqlstate.upper()) else "unknown"
    safe_timeout = "true" if timeout is True else "false" if timeout is False else "unknown"
    safe_truncated = "true" if capture_truncated is True else "false" if capture_truncated is False else "unknown"
    safe_exit = str(exit_code) if isinstance(exit_code, int) and not isinstance(exit_code, bool) and -255 <= exit_code <= 255 else "unknown"
    safe_event = phpunit_event if phpunit_event in {"target_discovery", "test_execution"} else "unknown"
    safe_discovery = target_discovery if target_discovery in {"confirmed", "missing", "unknown"} else "unknown"
    safe_runner_stage = runner_stage if runner_stage in {"unknown", "runner", "bootstrap", "discovery", "test_execution"} else "unknown"
    safe_location = "unknown"
    if location:
        path, sep, raw_line = location.rpartition(":")
        if (sep and path.startswith(SAFE_PATH_PREFIXES)
                and all(part not in {"", ".", ".."} for part in path.split("/"))
                and raw_line.isdigit() and 1 <= int(raw_line) <= 1_000_000
                and re.fullmatch(r"[A-Za-z0-9_./-]+", path)):
            safe_location = location
    return (f"test={safe_test} identity={safe_identity} stage={safe_stage} category={safe_category} "
            f"exception={safe_exception} sqlstate={safe_state} timeout={safe_timeout} truncated={safe_truncated} "
            f"exit_code={safe_exit} location={safe_location} phpunit_event={safe_event} "
            f"target_discovery={safe_discovery} runner_stage={safe_runner_stage}")
