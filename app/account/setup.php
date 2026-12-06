<?php
require_once __DIR__ . '/../../config/config.php';
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$adminStateCheck = $pdo->prepare('SELECT 1 FROM users WHERE role = ? LIMIT 1');
$adminStateCheck->execute(['admin']);
$adminState = $adminStateCheck->fetchColumn();
$setupStateCheck = $pdo->prepare('SELECT 1 FROM settings WHERE setting_key = ? LIMIT 1');
$setupStateCheck->execute(['setup_completed']);
$setupState = $setupStateCheck->fetchColumn();
$isSetupExport = isset($_GET['export']) && !empty($_SESSION['setup_export']);
if (($adminState || $setupState) && !$isSetupExport) {
    unset($_SESSION['setup_export']);
    header('Location: ' . BASE_URL . '/index.php', true, 303);
    exit;
}

require_once __DIR__ . '/../../config/functions.php';
require_once __DIR__ . '/../../includes/activity-logger.php';

function setupLocked(PDO $pdo): bool {
    $adminCheck = $pdo->prepare("SELECT 1 FROM users WHERE role = ? LIMIT 1");
    $adminCheck->execute(['admin']);
    $admin = $adminCheck->fetchColumn();
    $doneCheck = $pdo->prepare('SELECT 1 FROM settings WHERE setting_key = ? LIMIT 1');
    $doneCheck->execute(['setup_completed']);
    $done = $doneCheck->fetchColumn();
    return (bool)$admin || (bool)$done;
}

function setupPhone(string $value): ?string {
    $value = preg_replace('/[\s()-]/', '', trim($value));
    if (preg_match('/^09[0-9]{9}$/', $value)) return '+63' . substr($value, 1);
    if (preg_match('/^\+639[0-9]{9}$/', $value)) return $value;
    return null;
}

function setupPassword(): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
    $password = '';
    $size = strlen($alphabet);
    $limit = intdiv(256, $size) * $size;
    while (strlen($password) < 10) {
        foreach (str_split(random_bytes(16)) as $byte) {
            $value = ord($byte);
            if ($value < $limit) $password .= $alphabet[$value % $size];
            if (strlen($password) === 10) break;
        }
    }
    return $password;
}

function setupFail(string $message, int $status = 422): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $message]);
    exit;
}

