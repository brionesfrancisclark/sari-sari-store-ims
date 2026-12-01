<?php

declare(strict_types=1);

/*
 * Small pieces of HTML shared by several pages.
 */

use App\Core\Money;
use App\Services\InventoryService;
use App\Services\ProductImages;

/** A customer's balance: the amount owed in bold, "Paid up" when all of it was paid, or "—" with no utang yet. */
function balance_badge(int $balance, int $borrowed): string
{
    if ($balance > 0) {
        return '<strong>' . e(Money::format($balance)) . '</strong>';
    }
    return $borrowed > 0 ? '<span class="badge badge-success">Paid up</span>' : '<span class="muted">—</span>';
}

/** An utang's payment status (from CustomerService::withUtangStatus()) as a badge. */
function utang_status_badge(string $status): string
{
    return match ($status) {
        'paid' => '<span class="badge badge-success">Paid</span>',
        'partial' => '<span class="badge badge-warning">Partly paid</span>',
        'voided' => '<span class="badge badge-muted">Voided</span>',
        default => '<span class="badge badge-danger">Unpaid</span>',
    };
}

/**
 * Stock movements as a table (rows from InventoryService::history()): the quantity before,
 * the change and the quantity after each one, with what it came from.
 */
function movement_table(array $rows, bool $withProduct = true): string
{
    ob_start(); ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Date and time</th>
                    <?php if ($withProduct): ?><th scope="col">Product</th><?php endif; ?>
                    <th scope="col">Movement</th>
                    <th scope="col" class="num">Before</th>
                    <th scope="col" class="num">Change</th>
                    <th scope="col" class="num">After</th>
                    <th scope="col" class="num hide-sm">Value change</th>
                    <th scope="col" class="hide-sm">Notes</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $m): ?>
                    <?php
                    $change = (int) $m['qty_change'];
                    $value = Money::fromDecimal($m['value_change']);
                    $note = movement_note($m);
                    ?>
                    <tr>
                        <td class="nowrap">
                            <?= e(format_datetime($m['created_at'], 'M j, Y')) ?>
                            <span class="product-meta"><?= e(format_datetime($m['created_at'], 'g:i A')) ?></span>
                        </td>
                        <?php if ($withProduct): ?>
                            <td><a href="<?= e(url('products/view.php?id=' . (int) $m['product_id'])) ?>"><?= e($m['product_name']) ?></a></td>
                        <?php endif; ?>
                        <td>
                            <?= e(((($m['sale_type'] ?? null) === 'credit' ? ['sale' => 'Utang', 'sale_void' => 'Utang void'] : [])
                                + (($m['return_sale_type'] ?? null) === 'credit' ? ['sale_return' => 'Utang return'] : [])
                                + (!empty($m['return_id']) && $m['type'] === 'stock_out' ? ['stock_out' => 'Stock out (damaged return)'] : []))[$m['type']]
                                ?? InventoryService::TYPES[$m['type']] ?? $m['type']) ?>
                            <?php if ($note !== ''): ?><span class="product-meta show-sm"><?= $note ?></span><?php endif; ?>
                        </td>
                        <td class="num"><?= number_format((int) $m['qty_after'] - $change) ?></td>
                        <td class="num<?= $change > 0 ? ' text-success' : ($change < 0 ? ' text-danger' : '') ?>"><?= e(qty_change($change)) ?></td>
                        <td class="num"><strong><?= number_format((int) $m['qty_after']) ?></strong></td>
                        <td class="num hide-sm"><?= e(($value > 0 ? '+' : '') . Money::format($value)) ?></td>
                        <td class="hide-sm"><?= $note ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php return (string) ob_get_clean();
}

/**
 * What a stock movement came from, as HTML: a link to its stock-in, the supplier, the reason,
 * and the admin's notes. $m is a row from InventoryService::history().
 */
