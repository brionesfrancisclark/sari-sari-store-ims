<?php

declare(strict_types=1);

namespace App\Core;

use DateTimeImmutable;

/**
 * Checks submitted form values and keeps the first error message for each field.
 *
 *     $v = new Validator($_POST);
 *     $name = $v->string('name', 'Name', max: 120);
 *     if ($v->fails()) { ... show $v->errors() ... }
 */
final class Validator
{
    public const PASSWORD_MIN_LENGTH = 8;
    public const PASSWORD_MAX_BYTES = 72; // bcrypt ignores anything longer

    /** @var array<string, string> */
    private array $errors = [];

    public function __construct(private readonly array $input)
    {
    }

    /** A text value, trimmed. Returns the cleaned text ('' when empty). */
    public function string(
        string $field,
        string $label,
        bool $required = true,
        int $min = 0,
        int $max = 255,
        ?string $pattern = null,
        ?string $patternMessage = null,
    ): string {
        $raw = $this->input[$field] ?? '';
        $value = is_string($raw) ? trim($raw) : '';

        if ($value === '') {
            if ($required) {
                $this->addError($field, "{$label} is required.");
            }
            return '';
        }
        $length = mb_strlen($value);
        if ($length < $min) {
            $this->addError($field, "{$label} must be at least {$min} characters.");
        } elseif ($length > $max) {
            $this->addError($field, "{$label} must be at most {$max} characters.");
        } elseif ($pattern !== null && preg_match($pattern, $value) !== 1) {
            $this->addError($field, $patternMessage ?? "{$label} contains characters that are not allowed.");
        }
        return $value;
    }

    /** A new password and its confirmation field. Not trimmed: spaces count. */
    public function newPassword(string $field = 'password', string $confirmField = 'password_confirm'): string
    {
        $raw = $this->input[$field] ?? '';
        $value = is_string($raw) ? $raw : '';

        if ($value === '') {
            $this->addError($field, 'Password is required.');
        } elseif (mb_strlen($value) < self::PASSWORD_MIN_LENGTH) {
            $this->addError($field, 'Password must be at least ' . self::PASSWORD_MIN_LENGTH . ' characters.');
        } elseif (strlen($value) > self::PASSWORD_MAX_BYTES) {
            $this->addError($field, 'Password must be at most ' . self::PASSWORD_MAX_BYTES . ' characters.');
        } elseif (($this->input[$confirmField] ?? null) !== $value) {
            $this->addError($confirmField, 'The two passwords do not match.');
        }
        return $value;
    }

    /** A whole number such as a stock count. Thousands commas are allowed ("1,000", not "1,00"). Blank gives $default if set. */
    public function int(string $field, string $label, int $min = 0, int $max = 1_000_000, ?int $default = null): ?int
    {
        $raw = $this->input[$field] ?? '';
        $typed = is_string($raw) ? trim($raw) : '';

        if ($typed === '') {
            if ($default === null) {
                $this->addError($field, "{$label} is required.");
            }
            return $default;
        }
        $value = Money::ungroup($typed);
        if ($value === null || preg_match('/^-?\d{1,9}$/', $value) !== 1) {
            $this->addError($field, "{$label} must be a whole number.");
            return null;
        }
        $number = (int) $value;
        if ($number < $min || $number > $max) {
            $this->addError($field, "{$label} must be from " . number_format($min) . ' to ' . number_format($max) . '.');
            return null;
        }
        return $number;
    }

