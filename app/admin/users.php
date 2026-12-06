<?php
session_start();
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/functions.php';

requireRole('admin');

$flash = consumeFlash();
$flashType = consumeFlashType();
$postFlashType = 'success';
$validRoles = ['admin', 'manager', 'user'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'create_user') {
            $name = postStr('name', 150); $email = postStr('email', 150); $contact = postStr('contact_no', 20);
            $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
            $role = in_array($_POST['role'] ?? '', $validRoles, true) ? $_POST['role'] : 'user';

            $normalizedContact = $contact === '' ? null : normalizePhMobile($contact);
            $emailCheck = $pdo->prepare('SELECT 1 FROM users WHERE email = ? LIMIT 1');
            $emailCheck->execute([$email]);
            $emailExists = (bool)$emailCheck->fetchColumn();
            $nameCheck = $pdo->prepare('SELECT 1 FROM users WHERE LOWER(name) = LOWER(?) LIMIT 1');
            $nameCheck->execute([$name]);
            $nameExists = (bool)$nameCheck->fetchColumn();
            if ($name === '' || $email === '' || $password === '') {
                $postFlashType = 'error';
                $flash = 'Name, email, and password are required.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $postFlashType = 'error';
                $flash = 'Enter a valid email address.';
            } elseif ($emailExists) {
                $postFlashType = 'error';
                $flash = 'That email address is already assigned to an account.';
            } elseif ($nameExists) {
                $postFlashType = 'error';
                $flash = 'That name is already assigned to an account.';
            } elseif ($contact !== '' && $normalizedContact === null) {
                $postFlashType = 'error';
                $flash = 'Enter a valid PH mobile number (09171234567 or +639171234567).';
            } elseif (($passwordError = passwordPolicyError($password)) !== null) {
                $postFlashType = 'error';
                $flash = $passwordError;
            } else {
                if ($normalizedContact !== null) {
                    $phoneCheck = $pdo->prepare('SELECT contact_no FROM users WHERE contact_no IS NOT NULL');
                    $phoneCheck->execute();
                    $existing = $phoneCheck->fetchAll(PDO::FETCH_COLUMN);
                    foreach ($existing as $existingPhone) {
                        if (normalizePhMobile((string)$existingPhone) === $normalizedContact) {
                            $postFlashType = 'error'; $flash = 'That phone number is already assigned to an account.'; break;
                        }
                    }
                }
                if ($postFlashType === 'error') { /* validation message is shown after redirect */ }
                else {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("INSERT INTO users (name, email, password, role, contact_no, is_verified) VALUES (?, ?, ?, ?, ?, 1)");
                $stmt->execute([$name, $email, $hash, $role, $normalizedContact]);
$newId = (int)$pdo->lastInsertId();
logActivity($pdo, $_SESSION['user_id'], $_SESSION['email'], 'user_created', 'success',
    "Created account #$newId ($email) as $role", 'users');
                $flash = "Account created for $name.";
                }
            }
        }

        if ($action === 'update_role') {
            $userId = (int)($_POST['user_id'] ?? 0);
            $role = $_POST['role'] ?? '';
            if (!in_array($role, $validRoles, true))              { $postFlashType = 'error'; $flash = 'Invalid role.'; }
elseif ($userId === (int)$_SESSION['user_id'])        { $postFlashType = 'error'; $flash = "You can't change your own role."; }
else {
   $pdo->prepare("UPDATE users SET role = ? WHERE id = ?")->execute([$role, $userId]);
logActivity($pdo, $_SESSION['user_id'], $_SESSION['email'], 'role_changed', 'success',
    "Changed user #$userId role to $role", 'users');
    $flash = 'Role updated.';
}}

        if ($action === 'toggle_active') {
            $userId = (int)($_POST['user_id'] ?? 0);
            $newState = (int)($_POST['new_state'] ?? 0);
            if ($userId === (int)$_SESSION['user_id'] || !in_array($newState, [0, 1], true)) throw new RuntimeException('Invalid account state change.');
            $pdo->prepare("UPDATE users SET archived_at = ?, is_verified = CASE WHEN ? = 1 THEN 1 ELSE is_verified END WHERE id = ? AND role IN ('manager','user')")
                ->execute([$newState ? null : date('Y-m-d H:i:s'), $newState, $userId]);
            $flash = $newState ? 'Account activated.' : 'Account deactivated.';
            logActivity($pdo, $_SESSION['user_id'], $_SESSION['email'], 'user_status_changed', 'success',
    ($newState ? 'Activated' : 'Deactivated') . " user #$userId via archived_at", 'users');
        }

        if ($action === 'reset_password') {
            $userId = (int)($_POST['user_id'] ?? 0);
            $target = $pdo->prepare("SELECT id, name, email, role, contact_no FROM users WHERE id = ? AND role IN ('manager','user')");
            $target->execute([$userId]);
            $account = $target->fetch(PDO::FETCH_ASSOC);
            if (!$account) throw new RuntimeException('Manager or responder account not found.');
            $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789'; $plain = '';
            $size = strlen($alphabet); $limit = intdiv(256, $size) * $size;
            while (strlen($plain) < 14) foreach (str_split(random_bytes(24)) as $byte) { $v = ord($byte); if ($v < $limit) $plain .= $alphabet[$v % $size]; if (strlen($plain) === 14) break; }
            $pdo->prepare('UPDATE users SET password = ?, must_change_password = 1 WHERE id = ?')
                ->execute([password_hash($plain, PASSWORD_DEFAULT), $userId]);
            $_SESSION['admin_reset_secret'] = ['name' => $account['name'], 'email' => $account['email'], 'role' => $account['role'] === 'manager' ? 'Manager (Dispatcher)' : 'Responder', 'phone' => $account['contact_no'], 'password' => $plain];
            logActivity($pdo, $_SESSION['user_id'], $_SESSION['email'], 'password_reset', 'success', "Reset password for user #$userId", 'users');
            $flash = 'Password reset. Copy or export it now; it will be shown only until dismissed.';
        }

        if ($action === 'clear_reset') { unset($_SESSION['admin_reset_secret']); $flash = 'Temporary password cleared from this session.'; }

        // ---- Archive (replaces Delete) ----
        if ($action === 'archive_user') {
            $userId = (int)($_POST['user_id'] ?? 0);
            if ($userId === (int)$_SESSION['user_id']) {
                $postFlashType = 'error';
                $flash = "You can't archive your own account while logged in.";
            } else {
                $pdo->beginTransaction();
                $targetStmt = $pdo->prepare("SELECT id, team_id FROM users WHERE id = ? AND archived_at IS NULL FOR UPDATE");
                $targetStmt->execute([$userId]);
                $targetUser = $targetStmt->fetch(PDO::FETCH_ASSOC);
                if (!$targetUser) {
                    $pdo->rollBack();
                    $postFlashType = 'error';
                    $flash = 'User not found or already archived.';
                } else {
                    $ledTeams = $pdo->prepare("SELECT id FROM teams WHERE leader_id = ? AND archived_at IS NULL FOR UPDATE");
                    $ledTeams->execute([$userId]);
                    if ($ledTeams->fetchColumn()) {
                        $pdo->rollBack();
                        $postFlashType = 'error';
                        $flash = 'This user leads an active team. Reassign the team leader before archiving the account.';
                    } else {
                        $teamId = (int)($targetUser['team_id'] ?? 0);
                        if ($teamId > 0) {
                            $teamLock = $pdo->prepare("SELECT id FROM teams WHERE id = ? FOR UPDATE");
                            $teamLock->execute([$teamId]);
                        }
                        $unitLocks = $pdo->prepare("SELECT id FROM ptv_units WHERE responder_id = ? FOR UPDATE");
                        $unitLocks->execute([$userId]);
                        $unitLocks->fetchAll(PDO::FETCH_COLUMN);

                        $teamClause = $teamId > 0 ? 'd.team_id = ? OR ' : '';
                        $activeSql = "SELECT d.id FROM dispatch d LEFT JOIN ptv_units u ON u.id = d.unit_id
                                      WHERE d.status IN ('assigned','en_route','on_site','returning')
                                        AND ($teamClause u.responder_id = ?) FOR UPDATE";
                        $active = $pdo->prepare($activeSql);
                        $active->execute($teamId > 0 ? [$teamId, $userId] : [$userId]);
                        if ($active->fetchColumn()) {
                            $pdo->rollBack();
                            $postFlashType = 'error';
                            $flash = 'This user is assigned to an active dispatch. Complete or reassign it before archiving the account.';
                        } else {
                            $pdo->prepare("UPDATE users SET archived_at = NOW(), team_id = NULL WHERE id = ?")->execute([$userId]);
                            $pdo->prepare("UPDATE ptv_units SET responder_id = NULL WHERE responder_id = ?")->execute([$userId]);
                            $pdo->commit();
                            if (function_exists('logActivity')) {
                                logActivity($pdo, $_SESSION['user_id'], $_SESSION['email'], 'user_archived', 'success',
                                    "Archived user #$userId", 'users');
                            }
                            $flash = 'Account archived and detached from its team and units.';
                        }
                    }
                }
            }
        }

        if ($action === 'restore_user') {
            $userId = (int)($_POST['user_id'] ?? 0);
            $pdo->prepare("UPDATE users SET archived_at = NULL, is_verified = CASE WHEN role IN ('manager','user') THEN 1 ELSE is_verified END WHERE id = ?")->execute([$userId]);
            if (function_exists('logActivity')) {
                logActivity($pdo, $_SESSION['user_id'], $_SESSION['email'], 'user_restored', 'success',
    "Restored user #$userId", 'users');
            }
            $flash = 'Account restored.';
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('HopeLine user management error: ' . $e->getMessage());
        $postFlashType = 'error';
        $flash = 'Action failed. Check that the account details are valid and try again.';
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    redirectAfterPost('users.php', $flash ?: 'No user action was completed.', $postFlashType);
}

