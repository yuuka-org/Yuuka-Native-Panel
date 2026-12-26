<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class TotpServiceTest extends TestCase
{
    /** "12345678901234567890" (secret contoh RFC 6238) dalam base32. */
    private const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function testVektorRfc6238Sha1(): void
    {
        // RFC 6238 Lampiran B (8 digit) - panel memakai 6 digit terakhir.
        $vectors = [59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471',
            1234567890 => '89005924', 2000000000 => '69279037', 20000000000 => '65353130'];
        foreach ($vectors as $time => $code8) {
            self::assertSame(substr($code8, -6), TotpService::codeAt(self::RFC_SECRET, TotpService::currentStep($time)), "T={$time}");
        }
    }

    public function testToleransiSatuStepDanAntiReplay(): void
    {
        $t = 1234567890;
        $step = TotpService::currentStep($t);
        $prev = TotpService::codeAt(self::RFC_SECRET, $step - 1);
        $next = TotpService::codeAt(self::RFC_SECRET, $step + 1);
        $far = TotpService::codeAt(self::RFC_SECRET, $step + 2);

        self::assertSame($step, TotpService::matchStep(self::RFC_SECRET, '005924', null, $t));
        self::assertSame($step, TotpService::matchStep(self::RFC_SECRET, '005 924', null, $t), 'spasi diabaikan');
        self::assertSame($step - 1, TotpService::matchStep(self::RFC_SECRET, $prev, null, $t));
        self::assertSame($step + 1, TotpService::matchStep(self::RFC_SECRET, $next, null, $t));
        self::assertNull(TotpService::matchStep(self::RFC_SECRET, $far, null, $t), 'di luar jendela ±1');
        self::assertNull(TotpService::matchStep(self::RFC_SECRET, '005924', $step, $t), 'kode yang sudah dipakai ditolak');
        self::assertNull(TotpService::matchStep(self::RFC_SECRET, $prev, $step - 1, $t));
    }

    public function testFormatKodeKetat(): void
    {
        $t = 1234567890;
        // Whitespace (termasuk newline) sengaja dibuang dulu: "005 924" boleh.
        foreach (['', '12345', '1234567', 'abcdef', '00592a', '-05924', '٠٠٥٩٢٤'] as $bad) {
            self::assertNull(TotpService::matchStep(self::RFC_SECRET, $bad, null, $t), json_encode($bad));
        }
    }

    public function testSecretBaru(): void
    {
        $a = TotpService::generateSecret();
        $b = TotpService::generateSecret();
        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/D', $a, '160 bit base32');
        self::assertNotSame($a, $b);
        self::assertMatchesRegularExpression('/^\d{6}$/D', TotpService::codeAt($a, TotpService::currentStep()));
    }
}
