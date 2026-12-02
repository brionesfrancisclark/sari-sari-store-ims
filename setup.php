<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Theme;
use App\Core\Validator;

require __DIR__ . '/app/bootstrap.php';

// First run only: once the admin account exists, this page is closed for good.
if (Auth::adminExists()) {
    redirect('login.php');
}

// The cloud website is public: until the store's data (with its admin account) is brought over,
// nobody may create an admin account here, unless SARISARI_ALLOW_SETUP=1 was set for a new store.
if (config('app.behind_https_proxy', false) && !config('app.allow_web_setup', false)) {
    render_error_page(403, 'Not set up yet', 'This website has no store data yet. The owner moves the data and the admin '
        . 'account from the store computer with tools\\cloud-migrate.bat (see docs/CLOUD_DEPLOYMENT.md).');
}

$errors = [];
$username = '';

if (is_post()) {
    Csrf::check();
    $v = new Validator($_POST);
    $username = $v->string('username', 'Username', min: 3, max: 50, pattern: Auth::USERNAME_PATTERN, patternMessage: Auth::USERNAME_HINT);
    $password = $v->newPassword();

    if (!$v->fails()) {
        try {
            Auth::createAdmin($username, $password);
        } catch (PDOException $e) {
            // Setup was finished on another device a moment earlier.
            if (Auth::adminExists()) {
                redirect('login.php');
            }
            throw $e;
        }
        Auth::attempt($username, $password);
        Theme::afterLogin();
        // Shown once, on this response only: just its hash is stored.
        $recoveryCode = Auth::newRecoveryCode();

        $pageTitle = 'Account ready';
        require APP_ROOT . '/app/Views/layout/auth-header.php';
        ?>
        <h1 class="auth-title">Your account is ready</h1>
        <p>One more step: save your recovery code. It is the only way to reset a forgotten password from this page.</p>
        <?= recovery_code_box($recoveryCode) ?>
        <a class="btn btn-primary btn-block" href="<?= e(url('index.php')) ?>">I have saved it. Go to the dashboard</a>
        <?php
        require APP_ROOT . '/app/Views/layout/auth-footer.php';
        exit;
    }
    $errors = $v->errors();
    http_response_code(422);
}

$pageTitle = 'Set up';
require APP_ROOT . '/app/Views/layout/auth-header.php';
?>
<h1 class="auth-title">Create the administrator account</h1>
<p class="muted">This is the only account that can use the system. This page closes once the account is created.</p>

<form method="post">
    <?= Csrf::field() ?>
    <div class="field">
        <label for="username">Username</label>
        <input class="input" id="username" name="username" value="<?= e($username) ?>" required minlength="3" maxlength="50"
               autocomplete="username" autocapitalize="none" spellcheck="false" autofocus<?= invalid_attr($errors, 'username') ?>>
        <?= field_error($errors, 'username') ?>
    </div>
    <div class="field">
        <label for="password">Password</label>
        <input class="input" id="password" name="password" type="password" required
               minlength="<?= Validator::PASSWORD_MIN_LENGTH ?>" maxlength="<?= Validator::PASSWORD_MAX_BYTES ?>"
               autocomplete="new-password"<?= invalid_attr($errors, 'password') ?>>
        <?= field_error($errors, 'password') ?>
        <p class="help">At least <?= Validator::PASSWORD_MIN_LENGTH ?> characters.</p>
    </div>
    <div class="field">
        <label for="password_confirm">Confirm password</label>
        <input class="input" id="password_confirm" name="password_confirm" type="password" required
               minlength="<?= Validator::PASSWORD_MIN_LENGTH ?>" maxlength="<?= Validator::PASSWORD_MAX_BYTES ?>"
               autocomplete="new-password" data-match="password"<?= invalid_attr($errors, 'password_confirm') ?>>
        <?= field_error($errors, 'password_confirm') ?>
    </div>
    <button class="btn btn-primary btn-block" type="submit">Create account</button>
</form>
<?php require APP_ROOT . '/app/Views/layout/auth-footer.php'; ?>
