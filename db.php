<?php
/**
 * Database connection & session bootstrap.
 * Edit the credentials below (or switch $use_cloud_db) for your environment.
 */

date_default_timezone_set('Asia/Manila');

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Toggle to true when deploying to a shared / cloud MySQL database
$use_cloud_db = false;

if ($use_cloud_db) {
    $host     = 'your-cloud-mysql-host';
    $user     = 'your-cloud-db-username';
    $password = 'your-cloud-db-password';
    $dbname   = 'your-cloud-database-name';
    $port     = 3306;
} else {
    $host     = 'localhost';
    $user     = 'root';
    $password = '';
    $dbname   = 'squid_system_db';
    $port     = 3306;
}

mysqli_report(MYSQLI_REPORT_OFF);
$conn = @new mysqli($host, $user, $password, $dbname, $port);

if ($conn->connect_error) {
    http_response_code(500);
    die(
        "<div style='background:#fee2e2;color:#991b1b;padding:24px;font-family:sans-serif;border-radius:12px;max-width:640px;margin:40px auto'>" .
        "<strong>Database connection failed.</strong><br>" .
        "Please make sure MySQL is running in XAMPP and the database <code>" . htmlspecialchars($dbname) . "</code> exists.<br><br>" .
        "<small>" . htmlspecialchars($conn->connect_error) . "</small>" .
        "</div>"
    );
}

$conn->set_charset('utf8mb4');
