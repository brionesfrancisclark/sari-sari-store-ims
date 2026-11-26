<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Validator;
use App\Services\CategoryService;

require dirname(__DIR__) . '/app/bootstrap.php';

Auth::requireLogin();

$editId = query_int('edit');
$deleteId = query_int('delete');
$action = null;     // the form that was sent: add, rename or delete
$errors = [];
$addValue = '';
$renameValue = null;

if (is_post()) {
    Csrf::check();
    $action = post_value('action');
    $v = new Validator($_POST);
    try {
        if ($action === 'add') {
            $addValue = $v->string('name', 'Category name', max: CategoryService::NAME_MAX);
            if (!$v->fails()) {
                CategoryService::create($addValue);
                flash('success', "Category “{$addValue}” added.");
                redirect('categories/index.php');
            }
        } elseif ($action === 'rename') {
            $editId = (int) post_value('id');
            $renameValue = $v->string('name', 'Category name', max: CategoryService::NAME_MAX);
            if (!$v->fails()) {
                CategoryService::rename($editId, $renameValue);
                flash('success', "Category renamed to “{$renameValue}”.");
                redirect('categories/index.php');
            }
        } elseif ($action === 'delete') {
            $deleteId = (int) post_value('id');
            $category = CategoryService::find($deleteId);
            $moveTo = post_value('move_to') === '' ? null : (int) post_value('move_to');
            $moved = CategoryService::delete($deleteId, $moveTo);
            $message = 'Category “' . ($category['name'] ?? '') . '” deleted.';
            if ($moved > 0) {
                $message .= ' ' . plural($moved, 'product') . ' moved to “' . (CategoryService::find($moveTo)['name'] ?? '') . '”.';
            }
            flash('success', $message);
            redirect('categories/index.php');
        }
    } catch (DomainException $e) {
        $v->addError($action === 'delete' ? 'move_to' : 'name', $e->getMessage());
    }
    $errors = $v->errors();
    http_response_code(422);
}

$categories = CategoryService::all();
$deleting = null;
foreach ($categories as $category) {
    if ((int) $category['id'] === $deleteId) {
        $deleting = $category;
    }
}

$pageTitle = 'Categories';
$activeNav = 'categories';
require APP_ROOT . '/app/Views/layout/header.php';
$addErrors = $action === 'add' ? $errors : [];
?>
<section class="card">
    <h2 class="card-title">Add a category</h2>
    <form method="post" class="inline-form">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="add">
        <div class="field">
            <label for="new-name">Category name</label>
            <input class="input" id="new-name" name="name" value="<?= e($addValue) ?>" required maxlength="<?= CategoryService::NAME_MAX ?>"
                   placeholder="e.g. Frozen Food"<?= invalid_attr($addErrors, 'name') ?>>
            <?= field_error($addErrors, 'name') ?>
        </div>
        <button class="btn btn-primary" type="submit"><?= icon('plus') ?>Add</button>
    </form>
</section>

<?php if ($deleting !== null): ?>
    <?php $count = (int) $deleting['product_count']; $deleteErrors = $action === 'delete' ? $errors : []; ?>
    <section class="card card-warning" id="delete-panel">
        <h2 class="card-title">Delete “<?= e($deleting['name']) ?>”?</h2>
        <form method="post">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?= (int) $deleting['id'] ?>">
            <?php if ($count === 0): ?>
                <p>This category has no products, so it can be deleted.</p>
            <?php else: ?>
                <p>This category still has <?= e(plural($count, 'product')) ?> (archived ones included).
                    Choose a category to move them to. The category is deleted after the products are moved.</p>
                <div class="field">
                    <label for="move_to">Move the products to</label>
                    <select class="input" id="move_to" name="move_to" required<?= invalid_attr($deleteErrors, 'move_to') ?>>
                        <option value="">Choose a category</option>
                        <?php foreach ($categories as $option): ?>
                            <?php if ((int) $option['id'] !== (int) $deleting['id']): ?>
                                <option value="<?= (int) $option['id'] ?>"><?= e($option['name']) ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                    <?= field_error($deleteErrors, 'move_to') ?>
                </div>
            <?php endif; ?>
            <?php if ($count === 0 && isset($deleteErrors['move_to'])): ?>
                <div class="alert alert-error" role="alert"><?= e($deleteErrors['move_to']) ?></div>
            <?php endif; ?>
            <div class="form-actions">
                <button class="btn btn-danger" type="submit"><?= icon('trash') ?><?= $count === 0 ? 'Delete category' : 'Move products and delete' ?></button>
                <a class="btn btn-secondary" href="<?= e(url('categories/index.php')) ?>">Cancel</a>
            </div>
        </form>
    </section>
<?php endif; ?>

<section class="card card-flush">
    <?php if ($categories === []): ?>
        <p class="empty-state">No categories yet. Add one above.</p>
    <?php else: ?>
        <div class="table-wrap table-wrap-flush">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">Category</th>
                        <th scope="col" class="num">Products</th>
                        <th scope="col"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($categories as $category): ?>
                        <?php $id = (int) $category['id']; ?>
                        <?php if ($id === $editId): ?>
                            <?php $renameErrors = $action === 'rename' ? $errors : []; ?>
                            <tr>
                                <td colspan="3">
                                    <form method="post" class="inline-form">
                                        <?= Csrf::field() ?>
                                        <input type="hidden" name="action" value="rename">
                                        <input type="hidden" name="id" value="<?= $id ?>">
                                        <div class="field">
                                            <label for="rename-<?= $id ?>">New name for “<?= e($category['name']) ?>”</label>
                                            <input class="input" id="rename-<?= $id ?>" name="name" required maxlength="<?= CategoryService::NAME_MAX ?>"
                                                   value="<?= e($renameValue ?? $category['name']) ?>" autofocus<?= invalid_attr($renameErrors, 'name') ?>>
                                            <?= field_error($renameErrors, 'name') ?>
                                        </div>
                                        <button class="btn btn-primary" type="submit">Save</button>
                                        <a class="btn btn-secondary" href="<?= e(url('categories/index.php')) ?>">Cancel</a>
                                    </form>
                                </td>
                            </tr>
                        <?php else: ?>
                            <tr>
                                <td><?= e($category['name']) ?></td>
                                <td class="num">
                                    <a href="<?= e(url('products/index.php?category=' . $id)) ?>"><?= number_format((int) $category['product_count']) ?></a>
                                </td>
                                <td class="row-actions">
                                    <a class="btn btn-link btn-sm" href="?edit=<?= $id ?>"><?= icon('edit') ?>Rename</a>
                                    <a class="btn btn-link btn-sm btn-link-danger" href="?delete=<?= $id ?>#delete-panel"><?= icon('trash') ?>Delete</a>
                                </td>
                            </tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php require APP_ROOT . '/app/Views/layout/footer.php'; ?>
