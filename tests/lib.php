<?php

declare(strict_types=1);

// A very small test helper: no framework needed, so the tests run on a plain XAMPP.

use App\Core\Database;
use App\Core\Money;
use App\Services\CustomerService;
use App\Services\PaymentService;
use App\Services\ProductService;
use App\Services\ReportService;
use App\Services\SalesService;

$GLOBALS['t_results'] = ['passed' => 0, 'failed' => 0, 'current' => '', 'failures' => []];

function t_group(string $name): void
{
    echo "\n{$name}\n";
}

/** Runs one test. A test that throws an unexpected exception fails. */
function t_test(string $name, callable $test): void
{
    $GLOBALS['t_results']['current'] = $name;
    $before = $GLOBALS['t_results']['failed'];
    try {
        $test();
    } catch (Throwable $e) {
        t_fail('unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    }
    if ($GLOBALS['t_results']['failed'] === $before) {
        $GLOBALS['t_results']['passed']++;
        echo "  ✓ {$name}\n";
    } else {
        echo "  ✗ {$name}\n";
    }
}

function t_fail(string $message): void
{
    $GLOBALS['t_results']['failed']++;
    $GLOBALS['t_results']['failures'][] = $GLOBALS['t_results']['current'] . ': ' . $message;
    echo "      FAILED: {$message}\n";
}

function t_eq(mixed $expected, mixed $actual, string $what): void
{
    if ($expected !== $actual) {
        t_fail("{$what}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function t_true(bool $condition, string $what): void
{
    if (!$condition) {
        t_fail($what);
    }
}

/** Expects $work to throw $class (a DomainException by default) whose message contains $text. */
function t_throws(callable $work, string $text, string $class = DomainException::class): void
{
    try {
        $work();
    } catch (Throwable $e) {
        if (!$e instanceof $class) {
            t_fail('expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage());
        } elseif (!str_contains($e->getMessage(), $text)) {
            t_fail("expected a message with “{$text}”, got: " . $e->getMessage());
        }
        return;
    }
    t_fail("expected {$class} (“{$text}”), nothing was thrown");
}

function t_summary(): int
{
    $r = $GLOBALS['t_results'];
    echo "\n" . ($r['failed'] === 0 ? 'ALL PASSED' : 'FAILURES') . ": {$r['passed']} passed, {$r['failed']} failed\n";
    foreach ($r['failures'] as $failure) {
        echo "  - {$failure}\n";
    }
    return $r['failed'] === 0 ? 0 : 1;
}

// ---------- Making records ----------

function t_token(): string
{
    return bin2hex(random_bytes(16));
}

/** Pesos as text ("26.50") to centavos. */
function p(string $pesos): int
{
    return Money::parse($pesos);
}

/** A new product; prices in pesos, cost per unit in pesos (up to 4 decimals). */
function t_product(string $name, string $price, string $cost, int $stock, string $unit = 'piece', bool $active = true): int
{
    static $category = null;
    $category ??= (int) Database::value('SELECT MIN(id) FROM categories');
    $id = ProductService::create([
        'category_id' => $category, 'name' => $name, 'brand' => '', 'variant' => '', 'barcode' => '',
        'image_path' => null, 'image_url' => null, 'unit' => $unit,
        'selling_price' => p($price), 'reorder_level' => 0,
        'cost_price' => Money::parse($cost, Money::COST_DECIMALS), 'stock' => $stock,
    ]);
    if (!$active) {
        ProductService::setActive($id, false);
    }
    return $id;
}

/** @return array{id: int, name: string, qty: int, value: int, cost: int, price: int} */
function t_stock(int $productId): array
{
    $row = ProductService::find($productId);
    return [
        'qty' => (int) $row['stock_qty'],
        'value' => Money::fromDecimal($row['stock_value']),
        'cost' => Money::fromDecimal($row['cost_price'], Money::COST_DECIMALS),
    ];
}

/** @param array<int, int> $lines product id => quantity */
function t_lines(array $lines): array
{
    $out = [];
    foreach ($lines as $productId => $qty) {
        $out[] = ['product_id' => $productId, 'quantity' => $qty,
            'expected_price' => Money::fromDecimal(ProductService::find($productId)['selling_price'])];
    }
    return $out;
}

function t_cash_sale(array $lines): int
{
    return SalesService::create(t_lines($lines), null, '', t_token());
}

function t_utang(int $customerId, array $lines): int
{
    return SalesService::createUtang($customerId, t_lines($lines), '', t_token());
}

function t_customer(string $name): int
{
    return CustomerService::create(['name' => $name, 'phone' => '', 'address' => '']);
}

function t_pay(int $customerId, int $amount, ?array $split = null): int
{
    return PaymentService::create($customerId, $amount, $split, '', t_token());
}

/** The sale line id of a product in a sale. */
function t_item(int $saleId, int $productId): int
{
    return (int) Database::value('SELECT id FROM sale_items WHERE sale_id = :s AND product_id = :p', ['s' => $saleId, 'p' => $productId]);
}

/** Every record check holds, and the capital report balances for all time. */
function t_records_ok(string $when): void
{
    foreach (ReportService::consistencyChecks() as $label => $passed) {
        t_true($passed, "record check failed {$when}: {$label}");
    }
    t_true(ReportService::capitalFlow(null, null)['balanced'], "capital flow does not balance {$when}");
    // Each product's stored stock equals its last ledger row.
    $bad = (int) Database::value(
        'SELECT COUNT(*) FROM products p
          WHERE p.stock_qty <> COALESCE((SELECT m.qty_after FROM stock_movements m WHERE m.product_id = p.id ORDER BY m.id DESC LIMIT 1), 0)
             OR p.stock_value <> COALESCE((SELECT m.value_after FROM stock_movements m WHERE m.product_id = p.id ORDER BY m.id DESC LIMIT 1), 0)'
    );
    t_eq(0, $bad, "products whose stock differs from the ledger {$when}");
}

/** Today's cash totals. */
function t_cash(): array
{
    return ReportService::cashTotals(date('Y-m-d'), date('Y-m-d'));
}
