<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Money;
use DateTimeImmutable;

/**
 * Report figures, read straight from the records. Money is returned in centavos.
 *
 * Money (cash basis, Phase 8): see cashTotals(). Only money actually received counts as sales:
 * cash sales and utang payments. Goods taken on utang count when they are paid.
 * Goods released (salesTotals, productSales...): every completed sale line, cash or utang, so they
 * show what moved: units, value at selling price (Σ line_total) and its saved cost (Σ line_cost).
 * Returned items (Phase 10) come off these on the day they were returned, so a past period never
 * changes because of a later return.
 * Capital figures come from the stock ledger (stock_movements), the record of every peso of
 * stock value that came in or went out.
 */
final class ReportService
{
    public const GROUPS = ['day' => 'Daily', 'week' => 'Weekly', 'month' => 'Monthly'];

    /** Earliest date used when a report covers all time. */
    public const BEGINNING = '2000-01-01';

    /** How productSales() can rank products. */
    public const RANKINGS = [
        'units' => 'Best-selling',
        'frequency' => 'Fast-moving',
        'sales' => 'Highest value sold',
        'profit' => 'Highest margin',
    ];

    /** The stock alerts show sales over this many days, today included. */
    public const RECENT_DAYS = 30;

    /** A period's money figures, all zero (see cashTotals()). */
    public const CASH_ZERO = [
        'cash_sales' => 0, 'cash_count' => 0, 'cash_cost' => 0,
        'payments' => 0, 'payment_count' => 0, 'payment_cost' => 0,
        'received' => 0, 'cogs' => 0, 'gross' => 0, 'expenses' => 0, 'net' => 0,
        'utang' => 0, 'utang_count' => 0, 'utang_cost' => 0,
        'refunds' => 0, 'refund_count' => 0, 'return_cost' => 0, 'utang_returned' => 0,
    ];

    /**
     * Money received in a period and the profit on it (cash basis):
     *   cash_sales  = completed cash sales made in the period        (cost: their saved cost, cash_cost)
     *   payments    = utang payments received in the period          (cost: their saved cost portions)
     *   refunds     = cash paid back to customers for returned items, on the day of the return
     *   received    = cash_sales + payments − refunds: the cash kept, which is the collected revenue
     *   cogs        = cash_cost + payment_cost − return_cost: the cost of the goods that money paid for
     *                 (return_cost: the cost of goods sold that returns took back, see ReturnService)
     *   gross       = received − cogs                                (collected gross profit)
     *   expenses    = operating expenses dated in the period
     *   net         = gross − expenses                               (net profit)
     * utang (goods taken on utang in the period, not money yet) is reported apart and never added in,
     * and so is utang_returned (what returns took off customers' utang).
     *
     * @return array<string, int> keys of CASH_ZERO
     */
    public static function cashTotals(string $from, string $to): array
    {
        return self::cashByPeriod($from, $to, 'all')[0] ?? ['period_start' => $from] + self::CASH_ZERO;
    }

