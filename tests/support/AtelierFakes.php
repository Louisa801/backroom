<?php
declare(strict_types=1);

/**
 * Test doubles for AtelierClient: a scripted transport (no network), a clock and contract-shaped
 * answers. Used inside a test that has $this->pdo in a transaction (RequestFixtures).
 */
trait AtelierFakes
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    private array $calls = [];
    /** @var list<array|Throwable|Closure> what the transport answers, in order */
    private array $answers = [];
    private float $clock = 1_800_000_000.0;
    /** @var list<float> */
    private array $slept = [];
    /** @var list<string> */
    private array $logLines = [];

    private function client(?string $base = 'https://atelier.example/api/v1', ?string $key = 'atelier-test-key-123'): AtelierClient
    {
        $this->pdo->exec('DELETE FROM integration_state');
        return $this->sameClient($base, $key);
    }

    /** A new client object on the same database state (the next page view). */
    private function sameClient(?string $base = 'https://atelier.example/api/v1', ?string $key = 'atelier-test-key-123'): AtelierClient
    {
        return new AtelierClient($this->pdo, $base, $key,
            function (string $method, string $url, array $headers, ?string $body): array {
                $this->calls[] = compact('method', 'url', 'headers', 'body');
                $answer = array_shift($this->answers) ?? throw new LogicException('No answer scripted for ' . $url);
                if ($answer instanceof Throwable) {
                    throw $answer;
                }
                return $answer instanceof Closure ? $answer($method, $url, $headers, $body) : $answer;
            },
            fn (): float => $this->clock,
            function (float $seconds): void {
                $this->slept[] = $seconds;
            },
            function (string $line): void {
                $this->logLines[] = $line;
            });
    }

    private static function json(int $status, mixed $body, array $headers = []): array
    {
        return ['status' => $status, 'headers' => $headers + ['content-type' => $status >= 400 ? 'application/problem+json' : 'application/json'],
                'body' => json_encode($body)];
    }

    private static function problem(int $status, string $type, array $headers = []): array
    {
        return self::json($status, ['type' => "/problems/$type", 'title' => 'T', 'status' => $status, 'detail' => 'D', 'instance' => '/x'], $headers);
    }

    private static function timeout(): AtelierTransportException
    {
        return new AtelierTransportException('timeout', true);
    }

    private static function money(int $cents): array
    {
        return ['amount' => $cents, 'currency' => 'EUR'];
    }

    private static function task(string $id = '12', string $name = 'Replace zip', int $cents = 1800): array
    {
        return ['id' => $id, 'category' => 'zips', 'name' => $name, 'unit' => 'piece', 'default_qty' => '1',
                'unit_price_excl_vat' => self::money($cents)];
    }

    /** A RepairOrder as the contract describes it. */
    private static function order(string $number = 'WO-2001', string $status = 'new', array $extra = []): array
    {
        return $extra + [
            'number' => $number, 'item_id' => '42', 'item_code' => 'BR-42', 'title' => 'Wool overshirt', 'size' => 'M',
            'status' => $status, 'defect_note' => 'Zip broken', 'cancel_reason' => null,
            'created_at' => '2026-12-08T10:00:00Z', 'collected_at' => null,
            'lines' => [['description' => 'Replace zip', 'qty' => '1', 'unit' => 'piece',
                         'unit_price_excl_vat' => self::money(1800), 'done' => false]],
            'total_excl_vat' => self::money(1800), 'approvals' => [], 'invoice' => null,
        ];
    }
}
