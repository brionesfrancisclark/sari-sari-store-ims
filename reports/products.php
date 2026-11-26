<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Money;
use App\Core\Period;
use App\Services\ReportService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$period = Period::fromQuery('this_month');
$from = $period->from ?? ReportService::BEGINNING;
$to = $period->to ?? date('Y-m-d');
$ranks = ReportService::RANKINGS + ['slow' => 'Slow-moving'];
$rank = query_string('rank');
if (!isset($ranks[$rank])) {
    $rank = 'units';
}
$isSlow = $rank === 'slow';
$rows = $isSlow ? ReportService::slowMoving($from, $to) : ReportService::productSales($from, $to, $rank);
$totals = ReportService::salesTotals($from, $to);

// The column the list is ranked by is shown on phones too; the others only on wider screens.
$hide = static fn (string $column): string => $column === $rank ? '' : ' hide-sm';

$pageTitle = 'Product performance';
$activeNav = 'report-products';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<h2 class="report-title"><?= e($ranks[$rank]) ?> · <?= e($period->label()) ?></h2>
<?= period_picker($period, ['rank' => ['List', $ranks, $rank]]) ?>

<div class="note">
    <p><strong>Best-selling</strong> = most units sold. <strong>Fast-moving</strong> = sold in the most sales, that is, bought most
        often. <strong>Slow-moving</strong> = active products with stock, fewest units sold first (never sold, or sold longest ago, at the top).
        Everything that left in a sale counts, <strong>cash or utang</strong>; voided ones are left out. <strong>Value sold</strong> is at the selling price and
        <strong>margin</strong> = value sold − purchase cost: utang becomes money only when paid (see <a href="<?= e(url('reports/sales.php')) ?>">Cash &amp; profit</a>).</p>
    <p><strong>Per day</strong> = units sold ÷ days in the period (counted from the day the product was added if that is later,
        and only up to today). <strong>Stock lasts</strong> = stock on hand now ÷ units sold per day.</p>
</div>

<?php if ($rows === []): ?>
    <div class="card empty-state"><p><?= $isSlow ? 'No active products have stock.' : 'No completed sales in this period.' ?></p></div>
<?php elseif ($isSlow): ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Product</th>
                    <th scope="col" class="num">Units sold</th>
                    <th scope="col">Last sold</th>
                    <th scope="col" class="num">In stock</th>
                    <th scope="col" class="num hide-sm">Cost of stock</th>
                    <th scope="col" class="num hide-sm">Stock lasts</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $p): ?>
                    <tr>
                        <td><a href="<?= e(url('products/view.php?id=' . $p['id'])) ?>"><?= e($p['name']) ?></a>
                            <span class="product-meta"><?= e($p['category_name']) ?><?= $period->from !== null && $p['created_at'] >= $from ? ' · added ' . e(format_datetime($p['created_at'], 'M j')) : '' ?></span></td>
                        <td class="num"><?= number_format($p['units']) ?></td>
                        <td class="nowrap"><?= $p['last_sold'] === null ? '<span class="muted">Never</span>' : e(format_datetime($p['last_sold'], 'M j, Y')) ?></td>
                        <td class="num"><?= number_format($p['stock_qty']) ?> <span class="muted"><?= e($p['unit']) ?></span></td>
                        <td class="num hide-sm"><?= e(Money::format($p['stock_value'])) ?></td>
                        <td class="num hide-sm"><?= e(lasts_text($p['lasts_days'], $p['stock_qty'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row" colspan="4"><?= e(plural(count($rows), 'product')) ?> in stock</th>
                    <td class="num hide-sm"><strong><?= e(Money::format(array_sum(array_column($rows, 'stock_value')))) ?></strong></td>
                    <td class="hide-sm"></td>
                </tr>
            </tfoot>
        </table>
    </div>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col" class="num">#</th>
                    <th scope="col">Product</th>
                    <th scope="col" class="num">Units sold</th>
                    <th scope="col" class="num<?= $hide('frequency') ?>">Sold in</th>
                    <th scope="col" class="num hide-sm">Per day</th>
                    <th scope="col" class="num<?= $hide('sales') ?>">Value sold</th>
                    <th scope="col" class="num<?= $hide('profit') ?>">Margin</th>
                    <th scope="col" class="num hide-sm">In stock</th>
                    <th scope="col" class="num hide-sm">Stock lasts</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $i => $p): ?>
                    <tr>
                        <td class="num muted"><?= $i + 1 ?></td>
                        <td><a href="<?= e(url('products/view.php?id=' . $p['id'])) ?>"><?= e($p['name']) ?></a>
                            <span class="product-meta"><?= e($p['category_name']) ?></span></td>
                        <td class="num"><?= number_format($p['units']) ?> <span class="muted"><?= e($p['unit']) ?></span></td>
                        <td class="num<?= $hide('frequency') ?>"><?= e(plural($p['transactions'], 'sale')) ?></td>
                        <td class="num hide-sm"><?= e(per_day_text($p['per_day'])) ?></td>
                        <td class="num<?= $hide('sales') ?>"><?= e(Money::format($p['sales'])) ?></td>
                        <td class="num<?= $hide('profit') ?>"><?= e(Money::format($p['profit'])) ?></td>
                        <td class="num hide-sm"><?= number_format($p['stock_qty']) ?> <?= stock_badge($p) ?></td>
                        <td class="num hide-sm"><?= e(lasts_text($p['lasts_days'], $p['stock_qty'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <td></td>
                    <th scope="row">Total, <?= e(plural(count($rows), 'product')) ?></th>
                    <td class="num"><strong><?= number_format($totals['units']) ?></strong></td>
                    <td class="num<?= $hide('frequency') ?>"><strong><?= e(plural($totals['transactions'], 'sale')) ?></strong></td>
                    <td class="hide-sm"></td>
                    <td class="num<?= $hide('sales') ?>"><strong><?= e(Money::format($totals['sales'])) ?></strong></td>
                    <td class="num<?= $hide('profit') ?>"><strong><?= e(Money::format($totals['profit'])) ?></strong></td>
                    <td class="hide-sm"></td>
                    <td class="hide-sm"></td>
                </tr>
            </tfoot>
        </table>
    </div>
    <p class="help">The total "sold in" counts each sale once, even when it had several products.</p>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
