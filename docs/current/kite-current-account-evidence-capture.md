# Kite current account evidence capture

`php artisan stox:kite-current-account-evidence USER_ID` performs a bounded, read-only operator capture using the stored usable Kite session for that user. It calls only the official HTTPS `api.kite.trade` endpoints `GET /user/profile`, `GET /portfolio/holdings`, and `GET /portfolio/positions`, with redirects disabled. The profile identity is checked before and after the portfolio reads against the caller-selected stored `broker_user_id`; owner, connection, account, token and valid session timestamps must match at the initial, intermediate and final checks. Observations exceeding 35 seconds or with a reversed wall-clock interval are rejected. The command fails closed on request/status/shape/identity/session errors.

Output contains only pass/fail, UTC observation timestamps, bounded elapsed duration and row counts, explicit `empty` versus `observed` states, and fixed scope labels. It does not print account identifiers, holdings/position rows, prices, balances, credentials, or provider error text. The in-memory broker payload is discarded after deriving metadata; no database rows are written. A restricted local review copy of raw rows could help a human inspect the observed securities, but it materially increases financial-data exposure and retention risk, so this command does not create one.

This observes the account's current holdings and both positions buckets only. It is not historical coverage, a broker statement, settlement/payout/margin verification, reconciliation, or acceptance evidence, and it triggers no automatic action. The settlement comparator still needs separately sourced, account-scoped historical CNC trade coverage and independently verifiable settlement or statement evidence before stronger claims are possible.

Failed metadata-only captures retain the existing `passed:false` and `stage` fields and add one fixed `reason` code. The allowlist is `session_unusable`, `session_changed`, `configuration_rejected`, `provider_request_failed`, `provider_auth_rejected` (HTTP 401/403, not proof of expiry), `provider_status_rejected`, `provider_shape_rejected`, `provider_identity_mismatch`, `observation_time_rejected`, and `unexpected_failure`. These categories never include provider text, exception messages, credentials, identifiers, or response bodies. They guide diagnosis only and do not relax any capture gate. A nonzero result still requires operator review; do not retry as part of the same authorization.

## Opt-in current quantity comparison

`php artisan stox:kite-current-quantity-compare USER_ID PROFILE_ID EXPECTED_BROKER_ACCOUNT` is a separate transient operator action. The three selectors are explicit inputs, not proof: the command verifies that the owner has exactly one nondeleted live profile and that it is the selected profile, that exactly one usable Kite connection belongs to that owner and has the expected broker identity, and that the official profile endpoint confirms that identity. It rechecks the selected profile, connected session and local holdings/security identity snapshot after provider reads.

The comparison fails closed for ambiguous/unmapped security identities, malformed or unsupported rows, nonempty net or day positions, and any nonzero T1 or used quantity. It compares quantities only and emits aggregate counts; it does not print account IDs, security rows, quantities, prices, credentials or provider error text. It does not write evidence or create a persistent profile/account binding. The report labels the pair operator-selected and explicitly says it is not historical attribution, settlement, full portfolio acceptance, funds or execution-gate evidence. The existing `stox:kite-current-account-evidence USER_ID` contract remains metadata-only and unchanged.