if (isset($_GET['export_reset']) && !empty($_SESSION['admin_reset_secret'])) {
    $r = $_SESSION['admin_reset_secret'];
    header('Cache-Control: no-store');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="hopeline-account-reset.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['role', 'name', 'login_email', 'password', 'phone']);
    fputcsv($out, [$r['role'], $r['name'], $r['email'], $r['password'], $r['phone']]);
    fclose($out); exit;
}

$roleFilter = $_GET['role'] ?? '';
$search = $_GET['q'] ?? '';
$view = ($_GET['view'] ?? '') === 'archived' ? 'archived' : 'active';

$where = $view === 'archived' ? "WHERE archived_at IS NOT NULL" : "WHERE archived_at IS NULL";
$params = [];
if ($roleFilter !== '') { $where .= " AND role = ?"; $params[] = $roleFilter; }
if ($search !== '') { $where .= " AND (name LIKE ? OR email LIKE ?)"; $params[] = "%$search%"; $params[] = "%$search%"; }

$stmt = $pdo->prepare("SELECT id, name, email, role, contact_no, is_verified, archived_at, created_at FROM users $where ORDER BY created_at DESC");
$stmt->execute($params);
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (!empty($_SESSION['admin_reset_secret'])) header('Cache-Control: no-store, no-cache, must-revalidate');

