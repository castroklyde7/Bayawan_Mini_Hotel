<?php
// admin/get-notification-count.php - AJAX endpoint for real-time notification count
require_once '../config.php';
require_once 'functions.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    echo json_encode(['unread' => 0, 'error' => 'Not authorized']);
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
    $stmt->execute([$_SESSION['user_id']]);
    $unread = (int)$stmt->fetchColumn();
    
    // Get other pending counts
    $bookingsStmt = $pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'pending'");
    $pendingBookings = $bookingsStmt->fetchColumn();
    
    $foodStmt = $pdo->query("SELECT COUNT(*) FROM food_orders WHERE order_status = 'pending'");
    $pendingFood = $foodStmt->fetchColumn();
    
    $paymentStmt = $pdo->query("SELECT COUNT(*) FROM payments WHERE payment_status = 'pending'");
    $pendingPayments = $paymentStmt->fetchColumn();
    
    $reviewStmt = $pdo->query("SELECT COUNT(*) FROM reviews WHERE is_approved = 0");
    $pendingReviews = $reviewStmt->fetchColumn();
    
    echo json_encode([
        'unread' => $unread,
        'pendingBookings' => $pendingBookings,
        'pendingFood' => $pendingFood,
        'pendingPayments' => $pendingPayments,
        'pendingReviews' => $pendingReviews,
        'total' => $unread + $pendingBookings + $pendingFood + $pendingPayments + $pendingReviews
    ]);
} catch (Exception $e) {
    echo json_encode(['unread' => 0, 'error' => $e->getMessage()]);
}
?>