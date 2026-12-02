<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Services\BackupService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

/** Sends a backup zip to the browser as a download, then stops. */
$send = static function (array $backup): never {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $backup['name'] . '"');
    header('Content-Length: ' . $backup['size']);
    readfile($backup['path']);
    exit;
};

// Download a backup that is already in storage/backups. Only file names the system makes are accepted.
if (!is_post() && query_string('download') !== '') {
    $backup = BackupService::find(query_string('download'));
    if ($backup === null) {
        not_found('That backup does not exist.');
    }
    $send($backup);
}

if (is_post()) {
    Csrf::check();
    $action = post_value('action');
    if (in_array($action, ['create', 'create_download'], true)) {
        try {
            $path = BackupService::make('manual');
            $backup = BackupService::find(basename($path));
            if ($action === 'create_download' && $backup !== null) {
                $send($backup);
            }
            $copyError = BackupService::status()['copy_error'] ?? null;
            flash('success', 'Backup ' . basename($path) . ' saved and checked.');
            if ($copyError !== null) {
                flash('warning', $copyError);
            }
        } catch (Throwable $e) {
            error_log('Backup failed: ' . $e);
            flash('error', 'The backup failed: ' . $e->getMessage());
        }
    }
    redirect('account/backups.php');
}

$health = BackupService::health();
try {
    $status = BackupService::status();
    $backups = BackupService::list();
} catch (Throwable $e) {
    // The backup folder cannot be used: health() already says why at the top of the page.
    $status = [];
    $backups = [];
}
$keepAuto = max(1, (int) config('backup.keep_auto', 14));
$copyTo = (string) config('backup.copy_to', '');
$totalSize = array_sum(array_column($backups, 'size'));
$size = static fn (int $bytes): string => $bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : number_format($bytes / 1024, 1) . ' KB';

$cloud = (bool) config('app.behind_https_proxy', false);   // the cloud website (docs/CLOUD_DEPLOYMENT.md)
$pageTitle = 'Backups';
$activeNav = 'backups';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<?php if ($cloud): ?>
<p class="summary page-intro">A backup saves every record (products, stock, sales, utang, payments, returns, expenses, the account and
    the product photos) in one zip file. On this website, <strong>download every backup</strong> and keep it on your phone, computer or in
    Google Drive: the copies on the web server are temporary and are removed when the website restarts.</p>
<?php else: ?>
<p class="summary page-intro">A backup saves every record (products, stock, sales, utang, payments, returns, expenses and the account) and
    the product photos in one zip file. Keep a copy away from this computer too, on a USB drive or in Google Drive: a backup that stays
    only here is lost with the computer.</p>
<?php endif; ?>

<section class="card">
    <h2 class="card-title">Last backup</h2>
    <div class="alert alert-<?= $health['level'] === 'ok' ? 'success' : ($health['level'] === 'warning' ? 'warning' : 'error') ?>" role="status">
        <?= e($health['message']) ?>
        <?php if ($health['level'] !== 'ok'): ?> Make a backup now, and check that the automatic backup is on (below).<?php endif; ?>
    </div>
    <dl class="stats">
        <div><dt>Last successful backup</dt><dd><?= $health['last'] === null ? 'None yet' : e(format_datetime($health['last']['at'])) ?></dd></div>
        <div><dt>Kind</dt><dd><?= $health['last'] === null ? '—' : e(BackupService::KINDS[$health['last']['kind']] ?? $health['last']['kind']) ?></dd></div>
        <div><dt><?= $cloud ? 'Temporary copies on the web server' : 'Copies on this computer' ?></dt><dd><?= number_format(count($backups)) ?> <span class="muted">(<?= e($size($totalSize)) ?>)</span></dd></div>
        <?php if (isset($status['last_failure'])): ?>
            <div><dt>Last failed attempt</dt><dd><?= e(format_datetime($status['last_failure']['at'])) ?></dd></div>
        <?php endif; ?>
    </dl>
    <?php if (($status['copy_error'] ?? null) !== null): ?>
        <p class="text-danger"><?= e($status['copy_error']) ?></p>
    <?php endif; ?>
    <div class="actions">
        <form method="post">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="create_download">
            <button class="btn btn-primary" type="submit"><?= icon('archive') ?>Make a backup and download it</button>
        </form>
        <form method="post">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="create">
            <button class="btn btn-secondary" type="submit"><?= icon('archive') ?>Make a backup now</button>
        </form>
    </div>
    <p class="help">Each backup is read back and checked as soon as it is made. It takes a few seconds.</p>
