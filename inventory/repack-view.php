<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Money;
use App\Core\Validator;
use App\Services\ConversionService;
use App\Services\InventoryService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$id = query_int('id');
$repack = $id === null ? null : ConversionService::find($id);
if ($repack === null) {
    not_found('That repack does not exist.');
}
$number = conversion_number($id);

if (is_post()) {
    Csrf::check();
    if (post_value('action') === 'void') {
        $v = new Validator($_POST);
        $reason = $v->string('void_reason', 'Reason', max: 255);
        if ($v->fails()) {
            flash('error', 'Give a reason for voiding this repack.');
        } else {
            try {
                ConversionService::void($id, $reason);
                flash('success', "Repack {$number} voided. Both products are back to what they had before it.");
            } catch (DomainException $e) {
                flash('error', $e->getMessage());
            }
        }
    }
    redirect('inventory/repack-view.php?id=' . $id);
}

$isVoided = $repack['status'] === 'voided';
$value = Money::fromDecimal($repack['value']);
$history = InventoryService::history(['product' => null, 'type' => null, 'from' => null, 'to' => null, 'conversion' => $id], 1)['rows'];
$blocker = $isVoided ? null : ConversionService::voidBlocker($repack);

$pageTitle = 'Repack ' . $number;
$activeNav = 'repack';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<p class="back-link"><a href="<?= e(url('inventory/repack.php')) ?>"><?= icon('back') ?>Repack (tingi)</a></p>

<?php if ($isVoided): ?>
    <div class="alert alert-warning">Voided on <?= e(format_datetime($repack['voided_at'])) ?>: <?= e($repack['void_reason']) ?>.
        Both products went back to what they had before it. The record is kept for the history.</div>
<?php endif; ?>

<section class="card">
    <dl class="stats">
        <div><dt>Date and time</dt><dd><?= e(format_datetime($repack['created_at'])) ?></dd></div>
        <div><dt>Opened</dt><dd><?= number_format((int) $repack['source_qty']) ?> <?= e($repack['source_unit']) ?> ·
            <a href="<?= e(url('products/view.php?id=' . (int) $repack['source_product_id'])) ?>"><?= e($repack['source_name']) ?></a></dd></div>
        <div><dt>Made</dt><dd><?= number_format((int) $repack['target_qty']) ?> <?= e($repack['target_unit']) ?> ·
            <a href="<?= e(url('products/view.php?id=' . (int) $repack['target_product_id'])) ?>"><?= e($repack['target_name']) ?></a></dd></div>
        <div><dt>Cost moved</dt><dd><?= e(Money::format($value)) ?></dd></div>
        <div><dt>Cost per <?= e($repack['target_unit']) ?></dt><dd><?= e(Money::formatCost(Money::mulDiv($value, 100, (int) $repack['target_qty']))) ?></dd></div>
    </dl>
    <?php if ($repack['remarks'] !== null): ?><p><strong>Notes:</strong> <?= e($repack['remarks']) ?></p><?php endif; ?>
</section>

<h2 class="section-title">Stock history of this repack</h2>
<?= movement_table($history) ?>

<?php if (!$isVoided): ?>
    <section class="card">
        <h2 class="card-title">Void this repack</h2>
        <?php if ($blocker !== null): ?>
            <p class="muted"><?= e($blocker) ?> To correct the stock, use Stock out or Adjust count instead.</p>
        <?php else: ?>
            <p class="muted">Use this if the repack was entered by mistake. The new units are taken back out at exactly the cost they came in
                with, and the opened units go back to their product. The record stays in the history marked as voided.</p>
            <form method="post" class="inline-form" data-confirm="Void repack <?= e($number) ?>? Both products go back to what they had before it.">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="void">
                <div class="field">
                    <label for="void_reason">Reason</label>
                    <input class="input" id="void_reason" name="void_reason" required maxlength="255" placeholder="e.g. Wrong quantity">
                </div>
                <button class="btn btn-danger-outline" type="submit"><?= icon('trash') ?>Void repack</button>
            </form>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
