<?php
// admin/staff/notifications.php — Staff Notifications (Redesigned to match index)
require_once '../../config.php';
require_once '../../functions.php';

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin','staff'])) {
    header("Location: ../../login.php"); exit;
}

$staffStmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$staffStmt->execute([$_SESSION['user_id']]);
$staff = $staffStmt->fetch();

$hour = (int)date('H');
$greeting = $hour < 12 ? 'Good Morning' : ($hour < 17 ? 'Good Afternoon' : 'Good Evening');

$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$_SESSION['user_id']]);
$unreadCount = (int)$unreadStmt->fetchColumn();

// Count pending items for sidebar badges
$pendingFoods = (int)$pdo->query("SELECT COUNT(*) FROM food_orders WHERE order_status = 'pending'")->fetchColumn();
$pendingBookings = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'pending'")->fetchColumn();
$pendingExtensions = (int)$pdo->query("SELECT COUNT(*) FROM stay_extensions WHERE status = 'pending'")->fetchColumn();
$pendingRoomChg = (int)$pdo->query("SELECT COUNT(*) FROM room_change_requests WHERE status = 'pending'")->fetchColumn();
$pendingFeedback = (int)$pdo->query("SELECT COUNT(*) FROM feedback WHERE is_resolved = 0")->fetchColumn();

// ── POST handlers ────────────────────────────────────────────────

// Mark single notification as read
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_read'])) {
    $nid = (int)$_POST['notif_id'];
    $pdo->prepare("UPDATE notifications SET is_read=1, read_at=NOW() WHERE id=? AND user_id=?")
        ->execute([$nid, $_SESSION['user_id']]);
    header("Location: notifications.php"); exit;
}

// Mark all as read
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_all_read'])) {
    $pdo->prepare("UPDATE notifications SET is_read=1, read_at=NOW() WHERE user_id=? AND is_read=0")
        ->execute([$_SESSION['user_id']]);
    $_SESSION['notif_flash'] = ['type'=>'success','message'=>'All notifications marked as read.'];
    header("Location: notifications.php"); exit;
}

// Delete single notification
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_notif'])) {
    $nid = (int)$_POST['notif_id'];
    $pdo->prepare("DELETE FROM notifications WHERE id=? AND user_id=?")
        ->execute([$nid, $_SESSION['user_id']]);
    header("Location: notifications.php"); exit;
}

// Delete all read notifications
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['clear_read'])) {
    $pdo->prepare("DELETE FROM notifications WHERE user_id=? AND is_read=1")
        ->execute([$_SESSION['user_id']]);
    $_SESSION['notif_flash'] = ['type'=>'success','message'=>'All read notifications cleared.'];
    header("Location: notifications.php"); exit;
}

// Filter
$filter = $_GET['filter'] ?? 'all';
$type   = $_GET['type']   ?? '';

$where = "WHERE n.user_id = ?";
$params = [$_SESSION['user_id']];

if ($filter === 'unread') { $where .= " AND n.is_read = 0"; }
elseif ($filter === 'read') { $where .= " AND n.is_read = 1"; }

if ($type) { $where .= " AND n.type = ?"; $params[] = $type; }

