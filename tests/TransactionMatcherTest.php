<?php

use PHPUnit\Framework\TestCase;

class TransactionMatcherTest extends TestCase
{
    private TransactionMatcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new TransactionMatcher();
    }

    private function bank(int $id, float $amount, string $postedDate, string $memo = '', ?string $purchaseDate = null): array
    {
        return ['id' => $id, 'amount' => $amount, 'posted_date' => $postedDate,
            'purchase_date' => $purchaseDate, 'memo' => $memo, 'type' => 'Check Card Purchase'];
    }

    private function ledger(int $id, float $amount, string $time, string $description = 'stuff', bool $credit = false): array
    {
        return ['id' => $id, 'amount' => $amount, 'credit' => $credit ? 1 : 0, 'time' => $time, 'description' => $description];
    }

    public function testExactAmountSameDayWithMatchingWordsScoresHigh(): void
    {
        $score = $this->matcher->score(
            $this->bank(1, -16.80, '2026-12-01', 'GOOGLE *Workspace cc@google.com'),
            $this->ledger(1, 16.80, '2026-12-01 09:00:00', 'google workspace')
        );
        $this->assertEquals(100, $score);
    }

    public function testDirectionMustAgree(): void
    {
        $this->assertNull($this->matcher->score(
            $this->bank(1, -20.00, '2026-12-01'),
            $this->ledger(1, 20.00, '2026-12-01 09:00:00', 'refund', true)
        ));
    }

    public function testAmountsFarApartNeverMatch(): void
    {
        $this->assertNull($this->matcher->score(
            $this->bank(1, -50.00, '2026-12-01'),
            $this->ledger(1, 20.00, '2026-12-01 09:00:00')
        ));
    }

    public function testATippedAmountIsAWeakerCandidate(): void
    {
        $bank = $this->bank(1, -24.00, '2026-12-03');
        $tipped = $this->matcher->score($bank, $this->ledger(1, 20.00, '2026-12-01 19:00:00'));
        $exact = $this->matcher->score($bank, $this->ledger(2, 24.00, '2026-12-01 19:00:00'));
        $this->assertNotNull($tipped);
        $this->assertLessThan($exact, $tipped);
    }

    public function testPurchaseDateBeatsPostingDate(): void
    {
        // Swiped 11/28, posted 12/02: the 11/28 ledger entry is a same-day match
        $bank = $this->bank(1, -9.99, '2026-12-02', '', '2026-11-28');
        $sameDay = $this->matcher->score($bank, $this->ledger(1, 9.99, '2026-11-28 12:00:00'));
        $postingDay = $this->matcher->score($bank, $this->ledger(2, 9.99, '2026-12-02 12:00:00'));
        $this->assertGreaterThan($postingDay, $sameDay);
    }

    public function testDatesOutsideTheWindowNeverMatch(): void
    {
        $bank = $this->bank(1, -9.99, '2026-12-02');
        $this->assertNull($this->matcher->score($bank, $this->ledger(1, 9.99, '2026-10-01 12:00:00')));
        $this->assertNull($this->matcher->score($bank, $this->ledger(2, 9.99, '2027-01-10 12:00:00')));
    }

    public function testLateEntriesStillMatchButScoreLowerTheLaterTheyAre(): void
    {
        $bank = $this->bank(1, -9.99, '2026-12-03', '', '2026-12-01');
        $scores = array_map(
            fn($day) => $this->matcher->score($bank, $this->ledger(1, 9.99, "2026-12-$day 12:00:00")),
            ['01', '02', '04', '08', '15', '29']
        );
        $this->assertNotContains(null, $scores);
        $sorted = $scores;
        rsort($sorted);
        $this->assertSame($sorted, $scores);
    }

    public function testAWeekLateExactAmountBeatsAnOnTimeWrongAmount(): void
    {
        $s = $this->matcher->suggest(
            [$this->bank(1, -42.10, '2026-12-03', 'HARDWARE', '2026-12-01')],
            [$this->ledger(10, 40.00, '2026-12-01 12:00:00'), $this->ledger(11, 42.10, '2026-12-08 21:00:00')]
        );
        $this->assertSame(11, $s[1]['best']['ledger']['id']);
    }

    public function testWithoutASwipeDateAnyDayInThePostingWindowIsOnTime(): void
    {
        $bank = $this->bank(1, -60.00, '2026-12-05');
        $this->assertEquals(
            $this->matcher->score($bank, $this->ledger(1, 60.00, '2026-12-05 08:00:00')),
            $this->matcher->score($bank, $this->ledger(2, 60.00, '2026-11-30 08:00:00'))
        );
    }

    public function testUnambiguousHighScoreIsStrong(): void
    {
        $s = $this->matcher->suggest(
            [$this->bank(1, -16.80, '2026-12-02', 'GOOGLE')],
            [$this->ledger(10, 16.80, '2026-12-01 09:00:00', 'google'), $this->ledger(11, 3.00, '2026-12-01 10:00:00')]
        );
        $this->assertSame(10, $s[1]['best']['ledger']['id']);
        $this->assertTrue($s[1]['strong']);
        $this->assertSame([], $s[1]['alternatives']);
    }

    public function testCloseRunnerUpIsNotStrong(): void
    {
        $s = $this->matcher->suggest(
            [$this->bank(1, -5.00, '2026-12-02')],
            [$this->ledger(10, 5.00, '2026-12-01 09:00:00'), $this->ledger(11, 5.00, '2026-12-02 09:00:00')]
        );
        $this->assertNotNull($s[1]['best']);
        $this->assertFalse($s[1]['strong']);
        $this->assertCount(1, $s[1]['alternatives']);
    }

    public function testEachLedgerEntryIsOnlyOneRowsBestPick(): void
    {
        $s = $this->matcher->suggest(
            [$this->bank(1, -5.00, '2026-12-02'), $this->bank(2, -5.00, '2026-12-02')],
            [$this->ledger(10, 5.00, '2026-12-01 09:00:00'), $this->ledger(11, 5.00, '2026-12-01 15:00:00')]
        );
        $this->assertNotSame($s[1]['best']['ledger']['id'], $s[2]['best']['ledger']['id']);
    }

    public function testNoCandidatesMeansNoSuggestion(): void
    {
        $s = $this->matcher->suggest([$this->bank(1, 10000.00, '2026-12-01', 'From Share 0035')], []);
        $this->assertNull($s[1]['best']);
        $this->assertFalse($s[1]['strong']);
    }

    public function testSuggestionsAreCappedAtThree(): void
    {
        $ledger = [];
        for ($i = 0; $i < 6; $i++) {
            $ledger[] = $this->ledger(10 + $i, 5.00, '2026-12-0' . ($i + 1) . ' 09:00:00');
        }
        $s = $this->matcher->suggest([$this->bank(1, -5.00, '2026-12-03')], $ledger);
        $this->assertCount(2, $s[1]['alternatives']);
    }
}
