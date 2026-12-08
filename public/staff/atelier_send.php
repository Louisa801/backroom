<?php
declare(strict_types=1);

// A3 R3: send an item to Orderly Atelier. Staff only. The atelier is asked first; only when it
// said yes does the item become in_repair (src/RepairDesk.php).

require_once __DIR__ . '/../../src/bootstrap.php';
require_login();

$pdo = db();
$repairs = new Repairs($pdo);
$atelier = AtelierClient::fromEnv($pdo);
$rawId = $_GET['item'] ?? '';
$item = is_string($rawId) && ctype_digit($rawId) && strlen($rawId) <= 9 ? $repairs->itemForSending((int) $rawId) : null;

$pageTitle = 'Send to atelier';
$headerNote = null;
$staffNav = 'atelier';

if ($item === null) {
    http_response_code(404);
    require __DIR__ . '/../../templates/header.php';
    echo '<h1 class="page__title">Item not found</h1><p class="page__intro">There is no such item.</p>'
        . '<a class="button" href="/staff/atelier.php">To the Atelier tab</a>';
    require __DIR__ . '/../../templates/footer.php';
    exit;
}

$chosen = [];
$note = '';
$formError = null;      // the form is wrong: shown above the form
$notice = null;         // not possible / atelier unreachable: shown above the form, nothing changed

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $chosen = is_array($_POST['task_ids'] ?? null) ? array_values(array_filter($_POST['task_ids'], 'is_string')) : [];
    $note = is_string($_POST['defect_note'] ?? null) ? $_POST['defect_note'] : '';
    if (!csrf_verify($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $notice = 'This page had expired, so nothing was sent. Please check the form and send it again.';
    } else {
        try {
            $result = (new RepairDesk($pdo, $atelier))->send($item['id'], current_staff_id(), $_POST['task_ids'] ?? [], $note);
            $_SESSION['atelier_flash'] = ['type' => 'success', 'shelf' => $result['created'] ? $result['shelf_code'] : null, 'text' => $result['created']
                ? "{$result['title']} is on its way to the atelier ({$result['orderly_number']}). Take it from shelf {$result['shelf_code']}."
                : "{$result['title']} was already sent ({$result['orderly_number']}). Nothing new was made."];
            header('Location: /staff/atelier.php', true, 303);
            exit;
        } catch (InvalidArgumentException $e) {
            $formError = $e->getMessage();
        } catch (TransitionRefusedException|AtelierUnavailableException $e) {
            $notice = $e->getMessage();
        }
        $item = $repairs->itemForSending($item['id']) ?? $item;
    }
}

// Is the atelier awake? (A sleeping atelier on Render's free plan wakes up from this call.)
$configured = $atelier->isConfigured();
$awake = $configured && $item['can_send'] && $item['open_order'] === null && $atelier->health();
$tasks = null;
if ($awake) {
    try {
        $tasks = $atelier->tasks();
    } catch (AtelierUnavailableException $e) {
        $notice ??= $e->getMessage();
    } catch (AtelierRefusedException $e) {
        $notice ??= RepairDesk::refusal($e)->getMessage();
    }
}

$estimate = $tasks === null ? '0.00' : RepairDesk::estimate($tasks, $chosen);
$marginNow = Repairs::margin($item['sale_price'], $item['purchase_price'], $item['repair_costs']);
$marginAfter = RepairDesk::marginAfter($item, $estimate);
$csrf = csrf_token();
$scripts = ['atelier-send.js'];
require __DIR__ . '/../../templates/header.php';
require __DIR__ . '/../../templates/atelier_send.php';
require __DIR__ . '/../../templates/footer.php';
