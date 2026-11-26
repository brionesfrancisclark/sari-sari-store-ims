<?php

declare(strict_types=1);

// Step 2 of Forgot password: saves the new password with the reset token from the form.
// Only reached by posting that form; opening the address directly goes back to step 1.

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Validator;

require __DIR__ . '/app/bootstrap.php';

if (!is_post()) {
    redirect('forgot-password.php');
}
Csrf::check();

$token = post_value('token');
if (!Auth::resetTokenIsValid($token)) {
    flash('error', 'This password reset has expired or was already used. Please start again.');
    redirect('forgot-password.php');
}

$v = new Validator($_POST);
$password = $v->newPassword();
$newCode = $v->fails() ? null : Auth::completeReset($token, $password);

if ($v->fails()) {
    http_response_code(422);
    $resetToken = $token;
    $resetErrors = $v->errors();
    $pageTitle = 'New password';
    require APP_ROOT . '/app/Views/layout/auth-header.php';
    require APP_ROOT . '/app/Views/partials/reset-form.php';
    require APP_ROOT . '/app/Views/layout/auth-footer.php';
    exit;
}
if ($newCode === null) {
    // The token ran out (or was used) between the check above and the save.
    flash('error', 'This password reset has expired or was already used. Please start again.');
    redirect('forgot-password.php');
}
// This browser may hold an old login; it was made with the old password, so end it.
Auth::logout();

$pageTitle = 'Password changed';
require APP_ROOT . '/app/Views/layout/auth-header.php';
?>
<h1 class="auth-title">Password changed</h1>
<div class="alert alert-success" role="status">Your new password is saved. Every device that was logged in has been logged out.</div>
<p>Your old recovery code has been used up. Here is your new one:</p>
<?= recovery_code_box($newCode) ?>
<a class="btn btn-primary btn-block" href="<?= e(url('login.php')) ?>">I have saved it. Log in</a>
<?php require APP_ROOT . '/app/Views/layout/auth-footer.php'; ?>
