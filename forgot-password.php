<?php

declare(strict_types=1);

// Forgot password, without email: the username and the recovery code saved at setup open a
// short-lived, single-use reset token (see Auth). Step 2, the new password, goes to reset-password.php.

use App\Core\Auth;
use App\Core\Csrf;

require __DIR__ . '/app/bootstrap.php';

if (!Auth::adminExists()) {
    redirect('setup.php');
}
if (Auth::check()) {
    flash('info', 'You are logged in. Change your password here.');
    redirect('account/index.php');
}

$username = '';
$error = null;

if (is_post()) {
    Csrf::check();
    $username = trim(post_value('username'));
    $result = Auth::checkRecoveryCode($username, post_value('recovery_code'));

    if ($result === Auth::OK) {
        $resetToken = Auth::createResetToken();
        $resetErrors = [];
        $pageTitle = 'New password';
        require APP_ROOT . '/app/Views/layout/auth-header.php';
        require APP_ROOT . '/app/Views/partials/reset-form.php';
        require APP_ROOT . '/app/Views/layout/auth-footer.php';
        exit;
    }
    if ($result === Auth::LOCKED) {
        $error = 'Too many wrong attempts. Try again in ' . plural(Auth::recoveryLockMinutesLeft(), 'minute') . '.';
        http_response_code(429);
    } else {
        $error = 'The username or recovery code is not correct.';
        http_response_code(422);
    }
}

$pageTitle = 'Forgot password';
require APP_ROOT . '/app/Views/layout/auth-header.php';
?>
<h1 class="auth-title">Forgot password</h1>
<p class="muted">Type your username and the recovery code you saved when the account was created.</p>
<?php if ($error !== null): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<form method="post" autocomplete="off">
    <?= Csrf::field() ?>
    <div class="field">
        <label for="username">Username</label>
        <input class="input" id="username" name="username" value="<?= e($username) ?>" required maxlength="50"
               autocomplete="username" autocapitalize="none" spellcheck="false"<?= $username === '' ? ' autofocus' : '' ?>>
    </div>
    <div class="field">
        <label for="recovery_code">Recovery code</label>
        <input class="input input-code" id="recovery_code" name="recovery_code" required maxlength="40"
               placeholder="XXXX-XXXX-XXXX-XXXX" autocapitalize="characters" spellcheck="false"<?= $username !== '' ? ' autofocus' : '' ?>>
        <p class="help">16 letters and numbers. Dashes and capital letters don’t matter.</p>
    </div>
    <button class="btn btn-primary btn-block" type="submit">Continue</button>
</form>

<details class="auth-help">
    <summary>Lost the recovery code too?</summary>
    <p>On the store computer, open the folder <code>C:\xampp\htdocs\sarisari\tools</code> and double-click
        <strong>reset-password.bat</strong>. It shows a temporary password. Log in with it, then go to
        <strong>Account</strong> to set your own password and create a new recovery code.</p>
</details>
<p class="auth-note"><a href="<?= e(url('login.php')) ?>"><?= icon('back') ?>Back to login</a></p>
<?php require APP_ROOT . '/app/Views/layout/auth-footer.php'; ?>
