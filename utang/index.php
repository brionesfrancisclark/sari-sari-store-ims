<?php

declare(strict_types=1);

// Utang overview: who owes, how much in all, payments collected, and every utang with its status.

use App\Core\Auth;
use App\Core\Money;
use App\Services\CustomerService;
use App\Services\ReportService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$status = query_string('status');
$sort = query_string('sort');
$from = query_date('from');
$to = query_date('to');
if ($from !== null && $to !== null && $from > $to) {
    [$from, $to] = [$to, $from];
}
$filters = [
    'q' => mb_substr(query_string('q'), 0, 100),
    'status' => isset(CustomerService::UTANG_STATUSES[$status]) ? $status : 'open',
    'sort' => isset(CustomerService::UTANG_SORTS[$sort]) ? $sort : 'newest',
    'from' => $from,
    'to' => $to,
];
$isFiltered = $filters['q'] !== '' || $filters['status'] !== 'open' || $from !== null || $to !== null || $filters['sort'] !== 'newest';
$page = query_int('page') ?? 1;
$result = CustomerService::utangSearch($filters, $page);
$stats = CustomerService::stats();
$counts = CustomerService::utangCounts();
$month = ReportService::cashTotals(date('Y-m-01'), date('Y-m-d'));
$top = CustomerService::search(['q' => '', 'status' => 'owing', 'sort' => 'balance'], 1)['rows'];
$top = array_slice($top, 0, 8);
$topRows = array_map(static fn (array $c): array => [
    'name' => $c['name'],
    'href' => url('customers/view.php?id=' . (int) $c['id']),
    'value' => $c['balance'],
    'figure' => Money::format($c['balance']),
    'tip' => [$c['name'], 'Borrowed ' . Money::format($c['borrowed']), 'Paid ' . Money::format($c['paid']),
        'Latest activity ' . format_datetime($c['last_activity'], 'M j, Y')],
], $top);

$pageTitle = 'Utang overview';
$activeNav = 'utang';
$pageScripts = ['js/charts.js'];
require APP_ROOT . '/app/Views/layout/header.php';
?>
<div class="page-head">
    <p class="summary">Goods taken now, paid later. Money counts as sales only when it is paid.</p>
    <div class="actions">
        <a class="btn btn-secondary" href="<?= e(url('utang/new.php')) ?>"><?= icon('notebook') ?>Record utang</a>
        <a class="btn btn-primary" href="<?= e(url('payments/new.php')) ?>"><?= icon('cash') ?>Collect payment</a>
    </div>
</div>

<div class="stat-grid">
    <div class="stat stat-highlight"><span class="stat-label">Total receivables</span>
        <strong class="stat-value"><?= e(Money::format($stats['receivables'])) ?></strong>
        <span class="stat-hint">Utang still to be collected</span></div>
    <div class="stat"><span class="stat-label">Customers with a balance</span>
        <strong class="stat-value"><?= number_format($stats['owing']) ?></strong>
        <span class="stat-hint">of <?= e(plural($stats['customers'], 'registered customer')) ?> ·
            <a href="<?= e(url('customers/index.php?status=paid')) ?>"><?= number_format($stats['paid_up']) ?> paid up</a></span></div>
    <div class="stat"><span class="stat-label">Payments collected</span>
        <strong class="stat-value"><?= e(Money::format($stats['payments'])) ?></strong>
        <span class="stat-hint">All time · <?= e(Money::format($month['payments'])) ?> this month</span></div>
    <div class="stat"><span class="stat-label">Utang transactions</span>
        <strong class="stat-value"><?= number_format($counts['unpaid'] + $counts['partial'] + $counts['paid']) ?></strong>
        <span class="stat-hint">
            <a href="?status=unpaid"><?= number_format($counts['unpaid']) ?> unpaid</a> ·
            <a href="?status=partial"><?= number_format($counts['partial']) ?> partly paid</a> ·
            <a href="?status=paid"><?= number_format($counts['paid']) ?> paid</a></span></div>
</div>

