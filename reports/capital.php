<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Money;
use App\Core\Period;
use App\Services\ReportService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$period = Period::fromQuery('all');
$now = ReportService::inventoryNow();
$flow = ReportService::capitalFlow($period->from, $period->to);
$cash = ReportService::cashTotals($period->from ?? ReportService::BEGINNING, $period->to ?? date('Y-m-d'));
$receivables = ReportService::receivables();
$monthly = ReportService::monthlyPurchases(12);
$checks = ReportService::consistencyChecks();
$isAllTime = $period->from === null;

$pageTitle = 'Capital (puhunan)';
$activeNav = 'report-capital';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<h2 class="report-title">Capital (puhunan)</h2>

<h2 class="section-title">Right now</h2>
<div class="stat-grid">
    <div class="stat stat-highlight"><span class="stat-label">Cost of current inventory</span>
        <strong class="stat-value"><?= e(Money::format($now['value'])) ?></strong>
        <span class="stat-hint">Puhunan sitting on your shelves, at what you paid</span></div>
    <div class="stat"><span class="stat-label">Items in stock</span><strong class="stat-value"><?= number_format($now['units']) ?></strong>
        <span class="stat-hint"><?= e(plural($now['products'], 'product')) ?> with stock</span></div>

    <div class="stat"><span class="stat-label">Receivables (utang to collect)</span>
        <strong class="stat-value"><?= e(Money::format($receivables)) ?></strong>
        <span class="stat-hint">Goods already given on utang, not yet paid. <a href="<?= e(url('utang/index.php')) ?>">Utang overview</a></span></div>
</div>
<p class="help stat-note">If all stock sold at today’s prices it would bring <?= e(Money::format($now['potential_sales'])) ?>,
    an expected gross profit of <?= e(Money::format($now['potential_sales'] - $now['value'])) ?> on what is now on the shelves.</p>

<h2 class="section-title">How your puhunan moved · <?= e($period->label()) ?></h2>
<?= period_picker($period) ?>
<div class="card flow">
    <table class="flow-table">
        <tbody>
            <tr><th scope="row"><?= $isAllTime ? 'Cost of inventory at the start' : 'Cost of inventory on ' . e(format_datetime($period->from, 'M j, Y')) . ', start of day' ?></th>
                <td class="num"><?= e(Money::format($flow['start'])) ?></td></tr>
            <tr><th scope="row">+ Opening stock entered with new products</th><td class="num"><?= e(Money::format($flow['opening'])) ?></td></tr>
            <tr><th scope="row">+ Stock purchases (stock in, after voids)</th><td class="num"><?= e(Money::format($flow['purchases'])) ?></td></tr>
            <tr><th scope="row">− Cost of goods sold or taken on utang (after voids and returns)</th><td class="num"><?= e(Money::format($flow['cogs'])) ?></td></tr>
            <tr><th scope="row">− Stock losses (stock out, count adjustments, damaged returns)</th><td class="num"><?= e(Money::format($flow['losses'])) ?></td></tr>
            <tr><th scope="row">± Purchase price changes</th><td class="num"><?= e(($flow['revaluation'] > 0 ? '+' : '') . Money::format($flow['revaluation'])) ?></td></tr>
            <tr><th scope="row">± Repacks (cost moved between products; always ₱0.00 in total)</th><td class="num"><?= e(Money::format($flow['repacks'])) ?></td></tr>
            <tr class="flow-total"><th scope="row">= Cost of inventory <?= $isAllTime || $period->to === date('Y-m-d') ? 'now' : 'at the end of ' . e(format_datetime($period->to, 'M j, Y')) ?></th>
                <td class="num"><?= e(Money::format($flow['end'])) ?></td></tr>
        </tbody>
    </table>
    <p class="flow-check <?= $flow['balanced'] ? 'text-success' : 'text-danger' ?>">
        <?= $flow['balanced'] ? '✓ Balanced: every peso of stock value is accounted for.' : '✗ Not balanced: the records need checking.' ?></p>
    <p class="help">Total puhunan put into stock in this period: <strong><?= e(Money::format($flow['opening'] + $flow['purchases'])) ?></strong>
        (opening stock + purchases). This follows the stock history day by day: a sale voided on a later day comes back on
        that later day. Goods taken on utang leave the shelves at once, so their cost is in this line as soon as they are taken; the
        Cash &amp; profit report counts that cost only as the utang is paid.</p>
