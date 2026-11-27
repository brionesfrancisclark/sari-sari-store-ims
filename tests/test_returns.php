<?php

declare(strict_types=1);

use App\Core\AlreadySaved;
use App\Core\Database;
use App\Core\Money;
use App\Services\CustomerService;
use App\Services\InventoryService;
use App\Services\PaymentService;
use App\Services\ReportService;
use App\Services\ReturnService;
use App\Services\SalesService;

t_group('Returns and refunds: cash sales');

t_test('Partial return of a cash sale: stock back at the cost it left with, refund in cash', function (): void {
    $a = t_product('Sardines 155g', '26.00', '20.00', 10);
    $before = t_cash();
    $sale = t_cash_sale([$a => 4]);              // ₱104.00, cost ₱80.00
    t_eq(['qty' => 6, 'value' => p('120.00'), 'cost' => 200000], t_stock($a), 'stock after the sale');

    $r = ReturnService::create($sale, [['sale_item_id' => t_item($sale, $a), 'quantity' => 1, 'condition' => 'resalable']], 'changed_mind', '', t_token());
    $ret = ReturnService::find($r);
    t_eq(p('26.00'), Money::fromDecimal($ret['amount']), 'value returned');
    t_eq(p('26.00'), Money::fromDecimal($ret['refund_amount']), 'cash refunded');
    t_eq(0, Money::fromDecimal($ret['credit_amount']), 'credit (a cash sale has none)');
    t_eq(p('20.00'), Money::fromDecimal($ret['total_cost']), 'cost returned');
    t_eq(p('20.00'), Money::fromDecimal($ret['cost_reversed']), 'cost of goods sold taken back');
    t_eq(['qty' => 7, 'value' => p('140.00'), 'cost' => 200000], t_stock($a), 'stock after the return');

    // The sale itself is unchanged: history is preserved.
    $s = SalesService::find($sale);
    t_eq(p('104.00'), Money::fromDecimal($s['total_amount']), 'sale total unchanged');
    t_eq('completed', $s['status'], 'sale status unchanged');

    $after = t_cash();
    t_eq(p('104.00') - p('26.00'), $after['received'] - $before['received'], 'cash received today (sale − refund)');
    t_eq(p('80.00') - p('20.00'), $after['cogs'] - $before['cogs'], 'cost of goods sold today');
    t_eq(p('26.00'), $after['refunds'] - $before['refunds'], 'refunds today');
    t_records_ok('after a cash return');
});

t_test('Returned quantities are checked: never more than sold, across several returns', function (): void {
    $a = t_product('Coke Mismo', '20.00', '15.00', 10);
    $sale = t_cash_sale([$a => 3]);
    $item = t_item($sale, $a);
    t_throws(fn () => ReturnService::create($sale, [['sale_item_id' => $item, 'quantity' => 4, 'condition' => 'resalable']], 'defective', '', t_token()),
        'only 3 of the 3 sold');
    ReturnService::create($sale, [['sale_item_id' => $item, 'quantity' => 2, 'condition' => 'resalable']], 'defective', '', t_token());
    t_throws(fn () => ReturnService::create($sale, [['sale_item_id' => $item, 'quantity' => 2, 'condition' => 'resalable']], 'defective', '', t_token()),
        'only 1 of the 3 sold');
    // Resalable and damaged lines for the same item in one return share its quantity.
    t_throws(fn () => ReturnService::create($sale, [
        ['sale_item_id' => $item, 'quantity' => 1, 'condition' => 'resalable'],
        ['sale_item_id' => $item, 'quantity' => 1, 'condition' => 'damaged'],
    ], 'defective', '', t_token()), 'only 0 of the 3 sold');
    t_throws(fn () => ReturnService::create($sale, [['sale_item_id' => $item, 'quantity' => 0, 'condition' => 'resalable']], 'defective', '', t_token()),
        'at least one item');
    $other = t_cash_sale([$a => 1]);
    t_throws(fn () => ReturnService::create($sale, [['sale_item_id' => t_item($other, $a), 'quantity' => 1, 'condition' => 'resalable']], 'defective', '', t_token()),
        'not part of this sale');
    t_eq(1, ReturnService::returnable($sale)[0]['returnable'], 'still returnable');
    t_records_ok('after refused returns');
});

