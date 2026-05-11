<?php
// admin/staff/messages.php — Staff Messages (Redesigned to match index dashboard)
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

// ── POST handlers ─────────────────────────────────────────────────

// Send new message / reply
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_message'])) {
    $receiver_id      = (int)$_POST['receiver_id'];
    $subject          = trim($_POST['subject'] ?? '');
    $message          = trim($_POST['message'] ?? '');
    $parent_id        = !empty($_POST['parent_message_id']) ? (int)$_POST['parent_message_id'] : null;

    if ($receiver_id && $subject && $message) {
        $pdo->prepare("
            INSERT INTO messages (sender_id, receiver_id, subject, message, parent_message_id, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ")->execute([$_SESSION['user_id'], $receiver_id, $subject, $message, $parent_id]);

        // Notify receiver
        $pdo->prepare("
            INSERT INTO notifications (user_id, type, title, message, link)
            VALUES (?, 'message', 'New Message', ?, 'admin/staff/messages.php')
        ")->execute([$receiver_id, "New message from {$staff['full_name']}: $subject"]);

        $_SESSION['msg_flash'] = ['type'=>'success','message'=>'Message sent successfully!'];
    } else {
        $_SESSION['msg_flash'] = ['type'=>'danger','message'=>'Please fill in all required fields.'];
    }
    header("Location: messages.php"); exit;
}

// Mark message as read
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_read'])) {
    $mid = (int)$_POST['message_id'];
    $pdo->prepare("UPDATE messages SET is_read=1 WHERE id=? AND receiver_id=?")
        ->execute([$mid, $_SESSION['user_id']]);
    header("Location: messages.php?view=" . $mid); exit;
}

// Delete message
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_message'])) {
    $mid = (int)$_POST['message_id'];
    $pdo->prepare("DELETE FROM messages WHERE id=? AND (sender_id=? OR receiver_id=?)")
        ->execute([$mid, $_SESSION['user_id'], $_SESSION['user_id']]);
    $_SESSION['msg_flash'] = ['type'=>'success','message'=>'Message deleted.'];
    header("Location: messages.php"); exit;
}

