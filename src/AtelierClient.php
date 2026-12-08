<?php
declare(strict_types=1);

/** The atelier can't be reached now (down, asleep, too slow, the breaker is open). Safe to show. */
final class AtelierUnavailableException extends RuntimeException
{
}

/** The atelier answered with a problem (4xx), e.g. approval-already-answered. */
final class AtelierRefusedException extends RuntimeException
{
    public function __construct(public readonly string $type, public readonly int $status)
    {
        parent::__construct("The atelier refused: $type ($status).");
    }
}

/**
 * Assignment 3: Backroom's calls to Orderly Atelier (contract/openapi.json).
 *
 * - Every call: connect at most 2 s, answer at most 3 s; no redirects, no proxy, at most 256 KB
 *   (AtelierTransport).
 * - At most 2 retries, only after a time-out, 503 or 429 (all calls Backroom makes are safe to
 *   repeat: the contract makes POST /repair-orders and the PUTs idempotent).
 * - Breaker: after 3 failed calls in a row no call for 30 s, then one trial call. PHP forgets
 *   everything after a page, so the breaker lives in the table integration_state.
 * - The price list is cached there for 10 minutes.
 * The key comes from ATELIER_KEY and is never logged. "Now" and sleeping are passed in (tests).
 */
final class AtelierClient
{
    private const MAX_RETRIES = 2;
    private const MAX_RETRY_AFTER = 2;               // seconds; a longer Retry-After is not waited for
    private const FAILURES_TO_OPEN = 3;
    private const OPEN_SECONDS = 30;
    private const PRICE_LIST_SECONDS = 600;
    private const MAX_PAGES = 10;                    // 10 x 100 open orders is far more than the shop has
    private const PROBLEM_TYPE = '#^/problems/([a-z-]{1,40})$#';

    private Closure $transport;
    private Closure $now;
    private Closure $sleep;
    private Closure $log;

