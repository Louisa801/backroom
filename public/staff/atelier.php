<?php
declare(strict_types=1);

// A3 R4-R7: the Atelier tab. Staff only. Every open repair order with the atelier's status;
// "Check with atelier" (?check=1) lists every difference.

require_once __DIR__ . '/../../src/bootstrap.php';
require_login();

$pdo = db();
$atelier = AtelierClient::fromEnv($pdo);
$overview = (new AtelierOverview($pdo, $atelier))->orders();
$updated = (new DateTimeImmutable('now', new DateTimeZone('Europe/Lisbon')))->format('H:i:s');
$csrf = csrf_token();

$differences = null;
$checkError = null;
if (($_GET['check'] ?? '') === '1') {
    try {
        $differences = (new AtelierOverview($pdo, $atelier))->check();
    } catch (AtelierUnavailableException $e) {
        $checkError = $e->getMessage();
    }
}

$flash = $_SESSION['atelier_flash'] ?? null;
unset($_SESSION['atelier_flash']);

$pageTitle = 'Atelier';
$staffNav = 'atelier';
$scripts = ['staff.js', 'atelier.js'];
require __DIR__ . '/../../templates/header.php';
?>
<div class="atelier-head">
    <h1 class="page__title">At the atelier</h1>
    <form method="get" action="/staff/atelier.php">
        <input type="hidden" name="check" value="1">
        <button type="submit" class="button button--secondary">Check with atelier</button>
    </form>
</div>

<?php if ($checkError !== null): ?>
    <p class="notice notice--error" role="alert">The check could not be done: <?= e($checkError) ?></p>
<?php elseif ($differences !== null): ?>
    <section class="notice <?= $differences === [] ? 'notice--success' : 'notice--info' ?>" aria-labelledby="check-title">
        <h2 class="panel__title" id="check-title">Check with atelier</h2>
        <?php if ($differences === []): ?>
            <p>Everything matches: every item in repair has an open order at the atelier.</p>
        <?php else: ?>
            <ul>
                <?php foreach ($differences as $difference): ?>
                    <li><?= e($difference) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php require __DIR__ . '/../../templates/atelier_board.php'; ?>

<?php if (is_array($flash)): ?>
    <?php
    $flashHtml = e($flash['text']);
    if (!empty($flash['shelf'])) {
        $flashHtml = str_replace('shelf ' . e($flash['shelf']), 'shelf <strong>' . e($flash['shelf']) . '</strong>', $flashHtml);
    }
    $isInfo = $flash['type'] === 'info';
    ?>
    <div class="toast toast--<?= $isInfo ? 'info' : 'success' ?>" data-toast>
        <span class="toast__icon" aria-hidden="true"><?= $isInfo ? 'i' : '✓' ?></span>
        <p class="toast__text" id="staff-flash" role="status" aria-live="polite"><?= $flashHtml ?></p>
        <button type="button" class="toast__close" aria-label="Close message" data-toast-close>✕</button>
    </div>
<?php endif; ?>
<?php require __DIR__ . '/../../templates/footer.php'; ?>
