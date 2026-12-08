<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A3 5.2 (R1): the atelier's key and GET /api/v1/items/{id}. Rolled back, own fixtures. */
final class ApiItemsTest extends TestCase
{
    use RequestFixtures;

    private const KEY = 'test-key-of-the-atelier-0123456789abcdefghijk';      // a fake key, only for tests
    private const BASE = 'https://backroom.example';

    /** @var list<string> what the API logged */
    private array $logged = [];

    private function api(array $config = []): ApiV1
    {
        return new ApiV1(fn (): PDO => $this->pdo,
            $config + ['key_hashes' => [hash('sha256', self::KEY)], 'public_base_url' => self::BASE],
            function (string $line): void {
                $this->logged[] = $line;
            });
    }

    private function get(string $path, ?string $authorization = 'Bearer ' . self::KEY, array $config = []): array
    {
        $headers = $authorization === null ? [] : ['authorization' => $authorization];
        return $this->api($config)->handle('GET', $path, $headers);
    }

    // ------------------------------------------------------------------ the item

    public function testTheItemHasExactlyTheContractFields(): void
    {
        $id = $this->makeItem('Wool overshirt, 90s', 'in_archive', '45.00');
        $response = $this->get("/api/v1/items/$id");

        self::assertSame(200, $response['status']);
        self::assertSame('application/json', $response['headers']['Content-Type']);
        self::assertSame([
            'item_id' => (string) $id, 'title' => 'Wool overshirt, 90s', 'category' => 'Fixtures', 'size' => 'M',
            'colour' => 'black', 'condition' => 'good', 'status' => 'in_archive',
            'photo_url' => 'https://backroom.example/assets/test.svg',
        ], $response['body']);
    }

    public function testNoPriceAndNoShelfCodeEver(): void
    {
        $id = $this->makeItem('Priced coat', 'in_archive', '99.00');
        $json = json_encode($this->get("/api/v1/items/$id")['body']);
        foreach (['price', 'purchase', 'sale', 'shelf', '99'] as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }
    }

    #[DataProvider('everyStatus')]
    public function testEveryStatusIsAnswered(string $status): void
    {
        $id = $this->makeItem("Item $status", $status);
        self::assertSame($status, $this->get("/api/v1/items/$id")['body']['status']);
    }

    public static function everyStatus(): array
    {
        return [['in_archive'], ['requested'], ['in_fitting_room'], ['sold']];
    }

    public function testAnUploadedPhotoGetsAnAbsoluteUrl(): void
    {
        $photo = (int) $this->value("INSERT INTO photos (mime_type, data, width, height) VALUES ('image/jpeg', '\\x01', 1, 1) RETURNING id");
        $id = $this->makeItem('Photo coat');
        $this->pdo->exec("UPDATE items SET photo_id = $photo, photo_path = NULL WHERE id = $id");
        self::assertSame("https://backroom.example/photo.php?id=$photo", $this->get("/api/v1/items/$id")['body']['photo_url']);
    }

    public function testWithoutAPublicBaseUrlThePhotoIsNull(): void
    {
        $id = $this->makeItem('No base');
        self::assertNull($this->get("/api/v1/items/$id", config: ['public_base_url' => null])['body']['photo_url']);
    }

    public function testTitleAndCategoryStayWithinTheContract(): void
    {
        // The database refuses these lengths since Q3; the API cuts them anyway (defence in depth).
        // Dropping the rules here is rolled back with the rest of the test.
        $this->pdo->exec('ALTER TABLE items DROP CONSTRAINT items_title_length');
        $this->pdo->exec('ALTER TABLE categories DROP CONSTRAINT categories_name_length');
        $id = $this->makeItem(str_repeat('é', 250));
        $this->pdo->exec("UPDATE categories SET name = '" . str_repeat('c', 80) . "' WHERE id = {$this->categoryId}");
        $body = $this->get("/api/v1/items/$id")['body'];
        self::assertSame(200, mb_strlen($body['title']));
        self::assertSame(60, mb_strlen($body['category']));
    }

    // ------------------------------------------------------------------ not found

    #[DataProvider('badIds')]
    public function testAnUnknownOrStrangeIdIs404(string $id): void
    {
        $response = $this->get('/api/v1/items/' . $id);
        self::assertSame(404, $response['status']);
        self::assertSame('/problems/not-found', $response['body']['type']);
    }

