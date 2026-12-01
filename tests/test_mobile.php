<?php

declare(strict_types=1);

// Phones and remote access (Phase 11): HTTPS detection behind a secure tunnel, and the dashboard's
// recent-activity data.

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
