<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A3 5.1: /api/v1/... goes to the front controller over real HTTP; the old files keep working. */
final class ApiRouterTest extends TestCase
{
    private static ?ApiServer $server = null;

    public static function setUpBeforeClass(): void
    {
        if (getenv('DATABASE_URL') === false || getenv('DATABASE_URL') === '') {
            return;
        }
        self::$server = new ApiServer();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            self::markTestSkipped('DATABASE_URL is not set.');
        }
    }

    public function testHealthAnswersThroughTheRouter(): void
    {
        $response = self::$server->request('GET', '/api/v1/health');
        self::assertSame(200, $response['status']);
        self::assertSame('application/json', $response['headers']['content-type']);
        self::assertSame(['status' => 'ok'], json_decode($response['body'], true));
    }

    public function testAnUnknownPathIsAProblemNotARedirect(): void
    {
        foreach (['/api/v1/nothing', '/api/v1/', '/api/v1/health/'] as $path) {
            $response = self::$server->request('GET', $path);
            self::assertSame(404, $response['status'], $path);
            self::assertSame('application/problem+json', $response['headers']['content-type'], $path);
            self::assertArrayNotHasKey('location', $response['headers'], $path);
        }
    }

    public function testTheRequestIdComesBack(): void
    {
        $response = self::$server->request('GET', '/api/v1/health', ['X-Request-ID' => 'abc-123']);
        self::assertSame('abc-123', $response['headers']['x-request-id']);
    }

    #[DataProvider('oldPaths')]
    public function testTheExistingFilesStillWork(string $path, string $type): void
    {
        $response = self::$server->request('GET', $path);
        self::assertSame(200, $response['status'], $path);
        self::assertStringStartsWith($type, $response['headers']['content-type'], $path);
    }

    public static function oldPaths(): array
    {
        return [
            'the archive page'      => ['/', 'text/html'],
            'the old items API'     => ['/api/items.php', 'application/json'],
            'a static stylesheet'   => ['/assets/css/style.css', 'text/css'],
        ];
    }

    public function testNoCorsHeaders(): void
    {
        $response = self::$server->request('OPTIONS', '/api/v1/health', ['Origin' => 'https://evil.example']);
        self::assertArrayNotHasKey('access-control-allow-origin', $response['headers']);
    }
}
