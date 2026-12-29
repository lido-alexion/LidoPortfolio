"""Pure, run-attempt-bound measurement projections for the #482 release train.

The input is adapter evidence, not a coordinator or provider authority. Each call
projects exactly one run attempt. Comparison keeps the two attempts separate and
reports arithmetic changes only; it does not claim causation or savings.
"""

from __future__ import annotations

from datetime import datetime
import math
import re
from typing import Any, Mapping

ACCEPTED_BASELINE_SHA = "38a3d3c0f159b19ac8b6bfc98f49e4e2fe13b32a"


def _number(value: Any) -> bool:
    return type(value) in {int, float} and math.isfinite(value) and value >= 0


def _observation(value: Any, source: str | None, reason: str | None = None) -> dict[str, Any]:
    available = value is not None
    return {
        "value": value,
        "availability": "available" if available else "unavailable",
        "source": source if available else None,
        "reason": None if available else reason or "not-observed",
    }


def _timestamp(value: Any, name: str) -> datetime:
    if not isinstance(value, str) or not value:
        raise ValueError(f"{name} must be a timezone-aware ISO timestamp")
    try:
        parsed = datetime.fromisoformat(value.replace("Z", "+00:00"))
    except ValueError as exc:
        raise ValueError(f"{name} must be a timezone-aware ISO timestamp") from exc
    if parsed.tzinfo is None or parsed.utcoffset() is None:
        raise ValueError(f"{name} must be a timezone-aware ISO timestamp")
    return parsed


def _elapsed(later: Any, earlier: Any, label: str) -> float:
    delta = (_timestamp(later, f"{label}.later") - _timestamp(earlier, f"{label}.earlier")).total_seconds()
    if delta < 0:
        raise ValueError(f"{label} timestamps are out of order")
    return delta


def _sha_aliases(source: Mapping[str, Any], label: str, required: bool = True) -> str | None:
    values = []
    for key in ("candidate_sha", "commit_sha"):
        if key in source:
            value = source[key]
            if not isinstance(value, str) or not re.fullmatch(r"[0-9a-fA-F]{40}", value):
                raise ValueError(f"{label}.{key} must be a full commit SHA")
            values.append(value.lower())
    if not values:
        if required:
            raise ValueError(f"{label} is missing candidate_sha or commit_sha")
        return None
    if len(set(values)) != 1:
        raise ValueError(f"{label} candidate_sha and commit_sha aliases conflict")
    return values[0]


def _identity(evidence: Mapping[str, Any]) -> dict[str, Any]:
    run_id = evidence.get("run_id")
    attempt = evidence.get("run_attempt")
    candidate = _sha_aliases(evidence, "attempt identity")
    if type(run_id) not in {str, int} or not re.fullmatch(r"[1-9][0-9]*", str(run_id)):
        raise ValueError("run_id must be a positive decimal identifier")
    if type(attempt) is str and re.fullmatch(r"[1-9][0-9]*", attempt):
        attempt = int(attempt)
    if type(attempt) is not int or attempt <= 0:
        raise ValueError("run_attempt must be a positive integer")
    return {"candidate_sha": candidate, "run_id": str(run_id), "run_attempt": attempt,
            "attempt_kind": "first-attempt" if attempt == 1 else "retry"}


def _assert_nested_identity(source: Mapping[str, Any], identity: Mapping[str, Any], label: str) -> None:
    """Require complete, consistent attempt identity on every nested receipt."""
    nested = source.get("attempt_identity", source)
    if not isinstance(nested, Mapping):
        raise ValueError(f"{label} attempt identity must be an object")
    if "run_id" not in nested or "run_attempt" not in nested:
        raise ValueError(f"{label} attempt identity is partial or missing")
    if _sha_aliases(nested, f"{label} attempt identity", required=False) is None:
        raise ValueError(f"{label} attempt identity is partial or missing")
    candidate = _sha_aliases(nested, f"{label} attempt identity")
    run_id = nested["run_id"]
    if type(run_id) not in {str, int} or not re.fullmatch(r"[1-9][0-9]*", str(run_id)):
        raise ValueError(f"{label} attempt identity has invalid run_id")
    attempt = nested["run_attempt"]
    if type(attempt) is str and re.fullmatch(r"[1-9][0-9]*", attempt):
        attempt = int(attempt)
    if type(attempt) is not int or attempt <= 0:
        raise ValueError(f"{label} attempt identity has invalid run_attempt")
    actual = {"run_id": str(run_id), "run_attempt": attempt, "candidate_sha": candidate}
    expected = {key: identity[key] for key in ("run_id", "run_attempt", "candidate_sha")}
    if actual != expected:
        raise ValueError(f"{label} attempt identity does not match projection input")
    if nested is not source and any(key in source for key in ("run_id", "run_attempt", "candidate_sha", "commit_sha")):
        outer = _identity(source)
        if any(outer[key] != expected[key] for key in ("run_id", "run_attempt", "candidate_sha")):
            raise ValueError(f"{label} attempt identity does not match projection input")


