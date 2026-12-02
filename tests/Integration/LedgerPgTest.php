<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Integration;

use Opis\JsonSchema\Validator;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Ecommerce\Ledger\JournalCommand;
use SiloKit\Ecommerce\Ledger\Ledger;
use SiloKit\Ecommerce\Tests\Doubles\Fixture;

/** Spec 6.2, 6.3, 6.8, 6.10.1 on a real Silo database. */
final class LedgerPgTest extends PgTestCase
{
    private Ledger $ledger;
    private SiloContext $ctx;
    /** @var array<string, string> code => account_id */
    private array $acc = [];

    protected function setUp(): void
    {
        $this->ledger = new Ledger(self::$clock);
        $silo = 'SILO-L' . strtoupper(bin2hex(random_bytes(3)));
        $this->ctx = Fixture::context($silo);
        foreach ([['custody', 'asset', 'custody', 'ZAR'], ['escrow', 'liability', 'escrow_liability', 'ZAR'], ['fees', 'revenue', 'other', 'ZAR'],
            ['custody_usd', 'asset', 'custody', 'USD']] as [$code, $type, $purpose, $cur]) {
            $this->acc[$code] = self::in($this->ctx, fn (WorkTransaction $tx): array => $this->ledger->openAccount($tx, $this->ctx, $code, $type, $purpose, Currency::of($cur)))['account_id'];
        }
    }

    private function cmd(string $ref, array $lines, ?array $fx = null): JournalCommand
    {
        return JournalCommand::fromContract(['transaction_ref' => ['type' => 'escrow_funding', 'id' => $ref], 'description' => "funding {$ref}",
            'lines' => array_map(fn (array $l): array => ['account_id' => $this->acc[$l[0]] ?? $l[0], 'direction' => $l[1], 'amount' => ['amount' => $l[2], 'currency' => $l[3] ?? 'ZAR']], $lines),
            'reverses_journal_id' => null, 'fx' => $fx]);
    }

    private function post(JournalCommand $c, ?SiloContext $ctx = null): array
    {
        $ctx ??= $this->ctx;

        return self::in($ctx, fn (WorkTransaction $tx): array => $this->ledger->post($tx, $ctx, $c));
    }

    private function net(string $code): string
    {
        return self::in($this->ctx, fn (WorkTransaction $tx): array => $this->ledger->balances($tx, [$this->acc[$code]]))[$this->acc[$code]]['net'];
    }

    private static function code(callable $fn): ?ErrorCode
    {
        try {
            $fn();
        } catch (SiloKitException $e) {
            return $e->errorCode;
        }

        return null;
    }

    private static function rows(string $sql): int
    {
        return (int) self::$admin->query($sql)->fetchColumn();
    }

    private static function valid(mixed $doc, string $schema): void
    {
        $v = new Validator();
        $v->resolver()->registerPrefix('https://silokit.local/contracts/', \dirname(__DIR__, 2) . '/.contracts/');
        $r = $v->validate(json_decode((string) json_encode($doc)), "https://silokit.local/contracts/{$schema}");
        self::assertTrue($r->isValid(), $schema . ': ' . json_encode($doc));
    }

    public function testAPostedJournalCommitsWithItsAuditAndEventAndMatchesTheContract(): void
    {
        $j = $this->post($this->cmd('esc_1', [['custody', 'debit', '10000'], ['escrow', 'credit', '9500'], ['fees', 'credit', '500']]));
        self::valid($j, 'schemas/ledger/journal.schema.json');
        self::assertSame($j, self::in($this->ctx, fn (WorkTransaction $tx) => $this->ledger->journal($tx, Id::of(IdType::Journal, $j['journal_id']))), 'reads back exactly');
        self::assertSame(['10000', '-9500', '-500'], [$this->net('custody'), $this->net('escrow'), $this->net('fees')]);

        self::assertSame(1, self::rows("SELECT count(*) FROM silokit_audit_records WHERE audit_id = '{$j['audit_id']}'"));
        $event = json_decode((string) self::$admin->query("SELECT event FROM silokit_outbox_messages WHERE event->'aggregate'->>'id' = '{$j['journal_id']}'")->fetchColumn(), true);
        self::assertSame('LedgerPosted', $event['event_type']);
        self::valid($event['data'], 'events/LedgerPosted.v1.schema.json');

        $account = self::$admin->query("SELECT account_id, silo_id, code, type, purpose, currency, owner_persona_id, status FROM ecommerce_accounts WHERE account_id = '{$this->acc['escrow']}'")->fetch();
        self::valid($account, 'schemas/ledger/account.schema.json');
    }

