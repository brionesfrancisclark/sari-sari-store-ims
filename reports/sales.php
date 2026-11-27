<?php

declare(strict_types=1);

// Cash & profit (cash basis): only money actually received counts as sales. See
// ReportService::cashTotals() for the formulas. Utang given, receivables, inventory value and
// stock purchases are shown beside it, apart, so nothing is counted twice.

use App\Core\Auth;
use App\Core\Money;
use App\Core\Period;
use App\Services\ExpenseService;
use App\Services\InventoryService;
use App\Services\ReportService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$period = Period::fromQuery('this_month');
$from = $period->from ?? ReportService::BEGINNING;
$to = $period->to ?? date('Y-m-d');
$group = query_string('group');
if (!isset(ReportService::GROUPS[$group])) {
    $days = $period->days();
    $group = $days === null || $days > 92 ? 'month' : ($days > 31 ? 'week' : 'day');
}

$t = ReportService::cashTotals($from, $to);
$rows = ReportService::cashByPeriod($from, $to, $group);
$endsToday = $to >= date('Y-m-d');
$receivables = ReportService::receivables($endsToday ? null : $to);
$inventory = ReportService::inventoryNow();
$flow = ReportService::capitalFlow($period->from, $period->to);
$losses = ReportService::stockLosses($from, $to);
$expenses = ExpenseService::byCategory($from, $to);
$margin = $t['received'] > 0 ? $t['gross'] / $t['received'] * 100 : null;
$money = static fn (int $c): string => Money::format($c);

$periodLabel = static function (string $start) use ($group): string {
    $date = new DateTimeImmutable($start);
    return match ($group) {
        'week' => $date->format('M j') . ' – ' . $date->modify('+6 days')->format('M j, Y'),
        'month' => $date->format('F Y'),
        default => $date->format('D, M j, Y'),
    };
};

$pageTitle = 'Cash & profit';
$activeNav = 'report-sales';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<h2 class="report-title">Cash &amp; profit · <?= e($period->label()) ?></h2>
<?= period_picker($period, ['group' => ['Rows per', ['day' => 'Day', 'week' => 'Week', 'month' => 'Month'], $group]]) ?>

<h3 class="section-title">Money received</h3>
<div class="stat-grid<?= $t['refunds'] > 0 ? '' : ' stat-grid-3' ?>">
    <div class="stat"><span class="stat-label">Cash sales collected</span><strong class="stat-value"><?= e($money($t['cash_sales'])) ?></strong>
        <span class="stat-hint"><?= e(plural($t['cash_count'], 'cash sale')) ?></span></div>
    <div class="stat"><span class="stat-label">Utang payments collected</span><strong class="stat-value"><?= e($money($t['payments'])) ?></strong>
        <span class="stat-hint"><?= e(plural($t['payment_count'], 'payment')) ?></span></div>
    <?php if ($t['refunds'] > 0): ?>
        <div class="stat"><span class="stat-label">Refunds for returns</span><strong class="stat-value">−<?= e($money($t['refunds'])) ?></strong>
            <span class="stat-hint"><?= e(plural($t['refund_count'], 'cash refund')) ?></span></div>
    <?php endif; ?>
    <div class="stat stat-highlight"><span class="stat-label">Total cash received</span><strong class="stat-value"><?= e($money($t['received'])) ?></strong>
        <span class="stat-hint">Cash sales + utang payments<?= $t['refunds'] > 0 ? ' − refunds' : '' ?> = collected revenue</span></div>
</div>

