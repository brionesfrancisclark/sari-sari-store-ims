<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Money;
use App\Core\Validator;
use App\Services\CustomerService;
use App\Services\PaymentService;
use App\Services\ReturnService;
use App\Services\SalesService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$id = query_int('id');
$sale = $id === null ? null : SalesService::find($id);
if ($sale === null) {
    not_found('That sale does not exist.');
}
$isUtang = $sale['type'] === 'credit';
$number = sale_number($id, $sale['type']);
$noun = $isUtang ? 'Utang' : 'Sale';

if (is_post()) {
    Csrf::check();
    if (post_value('action') === 'void') {
        $v = new Validator($_POST);
        $reason = $v->string('void_reason', 'Reason', max: 255);
        if ($v->fails()) {
            flash('error', 'Give a reason for voiding this ' . strtolower($noun) . '.');
        } else {
            try {
                SalesService::void($id, $reason);
                flash('success', $isUtang
                    ? "Utang {$number} voided. Its items are back in stock, and the customer no longer owes it."
                    : "Sale {$number} voided. Its items are back in stock, and it no longer counts in sales or profit.");
            } catch (DomainException $e) {
                flash('error', $e->getMessage());
            }
        }
    }
    redirect('sales/view.php?id=' . $id);
}

$items = SalesService::items($id);
$isVoided = $sale['status'] === 'voided';
$total = Money::fromDecimal($sale['total_amount']);
$cogs = Money::fromDecimal($sale['total_cost']);
$utang = $isUtang ? CustomerService::utangStatus($id) : null;
$payments = $isUtang ? PaymentService::forUtang($id) : [];
$returns = ReturnService::forSale($id);
$returned = ReturnService::totals($id);
$returnedQty = [];
foreach ($returns as $r) {
    foreach ($r['items'] as $ri) {
        $returnedQty[(int) $ri['sale_item_id']] = ($returnedQty[(int) $ri['sale_item_id']] ?? 0) + (int) $ri['quantity'];
    }
}
$canReturn = !$isVoided && array_sum(array_column($items, 'quantity')) > array_sum($returnedQty);

$pageTitle = $noun . ' ' . $number;
$activeNav = $isUtang ? 'utang' : 'sales';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<p class="back-link"><?php if ($isUtang): ?><a href="<?= e(url('customers/view.php?id=' . (int) $sale['customer_id'])) ?>"><?= icon('back') ?><?= e($sale['customer_name']) ?></a>
    <?php else: ?><a href="<?= e(url('sales/index.php')) ?>"><?= icon('back') ?>Sales history</a><?php endif; ?></p>

<?php if ($isVoided): ?>
    <div class="alert alert-warning">
        Voided on <?= e(format_datetime($sale['voided_at'])) ?>: <?= e($sale['void_reason']) ?>.
        Its items went back into stock<?= $isUtang ? ' and the customer no longer owes it' : ', and it is not counted in sales or profit' ?>. The record is kept for the history.
    </div>
<?php endif; ?>

