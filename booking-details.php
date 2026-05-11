<?php
require_once 'config.php';
require_once 'functions.php';

if (!isset($_SESSION['user_id'])) {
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

// Get booking ID from URL
$bookingId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($bookingId <= 0) {
    header("Location: my-bookings.php");
    exit;
}

// Handle cancellation request
if (isset($_GET['cancel_booking'])) {
    $bookingId = (int)$_GET['cancel_booking'];
    
    // Verify the booking belongs to the current user
    $checkStmt = $pdo->prepare("SELECT id, status, check_in, room_id, user_id FROM bookings WHERE id = ? AND user_id = ?");
    $checkStmt->execute([$bookingId, $_SESSION['user_id']]);
    $booking = $checkStmt->fetch();
    
    if ($booking) {
        // Check if booking can be cancelled (pending or confirmed with future check-in)
        if ($booking['status'] === 'pending' || 
            ($booking['status'] === 'confirmed' && strtotime($booking['check_in']) > time())) {
            
            try {
                $pdo->beginTransaction();
                
                // Update booking status to cancelled
                $cancelStmt = $pdo->prepare("UPDATE bookings SET status = 'cancelled' WHERE id = ?");
                $cancelStmt->execute([$bookingId]);
                
                // Update payment status to refunded if exists
                $updatePayment = $pdo->prepare("UPDATE payments SET payment_status = 'refunded' WHERE booking_id = ?");
                $updatePayment->execute([$bookingId]);
                
                // Update room status if it was booked
                $updateRoom = $pdo->prepare("UPDATE rooms SET status = 'available' WHERE id = ?");
                $updateRoom->execute([$booking['room_id']]);
                
                // Add to booking history
                $historyStmt = $pdo->prepare("
                    INSERT INTO booking_history (booking_id, user_id, action, old_value, new_value, notes)
                    VALUES (?, ?, 'cancelled', ?, 'cancelled', 'Booking cancelled by user')
                ");
                $historyStmt->execute([$bookingId, $_SESSION['user_id'], $booking['status']]);
                
                // Create notification
                $notifStmt = $pdo->prepare("
                    INSERT INTO notifications (user_id, type, title, message, link)
                    VALUES (?, 'booking', 'Booking Cancelled', ?, 'my-bookings.php')
                ");
                $notifStmt->execute([$_SESSION['user_id'], "Booking #$bookingId has been cancelled."]);
                
                $pdo->commit();
                
                $_SESSION['booking_message'] = "Booking #$bookingId has been cancelled successfully.";
                $_SESSION['message_type'] = 'success';
            } catch (Exception $e) {
                $pdo->rollBack();
                $_SESSION['booking_message'] = "Error cancelling booking: " . $e->getMessage();
                $_SESSION['message_type'] = 'danger';
            }
        } else {
            $_SESSION['booking_message'] = "Unable to cancel this booking. It may be too late to cancel or already processed.";
            $_SESSION['message_type'] = 'danger';
        }
    } else {
        $_SESSION['booking_message'] = "Booking not found.";
        $_SESSION['message_type'] = 'danger';
    }
    
    header("Location: my-bookings.php");
    exit;
}

// Fetch booking details with all related information
$stmt = $pdo->prepare("
    SELECT 
        b.*,
        u.full_name, 
        u.email, 
        u.phone, 
        u.address,
        u.created_at AS user_since,
        r.id AS room_id,
        r.room_number, 
        r.room_type AS actual_room_type,
        r.price_per_night,
        r.capacity,
        r.floor,
        r.has_wifi,
        r.has_tv,
        r.has_ac,
        r.has_minibar,
        r.amenities,
        r.description AS room_description,
        p.id AS payment_id,
        p.payment_method,
        p.payment_status,
        p.amount AS payment_amount,
        p.paid_at,
        p.transaction_id,
        p.reference_number,
        p.created_at AS payment_created_at,
        (SELECT COUNT(*) FROM reviews WHERE booking_id = b.id) AS has_review
    FROM bookings b
    LEFT JOIN users u ON b.user_id = u.id
    LEFT JOIN rooms r ON b.room_id = r.id
    LEFT JOIN payments p ON b.id = p.booking_id
    WHERE b.id = ? AND b.user_id = ?
");
$stmt->execute([$bookingId, $_SESSION['user_id']]);
$booking = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$booking) {
    $_SESSION['booking_message'] = "Booking not found or you don't have permission to view it.";
    $_SESSION['message_type'] = 'danger';
    header("Location: my-bookings.php");
    exit;
}

// Check if user has active booking (for food button)
$today = date('Y-m-d');
$activeBookingStmt = $pdo->prepare("
    SELECT COUNT(*) FROM bookings 
    WHERE user_id = ? 
    AND status = 'checked_in' 
    AND check_in <= ? 
    AND check_out > ?
");
$activeBookingStmt->execute([$_SESSION['user_id'], $today, $today]);
$hasActiveBooking = $activeBookingStmt->fetchColumn() > 0;

// Calculate nights
$nights = ceil((strtotime($booking['check_out']) - strtotime($booking['check_in'])) / 86400);

// Check if booking is still cancellable
$canCancel = ($booking['status'] === 'pending') || 
            ($booking['status'] === 'confirmed' && strtotime($booking['check_in']) > time());

// Check if review can be submitted
$canReview = $booking['status'] === 'checked_out' && !$booking['has_review'];

// Format amenities as array
$amenities = [];
if (!empty($booking['amenities'])) {
    $amenities = explode(',', $booking['amenities']);
    $amenities = array_map('trim', $amenities);
} else {
    // Add feature-based amenities
    if ($booking['has_wifi']) $amenities[] = 'Free WiFi';
    if ($booking['has_tv']) $amenities[] = 'Cable TV';
    if ($booking['has_ac']) $amenities[] = 'Air Conditioning';
    if ($booking['has_minibar']) $amenities[] = 'Mini-bar';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Booking Details #<?= $bookingId ?> - Bayawan Mini Hotel</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <style>
    :root {
      --primary: #e67e22;
      --primary-dark: #d35400;
      --secondary: #2c3e50;
      --secondary-dark: #1a252f;
      --secondary-light: #34495e;
      --success: #27ae60;
      --danger: #e74c3c;
      --warning: #f39c12;
      --info: #3498db;
      --light: #f8f9fa;
      --dark: #2c3e50;
    }
    
    body {
      background: linear-gradient(135deg, rgba(0,0,0,0.7) 0%, rgba(0,0,0,0.5) 100%), 
                  url('pics/new.jpg') center/cover no-repeat fixed;
      min-height: 100vh;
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

/* This is the key fix - allows clicks to pass through the overlay */
.hero::before {
  content: "";
  position: absolute;
  inset: 0;
  background: linear-gradient(to bottom, rgba(0,0,0,0.3), rgba(0,0,0,0.5));
  pointer-events: none; /* This allows clicks to pass through to elements below */
}

/* Keep hero content interactive */
.hero-content {
  position: relative;
  z-index: 2;
  pointer-events: auto;
}

/* Ensure the badge and text remain clickable */
.hero-badge, .hero h1, .hero .lead {
  pointer-events: auto;
}

    .hero {
      position: relative;
      z-index: 1;
      min-height: 25vh;
      display: flex;
      align-items: center;
      justify-content: center;
      text-align: center;
      color: white;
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
      text-shadow: 2px 2px 20px rgba(0,0,0,0.3);
    }

    .hero .lead {
      font-size: 1.1rem;
      opacity: 0.9;
    }
    
    .card { 
      background: rgba(255, 255, 255, 0.95);
      backdrop-filter: blur(8px); 
      border: none; 
      border-radius: 20px; 
      box-shadow: 0 15px 35px rgba(0,0,0,0.2); 
      overflow: hidden;
      margin-bottom: 1.5rem;
    }
    
    .card-header { 
      background: linear-gradient(135deg, var(--secondary), var(--secondary-light));
      color: white; 
      font-weight: 600;
      padding: 1rem 1.5rem;
      border-bottom: 3px solid var(--primary);
    }
    
    .card-header h5 {
      margin: 0;
      display: flex;
      align-items: center;
      gap: 10px;
    }
    
    .card-header i {
      color: var(--primary);
    }
    
    .card-body {
      padding: 1.5rem;
    }
    
    .info-label {
      font-weight: 600;
      color: var(--secondary);
      font-size: 0.85rem;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      margin-bottom: 0.25rem;
    }
    
    .info-value {
      font-size: 1.1rem;
      margin-bottom: 1rem;
    }
    
    .detail-box {
      background: rgba(255,255,255,0.7);
      border-radius: 16px;
      padding: 1.2rem;
      margin-bottom: 1rem;
      border: 1px solid rgba(0,0,0,0.05);
    }
    
    /* Status Badges */
    .status-badge {
      padding: 0.5rem 1rem;
      border-radius: 50px;
      font-size: 0.9rem;
      font-weight: 600;
      display: inline-block;
      color: white;
    }
    
    .status-pending { background: linear-gradient(135deg, #f39c12, var(--primary)); }
    .status-confirmed { background: linear-gradient(135deg, #27ae60, #2ecc71); }
    .status-checked_in { background: linear-gradient(135deg, #3498db, #2980b9); }
    .status-checked_out { background: linear-gradient(135deg, #95a5a6, #7f8c8d); }
    .status-cancelled { background: linear-gradient(135deg, #e74c3c, #c0392b); }
    
    /* Payment Badges */
    .payment-badge {
      padding: 0.25rem 0.75rem;
      border-radius: 50px;
      font-size: 0.85rem;
      font-weight: 600;
      display: inline-block;
      color: white;
    }
    
    .payment-paid { background: linear-gradient(135deg, #27ae60, #2ecc71); }
    .payment-pending { background: linear-gradient(135deg, #f39c12, var(--primary)); }
    .payment-refunded { background: linear-gradient(135deg, #3498db, #2980b9); }
    .payment-failed { background: linear-gradient(135deg, #e74c3c, #c0392b); }
    
    .room-number-badge {
      background: linear-gradient(135deg, var(--primary), var(--primary-dark));
      color: white;
      padding: 0.3rem 1rem;
      border-radius: 50px;
      font-weight: 600;
      display: inline-block;
    }
    
    .amenity-tag {
      background: rgba(230, 126, 34, 0.1);
      color: var(--secondary);
      padding: 0.3rem 1rem;
      border-radius: 50px;
      font-size: 0.85rem;
      display: inline-block;
      margin-right: 0.5rem;
      margin-bottom: 0.5rem;
      border: 1px solid rgba(230, 126, 34, 0.3);
    }
    
    .amenity-tag i {
      color: var(--primary);
      margin-right: 5px;
    }
    
    .amenity-icon {
      width: 36px;
      height: 36px;
      background: rgba(230, 126, 34, 0.1);
      border-radius: 50%;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      color: var(--primary);
      margin-right: 0.5rem;
    }
    
    .btn-primary { 
      background: linear-gradient(135deg, var(--primary), var(--primary-dark));
      border: none; 
      box-shadow: 0 8px 20px rgba(230, 126, 34, 0.3);
    }
    
    .btn-primary:hover { 
      transform: translateY(-2px);
      box-shadow: 0 15px 30px rgba(230, 126, 34, 0.4);
    }
    
    .btn-outline-primary {
      border: 2px solid var(--primary);
      color: var(--primary);
    }
    
    .btn-outline-primary:hover {
      background: var(--primary);
      color: white;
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
    
    /* Notification badge */
    .notification-badge {
      position: absolute;
      top: 0;
      right: 0;
      transform: translate(25%, -25%);
    }
    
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
    
    .developer-credit strong {
      color: var(--primary);
    }
    
    @keyframes heartbeat {
      0%, 100% { transform: scale(1); }
      25% { transform: scale(1.1); }
      35% { transform: scale(1.15); }
      45% { transform: scale(1.1); }
    }
    
    @media (max-width: 768px) {
      .hero h1 {
        font-size: 2rem;
      }
    }
  </style>
</head>
<body>

<!-- Navbar -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand" href="dashboard.php">
      <i class="bi bi-building me-2"></i>BAYAWAN MINI HOTEL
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
        
        <?php if ($_SESSION['role'] === 'admin'): ?>
          <a class="nav-link" href="admin/index.php">
            <i class="bi bi-shield-lock me-1"></i>Admin
          </a>
        <?php endif; ?>
        
        <a class="nav-link" href="dashboard.php">
          <i class="bi bi-speedometer2 me-1"></i>Dashboard
        </a>
        <a class="nav-link" href="rooms.php">
          <i class="bi bi-door-open me-1"></i>Rooms
        </a>
        
        <?php if ($hasActiveBooking): ?>
          <a class="nav-link" href="foods.php">
            <i class="bi bi-egg-fried me-1"></i>Foods
          </a>
        <?php endif; ?>
        
        <a class="nav-link active" href="my-bookings.php">
          <i class="bi bi-calendar-check me-1"></i>My Bookings
        </a>
        <a class="nav-link" href="messages.php">
          <i class="bi bi-envelope me-1"></i>Messages
          <?php if ($unreadCount > 0): ?>
            <span class="badge bg-danger ms-1"><?= $unreadCount ?></span>
          <?php endif; ?>
        </a>
        <a class="nav-link" href="reviews.php">
          <i class="bi bi-star me-1"></i>Reviews
        </a>
        <a class="nav-link" href="profile.php">
          <i class="bi bi-person me-1"></i>Profile
        </a>
        <a class="nav-link text-danger" href="logout.php">
          <i class="bi bi-box-arrow-right me-1"></i>Logout
        </a>
      </div>
    </div>
  </div>
</nav>

<!-- Hero -->
<section class="hero">
  <div class="hero-content">
    <h1>Booking Details #<?= $bookingId ?></h1>
    <p class="lead">View complete information about your reservation at Bayawan Mini Hotel</p>
  </div>
</section>

<!-- Main Content -->
<div class="container mt-4 pb-5">

  <!-- Status Banner -->
  <div class="alert alert-<?= 
    $booking['status'] === 'confirmed' ? 'success' : 
    ($booking['status'] === 'pending' ? 'warning' : 
    ($booking['status'] === 'checked_in' ? 'info' : 
    ($booking['status'] === 'checked_out' ? 'secondary' : 'danger'))) 
  ?> d-flex justify-content-between align-items-center">
    <div>
      <i class="bi bi-info-circle-fill me-2"></i>
      <strong>Booking Status:</strong> 
      <span class="status-badge status-<?= $booking['status'] ?> ms-2">
        <?= ucfirst(str_replace('_', ' ', $booking['status'])) ?>
      </span>
      <?php if ($booking['status'] === 'confirmed'): ?>
        <span class="ms-3"><i class="bi bi-check-circle"></i> Your booking is confirmed</span>
      <?php elseif ($booking['status'] === 'pending'): ?>
        <span class="ms-3"><i class="bi bi-hourglass-split"></i> Awaiting confirmation</span>
      <?php elseif ($booking['status'] === 'checked_in'): ?>
        <span class="ms-3"><i class="bi bi-box-arrow-in-right"></i> You are checked in</span>
      <?php elseif ($booking['status'] === 'checked_out'): ?>
        <span class="ms-3"><i class="bi bi-box-arrow-right"></i> You have checked out</span>
      <?php elseif ($booking['status'] === 'cancelled'): ?>
        <span class="ms-3"><i class="bi bi-x-circle"></i> This booking has been cancelled</span>
      <?php endif; ?>
    </div>
    <?php if ($canCancel): ?>
      <a href="?cancel_booking=<?= $booking['id'] ?>" class="btn btn-warning btn-sm" onclick="return confirm('Are you sure you want to cancel this booking?')">
        <i class="bi bi-x-circle me-2"></i>Cancel Booking
      </a>
    <?php endif; ?>
  </div>

  <div class="row">
    <!-- Left Column - Booking and Room Details -->
    <div class="col-lg-8">
      <!-- Booking Information -->
      <div class="card mb-4">
        <div class="card-header">
          <h5><i class="bi bi-calendar-check me-2"></i>Booking Information</h5>
        </div>
        <div class="card-body">
          <div class="row">
            <div class="col-md-6">
              <div class="info-label">Booking ID</div>
              <div class="info-value"><strong>#<?= $booking['id'] ?></strong></div>
              
              <div class="info-label">Room Number</div>
              <div class="info-value">
                <?php if (!empty($booking['room_number'])): ?>
                  <span class="room-number-badge"><?= htmlspecialchars($booking['room_number']) ?></span>
                  <?php if ($booking['floor']): ?>
                    <span class="text-muted ms-2">Floor <?= $booking['floor'] ?></span>
                  <?php endif; ?>
                <?php else: ?>
                  <span class="text-muted">Not assigned yet</span>
                <?php endif; ?>
              </div>
              
              <div class="info-label">Room Type</div>
              <div class="info-value">
                <?php if ($booking['room_type']): ?>
                  <span class="badge bg-info">Selected: <?= htmlspecialchars($booking['room_type']) ?></span>
                  <?php if ($booking['room_type'] !== $booking['actual_room_type'] && $booking['actual_room_type']): ?>
                    <br><small class="text-muted">Assigned: <?= ucfirst(str_replace('_', ' ', $booking['actual_room_type'])) ?></small>
                  <?php endif; ?>
                <?php else: ?>
                  <?= ucfirst(str_replace('_', ' ', $booking['actual_room_type'] ?? 'Standard')) ?>
                <?php endif; ?>
              </div>
            </div>
            <div class="col-md-6">
              <div class="info-label">Booking Date</div>
              <div class="info-value">
                <i class="bi bi-clock me-1"></i><?= date('F d, Y h:i A', strtotime($booking['created_at'])) ?>
              </div>
              
              <div class="info-label">Number of Guests</div>
              <div class="info-value">
                <i class="bi bi-people me-1"></i> <?= $booking['guests'] ?> guest<?= $booking['guests'] > 1 ? 's' : '' ?>
              </div>
              
              <?php if (!empty($booking['special_requests'])): ?>
                <div class="info-label">Special Requests</div>
                <div class="info-value">
                  <div class="alert alert-info py-2">
                    <i class="bi bi-chat-quote me-2"></i><?= nl2br(htmlspecialchars($booking['special_requests'])) ?>
                  </div>
                </div>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>

      <!-- Stay Details -->
      <div class="card mb-4">
        <div class="card-header">
          <h5><i class="bi bi-calendar-range me-2"></i>Stay Details</h5>
        </div>
        <div class="card-body">
          <div class="row">
            <div class="col-md-4 text-center">
              <div class="detail-box">
                <i class="bi bi-calendar-check fs-1 text-primary"></i>
                <div class="info-label mt-2">Check-in</div>
                <div class="info-value fw-bold"><?= date('F d, Y', strtotime($booking['check_in'])) ?></div>
                <small class="text-muted">2:00 PM</small>
                <?php if ($booking['checked_in_at']): ?>
                  <br><small class="text-success">Checked in: <?= date('h:i A', strtotime($booking['checked_in_at'])) ?></small>
                <?php endif; ?>
              </div>
            </div>
            <div class="col-md-4 text-center">
              <div class="detail-box">
                <i class="bi bi-moon-stars fs-1 text-warning"></i>
                <div class="info-label mt-2">Duration</div>
                <div class="info-value fw-bold"><?= $nights ?> Night<?= $nights > 1 ? 's' : '' ?></div>
              </div>
            </div>
            <div class="col-md-4 text-center">
              <div class="detail-box">
                <i class="bi bi-calendar-x fs-1 text-danger"></i>
                <div class="info-label mt-2">Check-out</div>
                <div class="info-value fw-bold"><?= date('F d, Y', strtotime($booking['check_out'])) ?></div>
                <small class="text-muted">12:00 NN</small>
                <?php if ($booking['checked_out_at']): ?>
                  <br><small class="text-secondary">Checked out: <?= date('h:i A', strtotime($booking['checked_out_at'])) ?></small>
                <?php endif; ?>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Room Details -->
      <?php if (!empty($booking['room_number'])): ?>
      <div class="card mb-4">
        <div class="card-header">
          <h5><i class="bi bi-door-open me-2"></i>Room Details</h5>
        </div>
        <div class="card-body">
          <div class="row">
            <div class="col-md-6">
              <div class="info-label">Room Number</div>
              <div class="info-value">
                <span class="room-number-badge">
                  <?= htmlspecialchars($booking['room_number']) ?>
                </span>
              </div>
              
              <div class="info-label mt-3">Floor</div>
              <div class="info-value">
                <i class="bi bi-building me-1"></i> Floor <?= $booking['floor'] ?? 1 ?>
              </div>
              
              <div class="info-label mt-3">Capacity</div>
              <div class="info-value">
                <i class="bi bi-people me-1"></i> <?= $booking['capacity'] ?? 2 ?> persons
              </div>
            </div>
            <div class="col-md-6">
              <div class="info-label">Price per Night</div>
              <div class="info-value">₱<?= number_format($booking['price_per_night'] ?? 0, 2) ?></div>
              
              <div class="info-label mt-3">Total Amount</div>
              <div class="info-value"><span class="text-primary fw-bold fs-4">₱<?= number_format($booking['total_price'], 2) ?></span></div>
            </div>
          </div>
          
          <!-- Room Features -->
          <div class="row mt-3">
            <div class="col-12">
              <div class="info-label mb-2">Room Features</div>
              <div>
                <?php if ($booking['has_wifi']): ?>
                  <span class="amenity-icon"><i class="bi bi-wifi"></i></span>
                <?php endif; ?>
                <?php if ($booking['has_tv']): ?>
                  <span class="amenity-icon"><i class="bi bi-tv"></i></span>
                <?php endif; ?>
                <?php if ($booking['has_ac']): ?>
                  <span class="amenity-icon"><i class="bi bi-snow"></i></span>
                <?php endif; ?>
                <?php if ($booking['has_minibar']): ?>
                  <span class="amenity-icon"><i class="bi bi-cup-straw"></i></span>
                <?php endif; ?>
              </div>
            </div>
          </div>
          
          <?php if (!empty($booking['room_description'])): ?>
            <div class="mt-3">
              <div class="info-label">Room Description</div>
              <p class="text-muted"><?= nl2br(htmlspecialchars($booking['room_description'])) ?></p>
            </div>
          <?php endif; ?>
          
          <?php if (!empty($amenities)): ?>
            <div class="mt-3">
              <div class="info-label mb-2">Amenities</div>
              <div>
                <?php foreach ($amenities as $amenity): ?>
                  <span class="amenity-tag"><i class="bi bi-check-circle-fill"></i> <?= htmlspecialchars($amenity) ?></span>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </div>
      <?php endif; ?>
    </div>

    <!-- Right Column - Guest and Payment Info -->
    <div class="col-lg-4">
      <!-- Guest Information -->
      <div class="card mb-4">
        <div class="card-header">
          <h5><i class="bi bi-person-circle me-2"></i>Guest Information</h5>
        </div>
        <div class="card-body">
          <div class="text-center mb-3">
            <div class="bg-primary text-white rounded-circle d-inline-flex align-items-center justify-content-center" style="width: 80px; height: 80px; font-size: 2rem;">
              <?= strtoupper(substr($booking['full_name'], 0, 1)) ?>
            </div>
            <h5 class="mt-2"><?= htmlspecialchars($booking['full_name']) ?></h5>
          </div>
          
          <div class="detail-box">
            <div class="info-label">Email Address</div>
            <div class="info-value">
              <i class="bi bi-envelope me-1"></i>
              <a href="mailto:<?= htmlspecialchars($booking['email']) ?>" class="text-primary"><?= htmlspecialchars($booking['email']) ?></a>
            </div>
            
            <div class="info-label mt-2">Phone Number</div>
            <div class="info-value">
              <i class="bi bi-telephone me-1"></i>
              <?= htmlspecialchars($booking['phone'] ?? 'Not provided') ?>
            </div>
            
            <div class="info-label mt-2">Address</div>
            <div class="info-value">
              <i class="bi bi-house me-1"></i>
              <?= !empty($booking['address']) ? nl2br(htmlspecialchars($booking['address'])) : 'Not provided' ?>
            </div>
            
            <div class="info-label mt-2">Member Since</div>
            <div class="info-value">
              <i class="bi bi-calendar me-1"></i>
              <?= date('F d, Y', strtotime($booking['user_since'])) ?>
            </div>
          </div>
        </div>
      </div>

      <!-- Payment Information -->
      <div class="card mb-4">
        <div class="card-header">
          <h5><i class="bi bi-cash-stack me-2"></i>Payment Information</h5>
        </div>
        <div class="card-body">
          <?php if ($booking['payment_id']): ?>
            <div class="detail-box">
              <div class="info-label">Payment ID</div>
              <div class="info-value">#<?= $booking['payment_id'] ?></div>
              
              <div class="info-label">Payment Method</div>
              <div class="info-value">
                <span class="badge bg-info">
                  <?= ucfirst(str_replace('_', ' ', $booking['payment_method'] ?? 'cash')) ?>
                </span>
              </div>
              
              <div class="info-label">Payment Status</div>
              <div class="info-value">
                <span class="payment-badge payment-<?= $booking['payment_status'] ?? 'pending' ?>">
                  <?= ucfirst($booking['payment_status'] ?? 'pending') ?>
                </span>
              </div>
              
              <?php if ($booking['paid_at']): ?>
                <div class="info-label">Paid At</div>
                <div class="info-value">
                  <i class="bi bi-check-circle-fill text-success me-1"></i>
                  <?= date('F d, Y h:i A', strtotime($booking['paid_at'])) ?>
                </div>
              <?php endif; ?>
              
              <?php if ($booking['transaction_id']): ?>
                <div class="info-label">Transaction ID</div>
                <div class="info-value">
                  <small class="text-muted"><?= htmlspecialchars($booking['transaction_id']) ?></small>
                </div>
              <?php endif; ?>
              
              <?php if ($booking['reference_number']): ?>
                <div class="info-label">Reference Number</div>
                <div class="info-value">
                  <small class="text-muted"><?= htmlspecialchars($booking['reference_number']) ?></small>
                </div>
              <?php endif; ?>
              
              <div class="info-label">Amount</div>
              <div class="info-value">
                <span class="text-primary fw-bold fs-4">₱<?= number_format($booking['payment_amount'] ?? $booking['total_price'], 2) ?></span>
              </div>
            </div>
          <?php else: ?>
            <div class="text-center py-3">
              <i class="bi bi-exclamation-triangle-fill text-warning fs-1"></i>
              <p class="mt-2">No payment record found for this booking.</p>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Quick Actions -->
      <div class="card">
        <div class="card-header">
          <h5><i class="bi bi-gear me-2"></i>Quick Actions</h5>
        </div>
        <div class="card-body">
          <div class="d-grid gap-2">
            <a href="my-bookings.php" class="btn btn-outline-secondary">
              <i class="bi bi-arrow-left me-2"></i>Back to My Bookings
            </a>
            
            <?php if ($canCancel): ?>
              <a href="?cancel_booking=<?= $booking['id'] ?>" class="btn btn-outline-warning" onclick="return confirm('Are you sure you want to cancel this booking?')">
                <i class="bi bi-x-circle me-2"></i>Cancel This Booking
              </a>
            <?php endif; ?>
            
            <?php if ($canReview): ?>
              <a href="reviews.php?booking_id=<?= $booking['id'] ?>" class="btn btn-outline-primary">
                <i class="bi bi-star me-2"></i>Write a Review
              </a>
            <?php endif; ?>
            
            <?php if ($hasActiveBooking): ?>
              <a href="foods.php" class="btn btn-food" style="background: linear-gradient(135deg, var(--primary), var(--primary-dark)); color: white; border: none;">
                <i class="bi bi-egg-fried me-2"></i>Order Food
              </a>
            <?php endif; ?>
            
            <a href="rooms.php" class="btn btn-outline-success">
              <i class="bi bi-plus-circle me-2"></i>Book Another Room
            </a>
            
            <a href="#" class="btn btn-outline-primary" onclick="window.print()">
              <i class="bi bi-printer me-2"></i>Print Details
            </a>
          </div>
        </div>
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

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Auto-hide alerts after 5 seconds
setTimeout(function() {
    document.querySelectorAll('.alert').forEach(function(alert) {
        let bsAlert = new bootstrap.Alert(alert);
        bsAlert.close();
    });
}, 5000);
</script>
</body>
</html>