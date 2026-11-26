<?php

declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;

/**
 * Money without floating-point errors. Every amount is a whole number:
 * - peso amounts in centavos: ₱12.50 is 1250
 * - a cost per unit in ten-thousandths of a peso: ₱8.3333 is 83333, because a box price
 *   divided by its pieces often needs more than two decimals
 */
final class Money
{
    public const COST_DECIMALS = 4;

    /**
     * A typed number without its thousands commas: "1,234.50" gives "1234.50". Null when a comma is
     * out of place ("1,00" or "1,0.0"): that is a typing mistake, and guessing could turn ₱1.00 into ₱100.
     */
    public static function ungroup(string $text): ?string
    {
        if (!str_contains($text, ',')) {
            return $text;
        }
        return preg_match('/^-?\d{1,3}(?:,\d{3})+(?:\.\d*)?$/', $text) === 1 ? str_replace(',', '', $text) : null;
    }

    /** An amount typed by a person ("1,234.50", "₱25", "₱ 25", ".5") in 10^-$decimals units, or null if invalid. */
    public static function parse(string $input, int $decimals = 2): ?int
    {
        $clean = self::ungroup(trim((string) preg_replace('/^₱\s*/u', '', trim($input))));
        if ($clean === null) {
            return null;
        }
        $pattern = '/^(\d{0,9})(?:\.(\d{0,' . $decimals . '}))?$/';
        if (preg_match($pattern, $clean, $m) !== 1 || ($m[1] === '' && ($m[2] ?? '') === '')) {
            return null;
        }
        return (int) $m[1] * 10 ** $decimals + (int) str_pad($m[2] ?? '', $decimals, '0');
    }

    /** A DECIMAL value from the database ("26.50", "-3.00", "8.3333") in 10^-$decimals units, exactly. */
    public static function fromDecimal(string|int $value, int $decimals = 2): int
    {
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', (string) $value, $m) !== 1 || strlen($m[3] ?? '') > $decimals) {
            throw new InvalidArgumentException("Not a decimal number with up to {$decimals} decimals: {$value}");
        }
        $units = (int) $m[2] * 10 ** $decimals + (int) str_pad($m[3] ?? '', $decimals, '0');
        return $m[1] === '-' ? -$units : $units;
    }

    /** Whole units back to DECIMAL text for the database: 1250 gives "12.50". */
    public static function toDecimal(int $units, int $decimals = 2): string
    {
        $base = 10 ** $decimals;
        $abs = abs($units);
        return ($units < 0 ? '-' : '') . intdiv($abs, $base) . '.' . str_pad((string) ($abs % $base), $decimals, '0', STR_PAD_LEFT);
    }

    /** Centavos for display: ₱1,234.50 (or -₱5.00). */
    public static function format(int $cents): string
    {
        $abs = abs($cents);
        return ($cents < 0 ? '-' : '') . '₱' . number_format(intdiv($abs, 100)) . '.'
            . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /** A cost per unit for display, with extra decimals only when needed: ₱20.00, ₱21.50, ₱8.3333. */
    public static function formatCost(int $costUnits): string
    {
        $abs = abs($costUnits);
        $fraction = rtrim(str_pad((string) ($abs % 10000), 4, '0', STR_PAD_LEFT), '0');
        return ($costUnits < 0 ? '-' : '') . '₱' . number_format(intdiv($abs, 10000)) . '.' . str_pad($fraction, 2, '0');
    }

    /** A cost per unit as plain text for a form field, with extra decimals only when needed: "20.00", "8.3333". */
    public static function costInput(int $costUnits): string
    {
        // "20.0000" → "20.00", "21.5000" → "21.50", "8.3330" → "8.333"
        return (string) preg_replace('/(\.\d{2}\d*?)0+$/', '$1', self::toDecimal($costUnits, self::COST_DECIMALS));
    }

    /** round(a × b ÷ c) with halves rounded up, for a, b ≥ 0 and c > 0. Exact at any size. */
    public static function mulDiv(int $a, int $b, int $c): int
    {
        if ($a < 0 || $b < 0 || $c <= 0) {
            throw new InvalidArgumentException('mulDiv needs a and b of 0 or more and c above 0.');
        }
        $doubled = bcmul(bcmul((string) $a, (string) $b, 0), '2', 0);
        return (int) bcdiv(bcadd($doubled, (string) $c, 0), bcmul((string) $c, '2', 0), 0);
    }

    /** The value in centavos of $qty units at a cost per unit (rounded to the centavo). */
    public static function costTimesQty(int $costUnits, int $qty): int
    {
        return self::mulDiv($costUnits, $qty, 100);
    }
}
