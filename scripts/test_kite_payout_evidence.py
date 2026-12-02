import unittest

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
        result = compare(self.statement, [dict(self.snapshots[0], captured_at="2026-11-23T23:59:00-05:00")])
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
        self.assertIn("payout field semantics", result["claim_limit"])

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
