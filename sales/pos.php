<?php

declare(strict_types=1);

use App\Core\AlreadySaved;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Money;
use App\Core\Validator;
use App\Services\CategoryService;
use App\Services\ProductImages;
use App\Services\ProductService;
use App\Services\SalesService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$values = [
    'amount_paid' => '',
    'notes' => '',
    // Saved with the sale, so sending the same sale twice cannot record it twice.
    'form_token' => bin2hex(random_bytes(16)),
];
$cart = [];   // after a refused sale: the cart to show again
$errors = [];
$formError = null;

if (is_post()) {
    Csrf::check();
    foreach (array_keys($values) as $key) {
        $values[$key] = post_value($key);
    }
    if (preg_match('/^[0-9a-f]{32}$/', $values['form_token']) !== 1) {
        $values['form_token'] = bin2hex(random_bytes(16));
    }

    // Each cart line: product, quantity, and the price the cart showed (checked again on saving).
    ['lines' => $lines, 'cart' => $cart, 'error' => $formError] = SalesService::cartFromPost($_POST['items'] ?? null);

    $v = new Validator($_POST);
    $amountPaid = trim($values['amount_paid']) === '' ? null : $v->money('amount_paid', 'Cash received');
    $notes = $v->string('notes', 'Notes', required: false, max: 255);

    if (!$v->fails() && $formError === null) {
        try {
            $saleId = SalesService::create($lines, $amountPaid, $notes, $values['form_token']);
            redirect('sales/pos.php?done=' . $saleId);
        } catch (AlreadySaved $e) {
            redirect('sales/pos.php?done=' . $e->id);
        } catch (DomainException $e) {
            $formError = $e->getMessage();
        }
    }
    $errors = $v->errors();
    http_response_code(422);
}

$doneId = query_int('done');
$done = $doneId === null ? null : SalesService::find($doneId);
$products = ProductService::posData();
$categoryIds = array_flip(array_column($products, 'category'));
$categories = array_filter(CategoryService::options(), static fn (int $id): bool => isset($categoryIds[$id]), ARRAY_FILTER_USE_KEY);
$json = static fn (mixed $data): string => json_encode(
    $data,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
);

$pageTitle = 'New sale';
$activeNav = 'pos';
$pageScripts = ['js/pos.js'];
require APP_ROOT . '/app/Views/layout/header.php';
?>
<?php if ($done !== null && $formError === null): ?>
    <div class="alert alert-success sale-done" role="status">
        <strong>Sale <?= e(sale_number((int) $done['id'])) ?> saved<?= $done['status'] === 'voided' ? ' (since voided)' : '' ?>.</strong>
        Total <?= e(Money::format(Money::fromDecimal($done['total_amount']))) ?>
        · Cash <?= e(Money::format(Money::fromDecimal($done['amount_paid']))) ?>
        · Change <strong><?= e(Money::format(Money::fromDecimal($done['change_given']))) ?></strong>
        · <a href="<?= e(url('receipts/sale.php?id=' . (int) $done['id'])) ?>">Print receipt</a>
        · <a href="<?= e(url('sales/view.php?id=' . (int) $done['id'])) ?>">View sale</a>
    </div>
<?php endif; ?>
<?php if ($formError !== null): ?>
    <div class="alert alert-error" role="alert"><?= e($formError) ?> Nothing was saved.</div>
<?php endif; ?>

<?php if ($products === []): ?>
    <?= empty_state('No products to sell yet', 'Add your products first; they will appear here as buttons.', ['Add a product', url('products/form.php')], 'cart') ?>
<?php else: ?>
<div class="pos" data-pos>
    <?= pos_product_grid($products, $categories) ?>

    <form method="post" class="card pos-cart" id="cart" data-pos-form>
        <?= Csrf::field() ?>
        <input type="hidden" name="form_token" value="<?= e($values['form_token']) ?>">
        <h2 class="card-title">Current sale</h2>
        <p class="muted" data-cart-empty>No items yet. Tap a product to add it.</p>
        <ul class="cart-lines" data-cart-lines></ul>
        <div class="cart-total"><span>Total</span><strong data-cart-total>₱0.00</strong></div>

        <div class="field">
            <label for="amount_paid">Cash received <span class="optional">(optional)</span></label>
            <div class="input-prefix">
                <span aria-hidden="true">₱</span>
                <input class="input" id="amount_paid" name="amount_paid" value="<?= e($values['amount_paid']) ?>" inputmode="decimal"
                       autocomplete="off" placeholder="Exact amount" data-cash<?= invalid_attr($errors, 'amount_paid') ?>>
            </div>
            <?= field_error($errors, 'amount_paid') ?>
            <p class="cart-change" data-cart-change aria-live="polite"></p>
        </div>
        <div class="field">
            <label for="notes">Notes <span class="optional">(optional)</span></label>
            <input class="input" id="notes" name="notes" value="<?= e($values['notes']) ?>" maxlength="255"<?= invalid_attr($errors, 'notes') ?>>
            <?= field_error($errors, 'notes') ?>
        </div>
        <div data-cart-inputs></div>
        <button class="btn btn-primary btn-block btn-lg" type="submit" disabled data-cart-submit><?= icon('cart') ?>Complete sale</button>
        <button class="btn btn-link btn-block" type="button" data-cart-clear>Clear the cart</button>
        <p class="help pos-switch">Customer will pay later? <a href="<?= e(url('utang/new.php')) ?>">Record utang instead</a></p>
    </form>
</div>

<a class="pos-bar" href="#cart" hidden data-pos-bar><span data-pos-bar-text></span><span>Checkout ↓</span></a>
<script type="application/json" id="pos-products"><?= $json($products) ?></script>
<script type="application/json" id="pos-cart"><?= $json($cart) ?></script>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
