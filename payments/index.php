<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Money;
use App\Services\PaymentService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$status = query_string('status');
$from = query_date('from');
$to = query_date('to');
if ($from !== null && $to !== null && $from > $to) {
    [$from, $to] = [$to, $from];
}
$filters = [
    'q' => mb_substr(query_string('q'), 0, 100),
    'status' => isset(PaymentService::STATUSES[$status]) ? $status : 'all',
    'from' => $from,
    'to' => $to,
];
$isFiltered = $filters['q'] !== '' || $filters['status'] !== 'all' || $from !== null || $to !== null;
$page = query_int('page') ?? 1;
$result = PaymentService::search($filters, $page);

$pageTitle = 'Payments received';
$activeNav = 'payments';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<div class="page-head">
    <p class="summary"><?= e(plural($result['total'], 'payment')) ?><?= $isFiltered ? ' found' : '' ?> ·
        <strong><?= e(Money::format($result['sum'])) ?></strong> received<?= $isFiltered ? '' : ' in all' ?> (voided ones not counted)</p>
    <a class="btn btn-primary" href="<?= e(url('payments/new.php')) ?>"><?= icon('cash') ?>Collect payment</a>
</div>

<form class="filters filters-history" method="get" role="search">
    <div class="field">
        <label for="q">Search</label>
        <input class="input" type="search" id="q" name="q" value="<?= e($filters['q']) ?>" maxlength="100" placeholder="Customer, P-number or notes">
    </div>
    <div class="field">
        <label for="status">Show</label>
        <select class="input" id="status" name="status">
            <?php foreach (PaymentService::STATUSES as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $filters['status'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label for="from">From</label>
        <input class="input" type="date" id="from" name="from" value="<?= e($from ?? '') ?>">
    </div>
    <div class="field">
        <label for="to">To</label>
        <input class="input" type="date" id="to" name="to" value="<?= e($to ?? '') ?>">
    </div>
    <div class="filters-actions">
        <button class="btn btn-secondary" type="submit"><?= icon('search') ?>Search</button>
        <?php if ($isFiltered): ?><a class="btn btn-link" href="<?= e(url('payments/index.php')) ?>">Clear</a><?php endif; ?>
    </div>
</form>

<?php if ($result['rows'] === [] && ($isFiltered || $page > 1)): ?>
    <?= empty_state('No payments match', 'Try another name or other dates.', ['Show all payments', url('payments/index.php')], 'search') ?>
<?php elseif ($result['rows'] === []): ?>
    <?= empty_state('No payments yet', 'Payments customers make on their utang will be listed here.', ['Collect a payment', url('payments/new.php')], 'cash') ?>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Payment</th>
                    <th scope="col">Date and time</th>
                    <th scope="col">Customer</th>
                    <th scope="col" class="num">Amount</th>
                    <th scope="col" class="num hide-sm">Balance after</th>
                    <th scope="col" class="row-actions"><span class="sr-only">Receipt</span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($result['rows'] as $p): ?>
                    <?php $voided = $p['status'] === 'voided'; $amount = Money::fromDecimal($p['amount']); ?>
                    <tr<?= $voided ? ' class="is-voided"' : '' ?>>
                        <td class="nowrap"><a href="<?= e(url('payments/view.php?id=' . (int) $p['id'])) ?>"><?= e(payment_number((int) $p['id'])) ?></a>
                            <?php if ($voided): ?> <span class="badge badge-muted">Voided</span><?php endif; ?></td>
                        <td class="nowrap"><?= e(format_datetime($p['created_at'], 'M j, Y')) ?>
                            <span class="product-meta"><?= e(format_datetime($p['created_at'], 'g:i A')) ?></span></td>
                        <td><a href="<?= e(url('customers/view.php?id=' . (int) $p['customer_id'])) ?>"><?= e($p['customer_name']) ?></a>
                            <span class="product-meta"><?= e(plural((int) $p['parts'], 'utang', 'utang')) ?><?= $p['notes'] !== null ? ' · ' . e($p['notes']) : '' ?></span></td>
                        <td class="num<?= $voided ? ' strike muted' : '' ?>"><?= e(Money::format($amount)) ?></td>
                        <td class="num hide-sm"><?= e(Money::format(Money::fromDecimal($p['balance_before']) - $amount)) ?></td>
                        <td class="row-actions"><a class="btn btn-link btn-sm" href="<?= e(url('receipts/payment.php?id=' . (int) $p['id'])) ?>"><?= icon('print') ?>Receipt</a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= pagination($page, PaymentService::PER_PAGE, $result['total'], [
        'q' => $filters['q'],
        'status' => $filters['status'] === 'all' ? null : $filters['status'],
        'from' => $from,
        'to' => $to,
    ]) ?>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
