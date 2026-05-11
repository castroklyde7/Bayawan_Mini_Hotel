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

// Get unread messages count
$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$_SESSION['user_id']]);
$unreadCount = $unreadStmt->fetchColumn();

// Get booking ID from URL
$bookingId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($bookingId <= 0) {
    header("Location: bookings.php");
    exit;
}

// Fetch booking details with all related information
$stmt = $pdo->prepare("
    SELECT 
        b.*,
        u.id AS user_id,
        u.full_name AS guest_name,
        u.email AS guest_email,
        u.phone AS guest_phone,
        u.address AS guest_address,
        u.created_at AS user_registered,
        r.id AS room_id,
        r.room_number,
        r.room_type AS actual_room_type,
        r.price_per_night AS room_price,
        r.capacity AS room_capacity,
        r.floor,
        r.has_wifi,
        r.has_tv,
        r.has_ac,
        r.has_minibar,
        r.amenities,
        p.id AS payment_id,
        p.payment_method,
        p.payment_status,
        p.amount AS payment_amount,
        p.paid_at,
        p.transaction_id,
        p.reference_number,
        p.receipt_number,
        p.notes AS payment_notes,
        (SELECT COUNT(*) FROM reviews WHERE booking_id = b.id) AS has_review,
        (SELECT COUNT(*) FROM room_change_requests WHERE booking_id = b.id) AS has_change_requests,
        (SELECT COUNT(*) FROM stay_extensions WHERE booking_id = b.id) AS has_extensions
    FROM bookings b
    LEFT JOIN users u ON b.user_id = u.id
    LEFT JOIN rooms r ON b.room_id = r.id
    LEFT JOIN payments p ON b.id = p.booking_id
    WHERE b.id = ?
");
$stmt->execute([$bookingId]);
$booking = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$booking) {
    $_SESSION['booking_flash'] = ['type' => 'danger', 'message' => "Booking not found."];
    header("Location: bookings.php");
    exit;
}

