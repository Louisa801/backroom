<?php
declare(strict_types=1);

/**
 * A tiny fake of Orderly Atelier for the HTTP tests of AtelierClient::curlTransport
 * (run by `php -S` through ApiServer). Each path is one behaviour.
 */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$json = static function (int $status, array $body, array $headers = []): void {
    http_response_code($status);
    header('Content-Type: application/json');
    foreach ($headers as $name => $value) {
        header("$name: $value");
    }
    echo json_encode($body);
};

match ($path) {
    '/api/v1/health'   => $json(200, ['status' => 'ok']),
    '/api/v1/echo'     => $json(200, [
        'method'        => $_SERVER['REQUEST_METHOD'],
        'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
        'content_type'  => $_SERVER['CONTENT_TYPE'] ?? null,
        'body'          => file_get_contents('php://input'),
    ]),
    '/api/v1/slow'     => (static function () use ($json): void { sleep(5); $json(200, ['late' => true]); })(),
    '/api/v1/redirect' => $json(302, [], ['Location' => '/api/v1/health']),
    '/api/v1/big'      => $json(200, ['data' => str_repeat('x', 300 * 1024)]),
    '/api/v1/limited'  => $json(429, ['type' => '/problems/rate-limited'], ['Retry-After' => '20']),
    default            => $json(404, ['type' => '/problems/not-found']),
};
