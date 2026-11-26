<?php

declare(strict_types=1);

namespace App\Core;

use DateTimeImmutable;

/**
 * A date range for reports, chosen from presets (today, this week, this month...) or custom dates.
 * Weeks start on Monday. from/to are YYYY-MM-DD and inclusive; both are null for "all time".
 */
final class Period
{
    public const PRESETS = [
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        'this_week' => 'This week',
        'last_week' => 'Last week',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'this_year' => 'This year',
        'all' => 'All time',
        'custom' => 'Custom dates',
    ];

    private function __construct(
        public readonly string $preset,
        public readonly ?string $from,
        public readonly ?string $to,
    ) {
    }

    /**
     * The period in the address bar (?period=this_month, or ?period=custom&from=…&to=…), else $default.
     * $presets limits the choices (e.g. ['today', 'this_week', 'this_month', 'custom']); empty allows all.
     */
    public static function fromQuery(string $default, array $presets = []): self
    {
        $preset = query_string('period');
        if (!isset(self::PRESETS[$preset]) || ($presets !== [] && !in_array($preset, $presets, true))) {
            $preset = $default;
        }
        $today = new DateTimeImmutable('today');
        $monday = $today->modify('-' . ((int) $today->format('N') - 1) . ' days');

        if ($preset === 'custom') {
            $from = query_date('from') ?? $today->modify('first day of this month')->format('Y-m-d');
            $to = query_date('to') ?? $today->format('Y-m-d');
            return $from > $to ? new self($preset, $to, $from) : new self($preset, $from, $to);
        }
        [$from, $to] = match ($preset) {
            'today' => [$today, $today],
            'yesterday' => [$today->modify('-1 day'), $today->modify('-1 day')],
            'this_week' => [$monday, $today],
            'last_week' => [$monday->modify('-7 days'), $monday->modify('-1 day')],
            'this_month' => [$today->modify('first day of this month'), $today],
            'last_month' => [$today->modify('first day of last month'), $today->modify('last day of last month')],
            'this_year' => [$today->setDate((int) $today->format('Y'), 1, 1), $today],
            default => [null, null],
        };
        return new self($preset, $from?->format('Y-m-d'), $to?->format('Y-m-d'));
    }

    /** "Nov 25, 2026", "Nov 1 – 25, 2026", "Dec 29, 2025 – Jan 4, 2026" or "All time". */
    public function label(): string
    {
        if ($this->from === null || $this->to === null) {
            return 'All time';
        }
        $from = new DateTimeImmutable($this->from);
        $to = new DateTimeImmutable($this->to);
        if ($this->from === $this->to) {
            return $from->format('M j, Y');
        }
        if ($from->format('Y-m') === $to->format('Y-m')) {
            return $from->format('M j') . ' – ' . $to->format('j, Y');
        }
        if ($from->format('Y') === $to->format('Y')) {
            return $from->format('M j') . ' – ' . $to->format('M j, Y');
        }
        return $from->format('M j, Y') . ' – ' . $to->format('M j, Y');
    }

    /** Number of days in the period (null for all time). */
    public function days(): ?int
    {
        if ($this->from === null || $this->to === null) {
            return null;
        }
        return (int) (new DateTimeImmutable($this->from))->diff(new DateTimeImmutable($this->to))->days + 1;
    }

    /** The address-bar values that select this period again. */
    public function query(): array
    {
        return $this->preset === 'custom'
            ? ['period' => 'custom', 'from' => $this->from, 'to' => $this->to]
            : ['period' => $this->preset];
    }
}