    /**
     * A quantity of at least $min. Besides "48" and "1,000" it accepts boxes times pieces,
     * like "2x24", "2 x 24" or "2*24" (= 48), for stock bought by the box. A misplaced comma ("1,00") is refused.
     */
    public function quantity(string $field, string $label, int $min = 1, int $max = 1_000_000): ?int
    {
        $raw = $this->input[$field] ?? '';
        $value = is_string($raw) ? strtolower((string) preg_replace('/\s*([x*×])\s*/u', '$1', trim($raw))) : '';

        if ($value === '') {
            $this->addError($field, "{$label} is required.");
            return null;
        }
        $factors = preg_split('/[x*×]/u', $value);
        $factors = count($factors) <= 2 ? array_map(static fn (string $f): ?string => Money::ungroup($f), $factors) : [null];
        if (in_array(null, $factors, true) || preg_match('/^(\d{1,7})(?:[x*×](\d{1,7}))?$/u', implode('x', $factors), $m) !== 1) {
            $this->addError($field, "{$label} must be a whole number, or boxes × pieces like 2x24.");
            return null;
        }
        $number = (int) $m[1] * (int) ($m[2] ?? 1);
        if ($number < $min || $number > $max) {
            $this->addError($field, "{$label} must be from " . number_format($min) . ' to ' . number_format($max) . '.');
            return null;
        }
        return $number;
    }

    /** A date from a date field (YYYY-MM-DD), between $min and $max when given. */
    public function date(string $field, string $label, ?string $min = null, ?string $max = null): ?string
    {
        $raw = $this->input[$field] ?? '';
        $value = is_string($raw) ? trim($raw) : '';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if ($value === '') {
            $this->addError($field, "{$label} is required.");
            return null;
        }
        if ($date === false || $date->format('Y-m-d') !== $value) {
            $this->addError($field, "{$label} is not a valid date.");
            return null;
        }
        if ($max !== null && $value > $max) {
            $this->addError($field, "{$label} cannot be later than " . format_datetime($max, 'M j, Y') . '.');
            return null;
        }
        if ($min !== null && $value < $min) {
            $this->addError($field, "{$label} cannot be earlier than " . format_datetime($min, 'M j, Y') . '.');
            return null;
        }
        return $value;
    }

    /**
     * A peso amount with up to $decimals decimals, in whole 10^-$decimals units: ₱12.50 gives 1250.
     * Use Money::COST_DECIMALS for a cost per unit.
     */
    public function money(string $field, string $label, int $decimals = 2, int $maxPesos = 1_000_000): ?int
    {
        $raw = $this->input[$field] ?? '';
        $value = is_string($raw) ? trim($raw) : '';

        if ($value === '') {
            $this->addError($field, "{$label} is required.");
            return null;
        }
        $units = Money::parse($value, $decimals);
        if ($units === null) {
            $this->addError($field, "{$label} must be an amount like 25 or 25.50"
                . ($decimals > 2 ? " (up to {$decimals} decimals)" : '') . '.');
            return null;
        }
        if ($units > $maxPesos * 10 ** $decimals) {
            $this->addError($field, "{$label} must be at most ₱" . number_format($maxPesos) . '.');
            return null;
        }
        return $units;
    }

    /** One of the allowed values, e.g. a choice of options. */
    public function choice(string $field, string $label, array $allowed): ?string
    {
        $raw = $this->input[$field] ?? '';
        $value = is_string($raw) ? $raw : '';
        if (!in_array($value, $allowed, true)) {
            $this->addError($field, "Choose a valid {$label}.");
            return null;
        }
        return $value;
    }

    /** An optional web address (http or https only). Returns '' when left blank. */
    public function url(string $field, string $label, int $max = 500, bool $required = false): string
    {
        $raw = $this->input[$field] ?? '';
        $value = is_string($raw) ? trim($raw) : '';

        if ($value === '') {
            if ($required) {
                $this->addError($field, "{$label} is required.");
            }
            return '';
        }
        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
        if (strlen($value) > $max) {
            $this->addError($field, "{$label} must be at most {$max} characters.");
        } elseif (filter_var($value, FILTER_VALIDATE_URL) === false || !in_array($scheme, ['http', 'https'], true)) {
            $this->addError($field, "{$label} must be a web address starting with https:// or http://.");
        }
        return $value;
    }

    public function addError(string $field, string $message): void
    {
        $this->errors[$field] ??= $message;
    }

    public function has(string $field): bool
    {
        return isset($this->errors[$field]);
    }

    public function fails(): bool
    {
        return $this->errors !== [];
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
