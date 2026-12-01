<?php
/**
 * The bottom navigation on phones and tablets (hidden from 960 px up, where the sidebar is always
 * shown): the four places used most, and "Menu", which opens the full menu.
 *
 * @var string $activeNav
 */

declare(strict_types=1);

(static function (string $activeNav): void {
    $groups = [
        'home' => ['dashboard'],
        'sell' => ['pos'],
        'utang' => ['utang', 'utang-new', 'payment-new', 'payments', 'customers'],
        'stock' => ['products', 'categories', 'stock-in', 'stock-out', 'adjust', 'history', 'repack'],
    ];
    $items = [
        ['home', 'Home', 'index.php', 'home'],
        ['sell', 'Sell', 'sales/pos.php', 'cart'],
        ['utang', 'Utang', 'utang/index.php', 'notebook'],
        ['stock', 'Stock', 'products/index.php', 'box'],
    ];
    ?>
<nav class="bottom-nav no-print" aria-label="Quick menu">
    <?php foreach ($items as [$key, $label, $href, $iconName]): ?>
        <?php $current = in_array($activeNav, $groups[$key], true); ?>
        <a class="bottom-nav-link<?= $current ? ' is-active' : '' ?>" href="<?= e(url($href)) ?>"<?= $current ? ' aria-current="page"' : '' ?>><?= icon($iconName) ?><span><?= e($label) ?></span></a>
    <?php endforeach; ?>
    <button class="bottom-nav-link" type="button" data-sidebar-toggle aria-controls="sidebar" aria-expanded="false"><?= icon('menu') ?><span>Menu</span></button>
</nav>
    <?php
})($activeNav ?? '');