def _runner_groups(evidence: Mapping[str, Any]) -> dict[str, dict[str, Any]]:
    summary = evidence.get("runner_summary")
    if not isinstance(summary, Mapping):
        summary = evidence if "groups" in evidence else {}
    rows = summary.get("groups")
    if not isinstance(rows, list):
        return {}
    totals: dict[str, float] = {}
    unavailable: dict[str, str] = {}
    seen: set[str] = set()
    shard_ids: set[str] = set()
    for row in rows:
        if not isinstance(row, Mapping):
            raise ValueError("runner summary shard record must be an object")
        shard = row.get("partition", row.get("shard_id"))
        if shard is None:
            shard_key = None
        elif type(shard) in {int, str} and re.fullmatch(r"[1-9][0-9]*", str(shard)):
            shard_key = str(shard)
            if shard_key in shard_ids:
                raise ValueError(f"duplicate runner summary shard record: {shard_key}")
            shard_ids.add(shard_key)
        else:
            raise ValueError("runner summary shard identity must be a positive integer")
        names = row.get("functional_groups")
        if not isinstance(names, list):
            one = row.get("functional_group")
            names = [one] if isinstance(one, str) else []
        names = list(dict.fromkeys(name for name in names if isinstance(name, str) and name))
        duration = row.get("duration_seconds")
        if not names:
            continue
        if len(names) != 1:
            for name in names:
                unavailable[name] = "partition-has-multiple-functional-groups"
                totals.pop(name, None)
                seen.add(name)
            continue
        name = names[0]
        if name in unavailable:
            continue
        seen.add(name)
        if shard_key is None:
            unavailable[name] = "shard-identity-not-observed"
            totals.pop(name, None)
            continue
        if not _number(duration):
            unavailable[name] = "partition-duration-not-observed"
            totals.pop(name, None)
            continue
        totals[name] = totals.get(name, 0.0) + float(duration)
    return {
        name: (_observation(None, None, unavailable[name]) if name in unavailable
               else _observation(totals[name], "runner_summary.groups[].duration_seconds"))
        for name in sorted(seen)
    }


def _failure_categories(summary: Mapping[str, Any]) -> dict[str, Any]:
    raw = summary.get("failure_categories")
    if raw is None:
        return _observation(None, None, "failure-categories-not-observed")
    if not isinstance(raw, Mapping):
        raise ValueError("failure_categories must be an object")
    categories: dict[str, int] = {}
    for key, count in raw.items():
        if not isinstance(key, str) or not key or type(count) is not int or count < 0:
            raise ValueError("failure categories must map names to non-negative integer counts")
        categories[key] = count
    return _observation(dict(sorted(categories.items())), "runner_summary.failure_categories")


def _attempt_history(evidence: Mapping[str, Any], identity: Mapping[str, Any], current_status: Any) -> dict[str, Any]:
    history = evidence.get("attempt_history")
    retries = identity["run_attempt"] - 1
    retry_observation = _observation(retries, "run_attempt (provider attempt ordinal)")
    first_success = _observation(None, None, "first-attempt-outcome-not-observed")
    terminal_success = {"success", "passed"}
    terminal_failure = {"failure", "failed", "cancelled", "timed_out", "blocked",
                        "startup_failure", "action_required"}
    if identity["run_attempt"] == 1 and isinstance(current_status, str) and current_status:
        normalized_status = current_status.lower()
        if normalized_status in terminal_success | terminal_failure:
            first_success = _observation(normalized_status in terminal_success, "current_attempt.status")
    if history is None:
        return {"retry_count": retry_observation, "first_attempt_success": first_success}
    if not isinstance(history, list):
        raise ValueError("attempt_history must be a list")
    by_attempt: dict[int, str] = {}
    for row in history:
        if not isinstance(row, Mapping):
            raise ValueError("attempt_history records must be objects")
        row_identity = _identity(row)
        if row_identity["run_id"] != identity["run_id"] or row_identity["candidate_sha"] != identity["candidate_sha"]:
            raise ValueError("attempt history identity does not match candidate/run")
        attempt = row_identity["run_attempt"]
        status = row.get("status")
        if not isinstance(status, str) or not status:
            raise ValueError("attempt_history status must be non-empty")
        if attempt in by_attempt:
            raise ValueError(f"duplicate attempt history record: {attempt}")
        by_attempt[attempt] = status.lower()
    if set(by_attempt) != set(range(1, identity["run_attempt"] + 1)):
        first_success = _observation(None, None, "attempt-history-incomplete")
    elif by_attempt:
        first_status = by_attempt[1]
        if first_status in terminal_success | terminal_failure:
            first_success = _observation(first_status in terminal_success,
                                         "attempt_history[run_attempt=1].status")
        else:
            first_success = _observation(None, None, "first-attempt-outcome-not-terminal")
        retry_observation = _observation(len(by_attempt) - 1, "attempt_history")
    return {"retry_count": retry_observation, "first_attempt_success": first_success}


