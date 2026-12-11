<?php
/**
 * A3 R3: the Send to atelier page (public/staff/atelier_send.php).
 *
 * @var array $item  Repairs::itemForSending()
 * @var ?list<array> $tasks  the price list, or null when the atelier is not awake
 * @var list<string> $chosen  @var string $note  @var ?string $formError  @var ?string $notice
 * @var bool $configured  @var bool $awake  @var string $estimate  @var ?float $marginNow  @var ?float $marginAfter
 * @var string $csrf
 */
$cents = static fn (array $task): int => AtelierFormat::times(AtelierFormat::eurosToCents($task['price']), $task['default_qty']);
$costCents = AtelierFormat::eurosToCents($item['purchase_price']) + AtelierFormat::eurosToCents($item['repair_costs']);
?>
<h1 class="page__title">Send to atelier</h1>

<?php if ($notice !== null): ?>
    <div class="notice notice--error" role="alert"><p><?= e($notice) ?></p></div>
<?php endif; ?>

<section class="atelier-item" aria-label="The item">
    <img src="<?= e($item['photo_url']) ?>" alt="<?= e($item['title']) ?>" width="72" height="90">
    <div>
        <p class="atelier-item__title"><strong><?= e($item['title']) ?></strong> · <?= e($item['size']) ?></p>
        <p>Shelf <span class="shelf"><?= e($item['shelf_code']) ?></span> · Sale price <?= e(format_price($item['sale_price'])) ?>
            · Margin now <?= e(format_percent($marginNow)) ?></p>
        <?php if ($item['repair_costs'] !== '0.00'): ?>
            <p>Earlier repairs: <?= e(format_price($item['repair_costs'])) ?></p>
        <?php endif; ?>
    </div>
</section>

<?php if ($item['open_order'] !== null): ?>
    <p class="notice notice--info">This item is already at the atelier (<?= e($item['open_order']) ?>).</p>
    <a class="button" href="/staff/atelier.php">To the Atelier tab</a>

<?php elseif (!$item['can_send']): ?>
    <p class="notice notice--info"><?= e(RepairDesk::whyNot($item)) ?></p>
    <a class="button" href="/staff/">Back to the board</a>

<?php elseif (!$configured): ?>
    <p class="notice notice--error">The connection to the atelier is not set up yet (ATELIER_URL and ATELIER_KEY). Please tell the manager.</p>

<?php elseif (!$awake): ?>
    <div class="notice notice--info" data-wake data-wake-url="/staff/atelier_health.php">
        <p role="status" aria-live="polite" data-wake-text>The atelier is waking up (up to a minute). This page continues by itself.</p>
        <a class="button button--secondary" href="" data-wake-retry>Try again</a>
    </div>

<?php else: ?>
    <form class="atelier-send" method="post" novalidate
          data-sale-cents="<?= e(AtelierFormat::eurosToCents($item['sale_price'])) ?>" data-cost-cents="<?= e($costCents) ?>">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">

        <?php if ($formError !== null): ?>
            <div class="error-summary" role="alert" tabindex="-1">
                <p class="error-summary__title">Nothing was sent</p>
                <p><?= e($formError) ?></p>
            </div>
        <?php endif; ?>

        <?php if ($tasks !== null): ?>
            <fieldset class="field">
                <legend>Tasks from the atelier's price list (up to <?= RepairDesk::MAX_TASKS ?>)</legend>
                <?php if ($tasks === []): ?>
                    <p class="field__hint">The price list is empty. Describe what is wrong below.</p>
                <?php endif; ?>
                <?php foreach ($tasks as $i => $task): ?>
                    <label class="check">
                        <input type="checkbox" name="task_ids[]" value="<?= e($task['id']) ?>" data-cents="<?= e($cents($task)) ?>"
                            <?= in_array($task['id'], $chosen, true) ? 'checked' : '' ?>>
                        <span><?= e($task['name']) ?> · <?= e(format_price(AtelierFormat::centsToEuros($cents($task)))) ?>
                            <span class="field__hint">(<?= e($task['default_qty']) ?> <?= e($task['unit']) ?>, excl. VAT)</span></span>
                    </label>
                <?php endforeach; ?>
            </fieldset>
        <?php endif; ?>

        <div class="field">
            <label for="defect_note">What is wrong? <span class="field__hint">(needed if you choose no task; at most <?= Repairs::MAX_DEFECT_NOTE ?> characters)</span></label>
            <textarea id="defect_note" name="defect_note" rows="4" maxlength="<?= Repairs::MAX_DEFECT_NOTE ?>"><?= e($note) ?></textarea>
        </div>

        <p class="atelier-estimate" aria-live="polite" data-estimate>
            <?php if ($estimate === '0.00'): ?>
                Assessment + quote to follow.
            <?php else: ?>
                Estimate <?= e(format_price($estimate)) ?> excl. VAT · margin <?= e(format_percent($marginNow)) ?> → <?= e(format_percent($marginAfter)) ?>
            <?php endif; ?>
        </p>

        <div class="atelier-send__actions">
            <button type="submit" class="button button--large">Send to atelier</button>
            <a class="button button--secondary" href="/staff/atelier.php">Cancel</a>
        </div>
    </form>
<?php endif; ?>
