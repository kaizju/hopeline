<?php
/* EXIF GPS -> ['lat','lng','taken'] or null */
function exifGps(string $file): ?array {
    if (!function_exists('exif_read_data')) return null;
    $e = @exif_read_data($file, 'ANY_TAG', true);
    $g = $e['GPS'] ?? null;
    if (!$g || empty($g['GPSLatitude']) || empty($g['GPSLongitude'])) return null;
    $num = function ($v) { $p = explode('/', (string)$v); return (count($p) === 2 && $p[1] != 0) ? $p[0] / $p[1] : (float)$v; };
    $dms = function ($a, $ref) use ($num) {
        $d = $num($a[0]) + $num($a[1]) / 60 + $num($a[2]) / 3600;
        return in_array($ref, ['S', 'W'], true) ? -$d : $d;
    };
    $t  = $e['EXIF']['DateTimeOriginal'] ?? null;
    $dt = $t ? DateTime::createFromFormat('Y:m:d H:i:s', $t) : false;
    return [
        'lat'   => $dms($g['GPSLatitude'],  $g['GPSLatitudeRef']  ?? 'N'),
        'lng'   => $dms($g['GPSLongitude'], $g['GPSLongitudeRef'] ?? 'E'),
        'taken' => $dt ? $dt->format('Y-m-d H:i:s') : null,
    ];
}
function statusLabel($s) {
    $map = [
        'pending'    => 'Pending',
        'dispatched' => 'Dispatched',
        'resolved'   => 'Completed',
        'cancelled'  => 'Cancelled',
    ];
    return $map[$s] ?? ucfirst(str_replace('_', ' ', (string)$s));
}
/* Coordinates -> readable location (OSM Nominatim) */

function reverseGeocode(float $lat, float $lng): ?array {
    ini_set('default_socket_timeout', '4');
    $url = 'https://nominatim.openstreetmap.org/reverse?format=jsonv2&zoom=18&addressdetails=1&lat=' . $lat . '&lon=' . $lng;
    $ctx = stream_context_create(['http' => ['timeout' => 6, 'header' => "User-Agent: HopeLine-LDRRMO/1.0 (you@yourdomain.com)\r\n"]]);
    $raw = @file_get_contents($url, false, $ctx);
    $j = $raw ? json_decode($raw, true) : null;
    if (empty($j['address'])) return null;
    $a = $j['address'];
    $purok = '';
    foreach ($a as $v) {                       // prefer a value that matches your known puroks
        foreach (purokList() as $n) if (is_string($v) && strcasecmp(trim($v), $n) === 0) $purok = $n;
    }
    if ($purok === '') $purok = $a['neighbourhood'] ?? $a['quarter'] ?? $a['hamlet'] ?? '';
    return [
        'barangay' => $a['village'] ?? $a['suburb'] ?? $a['city_district'] ?? '',
        'purok'    => $purok,
        'address'  => mb_substr($j['display_name'] ?? '', 0, 255),
    ];
}

/* Fill + cache geo columns of a clip_reports row (needs id, latitude, longitude) */
function fillGeo(PDO $pdo, array $r): array {
    if (!empty($r['geo_address']) || $r['latitude'] === null || $r['latitude'] === '') return $r;
    $g = reverseGeocode((float)$r['latitude'], (float)$r['longitude']);
    usleep(1100000); // Nominatim: max 1 request/second
    if ($g) {
        $pdo->prepare("UPDATE clip_reports SET geo_barangay=?, geo_purok=?, geo_address=? WHERE id=?")
            ->execute([$g['barangay'], $g['purok'], $g['address'], $r['id']]);
        $r['geo_barangay'] = $g['barangay']; $r['geo_purok'] = $g['purok']; $r['geo_address'] = $g['address'];
    }
    return $r;
}

/* Weekly / monthly / quarterly / yearly range containing $ref */
function reportPeriod(string $period, string $ref): ?array {
    $d = DateTime::createFromFormat('Y-m-d', $ref) ?: new DateTime('today');
    switch ($period) {
        case 'weekly':
            $f = (clone $d)->modify('monday this week'); $t = (clone $f)->modify('+6 days');
            $label = 'Week_' . $f->format('Y-m-d'); $name = 'Weekly'; break;
        case 'monthly':
            $f = (clone $d)->modify('first day of this month'); $t = (clone $d)->modify('last day of this month');
            $label = 'Month_' . $f->format('Y-m'); $name = 'Monthly'; break;
        case 'quarterly':
            $q = (int)ceil($d->format('n') / 3);
            $f = new DateTime($d->format('Y') . '-' . (($q - 1) * 3 + 1) . '-01');
            $t = (clone $f)->modify('last day of +2 months');
            $label = 'Q' . $q . '_' . $d->format('Y'); $name = 'Quarterly'; break;
        case 'yearly':
            $f = new DateTime($d->format('Y') . '-01-01'); $t = new DateTime($d->format('Y') . '-12-31');
            $label = 'Year_' . $d->format('Y'); $name = 'Yearly'; break;
        default: return null;
    }
    return ['from' => $f->format('Y-m-d'), 'to' => $t->format('Y-m-d'), 'label' => $label, 'name' => $name];
}

