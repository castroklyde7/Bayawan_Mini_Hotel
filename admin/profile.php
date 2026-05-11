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

if (!$admin) {
    session_destroy();
    header("Location: ../login.php");
    exit;
}

$hour = (int)date('H');
$greeting = $hour < 12 ? 'Good Morning' : ($hour < 17 ? 'Good Afternoon' : 'Good Evening');

$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$admin_id]);
$notificationCount = (int)$notifStmt->fetchColumn();

$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$admin_id]);
$unreadCount = (int)$unreadStmt->fetchColumn();

$pendingReviews = (int)$pdo->query("SELECT COUNT(*) FROM reviews WHERE is_approved = 0")->fetchColumn();

// ── Activity statistics for this admin ───────────────────────────
$today     = date('Y-m-d');
$thisMonth = date('Y-m');

$totalNotifsStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ?");
$totalNotifsStmt->execute([$admin_id]);
$totalNotifs = (int)$totalNotifsStmt->fetchColumn();

$totalBookingsManaged = (int)$pdo->prepare("SELECT COUNT(*) FROM booking_history WHERE user_id = ?")->execute([$admin_id]) ? 0 : 0;
$totalBookingsStmt = $pdo->prepare("SELECT COUNT(*) FROM booking_history WHERE user_id = ?");
$totalBookingsStmt->execute([$admin_id]);
$totalBookingsManaged = (int)$totalBookingsStmt->fetchColumn();

$totalCheckinsStmt = $pdo->prepare("SELECT COUNT(*) FROM booking_history WHERE user_id = ? AND action = 'checked_in'");
$totalCheckinsStmt->execute([$admin_id]);
$totalCheckins = (int)$totalCheckinsStmt->fetchColumn();

$totalCheckoutsStmt = $pdo->prepare("SELECT COUNT(*) FROM booking_history WHERE user_id = ? AND action = 'checked_out'");
$totalCheckoutsStmt->execute([$admin_id]);
$totalCheckouts = (int)$totalCheckoutsStmt->fetchColumn();

$totalRespondedStmt = $pdo->prepare("SELECT COUNT(*) FROM reviews WHERE responded_by = ?");
$totalRespondedStmt->execute([$admin_id]);
$totalResponded = (int)$totalRespondedStmt->fetchColumn();

$totalExtApprovedStmt = $pdo->prepare("SELECT COUNT(*) FROM stay_extensions WHERE approved_by = ? AND status = 'approved'");
$totalExtApprovedStmt->execute([$admin_id]);
$totalExtApproved = (int)$totalExtApprovedStmt->fetchColumn();

$totalRCProcessedStmt = $pdo->prepare("SELECT COUNT(*) FROM room_change_requests WHERE processed_by = ?");
$totalRCProcessedStmt->execute([$admin_id]);
$totalRCProcessed = (int)$totalRCProcessedStmt->fetchColumn();

$messagesSentStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE sender_id = ?");
$messagesSentStmt->execute([$admin_id]);
$messagesSent = (int)$messagesSentStmt->fetchColumn();

// Admin action history (last 20)
$historyStmt = $pdo->prepare("
    SELECT bh.*, b.check_in, b.check_out, u.full_name AS guest_name, r.room_number
    FROM booking_history bh
    JOIN bookings b ON bh.booking_id = b.id
    JOIN users u ON b.user_id = u.id
    JOIN rooms r ON b.room_id = r.id
    WHERE bh.user_id = ?
    ORDER BY bh.created_at DESC
    LIMIT 20
");
$historyStmt->execute([$admin_id]);
$adminHistory = $historyStmt->fetchAll();

// Messages sent by admin (last 5)
$sentMsgsStmt = $pdo->prepare("
    SELECT m.*, u.full_name AS receiver_name
    FROM messages m
    JOIN users u ON m.receiver_id = u.id
    WHERE m.sender_id = ?
    ORDER BY m.created_at DESC
    LIMIT 5
");
$sentMsgsStmt->execute([$admin_id]);
$sentMessages = $sentMsgsStmt->fetchAll();

// Review responses by admin
$responsesStmt = $pdo->prepare("
    SELECT r.*, u.full_name AS guest_name, rm.room_number
    FROM reviews r
    JOIN users u ON r.user_id = u.id
    JOIN rooms rm ON r.room_id = rm.id
    WHERE r.responded_by = ?
    ORDER BY r.responded_at DESC
    LIMIT 5
");
$responsesStmt->execute([$admin_id]);
$adminResponses = $responsesStmt->fetchAll();

// Activity chart data (actions per day last 14 days)
$actChartStmt = $pdo->prepare("
    SELECT DATE_FORMAT(created_at, '%b %d') as day, COUNT(*) as cnt
    FROM booking_history
    WHERE user_id = ? AND created_at >= DATE_SUB(CURDATE(), INTERVAL 14 DAY)
    GROUP BY DATE(created_at)
    ORDER BY created_at
");
$actChartStmt->execute([$admin_id]);
$actChartData = $actChartStmt->fetchAll();
$actDays = array_column($actChartData, 'day');
$actCounts = array_map(fn($r) => (int)$r['cnt'], $actChartData);

// ══════════════════════════════════════════════════════════════════
// POST handlers
// ══════════════════════════════════════════════════════════════════

$flashMsg  = '';
$flashType = '';

// ── Update profile info ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    $full_name = trim($_POST['full_name'] ?? '');
    $email     = trim($_POST['email'] ?? '');
    $phone     = trim($_POST['phone'] ?? '');
    $address   = trim($_POST['address'] ?? '');

    if (!$full_name || !$email) {
        $flashMsg  = "Full name and email are required.";
        $flashType = 'danger';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $flashMsg  = "Please enter a valid email address.";
        $flashType = 'danger';
    } else {
        // Check email uniqueness (excluding self)
        $chkStmt = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
        $chkStmt->execute([$email, $admin_id]);
        if ($chkStmt->fetch()) {
            $flashMsg  = "That email address is already in use by another account.";
            $flashType = 'danger';
        } else {
            // REMOVED updated_at - not in table
            $updateStmt = $pdo->prepare("UPDATE users SET full_name=?, email=?, phone=?, address=? WHERE id=?");
            $updateStmt->execute([$full_name, $email, $phone, $address, $admin_id]);
            
            // Re-fetch admin
            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $stmt->execute([$admin_id]);
            $admin = $stmt->fetch();
            
            $flashMsg  = "Profile updated successfully.";
            $flashType = 'success';
        }
    }
}

// ── Change password ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $current = $_POST['current_password'] ?? '';
    $new     = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if (!$current || !$new || !$confirm) {
        $flashMsg  = "All password fields are required.";
        $flashType = 'danger';
    } elseif (!password_verify($current, $admin['password'])) {
        $flashMsg  = "Current password is incorrect.";
        $flashType = 'danger';
    } elseif (strlen($new) < 8) {
        $flashMsg  = "New password must be at least 8 characters.";
        $flashType = 'danger';
    } elseif ($new !== $confirm) {
        $flashMsg  = "New passwords do not match.";
        $flashType = 'danger';
    } else {
        $hash = password_hash($new, PASSWORD_BCRYPT);
        // REMOVED updated_at - not in table
        $updateStmt = $pdo->prepare("UPDATE users SET password=? WHERE id=?");
        $updateStmt->execute([$hash, $admin_id]);
        
        $flashMsg  = "Password changed successfully. Please use your new password next time you log in.";
        $flashType = 'success';
    }
}

// ── Upload profile image ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_image'])) {
    if (isset($_FILES['profile_image']) && $_FILES['profile_image']['error'] === UPLOAD_ERR_OK) {
        $file    = $_FILES['profile_image'];
        $allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $maxSize = 3 * 1024 * 1024; // 3 MB

        if (!in_array($file['type'], $allowed)) {
            $flashMsg  = "Only JPG, PNG, GIF, or WebP images are allowed.";
            $flashType = 'danger';
        } elseif ($file['size'] > $maxSize) {
            $flashMsg  = "Image must be under 3 MB.";
            $flashType = 'danger';
        } else {
            $ext      = pathinfo($file['name'], PATHINFO_EXTENSION);
            $filename = 'admin_' . $admin_id . '_' . time() . '.' . $ext;
            $uploadDir = __DIR__ . '/../pics/profiles/';
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0775, true);
            $dest = $uploadDir . $filename;
            
            if (move_uploaded_file($file['tmp_name'], $dest)) {
                // Delete old image
                if ($admin['profile_image'] && file_exists(__DIR__ . '/../' . $admin['profile_image'])) {
                    @unlink(__DIR__ . '/../' . $admin['profile_image']);
                }
                $dbPath = 'pics/profiles/' . $filename;
                // REMOVED updated_at - not in table
                $updateStmt = $pdo->prepare("UPDATE users SET profile_image=? WHERE id=?");
                $updateStmt->execute([$dbPath, $admin_id]);
                
                $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
                $stmt->execute([$admin_id]);
                $admin = $stmt->fetch();
                
                $flashMsg  = "Profile photo updated.";
                $flashType = 'success';
            } else {
                $flashMsg  = "Failed to upload image. Check folder permissions.";
                $flashType = 'danger';
            }
        }
    } else {
        $flashMsg  = "Please select an image file.";
        $flashType = 'danger';
    }
}

