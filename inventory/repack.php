<?php

declare(strict_types=1);

use App\Core\AlreadySaved;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Money;
use App\Core\Validator;
use App\Services\ConversionService;
use App\Services\ProductService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

// Repack (tingi): open a pack, box or sack and sell what is inside by the piece, stick or kilo.
$preselected = query_int('product') === null ? null : ProductService::find((int) query_int('product'));
$values = [
    'source' => $preselected['name'] ?? '',
    'source_qty' => '1',
    'target' => '',
    'target_qty' => '',
    'remarks' => '',
    'form_token' => bin2hex(random_bytes(16)),
];
$errors = [];

if (is_post()) {
    Csrf::check();
    foreach (array_keys($values) as $key) {
        $values[$key] = post_value($key);
    }
    if (preg_match('/^[0-9a-f]{32}$/', $values['form_token']) !== 1) {
        $values['form_token'] = bin2hex(random_bytes(16));
    }
    $v = new Validator($_POST);
    $sourceName = $v->string('source', 'Product to open', max: ProductService::NAME_MAX);
    $source = $sourceName === '' ? null : ProductService::findByNameOrBarcode($sourceName);
    if ($sourceName !== '' && $source === null) {
        $v->addError('source', 'No product has this name or barcode.');
    }
    $sourceQty = $v->quantity('source_qty', 'Quantity opened');
    $targetName = $v->string('target', 'Repacked into', max: ProductService::NAME_MAX);
    $target = $targetName === '' ? null : ProductService::findByNameOrBarcode($targetName);
    if ($targetName !== '' && $target === null) {
        $v->addError('target', 'No product has this name or barcode. Add the smaller unit as its own product first (e.g. “Marlboro Red (stick)”).');
    }
    $targetQty = $v->quantity('target_qty', 'Quantity it makes');
    $remarks = $v->string('remarks', 'Notes', required: false, max: 255);
    if ($source !== null && $target !== null && (int) $source['id'] === (int) $target['id']) {
        $v->addError('target', 'Choose a different product from the one opened.');
    }

    if (!$v->fails()) {
        try {
            $id = ConversionService::create((int) $source['id'], $sourceQty, (int) $target['id'], $targetQty, $remarks, $values['form_token']);
            $repack = ConversionService::find($id);
            flash('success', 'Repacked ' . number_format($sourceQty) . ' ' . $source['unit'] . ' of “' . $source['name'] . '” into '
                . number_format($targetQty) . ' ' . $target['unit'] . ' of “' . $target['name'] . '” (' . conversion_number($id) . ').');
            $targetNow = ProductService::find((int) $target['id']);
            if (Money::fromDecimal($targetNow['selling_price']) * 100 < Money::fromDecimal($targetNow['cost_price'], Money::COST_DECIMALS)) {
                flash('warning', '“' . $target['name'] . '” now costs ' . Money::formatCost(Money::fromDecimal($targetNow['cost_price'], Money::COST_DECIMALS))
                    . ' per ' . $target['unit'] . ', more than its selling price of ' . Money::format(Money::fromDecimal($targetNow['selling_price']))
                    . '. Check the quantities, or raise the price.');
            }
            redirect('inventory/repack-view.php?id=' . $id);
        } catch (AlreadySaved $e) {
            flash('info', 'That repack was already recorded.');
            redirect('inventory/repack-view.php?id=' . $e->id);
        } catch (DomainException $e) {
            $v->addError(str_contains($e->getMessage(), 'archived') || str_contains($e->getMessage(), 'different') ? 'target' : 'source_qty', $e->getMessage());
        }
    }
    $errors = $v->errors();
    http_response_code(422);
}

$recent = ConversionService::list(null, 1)['rows'];
$suggestions = [];
$names = [];
foreach (ProductService::pickerData(activeOnly: false) as $p) {
    $names[$p['id']] = $p['name'];
}
foreach (ConversionService::lastBySource() as $sourceId => $last) {
    if (isset($names[$sourceId], $names[$last['target']])) {
        $suggestions[$names[$sourceId]] = ['target' => $names[$last['target']], 'source_qty' => $last['source_qty'], 'target_qty' => $last['target_qty']];
    }
}

$pageTitle = 'Repack (tingi)';
$activeNav = 'repack';
$pageScripts = ['js/products.js', 'js/repack.js'];
require APP_ROOT . '/app/Views/layout/header.php';
?>
<p class="summary page-intro">Open a pack, box or sack and sell what is inside by the piece, stick or kilo. The opened units leave
    their product and the new units are added to the other, with the purchase cost moved along with them, so the inventory
    value stays the same and each piece sells with its true cost. Both changes are recorded in the stock history.</p>

<form method="post" class="card form-narrow" data-repack-form
      data-confirm="Record this repack? The opened units are taken out of stock and the new units are added." data-confirm-button="Record repack">
    <?= Csrf::field() ?>
    <input type="hidden" name="form_token" value="<?= e($values['form_token']) ?>">
    <div class="field">
        <label for="source">Product to open</label>
        <input class="input" id="source" name="source" value="<?= e($values['source']) ?>" list="product-options"
               autocomplete="off" placeholder="e.g. Marlboro Red (pack)" required data-source<?= $values['source'] === '' ? ' autofocus' : '' ?><?= invalid_attr($errors, 'source') ?>>
        <p class="line-info" data-source-info></p>
        <?= field_error($errors, 'source') ?>
    </div>
    <div class="field">
        <label for="source_qty">Quantity opened</label>
        <input class="input" id="source_qty" name="source_qty" value="<?= e($values['source_qty']) ?>" inputmode="numeric"
               autocomplete="off" required data-source-qty<?= invalid_attr($errors, 'source_qty') ?>>
        <?= field_error($errors, 'source_qty') ?>
    </div>
    <div class="field">
        <label for="target">Repacked into</label>
        <input class="input" id="target" name="target" value="<?= e($values['target']) ?>" list="product-options"
               autocomplete="off" placeholder="e.g. Marlboro Red (stick)" required data-target<?= invalid_attr($errors, 'target') ?>>
        <p class="line-info" data-target-info></p>
        <?= field_error($errors, 'target') ?>
        <p class="help">The smaller unit must be its own product, with its own selling price. <a href="<?= e(url('products/form.php')) ?>">Add a product</a></p>
    </div>
    <div class="field">
        <label for="target_qty">Quantity it makes</label>
        <input class="input" id="target_qty" name="target_qty" value="<?= e($values['target_qty']) ?>" inputmode="numeric"
               autocomplete="off" required placeholder="e.g. 20" data-target-qty<?= invalid_attr($errors, 'target_qty') ?>>
        <p class="line-info" data-result aria-live="polite"></p>
        <?= field_error($errors, 'target_qty') ?>
    </div>
    <div class="field">
        <label for="remarks">Notes <span class="optional">(optional)</span></label>
        <input class="input" id="remarks" name="remarks" value="<?= e($values['remarks']) ?>" maxlength="255"
               placeholder="e.g. Opened for tingi"<?= invalid_attr($errors, 'remarks') ?>>
        <?= field_error($errors, 'remarks') ?>
    </div>
    <button class="btn btn-primary" type="submit"><?= icon('box') ?>Record repack</button>
</form>

<h2 class="section-title">Recent repacks</h2>
<?php if ($recent === []): ?>
    <p class="muted">None yet.</p>
<?php else: ?>
    <?= repack_table($recent) ?>
<?php endif; ?>
<?= product_picker_data(ProductService::pickerData(activeOnly: false)) ?>
<script type="application/json" id="repack-suggestions"><?= json_encode($suggestions, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) ?></script>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
