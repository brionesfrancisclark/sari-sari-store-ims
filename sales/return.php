<?php

declare(strict_types=1);

use App\Core\AlreadySaved;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Money;
use App\Core\Validator;
use App\Services\CustomerService;
use App\Services\ReturnService;
use App\Services\SalesService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

// Return items from a cash sale or an utang: some of them, or part of a quantity.
$id = query_int('sale');
$sale = $id === null ? null : SalesService::find($id);
if ($sale === null) {
    not_found('That sale does not exist.');
}
$isUtang = $sale['type'] === 'credit';
$number = sale_number($id, $sale['type']);
if ($sale['status'] !== 'completed') {
    flash('error', ($isUtang ? 'Utang ' : 'Sale ') . $number . ' was voided, so nothing can be returned from it.');
    redirect('sales/view.php?id=' . $id);
}

$values = ['reason' => '', 'notes' => '', 'form_token' => bin2hex(random_bytes(16))];
$quantities = [];   // sale item id => ['resalable' => text, 'damaged' => text]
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
    $v = new Validator($_POST);
    $reason = $v->choice('reason', 'reason', array_keys(ReturnService::REASONS));
    $notes = $v->string('notes', 'Notes', required: false, max: 255);
    if ($reason === 'other' && $notes === '') {
        $v->addError('notes', 'Explain the reason in the notes.');
    }
    $lines = [];
    $posted = is_array($_POST['items'] ?? null) ? $_POST['items'] : [];
    foreach ($posted as $itemId => $fields) {
        if (!is_array($fields) || preg_match('/^[1-9]\d{0,9}$/', (string) $itemId) !== 1) {
            continue;
        }
        foreach (['resalable', 'damaged'] as $condition) {
            $text = trim(is_string($fields[$condition] ?? null) ? $fields[$condition] : '');
            $quantities[(int) $itemId][$condition] = $text;
            if ($text === '' || $text === '0') {
                continue;
            }
            if (preg_match('/^[1-9]\d{0,5}$/', $text) !== 1) {
                $v->addError("items.{$itemId}.{$condition}", 'Enter a whole number.');
                continue;
            }
            $lines[] = ['sale_item_id' => (int) $itemId, 'quantity' => (int) $text, 'condition' => $condition];
        }
    }
    if (!$v->fails()) {
        if ($lines === []) {
            $formError = 'Enter how many of at least one item are returned.';
        } else {
            try {
                $returnId = ReturnService::create($id, $lines, $reason, $notes, $values['form_token']);
                $saved = ReturnService::find($returnId);
                $refund = Money::fromDecimal($saved['refund_amount']);
                $credit = Money::fromDecimal($saved['credit_amount']);
                flash('success', 'Return ' . return_number($returnId) . ' recorded.'
                    . ($credit > 0 ? ' ' . Money::format($credit) . ' was taken off the utang.' : '')
                    . ($refund > 0 ? ' Give the customer ' . Money::format($refund) . ' in cash.' : ''));
                redirect('receipts/return.php?id=' . $returnId);
            } catch (AlreadySaved $e) {
                flash('info', 'That return was already recorded.');
                redirect('receipts/return.php?id=' . $e->id);
            } catch (DomainException $e) {
                $formError = $e->getMessage();
            }
        }
    }
    $errors = $v->errors();
    http_response_code(422);
}

$items = ReturnService::returnable($id);
$returnableTotal = array_sum(array_column($items, 'returnable'));
$status = $isUtang ? CustomerService::utangStatus($id) : null;

$pageTitle = 'Return items · ' . $number;
$activeNav = $isUtang ? 'utang' : 'sales';
$pageScripts = ['js/return-form.js'];
require APP_ROOT . '/app/Views/layout/header.php';
?>
<p class="back-link"><a href="<?= e(url('sales/view.php?id=' . $id)) ?>"><?= icon('back') ?><?= $isUtang ? 'Utang' : 'Sale' ?> <?= e($number) ?></a></p>

<p class="summary page-intro">
    <?= $isUtang ? 'Utang of <strong>' . e($sale['customer_name']) . '</strong>' : 'Cash sale' ?> on <?= e(format_datetime($sale['created_at'])) ?>.
    Enter how many of each item came back. Items that can be sold again go back into stock; damaged ones are recorded as a stock loss.
    <?= $isUtang
        ? 'Their value comes off what this utang still owes (' . e(Money::format($status['remaining'])) . '); anything more is refunded in cash.'
        : 'Their value is refunded in cash, at the price they were sold for.' ?>
    The original <?= $isUtang ? 'utang' : 'sale' ?> and its receipt are kept as they were.</p>