$notifStmt = $pdo->prepare("
    SELECT n.* FROM notifications n
    $where
    ORDER BY n.created_at DESC
");
$notifStmt->execute($params);
$notifications = $notifStmt->fetchAll();

// Counts
$totalCountStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=?");
$totalCountStmt->execute([$_SESSION['user_id']]);
$totalCount = (int)$totalCountStmt->fetchColumn();

$unreadCountStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0");
$unreadCountStmt->execute([$_SESSION['user_id']]);
$unreadCount2 = (int)$unreadCountStmt->fetchColumn();

// Type counts
$typeCounts = [];
$tcStmt = $pdo->prepare("SELECT type, COUNT(*) as cnt FROM notifications WHERE user_id=? GROUP BY type");
$tcStmt->execute([$_SESSION['user_id']]);
foreach ($tcStmt->fetchAll() as $row) { $typeCounts[$row['type']] = $row['cnt']; }

// Type icon/color map
$typeMap = [
    'booking'   => ['icon'=>'calendar-check',   'color'=>'#3498db', 'label'=>'Booking'],
    'payment'   => ['icon'=>'cash-stack',        'color'=>'#27ae60', 'label'=>'Payment'],
    'food'      => ['icon'=>'egg-fried',         'color'=>'#e67e22', 'label'=>'Food'],
    'message'   => ['icon'=>'envelope',          'color'=>'#9b59b6', 'label'=>'Message'],
    'system'    => ['icon'=>'gear',              'color'=>'#95a5a6', 'label'=>'System'],
    'review'    => ['icon'=>'star',              'color'=>'#f39c12', 'label'=>'Review'],
    'check_in'  => ['icon'=>'box-arrow-in-right','color'=>'#27ae60', 'label'=>'Check-in'],
    'check_out' => ['icon'=>'box-arrow-right',   'color'=>'#e74c3c', 'label'=>'Check-out'],
    'promotion' => ['icon'=>'megaphone',         'color'=>'#e67e22', 'label'=>'Promo'],
];
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Notifications – Staff Panel | Bayawan Mini Hotel</title>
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
    .stat-card{background:rgba(255,255,255,.95);border-radius:20px;padding:1.5rem 1rem;text-align:center;transition:all .3s;border-bottom:4px solid var(--primary);box-shadow:0 10px 25px rgba(0,0,0,.1);height:100%;}
    .stat-card:hover{transform:translateY(-6px);}
    .stat-icon{font-size:2.2rem;color:var(--primary);margin-bottom:.6rem;}
    .stat-value{font-size:2rem;font-weight:800;color:var(--primary);}
    .stat-label{color:#495057;font-weight:600;font-size:.85rem;text-transform:uppercase;margin-top:.3rem;}
    
    /* Action grid */
    .action-grid{display:grid;grid-template-columns:repeat(6,1fr);gap:1rem;margin-bottom:2rem;}
    @media(max-width:992px){.action-grid{grid-template-columns:repeat(3,1fr);}}
    @media(max-width:576px){.action-grid{grid-template-columns:repeat(2,1fr);}}
    .action-tile{background:rgba(255,255,255,.95);border-radius:20px;padding:1rem;text-align:center;text-decoration:none;color:var(--secondary);transition:all .3s;border-bottom:4px solid var(--primary);box-shadow:0 5px 12px rgba(0,0,0,.08);position:relative;}
    .action-tile:hover{transform:translateY(-5px);box-shadow:0 15px 30px rgba(230,126,34,.2);color:var(--primary);}
    .action-tile i{font-size:1.8rem;color:var(--primary);margin-bottom:.5rem;display:block;}
    .action-tile .tile-label{font-weight:600;font-size:.8rem;}
    .action-tile .tile-badge{position:absolute;top:8px;right:8px;background:var(--danger);color:#fff;border-radius:50px;padding:.15rem .5rem;font-size:.65rem;font-weight:700;}
    
    /* Cards */
    .card{background:rgba(255,255,255,.95);border:none;border-radius:20px;box-shadow:0 15px 35px rgba(0,0,0,.15);overflow:hidden;transition:all .3s;margin-bottom:1.5rem;}
    .card-header{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;font-weight:600;padding:1rem 1.5rem;border-bottom:3px solid var(--primary);}
    .card-header h5{margin:0;display:flex;align-items:center;gap:10px;font-weight:700;}
    .card-header i{color:var(--primary);}
    
    /* Notification items */
    .notif-item{background:rgba(255,255,255,.95);border-radius:16px;padding:1rem 1.2rem;margin-bottom:.8rem;display:flex;align-items:flex-start;gap:1rem;transition:all .3s;border-left:4px solid transparent;box-shadow:0 4px 12px rgba(0,0,0,.05);}
    .notif-item:hover{transform:translateX(4px);box-shadow:0 8px 20px rgba(0,0,0,.1);}
    .notif-item.unread{border-left-color:var(--primary);background:rgba(255,255,255,1);}
    .notif-item.read{opacity:.75;border-left-color:#dee2e6;}
    .notif-icon{width:44px;height:44px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:1.2rem;color:#fff;flex-shrink:0;}
    .notif-body{flex:1;min-width:0;}
    .notif-title{font-weight:700;font-size:.95rem;color:var(--secondary);margin-bottom:.2rem;}
    .notif-message{font-size:.85rem;color:#495057;margin-bottom:.3rem;line-height:1.4;}
    .notif-meta{font-size:.72rem;color:#adb5bd;}
    .notif-actions{display:flex;gap:.4rem;flex-shrink:0;}
    .unread-dot{width:8px;height:8px;background:var(--primary);border-radius:50%;display:inline-block;margin-left:.4rem;vertical-align:middle;}
    
    /* Filter tabs */
    .filter-tabs{display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:1rem;}
    .filter-tab{padding:.5rem 1.2rem;border-radius:50px;border:2px solid rgba(255,255,255,.3);color:#fff;text-decoration:none;font-weight:600;font-size:.85rem;transition:all .3s;}
    .filter-tab:hover{background:rgba(255,255,255,.15);color:#fff;}
    .filter-tab.active{background:var(--primary);border-color:var(--primary);color:#fff;}
    
    /* Empty state */
    .empty-state{text-align:center;padding:3rem;}
    .empty-state i{font-size:3.5rem;color:#ced4da;margin-bottom:1rem;}
    
    /* Buttons */
    .btn{border-radius:50px;font-weight:600;padding:.5rem 1.2rem;transition:all .3s;}
    .btn-primary{background:linear-gradient(135deg,var(--primary),var(--primary-dark));border:none;}
    .btn-primary:hover{transform:translateY(-2px);box-shadow:0 8px 20px rgba(230,126,34,.4);}
    .btn-sm{padding:.3rem .8rem;font-size:.75rem;}
    .btn-outline-light{border:2px solid rgba(255,255,255,.4);color:#fff;}
    .btn-outline-primary{border:2px solid var(--primary);color:var(--primary);}
    .btn-outline-primary:hover{background:var(--primary);color:#fff;}
    
    /* Developer credit */
    .developer-credit{text-align:center;margin:3rem auto;color:rgba(255,255,255,.6);font-size:.9rem;padding-top:1.5rem;border-top:1px solid rgba(255,255,255,.1);}
    .developer-credit i.bi-heart-fill{color:#e74c3c;animation:heartbeat 1.5s ease infinite;}
    .developer-credit strong{color:var(--primary);}
    @keyframes heartbeat{0%,100%{transform:scale(1)}25%{transform:scale(1.1)}35%{transform:scale(1.15)}45%{transform:scale(1.1)}}
    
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
            <?php if($unreadCount2>0):?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.6rem;"><?=$unreadCount2?></span><?php endif;?>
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
            <li><a class="dropdown-item" href="food-orders.php"><i class="bi bi-egg-fried me-2"></i>Food Orders 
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
            <li><a class="dropdown-item active" href="notifications.php"><i class="bi bi-bell me-2"></i>Notifications 
              <?php if($unreadCount2>0):?><span class="badge bg-danger float-end"><?=$unreadCount2?></span><?php endif;?>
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
    <div class="hero-badge"><i class="bi bi-bell me-2"></i><?=$greeting?>, <?=htmlspecialchars(explode(' ',$staff['full_name'])[0])?>!</div>
    <h1 class="display-4 fw-bold">Notifications</h1>
    <p class="lead"><?=$unreadCount2?> unread · <?=$totalCount?> total</p>
  </div>
</section>

<div class="container mt-4 pb-5">

  <!-- Quick Nav -->
  <div class="quick-nav" id="quickNav">
    <a href="#stats" class="quick-nav-item"><i class="bi bi-graph-up"></i> Stats</a>
    <a href="#notifications-list" class="quick-nav-item"><i class="bi bi-bell"></i> Notifications</a>
    <a href="bookings.php" class="quick-nav-item"><i class="bi bi-calendar-check"></i> Bookings</a>
    <a href="messages.php" class="quick-nav-item"><i class="bi bi-envelope"></i> Messages</a>
  </div>

  <!-- Flash Message -->
  <?php if(isset($_SESSION['notif_flash'])): ?>
    <div class="alert alert-<?=$_SESSION['notif_flash']['type']?> alert-dismissible fade show" style="border-radius:16px;">
      <i class="bi bi-check-circle-fill me-2"></i><?=htmlspecialchars($_SESSION['notif_flash']['message'])?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php unset($_SESSION['notif_flash']); ?>
  <?php endif; ?>

  <!-- Statistics Cards -->
  <div id="stats" class="row g-3 mb-4">
    <div class="col-6 col-md-3">
      <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-bell-fill"></i></div>
        <div class="stat-value"><?=$totalCount?></div>
        <div class="stat-label">Total</div>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-envelope-open"></i></div>
        <div class="stat-value"><?=$unreadCount2?></div>
        <div class="stat-label">Unread</div>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-calendar-check"></i></div>
        <div class="stat-value"><?=$typeCounts['booking']??0?></div>
        <div class="stat-label">Bookings</div>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-egg-fried"></i></div>
        <div class="stat-value"><?=$typeCounts['food']??0?></div>
        <div class="stat-label">Food</div>
      </div>
    </div>
  </div>

  <!-- Quick Actions -->
  <div class="action-grid mb-4">
    <a href="?filter=all" class="action-tile <?=$filter==='all'?'active':''?>">
      <i class="bi bi-bell"></i>
      <div class="tile-label">All</div>
    </a>
    <a href="?filter=unread" class="action-tile <?=$filter==='unread'?'active':''?>">
      <i class="bi bi-circle-fill"></i>
      <div class="tile-label">Unread</div>
      <?php if($unreadCount2>0):?><span class="tile-badge"><?=$unreadCount2?></span><?php endif;?>
    </a>
    <a href="?filter=read" class="action-tile <?=$filter==='read'?'active':''?>">
      <i class="bi bi-check"></i>
      <div class="tile-label">Read</div>
    </a>
    <a href="bookings.php" class="action-tile">
      <i class="bi bi-calendar-check"></i>
      <div class="tile-label">Bookings</div>
    </a>
    <a href="messages.php" class="action-tile">
      <i class="bi bi-envelope"></i>
      <div class="tile-label">Messages</div>
    </a>
    <a href="food-orders.php" class="action-tile">
      <i class="bi bi-egg-fried"></i>
      <div class="tile-label">Food Orders</div>
    </a>
  </div>

  <!-- Filter Tabs -->
  <div class="filter-tabs">
    <a href="?filter=all"    class="filter-tab <?=$filter==='all'?'active':''?>"><i class="bi bi-bell me-1"></i>All (<?=$totalCount?>)</a>
    <a href="?filter=unread" class="filter-tab <?=$filter==='unread'?'active':''?>"><i class="bi bi-circle-fill me-1" style="font-size:.5rem;"></i>Unread (<?=$unreadCount2?>)</a>
    <a href="?filter=read"   class="filter-tab <?=$filter==='read'?'active':''?>"><i class="bi bi-check me-1"></i>Read</a>
    <?php foreach(['booking','payment','food','check_in','check_out'] as $t): if(isset($typeCounts[$t])): $tm=$typeMap[$t]??['label'=>ucfirst($t),'icon'=>'bell']; ?>
      <a href="?filter=<?=$filter?>&type=<?=$t?>" class="filter-tab <?=$type===$t?'active':''?>">
        <i class="bi bi-<?=$tm['icon']?> me-1"></i><?=$tm['label']?> (<?=$typeCounts[$t]?>)
      </a>
    <?php endif; endforeach; ?>
  </div>

  <!-- Toolbar Actions -->
  <div class="d-flex justify-content-end gap-2 mb-3">
    <?php if($unreadCount2>0): ?>
      <form method="POST" class="d-inline">
        <button type="submit" name="mark_all_read" class="btn btn-sm btn-outline-light">
          <i class="bi bi-check-all me-1"></i>Mark All Read
        </button>
      </form>
    <?php endif; ?>
    <form method="POST" class="d-inline">
      <button type="submit" name="clear_read" class="btn btn-sm btn-outline-light" onclick="return confirm('Clear all read notifications?')">
        <i class="bi bi-trash me-1"></i>Clear Read
      </button>
    </form>
  </div>

  <!-- Notifications List -->
  <div id="notifications-list">
    <?php if(empty($notifications)): ?>
      <div class="card">
        <div class="card-body empty-state">
          <i class="bi bi-bell-slash d-block"></i>
          <h5 class="text-muted">No notifications</h5>
          <p class="text-muted">You're all caught up!</p>
          <a href="index.php" class="btn btn-primary"><i class="bi bi-house me-2"></i>Back to Dashboard</a>
        </div>
      </div>
    <?php else: ?>
      <?php foreach($notifications as $n):
        $tm  = $typeMap[$n['type']] ?? ['icon'=>'bell','color'=>'#95a5a6','label'=>ucfirst($n['type'])];
        $isUnread = !$n['is_read'];
        $link = $n['link'] ? '../../' . ltrim($n['link'], '/') : '#';
      ?>
      <div class="notif-item <?=$isUnread?'unread':'read'?>">
        <div class="notif-icon" style="background:<?=$tm['color']?>;">
          <i class="bi bi-<?=$tm['icon']?>"></i>
        </div>
        <div class="notif-body">
          <div class="notif-title">
            <?=htmlspecialchars($n['title'])?>
            <?php if($isUnread): ?><span class="unread-dot"></span><?php endif; ?>
          </div>
          <div class="notif-message"><?=htmlspecialchars($n['message'])?></div>
          <div class="notif-meta">
            <i class="bi bi-clock me-1"></i><?=date('M d, Y h:i A',strtotime($n['created_at']))?>
            <?php if($n['read_at']):?> · Read <?=date('M d, h:i A',strtotime($n['read_at']))?><?php endif;?>
            <span class="badge ms-2" style="background:<?=$tm['color']?>;color:#fff;font-size:.65rem;"><?=$tm['label']?></span>
          </div>
        </div>
        <div class="notif-actions">
          <?php if($n['link'] && $n['link']!=='#'): ?>
            <a href="<?=$link?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-arrow-right"></i></a>
          <?php endif; ?>
          <?php if($isUnread): ?>
            <form method="POST" class="d-inline">
              <input type="hidden" name="notif_id" value="<?=$n['id']?>">
              <button type="submit" name="mark_read" class="btn btn-sm btn-outline-primary" title="Mark as read"><i class="bi bi-check"></i></button>
            </form>
          <?php endif; ?>
          <form method="POST" class="d-inline">
            <input type="hidden" name="notif_id" value="<?=$n['id']?>">
            <button type="submit" name="delete_notif" class="btn btn-sm btn-outline-danger" title="Delete" onclick="return confirm('Delete this notification?')"><i class="bi bi-trash"></i></button>
          </form>
        </div>
      </div>
      <?php endforeach; ?>
    <?php endif; ?>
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

// Auto-dismiss alerts
setTimeout(() => {
    document.querySelectorAll('.alert').forEach(el => {
        let bsAlert = bootstrap.Alert.getOrCreateInstance(el);
        bsAlert.close();
    });
}, 5000);
</script>
</body>
</html>