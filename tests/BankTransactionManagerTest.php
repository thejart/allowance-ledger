<?php

use PHPUnit\Framework\TestCase;

/**
 * Runs against the MySQL/MariaDB in .env.test, like LedgerManagerTest.
 * Creates its own ledger + bank tables so the FK is exercised for real.
 */
class BankTransactionManagerTest extends TestCase
{
    private static PDO $pdo;
    private static string $ledgerTable = 'test_bank_ledger';
    private static string $bankTable = 'test_bank_transaction';
    private BankTransactionManager $manager;

    public static function setUpBeforeClass(): void
    {
        [$user, $password, $database] = array_map('trim', explode("\n", file_get_contents(__DIR__ . '/../.env.test')));
        self::$pdo = new PDO("mysql:host=127.0.0.1;port=3306;dbname={$database};charset=utf8mb4", $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        self::dropTables();

        // Built from the real migration, renamed to the test tables
        $migration = file_get_contents(__DIR__ . '/../migrations/001-bank-transaction.sql');
        $migration = str_replace(['`ledger`', '`bank_transaction`'], ['`' . self::$ledgerTable . '`', '`' . self::$bankTable . '`'], $migration);
        $migration = preg_replace('/^--.*$/m', '', $migration);

        self::$pdo->exec("
            CREATE TABLE `" . self::$ledgerTable . "` (
                `id`          int(11)      NOT NULL AUTO_INCREMENT,
                `credit`      tinyint(1)   DEFAULT NULL,
                `description` varchar(32)  DEFAULT NULL,
                `amount`      double(8,2)  DEFAULT NULL,
                `time`        timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `cleared`     tinyint(1)   NOT NULL DEFAULT '0',
                PRIMARY KEY (`id`),
                UNIQUE KEY `time` (`time`)
            ) ENGINE=MyISAM DEFAULT CHARSET=latin1
        ");
        foreach (array_filter(array_map('trim', explode(';', $migration))) as $statement) {
            self::$pdo->exec($statement);
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::dropTables();
    }

    private static function dropTables(): void
    {
        self::$pdo->exec("DROP TABLE IF EXISTS `" . self::$bankTable . "`");
        self::$pdo->exec("DROP TABLE IF EXISTS `" . self::$ledgerTable . "`");
    }

    protected function setUp(): void
    {
        self::$pdo->exec("DELETE FROM `" . self::$bankTable . "`");
        self::$pdo->exec("DELETE FROM `" . self::$ledgerTable . "`");
        $this->manager = new BankTransactionManager(self::$pdo, self::$ledgerTable, self::$bankTable);
    }

    // --- helpers ---

    private function ledger(string $description, float $amount, string $time, bool $credit = false): int
    {
        $stmt = self::$pdo->prepare("INSERT INTO `" . self::$ledgerTable . "` (description, amount, credit, time) VALUES (?, ?, ?, ?)");
        $stmt->execute([$description, $amount, (int)$credit, $time]);
        return (int)self::$pdo->lastInsertId();
    }

    private function parsed(string $uid, float $amount, string $date = '2026-12-01', string $memo = 'memo'): array
    {
        return [
            'uid' => hash('sha256', $uid), 'bank_txn_number' => $uid, 'posted_date' => $date,
            'purchase_date' => null, 'amount' => $amount, 'type' => 'Check Card Purchase',
            'memo' => $memo, 'balance' => 100.00, 'check_number' => null,
        ];
    }

    private function importOne(string $uid, float $amount, string $date = '2026-12-01'): int
    {
        $this->manager->importTransactions([$this->parsed($uid, $amount, $date)]);
        return (int)self::$pdo->query("SELECT id FROM `" . self::$bankTable . "` WHERE bank_txn_number = " . self::$pdo->quote($uid))->fetchColumn();
    }

    // --- import ---

    public function testImportCountsInsertedAndSkipped(): void
    {
        $this->assertSame([2, 0], $this->manager->importTransactions([$this->parsed('a', -1), $this->parsed('b', -2)]));
        $this->assertSame([1, 2], $this->manager->importTransactions([$this->parsed('a', -1), $this->parsed('b', -2), $this->parsed('c', -3)]));
        $this->assertSame(3, $this->manager->countUnreconciled());
    }

    public function testReimportLeavesMatchesAlone(): void
    {
        $bankId = $this->importOne('a', -5.00);
        $ledgerId = $this->ledger('coffee', 5.00, '2026-12-01 08:00:00');
        $this->manager->match($bankId, $ledgerId);

        $this->manager->importTransactions([$this->parsed('a', -5.00)]);
        $this->assertSame($ledgerId, $this->manager->retrieveBankTransaction($bankId)->ledger_id);
    }

    public function testImportRealCsvEndToEnd(): void
    {
        $csv = "\"Account : x\"\n\"a\"\n\"b\"\nTransaction Number,Date,Description,Memo,Amount Debit,Amount Credit,Balance,Check Number\n"
            . "\"20261201000000[-5:EST]*-16.80*13**Check Card Purchase\",12/01/2026,\"Check Card Purchase\",\"GOOGLE *Workspace Date 12/01/26 123 5817 Card 6742\",-16.80,,12856.42,\n";
        [$inserted] = $this->manager->importTransactions((new BankCsvParser())->parse($csv));
        $this->assertSame(1, $inserted);
        $row = $this->manager->retrieveUnreconciled()[0];
        $this->assertSame(-16.80, $row->amount);
        $this->assertSame('2026-12-01', $row->purchase_date);
        $this->assertSame('GOOGLE *Workspace', $row->displayName);
    }

    // --- match / dismiss ---

    public function testMatchAndUnmatch(): void
    {
        $bankId = $this->importOne('a', -5.00);
        $ledgerId = $this->ledger('coffee', 5.00, '2026-12-01 08:00:00');

        $this->assertTrue($this->manager->match($bankId, $ledgerId));
        $this->assertSame('matched', $this->manager->retrieveBankTransaction($bankId)->status);
        $this->assertSame(0, $this->manager->countUnreconciled());

        $this->assertTrue($this->manager->unmatch($bankId));
        $this->assertSame('unreconciled', $this->manager->retrieveBankTransaction($bankId)->status);
    }

    public function testALedgerEntryMatchesOnlyOneBankTransaction(): void
    {
        $first = $this->importOne('a', -5.00);
        $second = $this->importOne('b', -5.00);
        $ledgerId = $this->ledger('coffee', 5.00, '2026-12-01 08:00:00');

        $this->assertTrue($this->manager->match($first, $ledgerId));
        $this->assertFalse($this->manager->match($second, $ledgerId));
    }

    public function testAMatchedBankTransactionCannotBeRematched(): void
    {
        $bankId = $this->importOne('a', -5.00);
        $this->manager->match($bankId, $this->ledger('coffee', 5.00, '2026-12-01 08:00:00'));
        $this->assertFalse($this->manager->match($bankId, $this->ledger('tea', 5.00, '2026-12-01 09:00:00')));
    }

    public function testMatchingAMissingLedgerEntryFails(): void
    {
        $this->assertFalse($this->manager->match($this->importOne('a', -5.00), 999999));
    }

    public function testDeletingTheLedgerEntryUnmatches(): void
    {
        $bankId = $this->importOne('a', -5.00);
        $ledgerId = $this->ledger('coffee', 5.00, '2026-12-01 08:00:00');
        $this->manager->match($bankId, $ledgerId);

        (new LedgerManager('', '', '', self::$ledgerTable, self::$pdo))->deleteTransaction($ledgerId);
        $this->assertNull($this->manager->retrieveBankTransaction($bankId)->ledger_id);
    }

    public function testDismissAndUndismiss(): void
    {
        $bankId = $this->importOne('a', 10000.00);
        $this->assertTrue($this->manager->dismiss($bankId));
        $this->assertSame('dismissed', $this->manager->retrieveBankTransaction($bankId)->status);
        $this->assertSame(0, $this->manager->countUnreconciled());
        $this->assertFalse($this->manager->dismiss($bankId));

        $this->assertTrue($this->manager->undismiss($bankId));
        $this->assertSame(1, $this->manager->countUnreconciled());
    }

    public function testMatchingADismissedTransactionClearsTheDismissal(): void
    {
        $bankId = $this->importOne('a', -5.00);
        $this->manager->dismiss($bankId);
        $this->assertTrue($this->manager->match($bankId, $this->ledger('coffee', 5.00, '2026-12-01 08:00:00')));
        $this->assertNull($this->manager->retrieveBankTransaction($bankId)->dismissed_at);
    }

    // --- queries ---

    public function testUnmatchedLedgerEntriesExcludeMatchedOnes(): void
    {
        $bankId = $this->importOne('a', -5.00);
        $matched = $this->ledger('coffee', 5.00, '2026-12-01 08:00:00');
        $free = $this->ledger('tea', 3.00, '2026-12-01 09:00:00');
        $this->ledger('out of range', 3.00, '2026-11-01 09:00:00');
        $this->manager->match($bankId, $matched);

        $ids = array_map('intval', array_column($this->manager->retrieveUnmatchedLedgerEntries('2026-11-25', '2026-12-01'), 'id'));
        $this->assertSame([$free], $ids);
    }

    public function testSearchLedgerCandidatesOrdersByClosestAmountAndFilters(): void
    {
        $bank = $this->manager->retrieveBankTransaction($this->importOne('a', -20.00, '2026-12-05'));
        $this->ledger('dinner', 18.00, '2026-12-03 19:00:00');
        $this->ledger('lunch', 20.00, '2026-12-04 12:00:00');
        $this->ledger('paycheck', 20.00, '2026-12-04 13:00:00', true);

        $all = $this->manager->searchLedgerCandidates($bank);
        $this->assertSame(['lunch', 'dinner'], array_column($all, 'description'));
        $this->assertSame(['dinner'], array_column($this->manager->searchLedgerCandidates($bank, 'din'), 'description'));
    }

    public function testAttachMatchesToLedgerTransactions(): void
    {
        $bankId = $this->importOne('a', -5.00);
        $ledgerId = $this->ledger('coffee', 5.00, '2026-12-01 08:00:00');
        $other = $this->ledger('tea', 3.00, '2026-12-01 09:00:00');
        $this->manager->match($bankId, $ledgerId);

        $a = (object)['id' => $ledgerId];
        $b = (object)['id' => $other];
        $this->manager->attachMatchesToLedgerTransactions([$a], [$b]);
        $this->assertSame($bankId, $a->bankMatch->id);
        $this->assertNull($b->bankMatch);
    }

    public function testRecentlyReconciledIncludesLedgerDetails(): void
    {
        $matchedId = $this->importOne('a', -5.00, '2026-12-02');
        $dismissedId = $this->importOne('b', 100.00, '2026-12-01');
        $this->importOne('c', -1.00, '2026-12-03');
        $this->manager->match($matchedId, $this->ledger('coffee', 5.00, '2026-12-01 08:00:00'));
        $this->manager->dismiss($dismissedId);

        $recent = $this->manager->retrieveRecentlyReconciled();
        $this->assertSame([$matchedId, $dismissedId], array_column($recent, 'id'));
        $this->assertSame('coffee', $recent[0]->ledger_description);
        $this->assertSame('dismissed', $recent[1]->status);
    }
}
