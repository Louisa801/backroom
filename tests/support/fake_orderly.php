<?php
declare(strict_types=1);

/**
 * Router for `php -S` that plays Orderly Atelier in the tests (never deployed).
 * - A few fixed paths for the HTTP tests of AtelierTransport (slow, redirect, big, ...).
 * - Everything else: FakeOrderly, the contract with state (Playwright, fault tests).
 */
require_once __DIR__ . '/FakeOrderly.php';

$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$send = static function (int $status, array $body, array $headers = []): void {
    http_response_code($status);
    header('Content-Type: ' . ($headers['Content-Type'] ?? 'application/json'));
    unset($headers['Content-Type']);
    foreach ($headers as $name => $value) {
        header("$name: $value");
    }
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
};

switch ($path) {
    case '/fake-ready':                 // for Playwright's start-up check, also while the fake "sleeps"
        $send(200, ['ready' => true]);
        return;
    case '/api/v1/echo':
        $send(200, [
            'method'        => $_SERVER['REQUEST_METHOD'],
            'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
            'content_type'  => $_SERVER['CONTENT_TYPE'] ?? null,
            'body'          => file_get_contents('php://input'),
        ]);
        return;
    case '/api/v1/slow':
        sleep(5);
        $send(200, ['late' => true]);
        return;
    case '/api/v1/redirect':
        $send(302, [], ['Location' => '/api/v1/health']);
        return;
    case '/api/v1/big':
        $send(200, ['data' => str_repeat('x', 300 * 1024)]);
        return;
    case '/api/v1/limited':
        $send(429, ['type' => '/problems/rate-limited'], ['Retry-After' => '20']);
        return;
}

$fake = new FakeOrderly(getenv('FAKE_ORDERLY_STATE') ?: sys_get_temp_dir() . '/backroom-fake-orderly.json');
[$status, $body, $headers] = $fake->handle($_SERVER['REQUEST_METHOD'], $path, $_SERVER['HTTP_AUTHORIZATION'] ?? null,
    (string) file_get_contents('php://input'));
$fake->save();
$send($status, $body, $headers);