<div class="dash-grid">
    <section class="card chart-card" aria-labelledby="top-title">
        <div class="chart-head">
            <h2 class="card-title" id="top-title">Highest balances</h2>
            <a href="<?= e(url('customers/index.php?status=owing&sort=balance')) ?>">See all</a>
        </div>
        <?php if ($topRows === []): ?>
            <p class="chart-empty">Nobody owes anything right now.</p>
        <?php else: ?>
            <?= bar_list($topRows, 'Customers with the highest balances', true) ?>
        <?php endif; ?>
    </section>
    <section class="card chart-card" aria-labelledby="how-title">
        <h2 class="card-title" id="how-title">How utang is counted</h2>
        <ul class="plain-list">
            <li><strong>Utang given</strong> takes the items out of stock and adds to the customer’s balance. It is not cash yet.</li>
            <li><strong>A payment</strong> is cash received when it is recorded, and lowers the balance. Customers may pay part of it.</li>
            <li>A customer can take more on utang while still owing; every item stays in one ledger on their page.</li>
            <li>This month: <?= e(Money::format($month['utang'])) ?> given on utang, <?= e(Money::format($month['payments'])) ?> collected.</li>
        </ul>
    </section>
</div>

<h2 class="section-title">Utang transactions</h2>
<form class="filters filters-6" method="get" role="search">
    <div class="field">
        <label for="q">Search</label>
        <input class="input" type="search" id="q" name="q" value="<?= e($filters['q']) ?>" maxlength="100" placeholder="Customer or U-number">
    </div>
    <div class="field">
        <label for="status">Show</label>
        <select class="input" id="status" name="status">
            <?php foreach (CustomerService::UTANG_STATUSES as $value => $label): ?>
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
    <div class="field">
        <label for="sort">Sort by</label>
        <select class="input" id="sort" name="sort">
            <?php foreach (CustomerService::UTANG_SORTS as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $filters['sort'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="filters-actions">
        <button class="btn btn-secondary" type="submit"><?= icon('search') ?>Show</button>
        <?php if ($isFiltered): ?><a class="btn btn-link" href="<?= e(url('utang/index.php')) ?>">Clear</a><?php endif; ?>
    </div>
</form>

<?php if ($result['rows'] === []): ?>
    <?= $isFiltered || $page > 1
        ? empty_state('No utang match', 'Try another name, status or dates.', ['Show unpaid utang', url('utang/index.php')], 'search')
        : empty_state('No unpaid utang', 'Every utang has been paid, or none was recorded yet.', ['Record utang', url('utang/new.php')], 'notebook') ?>
<?php else: ?>
    <p class="summary"><?= e(plural($result['total'], 'utang', 'utang')) ?> · <?= e(Money::format($result['remaining'])) ?> still to collect on these</p>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Utang</th>
                    <th scope="col">Customer</th>
                    <th scope="col" class="hide-sm">Date</th>
                    <th scope="col" class="num">Amount</th>
                    <th scope="col" class="num hide-sm">Paid</th>
                    <th scope="col" class="num">Balance</th>
                    <th scope="col">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($result['rows'] as $u): ?>
                    <tr<?= $u['payment_status'] === 'voided' ? ' class="is-voided"' : '' ?>>
                        <td class="nowrap"><a href="<?= e(url('sales/view.php?id=' . (int) $u['id'])) ?>"><?= e(sale_number((int) $u['id'], 'credit')) ?></a>
                            <span class="product-meta show-sm"><?= e(format_datetime($u['created_at'], 'M j, Y')) ?></span></td>
                        <td><a href="<?= e(url('customers/view.php?id=' . (int) $u['customer_id'])) ?>"><?= e($u['customer_name']) ?></a>
                            <span class="product-meta hide-sm"><?= e((string) $u['item_list']) ?></span></td>
                        <td class="nowrap hide-sm"><?= e(format_datetime($u['created_at'], 'M j, Y g:i A')) ?></td>
                        <td class="num"><?= e(Money::format(Money::fromDecimal($u['total_amount']))) ?></td>
                        <td class="num hide-sm"><?= e(Money::format($u['paid'])) ?></td>
                        <td class="num"><strong><?= e(Money::format($u['remaining'])) ?></strong></td>
                        <td><?= utang_status_badge($u['payment_status']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= pagination($page, CustomerService::PER_PAGE, $result['total'], [
        'q' => $filters['q'],
        'status' => $filters['status'] === 'open' ? null : $filters['status'],
        'sort' => $filters['sort'] === 'newest' ? null : $filters['sort'],
        'from' => $from,
        'to' => $to,
    ]) ?>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
