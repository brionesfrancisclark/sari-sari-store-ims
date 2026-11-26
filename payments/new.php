<?php

declare(strict_types=1);

// Collect payment: money a customer pays on their utang. Full or partial; split across one or
// more utang (oldest first unless changed). Never more than the balance; saved only once.

use App\Core\AlreadySaved;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Money;
use App\Core\Validator;
use App\Services\CustomerService;
use App\Services\PaymentService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$customerId = query_int('customer');
if ($customerId === null && query_string('customer_name') !== '') {
    $found = CustomerService::findByName(query_string('customer_name'));
    if ($found !== null) {
        redirect('payments/new.php?customer=' . (int) $found['id']);
    }
    flash('error', 'No customer has the name “' . query_string('customer_name') . '”.');
    redirect('payments/new.php');
}
$customer = $customerId === null ? null : CustomerService::find($customerId);
if ($customerId !== null && $customer === null) {
    not_found('That customer does not exist.');
}

$values = ['amount' => '', 'notes' => '', 'form_token' => bin2hex(random_bytes(16))];
$parts = [];
$errors = [];
$formError = null;

if ($customer !== null && is_post()) {
    Csrf::check();
    foreach (array_keys($values) as $key) {
        $values[$key] = post_value($key);
    }
    if (preg_match('/^[0-9a-f]{32}$/', $values['form_token']) !== 1) {
        $values['form_token'] = bin2hex(random_bytes(16));
    }
    $v = new Validator($_POST);
    $amount = $v->money('amount', 'Amount received');
    $notes = $v->string('notes', 'Notes', required: false, max: 255);

    // How the payment is split: alloc[utang id] = amount. All blank: oldest first.
    $split = [];
    foreach (is_array($_POST['alloc'] ?? null) ? $_POST['alloc'] : [] as $saleId => $text) {
        $parts[(string) $saleId] = is_string($text) ? trim($text) : '';
        if (!is_string($text) || trim($text) === '') {
            continue;
        }
        $part = Money::parse($text);
        if ($part === null || preg_match('/^\d{1,9}$/', (string) $saleId) !== 1) {
            $formError = 'A part of the payment is not a valid amount, e.g. 100 or 100.50.';
            continue;
        }
        if ($part > 0) {
            $split[(int) $saleId] = $part;
        }
    }

    if (!$v->fails() && $formError === null && $amount !== null) {
        try {
            $paymentId = PaymentService::create($customerId, $amount, $split, $notes, $values['form_token']);
            flash('success', 'Payment ' . payment_number($paymentId) . ' of ' . Money::format($amount) . ' saved.');
            redirect('receipts/payment.php?id=' . $paymentId);
        } catch (AlreadySaved $e) {
            redirect('receipts/payment.php?id=' . $e->id);
        } catch (DomainException $e) {
            $formError = $e->getMessage();
        }
    }
    $errors = $v->errors();
    http_response_code(422);
    $customer = CustomerService::find($customerId);
}

$open = $customer === null ? [] : PaymentService::openUtang($customerId);
$owing = $customer === null ? CustomerService::search(['q' => '', 'status' => 'owing', 'sort' => 'balance'], 1) : null;
$customers = $customer === null ? CustomerService::options() : [];

$pageTitle = 'Collect payment';
$activeNav = 'payment-new';
$pageScripts = ['js/payment.js'];
require APP_ROOT . '/app/Views/layout/header.php';
?>
<?php if ($customer === null): ?>
    <p class="summary page-intro">Choose the customer who is paying.</p>
    <form class="filters filters-pick" method="get" role="search">
        <div class="field">
            <label for="customer_name">Customer</label>
            <input class="input" id="customer_name" name="customer_name" list="customer-options" autocomplete="off" required
                   maxlength="<?= CustomerService::NAME_MAX ?>" placeholder="Type to find the customer" autofocus>
            <datalist id="customer-options">
                <?php foreach ($customers as $c): ?><option value="<?= e($c['name']) ?>"></option><?php endforeach; ?>
            </datalist>
        </div>
        <div class="filters-actions"><button class="btn btn-primary" type="submit">Continue</button></div>
    </form>

    <h2 class="section-title">Customers who owe</h2>
    <?php if ($owing['rows'] === []): ?>
        <?= empty_state('Nobody owes anything', 'Every utang has been paid.', null, 'cash') ?>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th scope="col">Customer</th><th scope="col" class="num">Balance</th><th scope="col" class="row-actions"><span class="sr-only">Collect</span></th></tr></thead>
                <tbody>
                    <?php foreach ($owing['rows'] as $c): ?>
                        <tr>
                            <td><a href="<?= e(url('customers/view.php?id=' . (int) $c['id'])) ?>"><?= e($c['name']) ?></a>
                                <span class="product-meta"><?= e(customer_number((int) $c['id'])) ?></span></td>
                            <td class="num"><strong><?= e(Money::format($c['balance'])) ?></strong></td>
                            <td class="row-actions"><a class="btn btn-primary btn-sm" href="<?= e(url('payments/new.php?customer=' . (int) $c['id'])) ?>"><?= icon('cash') ?>Collect</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($owing['total'] > count($owing['rows'])): ?>
            <p class="help"><a href="<?= e(url('customers/index.php?status=owing&sort=balance')) ?>">See all <?= (int) $owing['total'] ?> customers who owe</a></p>
        <?php endif; ?>
    <?php endif; ?>
