<?php
/**
 * A3 R4-R6: the open repair orders on the Atelier tab. Rendered by public/staff/atelier.php
 * and, for the 15-second refresh, by public/staff/atelier_board.php.
 *
 * @var array{orders: list<array>, message: ?string} $overview  AtelierOverview::orders()
 * @var string $updated  "14:05" (Porto time)
 * @var string $csrf
 */
$hidden = static fn (string $name, string|int $value): string =>
    '<input type="hidden" name="' . e($name) . '" value="' . e($value) . '">';
$time = static fn (string $timestamp): string =>
    (new DateTimeImmutable($timestamp))->setTimezone(new DateTimeZone('Europe/Lisbon'))->format('j M, H:i');
$version = md5(json_encode([$overview['orders'], $overview['message']]));
?>
<div class="atelier-board" id="atelier-board" data-version="<?= e($version) ?>">
    <?php if ($overview['message'] !== null): ?>
        <p class="notice notice--error" role="status"><?= e($overview['message']) ?></p>
    <?php else: ?>
        <p class="quiet-line">Last updated <?= e($updated) ?>. This list refreshes every 15 seconds.</p>
    <?php endif; ?>

    <?php if ($overview['orders'] === []): ?>
        <p class="board__empty">No items at the atelier. Send one from an item page, a fitting room or the slow movers.</p>
    <?php endif; ?>

    <?php foreach ($overview['orders'] as $order): ?>
        <article class="repair-card" aria-labelledby="repair-<?= e($order['id']) ?>">
            <div class="repair-card__head">
                <img src="<?= e($order['photo_url']) ?>" alt="<?= e($order['title']) ?>" width="56" height="70" loading="lazy">
                <div>
                    <h2 class="repair-card__title" id="repair-<?= e($order['id']) ?>"><?= e($order['title']) ?> · <?= e($order['size']) ?></h2>
                    <p class="repair-card__meta"><?= e($order['orderly_number']) ?> · shelf <span class="shelf"><?= e($order['shelf_code']) ?></span>
                        · sent <?= e($time($order['sent_at'])) ?></p>
                </div>
                <span class="pill pill--repair-<?= e($order['status']) ?>"><?= e($order['label']) ?></span>
            </div>

            <?php if ($order['repair_cost'] !== null): ?>
                <p>Repair cost <?= e(format_price($order['repair_cost'])) ?> excl. VAT</p>
            <?php endif; ?>
            <?php if ($order['cancel_reason'] !== null): ?>
                <p>Reason: <?= e($order['cancel_reason']) ?></p>
            <?php endif; ?>
            <?php if (!$order['fresh']): ?>
                <p class="quiet-line">Last known status, from <?= e($time($order['last_synced_at'])) ?>.</p>
            <?php endif; ?>

            <?php foreach ($order['approvals'] as $approval): ?>
                <section class="approval" aria-label="Extra work: <?= e($approval['description']) ?>">
                    <p class="approval__what"><strong><?= e($approval['description']) ?> <?= e(format_price($approval['amount'])) ?></strong>
                        → margin from <?= e(format_percent($approval['margin_now'])) ?> to <?= e(format_percent($approval['margin_after'])) ?></p>
                    <?php if ($approval['note'] !== null): ?>
                        <p class="approval__note">The tailor: “<?= e($approval['note']) ?>”</p>
                    <?php endif; ?>
                    <div class="approval__actions">
                        <?php foreach (['approved' => 'Approve', 'declined' => 'Decline'] as $decision => $label): ?>
                            <form method="post" action="/staff/atelier_action.php" data-staff-action>
                                <?= $hidden('csrf_token', $csrf) ?>
                                <?= $hidden('action', 'decide') ?>
                                <?= $hidden('order_id', $order['id']) ?>
                                <?= $hidden('approval_id', $approval['id']) ?>
                                <?= $hidden('decision', $decision) ?>
                                <button type="submit" class="button<?= $decision === 'declined' ? ' button--secondary' : '' ?>"
                                        aria-label="<?= e("$label: {$approval['description']}") ?>"><?= e($label) ?></button>
                            </form>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endforeach; ?>

            <?php if ($order['can_receive'] || $order['can_return']): ?>
                <form method="post" action="/staff/atelier_action.php" data-staff-action>
                    <?= $hidden('csrf_token', $csrf) ?>
                    <?= $hidden('action', 'take_back') ?>
                    <?= $hidden('order_id', $order['id']) ?>
                    <button type="submit" class="button" aria-label="<?= e(($order['can_receive'] ? 'Receive from atelier: ' : 'Back to archive: ') . $order['title']) ?>">
                        <?= $order['can_receive'] ? 'Receive from atelier' : 'Back to archive' ?>
                    </button>
                </form>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
</div>