    public function testOneJournalPerBusinessTransaction(): void
    {
        $c = $this->cmd('esc_2', [['custody', 'debit', '700'], ['escrow', 'credit', '700']]);
        $first = $this->post($c);
        self::assertSame($first['journal_id'], $this->post($c)['journal_id'], 'a retried post returns the same journal');
        self::assertSame(1, self::rows("SELECT count(*) FROM ecommerce_journals WHERE transaction_id = 'esc_2'"));
        self::assertSame('700', $this->net('custody'), 'posted once');
        self::assertSame(ErrorCode::IdempotencyConflict, self::code(fn () => $this->post($this->cmd('esc_2', [['custody', 'debit', '701'], ['escrow', 'credit', '701']]))));
    }

    public function testNothingUnbalancedOrMismatchedIsWrittenNotEvenItsAudit(): void
    {
        $audits = self::rows("SELECT count(*) FROM silokit_audit_records WHERE silo_id = '{$this->ctx->siloId->value}'");
        self::assertSame(ErrorCode::LedgerUnbalanced, self::code(fn () => $this->post($this->cmd('bad1', [['custody', 'debit', '100'], ['escrow', 'credit', '99']]))));
        self::assertSame(ErrorCode::CurrencyMismatch, self::code(fn () => $this->post($this->cmd('bad2', [['custody_usd', 'debit', '100'], ['escrow', 'credit', '100']]))));
        $other = Fixture::context('SILO-ELSEWHERE');
        $foreign = self::in($other, fn (WorkTransaction $tx): array => $this->ledger->openAccount($tx, $other, 'theirs', 'asset', 'custody', Currency::of('ZAR')))['account_id'];
        self::assertSame(ErrorCode::ValidationFailed, self::code(fn () => $this->post($this->cmd('bad3', [[$foreign, 'debit', '100'], ['escrow', 'credit', '100']]))), "another Silo's account is unknown here");
        self::assertSame($audits, self::rows("SELECT count(*) FROM silokit_audit_records WHERE silo_id = '{$this->ctx->siloId->value}'"));
        self::assertSame(0, self::rows("SELECT count(*) FROM ecommerce_journals WHERE transaction_id LIKE 'bad%'"));
    }

    public function testReversalCompensatesOnceAndIsNeverItselfReversed(): void
    {
        $j = $this->post($this->cmd('esc_3', [['custody', 'debit', '2500'], ['escrow', 'credit', '2500']]));
        $id = Id::of(IdType::Journal, $j['journal_id']);
        $r = self::in($this->ctx, fn (WorkTransaction $tx): array => $this->ledger->reverse($tx, $this->ctx, $id, 'duplicate funding'));
        self::valid($r, 'schemas/ledger/journal.schema.json');
        self::assertSame([['type' => 'reversal', 'id' => $j['journal_id']], $j['journal_id'], ['credit', 'debit']],
            [$r['transaction_ref'], $r['reverses_journal_id'], array_column($r['lines'], 'direction')]);
        self::assertSame(['0', '0'], [$this->net('custody'), $this->net('escrow')]);
        self::assertSame($j, self::in($this->ctx, fn (WorkTransaction $tx) => $this->ledger->journal($tx, $id)), 'the original is untouched');

        self::assertSame(ErrorCode::InvalidTransition, self::code(fn () => self::in($this->ctx, fn (WorkTransaction $tx) => $this->ledger->reverse($tx, $this->ctx, $id, 'again'))));
        self::assertSame(ErrorCode::InvalidTransition, self::code(fn () => self::in($this->ctx, fn (WorkTransaction $tx) => $this->ledger->reverse($tx, $this->ctx, Id::of(IdType::Journal, $r['journal_id']), 'undo'))));
        self::assertSame(ErrorCode::ResourceNotFound, self::code(fn () => self::in(Fixture::context('SILO-ELSEWHERE'), fn (WorkTransaction $tx) => $this->ledger->reverse($tx, $this->ctx, $id, 'x'))), "invisible from another Silo");
    }

    public function testFxJournalsBalancePerCurrencyThroughClearing(): void
    {
        $fx = ['from' => 'USD', 'to' => 'ZAR', 'rate' => '18.5', 'source' => 'provider-quote-7', 'quoted_at' => '2026-12-02T09:59:00Z'];
        $usdClearing = self::in($this->ctx, fn (WorkTransaction $tx): array => $this->ledger->openAccount($tx, $this->ctx, 'fx_usd', 'asset', 'fx_clearing', Currency::of('USD')))['account_id'];
        $zarClearing = self::in($this->ctx, fn (WorkTransaction $tx): array => $this->ledger->openAccount($tx, $this->ctx, 'fx_zar', 'asset', 'fx_clearing', Currency::of('ZAR')))['account_id'];
        $j = $this->post($this->cmd('conv_1', [[$usdClearing, 'debit', '100', 'USD'], ['custody_usd', 'credit', '100', 'USD'],
            ['custody', 'debit', '1850'], [$zarClearing, 'credit', '1850']], $fx));
        self::assertSame($fx, $j['fx']);
        self::valid($j, 'schemas/ledger/journal.schema.json');
    }