    /**
     * cashTotals() per day, week (Monday to Sunday), month, or 'all' (one row), newest first.
     * Periods with nothing at all are left out.
     *
     * @return list<array<string, int|string>>
     */
    public static function cashByPeriod(string $from, string $to, string $group): array
    {
        $period = static fn (string $column): string => match ($group) {
            'week' => "DATE_SUB(DATE({$column}), INTERVAL WEEKDAY({$column}) DAY)",
            'month' => "DATE_FORMAT({$column}, '%Y-%m-01')",
            'day' => "DATE({$column})",
            default => "'total'",
        };
        $range = self::range($from, $to);
        $rows = [];
        $add = static function (string $key, string $field, mixed $value, bool $money = true) use (&$rows): void {
            $rows[$key] ??= ['period_start' => $key] + self::CASH_ZERO;
            $rows[$key][$field] += $money ? Money::fromDecimal((string) $value) : (int) $value;
        };

        foreach (Database::rows(
            "SELECT {$period('created_at')} AS period_start, type, COUNT(*) AS n,
                    SUM(total_amount) AS amount, SUM(total_cost) AS cost
               FROM sales
              WHERE status = 'completed' AND created_at >= :from AND created_at < :to + INTERVAL 1 DAY
              GROUP BY period_start, type",
            $range
        ) as $row) {
            $prefix = $row['type'] === 'credit' ? 'utang' : 'cash';
            $add($row['period_start'], $prefix === 'cash' ? 'cash_sales' : 'utang', $row['amount']);
            $add($row['period_start'], $prefix . '_count', $row['n'], false);
            $add($row['period_start'], $prefix . '_cost', $row['cost']);
        }
        foreach (Database::rows(
            "SELECT {$period('p.created_at')} AS period_start, COUNT(*) AS n, SUM(p.amount) AS amount
               FROM customer_payments p
              WHERE p.status = 'recorded' AND p.created_at >= :from AND p.created_at < :to + INTERVAL 1 DAY
              GROUP BY period_start",
            $range
        ) as $row) {
            $add($row['period_start'], 'payments', $row['amount']);
            $add($row['period_start'], 'payment_count', $row['n'], false);
        }
        foreach (Database::rows(
            "SELECT {$period('p.created_at')} AS period_start, SUM(a.cost_portion) AS cost
               FROM payment_allocations a JOIN customer_payments p ON p.id = a.payment_id
              WHERE p.status = 'recorded' AND p.created_at >= :from AND p.created_at < :to + INTERVAL 1 DAY
              GROUP BY period_start",
            $range
        ) as $row) {
            $add($row['period_start'], 'payment_cost', $row['cost']);
        }
        foreach (Database::rows(
            "SELECT {$period('r.created_at')} AS period_start, SUM(r.refund_amount > 0) AS n, SUM(r.refund_amount) AS refunds,
                    SUM(r.cost_reversed) AS cost, SUM(r.credit_amount) AS credit
               FROM sale_returns r
              WHERE r.created_at >= :from AND r.created_at < :to + INTERVAL 1 DAY
              GROUP BY period_start",
            $range
        ) as $row) {
            $add($row['period_start'], 'refunds', $row['refunds']);
            $add($row['period_start'], 'refund_count', $row['n'], false);
            $add($row['period_start'], 'return_cost', $row['cost']);
            $add($row['period_start'], 'utang_returned', $row['credit']);
        }
        foreach (Database::rows(
            "SELECT {$period('spent_on')} AS period_start, SUM(amount) AS amount
               FROM expenses
              WHERE status = 'recorded' AND spent_on BETWEEN :from AND :to
              GROUP BY period_start",
            ['from' => $from, 'to' => $to]
        ) as $row) {
            $add($row['period_start'], 'expenses', $row['amount']);
        }

        foreach ($rows as &$row) {
            $row['received'] = $row['cash_sales'] + $row['payments'] - $row['refunds'];
            $row['cogs'] = $row['cash_cost'] + $row['payment_cost'] - $row['return_cost'];
            $row['gross'] = $row['received'] - $row['cogs'];
            $row['net'] = $row['gross'] - $row['expenses'];
        }
        unset($row);
        krsort($rows);
        return array_values($rows);
    }

    /** Money received on every day from $from to $to, oldest first; days with nothing are zero. */
    public static function dailyCash(string $from, string $to): array
    {
        return self::fillPeriods(self::cashByPeriod($from, $to, 'day'), new DateTimeImmutable($from), new DateTimeImmutable($to), '+1 day', self::CASH_ZERO);
    }

    /** Money received in each of the $months months up to the month of $through, oldest first. */
    public static function monthlyCash(string $through, int $months = 12): array
    {
        $last = new DateTimeImmutable(substr($through, 0, 7) . '-01');
        $first = $last->modify('-' . ($months - 1) . ' months');
        return self::fillPeriods(self::cashByPeriod($first->format('Y-m-d'), $last->format('Y-m-t'), 'month'), $first, $last, '+1 month', self::CASH_ZERO);
    }

    /**
     * Receivables: what customers owed at the end of $asOf (or now): utang made up to then minus
     * payments received and returns credited up to then, leaving out voided records.
     */
    public static function receivables(?string $asOf = null): int
    {
        $until = ['until' => ($asOf ?? '9999-12-30') . ' 00:00:00'];
        $borrowed = Money::fromDecimal((string) Database::value(
            "SELECT COALESCE(SUM(total_amount), 0) FROM sales
              WHERE type = 'credit' AND status = 'completed' AND created_at < :until + INTERVAL 1 DAY",
            $until
        ));
        $paid = Money::fromDecimal((string) Database::value(
            "SELECT COALESCE(SUM(amount), 0) FROM customer_payments
              WHERE status = 'recorded' AND created_at < :until + INTERVAL 1 DAY",
            $until
        ));
        $returned = Money::fromDecimal((string) Database::value(
            "SELECT COALESCE(SUM(r.credit_amount), 0) FROM sale_returns r JOIN sales s ON s.id = r.sale_id
              WHERE s.status = 'completed' AND r.created_at < :until + INTERVAL 1 DAY",
            $until
        ));
        return $borrowed - $paid - $returned;
    }