/* Period picker form (used by Incident Records + Analytics) */
function exportPeriodForm(string $url, array $hidden = []): string {
    $h = '';
    foreach ($hidden as $k => $v) {
        if (is_string($v) && $v !== '') $h .= '<input type="hidden" name="' . htmlspecialchars($k) . '" value="' . htmlspecialchars($v) . '">';
    }
    return '<form method="GET" action="' . htmlspecialchars($url) . '" class="filter-bar" style="margin:0;">' . $h
        . '<div class="filter-field"><label>Report period</label><select name="period">'
        . '<option value="weekly">Weekly</option><option value="monthly" selected>Monthly</option>'
        . '<option value="quarterly">Quarterly</option><option value="yearly">Yearly</option></select></div>'
        . '<div class="filter-field"><label>Period containing</label><input type="date" name="ref" value="' . date('Y-m-d') . '"></div>'
        . '<button type="submit" class="btn-primary">Export (.csv)</button></form>';
}
function redirect($path) {
    header("Location: " . BASE_URL . $path);
    exit;
}
if (!defined('PTV_BASE_LAT')) {            // shared base coordinates (#7, #9)
    define('PTV_BASE_LAT', 8.371714652741774);
    define('PTV_BASE_LNG', 124.85717564826615);
}
if (!defined('ETA_ON_TIME_TOLERANCE_MIN')) {
    define('ETA_ON_TIME_TOLERANCE_MIN', 3);
}

function etaStatus(?float $eta, ?float $ata): ?array {
    if ($eta === null || $ata === null) return null;
    $variance = $eta - $ata;
    if ($variance > ETA_ON_TIME_TOLERANCE_MIN) return ['variance' => $variance, 'label' => 'Early', 'class' => 'eta-early'];
    if ($variance < -ETA_ON_TIME_TOLERANCE_MIN) return ['variance' => $variance, 'label' => 'Late', 'class' => 'eta-late'];
    return ['variance' => $variance, 'label' => 'On time', 'class' => 'eta-ontime'];
}


function liveEtaCompute(float $aLat, float $aLng, float $bLat, float $bLng): array {
    global $pdo;
    $minutes = null; $km = null; $method = 'estimate';
    $url = 'https://router.project-osrm.org/route/v1/driving/' . $aLng . ',' . $aLat . ';' . $bLng . ',' . $bLat . '?overview=false';
   $ctx = stream_context_create(['http' => ['timeout' => 6, 'ignore_errors' => true,
    'header' => "User-Agent: HopeLine-LDRRMO/1.0 (your-real-email)\r\n"]]);
$raw = @file_get_contents($url, false, $ctx);
if (!$raw) error_log('OSRM live ETA failed: ' . (error_get_last()['message'] ?? 'no response'));
    $route = $raw ? json_decode($raw, true) : null;
    if (($route['code'] ?? '') === 'Ok' && isset($route['routes'][0]['duration'], $route['routes'][0]['distance'])) {
        $minutes = (float)$route['routes'][0]['duration'] / 60;
        $km = (float)$route['routes'][0]['distance'] / 1000;
        $method = 'osrm';
    } else {
        $rad = M_PI / 180;
        $a = sin(($bLat - $aLat) * $rad / 2) ** 2 + cos($aLat * $rad) * cos($bLat * $rad) * sin(($bLng - $aLng) * $rad / 2) ** 2;
        $km = 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
        $speed = 40.0;
        try {
            if ($pdo instanceof PDO) {
                $setting = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'default_avg_speed_kmh'")->fetchColumn();
                if (is_numeric($setting) && (float)$setting > 0) $speed = (float)$setting;
            }
        } catch (Throwable $e) { }
        $minutes = ($km / $speed) * 60;
    }

    $delay = 0.0;
    $socketTimeout = ini_get('default_socket_timeout');
    try {
        ini_set('default_socket_timeout', '4');
        require_once __DIR__ . '/delay_factors.php';
        $factors = calculateDelayFactors($bLat, $bLng);
        $delay = (float)($factors['total_delay_min'] ?? 0);
    } catch (Throwable $e) { $delay = 0.0; }
    finally { if ($socketTimeout !== false) ini_set('default_socket_timeout', (string)$socketTimeout); }
    return ['minutes' => round($minutes + $delay, 2), 'km' => round($km, 2), 'method' => $method];
}

