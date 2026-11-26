<?php

declare(strict_types=1);

// Messages queued with flash(), each with a close button (shown by app.js). Rendered inside a
// function so no variables leak into the page.
(static function (): void {
    foreach (take_flashes() as $message) { ?>
        <div class="alert alert-<?= e($message['type']) ?> alert-dismissible" role="<?= $message['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= e($message['message']) ?>
            <button class="alert-close" type="button" data-dismiss hidden><?= icon('x') ?><span class="sr-only">Close message</span></button>
        </div>
    <?php }
})();
