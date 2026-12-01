<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\ChangedElsewhere;
use App\Core\Csrf;
use App\Core\FieldError;
use App\Core\Money;
use App\Core\Validator;
use App\Services\CategoryService;
use App\Services\ProductImages;
use App\Services\ProductService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

// Editing (?id=5) or adding a new product.
$product = null;
if (isset($_GET['id'])) {
    $id = query_int('id');
    $product = $id === null ? null : ProductService::find($id);
    if ($product === null) {
        not_found('That product does not exist. It may have been deleted.');
    }
}
$isEdit = $product !== null;
$hasImage = $isEdit && ($product['image_path'] !== null || $product['image_url'] !== null);
$categories = CategoryService::options();
$cigarettesId = CategoryService::cigarettesId();

// What the form shows: the product's current values, or defaults for a new product.
if ($isEdit) {
    $cost = Money::costInput(Money::fromDecimal($product['cost_price'], Money::COST_DECIMALS));
    $values = [
        'name' => $product['name'],
        'category_id' => (string) $product['category_id'],
        'brand' => (string) $product['brand'],
        'variant' => (string) $product['variant'],
        'packaging' => isset(CategoryService::CIGARETTE_PACKAGING[$product['unit']]) ? $product['unit'] : 'pack',
        'unit' => $product['unit'],
        'barcode' => (string) $product['barcode'],
        'cost_price' => $cost,
        'selling_price' => $product['selling_price'],
        'reorder_level' => (string) $product['reorder_level'],
        'image_mode' => $hasImage ? 'keep' : 'none',
        'image_url' => (string) $product['image_url'],
        'original_cost' => $cost,
        'edit_version' => ProductService::editVersion($product),
    ];
} else {
    $values = [
        'name' => '',
        'category_id' => (string) (query_int('category') ?? ''),
        'brand' => '',
        'variant' => '',
        'packaging' => 'pack',
        'unit' => 'piece',
        'barcode' => '',
        'cost_price' => '',
        'selling_price' => '',
        'stock' => '0',
        'reorder_level' => '5',
        'image_mode' => 'none',
        'image_url' => '',
    ];
}

$errors = [];
$formError = null;