def _occupancy_time(slots: Any) -> dict[str, Any]:
    if not isinstance(slots, Mapping) or "occupancy_intervals" not in slots:
        return _observation(None, None, "occupancy-intervals-not-observed")
    intervals = slots["occupancy_intervals"]
    if not isinstance(intervals, list):
        raise ValueError("occupancy_intervals must be a list")
    slot_seconds = 0.0
    for interval in intervals:
        if not isinstance(interval, Mapping):
            raise ValueError("occupancy interval must be an object")
        occupied = interval.get("occupied")
        if type(occupied) is not int or occupied < 0:
            raise ValueError("occupancy interval occupied must be a non-negative integer")
        capacity = slots.get("capacity")
        if type(capacity) is int and occupied > capacity:
            raise ValueError("occupancy interval exceeds release slot capacity")
        elapsed = _elapsed(interval.get("ended_at"), interval.get("started_at"), "occupancy interval")
        slot_seconds += occupied * elapsed
    return _observation(slot_seconds, "release_slots.occupancy_intervals (slot-seconds)")


def project_attempt_metrics(evidence: Mapping[str, Any]) -> dict[str, Any]:
    """Project metrics for exactly one attempt; absent inputs stay unavailable."""
    if not isinstance(evidence, Mapping):
        raise ValueError("attempt evidence must be a mapping")
    identity = _identity(evidence)

    queue = evidence.get("queue")
    queue_wait = _observation(None, None, "queue-timestamps-not-observed")
    if isinstance(queue, Mapping) and queue.get("enqueued_at") is not None and queue.get("claimed_at") is not None:
        wait = _elapsed(queue["claimed_at"], queue["enqueued_at"], "queue-wait")
        queue_wait = _observation(wait, "queue.enqueued_at/claimed_at")

    setup = evidence.get("setup_duration_seconds")
    if setup is not None and not _number(setup):
        raise ValueError("setup_duration_seconds must be a finite non-negative number")
    setup_metric = _observation(float(setup) if setup is not None else None,
                                "setup_duration_seconds" if setup is not None else None,
                                "setup-duration-not-observed")

    backlog_age = _observation(None, None, "backlog-snapshot-not-observed")
    backlog = evidence.get("backlog")
    if isinstance(backlog, Mapping) and backlog.get("observed_at") is not None \
            and backlog.get("oldest_pending_at") is not None:
        age = _elapsed(backlog["observed_at"], backlog["oldest_pending_at"], "backlog-age")
        backlog_age = _observation(age, "backlog.observed_at/oldest_pending_at")

    slot_occupancy = _observation(None, None, "release-slot-snapshot-not-observed")
    slots = evidence.get("release_slots")
    if isinstance(slots, Mapping) and "occupied" in slots and "capacity" in slots:
        occupied, capacity = slots["occupied"], slots["capacity"]
        if type(occupied) is not int or occupied < 0 or type(capacity) is not int or capacity < 0:
            raise ValueError("release slot counts must be non-negative integers")
        if occupied > capacity:
            raise ValueError("occupied release slots cannot exceed capacity")
        if capacity:
            slot_occupancy = _observation(occupied / capacity, "release_slots.occupied/capacity")
        else:
            slot_occupancy = _observation(None, None, "release-slot-capacity-is-zero")

    summary = evidence.get("runner_summary")
    if not isinstance(summary, Mapping):
        summary = evidence if "status" in evidence else {}
    if isinstance(evidence.get("runner_summary"), Mapping):
        _assert_nested_identity(summary, identity, "runner summary")
    duration = summary.get("duration_seconds")
    if duration is not None and not _number(duration):
        raise ValueError("runner duration_seconds must be finite and non-negative")

    artifact = evidence.get("artifact_evidence")
    if not isinstance(artifact, Mapping):
        artifact = evidence
    if isinstance(evidence.get("artifact_evidence"), Mapping):
        _assert_nested_identity(artifact, identity, "artifact evidence")
    acceptance = artifact.get("acceptance_status")
    provider_conclusion = artifact.get("provider_job_conclusion")
    validation = artifact.get("evidence_validation")
    acceptance_obs = (_observation(acceptance, "artifact_evidence.acceptance_status")
                      if isinstance(acceptance, str) and acceptance else
                      _observation(None, None, "acceptance-status-not-observed"))
    provider_obs = (_observation(provider_conclusion, "artifact_evidence.provider_job_conclusion")
                    if isinstance(provider_conclusion, str) and provider_conclusion else
                    _observation(None, None, "provider-conclusion-not-observed"))
    evidence_obs = (_observation(bool(validation["valid"]), "artifact_evidence.evidence_validation.valid")
                    if isinstance(validation, Mapping) and type(validation.get("valid")) is bool else
                    _observation(None, None, "evidence-validation-not-observed"))
    missing_acceptance_evidence = [name for name, obs in (
        ("acceptance_status", acceptance_obs), ("provider_job_conclusion", provider_obs),
        ("evidence_validation", evidence_obs)) if obs["availability"] == "unavailable"]

    backlog_count = _observation(None, None, "backlog-count-not-observed")
    if isinstance(backlog, Mapping) and "pending_count" in backlog:
        count = backlog["pending_count"]
        if type(count) is not int or count < 0:
            raise ValueError("backlog.pending_count must be a non-negative integer")
        backlog_count = _observation(count, "backlog.pending_count")

    merge_acceptance = _observation(None, None, "merge-or-acceptance-timestamp-not-observed")
    merged_at = evidence.get("merged_at")
    accepted_at = artifact.get("accepted_at")
    if acceptance == "accepted" and merged_at is not None and accepted_at is not None:
        merge_acceptance = _observation(_elapsed(accepted_at, merged_at, "merge-to-acceptance"),
                                        "merged_at/ artifact_evidence.accepted_at")
    elif acceptance != "accepted":
        merge_acceptance = _observation(None, None, "acceptance-not-established")
    attempt_status = provider_conclusion or summary.get("status")
    attempt_outcomes = _attempt_history(evidence, identity, attempt_status)
    categories = _failure_categories(summary) if isinstance(summary, Mapping) else _observation(
        None, None, "failure-categories-not-observed")

    return {
        "identity": identity,
        "metrics": {
            "queue_wait_seconds": queue_wait,
            "setup_duration_seconds": setup_metric,
            "runner_duration_seconds": _observation(
                float(duration) if duration is not None else None,
                "runner_summary.duration_seconds" if duration is not None else None,
                "runner-duration-not-observed"),
            "execution_group_duration_seconds": _runner_groups(evidence),
            "merge_to_acceptance_seconds": merge_acceptance,
            "backlog_age_seconds": backlog_age,
            "backlog_pending_count": backlog_count,
            "failure_categories": categories,
            "retry_count": attempt_outcomes["retry_count"],
            "first_attempt_success": attempt_outcomes["first_attempt_success"],
            "release_slot_occupancy_snapshot_ratio": slot_occupancy,
            "release_slot_occupancy_slot_seconds": _occupancy_time(slots),
        },
        "acceptance_evidence": {
            "acceptance_status": acceptance_obs,
            "provider_job_conclusion": provider_obs,
            "evidence_valid": evidence_obs,
            "missing_fields": missing_acceptance_evidence,
        },
    }


