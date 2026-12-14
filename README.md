# silokit/module-ecommerce

*Vibe it. Silo keeps it safe.*

SiloKit's financial engine and commerce: Ledger, wallets, escrow, payments, orders (spec v12.1.1 §6).
Build step 4, developed in parallel with `module-security` under
[D28](https://github.com/Silokit/docs/blob/main/decisions.md#d28). Its own repository (D27). Depends at
build time only on [`silokit/module-core-contracts`](https://github.com/Silokit/module-core-contracts).
Class `mandatory_when_money_enabled`: Core refuses to enable money without it.

**Status:** 0.1.0-dev, conforming to [Silokit/contracts](https://github.com/Silokit/contracts)
**0.2.0** (pinned in `contracts.lock.json`, at a commit with `payment` 0.3.0 for split collections). **No real money**: there are no provider adapters, and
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

Tests: 86, including 52 against PostgreSQL 16 and the 21 escrow conformance scenarios as a non-superuser role. Every database safeguard and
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

## Built so far: the escrow engine (spec 6.5)

`Escrow\EscrowState` holds an Escrow's state, amounts and settlement legs, without storage yet. It
passes the contracts' escrow conformance scenarios step by step.

- Every state change must be an **approved** transition of the contracts escrow machine. Proposed
  ones (F3 chargebacks) are refused.
- After every change: funded = held + released + refunded; nothing is negative; money in flight
  never exceeds what is held. A failed step changes nothing.
- A leg can't exceed the unsubmitted held amount. While any leg's outcome is unknown, nothing else
  moves (6.5.4). A leg id is never reused, and a duplicate success callback is refused, so nothing is
  paid twice.
- Disputes during an in-flight leg need confirmation it was cancelled or never submitted. A withdrawn
  dispute returns to HELD (F9).
- Late money after cancellation or expiry is reported as unallocated, and the Escrow doesn't reopen
  (6.5.5).
- **Awaiting BDFL decisions:** leg fees (F2) are refused until fee collection is decided, and
  chargebacks (F3) aren't modelled. The 7 scenarios tagged F2 or F3 are checked to be refused at
  exactly the step that needs them; no approved scenario is skipped.

## Built so far: stored escrows (spec 6.5, 6.7)

`Escrow\Escrows` stores escrows with the engine's rules, every movement in the Ledger, in the
caller's transaction. Each escrow has three Ledger accounts: funding, held and in-flight.

| Guarantee | Enforced by |
| --- | --- |
| An escrow's amounts always equal its Ledger accounts: held = funding + held + in-flight, funded = what was credited to funding, in-flight = its open legs | The database at COMMIT, checked when the escrow, a leg or any line on its accounts changes; a journal moving money out of an escrow account behind its back is refused |
| Only approved contract transitions; terminal escrows never change; every change bumps the version by one; parties, amounts and accounts are fixed | Engine, and a database trigger |
| Funding needs evidence of collection into custody that matches the escrow's payment intent, amount and currency (6.7); a webhook signature or upload is never enough; manual evidence needs an independent approver | `Evidence` |
| Release and refund need Policy (`RELEASE` / `REFUND` on `escrow`, sensitive), matching evidence, the current version, and no freeze on the order or the beneficiary's account | Code, through contracts `Authorization` and `FreezeCheck` (fail closed) |
| Each piece of evidence is used once; a retried request (same idempotency key) is the same leg | Database primary key and unique index |
| A release pays the payee's wallet inside the platform; a refund is a provider leg that stays in flight until its outcome, and while an outcome is unknown nothing else moves | Engine and Ledger |
| Money arriving after cancellation or expiry is posted to unallocated funds; the escrow stays closed | Code and Ledger |

Escrow refunds go only to the original payer; refunds to anyone else need a separately approved flow
(not built).

**Disputes** (`openDispute`, `resolveDispute`, `withdrawDispute`; contracts `DISPUTE` on escrow,
`APPROVE` and `WITHDRAW_DISPUTE` on dispute): before release a dispute moves the escrow to DISPUTED and
stops ordinary legs; an approved resolution allocates part or all of what is held to a release and/or
a refund, through exactly the same leg path (Policy, evidence recorded from the resolution, freezes,
Ledger); withdrawal returns to HELD (F9). After release or a split settlement, a dispute opens a
linked post-release case and the escrow's history isn't rewritten (6.5.6). One open in-escrow dispute
per escrow (database). While a provider leg is in flight a dispute waits for its outcome: the
contracts leg machine can't yet cancel a submitted leg (open contract item).

## Built so far: payments (spec 3.4.1, 6.1, 6.7)

**A webhook never moves money.** A provider's signature is not proof of collection (spec 6.7), so:

1. `Webhooks::process()` runs the spec 3.4.1 checks in order: route active for this Silo, secret from
   the vault, signature over the raw bytes, replay window, the intent in this Silo (row-level
   security: another Silo's intent doesn't exist here), provider account, amount and currency, a known
   status event, and deduplication by provider, account, event id and type. Anything that fails is
   quarantined with the failed check recorded; bad signatures and replays are reported to Sniffer Dog
   (fake-webhook rule). A webhook that passes is recorded and only **requests verification**.
2. `PaymentIntents::verify()` reads the provider's API outside any transaction, then applies the
   answer in one: collected (matching account, reference, amount, currency and custody) verifies the
   intent and funds the escrow with `provider_api` evidence that references a real Policy decision and
   Audit record; failed fails the funding attempt; a timeout is `unknown`, never a failure, and blocks
   cancellation until reconciled. A collection is applied once; money for a cancelled escrow goes to
   unallocated funds, once.

Intents take the escrow's amount, never the caller's. **Only test mode exists**: a live adapter is
refused (`REAL_MONEY_BLOCKED`) and the database has no live mode (spec 19). `TestProvider` is the
only adapter: HMAC-signed webhooks, a 5-minute replay window, no network, and an in-memory "API"
for tests. Raw webhook bodies aren't stored, only their digest.

## Written, test mode only: the Paystack adapter (adoption track T2.1, D38; design approved D42)

`Payment\Paystack\PaystackAdapter` follows contracts `docs/providers/paystack.md` and the approved
port (`docs/providers/adapter-port.md`): South Africa, ZAR, cards; refunds; bank-account checks and
transfers. Its declaration is the contract fixture, byte for byte. It is **not called built**: it has
been unit-tested only against recorded answers shaped like Paystack's public documentation, and every
point paystack.md marks "to confirm" still has to be checked in Paystack's test mode. Not yet wired:
the engine calls only the collection half today (refunds, payouts and money-out notifications through
the adapter are still to come).

- A key that is not a test key (`sk_test_`) is refused with `REAL_MONEY_BLOCKED` before any call.
- Signatures: HMAC-SHA512 over the raw bytes (`x-paystack-signature`), constant-time. Paystack signs
  no timestamp, so replays are stopped by event-id deduplication; event ids are derived per paystack.md.
- Checkout (`RedirectCheckout`) sends the intent id as Paystack's reference and our provider account in
  metadata (Paystack's notifications carry no account); the application supplies the payer's email and
  return page. No answer is `PROVIDER_OUTCOME_UNKNOWN`: read the collection before trying again.
- Status reads map Paystack's statuses and report its fee (`data.fees`, rule provider-fee.reported);
  anything unclear (no answer, a key problem, not found, a mismatched reference) is `unknown`.
  `reversed` is never collected.
- Money out (`MoneyOutAdapter`): a refund is never sent twice (Paystack has no refund idempotency); only
  a definite 4xx answer is `refused`. Destinations are checked with `/bank/validate`, then kept only as
  a recipient code and a masked number (`PayoutDestination` won't serialize). Payouts carry our payout
  id, lowercased, as Paystack's reference.
- HTTP goes through `Payment\Http\Transport` (`CurlTransport`: HTTPS only, certificates verified, no
  redirects); provider error text never reaches exceptions.

## Built so far: orders (contracts order/*, order machine)

`Order\Orders`: products, then orders whose prices and totals come from the catalogue, never the
buyer (integer arithmetic with an overflow guard). Checkout opens the order's escrow (buyer pays,
seller is paid). The order becomes **paid only when its escrow holds the verified total**: payment
verification tells the order in the same transaction, and the database refuses `paid` otherwise. The
buyer confirming delivery releases the escrow to the seller's wallet with `delivery_confirmed`
evidence, and the order completes; a full refund cancels a paid order. Before payment, cancelling an
order closes its escrow (refused while a funding outcome is unknown). New orders are reported to
Sniffer Dog for order velocity, and a block refuses the order. The database keeps totals equal to
their lines, line totals equal to quantity x price, lines immutable, and only contract transitions.

## Built so far: withdrawals (spec 6.7 "Withdraw", 6.9)

`Payment\Payouts`, test mode only. A withdrawal needs Policy (`WITHDRAW` on `payout`), no recovery
pause (contracts `RecoveryPause`, failing closed), withdrawal evidence (settled and reconciled funds,
a verified destination matching the request, no hold or freeze, KYC/AML passed or not applicable,
with its basis), and enough in the wallet: the amount is **reserved**, so concurrent withdrawals
can't overdraw. "Funds reconciled" is checked against this module's own reconciliation runs (all four
latest runs passed within a day), not taken on trust. A payout is marked submitted **before** the
provider is called, with freezes checked again, so a retry or a crash can't send it twice; its outcome
consumes the reservation into payout clearing (`PayoutCompleted`) or releases it. An unknown outcome
keeps the money reserved, and reconciliation keeps money off until it's resolved. The database keeps
each payout and its reservation in agreement at COMMIT, and never lets evidence be reused.

## Built so far: reconciliation and recovery (spec 6.4, 12.2.2)

`Reconciliation\Reconciler` runs and records the contract's reconciliation runs:

| Run | Fails when |
| --- | --- |
| `ledger_integrity` | A journal has fewer than two lines, doesn't balance in a currency, or a reversal doesn't exactly mirror its original |
| `wallet_projection` | An authorization balance differs from the Ledger |
| `escrow` | An escrow's held, funded or in-flight amount differs from its Ledger accounts and open legs |
| `provider` | A verified collection is no longer confirmed by the provider's API, a collection's outcome is still unknown after asking again, or a refund's outcome is unknown |

It implements contracts `FinancialRecovery`, which Core's `SiloRestore` waits for after a restore:
payouts and releases stay off until all pass, and a run that can't complete counts as failed. Tests
damage the data the way a bad restore could (as the owner, with triggers off) and confirm each kind
of damage is found on its own.

## Built so far: fees (F2, approved 3 Dec 2026; contracts fee/*)

- **Rules:** a Silo defines versioned fee rules (basis points, fixed, minimum, maximum; seller-paid),
  which are never edited. Each escrow is pinned to the rule in force when it's created, so a later
  rule never changes a deal already made.
- **Charging:** each release leg carries the cumulative fee (`Money\FeeRule` from
  `module-core-contracts`): the fee on everything released so far minus fees already charged, so
  split releases never drift. Refunds carry none, and a fee is always below its leg's gross.
- **Settling:** the seller gets gross minus fee. The fee goes to `fee_payable`, with one entitlement
  per leg. At COMMIT the database checks an escrow's `fee_allocated` against its legs and
  entitlements.
- **Collecting:** `Fees::collect()` moves every outstanding entitlement in a currency into the
  platform's wallet in that Silo, by one journal. The platform persona is set once. From there money
  leaves only through the ordinary payout flow.

## Built so far: chargebacks (F3, approved 3 Dec 2026; contracts escrow/provider-reversal)

- **Notified:** a chargeback blocks up to the escrow's unblocked, unsubmitted held money, so nothing
  can be released out from under it. The same provider reference is one case.
- **Confirmed:** what's available leaves held (back to the cardholder, out of custody). The rest is
  shortfall, a `reversal_receivable` owned by the seller (the escrow's payee).
- **Rejected:** the block is lifted and nothing moves.
- **After a sale has finished,** the escrow is never rewritten: the case and its journals record it.
- **A failed in-flight leg's** returned money pays the shortfall first, and the escrow then ends in
  the state its history gives.
- **`Shortfalls`:** `collect()` takes what the seller's available balance covers, never making it
  negative (a frozen wallet shows nothing available). `writeOff()` moves the rest to the platform's
  `loss` account, authorized and audited with a reason. Silo migration 0013 holds cases and checks at
  COMMIT that an escrow's blocked amount is its open cases' blocks.
- **`chargeback.unfundable`:** legs here are approved and submitted in one transaction, so a reversal
  can never strand an approved, unsubmitted leg. It only takes money that isn't blocked or in flight.

## Built so far: paying for gigs through escrow (contracts rules `gig.*`)

`GigEscrows` implements `module-core-contracts`' `Escrow\ConditionalEscrows`, the port `module-gigs`
(Gate 3) will use. It's ready ahead of `module-gigs`, which doesn't exist yet. Callers name an escrow,
its gig and an idempotency key, and never hand in evidence. The engine builds release and refund
evidence from its own rows, then the leg goes through `Escrows` like any other: Policy, freezes,
evidence used once, Ledger.
- **Bound to the gig.** Every step refuses an escrow whose `gig_id` isn't the named gig. Order escrows
  aren't reachable through the port. The database keeps `gig_id` fixed once set, and refuses an escrow
  for both an order and a gig (silo migration 0011).
- **Bound to the party.** Only the payer funds and approves (approval releases everything held, to the
  payee's wallet). Only the payee agrees to a refund (a provider leg, in flight until the provider
  answers). Only the two parties dispute.
- **All or nothing.** A refused release (a freeze, Policy) rolls the approval back with it. A retried
  approval or refund with the same key returns the same leg.

## Built so far: collections split at the provider (D56, contracts `payment` 0.3.0)

`Payment\SplitCollections` implements `module-core-contracts`' `Payment\SplitCollections`. It is for
applications whose provider splits each payment, so the platform never holds the seller's money (Rankini's
agent model). Only the application's **operator** service principal drives it.
- **Payee accounts** (`createPayeeAccount`). Each is made through the adapter: a Paystack subaccount, the
  test provider's code. Only the provider's code and a masked display are stored, never an account number.
  Shares go only to `verified` accounts (`PAYEE_ACCOUNT_REQUIRED`).
- **Split intents** (`createIntent`, `startCollection`, `verify`). The intent is for the application's own
  `service_ref`, with an amount and a plan that only the operator sends. The plan is checked by
  `SplitRule::plan`. The payees' open receivables are netted, oldest due first, and the plan as asked is kept
  beside the plan as collected. The collection is confirmed only by the provider's API. Intents share
  `ecommerce_payment_intents` with escrow intents (`escrow_id` is null), and `PaymentIntents` and webhooks
  hand them to this engine.
- **The journal** (rule `split.custody`). Debit `custody` with the platform share and `agent_clearing` with
  the shares. Credit one `payee_share` per payee, each netted `payee_receivable`, and the rest to revenue
  (`split_revenue:<cur>`). A share the provider settles clears `payee_share` against `agent_clearing`.
- **Shares** (machine `split-share.v1`). A share starts `held` only if it asks to and the provider holds and
  releases by API; otherwise `settling`. `release` is recorded before the provider is called, and an
  unknown outcome stays `releasing` and is never sent again. `refreshShares` reads the provider and
  applies what it says (settled, or a release that never happened).
- **Refunds** (`refund`, `refreshRefund`, `refunds`). Each refund has an allocation and never exceeds what was paid. A
  held part is reversed at the provider. A settled part is paid from the platform's balance (Dr
  `payee_receivable`, Cr `custody`) and opens a `refund_after_settlement` receivable on the payee.
- **Receivables** (`openReceivable`, `receivables`, `writeOff`). They are idempotent and journaled. They
  are collected by netting when the next collection verifies. An overdue one (past `due_at` plus the
  module setting `receivable_grace_days`, default 7) blocks the payee's payouts (`RECEIVABLE_OVERDUE`, also
  enforced by `Payouts`). A write-off moves what is left to `loss`. It is refused while an open collection
  still nets the receivable.
- **The database keeps it** (silo migration 0014). An intent pays exactly one of an escrow or a service.
  Shares never exceed their intent and follow the machine. A receivable is never collected beyond its
  amount. Refunds never exceed what was paid. Account purposes are a lookup table (migration 0001, D57),
  so new purposes are rows, not a widened CHECK.
- **Adapters.** The test provider holds and releases by API, up to 5 payees, and a state file keeps its
  "API" between requests (`test_provider_state`, development only). Paystack takes one subaccount per
  collection (`subaccount`, `transaction_charge`, `bearer`), creates subaccounts with `POST /subaccount`,
  and cannot hold (`hold_and_release: none`). This is unit-tested on recorded answers and not yet confirmed
  in Paystack's test mode.

Not yet: the reconciler's `split` run (it checks each share's account against its state and the provider),
reading Paystack settlements to settle its shares, and a Silo setting for the grace days (a module setting
today). Tests: `SplitCollectionsPgTest` (Example A held and released, unknown releases, refunds before
and after release, netting, overdue and write-off, refusals).

## Built so far: supplier payouts (D58, contracts `payment` 0.4.0)

`Payment\SupplierPayouts` implements `module-core-contracts`' `Payment\SupplierPayouts`: the platform pays a
payee's verified payee account (D56) from its own money, for a **basis** (the application's `service_ref` and a
purpose such as `runner_delivery`). Only the operator service principal pays, under Policy `PAY_SUPPLIER` on
`payout` (sensitive), with `payment/evidence-supplier-payout`.

