<?php

declare(strict_types=1);

// Phones and remote access (Phase 11): HTTPS detection behind a secure tunnel, and the dashboard's
// recent-activity data.

use App\Core\Money;
use App\Services\CustomerService;
use App\Services\ProductService;
use App\Services\ReportService;
use App\Services\ReturnService;

t_group('Phones and remote access');

t_test('HTTPS is recognised directly and through a tunnel on this computer only', function (): void {
    $saved = $_SERVER;
    try {
        $_SERVER = ['REMOTE_ADDR' => '192.168.1.20'];
        t_eq(false, is_https(), 'plain http from a phone on the Wi-Fi');
        $_SERVER = ['REMOTE_ADDR' => '192.168.1.20', 'HTTPS' => 'on'];
        t_eq(true, is_https(), 'Apache with a certificate');
        $_SERVER = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https'];
        t_eq(true, is_https(), 'tunnel on this computer (IPv4) saying https');
        $_SERVER = ['REMOTE_ADDR' => '::1', 'HTTP_X_FORWARDED_PROTO' => 'https, http'];
        t_eq(true, is_https(), 'tunnel on this computer (IPv6), first of several values');
        $_SERVER = ['REMOTE_ADDR' => '192.168.1.20', 'HTTP_X_FORWARDED_PROTO' => 'https'];
        t_eq(false, is_https(), 'a phone on the Wi-Fi pretending to be a tunnel is not believed');
        $_SERVER = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'http'];
        t_eq(false, is_https(), 'local request saying http');
        $_SERVER = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'store-pc.tail1234.ts.net'];
        t_eq(false, is_https(), 'a name not listed in app.https_hosts');
        $_SERVER = ['REMOTE_ADDR' => '127.0.0.1', 'HTTPS' => 'off'];
        t_eq(false, is_https(), 'HTTPS=off');
    } finally {
        $_SERVER = $saved;
    }
});

t_test('Recent transactions: newest first, every kind, amounts and voids as recorded', function (): void {
    $a = t_product('Recent Activity Item', '10.00', '7.00', 50);
    $c = t_customer('Recent Activity Customer');
    $sale = t_cash_sale([$a => 2]);
    $utang = t_utang($c, [$a => 3]);
    $pay = t_pay($c, p('10.00'));
    $ret = ReturnService::create($sale, [['sale_item_id' => t_item($sale, $a), 'quantity' => 1, 'condition' => 'resalable']], 'changed_mind', '', t_token());
    $void = t_cash_sale([$a => 1]);
    App\Services\SalesService::void($void, 'test');
    $rows = ReportService::recentTransactions(50);
    $find = static function (string $kind, int $id) use ($rows): ?array {
        foreach ($rows as $r) {
            if ($r['kind'] === $kind && $r['id'] === $id) {
                return $r;
            }
        }
        return null;
    };
    t_eq(p('20.00'), $find('cash', $sale)['amount'] ?? null, 'cash sale amount');
    t_eq(p('30.00'), $find('credit', $utang)['amount'] ?? null, 'utang amount');
    t_eq('Recent Activity Customer', $find('credit', $utang)['customer'] ?? null, 'utang customer');
    t_eq(p('10.00'), $find('payment', $pay)['amount'] ?? null, 'payment amount');
    t_eq(p('10.00'), $find('return', $ret)['refund'] ?? null, 'return refund');
    t_eq('voided', $find('cash', $void)['status'] ?? null, 'a voided sale is listed as voided');
    $times = array_column($rows, 'at');
    $sorted = $times;
    rsort($sorted);
    t_eq($sorted, $times, 'newest first');
    t_eq(3, count(ReportService::recentTransactions(3)), 'limit');
});

t_test('Edit forms opened before a change on another device do not undo it', function (): void {
    $id = t_product('Edit Conflict Item', '10.00', '7.00', 20);
    $c = t_customer('Edit Conflict Customer');
    $data = static fn (string $price): array => [
        'category_id' => (int) ProductService::find($id)['category_id'], 'name' => 'Edit Conflict Item', 'brand' => '', 'variant' => '',
        'barcode' => '', 'image_path' => null, 'image_url' => null, 'unit' => 'piece',
        'cost_price' => Money::fromDecimal(ProductService::find($id)['cost_price'], Money::COST_DECIMALS),
        'selling_price' => p($price), 'stock' => 0, 'reorder_level' => 5,
    ];
    $phoneForm = ProductService::editVersion(ProductService::find($id));   // the phone opens the edit form
    $computerForm = ProductService::editVersion(ProductService::find($id));
    ProductService::update($id, $data('12.00'), ['cost_price' => $data('12.00')['cost_price'], 'version' => $computerForm]);
    t_throws(fn () => ProductService::update($id, $data('10.00'), ['cost_price' => $data('10.00')['cost_price'], 'version' => $phoneForm]),
        'changed on another device', App\Core\ChangedElsewhere::class);
    t_eq('12.00', ProductService::find($id)['selling_price'], 'the computer’s new price is kept');

    // Selling and restocking change stock and cost, not the details the form edits: no conflict.
    $form = ProductService::editVersion(ProductService::find($id));
    t_cash_sale([$id => 2]);
    App\Services\RestockService::create(['purchased_on' => date('Y-m-d'), 'supplier' => 'QA', 'reference_no' => '', 'remarks' => '', 'form_token' => t_token()],
        [['product_id' => $id, 'quantity' => 5, 'line_total' => p('40.00')]]);
    ProductService::update($id, $data('13.00'), ['cost_price' => $data('13.00')['cost_price'], 'version' => $form]);
    t_eq('13.00', ProductService::find($id)['selling_price'], 'saved after a sale and a restock');

    $phone = CustomerService::editVersion(CustomerService::find($c));
    CustomerService::update($c, ['name' => 'Edit Conflict Customer', 'phone' => '09170000001', 'address' => ''], CustomerService::editVersion(CustomerService::find($c)));
    t_throws(fn () => CustomerService::update($c, ['name' => 'Edit Conflict Customer', 'phone' => '', 'address' => 'Purok 2'], $phone),
        'changed on another device', App\Core\ChangedElsewhere::class);
    t_eq('09170000001', CustomerService::find($c)['phone'], 'the computer’s new number is kept');
});
