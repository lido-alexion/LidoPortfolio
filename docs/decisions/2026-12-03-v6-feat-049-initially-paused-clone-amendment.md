# V6-FEAT-049 amendment: initially paused Paper clone

**Approved:** Product Owner, 2026-12-03 20:32 IST ([Issue #467 approval](https://github.com/lido-alexion/LidoPortfolio/issues/467#issuecomment-7382464592))
**Scope:** Allow an optional atomic initially paused state when cloning a portfolio as PAPER.

The clone API accepts optional `initially_paused` boolean. Omission and `false` preserve active-on-create behavior. `true` creates the clone directly in `paused` state within the existing clone transaction. The paused clone has no committed active window and an immediate post-commit processor attempt is a no-op until explicit resume.

This amendment changes only the clone's initial simulation state. It preserves source immutability, independent clone state and provenance, exact pinned Strategy/artifact dependencies, explicit holdings-copy choice, disabled copied Screener schedules and Telegram delivery, and the no-history-copy/no-source-sync guarantees. Existing pause/resume behavior remains authoritative after creation.
