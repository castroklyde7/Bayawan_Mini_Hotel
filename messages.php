<?php
require_once 'config.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

// Get user information
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

if (!$user) {
    session_destroy();
    header("Location: login.php");
    exit;
}

// Get unread messages count for navbar
$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$_SESSION['user_id']]);
$unreadCount = $unreadStmt->fetchColumn();

// Get notifications count
$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$_SESSION['user_id']]);
$notificationCount = $notifStmt->fetchColumn();

// CHECK IF USER HAS ACTIVE CHECK-IN (for food button visibility)
$today = date('Y-m-d');
$activeBookingStmt = $pdo->prepare("
    SELECT COUNT(*) FROM bookings 
    WHERE user_id = ? 
    AND status IN ('checked_in') 
    AND check_in <= ? 
    AND check_out > ?
");
$activeBookingStmt->execute([$_SESSION['user_id'], $today, $today]);
$hasActiveBooking = $activeBookingStmt->fetchColumn() > 0;

// Get current active booking details if any
if ($hasActiveBooking) {
    $activeBookingDetails = $pdo->prepare("
        SELECT b.*, r.room_number, r.room_type, r.floor
        FROM bookings b
        LEFT JOIN rooms r ON b.room_id = r.id
        WHERE b.user_id = ? 
        AND b.status = 'checked_in' 
        AND b.check_in <= ? 
        AND b.check_out > ?
        LIMIT 1
    ");
    $activeBookingDetails->execute([$_SESSION['user_id'], $today, $today]);
    $activeBooking = $activeBookingDetails->fetch();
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

// Mark message as read
if (isset($_GET['mark_read']) && isset($_GET['id'])) {
    $messageId = (int)$_GET['id'];
    
    // Verify the message belongs to the user
    $checkStmt = $pdo->prepare("SELECT id FROM messages WHERE id = ? AND receiver_id = ?");
    $checkStmt->execute([$messageId, $_SESSION['user_id']]);
    
    if ($checkStmt->fetch()) {
        $updateStmt = $pdo->prepare("UPDATE messages SET is_read = 1 WHERE id = ?");
        $updateStmt->execute([$messageId]);
        
        // Create notification
        $notifStmt = $pdo->prepare("
            INSERT INTO notifications (user_id, type, title, message, link)
            VALUES (?, 'message', 'Message Read', ?, 'messages.php')
        ");
        $notifStmt->execute([$_SESSION['user_id'], "Message #$messageId has been marked as read."]);
        
        $_SESSION['message_success'] = "Message marked as read.";
    }
    
    header("Location: messages.php");
    exit;
}

// Mark all as read
if (isset($_GET['mark_all_read'])) {
    $updateStmt = $pdo->prepare("UPDATE messages SET is_read = 1 WHERE receiver_id = ? AND is_read = 0");
    $updateStmt->execute([$_SESSION['user_id']]);
    
    // Create notification
    $notifStmt = $pdo->prepare("
        INSERT INTO notifications (user_id, type, title, message, link)
        VALUES (?, 'message', 'All Messages Read', 'All unread messages have been marked as read.', 'messages.php')
    ");
    $notifStmt->execute([$_SESSION['user_id']]);
    
    $_SESSION['message_success'] = "All messages marked as read.";
    header("Location: messages.php");
    exit;
}

// Delete message
if (isset($_GET['delete']) && isset($_GET['id'])) {
    $messageId = (int)$_GET['id'];
    
    // Verify the message belongs to the user (either sender or receiver)
    $checkStmt = $pdo->prepare("SELECT id, sender_id, receiver_id FROM messages WHERE id = ? AND (sender_id = ? OR receiver_id = ?)");
    $checkStmt->execute([$messageId, $_SESSION['user_id'], $_SESSION['user_id']]);
    
    if ($checkStmt->fetch()) {
        try {
            $pdo->beginTransaction();
            
            // Delete message attachments first
            $deleteAttachments = $pdo->prepare("DELETE FROM message_attachments WHERE message_id = ? OR message_id IN (SELECT id FROM messages WHERE parent_message_id = ?)");
            $deleteAttachments->execute([$messageId, $messageId]);
            
            // Delete replies first
            $deleteReplies = $pdo->prepare("DELETE FROM messages WHERE parent_message_id = ?");
            $deleteReplies->execute([$messageId]);
            
            // Delete main message
            $deleteStmt = $pdo->prepare("DELETE FROM messages WHERE id = ?");
            $deleteStmt->execute([$messageId]);
            
            $pdo->commit();
            
            // Create notification
            $notifStmt = $pdo->prepare("
                INSERT INTO notifications (user_id, type, title, message, link)
                VALUES (?, 'message', 'Message Deleted', ?, 'messages.php')
            ");
            $notifStmt->execute([$_SESSION['user_id'], "Message #$messageId has been deleted."]);
            
            $_SESSION['message_success'] = "Message and all replies deleted successfully.";
        } catch (PDOException $e) {
            $pdo->rollBack();
            $_SESSION['message_error'] = "Error deleting message.";
            error_log("Delete error: " . $e->getMessage());
        }
    } else {
        $_SESSION['message_error'] = "You don't have permission to delete this message.";
    }
    
    header("Location: messages.php");
    exit;
}

// Get user's messages with full details
$inboxStmt = $pdo->prepare("
    SELECT m.*, 
           u_sender.full_name AS sender_name,
           u_sender.email AS sender_email,
           u_receiver.full_name AS receiver_name,
           u_receiver.email AS receiver_email,
           (SELECT COUNT(*) FROM messages WHERE parent_message_id = m.id) AS reply_count,
           (SELECT created_at FROM messages WHERE parent_message_id = m.id ORDER BY created_at DESC LIMIT 1) AS last_reply_date,
           (SELECT COUNT(*) FROM message_attachments WHERE message_id = m.id) AS attachment_count
    FROM messages m
    LEFT JOIN users u_sender ON m.sender_id = u_sender.id
    LEFT JOIN users u_receiver ON m.receiver_id = u_receiver.id
    WHERE (m.sender_id = ? OR m.receiver_id = ?) AND m.parent_message_id IS NULL
    ORDER BY 
        CASE 
            WHEN m.is_read = 0 AND m.receiver_id = ? THEN 0 
            ELSE 1 
        END,
        m.created_at DESC
");
$inboxStmt->execute([$_SESSION['user_id'], $_SESSION['user_id'], $_SESSION['user_id']]);
$messages = $inboxStmt->fetchAll();

// Get admin IDs for sending
$adminStmt = $pdo->prepare("SELECT id, full_name FROM users WHERE role = 'admin' ORDER BY full_name");
$adminStmt->execute();
$admins = $adminStmt->fetchAll();

// If no admins found, try to get any staff
if (empty($admins)) {
    $staffStmt = $pdo->prepare("SELECT id, full_name FROM users WHERE role = 'staff' LIMIT 1");
    $staffStmt->execute();
    $admins = $staffStmt->fetchAll();
}

// Get recent conversations for quick reply
$recentConvosStmt = $pdo->prepare("
    SELECT DISTINCT 
        CASE 
            WHEN sender_id = ? THEN receiver_id
            ELSE sender_id
        END as other_user_id,
        CASE 
            WHEN sender_id = ? THEN u_receiver.full_name
            ELSE u_sender.full_name
        END as other_user_name,
        MAX(m.created_at) as last_message_date
    FROM messages m
    LEFT JOIN users u_sender ON m.sender_id = u_sender.id
    LEFT JOIN users u_receiver ON m.receiver_id = u_receiver.id
    WHERE m.sender_id = ? OR m.receiver_id = ?
    GROUP BY other_user_id
    ORDER BY last_message_date DESC
    LIMIT 5
");
$recentConvosStmt->execute([$_SESSION['user_id'], $_SESSION['user_id'], $_SESSION['user_id'], $_SESSION['user_id']]);
$recentConvos = $recentConvosStmt->fetchAll();

// Flash messages
$flashSuccess = $_SESSION['message_success'] ?? '';
$flashError = $_SESSION['message_error'] ?? '';
unset($_SESSION['message_success'], $_SESSION['message_error']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Messages - Bayawan Mini Hotel</title>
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
      --light: #f8f9fa;
      --dark: #2c3e50;
      --gray-100: #f8f9fa;
      --gray-200: #e9ecef;
      --gray-300: #dee2e6;
      --gray-400: #ced4da;
      --gray-500: #adb5bd;
      --gray-600: #6c757d;
      --gray-700: #495057;
      --gray-800: #343a40;
      --gray-900: #212529;
    }
    
    body {
      background: linear-gradient(135deg, rgba(0,0,0,0.7) 0%, rgba(0,0,0,0.5) 100%), 
                  url('pics/new.jpg') center/cover no-repeat fixed;
      min-height: 100vh;
      color: var(--gray-800);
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
      pointer-events: auto;
    }

    .hero-badge, .hero h1, .hero .lead {
      pointer-events: auto;
    }
    
    .dropdown-menu {
      background: rgba(26, 37, 47, 0.95);
      backdrop-filter: blur(10px);
      border: 1px solid rgba(255,255,255,0.1);
      border-radius: 16px;
      padding: 0.8rem;
      margin-top: 0.5rem;
      box-shadow: 0 20px 40px rgba(0,0,0,0.3);
      z-index: 1080 !important;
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
    
    .badge.bg-danger {
      background: var(--danger) !important;
      font-size: 0.7rem;
      padding: 0.3rem 0.6rem;
    }
    
    .message-badge {
      background: var(--danger);
      color: white;
      font-size: 0.7rem;
      padding: 0.2rem 0.5rem;
      border-radius: 50px;
      margin-left: 0.3rem;
      font-weight: 600;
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
      min-height: 20vh;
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
      font-size: 2.5rem;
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
    
    /* Active Stay Badge */
    .active-stay-badge {
      background: rgba(230, 126, 34, 0.2);
      backdrop-filter: blur(10px);
      padding: 0.5rem 1.5rem;
      border-radius: 50px;
      display: inline-block;
      margin-top: 1rem;
      border: 1px solid rgba(255,255,255,0.15);
      font-weight: 500;
      color: white;
    }
    
    .active-stay-badge i {
      color: var(--primary);
    }
    
    /* Quick Navigation Bar */
    .quick-nav {
      background: rgba(20, 30, 40, 0.95) !important;
      backdrop-filter: blur(10px);
      -webkit-backdrop-filter: blur(10px);
      border-radius: 60px;
      padding: 0.6rem;
      margin: 1.5rem auto 2rem;
      max-width: 950px;
      display: flex;
      justify-content: center;
      flex-wrap: wrap;
      gap: 0.4rem;
      border: 1px solid rgba(255, 255, 255, 0.25);
      position: sticky;
      top: 10px;
      z-index: 1050;
      transition: all 0.3s ease;
      cursor: move;
      user-select: none;
      -webkit-user-select: none;
      -moz-user-select: none;
      -ms-user-select: none;
      box-shadow: 0 10px 30px rgba(0, 0, 0, 0.5);
    }
    
    .quick-nav:active {
      cursor: grabbing;
      background: rgba(25, 35, 45, 0.98) !important;
      transform: scale(1.02);
      box-shadow: 0 15px 40px rgba(0, 0, 0, 0.7);
    }
    
    .quick-nav.dragging {
      opacity: 0.95;
      transform: scale(1.02);
      box-shadow: 0 20px 50px rgba(0, 0, 0, 0.8);
      background: rgba(25, 35, 45, 0.98) !important;
    }
    
    .quick-nav-item {
      color: white;
      padding: 0.7rem 1.8rem;
      border-radius: 50px;
      text-decoration: none;
      font-weight: 700;
      font-size: 0.95rem;
      transition: all 0.3s ease;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      pointer-events: auto;
      cursor: pointer;
      text-shadow: 0 2px 4px rgba(0, 0, 0, 0.3);
      letter-spacing: 0.3px;
    }
    
    .quick-nav-item i {
      color: var(--primary);
      font-size: 1.1rem;
      filter: drop-shadow(0 2px 3px rgba(0, 0, 0, 0.3));
    }
    
    .quick-nav-item:hover {
      background: var(--primary);
      color: white;
      transform: translateY(-2px);
      box-shadow: 0 5px 15px rgba(230, 126, 34, 0.4);
    }
    
    .quick-nav-item:hover i {
      color: white;
    }
    
    .quick-nav-item.active {
      background: var(--primary);
      color: white;
      box-shadow: 0 5px 15px rgba(230, 126, 34, 0.4);
    }
    
    /* Cards */
    .card { 
      background: rgba(255, 255, 255, 0.95);
      backdrop-filter: blur(10px);
      border: none; 
      border-radius: 20px; 
      box-shadow: 0 15px 35px rgba(0,0,0,0.15); 
      overflow: hidden;
      transition: all 0.3s ease;
      margin-bottom: 1.5rem;
    }
    
    .card:hover {
      transform: translateY(-5px);
      box-shadow: 0 25px 45px rgba(230, 126, 34, 0.2);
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
    
    /* Compose Card */
    .compose-card {
      background: rgba(255,255,255,0.95);
      backdrop-filter: blur(10px);
      border-radius: 20px;
      padding: 2rem;
      height: fit-content;
      box-shadow: 0 15px 35px rgba(0,0,0,0.15);
    }
    
    .compose-card h5 {
      font-weight: 700;
      color: var(--gray-800);
      margin-bottom: 1.5rem;
    }
    
    .compose-card h5 i {
      color: var(--primary);
    }
    
    /* Form Controls */
    .form-control, .form-select {
      border-radius: 16px;
      padding: 0.8rem 1.2rem;
      border: 2px solid rgba(0,0,0,0.05);
      transition: all 0.3s ease;
      background: rgba(255,255,255,0.9);
    }
    
    .form-control:focus, .form-select:focus {
      border-color: var(--primary);
      box-shadow: 0 0 0 4px rgba(230, 126, 34, 0.15);
    }
    
    .form-label {
      font-weight: 600;
      color: var(--gray-700);
      font-size: 0.9rem;
      margin-bottom: 0.4rem;
    }
    
    /* Buttons */
    .btn {
      border-radius: 50px;
      font-weight: 600;
      padding: 0.8rem 1.5rem;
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
      border: 2px solid rgba(255,255,255,0.5);
      color: white;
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
    
    .btn-outline-warning {
      border: 2px solid var(--warning);
      color: var(--warning);
    }
    
    .btn-outline-warning:hover {
      background: var(--warning);
      color: white;
    }
    
    .btn-sm {
      padding: 0.4rem 1rem;
      font-size: 0.8rem;
    }
    
    .btn-lg {
      padding: 0.8rem 2.5rem;
      font-size: 1rem;
    }
    
    /* Food Button */
    .btn-food {
      background: linear-gradient(135deg, var(--primary), var(--primary-dark));
      border: none;
      color: white;
      box-shadow: 0 8px 20px rgba(230, 126, 34, 0.3);
      padding: 0.8rem 2rem;
      border-radius: 50px;
      font-weight: 700;
    }
    
    .btn-food:hover {
      background: linear-gradient(135deg, var(--primary-dark), var(--primary));
      transform: translateY(-3px);
      box-shadow: 0 15px 30px rgba(230, 126, 34, 0.4);
    }
    
    /* Message Items */
    .message-item {
      padding: 1.2rem 1.5rem;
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
      margin: 0.3rem 0;
    }
    
    .message-preview {
      color: var(--gray-600);
      font-size: 0.9rem;
      overflow: hidden;
      text-overflow: ellipsis;
      display: -webkit-box;
      -webkit-line-clamp: 2;
      -webkit-box-orient: vertical;
    }
    
    .message-time {
      font-size: 0.8rem;
      color: var(--gray-500);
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
      background: var(--gray-600);
      color: white;
      font-size: 0.7rem;
      padding: 0.2rem 0.6rem;
      border-radius: 50px;
    }
    
    .attachment-indicator {
      background: var(--gray-500);
      color: white;
      font-size: 0.7rem;
      padding: 0.2rem 0.6rem;
      border-radius: 50px;
      margin-left: 0.5rem;
    }
    
    /* Recent Conversations */
    .recent-convo-item {
      display: flex;
      align-items: center;
      padding: 0.5rem 0;
      border-bottom: 1px solid rgba(0,0,0,0.05);
    }
    
    .recent-convo-item:last-child {
      border-bottom: none;
    }
    
    .recent-convo-avatar {
      width: 32px;
      height: 32px;
      background: var(--primary);
      color: white;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      font-weight: 700;
      margin-right: 0.8rem;
    }
    
    /* Empty State */
    .empty-state {
      padding: 4rem 2rem;
      text-align: center;
    }
    
    .empty-state i {
      font-size: 4rem;
      color: var(--gray-400);
      margin-bottom: 1.5rem;
    }
    
    .empty-state h5 {
      font-weight: 700;
      color: var(--gray-700);
    }
    
    .empty-state p {
      color: var(--gray-500);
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
    
    .badge.bg-secondary {
      background: linear-gradient(135deg, #95a5a6, #7f8c8d) !important;
    }
    
    /* Alert */
    .alert {
      border-radius: 16px;
      border: none;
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
    
    /* Divider */
    hr {
      opacity: 0.2;
      margin: 2rem 0;
    }
    
    /* Quick Reply Buttons */
    .quick-reply {
      background: rgba(230, 126, 34, 0.1);
      border-radius: 12px;
      padding: 0.5rem;
      margin-top: 1rem;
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
      .hero h1 {
        font-size: 2rem;
      }
      
      .message-item {
        padding: 1rem;
      }
      
      .btn-group {
        flex-wrap: wrap;
      }
      
      .quick-nav-item {
        padding: 0.5rem 1rem;
        font-size: 0.85rem;
      }
      
      .dropdown-menu {
        background: rgba(26, 37, 47, 0.98);
        border: none;
        border-radius: 0;
        margin-top: 0;
      }
    }
  </style>
</head>
<body>

<!-- Navbar with Drawer -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand" href="dashboard.php">
      <i class="bi bi-building"></i>BAYAWAN MINI HOTEL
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
        
        <!-- Main Navigation Drawer -->
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle active" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
            <i class="bi bi-grid-3x3-gap-fill"></i> Management
          </a>
          <ul class="dropdown-menu dropdown-menu-end">
            <?php if ($_SESSION['role'] === 'admin'): ?>
              <li>
                <a class="dropdown-item" href="admin/index.php">
                  <i class="bi bi-shield-lock me-2"></i>Admin Panel
                </a>
              </li>
              <li><hr class="dropdown-divider"></li>
            <?php endif; ?>
            <li>
              <a class="dropdown-item" href="dashboard.php">
                <i class="bi bi-speedometer2 me-2"></i>Dashboard
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="rooms.php">
                <i class="bi bi-door-open me-2"></i>Rooms
              </a>
            </li>
            
            <!-- Foods - Only show if user has active check-in -->
            <?php if ($hasActiveBooking): ?>
            <li>
              <a class="dropdown-item" href="foods.php">
                <i class="bi bi-egg-fried me-2"></i>Foods
                <span class="badge" style="background: var(--primary); color: white; margin-left: 0.5rem;">Available</span>
              </a>
            </li>
            <?php endif; ?>
            
            <li>
              <a class="dropdown-item" href="my-bookings.php">
                <i class="bi bi-calendar-check me-2"></i>Bookings
              </a>
            </li>
            <li>
              <a class="dropdown-item active" href="messages.php">
                <i class="bi bi-envelope me-2"></i>Messages
                <?php if ($unreadCount > 0): ?>
                  <span class="badge bg-danger rounded-pill float-end"><?= $unreadCount ?></span>
                <?php endif; ?>
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="reviews.php">
                <i class="bi bi-star me-2"></i>My Reviews
              </a>
            </li>
            <li>
              <a class="dropdown-item" href="profile.php">
                <i class="bi bi-person me-2"></i>Profile
              </a>
            </li>
            <li><hr class="dropdown-divider"></li>
            <li>
              <a class="dropdown-item text-danger" href="logout.php">
                <i class="bi bi-box-arrow-right me-2"></i>Logout
              </a>
            </li>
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
      <i class="bi bi-envelope me-2"></i><?= $greeting ?>, <?= htmlspecialchars(explode(' ', $user['full_name'])[0]) ?>!
    </div>
    <h1 class="display-4 fw-bold">Messages</h1>
    <p class="lead">Communicate with Bayawan Mini Hotel staff</p>
    
    <!-- Show active stay badge if checked in -->
    <?php if ($hasActiveBooking && isset($activeBooking)): ?>
      <div class="active-stay-badge">
        <i class="bi bi-check-circle-fill me-2" style="color: var(--primary);"></i>
        You are currently checked in • Room <?= htmlspecialchars($activeBooking['room_number'] ?? '') ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<div class="container mt-4 pb-5">

  <!-- Quick Navigation Bar - Movable/Clickable -->
  <div class="quick-nav" id="quickNav">
    <a href="#compose" class="quick-nav-item"><i class="bi bi-pencil-square"></i> Compose</a>
    <a href="#inbox" class="quick-nav-item"><i class="bi bi-inbox"></i> Inbox</a>
    <a href="#recent" class="quick-nav-item"><i class="bi bi-clock-history"></i> Recent</a>
    <a href="#back" class="quick-nav-item"><i class="bi bi-arrow-left"></i> Back</a>
  </div>
  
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

  <div class="row g-4">
    <!-- Compose Message Column -->
    <div id="compose" class="col-lg-4">
      <div class="compose-card">
        <h5><i class="bi bi-pencil-square me-2"></i>New Message</h5>
        
        <form method="POST" action="send-message.php" enctype="multipart/form-data">
          <div class="mb-3">
            <label class="form-label">Send To</label>
            <?php if (count($admins) > 1): ?>
              <select name="receiver_id" class="form-select" required>
                <option value="">Select recipient</option>
                <?php foreach ($admins as $admin): ?>
                  <option value="<?= $admin['id'] ?>"><?= htmlspecialchars($admin['full_name']) ?> (Admin)</option>
                <?php endforeach; ?>
              </select>
            <?php else: ?>
              <input type="hidden" name="receiver_id" value="<?= $admins[0]['id'] ?? '' ?>">
              <input type="text" class="form-control" value="Hotel Staff" readonly disabled>
            <?php endif; ?>
          </div>
          
          <div class="mb-3">
            <label class="form-label">Subject</label>
            <input type="text" name="subject" class="form-control" placeholder="What's this about?" required>
          </div>
          
          <div class="mb-3">
            <label class="form-label">Message</label>
            <textarea name="message" class="form-control" rows="5" placeholder="Type your message here..." required></textarea>
          </div>
          
          <div class="mb-3">
            <label class="form-label">Attachments (Optional)</label>
            <input type="file" name="attachments[]" class="form-control" multiple accept=".jpg,.jpeg,.png,.gif,.pdf,.doc,.docx">
            <small class="text-muted">Max 5MB per file. Allowed: images, PDF, DOC</small>
          </div>
          
          <button type="submit" class="btn btn-primary w-100 py-3">
            <i class="bi bi-send me-2"></i>Send Message
          </button>
        </form>
        
        <hr>
        
        <div class="small text-muted">
          <i class="bi bi-info-circle me-2"></i>
          Messages are sent to hotel staff. We'll respond as soon as possible.
        </div>
      </div>
      
      <!-- Recent Conversations -->
      <?php if (!empty($recentConvos)): ?>
      <div id="recent" class="compose-card mt-4">
        <h5><i class="bi bi-clock-history me-2"></i>Recent Conversations</h5>
        <div>
          <?php foreach ($recentConvos as $conv): ?>
            <div class="recent-convo-item">
              <div class="recent-convo-avatar">
                <?= strtoupper(substr($conv['other_user_name'], 0, 1)) ?>
              </div>
              <div class="flex-grow-1">
                <a href="view-message.php?user=<?= $conv['other_user_id'] ?>" class="text-decoration-none">
                  <strong><?= htmlspecialchars($conv['other_user_name']) ?></strong>
                </a>
                <br>
                <small class="text-muted"><?= date('M d, Y', strtotime($conv['last_message_date'])) ?></small>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>
    </div>
    
    <!-- Inbox Column -->
    <div id="inbox" class="col-lg-8">
      <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h5><i class="bi bi-inbox me-2"></i>Inbox</h5>
          <div class="d-flex gap-2">
            <?php if ($unreadCount > 0): ?>
              <a href="?mark_all_read=1" class="btn btn-sm btn-outline-light" title="Mark all as read">
                <i class="bi bi-check-all"></i> Mark all read
              </a>
            <?php endif; ?>
            <span class="badge bg-info"><?= $unreadCount ?> unread</span>
            <span class="badge bg-secondary"><?= count($messages) ?> total</span>
          </div>
        </div>
        <div class="card-body p-0">
          <?php if (empty($messages)): ?>
            <div class="empty-state">
              <i class="bi bi-envelope-open"></i>
              <h5>No messages yet</h5>
              <p class="text-muted">Start a conversation with hotel staff using the form.</p>
            </div>
          <?php else: ?>
            <div class="list-group list-group-flush">
              <?php foreach ($messages as $msg): 
                $isUnread = ($msg['receiver_id'] == $_SESSION['user_id'] && $msg['is_read'] == 0);
                $isSent = ($msg['sender_id'] == $_SESSION['user_id']);
                $otherParty = $isSent ? $msg['receiver_name'] : $msg['sender_name'];
              ?>
                <div class="message-item <?= $isUnread ? 'unread' : '' ?>" onclick="window.location.href='view-message.php?id=<?= $msg['id'] ?>'">
                  <div class="d-flex justify-content-between align-items-start">
                    <div class="flex-grow-1">
                      <div class="d-flex align-items-center gap-2 mb-2">
                        <span class="message-sender">
                          <?php if ($isSent): ?>
                            <i class="bi bi-arrow-right-circle-fill text-success me-1"></i>You → <?= htmlspecialchars($otherParty) ?>
                          <?php else: ?>
                            <i class="bi bi-person-circle me-1"></i><?= htmlspecialchars($msg['sender_name']) ?>
                          <?php endif; ?>
                        </span>
                        <?php if ($isUnread): ?>
                          <span class="unread-badge">New</span>
                        <?php endif; ?>
                        <?php if ($msg['reply_count'] > 0): ?>
                          <span class="reply-count">
                            <i class="bi bi-chat"></i> <?= $msg['reply_count'] ?>
                          </span>
                        <?php endif; ?>
                        <?php if ($msg['attachment_count'] > 0): ?>
                          <span class="attachment-indicator">
                            <i class="bi bi-paperclip"></i> <?= $msg['attachment_count'] ?>
                          </span>
                        <?php endif; ?>
                      </div>
                      
                      <div class="message-subject">
                        <?= htmlspecialchars($msg['subject']) ?>
                      </div>
                      
                      <div class="message-preview">
                        <?= substr(htmlspecialchars($msg['message']), 0, 120) ?>...
                      </div>
                      
                      <div class="message-time mt-2">
                        <i class="bi bi-clock me-1"></i><?= date('M d, Y h:i A', strtotime($msg['created_at'])) ?>
                        <?php if ($msg['last_reply_date']): ?>
                          <span class="ms-3">
                            <i class="bi bi-chat-dots me-1"></i>Last reply <?= date('M d', strtotime($msg['last_reply_date'])) ?>
                          </span>
                        <?php endif; ?>
                      </div>
                    </div>
                    
                    <div class="btn-group btn-group-sm ms-3" onclick="event.stopPropagation()">
                      <a href="view-message.php?id=<?= $msg['id'] ?>" class="btn btn-outline-info" title="View Conversation">
                        <i class="bi bi-eye"></i>
                      </a>
                      <?php if ($isUnread): ?>
                        <a href="?mark_read=1&id=<?= $msg['id'] ?>" class="btn btn-outline-success" title="Mark as read">
                          <i class="bi bi-check"></i>
                        </a>
                      <?php endif; ?>
                      <a href="?delete=1&id=<?= $msg['id'] ?>" class="btn btn-outline-danger" title="Delete" onclick="return confirm('Delete this conversation? This will also delete all replies.')">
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
    </div>
  </div>

  <!-- Back Button -->
  <div id="back" class="text-center mt-5">
    <a href="dashboard.php" class="btn btn-outline-light btn-lg px-5 me-3">
      <i class="bi bi-arrow-left me-2"></i>Back to Dashboard
    </a>
    <?php if ($hasActiveBooking): ?>
    <a href="foods.php" class="btn btn-food btn-lg px-5">
      <i class="bi bi-egg-fried me-2"></i>Order Food
    </a>
    <?php endif; ?>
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
// Movable Quick Navigation
const quickNav = document.getElementById('quickNav');
let isDragging = false;
let startX, startY, initialLeft, initialTop;

if (quickNav) {
    quickNav.addEventListener('mousedown', (e) => {
        // Only allow dragging from the nav bar itself, not from links
        if (e.target === quickNav || e.target.classList.contains('quick-nav')) {
            isDragging = true;
            quickNav.classList.add('dragging');
            
            // Get initial mouse position
            startX = e.clientX;
            startY = e.clientY;
            
            // Get current position
            const rect = quickNav.getBoundingClientRect();
            initialLeft = rect.left;
            initialTop = rect.top;
            
            // Prevent text selection during drag
            e.preventDefault();
        }
    });

    document.addEventListener('mousemove', (e) => {
        if (!isDragging) return;
        
        // Calculate new position
        const dx = e.clientX - startX;
        const dy = e.clientY - startY;
        
        let newLeft = initialLeft + dx;
        let newTop = initialTop + dy;
        
        // Keep within viewport bounds
        const navRect = quickNav.getBoundingClientRect();
        const viewportWidth = window.innerWidth;
        const viewportHeight = window.innerHeight;
        
        newLeft = Math.max(10, Math.min(viewportWidth - navRect.width - 10, newLeft));
        newTop = Math.max(10, Math.min(viewportHeight - navRect.height - 10, newTop));
        
        // Apply new position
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

    // Reset position on double click
    quickNav.addEventListener('dblclick', () => {
        quickNav.style.position = '';
        quickNav.style.left = '';
        quickNav.style.top = '';
    });

    // Smooth scroll for quick nav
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