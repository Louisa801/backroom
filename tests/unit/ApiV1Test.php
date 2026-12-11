<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A3 5.1: the API's front controller (ApiV1::handle) without HTTP. Rolled back, own fixtures. */
final class ApiV1Test extends TestCase
{
    use RequestFixtures;

    private function api(array $config = []): ApiV1
    {
        return new ApiV1(fn (): PDO => $this->pdo, $config + ['key_hashes' => [], 'public_base_url' => null], static fn () => null);
    }

    public function testHealthNeedsNoKey(): void
    {
        $response = $this->api()->handle('GET', '/api/v1/health', []);
        self::assertSame(200, $response['status']);
        self::assertSame(['status' => 'ok'], $response['body']);
        self::assertSame('application/json', $response['headers']['Content-Type']);
        self::assertSame('no-store', $response['headers']['Cache-Control']);
        self::assertSame('nosniff', $response['headers']['X-Content-Type-Options']);
    }

    public function testAnUnknownPathIs404(): void
    {
        $response = $this->api()->handle('GET', '/api/v1/shelves', []);
        self::assertSame(404, $response['status']);
        self::assertSame('application/problem+json', $response['headers']['Content-Type']);
        self::assertSame([
            'type' => '/problems/not-found', 'title' => 'Not found', 'status' => 404,
            'detail' => 'There is no /api/v1/shelves in this API.', 'instance' => '/api/v1/shelves',
        ], $response['body']);
    }

    public function testAWrongMethodIs405WithAllow(): void
    {
        $response = $this->api()->handle('POST', '/api/v1/health', []);
        self::assertSame(405, $response['status']);
        self::assertSame('/problems/method-not-allowed', $response['body']['type']);
        self::assertSame('GET', $response['headers']['Allow']);
    }

    public function testADatabaseThatFailsIsA500WithoutDetails(): void
    {
        $api = new ApiV1(static fn (): PDO => throw new RuntimeException('could not connect to secret-host'),
            ['key_hashes' => [], 'public_base_url' => null], static fn () => null);
        $response = $api->handle('GET', '/api/v1/health', []);
        self::assertSame(500, $response['status']);
        self::assertSame('/problems/internal-error', $response['body']['type']);
        self::assertStringNotContainsString('secret-host', json_encode($response['body']));
    }

    #[DataProvider('requestIds')]
    public function testTheRequestIdIsKeptOrMadeNew(?string $given, bool $kept): void
    {
        $headers = $given === null ? [] : ['x-request-id' => $given];
        $id = $this->api()->handle('GET', '/api/v1/health', $headers)['headers']['X-Request-ID'];
        if ($kept) {
            self::assertSame($given, $id);
        } else {
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id);
        }
    }

    public static function requestIds(): array
    {
        return [
            'none'           => [null, false],
            'a good one'     => ['3f2c9a1e-77aa-4b1c-9d2e-123456789abc', true],
            'with a newline' => ["abc\r\nSet-Cookie: x=1", false],
            'too long'       => [str_repeat('a', 65), false],
        ];
    }

    public function testTheQueryStringDoesNotChangeTheRoute(): void
    {
        self::assertSame(200, $this->api()->handle('GET', '/api/v1/health?x=1', [])['status']);
    }
}