<?php if ($formError !== null): ?>
    <div class="alert alert-error" role="alert"><?= e($formError) ?> Nothing was saved.</div>
<?php endif; ?>

<?php if ($returnableTotal === 0): ?>
    <?= empty_state('Everything was already returned', 'All the items of this ' . ($isUtang ? 'utang' : 'sale') . ' have been returned.',
        ['Back to the ' . ($isUtang ? 'utang' : 'sale'), url('sales/view.php?id=' . $id)], 'receipt') ?>
<?php else: ?>
<form method="post" class="card" data-return-form data-utang-left="<?= $isUtang ? $status['remaining'] : '' ?>"
      data-confirm="Record this return? The items’ stock and the money are updated at once." data-confirm-button="Record return">
    <?= Csrf::field() ?>
    <input type="hidden" name="form_token" value="<?= e($values['form_token']) ?>">
    <div class="table-wrap">
        <table class="table return-table">
            <thead>
                <tr>
                    <th scope="col">Product</th>
                    <th scope="col" class="num hide-sm">Price</th>
                    <th scope="col" class="num hide-sm">Sold</th>
                    <th scope="col" class="num hide-sm">Returned before</th>
                    <th scope="col" class="num"><span class="hide-sm">Can return</span><span class="show-sm">Left</span></th>
                    <th scope="col" class="num"><span class="hide-sm">Resalable</span><span class="show-sm">Good</span></th>
                    <th scope="col" class="num"><span class="hide-sm">Damaged</span><span class="show-sm">Bad</span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $item): ?>
                    <?php $itemId = $item['id']; $price = Money::fromDecimal($item['unit_price']); ?>
                    <tr data-return-line data-price="<?= $price ?>" data-max="<?= $item['returnable'] ?>">
                        <td><?= e($item['product_name']) ?> <span class="muted"><?= e($item['unit']) ?></span>
                            <span class="product-meta show-sm"><?= e(Money::format($price)) ?> · <?= number_format($item['quantity']) ?> sold</span></td>
                        <td class="num hide-sm"><?= e(Money::format($price)) ?></td>
                        <td class="num hide-sm"><?= number_format($item['quantity']) ?></td>
                        <td class="num hide-sm"><?= number_format($item['returned_qty']) ?></td>
                        <td class="num"><strong><?= number_format($item['returnable']) ?></strong></td>
                        <?php foreach (['resalable', 'damaged'] as $condition): ?>
                            <?php $field = "items.{$itemId}.{$condition}"; $inputId = "q-{$itemId}-{$condition}"; ?>
                            <td class="num">
                                <?php if ($item['returnable'] > 0): ?>
                                    <label class="sr-only" for="<?= e($inputId) ?>"><?= e(ucfirst($condition)) ?> <?= e($item['product_name']) ?></label>
                                    <input class="input input-sm" id="<?= e($inputId) ?>" name="items[<?= $itemId ?>][<?= $condition ?>]"
                                           value="<?= e($quantities[$itemId][$condition] ?? '') ?>" inputmode="numeric" autocomplete="off"
                                           placeholder="0" size="4" data-return-qty<?= invalid_attr($errors, $field) ?>>
                                    <?= field_error($errors, $field) ?>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="help show-sm">Good: can be sold again, goes back to stock. Bad: damaged, not for sale.</p>
    <p class="line-info" data-return-summary aria-live="polite"></p>

    <div class="form-grid">
        <div class="field">
            <label for="reason">Reason for the return</label>
            <select class="input" id="reason" name="reason" required<?= invalid_attr($errors, 'reason') ?>>
                <option value="">Choose a reason</option>
                <?php foreach (ReturnService::REASONS as $key => $label): ?>
                    <option value="<?= e($key) ?>"<?= $values['reason'] === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <?= field_error($errors, 'reason') ?>
        </div>
        <div class="field">
            <label for="notes">Notes <span class="optional">(required for “Other”)</span></label>
            <input class="input" id="notes" name="notes" value="<?= e($values['notes']) ?>" maxlength="255"
                   placeholder="e.g. Can was dented"<?= invalid_attr($errors, 'notes') ?>>
            <?= field_error($errors, 'notes') ?>
        </div>
    </div>
    <button class="btn btn-primary" type="submit"><?= icon('receipt') ?>Record return</button>
</form>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
