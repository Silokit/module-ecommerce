<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

/**
 * A bank account to pay out to, as the payee gave it. Passed to the provider and never stored
 * (adapter-port rule 7): keep the provider's destination reference and masked() instead. Not
 * serializable, and its string form is masked, so it does not end up in logs by accident.
 */
final class PayoutDestination implements \Stringable
{
    public function __construct(
        public readonly string $country,
        public readonly string $currency,
        public readonly string $bankCode,
        #[\SensitiveParameter] private readonly string $accountNumber,
        #[\SensitiveParameter] public readonly string $holderName,
        /** personal or business */
        public readonly string $accountType,
        /** identity_number, passport_number or business_registration_number */
        public readonly string $documentType,
        #[\SensitiveParameter] private readonly string $documentNumber,
    ) {
        if (preg_match('/^[0-9]{6,20}$/D', $accountNumber) !== 1 || trim($holderName) === '' || trim($bankCode) === ''
            || !\in_array($accountType, ['personal', 'business'], true)
            || !\in_array($documentType, ['identity_number', 'passport_number', 'business_registration_number'], true)
            || trim($documentNumber) === '' || preg_match('/^[A-Z]{2}$/D', $country) !== 1 || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new \InvalidArgumentException('Incomplete payout destination.');
        }
    }

    public function accountNumber(): string
    {
        return $this->accountNumber;
    }

    public function documentNumber(): string
    {
        return $this->documentNumber;
    }

    /** For display and records: the last four digits only. */
    public function masked(): string
    {
        return '****' . substr($this->accountNumber, -4);
    }

    public function __toString(): string
    {
        return "{$this->bankCode} {$this->masked()}";
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['bank_code' => $this->bankCode, 'account' => $this->masked()];
    }

    public function __serialize(): array
    {
        throw new \LogicException('A payout destination is never stored.');
    }
}
