<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Money;
use App\Core\Period;
use App\Services\BackupService;
use App\Services\CustomerService;
use App\Services\InventoryService;
use App\Services\ProductService;
use App\Services\ReportService;

require __DIR__ . '/app/bootstrap.php';

Auth::requireLogin();

// Every figure on this page is read from the records each time it opens; nothing is estimated.
$periods = ['today', 'this_week', 'this_month', 'custom'];
$period = Period::fromQuery('this_month', $periods);
$from = (string) $period->from;
$to = (string) $period->to;
$today = date('Y-m-d');
$periodName = $period->preset === 'custom' ? $period->label() : Period::PRESETS[$period->preset];
$periodQuery = http_build_query($period->query());

// Summary cards: stock as it is now; money received today, this month and in the chosen period.
// Sales are cash basis: cash sales plus utang payments (see ReportService::cashTotals()).
$counts = ProductService::stockSummary();
$inventory = ReportService::inventoryNow();
$cashToday = ReportService::cashTotals($today, $today);
$weekStart = (new DateTimeImmutable($today))->modify('-' . ((int) date('N') - 1) . ' days')->format('Y-m-d');
$cashWeek = ReportService::cashTotals($weekStart, $today);
$cashMonth = ReportService::cashTotals(date('Y-m-01'), $today);
$cashPeriod = ReportService::cashTotals($from, $to);
$utangStats = CustomerService::stats();
$flowPeriod = ReportService::capitalFlow($from, $to);   // stock bought in the period, for the puhunan card

// Recent activity, newest first: money transactions and stock movements, from the records as they are now.
$recent = ReportService::recentTransactions(8);
$movements = array_slice(InventoryService::history(['product' => null, 'type' => null, 'from' => null, 'to' => null], 1)['rows'], 0, 8);

// Daily chart: the period's days up to today, at least 7 (days before the period are greyed) and at most 62.
$chartEnd = $to > $today && $from <= $today ? $today : $to;
$periodDays = (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($chartEnd))->days + 1;
$chartDays = max(7, min(62, $periodDays));
$chartStart = (new DateTimeImmutable($chartEnd))->modify('-' . ($chartDays - 1) . ' days')->format('Y-m-d');
$daily = ReportService::dailyCash($chartStart, $chartEnd);
$monthly = ReportService::monthlyCash($chartEnd);

$bestSellers = ReportService::productSales($from, $to, 'units', 10);
$fastMoving = ReportService::productSales($from, $to, 'frequency', 5);
$slowMoving = ReportService::slowMoving($from, $to, 5);
$categories = ReportService::salesByCategory($from, $to);
$alerts = ReportService::stockAlerts();

$money = static fn (int $centavos): string => Money::format($centavos);
$tipLines = static fn (array $row): array => $row['received'] === 0
    ? ['No money received']
    : ['Cash received ' . $money($row['received']), 'Cash sales ' . $money($row['cash_sales']),
        ...($row['refunds'] > 0 ? ['Refunds −' . $money($row['refunds'])] : []),
        'Utang payments ' . $money($row['payments']), 'Gross profit ' . $money($row['gross'])];

$dailyPoints = [];
$bestDay = null;
foreach ($daily as $row) {
    $inPeriod = $row['period_start'] >= $from;
    $dailyPoints[] = [
        'date' => $row['period_start'],
        'value' => max(0, $row['received']),   // a day of only refunds draws no bar (its tip shows the figure)
        'muted' => !$inPeriod,
        'tip' => array_merge([format_datetime($row['period_start'], 'D, M j, Y')], $tipLines($row)),
    ];
    if ($inPeriod && $row['received'] > 0 && ($bestDay === null || $row['received'] > $bestDay['received'])) {
        $bestDay = $row;
    }
}
$hasEarlierDays = $chartStart < $from;
$dailyTotal = array_sum(array_column($daily, 'received'));

$monthlyPoints = [];
$bestMonth = null;
foreach ($monthly as $row) {
    $isCurrent = substr($row['period_start'], 0, 7) === substr($today, 0, 7);
    $monthlyPoints[] = [
        'date' => $row['period_start'],
        'value' => max(0, $row['received']),   // a day of only refunds draws no bar (its tip shows the figure)
        'tip' => array_merge([format_datetime($row['period_start'], 'F Y') . ($isCurrent ? ' (so far)' : '')], $tipLines($row)),
    ];
    if ($row['received'] > 0 && ($bestMonth === null || $row['received'] > $bestMonth['received'])) {
        $bestMonth = $row;
    }
}
$monthlyTotal = array_sum(array_column($monthly, 'received'));