function movement_note(array $m): string
{
    $parts = [];
    if (!empty($m['sale_id'])) {
        $isUtang = ($m['sale_type'] ?? 'cash') === 'credit';
        $parts[] = '<a href="' . e(url('sales/view.php?id=' . (int) $m['sale_id'])) . '">' . ($isUtang ? 'Utang ' : 'Sale ')
            . e(sale_number((int) $m['sale_id'], (string) ($m['sale_type'] ?? 'cash'))) . '</a>';
        if ($isUtang && !empty($m['customer_name'])) {
            $parts[] = e($m['customer_name']);
        }
    }
    if (!empty($m['restock_id'])) {
        $parts[] = '<a href="' . e(url('restocks/view.php?id=' . (int) $m['restock_id'])) . '">Stock in #'
            . (int) $m['restock_id'] . '</a>';
        if ($m['type'] === 'restock') {
            if (!empty($m['supplier'])) {
                $parts[] = e($m['supplier']);
            }
            if (!empty($m['reference_no'])) {
                $parts[] = 'receipt ' . e($m['reference_no']);
            }
            if (!empty($m['purchased_on']) && $m['purchased_on'] !== substr((string) $m['created_at'], 0, 10)) {
                $parts[] = 'bought ' . e(format_datetime($m['purchased_on'], 'M j, Y'));
            }
        }
    }
    if (!empty($m['return_id'])) {
        // The remarks already name the return and its sale; link both.
        $saleType = (string) ($m['return_sale_type'] ?? 'cash');
        $parts[] = '<a href="' . e(url('receipts/return.php?id=' . (int) $m['return_id'])) . '">Return ' . e(return_number((int) $m['return_id'])) . '</a>';
        $parts[] = ($saleType === 'credit' ? 'of utang ' : 'of sale ') . '<a href="' . e(url('sales/view.php?id=' . (int) $m['return_sale_id'])) . '">'
            . e(sale_number((int) $m['return_sale_id'], $saleType)) . '</a>';
        if ($m['type'] === 'stock_out') {
            $parts[] = 'Damaged, not resalable';
        }
        return implode(' · ', $parts);
    }
    if (!empty($m['conversion_id'])) {
        $parts[] = '<a href="' . e(url('inventory/repack-view.php?id=' . (int) $m['conversion_id'])) . '">Repack '
            . e(conversion_number((int) $m['conversion_id'])) . '</a>';
        if (!empty($m['conversion_other'])) {
            $parts[] = ($m['type'] === 'repack_out' ? 'into ' : 'from ') . number_format((int) $m['conversion_other_qty']) . ' × ' . e($m['conversion_other']);
        }
        if (str_starts_with((string) $m['remarks'], 'Void of ')) {
            $parts[] = e($m['remarks']);
        }
        return implode(' · ', $parts);
    }
    if ($m['reason'] !== null) {
        $parts[] = e(InventoryService::REASONS[$m['reason']] ?? $m['reason']);
    }
    if ($m['remarks'] !== null && $m['remarks'] !== '') {
        $parts[] = e($m['remarks']);
    }
    return implode(' · ', $parts);
}

/** A list of repacks (rows from ConversionService::list()). */
function repack_table(array $rows): string
{
    ob_start(); ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Repack</th>
                    <th scope="col">Date and time</th>
                    <th scope="col">Opened</th>
                    <th scope="col">Made</th>
                    <th scope="col" class="num hide-sm">Cost moved</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $r): ?>
                    <?php $voided = $r['status'] === 'voided'; ?>
                    <tr<?= $voided ? ' class="is-voided"' : '' ?>>
                        <td class="nowrap"><a href="<?= e(url('inventory/repack-view.php?id=' . (int) $r['id'])) ?>"><?= e(conversion_number((int) $r['id'])) ?></a>
                            <?php if ($voided): ?> <span class="badge badge-muted">Voided</span><?php endif; ?></td>
                        <td class="nowrap"><?= e(format_datetime($r['created_at'])) ?></td>
                        <td><?= number_format((int) $r['source_qty']) ?> <span class="muted"><?= e($r['source_unit']) ?></span> · <?= e($r['source_name']) ?></td>
                        <td><?= number_format((int) $r['target_qty']) ?> <span class="muted"><?= e($r['target_unit']) ?></span> · <?= e($r['target_name']) ?></td>
                        <td class="num hide-sm<?= $voided ? ' strike muted' : '' ?>"><?= e(Money::format(Money::fromDecimal($r['value']))) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php return (string) ob_get_clean();
}