For broker ISIN lookup failures, the fixed `broker_validation` reason distinguishes `catalog_match_missing` (no stock row has that exact normalized ISIN) from `catalog_match_ambiguous` (multiple rows do). These are bounded diagnostics only: neither reveals an identifier nor provides identity proof. A separately authorized operator review must consult authoritative Kite instrument and exchange/catalogue evidence through the existing catalogue identity review/quarantine owner (#383 / PR #450). That review may establish which unresolved identity needs remediation, but the comparison never maps from symbols, names, or a diagnostic class and never mutates the catalogue. Missing/duplicate/conflicting ISIN or venue evidence remains fail-closed until that owner resolves it under its own contract.

Catalogue stability is checked with an incremental SHA-256 over the full stock identity catalogue and Kite instrument registry, so catalogue size does not impose an artificial row cap or require loading the full universe into memory. The check includes stock ID, exchange, symbol, ISIN and dual-listed status, plus registry stock/venue/symbol/active identity. A BSE holding can map to an NSE canonical stock only when that stock is explicitly dual-listed and one active Kite registry row maps that exact BSE symbol and venue to that canonical stock. Same-name similarity never establishes identity; duplicate ISINs and missing/conflicting registry rows fail closed. Empty or zero-only local holdings are treated as an empty quantity set, so they match only an empty broker holdings set.

Failed current quantity comparisons emit only a fixed allowlisted stage and reason code; unknown failures use `comparison/unexpected_failure`. No raw exception or provider error text, account identifiers, or partial comparison counts are included. Diagnostics do not relax the comparison gates.

## Supervisor operator procedure

This procedure prepares a single, read-only current-quantity observation. The supervisor supplies all three selectors from an already approved owner record or acceptance ticket. Do not enumerate users, profiles, connections, broker accounts, credentials, or local holdings to discover them. The selected owner must already have exactly one nondeleted live profile and exactly one usable Kite connection; the supplied profile ID and broker account identity must be the intended pair. A second live profile or Kite connection is an ambiguity and the command must stop before provider reads.

From the application root on the authorized host, run this in a private terminal with shell tracing disabled. Enter the exact preselected values at the prompts. The account selector is hidden while typed. The command emits one bounded JSON result to the terminal; do not use `tee`, shell redirection, verbose HTTP logging, or raw-response capture.

```bash
set +x
read -r -p 'Preselected StoX owner ID: ' OWNER_ID
read -r -p 'Preselected live profile ID: ' PROFILE_ID
read -r -s -p 'Preselected expected Kite account identity: ' EXPECTED_BROKER_ACCOUNT
printf '\n'
if [[ ! "$OWNER_ID" =~ ^[1-9][0-9]*$ || ! "$PROFILE_ID" =~ ^[1-9][0-9]*$ || ! "$EXPECTED_BROKER_ACCOUNT" =~ ^[A-Za-z0-9_-]{1,64}$ ]]; then
  printf '%s\n' 'Invalid selector format; no command run.' >&2
  unset OWNER_ID PROFILE_ID EXPECTED_BROKER_ACCOUNT
  exit 2
fi
php artisan stox:kite-current-quantity-compare "$OWNER_ID" "$PROFILE_ID" "$EXPECTED_BROKER_ACCOUNT"
RESULT=$?
unset OWNER_ID PROFILE_ID EXPECTED_BROKER_ACCOUNT
exit "$RESULT"
```

The command revalidates that there is exactly one live profile and one usable Kite session for the selected owner, and that both match the supplied selectors. It calls only `GET /user/profile`, `GET /portfolio/holdings`, and `GET /portfolio/positions`, then rechecks the selected profile, session, holdings, identity catalogue, and Kite registry. Any validation failure exits nonzero with a fixed stage/reason code and no comparison counts. A completed mismatch also exits nonzero and includes aggregate counts only. Treat both as a stop for review; do not retry with guessed selectors or change catalogue mappings as part of this procedure.

The output is current-quantity evidence only. It is not historical attribution, settlement evidence, a full portfolio acceptance, funds evidence, or execution-gate evidence. If a sanitized result is needed for the acceptance record, copy only the command's JSON output into the approved restricted record. Never include the entered selectors, credentials, broker rows, local security rows, quantities, or prices. The command itself does not persist evidence or mutate application records. The hidden prompt suppresses terminal echo; the OS may still expose process arguments briefly to privileged/local process inspection, so run only on the authorized host under the approved operator account.

The metadata-only alternative is `php artisan stox:kite-current-account-evidence USER_ID`, with the same already selected owner ID. It reports bounded timestamps and row counts for holdings and both position buckets, but does not validate or select a StoX portfolio profile and does not compare quantities. Do not treat its successful output as a quantity acceptance result.
