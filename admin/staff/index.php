<?php
// admin/staff/index.php — Staff Dashboard (Complete Navbar)
require_once '../../config.php';
require_once '../../functions.php';

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'staff'])) {
    header("Location: ../../login.php"); exit;
}

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$staff = $stmt->fetch();

$hour = (int)date('H');
$greeting = $hour < 12 ? 'Good Morning' : ($hour < 17 ? 'Good Afternoon' : 'Good Evening');
$today = date('Y-m-d');

$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$_SESSION['user_id']]);
$notificationCount = (int)$notifStmt->fetchColumn();

$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$_SESSION['user_id']]);
$unreadCount = (int)$unreadStmt->fetchColumn();

// ── Stats ──────────────────────────────────────────────────────────
$totalRooms     = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE is_active=1")->fetchColumn();
$occupiedRooms  = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE status='occupied' AND is_active=1")->fetchColumn();
$availableRooms = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE status='available' AND is_active=1")->fetchColumn();
$cleaningRooms  = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE status='cleaning' AND is_active=1")->fetchColumn();
$occupancyRate  = $totalRooms > 0 ? round(($occupiedRooms / $totalRooms) * 100) : 0;

$pendingBookings = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status='pending'")->fetchColumn();
$checkedIn       = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status='checked_in'")->fetchColumn();

$pendingExtStmt  = $pdo->query("SELECT COUNT(*) FROM stay_extensions WHERE status='pending'");
$pendingExt      = (int)$pendingExtStmt->fetchColumn();

$pendingRCStmt   = $pdo->query("SELECT COUNT(*) FROM room_change_requests WHERE status='pending'");
$pendingRC       = (int)$pendingRCStmt->fetchColumn();

$pendingFoodStmt = $pdo->query("SELECT COUNT(*) FROM food_orders WHERE order_status='pending'");
$pendingFood     = (int)$pendingFoodStmt->fetchColumn();

// Today's check-ins / check-outs
$ciStmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE check_in=? AND status='confirmed'");
$ciStmt->execute([$today]);
$todayCheckins = (int)$ciStmt->fetchColumn();

$coStmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE check_out=? AND status='checked_in'");
$coStmt->execute([$today]);
$todayCheckouts = (int)$coStmt->fetchColumn();