// Fetch booking history
$historyStmt = $pdo->prepare("
    SELECT h.*, u.full_name AS user_name
    FROM booking_history h
    LEFT JOIN users u ON h.user_id = u.id
    WHERE h.booking_id = ?
    ORDER BY h.created_at DESC
");
$historyStmt->execute([$bookingId]);
$history = $historyStmt->fetchAll();

// Fetch room change requests
$changeStmt = $pdo->prepare("
    SELECT c.*, 
           r1.room_number AS current_room,
           r2.room_number AS requested_room,
           u.full_name AS user_name,
           admin.full_name AS processed_by_name
    FROM room_change_requests c
    LEFT JOIN rooms r1 ON c.current_room_id = r1.id
    LEFT JOIN rooms r2 ON c.requested_room_id = r2.id
    LEFT JOIN users u ON c.user_id = u.id
    LEFT JOIN users admin ON c.processed_by = admin.id
    WHERE c.booking_id = ?
    ORDER BY c.created_at DESC
");
$changeStmt->execute([$bookingId]);
$changeRequests = $changeStmt->fetchAll();

// Fetch stay extensions
$extendStmt = $pdo->prepare("
    SELECT e.*, u.full_name AS user_name, admin.full_name AS approved_by_name
    FROM stay_extensions e
    LEFT JOIN users u ON e.user_id = u.id
    LEFT JOIN users admin ON e.approved_by = admin.id
    WHERE e.booking_id = ?
    ORDER BY e.created_at DESC
");
$extendStmt->execute([$bookingId]);
$extensions = $extendStmt->fetchAll();

// Fetch food orders linked to this booking
$foodStmt = $pdo->prepare("
    SELECT fo.*, fp.payment_id, p.payment_status
    FROM food_orders fo
    LEFT JOIN food_payments fp ON fo.id = fp.food_order_id
    LEFT JOIN payments p ON fp.payment_id = p.id
    WHERE fo.booking_id = ?
    ORDER BY fo.order_date DESC
");
$foodStmt->execute([$bookingId]);
$foodOrders = $foodStmt->fetchAll();

// Fetch messages related to this booking
$msgStmt = $pdo->prepare("
    SELECT m.*, 
           sender.full_name AS sender_name,
           receiver.full_name AS receiver_name
    FROM messages m
    LEFT JOIN users sender ON m.sender_id = sender.id
    LEFT JOIN users receiver ON m.receiver_id = receiver.id
    WHERE m.booking_id = ?
    ORDER BY m.created_at DESC
");
$msgStmt->execute([$bookingId]);
$messages = $msgStmt->fetchAll();

// Calculate nights
$checkIn = new DateTime($booking['check_in']);
$checkOut = new DateTime($booking['check_out']);
$nights = $checkIn->diff($checkOut)->days;

// Calculate if stay is active or upcoming
$today = new DateTime();
$isActive = $booking['status'] === 'checked_in' && $checkOut >= $today;
$isUpcoming = $booking['status'] === 'confirmed' && $checkIn > $today;
$isOverdue = $booking['status'] === 'checked_in' && $checkOut < $today;

// Helper function for status badges
function getStatusBadge($status) {
    $map = [
        'pending'     => ['bg-warning text-dark', 'Pending'],
        'confirmed'   => ['bg-success', 'Confirmed'],
        'cancelled'   => ['bg-danger', 'Cancelled'],
        'checked_in'  => ['bg-info', 'Checked In'],
        'checked_out' => ['bg-secondary', 'Checked Out'],
        'no_show'     => ['bg-dark', 'No Show']
    ];
    $class = $map[$status][0] ?? 'bg-secondary';
    $label = $map[$status][1] ?? ucfirst(str_replace('_', ' ', $status));
    return "<span class=\"badge $class\">$label</span>";
}

function getPaymentBadge($status) {
    $map = [
        'paid'     => ['bg-success', 'Paid'],
        'pending'  => ['bg-warning text-dark', 'Pending'],
        'refunded' => ['bg-info', 'Refunded'],
        'failed'   => ['bg-danger', 'Failed'],
        'partial'  => ['bg-primary', 'Partial']
    ];
    $class = $map[$status][0] ?? 'bg-secondary';
    $label = $map[$status][1] ?? ucfirst($status);
    return "<span class=\"badge $class\">$label</span>";
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Booking #<?= $bookingId ?> - Bayawan Mini Hotel Admin</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <style>
    :root {
      --primary: #e67e22;
      --primary-dark: #d35400;
      --secondary: #2c3e50;
      --success: #27ae60;
      --danger: #e74c3c;
      --warning: #f39c12;
      --info: #3498db;
    }
    
    body {
      background: linear-gradient(135deg, rgba(0,0,0,0.7) 0%, rgba(0,0,0,0.5) 100%), 
                  url('../pics/new.jpg') center/cover no-repeat fixed;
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
      min-height: 20vh;
      display: flex;
      align-items: center;
      justify-content: center;
      text-align: center;
      color: white;
    }
    
    .hero::before { 
      content:""; 
      position:absolute; 
      inset:0; 
      background: linear-gradient(to bottom, rgba(0,0,0,0.45), rgba(0,0,0,0.65)); 
    }
    
    .hero-content {
      position: relative;
      z-index: 1;
    }
    
    .hero h1 {
      font-size: 2.5rem;
      font-weight: 700;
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
      background: linear-gradient(135deg, var(--secondary), #34495e);
      color: white; 
      font-weight: 600;
      padding: 1rem 1.5rem;
      border-bottom: 3px solid var(--primary);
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
      font-size: 0.8rem;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      margin-bottom: 0.25rem;
    }
    
    .info-value {
      font-size: 1.1rem;
      margin-bottom: 1rem;
    }
    
    .status-indicator {
      display: inline-block;
      padding: 0.5rem 1rem;
      border-radius: 50px;
      font-weight: 600;
      font-size: 0.9rem;
    }
    
    .status-active {
      background: rgba(39, 174, 96, 0.2);
      color: var(--success);
      border: 1px solid var(--success);
    }
    
    .status-upcoming {
      background: rgba(52, 152, 219, 0.2);
      color: var(--info);
      border: 1px solid var(--info);
    }
    
    .status-overdue {
      background: rgba(231, 76, 60, 0.2);
      color: var(--danger);
      border: 1px solid var(--danger);
    }
    
    .detail-box {
      background: rgba(255,255,255,0.7);
      border-radius: 16px;
      padding: 1.2rem;
      margin-bottom: 1rem;
      border: 1px solid rgba(0,0,0,0.05);
    }
    
    .timeline {
      position: relative;
      padding-left: 2rem;
    }
    
    .timeline-item {
      position: relative;
      padding-bottom: 1.5rem;
    }
    
    .timeline-item:before {
      content: '';
      position: absolute;
      left: -1.5rem;
      top: 0;
      bottom: 0;
      width: 2px;
      background: var(--primary);
      opacity: 0.3;
    }
    
    .timeline-item:after {
      content: '';
      position: absolute;
      left: -1.7rem;
      top: 0.3rem;
      width: 12px;
      height: 12px;
      border-radius: 50%;
      background: var(--primary);
      border: 2px solid white;
    }
    
    .timeline-item:last-child:before {
      display: none;
    }
    
    .timeline-date {
      font-size: 0.8rem;
      color: #666;
    }
    
    .timeline-action {
      font-weight: 600;
      color: var(--secondary);
    }
    
    .btn {
      border-radius: 50px;
      font-weight: 600;
      padding: 0.6rem 1.5rem;
      transition: all 0.3s ease;
    }
    
    .btn-primary {
      background: linear-gradient(135deg, var(--primary), var(--primary-dark));
      border: none;
    }
    
    .btn-primary:hover {
      transform: translateY(-2px);
      box-shadow: 0 8px 20px rgba(230, 126, 34, 0.3);
    }
    
    .btn-outline-light {
      border: 2px solid rgba(255,255,255,0.3);
      color: white;
    }
    
    .btn-outline-light:hover {
      background: white;
      color: var(--secondary);
    }
    
    .amenity-icon {
      display: inline-block;
      width: 32px;
      height: 32px;
      background: rgba(230, 126, 34, 0.1);
      border-radius: 50%;
      text-align: center;
      line-height: 32px;
      color: var(--primary);
      margin-right: 0.5rem;
    }
    
    .badge.bg-success { background: linear-gradient(135deg, var(--success), #2ecc71) !important; }
    .badge.bg-warning { background: linear-gradient(135deg, var(--warning), var(--primary)) !important; }
    .badge.bg-info { background: linear-gradient(135deg, var(--info), #2980b9) !important; }
    .badge.bg-danger { background: linear-gradient(135deg, var(--danger), #c0392b) !important; }
    .badge.bg-secondary { background: linear-gradient(135deg, #95a5a6, #7f8c8d) !important; }
    
    .table {
      font-size: 0.9rem;
    }
    
    .table th {
      background: #f8f9fa;
      font-weight: 600;
    }
    
    .developer-credit {
      text-align: center;
      margin: 4rem auto 3rem;
      color: rgba(255,255,255,0.65);
      font-size: 0.9rem;
      padding-top: 1.5rem;
      border-top: 1px solid rgba(255,255,255,0.18);
      max-width: 800px;
    }
    
    .developer-credit i {
      color: #e74c3c;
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
    }
    
    @media (max-width: 768px) {
      .hero h1 {
        font-size: 2rem;
      }
      
      .card-body {
        padding: 1rem;
      }
    }
  </style>
</head>
<body>

<!-- Navbar -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand" href="index.php">
      <i class="bi bi-building me-2"></i>BAYAWAN HOTEL ADMIN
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
        
        <a class="nav-link" href="index.php">
          <i class="bi bi-speedometer2 me-1"></i>Dashboard
        </a>
        <a class="nav-link" href="rooms.php">
          <i class="bi bi-door-open me-1"></i>Rooms
        </a>
        <a class="nav-link active" href="bookings.php">
          <i class="bi bi-calendar-check me-1"></i>Bookings
        </a>
        <a class="nav-link" href="payments.php">
          <i class="bi bi-cash-stack me-1"></i>Payments
        </a>
        <a class="nav-link" href="food-orders.php">
          <i class="bi bi-egg-fried me-1"></i>Food Orders
        </a>
        <a class="nav-link" href="reviews.php">
          <i class="bi bi-star me-1"></i>Reviews
        </a>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown">
            <i class="bi bi-person-circle me-1"></i>Admin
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
    <h1>Booking #<?= $bookingId ?></h1>
    <p class="lead">View detailed information for this reservation at Bayawan Mini Hotel</p>
  </div>
</section>

<!-- Main Content -->
<div class="container mt-4 pb-5">

  <!-- Flash Messages -->
  <?php if (isset($_SESSION['booking_flash'])): ?>
    <div class="alert alert-<?= $_SESSION['booking_flash']['type'] ?> alert-dismissible fade show">
      <i class="bi bi-<?= $_SESSION['booking_flash']['type'] === 'success' ? 'check-circle' : 'exclamation-triangle' ?>-fill me-2"></i>
      <?= htmlspecialchars($_SESSION['booking_flash']['message']) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php unset($_SESSION['booking_flash']); ?>
  <?php endif; ?>

  <!-- Status Indicators -->
  <div class="row mb-4">
    <div class="col-12">
      <?php if ($isActive): ?>
        <div class="status-indicator status-active">
          <i class="bi bi-check-circle-fill me-2"></i>Active Stay (Checked In)
        </div>
      <?php elseif ($isUpcoming): ?>
        <div class="status-indicator status-upcoming">
          <i class="bi bi-calendar-heart me-2"></i>Upcoming Stay
        </div>
      <?php elseif ($isOverdue): ?>
        <div class="status-indicator status-overdue">
          <i class="bi bi-exclamation-triangle-fill me-2"></i>Overdue Check-out
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Main Content Grid -->
  <div class="row">
    <!-- Left Column - Booking Details -->
    <div class="col-lg-8">
      <!-- Booking Information Card -->
      <div class="card mb-4">
        <div class="card-header">
          <h5 class="mb-0"><i class="bi bi-info-circle me-2"></i>Booking Information</h5>
        </div>
        <div class="card-body">
          <div class="row">
            <div class="col-md-6">
              <div class="info-label">Booking ID</div>
              <div class="info-value"><strong>#<?= $booking['id'] ?></strong></div>
              
              <div class="info-label">Status</div>
              <div class="info-value"><?= getStatusBadge($booking['status']) ?></div>
              
              <div class="info-label">Created At</div>
              <div class="info-value"><?= date('F d, Y h:i A', strtotime($booking['created_at'])) ?></div>
              
              <div class="info-label">Last Updated</div>
              <div class="info-value"><?= $booking['updated_at'] ? date('F d, Y h:i A', strtotime($booking['updated_at'])) : '—' ?></div>
            </div>
            <div class="col-md-6">
              <div class="info-label">Check In</div>
              <div class="info-value"><?= date('F d, Y', strtotime($booking['check_in'])) ?></div>
              
              <div class="info-label">Check Out</div>
              <div class="info-value"><?= date('F d, Y', strtotime($booking['check_out'])) ?></div>
              
              <div class="info-label">Nights</div>
              <div class="info-value"><span class="badge bg-info"><?= $nights ?> night<?= $nights > 1 ? 's' : '' ?></span></div>
              
              <div class="info-label">Guests</div>
              <div class="info-value"><?= $booking['guests'] ?> guest<?= $booking['guests'] > 1 ? 's' : '' ?></div>
            </div>
          </div>
          
          <?php if (!empty($booking['special_requests'])): ?>
            <div class="alert alert-info mt-3">
              <i class="bi bi-chat-quote me-2"></i>
              <strong>Special Requests:</strong><br>
              <?= nl2br(htmlspecialchars($booking['special_requests'])) ?>
            </div>
          <?php endif; ?>
          
          <?php if (!empty($booking['notes'])): ?>
            <div class="alert alert-secondary mt-3">
              <i class="bi bi-sticky me-2"></i>
              <strong>Admin Notes:</strong><br>
              <?= nl2br(htmlspecialchars($booking['notes'])) ?>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Room Information Card -->
      <div class="card mb-4">
        <div class="card-header">
          <h5 class="mb-0"><i class="bi bi-door-open me-2"></i>Room Information</h5>
        </div>
        <div class="card-body">
          <div class="row">
            <div class="col-md-6">
              <div class="info-label">Room Number</div>
              <div class="info-value">
                <span class="badge bg-primary" style="font-size: 1rem;"><?= htmlspecialchars($booking['room_number'] ?? 'N/A') ?></span>
                <?php if ($booking['floor']): ?>
                  <span class="text-muted ms-2">Floor <?= $booking['floor'] ?></span>
                <?php endif; ?>
              </div>
              
              <div class="info-label">Room Type</div>
              <div class="info-value">
                <?= htmlspecialchars($booking['room_type'] ?? 'N/A') ?>
                <?php if ($booking['room_type'] !== $booking['actual_room_type'] && $booking['actual_room_type']): ?>
                  <br><small class="text-muted">Actual: <?= ucfirst(str_replace('_', ' ', $booking['actual_room_type'])) ?></small>
                <?php endif; ?>
              </div>
              
              <div class="info-label">Capacity</div>
              <div class="info-value"><?= $booking['room_capacity'] ?? 2 ?> guests</div>
            </div>
            <div class="col-md-6">
              <div class="info-label">Price per Night</div>
              <div class="info-value">₱<?= number_format($booking['room_price'] ?? $booking['total_price'] / $nights, 2) ?></div>
              
              <div class="info-label">Total Price</div>
              <div class="info-value"><span class="fw-bold text-primary">₱<?= number_format($booking['total_price'], 2) ?></span></div>
              
              <div class="info-label">Amenities</div>
              <div class="info-value">
                <?php if ($booking['has_wifi']): ?><span class="amenity-icon"><i class="bi bi-wifi"></i></span><?php endif; ?>
                <?php if ($booking['has_tv']): ?><span class="amenity-icon"><i class="bi bi-tv"></i></span><?php endif; ?>
                <?php if ($booking['has_ac']): ?><span class="amenity-icon"><i class="bi bi-snow"></i></span><?php endif; ?>
                <?php if ($booking['has_minibar']): ?><span class="amenity-icon"><i class="bi bi-cup-straw"></i></span><?php endif; ?>
                <?php if (!empty($booking['amenities']) && !in_array($booking['amenities'], ['WiFi, TV, AC, Private Bathroom'])): ?>
                  <div class="mt-2 small"><?= htmlspecialchars($booking['amenities']) ?></div>
                <?php endif; ?>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Customer Information Card -->
      <div class="card mb-4">
        <div class="card-header">
          <h5 class="mb-0"><i class="bi bi-person-circle me-2"></i>Customer Information</h5>
        </div>
        <div class="card-body">
          <div class="row">
            <div class="col-md-6">
              <div class="info-label">Full Name</div>
              <div class="info-value"><?= htmlspecialchars($booking['guest_name']) ?></div>
              
              <div class="info-label">Email Address</div>
              <div class="info-value">
                <a href="mailto:<?= htmlspecialchars($booking['guest_email']) ?>"><?= htmlspecialchars($booking['guest_email']) ?></a>
              </div>
              
              <div class="info-label">Phone Number</div>
              <div class="info-value"><?= htmlspecialchars($booking['guest_phone'] ?? '—') ?></div>
            </div>
            <div class="col-md-6">
              <div class="info-label">Address</div>
              <div class="info-value"><?= nl2br(htmlspecialchars($booking['guest_address'] ?? '—')) ?></div>
              
              <div class="info-label">Member Since</div>
              <div class="info-value"><?= date('F d, Y', strtotime($booking['user_registered'])) ?></div>
            </div>
          </div>
          
          <div class="mt-3">
            <a href="user-view.php?id=<?= $booking['user_id'] ?>" class="btn btn-outline-info btn-sm">
              <i class="bi bi-person"></i> View Full Profile
            </a>
          </div>
        </div>
      </div>

      <!-- Booking History Timeline -->
      <?php if (!empty($history)): ?>
      <div class="card mb-4">
        <div class="card-header">
          <h5 class="mb-0"><i class="bi bi-clock-history me-2"></i>Booking History</h5>
        </div>
        <div class="card-body">
          <div class="timeline">
            <?php foreach ($history as $h): ?>
              <div class="timeline-item">
                <div class="timeline-date"><?= date('M d, Y h:i A', strtotime($h['created_at'])) ?></div>
                <div class="timeline-action">
                  <span class="badge bg-<?= 
                    $h['action'] === 'created' ? 'primary' : 
                    ($h['action'] === 'confirmed' ? 'success' : 
                    ($h['action'] === 'cancelled' ? 'danger' : 
                    ($h['action'] === 'checked_in' ? 'info' : 
                    ($h['action'] === 'checked_out' ? 'secondary' : 'warning')))) 
                  ?>"><?= ucfirst(str_replace('_', ' ', $h['action'])) ?></span>
                  <?php if ($h['user_name']): ?>
                    <small class="text-muted">by <?= htmlspecialchars($h['user_name']) ?></small>
                  <?php endif; ?>
                </div>
                <?php if ($h['notes']): ?>
                  <div class="timeline-notes small text-muted"><?= htmlspecialchars($h['notes']) ?></div>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <!-- Room Change Requests -->
      <?php if (!empty($changeRequests)): ?>
      <div class="card mb-4">
        <div class="card-header">
          <h5 class="mb-0"><i class="bi bi-arrow-left-right me-2"></i>Room Change Requests</h5>
        </div>
        <div class="card-body">
          <div class="table-responsive">
            <table class="table">
              <thead>
                <tr>
                  <th>Date</th>
                  <th>Current Room</th>
                  <th>Requested Room</th>
                  <th>Reason</th>
                  <th>Status</th>
                  <th>Processed By</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($changeRequests as $req): ?>
                  <tr>
                    <td><?= date('M d, Y', strtotime($req['created_at'])) ?></td>
                    <td><?= $req['current_room'] ?></td>
                    <td><?= $req['requested_room'] ?></td>
                    <td><small><?= htmlspecialchars($req['reason'] ?? '—') ?></small></td>
                    <td>
                      <span class="badge bg-<?= 
                        $req['status'] === 'pending' ? 'warning' : 
                        ($req['status'] === 'approved' ? 'success' : 
                        ($req['status'] === 'rejected' ? 'danger' : 'secondary')) 
                      ?>"><?= ucfirst($req['status']) ?></span>
                    </td>
                    <td><?= $req['processed_by_name'] ?? '—' ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <!-- Stay Extensions -->
      <?php if (!empty($extensions)): ?>
      <div class="card mb-4">
        <div class="card-header">
          <h5 class="mb-0"><i class="bi bi-calendar-plus me-2"></i>Stay Extensions</h5>
        </div>
        <div class="card-body">
          <div class="table-responsive">
            <table class="table">
              <thead>
                <tr>
                  <th>Date</th>
                  <th>Original Check-out</th>
                  <th>New Check-out</th>
                  <th>Days</th>
                  <th>Additional Cost</th>
                  <th>Reason</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($extensions as $ext): ?>
                  <tr>
                    <td><?= date('M d, Y', strtotime($ext['created_at'])) ?></td>
                    <td><?= date('M d, Y', strtotime($ext['original_check_out'])) ?></td>
                    <td><?= date('M d, Y', strtotime($ext['new_check_out'])) ?></td>
                    <td><span class="badge bg-info">+<?= $ext['days_extended'] ?> days</span></td>
                    <td><span class="text-success fw-bold">₱<?= number_format($ext['additional_cost'], 2) ?></span></td>
                    <td><small><?= htmlspecialchars($ext['reason'] ?? '—') ?></small></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <!-- Food Orders -->
      <?php if (!empty($foodOrders)): ?>
      <div class="card mb-4">
        <div class="card-header">
          <h5 class="mb-0"><i class="bi bi-egg-fried me-2"></i>Food Orders</h5>
        </div>
        <div class="card-body">
          <div class="table-responsive">
            <table class="table">
              <thead>
                <tr>
                  <th>Order #</th>
                  <th>Food Item</th>
                  <th>Qty</th>
                  <th>Total</th>
                  <th>Status</th>
                  <th>Payment</th>
                  <th>Date</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($foodOrders as $food): ?>
                  <tr>
                    <td>#<?= $food['id'] ?></td>
                    <td><?= htmlspecialchars($food['food_name']) ?></td>
                    <td><?= $food['quantity'] ?></td>
                    <td>₱<?= number_format($food['total_amount'], 2) ?></td>
                    <td>
                      <span class="badge bg-<?= 
                        $food['order_status'] === 'pending' ? 'warning' : 
                        ($food['order_status'] === 'preparing' ? 'info' : 
                        ($food['order_status'] === 'served' ? 'success' : 'danger')) 
                      ?>"><?= ucfirst($food['order_status']) ?></span>
                    </td>
                    <td><?= $food['payment_status'] ? getPaymentBadge($food['payment_status']) : '<span class="badge bg-secondary">No Payment</span>' ?></td>
                    <td><?= date('M d, Y', strtotime($food['order_date'])) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <div class="mt-3">
            <a href="food-orders.php?booking_id=<?= $bookingId ?>" class="btn btn-sm btn-outline-warning">
              <i class="bi bi-eye"></i> View All Food Orders
            </a>
          </div>
        </div>
      </div>
      <?php endif; ?>
    </div>

    <!-- Right Column - Payment & Actions -->
    <div class="col-lg-4">
      <!-- Payment Information Card -->
      <div class="card mb-4">
        <div class="card-header">
          <h5 class="mb-0"><i class="bi bi-cash-stack me-2"></i>Payment Information</h5>
        </div>
        <div class="card-body">
          <?php if ($booking['payment_id']): ?>
            <div class="detail-box">
              <div class="info-label">Payment ID</div>
              <div class="info-value">#<?= $booking['payment_id'] ?></div>
              
              <div class="info-label">Payment Method</div>
              <div class="info-value">
                <span class="badge bg-info"><?= ucfirst(str_replace('_', ' ', $booking['payment_method'] ?? 'cash')) ?></span>
              </div>
              
              <div class="info-label">Payment Status</div>
              <div class="info-value"><?= getPaymentBadge($booking['payment_status'] ?? 'pending') ?></div>
              
              <div class="info-label">Amount</div>
              <div class="info-value"><span class="fw-bold text-primary">₱<?= number_format($booking['payment_amount'] ?? $booking['total_price'], 2) ?></span></div>
              
              <?php if ($booking['paid_at']): ?>
                <div class="info-label">Paid At</div>
                <div class="info-value"><?= date('F d, Y h:i A', strtotime($booking['paid_at'])) ?></div>
              <?php endif; ?>
              
              <?php if ($booking['transaction_id']): ?>
                <div class="info-label">Transaction ID</div>
                <div class="info-value"><small><?= htmlspecialchars($booking['transaction_id']) ?></small></div>
              <?php endif; ?>
              
              <?php if ($booking['reference_number']): ?>
                <div class="info-label">Reference Number</div>
                <div class="info-value"><small><?= htmlspecialchars($booking['reference_number']) ?></small></div>
              <?php endif; ?>
            </div>
          <?php else: ?>
            <div class="text-center py-4">
              <i class="bi bi-exclamation-triangle-fill text-warning fs-1"></i>
              <p class="mt-3">No payment record found for this booking.</p>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Quick Stats Card -->
      <div class="card mb-4">
        <div class="card-header">
          <h5 class="mb-0"><i class="bi bi-pie-chart me-2"></i>Quick Stats</h5>
        </div>
        <div class="card-body">
          <div class="d-flex justify-content-between mb-2">
            <span>Has Review:</span>
            <span class="badge bg-<?= $booking['has_review'] ? 'success' : 'secondary' ?>">
              <?= $booking['has_review'] ? 'Yes' : 'No' ?>
            </span>
          </div>
          <div class="d-flex justify-content-between mb-2">
            <span>Change Requests:</span>
            <span class="badge bg-<?= $booking['has_change_requests'] ? 'warning' : 'secondary' ?>">
              <?= $booking['has_change_requests'] ?>
            </span>
          </div>
          <div class="d-flex justify-content-between mb-2">
            <span>Extensions:</span>
            <span class="badge bg-<?= $booking['has_extensions'] ? 'info' : 'secondary' ?>">
              <?= $booking['has_extensions'] ?>
            </span>
          </div>
          <div class="d-flex justify-content-between mb-2">
            <span>Food Orders:</span>
            <span class="badge bg-primary"><?= count($foodOrders) ?></span>
          </div>
          <div class="d-flex justify-content-between">
            <span>Messages:</span>
            <span class="badge bg-info"><?= count($messages) ?></span>
          </div>
        </div>
      </div>

      <!-- Action Buttons Card -->
      <div class="card mb-4">
        <div class="card-header">
          <h5 class="mb-0"><i class="bi bi-gear me-2"></i>Actions</h5>
        </div>
        <div class="card-body">
          <div class="d-grid gap-2">
            <a href="bookings.php" class="btn btn-outline-secondary">
              <i class="bi bi-arrow-left me-2"></i>Back to Bookings
            </a>
            
            <?php if ($booking['status'] === 'pending'): ?>
              <a href="booking-action.php?id=<?= $bookingId ?>&action=confirm" class="btn btn-success" onclick="return confirm('Confirm this booking?')">
                <i class="bi bi-check-lg me-2"></i>Confirm Booking
              </a>
            <?php endif; ?>
            
            <?php if ($booking['status'] === 'confirmed' && strtotime($booking['check_in']) <= strtotime('today')): ?>
              <a href="bookings.php?action=checkin&id=<?= $bookingId ?>" class="btn btn-primary" onclick="return confirm('Check in this guest?')">
                <i class="bi bi-box-arrow-in-right me-2"></i>Check In
              </a>
            <?php endif; ?>
            
            <?php if ($booking['status'] === 'checked_in'): ?>
              <a href="bookings.php?action=checkout&id=<?= $bookingId ?>" class="btn btn-warning" onclick="return confirm('Check out this guest?')">
                <i class="bi bi-box-arrow-right me-2"></i>Check Out
              </a>
            <?php endif; ?>
            
            <?php if ($booking['status'] !== 'cancelled' && $booking['status'] !== 'checked_out'): ?>
              <a href="booking-edit.php?id=<?= $bookingId ?>" class="btn btn-outline-primary">
                <i class="bi bi-pencil me-2"></i>Edit Booking
              </a>
            <?php endif; ?>
            
            <?php if ($booking['user_id']): ?>
              <a href="send-message.php?user_id=<?= $booking['user_id'] ?>&booking_id=<?= $bookingId ?>" class="btn btn-outline-info">
                <i class="bi bi-envelope me-2"></i>Send Message
              </a>
            <?php endif; ?>
            
            <button class="btn btn-outline-danger" onclick="confirmDelete(<?= $bookingId ?>, '<?= htmlspecialchars($booking['guest_name']) ?>')">
              <i class="bi bi-trash me-2"></i>Delete Booking
            </button>
          </div>
        </div>
      </div>

      <!-- Recent Messages -->
      <?php if (!empty($messages)): ?>
      <div class="card">
        <div class="card-header">
          <h5 class="mb-0"><i class="bi bi-chat me-2"></i>Recent Messages</h5>
        </div>
        <div class="card-body">
          <?php foreach (array_slice($messages, 0, 3) as $msg): ?>
            <div class="mb-3 pb-2 border-bottom">
              <div class="d-flex justify-content-between">
                <strong><?= htmlspecialchars($msg['sender_name']) ?></strong>
                <small class="text-muted"><?= date('M d, h:i A', strtotime($msg['created_at'])) ?></small>
              </div>
              <div class="small mt-1">
                <strong><?= htmlspecialchars($msg['subject']) ?></strong>
              </div>
              <div class="small text-muted">
                <?= substr(htmlspecialchars($msg['message']), 0, 50) ?>...
              </div>
            </div>
          <?php endforeach; ?>
          <a href="messages.php?booking_id=<?= $bookingId ?>" class="btn btn-sm btn-outline-info w-100">
            View All Messages
          </a>
        </div>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Back Button -->
  <div class="text-center mt-4">
    <a href="bookings.php" class="btn btn-outline-light btn-lg px-5">
      <i class="bi bi-arrow-left me-2"></i>Back to Bookings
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
        <p>Are you sure you want to delete booking #<?= $bookingId ?> for <strong id="delete_guest_name"><?= htmlspecialchars($booking['guest_name']) ?></strong>?</p>
        <div class="alert alert-warning mt-3">
          <i class="bi bi-info-circle-fill me-2"></i>
          This action cannot be undone. All associated records (payments, history, reviews) will also be deleted.
        </div>
      </div>
      <form method="POST" action="bookings.php" id="deleteForm">
        <input type="hidden" name="delete_booking" value="1">
        <input type="hidden" name="booking_id" id="delete_booking_id" value="<?= $bookingId ?>">
      </form>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" form="deleteForm" class="btn btn-danger">Delete Booking</button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function confirmDelete(bookingId, guestName) {
    document.getElementById('delete_booking_id').value = bookingId;
    document.getElementById('delete_guest_name').textContent = guestName;
    new bootstrap.Modal(document.getElementById('deleteModal')).show();
}

// Auto-hide alerts
setTimeout(function() {
    document.querySelectorAll('.alert').forEach(function(alert) {
        let bsAlert = new bootstrap.Alert(alert);
        bsAlert.close();
    });
}, 5000);
</script>
</body>
</html>