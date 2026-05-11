<?php
require_once '../config.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../login.php");
    exit;
}

// Get order ID from URL
$orderId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($orderId <= 0) {
    header("Location: food-orders.php");
    exit;
}

// Fetch food order details with payment information
$stmt = $pdo->prepare("
    SELECT 
        fo.*,
        u.full_name AS customer_name,
        u.email AS customer_email,
        u.phone AS customer_phone,
        u.address AS customer_address,
        fp.payment_id,
        p.payment_method,
        p.payment_status,
        p.amount AS payment_amount,
        p.paid_at,
        p.created_at AS payment_created_at,
        p.transaction_id
    FROM food_orders fo
    JOIN users u ON fo.user_id = u.id
    LEFT JOIN food_payments fp ON fo.id = fp.food_order_id
    LEFT JOIN payments p ON fp.payment_id = p.id
    WHERE fo.id = ?
");
$stmt->execute([$orderId]);
$order = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$order) {
    $_SESSION['food_order_flash'] = ['type' => 'danger', 'message' => "Food order not found."];
    header("Location: food-orders.php");
    exit;
}

// Handle order status update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_status'])) {
    $newStatus = $_POST['order_status'];
    
    $update = $pdo->prepare("
        UPDATE food_orders 
        SET order_status = ?,
            served_at = CASE WHEN ? = 'served' THEN NOW() ELSE served_at END
        WHERE id = ?
    ");
    $update->execute([$newStatus, $newStatus, $orderId]);
    
    $_SESSION['food_order_flash'] = ['type' => 'success', 'message' => "Order status updated to " . ucfirst($newStatus)];
    header("Location: food-order-view.php?id=" . $orderId);
    exit;
}

// Handle payment status update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_payment'])) {
    $paymentStatus = $_POST['payment_status'];
    
    if ($order['payment_id']) {
        $query = "UPDATE payments SET payment_status = ?";
        $params = [$paymentStatus];
        
        if ($paymentStatus === 'paid') {
            $query .= ", paid_at = NOW()";
        } elseif ($paymentStatus !== 'paid') {
            $query .= ", paid_at = NULL";
        }
        
        $query .= " WHERE id = ?";
        $params[] = $order['payment_id'];
        
        $update = $pdo->prepare($query);
        $update->execute($params);
        
        $_SESSION['food_order_flash'] = ['type' => 'success', 'message' => "Payment status updated to " . ucfirst($paymentStatus)];
    } else {
        $_SESSION['food_order_flash'] = ['type' => 'danger', 'message' => "No payment record found for this order."];
    }
    
    header("Location: food-order-view.php?id=" . $orderId);
    exit;
}

