<?php
require_once 'config.php';
require_once 'functions.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php"); exit;
}

$messageId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($messageId <= 0) { header("Location: messages.php"); exit; }

// Handle reply
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reply'])) {
    $reply = trim($_POST['reply']);
    $originalId = (int)$_POST['original_id'];
    if (!empty($reply)) {
        $origStmt = $pdo->prepare("SELECT sender_id, receiver_id FROM messages WHERE id = ?");
        $origStmt->execute([$originalId]);
        $orig = $origStmt->fetch();
        $receiverId = ($orig['sender_id'] == $_SESSION['user_id']) ? $orig['receiver_id'] : $orig['sender_id'];
        $subjectStmt = $pdo->prepare("SELECT subject FROM messages WHERE id = ?");
        $subjectStmt->execute([$originalId]);
        $subject = "Re: " . $subjectStmt->fetchColumn();
        $pdo->prepare("INSERT INTO messages (sender_id, receiver_id, subject, message, parent_message_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())")
            ->execute([$_SESSION['user_id'], $receiverId, $subject, $reply, $originalId]);
        // Notify receiver
        $pdo->prepare("INSERT INTO notifications (user_id, type, title, message, link) VALUES (?, 'message', 'New Reply', ?, 'messages.php')")
            ->execute([$receiverId, "You have a new reply to: $subject"]);
        $_SESSION['message_success'] = "Reply sent successfully.";
        header("Location: view-message.php?id=" . $originalId); exit;
    }
}

// Mark as read
$pdo->prepare("UPDATE messages SET is_read = 1 WHERE id = ? AND receiver_id = ?")
    ->execute([$messageId, $_SESSION['user_id']]);

// Get main message
$stmt = $pdo->prepare("
    SELECT m.*,
           s.full_name AS sender_name, s.email AS sender_email, s.role AS sender_role,
           r.full_name AS receiver_name, r.role AS receiver_role
    FROM   messages m
    LEFT   JOIN users s ON m.sender_id   = s.id
    LEFT   JOIN users r ON m.receiver_id = r.id
    WHERE  m.id = ? AND (m.sender_id = ? OR m.receiver_id = ?)
");
$stmt->execute([$messageId, $_SESSION['user_id'], $_SESSION['user_id']]);
$message = $stmt->fetch();
if (!$message) { header("Location: messages.php"); exit; }

// Get replies
$repliesStmt = $pdo->prepare("
    SELECT m.*, s.full_name AS sender_name, s.role AS sender_role
    FROM   messages m
    LEFT   JOIN users s ON m.sender_id = s.id
    WHERE  m.parent_message_id = ?
    ORDER  BY m.created_at ASC
");
$repliesStmt->execute([$messageId]);
$replies = $repliesStmt->fetchAll();

// Current user info
$userStmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$userStmt->execute([$_SESSION['user_id']]);
$user = $userStmt->fetch();

// Unread counts
$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$_SESSION['user_id']]);
$unreadCount = (int)$unreadStmt->fetchColumn();

$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$_SESSION['user_id']]);
$notificationCount = (int)$notifStmt->fetchColumn();

