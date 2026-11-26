<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\OnceToken;
use App\Core\Validator;
use App\Services\InventoryService;
use App\Services\ProductService;
use App\Services\StaleStock;

require dirname(__DIR__) . '/app/bootstrap.php';
require_once APP_ROOT . '/app/Views/components.php';

Auth::requireLogin();

$products = ProductService::pickerData(activeOnly: false);
$preselected = query_int('product') === null ? null : ProductService::find((int) query_int('product'));
$values = [
    'product' => $preselected['name'] ?? '',
    'counted' => '',
    // The system stock the admin compared the count with. If it changes before saving, the save is refused.
    'system_stock' => $preselected === null ? '' : (string) $preselected['stock_qty'],
    'reason' => '',
    'remarks' => '',
];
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
    $counted = $v->int('counted', 'Counted quantity', 0, 1_000_000);
    $reason = $v->choice('reason', 'reason', array_keys(InventoryService::REASONS));
    $remarks = $v->string('remarks', 'Notes', required: false, max: 255);
    if ($reason === 'other' && $remarks === '') {
        $v->addError('remarks', 'Explain the reason in the notes.');
    }
    $systemStock = preg_match('/^\d{1,9}$/', $values['system_stock']) === 1 ? (int) $values['system_stock'] : null;

    if (!$v->fails()) {
        if ($systemStock === null) {
            // The form did not know the system stock yet: show it, and let the admin confirm the count.
            $values['system_stock'] = (string) $product['stock_qty'];
            $v->addError('counted', 'The system stock of “' . $product['name'] . '” is ' . number_format((int) $product['stock_qty'])
                . '. Check your count against it, then save again.');
        } elseif (!OnceToken::consume()) {
            flash('info', 'That adjustment was already recorded.');
            redirect('inventory/adjust.php');
        } else {
            try {
                $difference = Database::transaction(
                    static fn (): int => InventoryService::adjustCount((int) $product['id'], $counted, $systemStock, $reason, $remarks)
                );
                if ($difference === 0) {
                    flash('info', 'The count matches the system: “' . $product['name'] . '” has '
                        . number_format($counted) . '. Nothing was changed.');
                } else {
                    flash('success', '“' . $product['name'] . '” adjusted from ' . number_format($systemStock) . ' to '
                        . number_format($counted) . ' (' . qty_change($difference) . ').');
                }
                redirect('inventory/adjust.php');
            } catch (StaleStock $e) {
                $values['system_stock'] = (string) $e->currentQty;
                $v->addError('counted', $e->getMessage());
            } catch (DomainException $e) {
                $v->addError('counted', $e->getMessage());
            }
        }
    }
    $errors = $v->errors();
    http_response_code(422);
}

$recent = array_slice(InventoryService::history(['product' => null, 'type' => 'adjustment', 'from' => null, 'to' => null], 1)['rows'], 0, 10);

$pageTitle = 'Adjust count';
$activeNav = 'adjust';
$pageScripts = ['js/products.js', 'js/stock-form.js'];
require APP_ROOT . '/app/Views/layout/header.php';
?>
<p class="summary page-intro">When your physical count differs from the system, enter what you actually counted.
    The difference is recorded in the stock history with your reason.</p>

<form method="post" class="card form-narrow" data-stock-form="adjust" data-confirm="Save this count? The stock becomes the counted quantity and the difference is recorded with your reason." data-confirm-button="Save adjustment">
    <?= Csrf::field() ?>
    <?= OnceToken::field() ?>
    <input type="hidden" name="system_stock" value="<?= e($values['system_stock']) ?>" data-system-stock>
    <div class="field">
        <label for="product">Product</label>
        <input class="input" id="product" name="product" value="<?= e($values['product']) ?>" list="product-options"
               autocomplete="off" placeholder="Name or barcode" required data-product-input<?= $values['product'] === '' ? ' autofocus' : '' ?><?= invalid_attr($errors, 'product') ?>>
        <p class="line-info" data-product-info></p>
        <?= field_error($errors, 'product') ?>
    </div>
    <div class="field">
        <label for="counted">Counted quantity</label>
        <input class="input" id="counted" name="counted" value="<?= e($values['counted']) ?>" inputmode="numeric"
               autocomplete="off" required data-qty<?= $values['product'] !== '' ? ' autofocus' : '' ?><?= invalid_attr($errors, 'counted') ?>>
        <p class="line-info" data-result aria-live="polite"></p>
        <?= field_error($errors, 'counted') ?>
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
               placeholder="e.g. Monthly count"<?= invalid_attr($errors, 'remarks') ?>>
        <?= field_error($errors, 'remarks') ?>
    </div>
    <button class="btn btn-primary" type="submit"><?= icon('adjust') ?>Save adjustment</button>
</form>

<h2 class="section-title">Recent adjustments</h2>
<?php if ($recent === []): ?>
    <p class="muted">None yet.</p>
<?php else: ?>
    <?= movement_table($recent) ?>
    <p><a href="<?= e(url('inventory/movements.php?type=adjustment')) ?>">See all adjustments</a></p>
<?php endif; ?>
<?= product_picker_data($products) ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
