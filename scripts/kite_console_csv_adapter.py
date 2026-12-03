#!/usr/bin/env python3
"""Offline, review-only adapter for Zerodha Console ledger CSV exports.

Only row numbers and allowlisted metadata are emitted. Source particulars and
bank/account details are never copied to output. No network or database use.
"""
import argparse
import csv
import io
import json
import re
import sys
import hashlib
from decimal import Decimal, InvalidOperation
from pathlib import Path

REQUIRED = {"particulars", "posting_date", "cost_center", "voucher_type",
            "debit", "credit", "net_balance"}
PAYOUT_HINT = re.compile(
    r"^Instant Payout of (?P<amount>[0-9]+(?:\.[0-9]+)?)/- to .+? "
    r"as per withdrawal request made on (?P<request_date>\d{4}-\d{2}-\d{2}) "
    r"with reference number (?P<reference>[A-Za-z0-9_-]+)$", re.IGNORECASE)
OPENING_CLOSING = re.compile(r"\b(opening|closing)\b", re.IGNORECASE)


def _decimal(text):
    if text is None or not str(text).strip():
        return Decimal(0)
    raw = str(text).strip()
    # Commas are permitted only as conventional three-digit grouping.
    if not re.fullmatch(r"(?:[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+)(?:\.[0-9]+)?", raw):
        return None
    try:
        value = Decimal(raw.replace(",", ""))
        if not value.is_finite() or value < 0:
            return None
        return value
    except (InvalidOperation, ValueError):
        return None


def _valid_date(value):
    if not isinstance(value, str) or not re.fullmatch(r"\d{4}-\d{2}-\d{2}", value):
        return False
    try:
        from datetime import date
        return date.fromisoformat(value).isoformat() == value
    except ValueError:
        return False


