<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Money;
use App\Services\CustomerService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$status = query_string('status');
$sort = query_string('sort');
$filters = [
    'q' => mb_substr(query_string('q'), 0, 100),
    'status' => isset(CustomerService::FILTERS[$status]) ? $status : 'all',
    'sort' => isset(CustomerService::SORTS[$sort]) ? $sort : 'name',
];
$page = query_int('page') ?? 1;
$result = CustomerService::search($filters, $page);
$stats = CustomerService::stats();
$isFiltered = $filters['q'] !== '' || $filters['status'] !== 'all';

$pageTitle = 'Customers';
$activeNav = 'customers';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<div class="page-head">
    <p class="summary"><?= e(plural($stats['customers'], 'customer')) ?> ·
        <a href="?status=owing&amp;sort=balance"><?= e(plural($stats['owing'], 'owes', 'owe')) ?></a>
        <?= e(Money::format($stats['receivables'])) ?> in all</p>
    <div class="actions">
        <a class="btn btn-secondary" href="<?= e(url('payments/new.php')) ?>"><?= icon('cash') ?>Collect payment</a>
        <a class="btn btn-secondary" href="<?= e(url('utang/new.php')) ?>"><?= icon('notebook') ?>Record utang</a>
        <a class="btn btn-primary" href="<?= e(url('customers/form.php')) ?>"><?= icon('plus') ?>Add customer</a>
    </div>
</div>

<form class="filters" method="get" role="search">
    <div class="field">
        <label for="q">Search</label>
        <input class="input" type="search" id="q" name="q" value="<?= e($filters['q']) ?>" maxlength="100"
               placeholder="Name, phone, address or C-number">
    </div>
    <div class="field">
        <label for="status">Show</label>
        <select class="input" id="status" name="status">
            <?php foreach (CustomerService::FILTERS as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $filters['status'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label for="sort">Sort by</label>
        <select class="input" id="sort" name="sort">
            <?php foreach (CustomerService::SORTS as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $filters['sort'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="filters-actions">
        <button class="btn btn-secondary" type="submit"><?= icon('search') ?>Search</button>
        <?php if ($isFiltered || $filters['sort'] !== 'name'): ?>
            <a class="btn btn-link" href="<?= e(url('customers/index.php')) ?>">Clear</a>
        <?php endif; ?>
    </div>
</form>

<?php if ($result['rows'] === [] && ($isFiltered || $page > 1)): ?>
    <?= empty_state('No customers match', 'Try another name, phone number or filter.', ['Show all customers', url('customers/index.php')], 'search') ?>
<?php elseif ($result['rows'] === []): ?>
    <?= empty_state('No customers yet', 'Add the customers who take goods on utang. You can also add one while recording their first utang.',
        ['Add a customer', url('customers/form.php')], 'users') ?>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Customer</th>
                    <th scope="col" class="num hide-sm">Borrowed</th>
                    <th scope="col" class="num hide-sm">Paid</th>
                    <th scope="col" class="num">Balance</th>
                    <th scope="col" class="hide-sm">Latest activity</th>
                    <th scope="col" class="row-actions"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($result['rows'] as $c): ?>
                    <tr>
                        <td><a href="<?= e(url('customers/view.php?id=' . (int) $c['id'])) ?>"><?= e($c['name']) ?></a>
                            <span class="product-meta"><?= e(customer_number((int) $c['id'])) ?><?= $c['phone'] !== null ? ' · ' . e($c['phone']) : '' ?></span></td>
                        <td class="num hide-sm"><?= e(Money::format($c['borrowed'])) ?></td>
                        <td class="num hide-sm"><?= e(Money::format($c['paid'])) ?></td>
                        <td class="num"><?= balance_badge($c['balance'], $c['borrowed']) ?></td>
                        <td class="nowrap hide-sm"><?= e(format_datetime($c['last_activity'], 'M j, Y')) ?></td>
                        <td class="row-actions">
                            <?php if ($c['balance'] > 0): ?>
                                <a class="btn btn-secondary btn-sm" href="<?= e(url('payments/new.php?customer=' . (int) $c['id'])) ?>">Collect</a>
                            <?php endif; ?>
                            <a class="btn btn-secondary btn-sm" href="<?= e(url('utang/new.php?customer=' . (int) $c['id'])) ?>">Add utang</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= pagination($page, CustomerService::PER_PAGE, $result['total'], [
        'q' => $filters['q'],
        'status' => $filters['status'] === 'all' ? null : $filters['status'],
        'sort' => $filters['sort'] === 'name' ? null : $filters['sort'],
    ]) ?>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
