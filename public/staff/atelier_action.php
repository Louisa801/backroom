<?php
declare(strict_types=1);

// A3 R5/R6: every button on the Atelier tab posts here: the atelier first, then Backroom.

require_once __DIR__ . '/../../src/bootstrap.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /staff/atelier.php', true, 303);
    exit;
}

if (!csrf_verify($_POST['csrf_token'] ?? null)) {
    $_SESSION['atelier_flash'] = ['type' => 'info', 'text' => 'This page had expired, so nothing changed. Please press the button again.'];
    header('Location: /staff/atelier.php', true, 303);
    exit;
}

$orderId = is_string($_POST['order_id'] ?? null) && ctype_digit($_POST['order_id']) && strlen($_POST['order_id']) <= 9
    ? (int) $_POST['order_id'] : 0;
$pdo = db();
$desk = new RepairDesk($pdo, AtelierClient::fromEnv($pdo));
$shelf = null;

try {
    switch ($_POST['action'] ?? '') {
        case 'decide':
            $result = $desk->decide($orderId, $_POST['approval_id'] ?? null, $_POST['decision'] ?? null);
            $text = ($result['decision'] === 'approved' ? 'Approved' : 'Declined') . " the extra work on {$result['title']}. The atelier knows.";
            break;
        case 'take_back':
            $result = $desk->takeBack($orderId);
            $shelf = $result['shelf_code'];
            $text = "{$result['title']} is back in the archive. Put it on shelf {$result['shelf_code']}."
                . ($result['cancelled'] ? '' : ' Repair cost ' . format_price($result['repair_cost']) . ' excl. VAT.');
            break;
        default:
            throw new TransitionRefusedException('Nothing changed: unknown button.');
    }
    $_SESSION['atelier_flash'] = ['type' => 'success', 'text' => $text, 'shelf' => $shelf];
} catch (InvalidArgumentException|TransitionRefusedException|AtelierUnavailableException $e) {
    $_SESSION['atelier_flash'] = ['type' => 'info', 'text' => $e->getMessage()];
}

header('Location: /staff/atelier.php', true, 303);
