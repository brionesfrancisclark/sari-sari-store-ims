<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Services\ReportService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$alerts = ReportService::stockAlerts();
$recent = ReportService::RECENT_DAYS;
$sections = [
    'out' => ['Out of stock', 'badge-danger', 'Nothing left to sell. Best sellers first.'],
    'low' => ['Low stock', 'badge-warning', 'More than 0 left but at or below the minimum. The one expected to run out first is at the top.'],
];

$pageTitle = 'Stock alerts';
$activeNav = 'report-stock';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<div class="page-head">
    <h2 class="report-title">Restock list · <?= e(date('M j, Y g:i A')) ?></h2>
    <button class="btn btn-secondary no-print" type="button" data-print><?= icon('print') ?>Print restock list</button>
</div>
<p class="page-intro muted">Active products at or below their minimum stock (the “low-stock alert at” level of each product).
    Sales figures use completed sales in the last <?= $recent ?> days, counted from the day a product was added if that is later.
    Archived products are not listed. The printout has a blank “To buy” column to fill in.</p>

<?php foreach ($sections as $key => [$title, $badge, $help]): ?>
    <?php $rows = $alerts[$key]; ?>
    <h2 class="section-title" id="<?= $key ?>"><?= e($title) ?> <span class="badge <?= $badge ?>"><?= count($rows) ?></span></h2>
    <p class="section-help muted"><?= e($help) ?></p>
    <?php if ($rows === []): ?>
        <p class="card empty-state">None right now.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">Product</th>
                        <?php if ($key === 'low'): ?><th scope="col" class="num">Left</th><?php endif; ?>
                        <th scope="col" class="num">Minimum</th>
                        <th scope="col" class="num">Sold, <?= $recent ?> days</th>
                        <th scope="col" class="num hide-sm">Per day</th>
                        <?php if ($key === 'low'): ?><th scope="col" class="num hide-sm">Stock lasts</th><?php endif; ?>
                        <th scope="col" class="hide-sm">Last sold</th>
                        <th scope="col" class="print-only">To buy</th>
                        <th scope="col" class="row-actions no-print"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $p): ?>
                        <tr>
                            <td><a href="<?= e(url('products/view.php?id=' . $p['id'])) ?>"><?= e($p['name']) ?></a>
                                <span class="product-meta"><?= e($p['category_name']) ?> · per <?= e($p['unit']) ?></span></td>
                            <?php if ($key === 'low'): ?><td class="num"><strong><?= number_format($p['stock_qty']) ?></strong></td><?php endif; ?>
                            <td class="num"><?= number_format($p['reorder_level']) ?></td>
                            <td class="num"><?= number_format($p['units']) ?></td>
                            <td class="num hide-sm"><?= $p['units'] > 0 ? e(per_day_text($p['per_day'])) : '—' ?></td>
                            <?php if ($key === 'low'): ?><td class="num hide-sm"><?= e(lasts_text($p['lasts_days'], $p['stock_qty'])) ?></td><?php endif; ?>
                            <td class="nowrap hide-sm"><?= $p['last_sold'] === null ? '<span class="muted">Never</span>' : e(format_datetime($p['last_sold'], 'M j, Y')) ?></td>
                            <td class="print-only write-in"></td>
                            <td class="row-actions no-print"><a class="btn btn-secondary btn-sm" href="<?= e(url('restocks/new.php?product=' . $p['id'])) ?>">Stock in</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
<?php endforeach; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
