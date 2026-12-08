<?php
// Copy this file outside the web root (default XAMPP path: C:\xampp\hopeline-secrets.php)
// or set HOPELINE_SECRETS_FILE to its absolute path. Replace every placeholder.
$host = '127.0.0.1';
$dbname = 'hopeline';
$username = 'hopeline_app';
$password = 'REPLACE_WITH_DATABASE_PASSWORD';
$baseUrl = 'https://your-host.example/hopeline';
define('OPENWEATHER_API_KEY', 'REPLACE_WITH_API_KEY');
putenv('HOPELINE_SETUP_KEY=setup@hopeline123');
putenv('HOPELINE_ENV=production');
