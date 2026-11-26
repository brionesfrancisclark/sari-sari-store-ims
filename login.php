<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Theme;

require __DIR__ . '/app/bootstrap.php';

if (!Auth::adminExists()) {
    redirect('setup.php');
}
if (Auth::check()) {
    redirect('index.php');
}

$username = '';
$error = null;

if (is_post()) {
    Csrf::check();
    $username = trim(post_value('username'));
    $result = Auth::attempt($username, post_value('password'));

    if ($result === Auth::OK) {
        Theme::afterLogin();
        redirect(Auth::intendedPath());
    }
    if ($result === Auth::LOCKED) {
        $error = 'Too many wrong attempts. Login is locked for ' . plural(Auth::lockMinutesLeft(), 'more minute') . '.';
        http_response_code(429);
    } else {
        $error = 'Incorrect username or password.';
    }
}

$pageTitle = 'Log in';
require APP_ROOT . '/app/Views/layout/auth-header.php';
?>
<h1 class="auth-title">Log in</h1>
<?php if ($error !== null): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<form method="post">
    <?= Csrf::field() ?>
    <div class="field">
        <label for="username">Username</label>
        <input class="input" id="username" name="username" value="<?= e($username) ?>" required
               autocomplete="username" autocapitalize="none" spellcheck="false"<?= $username === '' ? ' autofocus' : '' ?>>
    </div>
    <div class="field">
        <div class="label-row">
            <label for="password">Password</label>
            <a href="<?= e(url('forgot-password.php')) ?>">Forgot password?</a>
        </div>
        <input class="input" id="password" name="password" type="password" required
               autocomplete="current-password"<?= $username !== '' ? ' autofocus' : '' ?>>
    </div>
    <button class="btn btn-primary btn-block" type="submit">Log in</button>
</form>
<?php require APP_ROOT . '/app/Views/layout/auth-footer.php'; ?>