    /**
     * Goods released in a period: completed sale lines, less the items returned in the period.
     *
     * @return array{transactions: int, units: int, products: int, sales: int, cogs: int, profit: int}
     */
    public static function salesTotals(string $from, string $to): array
    {
        $row = Database::row(
            "SELECT COUNT(DISTINCT s.id) AS transactions, COUNT(DISTINCT i.product_id) AS products,
                    COALESCE(SUM(i.quantity), 0) AS units,
                    COALESCE(SUM(i.line_total), 0) AS sales, COALESCE(SUM(i.line_cost), 0) AS cogs
               FROM sales s JOIN sale_items i ON i.sale_id = s.id
              WHERE s.status = 'completed' AND s.created_at >= :from AND s.created_at < :to + INTERVAL 1 DAY",
            self::range($from, $to)
        );
        $returned = Database::row(
            'SELECT COALESCE(SUM(ri.quantity), 0) AS units, COALESCE(SUM(ri.line_total), 0) AS sales, COALESCE(SUM(ri.line_cost), 0) AS cogs
               FROM sale_return_items ri JOIN sale_returns r ON r.id = ri.return_id
              WHERE r.created_at >= :from AND r.created_at < :to + INTERVAL 1 DAY',
            self::range($from, $to)
        );
        $row['units'] = (int) $row['units'] - (int) $returned['units'];
        $row['sales'] = Money::toDecimal(Money::fromDecimal((string) $row['sales']) - Money::fromDecimal((string) $returned['sales']));
        $row['cogs'] = Money::toDecimal(Money::fromDecimal((string) $row['cogs']) - Money::fromDecimal((string) $returned['cogs']));
        return self::salesRow($row) + ['products' => (int) $row['products']];
    }

    /**
     * The same totals per day, per week (Monday to Sunday) or per month, newest first.
     * Periods without sales are left out.
     *
     * @return list<array{period_start: string, transactions: int, units: int, sales: int, cogs: int, profit: int}>
     */
    public static function salesByPeriod(string $from, string $to, string $group): array
    {
        $periodStart = match ($group) {
            'week' => 'DATE_SUB(DATE(s.created_at), INTERVAL WEEKDAY(s.created_at) DAY)',
            'month' => "DATE_FORMAT(s.created_at, '%Y-%m-01')",
            default => 'DATE(s.created_at)',
        };
        $rows = Database::rows(
            "SELECT {$periodStart} AS period_start, COUNT(DISTINCT s.id) AS transactions,
                    SUM(i.quantity) AS units, SUM(i.line_total) AS sales, SUM(i.line_cost) AS cogs
               FROM sales s JOIN sale_items i ON i.sale_id = s.id
              WHERE s.status = 'completed' AND s.created_at >= :from AND s.created_at < :to + INTERVAL 1 DAY
              GROUP BY period_start
              ORDER BY period_start DESC",
            self::range($from, $to)
        );
        return array_map(static fn (array $row): array => ['period_start' => (string) $row['period_start']] + self::salesRow($row), $rows);
    }

    /**
     * Stock that left without being sold (stock out, count adjustments), at cost, by reason.
     * A count that found extra stock lowers the loss for its reason.
     *
     * @return array{total: int, by_reason: array<string, int>}
     */
    public static function stockLosses(string $from, string $to): array
    {
        $rows = Database::rows(
            "SELECT reason, SUM(-value_change) AS loss
               FROM stock_movements
              WHERE type IN ('stock_out', 'adjustment') AND created_at >= :from AND created_at < :to + INTERVAL 1 DAY
              GROUP BY reason
              ORDER BY loss DESC",
            self::range($from, $to)
        );
        $byReason = [];
        foreach ($rows as $row) {
            $byReason[$row['reason']] = Money::fromDecimal((string) $row['loss']);
        }
        return ['total' => array_sum($byReason), 'by_reason' => $byReason];
    }

    /**
     * The stock on the shelves right now.
     *
     * @return array{value: int, units: int, products: int, potential_sales: int}
     */
    public static function inventoryNow(): array
    {
        $row = Database::row(
            'SELECT COALESCE(SUM(stock_value), 0) AS value, COALESCE(SUM(stock_qty), 0) AS units,
                    COALESCE(SUM(stock_qty > 0), 0) AS products, COALESCE(SUM(stock_qty * selling_price), 0) AS potential_sales
               FROM products'
        );
        return [
            'value' => Money::fromDecimal((string) $row['value']),
            'units' => (int) $row['units'],
            'products' => (int) $row['products'],
            'potential_sales' => Money::fromDecimal((string) $row['potential_sales']),
        ];
    }

