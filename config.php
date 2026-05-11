<?php
// config.php - Bayawan Mini Hotel Configuration

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// === Database Configuration ===
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'auth_system');

// Site Configuration
define('SITE_NAME', 'Bayawan Mini Hotel');
define('SITE_URL', 'http://' . $_SERVER['HTTP_HOST'] . '/project1/');
define('UPLOAD_DIR', __DIR__ . '/uploads/');
define('MAX_FILE_SIZE', 5 * 1024 * 1024); // 5MB

// Timezone
date_default_timezone_set('Asia/Manila');

// === Email Settings ===
define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_USER', 'minihotelcebu@gmail.com');
define('SMTP_PASS', 'cgci qxul vikf diyq');
define('SMTP_FROM_EMAIL', 'minihotelcebu@gmail.com');
define('SMTP_FROM_NAME', SITE_NAME . ' Verification');
define('APP_URL', SITE_URL);

// === PDO Connection Function ===
function getPDO(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(
                "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci"
                ]
            );
            $pdo->exec("SET time_zone = '+08:00';");
        } catch (PDOException $e) {
            error_log("Database connection failed: " . $e->getMessage());
            die("Connection failed. Please try again later.");
        }
    }
    return $pdo;
}

// Initialize PDO for backward compatibility
try {
    $pdo = getPDO();
} catch (Exception $e) {
    die("Database connection failed: " . $e->getMessage());
}

// Include root functions.php ONLY ONCE
require_once __DIR__ . '/functions.php';
?>