<section class="card">
    <dl class="stats">
        <div><dt>Date and time</dt><dd><?= e(format_datetime($sale['created_at'])) ?></dd></div>
        <?php if ($isUtang): ?>
            <div><dt>Customer</dt><dd><a href="<?= e(url('customers/view.php?id=' . (int) $sale['customer_id'])) ?>"><?= e($sale['customer_name']) ?></a></dd></div>
            <div><dt>Utang amount</dt><dd><?= e(Money::format($total)) ?></dd></div>
            <div><dt>Paid so far</dt><dd><?= e(Money::format($utang['paid'])) ?></dd></div>
            <?php if ($utang['credited'] > 0): ?>
                <div><dt>Taken off by returns</dt><dd><?= e(Money::format($utang['credited'])) ?></dd></div>
            <?php endif; ?>
            <div><dt>Balance of this utang</dt><dd><?= e(Money::format($utang['remaining'])) ?> <?= utang_status_badge($utang['payment_status']) ?></dd></div>
            <div><dt>Customer’s balance before it</dt><dd><?= e(Money::format(Money::fromDecimal($sale['balance_before']))) ?></dd></div>
        <?php else: ?>
            <div><dt>Total sales</dt><dd><?= e(Money::format($total)) ?></dd></div>
            <div><dt>Cash received</dt><dd><?= e(Money::format(Money::fromDecimal($sale['amount_paid']))) ?></dd></div>
            <div><dt>Change</dt><dd><?= e(Money::format(Money::fromDecimal($sale['change_given']))) ?></dd></div>
            <?php if ($returned['refund'] > 0): ?>
                <div><dt>Refunded for returns</dt><dd><?= e(Money::format($returned['refund'])) ?></dd></div>
                <div><dt>Kept after returns</dt><dd><?= e(Money::format($total - $returned['refund'])) ?></dd></div>
            <?php endif; ?>
        <?php endif; ?>
    </dl>
    <?php if ($sale['notes'] !== null): ?>
        <p><strong>Notes:</strong> <?= e($sale['notes']) ?></p>
    <?php endif; ?>
    <div class="actions">
        <a class="btn btn-secondary" href="<?= e(url('receipts/sale.php?id=' . $id)) ?>"><?= icon('print') ?>Receipt</a>
        <?php if ($canReturn): ?>
            <a class="btn btn-secondary" href="<?= e(url('sales/return.php?sale=' . $id)) ?>"><?= icon('back') ?>Return items</a>
        <?php endif; ?>
        <?php if ($isUtang && !$isVoided && $utang['remaining'] > 0): ?>
            <a class="btn btn-primary" href="<?= e(url('payments/new.php?customer=' . (int) $sale['customer_id'])) ?>"><?= icon('cash') ?>Collect payment</a>
        <?php endif; ?>
    </div>
</section>

<div class="table-wrap">
    <table class="table">
        <thead>
            <tr>
                <th scope="col">Product</th>
                <th scope="col" class="num">Quantity</th>
                <th scope="col" class="num">Selling price</th>
                <th scope="col" class="num">Subtotal</th>
                <th scope="col" class="num hide-sm">Purchase cost</th>
                <th scope="col" class="num hide-sm">Cost of goods</th>
                <th scope="col" class="num hide-sm"><?= $isUtang ? 'Margin' : 'Gross profit' ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($items as $item): ?>
                <?php $lineTotal = Money::fromDecimal($item['line_total']); $lineCost = Money::fromDecimal($item['line_cost']); ?>
                <tr>
                    <td><a href="<?= e(url('products/view.php?id=' . (int) $item['product_id'])) ?>"><?= e($item['product_name']) ?></a></td>
                    <td class="num"><?= number_format((int) $item['quantity']) ?> <span class="muted"><?= e($item['unit']) ?></span>
                        <?php if (($returnedQty[(int) $item['id']] ?? 0) > 0): ?><span class="product-meta"><?= number_format($returnedQty[(int) $item['id']]) ?> returned</span><?php endif; ?></td>
                    <td class="num"><?= e(Money::format(Money::fromDecimal($item['unit_price']))) ?></td>
                    <td class="num"><?= e(Money::format($lineTotal)) ?></td>
                    <td class="num hide-sm"><?= e(Money::formatCost(Money::fromDecimal($item['unit_cost'], Money::COST_DECIMALS))) ?></td>
                    <td class="num hide-sm"><?= e(Money::format($lineCost)) ?></td>
                    <td class="num hide-sm"><?= e(Money::format($lineTotal - $lineCost)) ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr>
                <th scope="row" colspan="3" class="num"><?= $isUtang ? 'Utang total' : 'Total sales' ?></th>
                <td class="num"><strong><?= e(Money::format($total)) ?></strong></td>
                <td class="hide-sm"></td>
                <td class="num hide-sm"><strong><?= e(Money::format($cogs)) ?></strong></td>
                <td class="num hide-sm"><strong><?= e(Money::format($total - $cogs)) ?></strong></td>
            </tr>
        </tfoot>
    </table>
</div>
<p class="help">Prices and purchase costs are the ones saved at the time. Later price changes do not change this record.
    <?= $isUtang
        ? 'The margin becomes profit only as the utang is paid: each payment counts its share of the cost (see the Cash &amp; profit report).'
        : 'Gross profit = total sales − cost of goods sold. Net profit (after expenses) is in the Cash &amp; profit report.' ?></p>

