<?php

declare(strict_types=1);

// A printable receipt for a payment on utang. Only reads the records; balances are the ones saved
// with the payment, so a reprint always matches the original.

use App\Core\Auth;
use App\Core\Money;
use App\Services\PaymentService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$id = query_int('id');
$payment = $id === null ? null : PaymentService::find($id);
if ($payment === null) {
    not_found('That payment does not exist.');
}
$allocations = PaymentService::allocations($id);
$amount = Money::fromDecimal($payment['amount']);
$before = Money::fromDecimal($payment['balance_before']);
$money = static fn (int $c): string => Money::format($c);
$customerId = (int) $payment['customer_id'];

$pageTitle = 'Payment receipt ' . payment_number($id);
$activeNav = 'payment-new';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<div class="receipt-actions no-print">
    <button class="btn btn-primary" type="button" data-print><?= icon('print') ?>Print or save as PDF</button>
    <a class="btn btn-secondary" href="<?= e(url('customers/view.php?id=' . $customerId)) ?>"><?= icon('users') ?><?= e($payment['customer_name']) ?></a>
    <a class="btn btn-link" href="<?= e(url('payments/view.php?id=' . $id)) ?>">Details</a>
</div>
<p class="help no-print">To save a PDF, choose <strong>Save as PDF</strong> as the printer.</p>

<article class="receipt<?= $payment['status'] === 'voided' ? ' is-voided' : '' ?>">
    <header class="receipt-head">
        <p class="receipt-store"><?= e((string) config('app.store_name')) ?></p>
        <p class="receipt-kind">Payment receipt</p>
        <?php if ($payment['status'] === 'voided'): ?><p class="receipt-void">Voided <?= e(format_datetime($payment['voided_at'], 'M j, Y')) ?></p><?php endif; ?>
    </header>
    <dl class="receipt-meta">
        <dt>Receipt no.</dt><dd><?= e(payment_number($id)) ?></dd>
        <dt>Date and time</dt><dd><?= e(format_datetime($payment['created_at'])) ?></dd>
        <dt>Customer</dt><dd><?= e($payment['customer_name']) ?> (<?= e(customer_number($customerId)) ?>)</dd>
    </dl>
    <dl class="receipt-totals">
        <dt>Previous balance</dt><dd><?= e($money($before)) ?></dd>
        <dt class="receipt-grand">Amount received</dt><dd class="receipt-grand"><?= e($money($amount)) ?></dd>
    </dl>
    <table class="receipt-lines">
        <thead><tr><th scope="col">Applied to</th><th scope="col" class="num">Paid</th><th scope="col" class="num">Left on it</th></tr></thead>
        <tbody>
            <?php foreach ($allocations as $a): ?>
                <tr>
                    <td><?= e(sale_number((int) $a['sale_id'], 'credit')) ?> <span class="receipt-small">(<?= e(format_datetime($a['sale_created_at'], 'M j, Y')) ?>)</span></td>
                    <td class="num"><?= e($money(Money::fromDecimal($a['amount']))) ?></td>
                    <td class="num"><?= Money::fromDecimal($a['balance_after']) === 0 ? 'Paid' : e($money(Money::fromDecimal($a['balance_after']))) ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <dl class="receipt-totals">
        <dt class="receipt-grand">Remaining balance</dt><dd class="receipt-grand"><?= e($money($before - $amount)) ?></dd>
    </dl>
    <?php if ($payment['notes'] !== null): ?><p class="receipt-note"><?= e($payment['notes']) ?></p><?php endif; ?>
    <p class="receipt-foot"><?= $before - $amount === 0 ? 'Fully paid. Salamat po!' : 'Thank you! Salamat po!' ?></p>
</article>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
