<?php
require_once '../config.php';
require_once 'functions.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../login.php");
    exit;
}

// Get current date for greeting
$hour = date('H');
if ($hour < 12) {
    $greeting = "Good Morning";
} elseif ($hour < 17) {
    $greeting = "Good Afternoon";
} else {
    $greeting = "Good Evening";
}

// Get admin info
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$admin = $stmt->fetch();

// Get notifications count
$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$_SESSION['user_id']]);
$notificationCount = $notifStmt->fetchColumn();

// Get unread messages count for navbar
$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$_SESSION['user_id']]);
$unreadCount = $unreadStmt->fetchColumn();

// Handle order status update with history
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_order_status'])) {
    $orderId = (int)$_POST['order_id'];
    $newStatus = $_POST['order_status'] ?? 'pending';
    
    try {
        $pdo->beginTransaction();
        
        // Get current status and user_id
        $currentStmt = $pdo->prepare("SELECT order_status, user_id FROM food_orders WHERE id = ?");
        $currentStmt->execute([$orderId]);
        $current = $currentStmt->fetch();
        
        // Update order status
        $update = $pdo->prepare("
            UPDATE food_orders 
            SET order_status = ?,
                served_at = CASE WHEN ? = 'served' THEN NOW() ELSE served_at END
            WHERE id = ?
        ");
        $update->execute([$newStatus, $newStatus, $orderId]);
        
        // Create notification for user
        if ($current && $current['user_id']) {
            $notifStmt = $pdo->prepare("
                INSERT INTO notifications (user_id, type, title, message, link)
                VALUES (?, 'food', 'Order Status Updated', ?, 'food-orders.php')
            ");
            $notifStmt->execute([
                $current['user_id'],
                "Your food order #$orderId status has been updated to " . ucfirst($newStatus)
            ]);
        }
        
        $pdo->commit();
        
        $_SESSION['food_order_flash'] = ['type' => 'success', 'message' => "Order #$orderId status updated to " . ucfirst($newStatus)];
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['food_order_flash'] = ['type' => 'danger', 'message' => "Error updating order: " . $e->getMessage()];
    }
    
    header("Location: food-orders.php");
    exit;
}

// Handle payment status update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_payment'])) {
    $orderId = (int)$_POST['order_id'];
    $paymentStatus = $_POST['payment_status'] ?? 'pending';
    
    try {
        $pdo->beginTransaction();
        
        // Get payment ID and user_id from food_payments
        $getPayment = $pdo->prepare("
            SELECT fp.payment_id, fo.user_id 
            FROM food_payments fp
            JOIN food_orders fo ON fp.food_order_id = fo.id
            WHERE fp.food_order_id = ?
        ");
        $getPayment->execute([$orderId]);
        $paymentData = $getPayment->fetch();
        
        if ($paymentData) {
            $query = "UPDATE payments SET payment_status = ?";
            $params = [$paymentStatus];
            
            if ($paymentStatus === 'paid') {
                $query .= ", paid_at = NOW()";
            } elseif ($paymentStatus !== 'paid') {
                $query .= ", paid_at = NULL";
            }
            
            $query .= " WHERE id = ?";
            $params[] = $paymentData['payment_id'];
            
            $update = $pdo->prepare($query);
            $update->execute($params);
            
            // Create notification for user
            if ($paymentData['user_id']) {
                $notifStmt = $pdo->prepare("
                    INSERT INTO notifications (user_id, type, title, message, link)
                    VALUES (?, 'payment', 'Payment Updated', ?, 'food-orders.php')
                ");
                $notifStmt->execute([
                    $paymentData['user_id'],
                    "Your payment for order #$orderId has been updated to " . ucfirst($paymentStatus)
                ]);
            }
            
            $_SESSION['food_order_flash'] = ['type' => 'success', 'message' => "Payment status updated to " . ucfirst($paymentStatus)];
        } else {
            $_SESSION['food_order_flash'] = ['type' => 'warning', 'message' => "No payment record found for this order."];
        }
        
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['food_order_flash'] = ['type' => 'danger', 'message' => "Error updating payment: " . $e->getMessage()];
    }
    
    header("Location: food-orders.php");
    exit;
}

// Handle delete order
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_order'])) {
    $orderId = (int)$_POST['order_id'];
    
    try {
        $pdo->beginTransaction();
        
        // Get payment ID
        $getPayment = $pdo->prepare("SELECT payment_id FROM food_payments WHERE food_order_id = ?");
        $getPayment->execute([$orderId]);
        $paymentId = $getPayment->fetchColumn();
        
        // Delete from food_payments
        $deleteLink = $pdo->prepare("DELETE FROM food_payments WHERE food_order_id = ?");
        $deleteLink->execute([$orderId]);
        
        // Delete payment if exists
        if ($paymentId) {
            $deletePayment = $pdo->prepare("DELETE FROM payments WHERE id = ?");
            $deletePayment->execute([$paymentId]);
        }
        
        // Delete food order
        $deleteOrder = $pdo->prepare("DELETE FROM food_orders WHERE id = ?");
        $deleteOrder->execute([$orderId]);
        
        $pdo->commit();
        
        $_SESSION['food_order_flash'] = ['type' => 'success', 'message' => "Order #$orderId deleted successfully"];
    } catch (PDOException $e) {
        $pdo->rollBack();
        $_SESSION['food_order_flash'] = ['type' => 'danger', 'message' => "Error deleting order: " . $e->getMessage()];
    }
    
    header("Location: food-orders.php");
    exit;
}

// Fetch all food orders with complete payment info
$stmt = $pdo->prepare("
    SELECT 
        fo.*,
        u.full_name AS customer_name,
        u.email AS customer_email,
        u.phone AS customer_phone,
        fp.payment_id,
        p.id AS payment_id,
        p.payment_method,
        p.payment_status,
        p.paid_at,
        p.amount AS payment_amount,
        p.transaction_id,
        p.reference_number,
        r.room_number,
        b.room_id
    FROM food_orders fo
    JOIN users u ON fo.user_id = u.id
    LEFT JOIN bookings b ON fo.booking_id = b.id
    LEFT JOIN rooms r ON b.room_id = r.id
    LEFT JOIN food_payments fp ON fo.id = fp.food_order_id
    LEFT JOIN payments p ON fp.payment_id = p.id
    ORDER BY 
        CASE 
            WHEN fo.order_status = 'pending' THEN 1
            WHEN fo.order_status = 'preparing' THEN 2
            WHEN fo.order_status = 'served' THEN 3
            WHEN fo.order_status = 'cancelled' THEN 4
            ELSE 5
        END,
        fo.order_date DESC
");
$stmt->execute();
$foodOrders = $stmt->fetchAll();

// If no orders found, show empty state
if (empty($foodOrders)) {
    // Still get the structure but with empty array
    $foodOrders = [];
}

// Get statistics
$totalOrders = count($foodOrders);
$pendingOrders = array_filter($foodOrders, function($o) { return $o['order_status'] === 'pending'; });
$preparingOrders = array_filter($foodOrders, function($o) { return $o['order_status'] === 'preparing'; });
$servedOrders = array_filter($foodOrders, function($o) { return $o['order_status'] === 'served'; });
$cancelledOrders = array_filter($foodOrders, function($o) { return $o['order_status'] === 'cancelled'; });

$totalRevenue = array_sum(array_column(array_filter($foodOrders, function($o) { 
    return isset($o['payment_status']) && $o['payment_status'] === 'paid'; 
}), 'total_amount'));

$pendingRevenue = array_sum(array_column(array_filter($foodOrders, function($o) { 
    return isset($o['payment_status']) && $o['payment_status'] === 'pending'; 
}), 'total_amount'));

$paidCount = count(array_filter($foodOrders, function($o) { 
    return isset($o['payment_status']) && $o['payment_status'] === 'paid'; 
}));

$pendingCount = count(array_filter($foodOrders, function($o) { 
    return isset($o['payment_status']) && $o['payment_status'] === 'pending'; 
}));

// Group by date for today's summary
$today = date('Y-m-d');
$todayOrders = array_filter($foodOrders, function($o) use ($today) {
    return date('Y-m-d', strtotime($o['order_date'])) === $today;
});
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Food Orders - Bayawan Mini Hotel Admin</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root {
      --primary: #e67e22;
      --primary-dark: #d35400;
      --primary-light: #f39c12;
      --secondary: #2c3e50;
      --secondary-dark: #1a252f;
      --secondary-light: #34495e;
      --success: #27ae60;
      --danger: #e74c3c;
      --warning: #f39c12;
      --info: #3498db;
      --light: #f8f9fa;
      --dark: #2c3e50;
      --gray-100: #f8f9fa;
      --gray-200: #e9ecef;
      --gray-300: #dee2e6;
      --gray-400: #ced4da;
      --gray-500: #adb5bd;
      --gray-600: #6c757d;
      --gray-700: #495057;
      --gray-800: #343a40;
      --gray-900: #212529;
    }
    
    body {
      background: linear-gradient(135deg, rgba(0,0,0,0.7) 0%, rgba(0,0,0,0.5) 100%), 
                  url('../pics/new.jpg') center/cover no-repeat fixed;
      min-height: 100vh;
      color: var(--gray-800);
      font-family: 'Inter', sans-serif;
    }
    
    /* Fix for dropdown clickability */
    .navbar {
      position: relative;
      z-index: 1060;
    }

    .navbar-nav {
      position: relative;
      z-index: 1070;
    }

    .dropdown-menu {
      z-index: 1080 !important;
    }

    .hero {
      position: relative;
      z-index: 1;
    }

    .hero::before {
      content: "";
      position: absolute;
      inset: 0;
      background: linear-gradient(to bottom, rgba(0,0,0,0.3), rgba(0,0,0,0.5));
      pointer-events: none;
    }

    .hero-content {
      position: relative;
      z-index: 2;
      pointer-events: auto;
    }

    .hero-badge, .hero h1, .hero .lead {
      pointer-events: auto;
    }
    
    .dropdown-menu {
      background: rgba(26, 37, 47, 0.95);
      backdrop-filter: blur(10px);
      border: 1px solid rgba(255,255,255,0.1);
      border-radius: 16px;
      padding: 0.8rem;
      margin-top: 0.5rem;
      box-shadow: 0 20px 40px rgba(0,0,0,0.3);
      z-index: 1080 !important;
    }
    
    .dropdown-item {
      color: rgba(255,255,255,0.85);
      padding: 0.7rem 1.2rem;
      border-radius: 12px;
      transition: all 0.3s ease;
      font-weight: 500;
    }
    
    .dropdown-item:hover {
      background: rgba(230, 126, 34, 0.15);
      color: white;
      transform: translateX(5px);
    }
    
    .dropdown-item i {
      color: var(--primary);
      width: 1.5rem;
      font-size: 1.1rem;
    }
    
    .dropdown-divider {
      border-top: 1px solid rgba(255,255,255,0.1);
      margin: 0.5rem 0;
    }
    
    .badge.bg-danger {
      background: var(--danger) !important;
      font-size: 0.7rem;
      padding: 0.3rem 0.6rem;
    }
    
    .message-badge {
      background: var(--danger);
      color: white;
      font-size: 0.7rem;
      padding: 0.2rem 0.5rem;
      border-radius: 50px;
      margin-left: 0.3rem;
      font-weight: 600;
    }
    
    /* Notification badge */
    .notification-badge {
      position: absolute;
      top: 0;
      right: 0;
      transform: translate(25%, -25%);
    }
    
    /* Hero Section */
    .hero {
      position: relative;
      min-height: 25vh;
      display: flex;
      align-items: center;
      justify-content: center;
      text-align: center;
      color: white;
      margin-bottom: 1rem;
      z-index: 1;
    }
    
    .hero::before {
      content: "";
      position: absolute;
      inset: 0;
      background: linear-gradient(to bottom, rgba(0,0,0,0.3), rgba(0,0,0,0.5));
      pointer-events: none;
    }
    
    .hero-content {
      position: relative;
      z-index: 2;
      max-width: 800px;
      padding: 2rem;
      pointer-events: auto;
    }
    
    .hero h1 {
      font-size: 2.8rem;
      font-weight: 800;
      margin-bottom: 0.5rem;
      text-shadow: 2px 2px 20px rgba(0,0,0,0.3);
    }
    
    .hero .lead {
      font-size: 1.1rem;
      opacity: 0.9;
      font-weight: 300;
    }
    
    .hero-badge {
      background: rgba(230, 126, 34, 0.2);
      backdrop-filter: blur(10px);
      padding: 0.5rem 1.5rem;
      border-radius: 50px;
      display: inline-block;
      margin-bottom: 1rem;
      border: 1px solid rgba(255,255,255,0.15);
      font-weight: 500;
    }
    
    /* Quick Navigation Bar */
    .quick-nav {
      background: rgba(20, 30, 40, 0.95) !important;
      backdrop-filter: blur(10px);
      -webkit-backdrop-filter: blur(10px);
      border-radius: 60px;
      padding: 0.6rem;
      margin: 1.5rem auto 2rem;
      max-width: 1100px;
      display: flex;
      justify-content: center;
      flex-wrap: wrap;
      gap: 0.4rem;
      border: 1px solid rgba(255, 255, 255, 0.25);
      position: sticky;
      top: 10px;
      z-index: 1050;
      transition: all 0.3s ease;
      cursor: move;
      user-select: none;
      -webkit-user-select: none;
      -moz-user-select: none;
      -ms-user-select: none;
      box-shadow: 0 10px 30px rgba(0, 0, 0, 0.5);
    }
    
    .quick-nav:active {
      cursor: grabbing;
      background: rgba(25, 35, 45, 0.98) !important;
      transform: scale(1.02);
      box-shadow: 0 15px 40px rgba(0, 0, 0, 0.7);
    }
    
    .quick-nav.dragging {
      opacity: 0.95;
      transform: scale(1.02);
      box-shadow: 0 20px 50px rgba(0, 0, 0, 0.8);
      background: rgba(25, 35, 45, 0.98) !important;
    }
    
    .quick-nav-item {
      color: white;
      padding: 0.7rem 1.8rem;
      border-radius: 50px;
      text-decoration: none;
      font-weight: 700;
      font-size: 0.95rem;
      transition: all 0.3s ease;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      pointer-events: auto;
      cursor: pointer;
      text-shadow: 0 2px 4px rgba(0, 0, 0, 0.3);
      letter-spacing: 0.3px;
    }
    
    .quick-nav-item i {
      color: var(--primary);
      font-size: 1.1rem;
      filter: drop-shadow(0 2px 3px rgba(0, 0, 0, 0.3));
    }
    
    .quick-nav-item:hover {
      background: var(--primary);
      color: white;
      transform: translateY(-2px);
      box-shadow: 0 5px 15px rgba(230, 126, 34, 0.4);
    }
    
    .quick-nav-item:hover i {
      color: white;
    }
    
    .quick-nav-item.active {
      background: var(--primary);
      color: white;
      box-shadow: 0 5px 15px rgba(230, 126, 34, 0.4);
    }
    
    /* Cards */
    .card { 
      background: rgba(255, 255, 255, 0.95);
      backdrop-filter: blur(10px);
      border: none; 
      border-radius: 24px; 
      box-shadow: 0 20px 40px rgba(0,0,0,0.2); 
      overflow: hidden;
      transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
      margin-bottom: 1.5rem;
    }
    
    .card:hover {
      transform: translateY(-5px);
      box-shadow: 0 30px 60px rgba(230, 126, 34, 0.2);
    }
    
    .card-header { 
      background: linear-gradient(135deg, var(--secondary), var(--secondary-light));
      color: white; 
      font-weight: 600;
      padding: 1.2rem 1.5rem;
      border-bottom: 3px solid var(--primary);
    }
    
    .card-header h4, .card-header h5 {
      margin: 0;
      display: flex;
      align-items: center;
      gap: 10px;
      font-weight: 700;
    }
    
    .card-header i {
      color: var(--primary);
    }
    
    .card-body {
      padding: 1.5rem;
    }
    
    .card-body.p-0 {
      padding: 0 !important;
    }
    
    /* Statistics Cards */
    .stat-card {
      background: rgba(255,255,255,0.95);
      backdrop-filter: blur(10px);
      border-radius: 24px;
      padding: 2rem 1.5rem;
      text-align: center;
      transition: all 0.3s ease;
      border-bottom: 4px solid var(--primary);
      height: 100%;
      box-shadow: 0 15px 30px rgba(0,0,0,0.1);
    }
    
    .stat-card:hover {
      transform: translateY(-8px);
      box-shadow: 0 25px 50px rgba(230, 126, 34, 0.2);
    }
    
    .stat-icon {
      font-size: 3rem;
      color: var(--primary);
      margin-bottom: 1rem;
    }
    
    .stat-value {
      font-size: 2.5rem;
      font-weight: 800;
      color: var(--primary);
      line-height: 1.2;
    }
    
    .stat-label {
      color: var(--gray-700);
      font-weight: 600;
      margin-top: 0.5rem;
      font-size: 1rem;
      text-transform: uppercase;
      letter-spacing: 0.5px;
    }
    
    .stat-card small {
      color: var(--gray-500);
      font-size: 0.85rem;
    }
    
    /* Revenue Cards */
    .revenue-card {
      background: rgba(255,255,255,0.95);
      backdrop-filter: blur(10px);
      border-radius: 20px;
      padding: 1.5rem;
      text-align: center;
      height: 100%;
      border-bottom: 4px solid transparent;
      box-shadow: 0 10px 20px rgba(0,0,0,0.05);
    }
    
    .revenue-card.success {
      border-bottom-color: var(--success);
    }
    
    .revenue-card.warning {
      border-bottom-color: var(--warning);
    }
    
    .revenue-card h5 {
      font-weight: 600;
      margin-bottom: 1rem;
    }
    
    .revenue-card .display-6 {
      font-size: 2.2rem;
      font-weight: 700;
    }
    
    /* Filter Section */
    .filter-section {
      background: rgba(255,255,255,0.1);
      backdrop-filter: blur(10px);
      border-radius: 20px;
      padding: 1.5rem;
      margin-bottom: 2rem;
      border: 1px solid rgba(255,255,255,0.1);
    }
    
    .filter-section .form-control,
    .filter-section .form-select {
      border-radius: 50px;
      padding: 0.6rem 1.2rem;
      border: 1px solid rgba(255,255,255,0.2);
      background: rgba(255,255,255,0.15);
      color: white;
    }
    
    .filter-section .form-control:focus,
    .filter-section .form-select:focus {
      background: rgba(255,255,255,0.2);
      border-color: var(--primary);
      box-shadow: 0 0 0 4px rgba(230, 126, 34, 0.15);
      color: white;
    }
    
    .filter-section .form-control::placeholder {
      color: rgba(255,255,255,0.5);
    }
    
    .filter-section .form-select option {
      background: var(--secondary-dark);
      color: white;
    }
    
    /* Table Styles */
    .table {
      margin-bottom: 0;
    }
    
    .table th {
      background: linear-gradient(135deg, var(--secondary), var(--secondary-light));
      color: white;
      font-weight: 600;
      font-size: 0.85rem;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      padding: 1rem;
      border-bottom: 3px solid var(--primary);
    }
    
    .table td {
      padding: 1rem;
      vertical-align: middle;
      border-bottom: 1px solid rgba(0,0,0,0.05);
    }
    
    .table tbody tr {
      transition: background-color 0.3s ease;
    }
    
    .table tbody tr:hover {
      background: rgba(230, 126, 34, 0.05);
    }
    
    /* Order Status Badges */
    .status-badge {
      display: inline-block;
      padding: 0.5rem 1rem;
      border-radius: 50px;
      font-size: 0.8rem;
      font-weight: 600;
      min-width: 85px;
      text-align: center;
      color: white;
      box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    }
    
    .status-pending { 
      background: linear-gradient(135deg, #f39c12, var(--primary)); 
    }
    .status-preparing { 
      background: linear-gradient(135deg, #3498db, #2980b9); 
    }
    .status-served { 
      background: linear-gradient(135deg, #27ae60, #2ecc71); 
    }
    .status-cancelled { 
      background: linear-gradient(135deg, #e74c3c, #c0392b); 
    }
    
    /* Payment Badges */
    .payment-method-badge {
      background: linear-gradient(135deg, var(--secondary), var(--secondary-light));
      color: white;
      padding: 0.3rem 0.8rem;
      border-radius: 50px;
      font-size: 0.75rem;
      font-weight: 600;
      display: inline-block;
      box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    }
    
    .payment-badge {
      display: inline-block;
      padding: 0.3rem 0.8rem;
      border-radius: 50px;
      font-size: 0.75rem;
      font-weight: 600;
      min-width: 70px;
      text-align: center;
      color: white;
      box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    }
    
    .payment-paid { 
      background: linear-gradient(135deg, #27ae60, #2ecc71); 
    }
    .payment-pending { 
      background: linear-gradient(135deg, #f39c12, var(--primary)); 
    }
    .payment-refunded { 
      background: linear-gradient(135deg, #3498db, #2980b9); 
    }
    .payment-failed { 
      background: linear-gradient(135deg, #e74c3c, #c0392b); 
    }
    .payment-partial { 
      background: linear-gradient(135deg, #9b59b6, #8e44ad); 
    }
    
    /* Order Cards (Mobile) */
    .order-card {
      background: white;
      border-radius: 20px;
      padding: 1.2rem;
      margin-bottom: 1rem;
      border-left: 4px solid transparent;
      transition: transform 0.3s ease;
      box-shadow: 0 5px 15px rgba(0,0,0,0.08);
    }
    
    .order-card:hover {
      transform: translateX(5px);
    }
    
    .order-card.pending { border-left-color: #f39c12; }
    .order-card.preparing { border-left-color: #3498db; }
    .order-card.served { border-left-color: #27ae60; }
    .order-card.cancelled { border-left-color: #e74c3c; }
    
    .instruction-note {
      background: #f8f9fa;
      border-radius: 12px;
      padding: 0.5rem 1rem;
      font-size: 0.85rem;
      border-left: 3px solid var(--primary);
    }
    
    /* Action Buttons */
    .action-btns {
      display: flex;
      flex-direction: column;
      gap: 0.25rem;
      min-width: 90px;
    }
    
    .action-btn {
      padding: 0.3rem 0.6rem;
      font-size: 0.7rem;
      border-radius: 50px;
      text-decoration: none;
      text-align: center;
      transition: all 0.2s ease;
      border: none;
      cursor: pointer;
      font-weight: 600;
      color: white;
    }
    
    .action-btn:hover {
      transform: translateY(-2px);
      box-shadow: 0 4px 8px rgba(0,0,0,0.15);
    }
    
    .btn-status {
      background: linear-gradient(135deg, #f39c12, #e67e22);
    }
    
    .btn-payment {
      background: linear-gradient(135deg, #27ae60, #2ecc71);
    }
    
    .btn-delete {
      background: linear-gradient(135deg, #e74c3c, #c0392b);
    }
    
    .btn-view {
      background: linear-gradient(135deg, #3498db, #2980b9);
    }
    
    /* Buttons */
    .btn {
      border-radius: 50px;
      font-weight: 600;
      padding: 0.6rem 1.5rem;
      transition: all 0.3s ease;
    }
    
    .btn-primary {
      background: linear-gradient(135deg, var(--primary), var(--primary-dark));
      border: none;
      box-shadow: 0 8px 20px rgba(230, 126, 34, 0.3);
    }
    
    .btn-primary:hover {
      transform: translateY(-3px);
      box-shadow: 0 15px 30px rgba(230, 126, 34, 0.4);
    }
    
    .btn-outline-light {
      border: 2px solid rgba(255,255,255,0.3);
      color: white;
      background: transparent;
    }
    
    .btn-outline-light:hover {
      background: white;
      color: var(--dark);
      border-color: white;
    }
    
    .btn-outline-warning {
      border: 2px solid var(--warning);
      color: var(--warning);
    }
    
    .btn-outline-warning:hover {
      background: var(--warning);
      color: white;
    }
    
    .btn-outline-success {
      border: 2px solid var(--success);
      color: var(--success);
    }
    
    .btn-outline-success:hover {
      background: var(--success);
      color: white;
    }
    
    .btn-outline-danger {
      border: 2px solid var(--danger);
      color: var(--danger);
    }
    
    .btn-outline-danger:hover {
      background: var(--danger);
      color: white;
    }
    
    .btn-sm {
      padding: 0.4rem 1rem;
      font-size: 0.8rem;
    }
    
    .btn-lg {
      padding: 0.8rem 2.5rem;
      font-size: 1rem;
    }
    
    /* Alert */
    .alert {
      border-radius: 16px;
      border: none;
      animation: slideDown 0.5s ease;
    }
    
    @keyframes slideDown {
      from {
        opacity: 0;
        transform: translateY(-10px);
      }
      to {
        opacity: 1;
        transform: translateY(0);
      }
    }
    
    /* Today's Summary */
    .today-summary {
      background: rgba(52, 152, 219, 0.15);
      backdrop-filter: blur(10px);
      border-radius: 16px;
      padding: 1rem 1.5rem;
      margin-bottom: 2rem;
      border: 1px solid rgba(255,255,255,0.1);
      color: white;
      display: flex;
      justify-content: space-between;
      align-items: center;
    }
    
    /* Modal Styles */
    .modal-content {
      background: rgba(255,255,255,0.95);
      backdrop-filter: blur(10px);
      border: none;
      border-radius: 24px;
    }
    
    .modal-header {
      border-radius: 24px 24px 0 0;
      border-bottom: 3px solid var(--primary);
    }
    
    .modal-header.bg-warning {
      background: linear-gradient(135deg, #f39c12, var(--primary)) !important;
    }
    
    .modal-header.bg-success {
      background: linear-gradient(135deg, #27ae60, #2ecc71) !important;
    }
    
    .modal-header.bg-danger {
      background: linear-gradient(135deg, #e74c3c, #c0392b) !important;
    }
    
    .modal-header .btn-close {
      filter: brightness(0) invert(1);
    }
    
    /* Section IDs for scrolling */
    #stats, #revenue, #today-summary, #filters, #orders-table {
      scroll-margin-top: 100px;
    }
    
    /* Developer Credit */
    .developer-credit {
      text-align: center;
      margin: 4rem auto 3rem;
      color: rgba(255,255,255,0.65);
      font-size: 0.9rem;
      padding-top: 1.5rem;
      border-top: 1px solid rgba(255,255,255,0.1);
      max-width: 800px;
    }
    
    .developer-credit i {
      color: var(--danger);
      animation: heartbeat 1.5s ease infinite;
    }
    
    @keyframes heartbeat {
      0%, 100% { transform: scale(1); }
      25% { transform: scale(1.1); }
      35% { transform: scale(1.15); }
      45% { transform: scale(1.1); }
    }
    
    .developer-credit strong {
      color: var(--primary);
      font-weight: 600;
    }
    
    /* Card Footer */
    .card-footer {
      background: rgba(255,255,255,0.5);
      border-top: 1px solid rgba(0,0,0,0.05);
      padding: 1.5rem;
    }
    
    /* Empty State */
    .empty-state {
      padding: 4rem 2rem;
      text-align: center;
    }
    
    .empty-state i {
      font-size: 4rem;
      color: var(--gray-400);
      margin-bottom: 1rem;
    }
    
    .empty-state h5 {
      font-weight: 700;
      color: var(--gray-700);
    }
    
    .empty-state p {
      color: var(--gray-500);
    }
    
    /* Responsive */
    @media (max-width: 768px) {
      .hero h1 {
        font-size: 2rem;
      }
      
      .stat-card {
        padding: 1.5rem;
      }
      
      .stat-value {
        font-size: 2rem;
      }
      
      .table {
        font-size: 0.85rem;
      }
      
      .action-btns {
        min-width: 70px;
      }
      
      .quick-nav-item {
        padding: 0.5rem 1rem;
        font-size: 0.85rem;
      }
      
      .today-summary {
        flex-direction: column;
        text-align: center;
        gap: 0.5rem;
      }
      
      .dropdown-menu {
        background: rgba(26, 37, 47, 0.98);
        border: none;
        border-radius: 0;
        margin-top: 0;
      }
    }
  </style>
</head>
<body>

<!-- Navbar with Drawer -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand" href="index.php">
      <i class="bi bi-building"></i> BAYAWAN HOTEL ADMIN
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="navbarNav">
      <div class="navbar-nav ms-auto">
        <!-- Notifications -->
        <div class="nav-item position-relative me-2">
          <a class="nav-link" href="notifications.php">
            <i class="bi bi-bell"></i>
            <?php if ($notificationCount > 0): ?>
              <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size: 0.6rem;">
                <?= $notificationCount ?>
              </span>
            <?php endif; ?>
          </a>
        </div>
        
        <!-- Dashboard Link -->
        <a class="nav-link" href="index.php">
          <i class="bi bi-speedometer2"></i>Dashboard
        </a>
        
        <!-- Management Drawer -->
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle active" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
            <i class="bi bi-grid-3x3-gap-fill"></i> Management
          </a>
          <ul class="dropdown-menu dropdown-menu-end">
            <li>
              <a class="dropdown-item" href="messages.php">
                <i class="bi bi-envelope me-2"></i>Messages
                <?php if ($unreadCount > 0): ?>
                  <span class="badge bg-danger rounded-pill float-end"><?= $unreadCount ?></span>
                <?php endif; ?>
              </a>
            </li>
            <li><hr class="dropdown-divider"></li>
            <li>
              <a class="dropdown-item" href="rooms.php">
                <i class="bi bi-door-open me-2"></i>Rooms
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="bookings.php">
                <i class="bi bi-calendar-check me-2"></i>Bookings
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="payments.php">
                <i class="bi bi-cash-stack me-2"></i>Payments
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="reports.php">
                <i class="bi bi-graph-up me-2"></i>Reports
              </a>
            </li>
            <li>
              <a class="dropdown-item active" href="food-orders.php">
                <i class="bi bi-egg-fried me-2"></i>Food Orders
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="reviews.php">
                <i class="bi bi-star me-2"></i>Reviews
              </a>
            </li>
          </ul>
        </div>

        <!-- Admin Dropdown -->
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown">
            <i class="bi bi-person-circle"></i>Admin
          </a>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item" href="profile.php"><i class="bi bi-person"></i> Profile</a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item text-danger" href="../logout.php"><i class="bi bi-box-arrow-right"></i> Logout</a></li>
          </ul>
        </div>
      </div>
    </div>
  </div>
</nav>

<!-- Hero -->
<section class="hero">
  <div class="hero-content">
    <div class="hero-badge">
      <i class="bi bi-egg-fried me-2"></i><?= $greeting ?>, Admin <?= htmlspecialchars(explode(' ', $admin['full_name'])[0]) ?>!
    </div>
    <h1 class="display-4 fw-bold">Food Orders Management</h1>
    <p class="lead">Track and manage all food orders from guests at Bayawan Mini Hotel</p>
  </div>
</section>

<!-- Main Content -->
<div class="container mt-4 pb-5">

  <!-- Quick Navigation Bar - Movable/Clickable -->
  <div class="quick-nav" id="quickNav">
    <a href="#stats" class="quick-nav-item"><i class="bi bi-graph-up"></i> Statistics</a>
    <a href="#revenue" class="quick-nav-item"><i class="bi bi-cash-stack"></i> Revenue</a>
    <a href="#today-summary" class="quick-nav-item"><i class="bi bi-calendar-day"></i> Today</a>
    <a href="#filters" class="quick-nav-item"><i class="bi bi-funnel"></i> Filters</a>
    <a href="#orders-table" class="quick-nav-item"><i class="bi bi-list-columns"></i> Orders</a>
  </div>

  <!-- Flash Messages -->
  <?php if (isset($_SESSION['food_order_flash'])): ?>
    <div class="alert alert-<?= $_SESSION['food_order_flash']['type'] === 'success' ? 'success' : 'danger' ?> alert-dismissible fade show" role="alert">
      <i class="bi bi-<?= $_SESSION['food_order_flash']['type'] === 'success' ? 'check-circle' : 'exclamation-triangle' ?>-fill me-2"></i>
      <?= htmlspecialchars($_SESSION['food_order_flash']['message']) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
    <?php unset($_SESSION['food_order_flash']); ?>
  <?php endif; ?>

  <!-- Statistics Cards -->
  <div id="stats" class="row g-4 mb-5">
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-basket"></i>
        </div>
        <div class="stat-value"><?= $totalOrders ?></div>
        <div class="stat-label">Total Orders</div>
        <small class="text-muted">All time</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-hourglass-split"></i>
        </div>
        <div class="stat-value"><?= count($pendingOrders) ?></div>
        <div class="stat-label">Pending</div>
        <small class="text-muted">Awaiting</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-gear"></i>
        </div>
        <div class="stat-value"><?= count($preparingOrders) ?></div>
        <div class="stat-label">Preparing</div>
        <small class="text-muted">In kitchen</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-check-circle"></i>
        </div>
        <div class="stat-value"><?= count($servedOrders) ?></div>
        <div class="stat-label">Served</div>
        <small class="text-muted">Completed</small>
      </div>
    </div>
  </div>

  <!-- Revenue Summary -->
  <div id="revenue" class="row g-4 mb-5">
    <div class="col-md-6">
      <div class="revenue-card success">
        <h5 class="text-success">
          <i class="bi bi-cash-stack me-2"></i>Paid Revenue
        </h5>
        <h2 class="display-6 fw-bold text-success">₱<?= number_format($totalRevenue, 2) ?></h2>
        <small class="text-muted">From <?= $paidCount ?> orders</small>
      </div>
    </div>
    <div class="col-md-6">
      <div class="revenue-card warning">
        <h5 class="text-warning">
          <i class="bi bi-clock-history me-2"></i>Pending Revenue
        </h5>
        <h2 class="display-6 fw-bold text-warning">₱<?= number_format($pendingRevenue, 2) ?></h2>
        <small class="text-muted">From <?= $pendingCount ?> orders</small>
      </div>
    </div>
  </div>

  <!-- Today's Summary -->
  <div id="today-summary" class="today-summary">
    <div>
      <i class="bi bi-calendar-day me-2"></i>
      <strong>Today's Orders:</strong> <?= count($todayOrders) ?> order(s) placed today
    </div>
    <div>
      <span class="badge bg-primary">₱<?= number_format(array_sum(array_column($todayOrders, 'total_amount')), 2) ?></span>
    </div>
  </div>

  <!-- Filter Section -->
  <div id="filters" class="filter-section">
    <div class="row g-3 align-items-center">
      <div class="col-md-3">
        <input type="text" class="form-control" id="searchInput" placeholder="Search order, food, or customer...">
      </div>
      <div class="col-md-2">
        <select class="form-select" id="statusFilter">
          <option value="">All Status</option>
          <option value="pending">Pending</option>
          <option value="preparing">Preparing</option>
          <option value="served">Served</option>
          <option value="cancelled">Cancelled</option>
        </select>
      </div>
      <div class="col-md-2">
        <select class="form-select" id="paymentFilter">
          <option value="">All Payments</option>
          <option value="paid">Paid</option>
          <option value="pending">Pending</option>
          <option value="refunded">Refunded</option>
          <option value="partial">Partial</option>
          <option value="failed">Failed</option>
        </select>
      </div>
      <div class="col-md-3">
        <select class="form-select" id="methodFilter">
          <option value="">All Methods</option>
          <option value="cash">Cash</option>
          <option value="gcash">GCash</option>
          <option value="bank_transfer">Bank Transfer</option>
          <option value="card">Card</option>
        </select>
      </div>
      <div class="col-md-2">
        <button class="btn btn-primary w-100" onclick="applyFilters()">Apply Filters</button>
      </div>
    </div>
  </div>

  <!-- Mobile Card View (visible on small screens) -->
  <div class="d-block d-xl-none mb-4">
    <?php if (empty($foodOrders)): ?>
      <div class="card">
        <div class="card-body empty-state">
          <i class="bi bi-basket"></i>
          <h5>No food orders yet</h5>
          <p class="text-muted">Orders will appear here once guests place them.</p>
        </div>
      </div>
    <?php else: ?>
      <?php foreach ($foodOrders as $order): ?>
        <div class="order-card <?= $order['order_status'] ?>">
          <div class="d-flex justify-content-between align-items-start mb-2">
            <h6 class="mb-0">
              <span class="badge bg-secondary me-2">#<?= $order['id'] ?></span>
              <span class="fw-bold"><?= htmlspecialchars($order['food_name']) ?></span>
            </h6>
            <span class="status-badge status-<?= $order['order_status'] ?>">
              <?= ucfirst($order['order_status']) ?>
            </span>
          </div>
          
          <div class="row g-2 mb-2">
            <div class="col-6">
              <small class="text-muted d-block">
                <i class="bi bi-person"></i> <?= htmlspecialchars($order['customer_name']) ?>
              </small>
              <small class="text-muted">
                <i class="bi bi-telephone"></i> <?= htmlspecialchars($order['customer_phone'] ?? '—') ?>
              </small>
            </div>
            <div class="col-6">
              <small class="text-muted d-block">
                <i class="bi bi-cash"></i> <?= ucfirst($order['payment_method'] ?? 'cash') ?>
              </small>
              <small class="text-muted">
                <i class="bi bi-tag"></i> Qty: <?= $order['quantity'] ?>
              </small>
            </div>
          </div>
          
          <?php if (!empty($order['room_number'])): ?>
            <div class="mb-2">
              <span class="badge bg-info">Room <?= $order['room_number'] ?></span>
            </div>
          <?php endif; ?>
          
          <?php if (!empty($order['special_instructions'])): ?>
            <div class="instruction-note mb-2">
              <i class="bi bi-chat-quote me-1"></i>
              <?= htmlspecialchars($order['special_instructions']) ?>
            </div>
          <?php endif; ?>
          
          <div class="d-flex justify-content-between align-items-center mt-2">
            <div>
              <span class="fw-bold text-primary fs-5">₱<?= number_format($order['total_amount'], 2) ?></span>
              <br>
              <?php if (isset($order['payment_status'])): ?>
                <span class="payment-badge payment-<?= $order['payment_status'] ?>">
                  <?= ucfirst($order['payment_status']) ?>
                </span>
              <?php else: ?>
                <span class="payment-badge payment-pending">No Payment</span>
              <?php endif; ?>
            </div>
            <small class="text-muted">
              <?= date('M d, h:i A', strtotime($order['order_date'])) ?>
            </small>
          </div>
          
          <div class="mt-3">
            <div class="btn-group btn-group-sm w-100" role="group">
              <a href="food-order-view.php?id=<?= $order['id'] ?>" class="btn btn-view">
                <i class="bi bi-eye"></i> View
              </a>
              <button class="btn btn-status" onclick="openStatusModal(<?= $order['id'] ?>, '<?= $order['order_status'] ?>', '<?= htmlspecialchars($order['food_name']) ?>')">
                <i class="bi bi-arrow-repeat"></i> Status
              </button>
              <button class="btn btn-payment" onclick="openPaymentModal(<?= $order['id'] ?>, '<?= $order['payment_status'] ?? 'pending' ?>', '<?= htmlspecialchars($order['food_name']) ?>')">
                <i class="bi bi-cash"></i> Payment
              </button>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <!-- Desktop Table View -->
  <div id="orders-table" class="card d-none d-xl-block">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-list-columns me-2"></i>Food Orders</h5>
      <div>
        <button class="btn btn-sm btn-outline-light" onclick="window.location.reload()">
          <i class="bi bi-arrow-clockwise me-1"></i>Refresh
        </button>
        <span class="badge bg-primary ms-2"><?= count($foodOrders) ?> total</span>
      </div>
    </div>
    <div class="card-body p-0">
      <?php if (empty($foodOrders)): ?>
        <div class="empty-state">
          <i class="bi bi-basket"></i>
          <h5 class="text-muted">No food orders yet</h5>
          <p class="text-muted">Orders will appear here once guests place them.</p>
        </div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-hover align-middle" id="foodOrdersTable">
            <thead>
              <tr>
                <th>Order #</th>
                <th>Customer</th>
                <th>Food Item</th>
                <th>Qty</th>
                <th>Room</th>
                <th>Total</th>
                <th>Order Status</th>
                <th>Payment</th>
                <th>Date</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($foodOrders as $order): ?>
                <tr>
                  <td><span class="fw-bold">#<?= $order['id'] ?></span></td>
                  <td>
                    <strong><?= htmlspecialchars($order['customer_name']) ?></strong>
                    <br><small class="text-muted"><?= htmlspecialchars($order['customer_email']) ?></small>
                  </td>
                  <td><span class="fw-bold"><?= htmlspecialchars($order['food_name']) ?></span></td>
                  <td><?= $order['quantity'] ?></td>
                  <td>
                    <?php if (!empty($order['room_number'])): ?>
                      <span class="badge bg-info"><?= $order['room_number'] ?></span>
                    <?php else: ?>
                      <span class="text-muted">—</span>
                    <?php endif; ?>
                  </td>
                  <td><span class="fw-bold text-primary">₱<?= number_format($order['total_amount'], 2) ?></span></td>
                  <td>
                    <span class="status-badge status-<?= $order['order_status'] ?>">
                      <?= ucfirst($order['order_status']) ?>
                    </span>
                  </td>
                  <td>
                    <span class="payment-method-badge">
                      <?= ucfirst($order['payment_method'] ?? 'cash') ?>
                    </span>
                    <br>
                    <?php if (isset($order['payment_status'])): ?>
                      <span class="payment-badge payment-<?= $order['payment_status'] ?> mt-1">
                        <?= ucfirst($order['payment_status']) ?>
                      </span>
                      <?php if ($order['paid_at']): ?>
                        <br><small class="text-muted"><?= date('M d', strtotime($order['paid_at'])) ?></small>
                      <?php endif; ?>
                    <?php else: ?>
                      <span class="payment-badge payment-pending mt-1">No Payment</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <small>
                      <?= date('M d, Y', strtotime($order['order_date'])) ?><br>
                      <?= date('h:i A', strtotime($order['order_date'])) ?>
                    </small>
                  </td>
                  <td>
                    <div class="action-btns">
                      <a href="food-order-view.php?id=<?= $order['id'] ?>" class="action-btn btn-view">
                        <i class="bi bi-eye"></i> View
                      </a>
                      <button class="action-btn btn-status" onclick="openStatusModal(<?= $order['id'] ?>, '<?= $order['order_status'] ?>', '<?= htmlspecialchars($order['food_name']) ?>')">
                        <i class="bi bi-arrow-repeat"></i> Status
                      </button>
                      <button class="action-btn btn-payment" onclick="openPaymentModal(<?= $order['id'] ?>, '<?= $order['payment_status'] ?? 'pending' ?>', '<?= htmlspecialchars($order['food_name']) ?>')">
                        <i class="bi bi-cash"></i> Payment
                      </button>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        
        <!-- Summary Footer -->
        <div class="card-footer">
          <div class="row">
            <div class="col-md-6 offset-md-6">
              <table class="table table-sm table-borderless mb-0">
                <tr>
                  <td class="fw-bold">Total Orders:</td>
                  <td class="text-primary fw-bold text-end"><?= $totalOrders ?></td>
                </tr>
                <tr>
                  <td class="fw-bold">Total Revenue:</td>
                  <td class="text-success fw-bold text-end">₱<?= number_format($totalRevenue, 2) ?></td>
                </tr>
                <tr>
                  <td class="fw-bold">Pending Payment:</td>
                  <td class="text-warning fw-bold text-end">₱<?= number_format($pendingRevenue, 2) ?></td>
                </tr>
              </table>
            </div>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Back Button -->
  <div class="text-center mt-5">
    <a href="index.php" class="btn btn-outline-light btn-lg px-5">
      <i class="bi bi-arrow-left me-2"></i>Back to Admin Dashboard
    </a>
  </div>

  <!-- Developer Credit -->
  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> 
    Developed with <i class="bi bi-heart-fill mx-1"></i> by <strong>Klyde M Castro</strong> 
    • <?= date("Y") ?> • 
    <i class="bi bi-telephone-fill me-1"></i> 0977 022 2489
  </div>

</div>

<!-- Update Order Status Modal -->
<div class="modal fade" id="statusModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-warning text-white">
        <h5 class="modal-title">
          <i class="bi bi-arrow-repeat me-2"></i>Update Order Status
        </h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <form method="POST">
        <div class="modal-body">
          <input type="hidden" name="update_order_status" value="1">
          <input type="hidden" name="order_id" id="status_order_id">
          
          <p class="mb-3">Update status for <strong id="status_food_name"></strong></p>
          
          <div class="mb-3">
            <label class="form-label fw-bold">Order Status</label>
            <select name="order_status" class="form-select" id="status_select">
              <option value="pending">⏳ Pending</option>
              <option value="preparing">👨‍🍳 Preparing</option>
              <option value="served">✅ Served</option>
              <option value="cancelled">❌ Cancelled</option>
            </select>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-warning">Update Status</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Update Payment Status Modal -->
<div class="modal fade" id="paymentModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-success text-white">
        <h5 class="modal-title">
          <i class="bi bi-cash-stack me-2"></i>Update Payment Status
        </h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <form method="POST">
        <div class="modal-body">
          <input type="hidden" name="update_payment" value="1">
          <input type="hidden" name="order_id" id="payment_order_id">
          
          <p class="mb-3">Update payment for <strong id="payment_food_name"></strong></p>
          
          <div class="mb-3">
            <label class="form-label fw-bold">Payment Status</label>
            <select name="payment_status" class="form-select" id="payment_select">
              <option value="pending">⏳ Pending</option>
              <option value="paid">✅ Paid</option>
              <option value="partial">🔄 Partial</option>
              <option value="refunded">↩️ Refunded</option>
              <option value="failed">❌ Failed</option>
            </select>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-success">Update Payment</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal fade" id="deleteModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-danger text-white">
        <h5 class="modal-title">
          <i class="bi bi-exclamation-triangle-fill me-2"></i>Confirm Delete
        </h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <p>Are you sure you want to delete order for <strong id="delete_food_name"></strong>?</p>
        <p class="mb-0">Customer: <strong id="delete_customer_name"></strong></p>
        <div class="alert alert-warning mt-3">
          <i class="bi bi-info-circle-fill me-2"></i>
          This action cannot be undone. All associated payment records will also be deleted.
        </div>
      </div>
      <form method="POST" id="deleteForm">
        <input type="hidden" name="delete_order" value="1">
        <input type="hidden" name="order_id" id="delete_order_id">
      </form>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" form="deleteForm" class="btn btn-danger">Delete Order</button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Status Modal
function openStatusModal(orderId, currentStatus, foodName) {
    document.getElementById('status_order_id').value = orderId;
    document.getElementById('status_food_name').textContent = foodName;
    document.getElementById('status_select').value = currentStatus;
    new bootstrap.Modal(document.getElementById('statusModal')).show();
}

// Payment Modal
function openPaymentModal(orderId, currentPayment, foodName) {
    document.getElementById('payment_order_id').value = orderId;
    document.getElementById('payment_food_name').textContent = foodName;
    document.getElementById('payment_select').value = currentPayment;
    new bootstrap.Modal(document.getElementById('paymentModal')).show();
}

// Delete Modal
function openDeleteModal(orderId, foodName, customerName) {
    document.getElementById('delete_order_id').value = orderId;
    document.getElementById('delete_food_name').textContent = foodName;
    document.getElementById('delete_customer_name').textContent = customerName;
    new bootstrap.Modal(document.getElementById('deleteModal')).show();
}

// Filter functionality
function applyFilters() {
    const searchTerm = document.getElementById('searchInput').value.toLowerCase();
    const statusFilter = document.getElementById('statusFilter').value.toLowerCase();
    const paymentFilter = document.getElementById('paymentFilter').value.toLowerCase();
    const methodFilter = document.getElementById('methodFilter').value.toLowerCase();
    
    // For mobile cards
    const cards = document.querySelectorAll('.order-card');
    cards.forEach(card => {
        let showCard = true;
        const text = card.textContent.toLowerCase();
        
        if (searchTerm && !text.includes(searchTerm)) showCard = false;
        if (showCard && statusFilter && !card.classList.contains(statusFilter)) showCard = false;
        
        card.style.display = showCard ? '' : 'none';
    });
    
    // For table
    const table = document.getElementById('foodOrdersTable');
    if (table) {
        const rows = table.getElementsByTagName('tbody')[0].getElementsByTagName('tr');
        
        for (let row of rows) {
            let showRow = true;
            const text = row.textContent.toLowerCase();
            
            if (searchTerm && !text.includes(searchTerm)) showRow = false;
            
            if (showRow && statusFilter) {
                const statusCell = row.cells[6];
                if (!statusCell.textContent.toLowerCase().includes(statusFilter)) showRow = false;
            }
            
            if (showRow && paymentFilter) {
                const paymentCell = row.cells[7];
                if (!paymentCell.textContent.toLowerCase().includes(paymentFilter)) showRow = false;
            }
            
            if (showRow && methodFilter) {
                const methodCell = row.cells[7];
                if (!methodCell.textContent.toLowerCase().includes(methodFilter)) showRow = false;
            }
            
            row.style.display = showRow ? '' : 'none';
        }
    }
}

// Auto-hide alerts
setTimeout(function() {
    document.querySelectorAll('.alert').forEach(function(alert) {
        let bsAlert = new bootstrap.Alert(alert);
        bsAlert.close();
    });
}, 5000);

// Event listeners
document.getElementById('searchInput')?.addEventListener('keyup', applyFilters);
document.getElementById('statusFilter')?.addEventListener('change', applyFilters);
document.getElementById('paymentFilter')?.addEventListener('change', applyFilters);
document.getElementById('methodFilter')?.addEventListener('change', applyFilters);

// Movable Quick Navigation
const quickNav = document.getElementById('quickNav');
let isDragging = false;
let startX, startY, initialLeft, initialTop;

if (quickNav) {
    quickNav.addEventListener('mousedown', (e) => {
        if (e.target === quickNav || e.target.classList.contains('quick-nav')) {
            isDragging = true;
            quickNav.classList.add('dragging');
            startX = e.clientX;
            startY = e.clientY;
            const rect = quickNav.getBoundingClientRect();
            initialLeft = rect.left;
            initialTop = rect.top;
            e.preventDefault();
        }
    });

    document.addEventListener('mousemove', (e) => {
        if (!isDragging) return;
        const dx = e.clientX - startX;
        const dy = e.clientY - startY;
        let newLeft = initialLeft + dx;
        let newTop = initialTop + dy;
        const navRect = quickNav.getBoundingClientRect();
        const viewportWidth = window.innerWidth;
        const viewportHeight = window.innerHeight;
        newLeft = Math.max(10, Math.min(viewportWidth - navRect.width - 10, newLeft));
        newTop = Math.max(10, Math.min(viewportHeight - navRect.height - 10, newTop));
        quickNav.style.position = 'fixed';
        quickNav.style.left = newLeft + 'px';
        quickNav.style.top = newTop + 'px';
        e.preventDefault();
    });

    document.addEventListener('mouseup', () => {
        if (isDragging) {
            isDragging = false;
            quickNav.classList.remove('dragging');
        }
    });

    quickNav.addEventListener('dblclick', () => {
        quickNav.style.position = '';
        quickNav.style.left = '';
        quickNav.style.top = '';
    });

    document.querySelectorAll('.quick-nav-item').forEach(link => {
        link.addEventListener('click', function(e) {
            e.preventDefault();
            const targetId = this.getAttribute('href');
            const targetElement = document.querySelector(targetId);
            if (targetElement) {
                targetElement.scrollIntoView({ behavior: 'smooth' });
            }
        });
    });
}
</script>
</body>
</html>