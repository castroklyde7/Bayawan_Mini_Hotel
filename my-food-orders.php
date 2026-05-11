<?php
require_once 'config.php';
require_once 'functions.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php"); exit;
}

$user_id = $_SESSION['user_id'];

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$user_id]);
$user = $stmt->fetch();

if (!$user) { session_destroy(); header("Location: login.php"); exit; }

$today = date('Y-m-d');
$hasActiveBooking = hasActiveCheckIn($pdo, $user_id);
$activeBooking    = $hasActiveBooking ? getActiveBooking($pdo, $user_id) : null;

$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$user_id]);
$notificationCount = (int)$notifStmt->fetchColumn();

$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$user_id]);
$unreadCount = (int)$unreadStmt->fetchColumn();

// Food orders with payment info
$stmt = $pdo->prepare("
    SELECT fo.*,
           r.room_number AS booking_room,
           p.payment_method,
           p.payment_status,
           p.paid_at,
           p.transaction_id,
           p.reference_number
    FROM food_orders fo
    LEFT JOIN bookings b  ON fo.booking_id    = b.id
    LEFT JOIN rooms r     ON b.room_id        = r.id
    LEFT JOIN food_payments fp ON fo.id       = fp.food_order_id
    LEFT JOIN payments p  ON fp.payment_id    = p.id
    WHERE fo.user_id = ?
    ORDER BY fo.order_date DESC
");
$stmt->execute([$user_id]);
$foodOrders = $stmt->fetchAll();

$totalOrders     = count($foodOrders);
$totalSpent      = array_sum(array_column($foodOrders, 'total_amount'));
$pendingOrders   = array_filter($foodOrders, fn($o) => $o['order_status'] === 'pending');
$preparingOrders = array_filter($foodOrders, fn($o) => $o['order_status'] === 'preparing');
$servedOrders    = array_filter($foodOrders, fn($o) => $o['order_status'] === 'served');
$cancelledOrders = array_filter($foodOrders, fn($o) => $o['order_status'] === 'cancelled');
$paidOrders      = array_filter($foodOrders, fn($o) => ($o['payment_status'] ?? 'pending') === 'paid');
$pendingPayOrders= array_filter($foodOrders, fn($o) => ($o['payment_status'] ?? 'pending') === 'pending');

$hour     = (int)date('H');
$greeting = $hour < 12 ? 'Good Morning' : ($hour < 17 ? 'Good Afternoon' : 'Good Evening');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>My Food Orders – Bayawan Mini Hotel</title>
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
    }

    body {
      background: linear-gradient(135deg,rgba(0,0,0,.7),rgba(0,0,0,.5)),
                  url('pics/new.jpg') center/cover no-repeat fixed;
      min-height: 100vh;
      color: #343a40;
      font-family: 'Inter', sans-serif;
    }

    /* ── Navbar ── */
    .navbar { position: relative; z-index: 1060; }
    .dropdown-menu {
      background: rgba(26,37,47,.96); backdrop-filter: blur(10px);
      border: 1px solid rgba(255,255,255,.1); border-radius: 16px;
      padding: .8rem; margin-top: .5rem; z-index: 1080 !important;
    }
    .dropdown-item { color: rgba(255,255,255,.85); padding: .7rem 1.2rem; border-radius: 12px; transition: all .3s; }
    .dropdown-item:hover { background: rgba(230,126,34,.15); color: #fff; transform: translateX(5px); }
    .dropdown-item i { color: var(--primary); width: 1.5rem; }
    .dropdown-divider { border-top: 1px solid rgba(255,255,255,.1); }

    /* ── Hero ── */
    .hero {
      min-height: 30vh; display: flex; align-items: center;
      justify-content: center; text-align: center; color: #fff; position: relative;
    }
    .hero::before {
      content: ""; position: absolute; inset: 0;
      background: linear-gradient(to bottom,rgba(0,0,0,.3),rgba(0,0,0,.5));
      pointer-events: none;
    }
    .hero-content { max-width: 800px; padding: 2rem; position: relative; z-index: 2; }
    .welcome-badge {
      background: rgba(230,126,34,.2); backdrop-filter: blur(10px);
      padding: .5rem 1.5rem; border-radius: 50px; display: inline-block;
      margin-bottom: 1rem; border: 1px solid rgba(255,255,255,.15); font-weight: 500;
    }
    .hero h1 { font-size: 3rem; font-weight: 800; text-shadow: 2px 2px 20px rgba(0,0,0,.3); }
    .hero .lead { opacity: .9; font-weight: 300; }
    .active-stay-badge {
      background: rgba(230,126,34,.2); backdrop-filter: blur(10px);
      padding: .5rem 1.5rem; border-radius: 50px; display: inline-block;
      margin-top: 1rem; border: 1px solid rgba(255,255,255,.15); color: #fff;
    }

    /* ── Quick nav ── */
    .quick-nav {
      background: rgba(20,30,40,.95) !important; backdrop-filter: blur(10px);
      border-radius: 60px; padding: .6rem; margin: 1.5rem auto 2rem;
      max-width: 800px; display: flex; justify-content: center;
      flex-wrap: wrap; gap: .4rem; border: 1px solid rgba(255,255,255,.25);
      position: sticky; top: 10px; z-index: 1050; cursor: move; user-select: none;
      box-shadow: 0 10px 30px rgba(0,0,0,.5);
    }
    .quick-nav-item {
      color: #fff; padding: .7rem 1.8rem; border-radius: 50px; text-decoration: none;
      font-weight: 700; font-size: .95rem; display: inline-flex; align-items: center;
      gap: 8px; transition: all .3s;
    }
    .quick-nav-item i { color: var(--primary); font-size: 1.1rem; }
    .quick-nav-item:hover { background: var(--primary); color: #fff; transform: translateY(-2px); }
    .quick-nav-item:hover i { color: #fff; }

    /* ── Cards ── */
    .card {
      background: rgba(255,255,255,.95); border: none; border-radius: 20px;
      box-shadow: 0 15px 35px rgba(0,0,0,.15); overflow: hidden; transition: all .3s;
    }
    .card:hover { transform: translateY(-5px); box-shadow: 0 25px 45px rgba(230,126,34,.2); }
    .card-header {
      background: linear-gradient(135deg,var(--secondary),var(--secondary-light));
      color: #fff; font-weight: 600; padding: 1.2rem 1.5rem;
      border-bottom: 3px solid var(--primary);
    }
    .card-header h5 { margin: 0; display: flex; align-items: center; gap: 10px; font-weight: 700; }
    .card-header i { color: var(--primary); }
    .card-footer { background: rgba(255,255,255,.5); border-top: 1px solid rgba(0,0,0,.05); padding: 1rem 1.5rem; }

    /* ── Stat cards ── */
    .stat-card {
      background: rgba(255,255,255,.95); border-radius: 20px; padding: 1.8rem 1.5rem;
      text-align: center; transition: all .3s; border-bottom: 4px solid var(--primary);
      box-shadow: 0 10px 25px rgba(0,0,0,.1); height: 100%;
    }
    .stat-card:hover { transform: translateY(-8px); box-shadow: 0 25px 45px rgba(230,126,34,.2); }
    .stat-card i { font-size: 2.5rem; color: var(--primary); margin-bottom: 1rem; }
    .stat-value { font-size: 2.2rem; font-weight: 800; color: var(--primary); }
    .stat-label { color: #495057; font-weight: 600; margin-top: .3rem; font-size: .9rem; text-transform: uppercase; }

    /* ── Table ── */
    .table { margin-bottom: 0; }
    .table th {
      background: linear-gradient(135deg,var(--secondary),var(--secondary-light));
      color: #fff; font-weight: 600; font-size: .8rem;
      text-transform: uppercase; padding: 1rem;
      border-bottom: 3px solid var(--primary);
    }
    .table td { padding: 1rem; vertical-align: middle; border-bottom: 1px solid rgba(0,0,0,.05); }
    .table tbody tr:hover { background: rgba(230,126,34,.04); }

    /* ── Badges ── */
    .order-id-badge {
      background: linear-gradient(135deg,var(--primary),var(--primary-dark));
      color: #fff; font-weight: 700; padding: .3rem .8rem;
      border-radius: 50px; font-size: .8rem; display: inline-block;
    }
    .room-badge {
      background: linear-gradient(135deg,var(--secondary),var(--secondary-light));
      color: #fff; padding: .25rem .7rem; border-radius: 50px;
      font-weight: 600; font-size: .8rem;
    }

    /* Order status */
    .order-status {
      display: inline-block; padding: .35rem .8rem; border-radius: 50px;
      font-weight: 600; font-size: .75rem; color: #fff;
    }
    .status-pending   { background: linear-gradient(135deg,#f39c12,#e67e22); }
    .status-preparing { background: linear-gradient(135deg,#3498db,#2980b9); }
    .status-served    { background: linear-gradient(135deg,#27ae60,#2ecc71); }
    .status-cancelled { background: linear-gradient(135deg,#e74c3c,#c0392b); }

    /* Payment badges */
    .payment-badge {
      display: inline-block; padding: .25rem .7rem; border-radius: 50px;
      font-weight: 600; font-size: .75rem; color: #fff;
    }
    .payment-paid    { background: linear-gradient(135deg,#27ae60,#2ecc71); }
    .payment-pending { background: linear-gradient(135deg,#f39c12,#e67e22); }
    .payment-failed  { background: linear-gradient(135deg,#e74c3c,#c0392b); }
    .payment-partial { background: linear-gradient(135deg,#9b59b6,#8e44ad); }
    .payment-method-badge {
      font-size: .7rem; background: rgba(0,0,0,.07); color: #495057;
      padding: .15rem .5rem; border-radius: 50px; display: inline-block;
    }

    /* Progress tracker */
    .order-progress {
      display: flex; align-items: center; gap: .3rem; font-size: .75rem;
    }
    .progress-step {
      display: flex; align-items: center; gap: .2rem;
      color: #adb5bd; font-weight: 500;
    }
    .progress-step.done { color: #27ae60; }
    .progress-step.active { color: var(--primary); font-weight: 700; }
    .progress-sep { color: #ced4da; font-size: .6rem; }

    /* Empty state */
    .empty-state { padding: 4rem 2rem; text-align: center; }
    .empty-state i { font-size: 4rem; color: #ced4da; margin-bottom: 1.5rem; display: block; }

    /* Buttons */
    .btn { border-radius: 50px; font-weight: 600; padding: .6rem 1.5rem; transition: all .3s; }
    .btn-primary { background: linear-gradient(135deg,var(--primary),var(--primary-dark)); border: none; }
    .btn-primary:hover { transform: translateY(-3px); box-shadow: 0 15px 30px rgba(230,126,34,.4); }
    .btn-outline-light { border: 2px solid rgba(255,255,255,.5); color: #fff; }
    .btn-outline-primary { border: 2px solid var(--primary); color: var(--primary); }
    .btn-outline-primary:hover { background: var(--primary); color: #fff; }

    /* Developer credit */
    .developer-credit {
      text-align: center; margin-top: 4rem; color: rgba(255,255,255,.6);
      font-size: .9rem; padding-top: 1.5rem; border-top: 1px solid rgba(255,255,255,.1);
    }
    .developer-credit i.bi-heart-fill { color: #e74c3c; animation: heartbeat 1.5s ease infinite; }
    .developer-credit strong { color: var(--primary); }
    @keyframes heartbeat {
      0%,100% { transform: scale(1); } 25% { transform: scale(1.1); }
      35% { transform: scale(1.15); } 45% { transform: scale(1.1); }
    }

    @media(max-width:768px) {
      .hero h1 { font-size: 2rem; }
      .quick-nav-item { padding: .5rem 1rem; font-size: .85rem; }
    }
  </style>
</head>
<body>

<!-- ── Navbar ── -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand fw-bold" href="dashboard.php">
      <i class="bi bi-building me-2"></i>BAYAWAN MINI HOTEL
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="navbarNav">
      <div class="navbar-nav ms-auto align-items-center">
        <div class="nav-item position-relative me-2">
          <a class="nav-link" href="notifications.php">
            <i class="bi bi-bell"></i>
            <?php if($notificationCount>0):?>
              <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.6rem;"><?=$notificationCount?></span>
            <?php endif;?>
          </a>
        </div>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown">
            <i class="bi bi-grid-3x3-gap-fill"></i> Management
          </a>
          <ul class="dropdown-menu dropdown-menu-end">
            <?php if($_SESSION['role']==='admin'):?>
              <li><a class="dropdown-item" href="admin/index.php"><i class="bi bi-shield-lock me-2"></i>Admin Panel</a></li>
              <li><hr class="dropdown-divider"></li>
            <?php endif;?>
            <li><a class="dropdown-item" href="profile.php"><i class="bi bi-person me-2"></i>Profile</a></li>
            <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
            <?php if($hasActiveBooking):?>
              <li><a class="dropdown-item active" href="foods.php"><i class="bi bi-egg-fried me-2"></i>Foods <span class="badge ms-1" style="background:var(--primary);color:#fff">Active</span></a></li>
            <?php endif;?>
            <li><a class="dropdown-item" href="my-bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings</a></li>
            <li>
              <a class="dropdown-item" href="messages.php">
                <i class="bi bi-envelope me-2"></i>Messages
                <?php if($unreadCount>0):?><span class="badge bg-danger rounded-pill float-end"><?=$unreadCount?></span><?php endif;?>
              </a>
            </li>
            <li><a class="dropdown-item active" href="my-food-orders.php"><i class="bi bi-basket me-2"></i>My Food Orders</a></li>
            <li><a class="dropdown-item" href="reviews.php"><i class="bi bi-star me-2"></i>My Reviews</a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item text-danger" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
          </ul>
        </div>
      </div>
    </div>
  </div>
</nav>

<!-- ── Flash messages ── -->
<div class="container mt-3">
  <?php foreach(['food_order_success'=>'success','food_order_error'=>'danger'] as $key=>$type):?>
    <?php if(isset($_SESSION[$key])):?>
      <div class="alert alert-<?=$type?> alert-dismissible fade show">
        <i class="bi bi-<?=$type==='success'?'check-circle':'exclamation-triangle'?>-fill me-2"></i>
        <?=htmlspecialchars($_SESSION[$key])?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
      <?php unset($_SESSION[$key]);?>
    <?php endif;?>
  <?php endforeach;?>
</div>

<!-- ── Hero ── -->
<section class="hero">
  <div class="hero-content">
    <div class="welcome-badge"><i class="bi bi-egg-fried me-1"></i><?=$greeting?></div>
    <h1 class="display-4 fw-bold">My Food Orders</h1>
    <p class="lead mt-2">Track your in-room dining orders &amp; payments</p>
    <?php if($hasActiveBooking && $activeBooking):?>
      <div class="active-stay-badge mt-3">
        <i class="bi bi-check-circle-fill me-2" style="color:var(--primary)"></i>
        Room <?=htmlspecialchars($activeBooking['room_number'])?> · Checked in
      </div>
    <?php endif;?>
  </div>
</section>

<div class="container mt-4 pb-5">

  <!-- Quick nav -->
  <div class="quick-nav" id="quickNav">
    <a href="#stats"        class="quick-nav-item"><i class="bi bi-graph-up"></i> Statistics</a>
    <a href="#orders-table" class="quick-nav-item"><i class="bi bi-list-columns"></i> Orders</a>
    <?php if($hasActiveBooking):?>
      <a href="foods.php"   class="quick-nav-item"><i class="bi bi-egg-fried"></i> Order More</a>
    <?php endif;?>
    <a href="dashboard.php" class="quick-nav-item"><i class="bi bi-house"></i> Dashboard</a>
  </div>

  <!-- ── Stats ── -->
  <div id="stats" class="row g-4 mb-5">
    <div class="col-6 col-md-3">
      <div class="stat-card">
        <i class="bi bi-basket"></i>
        <div class="stat-value"><?=$totalOrders?></div>
        <div class="stat-label">Total Orders</div>
        <small class="text-muted">All time</small>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="stat-card">
        <i class="bi bi-hourglass-split"></i>
        <div class="stat-value"><?=count($pendingOrders)+count($preparingOrders)?></div>
        <div class="stat-label">Active</div>
        <small class="text-muted"><?=count($pendingOrders)?> pending · <?=count($preparingOrders)?> preparing</small>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="stat-card">
        <i class="bi bi-check-circle"></i>
        <div class="stat-value"><?=count($servedOrders)?></div>
        <div class="stat-label">Served</div>
        <small class="text-muted">Completed</small>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="stat-card">
        <i class="bi bi-cash-stack"></i>
        <div class="stat-value" style="font-size:1.6rem;">₱<?=number_format($totalSpent,0)?></div>
        <div class="stat-label">Total Spent</div>
        <small class="text-muted"><?=count($paidOrders)?> paid · <?=count($pendingPayOrders)?> pending</small>
      </div>
    </div>
  </div>

  <!-- ── Orders Table ── -->
  <div id="orders-table" class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-egg-fried me-2"></i>My Food Orders</h5>
      <span class="badge bg-primary"><?=$totalOrders?> orders</span>
    </div>
    <div class="card-body p-0">
      <?php if(empty($foodOrders)):?>
        <div class="empty-state">
          <i class="bi bi-basket"></i>
          <h5 class="text-muted">No food orders yet</h5>
          <p class="text-muted">You haven't placed any food orders.</p>
          <?php if($hasActiveBooking):?>
            <a href="foods.php" class="btn btn-primary"><i class="bi bi-egg-fried me-2"></i>Browse Menu</a>
          <?php else:?>
            <p class="text-muted small">Food ordering is available when you're checked in.</p>
          <?php endif;?>
        </div>
      <?php else:?>
        <div class="table-responsive">
          <table class="table table-hover align-middle">
            <thead>
              <tr>
                <th>Order #</th>
                <th>Item</th>
                <th>Room</th>
                <th>Qty</th>
                <th>Amount</th>
                <th>Progress</th>
                <th>Status</th>
                <th>Payment</th>
                <th>Date &amp; Time</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach($foodOrders as $order):
                $steps = ['pending','preparing','served'];
                $curIdx = array_search($order['order_status'], $steps);
                $isCancelled = $order['order_status'] === 'cancelled';
              ?>
              <tr>
                <td><span class="order-id-badge">#<?=$order['id']?></span></td>
                <td>
                  <span class="fw-bold"><?=htmlspecialchars($order['food_name'])?></span>
                  <?php if(!empty($order['special_instructions'])):?>
                    <br><small class="text-muted"><i class="bi bi-chat-text me-1"></i><?=htmlspecialchars(mb_strimwidth($order['special_instructions'],0,40,'…'))?></small>
                  <?php endif;?>
                </td>
                <td>
                  <?php if(!empty($order['room_number'])):?>
                    <span class="room-badge">Room <?=htmlspecialchars($order['room_number'])?></span>
                  <?php elseif(!empty($order['room_number'])):?>
                    <span class="room-badge">Room <?=htmlspecialchars($order['room_number'])?></span>
                  <?php else:?>
                    <span class="text-muted">—</span>
                  <?php endif;?>
                </td>
                <td class="fw-bold">×<?=$order['quantity']?></td>
                <td class="fw-bold text-primary">₱<?=number_format($order['total_amount'],2)?></td>
                <td>
                  <?php if($isCancelled):?>
                    <small class="text-danger"><i class="bi bi-x-circle me-1"></i>Cancelled</small>
                  <?php else:?>
                    <div class="order-progress">
                      <?php $icons=['pending'=>'clock','preparing'=>'fire','served'=>'check-circle']; $labels=['pending'=>'Placed','preparing'=>'Cooking','served'=>'Served']; ?>
                      <?php foreach($steps as $si=>$step):?>
                        <?php if($si>0):?><span class="progress-sep">›</span><?php endif;?>
                        <span class="progress-step <?=$curIdx===$si?'active':($curIdx>$si?'done':'')?>">
                          <i class="bi bi-<?=$icons[$step]?>"></i><?=$labels[$step]?>
                        </span>
                      <?php endforeach;?>
                    </div>
                  <?php endif;?>
                </td>
                <td>
                  <span class="order-status status-<?=$order['order_status']?>">
                    <?=ucfirst($order['order_status'])?>
                  </span>
                </td>
                <td>
                  <?php $ps=$order['payment_status']??'pending';?>
                  <span class="payment-badge payment-<?=$ps?>"><?=ucfirst($ps)?></span>
                  <?php if(!empty($order['payment_method'])):?>
                    <br><span class="payment-method-badge mt-1"><?=ucfirst($order['payment_method'])?></span>
                  <?php endif;?>
                  <?php if(!empty($order['paid_at'])):?>
                    <br><small class="text-muted"><?=date('M d',strtotime($order['paid_at']))?></small>
                  <?php endif;?>
                </td>
                <td>
                  <small class="text-muted">
                    <?=date('M d, Y',strtotime($order['order_date']))?><br>
                    <i class="bi bi-clock me-1"></i><?=date('h:i A',strtotime($order['order_date']))?>
                    <?php if(!empty($order['served_at'])):?>
                      <br><span class="text-success"><i class="bi bi-check me-1"></i>Served <?=date('h:i A',strtotime($order['served_at']))?></span>
                    <?php endif;?>
                  </small>
                </td>
              </tr>
              <?php endforeach;?>
            </tbody>
          </table>
        </div>

        <!-- Footer summary -->
        <div class="card-footer d-flex justify-content-between align-items-center flex-wrap gap-2">
          <small class="text-muted">
            <i class="bi bi-info-circle me-1"></i>
            <?=count($paidOrders)?> paid · <?=count($pendingPayOrders)?> pending payment · <?=count($servedOrders)?> served
          </small>
          <span class="fw-bold text-primary">Total Spent: ₱<?=number_format($totalSpent,2)?></span>
        </div>
      <?php endif;?>
    </div>
  </div>

  <!-- Action buttons -->
  <div class="row g-3 mt-4">
    <?php if($hasActiveBooking):?>
      <div class="col-md-4">
        <a href="foods.php" class="btn btn-primary w-100 py-3">
          <i class="bi bi-egg-fried me-2"></i>Order More Food
        </a>
      </div>
    <?php endif;?>
    <div class="col-md-<?=$hasActiveBooking?'4':'6'?>">
      <a href="my-bookings.php" class="btn btn-outline-light w-100 py-3">
        <i class="bi bi-calendar-check me-2"></i>My Bookings
      </a>
    </div>
    <div class="col-md-<?=$hasActiveBooking?'4':'6'?>">
      <a href="dashboard.php" class="btn btn-outline-light w-100 py-3">
        <i class="bi bi-house me-2"></i>Dashboard
      </a>
    </div>
  </div>

  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i>
    by <strong>Klyde M Castro</strong> · <?=date('Y')?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Movable quick-nav
const quickNav = document.getElementById('quickNav');
let isDragging=false,startX,startY,initL,initT;
if(quickNav){
    quickNav.addEventListener('mousedown',e=>{
        if(e.target.tagName==='A') return;
        isDragging=true; quickNav.classList.add('dragging');
        startX=e.clientX; startY=e.clientY;
        const r=quickNav.getBoundingClientRect(); initL=r.left; initT=r.top; e.preventDefault();
    });
    document.addEventListener('mousemove',e=>{
        if(!isDragging) return;
        const vw=window.innerWidth,vh=window.innerHeight,r=quickNav.getBoundingClientRect();
        quickNav.style.position='fixed';
        quickNav.style.left=Math.max(10,Math.min(vw-r.width-10,initL+e.clientX-startX))+'px';
        quickNav.style.top=Math.max(10,Math.min(vh-r.height-10,initT+e.clientY-startY))+'px';
        e.preventDefault();
    });
    document.addEventListener('mouseup',()=>{isDragging=false; quickNav.classList.remove('dragging');});
    quickNav.addEventListener('dblclick',()=>{quickNav.style.position='';quickNav.style.left='';quickNav.style.top='';});
    quickNav.querySelectorAll('.quick-nav-item').forEach(a=>{
        a.addEventListener('click',e=>{
            const t=document.querySelector(a.getAttribute('href'));
            if(t){e.preventDefault();t.scrollIntoView({behavior:'smooth'});}
        });
    });
}
// Auto-dismiss alerts
setTimeout(()=>document.querySelectorAll('.alert').forEach(el=>bootstrap.Alert.getOrCreateInstance(el).close()),6000);
</script>
</body>
</html>