// Calculate nights for stay if applicable
$nights = 0;
if (!empty($order['check_in']) && !empty($order['check_out'])) {
    $nights = ceil((strtotime($order['check_out']) - strtotime($order['check_in'])) / 86400);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Food Order #<?= $orderId ?> - Cebu Mini Hotel Admin</title>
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
                  url('../pics/front3.jpg') center/cover no-repeat fixed;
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
      font-size: 2.5rem;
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
    .card-body {
      padding: 1.5rem;
    }
    .info-label {
      font-weight: 600;
      color: var(--dark);
      font-size: 0.9rem;
      margin-bottom: 0.25rem;
    }
    .info-value {
      font-size: 1.1rem;
      margin-bottom: 1rem;
    }
    .status-badge {
      padding: 0.5rem 1rem;
      border-radius: 50px;
      font-size: 0.9rem;
      font-weight: 600;
      display: inline-block;
    }
    .status-pending { background: #f39c12; color: #000; }
    .status-preparing { background: #3498db; color: white; }
    .status-served { background: #27ae60; color: white; }
    .status-cancelled { background: #e74c3c; color: white; }
    
    .payment-paid { background: #27ae60; color: white; }
    .payment-pending { background: #f39c12; color: #000; }
    .payment-refunded { background: #3498db; color: white; }
    .payment-failed { background: #e74c3c; color: white; }
    
    .btn-primary { 
      background-color: var(--primary); 
      border: none; 
    }
    .btn-primary:hover { 
      background-color: #d35400; 
    }
    .detail-box {
      background: rgba(255,255,255,0.5);
      border-radius: 12px;
      padding: 1rem;
      margin-bottom: 1rem;
    }
    .instruction-box {
      background: #fff3cd;
      border-left: 4px solid #ffc107;
      padding: 1rem;
      border-radius: 8px;
      margin-top: 1rem;
    }

    /* Developer credit */
    .developer-credit {
      text-align: center;
      margin: 4rem auto 3rem;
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
        <a class="nav-link active" href="food-orders.php">
          <i class="bi bi-egg-fried me-1"></i>Food Orders
        </a>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown">
            <i class="bi bi-person-circle me-1"></i>Admin
          </a>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item" href="profile.php"><i class="bi bi-person"></i> Profile</a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="../dashboard.php"><i class="bi bi-house"></i> Main Dashboard</a></li>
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
    <h1>Food Order #<?= $orderId ?></h1>
    <p class="lead">View and manage order details</p>
  </div>
</section>

<!-- Main Content -->
<div class="container mt-4 pb-5">

  <!-- Flash Messages -->
  <?php if (isset($_SESSION['food_order_flash'])): ?>
    <div class="alert alert-<?= $_SESSION['food_order_flash']['type'] === 'success' ? 'success' : 'danger' ?> alert-dismissible fade show" role="alert">
      <i class="bi bi-<?= $_SESSION['food_order_flash']['type'] === 'success' ? 'check-circle' : 'exclamation-triangle' ?> me-2"></i>
      <?= htmlspecialchars($_SESSION['food_order_flash']['message']) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
    <?php unset($_SESSION['food_order_flash']); ?>
  <?php endif; ?>

  <div class="row">
    <!-- Order Information -->
    <div class="col-lg-8">
      <div class="card mb-4">
        <div class="card-header">
          <h5><i class="bi bi-receipt me-2"></i>Order Information</h5>
        </div>
        <div class="card-body">
          <div class="row">
            <div class="col-md-6">
              <div class="info-label">Order ID</div>
              <div class="info-value"><strong>#<?= $order['id'] ?></strong></div>
              
              <div class="info-label">Food Item</div>
              <div class="info-value"><strong><?= htmlspecialchars($order['food_name']) ?></strong></div>
              
              <div class="info-label">Quantity</div>
              <div class="info-value"><?= $order['quantity'] ?></div>
              
              <div class="info-label">Price per item</div>
              <div class="info-value">₱<?= number_format($order['price'], 2) ?></div>
              
              <div class="info-label">Total Amount</div>
              <div class="info-value"><span class="text-primary fw-bold fs-4">₱<?= number_format($order['total_amount'], 2) ?></span></div>
            </div>
            <div class="col-md-6">
              <div class="info-label">Order Date</div>
              <div class="info-value"><?= date('F d, Y h:i A', strtotime($order['order_date'])) ?></div>
              
              <div class="info-label">Order Status</div>
              <div class="info-value">
                <span class="status-badge status-<?= $order['order_status'] ?>">
                  <?= ucfirst($order['order_status']) ?>
                </span>
              </div>
              
              <?php if ($order['served_at']): ?>
                <div class="info-label">Served At</div>
                <div class="info-value"><?= date('F d, Y h:i A', strtotime($order['served_at'])) ?></div>
              <?php endif; ?>
              
              <!-- Order Status Update Form -->
              <div class="mt-4">
                <form method="POST" class="d-flex align-items-center gap-2">
                  <input type="hidden" name="update_status" value="1">
                  <select name="order_status" class="form-select" style="width: auto;">
                    <option value="pending" <?= $order['order_status'] === 'pending' ? 'selected' : '' ?>>Pending</option>
                    <option value="preparing" <?= $order['order_status'] === 'preparing' ? 'selected' : '' ?>>Preparing</option>
                    <option value="served" <?= $order['order_status'] === 'served' ? 'selected' : '' ?>>Served</option>
                    <option value="cancelled" <?= $order['order_status'] === 'cancelled' ? 'selected' : '' ?>>Cancelled</option>
                  </select>
                  <button type="submit" class="btn btn-primary btn-sm">Update Status</button>
                </form>
              </div>
            </div>
          </div>
          
          <?php if (!empty($order['special_instructions'])): ?>
            <div class="instruction-box mt-3">
              <h6 class="fw-bold"><i class="bi bi-chat-quote me-2"></i>Special Instructions</h6>
              <p class="mb-0"><?= nl2br(htmlspecialchars($order['special_instructions'])) ?></p>
            </div>
          <?php endif; ?>
        </div>
      </div>
      
      <!-- Customer Information -->
      <div class="card mb-4">
        <div class="card-header">
          <h5><i class="bi bi-person-circle me-2"></i>Customer Information</h5>
        </div>
        <div class="card-body">
          <div class="row">
            <div class="col-md-6">
              <div class="info-label">Full Name</div>
              <div class="info-value"><?= htmlspecialchars($order['customer_name']) ?></div>
              
              <div class="info-label">Email Address</div>
              <div class="info-value">
                <a href="mailto:<?= htmlspecialchars($order['customer_email']) ?>"><?= htmlspecialchars($order['customer_email']) ?></a>
              </div>
            </div>
            <div class="col-md-6">
              <div class="info-label">Phone Number</div>
              <div class="info-value"><?= htmlspecialchars($order['customer_phone'] ?? '—') ?></div>
              
              <div class="info-label">Address</div>
              <div class="info-value"><?= nl2br(htmlspecialchars($order['customer_address'] ?? '—')) ?></div>
            </div>
          </div>
        </div>
      </div>
    </div>
    
    <!-- Payment Information -->
    <div class="col-lg-4">
      <div class="card mb-4">
        <div class="card-header">
          <h5><i class="bi bi-cash-stack me-2"></i>Payment Details</h5>
        </div>
        <div class="card-body">
          <?php if ($order['payment_id']): ?>
            <div class="detail-box">
              <div class="info-label">Payment ID</div>
              <div class="info-value">#<?= $order['payment_id'] ?></div>
              
              <div class="info-label">Payment Method</div>
              <div class="info-value">
                <span class="payment-method-badge">
                  <?= ucfirst($order['payment_method'] ?? 'cash') ?>
                </span>
              </div>
              
              <div class="info-label">Payment Status</div>
              <div class="info-value">
                <span class="status-badge payment-<?= $order['payment_status'] ?>">
                  <?= ucfirst($order['payment_status'] ?? 'pending') ?>
                </span>
              </div>
              
              <?php if ($order['paid_at']): ?>
                <div class="info-label">Paid At</div>
                <div class="info-value"><?= date('F d, Y h:i A', strtotime($order['paid_at'])) ?></div>
              <?php endif; ?>
              
              <div class="info-label">Payment Date</div>
              <div class="info-value"><?= date('F d, Y', strtotime($order['payment_created_at'])) ?></div>
              
              <?php if ($order['transaction_id']): ?>
                <div class="info-label">Transaction ID</div>
                <div class="info-value"><?= htmlspecialchars($order['transaction_id']) ?></div>
              <?php endif; ?>
              
              <!-- Payment Status Update Form -->
              <div class="mt-4">
                <form method="POST">
                  <input type="hidden" name="update_payment" value="1">
                  <label class="info-label">Update Payment Status</label>
                  <div class="d-flex gap-2">
                    <select name="payment_status" class="form-select">
                      <option value="pending" <?= ($order['payment_status'] ?? '') === 'pending' ? 'selected' : '' ?>>Pending</option>
                      <option value="paid" <?= ($order['payment_status'] ?? '') === 'paid' ? 'selected' : '' ?>>Paid</option>
                      <option value="refunded" <?= ($order['payment_status'] ?? '') === 'refunded' ? 'selected' : '' ?>>Refunded</option>
                      <option value="failed" <?= ($order['payment_status'] ?? '') === 'failed' ? 'selected' : '' ?>>Failed</option>
                    </select>
                    <button type="submit" class="btn btn-primary btn-sm">Update</button>
                  </div>
                </form>
              </div>
            </div>
          <?php else: ?>
            <div class="text-center py-4">
              <i class="bi bi-exclamation-triangle-fill text-warning fs-1"></i>
              <p class="mt-3">No payment record found for this order.</p>
            </div>
          <?php endif; ?>
        </div>
      </div>
      
      <!-- Action Buttons -->
      <div class="card">
        <div class="card-header">
          <h5><i class="bi bi-gear me-2"></i>Actions</h5>
        </div>
        <div class="card-body">
          <div class="d-grid gap-2">
            <a href="food-orders.php" class="btn btn-outline-secondary">
              <i class="bi bi-arrow-left me-2"></i>Back to Food Orders
            </a>
            <a href="payments.php?search=<?= $order['id'] ?>" class="btn btn-outline-info">
              <i class="bi bi-cash-stack me-2"></i>View in Payments
            </a>
            <button class="btn btn-outline-danger" onclick="confirmDelete(<?= $order['id'] ?>)">
              <i class="bi bi-trash me-2"></i>Delete Order
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- Back Button -->
  <div class="text-center mt-4">
    <a href="food-orders.php" class="btn btn-outline-light btn-lg px-5">
      <i class="bi bi-arrow-left me-2"></i>Back to Food Orders
    </a>
  </div>

  <!-- Developer Credit -->
  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> 
    Developed by <strong>Klyde M Castro</strong> 
    <?= date("Y") ?> • 
    <i class="bi bi-telephone-fill me-1" style="font-size: 0.9rem;"></i> 0977 022 2489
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
        <p>Are you sure you want to delete this food order?</p>
        <p class="mb-0"><strong>Food:</strong> <span id="deleteFoodName"></span></p>
        <p><strong>Customer:</strong> <span id="deleteCustomerName"></span></p>
        <div class="alert alert-warning mt-3">
          <i class="bi bi-info-circle-fill me-2"></i>
          This action cannot be undone. All associated payment records will also be deleted.
        </div>
      </div>
      <form method="POST" action="food-orders.php" id="deleteForm">
        <input type="hidden" name="delete_order" value="1">
        <input type="hidden" name="order_id" id="deleteOrderId">
      </form>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" form="deleteForm" class="btn btn-danger">Delete Order</button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function confirmDelete(orderId) {
    document.getElementById('deleteOrderId').value = orderId;
    document.getElementById('deleteFoodName').textContent = '<?= htmlspecialchars($order['food_name']) ?>';
    document.getElementById('deleteCustomerName').textContent = '<?= htmlspecialchars($order['customer_name']) ?>';
    new bootstrap.Modal(document.getElementById('deleteModal')).show();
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