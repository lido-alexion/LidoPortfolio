import csv
import io
import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))
from kite_console_csv_adapter import adapt
from kite_payout_evidence import compare


HEADER = ["particulars", "posting_date", "cost_center", "voucher_type", "debit", "credit", "net_balance"]
PAYOUT = "Instant Payout of 100.00/- to BANK XXXX A/C number as per withdrawal request made on 2026-04-02 with reference number REF123"


def fixture(rows):
    output = io.StringIO()
    writer = csv.writer(output)
    writer.writerow(HEADER)
    writer.writerows(rows)
    return output.getvalue()


class KiteConsoleCsvAdapterTest(unittest.TestCase):
    def test_mixed_historical_rows_only_offer_bank_vouchers_as_candidates(self):
        source = fixture([
            ("CNC sale settlement", "2026-04-01", "", "Book Voucher", "", "500", "500"),
            ("journal", "2026-04-02", "", "Journal Entry", "20", "", "480"),
            (PAYOUT, "2026-04-03", "", "Bank Payments", "100", "0", "380"),
            ("bank credit", "2026-04-03", "", "Bank Receipts", "0", "50", "430"),
        ])
        result = adapt(source)
        self.assertEqual(4, len(result["candidates"]))
        self.assertEqual("non_transfer_ledger_row", result["candidates"][0]["classification"])
        self.assertFalse(result["candidates"][0]["cash_transfer_candidate"])
        self.assertEqual("possible_payout_pattern", result["candidates"][2]["classification"])
        self.assertEqual([], result["normalized_statement"])
        rendered = str(result)
        self.assertNotIn("BANK XXXX", rendered)
        self.assertNotIn("A/C number", rendered)
        self.assertNotIn("REF123", rendered)

    def test_duplicate_and_ambiguous_transfers_fail_closed(self):
        source = fixture([(PAYOUT, "2026-04-03", "", "Bank Payments", "100", "0", "1"),
                          (PAYOUT, "2026-04-03", "", "Bank Payments", "100", "0", "2"),
                          ("payment", "2026-04-03", "", "Bank Payments", "25", "0", "3")])
        decisions = {"csv-row-2": {"type": "payout", "status": "completed", "reference": "same-ref"},
                     "csv-row-3": {"type": "payout", "status": "completed", "reference": "same-ref"},
                     "csv-row-4": {"type": "payout", "status": "completed", "reference": "other"}}
        result = adapt(source, "acct-masked", decisions)
        self.assertIn("duplicate_or_ambiguous_broker_reference", result["issues"])
        self.assertEqual([], result["normalized_statement"])
        self.assertEqual("ambiguous_bank_transfer", result["candidates"][2]["classification"])

    def test_missing_date_or_amount_cannot_be_normalized(self):
        source = fixture([(PAYOUT, "", "", "Bank Payments", "", "", "0"),
                          (PAYOUT, "2026-04-03", "", "Bank Payments", "bad", "", "0")])
        decisions = {f"csv-row-{n}": {"type": "payout", "status": "completed", "reference": f"ref-{n}"}
                     for n in (2, 3)}
        result = adapt(source, "acct-masked", decisions)
        self.assertEqual([], result["normalized_statement"])
        self.assertEqual(2, sum(issue.startswith("missing_or_invalid_posting_date_or_amount:")
                                for issue in result["issues"]))

    def test_reversal_requires_explicit_review_and_maps_positive_credit(self):
        source = fixture([("reversal", "2026-04-04", "", "Bank Receipts", "0", "100", "100")])
        result = adapt(source, "acct-masked", {"csv-row-2": {
            "type": "payout_reversal", "status": "completed", "reference": "broker-ref-2"}})
        self.assertEqual("ambiguous_bank_transfer", result["candidates"][0]["classification"])
        self.assertEqual("100", result["normalized_statement"][0]["amount"])
        self.assertEqual("broker-ref-2", result["normalized_statement"][0]["reference"])

    def test_opening_closing_rows_excluded(self):
        result = adapt(fixture([("Opening Balance", "", "", "", "", "", "100"),
                               ("Closing Balance", "", "", "", "", "", "80")]))
        self.assertEqual(["opening_or_closing_balance", "opening_or_closing_balance"],
                         [c["classification"] for c in result["candidates"]])
        self.assertTrue(all(not c["cash_transfer_candidate"] for c in result["candidates"]))

    def test_account_binding_is_explicit_and_source_id_is_not_broker_reference(self):
        source = fixture([(PAYOUT, "2026-04-03", "", "Bank Payments", "100", "0", "1")])
        decision = {"csv-row-2": {"type": "payout", "status": "completed", "reference": "broker-ref"}}
        unbound = adapt(source, decisions=decision)
        self.assertIn("explicit_account_binding_required", unbound["issues"])
        self.assertEqual([], unbound["normalized_statement"])
        numeric_account = adapt(source, "12345678", decision)
        self.assertIn("explicit_account_binding_required", numeric_account["issues"])
        self.assertNotIn("12345678", str(numeric_account))
        bound = adapt(source, "acct-masked", decision)
        self.assertEqual("broker-ref", bound["normalized_statement"][0]["reference"])
        self.assertNotEqual("csv-row-2", bound["normalized_statement"][0]["reference"])

    def test_no_overlap_with_snapshot_does_not_create_comparison_evidence(self):
        source = fixture([(PAYOUT, "2026-04-03", "", "Bank Payments", "100", "0", "1")])
        normalized = adapt(source, "acct-masked", {"csv-row-2": {
            "type": "payout", "status": "completed", "reference": "broker-ref"}})["normalized_statement"]
        snapshot = [{"account_id": "acct-masked", "date": "2026-04-04",
                     "captured_at": "2026-04-04T23:45:00+05:30", "capture_id": "capture",
                     "complete": True, "payin": "0", "payout": "100"}]
        comparison = compare(normalized, snapshot)
        self.assertFalse(comparison["comparison_pass"])
        self.assertIn("incomplete_date_coverage", comparison["issues"])
        self.assertEqual([], comparison["comparisons"])

    def test_request_date_is_never_emitted_as_settlement_date_or_completed_status(self):
        candidate = adapt(fixture([(PAYOUT, "2026-04-03", "", "Bank Payments", "100", "", "1")]))["candidates"][0]
        self.assertEqual("2026-04-03", candidate["posting_date"])
        self.assertNotIn("date", candidate)
        self.assertNotIn("status", candidate)
        self.assertNotEqual("2026-04-02", candidate["posting_date"])

    def test_actual_dual_numeric_zero_shape_normalizes_payment_and_receipt(self):
        source = fixture([("payment", "2026-04-03", "", "Bank Payments", "100", "0", "1"),
                          ("receipt", "2026-04-04", "", "Bank Receipts", "0", "25", "26")])
        decisions = {"csv-row-2": {"type": "payout", "status": "completed", "reference": "pay-ref"},
                     "csv-row-3": {"type": "payout_reversal", "status": "completed", "reference": "receipt-ref"}}
        result = adapt(source, "acct-owner", decisions)
        self.assertEqual([], result["issues"])
        self.assertEqual(["-100", "25"], [r["amount"] for r in result["normalized_statement"]])
        self.assertEqual(64, len(result["source_sha256"]))

    def test_bad_amounts_and_malformed_grouping_are_rejected(self):
        values = [("-1", "0"), ("NaN", "0"), ("1e2", "0"), ("1,00", "0"),
                  ("10", "2"), ("0", "0"), ("bad", "0")]
        source = fixture([(f"payment-{i}", "2026-04-03", "", "Bank Payments", debit, credit, "1")
                          for i, (debit, credit) in enumerate(values)])
        result = adapt(source)
        self.assertTrue(all(row["direction"] == "unknown" and row["amount"] is None
                            for row in result["candidates"]))

    def test_invalid_decision_or_nonexistent_row_clears_valid_rows(self):
        source = fixture([("payment", "2026-04-03", "", "Bank Payments", "10", "0", "1")])
        good = {"type": "payout", "status": "completed", "reference": "ok"}
        result = adapt(source, "acct-owner", {"csv-row-2": good, "csv-row-99": good})
        self.assertIn("decision_for_nonexistent_row", result["issues"])
        self.assertEqual([], result["normalized_statement"])

    def test_explicit_null_decision_invalidates_entire_batch(self):
        source = fixture([("payment", "2026-04-03", "", "Bank Payments", "10", "0", "1"),
                          ("payment", "2026-04-03", "", "Bank Payments", "25", "0", "1")])
        good = {"type": "payout", "status": "completed", "reference": "ok"}
        result = adapt(source, "acct-owner", {"csv-row-2": good, "csv-row-3": None})
        self.assertIn("invalid_operator_decision", result["issues"])
        self.assertEqual([], result["normalized_statement"])
        for invalid in ([], False, "", 0):
            with self.assertRaises(ValueError):
                adapt(source, "acct-owner", invalid)

    def test_duplicate_extra_and_missing_headers_fail_closed(self):
        valid = fixture([])
        for header in (HEADER + ["debit"], HEADER[:-1], ["x" for x in HEADER]):
            with self.assertRaises(ValueError):
                adapt(",".join(header) + "\n")
        with self.assertRaises(ValueError):
            adapt(valid + "too,many,columns,here,now,yes,indeed,extra\n")


if __name__ == "__main__":
    unittest.main()
