<?php

declare(strict_types=1);

use App\Core\AlreadySaved;
use App\Core\Database;
use App\Core\Money;
use App\Services\ConversionService;
use App\Services\InventoryService;
use App\Services\ReportService;

t_group('Repack / tingi conversion');

/** Total inventory value of all products. */
function t_inventory_value(): int
{
    return ReportService::inventoryNow()['value'];
}

t_test('1 pack becomes 20 sticks: source down, target up, the cost moves with them', function (): void {
    $pack = t_product('Marlboro Red pack (repack)', '170.00', '150.00', 2, 'pack');
    $stick = t_product('Marlboro Red stick', '9.00', '0', 0, 'stick');
    $totalBefore = t_inventory_value();
    $id = ConversionService::create($pack, 1, $stick, 20, '', t_token());
    t_eq(['qty' => 1, 'value' => p('150.00'), 'cost' => 1500000], t_stock($pack), 'pack after');
    t_eq(['qty' => 20, 'value' => p('150.00'), 'cost' => 75000], t_stock($stick), 'sticks after (₱7.50 each)');
    t_eq(p('150.00'), Money::fromDecimal(ConversionService::find($id)['value']), 'value moved');
    t_eq($totalBefore, t_inventory_value(), 'total inventory value unchanged');
    $rows = Database::rows('SELECT product_id, type, qty_change, value_change FROM stock_movements WHERE conversion_id = :id ORDER BY id', ['id' => $id]);
    t_eq([
        ['product_id' => $pack, 'type' => 'repack_out', 'qty_change' => -1, 'value_change' => '-150.00'],
        ['product_id' => $stick, 'type' => 'repack_in', 'qty_change' => 20, 'value_change' => '150.00'],
    ], $rows, 'both movements in the stock history');
    t_records_ok('after a repack');
});

t_test('Repacking into a product that has stock gives the weighted-average cost', function (): void {
    $sack = t_product('Rice sack 25kg (repack)', '1350.00', '1100.00', 2, 'sack');
    $kilo = t_product('Rice per kilo', '55.00', '48.00', 10, 'kilo');       // ₱480.00 on hand
    ConversionService::create($sack, 1, $kilo, 25, 'Opened a sack', t_token());
    t_eq(['qty' => 35, 'value' => p('1580.00'), 'cost' => Money::mulDiv(p('1580.00'), 100, 35)], t_stock($kilo), 'kilos after');
    t_records_ok('after a repack into existing stock');
});

t_test('Selling repacked units uses their new cost, so profit is right', function (): void {
    $box = t_product('Candy box of 50 (repack)', '60.00', '40.00', 1, 'box');
    $piece = t_product('Candy piece', '1.50', '0', 0);
    ConversionService::create($box, 1, $piece, 50, '', t_token());
    $before = t_cash();
    t_cash_sale([$piece => 10]);
    $after = t_cash();
    t_eq(p('15.00'), $after['received'] - $before['received'], 'cash received');
    t_eq(p('8.00'), $after['cogs'] - $before['cogs'], 'cost: 10 × ₱0.80');
    t_eq(p('7.00'), $after['gross'] - $before['gross'], 'gross profit');
    t_records_ok('after selling repacked units');
});

t_test('Rounding: a value that does not divide evenly still moves exactly', function (): void {
    $pack = t_product('Biscuit pack of 3 (repack)', '12.00', '10.00', 1, 'pack');
    $piece = t_product('Biscuit piece', '4.00', '0', 0);
    ConversionService::create($pack, 1, $piece, 3, '', t_token());
    t_eq(p('10.00'), t_stock($piece)['value'], 'all ₱10.00 moved');
    t_eq(0, t_stock($pack)['value'], 'nothing left on the empty pack');
    t_cash_sale([$piece => 1]);
    t_cash_sale([$piece => 1]);
    t_cash_sale([$piece => 1]);
    t_eq(['qty' => 0, 'value' => 0], array_slice(t_stock($piece), 0, 2), 'selling all three leaves exactly zero');
    $cost = Money::fromDecimal((string) Database::value(
        'SELECT SUM(i.line_cost) FROM sale_items i WHERE i.product_id = :p', ['p' => $piece]));
    t_eq(p('10.00'), $cost, 'the three sales together cost exactly ₱10.00');
    t_records_ok('after a repack with rounding');
});

t_test('Negative stock is impossible: repacking more than on hand is refused and nothing changes', function (): void {
    $pack = t_product('Sugar 1kg (repack)', '75.00', '60.00', 1, 'pack');
    $bag = t_product('Sugar 1/4 kg', '20.00', '0', 0, 'bag');
    $before = [t_stock($pack), t_stock($bag)];
    $count = (int) Database::value('SELECT COUNT(*) FROM conversions');
    t_throws(fn () => ConversionService::create($pack, 2, $bag, 8, '', t_token()), 'Not enough stock');
    t_eq($before, [t_stock($pack), t_stock($bag)], 'stock unchanged');
    t_eq($count, (int) Database::value('SELECT COUNT(*) FROM conversions'), 'no repack saved');
    $empty = t_product('Empty product (repack)', '10.00', '5.00', 0);
    t_throws(fn () => ConversionService::create($empty, 1, $bag, 1, '', t_token()), 'Not enough stock');
});

