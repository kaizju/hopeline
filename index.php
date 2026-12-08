<?php
require_once 'config/config.php';   // session_start() happens here
require_once 'config/functions.php';
require_once 'includes/activity-logger.php';

// First-run setup stays available until any admin or setup marker exists.
$adminCheck = $pdo->prepare('SELECT 1 FROM users WHERE role = ? LIMIT 1');
$adminCheck->execute(['admin']);
$adminExists = $adminCheck->fetchColumn();
$setupCheck = $pdo->prepare('SELECT 1 FROM settings WHERE setting_key = ? LIMIT 1');
$setupCheck->execute(['setup_completed']);
$setupDone = $setupCheck->fetchColumn();
if (!$adminExists && !$setupDone) {
    header('Location: ' . BASE_URL . '/app/account/setup.php', true, 303);
    exit;
}

if (isLoggedIn()) {
    if (!empty($_SESSION['must_change_password'])) redirect('/app/account/change-password.php');
    switch ($_SESSION['role']) {
        case 'admin':   redirect('/app/admin/dashboard.php'); break;
        case 'manager': redirect('/app/manager/dashboard.php'); break;
        case 'user':    redirect('/app/responder/dashboard.php'); break;
    }
}

$error = consumeFlash();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    // Five failures for this email or IP within five minutes blocks sign-in.
    $n = $pdo->prepare("SELECT COUNT(*) FROM activity_log
                    WHERE action = 'login' AND status = 'failed'
                    AND (email = ? OR ip_address = ?)
                      AND created_at > NOW() - INTERVAL 5 MINUTE");
$n->execute([$email, $_SERVER['REMOTE_ADDR'] ?? '']);

    if ($n->fetchColumn() >= 5) {
        $error = 'Invalid credentials or email not verified';
    } else {
        $stmt = $pdo->prepare("SELECT id, email, password, role, must_change_password FROM users
                               WHERE email = ? AND is_verified = 1 AND archived_at IS NULL");
        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user && password_verify($password, $user['password'])) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['email']   = $user['email'];
            $_SESSION['role']    = $user['role'];
            $_SESSION['must_change_password'] = (int)$user['must_change_password'];
            $_SESSION['_last'] = time();
$_SESSION['_chk']  = time();

            // Record the session only now, when $user exists
            sessionStart($pdo, (int)$user['id'], $user['email'], $user['role']);
            logActivity($pdo, $user['id'], $user['email'], 'login', 'success');

            if ((int)$user['must_change_password'] === 1) {
                redirectAfterPost(BASE_URL . '/app/account/change-password.php');
            }

            switch ($user['role']) {
                case 'admin':   redirectAfterPost(BASE_URL . '/app/admin/dashboard.php'); break;
                case 'manager': redirectAfterPost(BASE_URL . '/app/manager/dashboard.php'); break;
                case 'user':    redirectAfterPost(BASE_URL . '/app/responder/dashboard.php'); break;
            }
        } else {
            $error = 'Invalid credentials or email not verified';
            logActivity($pdo, null, $email, 'login', 'failed');
        }
    }
    redirectAfterPost(BASE_URL . '/index.php', $error, 'error');
}

renderHeader('Login');
?>

<!-- Same stylesheet as the rest of the app: theme vars, .card, .field, buttons, .alert-error -->
<link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/app.css">
<style>
    .login-wrapper { flex: 1; display: flex; align-items: center; justify-content: center; padding: 20px; overflow-y: auto; }
    .login-card { width: 100%; max-width: 380px; padding: 28px; margin: auto; background: var(--cool-blue); }
    .login-card .brand { justify-content: center; margin-bottom: 6px; }
    .login-card .brand-mark { width: 34px; height: 34px; border-radius: 8px; }
    .login-card .brand-mark svg { width: 19px; height: 19px; }
    .login-card .brand-name { font-size: 20px; }
    .login-card .tagline { text-align: center; color: var(--light-grayish); font-size: 12.5px; margin-bottom: 22px; }
    .login-card input { width: 100%; }
    .login-card button[type="submit"] { width: 100%; justify-content: center; padding: 12px; margin-top: 6px; font-size: 14px; }
</style>

<div class="login-wrapper">
    <div class="card login-card">
        <div class="brand">
            <div class="brand-mark">
                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1-1.1a5.5 5.5 0 0 0-7.8 7.8l1 1.1L12 21l7.8-7.5 1-1.1a5.5 5.5 0 0 0 0-7.8z"/></svg>
            </div>
            <span class="brand-name">HopeLine</span>
        </div>
        <p class="tagline">Sign in to your account</p>

        <?php if ($error): ?>
            <div class="alert-banner alert-error" role="alert"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <form method="POST">
            <div class="field">
                <label for="email">Email</label>
                <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>" autocomplete="username" required autofocus>
            </div>

            <div class="field">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" autocomplete="current-password" required>
            </div>

            <button type="submit">Log in</button>
        </form>
    </div>
</div>

<?php renderFooter(); ?>
