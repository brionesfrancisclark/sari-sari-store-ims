<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Money;
use App\Services\SalesService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$status = query_string('status');
$type = query_string('type');
$from = query_date('from');
$to = query_date('to');
if ($from !== null && $to !== null && $from > $to) {
    [$from, $to] = [$to, $from];
}
$filters = [
    'q' => mb_substr(query_string('q'), 0, 100),
    'from' => $from,
    'to' => $to,
    'status' => isset(SalesService::STATUSES[$status]) ? $status : 'all',
    'type' => isset(SalesService::TYPES[$type]) ? $type : 'all',
];
$perPage = in_array(query_int('per_page'), SalesService::PAGE_SIZES, true) ? (int) query_int('per_page') : SalesService::PER_PAGE;
$page = query_int('page') ?? 1;
$result = SalesService::search($filters, $page, $perPage);
if ($page > 1 && $result['rows'] === [] && $result['total'] > 0) {
    // A page past the end (an old link, or fewer rows per page now): show the last page instead.
    $page = last_page($result['total'], $perPage);
    $result = SalesService::search($filters, $page, $perPage);
}
$summary = SalesService::summary($filters);
$isFiltered = $filters['q'] !== '' || $from !== null || $to !== null || $filters['status'] !== 'all' || $filters['type'] !== 'all';

$today = date('Y-m-d');
$monday = date('Y-m-d', strtotime('-' . (date('N') - 1) . ' days'));
$quick = [
    'Today' => ['from' => $today, 'to' => $today],
    'This week' => ['from' => $monday, 'to' => $today],
    'This month' => ['from' => date('Y-m-01'), 'to' => $today],
];

$pageTitle = 'Sales history';
$activeNav = 'sales';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<div class="page-head">
    <p class="summary">
        Show:
        <?php foreach ($quick as $label => $range): ?>
            <a href="?<?= e(http_build_query($range)) ?>"><?= e($label) ?></a><span aria-hidden="true"> · </span>
        <?php endforeach; ?>
        Cash &amp; profit by <a href="<?= e(url('reports/sales.php?group=day')) ?>">day</a>,
        <a href="<?= e(url('reports/sales.php?group=week&period=this_month')) ?>">week</a> or
        <a href="<?= e(url('reports/sales.php?group=month&period=this_year')) ?>">month</a>
    </p>
    <a class="btn btn-primary" href="<?= e(url('sales/pos.php')) ?>"><?= icon('cart') ?>New sale</a>
</div>