t_test('A return needs a reason; “Other” needs notes; the condition must be valid', function (): void {
    $a = t_product('Bear Brand 33g', '12.00', '10.00', 5);
    $sale = t_cash_sale([$a => 2]);
    $line = [['sale_item_id' => t_item($sale, $a), 'quantity' => 1, 'condition' => 'resalable']];
    t_throws(fn () => ReturnService::create($sale, $line, '', '', t_token()), 'Choose a reason');
    t_throws(fn () => ReturnService::create($sale, $line, 'nonsense', '', t_token()), 'Choose a reason');
    t_throws(fn () => ReturnService::create($sale, $line, 'other', '  ', t_token()), 'Explain the reason');
    t_throws(fn () => ReturnService::create($sale, [['sale_item_id' => t_item($sale, $a), 'quantity' => 1, 'condition' => 'broken']], 'defective', '', t_token()),
        'can be sold again');
    $id = ReturnService::create($sale, $line, 'other', 'Packaging torn', t_token());
    t_eq('Packaging torn', ReturnService::find($id)['notes'], 'notes saved');
});

t_test('Damaged returned items are recorded as a damaged stock loss, not put back for sale', function (): void {
    $a = t_product('Eggs (piece)', '9.00', '7.00', 12);
    $sale = t_cash_sale([$a => 6]);   // cost 42.00
    $stockBefore = t_stock($a);
    $lossBefore = ReportService::stockLosses(date('Y-m-d'), date('Y-m-d'))['by_reason']['damaged'] ?? 0;
    $r = ReturnService::create($sale, [
        ['sale_item_id' => t_item($sale, $a), 'quantity' => 2, 'condition' => 'damaged'],
        ['sale_item_id' => t_item($sale, $a), 'quantity' => 1, 'condition' => 'resalable'],
    ], 'defective', '', t_token());
    $ret = ReturnService::find($r);
    t_eq(p('27.00'), Money::fromDecimal($ret['refund_amount']), 'refund for 3 eggs');
    t_eq(p('21.00'), Money::fromDecimal($ret['total_cost']), 'cost of the 3 returned');
    $after = t_stock($a);
    t_eq($stockBefore['qty'] + 1, $after['qty'], 'only the resalable egg is back in stock');
    t_eq($stockBefore['value'] + p('7.00'), $after['value'], 'stock value grows by the resalable egg only');
    t_eq($stockBefore['cost'], $after['cost'], 'purchase price unchanged');
    $lossAfter = ReportService::stockLosses(date('Y-m-d'), date('Y-m-d'))['by_reason']['damaged'] ?? 0;
    t_eq(p('14.00'), $lossAfter - $lossBefore, 'damaged loss = cost of the 2 damaged eggs');
    // Ledger: one return row per line, and a damaged stock out linked to the damaged line.
    $rows = Database::rows(
        'SELECT m.type, m.qty_change, m.value_change, m.reason, ri.item_condition FROM stock_movements m
           JOIN sale_return_items ri ON ri.id = m.sale_return_item_id WHERE ri.return_id = :r ORDER BY m.id', ['r' => $r]);
    t_eq(3, count($rows), 'three ledger rows (return, return, damaged stock out)');
    $types = array_map(static fn ($m) => $m['type'] . ':' . $m['item_condition'] . ':' . $m['qty_change'], $rows);
    sort($types);
    t_eq(['sale_return:damaged:2', 'sale_return:resalable:1', 'stock_out:damaged:-2'], $types, 'ledger rows');
    t_records_ok('after a damaged return');
});

t_test('Partial returns of one line add up to its cost exactly (no rounding drift)', function (): void {
    $a = t_product('Candy (3 for 10)', '3.34', '33.3333', 3);   // stock value ₱100.00 for 3 pieces
    $sale = t_cash_sale([$a => 3]);
    $lineCost = Money::fromDecimal(Database::value('SELECT line_cost FROM sale_items WHERE id = :i', ['i' => t_item($sale, $a)]));
    $costs = [];
    for ($i = 0; $i < 3; $i++) {
        $r = ReturnService::create($sale, [['sale_item_id' => t_item($sale, $a), 'quantity' => 1, 'condition' => 'resalable']], 'changed_mind', '', t_token());
        $costs[] = Money::fromDecimal(ReturnService::find($r)['total_cost']);
    }
    t_eq($lineCost, array_sum($costs), 'the three returns together equal the line cost');
    t_eq(['qty' => 3, 'value' => $lineCost], array_slice(t_stock($a), 0, 2), 'stock fully restored');
    t_records_ok('after three single returns');
});

t_test('A sale with returns cannot be voided; a voided sale cannot have returns', function (): void {
    $a = t_product('Skyflakes', '8.00', '6.00', 10);
    $sale = t_cash_sale([$a => 2]);
    ReturnService::create($sale, [['sale_item_id' => t_item($sale, $a), 'quantity' => 1, 'condition' => 'resalable']], 'wrong_item', '', t_token());
    t_throws(fn () => SalesService::void($sale, 'test'), 'cannot be voided');
    $voided = t_cash_sale([$a => 1]);
    SalesService::void($voided, 'mistake');
    t_throws(fn () => ReturnService::create($voided, [['sale_item_id' => t_item($voided, $a), 'quantity' => 1, 'condition' => 'resalable']], 'wrong_item', '', t_token()),
        'was voided');
    t_records_ok('after void checks');
});

t_test('The same return form sent twice is saved once', function (): void {
    $a = t_product('Piattos', '17.00', '13.00', 10);
    $sale = t_cash_sale([$a => 2]);
    $token = t_token();
    $line = [['sale_item_id' => t_item($sale, $a), 'quantity' => 1, 'condition' => 'resalable']];
    $id = ReturnService::create($sale, $line, 'changed_mind', '', $token);
    try {
        ReturnService::create($sale, $line, 'changed_mind', '', $token);
        t_fail('the second save was not refused');
    } catch (AlreadySaved $e) {
        t_eq($id, $e->id, 'points to the first return');
    }
    t_eq(1, ReturnService::totals($sale)['count'], 'one return saved');
});

t_group('Returns and refunds: utang');

t_test('Return from an unpaid utang lowers what the customer owes; no cash moves', function (): void {
    $a = t_product('Lucky Me Pancit Canton', '16.00', '12.00', 10);
    $b = t_product('Kopiko 3-in-1', '9.00', '7.00', 10);
    $c = t_customer('Aling Nena');
    $before = t_cash();
    $receivablesBefore = ReportService::receivables();
    $u = t_utang($c, [$a => 2, $b => 2]);   // 32 + 18 = ₱50.00
    $r = ReturnService::create($u, [['sale_item_id' => t_item($u, $b), 'quantity' => 2, 'condition' => 'resalable']], 'changed_mind', '', t_token());
    $ret = ReturnService::find($r);
    t_eq(p('18.00'), Money::fromDecimal($ret['credit_amount']), 'credited to the utang');
    t_eq(0, Money::fromDecimal($ret['refund_amount']), 'no cash refund');
    t_eq(p('50.00'), Money::fromDecimal($ret['balance_before']), 'customer balance before the return');
    t_eq(p('32.00'), CustomerService::balance($c), 'customer balance now');
    $status = CustomerService::utangStatus($u);
    t_eq(p('32.00'), $status['remaining'], 'utang balance');
    t_eq('unpaid', $status['payment_status'], 'still unpaid');
    t_eq(p('32.00'), ReportService::receivables() - $receivablesBefore, 'receivables');
    $after = t_cash();
    t_eq(0, $after['received'] - $before['received'], 'no money received or refunded');
    t_eq(0, $after['cogs'] - $before['cogs'], 'no cost of goods counted yet');
    t_eq(p('18.00'), $after['utang_returned'] - $before['utang_returned'], 'utang taken off by returns');
    $statement = CustomerService::statement($c, null, null);
    t_eq(p('32.00'), $statement['closing'], 'statement closing balance');
    t_eq(p('18.00'), $statement['returned'], 'statement returns');
    t_eq(CustomerService::find($c)['balance'], $statement['closing'], 'statement matches the profile');
    // Paying the rest settles it and recovers exactly the cost of what was kept.
    t_pay($c, p('32.00'));
    t_eq('paid', CustomerService::utangStatus($u)['payment_status'], 'paid after the payment');
    t_eq(p('24.00'), PaymentService::recoveredCost($u), 'cost recovered = cost of the 2 noodles kept');
    t_records_ok('after an utang return and payment');
});

t_test('Return after a partial payment: what is left on the utang is credited first', function (): void {
    // Utang ₱100: A ₱50 (cost ₱10) + B ₱50 (cost ₱70). Pay ₱50 (recovers ₱40 of cost). Return B.
    $a = t_product('Item A (high margin)', '50.00', '10.00', 5);
    $b = t_product('Item B (low margin)', '50.00', '70.00', 5);
    $c = t_customer('Mang Tonyo');
    $u = t_utang($c, [$a => 1, $b => 1]);
    $before = t_cash();
    t_pay($c, p('50.00'));
    t_eq(p('40.00'), PaymentService::recoveredCost($u), 'cost recovered by the first payment');
    $r = ReturnService::create($u, [['sale_item_id' => t_item($u, $b), 'quantity' => 1, 'condition' => 'resalable']], 'defective', '', t_token());
    $ret = ReturnService::find($r);
    t_eq(p('50.00'), Money::fromDecimal($ret['credit_amount']), 'credit = what was still owed');
    t_eq(0, Money::fromDecimal($ret['refund_amount']), 'no refund');
    t_eq(p('30.00'), Money::fromDecimal($ret['cost_reversed']), 'cost of goods sold taken back');
    t_eq(0, CustomerService::balance($c), 'customer owes nothing');
    t_eq('paid', CustomerService::utangStatus($u)['payment_status'], 'utang settled');
    $after = t_cash();
    t_eq(p('50.00'), $after['received'] - $before['received'], 'cash received: the ₱50 payment');
    t_eq(p('10.00'), $after['cogs'] - $before['cogs'], 'cost of goods sold = cost of item A, the one kept');
    t_eq(p('40.00'), $after['gross'] - $before['gross'], 'gross profit = ₱50 − ₱10');
    t_records_ok('after a return that settles a partly paid utang');
});

t_test('Return that settles an utang when the kept item cost more than recovered so far', function (): void {
    $a = t_product('Item A2 (high margin)', '50.00', '10.00', 5);
    $b = t_product('Item B2 (low margin)', '50.00', '70.00', 5);
    $c = t_customer('Kuya Jun');
    $u = t_utang($c, [$a => 1, $b => 1]);
    $before = t_cash();
    t_pay($c, p('50.00'));   // recovers 40
    $r = ReturnService::create($u, [['sale_item_id' => t_item($u, $a), 'quantity' => 1, 'condition' => 'resalable']], 'defective', '', t_token());
    t_eq(-p('30.00'), Money::fromDecimal(ReturnService::find($r)['cost_reversed']), 'the rest of item B’s cost is counted now');
    $after = t_cash();
    t_eq(p('70.00'), $after['cogs'] - $before['cogs'], 'cost of goods sold = cost of item B, the one kept');
    t_eq(-p('20.00'), $after['gross'] - $before['gross'], 'gross profit = ₱50 − ₱70 (a loss on that item)');
    t_records_ok('after a return of the high-margin item');
});

t_test('Return from a fully paid utang: the money is refunded in cash', function (): void {
    $a = t_product('Item A3', '50.00', '10.00', 5);
    $b = t_product('Item B3', '50.00', '70.00', 5);
    $c = t_customer('Ate Liza');
    $u = t_utang($c, [$a => 1, $b => 1]);
    $before = t_cash();
    t_pay($c, p('100.00'));
    $r = ReturnService::create($u, [['sale_item_id' => t_item($u, $b), 'quantity' => 1, 'condition' => 'resalable']], 'expired', '', t_token());
    $ret = ReturnService::find($r);
    t_eq(0, Money::fromDecimal($ret['credit_amount']), 'nothing left to credit');
    t_eq(p('50.00'), Money::fromDecimal($ret['refund_amount']), 'refunded in cash');
    t_eq(p('70.00'), Money::fromDecimal($ret['cost_reversed']), 'cost of item B taken back');
    t_eq(0, CustomerService::balance($c), 'customer owes nothing (never below zero)');
    $after = t_cash();
    t_eq(p('50.00'), $after['received'] - $before['received'], 'cash kept: ₱100 − ₱50 refund');
    t_eq(p('10.00'), $after['cogs'] - $before['cogs'], 'cost of goods sold = item A');
    t_records_ok('after a refund on a paid utang');
});

t_test('Return larger than what is left on a partly paid utang: credit what is left, refund the rest', function (): void {
    $a = t_product('Rice 1kg', '55.00', '45.00', 10);
    $c = t_customer('Lola Charing');
    $u = t_utang($c, [$a => 4]);     // ₱220
    t_pay($c, p('200.00'));          // ₱20 left
    $r = ReturnService::create($u, [['sale_item_id' => t_item($u, $a), 'quantity' => 2, 'condition' => 'resalable']], 'changed_mind', '', t_token());
    $ret = ReturnService::find($r);
    t_eq(p('110.00'), Money::fromDecimal($ret['amount']), 'value returned');
    t_eq(p('20.00'), Money::fromDecimal($ret['credit_amount']), 'credit = ₱20 still owed');
    t_eq(p('90.00'), Money::fromDecimal($ret['refund_amount']), 'refund = the rest');
    t_eq(0, CustomerService::balance($c), 'settled');
    t_eq(p('90.00'), PaymentService::recoveredCost($u), 'cost recovered = cost of the 2 kept');
    t_records_ok('after a mixed credit and refund');
});

t_test('Payments after a return recover only the cost of what the customer kept', function (): void {
    $a = t_product('Item A4', '50.00', '10.00', 5);
    $b = t_product('Item B4', '50.00', '70.00', 5);
    $c = t_customer('Tita Baby');
    $u = t_utang($c, [$a => 1, $b => 1]);
    ReturnService::create($u, [['sale_item_id' => t_item($u, $a), 'quantity' => 1, 'condition' => 'resalable']], 'changed_mind', '', t_token());
    $p1 = t_pay($c, p('25.00'));
    t_eq(p('35.00'), Money::fromDecimal(Database::value('SELECT cost_portion FROM payment_allocations WHERE payment_id = :p', ['p' => $p1])),
        'half the remaining utang recovers half of item B’s cost');
    t_pay($c, p('25.00'));
    t_eq(p('70.00'), PaymentService::recoveredCost($u), 'fully paid: cost of item B exactly');
    t_records_ok('after payments following a return');
});

t_test('A payment cannot be voided when a later return relied on it; an earlier one can be', function (): void {
    $a = t_product('Soap bar', '30.00', '22.00', 10);
    $c = t_customer('Manang Fe');
    $u = t_utang($c, [$a => 3]);   // ₱90
    $pay = t_pay($c, p('90.00'));
    ReturnService::create($u, [['sale_item_id' => t_item($u, $a), 'quantity' => 1, 'condition' => 'resalable']], 'defective', '', t_token());
    t_throws(fn () => PaymentService::void($pay, 'mistake'), 'can no longer be voided');

    $u2 = t_utang($c, [$a => 2]);   // ₱60
    $r2 = ReturnService::create($u2, [['sale_item_id' => t_item($u2, $a), 'quantity' => 1, 'condition' => 'resalable']], 'defective', '', t_token());
    Database::run('UPDATE sale_returns SET created_at = created_at - INTERVAL 1 MINUTE WHERE id = :id', ['id' => $r2]);
    $pay2 = t_pay($c, p('30.00'));
    PaymentService::void($pay2, 'entered twice');
    t_eq(p('30.00'), CustomerService::balance($c), 'balance after voiding the later payment');
    t_records_ok('after payment void checks');
});

t_test('An utang with returns cannot be voided; the overview filters see returns', function (): void {
    $a = t_product('Shampoo sachet', '7.00', '5.00', 20);
    $c = t_customer('Aling Rosa');
    $u = t_utang($c, [$a => 4]);
    ReturnService::create($u, [['sale_item_id' => t_item($u, $a), 'quantity' => 4, 'condition' => 'resalable']], 'wrong_item', '', t_token());
    t_throws(fn () => SalesService::void($u, 'test'), 'cannot be voided');
    t_eq('paid', CustomerService::utangStatus($u)['payment_status'], 'fully returned utang is settled');
    $found = CustomerService::utangSearch(['status' => 'paid', 'q' => 'Aling Rosa'], 1);
    t_eq(1, $found['total'], 'listed as settled');
    t_eq(0, CustomerService::utangSearch(['status' => 'open', 'q' => 'Aling Rosa'], 1)['total'], 'not listed as open');
    t_eq(0, CustomerService::find($c)['balance'], 'customer balance');
    t_true(PaymentService::openUtang($c) === [], 'nothing left to pay');
    t_throws(fn () => t_pay($c, p('1.00')), 'no balance');
});

t_test('Product reports count returns on the day of the return', function (): void {
    $a = t_product('Report Test Juice', '25.00', '18.00', 20);
    $today = date('Y-m-d');
    $sale = t_cash_sale([$a => 5]);
    ReturnService::create($sale, [['sale_item_id' => t_item($sale, $a), 'quantity' => 2, 'condition' => 'damaged']], 'expired', '', t_token());
    $row = array_values(array_filter(ReportService::productSales($today, $today), static fn ($r) => $r['id'] === $a))[0] ?? null;
    t_true($row !== null, 'product listed');
    t_eq(3, $row['units'], 'units sold, net of returns');
    t_eq(p('75.00'), $row['sales'], 'value sold, net of returns');
    t_eq(p('54.00'), $row['cogs'], 'cost, net of returns');
    t_eq(1, $row['transactions'], 'still one sale');
    // A product report for yesterday is not changed by a return made today on an older sale.
    Database::run('UPDATE sales SET created_at = created_at - INTERVAL 1 DAY WHERE id = :id', ['id' => $sale]);
    Database::run('UPDATE stock_movements m JOIN sale_items i ON i.id = m.sale_item_id SET m.created_at = m.created_at - INTERVAL 1 DAY WHERE i.sale_id = :id', ['id' => $sale]);
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    $old = array_values(array_filter(ReportService::productSales($yesterday, $yesterday), static fn ($r) => $r['id'] === $a))[0];
    t_eq(5, $old['units'], 'yesterday still shows the 5 sold');
    $new = array_values(array_filter(ReportService::productSales($today, $today), static fn ($r) => $r['id'] === $a))[0];
    t_eq(-2, $new['units'], 'today shows the 2 returned');
    $totals = ReportService::salesTotals($yesterday, $today);
    t_true($totals['units'] >= 3, 'two-day totals include both');
    t_records_ok('after moving a sale to yesterday');
});

t_test('Customer ledger shows how many of each item were returned', function (): void {
    $a = t_product('Ledger Test Bread', '10.00', '7.00', 10);
    $c = t_customer('Ledger Customer');
    $u = t_utang($c, [$a => 5]);
    ReturnService::create($u, [['sale_item_id' => t_item($u, $a), 'quantity' => 2, 'condition' => 'resalable']], 'changed_mind', '', t_token());
    $ledger = CustomerService::ledger($c);
    t_eq(2, (int) $ledger[0]['returned_qty'], 'returned quantity on the ledger line');
    t_eq(p('30.00'), $ledger[0]['remaining'], 'utang balance on the ledger line');
});

t_test('Movement history links returns to their sale', function (): void {
    $a = t_product('History Return Item', '10.00', '8.00', 5);
    $sale = t_cash_sale([$a => 2]);
    $r = ReturnService::create($sale, [['sale_item_id' => t_item($sale, $a), 'quantity' => 1, 'condition' => 'resalable']], 'changed_mind', '', t_token());
    $rows = InventoryService::history(['product' => $a, 'type' => 'sale_return', 'from' => null, 'to' => null], 1)['rows'];
    t_eq(1, count($rows), 'one return row');
    t_eq($r, (int) $rows[0]['return_id'], 'return id');
    t_eq($sale, (int) $rows[0]['return_sale_id'], 'sale id');
});