</section>

<h2 class="section-title"><?= $cloud ? 'Backups on the web server (temporary: download them)' : 'Backups on this computer' ?></h2>
<?php if ($backups === []): ?>
    <p class="muted">None yet.</p>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th scope="col">Made</th><th scope="col">Kind</th><th scope="col" class="num">Size</th><th scope="col" class="row-actions"><span class="sr-only">Download</span></th></tr></thead>
            <tbody>
                <?php foreach ($backups as $backup): ?>
                    <tr>
                        <td class="nowrap"><?= e(format_datetime($backup['made_at'])) ?><span class="product-meta"><?= e($backup['name']) ?></span></td>
                        <td><?= e(BackupService::KINDS[$backup['kind']] ?? $backup['kind']) ?></td>
                        <td class="num nowrap"><?= e($size($backup['size'])) ?></td>
                        <td class="row-actions"><a class="btn btn-link btn-sm" href="<?= e(url('account/backups.php?download=' . rawurlencode($backup['name']))) ?>"><?= icon('archive') ?>Download</a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="help">The newest <?= number_format($keepAuto) ?> automatic backups are kept; older automatic ones are removed by themselves.
        Backups made by hand and safety copies are never removed by the system.</p>
<?php endif; ?>

<?php if ($cloud): ?>
<section class="card">
    <h2 class="card-title">Keeping the data safe on this website</h2>
    <ul>
        <li><strong>Once a week</strong> (and before big changes), tap <strong>Make a backup and download it</strong> above, and keep the
            zip file in Google Drive or on a computer. The warning at the top appears when the last backup is more than a week old.</li>
        <li>The cloud database also keeps its own automatic backups (see docs/CLOUD_DEPLOYMENT.md).</li>
    </ul>
</section>

<section class="card">
    <h2 class="card-title">Restoring a backup</h2>
    <p>Restoring replaces <strong>all</strong> the data, so it is done from a computer with XAMPP, not from a browser:</p>
    <ol>
        <li>Load the backup into XAMPP on the computer: drag the zip file onto <strong>tools\restore.bat</strong>.</li>
        <li>Then copy it to this website: run <strong>tools\cloud-migrate.bat --replace</strong>. It saves a backup of the website's data
            first, asks you to type <strong>REPLACE</strong>, copies everything and checks every record.</li>
    </ol>
</section>
<?php else: ?>
<section class="card">
    <h2 class="card-title">Automatic daily backup</h2>
    <p>Every day the system makes a backup by itself in two ways, so a day is not missed:</p>
    <ul>
        <li><strong>Windows Task Scheduler</strong> (turn it on once): on the store computer, open the <code>sarisari\tools</code> folder and
            double-click <strong>schedule-backup.bat</strong>. It backs up every day at 8:00 PM, and 10 minutes after logging on to Windows
            if the computer was off at 8:00 PM. MySQL must be running in XAMPP at that time. To turn it off, double-click
            <strong>unschedule-backup.bat</strong>.</li>
        <li><strong>When the system is opened</strong>: if the last backup is more than a day old, the dashboard makes one
            <?= config('backup.auto_on_open', true) ? '(on)' : '(turned off in app\\config.php)' ?>.</li>
    </ul>
    <p class="help">Second copy: <?= $copyTo === ''
        ? 'not set. To save every backup in a second place too (a USB drive or a Google Drive folder), set <code>backup.copy_to</code> in app\\config.php, e.g. <code>\'copy_to\' => \'D:\\SariSariBackups\'</code>.'
        : 'every backup is also saved in <code>' . e($copyTo) . '</code>.' ?></p>
</section>

<section class="card">
    <h2 class="card-title">Restoring a backup</h2>
    <p>Restoring replaces <strong>all</strong> the data on this computer, so it is done on the store computer itself, not from a browser:</p>
    <ol>
        <li>Start MySQL in the XAMPP Control Panel and close the system in every browser.</li>
        <li>Drag the backup zip file onto <strong>tools\restore.bat</strong> (or double-click it to choose from the backups listed above).</li>
        <li>It checks the backup first (a damaged file is refused), shows what it holds, and asks you to type <strong>YES</strong>.</li>
        <li>Before replacing anything it saves a <em>safety copy</em> of the data that was here, then loads the backup, applies any
            database updates and checks the records. If anything goes wrong, restore the safety copy the same way.</li>
    </ol>
</section>
<?php endif; ?>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