def adapt(csv_text, account_id=None, decisions=None):
    """Return masked review candidates and any explicitly approved comparison rows.

    decisions map generated source_row_id to {type, status, reference}. The
    operator must explicitly bind account_id. Posting date is the only date
    emitted as a candidate; request dates are never used for comparison.
    """
    if decisions is None:
        decisions = {}
    if not isinstance(decisions, dict):
        raise ValueError("decisions must be a JSON object")
    reader = csv.DictReader(io.StringIO(csv_text, newline=""), strict=True)
    if not reader.fieldnames or len(reader.fieldnames) != len(REQUIRED) or set(reader.fieldnames) != REQUIRED:
        raise ValueError("unsupported Console CSV header")
    source_digest = hashlib.sha256(csv_text.encode("utf-8")).hexdigest()
    # Keep the output alias visibly synthetic and non-numeric so an operator
    # cannot accidentally pass a full broker/account number to this CLI.
    bound_account = account_id.strip() if isinstance(account_id, str) and re.fullmatch(
        r"acct-[A-Za-z_-]{1,24}", account_id.strip()) else ""
    candidates, normalized, issues = [], [], []
    seen_rows = set()
    for number, raw in enumerate(reader, start=2):
        row_id = f"csv-row-{number}"
        if None in raw or any(value is None for value in raw.values()):
            raise ValueError("malformed CSV row shape")
        seen_rows.add(row_id)
        voucher = (raw.get("voucher_type") or "").strip()
        particulars = raw.get("particulars") or ""
        debit, credit = _decimal(raw.get("debit")), _decimal(raw.get("credit"))
        posting_date = (raw.get("posting_date") or "").strip()
        is_open_close = not voucher and bool(OPENING_CLOSING.search(particulars))
        if is_open_close:
            candidates.append({"source_row_id": row_id, "classification": "opening_or_closing_balance",
                               "review_required": True, "cash_transfer_candidate": False,
                               "reason": "balance_row_excluded"})
            continue
        # Bank voucher rows are candidates only; text heuristics are hints, not proof.
        transfer_voucher = voucher in ("Bank Payments", "Bank Receipts")
        if not transfer_voucher:
            candidates.append({"source_row_id": row_id, "classification": "non_transfer_ledger_row",
                               "voucher_type": voucher or "blank", "review_required": True,
                               "cash_transfer_candidate": False,
                               "reason": "equity_settlement_or_journal_not_transfer_proof"})
            continue
        match = PAYOUT_HINT.fullmatch(particulars.strip())
        valid_money = debit is not None and credit is not None and ((debit > 0) != (credit > 0))
        amount = debit if valid_money and debit > 0 else credit if valid_money else None
        direction = "debit" if valid_money and debit > 0 else "credit" if valid_money else "unknown"
        classification = "possible_payout_pattern" if match and voucher == "Bank Payments" else "ambiguous_bank_transfer"
        candidate = {"source_row_id": row_id, "classification": classification,
                     "voucher_type": voucher, "direction": direction if valid_money else "unknown",
                     "amount": str(amount) if valid_money else None,
                     "posting_date": posting_date if _valid_date(posting_date) else None,
                     "request_date_present": bool(match),
                     "reference_present": bool(match),
                     "review_required": True, "cash_transfer_candidate": True,
                     "reason": "operator_must_confirm_transfer_identity_direction_date_and_status"}
        candidates.append(candidate)
        if row_id not in decisions:
            continue
        decision = decisions[row_id]
        if not isinstance(decision, dict):
            issues.append("invalid_operator_decision")
            continue
        kind = decision.get("type")
        status = decision.get("status")
        ref = decision.get("reference")
        if not bound_account:
            issues.append("explicit_account_binding_required")
            continue
        if not valid_money or not _valid_date(posting_date):
            issues.append("missing_or_invalid_posting_date_or_amount:" + row_id)
            continue
        if kind not in ("payout", "payout_reversal") or status != "completed" or not isinstance(ref, str) or not ref.strip():
            issues.append("operator_review_incomplete:" + row_id)
            continue
        expected = "debit" if kind == "payout" else "credit"
        if direction != expected:
            issues.append("operator_direction_conflict:" + row_id)
            continue
        # The comparator's reference is operator-confirmed broker reference,
        # distinct from our generated CSV source row identifier.
        signed = -amount if kind == "payout" else amount
        normalized.append({"source_row_id": row_id, "account_id": bound_account,
                           "date": posting_date, "type": kind,
                           "amount": str(signed), "status": status, "reference": ref.strip()})
    for decision_row_id in decisions:
        if not isinstance(decision_row_id, str) or decision_row_id not in seen_rows:
            issues.append("decision_for_nonexistent_row")
            continue
        candidate = next((item for item in candidates if item["source_row_id"] == decision_row_id), None)
        if candidate is None or not candidate.get("cash_transfer_candidate"):
            issues.append("decision_for_non_transfer_row")
    refs = [row["reference"] for row in normalized]
    if len(refs) != len(set(refs)):
        issues.append("duplicate_or_ambiguous_broker_reference")
        normalized = []
    if issues:
        normalized = []
    # Do not disclose whether a description pattern matched by returning source text;
    # the bounded boolean metadata above is sufficient for review.
    return {"status": "review_only", "supported": False, "account_bound": bool(bound_account),
            "source_sha256": source_digest,
            "candidates": candidates, "normalized_statement": normalized,
            "issues": sorted(set(issues)),
            "claim_limit": "historical reconciliation candidates only; not genuine broker proof or payout-field validation"}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("csv", type=Path)
    parser.add_argument("--account-id", help="explicit stable masked account alias")
    parser.add_argument("--decisions", type=Path, help="operator-reviewed JSON mapping")
    args = parser.parse_args()
    try:
        decisions = json.loads(args.decisions.read_text(encoding="utf-8")) if args.decisions else {}
        if not isinstance(decisions, dict):
            raise ValueError("decisions must be a JSON object")
        result = adapt(args.csv.read_text(encoding="utf-8-sig"), args.account_id, decisions)
        print(json.dumps(result, indent=2, sort_keys=True))
        return 0 if not result["issues"] else 1
    except (OSError, UnicodeError, json.JSONDecodeError, ValueError, csv.Error):
        # Input text and exception details may contain private particulars: never echo.
        print(json.dumps({"status": "review_only", "supported": False,
                          "error": "input_unreadable_or_unsupported"}), file=sys.stderr)
        return 2


if __name__ == "__main__":
    raise SystemExit(main())