// ── Remove profile image ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['remove_image'])) {
    if ($admin['profile_image'] && file_exists(__DIR__ . '/../' . $admin['profile_image'])) {
        @unlink(__DIR__ . '/../' . $admin['profile_image']);
    }
    // REMOVED updated_at - not in table
    $updateStmt = $pdo->prepare("UPDATE users SET profile_image=NULL WHERE id=?");
    $updateStmt->execute([$admin_id]);
    
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$admin_id]);
    $admin = $stmt->fetch();
    
    $flashMsg  = "Profile photo removed.";
    $flashType = 'success';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Admin Profile - Bayawan Mini Hotel</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
  <style>
    :root{
      --primary:#e67e22;--primary-dark:#d35400;--primary-light:#f39c12;
      --secondary:#2c3e50;--secondary-dark:#1a252f;--secondary-light:#34495e;
      --success:#27ae60;--danger:#e74c3c;--warning:#f39c12;--info:#3498db;
    }
    body{background:linear-gradient(135deg,rgba(0,0,0,.7),rgba(0,0,0,.5)),url('../pics/new.jpg') center/cover no-repeat fixed;min-height:100vh;font-family:'Inter',sans-serif;color:#343a40;}

    /* Navbar */
    .navbar{position:relative;z-index:1060;}
    .dropdown-menu{background:rgba(26,37,47,.96);backdrop-filter:blur(10px);border:1px solid rgba(255,255,255,.1);border-radius:16px;padding:.8rem;margin-top:.5rem;z-index:1080!important;box-shadow:0 20px 40px rgba(0,0,0,.3);}
    .dropdown-item{color:rgba(255,255,255,.85);padding:.7rem 1.2rem;border-radius:12px;transition:all .3s;font-weight:500;}
    .dropdown-item:hover{background:rgba(230,126,34,.15);color:#fff;transform:translateX(5px);}
    .dropdown-item i{color:var(--primary);width:1.5rem;}
    .dropdown-divider{border-top:1px solid rgba(255,255,255,.1);margin:.5rem 0;}

    /* Hero */
    .hero{position:relative;min-height:18vh;display:flex;align-items:center;justify-content:center;text-align:center;color:#fff;margin-bottom:1rem;z-index:1;}
    .hero::before{content:"";position:absolute;inset:0;background:linear-gradient(to bottom,rgba(0,0,0,.3),rgba(0,0,0,.5));pointer-events:none;}
    .hero-content{position:relative;z-index:2;max-width:700px;padding:1.5rem;}
    .hero h1{font-size:2.2rem;font-weight:800;text-shadow:2px 2px 20px rgba(0,0,0,.3);}
    .hero-badge{background:rgba(230,126,34,.2);backdrop-filter:blur(10px);padding:.4rem 1.2rem;border-radius:50px;display:inline-block;margin-bottom:.8rem;border:1px solid rgba(255,255,255,.15);font-weight:500;font-size:.88rem;}

    /* Quick nav */
    .quick-nav{background:rgba(20,30,40,.95)!important;backdrop-filter:blur(10px);border-radius:60px;padding:.5rem;margin:1rem auto 1.5rem;max-width:900px;display:flex;justify-content:center;flex-wrap:wrap;gap:.3rem;border:1px solid rgba(255,255,255,.25);position:sticky;top:8px;z-index:1050;cursor:move;user-select:none;box-shadow:0 8px 25px rgba(0,0,0,.5);}
    .quick-nav-item{color:#fff;padding:.5rem 1.2rem;border-radius:50px;text-decoration:none;font-weight:700;font-size:.82rem;display:inline-flex;align-items:center;gap:6px;transition:all .3s;}
    .quick-nav-item i{color:var(--primary);font-size:.9rem;}
    .quick-nav-item:hover{background:var(--primary);color:#fff;transform:translateY(-2px);}
    .quick-nav-item:hover i{color:#fff;}

    /* Cards */
    .card{background:rgba(255,255,255,.95);backdrop-filter:blur(10px);border:none;border-radius:20px;box-shadow:0 15px 35px rgba(0,0,0,.15);overflow:hidden;transition:all .3s;margin-bottom:1.2rem;}
    .card:hover{transform:translateY(-3px);box-shadow:0 25px 50px rgba(230,126,34,.18);}
    .card-header{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;font-weight:600;padding:1rem 1.3rem;border-bottom:3px solid var(--primary);}
    .card-header h5,.card-header h6{margin:0;display:flex;align-items:center;gap:8px;font-weight:700;}
    .card-header i{color:var(--primary);}
    .card-body{padding:1.3rem;}

    /* Profile avatar section */
    .profile-avatar-wrap{position:relative;display:inline-block;}
    .profile-avatar{width:120px;height:120px;border-radius:50%;object-fit:cover;border:4px solid var(--primary);box-shadow:0 8px 25px rgba(230,126,34,.35);}
    .profile-avatar-placeholder{width:120px;height:120px;border-radius:50%;background:linear-gradient(135deg,var(--secondary),var(--secondary-light));border:4px solid var(--primary);display:flex;align-items:center;justify-content:center;font-size:3rem;color:#fff;box-shadow:0 8px 25px rgba(230,126,34,.35);}
    .avatar-upload-btn{position:absolute;bottom:4px;right:4px;width:32px;height:32px;border-radius:50%;background:var(--primary);border:2px solid #fff;display:flex;align-items:center;justify-content:center;cursor:pointer;color:#fff;font-size:.85rem;transition:all .2s;}
    .avatar-upload-btn:hover{background:var(--primary-dark);transform:scale(1.1);}

    /* Admin badge */
    .admin-badge{display:inline-flex;align-items:center;gap:.4rem;background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff;padding:.35rem 1rem;border-radius:50px;font-size:.78rem;font-weight:700;box-shadow:0 4px 12px rgba(230,126,34,.35);}

    /* Stat cards */
    .stat-mini{background:#fff;border-radius:14px;padding:.9rem 1rem;text-align:center;border-left:3px solid var(--primary);box-shadow:0 4px 12px rgba(0,0,0,.07);transition:all .2s;height:100%;}
    .stat-mini:hover{transform:translateY(-4px);box-shadow:0 10px 25px rgba(230,126,34,.15);}
    .stat-mini .val{font-size:1.6rem;font-weight:800;color:var(--primary);line-height:1;}
    .stat-mini .lbl{font-size:.68rem;text-transform:uppercase;letter-spacing:.5px;color:#6c757d;font-weight:600;margin-top:.2rem;}
    .stat-mini.success{border-left-color:var(--success);} .stat-mini.success .val{color:var(--success);}
    .stat-mini.info   {border-left-color:var(--info);}    .stat-mini.info .val{color:var(--info);}
    .stat-mini.warning{border-left-color:var(--warning);} .stat-mini.warning .val{color:var(--warning);}
    .stat-mini.purple {border-left-color:#9b59b6;}        .stat-mini.purple .val{color:#9b59b6;}
    .stat-mini.danger {border-left-color:var(--danger);}  .stat-mini.danger .val{color:var(--danger);}

    /* Form inputs */
    .form-control,.form-select{border-radius:12px;border:1px solid #dee2e6;padding:.65rem 1rem;font-size:.88rem;transition:all .3s;}
    .form-control:focus,.form-select:focus{border-color:var(--primary);box-shadow:0 0 0 4px rgba(230,126,34,.12);}
    .form-label{font-weight:600;font-size:.82rem;color:#495057;margin-bottom:.4rem;}
    .input-group-text{background:#f8f9fa;border-radius:12px 0 0 12px;border-color:#dee2e6;}

    /* Strength bar */
    .strength-bar{height:5px;border-radius:3px;background:#e9ecef;overflow:hidden;margin-top:.4rem;}
    .strength-fill{height:100%;border-radius:3px;transition:width .3s,background .3s;}

    /* History items */
    .history-item{display:flex;align-items:flex-start;gap:.8rem;padding:.75rem 0;border-bottom:1px solid rgba(0,0,0,.05);}
    .history-item:last-child{border-bottom:none;}
    .history-dot{width:34px;height:34px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:.85rem;flex-shrink:0;}
    .history-dot.created   {background:rgba(39,174,96,.15);  color:#27ae60;}
    .history-dot.confirmed {background:rgba(52,152,219,.15); color:#3498db;}
    .history-dot.checked_in{background:rgba(230,126,34,.15); color:var(--primary);}
    .history-dot.checked_out{background:rgba(149,165,166,.15);color:#7f8c8d;}
    .history-dot.cancelled {background:rgba(231,76,60,.15);  color:#e74c3c;}
    .history-dot.extended  {background:rgba(155,89,182,.15); color:#9b59b6;}
    .history-dot.room_changed{background:rgba(52,152,219,.15);color:#3498db;}
    .history-dot.modified  {background:rgba(243,156,18,.15); color:#b7770d;}
    .history-dot.other     {background:rgba(44,62,80,.15);   color:#34495e;}
    .history-content{flex:1;min-width:0;}
    .history-title{font-weight:600;font-size:.82rem;color:#343a40;}
    .history-sub  {font-size:.73rem;color:#adb5bd;margin-top:.1rem;}

    /* Chart card */
    .chart-card{background:#fff;border-radius:16px;padding:1.2rem;box-shadow:0 8px 22px rgba(0,0,0,.08);}
    .chart-card-header{display:flex;justify-content:space-between;align-items:center;margin-bottom:.8rem;}
    .chart-card-header h6{font-weight:700;color:#343a40;margin:0;font-size:.88rem;}
    .chart-sm{position:relative;height:150px;}
    .chart-md{position:relative;height:200px;}

    /* Buttons */
    .btn{border-radius:50px;font-weight:600;padding:.55rem 1.3rem;transition:all .3s;font-size:.85rem;}
    .btn-primary{background:linear-gradient(135deg,var(--primary),var(--primary-dark));border:none;box-shadow:0 6px 18px rgba(230,126,34,.3);}
    .btn-primary:hover{transform:translateY(-2px);box-shadow:0 12px 28px rgba(230,126,34,.4);}
    .btn-success{background:linear-gradient(135deg,#27ae60,#2ecc71);border:none;}
    .btn-success:hover{transform:translateY(-2px);}
    .btn-danger{background:linear-gradient(135deg,#e74c3c,#c0392b);border:none;}
    .btn-outline-light{border:2px solid rgba(255,255,255,.4);color:#fff;}
    .btn-outline-light:hover{background:#fff;color:var(--secondary-dark);}
    .btn-outline-danger{border:2px solid var(--danger);color:var(--danger);}
    .btn-outline-danger:hover{background:var(--danger);color:#fff;}
    .btn-sm{padding:.3rem .8rem;font-size:.76rem;}

    /* Badges */
    .badge{padding:.35rem .8rem;border-radius:50px;font-weight:600;font-size:.72rem;}
    .badge.bg-success  {background:linear-gradient(135deg,#27ae60,#2ecc71)!important;}
    .badge.bg-warning  {background:linear-gradient(135deg,#f39c12,#e67e22)!important;}
    .badge.bg-danger   {background:linear-gradient(135deg,#e74c3c,#c0392b)!important;}
    .badge.bg-info     {background:linear-gradient(135deg,#3498db,#2980b9)!important;}
    .badge.bg-secondary{background:linear-gradient(135deg,#95a5a6,#7f8c8d)!important;}
    .badge.bg-primary  {background:linear-gradient(135deg,var(--primary),var(--primary-dark))!important;}

    /* Tab nav */
    .profile-tabs{display:flex;gap:.4rem;flex-wrap:wrap;margin-bottom:1.5rem;}
    .profile-tab{padding:.55rem 1.3rem;border-radius:50px;background:rgba(255,255,255,.15);color:#fff;text-decoration:none;font-weight:600;font-size:.82rem;transition:all .3s;border:1px solid rgba(255,255,255,.2);cursor:pointer;}
    .profile-tab:hover,.profile-tab.active{background:var(--primary);color:#fff;border-color:var(--primary);}

    /* Info row */
    .info-row{display:flex;align-items:center;padding:.7rem 0;border-bottom:1px solid rgba(0,0,0,.05);}
    .info-row:last-child{border-bottom:none;}
    .info-label{font-size:.75rem;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:#6c757d;min-width:120px;}
    .info-value{font-size:.88rem;color:#343a40;font-weight:500;}

    /* Danger zone */
    .danger-zone{background:rgba(231,76,60,.05);border:1px solid rgba(231,76,60,.2);border-radius:16px;padding:1.2rem;}

    /* Progress */
    .progress{height:6px;border-radius:3px;}

    /* Dev credit */
    .developer-credit{text-align:center;margin:3rem auto 2rem;color:rgba(255,255,255,.6);font-size:.85rem;padding-top:1.2rem;border-top:1px solid rgba(255,255,255,.1);max-width:700px;}
    .developer-credit i.bi-heart-fill{color:#e74c3c;animation:heartbeat 1.5s ease infinite;}
    .developer-credit strong{color:var(--primary);}
    @keyframes heartbeat{0%,100%{transform:scale(1)}25%{transform:scale(1.1)}35%{transform:scale(1.15)}45%{transform:scale(1.1)}}

    /* Scroll margin */
    #profile-overview,#edit-profile,#change-password,#activity-stats,#admin-history,#security{scroll-margin-top:80px;}

    @media(max-width:768px){
      .hero h1{font-size:1.7rem;}
      .profile-avatar,.profile-avatar-placeholder{width:90px;height:90px;font-size:2.2rem;}
      .quick-nav-item{padding:.4rem .8rem;font-size:.76rem;}
    }
  </style>
</head>
<body>

<!-- ── Navbar ── -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand fw-bold" href="index.php"><i class="bi bi-building me-1"></i>BAYAWAN HOTEL ADMIN</a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav"><span class="navbar-toggler-icon"></span></button>
    <div class="collapse navbar-collapse" id="navbarNav">
      <div class="navbar-nav ms-auto">
        <div class="nav-item position-relative me-2">
          <a class="nav-link" href="notifications.php"><i class="bi bi-bell"></i>
            <?php if($notificationCount>0):?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.6rem;"><?=$notificationCount?></span><?php endif;?>
          </a>
        </div>
        <a class="nav-link" href="index.php"><i class="bi bi-speedometer2 me-1"></i>Dashboard</a>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"><i class="bi bi-grid-3x3-gap-fill me-1"></i>Management</a>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item" href="messages.php"><i class="bi bi-envelope me-2"></i>Messages <?php if($unreadCount>0):?><span class="badge bg-danger float-end"><?=$unreadCount?></span><?php endif;?></a></li>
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
          <a class="nav-link dropdown-toggle active" href="#" role="button" data-bs-toggle="dropdown"><i class="bi bi-person-circle me-1"></i>Admin</a>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item active" href="profile.php"><i class="bi bi-person me-2"></i>Profile</a></li>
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
    <div class="hero-badge"><i class="bi bi-person-badge me-2"></i><?=$greeting?>, Admin <?=htmlspecialchars(explode(' ',$admin['full_name'])[0])?>!</div>
    <h1 class="fw-bold">My Admin Profile</h1>
    <p class="lead opacity-75">Manage your account, preferences, and activity</p>
  </div>
</section>

<div class="container mt-3 pb-5">

  <!-- ── Quick nav ── -->
  <div class="quick-nav" id="quickNav">
    <a href="#profile-overview"  class="quick-nav-item"><i class="bi bi-person-circle"></i> Overview</a>
    <a href="#edit-profile"      class="quick-nav-item"><i class="bi bi-pencil-square"></i> Edit Profile</a>
    <a href="#change-password"   class="quick-nav-item"><i class="bi bi-key"></i> Password</a>
    <a href="#activity-stats"    class="quick-nav-item"><i class="bi bi-bar-chart"></i> Activity</a>
    <a href="#admin-history"     class="quick-nav-item"><i class="bi bi-clock-history"></i> History</a>
    <a href="#security"          class="quick-nav-item"><i class="bi bi-shield-check"></i> Security</a>
  </div>

  <!-- ── Flash message ── -->
  <?php if($flashMsg): ?>
    <div class="alert alert-<?=$flashType?> alert-dismissible fade show" style="border-radius:14px;border:none;">
      <i class="bi bi-<?=$flashType==='success'?'check-circle':'exclamation-triangle'?>-fill me-2"></i>
      <?=htmlspecialchars($flashMsg)?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
  <?php endif; ?>

  <!-- ══════════════════════════════════════════════════════════
       PROFILE OVERVIEW
  ═════════════════════════════════════════════════════════════ -->
  <div id="profile-overview" class="row g-3 mb-4">

    <!-- Avatar + info card -->
    <div class="col-md-4">
      <div class="card h-100">
        <div class="card-body text-center py-4">
          <!-- Avatar -->
          <div class="profile-avatar-wrap mb-3">
            <?php if(!empty($admin['profile_image']) && file_exists('../'.$admin['profile_image'])): ?>
              <img src="../<?=htmlspecialchars($admin['profile_image'])?>" alt="Profile" class="profile-avatar" id="previewImg">
            <?php else: ?>
              <div class="profile-avatar-placeholder mx-auto" id="previewImg">
                <i class="bi bi-person-fill"></i>
              </div>
            <?php endif; ?>
            <label for="avatarFileInput" class="avatar-upload-btn" title="Change photo">
              <i class="bi bi-camera-fill"></i>
            </label>
          </div>

          <h5 class="fw-bold mb-1"><?=htmlspecialchars($admin['full_name'])?></h5>
          <div class="mb-2"><span class="admin-badge"><i class="bi bi-shield-lock-fill"></i>Administrator</span></div>
          <p class="text-muted small mb-1"><i class="bi bi-envelope me-1"></i><?=htmlspecialchars($admin['email'])?></p>
          <?php if($admin['phone']): ?><p class="text-muted small mb-1"><i class="bi bi-telephone me-1"></i><?=htmlspecialchars($admin['phone'])?></p><?php endif;?>
          <p class="text-muted small mb-3"><i class="bi bi-calendar-plus me-1"></i>Joined <?=date('M Y',strtotime($admin['created_at']))?></p>

          <?php if($admin['is_verified']): ?>
            <span class="badge bg-success mb-3"><i class="bi bi-patch-check-fill me-1"></i>Verified Account</span>
          <?php endif;?>

          <!-- Quick photo upload form -->
          <form method="POST" enctype="multipart/form-data" id="avatarForm" class="mb-2">
            <input type="file" name="profile_image" id="avatarFileInput" accept="image/*" class="d-none" onchange="previewAndSubmit(this)">
            <button type="submit" name="upload_image" id="avatarSubmitBtn" class="d-none"></button>
          </form>

          <?php if(!empty($admin['profile_image'])): ?>
          <form method="POST" onsubmit="return confirm('Remove your profile photo?')">
            <button type="submit" name="remove_image" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1"></i>Remove Photo</button>
          </form>
          <?php endif;?>
        </div>
      </div>
    </div>

    <!-- Info + last login card -->
    <div class="col-md-5">
      <div class="card h-100">
        <div class="card-header"><h6><i class="bi bi-info-circle me-2"></i>Account Information</h6></div>
        <div class="card-body">
          <div class="info-row"><span class="info-label">Full Name</span><span class="info-value fw-bold"><?=htmlspecialchars($admin['full_name'])?></span></div>
          <div class="info-row"><span class="info-label">Email</span><span class="info-value"><?=htmlspecialchars($admin['email'])?></span></div>
          <div class="info-row"><span class="info-label">Phone</span><span class="info-value"><?=htmlspecialchars($admin['phone']??'—')?></span></div>
          <div class="info-row"><span class="info-label">Role</span><span class="info-value"><span class="badge bg-primary">Admin</span></span></div>
          <div class="info-row"><span class="info-label">Status</span>
            <span class="info-value"><span class="badge bg-<?=$admin['is_verified']?'success':'warning'?>"><?=$admin['is_verified']?'Verified':'Pending'?></span></span>
          </div>
          <div class="info-row"><span class="info-label">Joined</span><span class="info-value"><?=date('F j, Y',strtotime($admin['created_at']))?></span></div>
          <div class="info-row"><span class="info-label">Last Login</span>
            <span class="info-value"><?=$admin['last_login']?date('M j, Y g:i A',strtotime($admin['last_login'])):'—'?></span>
          </div>
          <?php if($admin['address']): ?>
          <div class="info-row"><span class="info-label">Address</span><span class="info-value"><?=htmlspecialchars($admin['address'])?></span></div>
          <?php endif;?>
        </div>
      </div>
    </div>

    <!-- Quick stats column -->
    <div class="col-md-3">
      <div class="row g-2">
        <div class="col-6"><div class="stat-mini"><div class="val"><?=$totalBookingsManaged?></div><div class="lbl">Actions Logged</div></div></div>
        <div class="col-6"><div class="stat-mini success"><div class="val"><?=$totalCheckins?></div><div class="lbl">Check-ins</div></div></div>
        <div class="col-6"><div class="stat-mini info"><div class="val"><?=$totalCheckouts?></div><div class="lbl">Check-outs</div></div></div>
        <div class="col-6"><div class="stat-mini warning"><div class="val"><?=$totalExtApproved?></div><div class="lbl">Ext. Approved</div></div></div>
        <div class="col-6"><div class="stat-mini purple"><div class="val"><?=$totalResponded?></div><div class="lbl">Reviews Replied</div></div></div>
        <div class="col-6"><div class="stat-mini danger"><div class="val"><?=$totalRCProcessed?></div><div class="lbl">Room Changes</div></div></div>
        <div class="col-12"><div class="stat-mini info"><div class="val"><?=$messagesSent?></div><div class="lbl">Messages Sent</div></div></div>
      </div>
    </div>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       EDIT PROFILE
  ═════════════════════════════════════════════════════════════ -->
  <div id="edit-profile" class="row g-3 mb-4">
    <div class="col-12">
      <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h6><i class="bi bi-pencil-square me-2"></i>Edit Profile Information</h6>
          <span class="badge bg-primary" style="font-size:.7rem;">All fields auto-saved on submit</span>
        </div>
        <div class="card-body">
          <form method="POST" id="profileForm">
            <div class="row g-3">
              <div class="col-md-6">
                <label class="form-label">Full Name <span class="text-danger">*</span></label>
                <div class="input-group">
                  <span class="input-group-text"><i class="bi bi-person"></i></span>
                  <input type="text" class="form-control" name="full_name" value="<?=htmlspecialchars($admin['full_name'])?>" required placeholder="Your full name" style="border-radius:0 12px 12px 0;">
                </div>
              </div>
              <div class="col-md-6">
                <label class="form-label">Email Address <span class="text-danger">*</span></label>
                <div class="input-group">
                  <span class="input-group-text"><i class="bi bi-envelope"></i></span>
                  <input type="email" class="form-control" name="email" value="<?=htmlspecialchars($admin['email'])?>" required placeholder="admin@example.com" style="border-radius:0 12px 12px 0;">
                </div>
              </div>
              <div class="col-md-6">
                <label class="form-label">Phone Number</label>
                <div class="input-group">
                  <span class="input-group-text"><i class="bi bi-telephone"></i></span>
                  <input type="text" class="form-control" name="phone" value="<?=htmlspecialchars($admin['phone']??'')?>" placeholder="+63 XXX XXX XXXX" style="border-radius:0 12px 12px 0;">
                </div>
              </div>
              <div class="col-md-6">
                <label class="form-label">Address</label>
                <div class="input-group">
                  <span class="input-group-text"><i class="bi bi-geo-alt"></i></span>
                  <input type="text" class="form-control" name="address" value="<?=htmlspecialchars($admin['address']??'')?>" placeholder="Optional address" style="border-radius:0 12px 12px 0;">
                </div>
              </div>
              <div class="col-12">
                <button type="submit" name="update_profile" class="btn btn-primary px-4">
                  <i class="bi bi-check-circle me-2"></i>Save Profile Changes
                </button>
              </div>
            </div>
          </form>
        </div>
      </div>
    </div>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       CHANGE PASSWORD
  ═════════════════════════════════════════════════════════════ -->
  <div id="change-password" class="row g-3 mb-4">
    <div class="col-md-7">
      <div class="card">
        <div class="card-header"><h6><i class="bi bi-key me-2"></i>Change Password</h6></div>
        <div class="card-body">
          <form method="POST" id="passwordForm" autocomplete="off">
            <div class="mb-3">
              <label class="form-label">Current Password <span class="text-danger">*</span></label>
              <div class="input-group">
                <span class="input-group-text"><i class="bi bi-lock"></i></span>
                <input type="password" class="form-control" name="current_password" id="currentPassword" required placeholder="Enter your current password" style="border-radius:0 12px 0 0;">
                <button type="button" class="btn btn-outline-secondary" onclick="togglePass('currentPassword',this)" style="border-radius:0 12px 12px 0;font-size:.85rem;"><i class="bi bi-eye"></i></button>
              </div>
            </div>
            <div class="mb-3">
              <label class="form-label">New Password <span class="text-danger">*</span></label>
              <div class="input-group">
                <span class="input-group-text"><i class="bi bi-lock-fill"></i></span>
                <input type="password" class="form-control" name="new_password" id="newPassword" required placeholder="At least 8 characters" oninput="checkStrength(this.value)" style="border-radius:0 12px 0 0;">
                <button type="button" class="btn btn-outline-secondary" onclick="togglePass('newPassword',this)" style="border-radius:0 12px 12px 0;font-size:.85rem;"><i class="bi bi-eye"></i></button>
              </div>
              <div class="strength-bar mt-1"><div class="strength-fill" id="strengthFill" style="width:0%;background:#e74c3c;"></div></div>
              <small id="strengthText" class="text-muted d-block mt-1"></small>
            </div>
            <div class="mb-3">
              <label class="form-label">Confirm New Password <span class="text-danger">*</span></label>
              <div class="input-group">
                <span class="input-group-text"><i class="bi bi-lock-fill"></i></span>
                <input type="password" class="form-control" name="confirm_password" id="confirmPassword" required placeholder="Repeat new password" oninput="checkMatch()" style="border-radius:0 12px 0 0;">
                <button type="button" class="btn btn-outline-secondary" onclick="togglePass('confirmPassword',this)" style="border-radius:0 12px 12px 0;font-size:.85rem;"><i class="bi bi-eye"></i></button>
              </div>
              <small id="matchText" class="d-block mt-1"></small>
            </div>
            <button type="submit" name="change_password" class="btn btn-success px-4">
              <i class="bi bi-shield-check me-2"></i>Update Password
            </button>
          </form>
        </div>
      </div>
    </div>
    <div class="col-md-5">
      <div class="card h-100">
        <div class="card-header"><h6><i class="bi bi-info-circle me-2"></i>Password Guidelines</h6></div>
        <div class="card-body">
          <ul class="list-unstyled mb-0" style="font-size:.85rem;">
            <li class="mb-2"><i class="bi bi-check-circle-fill text-success me-2"></i>At least <strong>8 characters</strong></li>
            <li class="mb-2"><i class="bi bi-check-circle-fill text-success me-2"></i>Mix of <strong>uppercase &amp; lowercase</strong></li>
            <li class="mb-2"><i class="bi bi-check-circle-fill text-success me-2"></i>Include <strong>numbers</strong></li>
            <li class="mb-2"><i class="bi bi-check-circle-fill text-success me-2"></i>Use <strong>special characters</strong> (!, @, #…)</li>
            <li class="mb-2"><i class="bi bi-x-circle-fill text-danger me-2"></i>Avoid <strong>common passwords</strong></li>
            <li class="mb-2"><i class="bi bi-x-circle-fill text-danger me-2"></i>Don't reuse old passwords</li>
          </ul>
          <hr>
          <div class="d-flex align-items-center gap-2">
            <div style="width:10px;height:10px;border-radius:50%;background:#e74c3c;"></div><small>Weak</small>
            <div style="width:10px;height:10px;border-radius:50%;background:#f39c12;margin-left:.5rem;"></div><small>Fair</small>
            <div style="width:10px;height:10px;border-radius:50%;background:#27ae60;margin-left:.5rem;"></div><small>Strong</small>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       ACTIVITY STATS & CHARTS
  ═════════════════════════════════════════════════════════════ -->
  <div id="activity-stats" class="row g-3 mb-4">
    <!-- Activity chart -->
    <div class="col-md-8">
      <div class="chart-card">
        <div class="chart-card-header">
          <h6><i class="bi bi-activity text-primary me-2"></i>My Actions — Last 14 Days</h6>
          <span class="badge" style="background:var(--primary);color:#fff;border-radius:50px;padding:.25rem .7rem;font-size:.72rem;">Total: <?=$totalBookingsManaged?></span>
        </div>
        <div class="chart-md">
          <?php if(!empty($actDays)): ?><canvas id="activityChart"></canvas>
          <?php else: ?><div class="text-center py-5 text-muted"><i class="bi bi-bar-chart fs-3 d-block mb-2"></i><small>No activity data yet</small></div><?php endif;?>
        </div>
      </div>
    </div>

    <!-- Action breakdown donut -->
    <div class="col-md-4">
      <div class="chart-card h-100">
        <div class="chart-card-header"><h6><i class="bi bi-pie-chart text-success me-2"></i>Action Breakdown</h6></div>
        <div class="chart-sm mb-2"><canvas id="actionBreakdownChart"></canvas></div>
        <div style="font-size:.75rem;">
          <?php
          $breakdownData = [
            'Check-ins'    => $totalCheckins,
            'Check-outs'   => $totalCheckouts,
            'Ext. Approved'=> $totalExtApproved,
            'Rm Changes'   => $totalRCProcessed,
            'Replied'      => $totalResponded,
          ];
          $bdColors = ['#e67e22','#27ae60','#9b59b6','#3498db','#f39c12'];
          $bi=0;
          foreach($breakdownData as $lbl=>$val): if($val>0): ?>
          <div class="d-flex align-items-center mb-1">
            <span style="width:10px;height:10px;border-radius:3px;background:<?=$bdColors[$bi]?>;margin-right:6px;display:inline-block;flex-shrink:0;"></span>
            <span class="text-muted flex-grow-1"><?=$lbl?></span>
            <span class="fw-bold"><?=$val?></span>
          </div>
          <?php endif; $bi++; endforeach;?>
        </div>
      </div>
    </div>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       ADMIN HISTORY + REVIEW RESPONSES
  ═════════════════════════════════════════════════════════════ -->
  <div id="admin-history" class="row g-3 mb-4">

    <!-- Booking action history -->
    <div class="col-md-7">
      <div class="card h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h6><i class="bi bi-clock-history me-2"></i>My Booking Actions (Last 20)</h6>
          <span class="badge bg-primary"><?=$totalBookingsManaged?> total</span>
        </div>
        <div class="card-body" style="max-height:420px;overflow-y:auto;">
          <?php if(empty($adminHistory)): ?>
            <div class="text-center py-4 text-muted"><i class="bi bi-journal-x fs-3 d-block mb-2"></i><small>No booking actions yet</small></div>
          <?php else: foreach($adminHistory as $h):
            $actionIcon = match($h['action']){
              'created'     => 'plus-circle',
              'confirmed'   => 'check-circle',
              'checked_in'  => 'box-arrow-in-right',
              'checked_out' => 'box-arrow-right',
              'cancelled'   => 'x-circle',
              'extended'    => 'calendar-plus',
              'room_changed'=> 'arrow-left-right',
              'modified'    => 'pencil',
              'no_show'     => 'person-slash',
              default       => 'gear'
            };
            $actionClass = match($h['action']){
              'created'     => 'created',
              'confirmed'   => 'confirmed',
              'checked_in'  => 'checked_in',
              'checked_out' => 'checked_out',
              'cancelled'   => 'cancelled',
              'extended'    => 'extended',
              'room_changed'=> 'room_changed',
              default       => 'other'
            };
          ?>
          <div class="history-item">
            <div class="history-dot <?=$actionClass?>"><i class="bi bi-<?=$actionIcon?>"></i></div>
            <div class="history-content">
              <div class="history-title">
                <?=ucfirst(str_replace('_',' ',$h['action']))?>
                — <strong><?=htmlspecialchars($h['guest_name']??'Guest')?></strong>
                (Room <?=htmlspecialchars($h['room_number']??'N/A')?>)
              </div>
              <div class="history-sub">
                <i class="bi bi-calendar3 me-1"></i><?=date('M d, Y · g:i A',strtotime($h['created_at']))?>
                <?php if($h['notes']):?> &nbsp;·&nbsp; <?=htmlspecialchars(mb_strimwidth($h['notes'],0,50,'…'))?><?php endif;?>
              </div>
            </div>
          </div>
          <?php endforeach; endif;?>
        </div>
      </div>
    </div>

    <!-- Review responses + sent messages -->
    <div class="col-md-5">
      <div class="card mb-3">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h6><i class="bi bi-reply me-2"></i>My Review Responses</h6>
          <a href="reviews.php" class="btn btn-sm btn-outline-light">All Reviews</a>
        </div>
        <div class="card-body">
          <?php if(empty($adminResponses)): ?>
            <div class="text-center py-3 text-muted"><i class="bi bi-star fs-3 d-block mb-2"></i><small>No responses yet</small></div>
          <?php else: foreach($adminResponses as $rv): ?>
            <div class="d-flex align-items-start gap-2 mb-3">
              <div style="width:34px;height:34px;border-radius:50%;background:rgba(243,156,18,.15);color:#b7770d;display:flex;align-items:center;justify-content:center;font-size:.85rem;flex-shrink:0;"><i class="bi bi-star"></i></div>
              <div class="flex-grow-1 min-w-0">
                <div class="fw-bold" style="font-size:.82rem;"><?=htmlspecialchars($rv['guest_name'])?></div>
                <small class="text-muted">Room <?=$rv['room_number']?> &nbsp;·&nbsp;
                  <?php for($s=1;$s<=5;$s++):?><i class="bi bi-star<?=$s<=$rv['rating']?'-fill':''?> text-warning" style="font-size:.6rem;"></i><?php endfor;?>
                </small><br>
                <small class="text-muted d-block" style="font-size:.73rem;">"<?=htmlspecialchars(mb_strimwidth($rv['staff_response']??'',0,55,'…'))?>"</small>
                <small class="text-muted" style="font-size:.7rem;"><i class="bi bi-clock me-1"></i><?=timeAgo($rv['responded_at']??$rv['created_at'])?></small>
              </div>
            </div>
          <?php endforeach; endif;?>
        </div>
      </div>

      <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h6><i class="bi bi-send me-2"></i>Recent Messages Sent</h6>
          <a href="messages.php" class="btn btn-sm btn-outline-light">All Messages</a>
        </div>
        <div class="card-body">
          <?php if(empty($sentMessages)): ?>
            <div class="text-center py-3 text-muted"><i class="bi bi-envelope fs-3 d-block mb-2"></i><small>No messages sent yet</small></div>
          <?php else: foreach($sentMessages as $m): ?>
            <div class="d-flex align-items-start gap-2 mb-3">
              <div style="width:34px;height:34px;border-radius:50%;background:rgba(155,89,182,.15);color:#9b59b6;display:flex;align-items:center;justify-content:center;font-size:.85rem;flex-shrink:0;"><i class="bi bi-envelope"></i></div>
              <div class="flex-grow-1 min-w-0">
                <div class="fw-bold" style="font-size:.82rem;">To: <?=htmlspecialchars($m['receiver_name']??'Guest')?></div>
                <div class="text-muted" style="font-size:.78rem;"><?=htmlspecialchars(mb_strimwidth($m['subject'],0,40,'…'))?></div>
                <small class="text-muted" style="font-size:.7rem;"><i class="bi bi-clock me-1"></i><?=timeAgo($m['created_at'])?></small>
              </div>
            </div>
          <?php endforeach; endif;?>
        </div>
      </div>
    </div>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       SECURITY & ACCOUNT SETTINGS
  ═════════════════════════════════════════════════════════════ -->
  <div id="security" class="row g-3 mb-4">
    <div class="col-md-6">
      <div class="card h-100">
        <div class="card-header"><h6><i class="bi bi-shield-check me-2"></i>Security Overview</h6></div>
        <div class="card-body">

          <!-- Account security score -->
          <?php
          $score = 0;
          $scoreItems = [];
          if($admin['is_verified']){ $score+=25; $scoreItems[]=['Verified account','success']; }
          else { $scoreItems[]=['Account not verified','danger']; }
          if(!empty($admin['phone'])){ $score+=20; $scoreItems[]=['Phone number set','success']; }
          else { $scoreItems[]=['No phone number','warning']; }
          if(!empty($admin['profile_image'])){ $score+=10; $scoreItems[]=['Profile photo uploaded','success']; }
          else { $scoreItems[]=['No profile photo','warning']; }
          if(strlen($admin['password'])>=60){ $score+=30; $scoreItems[]=['Password is hashed (bcrypt)','success']; }
          if(!empty($admin['address'])){ $score+=15; $scoreItems[]=['Address on file','success']; }
          else { $scoreItems[]=['No address on file','warning']; }
          $scoreColor = $score>=80?'#27ae60':($score>=50?'#f39c12':'#e74c3c');
          $scoreLabel = $score>=80?'Strong':($score>=50?'Fair':'Weak');
          ?>
          <div class="text-center mb-3">
            <div style="font-size:2.8rem;font-weight:800;color:<?=$scoreColor?>;line-height:1;"><?=$score?></div>
            <div style="font-size:.78rem;font-weight:700;text-transform:uppercase;letter-spacing:1px;color:<?=$scoreColor?>;"><?=$scoreLabel?> Security</div>
            <div class="progress mt-2" style="height:8px;">
              <div class="progress-bar" style="width:<?=$score?>%;background:<?=$scoreColor?>;border-radius:4px;"></div>
            </div>
          </div>
          <?php foreach($scoreItems as [$label,$type]): ?>
          <div class="d-flex align-items-center gap-2 mb-2" style="font-size:.82rem;">
            <i class="bi bi-<?=$type==='success'?'check-circle-fill text-success':'exclamation-triangle-fill text-'.$type?>"></i>
            <span><?=$label?></span>
          </div>
          <?php endforeach;?>
        </div>
      </div>
    </div>

    <div class="col-md-6">
      <div class="card h-100">
        <div class="card-header"><h6><i class="bi bi-gear me-2"></i>Account Settings</h6></div>
        <div class="card-body">

          <!-- Account status info -->
          <div class="d-flex justify-content-between align-items-center p-3 mb-3 rounded" style="background:#f8f9fa;">
            <div>
              <div class="fw-bold" style="font-size:.85rem;">Account Status</div>
              <small class="text-muted">Your admin account is active</small>
            </div>
            <span class="badge bg-success"><i class="bi bi-circle-fill me-1" style="font-size:.5rem;"></i>Active</span>
          </div>

          <div class="d-flex justify-content-between align-items-center p-3 mb-3 rounded" style="background:#f8f9fa;">
            <div>
              <div class="fw-bold" style="font-size:.85rem;">Verification</div>
              <small class="text-muted">Email <?=$admin['is_verified']?'verified':'not verified'?></small>
            </div>
            <?php if($admin['is_verified']): ?>
              <span class="badge bg-success"><i class="bi bi-patch-check-fill me-1"></i>Verified</span>
            <?php else: ?>
              <span class="badge bg-warning">Unverified</span>
            <?php endif;?>
          </div>

          <div class="d-flex justify-content-between align-items-center p-3 mb-3 rounded" style="background:#f8f9fa;">
            <div>
              <div class="fw-bold" style="font-size:.85rem;">Role</div>
              <small class="text-muted">Full administrator privileges</small>
            </div>
            <span class="badge bg-primary"><i class="bi bi-shield-lock-fill me-1"></i>Admin</span>
          </div>

          <div class="d-flex justify-content-between align-items-center p-3 mb-4 rounded" style="background:#f8f9fa;">
            <div>
              <div class="fw-bold" style="font-size:.85rem;">Notifications</div>
              <small class="text-muted"><?=$totalNotifs?> total · <?=$notificationCount?> unread</small>
            </div>
            <a href="notifications.php" class="btn btn-sm btn-outline-primary" style="border-radius:50px;font-size:.75rem;">View All</a>
          </div>

          <!-- Danger zone -->
          <div class="danger-zone">
            <h6 class="text-danger mb-2" style="font-size:.85rem;"><i class="bi bi-exclamation-triangle-fill me-2"></i>Danger Zone</h6>
            <p class="text-muted mb-3" style="font-size:.78rem;">These actions affect your session and account.</p>
            <div class="d-flex gap-2 flex-wrap">
              <a href="../logout.php" class="btn btn-sm btn-danger" onclick="return confirm('Log out now?')">
                <i class="bi bi-box-arrow-right me-1"></i>Sign Out
              </a>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- Back button -->
  <div class="text-center mt-3">
    <a href="index.php" class="btn btn-outline-light px-5"><i class="bi bi-arrow-left me-2"></i>Back to Dashboard</a>
  </div>

  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i>
    by <strong>Klyde M Castro</strong> · <?=date('Y')?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// ── Avatar preview & submit ───────────────────────────────────────
function previewAndSubmit(input) {
    if (!input.files || !input.files[0]) return;
    const file = input.files[0];
    if (file.size > 3 * 1024 * 1024) { alert('Image must be under 3 MB.'); input.value=''; return; }
    const reader = new FileReader();
    reader.onload = e => {
        const prev = document.getElementById('previewImg');
        if (prev.tagName === 'IMG') {
            prev.src = e.target.result;
        } else {
            const img = document.createElement('img');
            img.src = e.target.result;
            img.className = 'profile-avatar';
            img.id = 'previewImg';
            prev.replaceWith(img);
        }
    };
    reader.readAsDataURL(file);
    document.getElementById('avatarSubmitBtn').click();
}

// ── Password toggle ───────────────────────────────────────────────
function togglePass(id, btn) {
    const inp = document.getElementById(id);
    const isText = inp.type === 'text';
    inp.type = isText ? 'password' : 'text';
    btn.innerHTML = isText ? '<i class="bi bi-eye"></i>' : '<i class="bi bi-eye-slash"></i>';
}

// ── Password strength ─────────────────────────────────────────────
function checkStrength(val) {
    const fill = document.getElementById('strengthFill');
    const text = document.getElementById('strengthText');
    let score = 0;
    if (val.length >= 8)  score++;
    if (/[A-Z]/.test(val)) score++;
    if (/[0-9]/.test(val)) score++;
    if (/[^A-Za-z0-9]/.test(val)) score++;
    const map = [
        {pct:0,  color:'#e9ecef', label:''},
        {pct:25, color:'#e74c3c', label:'Weak'},
        {pct:50, color:'#f39c12', label:'Fair'},
        {pct:75, color:'#3498db', label:'Good'},
        {pct:100,color:'#27ae60', label:'Strong'},
    ];
    const s = map[score] || map[0];
    fill.style.width  = s.pct + '%';
    fill.style.background = s.color;
    text.textContent  = s.label;
    text.style.color  = s.color;
}

// ── Password match ────────────────────────────────────────────────
function checkMatch() {
    const np = document.getElementById('newPassword').value;
    const cp = document.getElementById('confirmPassword').value;
    const el = document.getElementById('matchText');
    if (!cp) { el.textContent=''; return; }
    if (np === cp) { el.textContent='✓ Passwords match'; el.style.color='#27ae60'; }
    else           { el.textContent='✗ Passwords do not match'; el.style.color='#e74c3c'; }
}

// ── Quick-nav smooth scroll + draggable ──────────────────────────
const qn=document.getElementById('quickNav');
let dragging=false,sx,sy,il,it;
if(qn){
    qn.addEventListener('mousedown',e=>{
        if(e.target===qn||e.target.classList.contains('quick-nav')){dragging=true;qn.classList.add('dragging');sx=e.clientX;sy=e.clientY;const r=qn.getBoundingClientRect();il=r.left;it=r.top;e.preventDefault();}
    });
    document.addEventListener('mousemove',e=>{if(!dragging)return;const vw=window.innerWidth,vh=window.innerHeight,r=qn.getBoundingClientRect();qn.style.position='fixed';qn.style.left=Math.max(10,Math.min(vw-r.width-10,il+e.clientX-sx))+'px';qn.style.top=Math.max(10,Math.min(vh-r.height-10,it+e.clientY-sy))+'px';e.preventDefault();});
    document.addEventListener('mouseup',()=>{dragging=false;qn.classList.remove('dragging');});
    qn.addEventListener('dblclick',()=>{qn.style.position='';qn.style.left='';qn.style.top='';});
    qn.querySelectorAll('.quick-nav-item').forEach(a=>{a.addEventListener('click',e=>{const t=document.querySelector(a.getAttribute('href'));if(t){e.preventDefault();t.scrollIntoView({behavior:'smooth'});}});});
}

// ── Charts ────────────────────────────────────────────────────────
Chart.defaults.font.family = "'Inter', sans-serif";
Chart.defaults.font.size   = 10;
Chart.defaults.color       = '#6c757d';

document.addEventListener('DOMContentLoaded', () => {

    // Activity bar chart
    <?php if(!empty($actDays)): ?>
    new Chart('activityChart', {
        type: 'bar',
        data: {
            labels: <?=json_encode($actDays)?>,
            datasets: [{
                label: 'Actions',
                data: <?=json_encode($actCounts)?>,
                backgroundColor: 'rgba(230,126,34,.65)',
                borderRadius: 5,
                hoverBackgroundColor: '#e67e22'
            }]
        },
        options: {
            responsive: true, maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: {
                y: { beginAtZero:true, grid:{ color:'rgba(0,0,0,.04)' }, ticks:{ stepSize:1, font:{size:9} } },
                x: { grid:{ display:false }, ticks:{ font:{size:9} } }
            }
        }
    });
    <?php endif;?>

    // Action breakdown donut
    const bdData = [<?=$totalCheckins?>,<?=$totalCheckouts?>,<?=$totalExtApproved?>,<?=$totalRCProcessed?>,<?=$totalResponded?>];
    const bdLabels = ['Check-ins','Check-outs','Ext Approved','Rm Changes','Replied'];
    const bdColors = ['#e67e22','#27ae60','#9b59b6','#3498db','#f39c12'];
    // Filter out zeros
    const filteredData   = bdData.filter(v=>v>0);
    const filteredLabels = bdLabels.filter((_,i)=>bdData[i]>0);
    const filteredColors = bdColors.filter((_,i)=>bdData[i]>0);
    if (filteredData.length > 0) {
        new Chart('actionBreakdownChart', {
            type: 'doughnut',
            data: {
                labels: filteredLabels,
                datasets: [{ data: filteredData, backgroundColor: filteredColors, borderWidth: 0, hoverOffset: 8 }]
            },
            options: {
                responsive: true, maintainAspectRatio: false, cutout: '58%',
                plugins: { legend: { display: false } }
            }
        });
    } else {
        const ctx = document.getElementById('actionBreakdownChart');
        if(ctx) ctx.parentNode.innerHTML = '<div class="text-center py-4 text-muted"><i class="bi bi-pie-chart fs-3 d-block mb-2"></i><small>No actions yet</small></div>';
    }
});

// ── Auto-dismiss flash alerts ─────────────────────────────────────
setTimeout(()=>document.querySelectorAll('.alert').forEach(a=>bootstrap.Alert.getOrCreateInstance(a).close()), 5000);
</script>
</body>
</html>