</div>

<h2 class="section-title">Money received in the same period</h2>
<div class="stat-grid">
    <div class="stat"><span class="stat-label">Total cash received</span><strong class="stat-value"><?= e(Money::format($cash['received'])) ?></strong>
        <span class="stat-hint"><?= e(Money::format($cash['cash_sales'])) ?> cash sales + <?= e(Money::format($cash['payments'])) ?> utang payments</span></div>
    <div class="stat"><span class="stat-label">Cost of goods sold</span><strong class="stat-value"><?= e(Money::format($cash['cogs'])) ?></strong>
        <span class="stat-hint">Puhunan recovered by that money</span></div>
    <div class="stat"><span class="stat-label">Gross profit</span><strong class="stat-value"><?= e(Money::format($cash['gross'])) ?></strong>
        <span class="stat-hint">Cash received − cost of goods sold</span></div>
    <div class="stat"><span class="stat-label">Net profit</span><strong class="stat-value"><?= e(Money::format($cash['net'])) ?></strong>
        <span class="stat-hint">After <?= e(Money::format($cash['expenses'])) ?> recorded expenses</span></div>
</div>

<h2 class="section-title">Stock purchases by month</h2>
<?php if ($monthly === []): ?>
    <p class="muted">No stock-ins in the last 12 months.</p>
<?php else: ?>
    <div class="table-wrap table-narrow">
        <table class="table">
            <thead><tr><th scope="col">Month (by purchase date)</th><th scope="col" class="num">Stock-ins</th><th scope="col" class="num">Total cost</th></tr></thead>
            <tbody>
                <?php foreach ($monthly as $month): ?>
                    <tr>
                        <td><?= e(format_datetime($month['month'], 'F Y')) ?></td>
                        <td class="num"><?= number_format($month['stock_ins']) ?></td>
                        <td class="num"><?= e(Money::format($month['total'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p><a href="<?= e(url('restocks/index.php')) ?>">See every stock-in</a></p>
<?php endif; ?>

<h2 class="section-title">What these numbers mean</h2>
<dl class="definitions card">
    <dt>Cost of current inventory</dt>
    <dd>What the stock now on your shelves cost you. It is money tied up in goods, not cash you can spend.</dd>
    <dt>Stock purchases</dt>
    <dd>Money you spent buying stock (stock in). Spending it turns cash into inventory; it is not a loss.</dd>
    <dt>Receivables (utang)</dt>
    <dd>Goods customers took on utang and have not paid yet. It is money owed to you, not cash in hand, and not yet a sale.</dd>
    <dt>Cash received (collected revenue)</dt>
    <dd>Money customers actually paid: cash sales, plus payments on utang when they come in. It is not profit: part of it only pays back the puhunan of those items.</dd>
    <dt>Cost of goods sold</dt>
    <dd>What the items paid for had cost you, using the purchase cost saved at the time. For utang, each payment counts its share of that cost.</dd>
    <dt>Gross profit</dt>
    <dd>Cash received − cost of goods sold.</dd>
    <dt>Net profit</dt>
    <dd>Gross profit − the operating expenses you recorded (rent, electricity, wages...). It is only as complete as the expenses you record.</dd>
    <dt>Cash on hand</dt>
    <dd>Not tracked by this system. Your cash depends on sales, purchases and every other spending, so count it separately.</dd>
</dl>

<h2 class="section-title">Record checks</h2>
<ul class="checks">
    <?php foreach ($checks as $label => $passed): ?>
        <li class="<?= $passed ? 'text-success' : 'text-danger' ?>"><?= $passed ? '✓' : '✗' ?> <?= e($label) ?></li>
    <?php endforeach; ?>
</ul>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
