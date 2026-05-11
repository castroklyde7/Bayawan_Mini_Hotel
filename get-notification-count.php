<?php
// get-notification-count.php - AJAX endpoint for real-time notification count
require_once 'config.php';
require_once 'functions.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['unread' => 0, 'error' => 'Not logged in']);
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
    $stmt->execute([$_SESSION['user_id']]);
    $unread = (int)$stmt->fetchColumn();
    
    echo json_encode(['unread' => $unread]);
} catch (Exception $e) {
    echo json_encode(['unread' => 0, 'error' => $e->getMessage()]);
}
?>