/**
 * The period chooser for reports: a preset or custom dates, extra choices such as how to group,
 * and a print button. $choices: name => [label, options (value => label), selected value].
 * $hidden: other values the page needs in the address (e.g. ['id' => 5]).
 */
function period_picker(App\Core\Period $period, array $choices = [], array $hidden = []): string
{
    ob_start(); ?>
    <form class="filters filters-period no-print" method="get" data-period-form>
        <?php foreach ($hidden as $name => $value): ?>
            <input type="hidden" name="<?= e((string) $name) ?>" value="<?= e((string) $value) ?>">
        <?php endforeach; ?>
        <div class="field">
            <label for="period">Period</label>
            <select class="input" id="period" name="period" data-period-select>
                <?php foreach (App\Core\Period::PRESETS as $value => $label): ?>
                    <option value="<?= e($value) ?>"<?= $period->preset === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="from">From</label>
            <input class="input" type="date" id="from" name="from" value="<?= e($period->preset === 'custom' ? $period->from : '') ?>" data-period-date>
        </div>
        <div class="field">
            <label for="to">To</label>
            <input class="input" type="date" id="to" name="to" value="<?= e($period->preset === 'custom' ? $period->to : '') ?>" data-period-date>
        </div>
        <?php foreach ($choices as $name => [$label, $options, $selected]): ?>
            <div class="field">
                <label for="<?= e($name) ?>"><?= e($label) ?></label>
                <select class="input" id="<?= e($name) ?>" name="<?= e($name) ?>">
                    <?php foreach ($options as $value => $text): ?>
                        <option value="<?= e($value) ?>"<?= $selected === $value ? ' selected' : '' ?>><?= e($text) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endforeach; ?>
        <div class="filters-actions">
            <button class="btn btn-secondary" type="submit">Show</button>
            <button class="btn btn-link" type="button" data-print><?= icon('print') ?>Print</button>
        </div>
    </form>
    <?php return (string) ob_get_clean();
}

/**
 * The dashboard's period chooser: one-click presets, and a custom date range when $presets
 * includes 'custom'. Links and the form keep only the period in the address bar.
 *
 * @param list<string> $presets Period::PRESETS keys
 */
function period_chips(App\Core\Period $period, array $presets): string
{
    ob_start(); ?>
    <form class="period-chips no-print" method="get">
        <div class="chips" role="group" aria-label="Period">
            <?php foreach ($presets as $preset): ?>
                <?php if ($preset === 'custom') {
                    continue;
                } ?>
                <?php $current = $period->preset === $preset; ?>
                <a class="chip<?= $current ? ' is-active' : '' ?>" href="?period=<?= e($preset) ?>"<?= $current ? ' aria-current="true"' : '' ?>><?= e(App\Core\Period::PRESETS[$preset]) ?></a>
            <?php endforeach; ?>
        </div>
        <?php if (in_array('custom', $presets, true)): ?>
            <fieldset class="period-custom<?= $period->preset === 'custom' ? ' is-active' : '' ?>">
                <legend>Custom dates</legend>
                <input type="hidden" name="period" value="custom">
                <label class="sr-only" for="period-from">From</label>
                <input class="input" type="date" id="period-from" name="from" value="<?= e($period->from) ?>" required>
                <span aria-hidden="true">to</span>
                <label class="sr-only" for="period-to">To</label>
                <input class="input" type="date" id="period-to" name="to" value="<?= e($period->to) ?>" required>
                <button class="btn btn-secondary" type="submit">Show</button>
            </fieldset>
        <?php endif; ?>
    </form>
    <?php return (string) ob_get_clean();
}

/** A short money figure for chart axes: "₱0", "₱250", "₱2.5k", "₱1.2M". */
function money_short(int $centavos): string
{
    $pesos = $centavos / 100;
    [$divisor, $suffix] = abs($pesos) >= 1_000_000 ? [1_000_000, 'M'] : (abs($pesos) >= 1000 ? [1000, 'k'] : [1, '']);
    $number = rtrim(rtrim(number_format($pesos / $divisor, 2, '.', ''), '0'), '.');
    return '₱' . $number . $suffix;
}

