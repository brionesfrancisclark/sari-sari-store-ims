<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Money;
use App\Services\InventoryService;
use App\Services\ProductImages;
use App\Services\ProductService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$id = query_int('id');
$product = $id === null ? null : ProductService::find($id);
if ($product === null) {
    not_found('That product does not exist. It may have been deleted.');
}

if (is_post()) {
    Csrf::check();
    try {
        switch (post_value('action')) {
            case 'archive':
                ProductService::setActive($id, false);
                flash('success', 'Product archived. It is hidden from the product list, and its history is kept.');
                break;
            case 'restore':
                ProductService::setActive($id, true);
                flash('success', 'Product restored.');
                break;
            case 'delete':
                ProductImages::delete(ProductService::delete($id));
                flash('success', '“' . $product['name'] . '” was deleted.');
                redirect('products/index.php');
        }
    } catch (DomainException $e) {
        flash('error', $e->getMessage());
    }
    redirect('products/view.php?id=' . $id);
}

$f = ProductService::figures($product);
$history = InventoryService::history(['product' => $id, 'type' => null, 'from' => null, 'to' => null], 1);
$movements = array_slice($history['rows'], 0, 10);
$deleteBlocker = ProductService::deleteBlocker($id);
$isActive = (int) $product['is_active'] === 1;

$pageTitle = 'Product details';
$activeNav = 'products';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<p class="back-link"><a href="<?= e(url('products/index.php')) ?>"><?= icon('back') ?>Products</a></p>

<section class="card product-hero">
    <div class="product-hero-image"><?= product_image($product, 'product-photo', $product['name']) ?></div>
    <div class="product-hero-body">
        <h2 class="product-title"><?= e($product['name']) ?></h2>
        <p class="muted">
            <?= e($product['category_name']) ?> · sold per <?= e($product['unit']) ?>
            <?php if ($product['brand'] !== null): ?> · brand <strong><?= e($product['brand']) ?></strong><?= $product['variant'] !== null ? ' · variant <strong>' . e($product['variant']) . '</strong>' : '' ?><?php endif; ?>
            <?php if ($product['barcode'] !== null): ?> · barcode <?= e($product['barcode']) ?><?php endif; ?>
        </p>
        <?php $badge = stock_badge($product); ?>
        <?php if ($badge !== ''): ?><p><?= $badge ?></p><?php endif; ?>

        <dl class="stats">
            <div><dt>Selling price</dt><dd><?= e(Money::format($f['price'])) ?></dd></div>
            <div><dt>Purchase price</dt><dd><?= e(Money::formatCost($f['cost'])) ?></dd></div>
            <div>
                <dt>Profit per unit</dt>
                <dd class="<?= $f['profit'] < 0 ? 'text-danger' : '' ?>">
                    <?= e(Money::formatCost($f['profit'])) ?><?php if ($f['margin'] !== null): ?> <small>(<?= e(number_format($f['margin'], 1)) ?>%)</small><?php endif; ?>
                </dd>
            </div>
            <div><dt>Stock on hand</dt><dd><?= number_format((int) $product['stock_qty']) ?></dd></div>
            <div><dt>Low-stock alert at</dt><dd><?= number_format((int) $product['reorder_level']) ?></dd></div>
            <div><dt>Stock value (puhunan)</dt><dd><?= e(Money::format($f['stock_value'])) ?></dd></div>
            <div><dt>Potential sales</dt><dd><?= e(Money::format($f['potential_sales'])) ?></dd></div>
        </dl>
        <p class="product-dates">Added <?= e(format_datetime($product['created_at'])) ?> · Last updated <?= e(format_datetime($product['updated_at'])) ?></p>

        <div class="actions">
            <a class="btn btn-secondary" href="<?= e(url('restocks/new.php?product=' . $id)) ?>"><?= icon('stock-in') ?>Stock in</a>
            <a class="btn btn-secondary" href="<?= e(url('inventory/stock-out.php?product=' . $id)) ?>"><?= icon('stock-out') ?>Stock out</a>
            <a class="btn btn-secondary" href="<?= e(url('inventory/adjust.php?product=' . $id)) ?>"><?= icon('adjust') ?>Adjust count</a>
            <?php if ((int) $product['stock_qty'] > 0): ?>
                <a class="btn btn-secondary" href="<?= e(url('inventory/repack.php?product=' . $id)) ?>"><?= icon('box') ?>Repack</a>
            <?php endif; ?>
        </div>
        <div class="actions actions-secondary">
            <a class="btn btn-primary" href="<?= e(url('products/form.php?id=' . $id)) ?>"><?= icon('edit') ?>Edit</a>
            <form method="post"<?= $isActive ? ' data-confirm="Archive “' . e($product['name']) . '”? It will be hidden from the product list, the sale screen and stock alerts. Its history is kept, and you can restore it any time." data-confirm-button="Archive"' : '' ?>>
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="<?= $isActive ? 'archive' : 'restore' ?>">
                <button class="btn btn-secondary" type="submit"><?= icon('archive') ?><?= $isActive ? 'Archive' : 'Restore' ?></button>
            </form>
            <?php if ($deleteBlocker === null): ?>
                <form method="post" data-confirm="Delete “<?= e($product['name']) ?>” and its stock history? This cannot be undone.">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="action" value="delete">
                    <button class="btn btn-danger-outline" type="submit"><?= icon('trash') ?>Delete</button>
                </form>
            <?php endif; ?>
        </div>
        <?php if ($deleteBlocker !== null): ?>
            <p class="help"><?= e($deleteBlocker) ?></p>
        <?php elseif (!$isActive): ?>
            <p class="help">Archived: hidden from the product list and stock alerts.</p>
        <?php endif; ?>
    </div>
</section>

<div class="section-head">
    <h2 class="section-title">Stock history</h2>
    <?php if ($history['total'] > 0): ?>
        <a href="<?= e(url('inventory/movements.php?product=' . $id)) ?>"><?= $history['total'] > count($movements)
            ? 'See all ' . number_format($history['total']) . ' movements'
            : 'Open in stock history' ?></a>
    <?php endif; ?>
</div>
<?php if ($movements === []): ?>
    <p class="muted">No stock has been recorded for this product yet. Use Stock in when you buy some.</p>
<?php else: ?>
    <?= movement_table($movements, withProduct: false) ?>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
