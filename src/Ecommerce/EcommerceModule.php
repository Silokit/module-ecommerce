<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce;

use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\SiloWork;
use SiloKit\Contracts\Identity\PersonFinancialPosition;
use SiloKit\Contracts\Identity\ProvidesPersonErasers;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Module\Extension;
use SiloKit\Contracts\Module\Provider;
use SiloKit\Contracts\Module\Services;
use SiloKit\Contracts\Time\Clock;
use SiloKit\Ecommerce\Erasure\EcommercePersonEraser;
use SiloKit\Ecommerce\Erasure\PersonFinances;
use SiloKit\Ecommerce\Escrow\Escrows;
use SiloKit\Ecommerce\Escrow\GigEscrows;
use SiloKit\Ecommerce\Escrow\Shortfalls;
use SiloKit\Ecommerce\Fee\Fees;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Order\Orders;
use SiloKit\Ecommerce\Payment\PayerAccounts;
use SiloKit\Ecommerce\Payment\PaymentIntents;
use SiloKit\Ecommerce\Payment\Payouts;
use SiloKit\Ecommerce\Payment\SplitCollections;
use SiloKit\Ecommerce\Payment\SupplierPayouts;
use SiloKit\Ecommerce\Payment\TestProvider;
use SiloKit\Ecommerce\Payment\WebhookSecrets;
use SiloKit\Ecommerce\Payment\Webhooks;
use SiloKit\Ecommerce\Reconciliation\Reconciler;
use SiloKit\Ecommerce\Wallet\Wallets;

/**
 * The financial engine and commerce as an application gets them (D36): `$kit->extension('ecommerce')`,
 * booted by Core from silokit.yaml. Every service shares Core's units of work, Policy, freeze checks
 * and Sniffer Dog signals. Only the test payment provider is available: real money is blocked (§19).
 *
 * Runtime configuration: `webhook_secrets` (secret reference => secret, from the environment or a
 * vault; never silokit.yaml); `receivable_grace_days` (D56, default 7); `test_provider_state` (development only: a
 * file the test provider keeps its collections in, so a web app's checkout can be paid on a page of its own).
 */
final class EcommerceModule implements Provider, Extension, PersonFinancialPosition, ProvidesPersonErasers
{
    private function __construct(
        public readonly SiloWork $work,
        public readonly Ledger $ledger,
        public readonly Wallets $wallets,
        public readonly Fees $fees,
        public readonly Escrows $escrows,
        public readonly Orders $orders,
        public readonly PaymentIntents $payments,
        public readonly Webhooks $webhooks,
        public readonly Payouts $payouts,
        public readonly Shortfalls $shortfalls,
        public readonly GigEscrows $gigEscrows,
        public readonly TestProvider $testProvider,
        public readonly SplitCollections $splits,
        public readonly SupplierPayouts $supplierPayouts,
        private readonly Clock $clock,
        /** D75: a PERSONA's linked accounts at a provider; the money and the balance stay there. */
        public readonly PayerAccounts $payers,
    ) {
    }

    public static function name(): string
    {
        return 'ecommerce';
    }

    public static function after(): array
    {
        return ['security'];
    }

    public static function boot(Services $services): Extension
    {
        $clock = $services->clock();
        $auth = $services->authorization();
        $freezes = $services->freezes();
        $signals = $services->signals();
        $secrets = $services->config()['webhook_secrets'] ?? [];
        $ledger = new Ledger($clock);
        $wallets = new Wallets($ledger, $freezes, $clock);
        $fees = new Fees($ledger, $wallets, $auth, $clock);
        $escrows = new Escrows($ledger, $wallets, $auth, $freezes, $clock, $fees);
        $orders = new Orders($escrows, $auth, $clock, $signals);
        $config = $services->config();
        $test = new TestProvider(\is_string($config['test_provider_state'] ?? null) ? $config['test_provider_state'] : null);
        $payers = new PayerAccounts([TestProvider::NAME => $test], $services->work(), $auth, $freezes, $clock);
        $splits = new SplitCollections([TestProvider::NAME => $test], $services->work(), $ledger, $auth, $freezes, $clock,
            (int) ($config['receivable_grace_days'] ?? SplitCollections::DEFAULT_GRACE_DAYS), $payers);
        $payments = new PaymentIntents([TestProvider::NAME => $test], $escrows, $auth, $clock, $orders, $splits);
        $webhooks = new Webhooks($payments, new class (\is_array($secrets) ? $secrets : []) implements WebhookSecrets {
            /** @param array<string, string> $secrets */
            public function __construct(private readonly array $secrets)
            {
            }

            public function secret(string $secretRef): string
            {
                return $this->secrets[$secretRef] ?? throw new SiloKitException(ErrorCode::WebhookRejected, 'Unknown webhook secret reference.');
            }
        }, $clock, $signals);
        $payouts = new Payouts($ledger, $wallets, $auth, $freezes, $services->recoveryPause(), $clock, $splits);
        $supplierPayouts = new SupplierPayouts([TestProvider::NAME => $test], $services->work(), $ledger, $auth, $freezes, $services->recoveryPause(), $clock,
            $splits, $payouts);

        return new self($services->work(), $ledger, $wallets, $fees, $escrows, $orders, $payments, $webhooks, $payouts,
            new Shortfalls($ledger, $wallets, $auth), new GigEscrows($escrows, $payments, $auth, $clock), $test, $splits, $supplierPayouts, $clock, $payers);
    }

    /** D68: an erasure is refused while a PERSONA holds money, a payout is in flight or an escrow is open. */
    public function hasUnsettledFundsFor(SiloContext $silo, array $personaIds): bool
    {
        return (new PersonFinances($this->work))->hasUnsettledFundsFor($silo, $personaIds);
    }

    /** D68: an erasure is refused while a PERSONA is party to an open dispute. */
    public function hasOpenDisputesFor(SiloContext $silo, array $personaIds): bool
    {
        return (new PersonFinances($this->work))->hasOpenDisputesFor($silo, $personaIds);
    }

    public function personErasers(): array
    {
        return [new EcommercePersonEraser()];
    }

    /** Reconciliation, acting in each Silo as the context $contextFor gives (a finance service principal or persona). */
    public function reconciler(\Closure $contextFor): Reconciler
    {
        return new Reconciler($this->work, $this->payments, $this->wallets, $contextFor, $this->clock, $this->supplierPayouts, $this->splits);
    }
}
