<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Ecommerce\Ledger\JournalCommand;

final class JournalCommandTest extends TestCase
{
    private static string $a;
    private static string $b;

    public static function setUpBeforeClass(): void
    {
        self::$a = Id::generate(IdType::Account)->value;
        self::$b = Id::generate(IdType::Account)->value;
    }

    private static function command(array $override = []): array
    {
        return array_replace([
            'transaction_ref' => ['type' => 'escrow_funding', 'id' => 'esc_1'],
            'description' => 'Fund escrow',
            'lines' => [
                ['account_id' => self::$a, 'direction' => 'debit', 'amount' => ['amount' => '10000', 'currency' => 'ZAR']],
                ['account_id' => self::$b, 'direction' => 'credit', 'amount' => ['amount' => '10000', 'currency' => 'ZAR']],
            ],
            'reverses_journal_id' => null,
            'fx' => null,
        ], $override);
    }

    private static function refused(array $command): ErrorCode
    {
        try {
            JournalCommand::fromContract($command);
        } catch (SiloKitException $e) {
            return $e->errorCode;
        }
        self::fail('Accepted ' . json_encode($command));
    }

    public function testAValidCommandRoundTrips(): void
    {
        self::assertSame(self::command(), JournalCommand::fromContract(self::command())->toContract());
    }

    public function testShapeIsExact(): void
    {
        $line = self::command()['lines'][0];
        foreach ([
            array_diff_key(self::command(), ['fx' => 1]),
            self::command() + ['extra' => 1],
            self::command(['transaction_ref' => ['type' => 'x']]),
            self::command(['transaction_ref' => ['type' => ' ', 'id' => 'y']]),
            self::command(['description' => str_repeat('a', 501)]),
            self::command(['lines' => [$line]]),
            self::command(['lines' => [$line, ['direction' => 'credit'] + $line + ['memo' => 'x']]]),
            self::command(['lines' => [$line, ['direction' => 'sideways'] + $line]]),
            self::command(['lines' => [$line, ['amount' => ['amount' => '0', 'currency' => 'ZAR']] + $line]]),
            self::command(['lines' => [$line, ['amount' => ['amount' => '-5', 'currency' => 'ZAR']] + $line]]),
            self::command(['lines' => [$line, ['amount' => ['amount' => '1.50', 'currency' => 'ZAR']] + $line]]),
            self::command(['lines' => [$line, ['account_id' => 'jnl_' . substr(self::$a, 4)] + $line]]),
            self::command(['reverses_journal_id' => 42]),
        ] as $bad) {
            self::assertSame(ErrorCode::ValidationFailed, self::refused($bad));
        }
    }

    public function testMoreThanOneCurrencyNeedsAnExchangeRateNamingExactlyThoseCurrencies(): void
    {
        $lines = [
            ['account_id' => self::$a, 'direction' => 'debit', 'amount' => ['amount' => '1850', 'currency' => 'ZAR']],
            ['account_id' => self::$b, 'direction' => 'credit', 'amount' => ['amount' => '1850', 'currency' => 'ZAR']],
            ['account_id' => self::$a, 'direction' => 'debit', 'amount' => ['amount' => '100', 'currency' => 'USD']],
            ['account_id' => self::$b, 'direction' => 'credit', 'amount' => ['amount' => '100', 'currency' => 'USD']],
        ];
        $fx = ['from' => 'USD', 'to' => 'ZAR', 'rate' => '18.5', 'source' => 'provider-quote-7', 'quoted_at' => '2026-12-02T09:59:00Z'];
        self::assertSame(ErrorCode::ValidationFailed, self::refused(self::command(['lines' => $lines])), 'spec 6.8: rate and source recorded');
        self::assertSame($fx, JournalCommand::fromContract(self::command(['lines' => $lines, 'fx' => $fx]))->fx);
        foreach ([['rate' => '0'], ['rate' => '0.000'], ['rate' => '1e3'], ['rate' => '-1'], ['source' => ' '], ['to' => 'EUR'], ['to' => 'USD'],
            ['quoted_at' => 'yesterday'], ['from' => 'XXX']] as $change) {
            self::assertSame(ErrorCode::ValidationFailed, self::refused(self::command(['lines' => $lines, 'fx' => $change + $fx])), json_encode($change));
        }
        self::assertSame(ErrorCode::ValidationFailed, self::refused(self::command(['fx' => $fx])), 'fx on a one-currency journal names a currency it does not use');
    }
}