function csrfToken(): string {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function csrfField(): string {
    return '<input type="hidden" name="csrf" value="' . htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifyCsrf(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
    $t = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');   // form field OR header (JSON APIs)
    if (!is_string($t) || !hash_equals(csrfToken(), $t)) {
        http_response_code(403);
        if (strpos($_SERVER['SCRIPT_NAME'] ?? '', '/api/') !== false) {
            header('Content-Type: application/json');
            exit(json_encode(['ok' => false, 'error' => 'csrf']));
        }
        exit('Invalid or expired form token. Go back, refresh the page, and try again.');
    }
}

// safe string input: arrays/missing keys can't crash trim()
function postStr(string $k, int $max = 255): string {
    $v = $_POST[$k] ?? '';
    return is_string($v) ? mb_substr(trim($v), 0, $max) : '';
}

function normalizePhMobile(string $value): ?string {
    $value = preg_replace('/[\s()-]/', '', trim($value));
    if (preg_match('/^09[0-9]{9}$/', $value)) return '+63' . substr($value, 1);
    if (preg_match('/^\+639[0-9]{9}$/', $value)) return $value;
    return null;
}

function passwordPolicyError(string $password): ?string {
    $length = function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : strlen($password);
    if ($length < 12) return 'Use at least 12 characters.';
    if (!preg_match('/[a-z]/', $password) || !preg_match('/[A-Z]/', $password)
        || !preg_match('/[0-9]/', $password) || !preg_match('/[^a-zA-Z0-9]/', $password)) {
        return 'Include an uppercase letter, a lowercase letter, a number, and a symbol.';
    }
    return null;
}

/** Validate and store an uploaded incident photo as a non-executable random file. */
function saveIncidentImage(array $upload): array {
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Choose a valid image no larger than 5 MB.');
    }
    if (empty($upload['tmp_name']) || !is_uploaded_file($upload['tmp_name'])
        || (int)($upload['size'] ?? 0) < 1 || (int)$upload['size'] > 5 * 1024 * 1024) {
        throw new RuntimeException('Choose a valid image no larger than 5 MB.');
    }
    $info = @getimagesize($upload['tmp_name']);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
    $types = [IMAGETYPE_JPEG => ['jpg', 'image/jpeg'], IMAGETYPE_PNG => ['png', 'image/png'], IMAGETYPE_WEBP => ['webp', 'image/webp']];
    $imageType = $info['2'] ?? null;
    if (!isset($types[$imageType]) || $mime !== $types[$imageType][1]) {
        throw new RuntimeException('Choose a valid JPG, PNG, or WebP image.');
    }

    $dir = __DIR__ . '/../assets/uploads/incidents/';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('The image could not be saved.');
    }
    $filename = 'incident_' . bin2hex(random_bytes(16)) . '.' . $types[$imageType][0];
    $target = $dir . $filename;
    if (!move_uploaded_file($upload['tmp_name'], $target)) {
        throw new RuntimeException('The image could not be saved.');
    }
    return ['path' => 'assets/uploads/incidents/' . $filename, 'absolute' => $target];
}

function redirectAfterPost(string $location, string $message = '', string $type = 'success'): void {
    if ($message !== '') {
        $_SESSION['flash'] = $message;
        $_SESSION['flash_type'] = $type === 'error' ? 'error' : 'success';
    }
    header('Location: ' . $location, true, 303);
    exit;
}

function consumeFlash(): string {
    $message = $_SESSION['flash'] ?? '';
    unset($_SESSION['flash']);
    return is_string($message) ? $message : '';
}