$bestRows = array_map(static fn (array $p): array => [
    'name' => $p['name'],
    'href' => url('products/view.php?id=' . $p['id']),
    'value' => $p['units'],
    'figure' => number_format($p['units']) . ' ' . $p['unit'],
    'tip' => [$p['name'], 'Value sold ' . $money($p['sales']), 'Margin ' . $money($p['profit']),
        'In ' . plural($p['transactions'], 'sale'), 'In stock now: ' . number_format($p['stock_qty'])],
], $bestSellers);

$categorySales = array_sum(array_column($categories, 'sales'));
$categoryRows = array_map(static fn (array $c): array => [
    'name' => $c['name'],
    'href' => url('products/index.php?category=' . $c['id']),
    'value' => $c['sales'],
    'figure' => $money($c['sales']) . ($categorySales > 0 ? ' · ' . number_format($c['sales'] / $categorySales * 100, 1) . '%' : ''),
    'tip' => [$c['name'], 'Value sold ' . $money($c['sales']), 'Margin ' . $money($c['profit']), number_format($c['units']) . ' units sold'],
], $categories);

// The daily backup, if none was made in the last day (by Task Scheduler or an earlier visit).
$autoBackup = BackupService::autoBackupIfDue();
$backupHealth = BackupService::health();

$monthRange = date('j') === '1' ? date('M j') : date('M 1 – j');
$alertsLink = url('reports/inventory.php');

$pageTitle = 'Dashboard';
$activeNav = 'dashboard';
$pageScripts = ['js/charts.js', 'js/dashboard.js'];
require APP_ROOT . '/app/Views/layout/header.php';
?>
<?php if ($autoBackup !== null): ?>
    <div class="alert alert-info" role="status">A backup was made automatically (<?= e(basename($autoBackup)) ?>). <a href="<?= e(url('account/backups.php')) ?>">Backups</a></div>
<?php endif; ?>
<?php if ($backupHealth['level'] !== 'ok'): ?>
    <div class="alert alert-<?= $backupHealth['level'] === 'warning' ? 'warning' : 'error' ?>" role="alert">
        <strong>Backup:</strong> <?= e($backupHealth['message']) ?> <a href="<?= e(url('account/backups.php')) ?>">Make a backup now</a>
    </div>
<?php endif; ?>
<div class="dash-bar">
    <h2 class="report-title"><?= e($period->preset === 'custom' ? 'Custom dates' : $periodName) ?> · <?= e($period->label()) ?></h2>
    <?= period_chips($period, $periods) ?>
</div>
<p class="refresh-bar no-print" data-refresh data-refresh-seconds="120">
    <span>Figures as of <strong><time datetime="<?= e(date('c')) ?>"><?= e(date('g:i A')) ?></time></strong> · they refresh by themselves every 2 minutes</span>
    <a class="btn btn-secondary btn-sm" href="<?= e(url('index.php?' . $periodQuery)) ?>" data-refresh-now><?= icon('history') ?>Refresh</a>
</p>

<?php if ($counts['active'] + $counts['archived'] === 0): ?>
    <div class="note">
        <p><strong>Welcome!</strong> Start by <a href="<?= e(url('products/form.php')) ?>">adding your products</a> with their opening stock.
            Then record sales on the <a href="<?= e(url('sales/pos.php')) ?>">New sale</a> screen, and this page fills in.</p>
    </div>
<?php endif; ?>

<?php if (!Auth::hasRecoveryCode()): ?>
    <div class="alert alert-warning">You have no recovery code yet, so a forgotten password could only be reset on the store computer.
        <a href="<?= e(url('account/index.php#recovery')) ?>">Create one now</a>.</div>
<?php endif; ?>

