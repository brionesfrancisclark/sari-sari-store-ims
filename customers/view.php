<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Money;
use App\Services\CustomerService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$id = query_int('id');
$customer = $id === null ? null : CustomerService::find($id);
if ($customer === null) {
    not_found('That customer does not exist.');
}

if (is_post() && post_value('action') === 'delete') {
    Csrf::check();
    try {
        CustomerService::delete($id);
        flash('success', 'Customer ' . $customer['name'] . ' deleted.');
        redirect('customers/index.php');
    } catch (DomainException $e) {
        flash('error', $e->getMessage());
        redirect('customers/view.php?id=' . $id);
    }
}

$utang = CustomerService::utang($id);
$ledger = CustomerService::ledger($id);
$payments = CustomerService::payments($id);
$deleteBlocker = CustomerService::deleteBlocker($id);
$balance = $customer['balance'];
$openCount = count(array_filter($utang, static fn (array $u): bool => $u['remaining'] > 0));

$pageTitle = $customer['name'];
$activeNav = 'customers';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<p class="back-link"><a href="<?= e(url('customers/index.php')) ?>"><?= icon('back') ?>Customers</a></p>

<section class="card customer-head">
    <div class="customer-info">
        <h2 class="product-title"><?= e($customer['name']) ?></h2>
        <p class="muted"><?= e(customer_number($id)) ?>
            <?= $customer['phone'] !== null ? ' · ' . e($customer['phone']) : '' ?>
            <?= $customer['address'] !== null ? ' · ' . e($customer['address']) : '' ?>
            · registered <?= e(format_datetime($customer['created_at'], 'M j, Y')) ?></p>
    </div>
    <dl class="stats">
        <div><dt>Total borrowed</dt><dd><?= e(Money::format($customer['borrowed'])) ?></dd></div>
        <div><dt>Total paid</dt><dd><?= e(Money::format($customer['paid'])) ?></dd></div>
        <?php if ($customer['returned'] > 0): ?>
            <div><dt>Taken off by returns</dt><dd><?= e(Money::format($customer['returned'])) ?></dd></div>
        <?php endif; ?>
        <div><dt>Balance (utang)</dt><dd class="<?= $balance > 0 ? 'text-danger' : '' ?>"><?= e(Money::format($balance)) ?></dd></div>
        <div><dt>Open utang</dt><dd><?= number_format($openCount) ?></dd></div>
    </dl>
    <div class="actions">
        <a class="btn btn-primary" href="<?= e(url('utang/new.php?customer=' . $id)) ?>"><?= icon('notebook') ?><?= $balance > 0 ? 'Add items to existing utang' : 'Record utang' ?></a>
        <?php if ($balance > 0): ?>
            <a class="btn btn-primary" href="<?= e(url('payments/new.php?customer=' . $id)) ?>"><?= icon('cash') ?>Collect payment</a>
        <?php endif; ?>
        <a class="btn btn-secondary" href="<?= e(url('customers/statement.php?id=' . $id)) ?>"><?= icon('statement') ?>Account statement</a>
        <a class="btn btn-secondary" href="<?= e(url('customers/form.php?id=' . $id)) ?>"><?= icon('edit') ?>Edit</a>
    </div>
</section>

<h2 class="section-title" id="ledger">Utang ledger <span class="muted section-note">every item taken on utang, oldest first</span></h2>
<?php if ($ledger === []): ?>
    <?= empty_state('Nothing taken on utang yet', 'Items this customer takes on utang will all be listed here, from every utang.',
        ['Record utang', url('utang/new.php?customer=' . $id)], 'notebook') ?>
