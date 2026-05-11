<?php
require_once '../config.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../login.php");
    exit;
}

$messageId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($messageId <= 0) {
    header("Location: messages.php");
    exit;
}

// Handle reply
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_reply'])) {
    $replyMessage = trim($_POST['reply_message']);
    $receiverId = (int)$_POST['receiver_id'];
    $parentId = (int)$_POST['parent_id'];
    
    if (!empty($replyMessage) && $receiverId > 0 && $parentId > 0) {
        // Get original message subject
        $subjectStmt = $pdo->prepare("SELECT subject FROM messages WHERE id = ?");
        $subjectStmt->execute([$parentId]);
        $originalSubject = $subjectStmt->fetchColumn();
        $subject = "Re: " . $originalSubject;
        
        try {
            $replyStmt = $pdo->prepare("
                INSERT INTO messages (sender_id, receiver_id, subject, message, parent_message_id, created_at, is_read)
                VALUES (?, ?, ?, ?, ?, NOW(), 0)
            ");
            $replyStmt->execute([$_SESSION['user_id'], $receiverId, $subject, $replyMessage, $parentId]);
            
            $_SESSION['message_success'] = "Reply sent successfully.";
            header("Location: view-message.php?id=" . $parentId);
            exit;
        } catch (PDOException $e) {
            $error = "Failed to send reply. Please try again.";
            error_log("Reply error: " . $e->getMessage());
        }
    }
}

// Mark message as read
$updateStmt = $pdo->prepare("UPDATE messages SET is_read = 1 WHERE id = ? AND receiver_id = ?");
$updateStmt->execute([$messageId, $_SESSION['user_id']]);