    public function __construct(
        private PDO $pdo,
        private ?string $baseUrl,
        private ?string $key,
        ?Closure $transport = null,
        ?Closure $now = null,
        ?Closure $sleep = null,
        ?Closure $log = null,
    ) {
        $this->transport = $transport ?? AtelierTransport::curl(...);
        $this->now = $now ?? static fn (): float => microtime(true);
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) ($seconds * 1_000_000));
        };
        $this->log = $log ?? static function (string $line): void {
            error_log($line);
        };
    }

    /** The client with ATELIER_URL and ATELIER_KEY (environment variables only). */
    public static function fromEnv(PDO $pdo): self
    {
        $key = trim((string) getenv('ATELIER_KEY'));
        return new self($pdo, self::baseUrlFromEnv(), preg_match('/^[\x21-\x7E]{1,200}$/', $key) ? $key : null);
    }

    /** ATELIER_URL, e.g. https://orderly-atelier.onrender.com/api/v1: http(s), a host, no user, query or fragment. */
    public static function baseUrlFromEnv(): ?string
    {
        $url = rtrim(trim((string) getenv('ATELIER_URL')), '/');
        $parts = parse_url($url);
        $valid = is_array($parts) && in_array($parts['scheme'] ?? '', ['http', 'https'], true) && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['query']) && !isset($parts['fragment']);
        return $valid ? $url : null;
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl !== null && $this->key !== null;
    }

    // ------------------------------------------------------------------ the calls

    /**
     * Is the atelier awake? One try, no key needed. Not counted by the breaker (a sleeping
     * atelier is expected), but a yes closes it. Used every 5 s while it wakes up.
     */
    public function health(): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }
        try {
            $response = $this->send('GET', '/health', null);
        } catch (AtelierTransportException) {
            return false;
        }
        $awake = $response['status'] === 200 && (json_decode($response['body'], true)['status'] ?? null) === 'ok';
        if ($awake) {
            $this->breakerSucceeded();
        }
        return $awake;
    }

    /** The price list, at most 10 minutes old. @return list<array> see AtelierFormat::task */
    public function tasks(): array
    {
        $cached = $this->state('atelier_price_list');
        if ($cached !== null && ($this->now)() - $cached['fetched_at'] < self::PRICE_LIST_SECONDS) {
            return $cached['tasks'];
        }
        $answer = $this->call('GET', '/tasks');
        $tasks = [];
        foreach (is_array($answer['data'] ?? null) ? $answer['data'] : [] as $task) {
            try {
                $tasks[] = AtelierFormat::task($task);
            } catch (UnexpectedValueException) {
                // A task that does not match the contract is left out, not shown.
            }
        }
        $this->saveState('atelier_price_list', ['fetched_at' => ($this->now)(), 'tasks' => $tasks]);
        return $tasks;
    }

    /** POST /repair-orders. The same item again gives the same open order (contract). */
    public function createRepairOrder(int $itemId, string $title, string $size, array $taskIds, ?string $defectNote): array
    {
        $body = [
            'item_id'     => (string) $itemId,
            'title'       => mb_substr($title, 0, ApiV1::MAX_TITLE),
            'size'        => $size,
            'task_ids'    => array_values(array_map('strval', $taskIds)),
            'defect_note' => $defectNote,
        ];
        return AtelierFormatGuard::order(fn () => $this->call('POST', '/repair-orders', $body));
    }

    public function repairOrder(string $number): array
    {
        return AtelierFormatGuard::order(fn () => $this->call('GET', '/repair-orders/' . self::number($number)));
    }

    /** Every open order of Backroom at the atelier. @return list<array> */
    public function openRepairOrders(): array
    {
        $orders = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $answer = $this->call('GET', "/repair-orders?open=true&page=$page&page_size=100");
            foreach (is_array($answer['data'] ?? null) ? $answer['data'] : [] as $order) {
                $orders[] = AtelierFormatGuard::order(static fn () => $order);
            }
            if ($page * 100 >= (int) ($answer['total'] ?? 0)) {
                break;
            }
        }
        return $orders;
    }

    /** PUT .../approvals/{id}/decision with approved or declined. */
    public function decide(string $number, string $approvalId, string $decision): array
    {
        if (!in_array($decision, ['approved', 'declined'], true) || !preg_match('/^.{1,64}$/u', $approvalId)) {
            throw new InvalidArgumentException('A decision is approved or declined.');
        }
        $path = '/repair-orders/' . self::number($number) . '/approvals/' . rawurlencode($approvalId) . '/decision';
        return AtelierFormatGuard::order(fn () => $this->call('PUT', $path, ['decision' => $decision]));
    }

    /** PUT .../collection: Backroom fetched the item back. */
    public function collect(string $number): array
    {
        return AtelierFormatGuard::order(fn () => $this->call('PUT', '/repair-orders/' . self::number($number) . '/collection'));
    }

    // ------------------------------------------------------------------ one call: breaker, retries, answer

    /** @return array the JSON answer (2xx) */
    private function call(string $method, string $path, ?array $body = null): array
    {
        if (!$this->isConfigured()) {
            throw new AtelierUnavailableException('The connection to the atelier is not set up (ATELIER_URL, ATELIER_KEY).');
        }
        if (!$this->breakerAllows()) {
            throw new AtelierUnavailableException('Atelier unreachable. Backroom tries again in 30 seconds.');
        }
        $json = $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        for ($attempt = 0; ; $attempt++) {
            $wait = null;
            try {
                $response = $this->send($method, $path, $json);
                $status = $response['status'];
                if ($status === 503 || $status === 429) {
                    $wait = $this->retryWait($response, $attempt);
                }
            } catch (AtelierTransportException $e) {
                $response = null;
                $wait = $e->timedOut ? 0.25 * ($attempt + 1) : null;
            }
            if ($wait === null || $attempt >= self::MAX_RETRIES) {
                break;
            }
            ($this->sleep)($wait);
        }
        return $this->answer($response);
    }

    /** Seconds to wait before a retry after 503/429, or null when not worth it. */
    private function retryWait(array $response, int $attempt): ?float
    {
        $after = $response['headers']['retry-after'] ?? null;
        if ($after === null) {
            return 0.25 * ($attempt + 1);
        }
        return ctype_digit($after) && (int) $after <= self::MAX_RETRY_AFTER ? (float) $after : null;
    }

    private function answer(?array $response): array
    {
        $status = $response['status'] ?? 0;
        if ($response === null || $status >= 500 || $status === 429 || ($status >= 300 && $status < 400) || $status < 200) {
            $this->breakerFailed();
            $busy = $status === 429 ? 'The atelier is busy right now. Please try again in a minute.' : null;
            throw new AtelierUnavailableException($busy ?? 'The atelier cannot be reached right now. Nothing was changed.');
        }
        $this->breakerSucceeded();                                 // it answered: the atelier is up
        $json = json_decode($response['body'], true);
        if ($status >= 400) {
            $type = is_string($json['type'] ?? null) && preg_match(self::PROBLEM_TYPE, $json['type'], $m) ? $m[1] : 'unknown';
            throw new AtelierRefusedException($type, $status);
        }
        if (!is_array($json)) {
            throw new AtelierUnavailableException('The atelier sent an answer Backroom does not understand.');
        }
        return $json;
    }

    /** One HTTP exchange, logged without the key. */
    private function send(string $method, string $path, ?string $json): array
    {
        $requestId = ApiV1::requestId(null);
        $headers = ['Authorization' => 'Bearer ' . $this->key, 'Accept' => 'application/json', 'X-Request-ID' => $requestId,
                    'User-Agent' => 'Backroom/1.0'];
        if ($json !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        try {
            $response = ($this->transport)($method, $this->baseUrl . $path, $headers, $json ?? ($method === 'GET' ? null : ''));
            ($this->log)(sprintf('atelier req=%s %s %s %d', $requestId, $method, strtok($path, '?'), $response['status']));
            return $response;
        } catch (AtelierTransportException $e) {
            ($this->log)(sprintf('atelier req=%s %s %s %s', $requestId, $method, strtok($path, '?'), $e->getMessage()));
            throw $e;
        }
    }

    /** @throws InvalidArgumentException when it is not an order number (so it never changes the URL) */
    private static function number(string $number): string
    {
        Repairs::checkOrderNumber($number);
        return $number;
    }

    // ------------------------------------------------------------------ the breaker (integration_state)

    /** Closed, or open for 30 s; after that one page gets the trial call (the others wait again). */
    private function breakerAllows(): bool
    {
        return transaction($this->pdo, function (): bool {
            $breaker = $this->state('atelier_breaker', true) ?? ['failures' => 0, 'open_until' => null];
            if ($breaker['open_until'] === null) {
                return true;
            }
            if (($this->now)() < $breaker['open_until']) {
                return false;
            }
            $breaker['open_until'] = ($this->now)() + self::OPEN_SECONDS;   // the trial: keep the others out
            $this->saveState('atelier_breaker', $breaker);
            return true;
        });
    }

    private function breakerFailed(): void
    {
        transaction($this->pdo, function (): void {
            $breaker = $this->state('atelier_breaker', true) ?? ['failures' => 0, 'open_until' => null];
            $breaker['failures']++;
            if ($breaker['failures'] >= self::FAILURES_TO_OPEN) {
                $breaker['open_until'] = ($this->now)() + self::OPEN_SECONDS;
            }
            $this->saveState('atelier_breaker', $breaker);
        });
    }

    private function breakerSucceeded(): void
    {
        $this->saveState('atelier_breaker', ['failures' => 0, 'open_until' => null]);
    }

    private function state(string $name, bool $lock = false): ?array
    {
        $stmt = $this->pdo->prepare('SELECT value FROM integration_state WHERE name = :name' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute(['name' => $name]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : json_decode($value, true);
    }

    private function saveState(string $name, array $value): void
    {
        $this->pdo->prepare(
            'INSERT INTO integration_state (name, value) VALUES (:name, CAST(:value AS jsonb))
             ON CONFLICT (name) DO UPDATE SET value = EXCLUDED.value, updated_at = now()'
        )->execute(['name' => $name, 'value' => json_encode($value, JSON_THROW_ON_ERROR)]);
    }
}

/** Turns an answer that does not match the contract into a message that can be shown. */
final class AtelierFormatGuard
{
    public static function order(Closure $answer): array
    {
        $json = $answer();
        try {
            return AtelierFormat::order($json);
        } catch (UnexpectedValueException) {
            throw new AtelierUnavailableException('The atelier sent an answer Backroom does not understand.');
        }
    }
}