<div class="stat-grid stat-grid-dash">
    <div class="stat stat-highlight"><span class="stat-label">Today’s sales</span>
        <strong class="stat-value"><?= e($money($cashToday['received'])) ?></strong>
        <span class="stat-hint"><?= $cashToday['received'] !== 0
            ? e($money($cashToday['cash_sales'])) . ' cash sales + ' . e($money($cashToday['payments'])) . ' utang paid'
                . ($cashToday['refunds'] > 0 ? ' − ' . e($money($cashToday['refunds'])) . ' refunds' : '')
            : 'No money received yet today' ?></span></div>
    <div class="stat"><span class="stat-label">This week’s sales</span>
        <strong class="stat-value"><?= e($money($cashWeek['received'])) ?></strong>
        <span class="stat-hint"><?= e(format_datetime($weekStart, 'M j')) ?> – today · cash received</span></div>
    <div class="stat"><span class="stat-label">Monthly sales</span>
        <strong class="stat-value"><?= e($money($cashMonth['received'])) ?></strong>
        <span class="stat-hint"><?= e($monthRange) ?> · <?= e($money($cashMonth['payments'])) ?> of it utang payments</span></div>
    <div class="stat stat-highlight"><span class="stat-label">Net profit (kita) · <?= e($periodName) ?></span>
        <strong class="stat-value<?= $cashPeriod['net'] < 0 ? ' text-danger' : '' ?>"><?= e($money($cashPeriod['net'])) ?></strong>
        <span class="stat-hint">Gross profit − <?= e($money($cashPeriod['expenses'])) ?> expenses recorded</span></div>
    <div class="stat"><span class="stat-label">Gross profit · <?= e($periodName) ?></span>
        <strong class="stat-value"><?= e($money($cashPeriod['gross'])) ?></strong>
        <span class="stat-hint"><?= e($money($cashPeriod['received'])) ?> received − <?= e($money($cashPeriod['cogs'])) ?> cost</span></div>
    <div class="stat<?= $utangStats['receivables'] > 0 ? ' stat-warning' : '' ?>"><span class="stat-label">Utang to collect</span>
        <strong class="stat-value"><?= e($money($utangStats['receivables'])) ?></strong>
        <span class="stat-hint">Owed by <?= e(plural($utangStats['owing'], 'customer')) ?> · <a href="<?= e(url('utang/index.php')) ?>">See utang</a></span></div>
    <div class="stat"><span class="stat-label">Payments collected · <?= e($periodName) ?></span>
        <strong class="stat-value"><?= e($money($cashPeriod['payments'])) ?></strong>
        <span class="stat-hint"><?= e(plural($cashPeriod['payment_count'], 'utang payment')) ?> · <a href="<?= e(url('payments/index.php')) ?>">See payments</a></span></div>
    <div class="stat"><span class="stat-label">Capital (puhunan) on the shelves</span>
        <strong class="stat-value"><?= e($money($inventory['value'])) ?></strong>
        <span class="stat-hint">Stock at cost · <?= e($money($flowPeriod['opening'] + $flowPeriod['purchases'])) ?> bought <?= $period->preset === 'today' ? 'today' : 'in the period' ?></span></div>
    <div class="stat<?= $counts['low'] > 0 ? ' stat-warning' : '' ?>">
        <span class="stat-label"><?= $counts['low'] > 0 ? icon('alert', 'icon icon-sm') : '' ?>Low stock</span>
        <strong class="stat-value"><?= number_format($counts['low']) ?></strong>
        <span class="stat-hint">At or below their minimum<?php if ($counts['low'] > 0): ?> · <a href="<?= e($alertsLink) ?>#low">See list</a><?php endif; ?></span></div>
    <div class="stat<?= $counts['out'] > 0 ? ' stat-danger' : '' ?>">
        <span class="stat-label"><?= $counts['out'] > 0 ? icon('alert', 'icon icon-sm') : '' ?>Out of stock</span>
        <strong class="stat-value"><?= number_format($counts['out']) ?></strong>
        <span class="stat-hint">None left<?php if ($counts['out'] > 0): ?> · <a href="<?= e($alertsLink) ?>#out">See list</a><?php endif; ?></span></div>
    <div class="stat"><span class="stat-label">Total products</span>
        <strong class="stat-value"><?= number_format($counts['active']) ?></strong>
        <span class="stat-hint">Active products<?= $counts['archived'] > 0 ? ' · ' . number_format($counts['archived']) . ' archived' : '' ?></span></div>
    <div class="stat"><span class="stat-label">Inventory quantity</span>
        <strong class="stat-value"><?= number_format($inventory['units']) ?></strong>
        <span class="stat-hint">Units in stock, all products</span></div>
