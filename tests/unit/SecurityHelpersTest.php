<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class SecurityHelpersTest extends TestCase
{
    public function testValidCidr(): void
    {
        foreach (['1.2.3.4', '10.0.0.0/8', '0.0.0.0/0', '2001:db8::/32', '::1', 'fe80::1/128'] as $ok) {
            self::assertTrue(SecurityService::validCidr($ok), $ok);
        }
        foreach (['1.2.3.4/33', '2001:db8::/129', '1.2.3', '999.1.1.1', 'a.b.c.d', '1.2.3.4/', "1.2.3.4\n", '1.2.3.4 ', '1.2.3.4/8/8', ''] as $bad) {
            self::assertFalse(SecurityService::validCidr($bad), json_encode($bad));
        }
    }

    public function testCidrContains(): void
    {
        self::assertTrue(SecurityService::cidrContains('10.0.0.0/8', '10.255.1.2'));
        self::assertFalse(SecurityService::cidrContains('10.0.0.0/8', '11.0.0.1'));
        self::assertTrue(SecurityService::cidrContains('192.168.1.0/25', '192.168.1.127'));
        self::assertFalse(SecurityService::cidrContains('192.168.1.0/25', '192.168.1.128'));
        self::assertTrue(SecurityService::cidrContains('0.0.0.0/0', '8.8.8.8'));
        self::assertTrue(SecurityService::cidrContains('1.2.3.4', '1.2.3.4'));
        self::assertFalse(SecurityService::cidrContains('1.2.3.4', '1.2.3.5'));
        self::assertTrue(SecurityService::cidrContains('2001:db8::/32', '2001:db8:ffff::1'));
        self::assertFalse(SecurityService::cidrContains('2001:db8::/32', '2001:db9::1'));
        self::assertFalse(SecurityService::cidrContains('10.0.0.0/8', '::ffff:10.0.0.1'), 'beda keluarga alamat');
        self::assertFalse(SecurityService::cidrContains('rusak', '1.2.3.4'));
    }

    public function testCspNonceDanKebijakan(): void
    {
        $nonce = csp_nonce();
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{24}$/D', $nonce, '144 bit, aman untuk header');
        self::assertSame($nonce, csp_nonce(), 'satu nonce per request');

        $policy = csp_policy();
        $directives = [];
        foreach (explode('; ', $policy) as $d) {
            [$name, $value] = explode(' ', $d, 2);
            $directives[$name] = $value;
        }
        self::assertSame("'self' 'nonce-{$nonce}'", $directives['script-src']);
        self::assertStringNotContainsString('unsafe-inline', $directives['script-src']);
        self::assertStringNotContainsString('unsafe-eval', $policy);
        self::assertSame("'none'", $directives['object-src']);
        foreach (['default-src', 'connect-src', 'frame-ancestors', 'form-action', 'base-uri', 'font-src'] as $k) {
            self::assertSame("'self'", $directives[$k], $k);
        }
        self::assertDoesNotMatchRegularExpression('#https?:|\*#', $policy, 'tidak ada host luar / wildcard');

        self::assertStringContainsString("script-src 'self' 'unsafe-inline'", csp_policy(true), 'mode plugin');
    }

    public function testCsrfToken(): void
    {
        $_SESSION = [];
        $t = Csrf::token();
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $t);
        self::assertSame($t, Csrf::token());
        self::assertStringContainsString('name="_csrf" value="' . $t . '"', Csrf::field());
        $_SESSION = [];
        self::assertNotSame($t, Csrf::token(), 'sesi baru = token baru');
    }

    public function testRbacMatriks(): void
    {
        self::assertTrue(Rbac::can('admin', 'permission.yang.tidak.ada'), 'admin boleh semua');
        self::assertFalse(Rbac::can('operator', 'permission.yang.tidak.ada'), 'permission tak dikenal = tolak');
        foreach (['terminal.access', 'users.manage', 'settings.manage', 'security.manage', 'plugin.manage', 'server.manage_configuration'] as $p) {
            foreach (['operator', 'developer', 'viewer', '', 'Admin'] as $role) {
                self::assertFalse(Rbac::can($role, $p), "{$role} tidak boleh {$p}");
            }
        }
        self::assertTrue(Rbac::can('developer', 'nodejs.control'));
        self::assertFalse(Rbac::can('developer', 'nodejs.delete'));
        self::assertTrue(Rbac::can('viewer', 'website.view'));
        self::assertFalse(Rbac::can('viewer', 'logs.view'));
        self::assertFalse(Rbac::can('viewer', 'files.manage'));
    }
}
