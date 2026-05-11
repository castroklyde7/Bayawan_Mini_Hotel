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

// Handle user deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_user'])) {
    $user_id = (int)$_POST['user_id'];
    
    try {
        $pdo->beginTransaction();
        
        // Check if user has any bookings or food orders
        $checkBookings = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE user_id = ?");
        $checkBookings->execute([$user_id]);
        $bookingCount = $checkBookings->fetchColumn();
        
        $checkFoodOrders = $pdo->prepare("SELECT COUNT(*) FROM food_orders WHERE user_id = ?");
        $checkFoodOrders->execute([$user_id]);
        $foodOrderCount = $checkFoodOrders->fetchColumn();
        
        if ($bookingCount > 0 || $foodOrderCount > 0) {
            $_SESSION['user_flash'] = [
                'type' => 'warning',
                'message' => "User has existing bookings/orders. Cannot delete this user."
            ];
        } else {
            // Safe to delete
            $deleteStmt = $pdo->prepare("DELETE FROM users WHERE id = ? AND role = 'guest'");
            $deleteStmt->execute([$user_id]);
            $_SESSION['user_flash'] = [
                'type' => 'success',
                'message' => "User #$user_id deleted successfully"
            ];
        }
        
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        $_SESSION['user_flash'] = [
            'type' => 'danger',
            'message' => "Error deleting user: " . $e->getMessage()
        ];
    }
    header("Location: users.php");
    exit;
}

// Get unread messages count for navbar
$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$_SESSION['user_id']]);
$unreadCount = $unreadStmt->fetchColumn();

