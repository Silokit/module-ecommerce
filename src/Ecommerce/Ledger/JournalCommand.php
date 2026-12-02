<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Ledger;

use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Ledger\Direction;
use SiloKit\Contracts\Ledger\JournalLine;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Contracts\Money\Money;
use SiloKit\Contracts\Time\Timestamp;

/**
 * A validated contracts `ledger/post-journal-command` (internal: no public endpoint posts arbitrary
 * journals). Shape only; balance against real account currencies is checked when posting
 * (JournalRules), and again by the database at COMMIT.
 */
final class JournalCommand
{
    private const RATE = '/^(0|[1-9]\d*)(\.\d{1,18})?$/D';

    /**
     * @param list<JournalLine> $lines
     * @param array{from: string, to: string, rate: string, source: string, quoted_at: string}|null $fx
     */
    private function __construct(
        public readonly string $transactionType,
        public readonly string $transactionId,
        public readonly string $description,
        public readonly array $lines,
        public readonly ?Id $reversesJournalId,
        public readonly ?array $fx,
    ) {
    }

    /** @param array<string, mixed> $command */
    public static function fromContract(array $command): self
    {
        $keys = ['transaction_ref', 'description', 'lines', 'reverses_journal_id', 'fx'];
        if (array_diff($keys, array_keys($command)) !== [] || array_diff(array_keys($command), $keys) !== []) {
            throw ContractViolation::validation('A journal command has exactly: ' . implode(', ', $keys) . '.');
        }
        $ref = $command['transaction_ref'];
        if (!\is_array($ref) || array_keys($ref) != ['type', 'id'] && array_keys($ref) != ['id', 'type']
            || !\is_string($ref['type']) || !\is_string($ref['id']) || trim($ref['type']) === '' || trim($ref['id']) === ''
            || \strlen($ref['type']) > 64 || \strlen($ref['id']) > 128) {
            throw ContractViolation::validation('transaction_ref is {"type", "id"}, both non-empty.');
        }
        if (!\is_string($command['description']) || mb_strlen($command['description']) > 500) {
            throw ContractViolation::validation('description is a string of at most 500 characters.');
        }
        if (!\is_array($command['lines']) || !array_is_list($command['lines']) || \count($command['lines']) < 2 || \count($command['lines']) > 200) {
            throw ContractViolation::validation('A journal has 2–200 lines.');
        }
        $lines = [];
        foreach ($command['lines'] as $line) {
            if (!\is_array($line) || array_diff(['account_id', 'direction', 'amount'], array_keys($line)) !== [] || \count($line) !== 3
                || !\is_string($line['account_id']) || !\is_string($line['direction']) || !\is_array($line['amount'])) {
                throw ContractViolation::validation('A line is {"account_id", "direction", "amount"}.');
            }
            $direction = Direction::tryFrom($line['direction']) ?? throw ContractViolation::validation('direction is debit or credit.');
            $amount = Money::fromContract($line['amount']);
            if ($amount->isZero()) {
                throw ContractViolation::validation('Line amounts are positive.');
            }
            $lines[] = new JournalLine(Id::of(IdType::Account, $line['account_id'])->value, $direction, $amount);
        }
        $reverses = $command['reverses_journal_id'];
        if ($reverses !== null && !\is_string($reverses)) {
            throw ContractViolation::validation('reverses_journal_id is a journal id or null.');
        }

        return new self($ref['type'], $ref['id'], $command['description'], $lines,
            $reverses === null ? null : Id::of(IdType::Journal, $reverses), self::fx($command['fx'], $lines));
    }

    /** @param list<JournalLine> $lines @return array<string, string>|null */
    private static function fx(mixed $fx, array $lines): ?array
    {
        $currencies = array_values(array_unique(array_map(static fn (JournalLine $l): string => $l->amount->currency->code, $lines)));
        if ($fx === null) {
            if (\count($currencies) > 1) {
                // Spec 6.8: conversions go through clearing accounts and record the rate and its source.
                throw ContractViolation::validation('A journal in more than one currency records its exchange rate (fx).');
            }

            return null;
        }
        $keys = ['from', 'to', 'rate', 'source', 'quoted_at'];
        if (!\is_array($fx) || array_diff($keys, array_keys($fx)) !== [] || \count($fx) !== 5
            || array_filter($fx, static fn ($v): bool => !\is_string($v)) !== []
            || preg_match(self::RATE, $fx['rate']) !== 1 || preg_match('/^0(\.0+)?$/D', $fx['rate']) === 1 || trim($fx['source']) === '') {
            throw ContractViolation::validation('fx is {"from", "to", "rate", "source", "quoted_at"} with a positive decimal rate.');
        }
        Currency::of($fx['from']);
        Currency::of($fx['to']);
        Timestamp::parse($fx['quoted_at']);
        $named = [$fx['from'], $fx['to']];
        sort($named);
        sort($currencies);
        if ($fx['from'] === $fx['to'] || $named !== $currencies) {
            throw ContractViolation::validation('fx names exactly the two currencies the journal uses.');
        }

        return $fx;
    }

    /** @return array<string, mixed> the command again, in contract form */
    public function toContract(): array
    {
        return [
            'transaction_ref' => ['type' => $this->transactionType, 'id' => $this->transactionId],
            'description' => $this->description,
            'lines' => array_map(static fn (JournalLine $l): array => ['account_id' => $l->accountId, 'direction' => $l->direction->value, 'amount' => $l->amount->toContract()], $this->lines),
            'reverses_journal_id' => $this->reversesJournalId?->value,
            'fx' => $this->fx,
        ];
    }
}
