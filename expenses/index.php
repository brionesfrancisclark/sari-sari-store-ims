<?php

declare(strict_types=1);

// Operating expenses: what turns gross profit into net profit. Record by date and category; a
// mistaken one is voided (kept on record), never deleted.

use App\Core\AlreadySaved;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Money;
use App\Core\Validator;
use App\Services\ExpenseService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$values = ['spent_on' => date('Y-m-d'), 'category' => '', 'description' => '', 'amount' => '', 'form_token' => bin2hex(random_bytes(16))];
$errors = [];

if (is_post()) {
    Csrf::check();
    if (post_value('action') === 'void') {
        $id = (int) post_value('id');
        $reason = trim(post_value('void_reason'));
        if ($reason === '' || mb_strlen($reason) > 255) {
            flash('error', 'Give a reason (up to 255 characters) for voiding the expense.');
        } else {
            try {
                ExpenseService::void($id, $reason);
                flash('success', 'Expense voided. It no longer counts in net profit.');
            } catch (DomainException $e) {
                flash('error', $e->getMessage());
            }
        }
        redirect(safe_internal_path(post_value('return')) ?? 'expenses/index.php');
    }

    foreach (array_keys($values) as $key) {
        $values[$key] = post_value($key);
    }
    if (preg_match('/^[0-9a-f]{32}$/', $values['form_token']) !== 1) {
        $values['form_token'] = bin2hex(random_bytes(16));
    }
    $v = new Validator($_POST);
    $data = [
        'spent_on' => $v->date('spent_on', 'Date', max: date('Y-m-d')),
        'category' => $v->string('category', 'Category', max: 50),
        'description' => $v->string('description', 'Description', required: false, max: 255),
        'amount' => $v->money('amount', 'Amount'),
    ];
    if ($data['amount'] === 0) {
        $v->addError('amount', 'Enter an amount above ₱0.00.');
    }
    if (!$v->fails()) {
        try {
            ExpenseService::create($data, $values['form_token']);
            flash('success', 'Expense of ' . Money::format($data['amount']) . ' (' . $data['category'] . ') saved.');
        } catch (AlreadySaved) {
            // Sent twice: it is saved once.
        }
        redirect('expenses/index.php');
    }
    $errors = $v->errors();
    http_response_code(422);
}

$status = query_string('status');
$from = query_date('from');
$to = query_date('to');
if ($from !== null && $to !== null && $from > $to) {
    [$from, $to] = [$to, $from];
}
$filters = ['q' => mb_substr(query_string('q'), 0, 100), 'status' => in_array($status, ['all', 'recorded', 'voided'], true) ? $status : 'all', 'from' => $from, 'to' => $to];
$isFiltered = $filters['q'] !== '' || $filters['status'] !== 'all' || $from !== null || $to !== null;
$page = query_int('page') ?? 1;
$result = ExpenseService::search($filters, $page);
$monthTotal = ExpenseService::search(['from' => date('Y-m-01'), 'to' => date('Y-m-d')], 1)['sum'];
$categories = ExpenseService::categories();

$pageTitle = 'Expenses';
$activeNav = 'expenses';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<p class="summary page-intro">Operating expenses such as rent, electricity, water and wages. Net profit in the
    <a href="<?= e(url('reports/sales.php')) ?>">Cash &amp; profit</a> report is gross profit minus these, so record them all.
    Stock you buy is <em>not</em> an expense here: record it with <a href="<?= e(url('restocks/new.php')) ?>">Stock in</a>.</p>

<div class="grid grid-2">
    <form method="post" class="card" id="add">
        <?= Csrf::field() ?>
        <input type="hidden" name="form_token" value="<?= e($values['form_token']) ?>">
        <h2 class="card-title">Record an expense</h2>
        <div class="form-grid">
            <div class="field">
                <label for="spent_on">Date</label>
                <input class="input" type="date" id="spent_on" name="spent_on" value="<?= e($values['spent_on']) ?>" max="<?= e(date('Y-m-d')) ?>" required<?= invalid_attr($errors, 'spent_on') ?>>
                <?= field_error($errors, 'spent_on') ?>
            </div>
            <div class="field">
                <label for="amount">Amount</label>
                <div class="input-prefix">
                    <span aria-hidden="true">₱</span>
                    <input class="input" id="amount" name="amount" value="<?= e($values['amount']) ?>" inputmode="decimal" autocomplete="off" required
                           placeholder="0.00"<?= invalid_attr($errors, 'amount') ?>>
                </div>
                <?= field_error($errors, 'amount') ?>
            </div>
            <div class="field">
                <label for="category">Category</label>
                <input class="input" id="category" name="category" value="<?= e($values['category']) ?>" list="expense-categories" maxlength="50" required
                       autocomplete="off" placeholder="e.g. Electricity"<?= invalid_attr($errors, 'category') ?>>
                <datalist id="expense-categories">
                    <?php foreach ($categories as $category): ?><option value="<?= e($category) ?>"></option><?php endforeach; ?>
                </datalist>
                <?= field_error($errors, 'category') ?>
            </div>
            <div class="field">
                <label for="description">Description <span class="optional">(optional)</span></label>
                <input class="input" id="description" name="description" value="<?= e($values['description']) ?>" maxlength="255" autocomplete="off"
                       placeholder="e.g. Meralco bill, October"<?= invalid_attr($errors, 'description') ?>>
                <?= field_error($errors, 'description') ?>
            </div>
        </div>
        <button class="btn btn-primary" type="submit"><?= icon('plus') ?>Save expense</button>
    </form>
    <section class="card">
        <h2 class="card-title">This month</h2>
        <p class="stat-value"><?= e(Money::format($monthTotal)) ?></p>
        <p class="muted">Recorded expenses dated <?= e(date('M 1')) ?> to today.</p>
        <?php $byCategory = ExpenseService::byCategory(date('Y-m-01'), date('Y-m-d')); ?>
        <?php if ($byCategory !== []): ?>
            <table class="flow-table">
                <tbody>
                    <?php foreach ($byCategory as $row): ?>
                        <tr><th scope="row"><?= e($row['category']) ?></th><td class="num"><?= e(Money::format($row['total'])) ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</div>