function consumeFlashType(): string {
    $type = $_SESSION['flash_type'] ?? 'success';
    unset($_SESSION['flash_type']);
    return $type === 'error' ? 'error' : 'success';
}
    function revalidateSessionUser(): bool {
    global $pdo;
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if (!empty($_SESSION['must_change_password']) && !in_array($script, ['change-password.php', 'logout.php'], true)) return false;
    $st = $pdo->prepare("SELECT role, is_verified, archived_at, must_change_password FROM users WHERE id = ?");
    $st->execute([$_SESSION['user_id']]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u || !$u['is_verified'] || $u['archived_at'] !== null) {
        sessionEnd($pdo);
        $_SESSION = [];
        return false;
    }
    $_SESSION['role'] = $u['role'];
    $_SESSION['must_change_password'] = (int)$u['must_change_password'];
    $_SESSION['_chk'] = time();
    if ($_SESSION['must_change_password'] === 1 && !in_array($script, ['change-password.php', 'logout.php'], true)) return false;
    return true;
}
function isLoggedIn(): bool {
    if (!isset($_SESSION['user_id'])) return false;
    if (time() - ($_SESSION['_last'] ?? time()) > 1800) {   // 30 min idle
        $_SESSION = [];   // row stays open, so Sessions tab shows "Expired"
        return false;
    }
    // Polling and background API calls must not keep an unattended session alive.
    $backgroundRequest = strpos($_SERVER['SCRIPT_NAME'] ?? '', '/api/') !== false
        || ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '') === 'empty';
    if (!$backgroundRequest) $_SESSION['_last'] = time();
    return true;
}

function hasRole($role) {
    return isset($_SESSION['role']) && $_SESSION['role'] === $role;
}

function currentUserId() {
    return $_SESSION['user_id'] ?? null;
}

function currentUserEmail() {
    return $_SESSION['email'] ?? null;
}

function requireLogin() {
    if (!isLoggedIn() || !revalidateSessionUser()) redirect('/index.php');
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if (!empty($_SESSION['must_change_password']) && !in_array($script, ['change-password.php', 'logout.php'], true)) {
        redirect('/app/account/change-password.php');
    }
}

function requireRole($role) {
    requireLogin();
    $allowedRoles = is_array($role) ? $role : [$role];
    if (!isset($_SESSION['role']) || !in_array($_SESSION['role'], $allowedRoles, true)) {
        http_response_code(403);
        exit('Access denied.');
    }
}
function purokList() {
    return ['Kihare','Lower Kalanawan','Lower Pol-ton','Lower Sosohon','Mangima',
            'Saint Joseph','Upper Kalanawan','Upper Pol-ton','Upper Sosohon','Mullberry Village'];
}
function renderHeader($title) {
    $currentRole = $_SESSION['role'] ?? 'guest';
    $currentEmail = $_SESSION['email'] ?? '';
    $isLoggedIn = isset($_SESSION['user_id']);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?php echo htmlspecialchars($title); ?></title>
        <!-- Material Icons -->
        <link href="https://fonts.googleapis.com/icon?family=Material+Icons" rel="stylesheet">
        <!-- Google Fonts -->
        <link href="https://fonts.googleapis.com/css2?family=Roboto:wght@300;400;500;700&display=swap" rel="stylesheet">


    </head>
    <body>
        <?php if ($isLoggedIn): ?>
            <div class="main-content">
                <div class="container">
        <?php else: ?>
            <div class="container" style="margin: 0 auto; max-width: 500px; padding-top: 100px;">
        <?php endif; ?>
    <?php
}

function renderFooter() {
    $isLoggedIn = isset($_SESSION['user_id']);
    ?>
        <?php if ($isLoggedIn): ?>
                </div>
            </div>
        <?php else: ?>
            </div>
        <?php endif; ?>
    </body>
    </html>
    <?php
}
require_once __DIR__ . '/../includes/activity-logger.php';

// ---- CSRF, enforced once for every page/API that includes this file ----
csrfToken();
verifyCsrf();                                   // any POST without a valid token stops here

$csrfFieldHtml = csrfField();
$csrfSkip = strpos($_SERVER['SCRIPT_NAME'] ?? '', '/api/') !== false
         || basename($_SERVER['SCRIPT_NAME'] ?? '') === 'export-cases.php';
if (!$csrfSkip) {
    // auto-adds the hidden token to every <form method="POST"> in the page output
    ob_start(function ($html) use ($csrfFieldHtml) {
        if (stripos($html, '<form') === false) return $html;
        return preg_replace_callback('/<form\b[^>]*\bmethod\s*=\s*["\']?post["\']?[^>]*>/i',
            function ($m) use ($csrfFieldHtml) { return $m[0] . $csrfFieldHtml; }, $html);
    });
}
if (isset($pdo) && $pdo instanceof PDO) trackPageView($pdo);
