import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

from kite_payout_evidence import compare


class KitePayoutEvidenceTest(unittest.TestCase):
    def setUp(self):
        self.statement = [{"account_id": "acct-a", "date": "2026-11-24", "type": "payout",
                           "amount": "-125.5000", "status": "completed", "reference": "row-1"}]
        self.snapshots = [{"account_id": "acct-a", "date": "2026-11-24", "captured_at": "2026-11-24T23:45:00+05:30",
                           "capture_id": "capture-1", "complete": True, "payin": "0", "payout": "125.5000"}]

    def test_matching_inputs_are_comparison_only(self):
        result = compare(self.statement, self.snapshots)
        self.assertTrue(result["comparison_pass"])
        self.assertEqual("comparison_only", result["status"])
        self.assertFalse(result["supported"])
        self.assertEqual("125.5000", result["comparisons"][0]["statement_net_payout"])

    def test_invalid_statement_date_and_snapshot_date_fail_closed(self):
        statement = [dict(self.statement[0], date="2026-02-30")]
        snapshot = [dict(self.snapshots[0], date="not-a-date")]
        result = compare(statement, snapshot)
        self.assertFalse(result["comparison_pass"])
        self.assertIn("invalid_statement_date", result["issues"])
        self.assertIn("invalid_snapshot_date", result["issues"])

    def test_invalid_missing_or_naive_timestamp_fails_closed(self):
        for timestamp in (None, "", "yesterday", "2026-11-24T23:45:00"):
            with self.subTest(timestamp=timestamp):
                result = compare(self.statement, [dict(self.snapshots[0], captured_at=timestamp)])
                self.assertFalse(result["comparison_pass"])
                self.assertTrue(any(issue.startswith("invalid_snapshot_timestamp:") for issue in result["issues"]))

    def test_capture_before_trading_date_fails_closed(self):
        result = compare(self.statement, [dict(self.snapshots[0], captured_at="2026-11-24T00:15:00+14:00")])
        self.assertIn("snapshot_timestamp_before_trading_date:2026-11-24", result["issues"])
        self.assertFalse(result["comparison_pass"])

    def test_latest_snapshot_uses_timezone_aware_instant(self):
        earlier = dict(self.snapshots[0], captured_at="2026-11-24T18:00:00Z", payout="100", capture_id="early")
        later = dict(self.snapshots[0], captured_at="2026-11-24T23:50:00+05:30", payout="125.50", capture_id="late")
        result = compare(self.statement, [later, earlier])
        self.assertEqual("125.5000", result["comparisons"][0]["snapshot_gross_payout"])

    def test_malformed_statement_amount_never_raises(self):
        for value in ("bad", "NaN", "Infinity", None, "1e1000000"):
            with self.subTest(value=value):
                result = compare([dict(self.statement[0], amount=value)], self.snapshots)
                self.assertIn("invalid_statement_amount", result["issues"])
                self.assertFalse(result["comparison_pass"])

    def test_nonzero_subprecision_amount_is_rejected(self):
        for value in ("0.00001", "-0.00001"):
            with self.subTest(value=value):
                result = compare([dict(self.statement[0], amount=value)], self.snapshots)
                self.assertIn("invalid_statement_amount", result["issues"])
                self.assertFalse(result["comparison_pass"])

    def test_trading_date_uses_kolkata_timezone(self):
        before_in_kolkata = "2026-11-24T00:15:00+14:00"
        result = compare(self.statement, [dict(self.snapshots[0], captured_at=before_in_kolkata)])
        self.assertIn("snapshot_timestamp_before_trading_date:2026-11-24", result["issues"])
        self.assertFalse(result["comparison_pass"])

    def test_extreme_aggregate_is_reported_as_invalid(self):
        rows = [dict(self.statement[0], amount="-999999999999999999999999.0000", reference=f"huge-{index}")
                for index in range(11)]
        result = compare(rows, self.snapshots)
        self.assertIn("invalid_statement_aggregate:2026-11-24", result["issues"])
        self.assertFalse(result["comparison_pass"])

    def test_missing_and_duplicate_source_identifiers_fail_closed(self):
        missing = compare([dict(self.statement[0], reference="")], [dict(self.snapshots[0], capture_id="")])
        self.assertIn("missing_statement_reference", missing["issues"])
        self.assertIn("missing_snapshot_capture_id", missing["issues"])
        duplicate = compare(self.statement + [dict(self.statement[0], amount="-1", reference="row-1")],
                            self.snapshots + [dict(self.snapshots[0], capture_id="capture-1")])
        self.assertIn("duplicate_statement_reference", duplicate["issues"])
        self.assertIn("duplicate_snapshot_capture_id", duplicate["issues"])

    def test_full_date_coverage_required(self):
        extra = dict(self.snapshots[0], date="2026-11-25", capture_id="capture-2")
        result = compare(self.statement, self.snapshots + [extra])
        self.assertIn("incomplete_date_coverage", result["issues"])
        self.assertFalse(result["comparison_pass"])

    def test_gross_snapshot_is_compared_with_statement_net_arithmetic(self):
        reversal = dict(self.statement[0], type="payout_reversal", amount="100", reference="row-2")
        result = compare(self.statement + [reversal], self.snapshots)
        self.assertEqual("25.5000", result["comparisons"][0]["statement_net_payout"])
        self.assertFalse(result["comparisons"][0]["match"])
        self.assertFalse(result["comparisons"][0]["comparable"])
        self.assertIn("reversal_net_not_comparable_to_gross_payout:2026-11-24", result["issues"])
        self.assertIn("payout field semantics", result["claim_limit"])

    def test_reversal_arithmetic_cannot_claim_gross_match(self):
        reversal = dict(self.statement[0], type="payout_reversal", amount="100", reference="row-2")
        snapshot = dict(self.snapshots[0], payout="25.5000")
        result = compare(self.statement + [reversal], [snapshot])
        comparison = result["comparisons"][0]
        self.assertEqual("25.5000", comparison["statement_net_payout"])
        self.assertEqual("25.5000", comparison["snapshot_gross_payout"])
        self.assertIsNone(comparison["match"])
        self.assertFalse(comparison["comparable"])
        self.assertFalse(result["comparison_pass"])

    def test_cli_exits_nonzero_when_comparison_fails(self):
        with tempfile.TemporaryDirectory() as directory:
            statement_path = Path(directory) / "statement.json"
            snapshots_path = Path(directory) / "snapshots.json"
            statement_path.write_text(json.dumps(self.statement), encoding="utf-8")
            snapshots_path.write_text(json.dumps([dict(self.snapshots[0], payout="999")]), encoding="utf-8")
            result = subprocess.run([sys.executable, str(Path(__file__).with_name("kite_payout_evidence.py")),
                                     str(statement_path), str(snapshots_path)], capture_output=True, text=True)
            self.assertEqual(1, result.returncode)
            self.assertFalse(json.loads(result.stdout)["comparison_pass"])

    def test_invalid_shapes_empty_and_incomplete_rows_fail_closed(self):
        self.assertIn("empty_or_incomplete_input", compare([], self.snapshots)["issues"])
        malformed = compare(["not an object"], self.snapshots)
        self.assertIn("invalid_row_shape", malformed["issues"])
        self.assertFalse(malformed["comparison_pass"])
        self.assertIn("incomplete_snapshot:2026-11-24",
                      compare(self.statement, [dict(self.snapshots[0], complete=False)])["issues"])

    def test_account_mismatch_and_duplicate_capture_time_fail_closed(self):
        mismatch = compare(self.statement, [dict(self.snapshots[0], account_id="acct-b")])
        self.assertIn("account_mismatch_or_missing", mismatch["issues"])
        tied = compare(self.statement, self.snapshots + [dict(self.snapshots[0], capture_id="capture-2")])
        self.assertIn("ambiguous_snapshot_capture:2026-11-24", tied["issues"])

    def test_evidence_key_is_repeatable(self):
        self.assertEqual(compare(self.statement, self.snapshots)["evidence_key"],
                         compare(self.statement, self.snapshots)["evidence_key"])


if __name__ == "__main__":
    unittest.main()
