<?php
declare(strict_types=1);

// A3 R4: the Atelier tab's list without the page around it, for the 15-second refresh (atelier.js).

require_once __DIR__ . '/../../src/bootstrap.php';
require_login_api();

$pdo = db();
$overview = (new AtelierOverview($pdo, AtelierClient::fromEnv($pdo)))->orders();
$updated = (new DateTimeImmutable('now', new DateTimeZone('Europe/Lisbon')))->format('H:i:s');
$csrf = csrf_token();

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
require __DIR__ . '/../../templates/atelier_board.php';