    /**
     * How the stock value (puhunan on the shelves) changed over a period, from the ledger:
     *   start + opening stock + purchases − cost of goods sold − stock losses ± price changes ± repacks = end
     * Cost of goods sold is after voids and returns. Repacks move value between products, so their
     * line is zero unless the records disagree.
     * $from/$to null mean from the very first record / up to now.
     *
     * @return array{start: int, opening: int, purchases: int, cogs: int, losses: int, revaluation: int, repacks: int, end: int, balanced: bool}
     */
    public static function capitalFlow(?string $from, ?string $to): array
    {
        $range = self::range($from ?? self::BEGINNING, $to ?? date('Y-m-d'));
        $start = Money::fromDecimal((string) Database::value(
            'SELECT COALESCE(SUM(value_change), 0) FROM stock_movements WHERE created_at < :from',
            ['from' => $range['from']]
        ));
        $end = Money::fromDecimal((string) Database::value(
            'SELECT COALESCE(SUM(value_change), 0) FROM stock_movements WHERE created_at < :to + INTERVAL 1 DAY',
            ['to' => $range['to']]
        ));
        $byType = [];
        foreach (Database::rows(
            'SELECT type, SUM(value_change) AS total FROM stock_movements
              WHERE created_at >= :from AND created_at < :to + INTERVAL 1 DAY GROUP BY type',
            $range
        ) as $row) {
            $byType[$row['type']] = Money::fromDecimal((string) $row['total']);
        }
        $sum = static fn (string ...$types): int => array_sum(array_map(static fn (string $t): int => $byType[$t] ?? 0, $types));

        $flow = [
            'start' => $start,
            'opening' => $sum('opening'),
            'purchases' => $sum('restock', 'restock_void'),
            'cogs' => -$sum('sale', 'sale_void', 'sale_return'),
            'losses' => -$sum('stock_out', 'adjustment'),
            'revaluation' => $sum('cost_change'),
            'repacks' => $sum('repack_out', 'repack_in'),
            'end' => $end,
        ];
        $flow['balanced'] = $flow['start'] + $flow['opening'] + $flow['purchases'] - $flow['cogs']
            - $flow['losses'] + $flow['revaluation'] + $flow['repacks'] === $flow['end'];
        return $flow;
    }

