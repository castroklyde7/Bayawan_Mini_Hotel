<?php
// admin/rooms.php
require_once '../config.php';
require_once '../functions.php';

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

// Handle POST actions: Add, Edit, Delete, Update Status
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'add') {
            $stmt = $pdo->prepare("
                INSERT INTO rooms (room_number, room_type, price_per_night, capacity, amenities, description, floor, has_wifi, has_tv, has_ac, has_minibar, status, is_active)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'available', 1)
            ");
            $stmt->execute([
                trim($_POST['room_number']),
                $_POST['room_type'],
                (float)$_POST['price'],
                (int)$_POST['capacity'],
                trim($_POST['amenities']),
                trim($_POST['description'] ?? ''),
                (int)($_POST['floor'] ?? 1),
                isset($_POST['has_wifi']) ? 1 : 0,
                isset($_POST['has_tv']) ? 1 : 0,
                isset($_POST['has_ac']) ? 1 : 0,
                isset($_POST['has_minibar']) ? 1 : 0
            ]);
            $_SESSION['room_message'] = ['type' => 'success', 'message' => "Room added successfully!"];
        }

        elseif ($action === 'edit' && !empty($_POST['room_id'])) {
            $stmt = $pdo->prepare("
                UPDATE rooms 
                SET room_number = ?, room_type = ?, price_per_night = ?, capacity = ?, 
                    amenities = ?, description = ?, floor = ?, has_wifi = ?, has_tv = ?, 
                    has_ac = ?, has_minibar = ?
                WHERE id = ?
            ");
            $stmt->execute([
                trim($_POST['room_number']),
                $_POST['room_type'],
                (float)$_POST['price'],
                (int)$_POST['capacity'],
                trim($_POST['amenities']),
                trim($_POST['description'] ?? ''),
                (int)($_POST['floor'] ?? 1),
                isset($_POST['has_wifi']) ? 1 : 0,
                isset($_POST['has_tv']) ? 1 : 0,
                isset($_POST['has_ac']) ? 1 : 0,
                isset($_POST['has_minibar']) ? 1 : 0,
                (int)$_POST['room_id']
            ]);
            $_SESSION['room_message'] = ['type' => 'success', 'message' => "Room updated successfully!"];
        }

        elseif ($action === 'update_status' && !empty($_POST['room_id'])) {
            $allowedStatuses = ['available', 'occupied', 'maintenance', 'cleaning'];
            $newStatus = $_POST['status'];
            
            if (in_array($newStatus, $allowedStatuses)) {
                $stmt = $pdo->prepare("UPDATE rooms SET status = ? WHERE id = ?");
                $stmt->execute([$newStatus, (int)$_POST['room_id']]);
                $_SESSION['room_message'] = ['type' => 'success', 'message' => "Room status updated to " . ucfirst($newStatus) . "!"];
            }
        }

        elseif ($action === 'delete' && !empty($_POST['room_id'])) {
            // Check if room has bookings before deleting
            $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE room_id = ?");
            $checkStmt->execute([(int)$_POST['room_id']]);
            $bookingCount = $checkStmt->fetchColumn();
            
            if ($bookingCount > 0) {
                // Soft delete - just mark as inactive
                $stmt = $pdo->prepare("UPDATE rooms SET is_active = 0 WHERE id = ?");
                $stmt->execute([(int)$_POST['room_id']]);
                $_SESSION['room_message'] = ['type' => 'warning', 'message' => "Room has existing bookings. It has been deactivated instead."];
            } else {
                // Hard delete - no bookings, safe to remove
                $stmt = $pdo->prepare("DELETE FROM rooms WHERE id = ?");
                $stmt->execute([(int)$_POST['room_id']]);
                $_SESSION['room_message'] = ['type' => 'success', 'message' => "Room deleted successfully!"];
            }
        }

    } catch (PDOException $e) {
        $_SESSION['room_message'] = ['type' => 'danger', 'message' => "Database error: " . $e->getMessage()];
    }

    header("Location: rooms.php");
    exit;
}

// Fetch all active rooms (and optionally inactive if we want to show them)
$rooms = $pdo->query("SELECT * FROM rooms ORDER BY is_active DESC, room_number")->fetchAll();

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