<?php if ($returns !== []): ?>
    <h2 class="section-title">Returns</h2>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th scope="col">Return</th><th scope="col">Date and time</th><th scope="col">Items</th><th scope="col">Reason</th>
                <th scope="col" class="num">Value</th><?php if ($isUtang): ?><th scope="col" class="num">Off the utang</th><?php endif; ?><th scope="col" class="num">Cash refunded</th></tr></thead>
            <tbody>
                <?php foreach ($returns as $r): ?>
                    <tr>
                        <td class="nowrap"><a href="<?= e(url('receipts/return.php?id=' . (int) $r['id'])) ?>"><?= e(return_number((int) $r['id'])) ?></a></td>
                        <td class="nowrap"><?= e(format_datetime($r['created_at'])) ?></td>
                        <td><?= e(implode(', ', array_map(static fn (array $ri): string => $ri['product_name'] . ' × ' . $ri['quantity']
                            . ($ri['item_condition'] === 'damaged' ? ' (damaged)' : ''), $r['items']))) ?></td>
                        <td><?= e(ReturnService::REASONS[$r['reason']] ?? $r['reason']) ?><?= $r['notes'] !== null ? '<span class="product-meta">' . e($r['notes']) . '</span>' : '' ?></td>
                        <td class="num"><?= e(Money::format(Money::fromDecimal($r['amount']))) ?></td>
                        <?php if ($isUtang): ?><td class="num"><?= e(Money::format(Money::fromDecimal($r['credit_amount']))) ?></td><?php endif; ?>
                        <td class="num"><?= e(Money::format(Money::fromDecimal($r['refund_amount']))) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="help">Returned items that could be sold again went back into stock; damaged ones were recorded as a stock loss. The <?= $isUtang ? 'utang' : 'sale' ?> above is kept as it was.</p>
<?php endif; ?>

<?php if ($isUtang): ?>
    <h2 class="section-title">Payments on this utang</h2>
    <?php if ($payments === []): ?>
        <p class="muted">None yet.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th scope="col">Payment</th><th scope="col">Date and time</th><th scope="col" class="num">Applied here</th><th scope="col" class="num">Left after</th></tr></thead>
                <tbody>
                    <?php foreach ($payments as $p): ?>
                        <?php $voided = $p['p_status'] === 'voided'; ?>
                        <tr<?= $voided ? ' class="is-voided"' : '' ?>>
                            <td class="nowrap"><a href="<?= e(url('payments/view.php?id=' . (int) $p['payment_id'])) ?>"><?= e(payment_number((int) $p['payment_id'])) ?></a>
                                <?php if ($voided): ?> <span class="badge badge-muted">Voided</span><?php endif; ?></td>
                            <td class="nowrap"><?= e(format_datetime($p['paid_at'])) ?></td>
                            <td class="num<?= $voided ? ' strike muted' : '' ?>"><?= e(Money::format(Money::fromDecimal($p['amount']))) ?></td>
                            <td class="num"><?= e(Money::format(Money::fromDecimal($p['balance_after']))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php if (!$isVoided): ?>
    <section class="card">
        <h2 class="card-title">Void this <?= strtolower($noun) ?></h2>
        <?php if ($returns !== []): ?>
            <p class="muted">Items were already returned from this <?= strtolower($noun) ?>, so it can no longer be voided.
                <?php if ($canReturn): ?>If the customer brought back the rest, <a href="<?= e(url('sales/return.php?sale=' . $id)) ?>">record a return</a> for them.<?php endif; ?></p>
        <?php elseif ($isUtang && $utang['paid'] > 0): ?>
            <p class="muted">Payments were applied to this utang. To void it, first void those payments (open each one above), then come back here.</p>
        <?php else: ?>
            <p class="muted"><?= $isUtang
                ? 'Use this only if the utang was entered by mistake. The items go back into stock at the cost they left with, and the customer no longer owes it. If the customer brought items back, use Return items instead.'
                : 'Use this only if the sale was entered by mistake. The items go back into stock at the cost they left with, and the sale stops counting in sales and profit. If the customer brought items back, use Return items instead.' ?>
                The record stays in the history marked as voided.</p>
            <form method="post" class="inline-form" data-confirm="Void <?= strtolower($noun) ?> <?= e($number) ?>? Its items will go back into stock.">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="void">
                <div class="field">
                    <label for="void_reason">Reason</label>
                    <input class="input" id="void_reason" name="void_reason" required maxlength="255" placeholder="e.g. Wrong item rung up">
                </div>
                <button class="btn btn-danger-outline" type="submit"><?= icon('trash') ?>Void <?= strtolower($noun) ?></button>
            </form>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