</div>
<p class="stat-note muted">Sales count money actually received: cash sales and utang payments, less refunds. Goods taken on utang count only when they are paid.
    Gross profit = cash received − the purchase cost of what it paid for; net profit (kita) = gross profit − the expenses recorded.
    Details: <a href="<?= e(url('reports/sales.php?' . $periodQuery)) ?>">Cash &amp; profit</a>.</p>

<div class="utang-strip">
    <span><?= icon('notebook') ?><strong><?= e($money($utangStats['receivables'])) ?></strong> utang to collect
        from <?= e(plural($utangStats['owing'], 'customer')) ?></span>
    <span class="utang-strip-actions">
        <a class="btn btn-secondary btn-sm" href="<?= e(url('utang/new.php')) ?>">Record utang</a>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('payments/new.php')) ?>">Collect payment</a>
        <a class="btn btn-link btn-sm" href="<?= e(url('utang/index.php')) ?>">Utang overview</a>
    </span>
</div>

<h2 class="section-title">Recent activity <span class="muted section-note">latest first</span></h2>
<div class="dash-grid">
    <section class="card card-flush" aria-labelledby="recent-title">
        <div class="card-pad chart-head">
            <h3 class="card-title" id="recent-title">Recent transactions</h3>
            <a href="<?= e(url('sales/index.php')) ?>">Sales history</a>
        </div>
        <?php if ($recent === []): ?>
            <p class="empty-state">No sales, utang or payments yet.</p>
        <?php else: ?>
            <ul class="activity-list">
                <?php foreach ($recent as $t): ?>
                    <?= activity_transaction($t) ?>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <section class="card card-flush" aria-labelledby="moves-title">
        <div class="card-pad chart-head">
            <h3 class="card-title" id="moves-title">Recent stock movements</h3>
            <a href="<?= e(url('inventory/movements.php')) ?>">Stock history</a>
        </div>
        <?php if ($movements === []): ?>
            <p class="empty-state">No stock movements yet.</p>
        <?php else: ?>
            <ul class="activity-list">
                <?php foreach ($movements as $m): ?>
                    <?= activity_movement($m) ?>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>

