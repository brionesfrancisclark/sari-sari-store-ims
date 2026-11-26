<?php
/**
 * Step 2 of Forgot password: the new-password form. The reset token travels only in this form's
 * hidden field (never in a link), so it never appears in an address bar, the history or a log.
 *
 * @var string $resetToken
 * @var array<string, string> $resetErrors
 */

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Validator;

(static function (string $token, array $errors): void { ?>
    <h1 class="auth-title">Choose a new password</h1>
    <p class="muted">Recovery code accepted. This form works for <?= Auth::RESET_MINUTES ?> minutes.</p>
    <form method="post" action="<?= e(url('reset-password.php')) ?>" autocomplete="off">
        <?= Csrf::field() ?>
        <input type="hidden" name="token" value="<?= e($token) ?>">
        <div class="field">
            <label for="password">New password</label>
            <input class="input" id="password" name="password" type="password" required autofocus
                   minlength="<?= Validator::PASSWORD_MIN_LENGTH ?>" maxlength="<?= Validator::PASSWORD_MAX_BYTES ?>"
                   autocomplete="new-password"<?= invalid_attr($errors, 'password') ?>>
            <?= field_error($errors, 'password') ?>
            <p class="help">At least <?= Validator::PASSWORD_MIN_LENGTH ?> characters.</p>
        </div>
        <div class="field">
            <label for="password_confirm">Confirm new password</label>
            <input class="input" id="password_confirm" name="password_confirm" type="password" required
                   minlength="<?= Validator::PASSWORD_MIN_LENGTH ?>" maxlength="<?= Validator::PASSWORD_MAX_BYTES ?>"
                   autocomplete="new-password" data-match="password"<?= invalid_attr($errors, 'password_confirm') ?>>
            <?= field_error($errors, 'password_confirm') ?>
        </div>
        <button class="btn btn-primary btn-block" type="submit">Save new password</button>
    </form>
<?php })($resetToken, $resetErrors);
