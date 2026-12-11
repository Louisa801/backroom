<?php
declare(strict_types=1);

/**
 * The API for Orderly Atelier: /api/v1/... (Assignment 3, R1; contract/openapi.json).
 *
 * public/api/v1/index.php (the front controller) calls handle() for every request under
 * /api/v1/ and sends what it returns. handle() itself never prints anything, so the tests
 * call it directly. Errors are Problem Details (RFC 9457): never a stack trace or SQL.
 */
final class ApiV1
{
    public const PREFIX = '/api/v1';

    /** The error types Backroom uses, from the contract: type => [status, title]. */
    private const PROBLEMS = [
        'unauthorized'       => [401, 'Unauthorized'],
        'not-found'          => [404, 'Not found'],
        'method-not-allowed' => [405, 'Method not allowed'],
        'internal-error'     => [500, 'Internal error'],
    ];

    /** Path pattern => [allowed method, handler]. */
    private const ROUTES = [
        '#^/api/v1/health$#'                 => ['GET', 'health'],
        '#^/api/v1/items/(?<id>[^/]*)$#'     => ['GET', 'item'],
    ];

    /** The contract's maximum lengths for an item. */
    public const MAX_TITLE = 200;
    public const MAX_CATEGORY = 60;

    /**
     * @param Closure(): PDO $connect the database connection, made only when a route needs it
     * @param array{key_hashes: list<string>, public_base_url: ?string} $config see configFromEnv()
     * @param ?Closure(string): void $log where log lines go (default: PHP's error log)
     */
    public function __construct(private Closure $connect, private array $config, private ?Closure $log = null)
    {
        $this->log ??= static function (string $line): void {
            error_log($line);
        };
    }

    /**
     * One request.
     *
     * @param array<string, string> $headers request headers, names in lower case
     * @return array{status: int, headers: array<string, string>, body: array}
     */
    public function handle(string $method, string $uri, array $headers): array
    {
        $requestId = self::requestId($headers['x-request-id'] ?? null);
        $path = (string) parse_url($uri, PHP_URL_PATH);

        try {
            $response = $this->route(strtoupper($method), $path, $headers);
        } catch (Throwable $e) {
            // The details go to the server's log, never to the caller.
            ($this->log)("api req=$requestId internal error: " . $e::class . ': ' . $e->getMessage());
            $response = self::problem('internal-error', 'Something went wrong on our side. Please try again in a moment.', $path);
        }

        $response['headers'] += [
            'Content-Type'           => $response['status'] >= 400 ? 'application/problem+json' : 'application/json',
            'Cache-Control'          => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Request-ID'           => $requestId,
        ];
        ($this->log)(sprintf('api req=%s %s %s %d', $requestId, preg_replace('/[^A-Z]/', '', strtoupper($method)),
            self::safeForLog($path), $response['status']));
        return $response;
    }

    private function route(string $method, string $path, array $headers): array
    {
        foreach (self::ROUTES as $pattern => [$allowed, $handler]) {
            if (!preg_match($pattern, $path, $match)) {
                continue;
            }
            if ($method !== $allowed && !($method === 'HEAD' && $allowed === 'GET')) {
                $response = self::problem('method-not-allowed', "$method is not allowed on $path.", $path);
                $response['headers']['Allow'] = $allowed;
                return $response;
            }
            return $this->$handler($match, $headers, $path);
        }
        return self::problem('not-found', "There is no $path in this API.", $path);
    }

    /** GET /health: is Backroom awake? No key; SELECT 1 also wakes the database. */
    private function health(): array
    {
        ($this->connect)()->query('SELECT 1');
        return ['status' => 200, 'headers' => [], 'body' => ['status' => 'ok']];
    }