    public static function badIds(): array
    {
        return [['999999999'], ['0'], ['abc'], ['1.5'], ['-1'], ['1234567890'], ['%31']];
    }

    // ------------------------------------------------------------------ the key

    #[DataProvider('wrongKeys')]
    public function testWithoutTheRightKeyIs401(?string $authorization): void
    {
        $id = $this->makeItem('Locked coat');
        $response = $this->get("/api/v1/items/$id", $authorization);
        self::assertSame(401, $response['status']);
        self::assertSame('/problems/unauthorized', $response['body']['type']);
        self::assertSame('application/problem+json', $response['headers']['Content-Type']);
        self::assertStringNotContainsString('Locked coat', json_encode($response['body']));
    }

    public static function wrongKeys(): array
    {
        return [
            'no header'        => [null],
            'a wrong key'      => ['Bearer wrong-key'],
            'no Bearer'        => [self::KEY],
            'Basic'            => ['Basic ' . base64_encode('a:b')],
            'empty'            => ['Bearer '],
            'the hash itself'  => ['Bearer ' . hash('sha256', self::KEY)],
        ];
    }

    public function testTheKeyIsCheckedBeforeTheItemIsLookedUp(): void
    {
        self::assertSame(401, $this->get('/api/v1/items/999999999', null)['status']);   // no hint that it does not exist
    }

    public function testWithoutAConfiguredKeyEverythingIs401(): void
    {
        $id = $this->makeItem('No keys');
        self::assertSame(401, $this->get("/api/v1/items/$id", config: ['key_hashes' => []])['status']);
    }

    public function testTwoKeysCanBeActive(): void
    {
        $id = $this->makeItem('Two keys');
        $config = ['key_hashes' => [hash('sha256', 'old-key-xyz'), hash('sha256', self::KEY)]];
        self::assertSame(200, $this->get("/api/v1/items/$id", 'Bearer old-key-xyz', $config)['status']);
        self::assertSame(200, $this->get("/api/v1/items/$id", 'bearer ' . self::KEY, $config)['status']);
    }

    public function testOnlyGet(): void
    {
        $id = $this->makeItem('Get only');
        $response = $this->api()->handle('DELETE', "/api/v1/items/$id", ['authorization' => 'Bearer ' . self::KEY]);
        self::assertSame(405, $response['status']);
        self::assertSame('GET', $response['headers']['Allow']);
    }

    public function testTheKeyIsNeverLogged(): void
    {
        $id = $this->makeItem('Logged coat');
        $this->get("/api/v1/items/$id");
        $this->get("/api/v1/items/$id", 'Bearer wrong-key-in-log');
        $written = implode("\n", $this->logged);
        self::assertStringContainsString('/api/v1/items/', $written);
        self::assertStringNotContainsString(self::KEY, $written);
        self::assertStringNotContainsString('wrong-key-in-log', $written);
        self::assertStringNotContainsString('Bearer', $written);
    }

    // ------------------------------------------------------------------ settings from the environment

    public function testTheSettingsComeFromTheEnvironment(): void
    {
        $hash = hash('sha256', self::KEY);
        putenv('ORDERLY_API_KEY_HASH= ' . strtoupper($hash) . ' , not-a-hash ,' . hash('sha256', 'second'));
        putenv('PUBLIC_BASE_URL=https://backroom.example/');
        try {
            $config = ApiV1::configFromEnv();
        } finally {
            putenv('ORDERLY_API_KEY_HASH');
            putenv('PUBLIC_BASE_URL');
        }
        self::assertSame([$hash, hash('sha256', 'second')], $config['key_hashes']);
        self::assertSame('https://backroom.example', $config['public_base_url']);
    }

    #[DataProvider('badBaseUrls')]
    public function testAStrangePublicBaseUrlIsIgnored(string $url): void
    {
        putenv("PUBLIC_BASE_URL=$url");
        try {
            self::assertNull(ApiV1::configFromEnv()['public_base_url']);
        } finally {
            putenv('PUBLIC_BASE_URL');
        }
    }

    public static function badBaseUrls(): array
    {
        return [['javascript:alert(1)'], ['ftp://backroom.example'], ['backroom.example'], ['https://a.example/x?y=1'], ['https://user@a.example'],
                ['http://backroom.example']];
    }
}
