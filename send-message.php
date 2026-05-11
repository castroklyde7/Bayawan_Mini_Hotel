<?php
require_once 'config.php';

// Enable error reporting for debugging (remove in production)
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

// Get admin user ID (first admin)
try {
    $adminStmt = $pdo->prepare("SELECT id FROM users WHERE role = 'admin' LIMIT 1");
    $adminStmt->execute();
    $adminId = $adminStmt->fetchColumn();
    
    if (!$adminId) {
        // If no admin found, create a default admin check
        error_log("No admin user found in database");
        $_SESSION['message_error'] = "Unable to send message: No admin recipient found.";
        header("Location: messages.php");
        exit;
    }
} catch (PDOException $e) {
    error_log("Error fetching admin ID: " . $e->getMessage());
    $_SESSION['message_error'] = "Database error occurred.";
    header("Location: messages.php");
    exit;
}

// Check if this is a POST request
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: messages.php");
    exit;
}

// Get and validate form data
$subject = trim($_POST['subject'] ?? '');
$message = trim($_POST['message'] ?? '');
$receiverId = isset($_POST['receiver_id']) ? (int)$_POST['receiver_id'] : $adminId;

// Validate inputs
if (empty($subject)) {
    $_SESSION['message_error'] = "Subject is required.";
    header("Location: " . ($_SERVER['HTTP_REFERER'] ?? 'messages.php'));
    exit;
}

if (empty($message)) {
    $_SESSION['message_error'] = "Message content is required.";
    header("Location: " . ($_SERVER['HTTP_REFERER'] ?? 'messages.php'));
    exit;
}

if ($receiverId <= 0) {
    $_SESSION['message_error'] = "Invalid recipient.";
    header("Location: " . ($_SERVER['HTTP_REFERER'] ?? 'messages.php'));
    exit;
}

// Check if receiver exists
try {
    $checkReceiver = $pdo->prepare("SELECT id FROM users WHERE id = ?");
    $checkReceiver->execute([$receiverId]);
    if (!$checkReceiver->fetch()) {
        $_SESSION['message_error'] = "Recipient does not exist.";
        header("Location: " . ($_SERVER['HTTP_REFERER'] ?? 'messages.php'));
        exit;
    }
} catch (PDOException $e) {
    error_log("Error checking receiver: " . $e->getMessage());
    $_SESSION['message_error'] = "Database error occurred.";
    header("Location: " . ($_SERVER['HTTP_REFERER'] ?? 'messages.php'));
    exit;
}

// Insert message
try {
    $stmt = $pdo->prepare("
        INSERT INTO messages (sender_id, receiver_id, subject, message, is_read, created_at)
        VALUES (?, ?, ?, ?, 0, NOW())
    ");
    
    $result = $stmt->execute([$_SESSION['user_id'], $receiverId, $subject, $message]);
    
    if ($result) {
        $_SESSION['message_success'] = "Your message has been sent successfully.";
        error_log("Message sent successfully from user " . $_SESSION['user_id'] . " to " . $receiverId);
    } else {
        $_SESSION['message_error'] = "Failed to send message. Please try again.";
        error_log("Failed to insert message: " . print_r($stmt->errorInfo(), true));
    }
    
} catch (PDOException $e) {
    error_log("Error sending message: " . $e->getMessage());
    $_SESSION['message_error'] = "Database error: " . $e->getMessage();
}

// Redirect back to the referring page or messages.php
$redirectUrl = $_SERVER['HTTP_REFERER'] ?? 'messages.php';
header("Location: " . $redirectUrl);
exit;
?>