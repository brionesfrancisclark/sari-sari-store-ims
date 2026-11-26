<?php

declare(strict_types=1);

use App\Core\AlreadySaved;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Money;
use App\Core\Validator;
use App\Services\ProductService;
use App\Services\RestockService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$today = date('Y-m-d');
$products = ProductService::pickerData(activeOnly: true);
$blankLine = ['product' => '', 'quantity' => '', 'unit_cost' => '', 'line_total' => ''];

// Coming from a product's page (?product=5): that product starts the first line.
$firstProduct = '';
$productId = query_int('product');
foreach ($products as $option) {
    if ($option['id'] === $productId) {
        $firstProduct = $option['name'];
    }
}

$values = [
    'purchased_on' => $today,
    'supplier' => '',
    'reference_no' => '',
    'remarks' => '',
    // Saved with the stock-in, so sending the same form twice cannot record it twice.
    'form_token' => bin2hex(random_bytes(16)),
    'lines' => [['product' => $firstProduct] + $blankLine, $blankLine, $blankLine],
];
$errors = [];
$lineErrors = [];
$formError = null;

if (is_post()) {
    Csrf::check();
    foreach (['purchased_on', 'supplier', 'reference_no', 'remarks', 'form_token'] as $key) {
        $values[$key] = post_value($key);
    }
    if (preg_match('/^[0-9a-f]{32}$/', $values['form_token']) !== 1) {
        $values['form_token'] = bin2hex(random_bytes(16));
    }
    $values['lines'] = [];
    $rawLines = is_array($_POST['lines'] ?? null) ? array_values($_POST['lines']) : [];
    foreach (array_slice($rawLines, 0, RestockService::MAX_LINES + 1) as $raw) {
        $line = $blankLine;
        foreach (array_keys($line) as $key) {
            $line[$key] = is_array($raw) && is_string($raw[$key] ?? null) ? $raw[$key] : '';
        }
        $values['lines'][] = $line;
    }

    $v = new Validator($_POST);
    $header = [
        'purchased_on' => $v->date('purchased_on', 'Purchase date', '2000-01-01', $today),
        'supplier' => $v->string('supplier', 'Supplier', required: false, max: 100),
        'reference_no' => $v->string('reference_no', 'Receipt number', required: false, max: 50),
        'remarks' => $v->string('remarks', 'Notes', required: false, max: 255),
        'form_token' => $values['form_token'],
    ];

    $lines = [];
    foreach ($values['lines'] as $i => $line) {
        if (trim(implode('', $line)) === '') {
            continue; // an unused row
        }
        $lv = new Validator($line);
        $name = $lv->string('product', 'Product', max: ProductService::NAME_MAX);
        $product = $name === '' ? null : ProductService::findByNameOrBarcode($name);
        if ($name !== '' && $product === null) {
            $lv->addError('product', 'No product has this name or barcode.');
        } elseif ($product !== null && (int) $product['is_active'] === 0) {
            $lv->addError('product', 'This product is archived. Restore it first.');
        }
        $qty = $lv->quantity('quantity', 'Quantity');
        // The total paid is what counts; a cost per unit alone is multiplied out.
        $total = null;
        if (trim($line['line_total']) !== '') {
            $total = $lv->money('line_total', 'Total cost');
        } elseif (trim($line['unit_cost']) !== '') {
            $unitCost = $lv->money('unit_cost', 'Cost per unit', Money::COST_DECIMALS);
            if ($unitCost !== null && $qty !== null) {
                $total = Money::costTimesQty($unitCost, $qty);
            }
        } else {
            $lv->addError('unit_cost', 'Enter the cost per unit or the total cost.');
        }
        if ($lv->fails()) {
            $lineErrors[$i] = $lv->errors();
            continue;
        }
        $lines[] = ['product_id' => (int) $product['id'], 'quantity' => $qty, 'line_total' => $total];
    }
    if ($lines === [] && $lineErrors === []) {
        $formError = 'Add at least one item: a product, its quantity and its cost.';
    }

    if (!$v->fails() && $lineErrors === [] && $formError === null) {
        try {
            $id = RestockService::create($header, $lines);
            flash('success', 'Stock in #' . $id . ' saved: ' . plural(count($lines), 'item') . ', '
                . Money::format(array_sum(array_column($lines, 'line_total'))) . ' in all. Stock and purchase prices are updated.');
            redirect('restocks/view.php?id=' . $id);
        } catch (AlreadySaved $e) {
            flash('info', 'This stock-in was already saved.');
            redirect('restocks/view.php?id=' . $e->id);
        } catch (DomainException $e) {
            $formError = $e->getMessage();
        }
    }
    $errors = $v->errors();
    http_response_code(422);
}

if ($values['lines'] === []) {
    $values['lines'][] = $blankLine;
}