def project_accepted_baseline_capture(evidence: Mapping[str, Any]) -> dict[str, Any]:
    """Validate a supplied capture against the supervisor-provided PR492 anchor.

    The anchor identifies which attempt may serve as the baseline. It does not
    authenticate the supplied measurement payload or fill in missing values.
    """
    identity = _identity(evidence)
    if identity["run_id"] != "47258859853" or identity["run_attempt"] != 1:
        raise ValueError("baseline capture must bind accepted run 47258859853 attempt 1")
    if identity["candidate_sha"] != ACCEPTED_BASELINE_SHA:
        raise ValueError("baseline capture candidate SHA does not match accepted full SHA anchor")
    projection = project_attempt_metrics(evidence)
    projection["baseline_reference"] = {
        "status": "accepted-attempt-identity-matched",
        "source": "supervisor-provided authenticated acceptance reference",
        "run_id": "47258859853",
        "run_attempt": 1,
        "candidate_sha": ACCEPTED_BASELINE_SHA,
        "payload_provenance": "not-established-by-offline-validator",
    }
    return projection


def compare_attempt_metrics(baseline: Mapping[str, Any], after: Mapping[str, Any]) -> dict[str, Any]:
    """Compare two projections without pooling or relabeling a delta as savings."""
    base = baseline if "metrics" in baseline else project_attempt_metrics(baseline)
    post = after if "metrics" in after else project_attempt_metrics(after)
    base_id, after_id = base.get("identity"), post.get("identity")
    if not isinstance(base_id, Mapping) or not isinstance(after_id, Mapping):
        raise ValueError("both inputs must be attempt metric projections or evidence mappings")
    base_key = (base_id.get("run_id"), base_id.get("run_attempt"))
    after_key = (after_id.get("run_id"), after_id.get("run_attempt"))
    if base_key == after_key:
        raise ValueError("baseline and after must be distinct run attempts")

    metric_names = ("queue_wait_seconds", "setup_duration_seconds", "runner_duration_seconds",
                    "merge_to_acceptance_seconds", "backlog_age_seconds", "backlog_pending_count",
                    "retry_count", "release_slot_occupancy_snapshot_ratio",
                    "release_slot_occupancy_slot_seconds")
    changes: dict[str, Any] = {}
    base_metrics, after_metrics = base.get("metrics", {}), post.get("metrics", {})
    for name in metric_names:
        left = base_metrics.get(name, {})
        right = after_metrics.get(name, {})
        if left.get("availability") == "available" and right.get("availability") == "available":
            changes[name] = {"availability": "available", "change_after_minus_baseline":
                             right["value"] - left["value"]}
        else:
            missing = []
            if left.get("availability") != "available":
                missing.append("baseline")
            if right.get("availability") != "available":
                missing.append("after")
            changes[name] = {"availability": "unavailable", "change_after_minus_baseline": None,
                             "missing_from": missing}
    base_groups = base_metrics.get("execution_group_duration_seconds", {})
    after_groups = after_metrics.get("execution_group_duration_seconds", {})
    group_changes: dict[str, Any] = {}
    if isinstance(base_groups, Mapping) and isinstance(after_groups, Mapping):
        for group in sorted(set(base_groups) | set(after_groups)):
            left, right = base_groups.get(group, {}), after_groups.get(group, {})
            if left.get("availability") == "available" and right.get("availability") == "available":
                group_changes[group] = {
                    "availability": "available",
                    "change_after_minus_baseline": right["value"] - left["value"],
                }
            else:
                missing = []
                if left.get("availability") != "available":
                    missing.append("baseline")
                if right.get("availability") != "available":
                    missing.append("after")
                group_changes[group] = {
                    "availability": "unavailable", "change_after_minus_baseline": None,
                    "missing_from": missing,
                }
    base_failures = base_metrics.get("failure_categories", {})
    after_failures = after_metrics.get("failure_categories", {})
    failure_changes: dict[str, Any] = {}
    if (isinstance(base_failures, Mapping) and isinstance(after_failures, Mapping)
            and base_failures.get("availability") == "available"
            and after_failures.get("availability") == "available"):
        before_counts = base_failures.get("value", {})
        after_counts = after_failures.get("value", {})
        for category in sorted(set(before_counts) | set(after_counts)):
            if category in before_counts and category in after_counts:
                failure_changes[category] = after_counts[category] - before_counts[category]
            else:
                failure_changes[category] = None
    else:
        failure_changes = {"availability": "unavailable"}
    first_before = base_metrics.get("first_attempt_success", {})
    first_after = after_metrics.get("first_attempt_success", {})
    first_attempt_outcome = {
        "availability": "available" if first_before.get("availability") == "available"
        and first_after.get("availability") == "available" else "unavailable",
        "baseline": first_before.get("value"), "after": first_after.get("value"),
    }
    return {
        "baseline": base,
        "after": post,
        "comparison": {
            "method": "separate-attempt-observations",
            "pooled_attempts": False,
            "savings_claimed": False,
            "numeric_changes": changes,
            "execution_group_duration_changes": group_changes,
            "failure_category_count_changes": failure_changes,
            "first_attempt_success_change": first_attempt_outcome,
        },
    }