<form class="filters filters-6" method="get" role="search">
    <?php if ($perPage !== SalesService::PER_PAGE): ?>
        <input type="hidden" name="per_page" value="<?= $perPage ?>">
    <?php endif; ?>
    <div class="field">
        <label for="q">Search</label>
        <input class="input" type="search" id="q" name="q" value="<?= e($filters['q']) ?>" maxlength="100"
               placeholder="Receipt no., customer, product or notes">
    </div>
    <div class="field">
        <label for="type">Type</label>
        <select class="input" id="type" name="type">
            <?php foreach (SalesService::TYPES as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $filters['type'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label for="status">Status</label>
        <select class="input" id="status" name="status">
            <?php foreach (SalesService::STATUSES as $value => $label): ?>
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
        <?php if ($isFiltered): ?>
            <a class="btn btn-link" href="<?= e(url('sales/index.php')) ?>">Clear</a>
        <?php endif; ?>
    </div>
</form>

<div class="stat-grid">
    <div class="stat"><span class="stat-label">Cash sales</span><strong class="stat-value"><?= e(Money::format($summary['cash'])) ?></strong>
        <span class="stat-hint"><?= e(plural($summary['cash_count'], 'sale')) ?> · money received</span></div>
    <div class="stat"><span class="stat-label">Gross profit on cash sales</span><strong class="stat-value"><?= e(Money::format($summary['cash_profit'])) ?></strong>
        <span class="stat-hint">Cost of goods <?= e(Money::format($summary['cash_cost'])) ?></span></div>
    <div class="stat"><span class="stat-label">Utang given</span><strong class="stat-value"><?= e(Money::format($summary['utang'])) ?></strong>
        <span class="stat-hint"><?= e(plural($summary['utang_count'], 'utang', 'utang')) ?> · not cash until paid</span></div>
    <div class="stat"><span class="stat-label">Utang payments</span><strong class="stat-value"><a href="<?= e(url('payments/index.php?' . http_build_query(array_filter(['from' => $from, 'to' => $to])))) ?>">See payments</a></strong>
        <span class="stat-hint">Money received on utang is listed there</span></div>
</div>
<p class="help stat-note">Totals count completed records only<?= $isFiltered ? ' that match the search and filters' : '' ?>. Voided ones are listed but never counted.
    Total cash received (cash sales + utang payments) is in <a href="<?= e(url('reports/sales.php')) ?>">Cash &amp; profit</a>.</p>

<?php if ($result['rows'] === []): ?>
    <?= $isFiltered || $page > 1
        ? empty_state('No sales match', 'Try another receipt number, product or dates.', ['Show all sales', url('sales/index.php')], 'search')
        : empty_state('No sales yet', 'Sales recorded on the New sale screen appear here.', ['Record a sale', url('sales/pos.php')], 'receipt') ?>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Receipt</th>
                    <th scope="col">Date and time</th>
                    <th scope="col">Type</th>
                    <th scope="col" class="hide-sm">Items</th>
                    <th scope="col" class="num">Total</th>
                    <th scope="col" class="num hide-sm">Margin</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($result['rows'] as $sale): ?>
                    <?php
                    $amount = Money::fromDecimal($sale['total_amount']);
                    $isVoided = $sale['status'] === 'voided';
                    $isUtang = $sale['type'] === 'credit';
                    ?>
                    <tr>
                        <td class="nowrap">
                            <a href="<?= e(url('sales/view.php?id=' . (int) $sale['id'])) ?>"><?= e(sale_number((int) $sale['id'], $sale['type'])) ?></a>
                            <?php if ($isVoided): ?><span class="badge badge-muted">Voided</span><?php endif; ?>
                        </td>
                        <td class="nowrap">
                            <?= e(format_datetime($sale['created_at'], 'M j, Y')) ?>
                            <span class="product-meta"><?= e(format_datetime($sale['created_at'], 'g:i A')) ?></span>
                        </td>
                        <td>
                            <?php if ($isUtang): ?>
                                <span class="badge badge-info">Utang</span>
                                <span class="product-meta"><a href="<?= e(url('customers/view.php?id=' . (int) $sale['customer_id'])) ?>"><?= e((string) $sale['customer_name']) ?></a>
                                    <?php if (!$isVoided): ?> · <?= utang_status_badge(App\Services\CustomerService::withUtangStatus($sale)['payment_status']) ?><?php endif; ?></span>
                            <?php else: ?>
                                <span class="badge badge-muted">Cash</span>
                            <?php endif; ?>
                        </td>
                        <td class="hide-sm">
                            <?= e((string) $sale['item_list']) ?>
                            <?php if ($sale['notes'] !== null): ?><span class="product-meta"><?= e($sale['notes']) ?></span><?php endif; ?>
                        </td>
                        <td class="num<?= $isVoided ? ' muted strike' : '' ?>"><?= e(Money::format($amount)) ?>
                            <span class="product-meta"><?= e(plural((int) $sale['units'], 'item')) ?></span></td>
                        <td class="num hide-sm<?= $isVoided ? ' muted strike' : '' ?>"><?= e(Money::format($amount - Money::fromDecimal($sale['total_cost']))) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= pagination($page, $perPage, $result['total'], [
        'q' => $filters['q'],
        'status' => $filters['status'] === 'all' ? null : $filters['status'],
        'type' => $filters['type'] === 'all' ? null : $filters['type'],
        'from' => $from,
        'to' => $to,
        'per_page' => $perPage === SalesService::PER_PAGE ? null : $perPage,
    ], SalesService::PAGE_SIZES) ?>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
