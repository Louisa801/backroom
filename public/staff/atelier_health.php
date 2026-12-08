<?php
declare(strict_types=1);

// A3 R3: is the atelier awake? Fetched every 5 s by atelier-send.js while it wakes up.

require_once __DIR__ . '/../../src/bootstrap.php';
require_login_api();

json_response(['awake' => AtelierClient::fromEnv(db())->health()]);
