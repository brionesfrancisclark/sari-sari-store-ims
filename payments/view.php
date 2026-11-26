<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Money;
use App\Core\Validator;
use App\Services\PaymentService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$id = query_int('id');
$payment = $id === null ? null : PaymentService::find($id);
if ($payment === null) {
    not_found('That payment does not exist.');
}

if (is_post()) {
    Csrf::check();
    if (post_value('action') === 'void') {
        $v = new Validator($_POST);
        $reason = $v->string('void_reason', 'Reason', max: 255);
        if ($v->fails()) {
            flash('error', 'Give a reason for voiding this payment.');
        } else {
            try {
                PaymentService::void($id, $reason);
                flash('success', 'Payment ' . payment_number($id) . ' voided. The customer owes that amount again, and it no longer counts as cash received.');
            } catch (DomainException $e) {
                flash('error', $e->getMessage());
            }
        }
    }
    redirect('payments/view.php?id=' . $id);
}

$allocations = PaymentService::allocations($id);
$isVoided = $payment['status'] === 'voided';
$amount = Money::fromDecimal($payment['amount']);
$before = Money::fromDecimal($payment['balance_before']);
$customerId = (int) $payment['customer_id'];

$pageTitle = 'Payment ' . payment_number($id);
$activeNav = 'payments';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<p class="back-link"><a href="<?= e(url('customers/view.php?id=' . $customerId)) ?>"><?= icon('back') ?><?= e($payment['customer_name']) ?></a></p>

<?php if ($isVoided): ?>
    <div class="alert alert-warning">Voided on <?= e(format_datetime($payment['voided_at'])) ?>: <?= e($payment['void_reason']) ?>.
        It is not counted as cash received, and the utang it paid owe that amount again. The record is kept for the history.</div>
<?php endif; ?>

<section class="card">
    <dl class="stats">
        <div><dt>Date and time</dt><dd><?= e(format_datetime($payment['created_at'])) ?></dd></div>
        <div><dt>Amount received</dt><dd><?= e(Money::format($amount)) ?></dd></div>
        <div><dt>Balance before</dt><dd><?= e(Money::format($before)) ?></dd></div>
        <div><dt>Balance after</dt><dd><?= e(Money::format($before - $amount)) ?></dd></div>
    </dl>
    <?php if ($payment['notes'] !== null): ?><p><strong>Notes:</strong> <?= e($payment['notes']) ?></p><?php endif; ?>
    <div class="actions">
        <a class="btn btn-secondary" href="<?= e(url('receipts/payment.php?id=' . $id)) ?>"><?= icon('print') ?>Receipt</a>
        <a class="btn btn-link" href="<?= e(url('customers/statement.php?id=' . $customerId)) ?>">Account statement</a>
    </div>
</section>

<h2 class="section-title">How it was applied</h2>
<div class="table-wrap">
    <table class="table">
        <thead>
            <tr>
                <th scope="col">Utang</th>
                <th scope="col" class="hide-sm">Utang date</th>
                <th scope="col" class="num hide-sm">Utang amount</th>
                <th scope="col" class="num">Paid by this payment</th>
                <th scope="col" class="num">Left on it then</th>
                <th scope="col" class="num hide-sm">Purchase cost recovered</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($allocations as $a): ?>
                <tr>
                    <td class="nowrap"><a href="<?= e(url('sales/view.php?id=' . (int) $a['sale_id'])) ?>"><?= e(sale_number((int) $a['sale_id'], 'credit')) ?></a></td>
                    <td class="nowrap hide-sm"><?= e(format_datetime($a['sale_created_at'], 'M j, Y g:i A')) ?></td>
                    <td class="num hide-sm"><?= e(Money::format(Money::fromDecimal($a['sale_total']))) ?></td>
                    <td class="num"><?= e(Money::format(Money::fromDecimal($a['amount']))) ?></td>
                    <td class="num"><?= Money::fromDecimal($a['balance_after']) === 0 ? '<span class="badge badge-success">Paid</span>' : e(Money::format(Money::fromDecimal($a['balance_after']))) ?></td>
                    <td class="num hide-sm"><?= e(Money::format(Money::fromDecimal($a['cost_portion']))) ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<p class="help">Purchase cost recovered: the part of the utang’s saved purchase cost that this money pays back. It is the cost of goods
    sold counted against this payment in the Cash &amp; profit report.</p>

<?php if (!$isVoided): ?>
    <section class="card">
        <h2 class="card-title">Void this payment</h2>
        <p class="muted">Only if it was entered by mistake (wrong customer or amount). The customer will owe the amount again, and it stops
            counting as cash received. The record stays in the history, marked voided.</p>
        <form method="post" class="inline-form" data-confirm="Void payment <?= e(payment_number($id)) ?> of <?= e(Money::format($amount)) ?>? <?= e($payment['customer_name']) ?> will owe it again.">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="void">
            <div class="field">
                <label for="void_reason">Reason</label>
                <input class="input" id="void_reason" name="void_reason" required maxlength="255" placeholder="e.g. Wrong amount typed">
            </div>
            <button class="btn btn-danger-outline" type="submit"><?= icon('trash') ?>Void payment</button>
        </form>
    </section>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
