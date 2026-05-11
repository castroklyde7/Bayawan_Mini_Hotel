<?php
// process-food-order.php - Simplified food order processing
require_once 'config.php';
require_once 'functions.php';

error_reporting(E_ALL);
ini_set('display_errors', 1);

// Only allow logged-in users
if (!isset($_SESSION['user_id'])) {
    $_SESSION['food_order_error'] = "Please log in to order food.";
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];

// Check if user has active booking (can only order if checked in)
$hasActiveBooking = hasActiveCheckIn($pdo, $user_id);
if (!$hasActiveBooking) {
    $_SESSION['food_order_error'] = "You can only order food while checked in.";
    header("Location: foods.php");
    exit;
}

// Get user's active booking for room number
$activeBooking = getActiveBooking($pdo, $user_id);
$room_number = $activeBooking ? $activeBooking['room_number'] : 'N/A';
$booking_id = $activeBooking ? $activeBooking['id'] : null;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: foods.php");
    exit;
}

// Get form data
$food_name = trim($_POST['food_name'] ?? '');
$quantity = max(1, (int)($_POST['quantity'] ?? 1));
$price = floatval($_POST['price'] ?? 0);
$payment_method = trim($_POST['payment_method'] ?? 'cash');
$special_instructions = trim($_POST['special_instructions'] ?? '');

// Validate input
if (empty($food_name) || $price <= 0) {
    $_SESSION['food_order_error'] = "Invalid order data.";
    header("Location: foods.php");
    exit;
}

// Calculate total
$total_amount = $price * $quantity;

try {
    $pdo->beginTransaction();

    // Insert food order - your schema already has this table
    $stmt = $pdo->prepare("
        INSERT INTO food_orders 
        (user_id, booking_id, food_name, quantity, price, total_amount, special_instructions, room_number, order_status, order_date) 
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', NOW())
    ");
    $stmt->execute([
        $user_id, 
        $booking_id, 
        $food_name, 
        $quantity, 
        $price, 
        $total_amount, 
        $special_instructions,
        $room_number
    ]);
    $food_order_id = $pdo->lastInsertId();

    // Insert payment record - SIMPLIFIED
    // Your payments table has these columns: id, booking_id, user_id, amount, payment_method, payment_status, created_at, updated_at
    $stmt = $pdo->prepare("
        INSERT INTO payments 
        (booking_id, user_id, amount, payment_method, payment_status, created_at, updated_at) 
        VALUES (?, ?, ?, ?, 'pending', NOW(), NOW())
    ");
    $stmt->execute([
        $booking_id, 
        $user_id, 
        $total_amount, 
        $payment_method
    ]);
    $payment_id = $pdo->lastInsertId();

    // Link food order to payment
    $stmt = $pdo->prepare("
        INSERT INTO food_payments (food_order_id, payment_id, amount) 
        VALUES (?, ?, ?)
    ");
    $stmt->execute([$food_order_id, $payment_id, $total_amount]);

    // Create notification for user
    if (function_exists('createNotification')) {
        createNotification($pdo, $user_id, 'food', 'Food Order Placed', 
            "Your order for {$food_name} x{$quantity} has been placed successfully. Total: ₱" . number_format($total_amount, 2), 
            'my-food-orders.php');
    }

    // Notify admins
    $adminStmt = $pdo->query("SELECT id FROM users WHERE role = 'admin'");
    $admins = $adminStmt->fetchAll();
    foreach ($admins as $admin) {
        $notifStmt = $pdo->prepare("
            INSERT INTO notifications (user_id, type, title, message, link, created_at)
            VALUES (?, 'food', 'New Food Order', ?, 'admin/food-orders.php', NOW())
        ");
        $notifStmt->execute([
            $admin['id'],
            "New food order #{$food_order_id} for Room {$room_number}: {$food_name} x{$quantity}"
        ]);
    }

    $pdo->commit();

    $_SESSION['food_order_success'] = "Order placed successfully! Your food will be prepared soon.";

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    
    // Log the error
    error_log("Food order error: " . $e->getMessage());
    
    // Provide a user-friendly message
    $_SESSION['food_order_error'] = "Error placing order. Please try again.";

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("General error: " . $e->getMessage());
    $_SESSION['food_order_error'] = "An unexpected error occurred.";
}

header("Location: foods.php");
exit;
?>