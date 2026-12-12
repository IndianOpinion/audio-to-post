<?php

declare(strict_types=1);

namespace IndianOpinion\AudioToPost\Tests\Unit;

use IndianOpinion\AudioToPost\Adapter\ChunkRequest;
use IndianOpinion\AudioToPost\Adapter\HttpMultipartAdapter;
use IndianOpinion\AudioToPost\Draft\LlmJsonCaller;
use IndianOpinion\AudioToPost\Http\HttpResponse;
use IndianOpinion\AudioToPost\Http\UrlGuard;
use IndianOpinion\AudioToPost\ProviderException;
use IndianOpinion\AudioToPost\SourceException;
use IndianOpinion\AudioToPost\Tests\Support\AudioFixtures;
use IndianOpinion\AudioToPost\Tests\Support\ScriptedHttp;
use IndianOpinion\AudioToPost\WordPress\Settings;
use PHPUnit\Framework\TestCase;

/**
 * Provider endpoints the operator configures may not reach loopback,
 * private, link-local or reserved addresses unless the server opts in
 * (issue 25).
 */
final class EndpointGuardTest extends TestCase
{
    private const KEY = 'sk-test-0123456789abcdefghijkl';

    protected function tearDown(): void
    {
        AudioFixtures::cleanup();
    }

    private static function guard(): UrlGuard
    {
        return new UrlGuard(static fn (string $host): array => match ($host) {
            'stt.example' => ['93.184.216.34'],
            'internal.example' => ['10.0.0.5'],
            'mixed.example' => ['93.184.216.34', '169.254.169.254'],
            default => [],
        });
    }

    /** @param array<string, mixed> $extra */
    private function adapter(ScriptedHttp $http, string $endpoint, array $extra = []): HttpMultipartAdapter
    {
        return new HttpMultipartAdapter($http, $extra + ['endpoint' => $endpoint, 'model' => 'stt-1', 'key' => self::KEY], self::guard());
    }

    private function request(): ChunkRequest
    {
        $f = AudioFixtures::mp3(2.0);

        return new ChunkRequest($f['path'], 'mp3', 60_000, 2000, null, 'req-1', 0);
    }

    public function testGuardRefusesLocalAndPrivateEndpoints(): void
    {
        $g = self::guard();
        foreach (['https://127.0.0.1:8956/x', 'https://127.0.0.2/x', 'http://10.0.0.5/x', 'https://169.254.169.254/latest', 'https://[::1]/x', 'https://localhost/x', 'https://intranet/x', 'https://internal.example/x', 'https://mixed.example/x', 'https://user:pw@stt.example/x', 'ftp://stt.example/x'] as $url) {
            try {
                $g->checkEndpoint($url);
                self::fail($url . ' was accepted');
            } catch (SourceException $e) {
                self::assertSame('unsafe_url', $e->errorCode(), $url);
            }
        }
        self::assertSame(['host' => 'stt.example', 'port' => 8443, 'ips' => ['93.184.216.34']], $g->checkEndpoint('https://stt.example:8443/v1'));
        self::assertNull($g->checkEndpoint('https://93.184.216.34/v1'));
    }

    public function testMultipartRefusesBeforeSendingTheKey(): void
    {
        foreach (['https://127.0.0.2:8956/audio' => true, 'https://internal.example/audio' => false] as $endpoint => $literal) {
            $http = new ScriptedHttp();
            $a = $this->adapter($http, $endpoint);
            if ($literal) {
                self::assertFalse($a->isConfigured());
                self::assertStringContainsString('AUDIOPOST_ALLOW_LOCAL_ENDPOINTS', implode(' ', $a->configurationProblems()));
            } else {
                self::assertTrue($a->isConfigured(), 'a host name is only known after DNS');
            }
            try {
                $a->transcribe($this->request());
                self::fail($endpoint . ' was called');
            } catch (ProviderException $e) {
                self::assertSame(ProviderException::AUTH, $e->errorCode());
            }
            self::assertSame([], $http->requests, 'no request, so the key never left');
        }
    }

    public function testMultipartPinsAPublicEndpoint(): void
    {
        $http = new ScriptedHttp();
        $http->on('POST https://stt.example/audio', new HttpResponse(200, [], (string) json_encode(['text' => 'hello', 'duration' => 1.0])));
        $this->adapter($http, 'https://stt.example/audio')->transcribe($this->request());
        self::assertSame(['host' => 'stt.example', 'port' => 443, 'ips' => ['93.184.216.34']], $http->requests[0]['options']['pin'] ?? null);
    }

    public function testAllowLocalOptIn(): void
    {
        $http = new ScriptedHttp();
        $http->on('POST http://localhost:9000/audio', new HttpResponse(200, [], (string) json_encode(['text' => 'hello', 'duration' => 1.0])));
        $a = $this->adapter($http, 'http://localhost:9000/audio', ['allow_local' => true]);
        self::assertTrue($a->isConfigured());
        $a->transcribe($this->request());
        self::assertCount(1, $http->requests);
        self::assertArrayNotHasKey('pin', $http->requests[0]['options']);
        self::assertFalse(Settings::allowLocalEndpoints(), 'off unless the constant is defined');
    }

    public function testGenericModelBaseUrl(): void
    {
        $caller = static fn (string $base, bool $local = false): LlmJsonCaller => new LlmJsonCaller(['provider' => 'generic', 'base_url' => $base, 'model' => 'm', 'key' => self::KEY, 'timeout' => 30, 'allow_local' => $local], null, self::guard());
        self::assertStringContainsString('AUDIOPOST_ALLOW_LOCAL_ENDPOINTS', implode(' ', $caller('https://127.0.0.1:8956/v1')->configurationProblems()));
        self::assertStringContainsString('https', implode(' ', $caller('http://10.0.0.5/v1')->configurationProblems()));
        self::assertSame([], $caller('http://127.0.0.1:11434/v1', true)->configurationProblems());
        self::assertSame([], $caller('https://internal.example/v1')->configurationProblems());
        try {
            $caller('https://internal.example/v1')->call(['schema_name' => 's', 'schema' => ['type' => 'object'], 'prompt' => 'p', 'input' => 'i', 'max_output_tokens' => 100], []);
            self::fail('a private base URL was called');
        } catch (ProviderException $e) {
            self::assertSame(ProviderException::AUTH, $e->errorCode());
            self::assertStringContainsString('private or reserved', $e->getMessage());
        }
    }

    public function testBaseUrlSettingMustBeAWebUrl(): void
    {
        self::assertSame('', Settings::sanitize(['model_base_url' => 'javascript:alert(1)'])['model_base_url']);
        self::assertSame('', Settings::sanitize(['model_base_url' => '10.0.0.5'])['model_base_url']);
        self::assertSame('https://api.example.com/v1', Settings::sanitize(['model_base_url' => 'https://api.example.com/v1'])['model_base_url']);
    }
}