/** A round step (in centavos) that splits 0..$max into at most 4 parts, for a chart's y axis. */
function chart_step(int $max): int
{
    if ($max <= 0) {
        return 10000;
    }
    $rough = $max / 4;
    $magnitude = 10 ** floor(log10($rough));
    foreach ([1, 2, 2.5, 5, 10] as $multiple) {
        if ($multiple * $magnitude >= $rough) {
            return max(100, (int) round($multiple * $magnitude));
        }
    }
    return max(100, (int) round(10 * $magnitude));
}

/** $value as a percent of $top, for a bar's height or width: "42.86". */
function chart_percent(int $value, int $top): string
{
    return $top <= 0 ? '0' : rtrim(rtrim(number_format($value / $top * 100, 2, '.', ''), '0'), '.');
}

/** CSS length for a bar: a percent of the largest value, at least 2px when the value is above 0. */
function chart_length(int $value, int $top): string
{
    $percent = chart_percent($value, $top);
    return $value > 0 && (float) $percent < 2 ? 'max(2px, ' . $percent . '%)' : $percent . '%';
}

/**
 * A column chart of money per day or per month, drawn with plain HTML (no chart library or internet
 * needed). Hovering, tapping or focusing a column shows its figures (assets/js/charts.js); the
 * arrow keys move between columns. The same figures are in the table that goes with each chart.
 *
 * @param list<array{date: string, value: int, tip: list<string>, muted?: bool}> $points oldest first; value in centavos
 * @param 'day'|'month' $unit
 */
function column_chart(array $points, string $unit, string $label): string
{
    $count = count($points);
    $max = $points === [] ? 0 : max(array_column($points, 'value'));
    $step = chart_step($max);
    $top = max($step, (int) ceil($max / $step) * $step);

    // Axis labels: at most 12 (6 on phones, where every other one is hidden), always one under the
    // last column. Days show the month when it changes: "Nov 30", "Dec 1", "4", "7"...
    $every = max(1, (int) ceil($count / 12));
    $labels = [];
    $lastMonth = $lastMajorMonth = null;
    foreach ($points as $i => $point) {
        $fromEnd = $count - 1 - $i;
        if ($fromEnd % $every !== 0) {
            $labels[$i] = null;
            continue;
        }
        $minor = intdiv($fromEnd, $every) % 2 === 1;
        $date = new DateTimeImmutable($point['date']);
        if ($unit === 'month') {
            $text = $date->format('M');
        } else {
            $month = $date->format('Y-m');
            $text = $month !== ($minor ? $lastMonth : $lastMajorMonth) ? $date->format('M j') : $date->format('j');
            $lastMonth = $month;
            if (!$minor) {
                $lastMajorMonth = $month;
            }
        }
        $labels[$i] = [$text, $minor];
    }

    ob_start(); ?>
    <div class="vchart">
        <div class="vchart-y" aria-hidden="true">
            <?php for ($tick = 0; $tick <= $top; $tick += $step): ?>
                <span style="bottom: <?= chart_percent($tick, $top) ?>%"><?= e(money_short($tick)) ?></span>
            <?php endfor; ?>
        </div>
        <div class="vchart-plot">
            <?php for ($tick = $step; $tick <= $top; $tick += $step): ?>
                <span class="vchart-grid" style="bottom: <?= chart_percent($tick, $top) ?>%"></span>
            <?php endfor; ?>
            <ol class="vchart-cols" aria-label="<?= e($label) ?>" data-chart-keys>
                <?php foreach ($points as $i => $point): ?>
                    <li class="vchart-col<?= !empty($point['muted']) ? ' is-muted' : '' ?>" tabindex="<?= $i === $count - 1 ? '0' : '-1' ?>"
                        data-tip="<?= e(implode("\n", $point['tip'])) ?>" aria-label="<?= e(implode(', ', $point['tip'])) ?>">
                        <span class="vchart-bar" style="height: <?= chart_length($point['value'], $top) ?>"></span>
                    </li>
                <?php endforeach; ?>
            </ol>
        </div>
        <ol class="vchart-x" aria-hidden="true">
            <?php foreach ($labels as $labelText): ?>
                <li<?= $labelText !== null && $labelText[1] ? ' class="is-minor"' : '' ?>><?php if ($labelText !== null): ?><span><?= e($labelText[0]) ?></span><?php endif; ?></li>
            <?php endforeach; ?>
        </ol>
    </div>
    <?php return (string) ob_get_clean();
}