// Get statistics
$totalRooms = count($rooms);
$activeRooms = array_filter($rooms, function($r) { return $r['is_active'] == 1; });
$availableRooms = array_filter($rooms, function($r) { return $r['status'] === 'available' && $r['is_active'] == 1; });
$occupiedRooms = array_filter($rooms, function($r) { return $r['status'] === 'occupied' && $r['is_active'] == 1; });
$maintenanceRooms = array_filter($rooms, function($r) { return $r['status'] === 'maintenance' && $r['is_active'] == 1; });
$cleaningRooms = array_filter($rooms, function($r) { return $r['status'] === 'cleaning' && $r['is_active'] == 1; });
$inactiveRooms = array_filter($rooms, function($r) { return $r['is_active'] == 0; });

// Group rooms by type
$roomsByType = [];
foreach ($rooms as $room) {
    $type = $room['room_type'] ?: 'Uncategorized';
    if (!isset($roomsByType[$type])) {
        $roomsByType[$type] = [];
    }
    $roomsByType[$type][] = $room;
}

// Get distinct room types from database for filter
$roomTypes = $pdo->query("SELECT DISTINCT room_type FROM rooms WHERE room_type IS NOT NULL AND room_type != '' ORDER BY room_type")->fetchAll(PDO::FETCH_COLUMN);
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Manage Rooms - Bayawan Mini Hotel Admin</title>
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
    
    /* Room Badges */
    .room-number-badge {
      background: linear-gradient(135deg, var(--primary), var(--primary-dark));
      color: white;
      padding: 0.4rem 0.8rem;
      border-radius: 50px;
      font-weight: 600;
      font-size: 0.85rem;
      display: inline-block;
    }
    
    .room-type-badge {
      background: linear-gradient(135deg, var(--info), #2980b9);
      color: white;
      padding: 0.3rem 0.8rem;
      border-radius: 50px;
      font-size: 0.8rem;
      font-weight: 600;
    }
    
    /* Status Badges */
    .badge.bg-success { background: linear-gradient(135deg, var(--success), #2ecc71) !important; }
    .badge.bg-warning { background: linear-gradient(135deg, var(--warning), var(--primary)) !important; }
    .badge.bg-danger { background: linear-gradient(135deg, var(--danger), #c0392b) !important; }
    .badge.bg-info { background: linear-gradient(135deg, var(--info), #2980b9) !important; }
    .badge.bg-secondary { background: linear-gradient(135deg, #95a5a6, #7f8c8d) !important; }
    
    /* Form Styles */
    .add-room-form {
      background: rgba(255,255,255,0.5);
      padding: 1.5rem;
      border-radius: 20px;
    }
    
    .form-control, .form-select {
      border-radius: 16px;
      padding: 0.6rem 1rem;
      border: 2px solid rgba(0,0,0,0.05);
      transition: all 0.3s ease;
    }
    
    .form-control:focus, .form-select:focus {
      border-color: var(--primary);
      box-shadow: 0 0 0 4px rgba(230, 126, 34, 0.15);
    }
    
    .input-group-text {
      border-radius: 16px 0 0 16px;
      border: 2px solid rgba(0,0,0,0.05);
      border-right: none;
      background: white;
    }
    
    .input-group .form-control {
      border-radius: 0 16px 16px 0;
    }
    
    .form-label {
      font-weight: 600;
      color: var(--gray-700);
      font-size: 0.9rem;
      margin-bottom: 0.3rem;
    }
    
    /* Amenities icons */
    .amenities-icons {
      display: flex;
      gap: 8px;
      flex-wrap: wrap;
    }
    
    .amenity-icon {
      width: 32px;
      height: 32px;
      background: rgba(230, 126, 34, 0.1);
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      color: var(--primary);
      font-size: 1rem;
      transition: all 0.3s ease;
    }
    
    .amenity-icon.active {
      background: var(--primary);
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
    
    .table tr.inactive {
      opacity: 0.6;
      background: rgba(0,0,0,0.02);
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
      padding: 0.8rem 2rem;
      font-size: 1rem;
    }
    
    /* Status update dropdown */
    .status-dropdown {
      border: none;
      background: transparent;
      font-weight: 600;
      cursor: pointer;
      padding: 0.3rem 0.5rem;
      border-radius: 50px;
    }
    
    .status-dropdown option {
      background: white;
      color: var(--gray-800);
    }
    
    /* Modal Styles */
    .modal-content {
      background: rgba(255,255,255,0.95);
      backdrop-filter: blur(10px);
      border: none;
      border-radius: 24px;
    }
    
    .modal-header {
      background: linear-gradient(135deg, var(--secondary), var(--secondary-light));
      color: white;
      border-radius: 24px 24px 0 0;
      border-bottom: 3px solid var(--primary);
    }
    
    .modal-header .btn-close {
      filter: brightness(0) invert(1);
    }
    
    .modal-header.bg-danger {
      background: linear-gradient(135deg, var(--danger), #c0392b) !important;
    }
    
    .modal-footer {
      border-top: 1px solid rgba(0,0,0,0.05);
    }
    
    /* Rating stars */
    .rating-stars {
      color: var(--warning);
      font-size: 0.8rem;
    }
    
    /* Section IDs for scrolling */
    #stats, #add-room, #rooms-list {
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
    
    /* Empty State */
    .empty-state {
      padding: 3rem;
      text-align: center;
    }
    
    .empty-state i {
      font-size: 3rem;
      color: var(--gray-400);
      margin-bottom: 1rem;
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
              <a class="dropdown-item active" href="rooms.php">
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
            <li><a class="dropdown-item" href="../dashboard.php"><i class="bi bi-house"></i> Main Dashboard</a></li>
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
      <i class="bi bi-door-open me-2"></i><?= $greeting ?>, Admin <?= htmlspecialchars(explode(' ', $admin['full_name'])[0]) ?>!
    </div>
    <h1 class="display-4 fw-bold">Manage Rooms</h1>
    <p class="lead">Add, edit, and manage all hotel rooms and apartelles at Bayawan Mini Hotel</p>
  </div>
</section>

<!-- Main Content -->
<div class="container mt-4 pb-5">

  <!-- Quick Navigation Bar - Movable/Clickable -->
  <div class="quick-nav" id="quickNav">
    <a href="#stats" class="quick-nav-item"><i class="bi bi-graph-up"></i> Statistics</a>
    <a href="#add-room" class="quick-nav-item"><i class="bi bi-plus-circle"></i> Add Room</a>
    <a href="#rooms-list" class="quick-nav-item"><i class="bi bi-list-columns"></i> Room List</a>
  </div>

  <!-- Flash Messages -->
  <?php if (isset($_SESSION['room_message'])): ?>
    <div class="alert alert-<?= $_SESSION['room_message']['type'] === 'success' ? 'success' : ($_SESSION['room_message']['type'] === 'warning' ? 'warning' : 'danger') ?> alert-dismissible fade show" role="alert">
      <i class="bi bi-<?= $_SESSION['room_message']['type'] === 'success' ? 'check-circle' : ($_SESSION['room_message']['type'] === 'warning' ? 'exclamation-triangle' : 'exclamation-triangle') ?>-fill me-2"></i>
      <?= htmlspecialchars($_SESSION['room_message']['message']) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
    <?php unset($_SESSION['room_message']); ?>
  <?php endif; ?>

  <!-- Statistics Cards -->
  <div id="stats" class="row g-4 mb-5">
    <div class="col-md-2">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-door-open"></i>
        </div>
        <div class="stat-value"><?= count($activeRooms) ?></div>
        <div class="stat-label">Active Rooms</div>
        <small class="text-muted">Total <?= $totalRooms ?></small>
      </div>
    </div>
    <div class="col-md-2">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-check-circle"></i>
        </div>
        <div class="stat-value"><?= count($availableRooms) ?></div>
        <div class="stat-label">Available</div>
        <small class="text-muted">Ready for guests</small>
      </div>
    </div>
    <div class="col-md-2">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-person-fill"></i>
        </div>
        <div class="stat-value"><?= count($occupiedRooms) ?></div>
        <div class="stat-label">Occupied</div>
        <small class="text-muted">Currently booked</small>
      </div>
    </div>
    <div class="col-md-2">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-brush"></i>
        </div>
        <div class="stat-value"><?= count($cleaningRooms) ?></div>
        <div class="stat-label">Cleaning</div>
        <small class="text-muted">Being prepared</small>
      </div>
    </div>
    <div class="col-md-2">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-tools"></i>
        </div>
        <div class="stat-value"><?= count($maintenanceRooms) ?></div>
        <div class="stat-label">Maintenance</div>
        <small class="text-muted">Out of service</small>
      </div>
    </div>
    <div class="col-md-2">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-archive"></i>
        </div>
        <div class="stat-value"><?= count($inactiveRooms) ?></div>
        <div class="stat-label">Inactive</div>
        <small class="text-muted">Deactivated</small>
      </div>
    </div>
  </div>

  <!-- Add Room Card -->
  <div id="add-room" class="card mb-5">
    <div class="card-header">
      <h4><i class="bi bi-plus-circle me-2"></i>Add New Room</h4>
    </div>
    <div class="card-body">
      <form method="POST" class="add-room-form">
        <input type="hidden" name="action" value="add">
        <div class="row g-3">
          <div class="col-md-2">
            <label class="form-label">Room Number</label>
            <input type="text" name="room_number" class="form-control" placeholder="e.g. 101" required>
          </div>
          <div class="col-md-3">
            <label class="form-label">Room Type</label>
            <select name="room_type" class="form-select" required>
              <option value="" disabled selected>Select room type</option>
              <option value="standard">Standard Room</option>
              <option value="deluxe">Deluxe Room</option>
              <option value="garden">Garden Room</option>
              <option value="tudor apartelle">Tudor Apartelle</option>
              <option value="swiss apartelle">Swiss Apartelle</option>
              <option value="mediterranean apartelle">Mediterranean Apartelle</option>
            </select>
          </div>
          <div class="col-md-2">
            <label class="form-label">Price/Night</label>
            <div class="input-group">
              <span class="input-group-text">₱</span>
              <input type="number" name="price" class="form-control" placeholder="0.00" step="0.01" min="0" required>
            </div>
          </div>
          <div class="col-md-2">
            <label class="form-label">Capacity</label>
            <input type="number" name="capacity" class="form-control" placeholder="Max guests" value="2" min="1" required>
          </div>
          <div class="col-md-1">
            <label class="form-label">Floor</label>
            <input type="number" name="floor" class="form-control" value="1" min="1">
          </div>
          <div class="col-md-2">
            <label class="form-label">Amenities</label>
            <input type="text" name="amenities" class="form-control" placeholder="WiFi, TV, etc.">
          </div>
          
          <div class="col-12">
            <label class="form-label">Room Features</label>
            <div class="d-flex gap-3 flex-wrap">
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="has_wifi" id="has_wifi" checked>
                <label class="form-check-label" for="has_wifi">
                  <i class="bi bi-wifi"></i> WiFi
                </label>
              </div>
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="has_tv" id="has_tv" checked>
                <label class="form-check-label" for="has_tv">
                  <i class="bi bi-tv"></i> TV
                </label>
              </div>
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="has_ac" id="has_ac" checked>
                <label class="form-check-label" for="has_ac">
                  <i class="bi bi-snow"></i> Air Conditioning
                </label>
              </div>
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="has_minibar" id="has_minibar">
                <label class="form-check-label" for="has_minibar">
                  <i class="bi bi-cup-straw"></i> Mini-bar
                </label>
              </div>
            </div>
          </div>
          
          <div class="col-12">
            <label class="form-label">Description</label>
            <textarea name="description" class="form-control" rows="2" placeholder="Room description (optional)"></textarea>
          </div>
          <div class="col-12 text-end">
            <button type="submit" class="btn btn-primary">
              <i class="bi bi-save me-2"></i>Add Room
            </button>
          </div>
        </div>
      </form>
    </div>
  </div>

  <!-- Rooms by Type -->
  <div id="rooms-list">
    <?php if (empty($rooms)): ?>
      <div class="card">
        <div class="card-body empty-state">
          <i class="bi bi-door-open"></i>
          <h5>No rooms added yet</h5>
          <p class="text-muted">Use the form above to add your first room.</p>
        </div>
      </div>
    <?php else: ?>
      <!-- Filter tabs -->
      <ul class="nav nav-tabs mb-4" id="roomTabs" role="tablist">
        <li class="nav-item" role="presentation">
          <button class="nav-link active" id="all-tab" data-bs-toggle="tab" data-bs-target="#all" type="button" role="tab">All Rooms</button>
        </li>
        <?php foreach ($roomsByType as $type => $typeRooms): ?>
          <li class="nav-item" role="presentation">
            <button class="nav-link" id="<?= preg_replace('/[^a-z0-9]/i', '', $type) ?>-tab" data-bs-toggle="tab" data-bs-target="#<?= preg_replace('/[^a-z0-9]/i', '', $type) ?>" type="button" role="tab">
              <?= htmlspecialchars($type) ?>
            </button>
          </li>
        <?php endforeach; ?>
      </ul>
      
      <div class="tab-content" id="roomTabsContent">
        <!-- All Rooms Tab -->
        <div class="tab-pane fade show active" id="all" role="tabpanel">
          <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
              <h5><i class="bi bi-grid me-2"></i>All Rooms</h5>
              <span class="badge bg-primary"><?= count($rooms) ?> total</span>
            </div>
            <div class="card-body p-0">
              <div class="table-responsive">
                <table class="table table-hover align-middle">
                  <thead>
                    <tr>
                      <th>Room No</th>
                      <th>Floor</th>
                      <th>Type</th>
                      <th>Price</th>
                      <th>Capacity</th>
                      <th>Amenities</th>
                      <th>Rating</th>
                      <th>Status</th>
                      <th>Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($rooms as $room): ?>
                      <tr class="<?= $room['is_active'] ? '' : 'inactive' ?>">
                        <td>
                          <span class="room-number-badge">
                            <?= htmlspecialchars($room['room_number']) ?>
                          </span>
                          <?php if (!$room['is_active']): ?>
                            <br><small class="text-danger">Inactive</small>
                          <?php endif; ?>
                        </td>
                        <td>Floor <?= $room['floor'] ?? 1 ?></td>
                        <td>
                          <span class="badge bg-info">
                            <?= htmlspecialchars(ucwords(str_replace('_', ' ', $room['room_type'] ?: 'Not set'))) ?>
                          </span>
                        </td>
                        <td><span class="fw-bold text-primary">₱<?= number_format($room['price_per_night'], 2) ?></span></td>
                        <td><i class="bi bi-people me-1"></i><?= $room['capacity'] ?></td>
                        <td>
                          <div class="amenities-icons">
                            <?php if ($room['has_wifi']): ?><span class="amenity-icon active" title="WiFi"><i class="bi bi-wifi"></i></span><?php endif; ?>
                            <?php if ($room['has_tv']): ?><span class="amenity-icon active" title="TV"><i class="bi bi-tv"></i></span><?php endif; ?>
                            <?php if ($room['has_ac']): ?><span class="amenity-icon active" title="Air Conditioning"><i class="bi bi-snow"></i></span><?php endif; ?>
                            <?php if ($room['has_minibar']): ?><span class="amenity-icon active" title="Mini-bar"><i class="bi bi-cup-straw"></i></span><?php endif; ?>
                          </div>
                          <?php if (!empty($room['amenities']) && !in_array($room['amenities'], ['WiFi, TV, AC, Private Bathroom', 'WiFi, TV, AC, Mini-bar, Private Bathroom'])): ?>
                            <small class="text-muted d-block"><?= htmlspecialchars($room['amenities']) ?></small>
                          <?php endif; ?>
                        </td>
                        <td>
                          <?php if (isset($ratingLookup[$room['id']]) && $ratingLookup[$room['id']] > 0): ?>
                            <span class="rating-stars">
                              <?php $rating = $ratingLookup[$room['id']]; ?>
                              <?php for ($i = 1; $i <= 5; $i++): ?>
                                <?php if ($i <= floor($rating)): ?>
                                  <i class="bi bi-star-fill"></i>
                                <?php elseif ($i - 0.5 <= $rating): ?>
                                  <i class="bi bi-star-half"></i>
                                <?php else: ?>
                                  <i class="bi bi-star"></i>
                                <?php endif; ?>
                              <?php endfor; ?>
                            </span>
                          <?php else: ?>
                            <span class="text-muted">—</span>
                          <?php endif; ?>
                        </td>
                        <td>
                          <form method="POST" style="display: inline;" class="status-form">
                            <input type="hidden" name="action" value="update_status">
                            <input type="hidden" name="room_id" value="<?= $room['id'] ?>">
                            <select name="status" class="status-dropdown badge bg-<?= 
                              $room['status'] === 'available' ? 'success' : 
                              ($room['status'] === 'occupied' ? 'warning' : 
                              ($room['status'] === 'maintenance' ? 'danger' : 
                              ($room['status'] === 'cleaning' ? 'info' : 'secondary'))) 
                            ?>" onchange="this.form.submit()">
                              <option value="available" <?= $room['status'] === 'available' ? 'selected' : '' ?>>Available</option>
                              <option value="occupied" <?= $room['status'] === 'occupied' ? 'selected' : '' ?>>Occupied</option>
                              <option value="maintenance" <?= $room['status'] === 'maintenance' ? 'selected' : '' ?>>Maintenance</option>
                              <option value="cleaning" <?= $room['status'] === 'cleaning' ? 'selected' : '' ?>>Cleaning</option>
                            </select>
                          </form>
                        </td>
                        <td>
                          <div class="btn-group btn-group-sm" role="group">
                            <button class="btn btn-outline-warning edit-btn"
                                    data-bs-toggle="modal"
                                    data-bs-target="#editModal"
                                    data-id="<?= $room['id'] ?>"
                                    data-number="<?= htmlspecialchars($room['room_number']) ?>"
                                    data-type="<?= htmlspecialchars($room['room_type'] ?? '') ?>"
                                    data-price="<?= $room['price_per_night'] ?>"
                                    data-capacity="<?= $room['capacity'] ?>"
                                    data-floor="<?= $room['floor'] ?? 1 ?>"
                                    data-wifi="<?= $room['has_wifi'] ?>"
                                    data-tv="<?= $room['has_tv'] ?>"
                                    data-ac="<?= $room['has_ac'] ?>"
                                    data-minibar="<?= $room['has_minibar'] ?>"
                                    data-amenities="<?= htmlspecialchars($room['amenities'] ?? '') ?>"
                                    data-desc="<?= htmlspecialchars($room['description'] ?? '') ?>"
                                    title="Edit Room">
                              <i class="bi bi-pencil"></i>
                            </button>
                            <button class="btn btn-outline-danger delete-btn"
                                    data-id="<?= $room['id'] ?>"
                                    data-number="<?= htmlspecialchars($room['room_number']) ?>"
                                    data-active="<?= $room['is_active'] ?>"
                                    title="Delete/Deactivate Room">
                              <i class="bi bi-trash"></i>
                            </button>
                          </div>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
        
        <!-- Individual Type Tabs -->
        <?php foreach ($roomsByType as $type => $typeRooms): ?>
          <div class="tab-pane fade" id="<?= preg_replace('/[^a-z0-9]/i', '', $type) ?>" role="tabpanel">
            <div class="card">
              <div class="card-header d-flex justify-content-between align-items-center">
                <h5><i class="bi bi-grid me-2"></i><?= htmlspecialchars($type) ?></h5>
                <span class="badge bg-primary"><?= count($typeRooms) ?> rooms</span>
              </div>
              <div class="card-body p-0">
                <div class="table-responsive">
                  <table class="table table-hover align-middle">
                    <thead>
                      <tr>
                        <th>Room No</th>
                        <th>Floor</th>
                        <th>Price</th>
                        <th>Capacity</th>
                        <th>Rating</th>
                        <th>Status</th>
                        <th>Actions</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($typeRooms as $room): ?>
                        <tr class="<?= $room['is_active'] ? '' : 'inactive' ?>">
                          <td>
                            <span class="room-number-badge">
                              <?= htmlspecialchars($room['room_number']) ?>
                            </span>
                          </td>
                          <td>Floor <?= $room['floor'] ?? 1 ?></td>
                          <td><span class="fw-bold text-primary">₱<?= number_format($room['price_per_night'], 2) ?></span></td>
                          <td><i class="bi bi-people me-1"></i><?= $room['capacity'] ?></td>
                          <td>
                            <?php if (isset($ratingLookup[$room['id']]) && $ratingLookup[$room['id']] > 0): ?>
                              <span class="rating-stars">
                                <?php $rating = $ratingLookup[$room['id']]; ?>
                                <?php for ($i = 1; $i <= 5; $i++): ?>
                                  <?php if ($i <= floor($rating)): ?>
                                    <i class="bi bi-star-fill"></i>
                                  <?php elseif ($i - 0.5 <= $rating): ?>
                                    <i class="bi bi-star-half"></i>
                                  <?php else: ?>
                                    <i class="bi bi-star"></i>
                                  <?php endif; ?>
                                <?php endfor; ?>
                              </span>
                            <?php else: ?>
                              <span class="text-muted">—</span>
                            <?php endif; ?>
                          </td>
                          <td>
                            <span class="badge bg-<?= 
                              $room['status'] === 'available' ? 'success' : 
                              ($room['status'] === 'occupied' ? 'warning' : 
                              ($room['status'] === 'maintenance' ? 'danger' : 
                              ($room['status'] === 'cleaning' ? 'info' : 'secondary'))) 
                            ?>">
                              <?= ucfirst($room['status']) ?>
                            </span>
                          </td>
                          <td>
                            <div class="btn-group btn-group-sm">
                              <button class="btn btn-outline-warning edit-btn"
                                      data-id="<?= $room['id'] ?>"
                                      data-number="<?= htmlspecialchars($room['room_number']) ?>"
                                      data-type="<?= htmlspecialchars($room['room_type'] ?? '') ?>"
                                      data-price="<?= $room['price_per_night'] ?>"
                                      data-capacity="<?= $room['capacity'] ?>"
                                      data-floor="<?= $room['floor'] ?? 1 ?>"
                                      data-wifi="<?= $room['has_wifi'] ?>"
                                      data-tv="<?= $room['has_tv'] ?>"
                                      data-ac="<?= $room['has_ac'] ?>"
                                      data-minibar="<?= $room['has_minibar'] ?>"
                                      data-amenities="<?= htmlspecialchars($room['amenities'] ?? '') ?>"
                                      data-desc="<?= htmlspecialchars($room['description'] ?? '') ?>"
                                      data-bs-toggle="modal"
                                      data-bs-target="#editModal">
                                <i class="bi bi-pencil"></i>
                              </button>
                            </div>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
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

<!-- Edit Modal -->
<div class="modal fade" id="editModal" tabindex="-1" aria-labelledby="editModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">
          <i class="bi bi-pencil-square me-2"></i>Edit Room
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <form method="POST">
        <div class="modal-body">
          <input type="hidden" name="action" value="edit">
          <input type="hidden" name="room_id" id="edit_room_id">
          
          <div class="row">
            <div class="col-md-6 mb-3">
              <label class="form-label fw-bold">Room Number</label>
              <input type="text" name="room_number" id="edit_room_number" class="form-control" required>
            </div>
            <div class="col-md-6 mb-3">
              <label class="form-label fw-bold">Room Type</label>
              <select name="room_type" id="edit_room_type" class="form-select" required>
                <option value="standard">Standard Room</option>
                <option value="deluxe">Deluxe Room</option>
                <option value="garden">Garden Room</option>
                <option value="tudor apartelle">Tudor Apartelle</option>
                <option value="swiss apartelle">Swiss Apartelle</option>
                <option value="mediterranean apartelle">Mediterranean Apartelle</option>
              </select>
            </div>
          </div>
          
          <div class="row">
            <div class="col-md-4 mb-3">
              <label class="form-label fw-bold">Price per Night</label>
              <div class="input-group">
                <span class="input-group-text">₱</span>
                <input type="number" name="price" id="edit_price" class="form-control" step="0.01" min="0" required>
              </div>
            </div>
            <div class="col-md-4 mb-3">
              <label class="form-label fw-bold">Capacity</label>
              <input type="number" name="capacity" id="edit_capacity" class="form-control" min="1" required>
            </div>
            <div class="col-md-4 mb-3">
              <label class="form-label fw-bold">Floor</label>
              <input type="number" name="floor" id="edit_floor" class="form-control" min="1" value="1">
            </div>
          </div>
          
          <div class="mb-3">
            <label class="form-label fw-bold">Room Features</label>
            <div class="d-flex gap-3 flex-wrap">
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="has_wifi" id="edit_has_wifi">
                <label class="form-check-label" for="edit_has_wifi">
                  <i class="bi bi-wifi"></i> WiFi
                </label>
              </div>
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="has_tv" id="edit_has_tv">
                <label class="form-check-label" for="edit_has_tv">
                  <i class="bi bi-tv"></i> TV
                </label>
              </div>
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="has_ac" id="edit_has_ac">
                <label class="form-check-label" for="edit_has_ac">
                  <i class="bi bi-snow"></i> Air Conditioning
                </label>
              </div>
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="has_minibar" id="edit_has_minibar">
                <label class="form-check-label" for="edit_has_minibar">
                  <i class="bi bi-cup-straw"></i> Mini-bar
                </label>
              </div>
            </div>
          </div>
          
          <div class="mb-3">
            <label class="form-label fw-bold">Amenities (comma separated)</label>
            <input type="text" name="amenities" id="edit_amenities" class="form-control" placeholder="WiFi, TV, Air Conditioning, etc.">
          </div>
          
          <div class="mb-3">
            <label class="form-label fw-bold">Description</label>
            <textarea name="description" id="edit_description" class="form-control" rows="3" placeholder="Detailed room description..."></textarea>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
            <i class="bi bi-x-circle me-2"></i>Cancel
          </button>
          <button type="submit" class="btn btn-primary">
            <i class="bi bi-save me-2"></i>Save Changes
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal fade" id="deleteModal" tabindex="-1" aria-labelledby="deleteModalLabel" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header bg-danger text-white">
        <h5 class="modal-title">
          <i class="bi bi-exclamation-triangle-fill me-2"></i>Confirm Delete
        </h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p>Are you sure you want to delete room <strong id="delete_room_number"></strong>?</p>
        <div class="alert alert-warning" id="delete_warning">
          <i class="bi bi-info-circle-fill me-2"></i>
          Rooms with existing bookings will be deactivated instead of deleted.
        </div>
      </div>
      <form method="POST" id="deleteForm">
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="room_id" id="delete_room_id">
      </form>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
          <i class="bi bi-x-circle me-2"></i>Cancel
        </button>
        <button type="submit" form="deleteForm" class="btn btn-danger">
          <i class="bi bi-trash me-2"></i>Delete Room
        </button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Edit button - fill modal
document.querySelectorAll('.edit-btn').forEach(btn => {
  btn.addEventListener('click', function() {
    document.getElementById('edit_room_id').value       = this.dataset.id;
    document.getElementById('edit_room_number').value   = this.dataset.number;
    document.getElementById('edit_room_type').value     = this.dataset.type;
    document.getElementById('edit_price').value         = this.dataset.price;
    document.getElementById('edit_capacity').value      = this.dataset.capacity;
    document.getElementById('edit_floor').value         = this.dataset.floor || 1;
    document.getElementById('edit_has_wifi').checked    = this.dataset.wifi == 1;
    document.getElementById('edit_has_tv').checked      = this.dataset.tv == 1;
    document.getElementById('edit_has_ac').checked      = this.dataset.ac == 1;
    document.getElementById('edit_has_minibar').checked = this.dataset.minibar == 1;
    document.getElementById('edit_amenities').value     = this.dataset.amenities || '';
    document.getElementById('edit_description').value   = this.dataset.desc || '';
  });
});

// Delete button - show confirmation
document.querySelectorAll('.delete-btn').forEach(btn => {
  btn.addEventListener('click', function(e) {
    e.preventDefault();
    document.getElementById('delete_room_id').value = this.dataset.id;
    document.getElementById('delete_room_number').textContent = this.dataset.number;
    
    // Update warning message if room is already inactive
    if (this.dataset.active == 0) {
      document.getElementById('delete_warning').innerHTML = 
        '<i class="bi bi-info-circle-fill me-2"></i> This room is already inactive. It will be permanently deleted.';
    } else {
      document.getElementById('delete_warning').innerHTML = 
        '<i class="bi bi-info-circle-fill me-2"></i> Rooms with existing bookings will be deactivated instead of deleted.';
    }
    
    new bootstrap.Modal(document.getElementById('deleteModal')).show();
  });
});

// Auto-submit status forms
document.querySelectorAll('.status-dropdown').forEach(select => {
  select.addEventListener('change', function() {
    this.form.submit();
  });
});

// Auto-hide alerts after 5 seconds
setTimeout(function() {
    document.querySelectorAll('.alert').forEach(function(alert) {
        let bsAlert = new bootstrap.Alert(alert);
        bsAlert.close();
    });
}, 5000);

// Movable Quick Navigation
const quickNav = document.getElementById('quickNav');
let isDragging = false;
let startX, startY, initialLeft, initialTop;

if (quickNav) {
    quickNav.addEventListener('mousedown', (e) => {
        // Only allow dragging from the nav bar itself, not from links
        if (e.target === quickNav || e.target.classList.contains('quick-nav')) {
            isDragging = true;
            quickNav.classList.add('dragging');
            
            // Get initial mouse position
            startX = e.clientX;
            startY = e.clientY;
            
            // Get current position
            const rect = quickNav.getBoundingClientRect();
            initialLeft = rect.left;
            initialTop = rect.top;
            
            // Prevent text selection during drag
            e.preventDefault();
        }
    });

    document.addEventListener('mousemove', (e) => {
        if (!isDragging) return;
        
        // Calculate new position
        const dx = e.clientX - startX;
        const dy = e.clientY - startY;
        
        let newLeft = initialLeft + dx;
        let newTop = initialTop + dy;
        
        // Keep within viewport bounds
        const navRect = quickNav.getBoundingClientRect();
        const viewportWidth = window.innerWidth;
        const viewportHeight = window.innerHeight;
        
        newLeft = Math.max(10, Math.min(viewportWidth - navRect.width - 10, newLeft));
        newTop = Math.max(10, Math.min(viewportHeight - navRect.height - 10, newTop));
        
        // Apply new position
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

    // Reset position on double click
    quickNav.addEventListener('dblclick', () => {
        quickNav.style.position = '';
        quickNav.style.left = '';
        quickNav.style.top = '';
    });

    // Smooth scroll for quick nav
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