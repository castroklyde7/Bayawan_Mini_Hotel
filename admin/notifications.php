<?php
require_once '../config.php';
require_once 'functions.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../login.php");
    exit;
}

$admin_id = $_SESSION['user_id'];

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$admin_id]);
$admin = $stmt->fetch();

// ── Actions ───────────────────────────────────────────────────────
if (isset($_GET['mark_read']) && is_numeric($_GET['mark_read'])) {
    $pdo->prepare("UPDATE notifications SET is_read=1, read_at=NOW() WHERE id=? AND user_id=?")->execute([(int)$_GET['mark_read'], $admin_id]);
    header("Location: notifications.php?filter=".($_GET['filter']??'all')); exit;
}
if (isset($_GET['mark_all_read'])) {
    $pdo->prepare("UPDATE notifications SET is_read=1, read_at=NOW() WHERE user_id=? AND is_read=0")->execute([$admin_id]);
    header("Location: notifications.php?filter=".($_GET['filter']??'all')); exit;
}
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $pdo->prepare("DELETE FROM notifications WHERE id=? AND user_id=?")->execute([(int)$_GET['delete'], $admin_id]);
    header("Location: notifications.php?filter=".($_GET['filter']??'all')); exit;
}
if (isset($_GET['clear_all'])) {
    $pdo->prepare("DELETE FROM notifications WHERE user_id=?")->execute([$admin_id]);
    header("Location: notifications.php"); exit;
}

// ── Pagination + filter ───────────────────────────────────────────
$filter = $_GET['filter'] ?? 'all';
$page   = max(1, (int)($_GET['page'] ?? 1));
$limit  = 20;
$offset = ($page - 1) * $limit;

$whereParts = ["user_id = ?"];
$params     = [$admin_id];
if ($filter === 'unread') {
    $whereParts[] = "is_read = 0";
} elseif ($filter !== 'all') {
    $whereParts[] = "type = ?";
    $params[]     = $filter;
}
$where = implode(' AND ', $whereParts);

$totalNotifications = (int)$pdo->prepare("SELECT COUNT(*) FROM notifications WHERE $where")->execute($params) ?
    $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE $where")->execute($params) ?? 0 : 0;
// Re-execute properly
$cntStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE $where");
$cntStmt->execute($params);
$totalNotifications = (int)$cntStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalNotifications / $limit));

$listStmt = $pdo->prepare("SELECT * FROM notifications WHERE $where ORDER BY is_read ASC, created_at DESC LIMIT ? OFFSET ?");
$listStmt->execute(array_merge($params, [$limit, $offset]));
$notifications = $listStmt->fetchAll();

// ── Counts ────────────────────────────────────────────────────────
$totalCount  = (int)$pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=?")->execute([$admin_id]) ? 0 : 0;
$tcS = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=?"); $tcS->execute([$admin_id]); $totalCount = (int)$tcS->fetchColumn();
$ucS = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0"); $ucS->execute([$admin_id]); $unreadCount = (int)$ucS->fetchColumn();

$typeCounts = [];
foreach (['booking','payment','food','review','system','check_in','check_out','message'] as $t) {
    $ts = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=? AND type=?");
    $ts->execute([$admin_id, $t]);
    $typeCounts[$t] = (int)$ts->fetchColumn();
}