/** One item row of the form. $i is the row number, or __INDEX__ in the template for new rows. */
$renderLine = static function (int|string $i, array $line, array $errors): string {
    $id = static fn (string $field): string => "line-{$i}-{$field}";
    $name = static fn (string $field): string => "lines[{$i}][{$field}]";
    $error = static function (string $field) use ($errors, $id): string {
        return isset($errors[$field]) ? '<p class="field-error" id="' . e($id($field)) . '-error">' . e($errors[$field]) . '</p>' : '';
    };
    $invalid = static function (string $field) use ($errors, $id): string {
        return isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="' . e($id($field)) . '-error"' : '';
    };
    ob_start(); ?>
    <div class="line" data-line>
        <div class="field line-product">
            <label class="line-label" for="<?= e($id('product')) ?>">Product</label>
            <input class="input" id="<?= e($id('product')) ?>" name="<?= e($name('product')) ?>" value="<?= e($line['product']) ?>"
                   list="product-options" autocomplete="off" placeholder="Name or barcode" data-line-product<?= $invalid('product') ?>>
            <p class="line-info" data-line-info></p>
            <?= $error('product') ?>
        </div>
        <div class="field">
            <label class="line-label" for="<?= e($id('quantity')) ?>">Quantity</label>
            <input class="input" id="<?= e($id('quantity')) ?>" name="<?= e($name('quantity')) ?>" value="<?= e($line['quantity']) ?>"
                   inputmode="tel" autocomplete="off" placeholder="e.g. 24 or 2x24" data-line-qty<?= $invalid('quantity') ?>>
            <?= $error('quantity') ?>
        </div>
        <div class="field">
            <label class="line-label" for="<?= e($id('unit_cost')) ?>">Cost per unit</label>
            <div class="input-prefix">
                <span aria-hidden="true">₱</span>
                <input class="input" id="<?= e($id('unit_cost')) ?>" name="<?= e($name('unit_cost')) ?>" value="<?= e($line['unit_cost']) ?>"
                       inputmode="decimal" autocomplete="off" data-line-cost<?= $invalid('unit_cost') ?>>
            </div>
            <?= $error('unit_cost') ?>
        </div>
        <div class="field line-total-field">
            <label class="line-label" for="<?= e($id('line_total')) ?>">Total cost</label>
            <div class="input-prefix">
                <span aria-hidden="true">₱</span>
                <input class="input" id="<?= e($id('line_total')) ?>" name="<?= e($name('line_total')) ?>" value="<?= e($line['line_total']) ?>"
                       inputmode="decimal" autocomplete="off" data-line-total<?= $invalid('line_total') ?>>
            </div>
            <?= $error('line_total') ?>
        </div>
        <button class="icon-btn line-remove" type="button" aria-label="Remove this item" data-remove-line><?= icon('trash') ?></button>
    </div>
    <?php return (string) ob_get_clean();
};

$suppliers = RestockService::suppliers();
$pageTitle = 'Stock in';
$activeNav = 'stock-in';
$pageScripts = ['js/products.js', 'js/stock-in.js'];
require APP_ROOT . '/app/Views/layout/header.php';
?>
<div class="page-head">
    <p class="summary">Record stock you bought. Saving adds it to each product’s stock and updates its purchase price.</p>
    <a class="btn btn-secondary" href="<?= e(url('restocks/index.php')) ?>"><?= icon('history') ?>Past stock-ins</a>
</div>

<?php if ($formError !== null): ?>
    <div class="alert alert-error" role="alert"><?= e($formError) ?></div>
<?php elseif ($errors !== [] || $lineErrors !== []): ?>
    <div class="alert alert-error" role="alert">Please fix the highlighted fields. Nothing was saved yet.</div>
<?php endif; ?>

<form method="post" class="card" data-stock-in>
    <?= Csrf::field() ?>
    <input type="hidden" name="form_token" value="<?= e($values['form_token']) ?>">

    <div class="form-grid form-grid-3">
        <div class="field">
            <label for="purchased_on">Purchase date</label>
            <input class="input" type="date" id="purchased_on" name="purchased_on" value="<?= e($values['purchased_on']) ?>"
                   max="<?= e($today) ?>" required<?= invalid_attr($errors, 'purchased_on') ?>>
            <?= field_error($errors, 'purchased_on') ?>
        </div>
        <div class="field">
            <label for="supplier">Supplier <span class="optional">(optional)</span></label>
            <input class="input" id="supplier" name="supplier" value="<?= e($values['supplier']) ?>" maxlength="100"
                   list="supplier-options" placeholder="e.g. Puregold, palengke"<?= invalid_attr($errors, 'supplier') ?>>
            <datalist id="supplier-options">
                <?php foreach ($suppliers as $supplier): ?>
                    <option value="<?= e($supplier) ?>"></option>
                <?php endforeach; ?>
            </datalist>
            <?= field_error($errors, 'supplier') ?>
        </div>
        <div class="field">
            <label for="reference_no">Receipt number <span class="optional">(optional)</span></label>
            <input class="input" id="reference_no" name="reference_no" value="<?= e($values['reference_no']) ?>" maxlength="50"<?= invalid_attr($errors, 'reference_no') ?>>
            <?= field_error($errors, 'reference_no') ?>
        </div>
    </div>

    <h2 class="section-title">Items</h2>
    <p class="help section-help">Type a product name or barcode. Bought by the box? Enter the quantity as boxes × pieces,
        like <strong>2x24</strong>. Enter either the cost per unit or the total you paid; the other is filled in for you.</p>

    <div class="lines" data-lines>
        <div class="line line-head" aria-hidden="true">
            <span>Product</span><span>Quantity</span><span>Cost per unit</span><span>Total cost</span><span></span>
        </div>
        <?php foreach ($values['lines'] as $i => $line): ?>
            <?= $renderLine($i, $line, $lineErrors[$i] ?? []) ?>
        <?php endforeach; ?>
    </div>
    <template data-line-template><?= $renderLine('__INDEX__', $blankLine, []) ?></template>
    <button class="btn btn-secondary btn-sm" type="button" data-add-line><?= icon('plus') ?>Add another item</button>

    <div class="field notes-field">
        <label for="remarks">Notes <span class="optional">(optional)</span></label>
        <input class="input" id="remarks" name="remarks" value="<?= e($values['remarks']) ?>" maxlength="255"<?= invalid_attr($errors, 'remarks') ?>>
        <?= field_error($errors, 'remarks') ?>
    </div>

    <div class="form-footer">
        <p class="grand-total" data-grand-total aria-live="polite"></p>
        <button class="btn btn-primary" type="submit"><?= icon('stock-in') ?>Save stock in</button>
    </div>
</form>
<?= product_picker_data($products) ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