- **Never twice.** One live payout per Silo, basis and payee account (`PAYOUT_BASIS_PAID`), whatever the key;
  a failed one may be replaced. Requests are serialized on the key, then the basis, then the platform's funds,
  and a partial unique index holds the basis in the database too.
- **The Ledger.** Reserved: Dr `supplier_expense:<cur>`, Cr `supplier_payable:<pya>:<cur>` (purpose `payable`,
  owned by the payee's PERSONA). Succeeded: Dr the payable, Cr `custody` for what is sent and `payee_receivable`
  for what netting took. Failed: the reserving journal is reversed.
- **Funds.** `custody` less what platform payouts in flight will send must cover this one (`INSUFFICIENT_FUNDS`).
- **Receivables.** An overdue one stops the payout (`RECEIVABLE_OVERDUE`); open ones are netted, oldest due first,
  and collected when the payout succeeds. Netted to nothing, the payout succeeds without a provider call.
- **The provider call.** `request()` only reserves. `send()` commits `submitted`, then calls `startPayout` once
  with the payout id as reference: refused → failed, accepted → submitted until `refresh()` reads it, anything
  else → unknown, which `refresh()` reads and nothing sends again. `requestMany()` takes up to 100 requests,
  each in its own unit of work.
- **Destination.** The payee account's `payout_code` (Paystack's transfer recipient, created with the payee
  account; the test provider's `TEST_RCP_…`). Without one, where the declaration's `payout.needs_recipient` is
  true, the payout is refused (`PAYEE_ACCOUNT_REQUIRED`).
- **Reconciliation.** The `provider` run refreshes open supplier payouts, reports those still unknown, and checks
  succeeded ones against the provider's transfers.
- **Storage.** Table `ecommerce_supplier_payouts` (migration 0015), apart from withdrawals because
  `ecommerce_payouts`' wallet and evidence constraints are a withdrawal's and migrations only add; payout ids are
  unique across both tables. Netting is in `ecommerce_payout_nettings`.

Not yet: withdrawals still have their outcome reported by the application. The engine can't call the provider for
them, because a withdrawal doesn't record which provider and account it pays through. Payout webhooks are not
applied yet either; `refresh()` and reconciliation read the outcome instead. Tests: `SupplierPayoutsPgTest`
(a runner fee paid once, refused and replaced, unknown never resent, netted, netted to nothing, overdue, two
payouts against one balance, refusals, many payees, three requests for one basis at the same instant).

## Gate 2 proof tests (contracts `conformance/proof-tests.yaml`)

| Proof test | Status |
| --- | --- |
| PT05 duplicate webhooks, PT06 unbalanced Ledger, PT07 invalid escrow transitions, PT13 forged webhook routing, PT15 concurrent spending, PT18 partial settlement, PT20 unknown outcomes | Met here, each with tests shown to fail when the safeguard is removed |
| PT12 secret exposure | Met in `module-security` |
| PT04 duplicate orders, PT17 concurrent duplicate requests | Met: six processes sending the same order, withdrawal or release with the same idempotency key at the same instant all get the same result, and the effect happens once (requests are serialized on the key; a reused key with a different request is a conflict) |
| PT08 unauthorized refunds denied and audited | Met in Core's Gate 2 acceptance test, with Core's real Authorizer and stored Policy |
| PT21 withdrawal without evidence denied | Met: every missing or contradicted piece of withdrawal evidence is refused, with nothing reserved |
| PT22 restore and reconciliation before payouts resume | Met: Core's restore keeps money off until `Reconciler` passes, then `resumeMoney()` re-enables it (Core's Gate 2 acceptance test) |
| PT19 chargebacks preserve history | Met: `ChargebacksPgTest` and Core's Gate 2 acceptance test (a chargeback after completion leaves the sale untouched; the seller repays it) |

**Gate 2 acceptance** ("a complete simulated transaction passes financial invariants, including
concurrency, duplicate webhook, partial settlement and recovery tests") passes in `module-core`'s
`Gate2AcceptancePgTest`, now with fees (F2) and a chargeback (F3) under stored Policy. Every Gate 2 proof test is met.

## Not built yet

Refunds of unallocated funds, settlement status, Core's `RecoveryPause` implementation, the Hub side of
webhook routing (Core), buyer-paid fees, provider chargeback webhooks (cases are recorded through `Escrows::notifyReversal()` today), and `module-gigs` itself (Gate 3).

## Develop

```bash
COMPOSER=composer.local.json composer install   # path repos to ../module-core-contracts and ../module-core
git clone https://github.com/Silokit/contracts .contracts && git -C .contracts checkout v0.2.0
composer test                                   # or scripts/test-postgres.sh for the PostgreSQL tests
```

Migrations run after Core's, in the `module:ecommerce` namespace (`Operations::migrateSiloModule()`).