// Fetch all users - SIMPLIFIED QUERY without non-existent columns
$usersStmt = $pdo->prepare("
    SELECT u.*,
           (SELECT COUNT(*) FROM bookings WHERE user_id = u.id) as booking_count,
           (SELECT SUM(total_price) FROM bookings WHERE user_id = u.id AND status != 'cancelled') as total_spent
    FROM users u
    WHERE u.role != 'admin' OR u.id = ?
    ORDER BY u.created_at DESC
");
$usersStmt->execute([$_SESSION['user_id']]);
$users = $usersStmt->fetchAll();

// Get statistics
$totalUsers = count($users);
$guestUsers = array_filter($users, function($u) { return $u['role'] === 'guest'; });
$adminUsers = array_filter($users, function($u) { return $u['role'] === 'admin'; });

// Flash messages
$flashMessage = $_SESSION['user_flash'] ?? '';
$messageType = $_SESSION['user_flash']['type'] ?? '';
unset($_SESSION['user_flash']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Manage Users - Bayawan Mini Hotel Admin</title>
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
                  url('../pics/new.jpg') center/cover no-repeat fixed;
      min-height: 100vh;
      font-family: 'Inter', sans-serif;
    }
    
    /* Navbar */
    .navbar {
      position: relative;
      z-index: 1060;
    }
    
    .dropdown-menu {
      background: rgba(26, 37, 47, 0.96);
      backdrop-filter: blur(10px);
      border: 1px solid rgba(255,255,255,0.1);
      border-radius: 16px;
      padding: 0.8rem;
      margin-top: 0.5rem;
      z-index: 1080 !important;
    }
    
    .dropdown-item {
      color: rgba(255,255,255,0.85);
      padding: 0.7rem 1.2rem;
      border-radius: 12px;
      transition: all 0.3s;
    }
    
    .dropdown-item:hover {
      background: rgba(230,126,34,0.15);
      color: white;
      transform: translateX(5px);
    }
    
    .dropdown-item i {
      color: var(--primary);
      width: 1.5rem;
    }
    
    .dropdown-divider {
      border-top: 1px solid rgba(255,255,255,0.1);
    }
    
    /* Hero */
    .hero {
      position: relative;
      min-height: 25vh;
      display: flex;
      align-items: center;
      justify-content: center;
      text-align: center;
      color: white;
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
    
    .hero h1 {
      font-size: 2.8rem;
      font-weight: 800;
      text-shadow: 2px 2px 20px rgba(0,0,0,0.3);
    }
    
    .hero .lead {
      font-size: 1.1rem;
      opacity: 0.9;
      font-weight: 300;
    }
    
    .hero-badge {
      background: rgba(230,126,34,0.2);
      backdrop-filter: blur(10px);
      padding: 0.5rem 1.5rem;
      border-radius: 50px;
      display: inline-block;
      margin-bottom: 1rem;
      border: 1px solid rgba(255,255,255,0.15);
      font-weight: 500;
    }
    
    /* Quick Nav */
    .quick-nav {
      background: rgba(20,30,40,0.95) !important;
      backdrop-filter: blur(10px);
      border-radius: 60px;
      padding: 0.6rem;
      margin: 1.5rem auto 2rem;
      max-width: 900px;
      display: flex;
      justify-content: center;
      flex-wrap: wrap;
      gap: 0.4rem;
      border: 1px solid rgba(255,255,255,0.25);
      position: sticky;
      top: 10px;
      z-index: 1050;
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
      display: inline-flex;
      align-items: center;
      gap: 8px;
      transition: all 0.3s;
    }
    
    .quick-nav-item i {
      color: var(--primary);
    }
    
    .quick-nav-item:hover {
      background: var(--primary);
      color: white;
      transform: translateY(-2px);
    }
    
    .quick-nav-item:hover i {
      color: white;
    }
    
    /* Cards */
    .card {
      background: rgba(255,255,255,0.95);
      backdrop-filter: blur(10px);
      border: none;
      border-radius: 24px;
      box-shadow: 0 20px 40px rgba(0,0,0,0.15);
      overflow: hidden;
      transition: all 0.3s;
      margin-bottom: 1.5rem;
    }
    
    .card:hover {
      transform: translateY(-5px);
      box-shadow: 0 30px 60px rgba(230,126,34,0.2);
    }
    
    .card-header {
      background: linear-gradient(135deg, var(--secondary), var(--secondary-light));
      color: white;
      font-weight: 600;
      padding: 1rem 1.5rem;
      border-bottom: 3px solid var(--primary);
    }
    
    .card-header h5 {
      margin: 0;
      display: flex;
      align-items: center;
      gap: 10px;
      font-weight: 700;
    }
    
    .card-header i {
      color: var(--primary);
    }
    
    /* Stat Cards */
    .stat-card {
      background: rgba(255,255,255,0.95);
      border-radius: 20px;
      padding: 1.8rem 1.5rem;
      text-align: center;
      transition: all 0.3s;
      border-bottom: 4px solid var(--primary);
      box-shadow: 0 10px 25px rgba(0,0,0,0.1);
      height: 100%;
    }
    
    .stat-card:hover {
      transform: translateY(-8px);
    }
    
    .stat-card i {
      font-size: 2.5rem;
      color: var(--primary);
      margin-bottom: 1rem;
    }
    
    .stat-value {
      font-size: 2rem;
      font-weight: 800;
      color: var(--primary);
    }
    
    .stat-label {
      color: #495057;
      font-weight: 600;
      margin-top: 0.3rem;
      font-size: 0.85rem;
      text-transform: uppercase;
    }
    
    /* Filter Section */
    .filter-section {
      background: rgba(255,255,255,0.1);
      backdrop-filter: blur(10px);
      border-radius: 20px;
      padding: 1.2rem;
      margin-bottom: 1.5rem;
      border: 1px solid rgba(255,255,255,0.1);
    }
    
    .filter-section .form-control,
    .filter-section .form-select {
      border-radius: 50px;
      background: rgba(255,255,255,0.15);
      border: 1px solid rgba(255,255,255,0.2);
      color: white;
    }
    
    .filter-section .form-control::placeholder {
      color: rgba(255,255,255,0.5);
    }
    
    .filter-section .form-select option {
      background: var(--secondary-dark);
      color: white;
    }
    
    /* Table */
    .table th {
      background: linear-gradient(135deg, var(--secondary), var(--secondary-light));
      color: white;
      font-weight: 600;
      font-size: 0.8rem;
      text-transform: uppercase;
      padding: 0.9rem;
      border-bottom: 3px solid var(--primary);
    }
    
    .table td {
      padding: 0.9rem;
      vertical-align: middle;
      border-bottom: 1px solid rgba(0,0,0,0.05);
    }
    
    .table tbody tr:hover {
      background: rgba(230,126,34,0.04);
    }
    
    /* Badges */
    .role-badge {
      display: inline-block;
      padding: 0.3rem 0.8rem;
      border-radius: 50px;
      font-size: 0.7rem;
      font-weight: 600;
      color: white;
    }
    
    .role-admin {
      background: linear-gradient(135deg, #e74c3c, #c0392b);
    }
    
    .role-guest {
      background: linear-gradient(135deg, #2c3e50, #34495e);
    }
    
    /* Action Buttons */
    .action-btns {
      display: flex;
      flex-direction: column;
      gap: 0.3rem;
    }
    
    .action-btn {
      padding: 0.3rem 0.8rem;
      font-size: 0.75rem;
      border-radius: 50px;
      text-decoration: none;
      text-align: center;
      transition: all 0.2s;
      border: none;
      cursor: pointer;
      font-weight: 600;
    }
    
    .action-btn:hover {
      transform: translateY(-2px);
    }
    
    .btn-view {
      background: linear-gradient(135deg, #3498db, #2980b9);
      color: white;
    }
    
    .btn-delete {
      background: linear-gradient(135deg, #e74c3c, #c0392b);
      color: white;
    }
    
    /* Alert */
    .alert {
      border-radius: 16px;
      border: none;
    }
    
    /* Modal */
    .modal-content {
      background: rgba(255,255,255,0.98);
      border-radius: 24px;
      border: none;
    }
    
    .modal-header {
      background: linear-gradient(135deg, var(--secondary), var(--secondary-light));
      color: white;
      border-radius: 24px 24px 0 0;
      border-bottom: 3px solid var(--primary);
    }
    
    .modal-header .btn-close {
      filter: brightness(0) invert(1);
    }
    
    .modal-header.bg-danger {
      background: linear-gradient(135deg, #e74c3c, #c0392b) !important;
    }
    
    /* Developer Credit */
    .developer-credit {
      text-align: center;
      margin: 4rem auto 3rem;
      color: rgba(255,255,255,0.6);
      font-size: 0.9rem;
      padding-top: 1.5rem;
      border-top: 1px solid rgba(255,255,255,0.1);
    }
    
    .developer-credit i.bi-heart-fill {
      color: #e74c3c;
      animation: heartbeat 1.5s ease infinite;
    }
    
    .developer-credit strong {
      color: var(--primary);
    }
    
    @keyframes heartbeat {
      0%, 100% { transform: scale(1); }
      25% { transform: scale(1.1); }
      35% { transform: scale(1.15); }
      45% { transform: scale(1.1); }
    }
    
    @media (max-width: 768px) {
      .hero h1 { font-size: 2rem; }
      .quick-nav-item { padding: 0.5rem 1rem; font-size: 0.8rem; }
      .stat-card { padding: 1.2rem; }
      .stat-value { font-size: 1.5rem; }
    }
  </style>
</head>
<body>

<!-- Navbar -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand fw-bold" href="index.php">
      <i class="bi bi-building me-2"></i>BAYAWAN HOTEL ADMIN
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="navbarNav">
      <div class="navbar-nav ms-auto">
        <div class="nav-item position-relative me-2">
          <a class="nav-link" href="notifications.php">
            <i class="bi bi-bell"></i>
          </a>
        </div>
        <a class="nav-link" href="index.php">
          <i class="bi bi-speedometer2 me-1"></i>Dashboard
        </a>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle active" href="#" role="button" data-bs-toggle="dropdown">
            <i class="bi bi-grid-3x3-gap-fill me-1"></i>Management
          </a>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item" href="messages.php"><i class="bi bi-envelope me-2"></i>Messages<?php if($unreadCount>0):?><span class="badge bg-danger float-end"><?=$unreadCount?></span><?php endif;?></a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
            <li><a class="dropdown-item" href="bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings</a></li>
            <li><a class="dropdown-item" href="payments.php"><i class="bi bi-cash-stack me-2"></i>Payments</a></li>
            <li><a class="dropdown-item" href="reports.php"><i class="bi bi-graph-up me-2"></i>Reports</a></li>
            <li><a class="dropdown-item active" href="users.php"><i class="bi bi-people me-2"></i>Users</a></li>
          </ul>
        </div>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown">
            <i class="bi bi-person-circle me-1"></i>Admin
          </a>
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

<!-- Hero -->
<section class="hero">
  <div class="hero-content">
    <div class="hero-badge">
      <i class="bi bi-people me-2"></i><?= $greeting ?>, Admin <?= htmlspecialchars(explode(' ', $admin['full_name'])[0]) ?>!
    </div>
    <h1>Manage Users</h1>
    <p class="lead">View and manage all registered guest accounts</p>
  </div>
</section>

<div class="container mt-4 pb-5">

  <!-- Quick Nav -->
  <div class="quick-nav" id="quickNav">
    <a href="#stats" class="quick-nav-item"><i class="bi bi-graph-up"></i> Statistics</a>
    <a href="#filters" class="quick-nav-item"><i class="bi bi-funnel"></i> Filters</a>
    <a href="#users-table" class="quick-nav-item"><i class="bi bi-list-columns"></i> Users</a>
  </div>

  <!-- Flash Messages -->
  <?php if ($flashMessage): ?>
    <div class="alert alert-<?= $messageType ?> alert-dismissible fade show">
      <i class="bi bi-<?= $messageType === 'success' ? 'check-circle' : 'exclamation-triangle' ?>-fill me-2"></i>
      <?= htmlspecialchars($flashMessage) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
  <?php endif; ?>

  <!-- Statistics Cards -->
  <div id="stats" class="row g-4 mb-5">
    <div class="col-md-3">
      <div class="stat-card">
        <i class="bi bi-people"></i>
        <div class="stat-value"><?= $totalUsers ?></div>
        <div class="stat-label">Total Users</div>
        <small>All registered accounts</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <i class="bi bi-person"></i>
        <div class="stat-value"><?= count($guestUsers) ?></div>
        <div class="stat-label">Guests</div>
        <small>Regular guest accounts</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <i class="bi bi-shield-lock"></i>
        <div class="stat-value"><?= count($adminUsers) ?></div>
        <div class="stat-label">Admins</div>
        <small>Administrator accounts</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <i class="bi bi-calendar-plus"></i>
        <div class="stat-value">
          <?php
            $recentCount = count(array_filter($users, function($u) {
                return strtotime($u['created_at']) > strtotime('-7 days');
            }));
            echo $recentCount;
          ?>
        </div>
        <div class="stat-label">New (7 days)</div>
        <small>Recent registrations</small>
      </div>
    </div>
  </div>

  <!-- Filter Section -->
  <div id="filters" class="filter-section">
    <div class="row g-3 align-items-center">
      <div class="col-md-4">
        <input type="text" class="form-control" id="searchInput" placeholder="Search by name, email, or phone...">
      </div>
      <div class="col-md-2">
        <select class="form-select" id="roleFilter">
          <option value="">All Roles</option>
          <option value="guest">Guest</option>
          <option value="admin">Admin</option>
        </select>
      </div>
      <div class="col-md-2">
        <select class="form-select" id="bookingFilter">
          <option value="">All Users</option>
          <option value="hasBookings">Has Bookings</option>
          <option value="noBookings">No Bookings</option>
        </select>
      </div>
      <div class="col-md-2">
        <button class="btn btn-primary w-100" onclick="applyFilters()">
          <i class="bi bi-funnel me-1"></i>Apply Filters
        </button>
      </div>
      <div class="col-md-2">
        <button class="btn btn-outline-light w-100" onclick="resetFilters()">
          <i class="bi bi-arrow-repeat me-1"></i>Reset
        </button>
      </div>
    </div>
  </div>

  <!-- Users Table -->
  <div id="users-table" class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-list-columns me-2"></i>All Registered Users</h5>
      <div>
        <button class="btn btn-sm btn-outline-light me-2" onclick="window.location.reload()">
          <i class="bi bi-arrow-clockwise"></i>
        </button>
        <span class="badge bg-primary"><?= count($users) ?> total</span>
      </div>
    </div>
    <div class="card-body p-0">
      <?php if (empty($users)): ?>
        <div class="text-center py-5">
          <i class="bi bi-people fs-1 text-muted d-block mb-3"></i>
          <h5 class="text-muted">No users found</h5>
          <p class="text-muted">Register some users to see them here.</p>
        </div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-hover align-middle" id="usersTable">
            <thead>
              <tr>
                <th>ID</th>
                <th>User</th>
                <th>Email</th>
                <th>Phone</th>
                <th>Role</th>
                <th>Bookings</th>
                <th>Total Spent</th>
                <th>Joined</th>
                <th>Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($users as $user): ?>
                <tr>
                  <td><span class="fw-bold">#<?= $user['id'] ?></span></td>
                  <td>
                    <div class="d-flex align-items-center gap-2">
                      <div style="width: 32px; height: 32px; background: linear-gradient(135deg, var(--primary), var(--primary-dark)); border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; font-weight: 700; font-size: 0.9rem;">
                        <?= strtoupper(substr($user['full_name'], 0, 1)) ?>
                      </div>
                      <div>
                        <strong><?= htmlspecialchars($user['full_name']) ?></strong>
                      </div>
                    </div>
                  </td>
                  <td><small><?= htmlspecialchars($user['email']) ?></small></td>
                  <td><?= htmlspecialchars($user['phone'] ?? '—') ?></td>
                  <td>
                    <span class="role-badge role-<?= $user['role'] ?>">
                      <?= ucfirst($user['role']) ?>
                    </span>
                  </td>
                  <td>
                    <span class="badge bg-<?= ($user['booking_count'] ?? 0) > 0 ? 'info' : 'secondary' ?>">
                      <?= $user['booking_count'] ?? 0 ?>
                    </span>
                  </td>
                  <td>
                    <span class="fw-bold text-primary">₱<?= number_format($user['total_spent'] ?? 0, 0) ?></span>
                  </td>
                  <td><small><?= date('M d, Y', strtotime($user['created_at'])) ?></small></td>
                  <td>
                    <div class="action-btns">
                      <button class="action-btn btn-view" onclick="openViewModal(<?= $user['id'] ?>, '<?= htmlspecialchars($user['full_name']) ?>')">
                        <i class="bi bi-eye me-1"></i> View
                      </button>
                      <?php if ($user['id'] != $_SESSION['user_id'] && $user['role'] === 'guest'): ?>
                        <button class="action-btn btn-delete" onclick="openDeleteModal(<?= $user['id'] ?>, '<?= htmlspecialchars($user['full_name']) ?>')">
                          <i class="bi bi-trash me-1"></i> Delete
                        </button>
                      <?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Back Button -->
  <div class="text-center mt-5">
    <a href="index.php" class="btn btn-outline-light btn-lg px-5">
      <i class="bi bi-arrow-left me-2"></i>Back to Admin Dashboard
    </a>
  </div>

  <!-- Developer Credit -->
  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i>
    by <strong>Klyde M Castro</strong> · <?= date('Y') ?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal fade" id="deleteModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-danger text-white">
        <h5 class="modal-title">
          <i class="bi bi-exclamation-triangle-fill me-2"></i>Confirm Delete
        </h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <p>Are you sure you want to delete user <strong id="delete_user_name"></strong>?</p>
        <div class="alert alert-warning">
          <i class="bi bi-exclamation-triangle-fill me-2"></i>
          <strong>Warning:</strong> This action cannot be undone.
          <br>
          <small>Users with existing bookings cannot be deleted.</small>
        </div>
      </div>
      <form method="POST" id="deleteForm">
        <input type="hidden" name="delete_user" value="1">
        <input type="hidden" name="user_id" id="delete_user_id">
      </form>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" form="deleteForm" class="btn btn-danger">Delete User</button>
      </div>
    </div>
  </div>
</div>

<!-- View User Modal -->
<div class="modal fade" id="viewModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">
          <i class="bi bi-person-circle me-2"></i>User Details
        </h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body" id="viewModalContent">
        <div class="text-center py-4">
          <div class="spinner-border text-primary" role="status">
            <span class="visually-hidden">Loading...</span>
          </div>
          <p class="mt-2">Loading user details...</p>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Delete Modal
function openDeleteModal(userId, userName) {
    document.getElementById('delete_user_id').value = userId;
    document.getElementById('delete_user_name').textContent = userName;
    new bootstrap.Modal(document.getElementById('deleteModal')).show();
}

// View Modal
function openViewModal(userId, userName) {
    const modal = new bootstrap.Modal(document.getElementById('viewModal'));
    const contentDiv = document.getElementById('viewModalContent');
    
    contentDiv.innerHTML = `
        <div class="text-center py-4">
            <div class="spinner-border text-primary" role="status">
                <span class="visually-hidden">Loading...</span>
            </div>
            <p class="mt-2">Loading user details for ${userName}...</p>
        </div>
    `;
    
    modal.show();
    
    fetch(`get-user-details.php?id=${userId}`)
        .then(response => response.text())
        .then(html => {
            contentDiv.innerHTML = html;
        })
        .catch(error => {
            contentDiv.innerHTML = `
                <div class="alert alert-danger m-3">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i>
                    Error loading user details. Please try again.
                </div>
            `;
        });
}

// Filter functionality
function applyFilters() {
    const searchTerm = document.getElementById('searchInput').value.toLowerCase();
    const roleFilter = document.getElementById('roleFilter').value.toLowerCase();
    const bookingFilter = document.getElementById('bookingFilter').value;
    
    const table = document.getElementById('usersTable');
    if (table) {
        const rows = table.getElementsByTagName('tbody')[0].getElementsByTagName('tr');
        
        for (let row of rows) {
            let showRow = true;
            const text = row.textContent.toLowerCase();
            
            if (searchTerm && !text.includes(searchTerm)) showRow = false;
            
            if (showRow && roleFilter) {
                const roleCell = row.cells[4];
                if (!roleCell.textContent.toLowerCase().includes(roleFilter)) showRow = false;
            }
            
            if (showRow && bookingFilter) {
                const bookingCell = row.cells[5];
                const bookingCount = parseInt(bookingCell.textContent);
                if (bookingFilter === 'hasBookings' && bookingCount === 0) showRow = false;
                if (bookingFilter === 'noBookings' && bookingCount > 0) showRow = false;
            }
            
            row.style.display = showRow ? '' : 'none';
        }
    }
}

// Reset filters
function resetFilters() {
    document.getElementById('searchInput').value = '';
    document.getElementById('roleFilter').value = '';
    document.getElementById('bookingFilter').value = '';
    applyFilters();
}

// Movable Quick Navigation
const quickNav = document.getElementById('quickNav');
let isDragging = false, startX, startY, initialLeft, initialTop;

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

// Auto-hide alerts
setTimeout(function() {
    document.querySelectorAll('.alert').forEach(function(alert) {
        let bsAlert = bootstrap.Alert.getInstance(alert);
        if (bsAlert) bsAlert.close();
    });
}, 5000);

// Event listeners
document.getElementById('searchInput')?.addEventListener('keyup', applyFilters);
document.getElementById('roleFilter')?.addEventListener('change', applyFilters);
document.getElementById('bookingFilter')?.addEventListener('change', applyFilters);
</script>
</body>
</html>