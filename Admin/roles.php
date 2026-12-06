<?php
require_once __DIR__ . '/../src/AdminAuth.php';
require_once __DIR__ . '/_layout.php';

AdminAuth::startSession();
$auth = new AdminAuth();
$actor = $auth->requireSuperAdmin();
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$auth->verifyCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $error = 'This form expired. Reload and try again.';
    } else {
        try {
            $formAction = (string)($_POST['form_action'] ?? '');
            $rawRoleId = $_POST['role_id'] ?? '';
            $roleId = null;
            if ($rawRoleId !== '') {
                $roleId = filter_var($rawRoleId, FILTER_VALIDATE_INT);
                if ($roleId === false || $roleId === null) {
                    throw new InvalidArgumentException('Choose a valid role.');
                }
                $roleId = (int)$roleId;
            }

            if ($formAction === 'save') {
                $permissionIds = $_POST['permission_ids'] ?? [];
                if (!is_array($permissionIds)) {
                    throw new InvalidArgumentException('The selected permissions are invalid.');
                }
                $auth->savePortalRole(
                    (int)$actor['id'],
                    $roleId,
                    (string)($_POST['name'] ?? ''),
                    (string)($_POST['slug'] ?? ''),
                    $permissionIds
                );
                $success = $roleId === null ? 'Role group created.' : 'Role group saved.';
            } elseif ($formAction === 'delete' && $roleId !== null) {
                $auth->deletePortalRole((int)$actor['id'], $roleId);
                $success = 'Role group deleted.';
            } else {
                throw new InvalidArgumentException('Choose a valid role action.');
            }
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log('Admin role management failed: ' . $exception->getMessage());
            $error = 'Role groups could not be updated. Check the application error log.';
        }
    }
}

try {
    $roles = $auth->portalRoles();
    $permissions = $auth->availablePermissions();
    foreach ($roles as &$role) {
        $role['permission_ids'] = $auth->rolePermissionIds((int)$role['id']);
    }
    unset($role);
} catch (Throwable $exception) {
    error_log('Admin role list failed: ' . $exception->getMessage());
    http_response_code(500);
    exit('Role groups could not be loaded.');
}

adminLayoutStart($auth, 'Role groups');
?>
<section class="card">
    <h1>Role groups</h1>
    <p>Create role groups and choose which registered portal capabilities each group receives. Only buddydukaan@gmail.com can manage role groups and member assignments. The protected administrator always retains full portal access.</p>
    <?php if ($success !== ''): ?><div class="notice" role="status"><?= AdminAuth::escape($success) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="notice error" role="alert"><?= AdminAuth::escape($error) ?></div><?php endif; ?>
</section>

<section class="card">
    <h2>Create a role group</h2>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= AdminAuth::escape($auth->csrfToken()) ?>">
        <input type="hidden" name="form_action" value="save">
        <div class="fields">
            <label>Role name <input name="name" maxlength="80" required></label>
            <label>Role slug <input name="slug" maxlength="80" pattern="[a-z0-9][a-z0-9_-]{1,79}" required></label>
        </div>
        <fieldset>
            <legend>Permissions</legend>
            <div class="role-list">
                <?php foreach ($permissions as $permission): ?>
                    <label>
                        <input type="checkbox" name="permission_ids[]" value="<?= (int)$permission['id'] ?>">
                        <span><?= AdminAuth::escape($permission['code']) ?> <span class="muted">— <?= AdminAuth::escape($permission['description']) ?></span></span>
                    </label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <button type="submit">Create role group</button>
    </form>
</section>

<?php foreach ($roles as $role): ?>
    <section class="card">
        <h2><?= AdminAuth::escape($role['name']) ?><?= (int)$role['is_system'] === 1 ? ' (built-in)' : '' ?></h2>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= AdminAuth::escape($auth->csrfToken()) ?>">
            <input type="hidden" name="form_action" value="save">
            <input type="hidden" name="role_id" value="<?= (int)$role['id'] ?>">
            <div class="fields">
                <label>Role name
                    <input name="name" maxlength="80" value="<?= AdminAuth::escape($role['name']) ?>"
                        <?= (int)$role['is_system'] === 1 ? 'disabled' : 'required' ?>>
                </label>
                <label>Role slug
                    <input name="slug" maxlength="80" pattern="[a-z0-9][a-z0-9_-]{1,79}"
                        value="<?= AdminAuth::escape($role['slug']) ?>"
                        <?= (int)$role['is_system'] === 1 ? 'disabled' : 'required' ?>>
                </label>
            </div>
            <fieldset>
                <legend>Permissions</legend>
                <div class="role-list">
                    <?php foreach ($permissions as $permission): ?>
                        <label>
                            <input type="checkbox" name="permission_ids[]" value="<?= (int)$permission['id'] ?>"
                                <?= in_array((int)$permission['id'], $role['permission_ids'], true) ? 'checked' : '' ?>>
                            <span><?= AdminAuth::escape($permission['code']) ?> <span class="muted">— <?= AdminAuth::escape($permission['description']) ?></span></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <button type="submit">Save role group</button>
        </form>
        <?php if ((int)$role['is_system'] !== 1): ?>
            <form method="post" onsubmit="return confirm('Delete this role group? Members must be reassigned first.');">
                <input type="hidden" name="csrf_token" value="<?= AdminAuth::escape($auth->csrfToken()) ?>">
                <input type="hidden" name="form_action" value="delete">
                <input type="hidden" name="role_id" value="<?= (int)$role['id'] ?>">
                <button class="danger" type="submit">Delete role group</button>
            </form>
        <?php else: ?>
            <p class="muted">Built-in role name and slug are fixed; permissions remain configurable.</p>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
<?php adminLayoutEnd(); ?>