if (isset($_GET['export'])) {
    if (empty($_SESSION['setup_export']) || !is_array($_SESSION['setup_export'])) {
        header('Location: ' . BASE_URL . '/index.php', true, 303);
        exit;
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="hopeline-accounts.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['role', 'name', 'login_email', 'password', 'phone']);
    foreach ($_SESSION['setup_export'] as $row) fputcsv($out, [$row['role'], $row['name'], $row['login_email'], $row['password'], $row['phone']]);
    fclose($out);
    exit;
}

if (setupLocked($pdo)) {
    unset($_SESSION['setup_export']);
    header('Location: ' . BASE_URL . '/index.php', true, 303);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = postStr('action', 40);
    if ($action === 'clear_success') {
        unset($_SESSION['setup_export']);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true]);
        exit;
    }
    if ($action === 'verify_key') {
        $expected = getenv('HOPELINE_SETUP_KEY');
        $provided = is_string($_POST['setup_key'] ?? null) ? $_POST['setup_key'] : '';
        if ($expected === false || $expected === '' || !hash_equals($expected, $provided)) setupFail('The setup key is incorrect or not configured.', 403);
        $_SESSION['setup_key_verified'] = true;
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true]);
        exit;
    }
    if ($action === 'generate_passwords') {
        if (empty($_SESSION['setup_key_verified'])) setupFail('Verify the setup key before continuing.', 403);
        $managerCount = filter_var($_POST['manager_count'] ?? null, FILTER_VALIDATE_INT);
        $responderCount = filter_var($_POST['responder_count'] ?? null, FILTER_VALIDATE_INT);
        if ($managerCount === false || $managerCount < 0 || $managerCount > 7 || $responderCount === false || $responderCount < 0 || $responderCount > 15) setupFail('Manager or responder count is outside the allowed range.');
        header('Content-Type: application/json; charset=utf-8');
        $managerPasswords = []; $responderPasswords = [];
        for ($i = 0; $i < $managerCount; $i++) $managerPasswords[] = setupPassword();
        for ($i = 0; $i < $responderCount; $i++) $responderPasswords[] = setupPassword();
        echo json_encode(['ok' => true, 'managers' => $managerPasswords, 'responders' => $responderPasswords]);
        exit;
    }
    if ($action === 'create') {
        if (empty($_SESSION['setup_key_verified'])) setupFail('Verify the setup key before continuing.', 403);
        $adminEmail = strtolower(postStr('admin_email', 150));
        $adminPhone = setupPhone(postStr('admin_phone', 30));
        $adminPassword = is_string($_POST['admin_password'] ?? null) ? $_POST['admin_password'] : '';
        $adminConfirm = is_string($_POST['admin_confirm'] ?? null) ? $_POST['admin_confirm'] : '';
        $managers = $_POST['managers'] ?? [];
        $responders = $_POST['responders'] ?? [];
        $managerCount = is_array($managers) ? count($managers) : -1;
        $responderCount = is_array($responders) ? count($responders) : -1;
        if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) setupFail('Enter a valid admin email.');
        if ($adminPhone === null) setupFail('Enter a valid PH mobile number for the admin.');
        if (strlen($adminPassword) < 8 || !preg_match('/[A-Za-z]/', $adminPassword) || !preg_match('/[0-9]/', $adminPassword)) setupFail('Admin password must be at least 8 characters and include letters and numbers.');
        if ($adminPassword !== $adminConfirm) setupFail('Admin passwords do not match.');
        if ($managerCount < 0 || $managerCount > 7 || $responderCount < 0 || $responderCount > 15) setupFail('Manager or responder count is outside the allowed range.');
        if (!array_is_list($managers) || !array_is_list($responders)) setupFail('Account list is invalid. Refresh and try again.');

        $phones = [$adminPhone];
        foreach ([['rows' => $managers, 'count' => 7, 'kind' => 'manager'], ['rows' => $responders, 'count' => 15, 'kind' => 'responder']] as $set) {
            foreach ($set['rows'] as $i => $row) {
                if (!is_array($row) || (int)($row['number'] ?? 0) !== $i + 1 || $i >= $set['count']) setupFail('Account list is invalid. Refresh and try again.');
                $phone = setupPhone(is_string($row['phone'] ?? null) ? $row['phone'] : '');
                if ($phone === null) setupFail('Enter a valid phone number for ' . ucfirst($set['kind']) . ($i + 1) . '.');
                if (in_array($phone, $phones, true)) setupFail('Phone numbers must be unique across all accounts.');
                $phones[] = $phone;
            }
        }

        $managerEmails = [];
        for ($i = 1; $i <= $managerCount; $i++) $managerEmails[] = 'manager' . $i . '@hopeline.local';
        $responderEmails = [];
        for ($i = 1; $i <= $responderCount; $i++) $responderEmails[] = 'responder' . $i . '@hopeline.local';
        $allEmails = array_merge([$adminEmail], $managerEmails, $responderEmails);
        if (count(array_unique($allEmails)) !== count($allEmails)) setupFail('The chosen admin email conflicts with a generated login email.');

        $plannedNames = ['admin'];
        for ($i = 1; $i <= $managerCount; $i++) $plannedNames[] = 'manager' . $i;
        for ($i = 1; $i <= $responderCount; $i++) $plannedNames[] = 'responder' . $i;
        $nameCheck = $pdo->prepare('SELECT LOWER(name) FROM users');
        $nameCheck->execute();
        $existingNames = $nameCheck->fetchAll(PDO::FETCH_COLUMN);
        foreach ($existingNames as $existingName) if (in_array(mb_strtolower((string)$existingName, 'UTF-8'), $plannedNames, true)) setupFail('A generated account name already exists. Resolve the name conflict before setup.');
        if ($responderCount > 0) {
            $plannedTeams = [];
            for ($i = 1; $i <= $responderCount; $i++) $plannedTeams[] = 'team ' . $i;
            $teamCheck = $pdo->prepare('SELECT LOWER(name) FROM teams');
            $teamCheck->execute();
            $existingTeams = $teamCheck->fetchAll(PDO::FETCH_COLUMN);
            foreach ($existingTeams as $existingTeam) if (in_array(mb_strtolower((string)$existingTeam, 'UTF-8'), $plannedTeams, true)) setupFail('A generated team name already exists. Resolve the name conflict before setup.');
        }

        $mgrPasswords = $_POST['manager_passwords'] ?? [];
        $respPasswords = $_POST['responder_passwords'] ?? [];
        if (!is_array($mgrPasswords) || !array_is_list($mgrPasswords) || count($mgrPasswords) !== $managerCount || !is_array($respPasswords) || !array_is_list($respPasswords) || count($respPasswords) !== $responderCount) setupFail('Generated account passwords are missing. Go back and review again.');
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
        foreach (array_merge($mgrPasswords, $respPasswords) as $plain) {
            if (!is_string($plain) || strlen($plain) !== 10 || strspn($plain, $alphabet) !== 10) setupFail('Generated account password is invalid. Go back and review again.');
        }
        $export = [['role' => 'admin', 'name' => 'Admin', 'login_email' => $adminEmail, 'password' => $adminPassword, 'phone' => $adminPhone]];
        for ($i = 1; $i <= $managerCount; $i++) $export[] = ['role' => 'Manager (Dispatcher)', 'name' => 'Manager' . $i, 'login_email' => 'manager' . $i . '@hopeline.local', 'password' => $mgrPasswords[$i - 1], 'phone' => setupPhone((string)$managers[$i - 1]['phone'])];
        for ($i = 1; $i <= $responderCount; $i++) $export[] = ['role' => 'Responder', 'name' => 'Responder' . $i, 'login_email' => 'responder' . $i . '@hopeline.local', 'password' => $respPasswords[$i - 1], 'phone' => setupPhone((string)$responders[$i - 1]['phone'])];

        $checkEmails = $pdo->prepare('SELECT email FROM users WHERE email IN (' . implode(',', array_fill(0, count($allEmails), '?')) . ')');
        $checkEmails->execute($allEmails);
        if ($checkEmails->fetchColumn()) setupFail('A generated login email or admin email already exists. Choose a different admin email or resolve the generated account conflict.');
        $phoneCheck = $pdo->prepare('SELECT contact_no FROM users WHERE contact_no IS NOT NULL');
        $phoneCheck->execute();
        $existingPhones = $phoneCheck->fetchAll(PDO::FETCH_COLUMN);
        foreach ($existingPhones as $existingPhone) {
            $normalizedExisting = setupPhone((string)$existingPhone);
            if ($normalizedExisting !== null && in_array($normalizedExisting, $phones, true)) setupFail('A phone number is already assigned to an existing account.');
        }

        try {
            $pdo->beginTransaction();
            $adminLock = $pdo->prepare('SELECT id FROM users WHERE role = ? FOR UPDATE');
            $adminLock->execute(['admin']);
            $adminLock->fetchAll(PDO::FETCH_COLUMN);
            $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('setup_completed', ?)")->execute([date('Y-m-d H:i:s')]);
            $insert = $pdo->prepare('INSERT INTO users (name, email, password, role, contact_no, is_verified, must_change_password) VALUES (?, ?, ?, ?, ?, 1, ?)');
            $insert->execute(['Admin', $adminEmail, password_hash($adminPassword, PASSWORD_DEFAULT), 'admin', $adminPhone, 0]);
            $adminId = (int)$pdo->lastInsertId();
            $usedPhones = [$adminPhone];
            foreach ([['rows' => $managers, 'passwords' => $mgrPasswords, 'role' => 'manager', 'prefix' => 'Manager', 'emailPrefix' => 'manager'], ['rows' => $responders, 'passwords' => $respPasswords, 'role' => 'user', 'prefix' => 'Responder', 'emailPrefix' => 'responder']] as $group) {
                foreach ($group['rows'] as $idx => $row) {
                    $phone = setupPhone((string)$row['phone']);
                    $email = $group['emailPrefix'] . ($idx + 1) . '@hopeline.local';
                    if (in_array($phone, $usedPhones, true)) throw new RuntimeException('Phone numbers must be unique across all accounts.');
                    $usedPhones[] = $phone;
                    $insert->execute([$group['prefix'] . ($idx + 1), $email, password_hash($group['passwords'][$idx], PASSWORD_DEFAULT), $group['role'], $phone, 1]);
                    if ($group['role'] === 'user') {
                        $uid = (int)$pdo->lastInsertId();
                        $team = $pdo->prepare('INSERT INTO teams (name, description, leader_id) VALUES (?, ?, ?)');
                        $team->execute(['Team ' . ($idx + 1), 'Response crew led by ' . $group['prefix'] . ($idx + 1), $uid]);
                        $pdo->prepare('UPDATE users SET team_id = ? WHERE id = ?')->execute([(int)$pdo->lastInsertId(), $uid]);
                    }
                }
            }
            $log = $pdo->prepare("INSERT INTO user_activity_logs (user_id, email, role, action, module, description, status, ip_address, user_agent) VALUES (?, ?, 'admin', 'initial_setup', 'setup', 'Initial HopeLine setup completed', 'success', ?, ?)");
            $log->execute([$adminId, $adminEmail, logClientIp(), substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255)]);
            $pdo->commit();
            session_regenerate_id(true);
            unset($_SESSION['setup_key_verified']);
            $_SESSION['setup_export'] = $export;
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true]);
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('HopeLine initial setup failed: ' . $e->getMessage());
            if ($e instanceof PDOException && str_contains($e->getMessage(), 'setup_completed')) {
                unset($_SESSION['setup_key_verified']);
                header('Location: ' . BASE_URL . '/index.php', true, 303);
                exit;
            }
            if ($e instanceof PDOException && $e->getCode() === '23000') setupFail('An account email or phone number was claimed during setup. Review the account details and try again.');
            setupFail('Account creation failed and all changes were rolled back. Review the setup details and try again.', 500);
        }
    }
    setupFail('Unknown setup action.', 400);
}

