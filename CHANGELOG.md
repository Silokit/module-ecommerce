# Changelog

## Unreleased (0.1.0-dev)

- **Payer accounts counted for an application's Admins (D75 amendment §5).** Module 0.4.0; the
  `ecommerce.payer_accounts` capability 0.2.0. `PayerAccounts::counts()` gives a service principal the Silo's payer
  accounts counted by provider and status, nothing more (Policy `COUNT` on `payer_account`, not sensitive). A person
  or an agent is refused. 142/142 on PostgreSQL 16.

- **Linked payer accounts (D75, amendment v12.1.40, contracts `325ea72`, `payment` 0.6.0).** Module 0.3.0.
  - Migration 0016: `ecommerce_payer_accounts` (payer-account.v1, one linked account per PERSONA and provider, the
    provider's reference kept only while linked), and an intent's `payer_account_id`, fixed once made.
  - `Payment\PayerAccounts` implements the port: startLink, completeLink (from the provider's API), linked, balance
    (read live and audited without the amount, never stored), unlink and options. Only the PERSON, never a service or
    an agent; Policy CREATE, READ and UPDATE on `payer_account`, sensitive.
  - `PayerAccountAdapter`: link, link status, balance, collect by push, unlink. `SplitCollections` takes the payer
    account on `createIntent()` and collects from it in `startCollection()` with no redirect.
  - `TestProvider` declares `payer_accounts`: test wallets with a test balance kept only in the test provider,
    debited by an approved collection (or failing when short), credited by its refund; `approveLink()`,
    `refuseLink()` and `topUp()` for an application's test page.
  - The eraser unlinks a PERSONA's payer accounts and clears their references. 142/142 on PostgreSQL 16.

- **The test provider gives a page for platform-only collections (D59).** `TestProvider` now implements
  `RedirectCheckout`, as `PaystackAdapter` does. A collection with no shares gets
  `TestProvider::CHECKOUT_URL` plus its reference, like a split checkout, instead of no `redirect_url`. Before, an
  application's development or staging payer had nowhere to pay a platform-only order (Rankini's parcels). No
  contract change.

- **PERSON erasure (D68, contracts pinned at `7ddaec7`).** Module 0.2.0, manifest `personal_data: true`.
  `EcommerceModule` implements `PersonFinancialPosition` through `Erasure\PersonFinances`, which gives the
  ErasureRules::FUNDS of each PERSONA:
  - `wallet_minor`, the ledger position of its wallets' available and reserved accounts;
  - escrows it is party to that are not terminal;
  - split shares not settled, reversed or cancelled;
  - withdrawals and supplier payouts in flight;
  - open receivables.

  It also reports open disputes: those on an escrow a PERSONA is party to, or raised by one.

  It provides `Erasure\EcommercePersonEraser` (Silo scope). A payee account's display becomes `erased` and an open
  account is closed; the provider codes are kept for reconciliation. Escrows, orders, shares, receivables and supplier
  payouts are kept and reported as retained. Needs module-core `1ed845f`. 139/139 (PostgreSQL included).

- **Split reconciliation (D56 §2.3).** `ledger_integrity` also checks each `payee_share` account against the open part
  of its shares (held, releasing, settling, reversing) and `agent_clearing` against all of them; `provider` reads
  releasing and settling shares again and compares every open share with the provider's `shareStatus`. A release
  whose outcome stays unknown is a discrepancy. Inside those two runs, not a `split` run of its own: the run table's
  type CHECK cannot be widened (Core's Migrator refuses DROP), as D58 S9 put supplier payouts in `provider`.
  `EcommerceModule::reconciler()` passes the engine. 137/137 on PostgreSQL 16.

- **Platform-only collections (D59, contracts `payment` 0.5.0, pinned at `c6bd0aa`).**
  - `SplitCollections::createIntent` takes an empty plan: the whole amount is the platform share, collected
    through the provider's plain checkout, recorded Dr `custody`, Cr revenue, refunded from the platform share.
  - A provider that cannot split may take a platform-only collection (only a plan with shares needs a
    `SplitAdapter`); a refund needs an adapter that refunds (`SplitAdapter` or `MoneyOutAdapter`) and is
    refused before anything is recorded otherwise. `refreshShares` of an intent with no shares calls nothing.
  - PostgreSQL tests: a platform-only collection beside a payee's open receivable (nothing netted), its refund,
    the idempotency key; a collect-only provider (`Tests\Doubles\PlainProvider`) taking it, refusing shares
    and refunds. 136/136 on PostgreSQL 16.

- **Supplier payouts by a service principal (D58, contracts `payment` 0.4.0, pinned at `9bbcbc8`).**
  - New `Payment\SupplierPayouts`, the engine for the contracts port: `request`, `requestMany`, `send`,
    `refresh`, `payout`, `forBasis`. Basis-once, netting, the platform funds check and the Ledger journals
    follow the README.
  - New `PayoutAdapter` (`startPayout`, `payoutStatus`), which `MoneyOutAdapter` now extends. The test
    provider pays out; Paystack creates a transfer recipient with the payee account. Both declarations
    gain `payout`.
  - `PayeeAccountResult` and payee accounts gain `payout_code`. `SplitCollections` nets around open payouts.
  - Withdrawals: `payment/payout` gains `source`, `payee_account_id`, `basis` and `netted`. They emit
    `PayoutRequested` v2 and `PayoutFailed`.
  - `Evidence` accepts `supplier_payout`. The reconciler's `provider` run covers supplier payouts.
  - Migration 0015 adds the supplier payouts and payout nettings tables, plus the payee account's
    `payout_code`.
  - The manifest gains capability `ecommerce.supplier_payouts`, action `PAY_SUPPLIER` and event
    `PayoutFailed`.
  - 134/134 on PostgreSQL 16.

- **Collections split at the provider (D56, contracts `payment` 0.3.0; Rankini's gap G16).**
  - New `Payment\SplitCollections`, the engine for the contracts port: payee accounts, split intents with
    receivable netting, verify with the `split.custody` journal, held shares released by API, refunds with
    an allocation, and receivables (overdue blocks payouts; write-off to `loss`).
  - New `SplitAdapter` and `PayeeAccountResult`. The test provider and Paystack implement them; the test
    provider takes an optional state file.
  - `PaymentIntents` hands split intents to the engine, and intents carry `provider_fee`, `service_ref` and
    `split`.
  - `Payouts` refuses `RECEIVABLE_OVERDUE`.
  - `EcommerceModule` exposes `$splits` and has two new settings, `receivable_grace_days` and
    `test_provider_state`.
  - Silo migration 0014 adds payee accounts, shares, receivables, nettings and split refunds.
  - Migration 0001 is edited before release (D57, the D49 pattern): account purposes are now a lookup table.
- Contracts pinned at `c3d1b5f`. Escrows, legs and products now carry the newer contract fields at the
  values this module supports: `service` null, `provider_fee_policy_id` null, provider fees 0,
  `pricing_mode` fixed.

- **Paystack adapter, test mode (adoption track T2.1; written, not yet built):** `Payment\Paystack\PaystackAdapter`
  with the money-out half of the approved port (`MoneyOutAdapter`, `ProviderOutcome`, `MoneyOutStatus`,
  `DestinationCheck`, `PayoutDestination`, `MoneyOutEvent`), `RedirectCheckout` + `CheckoutSession`, and
  `Payment\Http\Transport` + `CurlTransport`. `ProviderStatus` gains an optional `providerFee`.
  Unit-tested against recorded Paystack-shaped answers; the "to confirm" points of contracts
  `docs/providers/paystack.md` are not yet checked in Paystack's test mode, and the engine does not
  call the money-out half yet.
- Tests: the pinned-commit check also works on Windows.
- `PaymentIntents::createForOrder()`: contracts `payment/create-intent-request` (`order_id`, provider,
  account). Only the order's buyer, only while it awaits payment; the escrow and amount come from the order.
- `EcommerceModule`: the provider Core boots from silokit.yaml (D36). An application gets the financial
  engine as `$kit->extension('ecommerce')` (orders, payments, escrows, wallets, fees, payouts,
  shortfalls, gig escrows), sharing Core's units of work, Policy, freeze checks and signals.
- **Chargebacks (F3, approved 3 Dec 2026; PT19).** `EscrowState` reversal notify/confirm/reject, blocks
  per case, and failed legs covering shortfall; `Escrows::notifyReversal/confirmReversal/rejectReversal`
  with journals and the seller's `reversal_receivable`; `Escrow\Shortfalls` (collect, never below
  zero; write-off to loss). Silo migration 0013 adds reversal cases and the blocks check.
  **Migration 0003 edited in place again** (reversed, blocked, shortfall `= 0` → `>= 0`; the escrow
  guard allows the F3 transitions only when a reversal changes the amounts). Same reason as for fees.
  All escrow scenario vectors now run in full. Contracts pinned at `0400f7e`.
- **Fees (F2, approved 3 Dec 2026).** `Fee\Fees`: versioned fee rules, the rule in force pinned to
  each escrow, cumulative leg fees, settlement to `fee_payable` with entitlements, and collection into
  the platform wallet. Silo migration 0012 adds rules, entitlements, the platform persona and a COMMIT
  check that `fee_allocated` matches legs and entitlements.
  **Migration 0003 was edited in place:** its `fee_allocated = 0` and `fee_minor = 0` checks become
  `>= 0`. Core's Migrator refuses `DROP CONSTRAINT`, and this module is unreleased with no databases
  outside tests. Any existing development database that applied 0003 must be recreated; the
  Migrator stops on the changed checksum rather than continuing.
- Escrow scenario vectors: fee scenarios run in full; chargeback (F3) scenarios report incomplete
  until reversals are built. Contracts pinned at `b0855ab`.
- `Escrow\GigEscrows` implements `ConditionalEscrows` (contracts rules `gig.*`): gig escrows bound to
  their gig and parties, with engine-built evidence. Escrows carry `gig_id` (contracts escrow 0.3.0;
  silo migration 0011 adds the column, the one-purpose check and a trigger keeping `gig_id` fixed).
  Contracts pinned at `bd5799c`.
- Orders report to Sniffer Dog before Policy and before any audit record in the transaction, so a
  freeze Sniffer Dog decides on is audited in its own session without waiting on this transaction.
- Fix: "the latest reconciliation run" is now the latest recorded (silo migration 0010,
  `recorded_seq`), not the latest `completed_at`: runs finishing at the same instant could make a
  withdrawal see an older failed run. Found by Core's Gate 2 acceptance test.
- Duplicate requests (silo migration 0009): orders take an idempotency key (`Orders::create(..., $key)`),
  same-key requests are serialized for orders and withdrawals, legs re-check their key after the
  escrow lock. PT04 and PT17 proven with six concurrent processes. 86 tests.
- Withdrawals (silo migration 0008): `Payouts::request/submit/outcome/cancel`, withdrawal evidence,
  reconciled-funds check against our own runs, recovery pause, submission before the provider call;
  reconciliation reports unknown payouts. PT21. 82 tests.
- Reconciliation (silo migration 0007): `Reconciler` (ledger integrity, wallet projection, escrow,
  provider), recorded runs, contracts `FinancialRecovery` for Core's restore. 76 tests.
- Orders (silo migration 0006): products, orders, checkout to escrow, paid on verified funding
  (`FundingListener`), ship, deliver, confirm releases the escrow, cancel, settle. End-to-end test from
  catalogue to completion through the test provider. 67 tests.
- Payments (silo migration 0005): `PaymentIntents` (test mode only), `Webhooks` (spec 3.4.1 checks,
  quarantine, deduplication, Sniffer Dog reporting), `ProviderAdapter`, `TestProvider`. Webhooks only
  request verification; the provider's API confirms collection and funds the escrow. Found while
  testing: an arrow function captured the webhook checks before they ran, so every record said
  `not_run` (fixed); and a hard-coded test secret that Sniffer Dog's install scan rightly flagged.
  63 tests.
- Disputes (silo migration 0004): open, resolve (release and/or refund through the common leg path,
  evidence recorded from the approved resolution), withdraw (F9); post-release cases; one open
  in-escrow dispute per escrow. 56 tests.
- Stored escrows (silo migration 0003): `Escrows::create/initiateFunding/verifyFunding/release/refund/
  legOutcome/cancel/expire`, `Evidence` (contracts evidence-funding/release/refund),
  `Ledger::ensureAccount`. The database holds each escrow to its Ledger accounts at COMMIT and to the
  contract machine. These tests were the first to write more than ten audit records to one stream and
  found Core's audit-head ordering bug (fixed in module-core). 53 tests.
- Escrow engine (`EscrowState`): contracts escrow machine, amounts invariant, legs, disputes (F9),
  late funding as unallocated. All 21 escrow conformance scenarios: 14 approved ones pass, 7 F2/F3
  ones are refused at the step that needs the undecided proposal. Mutation testing found that a
  reused leg id was untested (it would overwrite a settled leg); now covered.
- Wallets (silo migration 0002): `Wallets::open/reserve/release/consume/projection/discrepancies`.
  Authorization balances follow the Ledger by trigger and can't go below zero; reservations are bound
  to their journals by the database; freezes checked, failing closed. PT15 shown with eight concurrent
  processes. A test found that a reservation could be marked settled without a settling journal; the
  database now refuses it. 17 tests.
- Repository created (build step 4, in parallel with security under D28).
- Ledger: accounts, journals and lines (silo migration 0001), `JournalCommand` (contracts
  post-journal-command), `Ledger::openAccount/post/reverse/journal/balances`. Atomic with Audit and
  Outbox through contracts `SiloWork`. The database enforces balance per currency at COMMIT,
  append-only history, one reversal per journal, lines only at posting time, account currency and
  status, one journal per business transaction, and no cross-Silo references. 12 tests (7 on
  PostgreSQL 16); records and `LedgerPosted` validate against contracts 0.2.0.
