<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Invarian keamanan yang dicek dari kode sumber. Tes ini menangkap regresi
 * yang tidak kelihatan saat dicoba manual: form baru tanpa CSRF, subcommand
 * baru yang lupa didaftarkan, typo permission RBAC (permission tak dikenal =
 * hanya admin, diam-diam), handler inline yang diblokir CSP, aset CDN.
 */
final class StaticInvariantsTest extends TestCase
{
    /** @return array<string,string> path relatif => isi */
    private static function phpFiles(string ...$dirs): array
    {
        $out = [];
        foreach ($dirs as $dir) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_PATH . '/' . $dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $path = $file->getPathname();
                if (str_ends_with($path, '.php') && !str_contains($path, '/assets/vendor/')) {
                    $out[substr($path, strlen(APP_PATH) + 1)] = self::withoutComments((string) file_get_contents($path));
                }
            }
        }
        ksort($out);
        return $out;
    }

    /** Komentar PHP diganti baris kosong (nomor baris tetap sama). */
    private static function withoutComments(string $src): string
    {
        $out = '';
        foreach (token_get_all($src) as $tok) {
            if (is_array($tok) && in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $out .= str_repeat("\n", substr_count($tok[1], "\n"));
                continue;
            }
            $out .= is_array($tok) ? $tok[1] : $tok;
        }
        return $out;
    }

    private static function bootstrapSource(): string
    {
        return self::withoutComments((string) file_get_contents(APP_PATH . '/bootstrap.php'));
    }

    private static function line(string $content, int $offset): int
    {
        return substr_count($content, "\n", 0, $offset) + 1;
    }

    /** @return string[] */
    private static function executorWhitelist(): array
    {
        return (new ReflectionClassConstant(Executor::class, 'WHITELIST'))->getValue();
    }

    public function testSetiapSubcommandExecutorAdaDiWhitelist(): void
    {
        $whitelist = self::executorWhitelist();
        $missing = [];
        foreach (self::phpFiles('app', 'public', 'scripts') as $file => $src) {
            preg_match_all("/Executor::run\(\s*'([a-z0-9-]+)'/", $src, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[1] as [$sub, $off]) {
                if (!in_array($sub, $whitelist, true)) {
                    $missing[] = "{$file}:" . self::line($src, $off) . " {$sub}";
                }
            }
        }
        self::assertSame([], $missing, 'Subcommand dipanggil tapi tidak ada di Executor::WHITELIST');
    }

    public function testSetiapSubcommandWhitelistDitanganiPanelExec(): void
    {
        $script = (string) file_get_contents(APP_PATH . '/scripts/panel-exec.sh');
        $start = strpos($script, 'case "$SUBCOMMAND" in');
        self::assertNotFalse($start, 'dispatch panel-exec.sh tidak ditemukan');
        $block = substr($script, $start, strpos($script, "\nesac", $start) - $start);
        preg_match_all('/^\s{4}([a-z0-9|-]+)\)/m', $block, $m);
        $handled = [];
        foreach ($m[1] as $pattern) {
            array_push($handled, ...explode('|', $pattern));
        }
        $missing = array_values(array_diff(self::executorWhitelist(), $handled));
        self::assertSame([], $missing, 'Ada di Executor::WHITELIST tapi tidak ditangani panel-exec.sh');
        self::assertSame(count(self::executorWhitelist()), count(array_unique(self::executorWhitelist())), 'duplikat di whitelist');
    }

    public function testSetiapPermissionYangDipakaiAdaDiMatriksRbac(): void
    {
        $matrix = array_keys((new ReflectionProperty(Rbac::class, 'matrix'))->getValue());
        $unknown = [];
        foreach (self::phpFiles('app', 'public') as $file => $src) {
            preg_match_all("/Rbac::(?:require|can)\([^;]*?'([a-z_]+\.[a-z_.]+)'/", $src, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[1] as [$perm, $off]) {
                if (!in_array($perm, $matrix, true)) {
                    $unknown[] = "{$file}:" . self::line($src, $off) . " {$perm}";
                }
            }
        }
        self::assertSame([], $unknown, 'Permission tak dikenal (diam-diam jadi admin-only)');
    }

    public function testSetiapFormPostMembawaTokenCsrf(): void
    {
        $bad = [];
        foreach (self::phpFiles('public') as $file => $src) {
            preg_match_all('/<form\b[^>]*>/i', $src, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] as [$tag, $off]) {
                if (!preg_match('/method=["\']post/i', $tag)) {
                    continue;
                }
                $end = stripos($src, '</form>', $off);
                $body = substr($src, $off, ($end === false ? strlen($src) : $end) - $off);
                if (!str_contains($body, 'Csrf::field()') && !str_contains($body, '_csrf')) {
                    $bad[] = "{$file}:" . self::line($src, $off);
                }
            }
        }
        self::assertSame([], $bad, 'Form POST tanpa Csrf::field()');
    }

    public function testSetiapHalamanYangMenerimaPostMemvalidasiCsrf(): void
    {
        $bad = [];
        foreach (self::phpFiles('public') as $file => $src) {
            $handlesPost = preg_match("/REQUEST_METHOD'\]\s*===\s*'POST'|\\\$_POST\[|php:\/\/input/", $src);
            if ($file === 'public/webhook.php') {
                // Mesin-ke-mesin tanpa sesi: bukti pengirim adalah HMAC/token
                // per webhook, bukan token CSRF.
                self::assertStringContainsString("define('PANEL_STATELESS', true)", $src);
                self::assertStringContainsString('WebhookService::handle(', $src);
                continue;
            }
            if ($handlesPost && !str_contains($src, 'Csrf::validateRequest()')) {
                $bad[] = $file;
            }
        }
        self::assertSame([], $bad, 'Menerima POST tanpa Csrf::validateRequest()');
    }

    public function testTidakAdaHandlerInlineAtauJavascriptUrl(): void
    {
        $bad = [];
        foreach (self::phpFiles('public') + ['bootstrap.php' => self::bootstrapSource()] as $file => $src) {
            if (preg_match_all('/\son[a-z]+\s*=\s*["\']|href\s*=\s*["\']javascript:/i', $src, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as [$hit, $off]) {
                    $bad[] = "{$file}:" . self::line($src, $off) . ' ' . trim($hit);
                }
            }
        }
        self::assertSame([], $bad, 'Handler inline diblokir CSP - pakai data-action (app.js)');
    }

    public function testSetiapScriptInlineMembawaNonce(): void
    {
        $bad = [];
        foreach (self::phpFiles('public') + ['bootstrap.php' => self::bootstrapSource()] as $file => $src) {
            preg_match_all('/<script\b([^>]*)>/i', $src, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[1] as [$attrs, $off]) {
                if (!str_contains($attrs, 'src=') && !str_contains($attrs, 'nonce=')
                    && !str_contains($attrs, 'type="application/json"')) {
                    $bad[] = "{$file}:" . self::line($src, $off);
                }
            }
        }
        self::assertSame([], $bad, '<script> inline tanpa nonce="<?= e(csp_nonce()) ?>"');
    }

    public function testTidakAdaAsetDariCdn(): void
    {
        $bad = [];
        $files = self::phpFiles('public', 'app') + ['bootstrap.php' => self::bootstrapSource()];
        foreach (['assets/js/app.js', 'assets/css/app.css', 'assets/css/graphite.css'] as $asset) {
            if (is_file(APP_PATH . '/public/' . $asset)) {
                $files['public/' . $asset] = (string) file_get_contents(APP_PATH . '/public/' . $asset);
            }
        }
        foreach ($files as $file => $src) {
            if (preg_match_all('#(?:src|href)\s*=\s*["\']https?://|@import\s+url\(\s*["\']?https?://|url\(\s*["\']?https?://#i', $src, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as [$hit, $off]) {
                    // Link biasa ke dokumentasi/eksternal (<a href>) boleh; yang dilarang aset.
                    $before = substr($src, max(0, $off - 200), 200);
                    if (preg_match('/<a\b[^>]*$/i', $before)) {
                        continue;
                    }
                    $bad[] = "{$file}:" . self::line($src, $off) . ' ' . $hit;
                }
            }
        }
        self::assertSame([], $bad, 'Aset dari host luar diblokir CSP - simpan di assets/vendor');
    }

    public function testTidakAdaFungsiEksekusiSelainProcOpenDiExecutor(): void
    {
        $bad = [];
        foreach (self::phpFiles('app', 'public', 'scripts') as $file => $src) {
            if (preg_match_all('/(?<![\w>:$])(?<!function )(eval|exec|shell_exec|system|passthru|popen|pcntl_exec|proc_open)\s*\(/', $src, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[1] as [$fn, $off]) {
                    if ($fn === 'proc_open' && $file === 'app/services/Executor.php') {
                        continue;
                    }
                    $bad[] = "{$file}:" . self::line($src, $off) . " {$fn}()";
                }
            }
        }
        self::assertSame([], $bad, 'Proses eksternal hanya boleh lewat Executor::run (proc_open array)');
    }

    public function testKunciTerjemahanIdDanEnSama(): void
    {
        $flat = static function (array $a, string $p = '') use (&$flat): array {
            $o = [];
            foreach ($a as $k => $v) {
                $o = is_array($v) ? array_merge($o, $flat($v, "{$p}{$k}.")) : array_merge($o, ["{$p}{$k}"]);
            }
            return $o;
        };
        $id = $flat(require APP_PATH . '/app/lang/id.php');
        $en = $flat(require APP_PATH . '/app/lang/en.php');
        self::assertSame([], array_values(array_diff($id, $en)), 'ada di id.php tapi tidak di en.php');
        self::assertSame([], array_values(array_diff($en, $id)), 'ada di en.php tapi tidak di id.php');
    }

    public function testSetiapKunciTerjemahanYangDipakaiAda(): void
    {
        $flat = static function (array $a, string $p = '') use (&$flat): array {
            $o = [];
            foreach ($a as $k => $v) {
                $o = is_array($v) ? array_merge($o, $flat($v, "{$p}{$k}.")) : array_merge($o, ["{$p}{$k}"]);
            }
            return $o;
        };
        $keys = $flat(require APP_PATH . '/app/lang/id.php');
        $missing = [];
        foreach (self::phpFiles('app', 'public') as $file => $src) {
            preg_match_all("/\\bt\\(\\s*'([a-z0-9_]+(?:\\.[a-z0-9_]+)+)'/", $src, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[1] as [$key, $off]) {
                if (!in_array($key, $keys, true)) {
                    $missing[] = "{$file}:" . self::line($src, $off) . " {$key}";
                }
            }
        }
        self::assertSame([], $missing, 'Kunci t() tidak ada di app/lang/id.php');
    }
}
