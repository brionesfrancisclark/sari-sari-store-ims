<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\ChangedElsewhere;
use App\Core\Csrf;
use App\Core\FieldError;
use App\Core\Validator;
use App\Services\CustomerService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$id = query_int('id');
$customer = $id === null ? null : CustomerService::find($id);
if ($id !== null && $customer === null) {
    not_found('That customer does not exist.');
}
$isEdit = $customer !== null;
$values = [
    'name' => $customer['name'] ?? '',
    'phone' => $customer['phone'] ?? '',
    'address' => $customer['address'] ?? '',
];
$editVersion = $isEdit ? CustomerService::editVersion($customer) : '';
$errors = [];

if (is_post()) {
    Csrf::check();
    $editVersion = post_value('edit_version');   // none sent (a form from before edit versions): not checked
    $v = new Validator($_POST);
    $values['name'] = $v->string('name', 'Name', max: CustomerService::NAME_MAX);
    $values['phone'] = $v->string('phone', 'Contact number', required: false, max: 30,
        pattern: '/^[0-9+()\-\s]*$/', patternMessage: 'Use only numbers, spaces, +, - and brackets.');
    $values['address'] = $v->string('address', 'Address', required: false, max: 255);
    if (!$v->fails()) {
        try {
            if ($isEdit) {
                CustomerService::update($id, $values, $editVersion === '' ? null : $editVersion);
                flash('success', 'Customer details saved.');
            } else {
                $id = CustomerService::create($values);
                flash('success', 'Customer ' . $values['name'] . ' added.');
            }
            redirect(post_value('after_save') === 'utang' ? 'utang/new.php?customer=' . $id : 'customers/view.php?id=' . $id);
        } catch (FieldError $e) {
            $v->addError($e->field, $e->getMessage());
        } catch (ChangedElsewhere $e) {
            // Saved from a form opened before another change: start again from the current details.
            flash('error', $e->getMessage());
            redirect('customers/form.php?id=' . $id);
        }
    }
    $errors = $v->errors();
    http_response_code(422);
}

$pageTitle = $isEdit ? 'Edit customer' : 'Add customer';
$activeNav = 'customers';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<p class="back-link"><a href="<?= e(url($isEdit ? 'customers/view.php?id=' . $id : 'customers/index.php')) ?>"><?= icon('back') ?><?= $isEdit ? e($customer['name']) : 'Customers' ?></a></p>

<form method="post" class="card form-narrow">
    <?= Csrf::field() ?>
    <?php if ($isEdit): ?>
        <input type="hidden" name="edit_version" value="<?= e($editVersion) ?>">
    <?php endif; ?>
    <div class="field">
        <label for="name">Full name</label>
        <input class="input" id="name" name="name" value="<?= e($values['name']) ?>" required maxlength="<?= CustomerService::NAME_MAX ?>"
               autocomplete="off"<?= $isEdit ? '' : ' autofocus' ?><?= invalid_attr($errors, 'name') ?>>
        <?= field_error($errors, 'name') ?>
        <p class="help">Each customer has one account. If two customers share a name, add a detail: “Maria Santos (Purok 2)”.</p>
    </div>
    <div class="field">
        <label for="phone">Contact number <span class="optional">(optional)</span></label>
        <input class="input" id="phone" name="phone" value="<?= e($values['phone']) ?>" maxlength="30" inputmode="tel"
               autocomplete="off" data-pattern-message="Use only numbers, spaces, +, - and brackets." pattern="[0-9+()\-\s]*"<?= invalid_attr($errors, 'phone') ?>>
        <?= field_error($errors, 'phone') ?>
    </div>
    <div class="field">
        <label for="address">Address <span class="optional">(optional)</span></label>
        <input class="input" id="address" name="address" value="<?= e($values['address']) ?>" maxlength="255" autocomplete="off"<?= invalid_attr($errors, 'address') ?>>
        <?= field_error($errors, 'address') ?>
    </div>
    <div class="form-actions">
        <button class="btn btn-primary" type="submit" name="after_save" value="view"><?= $isEdit ? 'Save changes' : 'Save customer' ?></button>
        <?php if (!$isEdit): ?>
            <button class="btn btn-secondary" type="submit" name="after_save" value="utang"><?= icon('notebook') ?>Save and record utang</button>
        <?php endif; ?>
        <a class="btn btn-link" href="<?= e(url($isEdit ? 'customers/view.php?id=' . $id : 'customers/index.php')) ?>">Cancel</a>
    </div>
</form>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