<h2 class="section-title">Sales</h2>
<div class="dash-grid">
    <section class="card chart-card" aria-labelledby="daily-title">
        <div class="chart-head">
            <h3 class="card-title" id="daily-title">Daily sales <span class="muted section-note">cash received</span></h3>
            <span class="muted"><?= e(format_datetime($chartStart, 'M j')) ?> – <?= e(format_datetime($chartEnd, 'M j, Y')) ?></span>
        </div>
        <?php if ($dailyTotal === 0): ?>
            <p class="chart-empty">No money received on these days.</p>
        <?php else: ?>
            <p class="chart-summary">
                <?php if ($bestDay !== null): ?>Best day: <strong><?= e(format_datetime($bestDay['period_start'], 'D, M j')) ?></strong>, <?= e($money($bestDay['received'])) ?><?php else: ?>No money received in the selected period<?php endif; ?>
                <?php if ($periodDays > $chartDays): ?> · showing the last <?= $chartDays ?> days of the period<?php endif; ?>
            </p>
            <?= column_chart($dailyPoints, 'day', 'Cash received per day') ?>
            <?php if ($hasEarlierDays): ?>
                <p class="chart-legend"><span class="swatch swatch-muted" aria-hidden="true"></span>Grey: days before the selected period, for comparison</p>
            <?php endif; ?>
            <details class="chart-table">
                <summary>Show as a table</summary>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th scope="col">Day</th><th scope="col" class="num">Cash sales</th><th scope="col" class="num">Utang payments</th><th scope="col" class="num">Cash received</th><th scope="col" class="num">Gross profit</th></tr></thead>
                        <tbody>
                            <?php foreach (array_reverse($daily) as $row): ?>
                                <tr><td class="nowrap"><?= e(format_datetime($row['period_start'], 'D, M j, Y')) ?></td>
                                    <td class="num"><?= e($money($row['cash_sales'])) ?></td>
                                    <td class="num"><?= e($money($row['payments'])) ?></td>
                                    <td class="num"><?= e($money($row['received'])) ?></td>
                                    <td class="num"><?= e($money($row['gross'])) ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
        <?php endif; ?>
    </section>

    <section class="card chart-card" aria-labelledby="monthly-title">
        <div class="chart-head">
            <h3 class="card-title" id="monthly-title">Monthly sales <span class="muted section-note">cash received</span></h3>
            <span class="muted"><?= e(format_datetime($monthly[0]['period_start'], 'M Y')) ?> – <?= e(format_datetime($monthly[count($monthly) - 1]['period_start'], 'M Y')) ?></span>
        </div>
        <?php if ($monthlyTotal === 0): ?>
            <p class="chart-empty">No money received in these 12 months.</p>
        <?php else: ?>
            <p class="chart-summary">12-month total: <strong><?= e($money($monthlyTotal)) ?></strong>
                · Best month: <strong><?= e(format_datetime($bestMonth['period_start'], 'M Y')) ?></strong>, <?= e($money($bestMonth['received'])) ?></p>
            <?= column_chart($monthlyPoints, 'month', 'Cash received per month') ?>
            <details class="chart-table">
                <summary>Show as a table</summary>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th scope="col">Month</th><th scope="col" class="num">Cash sales</th><th scope="col" class="num">Utang payments</th><th scope="col" class="num">Cash received</th><th scope="col" class="num">Gross profit</th></tr></thead>
                        <tbody>
                            <?php foreach (array_reverse($monthly) as $row): ?>
                                <tr><td class="nowrap"><?= e(format_datetime($row['period_start'], 'F Y')) ?></td>
                                    <td class="num"><?= e($money($row['cash_sales'])) ?></td>
                                    <td class="num"><?= e($money($row['payments'])) ?></td>
                                    <td class="num"><?= e($money($row['received'])) ?></td>
                                    <td class="num"><?= e($money($row['gross'])) ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
        <?php endif; ?>
    </section>

    <section class="card chart-card" aria-labelledby="best-title">
        <div class="chart-head">
            <h3 class="card-title" id="best-title">Best-selling products</h3>
            <a href="<?= e(url('reports/products.php?' . $periodQuery . '&rank=units')) ?>">See all</a>
        </div>
        <p class="chart-summary">Most units sold, cash and utang · <?= e($period->label()) ?></p>
        <?php if ($bestRows === []): ?>
            <p class="chart-empty">No completed sales in this period.</p>
        <?php else: ?>
            <?= bar_list($bestRows, 'Best-selling products, most units sold first', true) ?>
        <?php endif; ?>
    </section>

    <section class="card chart-card" aria-labelledby="category-title">
        <div class="chart-head">
            <h3 class="card-title" id="category-title">Sales by category</h3>
        </div>
        <p class="chart-summary">Share of <?= e($money($categorySales)) ?> sold, cash and utang · <?= e($period->label()) ?></p>
        <?php if ($categorySales === 0): ?>
            <p class="chart-empty">No completed sales in this period.</p>
        <?php else: ?>
            <?= bar_list($categoryRows, 'Sales by category, highest first') ?>
            <p class="chart-legend">Each product counts under the category it is in now.</p>
        <?php endif; ?>
    </section>
</div>

