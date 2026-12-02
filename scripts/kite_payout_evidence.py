#!/usr/bin/env python3
"""Offline comparison of normalized owner-supplied Kite payout evidence.

This tool reads local JSON only. It does not connect to Kite, StoX, or a database.
"""
import argparse
import hashlib
import json
import re
import sys
from collections import defaultdict
from datetime import date, datetime
from decimal import Decimal, InvalidOperation, ROUND_HALF_EVEN
from pathlib import Path
from zoneinfo import ZoneInfo


TRADING_TZ = ZoneInfo("Asia/Kolkata")


def amount(value):
    """Parse a finite, nonnegative decimal without leaking Decimal exceptions."""
    try:
        result = Decimal(str(value))
        if not result.is_finite() or result < 0:
            raise ValueError
        if result != 0 and result.adjusted() > 24:
            raise ValueError
        rounded = result.quantize(Decimal("0.0001"), rounding=ROUND_HALF_EVEN)
        if result != 0 and rounded == 0:
            raise ValueError
        return rounded
    except (InvalidOperation, ValueError, TypeError, OverflowError):
        raise ValueError("amount must be a finite nonnegative decimal") from None


def valid_date(value):
    if not isinstance(value, str) or not re.fullmatch(r"\d{4}-\d{2}-\d{2}", value):
        raise ValueError("date must use YYYY-MM-DD")
    try:
        return date.fromisoformat(value)
    except ValueError:
        raise ValueError("date must be a real calendar date") from None


def valid_timestamp(value):
    if not isinstance(value, str):
        raise ValueError("captured_at must be an ISO-8601 timestamp with timezone")
    try:
        parsed = datetime.fromisoformat(value.replace("Z", "+00:00"))
    except ValueError:
        raise ValueError("captured_at must be an ISO-8601 timestamp with timezone") from None
    if parsed.tzinfo is None or parsed.utcoffset() is None:
        raise ValueError("captured_at must include a UTC offset")
    return parsed


