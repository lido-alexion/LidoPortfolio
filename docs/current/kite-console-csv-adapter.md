# Offline Zerodha Console CSV review adapter

This local adapter accepts the observed UTF-8 CSV header `particulars,posting_date,cost_center,voucher_type,debit,credit,net_balance`. Bank rows may populate both numeric columns: exactly one must be strictly positive and the other must be explicit zero or blank. Malformed, negative, non-finite, malformed-grouped, both-positive, and both-zero values are invalid. Duplicate, extra, or missing columns and malformed row widths reject the input. It does not contact Kite, StoX, a database, or the network. It prints generated CSV row IDs, a source SHA-256 digest, and bounded candidate metadata only; it never emits particulars, cost centers, account numbers, or bank names. Keep the source file in approved restricted storage and do not paste it into tickets.

Run `python3 scripts/kite_console_csv_adapter.py /restricted/local/console.csv` to produce review candidates. Bank Payments and Bank Receipts are ambiguous transfer candidates. A matching Instant Payout description is only a hint. Book Voucher, Journal Entry, and other non-bank voucher rows are excluded from cash-transfer candidates because historical equity settlements and journals are not payout proof. Blank opening/closing balance rows are separately identified and excluded. Candidate posting dates come from `posting_date`; the description's withdrawal request date is never used as a settlement date. No status is inferred.

An operator may supply an explicit masked alias and a local JSON decision map. Example shape:

```json
{
  "csv-row-14": {"type": "payout", "status": "completed", "reference": "operator-confirmed-broker-reference"}
}
```

Run with `--account-id acct-masked --decisions /restricted/local/review.json`. The account alias must be deliberately bound by the operator and use the nonnumeric `acct-` plus letters, underscores, or hyphens form. Every accepted row must have a valid posting date, exactly one valid debit or credit amount, a compatible reviewed direction, completed status explicitly entered by the operator, and a separately confirmed broker reference. `source_row_id` is generated from the CSV physical row position and remains distinct from `reference`. Duplicate broker references invalidate the whole normalized batch. The `normalized_statement` array has the fields accepted by `scripts/kite_payout_evidence.py`, plus `source_row_id`; unresolved candidates remain review-only and are not converted to completed rows.

Any decision for a missing or non-transfer row, or any invalid reviewed row, invalidates the normalized batch; valid decisions cannot mask a malformed decision. Run focused synthetic contracts with `python3 -m unittest scripts/test_kite_console_csv_adapter.py scripts/test_kite_payout_evidence.py`. Synthetic success tests only the mapper and existing arithmetic comparator. It does not prove that any source row is a genuine payout, that the export belongs to the stated account, that a payout settled, that a request date is a settlement date, or that `utilised.payout` has correct/reliable semantics. Historical transfer reconciliation and payout-field validation remain separate evidence tasks.
