<?php

declare(strict_types=1);

// Record utang: a new or existing customer takes products now and pays later. Opened from a
// customer's page it is "Add items to existing utang": same customer, same continuous ledger,
// a new utang with its own number; the balance grows by its total.

use App\Core\AlreadySaved;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\FieldError;
use App\Core\Money;
use App\Core\Validator;
use App\Services\CategoryService;
use App\Services\CustomerService;
use App\Services\ProductService;
use App\Services\SalesService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$preselected = query_int('customer') === null ? null : CustomerService::find((int) query_int('customer'));
$values = [
    'who' => 'existing',
    'customer_name' => $preselected['name'] ?? '',
    'new_name' => '',
    'new_phone' => '',
    'new_address' => '',
    'notes' => '',
    'form_token' => bin2hex(random_bytes(16)),
];
$cart = [];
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
    ['lines' => $lines, 'cart' => $cart, 'error' => $formError] = SalesService::cartFromPost($_POST['items'] ?? null);

    $v = new Validator($_POST);
    $who = $v->choice('who', 'Customer', ['existing', 'new']);
    $customer = null;
    if ($who === 'new') {
        $customer = [
            'name' => $v->string('new_name', 'Name', max: CustomerService::NAME_MAX),
            'phone' => $v->string('new_phone', 'Contact number', required: false, max: 30,
                pattern: '/^[0-9+()\-\s]*$/', patternMessage: 'Use only numbers, spaces, +, - and brackets.'),
            'address' => $v->string('new_address', 'Address', required: false, max: 255),
        ];
        if ($customer['name'] !== '' && CustomerService::findByName($customer['name']) !== null) {
            $v->addError('new_name', 'This customer already exists. Choose “Existing customer” and pick the name, so all their utang stay in one account.');
        }
    } elseif ($who === 'existing') {
        $name = $v->string('customer_name', 'Customer', max: CustomerService::NAME_MAX);
        $found = $name === '' ? null : CustomerService::findByName($name);
        if ($name !== '' && $found === null) {
            $v->addError('customer_name', 'No customer has this name. Pick one from the list, or choose “New customer”.');
        }
        $customer = $found === null ? null : (int) $found['id'];
    }
    $notes = $v->string('notes', 'Notes', required: false, max: 255);

    if (!$v->fails() && $formError === null && $customer !== null) {
        try {
            $saleId = SalesService::createUtang($customer, $lines, $notes, $values['form_token']);
            flash('success', 'Utang ' . sale_number($saleId, 'credit') . ' saved. The items were taken out of stock.');
            redirect('receipts/sale.php?id=' . $saleId);
        } catch (AlreadySaved $e) {
            redirect('receipts/sale.php?id=' . $e->id);
        } catch (FieldError $e) {
            $v->addError($e->field === 'name' ? 'new_name' : $e->field, $e->getMessage());
        } catch (DomainException $e) {
            $formError = $e->getMessage();
        }
    }
    $errors = $v->errors();
    http_response_code(422);
}

$current = $values['who'] === 'existing' && $values['customer_name'] !== '' ? CustomerService::findByName($values['customer_name']) : null;
$isAdding = $current !== null && $current['balance'] > 0;
$products = ProductService::posData();
$categoryIds = array_flip(array_column($products, 'category'));
$categories = array_filter(CategoryService::options(), static fn (int $id): bool => isset($categoryIds[$id]), ARRAY_FILTER_USE_KEY);
$customers = CustomerService::options();

$pageTitle = $isAdding ? 'Add items to existing utang' : 'Record utang';
$activeNav = 'utang-new';
$pageScripts = ['js/pos.js', 'js/utang.js'];
require APP_ROOT . '/app/Views/layout/header.php';
?>
<?php if ($formError !== null): ?>
    <div class="alert alert-error" role="alert"><?= e($formError) ?> Nothing was saved.</div>
<?php elseif ($errors !== []): ?>
    <div class="alert alert-error" role="alert">Please check the customer details. Nothing was saved.</div>
<?php endif; ?>
<p class="summary page-intro">The customer takes the products now and pays later. They leave stock at once, and the
    total is added to the customer’s balance. It is not counted as cash until it is paid
    (<a href="<?= e(url('payments/new.php')) ?>">Collect payment</a>).</p>

<?php if ($products === []): ?>
    <?= empty_state('No products yet', 'Add your products first; they will appear here as buttons.', ['Add a product', url('products/form.php')], 'box') ?>
