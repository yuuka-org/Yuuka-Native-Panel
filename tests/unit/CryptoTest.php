<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class CryptoTest extends TestCase
{
    public function testEnkripsiBolakBalik(): void
    {
        foreach (['', 'rahasia', "multi\nline=x", str_repeat('🔑', 500)] as $plain) {
            $enc = EnvService::encrypt($plain);
            self::assertNotSame($plain, $enc);
            self::assertSame($plain, EnvService::decrypt($enc));
        }
    }

    public function testIvAcakSetiapEnkripsi(): void
    {
        self::assertNotSame(EnvService::encrypt('x'), EnvService::encrypt('x'));
    }

    public function testCiphertextDiubahDitolak(): void
    {
        $raw = base64_decode(EnvService::encrypt('nilai rahasia'), true);
        foreach ([0, 12, 28, strlen($raw) - 1] as $pos) { // IV, tag, ciphertext
            $tampered = $raw;
            $tampered[$pos] = chr(ord($tampered[$pos]) ^ 1);
            self::assertSame('', EnvService::decrypt(base64_encode($tampered)), "byte {$pos} diubah harus gagal (GCM)");
        }
        self::assertSame('', EnvService::decrypt('bukan base64!!'));
        self::assertSame('', EnvService::decrypt(base64_encode('pendek')));
    }

    public function testParseDotEnv(): void
    {
        $parsed = EnvService::parseDotEnv("# komentar\nAPI_KEY=abc\r\nQUOTED=\"a b\"\nlower=x\nBAD-NAME=1\n\nEMPTY=\nEQ=a=b\n");
        self::assertSame(['API_KEY' => 'abc', 'QUOTED' => 'a b', 'EMPTY' => '', 'EQ' => 'a=b'], $parsed);
    }

    public function testNamaFileEnv(): void
    {
        foreach (['.env', '.env.production', 'prod.env'] as $ok) {
            self::assertTrue(EnvService::isEnvFileName($ok), $ok);
        }
        foreach (['.env/../x', 'env', '.envrc', "prod.env\n", '../.env'] as $bad) {
            self::assertFalse(EnvService::isEnvFileName($bad), json_encode($bad));
        }
    }
}