    /**
     * Cross-checks between the ledger and the other records, for all time. Each must hold;
     * if one ever fails, the records disagree and need looking into.
     *
     * @return array<string, bool>
     */
    public static function consistencyChecks(): array
    {
        $ledgerValue = Money::fromDecimal((string) Database::value('SELECT COALESCE(SUM(value_change), 0) FROM stock_movements'));
        $shelfValue = Money::fromDecimal((string) Database::value('SELECT COALESCE(SUM(stock_value), 0) FROM products'));
        $ledgerPurchases = Money::fromDecimal((string) Database::value(
            "SELECT COALESCE(SUM(value_change), 0) FROM stock_movements WHERE type IN ('restock', 'restock_void')"
        ));
        $stockIns = Money::fromDecimal((string) Database::value("SELECT COALESCE(SUM(total_cost), 0) FROM restocks WHERE status = 'posted'"));
        $ledgerCogs = -Money::fromDecimal((string) Database::value(
            "SELECT COALESCE(SUM(value_change), 0) FROM stock_movements WHERE type IN ('sale', 'sale_void', 'sale_return')"
        ));
        $salesCogs = Money::fromDecimal((string) Database::value("SELECT COALESCE(SUM(total_cost), 0) FROM sales WHERE status = 'completed'"))
            - Money::fromDecimal((string) Database::value('SELECT COALESCE(SUM(total_cost), 0) FROM sale_returns'));
        $lineTotals = (int) Database::value(
            'SELECT COUNT(*) FROM sales s WHERE s.total_amount <> (SELECT SUM(line_total) FROM sale_items WHERE sale_id = s.id)
                OR s.total_cost <> (SELECT SUM(line_cost) FROM sale_items WHERE sale_id = s.id)'
        );
        $paymentParts = (int) Database::value(
            'SELECT COUNT(*) FROM customer_payments p
              WHERE p.amount <> (SELECT COALESCE(SUM(a.amount), 0) FROM payment_allocations a WHERE a.payment_id = p.id)'
        );
        $paidSql = "(SELECT COALESCE(SUM(a.amount), 0) FROM payment_allocations a
                       JOIN customer_payments p ON p.id = a.payment_id AND p.status = 'recorded' WHERE a.sale_id = s.id)";
        $creditedSql = '(SELECT COALESCE(SUM(r.credit_amount), 0) FROM sale_returns r WHERE r.sale_id = s.id)';
        $overpaid = (int) Database::value(
            "SELECT COUNT(*) FROM sales s
              WHERE s.type = 'credit' AND s.total_amount < {$paidSql} + {$creditedSql}"
        );
        // Settled by payments and returns: the cost recovered (portions − what returns took back)
        // must equal the cost of what the customer kept (utang cost − cost of returned items).
        $costRecovered = (int) Database::value(
            "SELECT COUNT(*) FROM sales s
              WHERE s.type = 'credit' AND s.status = 'completed'
                AND s.total_amount = {$paidSql} + {$creditedSql}
                AND s.total_cost - (SELECT COALESCE(SUM(r.total_cost), 0) FROM sale_returns r WHERE r.sale_id = s.id)
                    <> (SELECT COALESCE(SUM(a.cost_portion), 0) FROM payment_allocations a
                         JOIN customer_payments p ON p.id = a.payment_id AND p.status = 'recorded' WHERE a.sale_id = s.id)
                       - (SELECT COALESCE(SUM(r.cost_reversed), 0) FROM sale_returns r WHERE r.sale_id = s.id)"
        );
        $overReturned = (int) Database::value(
            'SELECT COUNT(*) FROM sale_items i
              WHERE i.quantity < (SELECT COALESCE(SUM(ri.quantity), 0) FROM sale_return_items ri WHERE ri.sale_item_id = i.id)
                 OR i.line_cost < (SELECT COALESCE(SUM(ri.line_cost), 0) FROM sale_return_items ri WHERE ri.sale_item_id = i.id)'
        );
        $returnTotals = (int) Database::value(
            'SELECT COUNT(*) FROM sale_returns r
              WHERE r.amount <> (SELECT SUM(line_total) FROM sale_return_items WHERE return_id = r.id)
                 OR r.total_cost <> (SELECT SUM(line_cost) FROM sale_return_items WHERE return_id = r.id)'
        );
        $cashReturnCost = (int) Database::value(
            "SELECT COUNT(*) FROM sale_returns r JOIN sales s ON s.id = r.sale_id
              WHERE s.type = 'cash' AND (r.cost_reversed <> r.total_cost OR r.refund_amount <> r.amount OR r.credit_amount <> 0)"
        );
        $returnedVoided = (int) Database::value("SELECT COUNT(*) FROM sale_returns r JOIN sales s ON s.id = r.sale_id WHERE s.status <> 'completed'");
        $repacksUneven = (int) Database::value(
            "SELECT COUNT(*) FROM conversions c
              WHERE (SELECT COALESCE(SUM(value_change), 0) FROM stock_movements m WHERE m.conversion_id = c.id) <> 0
                 OR (SELECT COUNT(*) FROM stock_movements m WHERE m.conversion_id = c.id) <> IF(c.status = 'voided', 4, 2)"
        );
        $paidVoided = (int) Database::value(
            "SELECT COUNT(*) FROM payment_allocations a
               JOIN customer_payments p ON p.id = a.payment_id AND p.status = 'recorded'
               JOIN sales s ON s.id = a.sale_id AND (s.status = 'voided' OR s.type <> 'credit' OR s.customer_id <> p.customer_id)"
        );
        return [
            'The inventory value equals the stock history' => $ledgerValue === $shelfValue,
            'Every payment equals the parts it was split into' => $paymentParts === 0,
            'No utang is paid more than its total' => $overpaid === 0,
            'Every fully paid utang has recovered exactly its cost' => $costRecovered === 0,
            'Payments are applied only to the same customer’s utang that are not voided' => $paidVoided === 0,
            'Purchases in the stock history equal the stock-in records' => $ledgerPurchases === $stockIns,
            'Cost of goods sold in the stock history equals the sales records' => $ledgerCogs === $salesCogs,
            'Every sale’s totals equal the sum of its lines' => $lineTotals === 0,
            'No item was returned more than it was sold' => $overReturned === 0,
            'Every return’s totals equal the sum of its lines' => $returnTotals === 0,
            'No voided sale has returns' => $returnedVoided === 0,
            'Every cash-sale return refunded its value and took back its cost' => $cashReturnCost === 0,
            'Every repack moved the same value out and in' => $repacksUneven === 0,
        ];
    }

    /**
     * Stock purchases per month, by purchase date (voided stock-ins left out).
     *
     * @return list<array{month: string, stock_ins: int, total: int}>
     */
    /**
     * The latest money transactions, newest first: cash sales, utang, utang payments and returns
     * (voided ones too, marked by status). kind: cash, credit, payment or return; amount in
     * centavos; for a return, refund and credit say where its value went.
     *
     * @return list<array{kind: string, id: int, at: string, amount: int, status: string, customer: ?string, refund: int, credit: int, sale_type: ?string}>
     */
    public static function recentTransactions(int $limit = 8): array
    {
        $rows = Database::rows(
            "SELECT * FROM (
                (SELECT s.type AS kind, s.id, s.created_at AS at, s.total_amount AS amount, s.status, c.name AS customer,
                        0 AS refund, 0 AS credit, NULL AS sale_type
                   FROM sales s LEFT JOIN customers c ON c.id = s.customer_id ORDER BY s.id DESC LIMIT :l1)
                UNION ALL
                (SELECT 'payment', p.id, p.created_at, p.amount, p.status, c.name, 0, 0, NULL
                   FROM customer_payments p JOIN customers c ON c.id = p.customer_id ORDER BY p.id DESC LIMIT :l2)
                UNION ALL
                (SELECT 'return', r.id, r.created_at, r.amount, 'recorded', c.name, r.refund_amount, r.credit_amount, s.type
                   FROM sale_returns r JOIN sales s ON s.id = r.sale_id LEFT JOIN customers c ON c.id = s.customer_id ORDER BY r.id DESC LIMIT :l3)
             ) t ORDER BY at DESC, kind, id DESC LIMIT :l4",
            ['l1' => $limit, 'l2' => $limit, 'l3' => $limit, 'l4' => $limit]
        );
        return array_map(static fn (array $r): array => [
            'kind' => (string) $r['kind'],
            'id' => (int) $r['id'],
            'at' => (string) $r['at'],
            'amount' => Money::fromDecimal((string) $r['amount']),
            'status' => (string) $r['status'],
            'customer' => $r['customer'],
            'refund' => Money::fromDecimal((string) $r['refund']),
            'credit' => Money::fromDecimal((string) $r['credit']),
            'sale_type' => $r['sale_type'],
        ], $rows);
    }

    public static function monthlyPurchases(int $months = 12): array
    {
        $since = (new \DateTimeImmutable('first day of this month'))->modify('-' . ($months - 1) . ' months')->format('Y-m-d');
        $rows = Database::rows(
            "SELECT DATE_FORMAT(purchased_on, '%Y-%m-01') AS month, COUNT(*) AS stock_ins, SUM(total_cost) AS total
               FROM restocks
              WHERE status = 'posted' AND purchased_on >= :since
              GROUP BY month
              ORDER BY month DESC",
            ['since' => $since]
        );
        return array_map(static fn (array $row): array => [
            'month' => (string) $row['month'],
            'stock_ins' => (int) $row['stock_ins'],
            'total' => Money::fromDecimal((string) $row['total']),
        ], $rows);
    }

    /**
     * Totals for every day from $from to $to, oldest first. Days without sales are zero.
     *
     * @return list<array{period_start: string, transactions: int, units: int, sales: int, cogs: int, profit: int}>
     */
    public static function dailySales(string $from, string $to): array
    {
        return self::fillPeriods(self::salesByPeriod($from, $to, 'day'), new DateTimeImmutable($from), new DateTimeImmutable($to), '+1 day');
    }

    /**
     * Totals for each of the $months months up to and including the month of $through, oldest first.
     * Months without sales are zero.
     *
     * @return list<array{period_start: string, transactions: int, units: int, sales: int, cogs: int, profit: int}>
     */
    public static function monthlySales(string $through, int $months = 12): array
    {
        $last = new DateTimeImmutable(substr($through, 0, 7) . '-01');
        $first = $last->modify('-' . ($months - 1) . ' months');
        $rows = self::salesByPeriod($first->format('Y-m-d'), $last->format('Y-m-t'), 'month');
        return self::fillPeriods($rows, $first, $last, '+1 month');
    }

    /**
     * Sales of each product in a period (completed sales), best first by $rankBy (a RANKINGS key):
     *   units: most units sold (best-selling); sales / profit: highest sales / gross profit;
     *   frequency: sold in the most sales, that is, bought most often (fast-moving).
     * Products not sold in the period are left out. See productRow() for per_day and lasts_days.
     *
     * @return list<array>
     */
    public static function productSales(string $from, string $to, string $rankBy = 'units', ?int $limit = null): array
    {
        $order = match ($rankBy) {
            'sales' => 'sales DESC, units DESC',
            'profit' => 'profit DESC, units DESC',
            'frequency' => 'transactions DESC, units DESC',
            default => 'units DESC, sales DESC',
        };
        return self::productsWithSales($from, $to, 'ps.product_id IS NOT NULL', $order, $limit);
    }

    /**
     * Slow-moving products: active products with stock on hand, fewest units sold in the period first.
     * Ties go to the one whose last sale is longest ago (never sold first), then to the one with more
     * puhunan tied up. Products added after the period are left out.
     *
     * @return list<array>
     */
    public static function slowMoving(string $from, string $to, ?int $limit = null): array
    {
        return self::productsWithSales(
            $from,
            $to,
            'p.is_active = 1 AND p.stock_qty > 0 AND p.created_at < :addedBefore + INTERVAL 1 DAY',
            'units ASC, last_sold IS NOT NULL, last_sold ASC, p.stock_value DESC',
            $limit,
            ['addedBefore' => $to . ' 00:00:00']
        );
    }

    /**
     * Active products at or below their low-stock level, with their sales over the last RECENT_DAYS
     * days: 'out' has none left (best sellers first), 'low' has some left but no more than the
     * low-stock level (the one expected to run out first comes first).
     *
     * @return array{out: list<array>, low: list<array>}
     */
    public static function stockAlerts(): array
    {
        $today = date('Y-m-d');
        $since = (new DateTimeImmutable($today))->modify('-' . (self::RECENT_DAYS - 1) . ' days')->format('Y-m-d');
        $rows = self::productsWithSales($since, $today, 'p.is_active = 1 AND p.stock_qty <= p.reorder_level', 'units DESC', null);

        $out = array_values(array_filter($rows, static fn (array $r): bool => $r['stock_qty'] === 0));
        $low = array_values(array_filter($rows, static fn (array $r): bool => $r['stock_qty'] > 0));
        usort($low, static fn (array $a, array $b): int => [$a['lasts_days'] === null, $a['lasts_days'], $a['stock_qty'], $a['name']]
            <=> [$b['lasts_days'] === null, $b['lasts_days'], $b['stock_qty'], $b['name']]);
        return ['out' => $out, 'low' => $low];
    }

    /**
     * Sales per category in a period (completed sales, less items returned in the period; each
     * product counts under its current category), highest first. Categories without sales are listed with zero.
     *
     * @return list<array{id: int, name: string, units: int, sales: int, cogs: int, profit: int}>
     */
    public static function salesByCategory(string $from, string $to): array
    {
        $rows = Database::rows(
            "SELECT c.id, c.name, COALESCE(SUM(x.quantity), 0) AS units,
                    COALESCE(SUM(x.line_total), 0) AS sales, COALESCE(SUM(x.line_cost), 0) AS cogs
               FROM categories c
               LEFT JOIN (SELECT p.category_id, i.quantity, i.line_total, i.line_cost
                            FROM sale_items i
                            JOIN sales s ON s.id = i.sale_id
                            JOIN products p ON p.id = i.product_id
                           WHERE s.status = 'completed' AND s.created_at >= :from AND s.created_at < :to + INTERVAL 1 DAY
                          UNION ALL
                          SELECT p.category_id, -ri.quantity, -ri.line_total, -ri.line_cost
                            FROM sale_return_items ri
                            JOIN sale_returns r ON r.id = ri.return_id
                            JOIN products p ON p.id = ri.product_id
                           WHERE r.created_at >= :rfrom AND r.created_at < :rto + INTERVAL 1 DAY) x
                      ON x.category_id = c.id
              GROUP BY c.id, c.name
              ORDER BY sales DESC, c.name",
            self::range($from, $to) + self::returnRange($from, $to)
        );
        return array_map(static function (array $row): array {
            $sales = Money::fromDecimal((string) $row['sales']);
            $cogs = Money::fromDecimal((string) $row['cogs']);
            return ['id' => (int) $row['id'], 'name' => $row['name'], 'units' => (int) $row['units'],
                'sales' => $sales, 'cogs' => $cogs, 'profit' => $sales - $cogs];
        }, $rows);
    }

    /**
     * The days a product could sell within a period: from the later of the period's start and the
     * day the product was added, to the earlier of the period's end and today. At least 1.
     */
    public static function daysOnSale(string $from, string $to, string $addedAt): int
    {
        $start = max($from, substr($addedAt, 0, 10));
        $end = min($to, date('Y-m-d'));
        return $end < $start ? 1 : (int) (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days + 1;
    }

    /**
     * Products with what they sold in a period (completed sales, less items returned in the period:
     * a return lowers units and value but not the number of sales), filtered by $where and sorted by
     * $orderBy, which can use the aliases units, transactions, sales, profit and last_sold
     * (the product's most recent sale ever, not only in the period).
     */
    private static function productsWithSales(string $from, string $to, string $where, string $orderBy, ?int $limit, array $params = []): array
    {
        $rows = Database::rows(
            "SELECT p.id, p.name, p.unit, p.stock_qty, p.stock_value, p.reorder_level, p.is_active, p.created_at,
                    c.name AS category_name,
                    COALESCE(ps.transactions, 0) AS transactions, COALESCE(ps.units, 0) AS units,
                    COALESCE(ps.sales, 0) AS sales, COALESCE(ps.cogs, 0) AS cogs,
                    COALESCE(ps.sales, 0) - COALESCE(ps.cogs, 0) AS profit,
                    (SELECT MAX(s2.created_at) FROM sale_items i2 JOIN sales s2 ON s2.id = i2.sale_id
                      WHERE i2.product_id = p.id AND s2.status = 'completed') AS last_sold
               FROM products p
               JOIN categories c ON c.id = p.category_id
               LEFT JOIN (SELECT x.product_id, SUM(x.sold) AS transactions, SUM(x.quantity) AS units,
                                 SUM(x.line_total) AS sales, SUM(x.line_cost) AS cogs
                            FROM (SELECT i.product_id, 1 AS sold, i.quantity, i.line_total, i.line_cost
                                    FROM sale_items i JOIN sales s ON s.id = i.sale_id
                                   WHERE s.status = 'completed' AND s.created_at >= :from AND s.created_at < :to + INTERVAL 1 DAY
                                  UNION ALL
                                  SELECT ri.product_id, 0, -ri.quantity, -ri.line_total, -ri.line_cost
                                    FROM sale_return_items ri JOIN sale_returns r ON r.id = ri.return_id
                                   WHERE r.created_at >= :rfrom AND r.created_at < :rto + INTERVAL 1 DAY) x
                           GROUP BY x.product_id) ps ON ps.product_id = p.id
              WHERE {$where}
              ORDER BY {$orderBy}, p.name"
            . ($limit !== null ? ' LIMIT :limit' : ''),
            self::range($from, $to) + self::returnRange($from, $to) + $params + ($limit !== null ? ['limit' => $limit] : [])
        );
        return array_map(static fn (array $row): array => self::productRow($row, $from, $to), $rows);
    }

    /**
     * One product's figures for a period. per_day = units sold ÷ daysOnSale(); lasts_days = stock on
     * hand ÷ per_day, how many days the stock would last at that pace (null when nothing sold).
     */
    private static function productRow(array $row, string $from, string $to): array
    {
        $units = (int) $row['units'];
        $stock = (int) $row['stock_qty'];
        $sales = Money::fromDecimal((string) $row['sales']);
        $cogs = Money::fromDecimal((string) $row['cogs']);
        $perDay = (float) ($units / self::daysOnSale($from, $to, (string) $row['created_at']));
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'unit' => (string) $row['unit'],
            'category_name' => (string) $row['category_name'],
            'stock_qty' => $stock,
            'stock_value' => Money::fromDecimal((string) $row['stock_value']),
            'reorder_level' => (int) $row['reorder_level'],
            'is_active' => (int) $row['is_active'],
            'created_at' => (string) $row['created_at'],
            'transactions' => (int) $row['transactions'],
            'units' => $units,
            'sales' => $sales,
            'cogs' => $cogs,
            'profit' => $sales - $cogs,
            'last_sold' => $row['last_sold'],
            'per_day' => $perDay,
            'lasts_days' => $perDay > 0 ? $stock / $perDay : null,
        ];
    }

    /** $rows (with period_start) plus a zero row for every missing period from $first to $last. */
    private static function fillPeriods(array $rows, DateTimeImmutable $first, DateTimeImmutable $last, string $step, ?array $zero = null): array
    {
        $zero ??= ['transactions' => 0, 'units' => 0, 'sales' => 0, 'cogs' => 0, 'profit' => 0];
        $found = array_column($rows, null, 'period_start');
        $filled = [];
        for ($date = $first; $date <= $last; $date = $date->modify($step)) {
            $key = $date->format('Y-m-d');
            $filled[] = $found[$key] ?? ['period_start' => $key] + $zero;
        }
        return $filled;
    }

    /** The same range under the names :rfrom and :rto, for a second part of the same query (returns). */
    private static function returnRange(string $from, string $to): array
    {
        return ['rfrom' => $from . ' 00:00:00', 'rto' => $to . ' 00:00:00'];
    }

    /** @return array{from: string, to: string} bound values for created_at >= :from AND < :to + 1 day */
    private static function range(string $from, string $to): array
    {
        return ['from' => $from . ' 00:00:00', 'to' => $to . ' 00:00:00'];
    }

    private static function salesRow(array $row): array
    {
        $sales = Money::fromDecimal((string) ($row['sales'] ?? '0'));
        $cogs = Money::fromDecimal((string) ($row['cogs'] ?? '0'));
        return [
            'transactions' => (int) $row['transactions'],
            'units' => (int) $row['units'],
            'sales' => $sales,
            'cogs' => $cogs,
            'profit' => $sales - $cogs,
        ];
    }
}