t_test('Repack rules: two different products, quantities above 0, target not archived', function (): void {
    $a = t_product('Repack rule A', '10.00', '5.00', 5);
    $archived = t_product('Repack rule archived', '10.00', '5.00', 0, 'piece', false);
    t_throws(fn () => ConversionService::create($a, 1, $a, 2, '', t_token()), 'two different products');
    t_throws(fn () => ConversionService::create($a, 0, $archived, 2, '', t_token()), 'at least 1');
    t_throws(fn () => ConversionService::create($a, 1, $archived, 0, '', t_token()), 'at least 1');
    t_throws(fn () => ConversionService::create($a, 1, $archived, 2, '', t_token()), 'archived');
    t_throws(fn () => ConversionService::create($a, 1, 999999, 2, '', t_token()), 'no longer exists');
});

t_test('The same repack form sent twice is saved once', function (): void {
    $pack = t_product('Twice pack (repack)', '100.00', '80.00', 3, 'pack');
    $piece = t_product('Twice piece', '10.00', '0', 0);
    $token = t_token();
    $id = ConversionService::create($pack, 1, $piece, 10, '', $token);
    try {
        ConversionService::create($pack, 1, $piece, 10, '', $token);
        t_fail('the second save was not refused');
    } catch (AlreadySaved $e) {
        t_eq($id, $e->id, 'points to the first repack');
    }
    t_eq(2, t_stock($pack)['qty'], 'only one pack opened');
});

t_test('Voiding a repack puts both products back exactly', function (): void {
    $pack = t_product('Void pack (repack)', '170.00', '150.00', 2, 'pack');
    $stick = t_product('Void stick', '9.00', '8.00', 5, 'stick');
    $before = [t_stock($pack), t_stock($stick)];
    $id = ConversionService::create($pack, 1, $stick, 20, '', t_token());
    t_eq(null, ConversionService::voidBlocker(ConversionService::find($id)), 'can be voided');
    ConversionService::void($id, 'Wrong product');
    t_eq($before[0]['qty'], t_stock($pack)['qty'], 'pack quantity back');
    t_eq($before[0]['value'], t_stock($pack)['value'], 'pack value back');
    t_eq($before[1]['qty'], t_stock($stick)['qty'], 'stick quantity back');
    t_eq($before[1]['value'], t_stock($stick)['value'], 'stick value back');
    t_eq('voided', ConversionService::find($id)['status'], 'marked voided, kept');
    t_throws(fn () => ConversionService::void($id, 'again'), 'already voided');
    t_eq(4, (int) Database::value('SELECT COUNT(*) FROM stock_movements WHERE conversion_id = :id', ['id' => $id]), 'four history rows');
    t_records_ok('after voiding a repack');
});

t_test('A repack cannot be voided once its units were sold', function (): void {
    $pack = t_product('Sold pack (repack)', '170.00', '150.00', 1, 'pack');
    $stick = t_product('Sold stick', '9.00', '0', 0, 'stick');
    $id = ConversionService::create($pack, 1, $stick, 20, '', t_token());
    t_cash_sale([$stick => 3]);
    t_true(ConversionService::voidBlocker(ConversionService::find($id)) !== null, 'void blocker shown');
    t_throws(fn () => ConversionService::void($id, 'test'), 'cannot be voided');
    t_eq(17, t_stock($stick)['qty'], 'nothing changed');
    t_records_ok('after a refused repack void');
});

t_test('Repacks show in the capital report as a zero line and the report balances', function (): void {
    $flow = ReportService::capitalFlow(date('Y-m-d'), date('Y-m-d'));
    t_eq(0, $flow['repacks'], 'repacks line');
    t_true($flow['balanced'], 'balanced');
    t_eq(0, ReportService::stockLosses(date('Y-m-d'), date('Y-m-d'))['by_reason']['other'] ?? 0, 'repacks are not losses');
});

t_test('The form suggests the last repack of a product', function (): void {
    $pack = t_product('Suggest pack (repack)', '100.00', '80.00', 3, 'pack');
    $piece = t_product('Suggest piece', '10.00', '0', 0);
    ConversionService::create($pack, 1, $piece, 12, '', t_token());
    t_eq(['target' => $piece, 'source_qty' => 1, 'target_qty' => 12], ConversionService::lastBySource()[$pack] ?? null, 'last repack');
    $history = InventoryService::history(['product' => $piece, 'type' => 'repack_in', 'from' => null, 'to' => null], 1)['rows'];
    t_eq('Suggest pack (repack)', $history[0]['conversion_other'], 'history names the other product');
});