<h2 class="section-title">Products · <?= e($period->label()) ?></h2>
<div class="dash-grid">
    <section class="card card-flush" aria-labelledby="fast-title">
        <div class="card-pad chart-head">
            <div>
                <h3 class="card-title" id="fast-title">Fast-moving products</h3>
                <p class="section-help muted">Bought most often: in the most sales</p>
            </div>
            <a href="<?= e(url('reports/products.php?' . $periodQuery . '&rank=frequency')) ?>">See all</a>
        </div>
        <?php if ($fastMoving === []): ?>
            <p class="empty-state">No completed sales in this period.</p>
        <?php else: ?>
            <div class="table-wrap table-wrap-flush">
                <table class="table">
                    <thead><tr><th scope="col">Product</th><th scope="col" class="num">Sold in</th><th scope="col" class="num hide-sm">Per day</th><th scope="col" class="num">Stock lasts</th></tr></thead>
                    <tbody>
                        <?php foreach ($fastMoving as $p): ?>
                            <tr>
                                <td><a href="<?= e(url('products/view.php?id=' . $p['id'])) ?>"><?= e($p['name']) ?></a>
                                    <span class="product-meta"><?= number_format($p['units']) ?> <?= e($p['unit']) ?> sold</span></td>
                                <td class="num"><?= e(plural($p['transactions'], 'sale')) ?></td>
                                <td class="num hide-sm"><?= e(per_day_text($p['per_day'])) ?></td>
                                <td class="num"><?= e(lasts_text($p['lasts_days'], $p['stock_qty'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="card card-flush" aria-labelledby="slow-title">
        <div class="card-pad chart-head">
            <div>
                <h3 class="card-title" id="slow-title">Slow-moving products</h3>
                <p class="section-help muted">In stock but sold the least</p>
            </div>
            <a href="<?= e(url('reports/products.php?' . $periodQuery . '&rank=slow')) ?>">See all</a>
        </div>
        <?php if ($slowMoving === []): ?>
            <p class="empty-state">No products in stock.</p>
        <?php else: ?>
            <div class="table-wrap table-wrap-flush">
                <table class="table">
                    <thead><tr><th scope="col">Product</th><th scope="col" class="num">Sold</th><th scope="col" class="hide-sm">Last sold</th><th scope="col" class="num">In stock</th></tr></thead>
                    <tbody>
                        <?php foreach ($slowMoving as $p): ?>
                            <tr>
                                <td><a href="<?= e(url('products/view.php?id=' . $p['id'])) ?>"><?= e($p['name']) ?></a>
                                    <span class="product-meta"><?= e($p['category_name']) ?></span></td>
                                <td class="num"><?= number_format($p['units']) ?></td>
                                <td class="nowrap hide-sm"><?= $p['last_sold'] === null ? '<span class="muted">Never</span>' : e(format_datetime($p['last_sold'], 'M j, Y')) ?></td>
                                <td class="num"><?= number_format($p['stock_qty']) ?> <span class="muted"><?= e($p['unit']) ?></span>
                                    <span class="product-meta"><?= e($money($p['stock_value'])) ?> at cost</span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<h2 class="section-title">Stock alerts <span class="muted section-note">as of now</span></h2>
<div class="dash-grid">
    <?php foreach ([['low', 'Low stock', 'More than 0 left but at or below the minimum'], ['out', 'Out of stock', 'Nothing left to sell']] as [$key, $title, $help]): ?>
        <?php $rows = $alerts[$key]; ?>
        <section class="card card-flush" aria-labelledby="<?= $key ?>-title">
            <div class="card-pad chart-head">
                <div>
                    <h3 class="card-title" id="<?= $key ?>-title"><?= e($title) ?> <span class="badge <?= $key === 'out' ? 'badge-danger' : 'badge-warning' ?>"><?= count($rows) ?></span></h3>
                    <p class="section-help muted"><?= e($help) ?></p>
                </div>
                <?php if ($rows !== []): ?><a href="<?= e($alertsLink) ?>#<?= $key ?>">Restock list</a><?php endif; ?>
            </div>
            <?php if ($rows === []): ?>
                <p class="empty-state">None right now.</p>
            <?php else: ?>
                <div class="table-wrap table-wrap-flush">
                    <table class="table">
                        <thead><tr><th scope="col">Product</th>
                            <?php if ($key === 'low'): ?><th scope="col" class="num">Left</th><th scope="col" class="num">Minimum</th>
                            <?php else: ?><th scope="col" class="num">Sold, <?= ReportService::RECENT_DAYS ?> days</th><?php endif; ?>
                            <th scope="col" class="row-actions"><span class="sr-only">Actions</span></th></tr></thead>
                        <tbody>
                            <?php foreach (array_slice($rows, 0, 5) as $p): ?>
                                <tr>
                                    <td><a href="<?= e(url('products/view.php?id=' . $p['id'])) ?>"><?= e($p['name']) ?></a>
                                        <span class="product-meta"><?= $key === 'low' ? e(lasts_text($p['lasts_days'], $p['stock_qty'])) : e($p['category_name']) ?></span></td>
                                    <?php if ($key === 'low'): ?>
                                        <td class="num"><strong><?= number_format($p['stock_qty']) ?></strong></td>
                                        <td class="num"><?= number_format($p['reorder_level']) ?></td>
                                    <?php else: ?>
                                        <td class="num"><?= number_format($p['units']) ?></td>
                                    <?php endif; ?>
                                    <td class="row-actions"><a class="btn btn-secondary btn-sm" href="<?= e(url('restocks/new.php?product=' . $p['id'])) ?>">Stock in</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (count($rows) > 5): ?>
                    <p class="card-pad card-more"><a href="<?= e($alertsLink) ?>#<?= $key ?>">See all <?= count($rows) ?></a></p>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</div>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
