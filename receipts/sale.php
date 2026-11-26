<?php

declare(strict_types=1);

// A printable receipt for a cash sale or an utang. Opening or printing it only reads the records;
// it never records anything. The balances shown are the ones saved when the utang was made, so a
// reprint always matches the original.

use App\Core\Auth;
use App\Core\Money;
use App\Services\SalesService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$id = query_int('id');
$sale = $id === null ? null : SalesService::find($id);
if ($sale === null) {
    not_found('That sale or utang does not exist.');
}
$items = SalesService::items($id);
$isUtang = $sale['type'] === 'credit';
$total = Money::fromDecimal($sale['total_amount']);
$before = $isUtang ? Money::fromDecimal($sale['balance_before']) : 0;
$number = sale_number($id, $sale['type']);
$money = static fn (int $c): string => Money::format($c);

$pageTitle = ($isUtang ? 'Utang receipt ' : 'Receipt ') . $number;
$activeNav = $isUtang ? 'utang-new' : 'pos';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<div class="receipt-actions no-print">
    <button class="btn btn-primary" type="button" data-print><?= icon('print') ?>Print or save as PDF</button>
    <?php if ($isUtang): ?>
        <a class="btn btn-secondary" href="<?= e(url('customers/view.php?id=' . (int) $sale['customer_id'])) ?>"><?= icon('users') ?><?= e($sale['customer_name']) ?></a>
        <a class="btn btn-secondary" href="<?= e(url('utang/new.php?customer=' . (int) $sale['customer_id'])) ?>"><?= icon('notebook') ?>Add more items</a>
    <?php else: ?>
        <a class="btn btn-secondary" href="<?= e(url('sales/pos.php')) ?>"><?= icon('cart') ?>New sale</a>
    <?php endif; ?>
    <a class="btn btn-link" href="<?= e(url('sales/view.php?id=' . $id)) ?>">Details</a>
</div>
<p class="help no-print">To save a PDF, choose <strong>Save as PDF</strong> as the printer.</p>

<article class="receipt<?= $sale['status'] === 'voided' ? ' is-voided' : '' ?>">
    <header class="receipt-head">
        <p class="receipt-store"><?= e((string) config('app.store_name')) ?></p>
        <p class="receipt-kind"><?= $isUtang ? 'Utang receipt' : 'Cash sales receipt' ?></p>
        <?php if ($sale['status'] === 'voided'): ?><p class="receipt-void">Voided <?= e(format_datetime($sale['voided_at'], 'M j, Y')) ?></p><?php endif; ?>
    </header>
    <dl class="receipt-meta">
        <dt>Receipt no.</dt><dd><?= e($number) ?></dd>
        <dt>Date and time</dt><dd><?= e(format_datetime($sale['created_at'])) ?></dd>
        <?php if ($isUtang): ?>
            <dt>Customer</dt><dd><?= e($sale['customer_name']) ?> (<?= e(customer_number((int) $sale['customer_id'])) ?>)</dd>
        <?php endif; ?>
    </dl>
    <table class="receipt-lines">
        <thead><tr><th scope="col"><?= $isUtang ? 'Products taken' : 'Products' ?></th><th scope="col" class="num">Qty</th><th scope="col" class="num">Price</th><th scope="col" class="num">Subtotal</th></tr></thead>
        <tbody>
            <?php foreach ($items as $item): ?>
                <tr>
                    <td><?= e($item['product_name']) ?></td>
                    <td class="num"><?= number_format((int) $item['quantity']) ?></td>
                    <td class="num"><?= e($money(Money::fromDecimal($item['unit_price']))) ?></td>
                    <td class="num"><?= e($money(Money::fromDecimal($item['line_total']))) ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <dl class="receipt-totals">
        <?php if ($isUtang): ?>
            <dt>Previous balance</dt><dd><?= e($money($before)) ?></dd>
            <dt>This utang</dt><dd><?= e($money($total)) ?></dd>
            <dt class="receipt-grand">Updated balance</dt><dd class="receipt-grand"><?= e($money($before + $total)) ?></dd>
        <?php else: ?>
            <dt class="receipt-grand">Total</dt><dd class="receipt-grand"><?= e($money($total)) ?></dd>
            <dt>Cash received</dt><dd><?= e($money(Money::fromDecimal($sale['amount_paid']))) ?></dd>
            <dt>Change</dt><dd><?= e($money(Money::fromDecimal($sale['change_given']))) ?></dd>
            <dt>Total amount paid</dt><dd><?= e($money($total)) ?></dd>
        <?php endif; ?>
    </dl>
    <?php if ($sale['notes'] !== null): ?><p class="receipt-note"><?= e($sale['notes']) ?></p><?php endif; ?>
    <p class="receipt-foot"><?= $isUtang ? 'To be paid later. Please keep this receipt.' : 'Thank you! Salamat po!' ?></p>
</article>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
