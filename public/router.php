<?php
declare(strict_types=1);

// Router for PHP's built-in server (locally and in the tests):
//   php -S localhost:8000 -t public public/router.php
// /api/v1/... goes to the API's front controller; everything else is served as before
// (return false = "serve the file as usual"). On Render, Apache does the same (docker/apache.conf).

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if ($path === '/api/v1' || str_starts_with($path, '/api/v1/')) {
    require __DIR__ . '/api/v1/index.php';
    return true;
}
return false;
