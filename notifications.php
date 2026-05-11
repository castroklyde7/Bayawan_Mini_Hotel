<?php
// notifications.php - User notifications page
require_once 'config.php';
require_once 'functions.php';

// Require login
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];

// Mark notification as read
if (isset($_GET['mark_read']) && is_numeric($_GET['mark_read'])) {
    $notif_id = (int)$_GET['mark_read'];
    $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = ? AND user_id = ?");
    $stmt->execute([$notif_id, $user_id]);
    header("Location: notifications.php");
    exit;
}

// Mark all as read
if (isset($_GET['mark_all_read'])) {
    $stmt = $pdo->prepare("UPDATE notifications SET is_read = 1, read_at = NOW() WHERE user_id = ? AND is_read = 0");
    $stmt->execute([$user_id]);
    header("Location: notifications.php");
    exit;
}

// Delete notification
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $notif_id = (int)$_GET['delete'];
    $stmt = $pdo->prepare("DELETE FROM notifications WHERE id = ? AND user_id = ?");
    $stmt->execute([$notif_id, $user_id]);
    header("Location: notifications.php");
    exit;
}

// Clear all notifications
if (isset($_GET['clear_all'])) {
    $stmt = $pdo->prepare("DELETE FROM notifications WHERE user_id = ?");
    $stmt->execute([$user_id]);
    header("Location: notifications.php");
    exit;
}

// Get user info
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$user_id]);
$user = $stmt->fetch();

// Get notifications with pagination
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;

// Count total notifications
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ?");
$countStmt->execute([$user_id]);
$totalNotifications = $countStmt->fetchColumn();
$totalPages = ceil($totalNotifications / $limit);

