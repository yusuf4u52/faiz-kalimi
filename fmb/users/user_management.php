<?php
include('header.php');
include('navbar.php');
require_once('helpers.php');

// Order matters: roles are saved in this order, so the first one is the user's main role.
const USER_ROLES = ['superadmin', 'admin', 'masool', 'musaid', 'fmb_musaid', 'staff', 'roti_admin', 'feedback_admin'];

// Superadmin only (roles are set in _authCheck.php).
if (!in_array('superadmin', $_SESSION['roles'] ?? [], true)) {
    echo '<div class="alert alert-danger">Only a superadmin can manage users.</div>';
    include('footer.php');
    exit;
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$count = static fn (string $sql, string $types, array $params): int =>
    (int) (mysqli_fetch_assoc(db_query($link, $sql, $types, $params))['n'] ?? 0);
$message = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['delete_user'])) {
    try {
        if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Session expired. Please reload the page and try again.');
        }
        $id = (int) ($_POST['user_id'] ?? 0);
        $old = mysqli_fetch_assoc(db_query($link, "SELECT email FROM users WHERE id = ?", "i", [$id]));
        if (!$old) throw new RuntimeException('User not found.');
        if (strcasecmp($old['email'], $_SESSION['email'] ?? '') === 0) throw new RuntimeException('You cannot delete your own account.');
        if (($n = $count("SELECT COUNT(*) AS n FROM thalilist WHERE fmb_musaid = ?", "s", [(string) $id])) > 0) {
            throw new RuntimeException("$n members are still assigned to this user as fmb_musaid. Reassign them first.");
        }
        if (($n = $count("SELECT COUNT(*) AS n FROM thalilist WHERE musaid = ?", "s", [$old['email']])) > 0) {
            throw new RuntimeException("$n members are still assigned to this user as musaid. Reassign them first.");
        }
        db_query($link, "DELETE FROM users WHERE id = ?", "i", [$id]);
        $message = ['success', 'User deleted.'];
    } catch (Throwable $e) {
        $message = ['danger', 'Could not delete: ' . $e->getMessage()];
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['save_user'])) {
    try {
        if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Session expired. Please reload the page and try again.');
        }
        $id = (int) ($_POST['user_id'] ?? 0);
        $name = trim((string) ($_POST['username'] ?? ''));
        $mobile = trim((string) ($_POST['mobile'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $roles = array_values(array_intersect(USER_ROLES, (array) ($_POST['roles'] ?? [])));

        if ($name === '' || strlen($name) > 255) throw new RuntimeException('Enter a name (up to 255 characters).');
        if ($mobile !== '' && !is_valid_mobile($mobile)) throw new RuntimeException('Mobile must be 10 digits.');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) throw new RuntimeException('Enter a valid email.');
        if (!$roles) throw new RuntimeException('Select at least one role.');
        if ($count("SELECT COUNT(*) AS n FROM users WHERE email = ? AND id <> ?", "si", [$email, $id]) > 0) {
            throw new RuntimeException('Another user already has this email.');
        }
        $roleStr = implode(',', $roles);

        if ($id === 0) {
            db_query($link, "INSERT INTO users (username, mobile, email, role) VALUES (?, ?, ?, ?)", "ssss", [$name, $mobile, $email, $roleStr]);
            $message = ['success', 'User added.'];
        } else {
            $old = mysqli_fetch_assoc(db_query($link, "SELECT email, role FROM users WHERE id = ?", "i", [$id]));
            if (!$old) throw new RuntimeException('User not found.');
            $dropped = array_diff(array_filter(explode(',', (string) $old['role'])), $roles);

            if (strcasecmp($old['email'], $_SESSION['email'] ?? '') === 0 && !in_array('superadmin', $roles, true)) {
                throw new RuntimeException('You cannot remove your own superadmin role.');
            }
            // Members are linked to musaids (fmb_musaid by user id, musaid by email): do not orphan them.
            if (in_array('fmb_musaid', $dropped, true) && ($n = $count("SELECT COUNT(*) AS n FROM thalilist WHERE fmb_musaid = ?", "s", [(string) $id])) > 0) {
                throw new RuntimeException("Cannot remove fmb_musaid: $n members are still assigned to this user.");
            }
            if (in_array('musaid', $dropped, true) && ($n = $count("SELECT COUNT(*) AS n FROM thalilist WHERE musaid = ?", "s", [$old['email']])) > 0) {
                throw new RuntimeException("Cannot remove musaid: $n members are still assigned to this user.");
            }

            $link->begin_transaction();
            try {
                db_query($link, "UPDATE users SET username = ?, mobile = ?, email = ?, role = ? WHERE id = ?", "ssssi", [$name, $mobile, $email, $roleStr, $id]);
                if (strcasecmp($old['email'], $email) !== 0) {
                    db_query($link, "UPDATE thalilist SET musaid = ? WHERE musaid = ?", "ss", [$email, $old['email']]); // keep the link
                }
                $link->commit();
            } catch (Throwable $e) {
                $link->rollback();
                throw $e;
            }
            $message = ['success', 'User updated.'];
        }
    } catch (Throwable $e) {
        $message = ['danger', 'Could not save: ' . $e->getMessage()];
    }
}

$users = db_query($link, "SELECT id, username, mobile, email, role FROM users ORDER BY id DESC");
?>

<div class="card">
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <h2 class="mb-0">User Management</h2>
            <button type="button" class="btn btn-light" data-user-modal data-bs-toggle="modal" data-bs-target="#user-modal">
                <i class="bi bi-person-plus me-1"></i>Add User
            </button>
        </div>
        <?php if ($message) { ?>
            <div class="alert alert-<?php echo e($message[0]); ?>" role="alert"><?php echo e($message[1]); ?></div>
        <?php } ?>
        <div class="table-responsive">
            <table class="table table-striped table-hover display">
                <thead>
                    <tr><th>ID</th><th>Name</th><th>Mobile</th><th>Email</th><th>Roles</th><th>Action</th></tr>
                </thead>
                <tbody>
                    <?php while ($u = mysqli_fetch_assoc($users)) { ?>
                        <tr>
                            <td><?php echo (int) $u['id']; ?></td>
                            <td><?php echo e($u['username']); ?></td>
                            <td><?php echo e($u['mobile']); ?></td>
                            <td><?php echo e($u['email']); ?></td>
                            <td><?php foreach (array_filter(explode(',', (string) $u['role'])) as $r) { ?><span class="badge bg-secondary me-1"><?php echo e($r); ?></span><?php } ?></td>
                            <td>
                                <button type="button" class="btn btn-light btn-sm" data-user-modal data-bs-toggle="modal" data-bs-target="#user-modal"
                                    data-id="<?php echo (int) $u['id']; ?>" data-name="<?php echo e($u['username']); ?>"
                                    data-mobile="<?php echo e($u['mobile']); ?>" data-email="<?php echo e($u['email']); ?>"
                                    data-roles="<?php echo e($u['role']); ?>"><i class="bi bi-pencil"></i></button>
                                <form method="post" class="d-inline" onsubmit="return confirm('Delete this user? This cannot be undone.');">
                                    <input type="hidden" name="csrf" value="<?php echo e($_SESSION['csrf']); ?>">
                                    <input type="hidden" name="user_id" value="<?php echo (int) $u['id']; ?>">
                                    <button type="submit" name="delete_user" value="1" class="btn btn-light btn-sm"><i class="bi bi-trash"></i></button>
                                </form>
                            </td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="modal fade" id="user-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" id="user-form" class="modal-content" autocomplete="off">
            <div class="modal-header">
                <h5 class="modal-title" id="user-modal-title">Add User</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf" value="<?php echo e($_SESSION['csrf']); ?>">
                <input type="hidden" name="user_id" id="f-id" value="0">
                <div class="mb-3"><label class="form-label" for="f-name">Name</label>
                    <input class="form-control" name="username" id="f-name" required maxlength="255"></div>
                <div class="mb-3"><label class="form-label" for="f-mobile">Mobile (10 digits)</label>
                    <input class="form-control" name="mobile" id="f-mobile" pattern="[0-9]{10}" maxlength="10"></div>
                <div class="mb-3"><label class="form-label" for="f-email">Email</label>
                    <input class="form-control" type="email" name="email" id="f-email" required maxlength="100"></div>
                <div class="mb-1"><span class="form-label d-block">Roles (one or more)</span>
                    <?php foreach (USER_ROLES as $r) { ?>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="checkbox" name="roles[]" value="<?php echo e($r); ?>" id="role-<?php echo e($r); ?>">
                            <label class="form-check-label" for="role-<?php echo e($r); ?>"><?php echo e($r); ?></label>
                        </div>
                    <?php } ?>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" name="save_user" value="1" class="btn btn-light">Save</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-user-modal]');
    if (!btn) return;
    var f = document.getElementById('user-form');
    f.reset();
    var isEdit = btn.hasAttribute('data-id');
    document.getElementById('user-modal-title').textContent = isEdit ? 'Edit User' : 'Add User';
    document.getElementById('f-id').value = isEdit ? btn.dataset.id : 0;
    document.getElementById('f-name').value = btn.dataset.name || '';
    document.getElementById('f-mobile').value = btn.dataset.mobile || '';
    document.getElementById('f-email').value = btn.dataset.email || '';
    var roles = (btn.dataset.roles || '').split(',');
    f.querySelectorAll('input[name="roles[]"]').forEach(function (c) { c.checked = roles.indexOf(c.value) !== -1; });
});
</script>

<?php include('footer.php'); ?>