def compare(statement, snapshots):
    """Compare fully validated normalized rows; never infer rollout readiness."""
    issues = set()
    if not isinstance(statement, list) or not isinstance(snapshots, list):
        statement = statement if isinstance(statement, list) else []
        snapshots = snapshots if isinstance(snapshots, list) else []
        issues.add("invalid_input_shape")
    if not statement or not snapshots:
        issues.add("empty_or_incomplete_input")
    if any(not isinstance(row, dict) for row in statement + snapshots):
        issues.add("invalid_row_shape")
    statement = [row for row in statement if isinstance(row, dict)]
    snapshots = [row for row in snapshots if isinstance(row, dict)]

    account_ids = set()
    for row in statement + snapshots:
        account = row.get("account_id")
        if not isinstance(account, str) or not account.strip():
            issues.add("account_mismatch_or_missing")
        else:
            account_ids.add(account.strip())
    if len(account_ids) != 1:
        issues.add("account_mismatch_or_missing")

    by_date = defaultdict(lambda: Decimal("0.0000"))
    reversal_dates = set()
    statement_dates = set()
    statement_refs = []
    for row in statement:
        ref = row.get("reference")
        if not isinstance(ref, str) or not ref.strip():
            issues.add("missing_statement_reference")
        else:
            statement_refs.append(ref.strip())
        try:
            day = valid_date(row.get("date"))
        except ValueError:
            issues.add("invalid_statement_date")
            continue
        statement_dates.add(day.isoformat())
        kind = row.get("type")
        if kind not in ("payout", "payout_reversal"):
            issues.add("invalid_statement_type")
            continue
        if row.get("status") != "completed":
            issues.add("nonfinal_statement_row")
            continue
        raw = row.get("amount")
        try:
            signed = Decimal(str(raw))
            if not signed.is_finite() or signed == 0:
                raise ValueError
            value = amount(signed.copy_abs())
        except (InvalidOperation, ValueError, TypeError, OverflowError):
            issues.add("invalid_statement_amount")
            continue
        expected_sign = -1 if kind == "payout" else 1
        if (1 if signed > 0 else -1) != expected_sign:
            issues.add("statement_sign_mismatch")
            continue
        # This is only arithmetic over owner-mapped statement rows. It makes no
        # claim about broker payout-field timing or reversal semantics.
        try:
            by_date[day.isoformat()] += value if kind == "payout" else -value
            if by_date[day.isoformat()] != 0 and by_date[day.isoformat()].adjusted() > 24:
                issues.add("invalid_statement_aggregate:" + day.isoformat())
        except (InvalidOperation, OverflowError):
            issues.add("invalid_statement_aggregate:" + day.isoformat())
        if kind == "payout_reversal":
            reversal_dates.add(day.isoformat())
    if len(statement_refs) != len(set(statement_refs)):
        issues.add("duplicate_statement_reference")

    snapshots_by_date = defaultdict(list)
    capture_ids = []
    for row in snapshots:
        capture_id = row.get("capture_id")
        if not isinstance(capture_id, str) or not capture_id.strip():
            issues.add("missing_snapshot_capture_id")
        else:
            capture_ids.append(capture_id.strip())
        try:
            day = valid_date(row.get("date"))
        except ValueError:
            issues.add("invalid_snapshot_date")
            continue
        try:
            captured_at = valid_timestamp(row.get("captured_at"))
            if captured_at.astimezone(TRADING_TZ).date() < day:
                issues.add("snapshot_timestamp_before_trading_date:" + day.isoformat())
        except ValueError:
            captured_at = None
            issues.add("invalid_snapshot_timestamp:" + day.isoformat())
        if row.get("complete") is not True:
            issues.add("incomplete_snapshot:" + day.isoformat())
        try:
            payout = amount(row.get("payout"))
            amount(row.get("payin"))
        except ValueError:
            issues.add("invalid_snapshot_amount:" + day.isoformat())
            payout = None
        snapshots_by_date[day.isoformat()].append((captured_at, row, payout))
    if len(capture_ids) != len(set(capture_ids)):
        issues.add("duplicate_snapshot_capture_id")

    snapshot_dates = set(snapshots_by_date)
    if statement_dates != snapshot_dates:
        issues.add("incomplete_date_coverage")
    overlap = sorted(statement_dates & snapshot_dates)
    results = []
    for day in overlap:
        candidates = snapshots_by_date[day]
        if any(item[0] is None for item in candidates):
            continue
        # Compare instants, not timestamp strings: offsets can differ.
        latest_time = max(item[0].timestamp() for item in candidates)
        latest = [item for item in candidates if item[0].timestamp() == latest_time]
        if len(latest) != 1:
            issues.add("ambiguous_snapshot_capture:" + day)
            continue
        _, snap, payout = latest[0]
        if payout is None:
            continue
        statement_net = by_date[day]
        has_reversal = day in reversal_dates
        if has_reversal:
            issues.add("reversal_net_not_comparable_to_gross_payout:" + day)
        results.append({"date": day, "statement_net_payout": str(statement_net),
                        "snapshot_gross_payout": str(payout),
                        "comparable": not has_reversal,
                        "match": None if has_reversal else statement_net == payout})

    if not overlap:
        issues.add("no_overlapping_dates")
    canonical = json.dumps({"statement": statement, "snapshots": snapshots}, sort_keys=True,
                           separators=(",", ":"), ensure_ascii=False)
    status = "comparison_only"
    comparison_pass = not issues and bool(results) and all(row["match"] is True for row in results)
    return {"evidence_key": hashlib.sha256(canonical.encode()).hexdigest(),
            "status": status,
            "account_match": len(account_ids) == 1 and "account_mismatch_or_missing" not in issues,
            "overlap_dates": overlap, "comparisons": results,
            "issues": sorted(issues), "comparison_pass": comparison_pass,
            "supported": False,
            "claim_limit": "comparison only; does not establish transfer, bank settlement, payout field semantics, or rollout readiness"}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("statement", type=Path, help="normalized Console statement JSON")
    parser.add_argument("snapshots", type=Path, help="normalized captured funds snapshots JSON")
    args = parser.parse_args()
    try:
        statement = json.loads(args.statement.read_text(encoding="utf-8"))
        snapshots = json.loads(args.snapshots.read_text(encoding="utf-8"))
        if not isinstance(statement, list) or not isinstance(snapshots, list):
            raise ValueError("both files must contain JSON arrays")
        report = compare(statement, snapshots)
        print(json.dumps(report, indent=2, sort_keys=True))
        return 0 if report["comparison_pass"] else 1
    except (OSError, json.JSONDecodeError, ValueError) as error:
        print(json.dumps({"status": "comparison_only", "supported": False, "error": str(error)}), file=sys.stderr)
        return 2
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
