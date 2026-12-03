# Kite quantity comparator (#388): synthetic acceptance matrix

This matrix describes the current read-only, operator-selected quantity comparator. It is acceptance evidence for current quantities only. It does not establish historical attribution, settlement, full portfolio acceptance, funds, or execution-gate evidence. Fixtures are synthetic; no live broker or account data is required.

## Identity and quantity rules

- Resolve each broker holding by a valid ISIN to exactly one catalog stock.
- Accept an exact exchange and trading-symbol match. For a canonical NSE stock marked dual listed, accept a BSE alternate only when exactly one active Kite `BrokerInstrument` registry row maps that venue/symbol to the canonical stock. Conflicts fail closed.
- Require supported NSE/BSE venue, positive whole quantity, and zero T1 and used quantities. Missing or nonzero evidence is unsupported, not an assumed zero.
- Reject duplicate broker ISIN rows before aggregation. The comparator must never add duplicate representations together.
- Require both positions buckets to be empty. Nonempty positions make lifecycle interpretation ambiguous and stop comparison.
- Count local-only and broker-only identities separately; equality requires no quantity mismatches and no one-sided identities. No lifecycle adjustment or duplicate compensation is inferred.

## Acceptance cases

| Case | Synthetic setup | Expected result | Existing evidence |
|---|---|---|---|
| Same-venue identity | Unique catalog ISIN; broker exchange and symbol exactly match | Compare quantities; match only if equal | `test_operator_selected_pair_reports_only_sanitized_current_quantity_counts` |
| Dual-list alternate | Canonical NSE stock marked dual listed; one exact active BSE registry row; broker BSE symbol matches it | Resolve once to canonical stock and compare | `test_dual_listed_alternate_venue_requires_exact_active_registry_mapping` |
| Mapping conflicts | Duplicate ISIN catalog rows, registry symbol mapped to another stock or multiple stocks, or conflicting canonical venue/symbol | Fail closed; no comparison counts | `test_catalog_duplicate_isin_fails_closed`, `test_dual_listed_alternate_registry_conflict_fails_closed`, `test_alternate_venue_duplicate_registry_symbol_across_stocks_fails_closed`, `test_alternate_venue_conflicting_canonical_symbol_fails_closed`, `test_known_isin_with_conflicting_broker_symbol_fails_closed` |
| Lifecycle ambiguity | Net or day positions contain any row | Fail at positions validation; no counts | `test_nonempty_position_bucket_fails_closed_without_comparison_counts` |
| Missing evidence | Broker row lacks required ISIN, exchange, symbol, quantity, T1, or used quantity | Fail closed; no counts | `test_incomplete_broker_rows_fail_closed` |
| Unsupported lifecycle quantities | Nonzero T1/used quantity, zero broker quantity, fractional/negative quantity, or unsupported venue | Fail closed | `test_used_quantity_fails_closed_as_unsettled_or_used_source_evidence`, `test_broker_zero_quantity_is_rejected`, `test_fractional_and_negative_quantities_are_rejected`, `test_unsupported_broker_exchange_is_rejected` |
| No double counting | Duplicate broker holding rows carry the same ISIN, even if symbols/venues differ | Fail closed before mapping or quantity aggregation; no counts | Added synthetic regression in this change |
| One-sided identities | Valid local-only or broker-only holding | Completed comparison, unequal, reported as aggregate count only | `test_empty_local_rows_compare_as_empty_set`, `test_zero_only_local_holdings_compare_as_empty_set` |
| Empty sets | No positive local rows and no broker rows | Completed equal comparison with all counts zero | `test_both_empty_holding_sets_match_without_false_positive` |
| Concurrent source changes | Holdings, identity catalog, registry, or selected session changes during capture | Fail closed without comparison counts | `test_local_holdings_change_during_provider_reads_fails_closed`, `test_catalog_change_during_capture_fails_closed`, `test_catalog_addition_during_capture_fails_closed`, `test_connection_replacement_on_same_primary_key_fails_closed` |

## Authoritative mapping input still needed

The comparator must not invent an NSE↔BSE or broker-symbol relationship. For a dual-listed alternative, the decision input is an authoritative, current Kite instrument-master row with exchange and trading symbol, joined to one canonical StoX stock by matching ISIN, plus the current catalog dual-listed flag. The active `BrokerInstrument` row must be unambiguous and point to that same stock. A product owner or data steward must supply/approve this mapping source and refresh/provenance policy before any real-account acceptance; synthetic fixtures prove behavior only and do not establish a real symbol mapping.

No pricing catalogue or authentication scope is changed by this matrix.