if (is_post()) {
    Csrf::check();
    foreach ($values as $key => $default) {
        $values[$key] = post_value($key);
    }

    $v = new Validator($_POST);
    // Cigarettes also have a brand and a variant, and their unit is the packaging: pack or carton.
    $isCigarettes = $cigarettesId !== null && (int) $values['category_id'] === $cigarettesId;
    $data = [
        'name' => $v->string('name', 'Product name', max: ProductService::NAME_MAX),
        'category_id' => (int) $values['category_id'],
        'brand' => $isCigarettes ? $v->string('brand', 'Brand', max: 60) : '',
        'variant' => $isCigarettes ? $v->string('variant', 'Variant', required: false, max: 60) : '',
        'unit' => $isCigarettes
            ? ($v->choice('packaging', 'packaging type (pack or carton)', array_keys(CategoryService::CIGARETTE_PACKAGING)) ?? 'pack')
            : $v->string('unit', 'Unit', max: 20),
        'barcode' => $v->string('barcode', 'Barcode', required: false, max: 50),
        'cost_price' => $v->money('cost_price', 'Purchase price', Money::COST_DECIMALS),
        'selling_price' => $v->money('selling_price', 'Selling price'),
        // Stock is set only when adding (as opening stock). After that it changes only through
        // stock in, stock out and adjustments, so the edit form ignores any stock value sent.
        'stock' => $isEdit ? 0 : $v->int('stock', 'Opening stock', 0, 1_000_000, default: 0),
        'reorder_level' => $v->int('reorder_level', 'Low-stock alert', 0, 1_000_000, default: 0),
    ];
    if (!isset($categories[$data['category_id']])) {
        $v->addError('category_id', 'Choose a category.');
    }
    $modes = $hasImage ? ['keep', 'none', 'upload', 'url'] : ['none', 'upload', 'url'];
    $imageMode = $v->choice('image_mode', 'image option', $modes) ?? 'none';
    $imageUrl = $imageMode === 'url' ? $v->url('image_url', 'Image link', required: true) : '';

    // The file is stored only when everything else is valid, and removed again if saving fails.
    $newUpload = null;
    if (!$v->fails() && $imageMode === 'upload') {
        try {
            $newUpload = ProductImages::storeUpload($_FILES['image_file'] ?? []);
        } catch (DomainException $e) {
            $v->addError('image_file', $e->getMessage());
        }
    }

    if (!$v->fails()) {
        [$data['image_path'], $data['image_url']] = match ($imageMode) {
            'keep' => [$product['image_path'], $product['image_url']],
            'upload' => [$newUpload, null],
            'url' => [null, $imageUrl],
            default => [null, null],
        };
        $saved = false;
        $changedElsewhere = null;
        try {
            if ($isEdit) {
                $original = [
                    'cost_price' => Money::parse($values['original_cost'], Money::COST_DECIMALS) ?? -1,
                    // A form from before edit versions existed (or a script) sends none: not checked.
                    'version' => $values['edit_version'] === '' ? null : $values['edit_version'],
                ];
                ProductService::update((int) $product['id'], $data, $original);
                $productId = (int) $product['id'];
            } else {
                $productId = ProductService::create($data);
            }
            $saved = true;
        } catch (FieldError $e) {
            $v->addError($e->field, $e->getMessage());
        } catch (ChangedElsewhere $e) {
            $changedElsewhere = $e->getMessage();
        } catch (DomainException $e) {
            $formError = $e->getMessage();
        } finally {
            if (!$saved && $newUpload !== null) {
                ProductImages::delete($newUpload);
            }
        }

        // Saved from a form opened before another change: start again from the current details.
        if ($changedElsewhere !== null) {
            flash('error', $changedElsewhere);
            redirect('products/form.php?id=' . (int) $product['id']);
        }

        if ($saved) {
            // An uploaded file the product no longer uses is removed.
            if ($isEdit && $product['image_path'] !== null && $product['image_path'] !== $data['image_path']) {
                ProductImages::delete($product['image_path']);
            }
            flash('success', $isEdit ? 'Product saved.' : '“' . $data['name'] . '” added.');
            if ($data['selling_price'] * 100 < $data['cost_price']) {
                flash('warning', 'The selling price is lower than the purchase price, so each sale loses money.');
            }
            if (!$isEdit && post_value('after_save') === 'add_another') {
                redirect('products/form.php?category=' . $data['category_id']);
            }
            redirect('products/view.php?id=' . $productId);
        }
    }

    $errors = $v->errors();
    http_response_code(422);
}

$stockQty = $isEdit ? (int) $product['stock_qty'] : 0;
$pageTitle = $isEdit ? 'Edit product' : 'Add product';
$activeNav = 'products';
$pageScripts = ['js/product-form.js'];
require APP_ROOT . '/app/Views/layout/header.php';
?>
<p class="back-link">
    <a href="<?= e($isEdit ? url('products/view.php?id=' . (int) $product['id']) : url('products/index.php')) ?>"><?= icon('back') ?><?= $isEdit ? e($product['name']) : 'Products' ?></a>
</p>

<?php if ($categories === []): ?>
    <div class="alert alert-warning">There are no categories yet. <a href="<?= e(url('categories/index.php')) ?>">Add a category</a> first.</div>
<?php endif; ?>
<?php if ($formError !== null): ?>
    <div class="alert alert-error" role="alert"><?= e($formError) ?></div>