<h3 class="section-title">Profit on that money</h3>
<div class="stat-grid">
    <div class="stat"><span class="stat-label">Cost of goods sold</span><strong class="stat-value"><?= e($money($t['cogs'])) ?></strong>
        <span class="stat-hint">Purchase cost of what the money paid for</span></div>
    <div class="stat"><span class="stat-label">Gross profit</span><strong class="stat-value"><?= e($money($t['gross'])) ?></strong>
        <span class="stat-hint"><?= $margin === null ? 'No money received' : e(number_format($margin, 1)) . '% of cash received' ?></span></div>
    <div class="stat"><span class="stat-label">Operating expenses</span><strong class="stat-value"><?= e($money($t['expenses'])) ?></strong>
        <span class="stat-hint"><a href="<?= e(url('expenses/index.php?' . http_build_query(['from' => $from, 'to' => $to]))) ?>">Recorded expenses</a></span></div>
    <div class="stat stat-highlight"><span class="stat-label">Net profit</span><strong class="stat-value<?= $t['net'] < 0 ? ' text-danger' : '' ?>"><?= e($money($t['net'])) ?></strong>
        <span class="stat-hint">Gross profit − recorded expenses</span></div>
</div>

<h3 class="section-title">Not cash: kept apart</h3>
<div class="stat-grid">
    <div class="stat"><span class="stat-label">Receivables (utang to collect)</span><strong class="stat-value"><?= e($money($receivables)) ?></strong>
        <span class="stat-hint"><?= $endsToday ? 'Owed by customers now' : 'Owed at the end of ' . e(format_datetime($to, 'M j, Y')) ?></span></div>
    <div class="stat"><span class="stat-label">Utang given in the period</span><strong class="stat-value"><?= e($money($t['utang'])) ?></strong>
        <span class="stat-hint"><?= e(plural($t['utang_count'], 'utang', 'utang')) ?>; counts as cash only when paid<?= $t['utang_returned'] > 0
            ? '. ' . e($money($t['utang_returned'])) . ' was taken off utang by returns' : '' ?></span></div>
    <div class="stat"><span class="stat-label">Inventory value now</span><strong class="stat-value"><?= e($money($inventory['value'])) ?></strong>
        <span class="stat-hint">Puhunan on the shelves, at cost</span></div>
    <div class="stat"><span class="stat-label">Stock purchases in the period</span><strong class="stat-value"><?= e($money($flow['opening'] + $flow['purchases'])) ?></strong>
        <span class="stat-hint">Puhunan put into stock (stock in and opening stock)</span></div>
</div>

<div class="note">
    <p><strong>How these are worked out.</strong> Only money actually received counts: a cash sale when it is made, an utang when it is paid
        (partly or fully), each peso once. Total cash received = cash sales + utang payments. Cost of goods sold = the saved purchase cost of
        cash sales + for each utang payment, its share of that utang’s cost (payment ÷ utang total × utang cost). Gross profit = cash received −
        cost of goods sold. Net profit = gross profit − the operating expenses recorded in the period. Voided sales, utang and payments are left out.
        Returns count on the day of the return: a cash refund comes off the cash received, and the cost of the returned items comes off the cost of
        goods sold (damaged returned items are counted as a stock loss instead). Past days never change because of a later return.</p>
    <p><strong>Net profit is only as complete as the expenses you record.</strong> Stock losses (below) are not included in either profit.</p>
</div>

