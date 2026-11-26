<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Services\InventoryService;
use App\Services\ProductService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

// Product: from a link (?product=5) or typed in the filter (?q=name or barcode).
$productName = query_string('q');
$product = null;
$productNotFound = false;
if (query_int('product') !== null) {
    $product = ProductService::find((int) query_int('product'));
} elseif ($productName !== '') {
    $product = ProductService::findByNameOrBarcode(mb_substr($productName, 0, 120));
    $productNotFound = $product === null;
}
if ($product !== null) {
    $productName = $product['name'];
}

$type = query_string('type');
$from = query_date('from');
$to = query_date('to');
if ($from !== null && $to !== null && $from > $to) {
    [$from, $to] = [$to, $from];
}
$filters = [
    'product' => $product === null ? null : (int) $product['id'],
    'type' => isset(InventoryService::TYPES[$type]) ? $type : null,
    'from' => $from,
    'to' => $to,
];
$page = query_int('page') ?? 1;
$result = $productNotFound ? ['rows' => [], 'total' => 0] : InventoryService::history($filters, $page);
$isFiltered = $productName !== '' || $filters['type'] !== null || $from !== null || $to !== null;

$pageTitle = 'Stock history';
$activeNav = 'history';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<p class="summary page-intro">Every change to stock, newest first: stock in, stock out, adjustments, sales and voids.
    Nothing here is ever edited or deleted.</p>

<form class="filters filters-history" method="get">
    <div class="field">
        <label for="q">Product</label>
        <input class="input" type="search" id="q" name="q" value="<?= e($productName) ?>" list="product-options"
               autocomplete="off" placeholder="All products">
    </div>
    <div class="field">
        <label for="type">Movement</label>
        <select class="input" id="type" name="type">
            <option value="">All movements</option>
            <?php foreach (InventoryService::TYPES as $key => $label): ?>
                <option value="<?= e($key) ?>"<?= $filters['type'] === $key ? ' selected' : '' ?>><?= e($label) ?></option>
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
        <button class="btn btn-secondary" type="submit"><?= icon('search') ?>Filter</button>
        <?php if ($isFiltered): ?>
            <a class="btn btn-link" href="<?= e(url('inventory/movements.php')) ?>">Clear</a>
        <?php endif; ?>
    </div>
</form>

<?php if ($productNotFound): ?>
    <?= empty_state('Product not found', 'No product has the name or barcode “' . query_string('q') . '”.', ['Show all movements', url('inventory/movements.php')], 'search') ?>
<?php elseif ($result['rows'] === []): ?>
    <?= $isFiltered
        ? empty_state('No stock movements match', 'Try another product, type or dates.', ['Show all movements', url('inventory/movements.php')], 'search')
        : empty_state('No stock movements yet', 'Every stock in, sale, stock out and count adjustment will be listed here.', null, 'history') ?>
<?php else: ?>
    <p class="summary"><?= e(plural($result['total'], 'movement')) ?><?= $product !== null ? ' for ' . e($product['name']) : '' ?></p>
    <?= movement_table($result['rows'], withProduct: $product === null) ?>
    <?= pagination($page, InventoryService::HISTORY_PER_PAGE, $result['total'], [
        'q' => $product === null ? null : $product['name'],
        'type' => $filters['type'],
        'from' => $from,
        'to' => $to,
    ]) ?>
<?php endif; ?>
<?= product_picker_data(ProductService::pickerData(activeOnly: false)) ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