<?php else: ?>
    <p class="back-link"><a href="<?= e(url('customers/view.php?id=' . $customerId)) ?>"><?= icon('back') ?><?= e($customer['name']) ?></a></p>
    <?php if ($formError !== null): ?>
        <div class="alert alert-error" role="alert"><?= e($formError) ?> Nothing was saved.</div>
    <?php endif; ?>

    <?php if ($customer['balance'] <= 0): ?>
        <?= empty_state($customer['name'] . ' owes nothing', 'There is no balance to collect.', ['Back to the customer', url('customers/view.php?id=' . $customerId)], 'cash') ?>
    <?php else: ?>
        <form method="post" class="payment-form" data-payment-form data-balance="<?= $customer['balance'] ?>">
            <?= Csrf::field() ?>
            <input type="hidden" name="form_token" value="<?= e($values['form_token']) ?>">
            <div class="grid grid-2">
                <section class="card">
                    <h2 class="card-title"><?= e($customer['name']) ?></h2>
                    <p class="muted"><?= e(customer_number($customerId)) ?> · <?= e(plural(count($open), 'unpaid utang', 'unpaid utang')) ?></p>
                    <dl class="stats stats-2">
                        <div><dt>Outstanding balance</dt><dd class="text-danger"><?= e(Money::format($customer['balance'])) ?></dd></div>
                        <div><dt>Remaining after this payment</dt><dd data-payment-left><?= e(Money::format($customer['balance'])) ?></dd></div>
                    </dl>
                </section>
                <section class="card">
                    <div class="field">
                        <label for="amount">Amount received</label>
                        <div class="input-prefix">
                            <span aria-hidden="true">₱</span>
                            <input class="input input-lg" id="amount" name="amount" value="<?= e($values['amount']) ?>" inputmode="decimal" autocomplete="off"
                                   required autofocus placeholder="0.00" data-payment-amount<?= invalid_attr($errors, 'amount') ?>>
                        </div>
                        <?= field_error($errors, 'amount') ?>
                        <p class="help">At most <?= e(Money::format($customer['balance'])) ?>.
                            <button class="btn btn-link btn-sm" type="button" data-payment-full>Pay the full balance</button></p>
                    </div>
                    <div class="field">
                        <label for="notes">Notes <span class="optional">(optional)</span></label>
                        <input class="input" id="notes" name="notes" value="<?= e($values['notes']) ?>" maxlength="255"<?= invalid_attr($errors, 'notes') ?>>
                        <?= field_error($errors, 'notes') ?>
                    </div>
                    <button class="btn btn-primary btn-block btn-lg" type="submit"><?= icon('cash') ?>Save payment</button>
                </section>
            </div>

            <h2 class="section-title">Apply the payment to</h2>
            <p class="section-help muted">Filled in oldest utang first. Change the amounts to pay specific utang; they must add up to the payment.</p>
            <div class="table-wrap">
                <table class="table allocation-table">
                    <thead>
                        <tr>
                            <th scope="col">Utang</th>
                            <th scope="col" class="hide-sm">Date</th>
                            <th scope="col" class="num hide-sm">Amount</th>
                            <th scope="col" class="num hide-sm">Paid</th>
                            <th scope="col" class="num">Balance</th>
                            <th scope="col" class="num">Apply now</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($open as $u): ?>
                            <tr>
                                <td class="nowrap"><a href="<?= e(url('sales/view.php?id=' . $u['id'])) ?>"><?= e(sale_number($u['id'], 'credit')) ?></a>
                                    <?= utang_status_badge($u['payment_status']) ?>
                                    <span class="product-meta show-sm"><?= e(format_datetime($u['created_at'], 'M j, Y')) ?></span></td>
                                <td class="nowrap hide-sm"><?= e(format_datetime($u['created_at'], 'M j, Y g:i A')) ?></td>
                                <td class="num hide-sm"><?= e(Money::format(Money::fromDecimal($u['total_amount']))) ?></td>
                                <td class="num hide-sm"><?= e(Money::format($u['paid'])) ?></td>
                                <td class="num"><strong><?= e(Money::format($u['remaining'])) ?></strong></td>
                                <td class="num">
                                    <label class="sr-only" for="alloc-<?= $u['id'] ?>">Apply to <?= e(sale_number($u['id'], 'credit')) ?></label>
                                    <input class="input input-sm num" id="alloc-<?= $u['id'] ?>" name="alloc[<?= $u['id'] ?>]" inputmode="decimal" autocomplete="off"
                                           value="<?= e($parts[(string) $u['id']] ?? '') ?>" data-alloc data-remaining="<?= $u['remaining'] ?>" placeholder="0.00">
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th scope="row" colspan="2" class="hide-sm"></th>
                            <th scope="row" class="hide-sm"></th>
                            <th scope="row" colspan="2" class="num">Total applied</th>
                            <td class="num"><strong data-alloc-total>₱0.00</strong>
                                <span class="product-meta" data-alloc-check aria-live="polite"></span></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p class="help"><button class="btn btn-link btn-sm" type="button" data-alloc-reset>Fill in oldest first again</button></p>
        </form>
    <?php endif; ?>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
