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

// Handle "Mark as Paid" from bookings.php
if (isset($_POST['mark_paid']) && isset($_POST['booking_id'])) {
    $bookingId = (int)$_POST['booking_id'];

    try {
        $pdo->beginTransaction();
        
        // Get booking details
        $bookingStmt = $pdo->prepare("SELECT user_id, total_price FROM bookings WHERE id = ?");
        $bookingStmt->execute([$bookingId]);
        $booking = $bookingStmt->fetch();

        // Check if payment record already exists
        $check = $pdo->prepare("SELECT id FROM payments WHERE booking_id = ?");
        $check->execute([$bookingId]);
        $existing = $check->fetch();

        if ($existing) {
            // Update existing payment to paid
            $update = $pdo->prepare("
                UPDATE payments 
                SET payment_status = 'paid', 
                    paid_at = NOW()
                WHERE booking_id = ?
            ");
            $update->execute([$bookingId]);
        } else {
            // Create new payment record
            $insert = $pdo->prepare("
                INSERT INTO payments 
                (booking_id, user_id, amount, payment_method, payment_status, paid_at, created_at)
                VALUES (?, ?, ?, 'cash', 'paid', NOW(), NOW())
            ");
            $insert->execute([$bookingId, $booking['user_id'], $booking['total_price']]);
        }
        
        // Create notification for guest
        $notifStmt = $pdo->prepare("
            INSERT INTO notifications (user_id, type, title, message, link)
            VALUES (?, 'payment', 'Payment Received', ?, 'my-bookings.php')
        ");
        $notifStmt->execute([$booking['user_id'], "Payment for booking #$bookingId has been received. Thank you!"]);
        
        $pdo->commit();

        $_SESSION['payment_flash'] = ['type' => 'success', 'message' => "Payment marked as Paid for booking #$bookingId"];
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['payment_flash'] = ['type' => 'danger', 'message' => "Error: " . $e->getMessage()];
    }
    
    header("Location: payments.php");
    exit;
}

// Handle manual status update from the dropdown in this page
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['payment_id'])) {
    $paymentId = (int)$_POST['payment_id'];
    $newStatus = $_POST['payment_status'] ?? 'pending';

    try {
        $pdo->beginTransaction();
        
        // Get payment details for notification
        $paymentStmt = $pdo->prepare("SELECT user_id, booking_id FROM payments WHERE id = ?");
        $paymentStmt->execute([$paymentId]);
        $payment = $paymentStmt->fetch();

        // If changing to 'paid', also set paid_at
        $query = "UPDATE payments SET payment_status = ?";
        $params = [$newStatus];

        if ($newStatus === 'paid') {
            $query .= ", paid_at = NOW()";
        } elseif ($newStatus !== 'paid') {
            $query .= ", paid_at = NULL";
        }

        $query .= " WHERE id = ?";
        $params[] = $paymentId;

        $update = $pdo->prepare($query);
        $update->execute($params);
        
        // Create notification for guest
        if ($payment && $payment['user_id']) {
            $notifStmt = $pdo->prepare("
                INSERT INTO notifications (user_id, type, title, message, link)
                VALUES (?, 'payment', 'Payment Updated', ?, 'my-bookings.php')
            ");
            $notifStmt->execute([$payment['user_id'], "Your payment status has been updated to " . ucfirst($newStatus)]);
        }
        
        $pdo->commit();

        $_SESSION['payment_flash'] = ['type' => 'success', 'message' => "Payment status updated to " . ucfirst($newStatus)];
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['payment_flash'] = ['type' => 'danger', 'message' => "Error: " . $e->getMessage()];
    }
    
    header("Location: payments.php");
    exit;
}

// Fetch all booking payments with complete info
$stmt = $pdo->prepare("
    SELECT p.*, 
           b.id AS booking_id, 
           b.total_price, 
           b.check_in, 
           b.check_out,
           b.guests,
           b.status AS booking_status,
           u.full_name AS guest_name,
           u.id AS user_id,
           u.email AS guest_email,
           u.phone AS guest_phone,
           r.room_number,
           r.room_type,
           r.floor,
           'booking' AS payment_type
    FROM payments p
    LEFT JOIN bookings b ON p.booking_id = b.id
    LEFT JOIN users u ON b.user_id = u.id
    LEFT JOIN rooms r ON b.room_id = r.id
    WHERE p.booking_id IS NOT NULL
    ORDER BY p.created_at DESC
");
$stmt->execute();
$bookingPayments = $stmt->fetchAll();

// Fetch all food payments with complete info
$foodPaymentsStmt = $pdo->prepare("
    SELECT 
        p.*,
        fp.food_order_id,
        fo.food_name,
        fo.quantity,
        fo.price AS item_price,
        fo.total_amount,
        fo.order_status,
        fo.special_instructions,
        fo.room_number AS delivery_room,
        u.full_name AS customer_name,
        u.id AS user_id,
        u.email AS customer_email,
        'food' AS payment_type,
        NULL AS booking_id,
        NULL AS room_number,
        NULL AS room_type,
        NULL AS check_in,
        NULL AS check_out,
        NULL AS guests
    FROM food_payments fp
    JOIN food_orders fo ON fp.food_order_id = fo.id
    JOIN users u ON fo.user_id = u.id
    JOIN payments p ON fp.payment_id = p.id
    ORDER BY p.created_at DESC
");
$foodPaymentsStmt->execute();
$foodPayments = $foodPaymentsStmt->fetchAll();

// Fetch manual/additional payments
$manualPaymentsStmt = $pdo->prepare("
    SELECT p.*,
           NULL AS booking_id,
           NULL AS food_order_id,
           'manual' AS payment_type,
           u.full_name AS user_name,
           u.email AS user_email
    FROM payments p
    LEFT JOIN users u ON p.user_id = u.id
    WHERE p.booking_id IS NULL 
      AND NOT EXISTS (SELECT 1 FROM food_payments fp WHERE fp.payment_id = p.id)
    ORDER BY p.created_at DESC
");
$manualPaymentsStmt->execute();
$manualPayments = $manualPaymentsStmt->fetchAll();

// Merge all payment types
$allPayments = array_merge($bookingPayments, $foodPayments, $manualPayments);

// Sort by created_at (most recent first)
usort($allPayments, function($a, $b) {
    return strtotime($b['created_at']) - strtotime($a['created_at']);
});

// Get statistics
$totalPaid = 0;
$totalPending = 0;
$totalRefunded = 0;
$totalFailed = 0;
$paymentCount = count($allPayments);
$paidCount = 0;
$pendingCount = 0;
$refundedCount = 0;
$failedCount = 0;

foreach ($allPayments as $p) {
    $amount = floatval($p['amount']);
    switch ($p['payment_status']) {
        case 'paid':
            $totalPaid += $amount;
            $paidCount++;
            break;
        case 'pending':
            $totalPending += $amount;
            $pendingCount++;
            break;
        case 'refunded':
            $totalRefunded += $amount;
            $refundedCount++;
            break;
        case 'failed':
            $totalFailed += $amount;
            $failedCount++;
            break;
    }
}

// Get food order statistics
$foodOrderCount = count($foodPayments);
$foodRevenue = array_sum(array_column(array_filter($foodPayments, function($p) { 
    return $p['payment_status'] === 'paid'; 
}), 'amount'));

// Get booking payment statistics
$bookingRevenue = array_sum(array_column(array_filter($bookingPayments, function($p) { 
    return $p['payment_status'] === 'paid'; 
}), 'amount'));

// Get manual payment statistics
$manualRevenue = array_sum(array_column(array_filter($manualPayments, function($p) { 
    return $p['payment_status'] === 'paid'; 
}), 'amount'));

// Group by payment method
$paymentMethods = [];
foreach ($allPayments as $p) {
    $method = $p['payment_method'] ?? 'cash';
    if (!isset($paymentMethods[$method])) {
        $paymentMethods[$method] = 0;
    }
    $paymentMethods[$method] += floatval($p['amount']);
}

// Group by date for today's summary
$today = date('Y-m-d');
$todayPayments = array_filter($allPayments, function($p) use ($today) {
    return date('Y-m-d', strtotime($p['created_at'])) === $today;
});
$todayTotal = array_sum(array_column($todayPayments, 'amount'));
$todayCount = count($todayPayments);

// Get this month's stats
$thisMonth = date('Y-m');
$monthPayments = array_filter($allPayments, function($p) use ($thisMonth) {
    return date('Y-m', strtotime($p['created_at'])) === $thisMonth;
});
$monthTotal = array_sum(array_column($monthPayments, 'amount'));
$monthCount = count($monthPayments);
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Payments - Bayawan Mini Hotel Admin</title>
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
      transition: all 0.3s ease;
    }
    
    .revenue-card:hover {
      transform: translateY(-5px);
      box-shadow: 0 15px 30px rgba(230, 126, 34, 0.15);
    }
    
    .revenue-card.success {
      border-bottom-color: var(--success);
    }
    
    .revenue-card.warning {
      border-bottom-color: var(--warning);
    }
    
    .revenue-card.info {
      border-bottom-color: var(--info);
    }
    
    .revenue-card.danger {
      border-bottom-color: var(--danger);
    }
    
    .revenue-card h5 {
      font-weight: 600;
      margin-bottom: 1rem;
    }
    
    .revenue-card .display-6 {
      font-size: 2.2rem;
      font-weight: 700;
    }
    
    /* Today's Summary Alert */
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
    
    /* Type Badges */
    .type-badge {
      display: inline-block;
      padding: 0.4rem 0.8rem;
      border-radius: 50px;
      font-size: 0.75rem;
      font-weight: 600;
      color: white;
      min-width: 70px;
      text-align: center;
      box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    }
    
    .type-booking {
      background: linear-gradient(135deg, var(--primary), var(--primary-dark));
    }
    
    .type-food {
      background: linear-gradient(135deg, var(--success), #2ecc71);
    }
    
    .type-manual {
      background: linear-gradient(135deg, var(--info), #2980b9);
    }
    
    /* Payment Method Badge */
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
    
    /* Payment Status Badges */
    .payment-badge {
      display: inline-block;
      padding: 0.5rem 1rem;
      border-radius: 50px;
      font-weight: 600;
      font-size: 0.75rem;
      min-width: 80px;
      text-align: center;
      color: white;
      box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    }
    
    .payment-paid { 
      background: linear-gradient(135deg, var(--success), #2ecc71); 
    }
    
    .payment-pending { 
      background: linear-gradient(135deg, var(--warning), var(--primary)); 
    }
    
    .payment-refunded { 
      background: linear-gradient(135deg, var(--info), #2980b9); 
    }
    
    .payment-failed { 
      background: linear-gradient(135deg, var(--danger), #c0392b); 
    }
    
    .payment-partial { 
      background: linear-gradient(135deg, #9b59b6, #8e44ad); 
    }
    
    /* Order Status Badge */
    .order-status-badge {
      display: inline-block;
      padding: 0.2rem 0.6rem;
      border-radius: 50px;
      font-size: 0.7rem;
      font-weight: 600;
      color: white;
      box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    }
    
    .status-pending { background: linear-gradient(135deg, #f39c12, var(--primary)); color: white; }
    .status-preparing { background: linear-gradient(135deg, #3498db, #2980b9); color: white; }
    .status-served { background: linear-gradient(135deg, #27ae60, #2ecc71); color: white; }
    .status-cancelled { background: linear-gradient(135deg, #e74c3c, #c0392b); color: white; }
    
    /* Payment Card (Mobile) */
    .payment-card {
      background: white;
      border-radius: 20px;
      padding: 1.2rem;
      margin-bottom: 1rem;
      border-left: 4px solid transparent;
      transition: transform 0.3s ease;
      box-shadow: 0 5px 15px rgba(0,0,0,0.08);
    }
    
    .payment-card:hover {
      transform: translateX(5px);
    }
    
    .payment-card.booking { border-left-color: var(--primary); }
    .payment-card.food { border-left-color: var(--success); }
    .payment-card.manual { border-left-color: var(--info); }
    
    .instruction-note {
      background: #f8f9fa;
      border-radius: 12px;
      padding: 0.5rem 1rem;
      font-size: 0.85rem;
      border-left: 3px solid var(--primary);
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
    
    .btn-outline-info {
      border: 2px solid var(--info);
      color: var(--info);
    }
    
    .btn-outline-info:hover {
      background: var(--info);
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
    
    .btn-sm {
      padding: 0.4rem 1rem;
      font-size: 0.8rem;
    }
    
    /* Status Dropdown */
    .status-dropdown {
      width: 100%;
      min-width: 100px;
      padding: 0.4rem 0.8rem;
      border-radius: 50px;
      border: 1px solid rgba(0,0,0,0.1);
      font-weight: 600;
      font-size: 0.8rem;
      cursor: pointer;
      color: white;
      margin-bottom: 0.25rem;
      box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    }
    
    .status-dropdown option {
      font-weight: 600;
      color: var(--gray-800);
      background: white;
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
    
    .modal-header.bg-success {
      background: linear-gradient(135deg, var(--success), #2ecc71) !important;
    }
    
    .modal-header.bg-warning {
      background: linear-gradient(135deg, #f39c12, var(--primary)) !important;
    }
    
    .modal-header.bg-info {
      background: linear-gradient(135deg, var(--info), #2980b9) !important;
    }
    
    .modal-header.bg-danger {
      background: linear-gradient(135deg, var(--danger), #c0392b) !important;
    }
    
    .modal-header .btn-close {
      filter: brightness(0) invert(1);
    }
    
    /* Action buttons group */
    .action-btns {
      display: flex;
      flex-direction: column;
      gap: 0.25rem;
      min-width: 100px;
    }
    
    .action-btn {
      padding: 0.25rem 0.5rem;
      font-size: 0.7rem;
      border-radius: 50px;
      text-decoration: none;
      text-align: center;
      transition: all 0.2s ease;
      display: inline-block;
    }
    
    .action-btn:hover {
      transform: translateY(-2px);
    }
    
    /* Card Footer */
    .card-footer {
      background: rgba(255,255,255,0.5);
      border-top: 1px solid rgba(0,0,0,0.05);
      padding: 1.5rem;
    }
    
    /* Payment Methods Summary */
    .method-summary {
      background: rgba(255,255,255,0.05);
      border-radius: 16px;
      padding: 1rem;
    }
    
    .method-item {
      display: flex;
      justify-content: space-between;
      align-items: center;
      padding: 0.5rem 0;
      border-bottom: 1px solid rgba(255,255,255,0.1);
    }
    
    .method-item:last-child {
      border-bottom: none;
    }
    
    /* Section IDs for scrolling */
    #stats, #revenue-summary, #today-summary, #filters, #transactions-table {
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
      
      .btn-group {
        flex-wrap: wrap;
      }
      
      .action-btns {
        min-width: 80px;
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
              <a class="dropdown-item active" href="payments.php">
                <i class="bi bi-cash-stack me-2"></i>Payments
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="reports.php">
                <i class="bi bi-graph-up me-2"></i>Reports
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="food-orders.php">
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
      <i class="bi bi-cash-stack me-2"></i><?= $greeting ?>, Admin <?= htmlspecialchars(explode(' ', $admin['full_name'])[0]) ?>!
    </div>
    <h1 class="display-4 fw-bold">Manage Payments</h1>
    <p class="lead">Track and manage all payment transactions at Bayawan Mini Hotel</p>
  </div>
</section>

<!-- Main Content -->
<div class="container mt-4 pb-5">

  <!-- Quick Navigation Bar - Movable/Clickable -->
  <div class="quick-nav" id="quickNav">
    <a href="#stats" class="quick-nav-item"><i class="bi bi-graph-up"></i> Statistics</a>
    <a href="#revenue-summary" class="quick-nav-item"><i class="bi bi-cash-stack"></i> Revenue</a>
    <a href="#today-summary" class="quick-nav-item"><i class="bi bi-calendar-day"></i> Today</a>
    <a href="#filters" class="quick-nav-item"><i class="bi bi-funnel"></i> Filters</a>
    <a href="#transactions-table" class="quick-nav-item"><i class="bi bi-list-columns"></i> Transactions</a>
  </div>

  <!-- Flash Messages -->
  <?php if (isset($_SESSION['payment_flash'])): ?>
    <div class="alert alert-<?= $_SESSION['payment_flash']['type'] === 'success' ? 'success' : 'danger' ?> alert-dismissible fade show" role="alert">
      <i class="bi bi-<?= $_SESSION['payment_flash']['type'] === 'success' ? 'check-circle' : 'exclamation-triangle' ?>-fill me-2"></i>
      <?= htmlspecialchars($_SESSION['payment_flash']['message']) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
    <?php unset($_SESSION['payment_flash']); ?>
  <?php endif; ?>

  <!-- Statistics Cards -->
  <div id="stats" class="row g-4 mb-5">
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-receipt"></i>
        </div>
        <div class="stat-value"><?= $paymentCount ?></div>
        <div class="stat-label">Total Transactions</div>
        <small class="text-muted"><?= count($bookingPayments) ?> bookings, <?= count($foodPayments) ?> food, <?= count($manualPayments) ?> manual</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-check-circle"></i>
        </div>
        <div class="stat-value"><?= $paidCount ?></div>
        <div class="stat-label">Paid</div>
        <small class="text-muted">Completed</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-clock-history"></i>
        </div>
        <div class="stat-value"><?= $pendingCount ?></div>
        <div class="stat-label">Pending</div>
        <small class="text-muted">Awaiting payment</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-cash-stack"></i>
        </div>
        <div class="stat-value">₱<?= number_format($totalPaid, 0) ?></div>
        <div class="stat-label">Total Revenue</div>
        <small class="text-muted">₱<?= number_format($foodRevenue, 0) ?> from food</small>
      </div>
    </div>
  </div>

  <!-- Revenue Summary -->
  <div id="revenue-summary" class="row g-4 mb-5">
    <div class="col-md-3">
      <div class="revenue-card success">
        <h5 class="text-success">
          <i class="bi bi-check-circle-fill me-2"></i>Paid Revenue
        </h5>
        <h2 class="display-6 fw-bold text-success">₱<?= number_format($totalPaid, 2) ?></h2>
        <small class="text-muted"><?= $paidCount ?> transactions</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="revenue-card warning">
        <h5 class="text-warning">
          <i class="bi bi-clock-history me-2"></i>Pending Revenue
        </h5>
        <h2 class="display-6 fw-bold text-warning">₱<?= number_format($totalPending, 2) ?></h2>
        <small class="text-muted"><?= $pendingCount ?> transactions</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="revenue-card info">
        <h5 class="text-info">
          <i class="bi bi-arrow-return-left me-2"></i>Refunded
        </h5>
        <h2 class="display-6 fw-bold text-info">₱<?= number_format($totalRefunded, 2) ?></h2>
        <small class="text-muted"><?= $refundedCount ?> refunds</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="revenue-card danger">
        <h5 class="text-danger">
          <i class="bi bi-exclamation-triangle-fill me-2"></i>Failed
        </h5>
        <h2 class="display-6 fw-bold text-danger">₱<?= number_format($totalFailed, 2) ?></h2>
        <small class="text-muted"><?= $failedCount ?> failed</small>
      </div>
    </div>
  </div>

  <!-- Today's Summary -->
  <div id="today-summary" class="today-summary">
    <div>
      <i class="bi bi-calendar-day me-2"></i>
      <strong>Today's Transactions:</strong> <?= $todayCount ?> payment(s) processed today
    </div>
    <div>
      <span class="badge bg-primary me-2">₱<?= number_format($todayTotal, 2) ?></span>
      <span class="badge bg-info">This Month: ₱<?= number_format($monthTotal, 2) ?></span>
    </div>
  </div>

  <!-- Payment Methods Summary -->
  <div class="method-summary mb-4">
    <div class="row">
      <?php foreach ($paymentMethods as $method => $amount): ?>
        <div class="col-md-3">
          <div class="method-item">
            <span class="text-white-50">
              <i class="bi bi-<?= $method === 'cash' ? 'cash' : ($method === 'gcash' ? 'phone' : ($method === 'bank_transfer' ? 'bank' : 'credit-card')) ?> me-2"></i>
              <?= ucfirst(str_replace('_', ' ', $method)) ?>
            </span>
            <span class="fw-bold text-white">₱<?= number_format($amount, 2) ?></span>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Filter Section -->
  <div id="filters" class="filter-section">
    <div class="row g-3 align-items-center">
      <div class="col-md-3">
        <input type="text" class="form-control" id="searchInput" placeholder="Search guest, food, or ID...">
      </div>
      <div class="col-md-2">
        <select class="form-select" id="typeFilter">
          <option value="">All Types</option>
          <option value="booking">Booking Payments</option>
          <option value="food">Food Orders</option>
          <option value="manual">Manual Payments</option>
        </select>
      </div>
      <div class="col-md-2">
        <select class="form-select" id="statusFilter">
          <option value="">All Status</option>
          <option value="paid">Paid</option>
          <option value="pending">Pending</option>
          <option value="refunded">Refunded</option>
          <option value="failed">Failed</option>
          <option value="partial">Partial</option>
        </select>
      </div>
      <div class="col-md-3">
        <select class="form-select" id="methodFilter">
          <option value="">All Methods</option>
          <option value="cash">Cash</option>
          <option value="gcash">GCash</option>
          <option value="bank_transfer">Bank Transfer</option>
          <option value="card">Card</option>
          <option value="paypal">PayPal</option>
        </select>
      </div>
      <div class="col-md-2">
        <button class="btn btn-primary w-100" onclick="applyFilters()">Apply Filters</button>
      </div>
    </div>
  </div>

  <!-- Mobile Card View (visible on small screens) -->
  <div class="d-block d-xl-none mb-4">
    <?php if (empty($allPayments)): ?>
      <div class="card">
        <div class="card-body text-center py-5">
          <i class="bi bi-cash-stack fs-1 text-muted d-block mb-3"></i>
          <h5>No payments recorded yet</h5>
          <p class="text-muted">Payments will appear here once bookings or food orders are created.</p>
        </div>
      </div>
    <?php else: ?>
      <?php foreach ($allPayments as $payment): ?>
        <div class="payment-card <?= $payment['payment_type'] ?>">
          <div class="d-flex justify-content-between align-items-start mb-2">
            <h6 class="mb-0">
              <span class="badge bg-secondary me-2">#<?= $payment['id'] ?></span>
              <span class="type-badge type-<?= $payment['payment_type'] ?>">
                <?= ucfirst($payment['payment_type']) ?>
              </span>
            </h6>
            <span class="payment-badge payment-<?= $payment['payment_status'] ?>">
              <?= ucfirst($payment['payment_status']) ?>
            </span>
          </div>
          
          <div class="row g-2 mb-2">
            <div class="col-6">
              <small class="text-muted d-block">
                <i class="bi bi-person"></i> <?= htmlspecialchars($payment['guest_name'] ?? $payment['customer_name'] ?? $payment['user_name'] ?? 'Guest') ?>
              </small>
              <small class="text-muted">
                <i class="bi bi-cash"></i> <?= ucfirst($payment['payment_method'] ?? 'cash') ?>
              </small>
            </div>
            <div class="col-6">
              <small class="text-muted d-block">
                <i class="bi bi-tag"></i> 
                <?= $payment['payment_type'] === 'booking' ? 'Room ' . ($payment['room_number'] ?? 'N/A') : 
                   ($payment['payment_type'] === 'food' ? 'Qty: ' . ($payment['quantity'] ?? 1) : 'Manual') ?>
              </small>
              <small class="text-muted">
                <i class="bi bi-calendar"></i> <?= date('M d, Y', strtotime($payment['created_at'])) ?>
              </small>
            </div>
          </div>
          
          <?php if ($payment['payment_type'] === 'food' && !empty($payment['special_instructions'])): ?>
            <div class="instruction-note mb-2">
              <i class="bi bi-chat-quote me-1"></i>
              <?= htmlspecialchars($payment['special_instructions']) ?>
            </div>
          <?php endif; ?>
          
          <div class="d-flex justify-content-between align-items-center mt-2">
            <div>
              <span class="fw-bold text-primary fs-5">₱<?= number_format($payment['amount'], 2) ?></span>
              <?php if ($payment['paid_at']): ?>
                <br><small class="text-muted">Paid: <?= date('M d, h:i A', strtotime($payment['paid_at'])) ?></small>
              <?php endif; ?>
            </div>
            <?php if ($payment['payment_type'] === 'food' && !empty($payment['order_status'])): ?>
              <span class="order-status-badge status-<?= $payment['order_status'] ?>">
                <?= ucfirst($payment['order_status']) ?>
              </span>
            <?php endif; ?>
          </div>
          
          <div class="mt-3">
            <div class="btn-group btn-group-sm w-100" role="group">
              <?php if ($payment['payment_type'] === 'booking' && !empty($payment['booking_id'])): ?>
                <a href="booking-view.php?id=<?= $payment['booking_id'] ?>" class="btn btn-outline-info">
                  <i class="bi bi-eye"></i> View
                </a>
              <?php elseif ($payment['payment_type'] === 'food' && !empty($payment['food_order_id'])): ?>
                <a href="food-order-view.php?id=<?= $payment['food_order_id'] ?>" class="btn btn-outline-info">
                  <i class="bi bi-eye"></i> View
                </a>
              <?php endif; ?>
              
              <button class="btn btn-outline-warning" onclick="openPaymentModal(<?= $payment['id'] ?>, '<?= $payment['payment_status'] ?>', '<?= htmlspecialchars($payment['guest_name'] ?? $payment['customer_name'] ?? $payment['user_name'] ?? 'this payment') ?>')">
                <i class="bi bi-arrow-repeat"></i> Status
              </button>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <!-- Desktop Table View -->
  <div id="transactions-table" class="card d-none d-xl-block">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-list-columns me-2"></i>All Transactions</h5>
      <div>
        <button class="btn btn-sm btn-outline-light" onclick="window.location.reload()">
          <i class="bi bi-arrow-clockwise me-1"></i>Refresh
        </button>
        <span class="badge bg-primary ms-2"><?= count($allPayments) ?> total</span>
      </div>
    </div>
    <div class="card-body p-0">
      <?php if (empty($allPayments)): ?>
        <div class="text-center py-5">
          <i class="bi bi-cash-stack fs-1 text-muted d-block mb-3"></i>
          <h5 class="text-muted">No payments recorded yet</h5>
          <p class="text-muted">Payments will appear here once bookings or food orders are created.</p>
        </div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-hover align-middle" id="paymentsTable">
            <thead>
              <tr>
                <th>ID</th>
                <th>Type</th>
                <th>Customer</th>
                <th>Details</th>
                <th>Amount</th>
                <th>Method</th>
                <th>Status</th>
                <th>Date</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($allPayments as $p): ?>
                <tr data-type="<?= $p['payment_type'] ?>" data-status="<?= $p['payment_status'] ?>" data-method="<?= $p['payment_method'] ?? 'cash' ?>">
                  <td><span class="fw-bold">#<?= $p['id'] ?></span></td>
                  <td>
                    <?php if ($p['payment_type'] === 'booking'): ?>
                      <span class="type-badge type-booking">Booking</span>
                    <?php elseif ($p['payment_type'] === 'food'): ?>
                      <span class="type-badge type-food">Food</span>
                    <?php else: ?>
                      <span class="type-badge type-manual">Manual</span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <strong><?= htmlspecialchars($p['guest_name'] ?? $p['customer_name'] ?? $p['user_name'] ?? 'Guest') ?></strong>
                    <br>
                    <small class="text-muted"><?= htmlspecialchars($p['guest_email'] ?? $p['customer_email'] ?? $p['user_email'] ?? '—') ?></small>
                  </td>
                  <td>
                    <?php if ($p['payment_type'] === 'booking'): ?>
                      <span class="badge bg-secondary">Room <?= htmlspecialchars($p['room_number'] ?? 'N/A') ?></span>
                      <small class="text-muted d-block"><?= htmlspecialchars($p['room_type'] ?? '') ?> (Floor <?= $p['floor'] ?? 1 ?>)</small>
                      <small class="text-muted">
                        <i class="bi bi-calendar"></i> <?= isset($p['check_in']) ? date('M d, Y', strtotime($p['check_in'])) : '—' ?>
                      </small>
                      <br><small class="badge bg-<?= $p['booking_status'] === 'confirmed' ? 'success' : ($p['booking_status'] === 'pending' ? 'warning' : 'secondary') ?>">
                        <?= ucfirst($p['booking_status'] ?? 'N/A') ?>
                      </small>
                    <?php elseif ($p['payment_type'] === 'food'): ?>
                      <strong><?= htmlspecialchars($p['food_name'] ?? 'Food Order') ?></strong>
                      <br>
                      <span class="badge bg-secondary">Qty: <?= $p['quantity'] ?? 1 ?></span>
                      <?php if (!empty($p['delivery_room'])): ?>
                        <span class="badge bg-info">Room <?= $p['delivery_room'] ?></span>
                      <?php endif; ?>
                      <?php if (!empty($p['order_status'])): ?>
                        <span class="order-status-badge status-<?= $p['order_status'] ?> ms-1">
                          <?= ucfirst($p['order_status']) ?>
                        </span>
                      <?php endif; ?>
                      <?php if (!empty($p['special_instructions'])): ?>
                        <br><small class="text-muted" title="<?= htmlspecialchars($p['special_instructions']) ?>">
                          <i class="bi bi-chat"></i> Note
                        </small>
                      <?php endif; ?>
                    <?php else: ?>
                      <span class="text-muted">Manual payment</span>
                    <?php endif; ?>
                  </td>
                  <td><span class="fw-bold text-primary">₱<?= number_format($p['amount'], 2) ?></span></td>
                  <td>
                    <span class="payment-method-badge">
                      <?= ucfirst(str_replace('_', ' ', $p['payment_method'] ?? 'cash')) ?>
                    </span>
                    <?php if (!empty($p['transaction_id'])): ?>
                      <br><small class="text-muted">Ref: <?= htmlspecialchars($p['transaction_id']) ?></small>
                    <?php endif; ?>
                  </td>
                  <td>
                    <span class="payment-badge payment-<?= $p['payment_status'] ?>">
                      <?= ucfirst($p['payment_status']) ?>
                    </span>
                    <?php if ($p['paid_at']): ?>
                      <br><small class="text-muted"><?= date('M d, Y', strtotime($p['paid_at'])) ?></small>
                    <?php endif; ?>
                  </td>
                  <td>
                    <small class="text-muted">
                      <?= date('M d, Y', strtotime($p['created_at'])) ?><br>
                      <?= date('h:i A', strtotime($p['created_at'])) ?>
                    </small>
                  </td>
                  <td>
                    <div class="action-btns">
                      <?php if ($p['payment_type'] === 'booking' && !empty($p['booking_id'])): ?>
                        <a href="booking-view.php?id=<?= $p['booking_id'] ?>" class="action-btn btn-outline-info" style="border: 1px solid #3498db; color: #3498db;">
                          <i class="bi bi-eye"></i> View
                        </a>
                      <?php elseif ($p['payment_type'] === 'food' && !empty($p['food_order_id'])): ?>
                        <a href="food-order-view.php?id=<?= $p['food_order_id'] ?>" class="action-btn btn-outline-info" style="border: 1px solid #3498db; color: #3498db;">
                          <i class="bi bi-eye"></i> View
                        </a>
                      <?php endif; ?>
                      
                      <button class="action-btn" style="background: linear-gradient(135deg, #f39c12, #e67e22); color: white; border: none;" onclick="openPaymentModal(<?= $p['id'] ?>, '<?= $p['payment_status'] ?>', '<?= htmlspecialchars($p['guest_name'] ?? $p['customer_name'] ?? $p['user_name'] ?? 'this payment') ?>')">
                        <i class="bi bi-arrow-repeat"></i> Update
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
            <div class="col-md-8 offset-md-4">
              <table class="table table-sm table-borderless mb-0">
                <tr>
                  <td class="fw-bold">Booking Revenue:</td>
                  <td class="text-primary fw-bold text-end">₱<?= number_format($bookingRevenue, 2) ?></td>
                </tr>
                <tr>
                  <td class="fw-bold">Food Revenue:</td>
                  <td class="text-success fw-bold text-end">₱<?= number_format($foodRevenue, 2) ?></td>
                </tr>
                <tr>
                  <td class="fw-bold">Manual Payments:</td>
                  <td class="text-info fw-bold text-end">₱<?= number_format($manualRevenue, 2) ?></td>
                </tr>
                <tr class="border-top">
                  <td class="fw-bold fs-6">Total Paid:</td>
                  <td class="text-primary fw-bold fs-5 text-end">₱<?= number_format($totalPaid, 2) ?></td>
                </tr>
                <tr>
                  <td class="fw-bold">Pending:</td>
                  <td class="text-warning fw-bold text-end">₱<?= number_format($totalPending, 2) ?></td>
                </tr>
                <tr>
                  <td class="fw-bold">Net Revenue:</td>
                  <td class="text-success fw-bold text-end">₱<?= number_format($totalPaid - $totalRefunded, 2) ?></td>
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

<!-- Update Payment Status Modal -->
<div class="modal fade" id="paymentModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-warning text-white">
        <h5 class="modal-title">
          <i class="bi bi-cash-stack me-2"></i>Update Payment Status
        </h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <form method="POST">
        <div class="modal-body">
          <input type="hidden" name="payment_id" id="payment_id">
          
          <p class="mb-3">Update payment status for <strong id="payment_description"></strong></p>
          
          <div class="mb-3">
            <label class="form-label fw-bold">Payment Status</label>
            <select name="payment_status" class="form-select" id="payment_status_select">
              <option value="pending">Pending</option>
              <option value="paid">Paid</option>
              <option value="partial">Partial</option>
              <option value="refunded">Refunded</option>
              <option value="failed">Failed</option>
            </select>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-warning">Update Payment</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Payment Modal
function openPaymentModal(paymentId, currentStatus, description) {
    document.getElementById('payment_id').value = paymentId;
    document.getElementById('payment_description').textContent = description;
    document.getElementById('payment_status_select').value = currentStatus;
    new bootstrap.Modal(document.getElementById('paymentModal')).show();
}

// Filter functionality
function applyFilters() {
    const searchTerm = document.getElementById('searchInput').value.toLowerCase();
    const typeFilter = document.getElementById('typeFilter').value.toLowerCase();
    const statusFilter = document.getElementById('statusFilter').value.toLowerCase();
    const methodFilter = document.getElementById('methodFilter').value.toLowerCase();
    
    // For mobile cards
    const cards = document.querySelectorAll('.payment-card');
    cards.forEach(card => {
        let showCard = true;
        const text = card.textContent.toLowerCase();
        
        if (searchTerm && !text.includes(searchTerm)) showCard = false;
        if (showCard && typeFilter && !card.classList.contains(typeFilter)) showCard = false;
        
        card.style.display = showCard ? '' : 'none';
    });
    
    // For table
    const table = document.getElementById('paymentsTable');
    if (table) {
        const rows = table.getElementsByTagName('tbody')[0].getElementsByTagName('tr');
        
        for (let row of rows) {
            let showRow = true;
            
            // Search filter
            if (searchTerm) {
                const text = row.textContent.toLowerCase();
                if (!text.includes(searchTerm)) {
                    showRow = false;
                }
            }
            
            // Type filter
            if (showRow && typeFilter) {
                const rowType = row.getAttribute('data-type');
                if (rowType !== typeFilter) {
                    showRow = false;
                }
            }
            
            // Status filter
            if (showRow && statusFilter) {
                const rowStatus = row.getAttribute('data-status');
                if (rowStatus !== statusFilter) {
                    showRow = false;
                }
            }
            
            // Method filter
            if (showRow && methodFilter) {
                const rowMethod = row.getAttribute('data-method');
                if (rowMethod !== methodFilter) {
                    showRow = false;
                }
            }
            
            row.style.display = showRow ? '' : 'none';
        }
    }
}

// Auto-hide alerts after 5 seconds
setTimeout(function() {
    document.querySelectorAll('.alert').forEach(function(alert) {
        let bsAlert = new bootstrap.Alert(alert);
        bsAlert.close();
    });
}, 5000);

// Event listeners for filters
document.getElementById('searchInput')?.addEventListener('keyup', applyFilters);
document.getElementById('typeFilter')?.addEventListener('change', applyFilters);
document.getElementById('statusFilter')?.addEventListener('change', applyFilters);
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