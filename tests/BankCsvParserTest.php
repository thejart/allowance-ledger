<?php

use PHPUnit\Framework\TestCase;

class BankCsvParserTest extends TestCase
{
    private const METADATA = "\"Account Name : CHECKING\"\n\"Account Number : 0000\"\n\"Date Range : 12/01/2026-12/07/2026\"\n";
    private const HEADER = "Transaction Number,Date,Description,Memo,Amount Debit,Amount Credit,Balance,Check Number\n";

    private BankCsvParser $parser;

    protected function setUp(): void
    {
        $this->parser = new BankCsvParser();
    }

    private function csv(string ...$rows): string
    {
        return self::METADATA . self::HEADER . implode("\n", $rows) . "\n";
    }

    private function sampleRows(): array
    {
        return [
            '"20261201000000[-5:EST]*-16.80*13**Check Card Purchase",12/01/2026,"Check Card Purchase","GOOGLE *Workspace_ever cc@google.com CA Date 11/29/26 24692166335401860349719 5817 Card 6742",-16.80,,12856.42,',
            '"20261201000000[-5:EST]*10000.00*512**Online Transfer",12/01/2026,"Online Transfer","From Share 0035",,10000.00,12873.22,',
            '"20261201000000[-5:EST]*-1287.02*12**Online Payment",12/01/2026,"Online Payment","mortgage To Loan 2021001111",-1287.02,,2873.22,',
        ];
    }

    public function testSkipsMetadataAndParsesEveryRow(): void
    {
        $rows = $this->parser->parse($this->csv(...$this->sampleRows()));
        $this->assertCount(3, $rows);
    }

    public function testDebitIsNegativeAndCreditPositive(): void
    {
        [$card, $transfer, $payment] = $this->parser->parse($this->csv(...$this->sampleRows()));
        $this->assertSame(-16.80, $card['amount']);
        $this->assertSame(10000.0, $transfer['amount']);
        $this->assertSame(-1287.02, $payment['amount']);
    }

    public function testNormalizesFields(): void
    {
        [$card] = $this->parser->parse($this->csv(...$this->sampleRows()));
        $this->assertSame('20261201000000[-5:EST]*-16.80*13**Check Card Purchase', $card['bank_txn_number']);
        $this->assertSame('2026-12-01', $card['posted_date']);
        $this->assertSame('2026-11-29', $card['purchase_date']);
        $this->assertSame('Check Card Purchase', $card['type']);
        $this->assertStringStartsWith('GOOGLE *Workspace_ever', $card['memo']);
        $this->assertSame(12856.42, $card['balance']);
        $this->assertNull($card['check_number']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $card['uid']);
    }

    public function testNonCardRowsHaveNoPurchaseDate(): void
    {
        [, $transfer] = $this->parser->parse($this->csv(...$this->sampleRows()));
        $this->assertNull($transfer['purchase_date']);
    }

    public function testUidsAreStableAcrossParses(): void
    {
        $first = array_column($this->parser->parse($this->csv(...$this->sampleRows())), 'uid');
        $second = array_column($this->parser->parse($this->csv(...$this->sampleRows())), 'uid');
        $this->assertSame($first, $second);
        $this->assertCount(3, array_unique($first));
    }

    public function testIdenticalSameDayPurchasesGetDistinctUids(): void
    {
        $coffee = '"20261202000000[-5:EST]*-5.00*13**Check Card Purchase",12/02/2026,"Check Card Purchase","CAFE Date 12/02/26",-5.00,,%s,';
        $rows = $this->parser->parse($this->csv(sprintf($coffee, '90.00'), sprintf($coffee, '95.00')));
        $this->assertNotSame($rows[0]['uid'], $rows[1]['uid']);
    }

    public function testALaterExportAddingAnIdenticalPurchaseKeepsEarlierUids(): void
    {
        // Newest first: the morning export has one coffee, the evening export
        // has a second, newer one listed above it.
        $coffee = '"20261202000000[-5:EST]*-5.00*13**Check Card Purchase",12/02/2026,"Check Card Purchase","CAFE Date 12/02/26",-5.00,,%s,';
        $older = '"20261201000000[-5:EST]*-16.80*13**Check Card Purchase",12/01/2026,"Check Card Purchase","GOOGLE",-16.80,,100.00,';
        $morning = $this->parser->parse($this->csv(sprintf($coffee, '95.00'), $older));
        $evening = $this->parser->parse($this->csv(sprintf($coffee, '90.00'), sprintf($coffee, '95.00'), $older));

        $this->assertSame($morning[0]['uid'], $evening[1]['uid']);
        $this->assertSame($morning[1]['uid'], $evening[2]['uid']);
        $this->assertNotContains($evening[0]['uid'], array_column($morning, 'uid'));
    }

    public function testHandlesBomAndWindowsLineEndings(): void
    {
        $csv = "\xEF\xBB\xBF" . str_replace("\n", "\r\n", $this->csv(...$this->sampleRows()));
        $this->assertCount(3, $this->parser->parse($csv));
    }

    public function testCheckNumberIsKept(): void
    {
        $rows = $this->parser->parse($this->csv('"20261203000000[-5:EST]*-50.00*1**Check",12/03/2026,"Check","",-50.00,,10.00,1234'));
        $this->assertSame('1234', $rows[0]['check_number']);
    }

    public function testThousandsSeparatorsAreAccepted(): void
    {
        $rows = $this->parser->parse($this->csv('"x",12/03/2026,"Deposit","",,"1,250.00","2,000.00",'));
        $this->assertSame(1250.0, $rows[0]['amount']);
        $this->assertSame(2000.0, $rows[0]['balance']);
    }

    public function testCommentRowsWithNoAmountAreIgnored(): void
    {
        $rows = $this->parser->parse($this->csv(
            $this->sampleRows()[0],
            '"20261021000000[-5:EST]*0.00*542**Comment",10/21/2026,"Comment","Card replaced",,,12873.22,',
            '"20261021000000[-5:EST]*0.00*542**Comment",10/21/2026,"Comment","",0.00,,12873.22,',
            $this->sampleRows()[1]
        ));
        $this->assertCount(2, $rows);
        $this->assertSame(2, $this->parser->ignoredRows);
        $this->assertSame([-16.80, 10000.0], array_column($rows, 'amount'));
    }

    public function testRejectsAFileWithoutTheHeader(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->parser->parse("date,amount\n12/01/2026,5.00\n");
    }

    public function testRejectsABadDate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->parser->parse($this->csv('"x",2026-12-01,"Deposit","",,5.00,5.00,'));
    }

    public function testEmptyExportParsesToNothing(): void
    {
        $this->assertSame([], $this->parser->parse(self::METADATA . self::HEADER));
    }

    public function testDisplayNameTrimsCardNoise(): void
    {
        $this->assertSame(
            'GOOGLE *Workspace_ever cc@google.com CA',
            BankTransactionManager::displayName('Check Card Purchase', 'GOOGLE *Workspace_ever cc@google.com CA Date 12/01/26 24692166335401860349719 5817 Card 6742')
        );
        $this->assertSame('Online Transfer: From Share 0035', BankTransactionManager::displayName('Online Transfer', 'From Share 0035'));
        $this->assertSame('Dividend', BankTransactionManager::displayName('Dividend', ''));
    }
}