$flashSuccess = $_SESSION['message_success'] ?? '';
unset($_SESSION['message_success']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>View Message – Bayawan Mini Hotel</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root{
      --primary:#e67e22;--primary-dark:#d35400;--primary-light:#f39c12;
      --secondary:#2c3e50;--secondary-dark:#1a252f;--secondary-light:#34495e;
    }
    body{
      background:linear-gradient(135deg,rgba(0,0,0,.7),rgba(0,0,0,.5)),
                 url('pics/new.jpg') center/cover no-repeat fixed;
      min-height:100vh; font-family:'Inter',sans-serif; color:#343a40;
    }

    /* ── Navbar ── */
    .navbar{position:relative;z-index:1060;}
    .dropdown-menu{background:rgba(26,37,47,.96);backdrop-filter:blur(10px);border:1px solid rgba(255,255,255,.1);border-radius:16px;padding:.8rem;margin-top:.5rem;z-index:1080!important;}
    .dropdown-item{color:rgba(255,255,255,.85);padding:.7rem 1.2rem;border-radius:12px;transition:all .3s;}
    .dropdown-item:hover{background:rgba(230,126,34,.15);color:#fff;transform:translateX(5px);}
    .dropdown-item i{color:var(--primary);width:1.5rem;}
    .dropdown-divider{border-top:1px solid rgba(255,255,255,.1);}

    /* ── Hero ── */
    .hero{min-height:22vh;display:flex;align-items:center;justify-content:center;text-align:center;color:#fff;position:relative;}
    .hero::before{content:"";position:absolute;inset:0;background:linear-gradient(to bottom,rgba(0,0,0,.3),rgba(0,0,0,.5));pointer-events:none;}
    .hero-content{max-width:800px;padding:2rem;position:relative;z-index:2;}
    .hero-badge{background:rgba(230,126,34,.2);backdrop-filter:blur(10px);padding:.5rem 1.5rem;border-radius:50px;display:inline-block;margin-bottom:1rem;border:1px solid rgba(255,255,255,.15);font-weight:500;}
    .hero h1{font-size:2.5rem;font-weight:800;text-shadow:2px 2px 20px rgba(0,0,0,.3);}
    .hero .lead{opacity:.9;font-weight:300;}

    /* ── Card ── */
    .card{background:rgba(255,255,255,.95);border:none;border-radius:20px;box-shadow:0 15px 35px rgba(0,0,0,.15);overflow:hidden;transition:all .3s;margin-bottom:1.5rem;}
    .card:hover{transform:translateY(-3px);box-shadow:0 25px 45px rgba(230,126,34,.2);}
    .card-header{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;font-weight:600;padding:1.2rem 1.5rem;border-bottom:3px solid var(--primary);}
    .card-header h5{margin:0;display:flex;align-items:center;gap:10px;font-weight:700;}
    .card-header i{color:var(--primary);}
    .card-body{padding:1.5rem;}
    .card-footer{background:rgba(255,255,255,.5);border-top:1px solid rgba(0,0,0,.05);padding:1rem 1.5rem;}

    /* ── Thread meta bar ── */
    .thread-meta{background:rgba(230,126,34,.06);border-radius:12px;padding:1rem 1.2rem;margin-bottom:1.5rem;border-left:4px solid var(--primary);display:flex;flex-wrap:wrap;gap:.6rem 2rem;align-items:center;}
    .thread-meta .meta-item{font-size:.85rem;color:#495057;}
    .thread-meta .meta-item strong{color:var(--secondary);}
    .role-pill{display:inline-block;padding:.15rem .6rem;border-radius:50px;font-size:.68rem;font-weight:700;color:#fff;}
    .rp-admin{background:#e74c3c;}
    .rp-staff{background:#3498db;}
    .rp-guest{background:#27ae60;}

    /* ── Message bubbles ── */
    .msg-bubble{border-radius:18px;padding:1.1rem 1.3rem;margin-bottom:1rem;max-width:85%;position:relative;}
    .msg-bubble.sent{
      background:linear-gradient(135deg,rgba(230,126,34,.12),rgba(211,84,0,.08));
      border-left:4px solid var(--primary);
      margin-left:auto;
    }
    .msg-bubble.received{
      background:rgba(52,152,219,.08);
      border-left:4px solid #3498db;
    }
    .msg-bubble .bubble-header{display:flex;justify-content:space-between;align-items:center;margin-bottom:.5rem;flex-wrap:wrap;gap:.3rem;}
    .msg-bubble .bubble-from{font-weight:700;color:var(--secondary);font-size:.9rem;}
    .msg-bubble .bubble-time{font-size:.76rem;color:#adb5bd;}
    .msg-bubble .bubble-body{color:#343a40;line-height:1.6;font-size:.9rem;white-space:pre-wrap;}
    .msg-bubble.sent .bubble-from{color:var(--primary-dark);}

    /* ── Reply section ── */
    .reply-section{background:rgba(255,255,255,.95);border-radius:20px;padding:1.5rem;box-shadow:0 10px 25px rgba(0,0,0,.1);}
    .reply-section h6{font-weight:700;color:var(--secondary);margin-bottom:1rem;display:flex;align-items:center;gap:.5rem;}
    .reply-section h6 i{color:var(--primary);}
    .reply-section textarea{border-radius:12px;border:2px solid rgba(0,0,0,.08);padding:.8rem 1rem;font-size:.9rem;transition:all .3s;}
    .reply-section textarea:focus{border-color:var(--primary);box-shadow:0 0 0 4px rgba(230,126,34,.1);}

    /* ── Buttons ── */
    .btn{border-radius:50px;font-weight:600;padding:.55rem 1.4rem;transition:all .3s;}
    .btn-primary{background:linear-gradient(135deg,var(--primary),var(--primary-dark));border:none;}
    .btn-primary:hover{transform:translateY(-2px);box-shadow:0 10px 20px rgba(230,126,34,.4);}
    .btn-outline-secondary{border:2px solid #ced4da;color:#495057;}
    .btn-outline-secondary:hover{background:#f8f9fa;border-color:#adb5bd;}
    .btn-outline-light{border:2px solid rgba(255,255,255,.5);color:#fff;}
    .btn-outline-light:hover{background:rgba(255,255,255,.15);}
    .btn-sm{padding:.35rem .9rem;font-size:.8rem;}

    /* ── Thread counter ── */
    .reply-count-badge{background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff;padding:.2rem .7rem;border-radius:50px;font-size:.75rem;font-weight:700;}

    /* ── Developer credit ── */
    .developer-credit{text-align:center;margin-top:4rem;color:rgba(255,255,255,.6);font-size:.9rem;padding-top:1.5rem;border-top:1px solid rgba(255,255,255,.1);}
    .developer-credit i.bi-heart-fill{color:#e74c3c;animation:heartbeat 1.5s ease infinite;}
    .developer-credit strong{color:var(--primary);}
    @keyframes heartbeat{0%,100%{transform:scale(1)}25%{transform:scale(1.1)}35%{transform:scale(1.15)}45%{transform:scale(1.1)}}

    @media(max-width:768px){
      .hero h1{font-size:2rem;}
      .msg-bubble{max-width:95%;}
    }
  </style>
</head>
<body>

<!-- ── Navbar ── -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand fw-bold" href="dashboard.php"><i class="bi bi-building me-2"></i>BAYAWAN MINI HOTEL</a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav"><span class="navbar-toggler-icon"></span></button>
    <div class="collapse navbar-collapse" id="navbarNav">
      <div class="navbar-nav ms-auto align-items-center">
        <div class="nav-item position-relative me-2">
          <a class="nav-link" href="notifications.php"><i class="bi bi-bell"></i>
            <?php if($notificationCount>0):?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.6rem;"><?=$notificationCount?></span><?php endif;?>
          </a>
        </div>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"><i class="bi bi-grid-3x3-gap-fill"></i> Menu</a>
          <ul class="dropdown-menu dropdown-menu-end">
            <?php if($_SESSION['role']==='admin'):?>
              <li><a class="dropdown-item" href="admin/index.php"><i class="bi bi-shield-lock me-2"></i>Admin Panel</a></li>
              <li><hr class="dropdown-divider"></li>
            <?php endif;?>
            <li><a class="dropdown-item" href="profile.php"><i class="bi bi-person me-2"></i>Profile</a></li>
            <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
            <li><a class="dropdown-item" href="my-bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings</a></li>
            <li>
              <a class="dropdown-item active" href="messages.php"><i class="bi bi-envelope me-2"></i>Messages
                <?php if($unreadCount>0):?><span class="badge bg-danger rounded-pill float-end"><?=$unreadCount?></span><?php endif;?>
              </a>
            </li>
            <li><a class="dropdown-item" href="reviews.php"><i class="bi bi-star me-2"></i>My Reviews</a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item text-danger" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
          </ul>
        </div>
      </div>
    </div>
  </div>
</nav>

<!-- ── Hero ── -->
<section class="hero">
  <div class="hero-content">
    <div class="hero-badge"><i class="bi bi-envelope-open me-1"></i>Message Thread</div>
    <h1 class="fw-bold"><?=htmlspecialchars($message['subject'])?></h1>
    <p class="lead mt-2"><?=count($replies)?> repl<?=count($replies)===1?'y':'ies'?> · <?=date('M d, Y',strtotime($message['created_at']))?></p>
  </div>
</section>

<div class="container mt-4 pb-5">

  <!-- Flash message -->
  <?php if($flashSuccess):?>
    <div class="alert alert-success alert-dismissible fade show">
      <i class="bi bi-check-circle-fill me-2"></i><?=htmlspecialchars($flashSuccess)?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
  <?php endif;?>

  <!-- Back button -->
  <div class="mb-3">
    <a href="messages.php" class="btn btn-outline-light btn-sm"><i class="bi bi-arrow-left me-1"></i>Back to Messages</a>
  </div>

  <!-- ── Main card ── -->
  <div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-chat-text"></i><?=htmlspecialchars($message['subject'])?></h5>
      <span class="reply-count-badge"><?=count($replies)+1?> message<?=(count($replies)+1)!==1?'s':''?></span>
    </div>
    <div class="card-body">

      <!-- Thread meta -->
      <div class="thread-meta">
        <div class="meta-item">
          <strong>From:</strong> <?=htmlspecialchars($message['sender_name'])?>
          <span class="role-pill rp-<?=$message['sender_role']?> ms-1"><?=ucfirst($message['sender_role'])?></span>
        </div>
        <div class="meta-item">
          <strong>To:</strong> <?=htmlspecialchars($message['receiver_name'])?>
          <span class="role-pill rp-<?=$message['receiver_role']?> ms-1"><?=ucfirst($message['receiver_role'])?></span>
        </div>
        <div class="meta-item">
          <i class="bi bi-clock me-1"></i><?=date('M d, Y h:i A',strtotime($message['created_at']))?>
        </div>
      </div>

      <!-- Original message -->
      <?php $isSent = $message['sender_id'] == $_SESSION['user_id']; ?>
      <div class="msg-bubble <?=$isSent?'sent':'received'?>">
        <div class="bubble-header">
          <span class="bubble-from">
            <?=$isSent?'You':htmlspecialchars($message['sender_name'])?>
            <?php if(!$isSent):?>
              <span class="role-pill rp-<?=$message['sender_role']?> ms-1"><?=ucfirst($message['sender_role'])?></span>
            <?php endif;?>
          </span>
          <span class="bubble-time"><i class="bi bi-clock me-1"></i><?=date('M d, Y h:i A',strtotime($message['created_at']))?></span>
        </div>
        <div class="bubble-body"><?=nl2br(htmlspecialchars($message['message']))?></div>
      </div>

      <!-- Replies -->
      <?php if(!empty($replies)):?>
        <div class="d-flex align-items-center gap-2 my-3">
          <hr class="flex-grow-1 m-0">
          <small class="text-muted fw-600"><?=count($replies)?> repl<?=count($replies)===1?'y':'ies'?></small>
          <hr class="flex-grow-1 m-0">
        </div>
        <?php foreach($replies as $rep): $repSent = $rep['sender_id'] == $_SESSION['user_id']; ?>
        <div class="msg-bubble <?=$repSent?'sent':'received'?>">
          <div class="bubble-header">
            <span class="bubble-from">
              <?=$repSent?'You':htmlspecialchars($rep['sender_name'])?>
              <?php if(!$repSent):?>
                <span class="role-pill rp-<?=$rep['sender_role']?> ms-1"><?=ucfirst($rep['sender_role'])?></span>
              <?php endif;?>
            </span>
            <span class="bubble-time"><i class="bi bi-clock me-1"></i><?=date('M d, Y h:i A',strtotime($rep['created_at']))?></span>
          </div>
          <div class="bubble-body"><?=nl2br(htmlspecialchars($rep['message']))?></div>
        </div>
        <?php endforeach;?>
      <?php endif;?>

    </div>
  </div>

  <!-- ── Reply ── -->
  <div class="reply-section">
    <h6><i class="bi bi-reply-fill"></i>Write a Reply</h6>
    <form method="POST">
      <input type="hidden" name="original_id" value="<?=$messageId?>">
      <div class="mb-3">
        <textarea name="reply" class="form-control w-100" rows="4"
                  placeholder="Type your reply here…" required></textarea>
      </div>
      <div class="d-flex gap-2">
        <button type="submit" class="btn btn-primary"><i class="bi bi-send me-2"></i>Send Reply</button>
        <a href="messages.php" class="btn btn-outline-secondary">Cancel</a>
      </div>
    </form>
  </div>

  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i>
    by <strong>Klyde M Castro</strong> · <?=date('Y')?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
setTimeout(()=>document.querySelectorAll('.alert').forEach(el=>bootstrap.Alert.getOrCreateInstance(el).close()),5000);
</script>
</body>
</html>