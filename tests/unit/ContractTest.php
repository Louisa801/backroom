<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A3 5.8: Backroom keeps the contract (contract/openapi.json, the same file and hash as in
 * Orderly Atelier's repository). Both directions: what Backroom answers and sends, and what
 * Backroom accepts from the atelier. The fake atelier used by the end-to-end tests is checked
 * too, so it can't drift away from the real one.
 */
final class ContractTest extends TestCase
{
    use RequestFixtures;
    use AtelierFakes;

    private const SHA256 = 'e515f23f52380cd8f795fd956a7ffa4bd60727fb87253c95fa817d616a96f1d2';  // contract 1.1.0
    private const KEY = 'contract-test-key-0123456789';

    private static function assertMatches(mixed $value, string $schema): void
    {
        self::assertNull(Contract::errors($value, $schema), "Does not match $schema");
    }

    // ------------------------------------------------------------------ the file

    public function testTheContractIsTheAgreedVersion(): void
    {
        self::assertSame(self::SHA256, hash_file('sha256', Contract::FILE), 'Never change one side alone.');
        self::assertSame(self::SHA256 . '  openapi.json', trim((string) file_get_contents(Contract::FILE . '.sha256')));
        self::assertSame('1.1.0', Contract::document()['info']['version']);
    }

    public function testTheValidatorRefusesWhatDoesNotMatch(): void
    {
        self::assertNotNull(Contract::errors(['status' => 'sleeping'], 'Health'));
        self::assertNotNull(Contract::errors(['amount' => 15.5, 'currency' => 'EUR'], 'Money'));
        $order = self::order();
        unset($order['invoice']);
        self::assertNotNull(Contract::errors($order, 'RepairOrder'));
        self::assertNotNull(Contract::errors(['item_id' => '1', 'title' => 'x', 'size' => 'XXXL'], 'NewRepairOrder'));
    }

    // ------------------------------------------------------------------ what Backroom answers (R1)

    private function api(): ApiV1
    {
        return new ApiV1(fn (): PDO => $this->pdo,
            ['key_hashes' => [hash('sha256', self::KEY)], 'public_base_url' => 'https://backroom.example'], static fn () => null);
    }

    public function testHealthAndAnItemMatch(): void
    {
        self::assertMatches($this->api()->handle('GET', '/api/v1/health', [])['body'], 'Health');
        foreach (['in_archive', 'sold', 'in_repair'] as $status) {
            $id = $this->makeItem(str_repeat('t', 200), $status);
            $response = $this->api()->handle('GET', "/api/v1/items/$id", ['authorization' => 'Bearer ' . self::KEY]);
            self::assertSame(200, $response['status']);
            self::assertMatches($response['body'], 'Item');
        }
    }

    public function testEveryProblemMatches(): void
    {
        $api = $this->api();
        $failing = new ApiV1(static fn (): PDO => throw new RuntimeException('down'), ['key_hashes' => [], 'public_base_url' => null], static fn () => null);
        foreach ([
            [401, $api->handle('GET', '/api/v1/items/1', [])],
            [404, $api->handle('GET', '/api/v1/items/999999999', ['authorization' => 'Bearer ' . self::KEY])],
            [405, $api->handle('POST', '/api/v1/health', [])],
            [500, $failing->handle('GET', '/api/v1/health', [])],
        ] as [$status, $response]) {
            self::assertSame($status, $response['status']);
            self::assertMatches($response['body'], 'Problem');
            self::assertMatchesRegularExpression('/^[A-Za-z0-9-]{1,64}$/', $response['headers']['X-Request-ID']);
        }
    }

    // ------------------------------------------------------------------ what Backroom sends

    public function testWhatBackroomSendsMatches(): void
    {
        $this->answers = [self::json(201, self::order()), self::json(201, self::order()), self::json(200, self::order())];
        $client = $this->client();
        $client->createRepairOrder(42, str_repeat('é', 250), 'XL', ['12', '13', '14'], str_repeat('n', 500));
        $client->createRepairOrder(43, 'Coat', 'M', [], null);
        $client->decide('WO-1', '5', 'declined');
        self::assertMatches(json_decode($this->calls[0]['body'], true), 'NewRepairOrder');
        self::assertMatches(json_decode($this->calls[1]['body'], true), 'NewRepairOrder');
        self::assertMatches(json_decode($this->calls[2]['body'], true), 'Decision');
    }

    // ------------------------------------------------------------------ what Backroom accepts

    /** Every example the contract gives for a RepairOrder, a list or the price list is read without complaint. */
    public function testTheContractsOwnExamplesAreUnderstood(): void
    {
        $seen = 0;
        foreach (Contract::document()['paths'] as $path => $operations) {
            foreach ($operations as $operation) {
                foreach (is_array($operation) ? ($operation['responses'] ?? []) : [] as $status => $response) {
                    $content = $response['content']['application/json'] ?? null;
                    if ((int) $status >= 300 || $content === null) {
                        continue;
                    }
                    foreach ($content['examples'] ?? [] as $example) {
                        $value = $example['value'];
                        $ref = $content['schema']['$ref'] ?? '';
                        if (str_ends_with($ref, '/RepairOrder')) {
                            AtelierFormat::order($value);
                        } elseif (str_ends_with($ref, '/RepairOrderList')) {
                            array_map(AtelierFormat::order(...), $value['data']);
                        } elseif (str_ends_with($ref, '/TaskList')) {
                            array_map(AtelierFormat::task(...), $value['data']);
                        } else {
                            continue;
                        }
                        $seen++;
                    }
                }
            }
        }
        self::assertGreaterThanOrEqual(5, $seen, "$path: too few examples found");
    }

    public function testTheTestDoublesMatchTheContract(): void
    {
        self::assertMatches(self::order(), 'RepairOrder');
        self::assertMatches(self::task(), 'Task');
    }

    // ------------------------------------------------------------------ the fake atelier

    #[DataProvider('fakeAnswers')]
    public function testTheFakeAtelierKeepsTheContract(Closure $steps): void
    {
        $file = tempnam(sys_get_temp_dir(), 'fake-orderly');
        unlink($file);
        $fake = new FakeOrderly($file);
        $call = static fn (string $method, string $path, ?array $body = null, ?string $key = FakeOrderly::KEY): array =>
            $fake->handle($method, $path, $key === null ? null : "Bearer $key", $body === null ? '' : json_encode($body));
        try {
            foreach ($steps($call, $fake) as [$schema, [$status, $body]]) {
                self::assertMatches($body, $schema);
            }
        } finally {
            @unlink($file);
        }
    }

    public static function fakeAnswers(): array
    {
        $new = ['item_id' => '42', 'title' => 'Coat', 'size' => 'M', 'task_ids' => ['12'], 'defect_note' => 'Zip'];
        return [
            'health, price list, problems' => [static fn ($call) => [
                ['Health', $call('GET', '/api/v1/health')],
                ['TaskList', $call('GET', '/api/v1/tasks')],
                ['Problem', $call('GET', '/api/v1/tasks', null, 'wrong')],
                ['Problem', $call('GET', '/api/v1/repair-orders/WO-1')],
                ['Problem', $call('POST', '/api/v1/repair-orders', ['item_id' => '1', 'title' => 'x', 'size' => 'M'])],
            ]],
            'an order through its life' => [static function ($call, FakeOrderly $fake) use ($new) {
                $steps = [['RepairOrder', $call('POST', '/api/v1/repair-orders', $new)],
                          ['RepairOrder', $call('POST', '/api/v1/repair-orders', $new)]];
                $fake->handle('POST', '/__control/orders/WO-2001', null,
                    json_encode(['status' => 'in_progress', 'approval' => ['id' => '7', 'description' => 'Lining', 'qty' => '1', 'unit' => 'piece', 'cents' => 1500]]));
                $steps[] = ['RepairOrder', $call('GET', '/api/v1/repair-orders/WO-2001')];
                $steps[] = ['RepairOrder', $call('PUT', '/api/v1/repair-orders/WO-2001/approvals/7/decision', ['decision' => 'approved'])];
                $steps[] = ['Problem', $call('PUT', '/api/v1/repair-orders/WO-2001/approvals/7/decision', ['decision' => 'declined'])];
                $steps[] = ['Problem', $call('PUT', '/api/v1/repair-orders/WO-2001/collection')];
                $fake->handle('POST', '/__control/orders/WO-2001', null, json_encode(['status' => 'invoiced', 'invoice_cents' => 3300]));
                $steps[] = ['RepairOrder', $call('PUT', '/api/v1/repair-orders/WO-2001/collection')];
                $_GET = ['page' => '1', 'page_size' => '100'];
                $steps[] = ['RepairOrderList', $call('GET', '/api/v1/repair-orders')];
                $_GET = [];
                return $steps;
            }],
        ];
    }
}