<h2 class="section-title"><?= e(ReportService::GROUPS[$group]) ?> totals</h2>
<?php if ($rows === []): ?>
    <p class="muted">No money received, utang, returns or expenses in this period.</p>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col"><?= $group === 'day' ? 'Day' : ($group === 'week' ? 'Week' : 'Month') ?></th>
                    <th scope="col" class="num hide-sm">Cash sales</th>
                    <th scope="col" class="num hide-sm">Utang payments</th>
                    <th scope="col" class="num hide-sm">Refunds</th>
                    <th scope="col" class="num">Cash received</th>
                    <th scope="col" class="num hide-sm">Cost of goods</th>
                    <th scope="col" class="num">Gross profit</th>
                    <th scope="col" class="num hide-sm">Expenses</th>
                    <th scope="col" class="num">Net profit</th>
                    <th scope="col" class="num hide-sm">Utang given</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php
                    $rowTo = $group === 'day' ? $row['period_start']
                        : ($group === 'week' ? date('Y-m-d', strtotime($row['period_start'] . ' +6 days')) : date('Y-m-t', strtotime($row['period_start'])));
                    $link = url('sales/index.php?' . http_build_query(['from' => max($row['period_start'], $from), 'to' => min($rowTo, $to), 'status' => 'completed']));
                    ?>
                    <tr>
                        <td class="nowrap"><a href="<?= e($link) ?>"><?= e($periodLabel($row['period_start'])) ?></a></td>
                        <td class="num hide-sm"><?= e($money($row['cash_sales'])) ?></td>
                        <td class="num hide-sm"><?= e($money($row['payments'])) ?></td>
                        <td class="num hide-sm"><?= $row['refunds'] > 0 ? '−' . e($money($row['refunds'])) : e($money(0)) ?></td>
                        <td class="num"><strong><?= e($money($row['received'])) ?></strong></td>
                        <td class="num hide-sm"><?= e($money($row['cogs'])) ?></td>
                        <td class="num"><?= e($money($row['gross'])) ?></td>
                        <td class="num hide-sm"><?= e($money($row['expenses'])) ?></td>
                        <td class="num<?= $row['net'] < 0 ? ' text-danger' : '' ?>"><?= e($money($row['net'])) ?></td>
                        <td class="num hide-sm muted"><?= e($money($row['utang'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row">Total</th>
                    <td class="num hide-sm"><strong><?= e($money($t['cash_sales'])) ?></strong></td>
                    <td class="num hide-sm"><strong><?= e($money($t['payments'])) ?></strong></td>
                    <td class="num hide-sm"><strong><?= $t['refunds'] > 0 ? '−' . e($money($t['refunds'])) : e($money(0)) ?></strong></td>
                    <td class="num"><strong><?= e($money($t['received'])) ?></strong></td>
                    <td class="num hide-sm"><strong><?= e($money($t['cogs'])) ?></strong></td>
                    <td class="num"><strong><?= e($money($t['gross'])) ?></strong></td>
                    <td class="num hide-sm"><strong><?= e($money($t['expenses'])) ?></strong></td>
                    <td class="num"><strong><?= e($money($t['net'])) ?></strong></td>
                    <td class="num hide-sm muted"><strong><?= e($money($t['utang'])) ?></strong></td>
                </tr>
            </tfoot>
        </table>
    </div>
<?php endif; ?>

<div class="grid grid-2">
    <section>
        <h2 class="section-title">Expenses by category</h2>
        <?php if ($expenses === []): ?>
            <p class="muted">No expenses recorded in this period. <a href="<?= e(url('expenses/index.php')) ?>">Record expenses</a></p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th scope="col">Category</th><th scope="col" class="num">Amount</th></tr></thead>
                    <tbody>
                        <?php foreach ($expenses as $x): ?>
                            <tr><td><?= e($x['category']) ?></td><td class="num"><?= e($money($x['total'])) ?></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><th scope="row">Total</th><td class="num"><strong><?= e($money($t['expenses'])) ?></strong></td></tr></tfoot>
                </table>
            </div>
        <?php endif; ?>
    </section>
    <section>
        <h2 class="section-title">Stock losses</h2>
        <p class="muted">Stock that left without being sold (stock outs and count adjustments), at cost. Not part of cost of goods sold or profit above, but money lost all the same.</p>
        <?php if ($losses['by_reason'] === []): ?>
            <p class="muted">None.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th scope="col">Reason</th><th scope="col" class="num">Cost</th></tr></thead>
                    <tbody>
                        <?php foreach ($losses['by_reason'] as $reason => $loss): ?>
                            <tr><td><?= e(InventoryService::REASONS[$reason] ?? $reason) ?></td><td class="num"><?= e($money($loss)) ?></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><th scope="row">Total</th><td class="num"><strong><?= e($money($losses['total'])) ?></strong></td></tr></tfoot>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
