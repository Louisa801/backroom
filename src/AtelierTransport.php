<?php
declare(strict_types=1);

/** What the transport throws: no answer at all. $timedOut: a time-out (may be retried). */
final class AtelierTransportException extends RuntimeException
{
    public function __construct(string $reason, public readonly bool $timedOut = false)
    {
        parent::__construct($reason);
    }
}

/**
 * Assignment 3: one HTTP exchange with the atelier, with curl. Connect at most 2 s, the whole
 * answer at most 3 s; no redirects (a 3xx comes back as it is), no proxy from the environment,
 * only http and https, at most 256 KB (then the transfer stops).
 */
final class AtelierTransport
{
    public const CONNECT_TIMEOUT_MS = 2000;
    public const TIMEOUT_MS = 3000;
    public const MAX_BODY = 256 * 1024;

    /** @return array{status: int, headers: array<string, string>, body: string} */
    public static function curl(string $method, string $url, array $headers, ?string $body): array
    {
        $received = '';
        $tooBig = false;
        $responseHeaders = [];
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "$name: $value";
        }
        $handle = curl_init($url);
        $options = [
            CURLOPT_CUSTOMREQUEST     => $method,
            CURLOPT_HTTPHEADER        => $lines,
            CURLOPT_CONNECTTIMEOUT_MS => self::CONNECT_TIMEOUT_MS,
            CURLOPT_TIMEOUT_MS        => self::TIMEOUT_MS,
            CURLOPT_FOLLOWLOCATION    => false,
            CURLOPT_PROXY             => '',
            CURLOPT_NOPROXY           => '*',
            CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION     => static function ($handle, string $chunk) use (&$received, &$tooBig): int {
                if (strlen($received) + strlen($chunk) > self::MAX_BODY) {
                    $tooBig = true;
                    return 0;                                  // stops the transfer
                }
                $received .= $chunk;
                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION    => static function ($handle, string $line) use (&$responseHeaders): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }
                return strlen($line);
            },
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($handle, $options);
        curl_exec($handle);
        $error = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        if ($tooBig) {
            throw new AtelierTransportException('too_big');
        }
        if ($error === CURLE_OPERATION_TIMEDOUT) {
            throw new AtelierTransportException('timeout', true);
        }
        if ($error !== 0 || $status === 0) {
            throw new AtelierTransportException('connection');
        }
        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $received];
    }
}
