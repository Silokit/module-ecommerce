# silokit/module-ecommerce

*Vibe it. Silo keeps it safe.*

SiloKit's financial engine and commerce: Ledger, wallets, escrow, payments, orders (spec v12.1.1 §6).
Build step 4, developed in parallel with `module-security` under
[D28](https://github.com/Silokit/docs/blob/main/decisions.md#d28). Its own repository (D27). Depends at
build time only on [`silokit/module-core-contracts`](https://github.com/Silokit/module-core-contracts).
Class `mandatory_when_money_enabled`: Core refuses to enable money without it.

**Status:** 0.1.0-dev, conforming to [Silokit/contracts](https://github.com/Silokit/contracts)
**0.2.0** (pinned in `contracts.lock.json`). **No real money**: there are no provider adapters, and
live payments stay technically blocked (§19). Not production software.

## Built so far: the Ledger (spec 6.2, 6.3, 6.8, 6.10.1)

| Guarantee | Enforced by |
| --- | --- |
| A journal commits with its financial state change, its Audit record and its `LedgerPosted` event, or not at all | Runs inside the caller's `SiloWork` transaction (contracts; Core's `PgSiloWork`) |
| Debits equal credits per currency, at least two positive lines, each in its account's currency, on an open account in this Silo | `JournalRules` before writing, **and** the database at COMMIT (deferred constraint trigger), so a partial debit or credit can never be committed by any path |
| Posted journals and lines are never edited or deleted; corrections are one reversing journal, which is never itself reversed | Code, and append-only triggers (the table owner included) |
| Lines can't be added to a journal after it was posted | Database: only in the transaction that created the journal |
| One journal per business transaction; a retried post returns the same journal, different lines are `IDEMPOTENCY_CONFLICT` | Code, and a unique index that outlives idempotency records |
| A journal in two currencies records its exchange rate and source (and balances per currency through clearing accounts) | `JournalCommand` |
| No Silo can post to, read or reference another Silo's accounts or journals | Core's forced row-level security (`silokit_protect_table()`), and composite foreign keys with `silo_id` (foreign keys ignore row-level security) |
| Accounts only go from open to closed, and an account can't close while a journal on it is being posted | Trigger; `FOR SHARE` lock |

The Ledger is internal: callers (escrow, wallets, payments) authorize each money movement under
Policy; the Ledger records, audits and refuses anything that doesn't balance. Balances are computed
from posted lines (the Ledger is authoritative).

Tests: 17, including 12 against PostgreSQL 16 as a non-superuser role. Every database safeguard and
the key code checks were removed one at a time to confirm a test fails. The module passes Sniffer
Dog's install scan, SQL migrations included.

## Built so far: wallets (spec 6.4, 6.9; proof test PT15)

A wallet is a persona's pair of Ledger liability accounts, available and reserved, one per currency.

| Guarantee | Enforced by |
| --- | --- |
| Concurrent spending can't overdraw or double-reserve (PT15): eight processes reserving 300 at the same instant from 1000 get exactly three reservations | Row lock on the authorization balance, **and** the database: spendable never goes below zero, so even code that skips `reserve()` can't overdraw |
| The authorization balance always agrees with the Ledger | It changes only through Ledger postings (trigger, same transaction); a direct `UPDATE` is refused; `discrepancies()` reconciles |
| Reserve, release and consume each post their own journal, and a reservation settles once | Code, and the database: a reservation must point to its own reserving journal for that wallet and amount, and a settlement to its own settling journal, posted in the same transaction |
| A frozen wallet can't spend; if freezes can't be checked, it can't spend either | Contracts `FreezeCheck` / `FreezeGuard` (implemented by `module-security`), failing closed |
| Projections never authorize anything; a frozen or unverifiable wallet shows its balance as frozen | `projection()` reads the Ledger and reports `reconciled` or `discrepancy` |
| A retried reservation is the same reservation; a different amount or wallet for the operation is `IDEMPOTENCY_CONFLICT` | Code, and the Ledger's one-journal-per-transaction rule |

A reservation whose external outcome is unknown stays active (spec 6.5.4): only the caller, once the
outcome is verified, releases or consumes it. `blocked` and `shortfall` stay zero until F3
(chargebacks) is decided. Withdrawable balances need settlement evidence (spec 6.7) and come with
payments.

## Not built yet

Withdrawable balances and withdrawals (6.7), escrow (6.5), payment
orchestration and test provider adapters (6.1, 6.7), orders and catalogue, fees and splits, and the
Gate 2 acceptance test (a complete simulated transaction passing the financial invariants, joined with
`module-security`).

## Develop

```bash
COMPOSER=composer.local.json composer install   # path repos to ../module-core-contracts and ../module-core
git clone https://github.com/Silokit/contracts .contracts && git -C .contracts checkout v0.2.0
composer test                                   # or scripts/test-postgres.sh for the PostgreSQL tests
```

Migrations run after Core's, in the `module:ecommerce` namespace (`Operations::migrateSiloModule()`).