$csrf = csrfToken();
?>
<!doctype html>
<html lang="en" class="setup-document"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Admin Setup | HopeLine</title>
<link rel="stylesheet" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/assets/css/app.css">
<style>
body.setup-body{min-height:100vh;margin:0;background:var(--bg-page);color:var(--macadamia)}.setup-shell{min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;box-sizing:border-box}.setup-card{width:min(760px,100%);background:var(--cool-blue);border:1px solid rgba(var(--border-rgb),.25);border-radius:18px;padding:clamp(22px,5vw,44px);box-shadow:0 16px 50px #0008}.setup-card h1{color:var(--macadamia);font-size:clamp(25px,4vw,36px);margin:0 0 20px}.setup-card p{color:var(--light-grayish)}.welcome{text-align:center}.welcome h1{margin:0 0 28px}.welcome label{text-align:left;width:100%;max-width:380px;margin:0 auto 6px}.welcome input{display:block;width:100%;max-width:380px;margin:0 auto 18px;text-align:left}.setup-error{color:#ffaaa9!important;min-height:1.4em;margin:8px 0}.setup-progress{margin:0 0 28px;color:var(--light-grayish);font-weight:600}.setup-progress progress{display:block;width:100%;height:8px;margin-top:10px;accent-color:var(--burnt-umber)}.setup-step[hidden],.screen[hidden]{display:none}.setup-row{display:grid;grid-template-columns:1fr minmax(220px,1fr);gap:16px;align-items:start;margin:14px 0}.setup-row label{padding-top:12px}.setup-row input{width:100%;box-sizing:border-box}.row-error{grid-column:2;color:#ffaaa9;font-size:13px;margin-top:-12px}.setup-actions{display:flex;justify-content:space-between;gap:12px;margin-top:26px}.review-group{border-top:1px solid rgba(var(--border-rgb),.25);padding:14px 0}.review-row{display:grid;grid-template-columns:1fr 1fr;gap:10px;padding:5px 0;overflow-wrap:anywhere;color:var(--macadamia)}.safe-note{font-size:13px;color:#ffd08a!important}.phone-input{max-width:340px}.setup-card :focus-visible{outline:2px solid var(--burnt-umber);outline-offset:3px}@media(max-width:560px){.setup-shell{padding:14px}.setup-row,.review-row{grid-template-columns:1fr}.row-error{grid-column:1}.setup-actions{flex-wrap:wrap}.setup-actions button{flex:1}}
</style>
<link rel="stylesheet" href="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/assets/css/admin-setup.css">
</head><body class="setup-body"><main class="setup-shell"><section class="setup-card">
<section class="screen welcome" id="welcome"><h1>Start HopeLine Service in LDRRMO</h1><label for="setupKey">Setup key</label><div class="welcome-key-wrap"><input id="setupKey" type="password" autocomplete="off" autofocus aria-describedby="welcomeError"><button class="key-toggle" id="toggleSetupKey" type="button" aria-label="Show setup key" aria-pressed="false"><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg></button></div><p class="setup-error" id="welcomeError" role="alert" aria-live="polite"></p><button class="btn-primary key-submit" id="startBtn" type="button">Start Now</button></section>
<section class="screen" id="wizard" hidden><div class="setup-progress">Step <span id="stepNum">1</span> of 4<progress id="progress" max="4" value="1" aria-label="Setup progress"></progress></div><ol class="step-indicators" aria-label="Setup steps"><li aria-current="step"><span class="step-dot">1</span><span>Admin</span></li><li><span class="step-dot">2</span><span>Managers</span></li><li><span class="step-dot">3</span><span>Responders</span></li><li><span class="step-dot">4</span><span>Review</span></li></ol>
<div class="setup-step" data-step="1"><h1>Admin account</h1><div class="field"><label for="adminName">Name / username</label><input id="adminName" value="Admin" readonly></div><div class="field"><label for="adminEmail">Email</label><input id="adminEmail" type="email" autocomplete="email" aria-describedby="adminEmailError"><div class="field-error" id="adminEmailError" aria-live="polite"></div></div><div class="field"><label for="adminPhone">Phone</label><input id="adminPhone" class="phone-input" type="tel" placeholder="09171234567 or +639171234567" autocomplete="off" aria-describedby="adminPhoneError"><div class="field-error" id="adminPhoneError" aria-live="polite"></div></div><div class="field"><label for="adminPassword">Password</label><div class="password-field"><input id="adminPassword" type="password" autocomplete="new-password" aria-describedby="passwordHint adminPasswordError"><button class="password-toggle" type="button" data-password-target="adminPassword" aria-label="Show admin password" aria-pressed="false">Show</button></div><div class="field-error" id="adminPasswordError" aria-live="polite"></div></div><p class="password-hint" id="passwordHint">Use at least 8 characters, including letters and numbers.</p><div class="field"><label for="adminConfirm">Confirm password</label><div class="password-field"><input id="adminConfirm" type="password" autocomplete="new-password" aria-describedby="adminConfirmError"><button class="password-toggle" type="button" data-password-target="adminConfirm" aria-label="Show confirmation password" aria-pressed="false">Show</button></div><div class="field-error" id="adminConfirmError" aria-live="polite"></div></div><p class="setup-error" id="step1Error" role="alert" aria-live="polite"></p></div>
<div class="setup-step" data-step="2" hidden><h1>Managers (Dispatchers)</h1><div class="field"><label for="managerCount">How many managers?</label><input id="managerCount" type="number" min="0" max="7" value="0" aria-describedby="managerCountHint"></div><p class="count-hint" id="managerCountHint">Choose from 0 to 7 managers.</p><div id="managerRows"></div><p class="setup-error" id="step2Error" role="alert" aria-live="polite"></p></div>
<div class="setup-step" data-step="3" hidden><h1>Responders</h1><div class="field"><label for="responderCount">How many responders?</label><input id="responderCount" type="number" min="0" max="15" value="0" aria-describedby="responderCountHint"></div><p class="count-hint" id="responderCountHint">Choose from 0 to 15 responders.</p><div id="responderRows"></div><p class="setup-error" id="step3Error" role="alert" aria-live="polite"></p></div>
<div class="setup-step" data-step="4" hidden><h1>Review and confirm</h1><div id="review"></div><p class="warning-box">This file contains passwords. Export and store it safely. The passwords are shown only once; delete the file from Downloads after saving it.</p><p class="setup-error" id="step4Error" role="alert" aria-live="polite"></p></div>
<div class="setup-actions" id="wizardActions"><button class="btn-cancel" id="backBtn" type="button">Back</button><button class="btn-primary" id="nextBtn" type="button">Next</button></div></section>
<section class="screen welcome" id="success" hidden><div class="success-mark" aria-hidden="true">✓</div><h1>HopeLine setup complete</h1><p class="success-copy">Your administrator, manager and responder accounts are ready.</p><p class="warning-box">Passwords are shown only once. Export and store the account file safely, then delete it from Downloads.</p><div class="success-actions"><a class="btn-primary" href="?export=1" target="_blank" rel="noopener"><svg class="button-icon" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3v12m-5-5 5 5 5-5M5 17v4h14v-4"/></svg>Export accounts</a><button class="btn-cancel" id="closeSuccess" type="button">Close and continue to login</button></div></section>
</section></main>
<script>window.HOPELINE_SETUP = { csrf: <?php echo json_encode($csrf, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>, loginUrl: <?php echo json_encode(BASE_URL . '/index.php', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?> };</script><script src="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8'); ?>/assets/js/admin-setup.js" defer></script></body></html>
