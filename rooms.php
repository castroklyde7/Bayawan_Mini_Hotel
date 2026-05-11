<?php
require_once 'config.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

if (!$user) {
    session_destroy();
    header("Location: login.php");
    exit;
}

// Get unread messages count for navbar
$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$_SESSION['user_id']]);
$unreadCount = $unreadStmt->fetchColumn();

// Get notifications count
$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$_SESSION['user_id']]);
$notificationCount = $notifStmt->fetchColumn();

// CHECK IF USER HAS ACTIVE CHECK-IN (for food button visibility)
$today = date('Y-m-d');
$activeBookingStmt = $pdo->prepare("
    SELECT COUNT(*) FROM bookings 
    WHERE user_id = ? 
    AND status IN ('checked_in') 
    AND check_in <= ? 
    AND check_out > ?
");
$activeBookingStmt->execute([$_SESSION['user_id'], $today, $today]);
$hasActiveBooking = $activeBookingStmt->fetchColumn() > 0;

// Get current active booking details if any
if ($hasActiveBooking) {
    $activeBookingDetails = $pdo->prepare("
        SELECT b.*, r.room_number, r.room_type, r.floor
        FROM bookings b
        LEFT JOIN rooms r ON b.room_id = r.id
        WHERE b.user_id = ? 
        AND b.status = 'checked_in' 
        AND b.check_in <= ? 
        AND b.check_out > ?
        LIMIT 1
    ");
    $activeBookingDetails->execute([$_SESSION['user_id'], $today, $today]);
    $activeBooking = $activeBookingDetails->fetch();
}

// Fetch all rooms from database for dynamic display
$hotelRooms = $pdo->query("
    SELECT * FROM rooms 
    WHERE room_type IN ('standard', 'deluxe', 'garden') 
    AND is_active = 1 
    ORDER BY room_number
")->fetchAll();

$apartelleRooms = $pdo->query("
    SELECT * FROM rooms 
    WHERE room_type IN ('tudor apartelle', 'swiss apartelle', 'mediterranean apartelle') 
    AND is_active = 1 
    ORDER BY room_number
")->fetchAll();

// Get room ratings
$roomRatings = $pdo->query("
    SELECT room_id, average_rating, total_reviews 
    FROM room_ratings
")->fetchAll(PDO::FETCH_KEY_PAIR);

// Create rating lookup array
$ratingLookup = [];
foreach ($roomRatings as $roomId => $rating) {
    $ratingLookup[$roomId] = $rating;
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

// Handle quick booking redirect
if (isset($_POST['quick_book_room'])) {
    $_SESSION['quick_book_room_type'] = $_POST['room_type'];
    $_SESSION['quick_book_room_price'] = $_POST['room_price'];
    header("Location: dashboard.php#quick-booking");
    exit;
}

// Map room types to actual image files that exist
function getRoomImage($roomType) {
    $imageMap = [
        'standard' => '1.jpg',
        'deluxe' => 'front4.jpg',
        'garden' => 'front5.jpg',
        'tudor apartelle' => 'tudor1.jpg',
        'swiss apartelle' => 'swiss.jpg',
        'mediterranean apartelle' => 'mediterranean.jpg',
        'default' => 'front3.jpg'
    ];
    
    $roomTypeLower = strtolower($roomType);
    
    if (isset($imageMap[$roomTypeLower])) {
        return 'pics/' . $imageMap[$roomTypeLower];
    }
    
    // Check if it contains keywords
    if (strpos($roomTypeLower, 'tudor') !== false) return 'pics/tudor1.jpg';
    if (strpos($roomTypeLower, 'swiss') !== false) return 'pics/swiss.jpg';
    if (strpos($roomTypeLower, 'mediterranean') !== false) return 'pics/mediterranean.jpg';
    if (strpos($roomTypeLower, 'garden') !== false) return 'pics/front5.jpg';
    if (strpos($roomTypeLower, 'deluxe') !== false) return 'pics/front4.jpg';
    if (strpos($roomTypeLower, 'standard') !== false) return 'pics/1.jpg';
    
    return 'pics/front3.jpg';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Rooms & Rates - Bayawan Mini Hotel</title>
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
                  url('pics/new.jpg') center/cover no-repeat fixed;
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
    
    /* Active Stay Badge */
    .active-stay-badge {
      background: rgba(230, 126, 34, 0.2);
      backdrop-filter: blur(10px);
      padding: 0.5rem 1.5rem;
      border-radius: 50px;
      display: inline-block;
      margin-top: 1rem;
      border: 1px solid rgba(255,255,255,0.15);
      font-weight: 500;
      color: white;
    }
    
    .active-stay-badge i {
      color: var(--primary);
    }
    
    /* Active Stay Card */
    .active-stay-card {
      background: linear-gradient(135deg, var(--secondary), var(--secondary-dark));
      backdrop-filter: blur(10px);
      border-radius: 20px;
      padding: 1.5rem;
      color: white;
      margin-bottom: 2rem;
      border-left: 5px solid var(--primary);
      box-shadow: 0 15px 30px rgba(0,0,0,0.3);
      position: relative;
      overflow: hidden;
    }
    
    .active-stay-card::before {
      content: '';
      position: absolute;
      top: 0;
      right: 0;
      width: 150px;
      height: 150px;
      background: rgba(230, 126, 34, 0.1);
      border-radius: 50%;
      transform: translate(50px, -50px);
    }
    
    .active-stay-card h4 {
      font-weight: 700;
      margin-bottom: 1rem;
      color: var(--primary);
    }
    
    .active-stay-card .room-detail {
      font-size: 1.2rem;
      background: rgba(230, 126, 34, 0.2);
      padding: 0.5rem 1.5rem;
      border-radius: 50px;
      display: inline-block;
      border: 1px solid rgba(230, 126, 34, 0.3);
    }
    
    .active-stay-card .btn-food {
      background: var(--primary);
      border: none;
      color: white;
      font-weight: 700;
      padding: 0.8rem 2rem;
      border-radius: 50px;
      transition: all 0.3s ease;
      box-shadow: 0 8px 20px rgba(230, 126, 34, 0.3);
    }
    
    .active-stay-card .btn-food:hover {
      background: var(--primary-dark);
      transform: translateY(-3px);
      box-shadow: 0 15px 30px rgba(230, 126, 34, 0.4);
    }
    
    /* Hero Section */
    .hero {
      position: relative;
      min-height: 30vh;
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
      font-size: 3rem;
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
    
    .quick-nav-item.active i {
      color: white;
    }
    
    /* Food button in quick nav */
    .quick-nav-item.food-item {
      background: rgba(230, 126, 34, 0.2);
      border: 1px solid rgba(230, 126, 34, 0.3);
    }
    
    .quick-nav-item.food-item:hover {
      background: var(--primary);
    }
    
    /* Room Card Styles */
    .card { 
      background: rgba(255, 255, 255, 0.95);
      backdrop-filter: blur(10px);
      border: none; 
      border-radius: 20px; 
      box-shadow: 0 15px 35px rgba(0,0,0,0.15); 
      overflow: hidden; 
      height: 100%;
      transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
      position: relative;
      cursor: pointer;
    }
    
    .card:hover {
      transform: translateY(-8px);
      box-shadow: 0 25px 45px rgba(230, 126, 34, 0.2);
    }
    
    /* Image Animation */
    .card-img-wrapper {
      overflow: hidden;
      height: 240px;
      position: relative;
      background: linear-gradient(135deg, var(--secondary), var(--secondary-light));
    }
    
    .card-img-top { 
      height: 100%;
      width: 100%;
      object-fit: cover; 
      transition: transform 0.6s ease;
    }
    
    .card:hover .card-img-top {
      transform: scale(1.1);
    }
    
    /* Price tag */
    .price-tag {
      position: absolute;
      top: 15px;
      right: 15px;
      background: linear-gradient(135deg, var(--primary), var(--primary-dark));
      color: white;
      padding: 0.5rem 1.2rem;
      border-radius: 50px;
      font-weight: 700;
      font-size: 1.1rem;
      z-index: 10;
      box-shadow: 0 5px 15px rgba(230, 126, 34, 0.3);
    }
    
    /* Room type badge */
    .room-type-badge {
      display: inline-block;
      background: linear-gradient(135deg, var(--secondary), var(--secondary-light));
      color: white;
      padding: 0.4rem 1.2rem;
      border-radius: 50px;
      font-size: 0.85rem;
      font-weight: 700;
      margin-bottom: 1rem;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      border-bottom: 2px solid var(--primary);
    }
    
    /* Rating stars */
    .rating-stars {
      color: var(--warning);
      font-size: 0.9rem;
      margin-bottom: 0.5rem;
    }
    
    .rating-stars i {
      margin-right: 2px;
    }
    
    .rating-count {
      color: var(--gray-600);
      font-size: 0.8rem;
      margin-left: 5px;
    }
    
    /* Features list */
    .room-features {
      background: rgba(255,255,255,0.7);
      border-radius: 16px;
      padding: 1.2rem;
      margin: 1rem 0;
      transition: all 0.3s ease;
    }
    
    .card:hover .room-features {
      background: rgba(255,255,255,0.9);
      box-shadow: 0 5px 15px rgba(230,126,34,0.1);
    }
    
    .feature-icon {
      color: var(--primary);
      margin-right: 0.5rem;
      transition: transform 0.3s ease;
    }
    
    .card:hover .feature-icon {
      transform: scale(1.2);
    }
    
    /* Button */
    .btn-book {
      background: linear-gradient(135deg, var(--primary), var(--primary-dark));
      border: none;
      color: white;
      padding: 0.6rem 2rem;
      font-weight: 700;
      border-radius: 50px;
      box-shadow: 0 8px 20px rgba(230, 126, 34, 0.3);
    }
    
    .btn-book:hover {
      transform: translateY(-3px);
      box-shadow: 0 15px 30px rgba(230, 126, 34, 0.4);
    }
    
    .btn-outline-light {
      border: 2px solid rgba(255,255,255,0.5);
      color: white;
    }
    
    .btn-outline-light:hover {
      background: white;
      color: var(--dark);
    }
    
    /* Food Button */
    .btn-food {
      background: linear-gradient(135deg, var(--primary), var(--primary-dark));
      border: none;
      color: white;
      box-shadow: 0 8px 20px rgba(230, 126, 34, 0.3);
      padding: 0.8rem 2rem;
      border-radius: 50px;
      font-weight: 700;
    }
    
    .btn-food:hover {
      background: linear-gradient(135deg, var(--primary-dark), var(--primary));
      transform: translateY(-3px);
      box-shadow: 0 15px 30px rgba(230, 126, 34, 0.4);
    }
    
    /* Quick view tooltip */
    .quick-view-tooltip {
      position: absolute;
      top: 15px;
      left: 15px;
      background: rgba(0,0,0,0.6);
      backdrop-filter: blur(5px);
      color: white;
      padding: 0.3rem 1rem;
      border-radius: 50px;
      font-size: 0.75rem;
      font-weight: 600;
      z-index: 10;
      opacity: 0;
      transform: translateY(-10px);
      transition: all 0.3s ease;
      border: 1px solid rgba(255,255,255,0.2);
    }
    
    .card:hover .quick-view-tooltip {
      opacity: 1;
      transform: translateY(0);
    }
    
    /* Section Title */
    .section-title {
      position: relative;
      display: inline-block;
      margin-bottom: 2rem;
      font-weight: 800;
    }
    
    .section-title:after {
      content: '';
      position: absolute;
      bottom: -12px;
      left: 50%;
      transform: translateX(-50%);
      width: 80px;
      height: 4px;
      background: linear-gradient(90deg, var(--primary), var(--primary-light));
      border-radius: 2px;
    }
    
    /* Bayawan Description */
    .bayawan-description {
      background: rgba(26, 37, 47, 0.85);
      backdrop-filter: blur(10px);
      padding: 2rem 3rem;
      border-radius: 60px;
      font-size: 1.1rem;
      line-height: 1.8;
      color: white;
      text-align: center;
      max-width: 1000px;
      margin: 0 auto 3rem auto;
      box-shadow: 0 20px 40px rgba(0,0,0,0.2);
      border: 1px solid rgba(255,255,255,0.1);
    }
    
    .bayawan-description i {
      color: var(--primary);
      font-size: 1.5rem;
    }
    
    .bayawan-description strong {
      color: var(--primary);
      font-weight: 700;
    }
    
    /* Amenities Card */
    .amenities-card {
      background: rgba(255,255,255,0.95);
      backdrop-filter: blur(10px);
      border-radius: 20px;
      padding: 2rem;
      box-shadow: 0 15px 35px rgba(0,0,0,0.15);
    }
    
    .amenities-card i {
      font-size: 2.5rem;
      color: var(--primary);
      margin-bottom: 1rem;
    }
    
    .amenities-card h6 {
      font-weight: 600;
      color: var(--gray-700);
    }
    
    /* CTA Section */
    .cta-card {
      background: linear-gradient(135deg, var(--secondary), var(--secondary-dark));
      border-radius: 30px;
      padding: 3rem;
      box-shadow: 0 30px 60px rgba(0,0,0,0.3);
      border-left: 5px solid var(--primary);
    }
    
    .cta-card h3 {
      font-weight: 800;
      color: white;
    }
    
    .cta-card .btn-light {
      background: white;
      color: var(--primary-dark);
      font-weight: 700;
      border-radius: 50px;
      padding: 0.8rem 2.5rem;
    }
    
    .cta-card .btn-light:hover {
      transform: translateY(-3px);
      box-shadow: 0 15px 30px rgba(0,0,0,0.2);
    }
    
    /* Developer Credit */
    .developer-credit {
      text-align: center;
      margin: 4rem auto 2rem;
      color: rgba(255,255,255,0.6);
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
    
    /* Card click effect */
    .card:active {
      transform: scale(0.98);
    }
    
    /* Responsive */
    @media (max-width: 768px) {
      .hero h1 {
        font-size: 2.2rem;
      }
      
      .bayawan-description {
        padding: 1.5rem;
        font-size: 1rem;
        border-radius: 30px;
      }
      
      .cta-card {
        padding: 2rem;
      }
      
      .cta-card h3 {
        font-size: 1.5rem;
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
</head>
<body>

<!-- Navbar with Drawer -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand" href="dashboard.php">
      <i class="bi bi-building"></i>BAYAWAN MINI HOTEL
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
        
        <!-- Main Navigation Drawer -->
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle active" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
            <i class="bi bi-grid-3x3-gap-fill"></i> Menu
          </a>
          <ul class="dropdown-menu dropdown-menu-end">
            <?php if ($_SESSION['role'] === 'admin'): ?>
              <li>
                <a class="dropdown-item" href="admin/index.php">
                  <i class="bi bi-shield-lock me-2"></i>Admin Panel
                </a>
              </li>
              <li><hr class="dropdown-divider"></li>
            <?php endif; ?>
            <li>
              <a class="dropdown-item" href="dashboard.php">
                <i class="bi bi-speedometer2 me-2"></i>Dashboard
              </a>
            </li>
            <li>
              <a class="dropdown-item active" href="rooms.php">
                <i class="bi bi-door-open me-2"></i>Rooms
              </a>
            </li>
            
            <!-- Foods - Only show if user has active check-in -->
            <?php if ($hasActiveBooking): ?>
            <li>
              <a class="dropdown-item" href="foods.php">
                <i class="bi bi-egg-fried me-2"></i>Foods
                <span class="badge" style="background: var(--primary); color: white; margin-left: 0.5rem;">Available</span>
              </a>
            </li>
            <?php endif; ?>
            
            <li>
              <a class="dropdown-item" href="my-bookings.php">
                <i class="bi bi-calendar-check me-2"></i>Bookings
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="messages.php">
                <i class="bi bi-envelope me-2"></i>Messages
                <?php if ($unreadCount > 0): ?>
                  <span class="badge bg-danger rounded-pill float-end"><?= $unreadCount ?></span>
                <?php endif; ?>
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="reviews.php">
                <i class="bi bi-star me-2"></i>My Reviews
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="profile.php">
                <i class="bi bi-person me-2"></i>Profile
              </a>
            </li>
            <li><hr class="dropdown-divider"></li>
            <li>
              <a class="dropdown-item text-danger" href="logout.php">
                <i class="bi bi-box-arrow-right me-2"></i>Logout
              </a>
            </li>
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
      <i class="bi bi-star-fill me-2"></i>Best Rate Guarantee
    </div>
    <h1 class="display-4 fw-bold">Rooms & Rates</h1>
    <p class="lead">Find your perfect accommodation in Bayawan City</p>
    
    <!-- Show active stay badge if checked in -->
    <?php if ($hasActiveBooking): ?>
      <div class="active-stay-badge">
        <i class="bi bi-check-circle-fill me-2" style="color: var(--primary);"></i>
        You are currently checked in • Room <?= htmlspecialchars($activeBooking['room_number'] ?? '') ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<div class="container mt-4 pb-5">

  <!-- Quick Navigation Bar - Movable/Clickable -->
  <div class="quick-nav" id="quickNav">
    <a href="#hotel-rooms" class="quick-nav-item"><i class="bi bi-building"></i> Hotel Rooms</a>
    <a href="#apartelle-suites" class="quick-nav-item"><i class="bi bi-house-heart"></i> Apartelle Suites</a>
    <a href="#amenities" class="quick-nav-item"><i class="bi bi-star"></i> Amenities</a>
    <a href="#book-now" class="quick-nav-item"><i class="bi bi-calendar-check"></i> Book Now</a>
  </div>

  <!-- Hotel Rooms Section -->
  <div id="hotel-rooms" class="text-center mb-5">
    <h2 class="section-title text-white fw-bold">HOTEL ROOMS</h2>
    <p class="text-white-50">Comfortable and affordable stays for every traveler</p>
  </div>
  
  <div class="row g-4 mb-5">

    <?php if (!empty($hotelRooms)): ?>
      <?php foreach ($hotelRooms as $room): 
        $roomType = ucfirst($room['room_type']);
        $price = number_format($room['price_per_night'], 0);
        $rating = isset($ratingLookup[$room['id']]) ? $ratingLookup[$room['id']] : 0;
        $ratingDisplay = $rating > 0 ? number_format($rating, 1) : 'New';
        $imagePath = getRoomImage($room['room_type']);
      ?>
      <!-- Dynamic Room Card from Database -->
      <div class="col-md-6 col-lg-4">
        <div class="card h-100" onclick="quickBook('<?= $roomType ?>', <?= $room['price_per_night'] ?>)">
          <div class="quick-view-tooltip">
            <i class="bi bi-eye me-1"></i>Click to Book
          </div>
          <div class="card-img-wrapper">
            <img src="<?= $imagePath ?>" class="card-img-top" alt="<?= $roomType ?>" 
                 onerror="this.src='pics/front3.jpg'; this.onerror=null;">
            <span class="price-tag">₱<?= $price ?>/night</span>
          </div>
          <div class="card-body">
            <div class="room-type-badge">
              <?php if ($room['room_type'] == 'standard'): ?>Best Value
              <?php elseif ($room['room_type'] == 'deluxe'): ?>Premium
              <?php elseif ($room['room_type'] == 'garden'): ?>Scenic View
              <?php else: ?>Standard
              <?php endif; ?>
            </div>
            <h3 class="card-title fw-bold"><?= $roomType ?> Room</h3>
            <div class="rating-stars">
              <?php if ($rating > 0): ?>
                <?php for ($i = 1; $i <= 5; $i++): ?>
                  <?php if ($i <= floor($rating)): ?>
                    <i class="bi bi-star-fill"></i>
                  <?php elseif ($i - 0.5 <= $rating): ?>
                    <i class="bi bi-star-half"></i>
                  <?php else: ?>
                    <i class="bi bi-star"></i>
                  <?php endif; ?>
                <?php endfor; ?>
                <span class="rating-count">(<?= $ratingDisplay ?>)</span>
              <?php else: ?>
                <span class="rating-count">New Room</span>
              <?php endif; ?>
            </div>
            <p class="text-muted small">Floor <?= $room['floor'] ?? 1 ?> • Up to <?= $room['capacity'] ?> guests</p>
            <div class="room-features">
              <ul class="list-unstyled mb-0">
                <?php 
                $amenities = explode(', ', $room['amenities'] ?? 'WiFi, TV, AC, Private Bathroom');
                foreach (array_slice($amenities, 0, 6) as $amenity): 
                ?>
                  <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i><?= trim($amenity) ?></li>
                <?php endforeach; ?>
              </ul>
            </div>
          </div>
          <div class="card-footer bg-transparent border-0 text-center pb-4">
            <form method="POST" style="display: inline;">
              <input type="hidden" name="room_type" value="<?= $roomType ?>">
              <input type="hidden" name="room_price" value="<?= $room['price_per_night'] ?>">
              <button type="submit" name="quick_book_room" class="btn btn-book px-4" onclick="event.stopPropagation();">
                <i class="bi bi-calendar-plus me-2"></i>Book Now
              </button>
            </form>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
    <?php else: ?>
      <!-- Fallback static rooms if database empty -->
      <!-- Standard Room -->
      <div class="col-md-6 col-lg-4">
        <div class="card h-100" onclick="quickBook('Standard', 1800)">
          <div class="quick-view-tooltip">
            <i class="bi bi-eye me-1"></i>Click to Book
          </div>
          <div class="card-img-wrapper">
            <img src="pics/1.jpg" class="card-img-top" alt="Standard Room" onerror="this.src='pics/front3.jpg'; this.onerror=null;">
            <span class="price-tag">₱1,800/night</span>
          </div>
          <div class="card-body">
            <div class="room-type-badge">Best Value</div>
            <h3 class="card-title fw-bold">Standard Room</h3>
            <p class="text-muted small">Perfect for solo travelers or couples</p>
            <div class="room-features">
              <ul class="list-unstyled mb-0">
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Double or twin beds</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Air conditioning</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>1-2 occupants</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Hot & cold shower</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>TV, WiFi & telephone</li>
                <li><i class="bi bi-check-circle-fill feature-icon"></i>Safety deposit box</li>
              </ul>
            </div>
          </div>
          <div class="card-footer bg-transparent border-0 text-center pb-4">
            <form method="POST" style="display: inline;">
              <input type="hidden" name="room_type" value="Standard Room">
              <input type="hidden" name="room_price" value="1800">
              <button type="submit" name="quick_book_room" class="btn btn-book px-4" onclick="event.stopPropagation();">
                <i class="bi bi-calendar-plus me-2"></i>Book Now
              </button>
            </form>
          </div>
        </div>
      </div>

      <!-- Deluxe Room -->
      <div class="col-md-6 col-lg-4">
        <div class="card h-100" onclick="quickBook('Deluxe', 2300)">
          <div class="quick-view-tooltip">
            <i class="bi bi-eye me-1"></i>Click to Book
          </div>
          <div class="card-img-wrapper">
            <img src="pics/front4.jpg" class="card-img-top" alt="Deluxe Room" onerror="this.src='pics/front3.jpg'; this.onerror=null;">
            <span class="price-tag">₱2,300/night</span>
          </div>
          <div class="card-body">
            <div class="room-type-badge">Premium</div>
            <h3 class="card-title fw-bold">Deluxe Room</h3>
            <p class="text-muted small">Extra space and modern amenities</p>
            <div class="room-features">
              <ul class="list-unstyled mb-0">
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>King or twin beds</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Spacious design</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>1-2 occupants</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Private balcony</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Refrigerator & desk</li>
                <li><i class="bi bi-check-circle-fill feature-icon"></i>Hot & cold shower</li>
              </ul>
            </div>
          </div>
          <div class="card-footer bg-transparent border-0 text-center pb-4">
            <form method="POST" style="display: inline;">
              <input type="hidden" name="room_type" value="Deluxe Room">
              <input type="hidden" name="room_price" value="2300">
              <button type="submit" name="quick_book_room" class="btn btn-book px-4" onclick="event.stopPropagation();">
                <i class="bi bi-calendar-plus me-2"></i>Book Now
              </button>
            </form>
          </div>
        </div>
      </div>

      <!-- Garden Room -->
      <div class="col-md-6 col-lg-4">
        <div class="card h-100" onclick="quickBook('Garden', 2300)">
          <div class="quick-view-tooltip">
            <i class="bi bi-eye me-1"></i>Click to Book
          </div>
          <div class="card-img-wrapper">
            <img src="pics/front5.jpg" class="card-img-top" alt="Garden Room" onerror="this.src='pics/front3.jpg'; this.onerror=null;">
            <span class="price-tag">₱2,300/night</span>
          </div>
          <div class="card-body">
            <div class="room-type-badge">Scenic View</div>
            <h3 class="card-title fw-bold">Garden Room</h3>
            <p class="text-muted small">Relax with garden views</p>
            <div class="room-features">
              <ul class="list-unstyled mb-0">
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Double bed</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Garden balcony</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>1-2 occupants</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Air conditioning</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Hot & cold shower</li>
                <li><i class="bi bi-check-circle-fill feature-icon"></i>TV, WiFi & telephone</li>
              </ul>
            </div>
          </div>
          <div class="card-footer bg-transparent border-0 text-center pb-4">
            <form method="POST" style="display: inline;">
              <input type="hidden" name="room_type" value="Garden Room">
              <input type="hidden" name="room_price" value="2300">
              <button type="submit" name="quick_book_room" class="btn btn-book px-4" onclick="event.stopPropagation();">
                <i class="bi bi-calendar-plus me-2"></i>Book Now
              </button>
            </form>
          </div>
        </div>
      </div>
    <?php endif; ?>

  </div>

  <!-- Apartelle Suites Section -->
  <div id="apartelle-suites" class="text-center mb-5">
    <h2 class="section-title text-white fw-bold">APARTELLE SUITES</h2>
    <p class="text-white-50">Apartment-style living for families and groups</p>
  </div>
  
  <!-- Bayawan Description -->
  <div class="bayawan-description">
    <i class="bi bi-house-heart-fill me-2"></i> 
    Experience apartment-style living inspired by <strong>Spain</strong>, <strong>England</strong> and <strong>Switzerland</strong>. 
    Perfect for families or groups seeking the comforts of home while exploring Bayawan City.
  </div>
  
  <div class="row g-4">
    <?php if (!empty($apartelleRooms)): ?>
      <?php foreach ($apartelleRooms as $room): 
        $roomType = ucwords(str_replace('_', ' ', $room['room_type']));
        $price = number_format($room['price_per_night'], 0);
        $style = '';
        if (strpos($room['room_type'], 'tudor') !== false) $style = 'English Style';
        elseif (strpos($room['room_type'], 'swiss') !== false) $style = 'Swiss Style';
        elseif (strpos($room['room_type'], 'mediterranean') !== false) $style = 'Spanish Style';
        $imagePath = getRoomImage($room['room_type']);
      ?>
      <!-- Dynamic Apartelle Card from Database -->
      <div class="col-md-6 col-lg-4">
        <div class="card apartelle-card h-100" onclick="quickBook('<?= $roomType ?>', <?= $room['price_per_night'] ?>)">
          <div class="quick-view-tooltip">
            <i class="bi bi-eye me-1"></i>Click to Book
          </div>
          <div class="card-img-wrapper">
            <img src="<?= $imagePath ?>" class="card-img-top" alt="<?= $roomType ?>" 
                 onerror="this.src='pics/front3.jpg'; this.onerror=null;">
            <span class="price-tag">₱<?= $price ?>/night</span>
          </div>
          <div class="card-body">
            <div class="room-type-badge"><?= $style ?></div>
            <h3 class="card-title fw-bold"><?= $roomType ?></h3>
            <p class="text-muted small">Floor <?= $room['floor'] ?? 4 ?> • Up to <?= $room['capacity'] ?> guests</p>
            <div class="room-features">
              <ul class="list-unstyled mb-0">
                <?php 
                $amenities = explode(', ', $room['amenities'] ?? 'WiFi, TV, AC, Kitchen, Living Room, 2 Bedrooms');
                foreach (array_slice($amenities, 0, 6) as $amenity): 
                ?>
                  <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i><?= trim($amenity) ?></li>
                <?php endforeach; ?>
              </ul>
            </div>
          </div>
          <div class="card-footer bg-transparent border-0 text-center pb-4">
            <form method="POST" style="display: inline;">
              <input type="hidden" name="room_type" value="<?= $roomType ?>">
              <input type="hidden" name="room_price" value="<?= $room['price_per_night'] ?>">
              <button type="submit" name="quick_book_room" class="btn btn-book px-4" onclick="event.stopPropagation();">
                <i class="bi bi-calendar-plus me-2"></i>Book Now
              </button>
            </form>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
    <?php else: ?>
      <!-- Fallback static apartelles if database empty -->
      <!-- Tudor Apartelle -->
      <div class="col-md-6 col-lg-4">
        <div class="card apartelle-card h-100" onclick="quickBook('Tudor Apartelle', 4600)">
          <div class="quick-view-tooltip">
            <i class="bi bi-eye me-1"></i>Click to Book
          </div>
          <div class="card-img-wrapper">
            <img src="pics/tudor1.jpg" class="card-img-top" alt="Tudor Apartelle" onerror="this.src='pics/front3.jpg'; this.onerror=null;">
            <span class="price-tag">From ₱4,600</span>
          </div>
          <div class="card-body">
            <div class="room-type-badge">English Style</div>
            <h3 class="card-title fw-bold">Tudor Apartelle</h3>
            <p class="text-muted small">English Tudor • English Liverpool</p>
            <div class="room-features">
              <ul class="list-unstyled mb-0">
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>2 bedrooms, 2 bathrooms</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Fully furnished</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Sleeps up to 4 persons</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Living room with cable TV</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Kitchenette & dining</li>
                <li><i class="bi bi-check-circle-fill feature-icon"></i>Air conditioning</li>
              </ul>
            </div>
          </div>
          <div class="card-footer bg-transparent border-0 text-center pb-4">
            <form method="POST" style="display: inline;">
              <input type="hidden" name="room_type" value="Tudor Apartelle">
              <input type="hidden" name="room_price" value="4600">
              <button type="submit" name="quick_book_room" class="btn btn-book px-4" onclick="event.stopPropagation();">
                <i class="bi bi-calendar-plus me-2"></i>Book Now
              </button>
            </form>
          </div>
        </div>
      </div>

      <!-- Swiss Apartelle -->
      <div class="col-md-6 col-lg-4">
        <div class="card apartelle-card h-100" onclick="quickBook('Swiss Apartelle', 4400)">
          <div class="quick-view-tooltip">
            <i class="bi bi-eye me-1"></i>Click to Book
          </div>
          <div class="card-img-wrapper">
            <img src="pics/swiss.jpg" class="card-img-top" alt="Swiss Apartelle" onerror="this.src='pics/front3.jpg'; this.onerror=null;">
            <span class="price-tag">₱4,400/night</span>
          </div>
          <div class="card-body">
            <div class="room-type-badge">Swiss Style</div>
            <h3 class="card-title fw-bold">Swiss Apartelle</h3>
            <p class="text-muted small">Alpine-inspired comfort</p>
            <div class="room-features">
              <ul class="list-unstyled mb-0">
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>2 bedrooms, 2 bathrooms</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Fully furnished</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Sleeps up to 4 persons</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Living room with cable TV</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Kitchenette & dining</li>
                <li><i class="bi bi-check-circle-fill feature-icon"></i>Ceiling fans + AC</li>
              </ul>
            </div>
          </div>
          <div class="card-footer bg-transparent border-0 text-center pb-4">
            <form method="POST" style="display: inline;">
              <input type="hidden" name="room_type" value="Swiss Apartelle">
              <input type="hidden" name="room_price" value="4400">
              <button type="submit" name="quick_book_room" class="btn btn-book px-4" onclick="event.stopPropagation();">
                <i class="bi bi-calendar-plus me-2"></i>Book Now
              </button>
            </form>
          </div>
        </div>
      </div>

      <!-- Mediterranean Apartelle -->
      <div class="col-md-6 col-lg-4">
        <div class="card apartelle-card h-100" onclick="quickBook('Mediterranean Apartelle', 4400)">
          <div class="quick-view-tooltip">
            <i class="bi bi-eye me-1"></i>Click to Book
          </div>
          <div class="card-img-wrapper">
            <img src="pics/mediterranean.jpg" class="card-img-top" alt="Mediterranean Apartelle" onerror="this.src='pics/front3.jpg'; this.onerror=null;">
            <span class="price-tag">₱4,400/night</span>
          </div>
          <div class="card-body">
            <div class="room-type-badge">Spanish Style</div>
            <h3 class="card-title fw-bold">Mediterranean Apartelle</h3>
            <p class="text-muted small">Spanish-Mediterranean charm</p>
            <div class="room-features">
              <ul class="list-unstyled mb-0">
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>2 bedrooms, 2 bathrooms</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Fully furnished</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Sleeps up to 4 persons</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Living room with cable TV</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill feature-icon"></i>Kitchenette & dining</li>
                <li><i class="bi bi-check-circle-fill feature-icon"></i>Ceiling fans + AC</li>
              </ul>
            </div>
          </div>
          <div class="card-footer bg-transparent border-0 text-center pb-4">
            <form method="POST" style="display: inline;">
              <input type="hidden" name="room_type" value="Mediterranean Apartelle">
              <input type="hidden" name="room_price" value="4400">
              <button type="submit" name="quick_book_room" class="btn btn-book px-4" onclick="event.stopPropagation();">
                <i class="bi bi-calendar-plus me-2"></i>Book Now
              </button>
            </form>
          </div>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <!-- Amenities Summary -->
  <div id="amenities" class="row mt-5 g-4">
    <div class="col-12">
      <div class="amenities-card">
        <h4 class="text-center mb-5 fw-bold">
          <i class="bi bi-star-fill text-warning me-2"></i>
          All Rooms Include
        </h4>
        <div class="row text-center">
          <div class="col-6 col-md-3 mb-4">
            <i class="bi bi-wifi"></i>
            <h6>Free WiFi</h6>
          </div>
          <div class="col-6 col-md-3 mb-4">
            <i class="bi bi-tv"></i>
            <h6>Cable TV</h6>
          </div>
          <div class="col-6 col-md-3 mb-4">
            <i class="bi bi-snow"></i>
            <h6>Air Conditioning</h6>
          </div>
          <div class="col-6 col-md-3 mb-4">
            <i class="bi bi-droplet"></i>
            <h6>Hot & Cold Shower</h6>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- Call to Action -->
  <div id="book-now" class="text-center mt-5">
    <div class="cta-card">
      <h3 class="text-white">Ready to Book Your Stay in Bayawan?</h3>
      <p class="text-white-50 lead mb-4">Experience comfort and genuine Filipino hospitality in the heart of Bayawan City</p>
      <div>
        <a href="dashboard.php#quick-booking" class="btn btn-light btn-lg px-5 me-3">
          <i class="bi bi-calendar-plus me-2"></i>Book Now
        </a>
        <a href="dashboard.php" class="btn btn-outline-light btn-lg px-5">
          <i class="bi bi-arrow-left me-2"></i>Back to Dashboard
        </a>
      </div>
    </div>
  </div>

  <!-- Developer Credit -->
  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> 
    Developed with <i class="bi bi-heart-fill mx-1"></i> by <strong>Klyde M Castro</strong> 
    • <?= date("Y") ?> • 
    <i class="bi bi-telephone-fill me-1"></i> 0977 022 2489
  </div>

</div>

<script>
// Quick book function
function quickBook(roomType, price) {
    // Set session variables via AJAX or redirect with params
    window.location.href = 'dashboard.php#quick-booking?type=' + encodeURIComponent(roomType) + '&price=' + price;
}

// Add click event to cards
document.querySelectorAll('.card').forEach(card => {
    card.addEventListener('click', function(e) {
        if (e.target.tagName === 'A' || e.target.tagName === 'BUTTON' || e.target.closest('a') || e.target.closest('button')) {
            return;
        }
        // Find the form and submit it
        const form = this.querySelector('form');
        if (form) {
            form.submit();
        } else {
            window.location.href = 'dashboard.php#quick-booking';
        }
    });
});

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

// Auto-hide alerts if any
setTimeout(function() {
    document.querySelectorAll('.alert').forEach(function(alert) {
        let bsAlert = new bootstrap.Alert(alert);
        bsAlert.close();
    });
}, 5000);
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>