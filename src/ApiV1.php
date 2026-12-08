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
        '#^/api/v1/health$#' => ['GET', 'health'],
    ];

    /**
     * @param Closure(): PDO $connect the database connection, made only when a route needs it
     * @param array{key_hashes: list<string>, public_base_url: ?string} $config see configFromEnv()
     */
    public function __construct(private Closure $connect, private array $config)
    {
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
            error_log("api req=$requestId internal error: " . $e::class . ': ' . $e->getMessage());
            $response = self::problem('internal-error', 'Something went wrong on our side. Please try again in a moment.', $path);
        }

        $response['headers'] += [
            'Content-Type'           => $response['status'] >= 400 ? 'application/problem+json' : 'application/json',
            'Cache-Control'          => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Request-ID'           => $requestId,
        ];
        error_log(sprintf('api req=%s %s %s %d', $requestId, preg_replace('/[^A-Z]/', '', strtoupper($method)),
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

    /** The settings, from environment variables (never from code). */
    public static function configFromEnv(): array
    {
        return ['key_hashes' => [], 'public_base_url' => null];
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