// Get notifications
$stmt = $pdo->prepare("
    SELECT * FROM notifications 
    WHERE user_id = ? 
    ORDER BY 
        is_read ASC,
        created_at DESC 
    LIMIT ? OFFSET ?
");
$stmt->execute([$user_id, $limit, $offset]);
$notifications = $stmt->fetchAll();

// Get unread count for navbar
$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$unreadStmt->execute([$user_id]);
$unreadCount = $unreadStmt->fetchColumn();

// Get unread messages count
$msgStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$msgStmt->execute([$user_id]);
$unreadMessages = $msgStmt->fetchColumn();

// Greeting
$hour = (int)date('H');
$greeting = $hour < 12 ? 'Good Morning' : ($hour < 17 ? 'Good Afternoon' : 'Good Evening');
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications - Bayawan Mini Hotel</title>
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
            background: linear-gradient(135deg, rgba(0,0,0,0.7), rgba(0,0,0,0.5)),
                        url('pics/new.jpg') center/cover no-repeat fixed;
            min-height: 100vh;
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

/* This is the key fix - allows clicks to pass through the overlay */
.hero::before {
  content: "";
  position: absolute;
  inset: 0;
  background: linear-gradient(to bottom, rgba(0,0,0,0.3), rgba(0,0,0,0.5));
  pointer-events: none; /* This allows clicks to pass through to elements below */
}

/* Keep hero content interactive */
.hero-content {
  position: relative;
  z-index: 2;
  pointer-events: auto;
}

/* Ensure the badge and text remain clickable */
.hero-badge, .hero h1, .hero .lead {
  pointer-events: auto;
}
        
        /* Hero Section */
        .hero {
            min-height: 25vh;
            display: flex;
            align-items: center;
            justify-content: center;
            text-align: center;
            color: white;
            position: relative;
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
        
        .hero h1 {
            font-size: 3rem;
            font-weight: 800;
            text-shadow: 2px 2px 20px rgba(0,0,0,0.3);
        }
        
        /* Main Card */
        .main-card {
            background: rgba(255,255,255,0.95);
            backdrop-filter: blur(10px);
            border-radius: 24px;
            box-shadow: 0 20px 40px rgba(0,0,0,0.2);
            overflow: hidden;
            margin-bottom: 2rem;
        }
        
        .card-header {
            background: linear-gradient(135deg, var(--secondary), var(--secondary-light));
            color: white;
            padding: 1.5rem;
            border-bottom: 3px solid var(--primary);
        }
        
        .card-header h4 {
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
            padding: 2rem;
        }
        
        /* Notification Items */
        .notification-list {
            display: flex;
            flex-direction: column;
            gap: 1rem;
        }
        
        .notification-item {
            display: flex;
            align-items: flex-start;
            gap: 1rem;
            padding: 1.2rem;
            background: rgba(255,255,255,0.8);
            border-radius: 16px;
            border-left: 4px solid transparent;
            transition: all 0.3s;
            box-shadow: 0 2px 10px rgba(0,0,0,0.05);
        }
        
        .notification-item:hover {
            transform: translateX(5px);
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
        }
        
        .notification-item.unread {
            background: rgba(230, 126, 34, 0.1);
            border-left-color: var(--primary);
        }
        
        .notification-item.read {
            opacity: 0.8;
            border-left-color: #95a5a6;
        }
        
        .notification-icon {
            width: 48px;
            height: 48px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.5rem;
            flex-shrink: 0;
        }
        
        .notification-icon.booking { background: rgba(52, 152, 219, 0.2); color: #3498db; }
        .notification-icon.payment { background: rgba(46, 204, 113, 0.2); color: #27ae60; }
        .notification-icon.food { background: rgba(230, 126, 34, 0.2); color: var(--primary); }
        .notification-icon.message { background: rgba(155, 89, 182, 0.2); color: #9b59b6; }
        .notification-icon.system { background: rgba(52, 73, 94, 0.2); color: #34495e; }
        .notification-icon.review { background: rgba(241, 196, 15, 0.2); color: #f1c40f; }
        .notification-icon.check_in { background: rgba(46, 204, 113, 0.2); color: #27ae60; }
        .notification-icon.check_out { background: rgba(231, 76, 60, 0.2); color: #e74c3c; }
        
        .notification-content {
            flex: 1;
        }
        
        .notification-title {
            font-weight: 700;
            margin-bottom: 0.3rem;
            color: var(--secondary-dark);
        }
        
        .notification-message {
            color: var(--gray-700);
            margin-bottom: 0.5rem;
            font-size: 0.95rem;
        }
        
        .notification-meta {
            display: flex;
            gap: 1rem;
            font-size: 0.8rem;
            color: var(--gray-500);
        }
        
        .notification-meta i {
            margin-right: 0.3rem;
        }
        
        .notification-actions {
            display: flex;
            gap: 0.5rem;
            flex-shrink: 0;
        }
        
        .btn-notif {
            width: 36px;
            height: 36px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            border: none;
            background: white;
            color: var(--gray-600);
            transition: all 0.3s;
            box-shadow: 0 2px 5px rgba(0,0,0,0.1);
        }
        
        .btn-notif:hover {
            transform: translateY(-2px);
        }
        
        .btn-notif.mark-read { color: var(--success); }
        .btn-notif.mark-read:hover { background: var(--success); color: white; }
        
        .btn-notif.delete { color: var(--danger); }
        .btn-notif.delete:hover { background: var(--danger); color: white; }
        
        .btn-notif.link { color: var(--info); }
        .btn-notif.link:hover { background: var(--info); color: white; }
        
        /* Empty State */
        .empty-state {
            text-align: center;
            padding: 3rem;
        }
        
        .empty-state i {
            font-size: 4rem;
            color: var(--gray-400);
            margin-bottom: 1rem;
        }
        
        .empty-state h5 {
            color: var(--gray-600);
            margin-bottom: 0.5rem;
        }
        
        .empty-state p {
            color: var(--gray-500);
        }
        
        /* Pagination */
        .pagination {
            justify-content: center;
            margin-top: 2rem;
        }
        
        .page-link {
            background: rgba(255,255,255,0.1);
            border: 1px solid rgba(255,255,255,0.2);
            color: white;
            margin: 0 0.2rem;
            border-radius: 50px;
            padding: 0.5rem 1rem;
        }
        
        .page-link:hover {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }
        
        .page-item.active .page-link {
            background: var(--primary);
            border-color: var(--primary);
        }
        
        .page-item.disabled .page-link {
            background: rgba(255,255,255,0.05);
            color: rgba(255,255,255,0.3);
            border-color: rgba(255,255,255,0.1);
        }
        
        /* Filter Tabs */
        .filter-tabs {
            display: flex;
            gap: 0.5rem;
            margin-bottom: 1.5rem;
            flex-wrap: wrap;
        }
        
        .filter-tab {
            padding: 0.5rem 1.5rem;
            border-radius: 50px;
            background: rgba(255,255,255,0.1);
            color: white;
            text-decoration: none;
            font-weight: 500;
            transition: all 0.3s;
            border: 1px solid rgba(255,255,255,0.2);
        }
        
        .filter-tab:hover,
        .filter-tab.active {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }
        
        /* Quick Stats */
        .stat-card {
            background: rgba(255,255,255,0.1);
            backdrop-filter: blur(10px);
            border-radius: 16px;
            padding: 1.5rem;
            text-align: center;
            color: white;
            border: 1px solid rgba(255,255,255,0.1);
            transition: all 0.3s;
        }
        
        .stat-card:hover {
            transform: translateY(-5px);
            background: rgba(230,126,34,0.2);
            border-color: var(--primary);
        }
        
        .stat-value {
            font-size: 2rem;
            font-weight: 800;
            color: var(--primary);
        }
        
        .stat-label {
            font-size: 0.9rem;
            text-transform: uppercase;
            letter-spacing: 1px;
            opacity: 0.8;
        }
        
        /* Developer Credit */
        .developer-credit {
            text-align: center;
            margin-top: 3rem;
            color: rgba(255,255,255,0.6);
            font-size: 0.9rem;
            padding-top: 1.5rem;
            border-top: 1px solid rgba(255,255,255,0.1);
        }
        
        .developer-credit i.bi-heart-fill {
            color: #e74c3c;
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
        }
        
        @media (max-width: 768px) {
            .hero h1 { font-size: 2rem; }
            .notification-item { flex-direction: column; }
            .notification-actions { align-self: flex-end; }
        }
    </style>
</head>
<body>

<!-- Navbar -->
<nav class="navbar navbar-expand-lg navbar-dark">
    <div class="container">
        <a class="navbar-brand" href="dashboard.php">
            <i class="bi bi-building me-2"></i>BAYAWAN MINI HOTEL
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="navbarNav">
            <ul class="navbar-nav ms-auto">
                <li class="nav-item">
                    <a class="nav-link" href="dashboard.php">
                        <i class="bi bi-house-door"></i> Dashboard
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="my-bookings.php">
                        <i class="bi bi-calendar-check"></i> My Bookings
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="messages.php">
                        <i class="bi bi-envelope"></i> Messages
                        <?php if ($unreadMessages > 0): ?>
                            <span class="badge bg-danger ms-1"><?= $unreadMessages ?></span>
                        <?php endif; ?>
                    </a>
                </li>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown">
                        <i class="bi bi-person-circle"></i> <?= sanitize(explode(' ', $user['full_name'])[0]) ?>
                    </a>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><a class="dropdown-item" href="profile.php"><i class="bi bi-person"></i> Profile</a></li>
                        <li><a class="dropdown-item" href="reviews.php"><i class="bi bi-star"></i> My Reviews</a></li>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item text-danger" href="logout.php"><i class="bi bi-box-arrow-right"></i> Logout</a></li>
                    </ul>
                </li>
            </ul>
        </div>
    </div>
</nav>

<!-- Hero Section -->
<section class="hero">
    <div class="hero-content">
        <div class="hero-badge">
            <i class="bi bi-bell me-2"></i><?= $greeting ?>, <?= sanitize(explode(' ', $user['full_name'])[0]) ?>!
        </div>
        <h1 class="display-4 fw-bold">Notifications</h1>
        <p class="lead">Stay updated with your booking activities and hotel announcements</p>
    </div>
</section>

<!-- Main Content -->
<div class="container mt-4 pb-5">

    <!-- Quick Stats -->
    <div class="row g-4 mb-5">
        <div class="col-md-4">
            <div class="stat-card">
                <div class="stat-value"><?= $totalNotifications ?></div>
                <div class="stat-label">Total Notifications</div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="stat-card">
                <div class="stat-value"><?= $unreadCount ?></div>
                <div class="stat-label">Unread</div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="stat-card">
                <div class="stat-value"><?= $totalNotifications - $unreadCount ?></div>
                <div class="stat-label">Read</div>
            </div>
        </div>
    </div>

    <!-- Main Card -->
    <div class="main-card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h4><i class="bi bi-bell-fill me-2"></i>Your Notifications</h4>
            <div>
                <?php if ($unreadCount > 0): ?>
                    <a href="?mark_all_read=1" class="btn btn-sm btn-outline-light me-2" onclick="return confirm('Mark all notifications as read?')">
                        <i class="bi bi-check-all me-1"></i>Mark All Read
                    </a>
                <?php endif; ?>
                <?php if ($totalNotifications > 0): ?>
                    <a href="?clear_all=1" class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete all notifications? This cannot be undone.')">
                        <i class="bi bi-trash me-1"></i>Clear All
                    </a>
                <?php endif; ?>
            </div>
        </div>
        
        <div class="card-body">
            <!-- Filter Tabs -->
            <div class="filter-tabs">
                <a href="notifications.php" class="filter-tab <?= !isset($_GET['filter']) ? 'active' : '' ?>">All</a>
                <a href="?filter=unread" class="filter-tab <?= isset($_GET['filter']) && $_GET['filter'] === 'unread' ? 'active' : '' ?>">Unread</a>
                <a href="?filter=booking" class="filter-tab <?= isset($_GET['filter']) && $_GET['filter'] === 'booking' ? 'active' : '' ?>">Bookings</a>
                <a href="?filter=payment" class="filter-tab <?= isset($_GET['filter']) && $_GET['filter'] === 'payment' ? 'active' : '' ?>">Payments</a>
                <a href="?filter=food" class="filter-tab <?= isset($_GET['filter']) && $_GET['filter'] === 'food' ? 'active' : '' ?>">Food</a>
                <a href="?filter=review" class="filter-tab <?= isset($_GET['filter']) && $_GET['filter'] === 'review' ? 'active' : '' ?>">Reviews</a>
            </div>

            <?php if (empty($notifications)): ?>
                <div class="empty-state">
                    <i class="bi bi-bell-slash"></i>
                    <h5>No notifications</h5>
                    <p class="text-muted">You don't have any notifications at the moment.</p>
                    <a href="dashboard.php" class="btn btn-primary mt-3">
                        <i class="bi bi-arrow-left me-2"></i>Back to Dashboard
                    </a>
                </div>
            <?php else: ?>
                <div class="notification-list">
                    <?php foreach ($notifications as $notif): 
                        $isUnread = $notif['is_read'] == 0;
                        $iconClass = $notif['type'] ?? 'system';
                        $timeAgo = timeAgo($notif['created_at']);
                    ?>
                        <div class="notification-item <?= $isUnread ? 'unread' : 'read' ?>">
                            <div class="notification-icon <?= $iconClass ?>">
                                <i class="bi bi-<?= 
                                    $iconClass === 'booking' ? 'calendar-check' : 
                                    ($iconClass === 'payment' ? 'cash-stack' : 
                                    ($iconClass === 'food' ? 'egg-fried' : 
                                    ($iconClass === 'message' ? 'envelope' : 
                                    ($iconClass === 'review' ? 'star' : 
                                    ($iconClass === 'check_in' ? 'box-arrow-in-right' : 
                                    ($iconClass === 'check_out' ? 'box-arrow-right' : 'bell')))))) ?>"></i>
                            </div>
                            
                            <div class="notification-content">
                                <div class="notification-title"><?= sanitize($notif['title']) ?></div>
                                <div class="notification-message"><?= sanitize($notif['message']) ?></div>
                                <div class="notification-meta">
                                    <span><i class="bi bi-clock"></i> <?= $timeAgo ?></span>
                                    <?php if ($notif['link']): ?>
                                        <span><i class="bi bi-link"></i> <?= sanitize($notif['link']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            
                            <div class="notification-actions">
                                <?php if ($notif['link']): ?>
                                    <a href="<?= sanitize($notif['link']) ?>" class="btn-notif link" title="View">
                                        <i class="bi bi-box-arrow-up-right"></i>
                                    </a>
                                <?php endif; ?>
                                
                                <?php if ($isUnread): ?>
                                    <a href="?mark_read=<?= $notif['id'] ?>" class="btn-notif mark-read" title="Mark as read">
                                        <i class="bi bi-check-lg"></i>
                                    </a>
                                <?php endif; ?>
                                
                                <a href="?delete=<?= $notif['id'] ?>" class="btn-notif delete" title="Delete" 
                                   onclick="return confirm('Delete this notification?')">
                                    <i class="bi bi-x-lg"></i>
                                </a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Pagination -->
                <?php if ($totalPages > 1): ?>
                    <nav aria-label="Notification pagination">
                        <ul class="pagination">
                            <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                                <a class="page-link" href="?page=<?= $page - 1 ?><?= isset($_GET['filter']) ? '&filter=' . $_GET['filter'] : '' ?>">
                                    <i class="bi bi-chevron-left"></i>
                                </a>
                            </li>
                            
                            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                                <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                                    <a class="page-link" href="?page=<?= $i ?><?= isset($_GET['filter']) ? '&filter=' . $_GET['filter'] : '' ?>">
                                        <?= $i ?>
                                    </a>
                                </li>
                            <?php endfor; ?>
                            
                            <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                                <a class="page-link" href="?page=<?= $page + 1 ?><?= isset($_GET['filter']) ? '&filter=' . $_GET['filter'] : '' ?>">
                                    <i class="bi bi-chevron-right"></i>
                                </a>
                            </li>
                        </ul>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- Back to Dashboard -->
    <div class="text-center mt-4">
        <a href="dashboard.php" class="btn btn-outline-light btn-lg px-5">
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
// Auto-refresh unread count every 30 seconds
setInterval(function() {
    fetch('get-notification-count.php')
        .then(response => response.json())
        .then(data => {
            const badge = document.querySelector('.navbar .badge.bg-danger');
            if (badge) {
                if (data.unread > 0) {
                    badge.textContent = data.unread;
                    badge.style.display = 'inline';
                } else {
                    badge.style.display = 'none';
                }
            }
        })
        .catch(error => console.error('Error fetching notification count:', error));
}, 30000);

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