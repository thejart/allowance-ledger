<?php

use PHPUnit\Framework\TestCase;

class DatabaseTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'env');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    public function testReadsFourLinesAndDefaultsTheBankTable(): void
    {
        file_put_contents($this->file, "user\npass\nfinance\nledger\n");
        $this->assertSame([
            'username' => 'user', 'password' => 'pass', 'database' => 'finance',
            'ledgerTable' => 'ledger', 'bankTable' => 'bank_transaction',
        ], Database::readEnv($this->file));
    }

    public function testOptionalFifthLineNamesTheBankTable(): void
    {
        file_put_contents($this->file, "user\r\npass\r\nfinance\r\nledger\r\nmy_bank\r\n");
        $env = Database::readEnv($this->file);
        $this->assertSame('ledger', $env['ledgerTable']);
        $this->assertSame('my_bank', $env['bankTable']);
    }

    public function testMissingFileThrows(): void
    {
        $this->expectException(RuntimeException::class);
        Database::readEnv($this->file . '.nope');
    }

    public function testIncompleteFileThrows(): void
    {
        file_put_contents($this->file, "user\npass\n");
        $this->expectException(RuntimeException::class);
        Database::readEnv($this->file);
    }
}