$msgS = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id=? AND is_read=0"); $msgS->execute([$admin_id]); $unreadMessages = (int)$msgS->fetchColumn();
$pendingBookings = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status='pending'")->fetchColumn();
$pendingFood     = (int)$pdo->query("SELECT COUNT(*) FROM food_orders WHERE order_status='pending'")->fetchColumn();
$pendingPayments = (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE payment_status='pending'")->fetchColumn();
$pendingReviews  = (int)$pdo->query("SELECT COUNT(*) FROM reviews WHERE is_approved=0")->fetchColumn();

$hour = (int)date('H');
$greeting = $hour < 12 ? 'Good Morning' : ($hour < 17 ? 'Good Afternoon' : 'Good Evening');

// Helper: icon per type
function notifIcon(string $type): string {
    return match($type) {
        'booking'   => 'calendar-check',
        'payment'   => 'cash-stack',
        'food'      => 'egg-fried',
        'message'   => 'envelope',
        'review'    => 'star',
        'check_in'  => 'box-arrow-in-right',
        'check_out' => 'box-arrow-right',
        default     => 'bell',
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Notification Center - Bayawan Mini Hotel Admin</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root {
      --primary:#e67e22; --primary-dark:#d35400; --primary-light:#f39c12;
      --secondary:#2c3e50; --secondary-dark:#1a252f; --secondary-light:#34495e;
      --success:#27ae60; --danger:#e74c3c; --warning:#f39c12; --info:#3498db;
    }
    body { background:linear-gradient(135deg,rgba(0,0,0,.7),rgba(0,0,0,.5)),url('../pics/new.jpg') center/cover no-repeat fixed; min-height:100vh; font-family:'Inter',sans-serif; color:#343a40; }

    /* ── Navbar ── */
    .navbar { position:relative; z-index:1060; }
    .dropdown-menu { background:rgba(26,37,47,.96); backdrop-filter:blur(10px); border:1px solid rgba(255,255,255,.1); border-radius:16px; padding:.8rem; margin-top:.5rem; z-index:1080!important; box-shadow:0 20px 40px rgba(0,0,0,.3); }
    .dropdown-item { color:rgba(255,255,255,.85); padding:.7rem 1.2rem; border-radius:12px; transition:all .3s; font-weight:500; }
    .dropdown-item:hover { background:rgba(230,126,34,.15); color:#fff; transform:translateX(5px); }
    .dropdown-item i { color:var(--primary); width:1.5rem; }
    .dropdown-divider { border-top:1px solid rgba(255,255,255,.1); margin:.5rem 0; }

    /* ── Hero ── */
    .hero { position:relative; min-height:22vh; display:flex; align-items:center; justify-content:center; text-align:center; color:#fff; margin-bottom:1rem; z-index:1; }
    .hero::before { content:""; position:absolute; inset:0; background:linear-gradient(to bottom,rgba(0,0,0,.3),rgba(0,0,0,.5)); pointer-events:none; }
    .hero-content { position:relative; z-index:2; max-width:800px; padding:2rem; }
    .hero h1 { font-size:2.8rem; font-weight:800; text-shadow:2px 2px 20px rgba(0,0,0,.3); }
    .hero .lead { font-size:1.1rem; opacity:.9; font-weight:300; }
    .hero-badge { background:rgba(230,126,34,.2); backdrop-filter:blur(10px); padding:.5rem 1.5rem; border-radius:50px; display:inline-block; margin-bottom:1rem; border:1px solid rgba(255,255,255,.15); font-weight:500; }

    /* ── Quick nav ── */
    .quick-nav { background:rgba(20,30,40,.95)!important; backdrop-filter:blur(10px); border-radius:60px; padding:.6rem; margin:1.5rem auto 2rem; max-width:1000px; display:flex; justify-content:center; flex-wrap:wrap; gap:.4rem; border:1px solid rgba(255,255,255,.25); position:sticky; top:10px; z-index:1050; cursor:move; user-select:none; box-shadow:0 10px 30px rgba(0,0,0,.5); }
    .quick-nav-item { color:#fff; padding:.7rem 1.8rem; border-radius:50px; text-decoration:none; font-weight:700; font-size:.95rem; display:inline-flex; align-items:center; gap:8px; transition:all .3s; }
    .quick-nav-item i { color:var(--primary); font-size:1.1rem; }
    .quick-nav-item:hover { background:var(--primary); color:#fff; transform:translateY(-2px); }
    .quick-nav-item:hover i { color:#fff; }

    /* ── Stat cards (glass style matching index.php) ── */
    .stat-card { background:rgba(255,255,255,.95); backdrop-filter:blur(10px); border-radius:24px; padding:2rem 1.5rem; text-align:center; transition:all .3s; border-bottom:4px solid var(--primary); height:100%; box-shadow:0 15px 30px rgba(0,0,0,.1); }
    .stat-card:hover { transform:translateY(-8px); box-shadow:0 25px 50px rgba(230,126,34,.2); }
    .stat-icon { font-size:3rem; color:var(--primary); margin-bottom:1rem; }
    .stat-value { font-size:2.5rem; font-weight:800; color:var(--primary); line-height:1.2; }
    .stat-label { color:#495057; font-weight:600; margin-top:.5rem; font-size:1rem; text-transform:uppercase; letter-spacing:.5px; }
    .stat-card small { color:#adb5bd; font-size:.85rem; }

    /* ── Main card ── */
    .card { background:rgba(255,255,255,.95); backdrop-filter:blur(10px); border:none; border-radius:24px; box-shadow:0 20px 40px rgba(0,0,0,.2); overflow:hidden; transition:all .3s cubic-bezier(.4,0,.2,1); margin-bottom:1.5rem; }
    .card:hover { transform:translateY(-3px); box-shadow:0 30px 60px rgba(230,126,34,.2); }
    .card-header { background:linear-gradient(135deg,var(--secondary),var(--secondary-light)); color:#fff; font-weight:600; padding:1.2rem 1.5rem; border-bottom:3px solid var(--primary); }
    .card-header h5 { margin:0; display:flex; align-items:center; gap:10px; font-weight:700; }
    .card-header i { color:var(--primary); }
    .card-body { padding:1.5rem; }

    /* ── Filter tabs ── */
    .filter-tabs { display:flex; gap:.5rem; flex-wrap:wrap; margin-bottom:1.8rem; }
    .filter-tab { padding:.5rem 1.2rem; border-radius:50px; background:rgba(255,255,255,.7); color:#495057; text-decoration:none; font-weight:600; font-size:.85rem; transition:all .3s; border:1px solid rgba(0,0,0,.08); display:inline-flex; align-items:center; gap:.4rem; }
    .filter-tab:hover, .filter-tab.active { background:var(--primary); color:#fff; border-color:var(--primary); transform:translateY(-2px); box-shadow:0 5px 15px rgba(230,126,34,.3); }
    .filter-tab i { font-size:.9rem; }

    /* ── Notification items ── */
    .notification-item { display:flex; align-items:flex-start; gap:1rem; padding:1.3rem 1.5rem; border-radius:16px; border-left:4px solid transparent; transition:all .3s; box-shadow:0 3px 10px rgba(0,0,0,.06); margin-bottom:.8rem; }
    .notification-item:hover { transform:translateX(6px); box-shadow:0 8px 20px rgba(0,0,0,.12); }
    .notification-item.unread { background:rgba(230,126,34,.07); border-left-color:var(--primary); }
    .notification-item.unread:hover { background:rgba(230,126,34,.12); }
    .notification-item.read { background:rgba(255,255,255,.6); border-left-color:#dee2e6; opacity:.85; }
    .notification-item.read:hover { opacity:1; }

    /* ── Notification icon circles ── */
    .notif-icon { width:50px; height:50px; border-radius:50%; display:flex; align-items:center; justify-content:center; font-size:1.4rem; flex-shrink:0; }
    .notif-icon.booking   { background:rgba(52,152,219,.15);  color:#3498db; }
    .notif-icon.payment   { background:rgba(39,174,96,.15);   color:#27ae60; }
    .notif-icon.food      { background:rgba(230,126,34,.15);  color:var(--primary); }
    .notif-icon.message   { background:rgba(155,89,182,.15);  color:#9b59b6; }
    .notif-icon.review    { background:rgba(241,196,15,.15);  color:#e6ac00; }
    .notif-icon.check_in  { background:rgba(39,174,96,.15);   color:#27ae60; }
    .notif-icon.check_out { background:rgba(231,76,60,.15);   color:#e74c3c; }
    .notif-icon.system    { background:rgba(44,62,80,.15);    color:#34495e; }

    /* ── Type badges ── */
    .type-badge { display:inline-flex; align-items:center; gap:.3rem; padding:.2rem .8rem; border-radius:50px; font-size:.7rem; font-weight:700; text-transform:uppercase; letter-spacing:.5px; }
    .type-badge.booking   { background:rgba(52,152,219,.12);  color:#2980b9;  border:1px solid rgba(52,152,219,.25); }
    .type-badge.payment   { background:rgba(39,174,96,.12);   color:#229954;  border:1px solid rgba(39,174,96,.25); }
    .type-badge.food      { background:rgba(230,126,34,.12);  color:#c87722;  border:1px solid rgba(230,126,34,.25); }
    .type-badge.review    { background:rgba(243,156,18,.12);  color:#b7770d;  border:1px solid rgba(243,156,18,.25); }
    .type-badge.message   { background:rgba(155,89,182,.12);  color:#7d3c98;  border:1px solid rgba(155,89,182,.25); }
    .type-badge.check_in  { background:rgba(39,174,96,.12);   color:#229954;  border:1px solid rgba(39,174,96,.25); }
    .type-badge.check_out { background:rgba(231,76,60,.12);   color:#cb4335;  border:1px solid rgba(231,76,60,.25); }
    .type-badge.system    { background:rgba(44,62,80,.12);    color:#2c3e50;  border:1px solid rgba(44,62,80,.25); }

    /* ── Notification content ── */
    .notif-title { font-weight:700; font-size:1rem; color:#1a252f; margin-bottom:.25rem; }
    .notif-message { color:#495057; font-size:.9rem; margin-bottom:.5rem; line-height:1.5; }
    .notif-meta { display:flex; flex-wrap:wrap; gap:1rem; font-size:.78rem; color:#adb5bd; }
    .notif-meta i { margin-right:.25rem; }

    /* ── Action buttons ── */
    .notif-actions { display:flex; gap:.4rem; flex-shrink:0; align-items:flex-start; padding-top:.2rem; }
    .notif-btn { width:34px; height:34px; border-radius:50%; display:flex; align-items:center; justify-content:center; border:1px solid #dee2e6; background:#fff; color:#6c757d; transition:all .25s; text-decoration:none; font-size:.85rem; }
    .notif-btn:hover { transform:translateY(-3px); box-shadow:0 5px 12px rgba(0,0,0,.15); }
    .notif-btn.go-link:hover { background:var(--info); color:#fff; border-color:var(--info); }
    .notif-btn.mark-read:hover { background:var(--success); color:#fff; border-color:var(--success); }
    .notif-btn.del:hover { background:var(--danger); color:#fff; border-color:var(--danger); }

    /* ── Quick action buttons ── */
    .quick-action-btn { background:rgba(255,255,255,.95); backdrop-filter:blur(10px); border:2px solid transparent; border-radius:20px; padding:1.5rem 1rem; text-align:center; transition:all .3s; text-decoration:none; color:#343a40; display:block; box-shadow:0 10px 20px rgba(0,0,0,.1); height:100%; }
    .quick-action-btn:hover { transform:translateY(-8px); border-color:var(--primary); box-shadow:0 20px 40px rgba(230,126,34,.2); color:#343a40; }
    .quick-action-btn i { font-size:2.5rem; color:var(--primary); margin-bottom:1rem; display:block; }
    .quick-action-btn h6 { font-weight:700; margin-bottom:.3rem; }
    .quick-action-btn small { color:#6c757d; font-size:.8rem; }

    /* ── Pagination ── */
    .page-link { border-radius:50px!important; margin:0 .2rem; border:1px solid #dee2e6; color:#495057; font-weight:600; }
    .page-link:hover { background:var(--primary); color:#fff; border-color:var(--primary); }
    .page-item.active .page-link { background:var(--primary); border-color:var(--primary); }

    /* ── Empty state ── */
    .empty-state { text-align:center; padding:4rem 2rem; }
    .empty-state i { font-size:4rem; color:#ced4da; margin-bottom:1rem; display:block; }
    .empty-state h5 { color:#6c757d; margin-bottom:.5rem; }
    .empty-state p { color:#adb5bd; }

    /* ── Badges ── */
    .badge { padding:.4rem .9rem; border-radius:50px; font-weight:600; font-size:.75rem; }
    .badge.bg-danger { background:linear-gradient(135deg,#e74c3c,#c0392b)!important; }
    .badge.bg-warning { background:linear-gradient(135deg,#f39c12,#e67e22)!important; }
    .badge.bg-success { background:linear-gradient(135deg,#27ae60,#2ecc71)!important; }

    /* ── Buttons ── */
    .btn { border-radius:50px; font-weight:600; padding:.6rem 1.5rem; transition:all .3s; }
    .btn-primary { background:linear-gradient(135deg,var(--primary),var(--primary-dark)); border:none; box-shadow:0 8px 20px rgba(230,126,34,.3); }
    .btn-primary:hover { transform:translateY(-3px); box-shadow:0 15px 30px rgba(230,126,34,.4); }
    .btn-outline-light { border:2px solid rgba(255,255,255,.4); color:#fff; }
    .btn-outline-light:hover { background:#fff; color:var(--secondary-dark); }
    .btn-outline-danger { border:2px solid var(--danger); color:var(--danger); }
    .btn-outline-danger:hover { background:var(--danger); color:#fff; }
    .btn-sm { padding:.35rem .9rem; font-size:.8rem; }

    /* ── New badge pulse ── */
    .badge-new { background:linear-gradient(135deg,var(--primary),var(--primary-dark)); color:#fff; animation:newpulse 2s ease infinite; }
    @keyframes newpulse { 0%,100%{box-shadow:0 0 0 0 rgba(230,126,34,.4)} 50%{box-shadow:0 0 0 6px rgba(230,126,34,0)} }

    /* ── Developer credit ── */
    .developer-credit { text-align:center; margin:4rem auto 2rem; color:rgba(255,255,255,.6); font-size:.9rem; padding-top:1.5rem; border-top:1px solid rgba(255,255,255,.1); max-width:800px; }
    .developer-credit i.bi-heart-fill { color:#e74c3c; animation:heartbeat 1.5s ease infinite; }
    .developer-credit strong { color:var(--primary); }
    @keyframes heartbeat { 0%,100%{transform:scale(1)}25%{transform:scale(1.1)}35%{transform:scale(1.15)}45%{transform:scale(1.1)} }

    #stats,#type-stats,#notifications,#quick-actions { scroll-margin-top:90px; }

    @media(max-width:768px) {
      .hero h1 { font-size:2rem; }
      .notification-item { flex-direction:column; }
      .notif-actions { align-self:flex-end; }
      .stat-card { padding:1.2rem; }
      .stat-value { font-size:2rem; }
      .quick-nav-item { padding:.5rem 1rem; font-size:.85rem; }
    }
  </style>
</head>
<body>

<!-- ── Navbar ── -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand fw-bold" href="index.php"><i class="bi bi-building me-2"></i>BAYAWAN HOTEL ADMIN</a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav"><span class="navbar-toggler-icon"></span></button>
    <div class="collapse navbar-collapse" id="navbarNav">
      <div class="navbar-nav ms-auto">
        <div class="nav-item position-relative me-2">
          <a class="nav-link active" href="notifications.php"><i class="bi bi-bell-fill"></i>
            <?php if($unreadCount>0):?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.6rem;"><?=$unreadCount?></span><?php endif;?>
          </a>
        </div>
        <a class="nav-link" href="index.php"><i class="bi bi-speedometer2 me-1"></i>Dashboard</a>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"><i class="bi bi-grid-3x3-gap-fill me-1"></i>Management</a>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item" href="messages.php"><i class="bi bi-envelope me-2"></i>Messages <?php if($unreadMessages>0):?><span class="badge bg-danger float-end"><?=$unreadMessages?></span><?php endif;?></a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
            <li><a class="dropdown-item" href="bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings</a></li>
            <li><a class="dropdown-item" href="food-orders.php"><i class="bi bi-egg-fried me-2"></i>Food Orders</a></li>
            <li><a class="dropdown-item" href="payments.php"><i class="bi bi-cash-stack me-2"></i>Payments</a></li>
            <li><a class="dropdown-item" href="reviews.php"><i class="bi bi-star me-2"></i>Reviews <?php if($pendingReviews>0):?><span class="badge bg-warning float-end"><?=$pendingReviews?></span><?php endif;?></a></li>
            <li><a class="dropdown-item" href="reports.php"><i class="bi bi-graph-up me-2"></i>Reports</a></li>
          </ul>
        </div>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"><i class="bi bi-person-circle me-1"></i>Admin</a>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item" href="profile.php"><i class="bi bi-person me-2"></i>Profile</a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item text-danger" href="../logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
          </ul>
        </div>
      </div>
    </div>
  </div>
</nav>

<!-- ── Hero ── -->
<section class="hero">
  <div class="hero-content">
    <div class="hero-badge"><i class="bi bi-bell-fill me-2"></i><?=$greeting?>, Admin <?=htmlspecialchars(explode(' ',$admin['full_name'])[0])?>!</div>
    <h1 class="display-4 fw-bold">Notification Center</h1>
    <p class="lead">Stay updated with all hotel activities and alerts</p>
  </div>
</section>

<div class="container mt-4 pb-5">

  <!-- ── Quick nav ── -->
  <div class="quick-nav" id="quickNav">
    <a href="#stats"         class="quick-nav-item"><i class="bi bi-graph-up"></i> Overview</a>
    <a href="#type-stats"    class="quick-nav-item"><i class="bi bi-pie-chart"></i> By Type</a>
    <a href="#notifications" class="quick-nav-item"><i class="bi bi-list-ul"></i> Notifications
      <?php if($unreadCount>0):?><span class="badge bg-warning ms-1"><?=$unreadCount?></span><?php endif;?>
    </a>
    <a href="#quick-actions" class="quick-nav-item"><i class="bi bi-lightning-charge"></i> Quick Actions</a>
  </div>

  <!-- ── Overview stat cards ── -->
  <div id="stats" class="row g-4 mb-5">
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-bell"></i></div>
        <div class="stat-value"><?=$totalCount?></div>
        <div class="stat-label">Total</div>
        <small>All notifications</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-envelope-open"></i></div>
        <div class="stat-value"><?=$unreadCount?></div>
        <div class="stat-label">Unread</div>
        <small>Need attention</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-clock-history"></i></div>
        <div class="stat-value"><?=$pendingBookings?></div>
        <div class="stat-label">Pending Bookings</div>
        <small>Awaiting confirmation</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-exclamation-circle"></i></div>
        <div class="stat-value"><?=$pendingBookings+$pendingFood+$pendingPayments+$pendingReviews?></div>
        <div class="stat-label">Total Pending</div>
        <small>Actions required</small>
      </div>
    </div>
  </div>

  <!-- ── By-type stat cards ── -->
  <div id="type-stats" class="row g-4 mb-5">
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-calendar-check"></i></div>
        <div class="stat-value"><?=$typeCounts['booking']??0?></div>
        <div class="stat-label">Booking Alerts</div>
        <small><?=$pendingBookings?> pending</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-cash-stack"></i></div>
        <div class="stat-value"><?=$typeCounts['payment']??0?></div>
        <div class="stat-label">Payment Alerts</div>
        <small><?=$pendingPayments?> pending</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-egg-fried"></i></div>
        <div class="stat-value"><?=$typeCounts['food']??0?></div>
        <div class="stat-label">Food Order Alerts</div>
        <small><?=$pendingFood?> pending</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-star"></i></div>
        <div class="stat-value"><?=$typeCounts['review']??0?></div>
        <div class="stat-label">Review Alerts</div>
        <small><?=$pendingReviews?> pending</small>
      </div>
    </div>
  </div>

  <!-- ── Notifications card ── -->
  <div id="notifications" class="card">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
      <h5><i class="bi bi-bell-fill me-2"></i>
        All Notifications
        <?php if($unreadCount>0):?><span class="badge badge-new ms-2"><?=$unreadCount?> New</span><?php endif;?>
      </h5>
      <div class="d-flex gap-2 flex-wrap">
        <?php if($unreadCount>0):?>
          <a href="?mark_all_read=1&filter=<?=$filter?>" class="btn btn-sm btn-outline-light" onclick="return confirm('Mark all as read?')">
            <i class="bi bi-check-all me-1"></i>Mark All Read
          </a>
        <?php endif;?>
        <?php if($totalCount>0):?>
          <a href="?clear_all=1&filter=<?=$filter?>" class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete ALL notifications? This cannot be undone.')">
            <i class="bi bi-trash me-1"></i>Clear All
          </a>
        <?php endif;?>
      </div>
    </div>
    <div class="card-body">

      <!-- Filter tabs -->
      <div class="filter-tabs">
        <a href="?filter=all"       class="filter-tab <?=$filter==='all'      ?'active':''?>"><i class="bi bi-bell"></i>All <span class="ms-1">(<?=$totalCount?>)</span></a>
        <a href="?filter=unread"    class="filter-tab <?=$filter==='unread'   ?'active':''?>"><i class="bi bi-envelope"></i>Unread <span class="ms-1">(<?=$unreadCount?>)</span></a>
        <a href="?filter=booking"   class="filter-tab <?=$filter==='booking'  ?'active':''?>"><i class="bi bi-calendar-check"></i>Bookings <span class="ms-1">(<?=$typeCounts['booking']??0?>)</span></a>
        <a href="?filter=payment"   class="filter-tab <?=$filter==='payment'  ?'active':''?>"><i class="bi bi-cash-stack"></i>Payments <span class="ms-1">(<?=$typeCounts['payment']??0?>)</span></a>
        <a href="?filter=food"      class="filter-tab <?=$filter==='food'     ?'active':''?>"><i class="bi bi-egg-fried"></i>Food <span class="ms-1">(<?=$typeCounts['food']??0?>)</span></a>
        <a href="?filter=review"    class="filter-tab <?=$filter==='review'   ?'active':''?>"><i class="bi bi-star"></i>Reviews <span class="ms-1">(<?=$typeCounts['review']??0?>)</span></a>
        <a href="?filter=check_in"  class="filter-tab <?=$filter==='check_in' ?'active':''?>"><i class="bi bi-box-arrow-in-right"></i>Check-ins <span class="ms-1">(<?=$typeCounts['check_in']??0?>)</span></a>
        <a href="?filter=check_out" class="filter-tab <?=$filter==='check_out'?'active':''?>"><i class="bi bi-box-arrow-right"></i>Check-outs <span class="ms-1">(<?=$typeCounts['check_out']??0?>)</span></a>
        <a href="?filter=message"   class="filter-tab <?=$filter==='message'  ?'active':''?>"><i class="bi bi-envelope"></i>Messages <span class="ms-1">(<?=$typeCounts['message']??0?>)</span></a>
      </div>

      <!-- List -->
      <?php if(empty($notifications)): ?>
        <div class="empty-state">
          <i class="bi bi-bell-slash"></i>
          <h5>No notifications here</h5>
          <p>Nothing in this category right now. Check back later!</p>
          <a href="?filter=all" class="btn btn-primary mt-2"><i class="bi bi-arrow-left me-2"></i>View All</a>
        </div>
      <?php else: ?>
        <?php foreach($notifications as $n):
          $isUnread = (int)$n['is_read'] === 0;
          $type     = $n['type'] ?? 'system';
          $ago      = timeAgo($n['created_at']);
        ?>
        <div class="notification-item <?=$isUnread?'unread':'read'?>">
          <!-- Icon -->
          <div class="notif-icon <?=$type?>">
            <i class="bi bi-<?=notifIcon($type)?>"></i>
          </div>

          <!-- Content -->
          <div class="flex-grow-1 min-w-0">
            <div class="d-flex align-items-center gap-2 flex-wrap mb-1">
              <span class="type-badge <?=$type?>"><i class="bi bi-<?=notifIcon($type)?>"></i><?=ucfirst(str_replace('_',' ',$type))?></span>
              <?php if($isUnread):?><span class="badge badge-new" style="font-size:.65rem;padding:.25rem .6rem;">New</span><?php endif;?>
            </div>
            <div class="notif-title"><?=htmlspecialchars($n['title'])?></div>
            <div class="notif-message"><?=htmlspecialchars($n['message'])?></div>
            <div class="notif-meta">
              <span><i class="bi bi-clock"></i><?=$ago?></span>
              <span><i class="bi bi-calendar3"></i><?=date('M d, Y · g:i A', strtotime($n['created_at']))?></span>
              <?php if($n['link']):?><span><i class="bi bi-link-45deg"></i><?=htmlspecialchars(basename($n['link']))?></span><?php endif;?>
            </div>
          </div>

          <!-- Actions -->
          <div class="notif-actions">
            <?php if($n['link']): $lnk = str_starts_with($n['link'],'http') ? $n['link'] : '../'.$n['link']; ?>
              <a href="<?=htmlspecialchars($lnk)?>" class="notif-btn go-link" title="Go to page" target="_blank"><i class="bi bi-arrow-up-right-square"></i></a>
            <?php endif;?>
            <?php if($isUnread):?>
              <a href="?mark_read=<?=(int)$n['id']?>&filter=<?=$filter?>" class="notif-btn mark-read" title="Mark as read"><i class="bi bi-check-lg"></i></a>
            <?php endif;?>
            <a href="?delete=<?=(int)$n['id']?>&filter=<?=$filter?>" class="notif-btn del" title="Delete" onclick="return confirm('Delete this notification?')"><i class="bi bi-x-lg"></i></a>
          </div>
        </div>
        <?php endforeach;?>

        <!-- Pagination -->
        <?php if($totalPages > 1): ?>
        <nav class="mt-4">
          <ul class="pagination justify-content-center flex-wrap">
            <li class="page-item <?=$page<=1?'disabled':''?>">
              <a class="page-link" href="?page=<?=$page-1?>&filter=<?=$filter?>"><i class="bi bi-chevron-left"></i></a>
            </li>
            <?php
              $start = max(1, $page-2);
              $end   = min($totalPages, $page+2);
              if($start>1): ?><li class="page-item"><a class="page-link" href="?page=1&filter=<?=$filter?>">1</a></li><?php if($start>2): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; endif;
              for($i=$start; $i<=$end; $i++): ?>
                <li class="page-item <?=$i===$page?'active':''?>"><a class="page-link" href="?page=<?=$i?>&filter=<?=$filter?>"><?=$i?></a></li>
              <?php endfor;
              if($end<$totalPages): if($end<$totalPages-1): ?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?><li class="page-item"><a class="page-link" href="?page=<?=$totalPages?>&filter=<?=$filter?>"><?=$totalPages?></a></li><?php endif;
            ?>
            <li class="page-item <?=$page>=$totalPages?'disabled':''?>">
              <a class="page-link" href="?page=<?=$page+1?>&filter=<?=$filter?>"><i class="bi bi-chevron-right"></i></a>
            </li>
          </ul>
          <p class="text-center text-muted small mt-2">Showing <?=min($offset+1,$totalNotifications)?>–<?=min($offset+$limit,$totalNotifications)?> of <?=$totalNotifications?> notifications</p>
        </nav>
        <?php endif;?>
      <?php endif;?>
    </div>
  </div>

  <!-- ── Quick actions (matching index.php quick-action-btn style) ── -->
  <h3 id="quick-actions" class="text-white mb-4 mt-2"><i class="bi bi-lightning-charge-fill me-2"></i>Quick Actions</h3>
  <div class="row g-4 mb-5">
    <div class="col-md-3">
      <a href="bookings.php?filter=pending" class="quick-action-btn">
        <i class="bi bi-clock-history"></i>
        <h6>Pending Bookings</h6>
        <small><?=$pendingBookings?> need confirmation</small>
      </a>
    </div>
    <div class="col-md-3">
      <a href="food-orders.php?filter=pending" class="quick-action-btn">
        <i class="bi bi-egg-fried"></i>
        <h6>Food Orders</h6>
        <small><?=$pendingFood?> orders waiting</small>
      </a>
    </div>
    <div class="col-md-3">
      <a href="payments.php?filter=pending" class="quick-action-btn">
        <i class="bi bi-cash"></i>
        <h6>Pending Payments</h6>
        <small><?=$pendingPayments?> unpaid</small>
      </a>
    </div>
    <div class="col-md-3">
      <a href="reviews.php?filter=pending" class="quick-action-btn">
        <i class="bi bi-star"></i>
        <h6>Pending Reviews</h6>
        <small><?=$pendingReviews?> to moderate</small>
      </a>
    </div>
  </div>

  <!-- Back button -->
  <div class="text-center mt-4">
    <a href="index.php" class="btn btn-outline-light btn-lg px-5">
      <i class="bi bi-arrow-left me-2"></i>Back to Dashboard
    </a>
  </div>

  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i>
    by <strong>Klyde M Castro</strong> · <?=date('Y')?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// ── Movable quick-nav ─────────────────────────────────────────────
const qn=document.getElementById('quickNav');
let dragging=false,sx,sy,il,it;
if(qn){
    qn.addEventListener('mousedown',e=>{
        if(e.target===qn||e.target.classList.contains('quick-nav')){dragging=true;qn.classList.add('dragging');sx=e.clientX;sy=e.clientY;const r=qn.getBoundingClientRect();il=r.left;it=r.top;e.preventDefault();}
    });
    document.addEventListener('mousemove',e=>{
        if(!dragging)return;
        const vw=window.innerWidth,vh=window.innerHeight,r=qn.getBoundingClientRect();
        qn.style.position='fixed';
        qn.style.left=Math.max(10,Math.min(vw-r.width-10,il+e.clientX-sx))+'px';
        qn.style.top=Math.max(10,Math.min(vh-r.height-10,it+e.clientY-sy))+'px';
        e.preventDefault();
    });
    document.addEventListener('mouseup',()=>{dragging=false;qn.classList.remove('dragging');});
    qn.addEventListener('dblclick',()=>{qn.style.position='';qn.style.left='';qn.style.top='';});
    qn.querySelectorAll('.quick-nav-item').forEach(a=>{
        a.addEventListener('click',e=>{
            const t=document.querySelector(a.getAttribute('href'));
            if(t){e.preventDefault();t.scrollIntoView({behavior:'smooth'});}
        });
    });
}

// ── Auto-refresh badge every 30s ─────────────────────────────────
setInterval(function(){
    fetch('get-notification-count.php')
        .then(r=>r.json())
        .then(data=>{
            const badge=document.querySelector('.navbar .badge.bg-danger');
            if(badge){badge.textContent=data.unread;badge.style.display=data.unread>0?'inline':'none';}
        })
        .catch(()=>{});
}, 30000);

// ── Auto-dismiss alerts ───────────────────────────────────────────
setTimeout(()=>document.querySelectorAll('.alert').forEach(a=>bootstrap.Alert.getOrCreateInstance(a).close()),5000);
</script>
</body>
</html>