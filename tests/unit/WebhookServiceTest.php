<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Bagian WebhookService tanpa DB: tanda tangan, deteksi provider, parsing event. */
final class WebhookServiceTest extends TestCase
{
    private const SECRET = 'rahasia-uji-0123456789abcdef';

    private static function sig(string $body, string $secret = self::SECRET): string
    {
        return hash_hmac('sha256', $body, $secret);
    }

    public function testTandaTanganGithubValid(): void
    {
        $body = '{"ref":"refs/heads/main"}';
        self::assertTrue(WebhookService::verifySignature(['x-hub-signature-256' => 'sha256=' . self::sig($body)], $body, self::SECRET));
        // Huruf besar di hex tetap diterima
        self::assertTrue(WebhookService::verifySignature(['x-hub-signature-256' => 'sha256=' . strtoupper(self::sig($body))], $body, self::SECRET));
    }

    /** @return iterable<string,array{array<string,string>}> */
    public static function tandaTanganDitolak(): iterable
    {
        $body = '{"ref":"refs/heads/main"}';
        yield 'tanpa header' => [[]];
        yield 'secret lain' => [['x-hub-signature-256' => 'sha256=' . self::sig($body, 'lain')]];
        yield 'body diubah' => [['x-hub-signature-256' => 'sha256=' . self::sig($body . ' ')]];
        yield 'tanpa prefix' => [['x-hub-signature-256' => self::sig($body)]];
        yield 'sha1 saja' => [['x-hub-signature' => 'sha1=' . hash_hmac('sha1', $body, self::SECRET)]];
        yield 'kosong' => [['x-hub-signature-256' => 'sha256=']];
        yield 'token gitlab salah' => [['x-gitlab-token' => 'salah']];
        yield 'token kosong' => [['x-yuuka-token' => '']];
        yield 'satu valid satu salah' => [['x-hub-signature-256' => 'sha256=' . self::sig($body), 'x-gitea-signature' => self::sig($body, 'lain')]];
        yield 'token valid + HMAC salah' => [['x-gitlab-token' => self::SECRET, 'x-hub-signature-256' => 'sha256=00']];
    }

    /** @param array<string,string> $headers */
    #[DataProvider('tandaTanganDitolak')]
    public function testTandaTanganDitolak(array $headers): void
    {
        self::assertFalse(WebhookService::verifySignature($headers, '{"ref":"refs/heads/main"}', self::SECRET));
    }

    public function testSecretKosongSelaluDitolak(): void
    {
        self::assertFalse(WebhookService::verifySignature(['x-yuuka-token' => ''], '', ''));
        self::assertFalse(WebhookService::verifySignature(['x-hub-signature-256' => 'sha256=' . hash_hmac('sha256', 'x', '')], 'x', ''));
    }

    public function testProviderLainValid(): void
    {
        $body = '{}';
        foreach (['x-gitea-signature', 'x-forgejo-signature', 'x-gogs-signature'] as $h) {
            self::assertTrue(WebhookService::verifySignature([$h => self::sig($body)], $body, self::SECRET), $h);
        }
        self::assertTrue(WebhookService::verifySignature(['x-hub-signature' => 'sha256=' . self::sig($body)], $body, self::SECRET), 'Bitbucket');
        self::assertTrue(WebhookService::verifySignature(['x-gitlab-token' => self::SECRET], $body, self::SECRET));
        self::assertTrue(WebhookService::verifySignature(['x-yuuka-token' => self::SECRET], $body, self::SECRET));
        // GitHub mengirim SHA-1 dan SHA-256 sekaligus: SHA-1 diabaikan
        self::assertTrue(WebhookService::verifySignature([
            'x-hub-signature' => 'sha1=abc', 'x-hub-signature-256' => 'sha256=' . self::sig($body),
        ], $body, self::SECRET));
    }

    public function testDeteksiProvider(): void
    {
        self::assertSame('github', WebhookService::detectProvider(['x-github-event' => 'push']));
        // Gitea mengirim X-GitHub-Event juga
        self::assertSame('gitea', WebhookService::detectProvider(['x-github-event' => 'push', 'x-gitea-event' => 'push']));
        self::assertSame('gitea', WebhookService::detectProvider(['x-forgejo-event' => 'push']));
        self::assertSame('gitlab', WebhookService::detectProvider(['x-gitlab-event' => 'Push Hook']));
        self::assertSame('bitbucket', WebhookService::detectProvider(['x-event-key' => 'repo:push']));
        self::assertSame('generic', WebhookService::detectProvider([]));
    }