<h2 class="section-title">All expenses</h2>
<form class="filters filters-history" method="get" role="search">
    <div class="field">
        <label for="q">Search</label>
        <input class="input" type="search" id="q" name="q" value="<?= e($filters['q']) ?>" maxlength="100" placeholder="Category or description">
    </div>
    <div class="field">
        <label for="status">Show</label>
        <select class="input" id="status" name="status">
            <?php foreach (['all' => 'All expenses', 'recorded' => 'Recorded', 'voided' => 'Voided'] as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $filters['status'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label for="from">From</label>
        <input class="input" type="date" id="from" name="from" value="<?= e($from ?? '') ?>">
    </div>
    <div class="field">
        <label for="to">To</label>
        <input class="input" type="date" id="to" name="to" value="<?= e($to ?? '') ?>">
    </div>
    <div class="filters-actions">
        <button class="btn btn-secondary" type="submit"><?= icon('search') ?>Search</button>
        <?php if ($isFiltered): ?><a class="btn btn-link" href="<?= e(url('expenses/index.php')) ?>">Clear</a><?php endif; ?>
    </div>
</form>

<?php if ($result['rows'] === []): ?>
    <?= $isFiltered || $page > 1
        ? empty_state('No expenses match', 'Try other words or dates.', ['Show all expenses', url('expenses/index.php')], 'search')
        : empty_state('No expenses recorded yet', 'Record rent, electricity, wages and other costs of running the store, so net profit is right.', null, 'bill') ?>
<?php else: ?>
    <p class="summary"><?= e(plural($result['total'], 'expense')) ?> · <strong><?= e(Money::format($result['sum'])) ?></strong> recorded (voided ones not counted)</p>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Date</th>
                    <th scope="col">Category</th>
                    <th scope="col" class="hide-sm">Description</th>
                    <th scope="col" class="num">Amount</th>
                    <th scope="col" class="row-actions"><span class="sr-only">Void</span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($result['rows'] as $x): ?>
                    <?php $voided = $x['status'] === 'voided'; ?>
                    <tr<?= $voided ? ' class="is-voided"' : '' ?>>
                        <td class="nowrap"><?= e(format_datetime($x['spent_on'], 'M j, Y')) ?></td>
                        <td><?= e($x['category']) ?>
                            <?php if ($voided): ?> <span class="badge badge-muted" title="<?= e((string) $x['void_reason']) ?>">Voided</span><?php endif; ?>
                            <span class="product-meta show-sm"><?= e((string) $x['description']) ?></span></td>
                        <td class="hide-sm"><?= e((string) $x['description']) ?></td>
                        <td class="num<?= $voided ? ' strike muted' : '' ?>"><?= e(Money::format(Money::fromDecimal($x['amount']))) ?></td>
                        <td class="row-actions">
                            <?php if (!$voided): ?>
                                <details class="row-void">
                                    <summary class="btn btn-link btn-sm btn-link-danger">Void</summary>
                                    <form method="post" class="inline-form" data-confirm="Void this <?= e(Money::format(Money::fromDecimal($x['amount']))) ?> expense? It will stop counting in net profit.">
                                        <?= Csrf::field() ?>
                                        <input type="hidden" name="action" value="void">
                                        <input type="hidden" name="id" value="<?= (int) $x['id'] ?>">
                                        <input type="hidden" name="return" value="<?= e(current_path()) ?>">
                                        <label class="sr-only" for="reason-<?= (int) $x['id'] ?>">Reason</label>
                                        <input class="input input-sm" id="reason-<?= (int) $x['id'] ?>" name="void_reason" required maxlength="255" placeholder="Reason">
                                        <button class="btn btn-danger-outline btn-sm" type="submit">Void</button>
                                    </form>
                                </details>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= pagination($page, ExpenseService::PER_PAGE, $result['total'], [
        'q' => $filters['q'],
        'status' => $filters['status'] === 'all' ? null : $filters['status'],
        'from' => $from,
        'to' => $to,
    ]) ?>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
