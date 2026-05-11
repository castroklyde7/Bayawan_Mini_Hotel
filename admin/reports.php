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

// Get date filters
$startDate = isset($_GET['start_date']) ? $_GET['start_date'] : date('Y-m-d', strtotime('-30 days'));
$endDate = isset($_GET['end_date']) ? $_GET['end_date'] : date('Y-m-d');

// Get report type
$reportType = isset($_GET['report_type']) ? $_GET['report_type'] : 'overview';

// ==================== OVERVIEW STATISTICS ====================
// Total bookings in date range
$bookingsStmt = $pdo->prepare("
    SELECT COUNT(*) as total, 
           SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
           SUM(CASE WHEN status = 'confirmed' THEN 1 ELSE 0 END) as confirmed,
           SUM(CASE WHEN status = 'checked_in' THEN 1 ELSE 0 END) as checked_in,
           SUM(CASE WHEN status = 'checked_out' THEN 1 ELSE 0 END) as checked_out,
           SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled,
           SUM(CASE WHEN status = 'no_show' THEN 1 ELSE 0 END) as no_show
    FROM bookings 
    WHERE DATE(created_at) BETWEEN ? AND ?
");
$bookingsStmt->execute([$startDate, $endDate]);
$bookingStats = $bookingsStmt->fetch(PDO::FETCH_ASSOC);

// Total revenue in date range
$revenueStmt = $pdo->prepare("
    SELECT SUM(amount) as total_revenue
    FROM payments 
    WHERE payment_status = 'paid' 
    AND DATE(paid_at) BETWEEN ? AND ?
");
$revenueStmt->execute([$startDate, $endDate]);
$totalRevenue = $revenueStmt->fetchColumn() ?: 0;

// Pending payments
$pendingPaymentsStmt = $pdo->prepare("
    SELECT SUM(amount) as pending_amount, COUNT(*) as pending_count
    FROM payments 
    WHERE payment_status = 'pending'
    AND DATE(created_at) BETWEEN ? AND ?
");
$pendingPaymentsStmt->execute([$startDate, $endDate]);
$pendingPayments = $pendingPaymentsStmt->fetch(PDO::FETCH_ASSOC);

// New users registered
$usersStmt = $pdo->prepare("
    SELECT COUNT(*) as new_users
    FROM users 
    WHERE role = 'guest'
    AND DATE(created_at) BETWEEN ? AND ?
");
$usersStmt->execute([$startDate, $endDate]);
$newUsers = $usersStmt->fetchColumn() ?: 0;

// Average booking value
$avgBookingStmt = $pdo->prepare("
    SELECT AVG(total_price) as avg_booking
    FROM bookings 
    WHERE DATE(created_at) BETWEEN ? AND ?
    AND status NOT IN ('cancelled', 'no_show')
");
$avgBookingStmt->execute([$startDate, $endDate]);
$avgBooking = $avgBookingStmt->fetchColumn() ?: 0;

// ==================== BOOKING REPORTS ====================
// Daily booking trend
$dailyBookingsStmt = $pdo->prepare("
    SELECT DATE(created_at) as date, 
           COUNT(*) as total,
           SUM(CASE WHEN status = 'confirmed' THEN 1 ELSE 0 END) as confirmed,
           SUM(CASE WHEN status = 'checked_in' THEN 1 ELSE 0 END) as checked_in,
           SUM(CASE WHEN status = 'checked_out' THEN 1 ELSE 0 END) as checked_out
    FROM bookings 
    WHERE DATE(created_at) BETWEEN ? AND ?
    GROUP BY DATE(created_at)
    ORDER BY date DESC
    LIMIT 30
");
$dailyBookingsStmt->execute([$startDate, $endDate]);
$dailyBookings = $dailyBookingsStmt->fetchAll(PDO::FETCH_ASSOC);

// Room popularity
$roomPopularityStmt = $pdo->prepare("
    SELECT r.room_number, r.room_type, r.floor, COUNT(b.id) as booking_count, SUM(b.total_price) as revenue
    FROM bookings b
    JOIN rooms r ON b.room_id = r.id
    WHERE DATE(b.created_at) BETWEEN ? AND ?
    GROUP BY b.room_id
    ORDER BY booking_count DESC
    LIMIT 10
");
$roomPopularityStmt->execute([$startDate, $endDate]);
$roomPopularity = $roomPopularityStmt->fetchAll(PDO::FETCH_ASSOC);

// ==================== PAYMENT REPORTS ====================
// Daily revenue
$dailyRevenueStmt = $pdo->prepare("
    SELECT DATE(paid_at) as date, 
           SUM(amount) as revenue,
           COUNT(*) as transaction_count,
           SUM(CASE WHEN payment_method = 'cash' THEN amount ELSE 0 END) as cash,
           SUM(CASE WHEN payment_method = 'gcash' THEN amount ELSE 0 END) as gcash,
           SUM(CASE WHEN payment_method = 'bank_transfer' THEN amount ELSE 0 END) as bank,
           SUM(CASE WHEN payment_method = 'card' THEN amount ELSE 0 END) as card
    FROM payments 
    WHERE payment_status = 'paid' 
    AND DATE(paid_at) BETWEEN ? AND ?
    GROUP BY DATE(paid_at)
    ORDER BY date DESC
    LIMIT 30
");
$dailyRevenueStmt->execute([$startDate, $endDate]);
$dailyRevenue = $dailyRevenueStmt->fetchAll(PDO::FETCH_ASSOC);

// Payment methods breakdown
$paymentMethodsStmt = $pdo->prepare("
    SELECT payment_method, 
           COUNT(*) as count, 
           SUM(amount) as total
    FROM payments 
    WHERE DATE(created_at) BETWEEN ? AND ?
    GROUP BY payment_method
    ORDER BY total DESC
");
$paymentMethodsStmt->execute([$startDate, $endDate]);
$paymentMethods = $paymentMethodsStmt->fetchAll(PDO::FETCH_ASSOC);

// ==================== FOOD ORDER REPORTS ====================
// Food orders statistics
$foodOrdersStmt = $pdo->prepare("
    SELECT COUNT(*) as total_orders,
           SUM(CASE WHEN order_status = 'pending' THEN 1 ELSE 0 END) as pending,
           SUM(CASE WHEN order_status = 'preparing' THEN 1 ELSE 0 END) as preparing,
           SUM(CASE WHEN order_status = 'served' THEN 1 ELSE 0 END) as served,
           SUM(CASE WHEN order_status = 'cancelled' THEN 1 ELSE 0 END) as cancelled,
           SUM(total_amount) as total_revenue
    FROM food_orders 
    WHERE DATE(order_date) BETWEEN ? AND ?
");
$foodOrdersStmt->execute([$startDate, $endDate]);
$foodStats = $foodOrdersStmt->fetch(PDO::FETCH_ASSOC);

// Food revenue
$foodRevenue = $foodStats['total_revenue'] ?? 0;

// Daily food orders
$dailyFoodStmt = $pdo->prepare("
    SELECT DATE(order_date) as date, 
           COUNT(*) as order_count,
           SUM(total_amount) as revenue
    FROM food_orders 
    WHERE DATE(order_date) BETWEEN ? AND ?
    GROUP BY DATE(order_date)
    ORDER BY date DESC
    LIMIT 30
");
$dailyFoodStmt->execute([$startDate, $endDate]);
$dailyFood = $dailyFoodStmt->fetchAll(PDO::FETCH_ASSOC);

// Popular food items
$popularFoodsStmt = $pdo->prepare("
    SELECT food_name, SUM(quantity) as total_quantity, COUNT(*) as order_count, SUM(total_amount) as revenue
    FROM food_orders 
    WHERE DATE(order_date) BETWEEN ? AND ?
    GROUP BY food_name
    ORDER BY total_quantity DESC
    LIMIT 10
");
$popularFoodsStmt->execute([$startDate, $endDate]);
$popularFoods = $popularFoodsStmt->fetchAll(PDO::FETCH_ASSOC);

// ==================== REVIEWS REPORTS ====================
$reviewsStmt = $pdo->prepare("
    SELECT COUNT(*) as total_reviews,
           AVG(rating) as avg_rating,
           SUM(CASE WHEN is_approved = 1 THEN 1 ELSE 0 END) as approved,
           SUM(CASE WHEN is_approved = 0 THEN 1 ELSE 0 END) as pending_approval
    FROM reviews 
    WHERE DATE(created_at) BETWEEN ? AND ?
");
$reviewsStmt->execute([$startDate, $endDate]);
$reviewStats = $reviewsStmt->fetch(PDO::FETCH_ASSOC);

// ==================== USER ACTIVITY REPORTS ====================
// Top guests by bookings
$topGuestsStmt = $pdo->prepare("
    SELECT u.id, u.full_name, u.email, u.phone, 
           COUNT(b.id) as booking_count, 
           SUM(b.total_price) as total_spent,
           MAX(b.created_at) as last_booking
    FROM users u
    JOIN bookings b ON u.id = b.user_id
    WHERE DATE(b.created_at) BETWEEN ? AND ?
    GROUP BY u.id
    ORDER BY booking_count DESC
    LIMIT 10
");
$topGuestsStmt->execute([$startDate, $endDate]);
$topGuests = $topGuestsStmt->fetchAll(PDO::FETCH_ASSOC);

// New users registrations by day
$dailyUsersStmt = $pdo->prepare("
    SELECT DATE(created_at) as date, COUNT(*) as count
    FROM users 
    WHERE role = 'guest'
    AND DATE(created_at) BETWEEN ? AND ?
    GROUP BY DATE(created_at)
    ORDER BY date DESC
    LIMIT 30
");
$dailyUsersStmt->execute([$startDate, $endDate]);
$dailyUsers = $dailyUsersStmt->fetchAll(PDO::FETCH_ASSOC);

// ==================== OCCUPANCY REPORTS ====================
// Average occupancy rate
$occupancyStmt = $pdo->prepare("
    SELECT 
        AVG(occupied_rooms / total_rooms) * 100 as avg_occupancy,
        SUM(revenue) as total_revenue,
        SUM(check_ins) as total_checkins,
        SUM(check_outs) as total_checkouts
    FROM daily_occupancy 
    WHERE date BETWEEN ? AND ?
");
$occupancyStmt->execute([$startDate, $endDate]);
$occupancyStats = $occupancyStmt->fetch(PDO::FETCH_ASSOC);

// ==================== ROOM CHANGE REQUESTS ====================
$roomChangeStmt = $pdo->prepare("
    SELECT COUNT(*) as total_requests,
           SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_requests,
           SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved_requests,
           SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected_requests
    FROM room_change_requests 
    WHERE DATE(created_at) BETWEEN ? AND ?
");
$roomChangeStmt->execute([$startDate, $endDate]);
$roomChangeStats = $roomChangeStmt->fetch(PDO::FETCH_ASSOC);

// ==================== STAY EXTENSIONS ====================
$extensionsStmt = $pdo->prepare("
    SELECT COUNT(*) as total_extensions,
           SUM(days_extended) as total_days,
           SUM(additional_cost) as total_additional_revenue
    FROM stay_extensions 
    WHERE DATE(created_at) BETWEEN ? AND ?
");
$extensionsStmt->execute([$startDate, $endDate]);
$extensionStats = $extensionsStmt->fetch(PDO::FETCH_ASSOC);

// Calculate totals
$totalBookings = $bookingStats['total'] ?? 0;
$totalFoodOrders = $foodStats['total_orders'] ?? 0;
$grandTotal = $totalRevenue + $foodRevenue + ($extensionStats['total_additional_revenue'] ?? 0);
$totalReviews = $reviewStats['total_reviews'] ?? 0;
$avgRating = $reviewStats['avg_rating'] ?? 0;

// Handle print view
$printView = isset($_GET['print']) ? true : false;
if ($printView) {
    // Override for print view
    $printTitle = "Bayawan Mini Hotel - " . ucfirst($reportType) . " Report";
    $printPeriod = "Period: " . date('M d, Y', strtotime($startDate)) . " to " . date('M d, Y', strtotime($endDate));
    $printDate = "Generated on: " . date('F d, Y h:i A');
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= $printView ? $printTitle : 'Reports & Analytics - Bayawan Mini Hotel Admin' ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  
  <?php if ($printView): ?>
  <!-- Print-specific styles -->
  <style>
    body {
      background: white;
      color: black;
      font-family: 'Inter', sans-serif;
      padding: 20px;
    }
    
    .no-print, .navbar, .hero, .filter-section, .report-tab, 
    .btn, .developer-credit, .back-button, footer, 
    .quick-nav, .dropdown, .nav-item {
      display: none !important;
    }
    
    .print-header {
      text-align: center;
      margin-bottom: 30px;
      padding-bottom: 20px;
      border-bottom: 2px solid #e67e22;
    }
    
    .print-header h1 {
      color: #e67e22;
      font-weight: 800;
      margin-bottom: 5px;
    }
    
    .print-header .hotel-name {
      font-size: 1.2rem;
      font-weight: 600;
      color: #333;
    }
    
    .print-header .date-range {
      color: #666;
      font-size: 0.9rem;
    }
    
    .print-header .generated {
      color: #999;
      font-size: 0.8rem;
      margin-top: 10px;
    }
    
    .card {
      border: 1px solid #ddd;
      border-radius: 8px;
      margin-bottom: 20px;
      page-break-inside: avoid;
      background: white;
      box-shadow: none;
    }
    
    .card-header {
      background: #f8f9fa;
      border-bottom: 2px solid #e67e22;
      padding: 12px 15px;
      font-weight: 700;
    }
    
    .card-body {
      padding: 15px;
    }
    
    .table {
      width: 100%;
      border-collapse: collapse;
    }
    
    .table th {
      background: #e67e22;
      color: white;
      padding: 10px;
      font-size: 0.85rem;
    }
    
    .table td {
      padding: 8px 10px;
      border-bottom: 1px solid #eee;
    }
    
    .stat-card {
      background: #f8f9fa;
      border: 1px solid #ddd;
      border-radius: 8px;
      padding: 15px;
      text-align: center;
      margin-bottom: 15px;
    }
    
    .stat-value {
      font-size: 2rem;
      font-weight: 800;
      color: #e67e22;
    }
    
    .stat-label {
      font-size: 0.9rem;
      text-transform: uppercase;
      color: #666;
    }
    
    .badge {
      padding: 5px 10px;
      border-radius: 4px;
      font-size: 0.75rem;
      font-weight: 600;
      background: #e67e22;
      color: white;
    }
    
    .badge.bg-success { background: #27ae60; }
    .badge.bg-warning { background: #f39c12; }
    .badge.bg-info { background: #3498db; }
    .badge.bg-primary { background: #e67e22; }
    
    .progress {
      height: 20px;
      background: #eee;
      border-radius: 4px;
    }
    
    .progress-bar {
      background: #27ae60;
      color: white;
      font-size: 0.75rem;
      line-height: 20px;
      padding-left: 5px;
    }
    
    .print-footer {
      text-align: center;
      margin-top: 40px;
      padding-top: 20px;
      border-top: 1px solid #ddd;
      font-size: 0.8rem;
      color: #999;
    }
    
    @media print {
      body {
        background: white;
        padding: 0.5in;
      }
      
      .card {
        break-inside: avoid;
      }
      
      .table td, .table th {
        background: white !important;
        color: black !important;
      }
      
      .table th {
        background: #e67e22 !important;
        color: white !important;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
      }
      
      .badge, .stat-card, .progress-bar {
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
      }
    }
  </style>
  <?php else: ?>
  <!-- Regular styles (your existing CSS) -->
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
    
    /* Hero Section - Fixed for dropdown clickability */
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
    
    .filter-section .form-label {
      color: white;
      font-weight: 600;
      font-size: 0.9rem;
      margin-bottom: 0.3rem;
    }
    
    /* Report Tabs */
    .report-tab {
      background: rgba(255,255,255,0.1);
      backdrop-filter: blur(10px);
      border-radius: 60px;
      padding: 0.5rem;
      display: inline-flex;
      margin-bottom: 2rem;
      flex-wrap: wrap;
      justify-content: center;
      border: 1px solid rgba(255,255,255,0.1);
    }
    
    .report-tab-link {
      padding: 0.7rem 1.8rem;
      border-radius: 50px;
      color: white;
      text-decoration: none;
      transition: all 0.3s ease;
      font-size: 0.9rem;
      font-weight: 600;
    }
    
    .report-tab-link.active {
      background: linear-gradient(135deg, var(--primary), var(--primary-dark));
      color: white;
      box-shadow: 0 5px 15px rgba(230, 126, 34, 0.3);
    }
    
    .report-tab-link:hover:not(.active) {
      background: rgba(255,255,255,0.15);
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
    
    /* Badges */
    .badge {
      padding: 0.5rem 1rem;
      border-radius: 50px;
      font-weight: 600;
      font-size: 0.75rem;
    }
    
    .badge.bg-primary { background: linear-gradient(135deg, var(--primary), var(--primary-dark)) !important; }
    .badge.bg-success { background: linear-gradient(135deg, var(--success), #2ecc71) !important; }
    .badge.bg-warning { background: linear-gradient(135deg, var(--warning), var(--primary)) !important; }
    .badge.bg-info { background: linear-gradient(135deg, var(--info), #2980b9) !important; }
    .badge.bg-danger { background: linear-gradient(135deg, var(--danger), #c0392b) !important; }
    
    /* Progress Bar */
    .progress {
      height: 20px;
      border-radius: 10px;
      background: rgba(0,0,0,0.05);
    }
    
    .progress-bar {
      border-radius: 10px;
      font-size: 0.75rem;
      font-weight: 600;
    }
    
    .progress-bar.bg-success { background: linear-gradient(90deg, var(--success), #2ecc71) !important; }
    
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
    
    .btn-success {
      background: linear-gradient(135deg, var(--success), #2ecc71);
      border: none;
      box-shadow: 0 8px 20px rgba(39, 174, 96, 0.3);
    }
    
    .btn-success:hover {
      transform: translateY(-3px);
      box-shadow: 0 15px 30px rgba(39, 174, 96, 0.4);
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
    
    .btn-lg {
      padding: 0.8rem 2.5rem;
      font-size: 1rem;
    }
    
    /* Summary Badge */
    .summary-badge {
      font-size: 0.9rem;
      padding: 0.5rem 1rem;
      border-radius: 50px;
      font-weight: 600;
    }
    
    /* Section IDs for scrolling */
    #date-filter, #report-tabs, #overview-stats, #daily-trend, #popular-items {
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
      
      .report-tab-link {
        padding: 0.5rem 1rem;
        font-size: 0.8rem;
      }
      
      .table {
        font-size: 0.85rem;
      }
      
      .quick-nav-item {
        padding: 0.5rem 1rem;
        font-size: 0.85rem;
      }
      
      .dropdown-menu {
        background: rgba(26, 37, 47, 0.98);
        border: none;
        border-radius: 0;
        margin-top: 0;
      }
    }
  </style>
  <?php endif; ?>
</head>
<body>

<?php if ($printView): ?>
  <!-- Print View Content -->
  <div class="print-header">
    <h1><?= ucfirst($reportType) ?> Report</h1>
    <div class="hotel-name">Bayawan Mini Hotel</div>
    <div class="date-range"><?= $printPeriod ?></div>
    <div class="generated"><?= $printDate ?></div>
  </div>

  <?php if ($reportType == 'overview'): ?>
    <!-- Overview Report Print View -->
    <div class="row">
      <?php 
      $overviewStats = [
        ['label' => 'Total Bookings', 'value' => $totalBookings],
        ['label' => 'Food Orders', 'value' => $totalFoodOrders],
        ['label' => 'Total Revenue', 'value' => '₱' . number_format($grandTotal, 0)],
        ['label' => 'New Users', 'value' => $newUsers],
        ['label' => 'Avg. Booking', 'value' => '₱' . number_format($avgBooking, 0)],
        ['label' => 'Reviews', 'value' => $totalReviews]
      ];
      foreach ($overviewStats as $stat): ?>
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-value"><?= $stat['value'] ?></div>
            <div class="stat-label"><?= $stat['label'] ?></div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <!-- Daily Trend Table -->
    <div class="card">
      <div class="card-header">Daily Booking Trend</div>
      <div class="card-body p-0">
        <table class="table">
          <thead>
            <tr>
              <th>Date</th>
              <th>Total Bookings</th>
              <th>Confirmed</th>
              <th>Checked In</th>
              <th>Checked Out</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($dailyBookings as $day): ?>
              <tr>
                <td><?= date('M d, Y', strtotime($day['date'])) ?></td>
                <td><strong><?= $day['total'] ?></strong></td>
                <td><span class="badge bg-success"><?= $day['confirmed'] ?? 0 ?></span></td>
                <td><span class="badge bg-info"><?= $day['checked_in'] ?? 0 ?></span></td>
                <td><span class="badge bg-secondary"><?= $day['checked_out'] ?? 0 ?></span></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Popular Rooms -->
    <div class="card">
      <div class="card-header">Most Popular Rooms</div>
      <div class="card-body p-0">
        <table class="table">
          <thead>
            <tr>
              <th>Room</th>
              <th>Floor</th>
              <th>Type</th>
              <th>Bookings</th>
              <th>Revenue</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($roomPopularity as $room): ?>
              <tr>
                <td><strong><?= $room['room_number'] ?></strong></td>
                <td>Floor <?= $room['floor'] ?? 1 ?></td>
                <td><?= ucfirst(str_replace('_', ' ', $room['room_type'])) ?></td>
                <td><span class="badge bg-primary"><?= $room['booking_count'] ?></span></td>
                <td><strong>₱<?= number_format($room['revenue'] ?? 0, 2) ?></strong></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Payment Methods -->
    <div class="card">
      <div class="card-header">Payment Methods</div>
      <div class="card-body p-0">
        <table class="table">
          <thead>
            <tr>
              <th>Method</th>
              <th>Transactions</th>
              <th>Total</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($paymentMethods as $method): ?>
              <tr>
                <td><?= ucfirst(str_replace('_', ' ', $method['payment_method'] ?? 'cash')) ?></td>
                <td><?= $method['count'] ?></td>
                <td><strong>₱<?= number_format($method['total'], 2) ?></strong></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

  <?php elseif ($reportType == 'bookings'): ?>
    <!-- Bookings Report Print View -->
    <div class="row">
      <?php 
      $bookingStatsArray = [
        ['label' => 'Total Bookings', 'value' => $bookingStats['total'] ?? 0],
        ['label' => 'Confirmed', 'value' => $bookingStats['confirmed'] ?? 0],
        ['label' => 'Checked In', 'value' => $bookingStats['checked_in'] ?? 0],
        ['label' => 'Checked Out', 'value' => $bookingStats['checked_out'] ?? 0],
        ['label' => 'Pending', 'value' => $bookingStats['pending'] ?? 0],
        ['label' => 'Cancelled', 'value' => $bookingStats['cancelled'] ?? 0],
        ['label' => 'No Show', 'value' => $bookingStats['no_show'] ?? 0]
      ];
      foreach ($bookingStatsArray as $stat): ?>
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-value"><?= $stat['value'] ?></div>
            <div class="stat-label"><?= $stat['label'] ?></div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <!-- Detailed Bookings Table -->
    <div class="card">
      <div class="card-header">Booking Details</div>
      <div class="card-body p-0">
        <table class="table">
          <thead>
            <tr>
              <th>ID</th>
              <th>Guest</th>
              <th>Room</th>
              <th>Floor</th>
              <th>Check In</th>
              <th>Check Out</th>
              <th>Nights</th>
              <th>Total</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            <?php
            $detailedBookings = $pdo->prepare("
                SELECT b.*, u.full_name, u.email, r.room_number, r.room_type, r.floor,
                       DATEDIFF(b.check_out, b.check_in) as nights
                FROM bookings b
                LEFT JOIN users u ON b.user_id = u.id
                LEFT JOIN rooms r ON b.room_id = r.id
                WHERE DATE(b.created_at) BETWEEN ? AND ?
                ORDER BY b.created_at DESC
                LIMIT 50
            ");
            $detailedBookings->execute([$startDate, $endDate]);
            $detailedBookings = $detailedBookings->fetchAll(PDO::FETCH_ASSOC);
            foreach ($detailedBookings as $booking): ?>
              <tr>
                <td><strong>#<?= $booking['id'] ?></strong></td>
                <td><?= htmlspecialchars($booking['full_name'] ?? 'N/A') ?></td>
                <td><?= htmlspecialchars($booking['room_number'] ?? 'N/A') ?></td>
                <td>Floor <?= $booking['floor'] ?? 1 ?></td>
                <td><?= date('M d, Y', strtotime($booking['check_in'])) ?></td>
                <td><?= date('M d, Y', strtotime($booking['check_out'])) ?></td>
                <td><?= $booking['nights'] ?></td>
                <td><strong>₱<?= number_format($booking['total_price'], 2) ?></strong></td>
                <td><span class="badge bg-<?= 
                  $booking['status'] === 'confirmed' ? 'success' : 
                  ($booking['status'] === 'pending' ? 'warning' : 
                  ($booking['status'] === 'checked_in' ? 'info' : 
                  ($booking['status'] === 'checked_out' ? 'secondary' : 
                  ($booking['status'] === 'cancelled' ? 'danger' : 'dark')))) 
                ?>"><?= ucfirst(str_replace('_', ' ', $booking['status'])) ?></span></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

  <?php elseif ($reportType == 'payments'): ?>
    <!-- Payments Report Print View -->
    <div class="row">
      <?php 
      $paymentStatsArray = [
        ['label' => 'Paid Revenue', 'value' => '₱' . number_format($totalRevenue, 2)],
        ['label' => 'Pending Amount', 'value' => '₱' . number_format($pendingPayments['pending_amount'] ?? 0, 2)],
        ['label' => 'Pending Count', 'value' => $pendingPayments['pending_count'] ?? 0],
        ['label' => 'Food Revenue', 'value' => '₱' . number_format($foodRevenue, 2)],
        ['label' => 'Extension Revenue', 'value' => '₱' . number_format($extensionStats['total_additional_revenue'] ?? 0, 2)]
      ];
      foreach ($paymentStatsArray as $stat): ?>
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-value"><?= $stat['value'] ?></div>
            <div class="stat-label"><?= $stat['label'] ?></div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <!-- Daily Revenue Table -->
    <div class="card">
      <div class="card-header">Daily Revenue</div>
      <div class="card-body p-0">
        <table class="table">
          <thead>
            <tr>
              <th>Date</th>
              <th>Transactions</th>
              <th>Cash</th>
              <th>GCash</th>
              <th>Bank</th>
              <th>Card</th>
              <th>Total</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($dailyRevenue as $day): ?>
              <tr>
                <td><?= date('M d, Y', strtotime($day['date'])) ?></td>
                <td><span class="badge bg-info"><?= $day['transaction_count'] ?></span></td>
                <td>₱<?= number_format($day['cash'] ?? 0, 2) ?></td>
                <td>₱<?= number_format($day['gcash'] ?? 0, 2) ?></td>
                <td>₱<?= number_format($day['bank'] ?? 0, 2) ?></td>
                <td>₱<?= number_format($day['card'] ?? 0, 2) ?></td>
                <td><strong>₱<?= number_format($day['revenue'], 2) ?></strong></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

  <?php elseif ($reportType == 'food'): ?>
    <!-- Food Orders Report Print View -->
    <div class="row">
      <?php 
      $foodStatsArray = [
        ['label' => 'Total Orders', 'value' => $foodStats['total_orders'] ?? 0],
        ['label' => 'Pending', 'value' => $foodStats['pending'] ?? 0],
        ['label' => 'Preparing', 'value' => $foodStats['preparing'] ?? 0],
        ['label' => 'Served', 'value' => $foodStats['served'] ?? 0],
        ['label' => 'Cancelled', 'value' => $foodStats['cancelled'] ?? 0],
        ['label' => 'Revenue', 'value' => '₱' . number_format($foodRevenue, 2)]
      ];
      foreach ($foodStatsArray as $stat): ?>
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-value"><?= $stat['value'] ?></div>
            <div class="stat-label"><?= $stat['label'] ?></div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <!-- Popular Food Items -->
    <div class="card">
      <div class="card-header">Most Popular Food Items</div>
      <div class="card-body p-0">
        <table class="table">
          <thead>
            <tr>
              <th>Food Item</th>
              <th>Orders</th>
              <th>Total Quantity</th>
              <th>Revenue</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($popularFoods as $food): ?>
              <tr>
                <td><strong><?= $food['food_name'] ?></strong></td>
                <td><span class="badge bg-primary"><?= $food['order_count'] ?></span></td>
                <td><?= $food['total_quantity'] ?></td>
                <td>₱<?= number_format($food['revenue'] ?? 0, 2) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

  <?php elseif ($reportType == 'users'): ?>
    <!-- User Activity Report Print View -->
    <div class="row">
      <?php 
      $userStatsArray = [
        ['label' => 'New Users', 'value' => $newUsers],
        ['label' => 'Total Reviews', 'value' => $totalReviews],
        ['label' => 'Avg. Rating', 'value' => number_format($avgRating, 1) . ' ⭐'],
        ['label' => 'Room Change Requests', 'value' => $roomChangeStats['total_requests'] ?? 0],
        ['label' => 'Stay Extensions', 'value' => $extensionStats['total_extensions'] ?? 0],
        ['label' => 'Extension Days', 'value' => $extensionStats['total_days'] ?? 0]
      ];
      foreach ($userStatsArray as $stat): ?>
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-value"><?= $stat['value'] ?></div>
            <div class="stat-label"><?= $stat['label'] ?></div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <!-- Top Guests Table -->
    <div class="card">
      <div class="card-header">Top Guests by Bookings</div>
      <div class="card-body p-0">
        <table class="table">
          <thead>
            <tr>
              <th>Rank</th>
              <th>Guest Name</th>
              <th>Email</th>
              <th>Phone</th>
              <th>Bookings</th>
              <th>Total Spent</th>
              <th>Last Booking</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($topGuests as $index => $guest): ?>
              <tr>
                <td><span class="badge bg-secondary">#<?= $index + 1 ?></span></td>
                <td><strong><?= htmlspecialchars($guest['full_name'] ?? 'N/A') ?></strong></td>
                <td><?= htmlspecialchars($guest['email'] ?? 'N/A') ?></td>
                <td><?= htmlspecialchars($guest['phone'] ?? 'N/A') ?></td>
                <td><span class="badge bg-primary"><?= $guest['booking_count'] ?></span></td>
                <td><strong>₱<?= number_format($guest['total_spent'], 2) ?></strong></td>
                <td><?= $guest['last_booking'] ? date('M d, Y', strtotime($guest['last_booking'])) : 'N/A' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- New Users Table -->
    <div class="card">
      <div class="card-header">New User Registrations</div>
      <div class="card-body p-0">
        <table class="table">
          <thead>
            <tr>
              <th>Name</th>
              <th>Email</th>
              <th>Phone</th>
              <th>Registered</th>
            </tr>
          </thead>
          <tbody>
            <?php
            $newUsersList = $pdo->prepare("
                SELECT * FROM users 
                WHERE role = 'guest'
                AND DATE(created_at) BETWEEN ? AND ?
                ORDER BY created_at DESC
                LIMIT 50
            ");
            $newUsersList->execute([$startDate, $endDate]);
            $newUsersList = $newUsersList->fetchAll(PDO::FETCH_ASSOC);
            foreach ($newUsersList as $user): ?>
              <tr>
                <td><strong><?= htmlspecialchars($user['full_name'] ?? 'N/A') ?></strong></td>
                <td><?= htmlspecialchars($user['email'] ?? 'N/A') ?></td>
                <td><?= htmlspecialchars($user['phone'] ?? 'N/A') ?></td>
                <td><?= date('M d, Y', strtotime($user['created_at'])) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>

  <div class="print-footer">
    <p>Bayawan Mini Hotel - Official Report • Generated on <?= date('F d, Y h:i A') ?></p>
  </div>

  <script>
    window.onload = function() {
      window.print();
    }
  </script>

<?php else: ?>
  <!-- Regular View Content -->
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
                <a class="dropdown-item active" href="reports.php">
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
        <i class="bi bi-graph-up me-2"></i><?= $greeting ?>, Admin <?= htmlspecialchars(explode(' ', $admin['full_name'])[0]) ?>!
      </div>
      <h1 class="display-4 fw-bold">Reports & Analytics</h1>
      <p class="lead">Track performance, revenue, and business insights at Bayawan Mini Hotel</p>
    </div>
  </section>

  <!-- Main Content -->
  <div class="container mt-4 pb-5">

    <!-- Quick Navigation Bar - Movable/Clickable -->
    <div class="quick-nav" id="quickNav">
      <a href="#date-filter" class="quick-nav-item"><i class="bi bi-calendar-range"></i> Date Range</a>
      <a href="#report-tabs" class="quick-nav-item"><i class="bi bi-pie-chart"></i> Report Types</a>
      <a href="#overview-stats" class="quick-nav-item"><i class="bi bi-graph-up"></i> Statistics</a>
      <a href="#daily-trend" class="quick-nav-item"><i class="bi bi-calendar-week"></i> Daily Trend</a>
      <a href="#popular-items" class="quick-nav-item"><i class="bi bi-star"></i> Popular</a>
    </div>

    <!-- Date Filter Section -->
    <div id="date-filter" class="filter-section">
      <form method="GET" action="" class="row g-3 align-items-end">
        <div class="col-md-4">
          <label class="form-label">START DATE</label>
          <input type="date" name="start_date" class="form-control" value="<?= $startDate ?>" required>
        </div>
        <div class="col-md-4">
          <label class="form-label">END DATE</label>
          <input type="date" name="end_date" class="form-control" value="<?= $endDate ?>" required>
        </div>
        <div class="col-md-4">
          <button type="submit" class="btn btn-primary w-100 py-3">Generate Report</button>
        </div>
      </form>
    </div>

    <!-- Report Tabs -->
    <div id="report-tabs" class="text-center mb-4">
      <div class="report-tab">
        <a href="?start_date=<?= $startDate ?>&end_date=<?= $endDate ?>&report_type=overview" class="report-tab-link <?= $reportType == 'overview' ? 'active' : '' ?>">Overview</a>
        <a href="?start_date=<?= $startDate ?>&end_date=<?= $endDate ?>&report_type=bookings" class="report-tab-link <?= $reportType == 'bookings' ? 'active' : '' ?>">Bookings</a>
        <a href="?start_date=<?= $startDate ?>&end_date=<?= $endDate ?>&report_type=payments" class="report-tab-link <?= $reportType == 'payments' ? 'active' : '' ?>">Payments</a>
        <a href="?start_date=<?= $startDate ?>&end_date=<?= $endDate ?>&report_type=food" class="report-tab-link <?= $reportType == 'food' ? 'active' : '' ?>">Food Orders</a>
        <a href="?start_date=<?= $startDate ?>&end_date=<?= $endDate ?>&report_type=users" class="report-tab-link <?= $reportType == 'users' ? 'active' : '' ?>">User Activity</a>
      </div>
    </div>

    <?php if ($reportType == 'overview'): ?>
      <!-- ==================== OVERVIEW REPORT ==================== -->
      <div id="overview-stats" class="row g-4 mb-4">
        <div class="col-md-3">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-calendar-check"></i>
            </div>
            <div class="stat-value"><?= $totalBookings ?></div>
            <div class="stat-label">Total Bookings</div>
            <small class="text-muted"><?= $bookingStats['confirmed'] ?? 0 ?> confirmed</small>
          </div>
        </div>
        <div class="col-md-3">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-basket"></i>
            </div>
            <div class="stat-value"><?= $totalFoodOrders ?></div>
            <div class="stat-label">Food Orders</div>
            <small class="text-muted"><?= $foodStats['served'] ?? 0 ?> served</small>
          </div>
        </div>
        <div class="col-md-3">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-cash-stack"></i>
            </div>
            <div class="stat-value">₱<?= number_format($grandTotal, 0) ?></div>
            <div class="stat-label">Total Revenue</div>
            <small class="text-muted">₱<?= number_format($totalRevenue, 0) ?> bookings</small>
          </div>
        </div>
        <div class="col-md-3">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-people"></i>
            </div>
            <div class="stat-value"><?= $newUsers ?></div>
            <div class="stat-label">New Users</div>
            <small class="text-muted">Registered guests</small>
          </div>
        </div>
      </div>

      <!-- Second Row Stats -->
      <div class="row g-4 mb-4">
        <div class="col-md-3">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-star"></i>
            </div>
            <div class="stat-value"><?= $totalReviews ?></div>
            <div class="stat-label">Reviews</div>
            <small class="text-muted">Avg: <?= number_format($avgRating, 1) ?> ⭐</small>
          </div>
        </div>
        <div class="col-md-3">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-graph-up"></i>
            </div>
            <div class="stat-value">₱<?= number_format($avgBooking, 0) ?></div>
            <div class="stat-label">Avg. Booking</div>
            <small class="text-muted">Per reservation</small>
          </div>
        </div>
        <div class="col-md-3">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-percent"></i>
            </div>
            <div class="stat-value"><?= number_format($occupancyStats['avg_occupancy'] ?? 0, 1) ?>%</div>
            <div class="stat-label">Avg. Occupancy</div>
            <small class="text-muted">During period</small>
          </div>
        </div>
        <div class="col-md-3">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-arrow-up"></i>
            </div>
            <div class="stat-value"><?= $bookingStats['checked_in'] ?? 0 ?></div>
            <div class="stat-label">Active Stays</div>
            <small class="text-muted">Currently checked in</small>
          </div>
        </div>
      </div>

      <!-- Daily Trend -->
      <div id="daily-trend" class="card mb-4">
        <div class="card-header">
          <h5><i class="bi bi-graph-up me-2"></i>Daily Booking Trend</h5>
        </div>
        <div class="card-body">
          <div class="table-responsive">
            <table class="table table-hover">
              <thead>
                <tr>
                  <th>Date</th>
                  <th>Total Bookings</th>
                  <th>Confirmed</th>
                  <th>Checked In</th>
                  <th>Checked Out</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($dailyBookings as $day): ?>
                  <tr>
                    <td><?= date('M d, Y', strtotime($day['date'])) ?></td>
                    <td><span class="fw-bold"><?= $day['total'] ?></span></td>
                    <td><span class="badge bg-success"><?= $day['confirmed'] ?? 0 ?></span></td>
                    <td><span class="badge bg-info"><?= $day['checked_in'] ?? 0 ?></span></td>
                    <td><span class="badge bg-secondary"><?= $day['checked_out'] ?? 0 ?></span></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- Popular Rooms & Payment Methods -->
      <div id="popular-items" class="row g-4">
        <div class="col-md-6">
          <div class="card h-100">
            <div class="card-header">
              <h5><i class="bi bi-door-open me-2"></i>Most Popular Rooms</h5>
            </div>
            <div class="card-body">
              <div class="table-responsive">
                <table class="table table-hover">
                  <thead>
                    <tr>
                      <th>Room</th>
                      <th>Floor</th>
                      <th>Type</th>
                      <th>Bookings</th>
                      <th>Revenue</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($roomPopularity as $room): ?>
                      <tr>
                        <td><span class="fw-bold"><?= $room['room_number'] ?></span></td>
                        <td>Floor <?= $room['floor'] ?? 1 ?></td>
                        <td><?= ucfirst(str_replace('_', ' ', $room['room_type'])) ?></td>
                        <td><span class="badge bg-primary"><?= $room['booking_count'] ?></span></td>
                        <td><span class="fw-bold text-primary">₱<?= number_format($room['revenue'] ?? 0, 2) ?></span></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
        <div class="col-md-6">
          <div class="card h-100">
            <div class="card-header">
              <h5><i class="bi bi-cash-stack me-2"></i>Payment Methods</h5>
            </div>
            <div class="card-body">
              <div class="table-responsive">
                <table class="table table-hover">
                  <thead>
                    <tr>
                      <th>Method</th>
                      <th>Transactions</th>
                      <th>Total</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($paymentMethods as $method): ?>
                      <tr>
                        <td><span class="badge bg-info"><?= ucfirst(str_replace('_', ' ', $method['payment_method'] ?? 'cash')) ?></span></td>
                        <td><?= $method['count'] ?></td>
                        <td><span class="fw-bold text-primary">₱<?= number_format($method['total'], 2) ?></span></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
      </div>

    <?php elseif ($reportType == 'bookings'): ?>
      <!-- ==================== BOOKINGS REPORT ==================== -->
      <div id="overview-stats" class="row g-4 mb-4">
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-calendar-check"></i>
            </div>
            <div class="stat-value"><?= $bookingStats['total'] ?? 0 ?></div>
            <div class="stat-label">Total</div>
          </div>
        </div>
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-check-circle"></i>
            </div>
            <div class="stat-value"><?= $bookingStats['confirmed'] ?? 0 ?></div>
            <div class="stat-label">Confirmed</div>
          </div>
        </div>
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-box-arrow-in-right"></i>
            </div>
            <div class="stat-value"><?= $bookingStats['checked_in'] ?? 0 ?></div>
            <div class="stat-label">Checked In</div>
          </div>
        </div>
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-box-arrow-right"></i>
            </div>
            <div class="stat-value"><?= $bookingStats['checked_out'] ?? 0 ?></div>
            <div class="stat-label">Checked Out</div>
          </div>
        </div>
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-hourglass-split"></i>
            </div>
            <div class="stat-value"><?= $bookingStats['pending'] ?? 0 ?></div>
            <div class="stat-label">Pending</div>
          </div>
        </div>
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-x-circle"></i>
            </div>
            <div class="stat-value"><?= $bookingStats['cancelled'] ?? 0 ?></div>
            <div class="stat-label">Cancelled</div>
          </div>
        </div>
      </div>

      <!-- Detailed Bookings Table -->
      <div class="card">
        <div class="card-header">
          <h5><i class="bi bi-list-columns me-2"></i>Booking Details</h5>
        </div>
        <div class="card-body p-0">
          <?php
          $detailedBookings = $pdo->prepare("
              SELECT b.*, u.full_name, u.email, r.room_number, r.room_type, r.floor,
                     DATEDIFF(b.check_out, b.check_in) as nights
              FROM bookings b
              LEFT JOIN users u ON b.user_id = u.id
              LEFT JOIN rooms r ON b.room_id = r.id
              WHERE DATE(b.created_at) BETWEEN ? AND ?
              ORDER BY b.created_at DESC
          ");
          $detailedBookings->execute([$startDate, $endDate]);
          $detailedBookings = $detailedBookings->fetchAll(PDO::FETCH_ASSOC);
          ?>
          <div class="table-responsive">
            <table class="table table-hover align-middle">
              <thead>
                <tr>
                  <th>ID</th>
                  <th>Guest</th>
                  <th>Room</th>
                  <th>Floor</th>
                  <th>Check In</th>
                  <th>Check Out</th>
                  <th>Nights</th>
                  <th>Guests</th>
                  <th>Total</th>
                  <th>Status</th>
                  <th>Date</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($detailedBookings as $booking): ?>
                  <tr>
                    <td><span class="fw-bold">#<?= $booking['id'] ?></span></td>
                    <td>
                      <strong><?= htmlspecialchars($booking['full_name'] ?? 'N/A') ?></strong>
                      <br><small class="text-muted"><?= htmlspecialchars($booking['email'] ?? '') ?></small>
                    </td>
                    <td><span class="badge bg-secondary"><?= htmlspecialchars($booking['room_number'] ?? 'N/A') ?></span></td>
                    <td>Floor <?= $booking['floor'] ?? 1 ?></td>
                    <td><?= date('M d, Y', strtotime($booking['check_in'])) ?></td>
                    <td><?= date('M d, Y', strtotime($booking['check_out'])) ?></td>
                    <td><span class="badge bg-info"><?= $booking['nights'] ?></span></td>
                    <td><?= $booking['guests'] ?></td>
                    <td><span class="fw-bold text-primary">₱<?= number_format($booking['total_price'], 2) ?></span></td>
                    <td>
                      <span class="badge bg-<?= 
                        $booking['status'] === 'confirmed' ? 'success' : 
                        ($booking['status'] === 'pending' ? 'warning' : 
                        ($booking['status'] === 'checked_in' ? 'info' : 
                        ($booking['status'] === 'checked_out' ? 'secondary' : 
                        ($booking['status'] === 'cancelled' ? 'danger' : 'dark')))) 
                      ?>">
                        <?= ucfirst(str_replace('_', ' ', $booking['status'])) ?>
                      </span>
                    </td>
                    <td><small><?= date('M d, Y', strtotime($booking['created_at'])) ?></small></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

    <?php elseif ($reportType == 'payments'): ?>
      <!-- ==================== PAYMENTS REPORT ==================== -->
      <div id="overview-stats" class="row g-4 mb-4">
        <div class="col-md-3">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-cash-stack"></i>
            </div>
            <div class="stat-value">₱<?= number_format($totalRevenue, 2) ?></div>
            <div class="stat-label">Paid Revenue</div>
          </div>
        </div>
        <div class="col-md-3">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-clock-history"></i>
            </div>
            <div class="stat-value">₱<?= number_format($pendingPayments['pending_amount'] ?? 0, 2) ?></div>
            <div class="stat-label">Pending Payments</div>
            <small class="text-muted"><?= $pendingPayments['pending_count'] ?? 0 ?> transactions</small>
          </div>
        </div>
        <div class="col-md-3">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-egg-fried"></i>
            </div>
            <div class="stat-value">₱<?= number_format($foodRevenue, 2) ?></div>
            <div class="stat-label">Food Revenue</div>
          </div>
        </div>
        <div class="col-md-3">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-arrow-up"></i>
            </div>
            <div class="stat-value">₱<?= number_format($extensionStats['total_additional_revenue'] ?? 0, 2) ?></div>
            <div class="stat-label">Extension Revenue</div>
          </div>
        </div>
      </div>

      <!-- Daily Revenue -->
      <div id="daily-trend" class="card mb-4">
        <div class="card-header">
          <h5><i class="bi bi-cash-stack me-2"></i>Daily Revenue Breakdown</h5>
        </div>
        <div class="card-body p-0">
          <div class="table-responsive">
            <table class="table table-hover align-middle">
              <thead>
                <tr>
                  <th>Date</th>
                  <th>Transactions</th>
                  <th>Cash</th>
                  <th>GCash</th>
                  <th>Bank</th>
                  <th>Card</th>
                  <th>Total</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($dailyRevenue as $day): ?>
                  <tr>
                    <td><?= date('M d, Y', strtotime($day['date'])) ?></td>
                    <td><span class="badge bg-info"><?= $day['transaction_count'] ?></span></td>
                    <td>₱<?= number_format($day['cash'] ?? 0, 2) ?></td>
                    <td>₱<?= number_format($day['gcash'] ?? 0, 2) ?></td>
                    <td>₱<?= number_format($day['bank'] ?? 0, 2) ?></td>
                    <td>₱<?= number_format($day['card'] ?? 0, 2) ?></td>
                    <td><span class="fw-bold text-success">₱<?= number_format($day['revenue'], 2) ?></span></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

    <?php elseif ($reportType == 'food'): ?>
      <!-- ==================== FOOD ORDERS REPORT ==================== -->
      <div id="overview-stats" class="row g-4 mb-4">
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-basket"></i>
            </div>
            <div class="stat-value"><?= $foodStats['total_orders'] ?? 0 ?></div>
            <div class="stat-label">Total Orders</div>
          </div>
        </div>
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-hourglass-split"></i>
            </div>
            <div class="stat-value"><?= $foodStats['pending'] ?? 0 ?></div>
            <div class="stat-label">Pending</div>
          </div>
        </div>
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-gear"></i>
            </div>
            <div class="stat-value"><?= $foodStats['preparing'] ?? 0 ?></div>
            <div class="stat-label">Preparing</div>
          </div>
        </div>
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-check-circle"></i>
            </div>
            <div class="stat-value"><?= $foodStats['served'] ?? 0 ?></div>
            <div class="stat-label">Served</div>
          </div>
        </div>
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-x-circle"></i>
            </div>
            <div class="stat-value"><?= $foodStats['cancelled'] ?? 0 ?></div>
            <div class="stat-label">Cancelled</div>
          </div>
        </div>
        <div class="col-md-2">
          <div class="stat-card">
            <div class="stat-icon">
              <i class="bi bi-cash-stack"></i>
            </div>
            <div class="stat-value">₱<?= number_format($foodRevenue, 2) ?></div>
            <div class="stat-label">Revenue</div>
          </div>
        </div>
      </div>

      <!-- Popular Food Items -->
      <div id="popular-items" class="card mb-4">
        <div class="card-header">
          <h5><i class="bi bi-egg-fried me-2"></i>Most Popular Food Items</h5>
        </div>
        <div class="card-body p-0">
          <div class="table-responsive">
            <table class="table table-hover align-middle">
              <thead>
                <tr>
                  <th>Food Item</th>
                  <th>Orders</th>
                  <th>Total Quantity</th>
                  <th>Revenue</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($popularFoods as $food): ?>
                  <tr>
                    <td><span class="fw-bold"><?= $food['food_name'] ?></span></td>
                    <td><span class="badge bg-primary"><?= $food['order_count'] ?></span></td>
                    <td><?= $food['total_quantity'] ?></td>
                    <td><span class="fw-bold text-success">₱<?= number_format($food['revenue'] ?? 0, 2) ?></span></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

    <?php elseif ($reportType == 'users'): ?>
      <!-- ==================== USER ACTIVITY REPORT ==================== -->
      <div class="card mb-4">
        <div class="card-header">
          <h5><i class="bi bi-trophy me-2"></i>Top Guests by Bookings</h5>
        </div>
        <div class="card-body p-0">
          <div class="table-responsive">
            <table class="table table-hover align-middle">
              <thead>
                <tr>
                  <th>Rank</th>
                  <th>Guest Name</th>
                  <th>Email</th>
                  <th>Phone</th>
                  <th>Bookings</th>
                  <th>Total Spent</th>
                  <th>Last Booking</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($topGuests as $index => $guest): ?>
                  <tr>
                    <td><span class="badge bg-secondary">#<?= $index + 1 ?></span></td>
                    <td><strong><?= htmlspecialchars($guest['full_name'] ?? 'N/A') ?></strong></td>
                    <td><small><?= htmlspecialchars($guest['email'] ?? 'N/A') ?></small></td>
                    <td><?= htmlspecialchars($guest['phone'] ?? 'N/A') ?></td>
                    <td><span class="badge bg-primary"><?= $guest['booking_count'] ?></span></td>
                    <td><span class="fw-bold text-success">₱<?= number_format($guest['total_spent'], 2) ?></span></td>
                    <td><small><?= $guest['last_booking'] ? date('M d, Y', strtotime($guest['last_booking'])) : 'N/A' ?></small></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- New Users -->
      <div class="card">
        <div class="card-header">
          <h5><i class="bi bi-person-plus me-2"></i>New User Registrations</h5>
        </div>
        <div class="card-body p-0">
          <?php
          $newUsersList = $pdo->prepare("
              SELECT * FROM users 
              WHERE role = 'guest'
              AND DATE(created_at) BETWEEN ? AND ?
              ORDER BY created_at DESC
          ");
          $newUsersList->execute([$startDate, $endDate]);
          $newUsersList = $newUsersList->fetchAll(PDO::FETCH_ASSOC);
          ?>
          <div class="table-responsive">
            <table class="table table-hover align-middle">
              <thead>
                <tr>
                  <th>Name</th>
                  <th>Email</th>
                  <th>Phone</th>
                  <th>Registered</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($newUsersList as $user): ?>
                  <tr>
                    <td><strong><?= htmlspecialchars($user['full_name'] ?? 'N/A') ?></strong></td>
                    <td><small><?= htmlspecialchars($user['email'] ?? 'N/A') ?></small></td>
                    <td><?= htmlspecialchars($user['phone'] ?? 'N/A') ?></td>
                    <td><small><?= date('M d, Y h:i A', strtotime($user['created_at'])) ?></small></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- Room Change Requests Summary -->
      <div class="row g-4 mt-4">
        <div class="col-md-6">
          <div class="card">
            <div class="card-header">
              <h5><i class="bi bi-arrow-left-right me-2"></i>Room Change Requests</h5>
            </div>
            <div class="card-body">
              <div class="row text-center">
                <div class="col-4">
                  <div class="display-6 fw-bold text-warning"><?= $roomChangeStats['pending_requests'] ?? 0 ?></div>
                  <div class="text-muted">Pending</div>
                </div>
                <div class="col-4">
                  <div class="display-6 fw-bold text-success"><?= $roomChangeStats['approved_requests'] ?? 0 ?></div>
                  <div class="text-muted">Approved</div>
                </div>
                <div class="col-4">
                  <div class="display-6 fw-bold text-danger"><?= $roomChangeStats['rejected_requests'] ?? 0 ?></div>
                  <div class="text-muted">Rejected</div>
                </div>
              </div>
              <div class="text-center mt-3">
                <span class="badge bg-primary">Total: <?= $roomChangeStats['total_requests'] ?? 0 ?> requests</span>
              </div>
            </div>
          </div>
        </div>
        <div class="col-md-6">
          <div class="card">
            <div class="card-header">
              <h5><i class="bi bi-calendar-plus me-2"></i>Stay Extensions</h5>
            </div>
            <div class="card-body">
              <div class="row text-center">
                <div class="col-4">
                  <div class="display-6 fw-bold text-primary"><?= $extensionStats['total_extensions'] ?? 0 ?></div>
                  <div class="text-muted">Extensions</div>
                </div>
                <div class="col-4">
                  <div class="display-6 fw-bold text-info"><?= $extensionStats['total_days'] ?? 0 ?></div>
                  <div class="text-muted">Extra Days</div>
                </div>
                <div class="col-4">
                  <div class="display-6 fw-bold text-success">₱<?= number_format($extensionStats['total_additional_revenue'] ?? 0, 0) ?></div>
                  <div class="text-muted">Extra Revenue</div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

    <?php endif; ?>

    <!-- Export Buttons -->
    <div class="text-center mt-5">
      <a href="?start_date=<?= $startDate ?>&end_date=<?= $endDate ?>&report_type=<?= $reportType ?>&print=1" 
         class="btn btn-success btn-lg px-5 me-3" 
         target="_blank">
        <i class="bi bi-printer me-2"></i>Print Report
      </a>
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
<?php endif; ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<?php if (!$printView): ?>
<script>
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
<?php endif; ?>

</body>
</html>