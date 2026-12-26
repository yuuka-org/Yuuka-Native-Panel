<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Executor::run dengan sudo & panel-exec.sh tiruan (tests/fixtures):
 * kontrak exit code/output, stdin, timeout dan whitelist - tanpa root.
 */
final class ExecutorTest extends TestCase
{
    private const OP = 'nginx-test'; // subcommand mana pun yang ada di whitelist

    public function testSubcommandDiLuarWhitelistDitolakTanpaMenjalankanApaPun(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Executor::run('rm-everything', ['x']);
    }

    public function testArgumenDikirimApaAdanyaTanpaShell(): void
    {
        $res = Executor::run(self::OP, ['echo', '$(id)', 'a;b', "c d"]);
        self::assertTrue($res['ok']);
        self::assertSame(0, $res['exitCode']);
        self::assertSame('args=$(id) a;b c d', trim($res['output']), 'metakarakter tidak pernah ditafsirkan shell');
    }

    public function testOutputNonRawDiTrimRawTidak(): void
    {
        $payload = "\n  isi  \n\0";
        self::assertSame('isi', Executor::run(self::OP, ['stdin'], $payload, 10)['output']);
        self::assertSame($payload, Executor::run('files-read', ['stdin'], $payload, 10)['output']);
    }

    public function testStdinUtuh(): void
    {
        // Subcommand RAW: output non-raw di-trim(), dan byte acak di ujung
        // payload bisa saja spasi/newline/NUL (dulu tes ini gagal ~5% run).
        $payload = random_bytes(2_000_000);
        $res = Executor::run('files-read', ['stdin'], $payload, 30);
        self::assertTrue($res['ok']);
        self::assertSame(strlen($payload), strlen($res['output']));
        self::assertSame(md5($payload), md5($res['output']));
    }

    public function testExitCodeGagalDanStderr(): void
    {
        $res = Executor::run(self::OP, ['fail']);
        self::assertFalse($res['ok']);
        self::assertSame(3, $res['exitCode']);
        self::assertStringContainsString('pesan gagal', $res['output']);
        self::assertFalse($res['timedOut']);
    }

    public function testStderrBesarTidakDeadlock(): void
    {
        $start = microtime(true);
        $res = Executor::run(self::OP, ['bigerr'], null, 30);
        self::assertTrue($res['ok']);
        self::assertLessThan(15, microtime(true) - $start);
    }

    public function testTimeoutMenghentikanProsesDanAnaknya(): void
    {
        $start = microtime(true);
        $res = Executor::run(self::OP, ['sleepchild'], null, 2);
        $elapsed = microtime(true) - $start;
        self::assertFalse($res['ok']);
        self::assertTrue($res['timedOut']);
        self::assertSame(124, $res['exitCode']);
        self::assertLessThan(10, $elapsed, 'harus berhenti tak lama setelah batas waktu');
    }

    public function testProsesLatarYangMemegangPipeTidakMenggantung(): void
    {
        $start = microtime(true);
        $res = Executor::run(self::OP, ['bgholder'], null, 20);
        self::assertTrue($res['ok']);
        self::assertStringContainsString('started', $res['output']);
        self::assertLessThan(10, microtime(true) - $start);
        exec('pkill -f "^sleep 30$" 2>/dev/null');
    }
}
