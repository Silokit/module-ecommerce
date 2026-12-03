<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Escrow;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Ecommerce\Ledger\JournalCommand;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Wallet\Wallets;

/**
 * Chargeback shortfall (F3, approved 3 Dec 2026; rule chargeback.shortfall). The escrow's payee (the
 * seller) bears it, as a reversal_receivable they own. collect() takes what their available wallet
 * balance covers, never making it negative; a frozen wallet shows nothing available, so nothing is
 * taken. writeOff() moves what can't be collected to the platform's loss account, only by an
 * authorized, audited decision with a reason.
 */
final class Shortfalls
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly Wallets $wallets,
        private readonly Authorization $authorization,
    ) {
    }

    /** The payee's receivable account for a currency, opened on first use. */
    public static function receivableAccount(Ledger $ledger, WorkTransaction $tx, SiloContext $actor, Id $payee, Currency $currency): string
    {
        $code = 'reversal_receivable:' . strtolower($payee->value) . ':' . strtolower($currency->code);

        return ($ledger->accountByCode($tx, $code) ?? $ledger->openAccount($tx, $actor, $code, 'asset', 'reversal_receivable', $currency, $payee))['account_id'];
    }

    /** What the payee still owes for chargebacks in a currency. */
    public function owed(WorkTransaction $tx, SiloContext $actor, Id $payee, Currency $currency): Money
    {
        $account = self::receivableAccount($this->ledger, $tx, $actor, $payee, $currency);

        return Money::of((int) ($this->ledger->balances($tx, [$account])[$account]['net'] ?? '0'), $currency);
    }

    /** Takes what the payee's available balance covers, up to what they owe. Returns the amount collected. */
    public function collect(WorkTransaction $tx, SiloContext $actor, Id $payee, Currency $currency): Money
    {
        $this->authorization->authorize(new PolicyRequest($actor, 'COLLECT', 'reversal_receivable', $payee->value, ['currency' => $currency->code]), sensitive: true);
        $owed = $this->owed($tx, $actor, $payee, $currency);
        $wallet = $this->wallets->open($tx, $actor, $payee, $currency);
        $available = (int) $this->wallets->projection($tx, $actor, Id::of(IdType::Wallet, $wallet['wallet_id']))['balances']['available'];
        $amount = Money::of(min($owed->minor, max(0, $available)), $currency);
        if ($amount->isZero()) {
            return $amount;
        }
        $journal = $this->journal($tx, $actor, 'shortfall_collection', $wallet['available_account_id'], self::receivableAccount($this->ledger, $tx, $actor, $payee, $currency),
            $amount, "Chargeback shortfall collected from {$payee->value}");
        $tx->audit()->record($actor, 'COLLECT', 'reversal_receivable', $payee->value, AuditResult::Success, null, ['owed' => $owed->toContract()],
            ['collected' => $amount->toContract(), 'journal_id' => $journal['journal_id']]);

        return $amount;
    }

    /** Moves an uncollectable amount to the platform's loss account (sensitive, audited, with a reason). */
    public function writeOff(WorkTransaction $tx, SiloContext $actor, Id $payee, Money $amount, string $reason): array
    {
        if ($amount->isZero() || trim($reason) === '' || mb_strlen($reason) > 2000) {
            throw ContractViolation::validation('A write-off names a positive amount and a reason of 1–2000 characters.');
        }
        $this->authorization->authorize(new PolicyRequest($actor, 'WRITE_OFF', 'reversal_receivable', $payee->value, ['amount' => $amount->toContract()]), sensitive: true);
        $owed = $this->owed($tx, $actor, $payee, $amount->currency);
        if ($amount->compare($owed) > 0) {
            throw new SiloKitException(ErrorCode::InsufficientFunds, 'A write-off cannot exceed what is owed.');
        }
        $loss = $this->ledger->ensureAccount($tx, $actor, 'loss:chargebacks:' . strtolower($amount->currency->code), 'expense', 'loss', $amount->currency)['account_id'];
        $journal = $this->journal($tx, $actor, 'shortfall_write_off', $loss, self::receivableAccount($this->ledger, $tx, $actor, $payee, $amount->currency),
            $amount, "Chargeback shortfall written off for {$payee->value}");
        $tx->audit()->record($actor, 'WRITE_OFF', 'reversal_receivable', $payee->value, AuditResult::Success, $reason, ['owed' => $owed->toContract()],
            ['written_off' => $amount->toContract(), 'journal_id' => $journal['journal_id']]);

        return $journal;
    }

    /** @return array<string, mixed> */
    private function journal(WorkTransaction $tx, SiloContext $actor, string $type, string $debit, string $credit, Money $amount, string $description): array
    {
        return $this->ledger->post($tx, $actor, JournalCommand::fromContract(['transaction_ref' => ['type' => $type, 'id' => Id::generate(IdType::Operation)->value],
            'description' => $description, 'reverses_journal_id' => null, 'fx' => null,
            'lines' => [['account_id' => $debit, 'direction' => 'debit', 'amount' => $amount->toContract()],
                ['account_id' => $credit, 'direction' => 'credit', 'amount' => $amount->toContract()]]]));
    }
}
