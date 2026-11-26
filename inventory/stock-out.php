<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\OnceToken;
use App\Core\Validator;
use App\Services\InventoryService;
use App\Services\ProductService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$products = ProductService::pickerData(activeOnly: false);
$preselected = query_int('product') === null ? null : ProductService::find((int) query_int('product'));
$values = ['product' => $preselected['name'] ?? '', 'quantity' => '', 'reason' => '', 'remarks' => ''];
$errors = [];

if (is_post()) {
    Csrf::check();
    foreach (array_keys($values) as $key) {
        $values[$key] = post_value($key);
    }
    $v = new Validator($_POST);
    $name = $v->string('product', 'Product', max: ProductService::NAME_MAX);
    $product = $name === '' ? null : ProductService::findByNameOrBarcode($name);
    if ($name !== '' && $product === null) {
        $v->addError('product', 'No product has this name or barcode.');
    }
    $qty = $v->quantity('quantity', 'Quantity to remove');
    $reason = $v->choice('reason', 'reason', array_keys(InventoryService::REASONS));
    $remarks = $v->string('remarks', 'Notes', required: false, max: 255);
    if ($reason === 'other' && $remarks === '') {
        $v->addError('remarks', 'Explain the reason in the notes.');
    }

    if (!$v->fails()) {
        if (!OnceToken::consume()) {
            flash('info', 'That stock out was already recorded.');
            redirect('inventory/stock-out.php');
        }
        try {
            Database::transaction(static fn () => InventoryService::stockOut((int) $product['id'], $qty, $reason, $remarks));
            $stockNow = (int) ProductService::find((int) $product['id'])['stock_qty'];
            flash('success', 'Removed ' . number_format($qty) . ' from “' . $product['name'] . '” ('
                . InventoryService::REASONS[$reason] . '). Stock is now ' . number_format($stockNow) . '.');
            redirect('inventory/stock-out.php');
        } catch (DomainException $e) {
            $v->addError('quantity', $e->getMessage());
        }
    }
    $errors = $v->errors();
    http_response_code(422);
}

$recent = array_slice(InventoryService::history(['product' => null, 'type' => 'stock_out', 'from' => null, 'to' => null], 1)['rows'], 0, 10);

$pageTitle = 'Stock out';
$activeNav = 'stock-out';
$pageScripts = ['js/products.js', 'js/stock-form.js'];
require APP_ROOT . '/app/Views/layout/header.php';
?>
<p class="summary page-intro">Remove stock that will not be sold: damaged, expired or missing items, items taken for
    the family, or a manual correction. It is recorded in the stock history with its reason.</p>

<form method="post" class="card form-narrow" data-stock-form="out" data-confirm="Take this quantity out of stock? It is recorded in the stock history with its reason." data-confirm-button="Record stock out">
    <?= Csrf::field() ?>
    <?= OnceToken::field() ?>
    <div class="field">
        <label for="product">Product</label>
        <input class="input" id="product" name="product" value="<?= e($values['product']) ?>" list="product-options"
               autocomplete="off" placeholder="Name or barcode" required data-product-input<?= $values['product'] === '' ? ' autofocus' : '' ?><?= invalid_attr($errors, 'product') ?>>
        <p class="line-info" data-product-info></p>
        <?= field_error($errors, 'product') ?>
    </div>
    <div class="field">
        <label for="quantity">Quantity to remove</label>
        <input class="input" id="quantity" name="quantity" value="<?= e($values['quantity']) ?>" inputmode="numeric"
               autocomplete="off" required data-qty<?= $values['product'] !== '' ? ' autofocus' : '' ?><?= invalid_attr($errors, 'quantity') ?>>
        <p class="line-info" data-result aria-live="polite"></p>
        <?= field_error($errors, 'quantity') ?>
    </div>
    <div class="field">
        <label for="reason">Reason</label>
        <select class="input" id="reason" name="reason" required<?= invalid_attr($errors, 'reason') ?>>
            <option value="">Choose a reason</option>
            <?php foreach (InventoryService::REASONS as $key => $label): ?>
                <option value="<?= e($key) ?>"<?= $values['reason'] === $key ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <?= field_error($errors, 'reason') ?>
    </div>
    <div class="field">
        <label for="remarks">Notes <span class="optional">(required for “Other”)</span></label>
        <input class="input" id="remarks" name="remarks" value="<?= e($values['remarks']) ?>" maxlength="255"
               placeholder="e.g. Dented cans from the delivery"<?= invalid_attr($errors, 'remarks') ?>>
        <?= field_error($errors, 'remarks') ?>
    </div>
    <button class="btn btn-primary" type="submit"><?= icon('stock-out') ?>Record stock out</button>
</form>

<h2 class="section-title">Recent stock outs</h2>
<?php if ($recent === []): ?>
    <p class="muted">None yet.</p>
<?php else: ?>
    <?= movement_table($recent) ?>
    <p><a href="<?= e(url('inventory/movements.php?type=stock_out')) ?>">See all stock outs</a></p>
<?php endif; ?>
<?= product_picker_data($products) ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