/**
 * A ranked list drawn as horizontal bars: each row has a name, its figure printed beside it, and
 * a bar showing the value against the largest one. Hovering a row or focusing its link shows more
 * figures (assets/js/charts.js).
 *
 * @param list<array{name: string, href: ?string, value: int, figure: string, tip: list<string>}> $rows largest first
 * @param bool $ranked number the rows 1, 2, 3...
 */
function bar_list(array $rows, string $label, bool $ranked = false): string
{
    $max = $rows === [] ? 0 : max(array_column($rows, 'value'));
    ob_start(); ?>
    <ol class="hbars<?= $ranked ? ' is-ranked' : '' ?>" aria-label="<?= e($label) ?>">
        <?php foreach ($rows as $row): ?>
            <li class="hbar" data-tip="<?= e(implode("\n", $row['tip'])) ?>">
                <span class="hbar-name"><?php if ($row['href'] !== null): ?><a href="<?= e($row['href']) ?>"><?= e($row['name']) ?></a><?php else: ?><?= e($row['name']) ?><?php endif; ?></span>
                <span class="hbar-figure"><?= e($row['figure']) ?></span>
                <span class="hbar-track" aria-hidden="true"><?php if ($row['value'] > 0): ?><span class="hbar-fill" style="width: <?= chart_length($row['value'], $max) ?>"></span><?php endif; ?></span>
            </li>
        <?php endforeach; ?>
    </ol>
    <?php return (string) ob_get_clean();
}

/** Units sold per day as text: "12 a day", "1.5 a day", "under 0.1 a day". */
function per_day_text(float $perDay): string
{
    if ($perDay > 0 && $perDay < 0.1) {
        return 'under 0.1 a day';
    }
    return ($perDay >= 10 ? number_format($perDay) : rtrim(rtrim(number_format($perDay, 1), '0'), '.')) . ' a day';
}

/** How long a product's stock will last at its selling pace: "About 12 days", "Less than a day"... */
function lasts_text(?float $days, int $stock): string
{
    if ($stock === 0) {
        return 'None left';
    }
    if ($days === null) {
        return 'No sales to go by';
    }
    if ($days < 1) {
        return 'Less than a day';
    }
    return $days > 365 ? 'Over a year' : 'About ' . plural((int) round($days), 'day');
}

/**
 * The light/dark switch. app.js switches the page at once and saves the choice in the background;
 * without JavaScript the form posts to theme.php and comes back. $theme: the theme the page was
 * rendered with (null = following the device, which app.js reads).
 */
function theme_toggle(?string $theme): string
{
    $dark = $theme === 'dark';
    return '<form class="theme-form" method="post" action="' . e(url('theme.php')) . '" data-theme-toggle>'
        . App\Core\Csrf::field()
        . '<input type="hidden" name="return" value="' . e(current_path()) . '">'
        . '<button class="icon-btn theme-toggle" type="submit" name="theme" value="' . ($dark ? 'light' : 'dark') . '"'
        . ' aria-pressed="' . ($dark ? 'true' : 'false') . '" title="Switch between light and dark">'
        . icon('moon', 'icon theme-icon-moon') . icon('sun', 'icon theme-icon-sun')
        . '<span class="sr-only">Dark mode</span></button></form>';
}

/**
 * A recovery code shown once, with what to do with it. Used after setup, after a password reset
 * and on the Account page.
 */
function recovery_code_box(string $code): string
{
    ob_start(); ?>
    <div class="recovery-box">
        <p class="recovery-label"><?= icon('key') ?>Your recovery code</p>
        <p class="recovery-code" translate="no"><?= e($code) ?></p>
        <ul class="recovery-steps">
            <li>Write it down or print it, and keep it somewhere safe, away from the computer.</li>
            <li>If you forget your password, click <strong>Forgot password?</strong> on the login page and type this code.</li>
            <li>It is shown only now. It works once: after a reset you get a new one.</li>
        </ul>
        <button class="btn btn-secondary no-print" type="button" data-print><?= icon('print') ?>Print</button>
    </div>
    <?php return (string) ob_get_clean();
}

