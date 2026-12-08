<?php
declare(strict_types=1);

/**
 * A fake of Orderly Atelier's API (contract/openapi.json), for the end-to-end and fault tests.
 * Runs under `php -S` (tests/support/fake_orderly.php). It remembers its orders in a JSON file
 * (FAKE_ORDERLY_STATE), because PHP forgets everything after each request.
 *
 * Besides the contract it has /__control/... for the tests: reset, let an order move on
 * (status, an approval, an invoice) and make the atelier "sleep". Never deployed: public/ is
 * the web root and this file is under tests/.
 */
final class FakeOrderly
{
    public const KEY = 'e2e-fake-atelier-key';
    private const TASKS = [
        ['id' => '12', 'category' => 'zips', 'name' => 'Replace zip', 'unit' => 'piece', 'default_qty' => '1', 'cents' => 1800],
        ['id' => '13', 'category' => 'hems', 'name' => 'Shorten hem', 'unit' => 'piece', 'default_qty' => '1', 'cents' => 1200],
        ['id' => '14', 'category' => 'patches', 'name' => 'Patch elbow', 'unit' => 'piece', 'default_qty' => '2', 'cents' => 450],
        ['id' => '15', 'category' => 'buttons', 'name' => 'New buttons', 'unit' => 'set', 'default_qty' => '1', 'cents' => 500],
    ];

    private array $state;

    public function __construct(private string $file)
    {
        $this->state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $this->state += ['orders' => [], 'next' => 2001, 'asleep_until' => 0, 'delay' => 0];
    }

    /** @return array{0: int, 1: array, 2: array<string, string>} status, body, headers */
    public function handle(string $method, string $path, ?string $authorization, string $body): array
    {
        if (str_starts_with($path, '/__control/')) {
            return $this->control($method, substr($path, 11), json_decode($body, true) ?: []);
        }
        if ($this->state['delay'] > 0) {
            sleep($this->state['delay']);               // a slow atelier
        }
        if (time() < $this->state['asleep_until']) {
            return self::problem(503, 'internal-error');
        }
        if ($method === 'GET' && $path === '/api/v1/health') {
            return [200, ['status' => 'ok'], []];
        }
        if ($authorization !== 'Bearer ' . self::KEY) {
            return self::problem(401, 'unauthorized');
        }
        $json = json_decode($body, true);
        return match (true) {
            $method === 'GET' && $path === '/api/v1/tasks'          => [200, ['data' => array_map(self::task(...), self::TASKS)], []],
            $method === 'POST' && $path === '/api/v1/repair-orders' => $this->create(is_array($json) ? $json : []),
            $method === 'GET' && $path === '/api/v1/repair-orders'  => $this->list(),
            (bool) preg_match('#^/api/v1/repair-orders/(WO-\d+)$#', $path, $m) && $method === 'GET'
                => isset($this->state['orders'][$m[1]]) ? [200, $this->order($m[1]), []] : self::problem(404, 'not-found'),
            (bool) preg_match('#^/api/v1/repair-orders/(WO-\d+)/approvals/([^/]+)/decision$#', $path, $m) && $method === 'PUT'
                => $this->decide($m[1], rawurldecode($m[2]), (string) ($json['decision'] ?? '')),
            (bool) preg_match('#^/api/v1/repair-orders/(WO-\d+)/collection$#', $path, $m) && $method === 'PUT'
                => $this->collect($m[1]),
            default => self::problem(404, 'not-found'),
        };
    }

    public function save(): void
    {
        file_put_contents($this->file, json_encode($this->state), LOCK_EX);
    }

    // ------------------------------------------------------------------ the contract

