<?php
$host = 'localhost';              // ask your instructor for the exact DB host
$dbname = 'hopeline';
$username = 'root';       // must not be root
$password = '';
$baseUrl = 'https://localhost/hopeline';   // no /hopeline, since your files sit at the root
define('OPENWEATHER_API_KEY', 'your-real-key');
putenv('HOPELINE_SETUP_KEY=hopeline-setup-key');
putenv('HOPELINE_ENV=production');