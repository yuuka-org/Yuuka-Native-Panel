<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Deploy tanpa jeda: entri cadangan di ecosystem, upstream di vhost. */
final class ZeroDowntimeTest extends TestCase
{
    private static function config(string $js): array
    {
        self::assertSame(1, preg_match('/module\.exports = (\{.*\});\s*$/s', $js, $m));
        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    private static function build(string $runtime, ?int $bridgePort, string $start = 'server.js'): array
    {
        return self::config(nodejs_build_ecosystem_config(
            'shop', '/home/nodeapps/apps/shop', $start, 2, 'cluster', true, true, '512M', 'production',
            ['PORT' => '3100', 'SECRET' => 'dummy'], [['name' => 'shop-queue', 'script' => 'queue.js']], $runtime, $bridgePort
        ));
    }

    public function testTanpaPortCadanganTidakAdaEntriCadangan(): void
    {
        $c = self::build('node', null);
        self::assertArrayNotHasKey('yuukaBridge', $c);
        self::assertCount(2, $c['apps']);
    }

    public function testEntriCadanganSamaDenganAppUtamaKecualiPort(): void
    {
        $c = self::build('node', 38000);
        self::assertSame(['shop', 'shop-queue'], array_column($c['apps'], 'name'), 'cadangan bukan bagian dari apps');
        $main = $c['apps'][0];
        $bridge = $c['yuukaBridge'];
        self::assertSame('3100', $main['env']['PORT']);
        self::assertSame('38000', $bridge['env']['PORT']);
        self::assertFalse($bridge['watch'], 'cadangan tidak pernah watch');
        foreach (['script', 'cwd', 'instances', 'exec_mode', 'out_file', 'error_file', 'max_memory_restart'] as $k) {
            self::assertSame($main[$k], $bridge[$k], $k);
        }
        unset($main['env']['PORT'], $bridge['env']['PORT']);
        self::assertSame($main['env'], $bridge['env']);
    }

    public function testRuntimeLainPortCadanganMasukKeArgumen(): void
    {
        $c = self::build('python', 38001, 'app:app --bind 127.0.0.1:$PORT');
        self::assertStringContainsString('38001', (string) $c['yuukaBridge']['args']);
        self::assertStringNotContainsString('38001', (string) $c['apps'][0]['args']);
        self::assertStringContainsString('3100', (string) $c['apps'][0]['args']);
    }

    public function testVhostMemakaiUpstream(): void
    {
        $direct = nginx_build_nodejs_proxy_config('shop.test', 3100);
        self::assertStringContainsString('proxy_pass http://127.0.0.1:3100;', $direct);
        $zd = nginx_build_nodejs_proxy_config('shop.test', 3100, true, 'default', 8650, nginx_zd_upstream_name('shop'));
        self::assertStringContainsString('proxy_pass http://yuuka_zd_shop;', $zd);
        self::assertStringNotContainsString('127.0.0.1:3100', $zd);
        self::assertStringContainsString('proxy_pass http://127.0.0.1:8650;', $zd, '/v1/ API tetap langsung');
        self::assertStringContainsString('proxy_pass http://yuuka_zd_shop;', nginx_build_nodejs_wildcard_proxy_config(3100, 9001, 'yuuka_zd_shop'));
    }

    public function testNamaUpstreamDivalidasi(): void
    {
        $this->expectException(InvalidArgumentException::class);
        nginx_zd_upstream_name('shop; include /etc/passwd');
    }

    public function testNamaCadanganDikenali(): void
    {
        self::assertTrue(NodeService::isZdBridgeName('shop__zd'));
        self::assertFalse(NodeService::isZdBridgeName('shop_zd'));
        self::assertNull(NodeService::zdPortOf(['zero_downtime' => 0, 'zd_port' => 38000, 'port' => 3100]));
        self::assertNull(NodeService::zdPortOf(['zero_downtime' => 1, 'zd_port' => 3100, 'port' => 3100]));
        self::assertSame(38000, NodeService::zdPortOf(['zero_downtime' => 1, 'zd_port' => 38000, 'port' => 3100]));
    }
}
