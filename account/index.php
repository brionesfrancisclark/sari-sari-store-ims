<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Validator;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$form = null;   // which form was sent: 'username', 'password' or 'recovery'
$errors = [];
$newRecoveryCode = null;   // shown once, on this response only
$usernameValue = Auth::username();

if (is_post()) {
    Csrf::check();
    $form = post_value('form');
    $v = new Validator($_POST);

    if ($form === 'username') {
        $usernameValue = $v->string('username', 'Username', min: 3, max: 50, pattern: Auth::USERNAME_PATTERN, patternMessage: Auth::USERNAME_HINT);
        if (!Auth::verifyPassword(post_value('current_password'))) {
            $v->addError('current_password', 'Your current password is incorrect.');
        }
        if (!$v->fails()) {
            Auth::changeUsername($usernameValue);
            flash('success', 'Username changed.');
            redirect('account/index.php');
        }
    } elseif ($form === 'password') {
        if (!Auth::verifyPassword(post_value('current_password'))) {
            $v->addError('current_password', 'Your current password is incorrect.');
        }
        $newPassword = $v->newPassword();
        if (!$v->fails()) {
            Auth::changePassword($newPassword);
            flash('success', 'Password changed. Any other device that was logged in has been logged out.');
            redirect('account/index.php');
        }
    } elseif ($form === 'recovery') {
        if (!Auth::verifyPassword(post_value('current_password'))) {
            $v->addError('current_password', 'Your current password is incorrect.');
        }
        if (!$v->fails()) {
            $newRecoveryCode = Auth::newRecoveryCode();
        }
    }

    $errors = $v->errors();
    if ($errors !== []) {
        http_response_code(422);
    }
}

$usernameErrors = $form === 'username' ? $errors : [];
$passwordErrors = $form === 'password' ? $errors : [];
$recoveryErrors = $form === 'recovery' ? $errors : [];
$recoveryCreated = Auth::admin()['recovery_created_at'] ?? null;

$pageTitle = 'Account';
$activeNav = 'account';
require APP_ROOT . '/app/Views/layout/header.php';
?>
<?php if ($newRecoveryCode !== null): ?>
    <section class="card card-highlight" aria-labelledby="new-code-title">
        <h2 class="card-title" id="new-code-title">New recovery code created</h2>
        <p class="muted">Your old recovery code no longer works.</p>
        <?= recovery_code_box($newRecoveryCode) ?>
    </section>
<?php elseif ($recoveryCreated === null): ?>
    <div class="alert alert-warning">You have no recovery code yet. Create one below, so you can reset your password if you forget it.</div>
<?php endif; ?>
<section class="card">
    <dl class="details">
        <dt>Username</dt>
        <dd><?= e(Auth::username()) ?></dd>
        <dt>Last login</dt>
        <dd><?= e(format_datetime(Auth::admin()['last_login_at'] ?? null)) ?></dd>
    </dl>
</section>

<div class="grid grid-2">
    <section class="card">
        <h2 class="card-title">Change username</h2>
        <p class="muted">The name you type when logging in.</p>
        <form method="post">
            <?= Csrf::field() ?>
            <input type="hidden" name="form" value="username">
            <div class="field">
                <label for="username">New username</label>
                <input class="input" id="username" name="username" value="<?= e($usernameValue) ?>" required minlength="3" maxlength="50"
                       autocomplete="username" autocapitalize="none" spellcheck="false"<?= invalid_attr($usernameErrors, 'username') ?>>
                <?= field_error($usernameErrors, 'username') ?>
            </div>
            <div class="field">
                <label for="username-current-password">Current password</label>
                <input class="input" id="username-current-password" name="current_password" type="password" required
                       autocomplete="current-password"<?= invalid_attr($usernameErrors, 'current_password') ?>>
                <?= field_error($usernameErrors, 'current_password') ?>
            </div>
            <button class="btn btn-primary" type="submit">Save username</button>
        </form>
    </section>

    <section class="card">
        <h2 class="card-title">Change password</h2>
        <p class="muted">Other devices that are logged in will be logged out.</p>
        <form method="post">
            <?= Csrf::field() ?>
            <input type="hidden" name="form" value="password">
            <div class="field">
                <label for="password-current-password">Current password</label>
                <input class="input" id="password-current-password" name="current_password" type="password" required
                       autocomplete="current-password"<?= invalid_attr($passwordErrors, 'current_password') ?>>
                <?= field_error($passwordErrors, 'current_password') ?>
            </div>
            <div class="field">
                <label for="password">New password</label>
                <input class="input" id="password" name="password" type="password" required
                       minlength="<?= Validator::PASSWORD_MIN_LENGTH ?>" maxlength="<?= Validator::PASSWORD_MAX_BYTES ?>"
                       autocomplete="new-password"<?= invalid_attr($passwordErrors, 'password') ?>>
                <?= field_error($passwordErrors, 'password') ?>
                <p class="help">At least <?= Validator::PASSWORD_MIN_LENGTH ?> characters.</p>
            </div>
            <div class="field">
                <label for="password_confirm">Confirm new password</label>
                <input class="input" id="password_confirm" name="password_confirm" type="password" required
                       minlength="<?= Validator::PASSWORD_MIN_LENGTH ?>" maxlength="<?= Validator::PASSWORD_MAX_BYTES ?>"
                       autocomplete="new-password" data-match="password"<?= invalid_attr($passwordErrors, 'password_confirm') ?>>
                <?= field_error($passwordErrors, 'password_confirm') ?>
            </div>
            <button class="btn btn-primary" type="submit">Save password</button>
        </form>
    </section>

    <section class="card" id="recovery">
        <h2 class="card-title">Recovery code</h2>
        <p class="muted">The code you type on the login page’s <strong>Forgot password?</strong> link to set a new password
            without the old one.</p>
        <p><?= $recoveryCreated === null ? '<strong class="text-danger">Not created yet.</strong>' : 'Current code created ' . e(format_datetime($recoveryCreated)) . '.' ?></p>
        <form method="post" data-confirm="<?= $recoveryCreated === null ? '' : 'Your current recovery code will stop working. Create a new one?' ?>" data-confirm-button="Create new code">
            <?= Csrf::field() ?>
            <input type="hidden" name="form" value="recovery">
            <div class="field">
                <label for="recovery-current-password">Current password</label>
                <input class="input" id="recovery-current-password" name="current_password" type="password" required
                       autocomplete="current-password"<?= invalid_attr($recoveryErrors, 'current_password') ?>>
                <?= field_error($recoveryErrors, 'current_password') ?>
            </div>
            <button class="btn btn-secondary" type="submit"><?= icon('key') ?><?= $recoveryCreated === null ? 'Create recovery code' : 'Create a new recovery code' ?></button>
        </form>
    </section>
</div>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
