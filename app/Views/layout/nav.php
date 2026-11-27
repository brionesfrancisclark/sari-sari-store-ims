<?php
/**
 * The main menu. Rendered inside a function so its variables cannot overwrite the page's.
 *
 * @var string $activeNav
 */

declare(strict_types=1);

(static function (string $activeNav): void {
    // A string starts a new section with that heading.
    $items = [
        ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => 'index.php', 'icon' => 'home'],
        'Sales',
        ['key' => 'pos', 'label' => 'New sale (cash)', 'href' => 'sales/pos.php', 'icon' => 'cart'],
        ['key' => 'utang-new', 'label' => 'Record utang', 'href' => 'utang/new.php', 'icon' => 'notebook'],
        ['key' => 'payment-new', 'label' => 'Collect payment', 'href' => 'payments/new.php', 'icon' => 'cash'],
        ['key' => 'sales', 'label' => 'Sales history', 'href' => 'sales/index.php', 'icon' => 'receipt'],
        'Customers',
        ['key' => 'customers', 'label' => 'Customers', 'href' => 'customers/index.php', 'icon' => 'users'],
        ['key' => 'utang', 'label' => 'Utang overview', 'href' => 'utang/index.php', 'icon' => 'wallet'],
        ['key' => 'payments', 'label' => 'Payments received', 'href' => 'payments/index.php', 'icon' => 'history'],
        'Store',
        ['key' => 'products', 'label' => 'Products', 'href' => 'products/index.php', 'icon' => 'box'],
        ['key' => 'categories', 'label' => 'Categories', 'href' => 'categories/index.php', 'icon' => 'tag'],
        ['key' => 'expenses', 'label' => 'Expenses', 'href' => 'expenses/index.php', 'icon' => 'bill'],
        'Inventory',
        ['key' => 'stock-in', 'label' => 'Stock in', 'href' => 'restocks/new.php', 'icon' => 'stock-in'],
        ['key' => 'stock-out', 'label' => 'Stock out', 'href' => 'inventory/stock-out.php', 'icon' => 'stock-out'],
        ['key' => 'adjust', 'label' => 'Adjust count', 'href' => 'inventory/adjust.php', 'icon' => 'adjust'],
        ['key' => 'repack', 'label' => 'Repack (tingi)', 'href' => 'inventory/repack.php', 'icon' => 'box'],
        ['key' => 'history', 'label' => 'Stock history', 'href' => 'inventory/movements.php', 'icon' => 'history'],
        'Reports',
        ['key' => 'report-sales', 'label' => 'Cash & profit', 'href' => 'reports/sales.php', 'icon' => 'chart'],
        ['key' => 'report-products', 'label' => 'Product performance', 'href' => 'reports/products.php', 'icon' => 'trend'],
        ['key' => 'report-stock', 'label' => 'Stock alerts', 'href' => 'reports/inventory.php', 'icon' => 'alert'],
        ['key' => 'report-capital', 'label' => 'Capital (puhunan)', 'href' => 'reports/capital.php', 'icon' => 'wallet'],
        'Settings',
        ['key' => 'account', 'label' => 'Account', 'href' => 'account/index.php', 'icon' => 'user'],
        ['key' => 'backups', 'label' => 'Backups', 'href' => 'account/backups.php', 'icon' => 'archive'],
    ];
    ?>
    <nav class="nav" aria-label="Main menu">
    <?php foreach ($items as $item): ?>
        <?php if (is_string($item)): ?>
            <p class="nav-heading"><?= e($item) ?></p>
        <?php else: ?>
            <?php $current = $activeNav === $item['key']; ?>
            <a class="nav-link<?= $current ? ' is-active' : '' ?>" href="<?= e(url($item['href'])) ?>"<?= $current ? ' aria-current="page"' : '' ?>><?= icon($item['icon']) ?><span><?= e($item['label']) ?></span></a>
        <?php endif; ?>
    <?php endforeach; ?>
    </nav>
    <?php
})($activeNav ?? '');
