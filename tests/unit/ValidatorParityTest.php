<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Validasi dua lapis: Validator (PHP) lalu regex yang sama di panel-exec.sh.
 * Setiap nilai yang diterima PHP juga HARUS diterima bash - kalau tidak,
 * panel menerima input lalu operasinya gagal di tengah jalan. (Bash boleh
 * lebih longgar; PHP boleh lebih ketat.)
 */
final class ValidatorParityTest extends TestCase
{
    /** Validator PHP => konstanta regex di panel-exec.sh */
    private const PAIRS = [
        'domain' => 'RE_DOMAIN', 'appName' => 'RE_APPNAME', 'sitename' => 'RE_SITENAME',
        'dbName' => 'RE_DBNAME', 'gitUrl' => 'RE_GIT_URL', 'gitBranch' => 'RE_GIT_BRANCH',
        'buildCommand' => 'RE_BUILD_COMMAND', 'pluginSlug' => 'RE_PLUGIN_SLUG',
        'pluginScript' => 'RE_PLUGIN_SCRIPT', 'securityEntrancePath' => 'RE_SECURITY_ENTRANCE_PATH',
        'chmodMode' => 'RE_CHMOD_MODE', 'username' => 'RE_BASICAUTH_USERNAME',
    ];

    public static function pairs(): array
    {
        $out = [];
        foreach (self::PAIRS as $php => $re) {
            $out[$php] = [$php, $re];
        }
        return $out;
    }

    private static function bashRegex(string $name): string
    {
        $src = (string) file_get_contents(APP_PATH . '/scripts/panel-exec.sh');
        if (!preg_match('/^' . preg_quote($name, '/') . "='([^']*)'\$/mD", $src, $m)) {
            self::fail("{$name} tidak ditemukan di panel-exec.sh");
        }
        return $m[1];
    }

    /** @return string[] */
    private static function corpus(): array
    {
        $fixed = ['example.com', 'a.b.c', 'my-app', 'my_app', 'app1', '_x', '-x', '.x', 'x.', '..', '.', 'A', 'a',
            'feature/x-1', 'v1.2.3', 'https://github.com/a/b.git', 'https://a/b?c=d#e', 'npm run build', 'go build ./...',
            '644', '755', '777', '000', '1234', 'x7k2p9-masuk', 'abc', 'ab', 'user.name', 'User_1',
            str_repeat('a', 63), str_repeat('a', 64), str_repeat('a', 65), str_repeat('a', 200), str_repeat('a', 201),
            'a b', 'a;b', 'a$b', 'a/b', 'a\\b', "a\tb", 'ä', 'xn--bcher-kva.example', '1.2.3.4', 'a@b.c', ''];
        mt_srand(20261226);
        $chars = 'abcXYZ019._-/: @+=;$%?#&~,*!';
        for ($i = 0; $i < 400; $i++) {
            $len = mt_rand(1, 24);
            $s = '';
            for ($j = 0; $j < $len; $j++) {
                $s .= $chars[mt_rand(0, strlen($chars) - 1)];
            }
            $fixed[] = $s;
        }
        return $fixed;
    }

    /** @param string[] $values @return bool[] */
    private static function bashMatches(string $regex, array $values): array
    {
        $script = 'RE=' . escapeshellarg($regex) . '; while IFS= read -r -d "" v; do [[ "$v" =~ $RE ]] && echo 1 || echo 0; done';
        $proc = proc_open(['bash', '-c', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        fwrite($pipes[0], implode("\0", $values) . "\0");
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($proc);
        return array_map(static fn ($l) => $l === '1', explode("\n", trim($out)));
    }

    #[DataProvider('pairs')]
    public function testYangDiterimaPhpJugaDiterimaBash(string $method, string $reName): void
    {
        $values = self::corpus();
        $bash = self::bashMatches(self::bashRegex($reName), $values);
        self::assertCount(count($values), $bash);
        $mismatch = [];
        $acceptedByPhp = 0;
        foreach ($values as $i => $v) {
            if (Validator::$method($v)) {
                $acceptedByPhp++;
                if (!$bash[$i]) {
                    $mismatch[] = $v;
                }
            }
        }
        self::assertGreaterThan(0, $acceptedByPhp, 'korpus harus punya contoh valid');
        self::assertSame([], $mismatch, "Validator::{$method} menerima nilai yang ditolak {$reName}");
    }
}