    /**
     * GET /items/{id}: the details the tailor needs, for any status. Never a price or a shelf
     * code (data minimisation). The key is checked first, so without it nobody learns whether
     * an item exists.
     */
    private function item(array $match, array $headers, string $path): array
    {
        if (!$this->hasValidKey($headers['authorization'] ?? null)) {
            return self::problem('unauthorized', 'A valid API key is required (Authorization: Bearer <key>).', $path);
        }
        $id = $match['id'];
        $item = preg_match('/^[1-9][0-9]{0,8}$/', $id) ? (new Items(($this->connect)()))->forAtelier((int) $id) : null;
        if ($item === null) {
            return self::problem('not-found', "There is no item $id.", $path);
        }
        $base = $this->config['public_base_url'];
        return ['status' => 200, 'headers' => [], 'body' => [
            'item_id'   => (string) $item['id'],
            'title'     => mb_substr($item['title'], 0, self::MAX_TITLE),
            'category'  => mb_substr($item['category'], 0, self::MAX_CATEGORY),
            'size'      => $item['size'],
            'colour'    => $item['colour'],
            'condition' => $item['condition'],
            'status'    => $item['status'],
            'photo_url' => $base === null ? null : $base . Items::photoUrl($item['photo_id'], $item['photo_path']),
        ]];
    }

    /**
     * The atelier's key: "Bearer <key>", whose SHA-256 is one of the configured hashes.
     * Only hashes are stored; hash_equals compares in constant time.
     */
    private function hasValidKey(?string $authorization): bool
    {
        if ($authorization === null || !preg_match('/^Bearer ([\x21-\x7E]{1,200})$/i', trim($authorization), $m)) {
            return false;
        }
        $given = hash('sha256', $m[1]);
        $valid = false;
        foreach ($this->config['key_hashes'] as $hash) {
            $valid = hash_equals($hash, $given) || $valid;      // no early exit: same time for every hash
        }
        return $valid;
    }

    /** @return array{status: int, headers: array<string, string>, body: array} */
    private static function problem(string $type, string $detail, string $path): array
    {
        [$status, $title] = self::PROBLEMS[$type];
        return ['status' => $status, 'headers' => [], 'body' => [
            'type' => "/problems/$type", 'title' => $title, 'status' => $status,
            'detail' => $detail, 'instance' => self::safeForLog($path),
        ]];
    }

    /** The caller's X-Request-ID when it is safe ([A-Za-z0-9-], at most 64), else a new UUID v4. */
    public static function requestId(mixed $given): string
    {
        if (is_string($given) && preg_match('/^[A-Za-z0-9-]{1,64}$/', $given)) {
            return $given;
        }
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** A path for a log line or a problem: no control characters, at most 200 characters. */
    private static function safeForLog(string $text): string
    {
        return mb_substr((string) preg_replace('/[\x00-\x1F\x7F]/u', '?', $text), 0, 200);
    }

    /**
     * The settings, from environment variables (never from code):
     * ORDERLY_API_KEY_HASH  SHA-256 (hex) of the atelier's key; two, separated by a comma, while a key is replaced
     * PUBLIC_BASE_URL       e.g. https://backroom-ol3u.onrender.com, for absolute photo URLs
     *
     * @return array{key_hashes: list<string>, public_base_url: ?string}
     */
    public static function configFromEnv(): array
    {
        $hashes = [];
        foreach (explode(',', (string) getenv('ORDERLY_API_KEY_HASH')) as $hash) {
            $hash = strtolower(trim($hash));
            if (preg_match('/^[0-9a-f]{64}$/', $hash)) {
                $hashes[] = $hash;
            }
        }
        return ['key_hashes' => $hashes, 'public_base_url' => self::baseUrl((string) getenv('PUBLIC_BASE_URL'))];
    }

    /**
     * A base URL from a setting, or null: https with a host and no user, query or fragment;
     * plain http only for this computer (localhost, 127.0.0.1), so a key never travels unencrypted.
     * Also used for ATELIER_URL (AtelierClient).
     */
    public static function baseUrl(string $url): ?string
    {
        $url = rtrim(trim($url), '/');
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        $scheme = $parts['scheme'] ?? '';
        $local = in_array(strtolower($parts['host']), ['localhost', '127.0.0.1'], true);
        return $scheme === 'https' || ($scheme === 'http' && $local) ? $url : null;
    }

    /** The request headers, names in lower case. */
    public static function requestHeaders(): array
    {
        $headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower((string) $name)] = (string) $value;
        }
        if (!isset($lower['authorization']) && isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $lower['authorization'] = (string) $_SERVER['HTTP_AUTHORIZATION'];
        }
        return $lower;
    }

    /** Send what handle() returned. */
    public static function send(array $response, string $method): void
    {
        http_response_code($response['status']);
        foreach ($response['headers'] as $name => $value) {
            header("$name: $value");
        }
        if (strtoupper($method) !== 'HEAD') {
            echo json_encode($response['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
    }
}
