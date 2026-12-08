<?php
$host = 'localhost';              // ask your instructor for the exact DB host
$dbname = 'REAL_DB_NAME';
$username = 'REAL_DB_USER';       // must not be root
$password = 'REAL_DB_PASSWORD';
$baseUrl = 'https://your-domain.com';   // no /hopeline, since your files sit at the root
define('OPENWEATHER_API_KEY', 'your-real-key');
putenv('HOPELINE_SETUP_KEY=LONG-RANDOM-VALUE');
putenv('HOPELINE_ENV=production');