    public function testAClosedAccountTakesNoNewPostings(): void
    {
        self::in($this->ctx, fn (WorkTransaction $tx) => $tx->connection()->exec("UPDATE ecommerce_accounts SET status = 'closed' WHERE account_id = '{$this->acc['fees']}'"));
        self::assertSame(ErrorCode::InvalidTransition, self::code(fn () => $this->post($this->cmd('late', [['custody', 'debit', '1'], ['fees', 'credit', '1']]))));
    }

    /** The database refuses what the code would never do, so no other path can do it either. */
    public function testTheDatabaseEnforcesTheInvariantsOnItsOwn(): void
    {
        $j = $this->post($this->cmd('esc_db', [['custody', 'debit', '300'], ['escrow', 'credit', '300']]));
        $journal = static fn (): string => Id::generate(IdType::Journal)->value;
        $insert = function (string $id, string $ref) {
            return "INSERT INTO ecommerce_journals (journal_id, transaction_type, transaction_id, description, posted_at, correlation_id, audit_id)
                VALUES ('{$id}', 't', '{$ref}', 'd', now(), '{$this->ctx->correlationId->value}', 'aud_" . str_repeat('A', 26) . "')";
        };
        $line = fn (string $id, int $n, string $code, string $dir, int $amt, string $cur = 'ZAR'): string => "INSERT INTO ecommerce_journal_lines
            (journal_id, line_no, account_id, direction, amount_minor, currency) VALUES ('{$id}', {$n}, '{$this->acc[$code]}', '{$dir}', {$amt}, '{$cur}')";
        $other = Fixture::context('SILO-ELSEWHERE');

        $attempts = [
            'unbalanced' => [$this->ctx, function () use ($journal, $insert, $line): array { $id = $journal(); return [$insert($id, 'u1'), $line($id, 1, 'custody', 'debit', 5), $line($id, 2, 'escrow', 'credit', 4)]; }],
            'one line' => [$this->ctx, function () use ($journal, $insert, $line): array { $id = $journal(); return [$insert($id, 'u2'), $line($id, 1, 'custody', 'debit', 5)]; }],
            'no lines' => [$this->ctx, fn (): array => [$insert($journal(), 'u3')]],
            'line added later' => [$this->ctx, fn (): array => [$line($j['journal_id'], 3, 'custody', 'debit', 1)]],
            'currency not the account\'s' => [$this->ctx, function () use ($journal, $insert, $line): array { $id = $journal(); return [$insert($id, 'u4'), $line($id, 1, 'custody', 'debit', 5, 'USD'), $line($id, 2, 'escrow', 'credit', 5, 'USD')]; }],
            'edit a journal' => [$this->ctx, fn (): array => ["UPDATE ecommerce_journals SET description = 'x' WHERE journal_id = '{$j['journal_id']}'"]],
            'edit a line' => [$this->ctx, fn (): array => ["UPDATE ecommerce_journal_lines SET amount_minor = 1 WHERE journal_id = '{$j['journal_id']}'"]],
            'reopen or retype an account' => [$this->ctx, fn (): array => ["UPDATE ecommerce_accounts SET status = 'open' WHERE account_id = '{$this->acc['escrow']}'"]],
            "another Silo's account" => [$other, function () use ($journal, $insert, $line): array { $id = $journal(); return [$insert($id, 'x1'), $line($id, 1, 'custody', 'debit', 5), $line($id, 2, 'escrow', 'credit', 5)]; }],
        ];
        foreach ($attempts as $what => [$ctx, $sql]) {
            try {
                self::in($ctx, function (WorkTransaction $tx) use ($sql): void {
                    foreach ($sql() as $statement) {
                        $tx->connection()->exec($statement);
                    }
                });
                $allowed = true;
            } catch (\PDOException) {
                $allowed = false;
            }
            self::assertFalse($allowed, "Allowed: {$what}");
        }
        foreach (["DELETE FROM ecommerce_journal_lines", "DELETE FROM ecommerce_journals", "TRUNCATE ecommerce_journal_lines", "DELETE FROM ecommerce_accounts"] as $sql) {
            try {
                self::$admin->exec($sql);
                $allowed = true;
            } catch (\PDOException) {
                $allowed = false;
            }
            self::assertFalse($allowed, "Owner allowed: {$sql}");
        }
        self::assertSame(['300', '-300'], [$this->net('custody'), $this->net('escrow')]);
    }
}