// View specific message
$viewId = isset($_GET['view']) ? (int)$_GET['view'] : 0;
$viewMsg = null;
$thread  = [];
if ($viewId) {
    $vStmt = $pdo->prepare("
        SELECT m.*, s.full_name AS sender_name, r.full_name AS receiver_name
        FROM messages m
        JOIN users s ON m.sender_id   = s.id
        JOIN users r ON m.receiver_id = r.id
        WHERE m.id = ? AND (m.sender_id=? OR m.receiver_id=?)
    ");
    $vStmt->execute([$viewId, $_SESSION['user_id'], $_SESSION['user_id']]);
    $viewMsg = $vStmt->fetch();
    if ($viewMsg) {
        if ($viewMsg['receiver_id'] == $_SESSION['user_id'] && !$viewMsg['is_read']) {
            $pdo->prepare("UPDATE messages SET is_read=1 WHERE id=?")->execute([$viewId]);
        }
        $threadStmt = $pdo->prepare("
            SELECT m.*, s.full_name AS sender_name, r.full_name AS receiver_name
            FROM messages m
            JOIN users s ON m.sender_id   = s.id
            JOIN users r ON m.receiver_id = r.id
            WHERE m.parent_message_id = ?
            ORDER BY m.created_at ASC
        ");
        $threadStmt->execute([$viewId]);
        $thread = $threadStmt->fetchAll();
    }
}

$tab = $_GET['tab'] ?? 'inbox';

// Get all users to message (guests + staff + admin, excluding self)
$usersStmt = $pdo->prepare("SELECT id, full_name, role, email FROM users WHERE id != ? ORDER BY role, full_name");
$usersStmt->execute([$_SESSION['user_id']]);
$allUsers = $usersStmt->fetchAll();

// Inbox
$inboxStmt = $pdo->prepare("
    SELECT m.*, u.full_name AS sender_name, u.role AS sender_role
    FROM messages m
    JOIN users u ON m.sender_id = u.id
    WHERE m.receiver_id = ? AND m.parent_message_id IS NULL
    ORDER BY m.created_at DESC
");
$inboxStmt->execute([$_SESSION['user_id']]);
$inbox = $inboxStmt->fetchAll();

// Sent
$sentStmt = $pdo->prepare("
    SELECT m.*, u.full_name AS receiver_name, u.role AS receiver_role
    FROM messages m
    JOIN users u ON m.receiver_id = u.id
    WHERE m.sender_id = ? AND m.parent_message_id IS NULL
    ORDER BY m.created_at DESC
");
$sentStmt->execute([$_SESSION['user_id']]);
$sent = $sentStmt->fetchAll();

$unreadCount = count(array_filter($inbox, fn($m)=>!$m['is_read']));
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Messages – Staff Panel | Bayawan Mini Hotel</title>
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
    
    /* Messages Layout */
    .messages-layout{display:grid;grid-template-columns:320px 1fr;gap:1.5rem;align-items:start;}
    @media(max-width:900px){.messages-layout{grid-template-columns:1fr;}}
    
    /* Cards */
    .card{background:rgba(255,255,255,.95);border:none;border-radius:20px;box-shadow:0 15px 35px rgba(0,0,0,.15);overflow:hidden;transition:all .3s;margin-bottom:1.5rem;}
    .card:hover{transform:translateY(-3px);box-shadow:0 25px 45px rgba(230,126,34,.2);}
    .card-header{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;font-weight:600;padding:1rem 1.5rem;border-bottom:3px solid var(--primary);}
    .card-header h5{margin:0;display:flex;align-items:center;gap:10px;font-weight:700;}
    .card-header i{color:var(--primary);}
    
    /* Message list */
    .msg-list{max-height:600px;overflow-y:auto;}
    .msg-item{padding:1rem 1.2rem;border-bottom:1px solid rgba(0,0,0,.06);cursor:pointer;transition:all .3s;display:flex;gap:.8rem;align-items:flex-start;}
    .msg-item:hover{background:rgba(230,126,34,.06);}
    .msg-item.active{background:rgba(230,126,34,.12);border-left:3px solid var(--primary);}
    .msg-item.unread{background:rgba(230,126,34,.05);}
    .msg-avatar{width:40px;height:40px;border-radius:50%;background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:.9rem;flex-shrink:0;}
    .msg-info{flex:1;min-width:0;}
    .msg-from{font-weight:700;font-size:.9rem;color:var(--secondary);}
    .msg-subject{font-size:.85rem;color:#495057;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
    .msg-preview{font-size:.78rem;color:#adb5bd;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
    .msg-time{font-size:.72rem;color:#adb5bd;white-space:nowrap;}
    .unread-badge{width:8px;height:8px;background:var(--primary);border-radius:50%;margin-top:.3rem;flex-shrink:0;}
    
    /* Message view */
    .msg-view-header{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;padding:1rem;border-radius:16px;margin-bottom:1rem;}
    .msg-bubble{padding:1rem 1.2rem;border-radius:16px;margin-bottom:1rem;max-width:85%;}
    .msg-bubble.sent{background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff;margin-left:auto;border-bottom-right-radius:4px;}
    .msg-bubble.received{background:rgba(255,255,255,.9);border:1px solid rgba(0,0,0,.08);color:var(--secondary);border-bottom-left-radius:4px;}
    .msg-bubble-meta{font-size:.75rem;opacity:.75;margin-top:.4rem;}
    
    /* Compose form */
    .compose-form .form-control,.compose-form .form-select{border-radius:12px;border:2px solid rgba(0,0,0,.06);transition:all .3s;}
    .compose-form .form-control:focus,.compose-form .form-select:focus{border-color:var(--primary);box-shadow:0 0 0 4px rgba(230,126,34,.1);}
    .compose-form label{font-weight:600;color:var(--secondary);font-size:.875rem;}
    
    /* Tabs */
    .msg-tabs{display:flex;gap:.5rem;margin-bottom:1rem;}
    .msg-tab{padding:.5rem 1.2rem;border-radius:50px;border:2px solid rgba(255,255,255,.3);color:#fff;text-decoration:none;font-weight:600;font-size:.85rem;transition:all .3s;cursor:pointer;}
    .msg-tab:hover{background:rgba(255,255,255,.15);color:#fff;}
    .msg-tab.active{background:var(--primary);border-color:var(--primary);color:#fff;}
    
    /* Role badge */
    .role-badge{font-size:.65rem;padding:.15rem .5rem;border-radius:50px;font-weight:600;color:#fff;}
    .rb-admin{background:#e74c3c;}
    .rb-staff{background:#3498db;}
    .rb-guest{background:#27ae60;}
    
    /* Buttons */
    .btn{border-radius:50px;font-weight:600;padding:.5rem 1.2rem;transition:all .3s;}
    .btn-primary{background:linear-gradient(135deg,var(--primary),var(--primary-dark));border:none;}
    .btn-primary:hover{transform:translateY(-2px);box-shadow:0 8px 20px rgba(230,126,34,.4);}
    .btn-sm{padding:.3rem .8rem;font-size:.75rem;}
    .btn-outline-light{border:2px solid rgba(255,255,255,.4);color:#fff;}
    .btn-outline-primary{border:2px solid var(--primary);color:var(--primary);}
    .btn-outline-primary:hover{background:var(--primary);color:#fff;}
    
    /* Empty state */
    .empty-state{text-align:center;padding:3rem;}
    .empty-state i{font-size:3.5rem;color:#ced4da;margin-bottom:1rem;}
    
    /* Action grid */
    .action-grid{display:grid;grid-template-columns:repeat(6,1fr);gap:1rem;margin-bottom:2rem;}
    @media(max-width:992px){.action-grid{grid-template-columns:repeat(3,1fr);}}
    @media(max-width:576px){.action-grid{grid-template-columns:repeat(2,1fr);}}
    .action-tile{background:rgba(255,255,255,.95);border-radius:20px;padding:1rem;text-align:center;text-decoration:none;color:var(--secondary);transition:all .3s;border-bottom:4px solid var(--primary);box-shadow:0 5px 12px rgba(0,0,0,.08);position:relative;}
    .action-tile:hover{transform:translateY(-5px);box-shadow:0 15px 30px rgba(230,126,34,.2);color:var(--primary);}
    .action-tile i{font-size:1.8rem;color:var(--primary);margin-bottom:.5rem;display:block;}
    .action-tile .tile-label{font-weight:600;font-size:.8rem;}
    .action-tile .tile-badge{position:absolute;top:8px;right:8px;background:var(--danger);color:#fff;border-radius:50px;padding:.15rem .5rem;font-size:.65rem;font-weight:700;}
    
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
            <li><a class="dropdown-item active" href="messages.php"><i class="bi bi-envelope me-2"></i>Messages 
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
    <div class="hero-badge"><i class="bi bi-envelope me-2"></i><?=$greeting?>, <?=htmlspecialchars(explode(' ',$staff['full_name'])[0])?>!</div>
    <h1 class="display-4 fw-bold">Messages</h1>
    <p class="lead"><?=$unreadCount?> unread message<?=$unreadCount!=1?'s':''?> in inbox</p>
  </div>
</section>

<div class="container mt-4 pb-5">

  <!-- Quick Nav -->
  <div class="quick-nav" id="quickNav">
    <a href="#inbox-section" class="quick-nav-item"><i class="bi bi-inbox"></i> Inbox</a>
    <a href="#compose-section" class="quick-nav-item"><i class="bi bi-pencil-square"></i> Compose</a>
    <a href="#sent-section" class="quick-nav-item"><i class="bi bi-send"></i> Sent</a>
    <a href="bookings.php" class="quick-nav-item"><i class="bi bi-calendar-check"></i> Bookings</a>
    <a href="rooms.php" class="quick-nav-item"><i class="bi bi-door-open"></i> Rooms</a>
  </div>

  <!-- Flash Message -->
  <?php if(isset($_SESSION['msg_flash'])): ?>
    <div class="alert alert-<?=$_SESSION['msg_flash']['type']?> alert-dismissible fade show" style="border-radius:16px;">
      <i class="bi bi-<?=$_SESSION['msg_flash']['type']==='success'?'check-circle':'exclamation-triangle'?>-fill me-2"></i>
      <?=htmlspecialchars($_SESSION['msg_flash']['message'])?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php unset($_SESSION['msg_flash']); ?>
  <?php endif; ?>

  <!-- Quick Actions -->
  <div class="action-grid mb-4">
    <a href="?tab=inbox" class="action-tile <?=$tab==='inbox'?'active':''?>">
      <i class="bi bi-inbox"></i>
      <div class="tile-label">Inbox</div>
      <?php if($unreadCount>0):?><span class="tile-badge"><?=$unreadCount?></span><?php endif;?>
    </a>
    <a href="?tab=compose" class="action-tile <?=$tab==='compose'?'active':''?>">
      <i class="bi bi-pencil-square"></i>
      <div class="tile-label">Compose</div>
    </a>
    <a href="?tab=sent" class="action-tile <?=$tab==='sent'?'active':''?>">
      <i class="bi bi-send"></i>
      <div class="tile-label">Sent</div>
    </a>
    <a href="bookings.php" class="action-tile">
      <i class="bi bi-calendar-check"></i>
      <div class="tile-label">Bookings</div>
    </a>
    <a href="food-orders.php" class="action-tile">
      <i class="bi bi-egg-fried"></i>
      <div class="tile-label">Food Orders</div>
    </a>
    <a href="rooms.php" class="action-tile">
      <i class="bi bi-door-open"></i>
      <div class="tile-label">Rooms</div>
    </a>
  </div>

  <?php if($tab === 'compose'): ?>
  <!-- ── COMPOSE ── -->
  <div id="compose-section" class="card">
    <div class="card-header"><h5><i class="bi bi-pencil-square"></i>New Message</h5></div>
    <div class="card-body">
      <form method="POST" class="compose-form">
        <input type="hidden" name="send_message" value="1">
        <div class="mb-3">
          <label class="form-label">To</label>
          <select name="receiver_id" class="form-select" required>
            <option value="" disabled selected>Select recipient…</option>
            <?php
              $roleLabels = ['admin'=>'Admin','staff'=>'Staff','guest'=>'Guest'];
              $currentRole = '';
              foreach($allUsers as $u):
                if($u['role'] !== $currentRole): $currentRole=$u['role'];
            ?>
              <optgroup label="— <?=ucfirst($currentRole)?> —">
            <?php endif; ?>
                <option value="<?=$u['id']?>"><?=htmlspecialchars($u['full_name'])?> (<?=htmlspecialchars($u['email'])?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label">Subject</label>
          <input type="text" name="subject" class="form-control" required placeholder="Message subject…">
        </div>
        <div class="mb-4">
          <label class="form-label">Message</label>
          <textarea name="message" class="form-control" rows="6" required placeholder="Type your message here…"></textarea>
        </div>
        <div class="d-flex gap-2">
          <button type="submit" class="btn btn-primary"><i class="bi bi-send me-2"></i>Send Message</button>
          <a href="?tab=inbox" class="btn btn-outline-primary">Cancel</a>
        </div>
      </form>
    </div>
  </div>

  <?php elseif($tab === 'sent'): ?>
  <!-- ── SENT ── -->
  <div id="sent-section" class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-send"></i>Sent Messages</h5>
      <span class="badge bg-primary"><?=count($sent)?></span>
    </div>
    <div class="card-body p-0">
      <?php if(empty($sent)): ?>
        <div class="empty-state"><i class="bi bi-send d-block"></i><h5 class="text-muted">No sent messages</h5></div>
      <?php else: ?>
        <div class="msg-list">
          <?php foreach($sent as $m): ?>
          <div class="msg-item" onclick="window.location='?tab=sent&view=<?=$m['id']?>'">
            <div class="msg-avatar"><?=strtoupper(substr($m['receiver_name'],0,1))?></div>
            <div class="msg-info">
              <div class="d-flex justify-content-between align-items-center">
                <span class="msg-from">To: <?=htmlspecialchars($m['receiver_name'])?>
                  <span class="role-badge rb-<?=$m['receiver_role']?> ms-1"><?=ucfirst($m['receiver_role'])?></span>
                </span>
                <span class="msg-time"><?=date('M d',strtotime($m['created_at']))?></span>
              </div>
              <div class="msg-subject"><?=htmlspecialchars($m['subject'])?></div>
              <div class="msg-preview"><?=htmlspecialchars(mb_strimwidth($m['message'],0,80,'…'))?></div>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <?php elseif($viewMsg): ?>
  <!-- ── MESSAGE THREAD VIEW ── -->
  <div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-chat-text"></i>Conversation</h5>
      <div class="d-flex gap-2">
        <a href="?tab=<?=$tab?>" class="btn btn-sm btn-outline-light"><i class="bi bi-arrow-left me-1"></i>Back</a>
        <form method="POST" class="d-inline"><input type="hidden" name="message_id" value="<?=$viewMsg['id']?>"><button type="submit" name="delete_message" class="btn btn-sm btn-danger" onclick="return confirm('Delete this message?')"><i class="bi bi-trash"></i></button></form>
      </div>
    </div>
    <div class="card-body">
      <!-- Original message -->
      <div class="msg-view-header">
        <h5><?=htmlspecialchars($viewMsg['subject'])?></h5>
        <small>
          <strong>From:</strong> <?=htmlspecialchars($viewMsg['sender_name'])?>
          <span class="role-badge rb-<?=$viewMsg['sender_id']==$_SESSION['user_id']?$staff['role']:'guest'?> ms-1"><?=$viewMsg['sender_id']==$_SESSION['user_id']?ucfirst($staff['role']):'Guest'?></span>
          &nbsp;·&nbsp;
          <strong>To:</strong> <?=htmlspecialchars($viewMsg['receiver_name'])?>
          &nbsp;·&nbsp;
          <i class="bi bi-clock me-1"></i><?=date('M d, Y h:i A',strtotime($viewMsg['created_at']))?>
        </small>
      </div>

      <!-- Messages in thread -->
      <div style="max-height:400px;overflow-y:auto;padding:.5rem;">
        <?php $isSent = $viewMsg['sender_id'] == $_SESSION['user_id']; ?>
        <div class="d-flex <?=$isSent?'justify-content-end':''?>">
          <div class="msg-bubble <?=$isSent?'sent':'received'?>">
            <?=nl2br(htmlspecialchars($viewMsg['message']))?>
            <div class="msg-bubble-meta"><?=$isSent?'You':htmlspecialchars($viewMsg['sender_name'])?> · <?=date('M d, h:i A',strtotime($viewMsg['created_at']))?></div>
          </div>
        </div>
        <?php foreach($thread as $reply): $isReplySent = $reply['sender_id'] == $_SESSION['user_id']; ?>
        <div class="d-flex <?=$isReplySent?'justify-content-end':''?> mt-2">
          <div class="msg-bubble <?=$isReplySent?'sent':'received'?>">
            <?=nl2br(htmlspecialchars($reply['message']))?>
            <div class="msg-bubble-meta"><?=$isReplySent?'You':htmlspecialchars($reply['sender_name'])?> · <?=date('M d, h:i A',strtotime($reply['created_at']))?></div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>

      <!-- Reply form -->
      <hr>
      <form method="POST" class="compose-form mt-3">
        <input type="hidden" name="send_message" value="1">
        <input type="hidden" name="receiver_id" value="<?=$viewMsg['sender_id']==$_SESSION['user_id']?$viewMsg['receiver_id']:$viewMsg['sender_id']?>">
        <input type="hidden" name="subject" value="Re: <?=htmlspecialchars($viewMsg['subject'])?>">
        <input type="hidden" name="parent_message_id" value="<?=$viewMsg['id']?>">
        <label class="form-label fw-bold">Reply to <?=htmlspecialchars($viewMsg['sender_id']==$_SESSION['user_id']?$viewMsg['receiver_name']:$viewMsg['sender_name'])?></label>
        <div class="input-group mt-1">
          <textarea name="message" class="form-control" rows="3" required placeholder="Type your reply…"></textarea>
          <button type="submit" class="btn btn-primary px-3"><i class="bi bi-send"></i></button>
        </div>
      </form>
    </div>
  </div>

  <?php else: ?>
  <!-- ── INBOX ── -->
  <div id="inbox-section" class="messages-layout">
    <!-- Message list panel -->
    <div>
      <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h5><i class="bi bi-inbox"></i>Inbox</h5>
          <span class="badge bg-primary"><?=count($inbox)?></span>
        </div>
        <div class="card-body p-0">
          <?php if(empty($inbox)): ?>
            <div class="empty-state"><i class="bi bi-inbox d-block"></i><h5 class="text-muted">Inbox is empty</h5></div>
          <?php else: ?>
            <div class="msg-list">
              <?php foreach($inbox as $m): ?>
              <a href="?tab=inbox&view=<?=$m['id']?>" style="text-decoration:none;">
                <div class="msg-item <?=!$m['is_read']?'unread':''?> <?=$viewId==$m['id']?'active':''?>">
                  <div class="msg-avatar"><?=strtoupper(substr($m['sender_name'],0,1))?></div>
                  <div class="msg-info">
                    <div class="d-flex justify-content-between align-items-center">
                      <span class="msg-from" style="<?=!$m['is_read']?'font-weight:800;':''?>"><?=htmlspecialchars($m['sender_name'])?></span>
                      <span class="msg-time"><?=date('M d',strtotime($m['created_at']))?></span>
                    </div>
                    <div class="msg-subject" style="<?=!$m['is_read']?'font-weight:700;color:#2c3e50;':''?>"><?=htmlspecialchars($m['subject'])?></div>
                    <div class="msg-preview"><?=htmlspecialchars(mb_strimwidth($m['message'],0,60,'…'))?></div>
                  </div>
                  <?php if(!$m['is_read']): ?><div class="unread-badge"></div><?php endif; ?>
                </div>
              </a>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Right panel: message or placeholder -->
    <div>
      <?php if(!$viewId): ?>
        <div class="card"><div class="card-body empty-state">
          <i class="bi bi-envelope-open d-block"></i>
          <h5 class="text-muted">Select a message to read</h5>
          <p class="text-muted">Or compose a new message.</p>
          <a href="?tab=compose" class="btn btn-primary"><i class="bi bi-pencil-square me-2"></i>Compose</a>
        </div></div>
      <?php else: ?>
        <!-- Message rendered inline -->
        <div class="card">
          <div class="card-header d-flex justify-content-between align-items-center">
            <h5><i class="bi bi-chat-text"></i><?=htmlspecialchars($viewMsg['subject'])?></h5>
            <div class="d-flex gap-2">
              <form method="POST" class="d-inline"><input type="hidden" name="message_id" value="<?=$viewMsg['id']?>"><button type="submit" name="delete_message" class="btn btn-sm btn-danger" onclick="return confirm('Delete?')"><i class="bi bi-trash"></i></button></form>
            </div>
          </div>
          <div class="card-body">
            <div class="msg-view-header mb-3">
              <small>
                <strong>From:</strong> <?=htmlspecialchars($viewMsg['sender_name'])?>
                &nbsp;·&nbsp;
                <strong>To:</strong> <?=htmlspecialchars($viewMsg['receiver_name'])?>
                &nbsp;·&nbsp;
                <i class="bi bi-clock me-1"></i><?=date('M d, Y h:i A',strtotime($viewMsg['created_at']))?>
              </small>
            </div>
            <div style="max-height:350px;overflow-y:auto;">
              <div class="d-flex <?=$isSent?'justify-content-end':''?>">
                <div class="msg-bubble <?=$isSent?'sent':'received'?>">
                  <?=nl2br(htmlspecialchars($viewMsg['message']))?>
                  <div class="msg-bubble-meta"><?=$isSent?'You':htmlspecialchars($viewMsg['sender_name'])?> · <?=date('h:i A',strtotime($viewMsg['created_at']))?></div>
                </div>
              </div>
              <?php foreach($thread as $reply): $isReplySent=$reply['sender_id']==$_SESSION['user_id']; ?>
              <div class="d-flex <?=$isReplySent?'justify-content-end':''?> mt-2">
                <div class="msg-bubble <?=$isReplySent?'sent':'received'?>">
                  <?=nl2br(htmlspecialchars($reply['message']))?>
                  <div class="msg-bubble-meta"><?=$isReplySent?'You':htmlspecialchars($reply['sender_name'])?> · <?=date('h:i A',strtotime($reply['created_at']))?></div>
                </div>
              </div>
              <?php endforeach; ?>
            </div>
            <hr>
            <form method="POST" class="compose-form">
              <input type="hidden" name="send_message" value="1">
              <input type="hidden" name="receiver_id" value="<?=$isSent?$viewMsg['receiver_id']:$viewMsg['sender_id']?>">
              <input type="hidden" name="subject" value="Re: <?=htmlspecialchars($viewMsg['subject'])?>">
              <input type="hidden" name="parent_message_id" value="<?=$viewMsg['id']?>">
              <div class="input-group">
                <textarea name="message" class="form-control" rows="2" required placeholder="Type reply…"></textarea>
                <button type="submit" class="btn btn-primary px-3"><i class="bi bi-send"></i></button>
              </div>
            </form>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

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