<?php else: ?>
<div class="pos" data-pos>
    <?= pos_product_grid($products, $categories, false) ?>

    <form method="post" class="card pos-cart" id="cart" data-pos-form data-utang-form data-confirm-button="Save utang" data-confirm-title="Review the utang">
        <?= Csrf::field() ?>
        <input type="hidden" name="form_token" value="<?= e($values['form_token']) ?>">
        <h2 class="card-title">Utang</h2>

        <fieldset class="customer-pick">
            <legend class="field-label">Customer</legend>
            <div class="choice-list">
                <label class="choice"><input type="radio" name="who" value="existing"<?= $values['who'] !== 'new' ? ' checked' : '' ?> data-who>Existing customer</label>
                <label class="choice"><input type="radio" name="who" value="new"<?= $values['who'] === 'new' ? ' checked' : '' ?> data-who>New customer</label>
            </div>
            <div class="field" data-who-panel="existing"<?= $values['who'] === 'new' ? ' hidden' : '' ?>>
                <label for="customer_name">Customer name</label>
                <input class="input" id="customer_name" name="customer_name" value="<?= e($values['customer_name']) ?>" list="customer-options"
                       autocomplete="off" maxlength="<?= CustomerService::NAME_MAX ?>" placeholder="Type to find the customer" required
                       <?= $preselected === null && $values['customer_name'] === '' ? 'autofocus' : '' ?> data-customer-input<?= invalid_attr($errors, 'customer_name') ?>>
                <?= field_error($errors, 'customer_name') ?>
                <datalist id="customer-options">
                    <?php foreach ($customers as $c): ?><option value="<?= e($c['name']) ?>"></option><?php endforeach; ?>
                </datalist>
            </div>
            <div data-who-panel="new"<?= $values['who'] === 'new' ? '' : ' hidden' ?>>
                <div class="field">
                    <label for="new_name">Full name</label>
                    <input class="input" id="new_name" name="new_name" value="<?= e($values['new_name']) ?>" maxlength="<?= CustomerService::NAME_MAX ?>"
                           autocomplete="off" required<?= invalid_attr($errors, 'new_name') ?>>
                    <?= field_error($errors, 'new_name') ?>
                </div>
                <div class="field">
                    <label for="new_phone">Contact number <span class="optional">(optional)</span></label>
                    <input class="input" id="new_phone" name="new_phone" value="<?= e($values['new_phone']) ?>" maxlength="30" inputmode="tel"
                           autocomplete="off" pattern="[0-9+()\-\s]*" data-pattern-message="Use only numbers, spaces, +, - and brackets."<?= invalid_attr($errors, 'new_phone') ?>>
                    <?= field_error($errors, 'new_phone') ?>
                </div>
                <div class="field">
                    <label for="new_address">Address <span class="optional">(optional)</span></label>
                    <input class="input" id="new_address" name="new_address" value="<?= e($values['new_address']) ?>" maxlength="255" autocomplete="off">
                </div>
            </div>
        </fieldset>

        <div class="balance-preview" data-balance-preview aria-live="polite"<?= $current === null ? ' hidden' : '' ?>>
            <div><span>Current balance</span><strong data-balance-current><?= $current === null ? '' : e(Money::format($current['balance'])) ?></strong></div>
            <div><span>This utang</span><strong data-balance-new>₱0.00</strong></div>
            <div class="balance-total"><span>New balance</span><strong data-balance-after><?= $current === null ? '' : e(Money::format($current['balance'])) ?></strong></div>
        </div>

        <p class="muted" data-cart-empty>No items yet. Tap a product to add it.</p>
        <ul class="cart-lines" data-cart-lines></ul>
        <div class="cart-total"><span>Total utang</span><strong data-cart-total>₱0.00</strong></div>
        <div class="field">
            <label for="notes">Notes <span class="optional">(optional)</span></label>
            <input class="input" id="notes" name="notes" value="<?= e($values['notes']) ?>" maxlength="255"<?= invalid_attr($errors, 'notes') ?>>
            <?= field_error($errors, 'notes') ?>
        </div>
        <div data-cart-inputs></div>
        <button class="btn btn-primary btn-block btn-lg" type="submit" disabled data-cart-submit><?= icon('notebook') ?>Save utang</button>
        <button class="btn btn-link btn-block" type="button" data-cart-clear>Clear the cart</button>
    </form>
</div>

<a class="pos-bar" href="#cart" hidden data-pos-bar><span data-pos-bar-text></span><span>Save ↓</span></a>
<script type="application/json" id="pos-products"><?= json_data($products) ?></script>
<script type="application/json" id="pos-cart"><?= json_data($cart) ?></script>
<script type="application/json" id="utang-customers"><?= json_data($customers) ?></script>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