    private function create(array $body): array
    {
        $itemId = (string) ($body['item_id'] ?? '');
        foreach ($this->state['orders'] as $number => $order) {
            if ($order['item_id'] === $itemId && $order['collected_at'] === null && $order['status'] !== 'cancelled') {
                return [200, $this->order($number), []];
            }
        }
        $taskIds = is_array($body['task_ids'] ?? null) ? $body['task_ids'] : [];
        $note = $body['defect_note'] ?? null;
        if ($taskIds === [] && ($note === null || $note === '')) {
            return self::problem(422, 'nothing-to-repair');
        }
        $lines = [];
        foreach ($taskIds as $id) {
            $task = array_values(array_filter(self::TASKS, static fn ($t) => $t['id'] === $id))[0] ?? null;
            if ($task === null) {
                return self::problem(422, 'unknown-task');
            }
            $lines[] = ['description' => $task['name'], 'qty' => $task['default_qty'], 'unit' => $task['unit'], 'cents' => $task['cents']];
        }
        if ($lines === []) {
            $lines[] = ['description' => 'Assessment', 'qty' => '1', 'unit' => 'piece', 'cents' => 0];
        }
        $number = 'WO-' . $this->state['next']++;
        $this->state['orders'][$number] = [
            'item_id' => $itemId, 'title' => (string) ($body['title'] ?? ''), 'size' => (string) ($body['size'] ?? 'M'),
            'status' => 'new', 'defect_note' => $note, 'cancel_reason' => null, 'collected_at' => null,
            'lines' => $lines, 'approvals' => [], 'invoice_cents' => null,
        ];
        return [201, $this->order($number), []];
    }

    private function list(): array
    {
        $open = array_keys(array_filter($this->state['orders'],
            static fn ($o) => $o['collected_at'] === null && $o['status'] !== 'cancelled'));
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $size = min(100, max(1, (int) ($_GET['page_size'] ?? 20)));
        $data = array_map($this->order(...), array_slice(array_reverse($open), ($page - 1) * $size, $size));
        return [200, ['data' => $data, 'page' => $page, 'page_size' => $size, 'total' => count($open)], []];
    }

    private function decide(string $number, string $approvalId, string $decision): array
    {
        if (!isset($this->state['orders'][$number]['approvals'][$approvalId])) {
            return self::problem(404, 'not-found');
        }
        $approval = &$this->state['orders'][$number]['approvals'][$approvalId];
        if (!in_array($decision, ['approved', 'declined'], true)) {
            return self::problem(422, 'invalid-field');
        }
        if ($approval['status'] === 'withdrawn') {
            return self::problem(409, 'approval-withdrawn');
        }
        if ($approval['status'] !== 'open' && $approval['status'] !== $decision) {
            return self::problem(409, 'approval-already-answered');
        }
        if ($approval['status'] === 'open') {
            $approval['status'] = $decision;
            $approval['answered_at'] = gmdate('Y-m-d\TH:i:s\Z');
            if ($decision === 'approved') {
                $this->state['orders'][$number]['lines'][] = ['description' => $approval['description'], 'qty' => $approval['qty'],
                                                             'unit' => $approval['unit'], 'cents' => $approval['cents']];
            }
        }
        return [200, $this->order($number), []];
    }

    private function collect(string $number): array
    {
        if (!isset($this->state['orders'][$number])) {
            return self::problem(404, 'not-found');
        }
        $order = &$this->state['orders'][$number];
        if ($order['status'] === 'cancelled') {
            return self::problem(409, 'order-cancelled');
        }
        if ($order['status'] !== 'invoiced') {
            return self::problem(409, 'not-invoiced');
        }
        $order['collected_at'] ??= gmdate('Y-m-d\TH:i:s\Z');
        return [200, $this->order($number), []];
    }

    // ------------------------------------------------------------------ for the tests

