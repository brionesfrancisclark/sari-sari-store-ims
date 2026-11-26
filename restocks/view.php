<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Money;
use App\Core\Validator;
use App\Services\RestockService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$id = query_int('id');
$restock = $id === null ? null : RestockService::find($id);
if ($restock === null) {
    not_found('That stock-in does not exist.');
}

if (is_post()) {
    Csrf::check();
    if (post_value('action') === 'void') {
        $v = new Validator($_POST);
        $reason = $v->string('void_reason', 'Reason', max: 255);
        if ($v->fails()) {
            flash('error', 'Give a reason for voiding this stock-in.');
        } else {
            try {
                RestockService::void($id, $reason);
                flash('success', "Stock in #{$id} voided. The stock and cost it added were taken back out.");
            } catch (DomainException $e) {
                flash('error', $e->getMessage());
            }
        }
    }
    redirect('restocks/view.php?id=' . $id);
}

$items = RestockService::items($id);
$isVoided = $restock['status'] === 'voided';
$voidBlocker = $isVoided ? null : RestockService::voidBlocker($id);

$pageTitle = 'Stock in #' . $id;
$activeNav = 'stock-in';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<p class="back-link"><a href="<?= e(url('restocks/index.php')) ?>"><?= icon('back') ?>Past stock-ins</a></p>

<?php if ($isVoided): ?>
    <div class="alert alert-warning">
        Voided on <?= e(format_datetime($restock['voided_at'])) ?>: <?= e($restock['void_reason']) ?>.
        Its stock and cost were taken back out; this record is kept for the history.
    </div>
<?php endif; ?>

<section class="card">
    <dl class="stats">
        <div><dt>Purchase date</dt><dd><?= e(format_datetime($restock['purchased_on'], 'M j, Y')) ?></dd></div>
        <div><dt>Supplier</dt><dd><?= e($restock['supplier'] ?? '—') ?></dd></div>
        <div><dt>Receipt number</dt><dd><?= e($restock['reference_no'] ?? '—') ?></dd></div>
        <div><dt>Total cost</dt><dd><?= e(Money::format(Money::fromDecimal($restock['total_cost']))) ?></dd></div>
    </dl>
    <?php if ($restock['remarks'] !== null): ?>
        <p><strong>Notes:</strong> <?= e($restock['remarks']) ?></p>
    <?php endif; ?>
    <p class="product-dates">Recorded <?= e(format_datetime($restock['created_at'])) ?></p>
</section>

<div class="table-wrap">
    <table class="table">
        <thead>
            <tr>
                <th scope="col">Product</th>
                <th scope="col" class="num">Quantity</th>
                <th scope="col" class="num">Cost per unit</th>
                <th scope="col" class="num">Total cost</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($items as $item): ?>
                <tr>
                    <td><a href="<?= e(url('products/view.php?id=' . (int) $item['product_id'])) ?>"><?= e($item['product_name']) ?></a></td>
                    <td class="num"><?= number_format((int) $item['quantity']) ?> <span class="muted"><?= e($item['unit']) ?></span></td>
                    <td class="num"><?= e(Money::formatCost(Money::fromDecimal($item['unit_cost'], Money::COST_DECIMALS))) ?></td>
                    <td class="num"><?= e(Money::format(Money::fromDecimal($item['line_total']))) ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr>
                <th scope="row" colspan="3" class="num">Total</th>
                <td class="num"><strong><?= e(Money::format(Money::fromDecimal($restock['total_cost']))) ?></strong></td>
            </tr>
        </tfoot>
    </table>
</div>

<?php if (!$isVoided): ?>
    <section class="card">
        <h2 class="card-title">Void this stock-in</h2>
        <?php if ($voidBlocker !== null): ?>
            <p class="muted"><?= e($voidBlocker) ?></p>
        <?php else: ?>
            <p class="muted">Use this if it was entered by mistake. Exactly the stock and cost it added are taken back out,
                and the record stays in the history marked as voided.</p>
            <form method="post" class="inline-form" data-confirm="Void stock in #<?= $id ?>? Its stock and cost will be taken back out.">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="void">
                <div class="field">
                    <label for="void_reason">Reason</label>
                    <input class="input" id="void_reason" name="void_reason" required maxlength="255" placeholder="e.g. Wrong quantity entered">
                </div>
                <button class="btn btn-danger-outline" type="submit"><?= icon('trash') ?>Void stock-in</button>
            </form>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
