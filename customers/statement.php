<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Money;
use App\Core\Period;
use App\Services\CustomerService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$id = query_int('id');
$customer = $id === null ? null : CustomerService::find($id);
if ($customer === null) {
    not_found('That customer does not exist.');
}
$period = Period::fromQuery('all');
$statement = CustomerService::statement($id, $period->from, $period->to);
$storeName = (string) config('app.store_name');
$money = static fn (int $c): string => Money::format($c);

$pageTitle = 'Account statement';
$activeNav = 'customers';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<p class="back-link no-print"><a href="<?= e(url('customers/view.php?id=' . $id)) ?>"><?= icon('back') ?><?= e($customer['name']) ?></a></p>
<?= period_picker($period, [], ['id' => $id]) ?>
<p class="help no-print">To save it as a PDF, click <strong>Print</strong> and choose <strong>Save as PDF</strong> as the printer.</p>

<article class="card statement">
    <header class="statement-head">
        <div>
            <p class="statement-store"><?= e($storeName) ?></p>
            <h2 class="statement-title">Account statement</h2>
            <p class="muted"><?= e($period->label()) ?> · printed <?= e(date('M j, Y g:i A')) ?></p>
        </div>
        <dl class="details">
            <dt>Customer</dt><dd><?= e($customer['name']) ?> (<?= e(customer_number($id)) ?>)</dd>
            <?php if ($customer['phone'] !== null): ?><dt>Contact</dt><dd><?= e($customer['phone']) ?></dd><?php endif; ?>
            <?php if ($customer['address'] !== null): ?><dt>Address</dt><dd><?= e($customer['address']) ?></dd><?php endif; ?>
            <dt>Customer since</dt><dd><?= e(format_datetime($customer['created_at'], 'M j, Y')) ?></dd>
        </dl>
    </header>

    <div class="stat-grid statement-totals">
        <div class="stat"><span class="stat-label">Previous balance</span><strong class="stat-value"><?= e($money($statement['opening'])) ?></strong>
            <span class="stat-hint"><?= $period->from === null ? 'Before the first record' : 'Owed before ' . e(format_datetime($period->from, 'M j, Y')) ?></span></div>
        <div class="stat"><span class="stat-label">Borrowed</span><strong class="stat-value"><?= e($money($statement['borrowed'])) ?></strong>
            <span class="stat-hint"><?= e(plural(count(array_filter($statement['entries'], static fn ($e) => $e['kind'] === 'utang')), 'utang')) ?> in this period</span></div>
        <div class="stat"><span class="stat-label">Payments received</span><strong class="stat-value"><?= e($money($statement['paid'])) ?></strong>
            <span class="stat-hint"><?= e(plural(count(array_filter($statement['entries'], static fn ($e) => $e['kind'] === 'payment')), 'payment')) ?></span></div>
        <?php if ($statement['returned'] > 0): ?>
            <div class="stat"><span class="stat-label">Returned items</span><strong class="stat-value"><?= e($money($statement['returned'])) ?></strong>
                <span class="stat-hint">Taken off the utang</span></div>
        <?php endif; ?>
        <div class="stat stat-highlight"><span class="stat-label">Remaining balance</span><strong class="stat-value"><?= e($money($statement['closing'])) ?></strong>
            <span class="stat-hint"><?= $period->to === null || $period->to >= date('Y-m-d') ? 'As of now' : 'At the end of ' . e(format_datetime($period->to, 'M j, Y')) ?></span></div>
    </div>

    <?php if ($statement['entries'] === []): ?>
        <p class="muted">No utang or payments in this period.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table statement-table">
                <thead>
                    <tr>
                        <th scope="col">Date</th>
                        <th scope="col">Reference</th>
                        <th scope="col">Details</th>
                        <th scope="col" class="num">Borrowed</th>
                        <th scope="col" class="num">Paid or returned</th>
                        <th scope="col" class="num">Balance</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="statement-opening">
                        <td colspan="5"><?= $period->from === null ? 'Starting balance' : 'Previous balance' ?></td>
                        <td class="num"><strong><?= e($money($statement['opening'])) ?></strong></td>
                    </tr>
                    <?php foreach ($statement['entries'] as $entry): ?>
                        <tr>
                            <td class="nowrap"><?= e(format_datetime($entry['at'], 'M j, Y')) ?>
                                <span class="product-meta"><?= e(format_datetime($entry['at'], 'g:i A')) ?></span></td>
                            <td class="nowrap"><?= match ($entry['kind']) {
                                'utang' => '<a href="' . e(url('sales/view.php?id=' . $entry['id'])) . '">' . e(sale_number($entry['id'], 'credit')) . '</a>',
                                'payment' => '<a href="' . e(url('payments/view.php?id=' . $entry['id'])) . '">' . e(payment_number($entry['id'])) . '</a>',
                                default => '<a href="' . e(url('receipts/return.php?id=' . $entry['id'])) . '">' . e(return_number($entry['id'])) . '</a>',
                            } ?></td>
                            <td>
                                <?php if ($entry['kind'] === 'utang'): ?>
                                    <strong>Utang</strong>
                                    <ul class="statement-items">
                                        <?php foreach ($entry['items'] as $item): ?>
                                            <li><?= e($item['product_name']) ?> × <?= number_format((int) $item['quantity']) ?>
                                                @ <?= e($money(Money::fromDecimal($item['unit_price']))) ?> = <?= e($money(Money::fromDecimal($item['line_total']))) ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php elseif ($entry['kind'] === 'return'): ?>
                                    <strong>Returned items</strong> from <?= e(sale_number($entry['sale_id'], 'credit')) ?>
                                    <ul class="statement-items">
                                        <?php foreach ($entry['items'] as $item): ?>
                                            <li><?= e($item['product_name']) ?> × <?= number_format((int) $item['quantity']) ?>
                                                @ <?= e($money(Money::fromDecimal($item['unit_price']))) ?> = <?= e($money(Money::fromDecimal($item['line_total']))) ?></li>
                                        <?php endforeach; ?>
                                        <?php if ($entry['refund'] > 0): ?><li><?= e($money($entry['refund'])) ?> refunded in cash</li><?php endif; ?>
                                    </ul>
                                <?php else: ?>
                                    <strong>Payment</strong>
                                    <ul class="statement-items">
                                        <?php foreach ($entry['allocations'] as $a): ?>
                                            <li><?= e($money(Money::fromDecimal($a['amount']))) ?> to <?= e(sale_number((int) $a['sale_id'], 'credit')) ?>
                                                (<?= Money::fromDecimal($a['balance_after']) === 0 ? 'paid in full' : e($money(Money::fromDecimal($a['balance_after']))) . ' left' ?>)</li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                                <?php if ($entry['notes'] !== null): ?><span class="product-meta"><?= e($entry['notes']) ?></span><?php endif; ?>
                            </td>
                            <td class="num"><?= $entry['kind'] === 'utang' ? e($money($entry['amount'])) : '' ?></td>
                            <td class="num"><?= $entry['kind'] !== 'utang' ? e($money($entry['amount'])) : '' ?></td>
                            <td class="num"><strong><?= e($money($entry['balance'])) ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <th scope="row" colspan="3">Totals for the period</th>
                        <td class="num"><strong><?= e($money($statement['borrowed'])) ?></strong></td>
                        <td class="num"><strong><?= e($money($statement['paid'] + $statement['returned'])) ?></strong></td>
                        <td class="num"><strong><?= e($money($statement['closing'])) ?></strong></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    <?php endif; ?>
    <p class="help">Remaining balance = previous balance + borrowed − payments received − returned items. Voided utang and payments are not included.</p>
</article>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
