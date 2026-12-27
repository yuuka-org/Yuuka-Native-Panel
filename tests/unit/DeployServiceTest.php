<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Bagian DeployService tanpa DB: parsing keluaran git-log-* dari panel-exec.sh. */
final class DeployServiceTest extends TestCase
{
    private const A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function testParseLog(): void
    {
        $raw = "head\t" . self::A . "\0upstream\t" . self::B . "\0"
            . "commit\t" . self::B . "\tbbbbbbb\t1798000000\tAni\tPerbaiki <b>login</b>\0"
            . "commit\t" . self::A . "\taaaaaaa\t1797990000\tBudi\tsubjek\tdengan tab\0";
        $log = DeployService::parseLog($raw);
        self::assertSame(self::A, $log['head']);
        self::assertSame(self::B, $log['upstream']);
        self::assertCount(2, $log['commits']);
        self::assertSame(['hash' => self::B, 'short' => 'bbbbbbb', 'time' => 1798000000, 'author' => 'Ani', 'subject' => 'Perbaiki <b>login</b>'], $log['commits'][0]);
        self::assertSame("subjek\tdengan tab", $log['commits'][1]['subject'], 'TAB di subjek tidak menggeser kolom');
    }

    public function testParseLogMengabaikanRecordRusak(): void
    {
        $raw = "head\tbukan-hash\0upstream\t" . strtoupper(self::A) . "\0"
            . "commit\tpendek\tx\t1\ta\ts\0commit\t" . self::A . "\tkurang-kolom\0sampah\0\0";
        self::assertSame(['head' => '', 'upstream' => '', 'commits' => []], DeployService::parseLog($raw));
        self::assertSame(['head' => '', 'upstream' => '', 'commits' => []], DeployService::parseLog(''));
    }

    public function testStatusDariRestart(): void
    {
        self::assertSame('deploying', DeployService::statusForRestart('deploying'));
        self::assertSame('stopped', DeployService::statusForRestart('stopped'));
        self::assertSame('success', DeployService::statusForRestart('restarted'));
    }
}
