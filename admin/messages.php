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

// Get notification count for navbar
$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$_SESSION['user_id']]);
$notificationCount = $notifStmt->fetchColumn();

// Handle reply to message
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_reply'])) {
    $parentId = (int)$_POST['parent_id'];
    $replyMessage = trim($_POST['reply_message']);
    $receiverId = (int)$_POST['receiver_id'];
    
    if (!empty($replyMessage) && $parentId > 0 && $receiverId > 0) {
        // Get original message subject
        $subjectStmt = $pdo->prepare("SELECT subject FROM messages WHERE id = ?");
        $subjectStmt->execute([$parentId]);
        $originalSubject = $subjectStmt->fetchColumn();
        $subject = "Re: " . $originalSubject;
        
        try {
            $pdo->beginTransaction();
            
            $replyStmt = $pdo->prepare("
                INSERT INTO messages (sender_id, receiver_id, subject, message, parent_message_id, created_at, is_read)
                VALUES (?, ?, ?, ?, ?, NOW(), 0)
            ");
            $replyStmt->execute([$_SESSION['user_id'], $receiverId, $subject, $replyMessage, $parentId]);
            
            // Create notification for the recipient
            createNotification($pdo, $receiverId, 'message', 'New Reply', 
                "Admin replied to your message: " . substr($replyMessage, 0, 50) . "...", 
                '../my-messages.php');
            
            $pdo->commit();
            
            $_SESSION['message_success'] = "Reply sent successfully.";
        } catch (PDOException $e) {
            $pdo->rollBack();
            $_SESSION['message_error'] = "Failed to send reply.";
            error_log("Reply error: " . $e->getMessage());
        }
    }
    header("Location: messages.php");
    exit;
}

// Mark message as read
if (isset($_GET['mark_read']) && isset($_GET['id'])) {
    $messageId = (int)$_GET['id'];
    $updateStmt = $pdo->prepare("UPDATE messages SET is_read = 1 WHERE id = ? AND receiver_id = ?");
    $updateStmt->execute([$messageId, $_SESSION['user_id']]);
    $_SESSION['message_success'] = "Message marked as read.";
    header("Location: messages.php");
    exit;
}

// Mark all as read
if (isset($_GET['mark_all_read'])) {
    $updateStmt = $pdo->prepare("UPDATE messages SET is_read = 1 WHERE receiver_id = ? AND is_read = 0");
    $updateStmt->execute([$_SESSION['user_id']]);
    $_SESSION['message_success'] = "All messages marked as read.";
    header("Location: messages.php");
    exit;
}

// Delete message
if (isset($_GET['delete']) && isset($_GET['id'])) {
    $messageId = (int)$_GET['id'];
    
    try {
        $pdo->beginTransaction();
        
        // Get sender info for notification cleanup
        $getMsg = $pdo->prepare("SELECT sender_id FROM messages WHERE id = ?");
        $getMsg->execute([$messageId]);
        $msg = $getMsg->fetch();
        
        // Delete notifications related to this message
        $delNotifs = $pdo->prepare("DELETE FROM notifications WHERE message LIKE ?");
        $delNotifs->execute(["%#$messageId%"]);
        
        // Delete replies first
        $deleteReplies = $pdo->prepare("DELETE FROM messages WHERE parent_message_id = ?");
        $deleteReplies->execute([$messageId]);
        
        // Delete main message
        $deleteStmt = $pdo->prepare("DELETE FROM messages WHERE id = ?");
        $deleteStmt->execute([$messageId]);
        
        $pdo->commit();
        $_SESSION['message_success'] = "Message and all replies deleted successfully.";
    } catch (PDOException $e) {
        $pdo->rollBack();
        $_SESSION['message_error'] = "Error deleting message.";
        error_log("Delete error: " . $e->getMessage());
    }
    
    header("Location: messages.php");
    exit;
}

// Get all messages with sender info and reply counts
$inboxStmt = $pdo->prepare("
    SELECT m.*, 
           u_sender.full_name AS sender_name,
           u_sender.email AS sender_email,
           u_sender.phone AS sender_phone,
           (SELECT COUNT(*) FROM messages WHERE parent_message_id = m.id) AS reply_count,
           (SELECT created_at FROM messages WHERE parent_message_id = m.id ORDER BY created_at DESC LIMIT 1) AS last_reply_date
    FROM messages m
    LEFT JOIN users u_sender ON m.sender_id = u_sender.id
    WHERE m.parent_message_id IS NULL
    ORDER BY 
        CASE WHEN m.is_read = 0 AND m.receiver_id = ? THEN 0 ELSE 1 END,
        m.created_at DESC
");
$inboxStmt->execute([$_SESSION['user_id']]);
$messages = $inboxStmt->fetchAll();

// Get unread count
$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$_SESSION['user_id']]);
$unreadCount = $unreadStmt->fetchColumn();