// Get main message
$stmt = $pdo->prepare("
    SELECT m.*, 
           u_sender.full_name AS sender_name,
           u_sender.email AS sender_email,
           u_sender.phone AS sender_phone,
           u_receiver.full_name AS receiver_name
    FROM messages m
    LEFT JOIN users u_sender ON m.sender_id = u_sender.id
    LEFT JOIN users u_receiver ON m.receiver_id = u_receiver.id
    WHERE m.id = ?
");
$stmt->execute([$messageId]);
$message = $stmt->fetch();

if (!$message) {
    $_SESSION['message_error'] = "Message not found.";
    header("Location: messages.php");
    exit;
}

// Get all replies
$repliesStmt = $pdo->prepare("
    SELECT m.*, 
           u_sender.full_name AS sender_name,
           u_sender.email AS sender_email
    FROM messages m
    LEFT JOIN users u_sender ON m.sender_id = u_sender.id
    WHERE m.parent_message_id = ?
    ORDER BY m.created_at ASC
");
$repliesStmt->execute([$messageId]);
$replies = $repliesStmt->fetchAll();

// Get user info for quick stats
$userStmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$userStmt->execute([$message['sender_id']]);
$guestInfo = $userStmt->fetch();

// Get guest's booking history
$bookingStmt = $pdo->prepare("
    SELECT COUNT(*) as total_bookings, SUM(total_price) as total_spent
    FROM bookings 
    WHERE user_id = ?
");
$bookingStmt->execute([$message['sender_id']]);
$bookingStats = $bookingStmt->fetch();

$flashSuccess = $_SESSION['message_success'] ?? '';
$flashError = $_SESSION['message_error'] ?? $error ?? '';
unset($_SESSION['message_success'], $_SESSION['message_error']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>View Message - Cebu Mini Hotel Admin</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <style>
    :root {
      --primary: #e67e22;
      --dark: #2c3e50;
      --light-bg: rgba(255, 255, 255, 0.92);
      --success: #27ae60;
      --danger: #e74c3c;
      --warning: #f39c12;
      --info: #3498db;
    }
    body {
      background: linear-gradient(rgba(0,0,0,0.55), rgba(0,0,0,0.55)), 
                  url('../pics/front3.jpg') center/cover fixed;
      min-height: 100vh;
      color: #333;
      font-family: 'Segoe UI', sans-serif;
    }
    .navbar { 
      background-color: rgba(44, 62, 80, 0.92) !important; 
      backdrop-filter: blur(6px); 
    }
    .navbar-brand {
      font-weight: 700;
      font-size: 1.5rem;
      color: white !important;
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
      font-size: 2.2rem;
      font-weight: 700;
      text-shadow: 2px 2px 4px rgba(0,0,0,0.3);
    }
    .card { 
      background: var(--light-bg); 
      backdrop-filter: blur(8px); 
      border: none; 
      border-radius: 16px; 
      box-shadow: 0 12px 40px rgba(0,0,0,0.25); 
      overflow: hidden;
      margin-bottom: 1.5rem;
    }
    .card-header { 
      background: linear-gradient(135deg, var(--dark), #34495e);
      color: white; 
      font-weight: 600;
      padding: 1rem 1.5rem;
      border-bottom: 3px solid var(--primary);
    }
    .card-header h4, .card-header h5 {
      margin: 0;
      display: flex;
      align-items: center;
      gap: 10px;
    }
    
    /* Message bubbles */
    .message-bubble {
      background: white;
      border-radius: 18px;
      padding: 1.2rem;
      margin-bottom: 1rem;
      box-shadow: 0 2px 8px rgba(0,0,0,0.1);
      position: relative;
      max-width: 85%;
    }
    .message-bubble.sent {
      background: rgba(230, 126, 34, 0.1);
      border-left: 4px solid var(--primary);
      margin-left: auto;
    }
    .message-bubble.received {
      background: rgba(52, 152, 219, 0.1);
      border-left: 4px solid var(--info);
    }
    .message-meta {
      font-size: 0.8rem;
      color: #666;
      display: flex;
      justify-content: space-between;
      margin-bottom: 0.5rem;
    }
    .message-sender {
      font-weight: 600;
      color: var(--dark);
    }
    .message-time {
      color: #999;
    }
    .message-content {
      font-size: 1rem;
      line-height: 1.6;
      white-space: pre-wrap;
    }
    
    /* Quick stats */
    .stat-card {
      background: rgba(255,255,255,0.95);
      border-radius: 12px;
      padding: 1rem;
      text-align: center;
      border-bottom: 3px solid var(--primary);
    }
    .stat-value {
      font-size: 1.5rem;
      font-weight: 700;
      color: var(--primary);
    }
    .stat-label {
      color: var(--dark);
      font-size: 0.8rem;
    }
    
    /* Reply form */
    .reply-form {
      background: rgba(255,255,255,0.5);
      border-radius: 16px;
      padding: 1.5rem;
      margin-top: 1rem;
    }
    .form-control, .form-select {
      border-radius: 12px;
      padding: 0.6rem 1rem;
      border: 1px solid rgba(0,0,0,0.1);
    }
    .form-control:focus, .form-select:focus {
      border-color: var(--primary);
      box-shadow: 0 0 0 0.25rem rgba(230, 126, 34, 0.25);
    }
    
    .btn-primary { 
      background-color: var(--primary); 
      border: none; 
    }
    .btn-primary:hover { 
      background-color: #d35400; 
      transform: translateY(-2px);
      box-shadow: 0 4px 12px rgba(230, 126, 34, 0.3);
    }
    
    /* Alert animations */
    .alert {
      animation: slideDown 0.5s ease;
    }
    @keyframes slideDown {
      from {
        opacity: 0;
        transform: translateY(-10px);
      }
      to {
        opacity: 1;
        transform: translateY(0);
      }
    }
    
    /* Developer credit */
    .developer-credit {
      text-align: center;
      margin: 4rem auto 2rem;
      color: rgba(255,255,255,0.65);
      font-size: 0.9rem;
      padding-top: 1.5rem;
      border-top: 1px solid rgba(255,255,255,0.18);
      max-width: 800px;
    }
    .developer-credit i {
      color: #e74c3c;
      font-size: 1rem;
      margin-right: 4px;
    }
    .developer-credit strong {
      color: var(--primary);
      font-weight: 600;
    }
  </style>
</head>
<body>

<!-- Navbar -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand" href="index.php">
      <i class="bi bi-building me-2"></i>CEBU MINI HOTEL ADMIN
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="navbarNav">
      <div class="navbar-nav ms-auto">
        <a class="nav-link" href="index.php">
          <i class="bi bi-speedometer2 me-1"></i>Dashboard
        </a>
        <a class="nav-link" href="rooms.php">
          <i class="bi bi-door-open me-1"></i>Rooms
        </a>
        <a class="nav-link" href="bookings.php">
          <i class="bi bi-calendar-check me-1"></i>Bookings
        </a>
        <a class="nav-link" href="payments.php">
          <i class="bi bi-cash-stack me-1"></i>Payments
        </a>
        <a class="nav-link active" href="messages.php">
          <i class="bi bi-envelope me-1"></i>Messages
        </a>
        <a class="nav-link" href="food-orders.php">
          <i class="bi bi-egg-fried me-1"></i>Food Orders
        </a>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown">
            <i class="bi bi-person-circle me-1"></i>Admin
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
    <h1>Message Conversation</h1>
    <p class="lead">View and reply to guest messages</p>
  </div>
</section>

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

  <div class="row">
    <!-- Main Message Column -->
    <div class="col-lg-8">
      <!-- Original Message -->
      <div class="card mb-4">
        <div class="card-header">
          <h5><i class="bi bi-chat-dots me-2"></i>Conversation</h5>
        </div>
        <div class="card-body">
          <!-- Original message -->
          <div class="message-bubble <?= ($message['sender_id'] == $_SESSION['user_id']) ? 'sent' : 'received' ?>">
            <div class="message-meta">
              <span class="message-sender">
                <i class="bi bi-person-circle me-1"></i>
                <?= htmlspecialchars($message['sender_name'] ?? 'Guest') ?>
                <small class="text-muted">(<?= $message['sender_email'] ?>)</small>
              </span>
              <span class="message-time">
                <i class="bi bi-clock me-1"></i><?= date('M d, Y h:i A', strtotime($message['created_at'])) ?>
              </span>
            </div>
            <div class="message-content">
              <?= nl2br(htmlspecialchars($message['message'])) ?>
            </div>
          </div>

          <!-- Replies -->
          <?php if (!empty($replies)): ?>
            <?php foreach ($replies as $reply): ?>
              <div class="message-bubble <?= ($reply['sender_id'] == $_SESSION['user_id']) ? 'sent' : 'received' ?>">
                <div class="message-meta">
                  <span class="message-sender">
                    <i class="bi bi-person-circle me-1"></i>
                    <?= htmlspecialchars($reply['sender_name'] ?? 'Staff') ?>
                  </span>
                  <span class="message-time">
                    <i class="bi bi-clock me-1"></i><?= date('M d, Y h:i A', strtotime($reply['created_at'])) ?>
                  </span>
                </div>
                <div class="message-content">
                  <?= nl2br(htmlspecialchars($reply['message'])) ?>
                </div>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>

          <!-- Reply Form -->
          <div class="reply-form">
            <h6 class="fw-bold mb-3"><i class="bi bi-reply me-2"></i>Reply to Guest</h6>
            <form method="POST">
              <input type="hidden" name="parent_id" value="<?= $messageId ?>">
              <input type="hidden" name="receiver_id" value="<?= $message['sender_id'] ?>">
              
              <div class="mb-3">
                <textarea name="reply_message" class="form-control" rows="4" 
                          placeholder="Type your reply here..." required></textarea>
              </div>
              
              <div class="d-flex gap-2">
                <button type="submit" name="send_reply" class="btn btn-primary">
                  <i class="bi bi-send me-2"></i>Send Reply
                </button>
                <a href="messages.php" class="btn btn-outline-secondary">
                  <i class="bi bi-arrow-left me-2"></i>Back to Messages
                </a>
              </div>
            </form>
          </div>
        </div>
      </div>
    </div>

    <!-- Guest Information Sidebar -->
    <div class="col-lg-4">
      <!-- Guest Details Card -->
      <div class="card mb-4">
        <div class="card-header">
          <h5><i class="bi bi-person-circle me-2"></i>Guest Information</h5>
        </div>
        <div class="card-body">
          <div class="text-center mb-3">
            <div class="bg-primary text-white rounded-circle d-inline-flex align-items-center justify-content-center" 
                 style="width: 80px; height: 80px; font-size: 2rem;">
              <?= strtoupper(substr($message['sender_name'] ?? 'G', 0, 1)) ?>
            </div>
            <h5 class="mt-2"><?= htmlspecialchars($message['sender_name'] ?? 'Guest') ?></h5>
            <span class="badge bg-info">Guest</span>
          </div>

          <div class="mb-3">
            <div class="info-label fw-bold text-muted small">Email Address</div>
            <div class="d-flex align-items-center gap-2">
              <i class="bi bi-envelope"></i>
              <a href="mailto:<?= $message['sender_email'] ?>" class="text-decoration-none">
                <?= htmlspecialchars($message['sender_email']) ?>
              </a>
            </div>
          </div>

          <?php if (!empty($message['sender_phone'])): ?>
            <div class="mb-3">
              <div class="info-label fw-bold text-muted small">Phone Number</div>
              <div class="d-flex align-items-center gap-2">
                <i class="bi bi-telephone"></i>
                <a href="tel:<?= $message['sender_phone'] ?>" class="text-decoration-none">
                  <?= htmlspecialchars($message['sender_phone']) ?>
                </a>
              </div>
            </div>
          <?php endif; ?>

          <?php if ($guestInfo && !empty($guestInfo['address'])): ?>
            <div class="mb-3">
              <div class="info-label fw-bold text-muted small">Address</div>
              <div class="d-flex gap-2">
                <i class="bi bi-house"></i>
                <span><?= nl2br(htmlspecialchars($guestInfo['address'])) ?></span>
              </div>
            </div>
          <?php endif; ?>

          <div class="mb-3">
            <div class="info-label fw-bold text-muted small">Member Since</div>
            <div class="d-flex gap-2">
              <i class="bi bi-calendar"></i>
              <span><?= $guestInfo ? date('F d, Y', strtotime($guestInfo['created_at'])) : 'N/A' ?></span>
            </div>
          </div>
        </div>
      </div>

      <!-- Guest Stats Card -->
      <div class="card mb-4">
        <div class="card-header">
          <h5><i class="bi bi-graph-up me-2"></i>Guest Statistics</h5>
        </div>
        <div class="card-body">
          <div class="row g-3">
            <div class="col-6">
              <div class="stat-card">
                <i class="bi bi-calendar-check fs-3 text-primary"></i>
                <div class="stat-value"><?= $bookingStats['total_bookings'] ?? 0 ?></div>
                <div class="stat-label">Total Bookings</div>
              </div>
            </div>
            <div class="col-6">
              <div class="stat-card">
                <i class="bi bi-cash-stack fs-3 text-success"></i>
                <div class="stat-value">₱<?= number_format($bookingStats['total_spent'] ?? 0, 0) ?></div>
                <div class="stat-label">Total Spent</div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Quick Actions Card -->
      <div class="card">
        <div class="card-header">
          <h5><i class="bi bi-gear me-2"></i>Quick Actions</h5>
        </div>
        <div class="card-body">
          <div class="d-grid gap-2">
            <a href="bookings.php?search=<?= $message['sender_email'] ?>" class="btn btn-outline-primary">
              <i class="bi bi-calendar-check me-2"></i>View Guest Bookings
            </a>
            <a href="payments.php?search=<?= $message['sender_email'] ?>" class="btn btn-outline-success">
              <i class="bi bi-cash-stack me-2"></i>View Payments
            </a>
            <a href="mailto:<?= $message['sender_email'] ?>" class="btn btn-outline-info">
              <i class="bi bi-envelope me-2"></i>Send Email
            </a>
            <a href="messages.php" class="btn btn-outline-secondary">
              <i class="bi bi-arrow-left me-2"></i>Back to Inbox
            </a>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- Developer Credit -->
  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> 
    Developed by <strong>Klyde M Castro</strong> 
    <?= date("Y") ?> • 
    <i class="bi bi-telephone-fill me-1" style="font-size: 0.9rem;"></i> 0977 022 2489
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