// Recent bookings
$recentStmt = $pdo->prepare("
    SELECT b.*, u.full_name AS guest_name, r.room_number, r.room_type AS actual_room_type
    FROM bookings b
    LEFT JOIN users u ON b.user_id = u.id
    LEFT JOIN rooms r ON b.room_id = r.id
    ORDER BY b.created_at DESC LIMIT 8
");
$recentStmt->execute();
$recentBookings = $recentStmt->fetchAll();

// Pending requests
$pendingExtList = $pdo->query("
    SELECT se.*, u.full_name AS guest_name, r.room_number
    FROM stay_extensions se
    JOIN bookings b ON se.booking_id = b.id
    JOIN users u ON b.user_id = u.id
    JOIN rooms r ON b.room_id = r.id
    WHERE se.status = 'pending'
    ORDER BY se.created_at ASC LIMIT 5
")->fetchAll();

$pendingRCList = $pdo->query("
    SELECT rcr.*, u.full_name AS guest_name,
           rc.room_number AS current_room_number,
           rr.room_number AS requested_room_number,
           rr.room_type AS requested_room_type
    FROM room_change_requests rcr
    JOIN bookings b ON rcr.booking_id = b.id
    JOIN users u ON b.user_id = u.id
    JOIN rooms rc ON rcr.current_room_id = rc.id
    JOIN rooms rr ON rcr.requested_room_id = rr.id
    WHERE rcr.status = 'pending'
    ORDER BY rcr.created_at ASC LIMIT 5
")->fetchAll();

$pendingFoodList = $pdo->query("
    SELECT fo.*, u.full_name AS guest_name
    FROM food_orders fo
    JOIN users u ON fo.user_id = u.id
    WHERE fo.order_status IN ('pending','preparing')
    ORDER BY fo.order_date ASC LIMIT 8
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Staff Dashboard – Bayawan Mini Hotel</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root{--primary:#e67e22;--primary-dark:#d35400;--primary-light:#f39c12;--secondary:#2c3e50;--secondary-dark:#1a252f;--secondary-light:#34495e;--success:#27ae60;--danger:#e74c3c;--warning:#f39c12;--info:#3498db;}
    body{background:linear-gradient(135deg,rgba(0,0,0,.7),rgba(0,0,0,.5)),url('../../pics/new.jpg') center/cover no-repeat fixed;min-height:100vh;font-family:'Inter',sans-serif;}
    .navbar{position:relative;z-index:1060;}
    .dropdown-menu{background:rgba(26,37,47,.96);backdrop-filter:blur(10px);border:1px solid rgba(255,255,255,.1);border-radius:16px;padding:.8rem;margin-top:.5rem;z-index:1080!important;}
    .dropdown-item{color:rgba(255,255,255,.85);padding:.7rem 1.2rem;border-radius:12px;transition:all .3s;}
    .dropdown-item:hover{background:rgba(230,126,34,.15);color:#fff;transform:translateX(5px);}
    .dropdown-item i{color:var(--primary);width:1.5rem;}
    .dropdown-divider{border-top:1px solid rgba(255,255,255,.1);}
    /* Hero */
    .hero{position:relative;min-height:28vh;display:flex;align-items:center;justify-content:center;text-align:center;color:#fff;}
    .hero::before{content:"";position:absolute;inset:0;background:linear-gradient(to bottom,rgba(0,0,0,.3),rgba(0,0,0,.5));pointer-events:none;}
    .hero-content{position:relative;z-index:2;max-width:800px;padding:2rem;}
    .hero h1{font-size:2.8rem;font-weight:800;text-shadow:2px 2px 20px rgba(0,0,0,.3);}
    .hero-badge{background:rgba(230,126,34,.2);backdrop-filter:blur(10px);padding:.5rem 1.5rem;border-radius:50px;display:inline-block;margin-bottom:1rem;border:1px solid rgba(255,255,255,.15);font-weight:500;}
    /* Quick nav */
    .quick-nav{background:rgba(20,30,40,.95)!important;backdrop-filter:blur(10px);border-radius:60px;padding:.6rem;margin:1.5rem auto 2rem;max-width:1200px;display:flex;justify-content:center;flex-wrap:wrap;gap:.4rem;border:1px solid rgba(255,255,255,.25);position:sticky;top:10px;z-index:1050;cursor:move;user-select:none;box-shadow:0 10px 30px rgba(0,0,0,.5);}
    .quick-nav-item{color:#fff;padding:.7rem 1.8rem;border-radius:50px;text-decoration:none;font-weight:700;font-size:.95rem;display:inline-flex;align-items:center;gap:8px;transition:all .3s;}
    .quick-nav-item i{color:var(--primary);}
    .quick-nav-item:hover{background:var(--primary);color:#fff;transform:translateY(-2px);}
    .quick-nav-item:hover i{color:#fff;}
    /* Cards */
    .card{background:rgba(255,255,255,.95);border:none;border-radius:20px;box-shadow:0 15px 35px rgba(0,0,0,.15);overflow:hidden;transition:all .3s;margin-bottom:1.5rem;}
    .card:hover{transform:translateY(-3px);box-shadow:0 25px 45px rgba(230,126,34,.2);}
    .card-header{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;font-weight:600;padding:1.2rem 1.5rem;border-bottom:3px solid var(--primary);}
    .card-header h5{margin:0;display:flex;align-items:center;gap:10px;font-weight:700;}
    .card-header i{color:var(--primary);}
    /* Stat cards */
    .stat-card{background:rgba(255,255,255,.95);border-radius:20px;padding:1.5rem 1rem;text-align:center;transition:all .3s;border-bottom:4px solid var(--primary);box-shadow:0 10px 25px rgba(0,0,0,.1);height:100%;}
    .stat-card:hover{transform:translateY(-6px);}
    .stat-icon{font-size:2.2rem;color:var(--primary);margin-bottom:.6rem;}
    .stat-value{font-size:2rem;font-weight:800;color:var(--primary);}
    .stat-label{color:#495057;font-weight:600;font-size:.85rem;text-transform:uppercase;margin-top:.3rem;}
    /* Quick action tiles */
    .action-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:1rem;margin-bottom:2rem;}
    @media(max-width:768px){.action-grid{grid-template-columns:repeat(2,1fr);}}
    .action-tile{background:rgba(255,255,255,.95);border-radius:20px;padding:1.5rem 1rem;text-align:center;text-decoration:none;color:var(--secondary);transition:all .3s;border-bottom:4px solid var(--primary);box-shadow:0 10px 25px rgba(0,0,0,.1);position:relative;}
    .action-tile:hover{transform:translateY(-6px);box-shadow:0 25px 45px rgba(230,126,34,.25);color:var(--primary);}
    .action-tile i{font-size:2.5rem;color:var(--primary);margin-bottom:.8rem;display:block;}
    .action-tile .tile-label{font-weight:700;font-size:.95rem;}
    .action-tile .tile-badge{position:absolute;top:12px;right:12px;background:var(--danger);color:#fff;border-radius:50px;padding:.15rem .5rem;font-size:.7rem;font-weight:700;}
    /* Table */
    .table th{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;font-weight:600;font-size:.8rem;text-transform:uppercase;padding:.9rem;border-bottom:3px solid var(--primary);}
    .table td{padding:.8rem;vertical-align:middle;border-bottom:1px solid rgba(0,0,0,.05);}
    .table tbody tr:hover{background:rgba(230,126,34,.04);}
    /* Badges */
    .room-badge{background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff;padding:.25rem .7rem;border-radius:50px;font-weight:600;font-size:.8rem;}
    .status-badge{display:inline-block;padding:.3rem .7rem;border-radius:50px;font-weight:600;font-size:.72rem;color:#fff;}
    .sb-pending   {background:linear-gradient(135deg,#f39c12,#e67e22);}
    .sb-confirmed {background:linear-gradient(135deg,#27ae60,#2ecc71);}
    .sb-checked_in{background:linear-gradient(135deg,#3498db,#2980b9);}
    .sb-checked_out{background:linear-gradient(135deg,#95a5a6,#7f8c8d);}
    .sb-cancelled {background:linear-gradient(135deg,#e74c3c,#c0392b);}
    /* List group */
    .list-group-item{background:transparent;border:none;border-bottom:1px solid rgba(0,0,0,.05);padding:1rem 1.2rem;transition:all .3s;}
    .list-group-item:hover{background:rgba(230,126,34,.05);}
    /* Buttons */
    .btn{border-radius:50px;font-weight:600;padding:.5rem 1.2rem;transition:all .3s;}
    .btn-primary{background:linear-gradient(135deg,var(--primary),var(--primary-dark));border:none;}
    .btn-primary:hover{transform:translateY(-2px);box-shadow:0 10px 20px rgba(230,126,34,.4);}
    .btn-sm{padding:.3rem .8rem;font-size:.8rem;}
    .btn-outline-light{border:2px solid rgba(255,255,255,.4);color:#fff;}
    .btn-outline-primary{border:2px solid var(--primary);color:var(--primary);}
    .btn-outline-primary:hover{background:var(--primary);color:#fff;}
    /* Developer credit */
    .developer-credit{text-align:center;margin:3rem auto;color:rgba(255,255,255,.6);font-size:.9rem;padding-top:1.5rem;border-top:1px solid rgba(255,255,255,.1);}
    .developer-credit i.bi-heart-fill{color:#e74c3c;animation:heartbeat 1.5s ease infinite;}
    .developer-credit strong{color:var(--primary);}
    @keyframes heartbeat{0%,100%{transform:scale(1)}25%{transform:scale(1.1)}35%{transform:scale(1.15)}45%{transform:scale(1.1)}}
    #stats,#actions,#pending-requests,#food,#recent{scroll-margin-top:80px;}
    @media(max-width:768px){.hero h1{font-size:2rem;}.quick-nav-item{padding:.5rem 1rem;font-size:.85rem;}}
  </style>
</head>
<body>

<!-- COMPLETE NAVBAR with all management links -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand fw-bold" href="index.php"><i class="bi bi-building me-2"></i>BAYAWAN HOTEL STAFF</a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav"><span class="navbar-toggler-icon"></span></button>
    <div class="collapse navbar-collapse" id="navbarNav">
      <div class="navbar-nav ms-auto align-items-center">
        <!-- Notifications Bell -->
        <div class="nav-item position-relative me-2">
          <a class="nav-link" href="notifications.php"><i class="bi bi-bell"></i>
            <?php if($notificationCount>0):?>
              <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.6rem;"><?=$notificationCount?></span>
            <?php endif;?>
          </a>
        </div>
        
        <!-- Management Dropdown -->
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"><i class="bi bi-grid-3x3-gap-fill me-1"></i>Management</a>
          <ul class="dropdown-menu dropdown-menu-end">
            <!-- Dashboard -->
            <li><a class="dropdown-item active" href="index.php"><i class="bi bi-speedometer2 me-2"></i>Dashboard</a></li>
            <li><hr class="dropdown-divider"></li>
            
            <!-- Bookings -->
            <li><a class="dropdown-item" href="bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings 
              <?php if($pendingBookings>0):?><span class="badge bg-danger float-end"><?=$pendingBookings?></span><?php endif;?>
            </a></li>
            
            <!-- Food Orders -->
            <li><a class="dropdown-item" href="food-orders.php"><i class="bi bi-egg-fried me-2"></i>Food Orders 
              <?php if($pendingFood>0):?><span class="badge bg-danger float-end"><?=$pendingFood?></span><?php endif;?>
            </a></li>
            
            <!-- Rooms -->
            <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
            
            <!-- Stay Extensions -->
            <li><a class="dropdown-item" href="extensions.php"><i class="bi bi-calendar-plus me-2"></i>Extensions 
              <?php if($pendingExt>0):?><span class="badge bg-warning float-end"><?=$pendingExt?></span><?php endif;?>
            </a></li>
            
            <!-- Room Changes -->
            <li><a class="dropdown-item" href="room-changes.php"><i class="bi bi-arrow-left-right me-2"></i>Room Changes 
              <?php if($pendingRC>0):?><span class="badge bg-warning float-end"><?=$pendingRC?></span><?php endif;?>
            </a></li>
            
            <!-- Guest Feedback -->
            <li><a class="dropdown-item" href="feedback.php"><i class="bi bi-chat-dots me-2"></i>Feedback 
              <?php if($pendingFeedback??0>0):?><span class="badge bg-warning float-end"><?=$pendingFeedback??0?></span><?php endif;?>
            </a></li>
            
            <!-- Messages -->
            <li><a class="dropdown-item" href="messages.php"><i class="bi bi-envelope me-2"></i>Messages 
              <?php if($unreadCount>0):?><span class="badge bg-danger float-end"><?=$unreadCount?></span><?php endif;?>
            </a></li>
            
            <li><hr class="dropdown-divider"></li>
            
            <!-- Notifications -->
            <li><a class="dropdown-item" href="notifications.php"><i class="bi bi-bell me-2"></i>Notifications 
              <?php if($notificationCount>0):?><span class="badge bg-danger float-end"><?=$notificationCount?></span><?php endif;?>
            </a></li>
            
            <!-- Admin Panel (only for admin role) -->
            <?php if($_SESSION['role']==='admin'):?>
              <li><hr class="dropdown-divider"></li>
              <li><a class="dropdown-item" href="../index.php"><i class="bi bi-shield-lock me-2"></i>Admin Panel</a></li>
            <?php endif;?>
            
            <li><hr class="dropdown-divider"></li>
            
            <!-- Logout -->
            <li><a class="dropdown-item text-danger" href="../../logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
          </ul>
        </div>
      </div>
    </div>
  </div>
</nav>

<!-- Hero Section -->
<section class="hero">
  <div class="hero-content">
    <div class="hero-badge"><i class="bi bi-person-badge me-2"></i><?=$greeting?>, <?=htmlspecialchars(explode(' ',$staff['full_name'])[0])?>!</div>
    <h1 class="display-4 fw-bold">Staff Dashboard</h1>
    <p class="lead">Manage bookings, rooms, food orders &amp; guest requests</p>
    <div class="mt-3 d-flex justify-content-center gap-2 flex-wrap">
      <?php if($pendingBookings>0):?><span class="badge bg-warning p-2"><i class="bi bi-hourglass-split me-1"></i><?=$pendingBookings?> pending booking<?=$pendingBookings>1?'s':''?></span><?php endif;?>
      <?php if($pendingExt>0):?><span class="badge bg-info p-2"><i class="bi bi-calendar-plus me-1"></i><?=$pendingExt?> extension<?=$pendingExt>1?'s':''?></span><?php endif;?>
      <?php if($pendingRC>0):?><span class="badge bg-primary p-2"><i class="bi bi-arrow-left-right me-1"></i><?=$pendingRC?> room change<?=$pendingRC>1?'s':''?></span><?php endif;?>
      <?php if($pendingFood>0):?><span class="badge bg-danger p-2"><i class="bi bi-egg-fried me-1"></i><?=$pendingFood?> food order<?=$pendingFood>1?'s':''?></span><?php endif;?>
    </div>
  </div>
</section>

<div class="container mt-4 pb-5">

  <!-- Quick nav (draggable) -->
  <div class="quick-nav" id="quickNav">
    <a href="#stats"           class="quick-nav-item"><i class="bi bi-graph-up"></i> Overview</a>
    <a href="#actions"         class="quick-nav-item"><i class="bi bi-grid"></i> Quick Actions</a>
    <a href="#pending-requests" class="quick-nav-item"><i class="bi bi-bell"></i> Pending<?php if($pendingExt+$pendingRC>0):?> <span class="badge bg-warning"><?=$pendingExt+$pendingRC?></span><?php endif;?></a>
    <a href="#food"            class="quick-nav-item"><i class="bi bi-egg-fried"></i> Food<?php if($pendingFood>0):?> <span class="badge bg-danger"><?=$pendingFood?></span><?php endif;?></a>
    <a href="#recent"          class="quick-nav-item"><i class="bi bi-clock-history"></i> Recent</a>
  </div>

  <!-- Stats -->
  <div id="stats" class="row g-3 mb-4">
    <div class="col-6 col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-building"></i></div><div class="stat-value"><?=$totalRooms?></div><div class="stat-label">Total Rooms</div></div></div>
    <div class="col-6 col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-door-open"></i></div><div class="stat-value"><?=$availableRooms?></div><div class="stat-label">Available</div></div></div>
    <div class="col-6 col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-person-fill"></i></div><div class="stat-value"><?=$occupiedRooms?></div><div class="stat-label">Occupied</div></div></div>
    <div class="col-6 col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-brush"></i></div><div class="stat-value"><?=$cleaningRooms?></div><div class="stat-label">Cleaning</div></div></div>
    <div class="col-6 col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-box-arrow-in-right"></i></div><div class="stat-value"><?=$todayCheckins?></div><div class="stat-label">Check-ins</div></div></div>
    <div class="col-6 col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-box-arrow-right"></i></div><div class="stat-value"><?=$todayCheckouts?></div><div class="stat-label">Check-outs</div></div></div>
  </div>

  <!-- Quick Actions -->
  <div id="actions" class="action-grid mb-5">
    <a href="bookings.php" class="action-tile">
      <i class="bi bi-calendar-check"></i>
      <div class="tile-label">Manage Bookings</div>
      <?php if($pendingBookings>0):?><span class="tile-badge"><?=$pendingBookings?></span><?php endif;?>
    </a>
    <a href="extensions.php" class="action-tile">
      <i class="bi bi-calendar-plus"></i>
      <div class="tile-label">Stay Extensions</div>
      <?php if($pendingExt>0):?><span class="tile-badge"><?=$pendingExt?></span><?php endif;?>
    </a>
    <a href="room-changes.php" class="action-tile">
      <i class="bi bi-arrow-left-right"></i>
      <div class="tile-label">Room Changes</div>
      <?php if($pendingRC>0):?><span class="tile-badge"><?=$pendingRC?></span><?php endif;?>
    </a>
    <a href="food-orders.php" class="action-tile">
      <i class="bi bi-egg-fried"></i>
      <div class="tile-label">Food Orders</div>
      <?php if($pendingFood>0):?><span class="tile-badge"><?=$pendingFood?></span><?php endif;?>
    </a>
    <a href="rooms.php" class="action-tile">
      <i class="bi bi-door-open"></i>
      <div class="tile-label">Room Status</div>
    </a>
    <a href="feedback.php" class="action-tile">
      <i class="bi bi-chat-dots"></i>
      <div class="tile-label">Feedback</div>
    </a>
    <a href="messages.php" class="action-tile">
      <i class="bi bi-envelope"></i>
      <div class="tile-label">Messages</div>
      <?php if($unreadCount>0):?><span class="tile-badge"><?=$unreadCount?></span><?php endif;?>
    </a>
    <a href="notifications.php" class="action-tile">
      <i class="bi bi-bell"></i>
      <div class="tile-label">Notifications</div>
      <?php if($notificationCount>0):?><span class="tile-badge"><?=$notificationCount?></span><?php endif;?>
    </a>
  </div>

  <!-- Pending Requests -->
  <div id="pending-requests" class="row g-4 mb-5">
    <!-- Pending Extensions -->
    <div class="col-lg-6">
      <div class="card h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h5><i class="bi bi-calendar-plus"></i>Pending Extensions</h5>
          <span class="badge bg-warning"><?=$pendingExt?></span>
        </div>
        <div class="card-body p-0">
          <?php if(empty($pendingExtList)):?>
            <div class="text-center py-4"><i class="bi bi-check-circle fs-1 text-success d-block mb-2"></i><p class="text-muted mb-0">No pending extensions</p></div>
          <?php else:?>
            <div class="list-group list-group-flush">
              <?php foreach($pendingExtList as $ext):?>
                <div class="list-group-item d-flex justify-content-between align-items-center">
                  <div>
                    <strong><?=htmlspecialchars($ext['guest_name'])?></strong>
                    <span class="room-badge ms-2"><?=htmlspecialchars($ext['room_number'])?></span><br>
                    <small class="text-muted">+<?=$ext['days_extended']?> night<?=$ext['days_extended']>1?'s':''?> · New checkout: <?=date('M d, Y',strtotime($ext['new_check_out']))?> · ₱<?=number_format($ext['additional_cost'],0)?></small>
                  </div>
                  <a href="extensions.php" class="btn btn-primary btn-sm">Handle</a>
                </div>
              <?php endforeach;?>
            </div>
          <?php endif;?>
        </div>
        <div class="card-footer text-center"><a href="extensions.php" class="btn btn-outline-primary btn-sm">View All Extensions</a></div>
      </div>
    </div>

    <!-- Pending Room Changes -->
    <div class="col-lg-6">
      <div class="card h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h5><i class="bi bi-arrow-left-right"></i>Pending Room Changes</h5>
          <span class="badge bg-danger"><?=$pendingRC?></span>
        </div>
        <div class="card-body p-0">
          <?php if(empty($pendingRCList)):?>
            <div class="text-center py-4"><i class="bi bi-check-circle fs-1 text-success d-block mb-2"></i><p class="text-muted mb-0">No pending room changes</p></div>
          <?php else:?>
            <div class="list-group list-group-flush">
              <?php foreach($pendingRCList as $rc):?>
                <div class="list-group-item d-flex justify-content-between align-items-center">
                  <div>
                    <strong><?=htmlspecialchars($rc['guest_name'])?></strong><br>
                    <small class="text-muted">
                      <span class="badge bg-secondary"><?=htmlspecialchars($rc['current_room_number'])?></span>
                      <i class="bi bi-arrow-right mx-1 text-primary"></i>
                      <span class="room-badge"><?=htmlspecialchars($rc['requested_room_number'])?></span>
                      (<?=ucfirst($rc['requested_room_type'])?>)
                    </small>
                  </div>
                  <a href="room-changes.php" class="btn btn-primary btn-sm">Handle</a>
                </div>
              <?php endforeach;?>
            </div>
          <?php endif;?>
        </div>
        <div class="card-footer text-center"><a href="room-changes.php" class="btn btn-outline-primary btn-sm">View All Room Changes</a></div>
      </div>
    </div>
  </div>

  <!-- Food Orders -->
  <div id="food" class="card mb-5">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-egg-fried"></i>Active Food Orders</h5>
      <span class="badge bg-danger"><?=$pendingFood?> pending</span>
    </div>
    <div class="card-body p-0">
      <?php if(empty($pendingFoodList)):?>
        <div class="text-center py-4"><i class="bi bi-check-circle fs-1 text-success d-block mb-2"></i><p class="text-muted mb-0">No active food orders</p></div>
      <?php else:?>
        <div class="table-responsive">
          <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Guest</th><th>Room</th><th>Item</th><th>Qty</th><th>Total</th><th>Status</th><th>Time</th><th>Action</th></tr></thead>
            <tbody>
              <?php foreach($pendingFoodList as $fo):?>
              <tr>
                <td><strong><?=htmlspecialchars($fo['guest_name'])?></strong></td>
                <td><span class="room-badge"><?=htmlspecialchars($fo['room_number']??'—')?></span></td>
                <td><?=htmlspecialchars($fo['food_name'])?></td>
                <td><?=$fo['quantity']?></td>
                <td class="fw-bold text-primary">₱<?=number_format($fo['total_amount'],0)?></td>
                <td>
                  <?php
                    $fsc = ['pending'=>'sb-pending','preparing'=>'sb-confirmed','served'=>'sb-checked_out','cancelled'=>'sb-cancelled'];
                  ?>
                  <span class="status-badge <?=$fsc[$fo['order_status']]??'sb-pending'?>"><?=ucfirst($fo['order_status'])?></span>
                </td>
                <td><small class="text-muted"><?=date('h:i A',strtotime($fo['order_date']))?></small></td>
                <td><a href="food-orders.php" class="btn btn-primary btn-sm">Manage</a></td>
              </tr>
              <?php endforeach;?>
            </tbody>
          </table>
        </div>
      <?php endif;?>
    </div>
    <div class="card-footer text-center"><a href="food-orders.php" class="btn btn-outline-primary btn-sm">View All Food Orders</a></div>
  </div>

  <!-- Recent Bookings -->
  <div id="recent" class="card mb-5">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-clock-history"></i>Recent Bookings</h5>
      <a href="bookings.php" class="btn btn-sm btn-outline-light">View All</a>
    </div>
    <div class="card-body p-0">
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead><tr><th>ID</th><th>Guest</th><th>Room</th><th>Check-in</th><th>Check-out</th><th>Total</th><th>Status</th><th>Actions</th></tr></thead>
          <tbody>
            <?php foreach($recentBookings as $b):?>
            <tr>
              <td><span class="fw-bold">#<?=$b['id']?></span></td>
              <td><strong><?=htmlspecialchars($b['guest_name']??'Guest')?></strong></td>
              <td><?php if(!empty($b['room_number'])):?><span class="room-badge"><?=htmlspecialchars($b['room_number'])?></span><?php else:?>—<?php endif;?></td>
              <td><?=date('M d, Y',strtotime($b['check_in']))?></td>
              <td><?=date('M d, Y',strtotime($b['check_out']))?></td>
              <td class="fw-bold text-primary">₱<?=number_format($b['total_price'],0)?></td>
              <td><span class="status-badge sb-<?=$b['status']?>"><?=ucfirst(str_replace('_',' ',$b['status']))?></span></td>
              <td><a href="bookings.php" class="btn btn-primary btn-sm"><i class="bi bi-pencil"></i> Manage</a></td>
            </tr>
            <?php endforeach;?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- Developer Credit -->
  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i>
    by <strong>Klyde M Castro</strong> · <?=date('Y')?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Movable Quick Navigation
const qn = document.getElementById('quickNav');
let drag = false, sx, sy, il, it;
if(qn){
    qn.addEventListener('mousedown', e => {
        if(e.target === qn || e.target.classList.contains('quick-nav')){
            drag = true;
            qn.classList.add('dragging');
            sx = e.clientX;
            sy = e.clientY;
            const r = qn.getBoundingClientRect();
            il = r.left;
            it = r.top;
            e.preventDefault();
        }
    });
    document.addEventListener('mousemove', e => {
        if(!drag) return;
        const vw = window.innerWidth, vh = window.innerHeight, r = qn.getBoundingClientRect();
        qn.style.position = 'fixed';
        qn.style.left = Math.max(10, Math.min(vw - r.width - 10, il + e.clientX - sx)) + 'px';
        qn.style.top = Math.max(10, Math.min(vh - r.height - 10, it + e.clientY - sy)) + 'px';
        e.preventDefault();
    });
    document.addEventListener('mouseup', () => { drag = false; qn.classList.remove('dragging'); });
    qn.addEventListener('dblclick', () => { qn.style.position = ''; qn.style.left = ''; qn.style.top = ''; });
    qn.querySelectorAll('.quick-nav-item').forEach(a => {
        a.addEventListener('click', e => {
            const t = document.querySelector(a.getAttribute('href'));
            if(t){ e.preventDefault(); t.scrollIntoView({ behavior: 'smooth' }); }
        });
    });
}
</script>
</body>
</html>