<?php
// admin/staff/food-orders.php — Staff Food Orders + Payment Management (Redesigned)
require_once '../../config.php';
require_once '../../functions.php';

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin','staff'])) {
    header("Location: ../../login.php"); exit;
}

$staffStmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$staffStmt->execute([$_SESSION['user_id']]);
$staff = $staffStmt->fetch();

$hour     = (int)date('H');
$greeting = $hour < 12 ? 'Good Morning' : ($hour < 17 ? 'Good Afternoon' : 'Good Evening');
$today    = date('Y-m-d');

$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$_SESSION['user_id']]);
$notificationCount = (int)$notifStmt->fetchColumn();

$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$_SESSION['user_id']]);
$unreadCount = (int)$unreadStmt->fetchColumn();

// Count pending items for sidebar badges
$pendingFoods = (int)$pdo->query("SELECT COUNT(*) FROM food_orders WHERE order_status = 'pending'")->fetchColumn();
$pendingBookings = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'pending'")->fetchColumn();
$pendingExtensions = (int)$pdo->query("SELECT COUNT(*) FROM stay_extensions WHERE status = 'pending'")->fetchColumn();
$pendingRoomChg = (int)$pdo->query("SELECT COUNT(*) FROM room_change_requests WHERE status = 'pending'")->fetchColumn();
$pendingFeedback = (int)$pdo->query("SELECT COUNT(*) FROM feedback WHERE is_resolved = 0")->fetchColumn();

// ── Update order status ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['update_order_status'])) {
    $oid   = (int)$_POST['order_id'];
    $nstat = $_POST['order_status'];
    if (in_array($nstat,['pending','preparing','served','cancelled'])) {
        $extra = $nstat==='served' ? ',served_at=NOW()' : '';
        $pdo->prepare("UPDATE food_orders SET order_status=?$extra WHERE id=?")->execute([$nstat,$oid]);
        $fo=$pdo->prepare("SELECT * FROM food_orders WHERE id=?"); $fo->execute([$oid]); $fo=$fo->fetch();
        if ($fo) {
            $msgs=['preparing'=>'Your food order is being prepared!','served'=>'Your food order has been served. Enjoy!','cancelled'=>'Your food order has been cancelled. Contact staff.'];
            if (isset($msgs[$nstat])) $pdo->prepare("INSERT INTO notifications (user_id,type,title,message,link) VALUES (?,'food','Food Order Update',?,'my-food-orders.php')")->execute([$fo['user_id'],$msgs[$nstat]]);
        }
        $_SESSION['fo_flash']=['t'=>'success','m'=>"Order #$oid → ".ucfirst($nstat)];
    }
    header("Location: food-orders.php"); exit;
}

// ── Update food order payment ────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['update_food_payment'])) {
    $oid    = (int)$_POST['order_id'];
    $pstat  = $_POST['payment_status'];
    $method = $_POST['payment_method'] ?? 'cash';
    $allowed = ['pending','paid','failed','refunded'];
    if (in_array($pstat,$allowed)) {
        try {
            $pdo->beginTransaction();
            $chk=$pdo->prepare("SELECT fp.payment_id FROM food_payments fp WHERE fp.food_order_id=?");
            $chk->execute([$oid]); $chkRow=$chk->fetch();
            $fo=$pdo->prepare("SELECT * FROM food_orders WHERE id=?"); $fo->execute([$oid]); $fo=$fo->fetch();

            if ($chkRow) {
                $pdo->prepare("UPDATE payments SET payment_status=?,payment_method=?,paid_at=NOW() WHERE id=?")
                    ->execute([$pstat,$method,$chkRow['payment_id']]);
            } else {
                $ins=$pdo->prepare("INSERT INTO payments (user_id,amount,payment_method,payment_status,paid_at) VALUES (?,?,?,?,NOW())");
                $ins->execute([$fo['user_id'],$fo['total_amount'],$method,$pstat]);
                $newPayId=$pdo->lastInsertId();
                $pdo->prepare("INSERT INTO food_payments (food_order_id,payment_id) VALUES (?,?)")->execute([$oid,$newPayId]);
            }
            $pmsg=['paid'=>'Payment confirmed for your food order!','pending'=>'Your food order payment is pending.','refunded'=>'Your food order payment has been refunded.','failed'=>'Your food order payment failed. Contact staff.'];
            if (isset($pmsg[$pstat]) && $fo) {
                $pdo->prepare("INSERT INTO notifications (user_id,type,title,message,link) VALUES (?,'payment','Payment Update',?,'my-food-orders.php')")->execute([$fo['user_id'],$pmsg[$pstat]]);
            }
            $pdo->commit();
            $_SESSION['fo_flash']=['t'=>'success','m'=>"Payment for order #$oid → ".ucfirst($pstat)];
        } catch(Exception $e){ $pdo->rollBack(); $_SESSION['fo_flash']=['t'=>'danger','m'=>$e->getMessage()]; }
    }
    header("Location: food-orders.php"); exit;
}