    private function control(string $method, string $what, array $body): array
    {
        if ($method !== 'POST') {
            return self::problem(405, 'method-not-allowed');
        }
        if ($what === 'reset') {
            $this->state = ['orders' => [], 'next' => 2001, 'asleep_until' => 0, 'delay' => 0];
        } elseif ($what === 'sleep') {
            $this->state['asleep_until'] = time() + (int) ($body['seconds'] ?? 0);
        } elseif ($what === 'slow') {
            $this->state['delay'] = max(0, min(10, (int) ($body['seconds'] ?? 0)));
        } elseif (preg_match('#^orders/(WO-\d+)$#', $what, $m) && isset($this->state['orders'][$m[1]])) {
            $order = &$this->state['orders'][$m[1]];
            foreach (['status', 'cancel_reason'] as $field) {
                if (array_key_exists($field, $body)) {
                    $order[$field] = $body[$field];
                }
            }
            if (isset($body['approval'])) {                  // a new question: {id, description, qty, unit, cents, note}
                $order['approvals'][(string) $body['approval']['id']] = $body['approval'] + ['status' => 'open', 'answered_at' => null];
            }
            if (isset($body['withdraw'])) {
                $order['approvals'][(string) $body['withdraw']]['status'] = 'withdrawn';
            }
            if (array_key_exists('invoice_cents', $body)) {
                $order['invoice_cents'] = $body['invoice_cents'];
            }
        } else {
            return self::problem(404, 'not-found');
        }
        return [200, ['ok' => true], []];
    }

    /** An order as the contract shows it. */
    private function order(string $number): array
    {
        $o = $this->state['orders'][$number];
        $total = array_sum(array_column($o['lines'], 'cents'));
        $money = static fn (int $cents): array => ['amount' => $cents, 'currency' => 'EUR'];
        return [
            'number' => $number, 'item_id' => $o['item_id'], 'item_code' => 'BR-' . $o['item_id'], 'title' => $o['title'],
            'size' => $o['size'], 'status' => $o['status'], 'defect_note' => $o['defect_note'], 'cancel_reason' => $o['cancel_reason'],
            'created_at' => '2026-12-08T10:00:00Z', 'collected_at' => $o['collected_at'],
            'lines' => array_map(static fn ($l) => ['description' => $l['description'], 'qty' => $l['qty'], 'unit' => $l['unit'],
                                                    'unit_price_excl_vat' => $money($l['cents']), 'done' => false], $o['lines']),
            'total_excl_vat' => $money($total),
            'approvals' => array_values(array_map(static fn ($a, $id) => [
                'id' => (string) $id, 'description' => $a['description'], 'qty' => $a['qty'], 'unit' => $a['unit'],
                'unit_price_excl_vat' => $money($a['cents']), 'note' => $a['note'] ?? null, 'status' => $a['status'],
                'requested_at' => '2026-12-08T11:00:00Z', 'answered_at' => $a['answered_at'],
            ], $o['approvals'], array_keys($o['approvals']))),
            'invoice' => $o['invoice_cents'] === null ? null : [
                'number' => 'INV-' . substr($number, 3), 'issued_at' => '2026-12-08T12:00:00Z', 'vat_rate' => '0.23',
                'total_excl_vat' => $money($o['invoice_cents']), 'vat_amount' => $money(intdiv($o['invoice_cents'] * 23 + 50, 100)),
                'total_incl_vat' => $money($o['invoice_cents'] + intdiv($o['invoice_cents'] * 23 + 50, 100)),
            ],
        ];
    }

    private static function task(array $t): array
    {
        return ['id' => $t['id'], 'category' => $t['category'], 'name' => $t['name'], 'unit' => $t['unit'],
                'default_qty' => $t['default_qty'], 'unit_price_excl_vat' => ['amount' => $t['cents'], 'currency' => 'EUR']];
    }

    private static function problem(int $status, string $type): array
    {
        return [$status, ['type' => "/problems/$type", 'title' => ucfirst(str_replace('-', ' ', $type)), 'status' => $status,
                          'detail' => 'Fake Orderly: ' . $type, 'instance' => '/api/v1'], ['Content-Type' => 'application/problem+json']];
    }
}
