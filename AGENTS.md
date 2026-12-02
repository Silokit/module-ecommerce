# Instructions for agents

- Contracts first: `Silokit/contracts` at `contracts.lock.json`, then `silokit/module-core-contracts`.
  This module depends on Core only as a dev dependency (tests). Never depend on `module-security`:
  use the contracts interfaces (`FreezeCheck`, `SecuritySignals`, `SecurityEvent`) (D28).
- Money is integers in minor units with a currency. No floats, ever (spec 6.8).
- Every money change goes through `SiloWork`: rows, Audit and Outbox commit together (6.3). Never
  call a provider inside that transaction; commit an intent, call outside, reconcile after (6.9).
- Never edit or delete ledger rows, and never weaken a database trigger or constraint: they are the
  last line of defence. A correction is a reversing journal.
- If a security check can't answer, money stops (fail closed).
- Every PostgreSQL change needs an integration test; `scripts/test-postgres.sh` must pass. Migrations
  call `silokit_protect_table()` for every table with a `silo_id`, and never touch row-level security,
  roles or grants themselves (Sniffer Dog's install scan refuses it).
- No real money: no live provider adapters until the §19 gate.