$archivedCount = $pdo->query("SELECT COUNT(*) FROM users WHERE archived_at IS NOT NULL")->fetchColumn();

$unreadAlerts = 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>User Management — HopeLine</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/app.css">
</head>
<body>

<?php require_once __DIR__ . '/../../assets/layouts/admin/admin_sidebar.php'; ?>

<main class="main">
    <div class="page-head">
        <div><h1>User Management</h1><p><?php echo count($users); ?> account(s)</p></div>
        <button class="btn-primary" onclick="document.getElementById('createModal').classList.add('show')">+ Create Account</button>
    </div>

    <?php if ($flash): ?><div class="<?php echo $flashType === 'error' ? 'alert-banner alert-error' : 'flash'; ?>"><?php echo htmlspecialchars($flash); ?></div><?php endif; ?>

    <?php if (!empty($_SESSION['admin_reset_secret'])): $reset = $_SESSION['admin_reset_secret']; ?>
        <section class="card" style="margin-bottom:18px;">
            <h2>One-time password for <?php echo htmlspecialchars($reset['name'], ENT_QUOTES, 'UTF-8'); ?></h2>
            <p>Login email: <strong><?php echo htmlspecialchars($reset['email'], ENT_QUOTES, 'UTF-8'); ?></strong></p>
            <label for="resetPasswordValue">Temporary password</label>
            <input id="resetPasswordValue" type="password" readonly value="<?php echo htmlspecialchars($reset['password'], ENT_QUOTES, 'UTF-8'); ?>">
            <button type="button" class="btn-mini" id="showResetPassword">Show</button>
            <button type="button" class="btn-mini" id="copyResetPassword">Copy</button>
            <a class="btn-mini" href="?view=<?php echo htmlspecialchars($view, ENT_QUOTES, 'UTF-8'); ?>&amp;export_reset=1">Export CSV</a>
            <form method="POST" style="display:inline"><input type="hidden" name="action" value="clear_reset"><button class="btn-mini" type="submit">Dismiss</button></form>
            <p class="safe-note">This password is shown only once. Give it to the account owner safely.</p>
        </section>
        <script>
        document.getElementById('showResetPassword').addEventListener('click', function () { var p = document.getElementById('resetPasswordValue'); p.type = p.type === 'password' ? 'text' : 'password'; });
        document.getElementById('copyResetPassword').addEventListener('click', function () { var p = document.getElementById('resetPasswordValue'); if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(p.value).catch(function () { p.type = 'text'; p.select(); document.execCommand('copy'); }); else { p.type = 'text'; p.select(); document.execCommand('copy'); } });
        </script>
    <?php endif; ?>

    <div class="tabs">
        <a href="?view=active<?php echo $roleFilter ? '&role='.urlencode($roleFilter) : ''; ?><?php echo $search ? '&q='.urlencode($search) : ''; ?>" class="tab <?php echo $view === 'active' ? 'active' : ''; ?>" style="text-decoration:none;">Active</a>
        <a href="?view=archived<?php echo $roleFilter ? '&role='.urlencode($roleFilter) : ''; ?><?php echo $search ? '&q='.urlencode($search) : ''; ?>" class="tab <?php echo $view === 'archived' ? 'active' : ''; ?>" style="text-decoration:none;">Archived (<?php echo $archivedCount; ?>)</a>
    </div>

    <form method="GET" class="toolbar">
        <input type="hidden" name="view" value="<?php echo $view; ?>">
        <input type="text" name="q" placeholder="Search name or email..." value="<?php echo htmlspecialchars($search); ?>">
        <select name="role" onchange="this.form.submit()">
            <option value="">All Roles</option>
            <option value="admin" <?php echo $roleFilter === 'admin' ? 'selected' : ''; ?>>Admin</option>
            <option value="manager" <?php echo $roleFilter === 'manager' ? 'selected' : ''; ?>>Manager (Dispatcher)</option>
            <option value="user" <?php echo $roleFilter === 'user' ? 'selected' : ''; ?>>Responder</option>
        </select>
        <button type="submit" class="btn-primary" style="padding:8px 16px;">Filter</button>
    </form>

    <?php if (empty($users)): ?>
        <div class="empty-state"><?php echo $view === 'archived' ? 'No archived accounts.' : 'No accounts match these filters.'; ?></div>
    <?php else: ?>
    <table>
        <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Contact</th><th>Status</th><th><?php echo $view === 'archived' ? 'Archived' : 'Created'; ?></th><th>Actions</th></tr></thead>
        <tbody>
            <?php foreach ($users as $u): ?>
            <tr>
                <td><?php echo htmlspecialchars($u['name']); ?></td>
                <td><?php echo htmlspecialchars($u['email']); ?></td>
                <td>
                    <?php if ($view === 'active'): ?>
                    <form method="POST" style="display:inline-flex; gap:6px; align-items:center;">
                        <input type="hidden" name="action" value="update_role">
                        <input type="hidden" name="user_id" value="<?php echo $u['id']; ?>">
                        <select name="role" class="role-select" onchange="this.form.submit()">
                            <option value="admin" <?php echo $u['role']==='admin'?'selected':''; ?>>Admin</option>
                            <option value="manager" <?php echo $u['role']==='manager'?'selected':''; ?>>Manager (Dispatcher)</option>
                            <option value="user" <?php echo $u['role']==='user'?'selected':''; ?>>Responder</option>
                        </select>
                    </form>
                    <?php else: ?>
                        <span class="role-badge role-<?php echo $u['role']; ?>"><?php echo ucfirst($u['role']); ?></span>
                    <?php endif; ?>
                </td>
                <td><?php echo htmlspecialchars($u['contact_no'] ?: '—'); ?></td>
                <?php $accountActive = (int)$u['is_verified'] === 1 && $u['archived_at'] === null; ?>
                <td><span class="status-badge <?php echo $accountActive ? 'status-active' : 'status-inactive'; ?>"><?php echo $accountActive ? 'Active' : 'Inactive'; ?></span></td>
                <td><?php echo date('M j, Y', strtotime($view === 'archived' ? $u['archived_at'] : $u['created_at'])); ?></td>
                <td class="row-actions">
                    <?php if ($view === 'active'): ?>
                        <?php if (in_array($u['role'], ['manager', 'user'], true)): ?>
                        <form method="POST" style="display:inline;">
                            <input type="hidden" name="action" value="toggle_active"><input type="hidden" name="user_id" value="<?php echo (int)$u['id']; ?>"><input type="hidden" name="new_state" value="<?php echo $accountActive ? 0 : 1; ?>">
                            <button type="submit" class="btn-mini <?php echo $accountActive ? 'btn-deactivate' : 'btn-activate'; ?>"><?php echo $accountActive ? 'Deactivate' : 'Activate'; ?></button>
                        </form>
                        <form method="POST" style="display:inline;"><input type="hidden" name="action" value="reset_password"><input type="hidden" name="user_id" value="<?php echo (int)$u['id']; ?>"><button type="submit" class="btn-mini">Reset password</button></form>
                        <?php endif; ?>
                        <?php if ((int)$u['id'] !== (int)$_SESSION['user_id']): ?>
                        <form method="POST" style="display:inline;" onsubmit="return confirm('Archive this account? They will no longer be able to log in, but their history stays intact.');">
                            <input type="hidden" name="action" value="archive_user">
                            <input type="hidden" name="user_id" value="<?php echo $u['id']; ?>">
                            <button type="submit" class="btn-mini btn-deactivate">Archive</button>
                        </form>
                        <?php endif; ?>
                    <?php else: ?>
                        <form method="POST" style="display:inline;">
                            <input type="hidden" name="action" value="restore_user">
                            <input type="hidden" name="user_id" value="<?php echo $u['id']; ?>">
                            <button type="submit" class="btn-mini btn-activate">Activate</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</main>

<div class="modal-overlay" id="createModal">
    <div class="modal">
        <h3>Create New Account</h3>
        <form method="POST">
            <input type="hidden" name="action" value="create_user">
            <div class="field"><label>Full Name</label><input type="text" name="name" required></div>
            <div class="field"><label>Email</label><input type="email" name="email" required></div>
            <div class="field"><label>Password</label><input type="password" name="password" minlength="12" autocomplete="new-password" required><small>At least 12 characters, including uppercase, lowercase, number, and symbol.</small></div>
            <div class="field"><label>Contact Number</label><input type="text" name="contact_no"></div>
            <div class="field">
                <label>Role</label>
                <select name="role">
                    <option value="user">Responder</option>
                    <option value="manager">Manager</option>
                    <option value="admin">LDRRMO Admin</option>
                </select>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="document.getElementById('createModal').classList.remove('show')">Cancel</button>
                <button type="submit" class="btn-primary">Create Account</button>
            </div>
        </form>
    </div>
</div>

</body>
</html>
