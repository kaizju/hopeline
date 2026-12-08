<?php
date_default_timezone_set('Asia/Manila');
ini_set('display_errors', '0');
ini_set('log_errors', '1');
$phpErrorLog = getenv('HOPELINE_ERROR_LOG');
if ($phpErrorLog !== false && $phpErrorLog !== '') ini_set('error_log', $phpErrorLog);

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.gc_maxlifetime', 1800);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.cookie_secure', '1');
    session_start();
}

// Local XAMPP defaults. Deployments should use environment variables or a private file outside the web root.
$host = 'localhost';
$dbname = 'hopeline';
$username = 'root';
$password = '';
$baseUrl = 'https://localhost/hopeline';
$secrets = getenv('HOPELINE_SECRETS_FILE');
if ($secrets === false || $secrets === '') $secrets = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'hopeline-secrets.php';
if (is_file($secrets)) { require $secrets; }
$host = getenv('HOPELINE_DB_HOST') !== false ? getenv('HOPELINE_DB_HOST') : $host;
$dbname = getenv('HOPELINE_DB_NAME') !== false ? getenv('HOPELINE_DB_NAME') : $dbname;
$username = getenv('HOPELINE_DB_USER') !== false ? getenv('HOPELINE_DB_USER') : $username;
$password = getenv('HOPELINE_DB_PASSWORD') !== false ? getenv('HOPELINE_DB_PASSWORD') : $password;
$baseUrl = getenv('HOPELINE_BASE_URL') !== false ? getenv('HOPELINE_BASE_URL') : $baseUrl;
$openWeatherApiKey = getenv('OPENWEATHER_API_KEY');
if ($openWeatherApiKey !== false && !defined('OPENWEATHER_API_KEY')) { define('OPENWEATHER_API_KEY', $openWeatherApiKey); }
elseif (!defined('OPENWEATHER_API_KEY')) { define('OPENWEATHER_API_KEY', ''); }
define('ARRIVE_GEOFENCE_M', 300);
define('BASE_URL', rtrim($baseUrl, '/'));

if (getenv('HOPELINE_ENV') === 'production') {
    $secureRequest = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (getenv('HOPELINE_TRUST_PROXY') === '1' && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    if (!$secureRequest) {
        $targetHost = parse_url(BASE_URL, PHP_URL_HOST);
        $targetPort = parse_url(BASE_URL, PHP_URL_PORT);
        $target = 'https://' . $targetHost . ($targetPort ? ':' . $targetPort : '') . ($_SERVER['REQUEST_URI'] ?? '/');
        header('Location: ' . $target, true, 308);
        exit;
    }
    if ($username === 'root') {
        error_log('HopeLine production configuration must use a dedicated MySQL user.');
        http_response_code(500);
        die('Production database configuration is incomplete.');
    }
}

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    $pdo->exec("SET time_zone = '+08:00'");
} catch (PDOException $e) {
    error_log('HopeLine database connection failed: ' . $e->getMessage());
    http_response_code(500);
    die('Database connection failed. Check the server configuration and logs.');
}
