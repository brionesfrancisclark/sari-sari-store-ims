<?php

declare(strict_types=1);

// A printable receipt for a return. Opening or printing it only reads the records; it never
// records anything. The balances shown are the ones saved with the return.

use App\Core\Auth;
use App\Core\Money;
use App\Services\ReturnService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$id = query_int('id');
$return = $id === null ? null : ReturnService::find($id);
if ($return === null) {
    not_found('That return does not exist.');
}
$items = ReturnService::items($id);
$isUtang = $return['sale_type'] === 'credit';
$saleId = (int) $return['sale_id'];
$amount = Money::fromDecimal($return['amount']);
$credit = Money::fromDecimal($return['credit_amount']);
$refund = Money::fromDecimal($return['refund_amount']);
$money = static fn (int $c): string => Money::format($c);

$pageTitle = 'Return ' . return_number($id);
$activeNav = $isUtang ? 'utang' : 'sales';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<div class="receipt-actions no-print">
    <button class="btn btn-primary" type="button" data-print><?= icon('print') ?>Print or save as PDF</button>
    <a class="btn btn-secondary" href="<?= e(url('sales/view.php?id=' . $saleId)) ?>"><?= icon('receipt') ?><?= $isUtang ? 'Utang' : 'Sale' ?> <?= e(sale_number($saleId, $return['sale_type'])) ?></a>
    <?php if ($isUtang): ?>
        <a class="btn btn-secondary" href="<?= e(url('customers/view.php?id=' . (int) $return['customer_id'])) ?>"><?= icon('users') ?><?= e($return['customer_name']) ?></a>
    <?php endif; ?>
</div>
<?php if ($refund > 0): ?>
    <div class="alert alert-info no-print">Give the customer <strong><?= e($money($refund)) ?></strong> in cash.</div>
<?php endif; ?>

<article class="receipt">
    <header class="receipt-head">
        <p class="receipt-store"><?= e((string) config('app.store_name')) ?></p>
        <p class="receipt-kind">Return receipt</p>
    </header>
    <dl class="receipt-meta">
        <dt>Return no.</dt><dd><?= e(return_number($id)) ?></dd>
        <dt>Date and time</dt><dd><?= e(format_datetime($return['created_at'])) ?></dd>
        <dt><?= $isUtang ? 'Utang' : 'Sale' ?></dt><dd><?= e(sale_number($saleId, $return['sale_type'])) ?> of <?= e(format_datetime($return['sale_created_at'], 'M j, Y')) ?></dd>
        <?php if ($isUtang): ?>
            <dt>Customer</dt><dd><?= e($return['customer_name']) ?> (<?= e(customer_number((int) $return['customer_id'])) ?>)</dd>
        <?php endif; ?>
        <dt>Reason</dt><dd><?= e(ReturnService::REASONS[$return['reason']] ?? $return['reason']) ?></dd>
    </dl>
    <table class="receipt-lines">
        <thead><tr><th scope="col">Products returned</th><th scope="col" class="num">Qty</th><th scope="col" class="num">Price</th><th scope="col" class="num">Subtotal</th></tr></thead>
        <tbody>
            <?php foreach ($items as $item): ?>
                <tr>
                    <td><?= e($item['product_name']) ?><?= $item['item_condition'] === 'damaged' ? ' (damaged)' : '' ?></td>
                    <td class="num"><?= number_format((int) $item['quantity']) ?></td>
                    <td class="num"><?= e($money(Money::fromDecimal($item['unit_price']))) ?></td>
                    <td class="num"><?= e($money(Money::fromDecimal($item['line_total']))) ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <dl class="receipt-totals">
        <dt class="receipt-grand">Value returned</dt><dd class="receipt-grand"><?= e($money($amount)) ?></dd>
        <?php if ($isUtang): ?>
            <dt>Taken off the utang</dt><dd><?= e($money($credit)) ?></dd>
            <dt>Cash refunded</dt><dd><?= e($money($refund)) ?></dd>
            <dt>Balance before</dt><dd><?= e($money(Money::fromDecimal($return['balance_before']))) ?></dd>
            <dt class="receipt-grand">Balance after</dt><dd class="receipt-grand"><?= e($money(Money::fromDecimal($return['balance_before']) - $credit)) ?></dd>
        <?php else: ?>
            <dt>Cash refunded</dt><dd><?= e($money($refund)) ?></dd>
        <?php endif; ?>
    </dl>
    <?php if ($return['notes'] !== null): ?><p class="receipt-note"><?= e($return['notes']) ?></p><?php endif; ?>
    <p class="receipt-foot">The original receipt <?= e(sale_number($saleId, $return['sale_type'])) ?> stays as it was. Salamat po!</p>
</article>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