// ── Fetch orders ────────────────────────────────────────────────
$orders = $pdo->query("
    SELECT fo.*,
           u.full_name AS guest_name,
           r.room_number,
           p.id AS payment_id,
           p.payment_method,
           p.payment_status,
           p.paid_at
    FROM food_orders fo
    JOIN users u ON fo.user_id = u.id
    LEFT JOIN bookings b ON fo.booking_id = b.id
    LEFT JOIN rooms r ON b.room_id = r.id
    LEFT JOIN food_payments fp ON fo.id = fp.food_order_id
    LEFT JOIN payments p ON fp.payment_id = p.id
    ORDER BY FIELD(fo.order_status,'pending','preparing','served','cancelled'), fo.order_date DESC
")->fetchAll();

$pending   = array_filter($orders, fn($o)=>$o['order_status']==='pending');
$preparing = array_filter($orders, fn($o)=>$o['order_status']==='preparing');
$served    = array_filter($orders, fn($o)=>$o['order_status']==='served');
$cancelled = array_filter($orders, fn($o)=>$o['order_status']==='cancelled');

$unpaidServed  = array_filter($orders, fn($o)=>$o['order_status']==='served' && ($o['payment_status']??'pending')!=='paid');
$todayRevenue  = array_sum(array_column(array_filter($orders, fn($o)=>$o['order_status']==='served' && ($o['payment_status']??'pending')==='paid' && date('Y-m-d',strtotime($o['order_date']))===date('Y-m-d')), 'total_amount'));
$todayPending  = array_sum(array_column(array_filter($orders, fn($o)=>in_array($o['order_status'],['pending','preparing']) && date('Y-m-d',strtotime($o['order_date']))===date('Y-m-d')), 'total_amount'));
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
  <title>Food Orders – Staff Panel | Bayawan Mini Hotel</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root{--primary:#e67e22;--primary-dark:#d35400;--primary-light:#f39c12;--secondary:#2c3e50;--secondary-dark:#1a252f;--secondary-light:#34495e;--success:#27ae60;--danger:#e74c3c;--warning:#f39c12;--info:#3498db;}
    body{background:linear-gradient(135deg,rgba(0,0,0,.7),rgba(0,0,0,.5)),url('../../pics/new.jpg') center/cover no-repeat fixed;min-height:100vh;font-family:'Inter',sans-serif;}
    
    /* Navbar */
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
    .hero h1{font-size:2.5rem;font-weight:800;text-shadow:2px 2px 20px rgba(0,0,0,.3);}
    .hero-badge{background:rgba(230,126,34,.2);backdrop-filter:blur(10px);padding:.5rem 1.5rem;border-radius:50px;display:inline-block;margin-bottom:1rem;border:1px solid rgba(255,255,255,.15);font-weight:500;}
    
    /* Quick nav */
    .quick-nav{background:rgba(20,30,40,.95)!important;backdrop-filter:blur(10px);border-radius:60px;padding:.6rem;margin:1.5rem auto 2rem;max-width:1200px;display:flex;justify-content:center;flex-wrap:wrap;gap:.4rem;border:1px solid rgba(255,255,255,.25);position:sticky;top:10px;z-index:1050;cursor:move;user-select:none;box-shadow:0 10px 30px rgba(0,0,0,.5);}
    .quick-nav-item{color:#fff;padding:.7rem 1.8rem;border-radius:50px;text-decoration:none;font-weight:700;font-size:.95rem;display:inline-flex;align-items:center;gap:8px;transition:all .3s;}
    .quick-nav-item i{color:var(--primary);}
    .quick-nav-item:hover{background:var(--primary);color:#fff;transform:translateY(-2px);}
    .quick-nav-item:hover i{color:#fff;}
    
    /* Stat cards */
    .stat-card{background:rgba(255,255,255,.95);border-radius:20px;padding:1.2rem 1rem;text-align:center;transition:all .3s;border-bottom:4px solid var(--primary);box-shadow:0 10px 25px rgba(0,0,0,.1);}
    .stat-card:hover{transform:translateY(-5px);}
    .stat-card i{font-size:1.8rem;color:var(--primary);margin-bottom:.4rem;}
    .stat-value{font-size:1.6rem;font-weight:800;color:var(--primary);}
    .stat-label{color:#495057;font-weight:600;font-size:.8rem;text-transform:uppercase;}
    
    /* Cards */
    .card{background:rgba(255,255,255,.95);border:none;border-radius:20px;box-shadow:0 15px 35px rgba(0,0,0,.15);overflow:hidden;transition:all .3s;margin-bottom:1.5rem;}
    .card:hover{transform:translateY(-3px);box-shadow:0 25px 45px rgba(230,126,34,.2);}
    .card-header{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;font-weight:600;padding:1rem 1.5rem;border-bottom:3px solid var(--primary);}
    .card-header h5{margin:0;display:flex;align-items:center;gap:10px;font-weight:700;}
    .card-header i{color:var(--primary);}
    .card-footer{background:rgba(255,255,255,.5);border-top:1px solid rgba(0,0,0,.05);padding:1rem 1.5rem;}
    
    /* Badges */
    .room-badge{background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff;padding:.25rem .7rem;border-radius:50px;font-weight:600;font-size:.78rem;display:inline-block;}
    .order-status-badge{display:inline-block;padding:.3rem .7rem;border-radius:50px;font-weight:600;font-size:.72rem;color:#fff;}
    .osb-pending  {background:linear-gradient(135deg,#f39c12,#e67e22);}
    .osb-preparing{background:linear-gradient(135deg,#3498db,#2980b9);}
    .osb-served   {background:linear-gradient(135deg,#27ae60,#2ecc71);}
    .osb-cancelled{background:linear-gradient(135deg,#e74c3c,#c0392b);}
    
    .pay-badge{display:inline-block;padding:.25rem .65rem;border-radius:50px;font-weight:700;font-size:.72rem;color:#fff;}
    .pb-paid    {background:linear-gradient(135deg,#27ae60,#2ecc71);}
    .pb-pending {background:linear-gradient(135deg,#f39c12,#e67e22);}
    .pb-failed  {background:linear-gradient(135deg,#e74c3c,#c0392b);}
    .pb-refunded{background:linear-gradient(135deg,#3498db,#2980b9);}
    
    .pay-quick{display:flex;gap:.25rem;flex-wrap:wrap;margin-top:.3rem;}
    .pay-btn{border:none;border-radius:50px;padding:.2rem .7rem;font-size:.68rem;font-weight:700;cursor:pointer;transition:all .2s;}
    .pay-btn:hover{transform:translateY(-1px);filter:brightness(1.1);}
    .pay-btn.paid    {background:#27ae60;color:#fff;}
    .pay-btn.pending {background:#f39c12;color:#fff;}
    .pay-btn.refunded{background:#3498db;color:#fff;}
    .pay-btn.failed  {background:#e74c3c;color:#fff;}
    
    .status-sel{border-radius:50px;padding:.25rem .7rem;border:1px solid rgba(0,0,0,.1);font-weight:600;font-size:.75rem;cursor:pointer;width:100%;}
    .act-btn{padding:.2rem .7rem;font-size:.7rem;border-radius:50px;transition:all .2s;display:inline-block;border:none;cursor:pointer;font-weight:600;}
    
    /* Table */
    .table th{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;font-weight:600;font-size:.78rem;text-transform:uppercase;padding:.85rem;border-bottom:3px solid var(--primary);}
    .table td{padding:.85rem;vertical-align:middle;border-bottom:1px solid rgba(0,0,0,.05);font-size:.875rem;}
    .table tbody tr:hover{background:rgba(230,126,34,.04);}
    
    .unpaid-alert-row{background:rgba(231,76,60,.05)!important;border-left:3px solid #e74c3c;}
    
    /* Filter section */
    .filter-section{background:rgba(255,255,255,.1);backdrop-filter:blur(10px);border-radius:20px;padding:1.2rem;margin-bottom:1.5rem;border:1px solid rgba(255,255,255,.1);}
    .filter-section .form-control,.filter-section .form-select{border-radius:50px;background:rgba(255,255,255,.15);border:1px solid rgba(255,255,255,.2);color:#fff;}
    .filter-section .form-control::placeholder{color:rgba(255,255,255,.5);}
    .filter-section .form-select option{background:#2c3e50;}
    
    /* Buttons */
    .btn{border-radius:50px;font-weight:600;padding:.5rem 1.2rem;transition:all .3s;}
    .btn-primary{background:linear-gradient(135deg,var(--primary),var(--primary-dark));border:none;}
    .btn-primary:hover{transform:translateY(-2px);box-shadow:0 8px 20px rgba(230,126,34,.4);}
    .btn-sm{padding:.3rem .8rem;font-size:.78rem;}
    
    /* Modal */
    .modal-content{background:rgba(255,255,255,.97);border:none;border-radius:20px;}
    .modal-header.grad-info{background:linear-gradient(135deg,#3498db,#2980b9)!important;color:#fff;}
    .modal-header .btn-close{filter:brightness(0) invert(1);}
    
    /* Developer credit */
    .developer-credit{text-align:center;margin:3rem auto;color:rgba(255,255,255,.6);font-size:.9rem;padding-top:1.5rem;border-top:1px solid rgba(255,255,255,.1);}
    .developer-credit i.bi-heart-fill{color:#e74c3c;animation:heartbeat 1.5s ease infinite;}
    .developer-credit strong{color:var(--primary);}
    @keyframes heartbeat{0%,100%{transform:scale(1)}25%{transform:scale(1.1)}35%{transform:scale(1.15)}45%{transform:scale(1.1)}}
    
    #stats,#orders-table{scroll-margin-top:80px;}
    @media(max-width:768px){.hero h1{font-size:1.8rem;}.quick-nav-item{padding:.5rem 1rem;font-size:.8rem;}}
  </style>
</head>
<body>

<!-- Complete Navbar matching index -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand fw-bold" href="index.php"><i class="bi bi-building me-2"></i>BAYAWAN HOTEL STAFF</a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav"><span class="navbar-toggler-icon"></span></button>
    <div class="collapse navbar-collapse" id="navbarNav">
      <div class="navbar-nav ms-auto align-items-center">
        <div class="nav-item position-relative me-2">
          <a class="nav-link" href="notifications.php"><i class="bi bi-bell"></i>
            <?php if($notificationCount>0):?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.6rem;"><?=$notificationCount?></span><?php endif;?>
          </a>
        </div>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"><i class="bi bi-grid-3x3-gap-fill me-1"></i>Management</a>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item" href="index.php"><i class="bi bi-speedometer2 me-2"></i>Dashboard</a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings 
              <?php if($pendingBookings>0):?><span class="badge bg-danger float-end"><?=$pendingBookings?></span><?php endif;?>
            </a></li>
            <li><a class="dropdown-item active" href="food-orders.php"><i class="bi bi-egg-fried me-2"></i>Food Orders 
              <?php if($pendingFoods>0):?><span class="badge bg-danger float-end"><?=$pendingFoods?></span><?php endif;?>
            </a></li>
            <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
            <li><a class="dropdown-item" href="extensions.php"><i class="bi bi-calendar-plus me-2"></i>Extensions 
              <?php if($pendingExtensions>0):?><span class="badge bg-warning float-end"><?=$pendingExtensions?></span><?php endif;?>
            </a></li>
            <li><a class="dropdown-item" href="room-changes.php"><i class="bi bi-arrow-left-right me-2"></i>Room Changes 
              <?php if($pendingRoomChg>0):?><span class="badge bg-warning float-end"><?=$pendingRoomChg?></span><?php endif;?>
            </a></li>
            <li><a class="dropdown-item" href="feedback.php"><i class="bi bi-chat-dots me-2"></i>Feedback 
              <?php if($pendingFeedback>0):?><span class="badge bg-warning float-end"><?=$pendingFeedback?></span><?php endif;?>
            </a></li>
            <li><a class="dropdown-item" href="messages.php"><i class="bi bi-envelope me-2"></i>Messages 
              <?php if($unreadCount>0):?><span class="badge bg-danger float-end"><?=$unreadCount?></span><?php endif;?>
            </a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="notifications.php"><i class="bi bi-bell me-2"></i>Notifications 
              <?php if($notificationCount>0):?><span class="badge bg-danger float-end"><?=$notificationCount?></span><?php endif;?>
            </a></li>
            <?php if($_SESSION['role']==='admin'):?>
              <li><hr class="dropdown-divider"></li>
              <li><a class="dropdown-item" href="../index.php"><i class="bi bi-shield-lock me-2"></i>Admin Panel</a></li>
            <?php endif;?>
            <li><hr class="dropdown-divider"></li>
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
    <div class="hero-badge"><i class="bi bi-egg-fried me-2"></i><?=$greeting?>, <?=htmlspecialchars(explode(' ',$staff['full_name'])[0])?>!</div>
    <h1 class="display-4 fw-bold">Food Orders</h1>
    <p class="lead">Manage in-room dining &amp; collect payments</p>
  </div>
</section>

<div class="container mt-4 pb-5">

  <!-- Quick Nav -->
  <div class="quick-nav" id="quickNav">
    <a href="#stats" class="quick-nav-item"><i class="bi bi-graph-up"></i> Stats</a>
    <a href="#orders-table" class="quick-nav-item"><i class="bi bi-list-columns"></i> All Orders</a>
    <a href="bookings.php" class="quick-nav-item"><i class="bi bi-calendar-check"></i> Bookings</a>
    <a href="rooms.php" class="quick-nav-item"><i class="bi bi-door-open"></i> Rooms</a>
  </div>

  <!-- Flash Message -->
  <?php if(isset($_SESSION['fo_flash'])): ?>
    <div class="alert alert-<?=$_SESSION['fo_flash']['t']?> alert-dismissible fade show" style="border-radius:16px;">
      <i class="bi bi-<?=$_SESSION['fo_flash']['t']==='success'?'check-circle':'exclamation-triangle'?>-fill me-2"></i>
      <?=htmlspecialchars($_SESSION['fo_flash']['m'])?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php unset($_SESSION['fo_flash']); ?>
  <?php endif; ?>

  <!-- Unpaid Alert -->
  <?php if(count($unpaidServed)>0):?>
  <div class="alert alert-warning d-flex align-items-center gap-2 mb-4" style="border-radius:16px;">
    <i class="bi bi-exclamation-triangle-fill fs-5"></i>
    <div><strong><?=count($unpaidServed)?> served order<?=count($unpaidServed)>1?'s':''?> still unpaid</strong> — ₱<?=number_format(array_sum(array_column(iterator_to_array((function() use($unpaidServed){foreach($unpaidServed as $o) yield $o;})()),'total_amount')),2)?> outstanding. Collect payment below.</div>
  </div>
  <?php endif;?>

  <!-- Stats Cards -->
  <div id="stats" class="row g-3 mb-4">
    <div class="col-6 col-md-3"><div class="stat-card"><i class="bi bi-hourglass-split"></i><div class="stat-value"><?=count($pending)?></div><div class="stat-label">Pending</div></div></div>
    <div class="col-6 col-md-3"><div class="stat-card"><i class="bi bi-fire"></i><div class="stat-value"><?=count($preparing)?></div><div class="stat-label">Preparing</div></div></div>
    <div class="col-6 col-md-3"><div class="stat-card"><i class="bi bi-exclamation-circle" style="color:#e74c3c!important;"></i><div class="stat-value" style="color:#e74c3c;"><?=count($unpaidServed)?></div><div class="stat-label">Served & Unpaid</div></div></div>
    <div class="col-6 col-md-3"><div class="stat-card"><i class="bi bi-cash-stack"></i><div class="stat-value" style="font-size:1.2rem;">₱<?=number_format($todayRevenue,0)?></div><div class="stat-label">Collected Today</div></div></div>
  </div>

  <!-- Quick Actions -->
  <div class="d-flex gap-2 mb-4 flex-wrap">
    <a href="index.php" class="btn btn-outline-light"><i class="bi bi-speedometer2 me-1"></i>Dashboard</a>
    <a href="bookings.php" class="btn btn-outline-light"><i class="bi bi-calendar-check me-1"></i>Bookings</a>
    <a href="rooms.php" class="btn btn-outline-light"><i class="bi bi-door-open me-1"></i>Rooms</a>
    <button class="btn btn-outline-light" onclick="window.location.reload()"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button>
  </div>

  <!-- Filter Section -->
  <div id="filters" class="filter-section mb-4">
    <div class="row g-3 align-items-center">
      <div class="col-md-4"><input type="text" class="form-control" id="searchInput" placeholder="Search guest, room, item…"></div>
      <div class="col-md-3"><select class="form-select" id="statusFilter"><option value="">All Status</option><option value="pending">Pending</option><option value="preparing">Preparing</option><option value="served">Served</option><option value="cancelled">Cancelled</option></select></div>
      <div class="col-md-3"><select class="form-select" id="payFilter"><option value="">All Payments</option><option value="paid">Paid</option><option value="pending">Unpaid</option><option value="refunded">Refunded</option></select></div>
      <div class="col-md-2"><button class="btn btn-primary w-100" onclick="applyFilters()"><i class="bi bi-funnel me-1"></i>Filter</button></div>
    </div>
  </div>

  <!-- Orders Table -->
  <div id="orders-table" class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-egg-fried"></i>All Food Orders</h5>
      <div><span class="badge bg-primary"><?=count($orders)?> orders</span></div>
    </div>
    <div class="card-body p-0">
      <?php if(empty($orders)):?>
        <div class="text-center py-5 text-muted"><i class="bi bi-egg-fried fs-1 d-block mb-3"></i>No food orders yet</div>
      <?php else:?>
      <div class="table-responsive">
        <table class="table table-hover align-middle" id="ordersTable">
          <thead>
            <tr>
              <th>ID</th><th>Guest</th><th>Room</th><th>Item</th><th>Qty</th><th>Amount</th><th>Notes</th><th>Time</th><th>Order Status</th><th>Payment</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach($orders as $o):
              $pstat = $o['payment_status'] ?? 'pending';
              $isUnpaidServed = $o['order_status']==='served' && $pstat!=='paid';
            ?>
            <tr class="<?=$isUnpaidServed?'unpaid-alert-row':''?>">
              <td><strong>#<?=$o['id']?></strong></td>
              <td><strong><?=htmlspecialchars($o['guest_name'])?></strong></td>
              <td><?php if(!empty($o['room_number'])):?><span class="room-badge"><?=htmlspecialchars($o['room_number'])?></span><?php else:?>—<?php endif;?></td>
              <td><strong><?=htmlspecialchars($o['food_name'])?></strong></td>
              <td><span class="badge bg-secondary">×<?=$o['quantity']?></span></td>
              <td class="fw-bold text-primary">₱<?=number_format($o['total_amount'],2)?></td>
              <td><small class="text-muted"><?=$o['special_instructions']?htmlspecialchars(mb_strimwidth($o['special_instructions'],0,35,'…')):'—'?></small></td>
              <td><small class="text-muted"><?=date('M d, h:i A',strtotime($o['order_date']))?><?php if(!empty($o['served_at'])):?><br><span class="text-success" style="font-size:.7rem;"><i class="bi bi-check me-1"></i>Served <?=date('h:i A',strtotime($o['served_at']))?></span><?php endif;?></small></td>

              <!-- Order status dropdown -->
              <td>
                <form method="POST">
                  <input type="hidden" name="order_id" value="<?=$o['id']?>">
                  <input type="hidden" name="update_order_status" value="1">
                  <select name="order_status" class="status-sel" onchange="this.form.submit()" style="background:<?=
                    $o['order_status']==='pending'?'#f39c12':($o['order_status']==='preparing'?'#3498db':($o['order_status']==='served'?'#27ae60':'#e74c3c'));?>;color:#fff;">
                    <option value="pending"   <?=$o['order_status']==='pending'  ?'selected':''?> style="background:#f39c12;">Pending</option>
                    <option value="preparing" <?=$o['order_status']==='preparing'?'selected':''?> style="background:#3498db;">Preparing</option>
                    <option value="served"    <?=$o['order_status']==='served'   ?'selected':''?> style="background:#27ae60;">Served</option>
                    <option value="cancelled" <?=$o['order_status']==='cancelled'?'selected':''?> style="background:#e74c3c;">Cancelled</option>
                  </select>
                </form>
                <span class="order-status-badge osb-<?=$o['order_status']?> mt-1"><?=ucfirst($o['order_status'])?></span>
              </td>

              <!-- Payment column -->
              <td>
                <span class="pay-badge pb-<?=$pstat?>"><?=ucfirst($pstat)?></span>
                <?php if(!empty($o['payment_method'])):?><span class="badge bg-light text-dark ms-1" style="font-size:.62rem;"><?=ucfirst($o['payment_method'])?></span><?php endif;?>
                <?php if(!empty($o['paid_at'])):?><br><small class="text-muted"><?=date('M d',strtotime($o['paid_at']))?></small><?php endif;?>
                <?php if($isUnpaidServed):?><br><small class="text-danger fw-bold"><i class="bi bi-exclamation-circle me-1"></i>Collect payment!</small><?php endif;?>

                <!-- Quick pay buttons -->
                <div class="pay-quick mt-1">
                  <?php foreach(['paid'=>'✓ Paid','pending'=>'Unpaid','refunded'=>'Refund'] as $ps=>$lbl):?>
                    <?php if($pstat!==$ps):?>
                      <form method="POST" style="display:inline;">
                        <input type="hidden" name="order_id" value="<?=$o['id']?>">
                        <input type="hidden" name="update_food_payment" value="1">
                        <input type="hidden" name="payment_status" value="<?=$ps?>">
                        <input type="hidden" name="payment_method" value="<?=htmlspecialchars($o['payment_method']??'cash')?>">
                        <button type="submit" class="pay-btn <?=$ps?>" onclick="return confirm('Mark as <?=$lbl?>?')"><?=$lbl?></button>
                      </form>
                    <?php endif;?>
                  <?php endforeach;?>
                </div>

                <!-- Full edit -->
                <button class="act-btn mt-1" style="background:rgba(0,0,0,.08);color:#333;font-size:.63rem;" onclick="openPayModal(<?=$o['id']?>,'<?=$pstat?>','<?=htmlspecialchars($o['payment_method']??'cash')?>','<?=number_format($o['total_amount'],2)?>','<?=htmlspecialchars($o['guest_name'])?>')"><i class="bi bi-pencil me-1"></i>Edit</button>
              </td>
            </tr>
            <?php endforeach;?>
          </tbody>
        </table>
      </div>
      <?php endif;?>
      <div class="card-footer d-flex justify-content-between align-items-center">
        <a href="index.php" class="btn btn-outline-primary btn-sm"><i class="bi bi-arrow-left me-1"></i>Back to Dashboard</a>
        <div><strong class="text-primary">Today collected: ₱<?=number_format($todayRevenue,2)?></strong> &nbsp;·&nbsp; <span class="text-muted">Pending: ₱<?=number_format($todayPending,2)?></span></div>
      </div>
    </div>
  </div>

  <!-- Developer Credit -->
  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i>
    by <strong>Klyde M Castro</strong> · <?=date('Y')?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<!-- Edit Payment Modal -->
<div class="modal fade" id="payModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header grad-info"><h5 class="modal-title text-white"><i class="bi bi-cash-stack me-2"></i>Update Payment</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <form method="POST">
    <input type="hidden" name="order_id" id="pay_oid">
    <input type="hidden" name="update_food_payment" value="1">
    <div class="modal-body">
      <p>Payment for <strong id="pay_guest"></strong> — Total: <strong class="text-primary" id="pay_total"></strong></p>
      <div class="mb-3">
        <label class="form-label fw-bold">Payment Status</label>
        <div class="d-flex flex-wrap gap-2">
          <?php foreach(['pending'=>['#f39c12','Unpaid'],'paid'=>['#27ae60','✓ Paid'],'refunded'=>['#3498db','Refunded'],'failed'=>['#e74c3c','Failed']] as $ps=>[$col,$lbl]):?>
            <label style="cursor:pointer;">
              <input type="radio" name="payment_status" value="<?=$ps?>" style="display:none;" onchange="highlightPay(this)">
              <span class="pay-btn <?=$ps?> pay-radio-lbl" id="fo_radio_<?=$ps?>" style="padding:.3rem 1rem;font-size:.8rem;"><?=$lbl?></span>
            </label>
          <?php endforeach;?>
        </div>
      </div>
      <div class="mb-3">
        <label class="form-label fw-bold">Payment Method</label>
        <select name="payment_method" id="pay_meth" class="form-select">
          <option value="cash">Cash</option>
          <option value="gcash">GCash</option>
          <option value="bank_transfer">Bank Transfer</option>
        </select>
      </div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i>Save</button></div>
  </form>
</div></div></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function openPayModal(oid,pstatus,pmethod,total,guest){
    document.getElementById('pay_oid').value=oid;
    document.getElementById('pay_guest').textContent=guest;
    document.getElementById('pay_total').textContent='₱'+total;
    document.getElementById('pay_meth').value=pmethod||'cash';
    document.querySelectorAll('[name="payment_status"]').forEach(r=>{r.checked=r.value===pstatus;});
    highlightPayAll(pstatus);
    new bootstrap.Modal(document.getElementById('payModal')).show();
}
function highlightPay(el){highlightPayAll(el.value);}
function highlightPayAll(val){document.querySelectorAll('.pay-radio-lbl').forEach(b=>{b.style.opacity=b.id==='fo_radio_'+val?'1':'0.35';b.style.transform=b.id==='fo_radio_'+val?'scale(1.08)':'scale(1)';});}
function applyFilters(){
    const s=document.getElementById('searchInput').value.toLowerCase(),
          st=document.getElementById('statusFilter').value.toLowerCase(),
          pm=document.getElementById('payFilter').value.toLowerCase();
    document.querySelectorAll('#ordersTable tbody tr').forEach(r=>{
        let show=true;
        if(s&&!r.textContent.toLowerCase().includes(s))show=false;
        if(show&&st&&!r.cells[8]?.textContent.toLowerCase().includes(st))show=false;
        if(show&&pm&&!r.cells[9]?.textContent.toLowerCase().includes(pm))show=false;
        r.style.display=show?'':'none';
    });
}
document.getElementById('searchInput').addEventListener('keyup',applyFilters);
document.getElementById('statusFilter').addEventListener('change',applyFilters);
document.getElementById('payFilter').addEventListener('change',applyFilters);

// Draggable quick-nav
const qn=document.getElementById('quickNav');let drag=false,sx,sy,il,it;if(qn){qn.addEventListener('mousedown',e=>{if(e.target.tagName==='A')return;drag=true;qn.classList.add('dragging');sx=e.clientX;sy=e.clientY;const r=qn.getBoundingClientRect();il=r.left;it=r.top;e.preventDefault();});document.addEventListener('mousemove',e=>{if(!drag)return;const vw=window.innerWidth,vh=window.innerHeight,r=qn.getBoundingClientRect();qn.style.position='fixed';qn.style.left=Math.max(10,Math.min(vw-r.width-10,il+e.clientX-sx))+'px';qn.style.top=Math.max(10,Math.min(vh-r.height-10,it+e.clientY-sy))+'px';e.preventDefault();});document.addEventListener('mouseup',()=>{drag=false;qn.classList.remove('dragging');});qn.addEventListener('dblclick',()=>{qn.style.position='';qn.style.left='';qn.style.top='';});qn.querySelectorAll('.quick-nav-item').forEach(a=>{a.addEventListener('click',e=>{const t=document.querySelector(a.getAttribute('href'));if(t){e.preventDefault();t.scrollIntoView({behavior:'smooth'});}});});}

setTimeout(()=>document.querySelectorAll('.alert').forEach(el=>bootstrap.Alert.getOrCreateInstance(el).close()),8000);
</script>
</body>
</html>