    public function testEventGithub(): void
    {
        $e = WebhookService::parseEvent('github', ['x-github-event' => 'push'], json_encode(['ref' => 'refs/heads/feature/x', 'after' => str_repeat('ab', 20)]));
        self::assertSame(['push', 'feature/x', false, false], [$e['kind'], $e['branch'], $e['tag'], $e['deleted']]);
        self::assertSame(str_repeat('ab', 20), $e['after']);

        $tag = WebhookService::parseEvent('github', ['x-github-event' => 'push'], '{"ref":"refs/tags/v1.2"}');
        self::assertTrue($tag['tag']);
        self::assertNull($tag['branch']);

        $del = WebhookService::parseEvent('github', ['x-github-event' => 'push'], json_encode(['ref' => 'refs/heads/old', 'deleted' => true, 'after' => str_repeat('0', 40)]));
        self::assertTrue($del['deleted']);

        self::assertSame('ping', WebhookService::parseEvent('github', ['x-github-event' => 'ping'], '{}')['kind']);
        self::assertSame('other', WebhookService::parseEvent('github', ['x-github-event' => 'pull_request'], '{}')['kind']);
    }

    public function testGithubFormUrlencoded(): void
    {
        $body = 'payload=' . urlencode('{"ref":"refs/heads/main"}');
        $e = WebhookService::parseEvent('github', ['x-github-event' => 'push', 'content-type' => 'application/x-www-form-urlencoded'], $body);
        self::assertSame('main', $e['branch']);
    }

    public function testEventGitlabGiteaBitbucketGeneric(): void
    {
        $gl = WebhookService::parseEvent('gitlab', ['x-gitlab-event' => 'Push Hook'], '{"ref":"refs/heads/main","after":"0000000000000000000000000000000000000000"}');
        self::assertSame(['push', 'main', true], [$gl['kind'], $gl['branch'], $gl['deleted']]);
        self::assertTrue(WebhookService::parseEvent('gitlab', ['x-gitlab-event' => 'Tag Push Hook'], '{"ref":"refs/tags/v1"}')['tag']);
        self::assertSame('other', WebhookService::parseEvent('gitlab', ['x-gitlab-event' => 'Merge Request Hook'], '{}')['kind']);

        self::assertSame('dev', WebhookService::parseEvent('gitea', ['x-gitea-event' => 'push'], '{"ref":"refs/heads/dev"}')['branch']);

        $bb = WebhookService::parseEvent('bitbucket', ['x-event-key' => 'repo:push'], json_encode(['push' => ['changes' => [['new' => ['type' => 'branch', 'name' => 'main', 'target' => ['hash' => 'abcdef1234']]]]]]));
        self::assertSame(['push', 'main', 'refs/heads/main', 'abcdef1234'], [$bb['kind'], $bb['branch'], $bb['ref'], $bb['after']]);
        $bbTag = WebhookService::parseEvent('bitbucket', ['x-event-key' => 'repo:push'], json_encode(['push' => ['changes' => [['new' => ['type' => 'tag', 'name' => 'v1']]]]]));
        self::assertTrue($bbTag['tag']);
        $bbDel = WebhookService::parseEvent('bitbucket', ['x-event-key' => 'repo:push'], json_encode(['push' => ['changes' => [['new' => null]]]]));
        self::assertTrue($bbDel['deleted']);

        // curl dari CI: tanpa body = deploy branch yang dipantau
        $g = WebhookService::parseEvent('generic', [], '');
        self::assertSame(['push', null], [$g['kind'], $g['branch']]);
        self::assertSame('main', WebhookService::parseEvent('generic', [], '{"ref":"main"}')['branch']);
    }

    public function testPayloadAnehTidakMembuatError(): void
    {
        foreach (['', 'bukan json', '[]', '{"ref":123}', '{"ref":["a"]}', '{"after":"; rm -rf /"}', str_repeat('[', 200) . str_repeat(']', 200)] as $body) {
            $e = WebhookService::parseEvent('github', ['x-github-event' => 'push'], $body);
            self::assertSame('push', $e['kind']);
            self::assertNull($e['branch']);
            self::assertSame('', $e['after'], 'commit hanya hex');
        }
        $bb = WebhookService::parseEvent('bitbucket', ['x-event-key' => 'repo:push'], '{"push":{"changes":["x"]}}');
        self::assertTrue($bb['deleted']);
    }

    public function testRedaksiKredensialDiUrl(): void
    {
        self::assertSame(
            "fatal: unable to access 'https://***@github.com/u/r.git/'",
            WebhookService::redact("fatal: unable to access 'https://user:ghp_rahasia@github.com/u/r.git/'")
        );
        self::assertSame('Fast-forward', WebhookService::redact('Fast-forward'));
    }

    public function testValidasiNamaBranch(): void
    {
        $m = new ReflectionMethod(WebhookService::class, 'normalizeBranch');
        foreach (['main', 'release/1.2', 'feature_x-y', 'v1.0'] as $ok) {
            self::assertSame($ok, $m->invoke(null, $ok));
        }
        self::assertNull($m->invoke(null, '  '));
        foreach (['-x', '--upload-pack=evil', 'a..b', 'a b', "ma\nin", 'a/', '/a', 'x.lock', 'a@{1}', 'a;b', 'a//b'] as $bad) {
            try {
                $m->invoke(null, $bad);
                self::fail("branch {$bad} seharusnya ditolak");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
