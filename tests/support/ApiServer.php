<?php
declare(strict_types=1);

/**
 * A real `php -S` with public/router.php on a free port, for tests that need HTTP
 * (the router, headers, no redirects). Uses the same DATABASE_URL as the other tests.
 */
final class ApiServer
{
    /** @var resource|null */
    private $process = null;
    public readonly int $port;

    /**
     * @param array<string, string> $env extra environment variables, e.g. ORDERLY_API_KEY_HASH
     * @param ?string $router another router script (e.g. the fake Orderly), relative to the repo
     */
    public function __construct(array $env = [], ?string $router = null)
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $root = dirname(__DIR__, 2);
        $command = [PHP_BINARY, '-S', "127.0.0.1:{$this->port}", '-t', "$root/public", $root . '/' . ($router ?? 'public/router.php')];
        $this->process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes,
            $root, $env + getenv());

        for ($i = 0; $i < 100; $i++) {                 // wait up to 5 s until it listens
            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            usleep(50_000);
        }
        $this->stop();
        throw new RuntimeException('php -S did not start.');
    }

    /**
     * One request; redirects are NOT followed (the atelier's client does not follow them either).
     *
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function request(string $method, string $path, array $headers = [], string $body = ''): array
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "$name: $value";
        }
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body,
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5,
        ]]);
        $http_response_header = [];               // filled by file_get_contents (PHP 8.3)
        $raw = file_get_contents("http://127.0.0.1:{$this->port}$path", false, $context);
        $responseHeaders = $http_response_header;
        preg_match('{HTTP/\S+ (\d{3})}', $responseHeaders[0] ?? '', $match);
        $parsed = [];
        foreach (array_slice($responseHeaders, 1) as $line) {
            [$name, $value] = array_map('trim', explode(':', $line, 2)) + [1 => ''];
            $parsed[strtolower($name)] = $value;
        }
        return ['status' => (int) ($match[1] ?? 0), 'headers' => $parsed, 'body' => (string) $raw];
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
    }

    public function __destruct()
    {
        $this->stop();
    }
}
