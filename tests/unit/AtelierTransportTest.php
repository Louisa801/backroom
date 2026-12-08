<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** A3 5.4: the real curl transport over HTTP, against tests/support/fake_orderly.php. */
final class AtelierTransportTest extends TestCase
{
    private static ?ApiServer $fake = null;
    private static string $base;

    public static function setUpBeforeClass(): void
    {
        self::$fake = new ApiServer([], 'tests/support/fake_orderly.php');
        self::$base = 'http://127.0.0.1:' . self::$fake->port . '/api/v1';
    }

    public static function tearDownAfterClass(): void
    {
        self::$fake?->stop();
    }

    private static function get(string $path, string $method = 'GET', ?string $body = null, array $headers = []): array
    {
        return AtelierTransport::curl($method, self::$base . $path, $headers, $body);
    }

    public function testAnAnswerWithStatusHeadersAndBody(): void
    {
        $response = self::get('/health');
        self::assertSame(200, $response['status']);
        self::assertSame('application/json', $response['headers']['content-type']);
        self::assertSame(['status' => 'ok'], json_decode($response['body'], true));
    }

    public function testMethodHeadersAndBodyArrive(): void
    {
        $response = self::get('/echo', 'PUT', '{"decision":"approved"}',
            ['Authorization' => 'Bearer k-1', 'Content-Type' => 'application/json']);
        self::assertSame(['method' => 'PUT', 'authorization' => 'Bearer k-1', 'content_type' => 'application/json',
                          'body' => '{"decision":"approved"}'], json_decode($response['body'], true));
    }

    public function testAnAnswerAfterThreeSecondsIsATimeout(): void
    {
        $start = microtime(true);
        try {
            self::get('/slow');
            self::fail('Expected a time-out.');
        } catch (AtelierTransportException $e) {
            self::assertTrue($e->timedOut);
        }
        self::assertLessThan(4.0, microtime(true) - $start);
    }

    public function testARedirectIsNotFollowed(): void
    {
        $response = self::get('/redirect');
        self::assertSame(302, $response['status']);
        self::assertSame('/api/v1/health', $response['headers']['location']);
    }

    public function testAnAnswerOver256KbIsCutOff(): void
    {
        $this->expectException(AtelierTransportException::class);
        $this->expectExceptionMessage('too_big');
        self::get('/big');
    }

    public function testRetryAfterIsRead(): void
    {
        self::assertSame('20', self::get('/limited')['headers']['retry-after']);
    }

    public function testNoServerIsAConnectionError(): void
    {
        try {
            AtelierTransport::curl('GET', 'http://127.0.0.1:1/api/v1/health', [], null);
            self::fail('Expected a connection error.');
        } catch (AtelierTransportException $e) {
            self::assertFalse($e->timedOut);
            self::assertSame('connection', $e->getMessage());
        }
    }

    public function testAProxyFromTheEnvironmentIsIgnored(): void
    {
        putenv('http_proxy=http://127.0.0.1:1');
        putenv('HTTP_PROXY=http://127.0.0.1:1');
        try {
            self::assertSame(200, self::get('/health')['status']);
        } finally {
            putenv('http_proxy');
            putenv('HTTP_PROXY');
        }
    }

    public function testOnlyHttpAndHttps(): void
    {
        $this->expectException(AtelierTransportException::class);
        AtelierTransport::curl('GET', 'file:///etc/hosts', [], null);
    }
}