/**
 * The message shown when a list or report has nothing to show: what is missing and, when given,
 * a button for the next step. $action: [label, href] or null.
 */
function empty_state(string $title, string $text = '', ?array $action = null, string $iconName = 'box'): string
{
    $html = '<div class="card empty-state">' . icon($iconName, 'icon empty-icon')
        . '<p class="empty-title">' . e($title) . '</p>';
    if ($text !== '') {
        $html .= '<p>' . e($text) . '</p>';
    }
    if ($action !== null) {
        $html .= '<a class="btn btn-primary" href="' . e($action[1]) . '">' . e($action[0]) . '</a>';
    }
    return $html . '</div>';
}

/** "+24", "-4" or "—" for a quantity change. */
function qty_change(int $change): string
{
    return $change === 0 ? '—' : ($change > 0 ? '+' : '-') . number_format(abs($change));
}

/**
 * The data behind product fields on the stock forms: name suggestions while typing (a datalist)
 * and each product's stock, unit and purchase price for assets/js/products.js.
 *
 * @param list<array> $products from ProductService::pickerData()
 */
function product_picker_data(array $products): string
{
    $html = '<datalist id="product-options">';
    foreach ($products as $product) {
        $html .= '<option value="' . e($product['name']) . '"></option>';
    }
    $json = json_encode(
        $products,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
    return $html . '</datalist><script type="application/json" id="product-data">' . $json . '</script>';
}

/** A product's image, or the placeholder. A broken link also falls back to the placeholder (app.js). */
function product_image(array $product, string $class = 'thumb', string $alt = ''): string
{
    return '<img class="' . e($class) . '" src="' . e(ProductImages::src($product)) . '" alt="' . e($alt) . '"'
        . ' loading="lazy" referrerpolicy="no-referrer" data-fallback="' . e(ProductImages::placeholder()) . '">';
}

/** "Archived", "Out of stock" or "Low stock" label for a product, or '' when its stock is fine. */
function stock_badge(array $product): string
{
    if ((int) $product['is_active'] === 0) {
        return '<span class="badge badge-muted">Archived</span>';
    }
    $qty = (int) $product['stock_qty'];
    if ($qty === 0) {
        return '<span class="badge badge-danger">Out of stock</span>';
    }
    if ($qty <= (int) $product['reorder_level']) {
        return '<span class="badge badge-warning">Low stock</span>';
    }
    return '';
}

/**
 * The pager under a list: "Showing 26–50 of 132", Previous, numbered pages (1 … 4 5 6 … 20) and Next,
 * all keeping the current filters ($query). Shown whenever the list has rows, even on one page.
 * With $sizes (e.g. [10, 25, 50, 100]) it also offers "Rows per page"; the choice travels as per_page,
 * which $query must then carry (null when it is the default, so links stay short).
 */
function pagination(int $page, int $perPage, int $total, array $query, array $sizes = []): string
{
    if ($total === 0) {
        return '';
    }
    $pages = last_page($total, $perPage);
    $page = min(max(1, $page), $pages);
    $link = static function (int $target) use ($query): string {
        $params = array_filter($query + ['page' => $target], static fn ($v): bool => $v !== null && $v !== '');
        return '?' . http_build_query($params);
    };
    $from = ($page - 1) * $perPage + 1;
    $to = min($total, $page * $perPage);

    // First, last, and the pages next to the current one; "…" stands for two or more skipped pages.
    $shown = array_values(array_unique(array_filter([1, $page - 1, $page, $page + 1, $pages], static fn (int $p): bool => $p >= 1 && $p <= $pages)));
    sort($shown);
    $items = [];
    $previous = 0;
    foreach ($shown as $number) {
        if ($number - $previous === 2) {
            $items[] = $previous + 1;
        } elseif ($number - $previous > 2) {
            $items[] = null;
        }
        $items[] = $number;
        $previous = $number;
    }

    $html = '<nav class="pagination" aria-label="Pages"><span class="muted pagination-count">Showing ' . number_format($from) . '–'
        . number_format($to) . ' of ' . number_format($total) . '</span><span class="pagination-links">';
    $html .= $page > 1
        ? '<a class="btn btn-secondary btn-sm" href="' . e($link($page - 1)) . '" rel="prev" aria-label="Previous page">' . icon('chevron-left') . '<span class="hide-sm">Previous</span></a>'
        : '<span class="btn btn-secondary btn-sm is-disabled" aria-disabled="true" aria-label="Previous page">' . icon('chevron-left') . '<span class="hide-sm">Previous</span></span>';
    foreach ($items as $number) {
        if ($number === null) {
            $html .= '<span class="pagination-gap" aria-hidden="true">…</span>';
        } elseif ($number === $page) {
            $html .= '<span class="btn btn-sm pagination-page is-current" aria-current="page"><span class="sr-only">Page </span>' . number_format($number) . '</span>';
        } else {
            $html .= '<a class="btn btn-secondary btn-sm pagination-page" href="' . e($link($number)) . '"><span class="sr-only">Page </span>' . number_format($number) . '</a>';
        }
    }
    $html .= $page < $pages
        ? '<a class="btn btn-secondary btn-sm" href="' . e($link($page + 1)) . '" rel="next" aria-label="Next page"><span class="hide-sm">Next</span>' . icon('chevron-right') . '</a>'
        : '<span class="btn btn-secondary btn-sm is-disabled" aria-disabled="true" aria-label="Next page"><span class="hide-sm">Next</span>' . icon('chevron-right') . '</span>';
    $html .= '</span>';

    if ($sizes !== []) {
        // A plain GET form, so it works without JavaScript; app.js sends it as soon as the choice changes.
        $html .= '<form class="pagination-size" method="get" data-autosubmit>';
        foreach ($query as $name => $value) {
            if ($name !== 'per_page' && $value !== null && $value !== '') {
                $html .= '<input type="hidden" name="' . e((string) $name) . '" value="' . e((string) $value) . '">';
            }
        }
        $html .= '<label for="per_page">Rows per page</label><select class="input input-sm" id="per_page" name="per_page">';
        foreach ($sizes as $size) {
            $html .= '<option value="' . (int) $size . '"' . ((int) $size === $perPage ? ' selected' : '') . '>' . (int) $size . '</option>';
        }
        $html .= '</select><button class="btn btn-secondary btn-sm" type="submit" data-autosubmit-button>Show</button></form>';
    }
    return $html . '</nav>';
}

/**
 * The product buttons of the sale and utang screens (assets/js/pos.js): search or scan, category
 * chips, and one button per product with its price and stock.
 *
 * @param list<array> $products from ProductService::posData()
 * @param array<int, string> $categories id => name, the ones that have products
 */
function pos_product_grid(array $products, array $categories, bool $autofocus = true): string
{
    ob_start(); ?>
    <section class="pos-products" aria-label="Products">
        <label class="sr-only" for="pos-search">Search products</label>
        <input class="input pos-search" type="search" id="pos-search" placeholder="Search by name, or scan a barcode"
               autocomplete="off"<?= $autofocus ? ' autofocus' : '' ?> data-pos-search>
        <div class="chips" role="group" aria-label="Show category">
            <button class="chip is-active" type="button" data-category="" aria-pressed="true">All</button>
            <?php foreach ($categories as $id => $name): ?>
                <button class="chip" type="button" data-category="<?= (int) $id ?>" aria-pressed="false"><?= e($name) ?></button>
            <?php endforeach; ?>
        </div>
        <div class="pos-grid" data-pos-grid>
            <?php foreach ($products as $product): ?>
                <button class="pos-item" type="button" data-product="<?= $product['id'] ?>" data-category="<?= $product['category'] ?>"
                        data-search="<?= e(mb_strtolower($product['name'] . ' ' . $product['barcode'] . ' ' . ($product['brand'] ?? ''))) ?>"<?= $product['stock'] === 0 ? ' disabled' : '' ?>>
                    <?php if ($product['image'] !== null): ?>
                        <img class="pos-item-image" src="<?= e($product['image']) ?>" alt="" loading="lazy" referrerpolicy="no-referrer"
                             data-fallback="<?= e(ProductImages::placeholder()) ?>">
                    <?php endif; ?>
                    <span class="pos-item-name"><?= e($product['name']) ?></span>
                    <span class="pos-item-price"><?= e(Money::format($product['price'])) ?></span>
                    <span class="pos-item-stock"><?= $product['stock'] === 0 ? 'Out of stock' : number_format($product['stock']) . ' left' ?></span>
                </button>
            <?php endforeach; ?>
        </div>
        <p class="muted pos-none" hidden data-pos-none>No products match.</p>
    </section>
    <?php return (string) ob_get_clean();
}

/** Data for a page's script, as JSON that cannot break out of its <script type="application/json"> tag. */
function json_data(mixed $data): string
{
    return json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/** A time for activity lists: "3:45 PM" today, "Nov 30, 3:45 PM" on other days. */
function activity_time(string $at): string
{
    return substr($at, 0, 10) === date('Y-m-d') ? format_datetime($at, 'g:i A') : format_datetime($at, 'M j, g:i A');
}

/**
 * One line of "Recent transactions" (a row from ReportService::recentTransactions()): what it was,
 * who, when, and its amount: money in (cash sale, utang payment), not yet money (utang), or money
 * back (a return's refund).
 */
function activity_transaction(array $t): string
{
    $voided = $t['status'] === 'voided';
    [$label, $number, $href] = match ($t['kind']) {
        'cash' => ['Cash sale', sale_number($t['id'], 'cash'), url('sales/view.php?id=' . $t['id'])],
        'credit' => ['Utang', sale_number($t['id'], 'credit'), url('sales/view.php?id=' . $t['id'])],
        'payment' => ['Utang payment', payment_number($t['id']), url('payments/view.php?id=' . $t['id'])],
        default => ['Return', return_number($t['id']), url('receipts/return.php?id=' . $t['id'])],
    };
    [$amount, $class, $note] = match ($t['kind']) {
        'cash', 'payment' => ['+' . Money::format($t['amount']), 'text-success', 'cash received'],
        'credit' => [Money::format($t['amount']), 'muted', 'to be paid'],
        default => [$t['refund'] > 0 ? '−' . Money::format($t['refund']) : Money::format($t['credit']), $t['refund'] > 0 ? 'text-danger' : 'muted',
            $t['refund'] > 0 ? 'refunded' . ($t['credit'] > 0 ? ', ' . Money::format($t['credit']) . ' off utang' : '') : 'off the utang'],
    };
    return '<li class="activity-item' . ($voided ? ' is-voided' : '') . '">'
        . '<span class="activity-main"><a href="' . e($href) . '">' . e($label) . ' ' . e($number) . '</a>'
        . ($voided ? ' <span class="badge badge-muted">Voided</span>' : '')
        . '<span class="activity-meta">' . e(activity_time($t['at'])) . ($t['customer'] !== null ? ' · ' . e($t['customer']) : '') . '</span></span>'
        . '<span class="activity-amount"><strong class="' . ($voided ? 'strike muted' : $class) . '">' . e($amount) . '</strong>'
        . '<span class="activity-meta">' . e($note) . '</span></span></li>';
}

/** One line of "Recent stock movements" (a row from InventoryService::history()). */
function activity_movement(array $m): string
{
    $change = (int) $m['qty_change'];
    $label = ((($m['sale_type'] ?? null) === 'credit' ? ['sale' => 'Utang', 'sale_void' => 'Utang void'] : [])
        + (($m['return_sale_type'] ?? null) === 'credit' ? ['sale_return' => 'Utang return'] : []))[$m['type']]
        ?? InventoryService::TYPES[$m['type']] ?? $m['type'];
    if ($m['reason'] !== null) {
        $label .= ' · ' . (InventoryService::REASONS[$m['reason']] ?? $m['reason']);
    }
    return '<li class="activity-item">'
        . '<span class="activity-main"><a href="' . e(url('products/view.php?id=' . (int) $m['product_id'])) . '">' . e($m['product_name']) . '</a>'
        . '<span class="activity-meta">' . e(activity_time($m['created_at'])) . ' · ' . e($label) . '</span></span>'
        . '<span class="activity-amount"><strong class="' . ($change > 0 ? 'text-success' : ($change < 0 ? 'text-danger' : 'muted')) . '">'
        . e($change === 0 ? '±0' : qty_change($change)) . '</strong>'
        . '<span class="activity-meta">' . number_format((int) $m['qty_after']) . ' ' . e($m['unit']) . ' left</span></span></li>';
}