<?php else: ?>
    <div class="table-wrap">
        <table class="table ledger-table">
            <thead>
                <tr>
                    <th scope="col" class="hide-sm">Date and time</th>
                    <th scope="col">Product</th>
                    <th scope="col" class="num"><span class="hide-sm">Quantity</span><span class="show-sm">Qty</span></th>
                    <th scope="col" class="num hide-sm">Price</th>
                    <th scope="col" class="num">Subtotal</th>
                    <th scope="col" class="hide-sm">Utang</th>
                    <th scope="col" class="hide-sm">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($ledger as $item): ?>
                    <?php $voided = $item['payment_status'] === 'voided'; ?>
                    <tr<?= $voided ? ' class="is-voided"' : '' ?>>
                        <td class="nowrap hide-sm"><?= e(format_datetime($item['created_at'], 'M j, Y')) ?>
                            <span class="product-meta"><?= e(format_datetime($item['created_at'], 'g:i A')) ?></span></td>
                        <td>
                            <div class="product-cell">
                                <?= product_image($item) ?>
                                <span><a class="product-name" href="<?= e(url('products/view.php?id=' . (int) $item['product_id'])) ?>"><?= e($item['product_name']) ?></a>
                                    <span class="product-meta show-sm"><?= utang_status_badge($item['payment_status']) ?> <?= e(format_datetime($item['created_at'], 'M j, Y')) ?> ·
                                        <a class="nowrap" href="<?= e(url('sales/view.php?id=' . (int) $item['id'])) ?>"><?= e(sale_number((int) $item['id'], 'credit')) ?></a></span></span>
                            </div>
                        </td>
                        <td class="num"><?= number_format((int) $item['quantity']) ?> <span class="muted"><?= e($item['unit']) ?></span>
                            <?php if ((int) $item['returned_qty'] > 0): ?><span class="product-meta"><?= number_format((int) $item['returned_qty']) ?> returned</span><?php endif; ?></td>
                        <td class="num hide-sm"><?= e(Money::format(Money::fromDecimal($item['unit_price']))) ?></td>
                        <td class="num<?= $voided ? ' strike muted' : '' ?>"><?= e(Money::format(Money::fromDecimal($item['line_total']))) ?></td>
                        <td class="hide-sm"><a href="<?= e(url('sales/view.php?id=' . (int) $item['id'])) ?>"><?= e(sale_number((int) $item['id'], 'credit')) ?></a></td>
                        <td class="hide-sm"><?= utang_status_badge($item['payment_status']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row" class="hide-sm"></th>
                    <th scope="row">Total taken on utang (voided ones left out)</th>
                    <td class="num"><strong><?= number_format(array_sum(array_map(static fn ($i) => $i['payment_status'] === 'voided' ? 0 : (int) $i['quantity'], $ledger))) ?></strong></td>
                    <td class="hide-sm"></td>
                    <td class="num"><strong><?= e(Money::format($customer['borrowed'])) ?></strong></td>
                    <td class="hide-sm"></td>
                    <td class="hide-sm"></td>
                </tr>
            </tfoot>
        </table>
    </div>
<?php endif; ?>

<?php if ($utang !== []): ?>
    <h2 class="section-title">Utang transactions</h2>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Utang</th>
                    <th scope="col" class="hide-sm">Date</th>
                    <th scope="col" class="num">Amount</th>
                    <th scope="col" class="num hide-sm">Paid</th>
                    <th scope="col" class="num hide-sm">Returned</th>
                    <th scope="col" class="num">Balance</th>
                    <th scope="col">Status</th>
                    <th scope="col" class="row-actions"><span class="sr-only">Receipt</span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($utang as $u): ?>
                    <tr<?= $u['payment_status'] === 'voided' ? ' class="is-voided"' : '' ?>>
                        <td class="nowrap"><a href="<?= e(url('sales/view.php?id=' . (int) $u['id'])) ?>"><?= e(sale_number((int) $u['id'], 'credit')) ?></a>
                            <span class="product-meta show-sm"><?= e(format_datetime($u['created_at'], 'M j, Y')) ?></span></td>
                        <td class="nowrap hide-sm"><?= e(format_datetime($u['created_at'], 'M j, Y g:i A')) ?></td>
                        <td class="num<?= $u['payment_status'] === 'voided' ? ' strike muted' : '' ?>"><?= e(Money::format(Money::fromDecimal($u['total_amount']))) ?></td>
                        <td class="num hide-sm"><?= e(Money::format($u['paid'])) ?></td>
                        <td class="num hide-sm"><?= $u['credited'] > 0 ? e(Money::format($u['credited'])) : '<span class="muted">—</span>' ?></td>
                        <td class="num"><strong><?= e(Money::format($u['remaining'])) ?></strong></td>
                        <td><?= utang_status_badge($u['payment_status']) ?></td>
                        <td class="row-actions"><a class="btn btn-link btn-sm" href="<?= e(url('receipts/sale.php?id=' . (int) $u['id'])) ?>" aria-label="Receipt for <?= e(sale_number((int) $u['id'], 'credit')) ?>"><?= icon('print') ?><span class="hide-sm">Receipt</span></a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<h2 class="section-title" id="payments">Payments</h2>
<?php if ($payments === []): ?>
    <p class="muted">No payments yet.</p>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Payment</th>
                    <th scope="col" class="hide-sm">Date and time</th>
                    <th scope="col" class="num">Amount</th>
                    <th scope="col" class="hide-sm">Applied to</th>
                    <th scope="col" class="row-actions"><span class="sr-only">Receipt</span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($payments as $p): ?>
                    <?php $voided = $p['status'] === 'voided'; ?>
                    <tr<?= $voided ? ' class="is-voided"' : '' ?>>
                        <td class="nowrap"><a href="<?= e(url('payments/view.php?id=' . (int) $p['id'])) ?>"><?= e(payment_number((int) $p['id'])) ?></a>
                            <?php if ($voided): ?> <span class="badge badge-muted">Voided</span><?php endif; ?>
                            <span class="product-meta show-sm"><?= e(format_datetime($p['created_at'], 'M j, Y')) ?></span></td>
                        <td class="nowrap hide-sm"><?= e(format_datetime($p['created_at'])) ?></td>
                        <td class="num<?= $voided ? ' strike muted' : '' ?>"><?= e(Money::format(Money::fromDecimal($p['amount']))) ?></td>
                        <td class="hide-sm"><?= implode(', ', array_map(static fn (array $a): string => e(sale_number((int) $a['sale_id'], 'credit'))
                            . ' ' . e(Money::format(Money::fromDecimal($a['amount']))), $p['allocations'])) ?></td>
                        <td class="row-actions"><a class="btn btn-link btn-sm" href="<?= e(url('receipts/payment.php?id=' . (int) $p['id'])) ?>" aria-label="Receipt for <?= e(payment_number((int) $p['id'])) ?>"><?= icon('print') ?><span class="hide-sm">Receipt</span></a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php if ($deleteBlocker === null): ?>
    <section class="card">
        <h2 class="card-title">Delete this customer</h2>
        <p class="muted">Only for a customer added by mistake: there is no utang or payment on this account.</p>
        <form method="post" data-confirm="Delete customer “<?= e($customer['name']) ?>”? This cannot be undone.">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="delete">
            <button class="btn btn-danger-outline" type="submit"><?= icon('trash') ?>Delete customer</button>
        </form>
    </section>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
