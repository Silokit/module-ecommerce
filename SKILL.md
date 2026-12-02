---
name: silokit-module-ecommerce
description: Use when code records or spends money: ledger journals and accounts, wallets, reservations, balances.
---

1. Do money work inside `SiloWork::run($context, fn (WorkTransaction $tx) => …)`, so the journal,
   your state change, the Audit record and the event commit together.
2. Post with `Ledger::post($tx, $context, JournalCommand::fromContract($command))`. Use a stable
   `transaction_ref` (for example `{"type": "escrow_funding", "id": $escrowId}`): retrying returns the
   same journal, never a second one.
3. Amounts are minor-unit integer strings with a currency (`{"amount": "10000", "currency": "ZAR"}`).
   Two currencies in one journal need `fx` (rate and source) and clearing accounts.
4. Never update or delete ledger rows. Correct with `Ledger::reverse()`, once per journal.
5. Authorize the money movement under Policy before posting; the Ledger doesn't decide who may move
   money.
6. To spend from a wallet, `Wallets::reserve($tx, $context, $walletId, $amount, $operationId)` first,
   then call the provider outside the transaction, then `consume()` (money left) or `release()` (it
   didn't). If the provider's answer is unknown, leave the reservation active until it's verified.
