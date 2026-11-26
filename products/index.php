<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Money;
use App\Services\CategoryService;
use App\Services\ProductService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$categories = CategoryService::options();
$categoryId = query_int('category');
$status = query_string('status');
$filters = [
    'q' => mb_substr(query_string('q'), 0, 100),
    'category' => $categoryId !== null && isset($categories[$categoryId]) ? $categoryId : null,
    'status' => isset(ProductService::STATUSES[$status]) ? $status : 'active',
];
$page = query_int('page') ?? 1;
$result = ProductService::search($filters, $page);
$summary = ProductService::stockSummary();
$isFiltered = $filters['q'] !== '' || $filters['category'] !== null || $filters['status'] !== 'active';

$pageTitle = 'Products';
$activeNav = 'products';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<div class="page-head">
    <p class="summary">
        <?= e(plural($summary['active'], 'product')) ?>
        <span aria-hidden="true">·</span> <a href="?status=low"><?= number_format($summary['low']) ?> low stock</a>
        <span aria-hidden="true">·</span> <a href="?status=out"><?= number_format($summary['out']) ?> out of stock</a>
    </p>
    <a class="btn btn-primary" href="<?= e(url('products/form.php')) ?>"><?= icon('plus') ?>Add product</a>
</div>

<form class="filters" method="get" role="search">
    <div class="field">
        <label for="q">Search</label>
        <input class="input" type="search" id="q" name="q" value="<?= e($filters['q']) ?>" placeholder="Name, brand or barcode" maxlength="100">
    </div>
    <div class="field">
        <label for="category">Category</label>
        <select class="input" id="category" name="category">
            <option value="">All categories</option>
            <?php foreach ($categories as $id => $name): ?>
                <option value="<?= $id ?>"<?= $filters['category'] === $id ? ' selected' : '' ?>><?= e($name) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label for="status">Show</label>
        <select class="input" id="status" name="status">
            <?php foreach (ProductService::STATUSES as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $filters['status'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="filters-actions">
        <button class="btn btn-secondary" type="submit"><?= icon('search') ?>Search</button>
        <?php if ($isFiltered): ?>
            <a class="btn btn-link" href="<?= e(url('products/index.php')) ?>">Clear</a>
        <?php endif; ?>
    </div>
</form>

<?php if ($result['rows'] === []): ?>
    <?php if ($isFiltered || $page > 1): ?>
        <?= empty_state('No products match', 'Try another name or barcode, or other filters.', ['Show all products', url('products/index.php')], 'search') ?>
    <?php else: ?>
        <?= empty_state('No products yet', 'Add the items you sell, with their prices and the stock you have now.', ['Add your first product', url('products/form.php')]) ?>
    <?php endif; ?>
<?php else: ?>
    <div class="table-wrap">
        <table class="table product-table">
            <thead>
                <tr>
                    <th scope="col">Product</th>
                    <th scope="col" class="num hide-sm">Purchase price</th>
                    <th scope="col" class="num hide-sm">Selling price</th>
                    <th scope="col" class="num hide-sm">Profit per unit</th>
                    <th scope="col" class="num hide-sm">Stock</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($result['rows'] as $row): ?>
                    <?php $f = ProductService::figures($row); ?>
                    <tr>
                        <td>
                            <a class="product-cell" href="<?= e(url('products/view.php?id=' . (int) $row['id'])) ?>">
                                <?= product_image($row) ?>
                                <span>
                                    <span class="product-name"><?= e($row['name']) ?></span>
                                    <span class="product-meta"><?= e($row['category_name']) ?> · per <?= e($row['unit']) ?><?= $row['brand'] !== null ? ' · ' . e(trim($row['brand'] . ' ' . ($row['variant'] ?? ''))) : '' ?></span>
                                    <span class="product-meta show-sm">
                                        <?= e(Money::format($f['price'])) ?> · <?= number_format((int) $row['stock_qty']) ?> in stock <?= stock_badge($row) ?>
                                    </span>
                                </span>
                            </a>
                        </td>
                        <td class="num hide-sm"><?= e(Money::formatCost($f['cost'])) ?></td>
                        <td class="num hide-sm"><?= e(Money::format($f['price'])) ?></td>
                        <td class="num hide-sm<?= $f['profit'] < 0 ? ' text-danger' : '' ?>">
                            <?= e(Money::formatCost($f['profit'])) ?>
                            <?php if ($f['margin'] !== null): ?><span class="product-meta"><?= e(number_format($f['margin'], 1)) ?>%</span><?php endif; ?>
                        </td>
                        <td class="num hide-sm">
                            <?= number_format((int) $row['stock_qty']) ?>
                            <?php $badge = stock_badge($row); ?>
                            <?php if ($badge !== ''): ?><span class="stock-badge"><?= $badge ?></span><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= pagination($page, ProductService::PER_PAGE, $result['total'], [
        'q' => $filters['q'],
        'category' => $filters['category'],
        'status' => $filters['status'] === 'active' ? null : $filters['status'],
    ]) ?>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
