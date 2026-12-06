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
            $roleId = filter_var($_POST['role_id'] ?? null, FILTER_VALIDATE_INT);
            if ($roleId === false || $roleId === null) {
                throw new InvalidArgumentException('Choose a valid role.');
            }
            $auth->assignMemberRole(
                (int)$actor['id'],
                (int)($_POST['member_id'] ?? 0),
                $roleId
            );
            $success = 'Member role updated.';
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log('Admin member management failed: ' . $exception->getMessage());
            $error = 'Member access could not be updated. Check the application error log.';
        }
    }
}

try {
    $members = $auth->members();
    $roles = $auth->portalRoles();
} catch (Throwable $exception) {
    error_log('Admin member list failed: ' . $exception->getMessage());
    http_response_code(500);
    exit('The member list could not be loaded.');
}
adminLayoutStart($auth, 'Members');
?>
<section class="card">
    <h1>Members</h1>
    <p>Assign one role group to each active member. The protected administrator account cannot be changed here.</p>
    <?php if ($success !== ''): ?><div class="notice" role="status"><?= AdminAuth::escape($success) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="notice error" role="alert"><?= AdminAuth::escape($error) ?></div><?php endif; ?>
</section>

<?php foreach ($members as $member): ?>
    <section class="card">
        <h2><?= AdminAuth::escape($member['full_name']) ?>
            <?php if (AdminAuth::isProtectedAdminEmail($member['email'])): ?><span class="muted">(protected administrator)</span><?php endif; ?>
        </h2>
        <p><?= AdminAuth::escape($member['email']) ?> · <?= AdminAuth::escape(str_replace('_', ' ', $member['status'])) ?>
            · Role: <?= AdminAuth::escape($member['roles'] !== '' ? $member['roles'] : 'None') ?></p>
        <?php if (!AdminAuth::isProtectedAdminEmail($member['email'])
            && (int)$member['id'] !== (int)$actor['id'] && $member['status'] === 'active'): ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= AdminAuth::escape($auth->csrfToken()) ?>">
                <input type="hidden" name="member_id" value="<?= (int)$member['id'] ?>">
                <?php $assignedSlugs = explode(',', (string)$member['role_slugs']); ?>
                <label>Role
                    <select name="role_id" required>
                        <?php foreach ($roles as $role): ?>
                            <option value="<?= (int)$role['id'] ?>"
                                <?= in_array($role['slug'], $assignedSlugs, true) ? 'selected' : '' ?>>
                                <?= AdminAuth::escape($role['name']) ?><?= (int)$role['is_system'] === 1 ? ' (built-in)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="submit">Save role</button>
            </form>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
<?php adminLayoutEnd(); ?>
