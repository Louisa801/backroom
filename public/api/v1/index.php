<?php
declare(strict_types=1);

// Front controller of the API for Orderly Atelier: every /api/v1/... request comes here
// (Apache: RewriteRule in docker/apache.conf; php -S: public/router.php). See src/ApiV1.php.

require_once __DIR__ . '/../../../src/bootstrap.php';

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$api = new ApiV1(static fn (): PDO => db(), ApiV1::configFromEnv());
ApiV1::send($api->handle($method, (string) ($_SERVER['REQUEST_URI'] ?? '/'), ApiV1::requestHeaders()), $method);
