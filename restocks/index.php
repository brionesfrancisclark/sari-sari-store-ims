<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Money;
use App\Services\RestockService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$status = query_string('status');
$filters = [
    'q' => mb_substr(query_string('q'), 0, 100),
    'status' => isset(RestockService::STATUSES[$status]) ? $status : 'all',
    'from' => query_date('from'),
    'to' => query_date('to'),
];
if ($filters['from'] !== null && $filters['to'] !== null && $filters['from'] > $filters['to']) {
    [$filters['from'], $filters['to']] = [$filters['to'], $filters['from']];
}
$isFiltered = $filters['q'] !== '' || $filters['status'] !== 'all' || $filters['from'] !== null || $filters['to'] !== null;
$page = query_int('page') ?? 1;
$result = RestockService::list($filters, $page);

$pageTitle = 'Past stock-ins';
$activeNav = 'stock-in';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<div class="page-head">
    <p class="summary"><?= e(plural($result['total'], 'stock-in')) ?><?= $isFiltered ? ' found' : ' recorded' ?></p>
    <a class="btn btn-primary" href="<?= e(url('restocks/new.php')) ?>"><?= icon('plus') ?>New stock in</a>
</div>

<form class="filters filters-history" method="get" role="search">
    <div class="field">
        <label for="q">Search</label>
        <input class="input" type="search" id="q" name="q" value="<?= e($filters['q']) ?>" maxlength="100"
               placeholder="No., supplier, receipt or product">
    </div>
    <div class="field">
        <label for="status">Show</label>
        <select class="input" id="status" name="status">
            <?php foreach (RestockService::STATUSES as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $filters['status'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label for="from">Bought from</label>
        <input class="input" type="date" id="from" name="from" value="<?= e($filters['from'] ?? '') ?>">
    </div>
    <div class="field">
        <label for="to">Bought until</label>
        <input class="input" type="date" id="to" name="to" value="<?= e($filters['to'] ?? '') ?>">
    </div>
    <div class="filters-actions">
        <button class="btn btn-secondary" type="submit"><?= icon('search') ?>Search</button>
        <?php if ($isFiltered): ?>
            <a class="btn btn-link" href="<?= e(url('restocks/index.php')) ?>">Clear</a>
        <?php endif; ?>
    </div>
</form>

<?php if ($result['rows'] === [] && ($isFiltered || $page > 1)): ?>
    <?= empty_state('No stock-ins match', 'Try other words or dates.', ['Show all stock-ins', url('restocks/index.php')], 'search') ?>
<?php elseif ($result['rows'] === []): ?>
    <?= empty_state('No stock-ins yet', 'When you buy stock, record it so your stock and puhunan stay accurate.', ['Record a stock in', url('restocks/new.php')], 'stock-in') ?>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Purchase date</th>
                    <th scope="col">Stock in</th>
                    <th scope="col" class="hide-sm">Supplier</th>
                    <th scope="col" class="num hide-sm">Items</th>
                    <th scope="col" class="num">Total cost</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($result['rows'] as $row): ?>
                    <tr>
                        <td class="nowrap"><?= e(format_datetime($row['purchased_on'], 'M j, Y')) ?></td>
                        <td>
                            <a href="<?= e(url('restocks/view.php?id=' . (int) $row['id'])) ?>">#<?= (int) $row['id'] ?></a>
                            <?php if ($row['status'] === 'voided'): ?> <span class="badge badge-muted">Voided</span><?php endif; ?>
                            <span class="product-meta show-sm"><?= e($row['supplier'] ?? '') ?></span>
                        </td>
                        <td class="hide-sm"><?= e($row['supplier'] ?? '—') ?></td>
                        <td class="num hide-sm"><?= number_format((int) $row['item_count']) ?></td>
                        <td class="num<?= $row['status'] === 'voided' ? ' muted' : '' ?>"><?= e(Money::format(Money::fromDecimal($row['total_cost']))) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= pagination($page, RestockService::PER_PAGE, $result['total'], [
        'q' => $filters['q'],
        'status' => $filters['status'] === 'all' ? null : $filters['status'],
        'from' => $filters['from'],
        'to' => $filters['to'],
    ]) ?>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