<?php elseif ($errors !== []): ?>
    <div class="alert alert-error" role="alert">Please fix the highlighted fields.<?= isset($errors['image_file']) || $values['image_mode'] === 'upload' ? ' If you chose an image file, choose it again.' : '' ?></div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" class="card" data-product-form data-cigarettes-category="<?= (int) $cigarettesId ?>">
    <?= Csrf::field() ?>
    <?php if ($isEdit): ?>
        <input type="hidden" name="original_cost" value="<?= e($values['original_cost']) ?>">
        <input type="hidden" name="edit_version" value="<?= e($values['edit_version']) ?>">
    <?php endif; ?>

    <div class="form-grid">
        <div class="field span-2">
            <label for="name">Product name</label>
            <input class="input" id="name" name="name" value="<?= e($values['name']) ?>" required maxlength="<?= ProductService::NAME_MAX ?>"
                   placeholder="e.g. Lucky Me Pancit Canton Original 60g"<?= $isEdit ? '' : ' autofocus' ?><?= invalid_attr($errors, 'name') ?>>
            <?= field_error($errors, 'name') ?>
            <p class="help">Include the size or flavor so similar products are easy to tell apart.</p>
        </div>

        <div class="field">
            <label for="category_id">Category</label>
            <select class="input" id="category_id" name="category_id" required<?= invalid_attr($errors, 'category_id') ?>>
                <option value="">Choose a category</option>
                <?php foreach ($categories as $id => $name): ?>
                    <option value="<?= $id ?>"<?= $values['category_id'] === (string) $id ? ' selected' : '' ?>><?= e($name) ?></option>
                <?php endforeach; ?>
            </select>
            <?= field_error($errors, 'category_id') ?>
        </div>

        <?php $showCigarettes = $cigarettesId !== null && $values['category_id'] === (string) $cigarettesId; ?>
        <div class="span-2 cigarette-fields" data-cigarette-panel<?= $showCigarettes ? '' : ' hidden' ?>>
            <div class="form-grid form-grid-3">
                <div class="field">
                    <label for="brand">Brand</label>
                    <input class="input" id="brand" name="brand" value="<?= e($values['brand']) ?>" maxlength="60" required
                           placeholder="e.g. Marlboro" autocomplete="off"<?= invalid_attr($errors, 'brand') ?>>
                    <?= field_error($errors, 'brand') ?>
                </div>
                <div class="field">
                    <label for="variant">Variant <span class="optional">(optional)</span></label>
                    <input class="input" id="variant" name="variant" value="<?= e($values['variant']) ?>" maxlength="60"
                           placeholder="e.g. Red, Lights, Menthol" autocomplete="off"<?= invalid_attr($errors, 'variant') ?>>
                    <?= field_error($errors, 'variant') ?>
                </div>
                <div class="field">
                    <label for="packaging">Packaging type</label>
                    <select class="input" id="packaging" name="packaging" data-packaging<?= invalid_attr($errors, 'packaging') ?>>
                        <?php foreach (CategoryService::CIGARETTE_PACKAGING as $value => $label): ?>
                            <option value="<?= e($value) ?>"<?= $values['packaging'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= field_error($errors, 'packaging') ?>
                </div>
            </div>
            <p class="help">Cigarettes are sold by the pack or by the carton. A pack and a carton of the same brand are two products,
                each with its own stock and prices, e.g. “Marlboro Red (pack)” and “Marlboro Red (carton)”.</p>
        </div>

        <div class="field" data-unit-field<?= $showCigarettes ? ' hidden' : '' ?>>
            <label for="unit">Unit</label>
            <input class="input" id="unit" name="unit" list="unit-options" value="<?= e($values['unit']) ?>" required maxlength="20"
                   autocapitalize="none" data-unit<?= invalid_attr($errors, 'unit') ?>>
            <datalist id="unit-options">
                <?php foreach (ProductService::UNITS as $unit): ?>
                    <option value="<?= e($unit) ?>"></option>
                <?php endforeach; ?>
            </datalist>
            <?= field_error($errors, 'unit') ?>
            <p class="help">How you sell it: piece, pack, bottle, can, box…</p>
        </div>

        <div class="field">
            <label for="cost_price">Purchase price per unit</label>
            <div class="input-prefix">
                <span aria-hidden="true">₱</span>
                <input class="input" id="cost_price" name="cost_price" value="<?= e($values['cost_price']) ?>" required
                       inputmode="decimal" placeholder="0.00" data-cost<?= invalid_attr($errors, 'cost_price') ?>>
            </div>
            <?= field_error($errors, 'cost_price') ?>
            <p class="help">What you pay for one unit (your puhunan).
                <?php if ($isEdit && $stockQty > 0): ?>
                    Changing it also updates the value of the <?= number_format($stockQty) ?> in stock. Past sales keep the cost they were sold at.
                <?php endif; ?>
            </p>
        </div>

        <div class="field">
            <label for="selling_price">Selling price per unit</label>
            <div class="input-prefix">
                <span aria-hidden="true">₱</span>
                <input class="input" id="selling_price" name="selling_price" value="<?= e($values['selling_price']) ?>" required
                       inputmode="decimal" placeholder="0.00" data-price<?= invalid_attr($errors, 'selling_price') ?>>
            </div>
            <?= field_error($errors, 'selling_price') ?>
        </div>

        <p class="span-2 margin-preview" data-margin-preview aria-live="polite"></p>

        <?php if ($isEdit): ?>
            <div class="field">
                <span class="field-label">Stock on hand</span>
                <p class="readonly-value"><?= number_format($stockQty) ?></p>
                <p class="help">Stock changes only through
                    <a href="<?= e(url('restocks/new.php?product=' . (int) $product['id'])) ?>">Stock in</a>,
                    <a href="<?= e(url('inventory/stock-out.php?product=' . (int) $product['id'])) ?>">Stock out</a> or
                    <a href="<?= e(url('inventory/adjust.php?product=' . (int) $product['id'])) ?>">Adjust count</a>,
                    so every change is recorded.</p>
            </div>
        <?php else: ?>
            <div class="field">
                <label for="stock">Opening stock</label>
                <input class="input" id="stock" name="stock" value="<?= e($values['stock']) ?>" inputmode="numeric"<?= invalid_attr($errors, 'stock') ?>>
                <?= field_error($errors, 'stock') ?>
                <p class="help">How many you have right now. It is recorded as the opening stock in the product’s history.</p>
            </div>
        <?php endif; ?>

        <div class="field">
            <label for="reorder_level">Low-stock alert at</label>
            <input class="input" id="reorder_level" name="reorder_level" value="<?= e($values['reorder_level']) ?>" inputmode="numeric"<?= invalid_attr($errors, 'reorder_level') ?>>
            <?= field_error($errors, 'reorder_level') ?>
            <p class="help">Flagged as low stock at this number or below.</p>
        </div>

        <div class="field">
            <label for="barcode">Barcode <span class="optional">(optional)</span></label>
            <input class="input" id="barcode" name="barcode" value="<?= e($values['barcode']) ?>" maxlength="50"
                   autocomplete="off"<?= invalid_attr($errors, 'barcode') ?>>
            <?= field_error($errors, 'barcode') ?>
        </div>
    </div>

    <fieldset class="image-picker">
        <legend>Product image</legend>
        <?php if ($hasImage): ?>
            <div class="current-image"><?= product_image($product, 'thumb thumb-lg', 'Current image') ?><span class="muted">Current image</span></div>
        <?php endif; ?>
        <div class="choice-list">
            <?php
            $choices = ($hasImage ? ['keep' => 'Keep the current image'] : [])
                + ['none' => $hasImage ? 'Remove the image' : 'No image', 'upload' => 'Upload from this device', 'url' => 'Use an image link'];
            foreach ($choices as $mode => $label): ?>
                <label class="choice">
                    <input type="radio" name="image_mode" value="<?= e($mode) ?>"<?= $values['image_mode'] === $mode ? ' checked' : '' ?> data-image-mode>
                    <span><?= e($label) ?></span>
                </label>
            <?php endforeach; ?>
        </div>
        <?= field_error($errors, 'image_mode') ?>

        <div class="field image-panel" data-image-panel="upload">
            <label for="image_file">Image file</label>
            <input class="input" id="image_file" name="image_file" type="file" accept="<?= ProductImages::ACCEPT ?>"
                   data-image-file<?= invalid_attr($errors, 'image_file') ?>>
            <?= field_error($errors, 'image_file') ?>
            <p class="help">JPG, PNG, GIF or WebP, up to 5 MB. Large photos are shrunk before uploading.</p>
        </div>

        <div class="field image-panel" data-image-panel="url">
            <label for="image_url">Image link</label>
            <input class="input" id="image_url" name="image_url" type="url" value="<?= e($values['image_url']) ?>" maxlength="500"
                   placeholder="https://…" data-image-url<?= invalid_attr($errors, 'image_url') ?>>
            <?= field_error($errors, 'image_url') ?>
            <p class="help">Paste the address of an image online (right-click the image, then “Copy image address”).
                Images from links need an internet connection to show; uploaded images always show.</p>
        </div>

        <img class="thumb thumb-lg image-preview" alt="Preview of the new image" hidden data-image-preview>
    </fieldset>

    <div class="form-actions">
        <button class="btn btn-primary" type="submit" name="after_save" value="view">Save product</button>
        <?php if (!$isEdit): ?>
            <button class="btn btn-secondary" type="submit" name="after_save" value="add_another">Save and add another</button>
        <?php endif; ?>
        <a class="btn btn-link" href="<?= e($isEdit ? url('products/view.php?id=' . (int) $product['id']) : url('products/index.php')) ?>">Cancel</a>
    </div>
</form>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