// Get recent unread messages for summary
$recentUnreadStmt = $pdo->prepare("
    SELECT m.*, u.full_name AS sender_name 
    FROM messages m
    JOIN users u ON m.sender_id = u.id
    WHERE m.receiver_id = ? AND m.is_read = 0
    ORDER BY m.created_at DESC
    LIMIT 5
");
$recentUnreadStmt->execute([$_SESSION['user_id']]);
$recentUnread = $recentUnreadStmt->fetchAll();

// Get unread messages count for other users (for notification)
$otherUnreadStmt = $pdo->prepare("
    SELECT COUNT(*) FROM messages 
    WHERE receiver_id != ? AND is_read = 0
");
$otherUnreadStmt->execute([$_SESSION['user_id']]);
$otherUnreadCount = $otherUnreadStmt->fetchColumn();

$flashSuccess = $_SESSION['message_success'] ?? '';
$flashError = $_SESSION['message_error'] ?? '';
unset($_SESSION['message_success'], $_SESSION['message_error']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Admin Messages - Bayawan Mini Hotel</title>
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
    }
    
    body {
      background: linear-gradient(135deg, rgba(0,0,0,0.7) 0%, rgba(0,0,0,0.5) 100%), 
                  url('../pics/front3.jpg') center/cover fixed;
      min-height: 100vh;
      color: var(--gray-800);
      font-family: 'Inter', sans-serif;
    }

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
      background: rgba(26, 37, 47, 0.95);
      backdrop-filter: blur(10px);
      border: 1px solid rgba(255,255,255,0.1);
      border-radius: 16px;
      padding: 0.8rem;
      margin-top: 0.5rem;
      box-shadow: 0 20px 40px rgba(0,0,0,0.3);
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
      border-radius: 60px;
      padding: 0.6rem;
      margin: 1.5rem auto 2rem;
      max-width: 800px;
      display: flex;
      justify-content: center;
      flex-wrap: wrap;
      gap: 0.4rem;
      border: 1px solid rgba(255,255,255,0.25);
      position: sticky;
      top: 10px;
      z-index: 1050;
      transition: all 0.3s ease;
      cursor: move;
      user-select: none;
      box-shadow: 0 10px 30px rgba(0,0,0,0.5);
    }

    .quick-nav-item {
      color: white;
      padding: 0.7rem 1.8rem;
      border-radius: 50px;
      text-decoration: none;
      font-weight: 700;
      font-size: 0.95rem;
      transition: all 0.3s;
      display: inline-flex;
      align-items: center;
      gap: 8px;
    }

    .quick-nav-item i {
      color: var(--primary);
    }

    .quick-nav-item:hover {
      background: var(--primary);
      color: white;
      transform: translateY(-2px);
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
      padding: 0;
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
    
    /* Message list styling */
    .message-list {
      max-height: 600px;
      overflow-y: auto;
    }
    
    .message-item {
      padding: 1.5rem;
      border-bottom: 1px solid rgba(0,0,0,0.05);
      transition: all 0.3s ease;
      cursor: pointer;
    }
    
    .message-item:hover {
      background: rgba(230, 126, 34, 0.05);
      transform: translateX(5px);
    }
    
    .message-item.unread {
      background: rgba(52, 152, 219, 0.05);
      border-left: 4px solid var(--info);
    }
    
    .message-sender {
      font-weight: 700;
      color: var(--gray-800);
      font-size: 1rem;
    }
    
    .message-sender i {
      color: var(--primary);
    }
    
    .message-subject {
      font-weight: 600;
      color: var(--gray-700);
      margin: 0.5rem 0;
      font-size: 1rem;
    }
    
    .message-preview {
      color: var(--gray-600);
      font-size: 0.9rem;
      line-height: 1.5;
    }
    
    .message-time {
      font-size: 0.8rem;
      color: var(--gray-500);
      margin-top: 0.5rem;
    }
    
    .unread-badge {
      background: linear-gradient(135deg, var(--info), #2980b9);
      color: white;
      font-size: 0.7rem;
      padding: 0.3rem 0.8rem;
      border-radius: 50px;
      font-weight: 600;
    }
    
    .reply-count {
      background: linear-gradient(135deg, #6c757d, #495057);
      color: white;
      font-size: 0.7rem;
      padding: 0.2rem 0.6rem;
      border-radius: 50px;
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
    
    .btn-outline-info {
      border: 2px solid var(--info);
      color: var(--info);
    }
    
    .btn-outline-info:hover {
      background: var(--info);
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
    
    /* Badges */
    .badge {
      padding: 0.5rem 1rem;
      border-radius: 50px;
      font-weight: 600;
      font-size: 0.75rem;
    }
    
    .badge.bg-info {
      background: linear-gradient(135deg, var(--info), #2980b9) !important;
    }
    
    .badge.bg-danger {
      background: linear-gradient(135deg, var(--danger), #c0392b) !important;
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
    
    /* Responsive */
    @media (max-width: 768px) {
      .hero h1 { font-size: 2rem; }
      .stat-card { padding: 1.5rem; }
      .stat-value { font-size: 2rem; }
      .message-item { padding: 1rem; }
      .quick-nav-item { padding: 0.5rem 1rem; font-size: 0.85rem; }
    }
  </style>
</head>
<body>

<!-- Navbar with Drawer and Notifications -->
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
              <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size: 0.6rem;" id="notificationBadge">
                <?= $notificationCount ?>
              </span>
            <?php else: ?>
              <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size: 0.6rem; display:none;" id="notificationBadge">0</span>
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
              <a class="dropdown-item active" href="messages.php">
                <i class="bi bi-envelope me-2"></i>Messages
                <?php if ($unreadCount > 0): ?>
                  <span class="badge bg-danger rounded-pill float-end"><?= $unreadCount ?></span>
                <?php endif; ?>
              </a>
            </li>
            <li><hr class="dropdown-divider"></li>
            <li>
              <a class="dropdown-item" href="rooms.php">
                <i class="bi bi-door-open me-2"></i>Rooms
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="bookings.php">
                <i class="bi bi-calendar-check me-2"></i>Bookings
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="food-orders.php">
                <i class="bi bi-egg-fried me-2"></i>Food Orders
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="payments.php">
                <i class="bi bi-cash-stack me-2"></i>Payments
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="reviews.php">
                <i class="bi bi-star me-2"></i>Reviews
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="reports.php">
                <i class="bi bi-graph-up me-2"></i>Reports
              </a>
            </li>
          </ul>
        </div>

        <!-- Admin Dropdown -->
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown">
            <i class="bi bi-person-circle"></i> <?= htmlspecialchars(explode(' ', $admin['full_name'])[0]) ?>
          </a>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item" href="profile.php"><i class="bi bi-person"></i> Profile</a></li>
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
      <i class="bi bi-envelope me-2"></i><?= $greeting ?>, Admin <?= htmlspecialchars(explode(' ', $admin['full_name'])[0]) ?>!
    </div>
    <h1 class="display-4 fw-bold">Message Center</h1>
    <p class="lead">Manage all guest communications</p>
  </div>
</section>

<!-- Quick Navigation -->
<div class="quick-nav" id="quickNav">
  <a href="#stats" class="quick-nav-item"><i class="bi bi-graph-up"></i> Overview</a>
  <a href="#inbox" class="quick-nav-item"><i class="bi bi-inbox"></i> Inbox</a>
  <a href="#unread" class="quick-nav-item"><i class="bi bi-envelope-open"></i> Unread</a>
</div>

<!-- Main Content -->
<div class="container mt-4 pb-5">

  <!-- Flash Messages -->
  <?php if ($flashSuccess): ?>
    <div class="alert alert-success alert-dismissible fade show" role="alert">
      <i class="bi bi-check-circle-fill me-2"></i>
      <?= htmlspecialchars($flashSuccess) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  <?php endif; ?>

  <?php if ($flashError): ?>
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
      <i class="bi bi-exclamation-triangle-fill me-2"></i>
      <?= htmlspecialchars($flashError) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  <?php endif; ?>

  <!-- Statistics Cards -->
  <div id="stats" class="row g-4 mb-5">
    <div class="col-md-4">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-envelope"></i>
        </div>
        <div class="stat-value"><?= count($messages) ?></div>
        <div class="stat-label">Total Conversations</div>
        <small class="text-muted">All time</small>
      </div>
    </div>
    <div class="col-md-4">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-envelope-open"></i>
        </div>
        <div class="stat-value"><?= $unreadCount ?></div>
        <div class="stat-label">Unread Messages</div>
        <small class="text-muted">Need attention</small>
      </div>
    </div>
    <div class="col-md-4">
      <div class="stat-card">
        <div class="stat-icon">
          <i class="bi bi-people"></i>
        </div>
        <div class="stat-value"><?= count(array_unique(array_column($messages, 'sender_id'))) ?></div>
        <div class="stat-label">Active Guests</div>
        <small class="text-muted">Messaged you</small>
      </div>
    </div>
  </div>

  <!-- Unread Summary (if any) -->
  <?php if (!empty($recentUnread)): ?>
    <div id="unread" class="alert alert-info mb-4">
      <i class="bi bi-info-circle-fill me-2"></i>
      <strong>You have <?= $unreadCount ?> unread message<?= $unreadCount > 1 ? 's' : '' ?>:</strong>
      <ul class="mt-2 mb-0">
        <?php foreach ($recentUnread as $urgent): ?>
          <li>
            <i class="bi bi-person-circle me-1"></i>
            <?= htmlspecialchars($urgent['sender_name']) ?>: 
            <em><?= htmlspecialchars($urgent['subject']) ?></em>
            <small class="text-muted">(<?= timeAgo($urgent['created_at']) ?>)</small>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <!-- System Stats -->
  <div class="row mb-4">
    <div class="col-md-6">
      <div class="bg-dark text-white p-3 rounded-4">
        <small><i class="bi bi-arrow-repeat me-1"></i> Real-time updates every 30s</small>
      </div>
    </div>
    <div class="col-md-6 text-end">
      <div class="bg-dark text-white p-3 rounded-4">
        <small><i class="bi bi-people me-1"></i> <?= $otherUnreadCount ?> unread messages from others</small>
      </div>
    </div>
  </div>

  <!-- Messages Card -->
  <div id="inbox" class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-inbox me-2"></i>Guest Messages</h5>
      <div>
        <?php if ($unreadCount > 0): ?>
          <a href="?mark_all_read=1" class="btn btn-sm btn-outline-light me-2" title="Mark all as read" onclick="return confirm('Mark all messages as read?')">
            <i class="bi bi-check-all"></i> Mark all read
          </a>
        <?php endif; ?>
        <span class="badge bg-info"><?= $unreadCount ?> unread</span>
      </div>
    </div>
    <div class="card-body p-0">
      <?php if (empty($messages)): ?>
        <div class="text-center py-5">
          <i class="bi bi-envelope-open fs-1 text-muted d-block mb-3"></i>
          <h5>No messages yet</h5>
          <p class="text-muted">Guest messages will appear here.</p>
          <a href="index.php" class="btn btn-primary mt-3">
            <i class="bi bi-arrow-left me-2"></i>Back to Dashboard
          </a>
        </div>
      <?php else: ?>
        <div class="message-list">
          <?php foreach ($messages as $msg): 
            $isUnread = ($msg['receiver_id'] == $_SESSION['user_id'] && $msg['is_read'] == 0);
          ?>
            <div class="message-item <?= $isUnread ? 'unread' : '' ?>" onclick="window.location.href='view-message.php?id=<?= $msg['id'] ?>'">
              <div class="d-flex justify-content-between align-items-start">
                <div class="flex-grow-1">
                  <div class="d-flex align-items-center gap-2 mb-2 flex-wrap">
                    <span class="message-sender">
                      <i class="bi bi-person-circle me-1"></i>
                      <?= htmlspecialchars($msg['sender_name'] ?? 'Unknown Guest') ?>
                    </span>
                    <small class="text-muted">(<?= $msg['sender_email'] ?>)</small>
                    <?php if ($isUnread): ?>
                      <span class="unread-badge">New</span>
                    <?php endif; ?>
                    <?php if ($msg['reply_count'] > 0): ?>
                      <span class="reply-count">
                        <i class="bi bi-chat"></i> <?= $msg['reply_count'] ?> reply<?= $msg['reply_count'] > 1 ? 's' : '' ?>
                      </span>
                    <?php endif; ?>
                  </div>
                  
                  <div class="message-subject">
                    <?= htmlspecialchars($msg['subject']) ?>
                  </div>
                  
                  <div class="message-preview">
                    <?= htmlspecialchars(substr($msg['message'], 0, 120)) ?>...
                  </div>
                  
                  <div class="message-time">
                    <i class="bi bi-clock me-1"></i><?= timeAgo($msg['created_at']) ?>
                    <?php if ($msg['last_reply_date']): ?>
                      <span class="ms-3">
                        <i class="bi bi-chat-dots me-1"></i>Last reply <?= timeAgo($msg['last_reply_date']) ?>
                      </span>
                    <?php endif; ?>
                  </div>
                </div>
                
                <div class="btn-group btn-group-sm ms-3" onclick="event.stopPropagation()">
                  <a href="view-message.php?id=<?= $msg['id'] ?>" class="btn btn-outline-info" title="View">
                    <i class="bi bi-eye"></i>
                  </a>
                  <?php if ($isUnread): ?>
                    <a href="?mark_read=1&id=<?= $msg['id'] ?>" class="btn btn-outline-success" title="Mark read" onclick="event.stopPropagation()">
                      <i class="bi bi-check"></i>
                    </a>
                  <?php endif; ?>
                  <a href="?delete=1&id=<?= $msg['id'] ?>" class="btn btn-outline-danger" title="Delete" onclick="event.stopPropagation(); return confirm('Delete this conversation?')">
                    <i class="bi bi-trash"></i>
                  </a>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Quick Actions -->
  <div class="row g-4 mt-4">
    <div class="col-md-4">
      <a href="notifications.php" class="btn btn-outline-light w-100 py-3">
        <i class="bi bi-bell me-2"></i>View Notifications
        <?php if ($notificationCount > 0): ?>
          <span class="badge bg-danger ms-2"><?= $notificationCount ?></span>
        <?php endif; ?>
      </a>
    </div>
    <div class="col-md-4">
      <a href="bookings.php" class="btn btn-outline-light w-100 py-3">
        <i class="bi bi-calendar-check me-2"></i>Manage Bookings
      </a>
    </div>
    <div class="col-md-4">
      <a href="reports.php" class="btn btn-outline-light w-100 py-3">
        <i class="bi bi-graph-up me-2"></i>View Reports
      </a>
    </div>
  </div>

  <!-- Back Button -->
  <div class="text-center mt-5">
    <a href="index.php" class="btn btn-outline-light btn-lg px-5">
      <i class="bi bi-arrow-left me-2"></i>Back to Dashboard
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

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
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
        if (e.target === quickNav || e.target.classList.contains('quick-nav')) {
            isDragging = true;
            quickNav.classList.add('dragging');
            startX = e.clientX;
            startY = e.clientY;
            const rect = quickNav.getBoundingClientRect();
            initialLeft = rect.left;
            initialTop = rect.top;
            e.preventDefault();
        }
    });

    document.addEventListener('mousemove', (e) => {
        if (!isDragging) return;
        const dx = e.clientX - startX;
        const dy = e.clientY - startY;
        let newLeft = initialLeft + dx;
        let newTop = initialTop + dy;
        const navRect = quickNav.getBoundingClientRect();
        const viewportWidth = window.innerWidth;
        const viewportHeight = window.innerHeight;
        newLeft = Math.max(10, Math.min(viewportWidth - navRect.width - 10, newLeft));
        newTop = Math.max(10, Math.min(viewportHeight - navRect.height - 10, newTop));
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

    quickNav.addEventListener('dblclick', () => {
        quickNav.style.position = '';
        quickNav.style.left = '';
        quickNav.style.top = '';
    });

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

// Real-time notification updates
function updateNotificationCount() {
    fetch('get-notification-count.php')
        .then(response => response.json())
        .then(data => {
            const badge = document.getElementById('notificationBadge');
            if (badge) {
                if (data.unread > 0) {
                    badge.textContent = data.unread;
                    badge.style.display = 'inline';
                } else {
                    badge.style.display = 'none';
                }
            }
            
            // Update message count if it changes
            const unreadBadge = document.querySelector('.dropdown-item.active .badge');
            if (unreadBadge && data.unreadMessages !== undefined) {
                unreadBadge.textContent = data.unreadMessages;
            }
        })
        .catch(error => console.error('Error updating notifications:', error));
}

// Update every 30 seconds
setInterval(updateNotificationCount, 30000);

// Mark messages as read when viewed
document.querySelectorAll('.message-item').forEach(item => {
    item.addEventListener('click', function() {
        // Optional: Add visual feedback
        this.classList.remove('unread');
    });
});
</script>
</body>
</html>