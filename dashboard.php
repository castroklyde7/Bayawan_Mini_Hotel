<?php
require_once 'config.php';
require_once 'functions.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

if (!$user) {
    session_destroy();
    header("Location: login.php");
    exit;
}


$today = date('Y-m-d');

// ── Unread counts ──────────────────────────────────────────────────
$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$_SESSION['user_id']]);
$unreadCount = (int)$unreadStmt->fetchColumn();

$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$_SESSION['user_id']]);
$notificationCount = (int)$notifStmt->fetchColumn();

// ── Quick stats ────────────────────────────────────────────────────
$totalRooms = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE is_active = 1")->fetchColumn();

$occStmt = $pdo->prepare("
    SELECT COUNT(DISTINCT room_id) FROM bookings
    WHERE status IN ('confirmed','checked_in')
      AND check_in <= ? AND check_out > ?
");
$occStmt->execute([$today, $today]);
$occupiedRooms = (int)$occStmt->fetchColumn();
$occupancyRate = $totalRooms > 0 ? round(($occupiedRooms / $totalRooms) * 100) : 0;

$ciStmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE check_in = ? AND status = 'confirmed'");
$ciStmt->execute([$today]);
$pendingCheckins = (int)$ciStmt->fetchColumn();

// ── Available rooms list ────────────────────────────────────────────
$availRooms = $pdo->query("
    SELECT room_number, room_type, price_per_night, capacity, amenities, id, floor
    FROM rooms WHERE is_active = 1 AND status = 'available'
    ORDER BY room_number
")->fetchAll();

// ── User's recent bookings ─────────────────────────────────────────
$recentStmt = $pdo->prepare("
    SELECT b.*, r.room_number, r.room_type AS room_type_label, r.price_per_night
    FROM bookings b
    LEFT JOIN rooms r ON b.room_id = r.id
    WHERE b.user_id = ?
    ORDER BY b.created_at DESC
    LIMIT 5
");
$recentStmt->execute([$_SESSION['user_id']]);
$recentBookings = $recentStmt->fetchAll();

// ── Active (checked-in) booking ────────────────────────────────────
$activeBooking    = getActiveBooking($pdo, $_SESSION['user_id']);
$hasActiveBooking = (bool)$activeBooking;

// ── Upcoming confirmed/pending stays ──────────────────────────────
$upStmt = $pdo->prepare("
    SELECT COUNT(*) FROM bookings
    WHERE user_id = ? AND check_in >= ? AND status IN ('confirmed','pending')
");
$upStmt->execute([$_SESSION['user_id'], $today]);
$upcomingStays = (int)$upStmt->fetchColumn();

// ── Rooms available for change (exclude current room) ──────────────
$availableRoomsForChange = [];
$extensionHistory        = [];
$remainingNights         = 0;
$pendingChange           = null;
$hasPendingChange        = false;

if ($hasActiveBooking) {
    $chgStmt = $pdo->prepare("
        SELECT room_number, room_type, price_per_night, capacity, amenities, id, floor
        FROM rooms
        WHERE is_active = 1 AND status = 'available' AND id != ?
        ORDER BY price_per_night
    ");
    $chgStmt->execute([$activeBooking['room_id']]);
    $availableRoomsForChange = $chgStmt->fetchAll();

    $extStmt = $pdo->prepare("
        SELECT * FROM stay_extensions WHERE booking_id = ? ORDER BY created_at DESC
    ");
    $extStmt->execute([$activeBooking['id']]);
    $extensionHistory = $extStmt->fetchAll();

    // Check for pending room change requests
    $changeRequestStmt = $pdo->prepare("
        SELECT rcr.*, r.room_number AS requested_room_number, r.room_type AS requested_room_type
        FROM room_change_requests rcr
        JOIN rooms r ON rcr.requested_room_id = r.id
        WHERE rcr.booking_id = ? AND rcr.status = 'pending'
        ORDER BY rcr.created_at DESC LIMIT 1
    ");
    $changeRequestStmt->execute([$activeBooking['id']]);
    $pendingChange    = $changeRequestStmt->fetch();
    $hasPendingChange = !empty($pendingChange);

    $checkOutDate    = new DateTime($activeBooking['check_out']);
    $todayDate       = new DateTime($today);
    $remainingNights = max(0, (int)$checkOutDate->diff($todayDate)->days);
}

// ── Get all extension requests for the user ──
$allExtensionsStmt = $pdo->prepare("
    SELECT se.*,
           r.room_number,
           b.check_in,
           b.check_out,
           r.room_type
    FROM stay_extensions se
    JOIN bookings b ON se.booking_id = b.id
    LEFT JOIN rooms r ON b.room_id = r.id
    WHERE b.user_id = ?
    ORDER BY se.created_at DESC
");
$allExtensionsStmt->execute([$_SESSION['user_id']]);
$userExtensions = $allExtensionsStmt->fetchAll();

$pendingExtensions   = array_filter($userExtensions, fn($e) => $e['status'] === 'pending');
$approvedExtensions  = array_filter($userExtensions, fn($e) => $e['status'] === 'approved');
$rejectedExtensions  = array_filter($userExtensions, fn($e) => $e['status'] === 'rejected');
$completedExtensions = array_filter($userExtensions, fn($e) => $e['status'] === 'completed');

// Get the most recent extension for current booking
$currentBookingExtension = null;
if ($hasActiveBooking) {
    $currentExtStmt = $pdo->prepare("
        SELECT * FROM stay_extensions
        WHERE booking_id = ?
        ORDER BY created_at DESC LIMIT 1
    ");
    $currentExtStmt->execute([$activeBooking['id']]);
    $currentBookingExtension = $currentExtStmt->fetch();
}

// ── Get all room change requests for the user ──
$allRoomChangesStmt = $pdo->prepare("
    SELECT rcr.*,
           r_cur.room_number AS current_room_number,
           r_req.room_number AS requested_room_number,
           r_req.room_type   AS requested_room_type,
           r_req.price_per_night AS requested_price,
           b.check_in, b.check_out
    FROM room_change_requests rcr
    JOIN rooms r_cur ON rcr.current_room_id   = r_cur.id
    JOIN rooms r_req ON rcr.requested_room_id = r_req.id
    JOIN bookings b  ON rcr.booking_id        = b.id
    WHERE rcr.user_id = ?
    ORDER BY rcr.created_at DESC
");
$allRoomChangesStmt->execute([$_SESSION['user_id']]);
$userRoomChanges = $allRoomChangesStmt->fetchAll();

$pendingRoomChanges   = array_filter($userRoomChanges, fn($c) => $c['status'] === 'pending');
$approvedRoomChanges  = array_filter($userRoomChanges, fn($c) => $c['status'] === 'approved' || $c['status'] === 'completed');
$rejectedRoomChanges  = array_filter($userRoomChanges, fn($c) => $c['status'] === 'rejected');

// ── Bookings that can be reviewed ─────────────────────────────────
$revStmt = $pdo->prepare("
    SELECT b.*, r.room_number, r.room_type AS room_type_label, r.id AS room_id
    FROM bookings b
    LEFT JOIN rooms r ON b.room_id = r.id
    WHERE b.user_id = ? AND b.status = 'checked_out' AND b.check_out <= ?
      AND NOT EXISTS (SELECT 1 FROM reviews WHERE booking_id = b.id)
    ORDER BY b.check_out DESC LIMIT 3
");
$revStmt->execute([$_SESSION['user_id'], $today]);
$reviewableBookings = $revStmt->fetchAll();

// ── Food menu ──────────────────────────────────────────────────────
$foodMenu = $pdo->query("
    SELECT * FROM food_menu WHERE is_available = 1 ORDER BY category, name
")->fetchAll();
$foodByCategory = [];
foreach ($foodMenu as $item) {
    $foodByCategory[$item['category']][] = $item;
}

// ── Greeting ──────────────────────────────────────────────────────
$hour     = (int)date('H');
$greeting = $hour < 12 ? 'Good Morning' : ($hour < 17 ? 'Good Afternoon' : 'Good Evening');

// ══════════════════════════════════════════════════════════════════
// POST handlers
// ══════════════════════════════════════════════════════════════════

// ── Change room (only if checked-in) ──────────────────────────────
// FIX: Only insert a pending request. Do NOT update bookings or rooms here.
// The admin must approve first — that's when booking/room updates happen.
if (isset($_POST['change_room'])) {
    if (!$hasActiveBooking || !canChangeRoom($pdo, $_SESSION['user_id'])) {
        $_SESSION['booking_error'] = "You can only change rooms while you are currently checked in.";
        header("Location: dashboard.php"); exit;
    }

    // Block if a pending request already exists
    $checkPending = $pdo->prepare("
        SELECT COUNT(*) FROM room_change_requests
        WHERE booking_id = ? AND status = 'pending'
    ");
    $checkPending->execute([$activeBooking['id']]);
    if ($checkPending->fetchColumn() > 0) {
        $_SESSION['booking_error'] = "You already have a pending room change request. Please wait for admin approval.";
        header("Location: dashboard.php"); exit;
    }

    $new_room_id = (int)$_POST['new_room_id'];
    $booking_id  = (int)$activeBooking['id'];
    $reason      = trim($_POST['reason'] ?? '');

    try {
        // Verify the requested room is still available
        $roomStmt = $pdo->prepare("SELECT room_number, price_per_night FROM rooms WHERE id = ? AND status = 'available' AND is_active = 1");
        $roomStmt->execute([$new_room_id]);
        $newRoom = $roomStmt->fetch();
        if (!$newRoom) throw new Exception("Selected room is no longer available.");

        // Insert pending request only — do NOT touch bookings or rooms
        $pdo->prepare("
            INSERT INTO room_change_requests
                (booking_id, user_id, current_room_id, requested_room_id, reason, status)
            VALUES (?, ?, ?, ?, ?, 'pending')
        ")->execute([$booking_id, $_SESSION['user_id'], $activeBooking['room_id'], $new_room_id, $reason]);

        createNotification($pdo, $_SESSION['user_id'], 'booking', 'Room Change Requested',
            "Your request to move to Room {$newRoom['room_number']} has been submitted for admin approval.", 'my-bookings.php');
        notifyAdmins($pdo, 'booking', 'Room Change Request',
            "{$user['full_name']} requested a room change to Room {$newRoom['room_number']}.", 'admin/bookings.php');

        $_SESSION['booking_success'] = "Room change request submitted! You will be notified once an admin reviews it.";
    } catch (Exception $e) {
        error_log("Room change error: " . $e->getMessage());
        $_SESSION['booking_error'] = "Failed to submit request: " . $e->getMessage();
    }
    header("Location: dashboard.php"); exit;
}

// ── Extend stay (only if checked-in) ──────────────────────────────
if (isset($_POST['extend_stay'])) {
    if (!$hasActiveBooking || !canExtendStay($pdo, $_SESSION['user_id'])) {
        $_SESSION['booking_error'] = "You can only extend your stay while you are currently checked in.";
        header("Location: dashboard.php"); exit;
    }

    $additional_days = (int)$_POST['additional_days'];
    $booking_id      = (int)$activeBooking['id'];
    $reason          = trim($_POST['extend_reason'] ?? '');

    if ($additional_days < 1 || $additional_days > 30) {
        $_SESSION['booking_error'] = "Please enter between 1 and 30 extra days.";
        header("Location: dashboard.php"); exit;
    }

    $pdo->beginTransaction();
    try {
        $new_checkout    = date('Y-m-d', strtotime($activeBooking['check_out'] . " +{$additional_days} days"));
        $price_per_night = (float)$activeBooking['price_per_night'];
        $additional_cost = $additional_days * $price_per_night;

        $pdo->prepare("
            INSERT INTO stay_extensions
                (booking_id, user_id, original_check_out, new_check_out,
                 days_extended, additional_cost, reason, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'pending')
        ")->execute([
            $booking_id, $_SESSION['user_id'],
            $activeBooking['check_out'], $new_checkout,
            $additional_days, $additional_cost, $reason,
        ]);

        createNotification($pdo, $_SESSION['user_id'], 'booking', 'Stay Extension Requested',
            "Your request to extend your stay by {$additional_days} day" . ($additional_days > 1 ? 's' : '') . " has been submitted for approval.",
            'my-bookings.php');
        notifyAdmins($pdo, 'booking', 'Stay Extension Request',
            "{$user['full_name']} requested to extend their stay by {$additional_days} day" . ($additional_days > 1 ? 's' : '') . " (new check-out: " . date('M d, Y', strtotime($new_checkout)) . ").",
            'admin/bookings.php');

        $pdo->commit();
        $_SESSION['booking_success'] = "Stay extension request submitted for approval. You'll be notified once processed.";
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Extend stay error: " . $e->getMessage());
        $_SESSION['booking_error'] = "Failed to submit extension request. Please try again.";
    }
    header("Location: dashboard.php"); exit;
}

// ── Food order (only if checked-in) ───────────────────────────────
if (isset($_POST['order_food'])) {
    if (!$hasActiveBooking) {
        $_SESSION['booking_error'] = "Food orders are only available while you are checked in.";
        header("Location: dashboard.php"); exit;
    }
    $food_id              = (int)$_POST['food_id'];
    $quantity             = max(1, (int)$_POST['quantity']);
    $special_instructions = trim($_POST['special_instructions'] ?? '');

    $foodStmt = $pdo->prepare("SELECT * FROM food_menu WHERE id = ? AND is_available = 1");
    $foodStmt->execute([$food_id]);
    $food = $foodStmt->fetch();

    if ($food) {
        $total_amount = (float)$food['price'] * $quantity;
        $pdo->prepare("
            INSERT INTO food_orders
                (user_id, booking_id, food_name, quantity, price, total_amount, special_instructions, room_number)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $_SESSION['user_id'], $activeBooking['id'],
            $food['name'], $quantity, $food['price'], $total_amount,
            $special_instructions, $activeBooking['room_number'],
        ]);
        createNotification($pdo, $_SESSION['user_id'], 'food', 'Food Order Placed',
            "Order for {$food['name']} x{$quantity} placed.", 'food-orders.php');
        $_SESSION['booking_success'] = "Food order placed successfully!";
    } else {
        $_SESSION['booking_error'] = "Selected food item is unavailable.";
    }
    header("Location: dashboard.php"); exit;
}

// ── Review submission ──────────────────────────────────────────────
if (isset($_POST['submit_review'])) {
    $booking_id = (int)$_POST['booking_id'];
    $room_id    = (int)$_POST['room_id'];

    $checkStmt = $pdo->prepare("
        SELECT id, check_in, room_type FROM bookings
        WHERE id = ? AND user_id = ? AND status = 'checked_out'
    ");
    $checkStmt->execute([$booking_id, $_SESSION['user_id']]);
    $bk = $checkStmt->fetch();

    if ($bk) {
        $pdo->beginTransaction();
        try {
            $pdo->prepare("
                INSERT INTO reviews
                    (booking_id, user_id, room_id, rating, title, comment, pros, cons,
                     cleanliness_rating, service_rating, value_rating, location_rating,
                     comfort_rating, amenities_rating, stay_date, room_type, is_verified)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
            ")->execute([
                $booking_id, $_SESSION['user_id'], $room_id,
                (float)$_POST['rating'],
                trim($_POST['review_title'] ?? ''),
                trim($_POST['review_comment'] ?? ''),
                trim($_POST['pros'] ?? ''),
                trim($_POST['cons'] ?? ''),
                (int)$_POST['cleanliness'],
                (int)$_POST['service'],
                (int)$_POST['value'],
                (int)$_POST['location'],
                (int)$_POST['comfort'],
                (int)$_POST['amenities'],
                $bk['check_in'],
                $bk['room_type'],
            ]);
            notifyAdmins($pdo, 'review', 'New Review Submitted',
                "{$user['full_name']} submitted a review (pending approval).", 'admin/reviews.php');
            $pdo->commit();
            $_SESSION['booking_success'] = "Review submitted! It will appear after admin approval.";
        } catch (Exception $e) {
            $pdo->rollBack();
            error_log("Review submit error: " . $e->getMessage());
            $_SESSION['booking_error'] = "Failed to submit review. Please try again.";
        }
    } else {
        $_SESSION['booking_error'] = "Cannot submit review for this booking.";
    }
    header("Location: dashboard.php"); exit;
}

// ── Feedback submission (UPDATED with better error handling) ──
if (isset($_POST['submit_feedback'])) {
    // Validate CSRF token
    if (!isset($_POST['csrf_token']) || !validateCsrfToken($_POST['csrf_token'])) {
        $_SESSION['feedback_error'] = "Security validation failed. Please try again.";
        header("Location: dashboard.php#feedback");
        exit;
    }

    // Validate required fields
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $feedback_type = trim($_POST['feedback_type'] ?? '');
    $subject = trim($_POST['subject'] ?? '');
    $message = trim($_POST['feedback_message'] ?? '');
    $rating = !empty($_POST['satisfaction_rating']) ? (int)$_POST['satisfaction_rating'] : null;

    if (empty($name) || empty($email) || empty($feedback_type) || empty($subject) || empty($message)) {
        $_SESSION['feedback_error'] = "Please fill in all required fields.";
        header("Location: dashboard.php#feedback");
        exit;
    }

    // Validate email format
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $_SESSION['feedback_error'] = "Please enter a valid email address.";
        header("Location: dashboard.php#feedback");
        exit;
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO feedback (user_id, name, email, type, subject, message, rating)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        
        $stmt->execute([
            $_SESSION['user_id'],
            $name,
            $email,
            $feedback_type,
            $subject,
            $message,
            $rating
        ]);

        // Auto-notify ALL admins
        notifyAdmins($pdo, 'feedback', 'New Feedback Received',
            "{$user['full_name']} submitted feedback: " . $subject,
            'reviews.php#feedback-tab');

        $_SESSION['feedback_success'] = "Thank you! Your feedback has been sent to the management team.";
        
    } catch (PDOException $e) {
        error_log("Feedback error: " . $e->getMessage());
        $_SESSION['feedback_error'] = "Failed to submit feedback. Please try again later.";
    }
    
    header("Location: dashboard.php#feedback");
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Bayawan Mini Hotel - Dashboard</title>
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
    }
    body {
      background: linear-gradient(135deg,rgba(0,0,0,.7),rgba(0,0,0,.5)),
                  url('pics/new.jpg') center/cover no-repeat fixed;
      min-height:100vh; color:#343a40; font-family:'Inter',sans-serif;
    }
    .navbar { position:relative; z-index:1060; }
    .dropdown-menu {
      background:rgba(26,37,47,.96); backdrop-filter:blur(10px);
      border:1px solid rgba(255,255,255,.1); border-radius:16px;
      padding:.8rem; margin-top:.5rem; z-index:1080!important;
    }
    .dropdown-item { color:rgba(255,255,255,.85); padding:.7rem 1.2rem; border-radius:12px; transition:all .3s; }
    .dropdown-item:hover { background:rgba(230,126,34,.15); color:#fff; transform:translateX(5px); }
    .dropdown-item i { color:var(--primary); width:1.5rem; }
    .dropdown-divider { border-top:1px solid rgba(255,255,255,.1); }

    /* Hero */
    .hero { min-height:30vh; display:flex; align-items:center; justify-content:center;
            text-align:center; color:#fff; position:relative; }
    .hero::before {
      content:""; position:absolute; inset:0;
      background:linear-gradient(to bottom,rgba(0,0,0,.3),rgba(0,0,0,.5));
      pointer-events:none;
    }
    .hero-content { max-width:800px; padding:2rem; position:relative; z-index:2; }
    .welcome-badge {
      background:rgba(230,126,34,.2); backdrop-filter:blur(10px);
      padding:.5rem 1.5rem; border-radius:50px; display:inline-block;
      margin-bottom:1rem; border:1px solid rgba(255,255,255,.15); font-weight:500;
    }
    .hero h1 { font-size:3rem; font-weight:800; text-shadow:2px 2px 20px rgba(0,0,0,.3); }
    .hero .lead { opacity:.9; font-weight:300; }
    .active-stay-badge {
      background:rgba(230,126,34,.2); backdrop-filter:blur(10px);
      padding:.5rem 1.5rem; border-radius:50px; display:inline-block;
      margin-top:1rem; border:1px solid rgba(255,255,255,.15); color:#fff;
    }

    /* Quick nav */
    .quick-nav {
      background:rgba(20,30,40,.95)!important; backdrop-filter:blur(10px);
      border-radius:60px; padding:.6rem; margin:1.5rem auto 2rem;
      max-width:1300px; display:flex; justify-content:center;
      flex-wrap:wrap; gap:.4rem; border:1px solid rgba(255,255,255,.25);
      position:sticky; top:10px; z-index:1050; cursor:move; user-select:none;
      box-shadow:0 10px 30px rgba(0,0,0,.5);
    }
    .quick-nav-item {
      color:#fff; padding:.7rem 1.8rem; border-radius:50px; text-decoration:none;
      font-weight:700; font-size:.95rem; display:inline-flex; align-items:center;
      gap:8px; transition:all .3s;
    }
    .quick-nav-item i { color:var(--primary); font-size:1.1rem; }
    .quick-nav-item:hover { background:var(--primary); color:#fff; transform:translateY(-2px); }
    .quick-nav-item:hover i { color:#fff; }

    /* Cards */
    .card { background:rgba(255,255,255,.95); border:none; border-radius:20px;
            box-shadow:0 15px 35px rgba(0,0,0,.15); overflow:hidden; transition:all .3s; }
    .card:hover { transform:translateY(-5px); box-shadow:0 25px 45px rgba(230,126,34,.2); }
    .card-header {
      background:linear-gradient(135deg,var(--secondary),var(--secondary-light));
      color:#fff; font-weight:600; padding:1.2rem 1.5rem;
      border-bottom:3px solid var(--primary);
    }
    .card-header h5 { margin:0; display:flex; align-items:center; gap:10px; font-weight:700; }
    .card-header i  { color:var(--primary); }
    .card-footer { background:rgba(255,255,255,.5); border-top:1px solid rgba(0,0,0,.05); padding:1rem 1.5rem; }

    /* Active stay management */
    .active-stay-management {
      background:linear-gradient(135deg,var(--secondary),var(--secondary-dark));
      border-radius:24px; padding:2rem; color:#fff; margin-bottom:2rem;
      border:1px solid var(--primary); box-shadow:0 25px 50px rgba(230,126,34,.3);
    }
    .active-stay-management h4 {
      font-weight:700; color:var(--primary);
      border-bottom:2px solid var(--primary); padding-bottom:.8rem; margin-bottom:1.5rem;
    }
    .info-box { background:rgba(255,255,255,.1); border-radius:16px; padding:1.2rem; margin-bottom:1rem; }
    .info-label { font-size:.8rem; text-transform:uppercase; color:rgba(255,255,255,.6); }
    .info-value { font-size:1.3rem; font-weight:700; color:var(--primary); }
    .btn-action {
      background:var(--primary); border:none; color:#fff; font-weight:700;
      padding:.8rem 1.5rem; border-radius:50px; width:100%;
      margin-bottom:.5rem; transition:all .3s;
    }
    .btn-action:hover { background:var(--primary-dark); transform:translateY(-3px); color:#fff; }
    .btn-action:disabled { background:#666; transform:none; cursor:not-allowed; }

    /* Status Cards */
    .status-card {
      background:rgba(255,255,255,.08); border-radius:16px; padding:1rem;
      margin-top:1rem; border-left:4px solid transparent;
    }
    .status-card.pending  { border-left-color:#f39c12; }
    .status-card.approved { border-left-color:#27ae60; }
    .status-card.rejected { border-left-color:#e74c3c; }
    .status-card.completed{ border-left-color:#95a5a6; }

    /* Extension / Room-change badges */
    .extension-badge {
      display:inline-block; padding:.25rem .75rem; border-radius:50px;
      font-weight:600; font-size:.7rem; color:#fff;
    }
    .badge-pending   { background:linear-gradient(135deg,#f39c12,#e67e22); }
    .badge-approved  { background:linear-gradient(135deg,#27ae60,#2ecc71); }
    .badge-rejected  { background:linear-gradient(135deg,#e74c3c,#c0392b); }
    .badge-completed { background:linear-gradient(135deg,#95a5a6,#7f8c8d); }

    /* Booking form */
    .booking-card-compact {
      background:rgba(26,37,47,.85); backdrop-filter:blur(10px);
      border-radius:24px; padding:2rem; color:#fff;
      border:1px solid rgba(255,255,255,.1); box-shadow:0 25px 50px rgba(0,0,0,.3);
      max-width:1100px; margin:0 auto;
    }
    .booking-card-compact h5 {
      font-weight:700; font-size:1.4rem; margin-bottom:1.5rem;
      position:relative; display:inline-block; padding-bottom:.5rem;
    }
    .booking-card-compact h5::after {
      content:''; position:absolute; bottom:0; left:0;
      width:60px; height:3px; background:var(--primary); border-radius:2px;
    }
    .booking-card-compact .form-label {
      font-size:.7rem; text-transform:uppercase; letter-spacing:1px;
      font-weight:600; color:rgba(255,255,255,.7); margin-bottom:.3rem;
    }
    .booking-card-compact .form-control,
    .booking-card-compact .form-select {
      background:rgba(255,255,255,.1); border:1px solid rgba(255,255,255,.2);
      color:#fff; border-radius:12px; padding:.7rem 1rem; font-size:.9rem; transition:all .3s;
    }
    .booking-card-compact .form-control:focus,
    .booking-card-compact .form-select:focus {
      background:rgba(255,255,255,.15); border-color:var(--primary);
      box-shadow:0 0 0 4px rgba(230,126,34,.15); color:#fff;
    }
    .booking-card-compact .form-control::placeholder { color:rgba(255,255,255,.4); }
    .booking-card-compact .form-select option { background:var(--secondary-dark); color:#fff; }
    .total-display-compact {
      background:linear-gradient(135deg,var(--primary),var(--primary-dark));
      color:#fff; font-size:1.3rem; font-weight:700;
      padding:.6rem 1.8rem; border-radius:50px; display:inline-block;
    }
    .btn-book-compact {
      background:linear-gradient(135deg,var(--primary),var(--primary-dark));
      border:none; color:#fff; font-weight:700; padding:.7rem 2.2rem;
      border-radius:50px; font-size:1rem; letter-spacing:1px; transition:all .3s;
    }
    .btn-book-compact:hover { transform:translateY(-3px); box-shadow:0 15px 30px rgba(230,126,34,.4); color:#fff; }
    .availability-checker {
      background:rgba(0,0,0,.2); border-radius:16px; padding:1rem;
      margin-top:1rem; border:1px dashed var(--primary);
    }

    /* Stats */
    .stat-card {
      background:rgba(255,255,255,.95); border-radius:20px; padding:1.8rem 1.5rem;
      text-align:center; transition:all .3s; border-bottom:4px solid var(--primary);
      box-shadow:0 10px 25px rgba(0,0,0,.1);
    }
    .stat-card:hover { transform:translateY(-8px); }
    .stat-card i { font-size:2.5rem; color:var(--primary); margin-bottom:1rem; }
    .stat-value { font-size:2.2rem; font-weight:800; color:var(--primary); }
    .stat-label { color:#495057; font-weight:600; margin-top:.3rem; font-size:.9rem; text-transform:uppercase; }

    /* Rooms scroll */
    .rooms-scroll-container { max-height:280px; overflow-y:hidden; border-radius:16px; }
    .rooms-scroll-content { animation:scrollLoop 25s linear infinite; }
    .rooms-scroll-content:hover { animation-play-state:paused; }
    @keyframes scrollLoop { 0%{transform:translateY(0)} 100%{transform:translateY(-50%)} }
    .rooms-table th {
      background:var(--secondary); color:#fff; font-weight:600;
      font-size:.8rem; text-transform:uppercase; padding:.8rem;
    }
    .rooms-table td { padding:.8rem; font-size:.9rem; }
    .scroll-controls { position:absolute; top:10px; right:10px; z-index:20; display:flex; gap:5px; }
    .scroll-btn {
      background:rgba(0,0,0,.5); border:1px solid rgba(255,255,255,.2);
      color:#fff; width:32px; height:32px; border-radius:50%;
      display:flex; align-items:center; justify-content:center; cursor:pointer;
    }
    .scroll-btn:hover { background:var(--primary); }
    .scroll-indicator {
      text-align:center; padding:8px 0;
      background:linear-gradient(to bottom,transparent,rgba(0,0,0,.8));
      color:#fff; font-size:.8rem; position:absolute; bottom:0; left:0; right:0;
      border-radius:0 0 16px 16px;
    }

    /* List group */
    .list-group-item {
      background:transparent; border:none;
      border-bottom:1px solid rgba(0,0,0,.05); padding:1rem 1.2rem; transition:all .3s;
    }
    .list-group-item:hover { background:rgba(230,126,34,.05); transform:translateX(5px); }

    /* Food */
    .food-card-item {
      background:rgba(255,255,255,.1); border-radius:16px; padding:1rem;
      margin-bottom:1rem; border:1px solid rgba(255,255,255,.2); cursor:pointer; transition:all .3s;
    }
    .food-card-item:hover { background:rgba(255,255,255,.15); transform:translateY(-3px); border-color:var(--primary); }
    .food-category { color:var(--primary); font-weight:700; margin:1.5rem 0 1rem; padding-bottom:.5rem; border-bottom:2px solid var(--primary); }

    /* Rating */
    .rating-input { display:flex; flex-direction:row-reverse; justify-content:flex-end; }
    .rating-input input { display:none; }
    .rating-input label { font-size:1.5rem; color:#ced4da; cursor:pointer; transition:all .2s; }
    .rating-input label:hover,
    .rating-input label:hover ~ label,
    .rating-input input:checked ~ label { color:#f39c12; }

    /* Modal */
    .modal-content { background:var(--secondary); color:#fff; border-radius:20px; }
    .modal-header { border-bottom:2px solid var(--primary); }
    .modal-header .btn-close { filter:invert(1) grayscale(100%) brightness(200%); }
    .modal-title { color:var(--primary); font-weight:700; }
    .modal-footer { border-top:1px solid rgba(255,255,255,.1); }

    /* Buttons */
    .btn { border-radius:50px; font-weight:600; padding:.6rem 1.5rem; transition:all .3s; }
    .btn-primary { background:linear-gradient(135deg,var(--primary),var(--primary-dark)); border:none; }
    .btn-primary:hover { transform:translateY(-3px); box-shadow:0 15px 30px rgba(230,126,34,.4); }
    .btn-outline-light { border:2px solid rgba(255,255,255,.5); color:#fff; }
    .btn-outline-primary { border:2px solid var(--primary); color:var(--primary); }
    .btn-outline-primary:hover { background:var(--primary); color:#fff; }
    .btn-food { background:linear-gradient(135deg,var(--primary),var(--primary-dark)); border:none; color:#fff; }

    /* Room-change history table in dark card */
    .table-dark-custom { color:#fff; }
    .table-dark-custom th { background:rgba(255,255,255,.1); color:rgba(255,255,255,.7); font-size:.75rem; text-transform:uppercase; }
    .table-dark-custom td { border-color:rgba(255,255,255,.08); font-size:.85rem; }

    /* Developer credit */
    .developer-credit { text-align:center; margin-top:4rem; color:rgba(255,255,255,.6);
      font-size:.9rem; padding-top:1.5rem; border-top:1px solid rgba(255,255,255,.1); }
    .developer-credit i.bi-heart-fill { color:#e74c3c; animation:heartbeat 1.5s ease infinite; }
    .developer-credit strong { color:var(--primary); }
    @keyframes heartbeat { 0%,100%{transform:scale(1)} 25%{transform:scale(1.1)} 35%{transform:scale(1.15)} 45%{transform:scale(1.1)} }

    @media(max-width:768px) {
      .hero h1 { font-size:2rem; }
      .booking-card-compact { padding:1.5rem; }
      .quick-nav-item { padding:.5rem 1rem; font-size:.85rem; }
    }
  </style>
</head>
<body>

<!-- ── Navbar ── -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand fw-bold" href="dashboard.php">
      <i class="bi bi-building me-2"></i>BAYAWAN MINI HOTEL
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="navbarNav">
      <div class="navbar-nav ms-auto align-items-center">
        <div class="nav-item position-relative me-2">
          <a class="nav-link" href="notifications.php">
            <i class="bi bi-bell"></i>
            <?php if ($notificationCount > 0): ?>
              <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.6rem;"><?= $notificationCount ?></span>
            <?php endif; ?>
          </a>
        </div>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown">
            <i class="bi bi-grid-3x3-gap-fill"></i> Management
          </a>
          <ul class="dropdown-menu dropdown-menu-end">
            <?php if ($_SESSION['role'] === 'admin'): ?>
              
              
              <li><a class="dropdown-item" href="admin/index.php"><i class="bi bi-shield-lock me-2"></i>Admin Panel</a></li>
              <li><hr class="dropdown-divider"></li>
            <?php endif; ?>
            <li><a class="dropdown-item" href="profile.php"><i class="bi bi-person me-2"></i>Profile</a></li>
            <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
            <?php if ($hasActiveBooking): ?>
              <li>
                <a class="dropdown-item" href="foods.php">
                  <i class="bi bi-egg-fried me-2"></i>Foods
                  <span class="badge ms-1" style="background:var(--primary);color:#fff">Active</span>
                </a>
              </li>
            <?php endif; ?>
            <li><a class="dropdown-item" href="my-bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings</a></li>
            <li>
              <a class="dropdown-item" href="messages.php">
                <i class="bi bi-envelope me-2"></i>Messages
                <?php if ($unreadCount > 0): ?>
                  <span class="badge bg-danger rounded-pill float-end"><?= $unreadCount ?></span>
                <?php endif; ?>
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

<!-- ── Flash messages ── -->
<div class="container mt-3">
  <?php foreach (['booking_success' => 'success', 'booking_error' => 'danger'] as $key => $type): ?>
    <?php if (isset($_SESSION[$key])): ?>
      <div class="alert alert-<?= $type ?> alert-dismissible fade show">
        <i class="bi bi-<?= $type === 'success' ? 'check-circle' : 'exclamation-triangle' ?>-fill me-2"></i>
        <?= sanitize($_SESSION[$key]) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
      <?php unset($_SESSION[$key]); ?>
    <?php endif; ?>
  <?php endforeach; ?>
</div>

<!-- ── Hero ── -->
<section class="hero">
  <div class="hero-content">
    <div class="welcome-badge"><i class="bi bi-sun me-1"></i><?= $greeting ?></div>
    <h1 class="display-4 fw-bold"><?= sanitize(explode(' ', $user['full_name'])[0]) ?>!</h1>
    <p class="lead mt-3">Welcome to Bayawan Mini Hotel – Your Home Away from Home</p>
    <?php if ($upcomingStays > 0 && !$hasActiveBooking): ?>
      <div class="mt-4">
        <span class="badge bg-info p-3">
          <i class="bi bi-calendar-heart me-2"></i><?= $upcomingStays ?> upcoming stay<?= $upcomingStays > 1 ? 's' : '' ?>
        </span>
      </div>
    <?php endif; ?>
    <?php if ($hasActiveBooking): ?>
      <div class="active-stay-badge">
        <i class="bi bi-check-circle-fill me-2" style="color:var(--primary)"></i>
        Checked in · Room <?= sanitize($activeBooking['room_number']) ?>
        <?php if ($currentBookingExtension && in_array($currentBookingExtension['status'], ['pending','approved','rejected'])): ?>
          <span class="badge bg-<?= $currentBookingExtension['status'] === 'approved' ? 'success' : ($currentBookingExtension['status'] === 'rejected' ? 'danger' : 'warning') ?> ms-2">
            Extension <?= ucfirst($currentBookingExtension['status']) ?>
          </span>
        <?php endif; ?>
        <?php if ($hasPendingChange): ?>
          <span class="badge bg-warning ms-2">Room Change Pending</span>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<div class="container mt-4 pb-5">

  <!-- ── Quick nav ── -->
  <div class="quick-nav" id="quickNav">
    <?php if ($hasActiveBooking): ?>
      <a href="#manage-stay" class="quick-nav-item"><i class="bi bi-gear"></i> Manage Stay</a>
    <?php endif; ?>
    <a href="#quick-booking" class="quick-nav-item"><i class="bi bi-calendar-plus"></i> Book a Room</a>
    <a href="#stats" class="quick-nav-item"><i class="bi bi-graph-up"></i> Statistics</a>
    <?php if (!empty($userExtensions)): ?>
      <a href="#extensions" class="quick-nav-item">
        <i class="bi bi-calendar-plus"></i> Extensions
        <?php if (count($pendingExtensions) > 0): ?>
          <span class="badge bg-warning ms-1"><?= count($pendingExtensions) ?></span>
        <?php endif; ?>
      </a>
    <?php endif; ?>
    <?php if (!empty($userRoomChanges)): ?>
      <a href="#room-changes" class="quick-nav-item">
        <i class="bi bi-arrow-left-right"></i> Room Changes
        <?php if (count($pendingRoomChanges) > 0): ?>
          <span class="badge bg-warning ms-1"><?= count($pendingRoomChanges) ?></span>
        <?php endif; ?>
      </a>
    <?php endif; ?>
    <a href="#recent-bookings" class="quick-nav-item"><i class="bi bi-clock-history"></i> Recent</a>
    <a href="#available-rooms" class="quick-nav-item"><i class="bi bi-door-open"></i> Available</a>
    <a href="#reviews" class="quick-nav-item"><i class="bi bi-star"></i> Reviews</a>
    <a href="#about" class="quick-nav-item"><i class="bi bi-info-circle"></i> About</a>
    <a href="#feedback" class="quick-nav-item"><i class="bi bi-chat-dots"></i> Feedback</a>
  </div>

  <!-- ══════════════════════════════════════════════════════════════
       MANAGE STAY — only shown when status = checked_in
  ═══════════════════════════════════════════════════════════════ -->
  <?php if ($hasActiveBooking): ?>
  <div id="manage-stay" class="row justify-content-center mb-5">
    <div class="col-12">
      <div class="active-stay-management">
        <h4><i class="bi bi-gear-fill me-2"></i>Manage Your Current Stay</h4>
        <div class="row">
          <div class="col-md-4">
            <div class="info-box">
              <div class="info-label">Current Room</div>
              <div class="info-value">Room <?= sanitize($activeBooking['room_number']) ?></div>
              <div class="info-label mt-2">Room Type</div>
              <div class="info-value" style="font-size:1.1rem"><?= ucfirst(sanitize($activeBooking['room_type'] ?? $activeBooking['room_type_label'] ?? '')) ?></div>
            </div>
          </div>
          <div class="col-md-4">
            <div class="info-box">
              <div class="info-label">Check-in</div>
              <div class="info-value"><?= date('M d, Y', strtotime($activeBooking['check_in'])) ?></div>
              <div class="info-label mt-2">Floor</div>
              <div class="info-value">Floor <?= (int)($activeBooking['floor'] ?? 1) ?></div>
            </div>
          </div>
          <div class="col-md-4">
            <div class="info-box">
              <div class="info-label">Check-out</div>
              <div class="info-value" style="color:<?= $remainingNights < 2 ? '#e74c3c' : 'var(--primary)' ?>">
                <?= date('M d, Y', strtotime($activeBooking['check_out'])) ?>
                <?php if ($remainingNights < 2): ?>
                  <span class="badge bg-danger ms-2">Ending soon</span>
                <?php endif; ?>
              </div>
              <div class="info-label mt-2">Remaining</div>
              <div class="info-value"><?= $remainingNights ?> night<?= $remainingNights !== 1 ? 's' : '' ?></div>
            </div>
          </div>
        </div>

        <!-- Current Extension Status -->
        <?php if ($currentBookingExtension): ?>
          <div class="status-card <?= $currentBookingExtension['status'] ?>">
            <div class="d-flex align-items-center">
              <div class="me-3">
                <?php
                  $extIcon = ['pending'=>'clock-history text-warning','approved'=>'check-circle-fill text-success','rejected'=>'x-circle-fill text-danger','completed'=>'check2-circle text-info'];
                  $ic = $extIcon[$currentBookingExtension['status']] ?? 'info-circle';
                ?>
                <i class="bi bi-<?= $ic ?> fs-2"></i>
              </div>
              <div>
                <h6 class="mb-1">Stay Extension:
                  <span class="extension-badge badge-<?= $currentBookingExtension['status'] ?>">
                    <?= ucfirst($currentBookingExtension['status']) ?>
                  </span>
                </h6>
                <?php if ($currentBookingExtension['status'] === 'pending'): ?>
                  <p class="mb-0 small text-white-50">Your extension request is awaiting admin approval.</p>
                <?php elseif ($currentBookingExtension['status'] === 'approved'): ?>
                  <p class="mb-0 small text-white-50">Extended to <?= date('M d, Y', strtotime($currentBookingExtension['new_check_out'])) ?> (+<?= $currentBookingExtension['days_extended'] ?> nights).</p>
                <?php elseif ($currentBookingExtension['status'] === 'rejected'): ?>
                  <p class="mb-0 small text-white-50">Extension rejected. Please contact the front desk.</p>
                <?php endif; ?>
              </div>
            </div>
          </div>
        <?php endif; ?>

        <!-- Current Room Change Status -->
        <?php if ($hasPendingChange && $pendingChange): ?>
          <div class="status-card pending">
            <div class="d-flex align-items-center">
              <div class="me-3"><i class="bi bi-arrow-left-right fs-2 text-warning"></i></div>
              <div>
                <h6 class="mb-1">Room Change Request:
                  <span class="extension-badge badge-pending">Pending</span>
                </h6>
                <p class="mb-0 small text-white-50">
                  Requested move to Room <strong><?= sanitize($pendingChange['requested_room_number']) ?></strong>
                  (<?= ucfirst(sanitize($pendingChange['requested_room_type'])) ?>) — awaiting admin approval.
                  <?php if (!empty($pendingChange['reason'])): ?>
                    <br><i class="bi bi-chat me-1"></i>Reason: <?= sanitize($pendingChange['reason']) ?>
                  <?php endif; ?>
                </p>
              </div>
            </div>
          </div>
        <?php endif; ?>

        <!-- Action buttons -->
        <div class="row mt-4">
          <div class="col-md-4 mb-2">
            <button type="button" class="btn btn-action"
                    data-bs-toggle="modal" data-bs-target="#changeRoomModal"
                    <?= $hasPendingChange ? 'disabled title="A room change request is already pending"' : '' ?>>
              <i class="bi bi-arrow-left-right me-2"></i>Change Room
            </button>
            <?php if ($hasPendingChange): ?>
              <small class="text-warning d-block text-center mt-1"><i class="bi bi-clock me-1"></i>Request pending approval</small>
            <?php endif; ?>
          </div>
          <div class="col-md-4 mb-2">
            <button type="button" class="btn btn-action" data-bs-toggle="modal" data-bs-target="#extendStayModal">
              <i class="bi bi-calendar-plus me-2"></i>Extend Stay
            </button>
          </div>
          <div class="col-md-4 mb-2">
            <button type="button" class="btn btn-action" data-bs-toggle="modal" data-bs-target="#foodOrderModal">
              <i class="bi bi-egg-fried me-2"></i>Order Food
            </button>
          </div>
        </div>

        <!-- Extension History table -->
        <?php if (!empty($extensionHistory)): ?>
        <div class="mt-4">
          <h6 class="text-white-50 mb-2">Extension History (This Stay)</h6>
          <div class="table-responsive">
            <table class="table table-dark-custom table-sm">
              <thead><tr><th>Date</th><th>Days</th><th>New Check-out</th><th>Extra Cost</th><th>Status</th></tr></thead>
              <tbody>
                <?php foreach ($extensionHistory as $ext): ?>
                <tr>
                  <td><?= date('M d', strtotime($ext['created_at'])) ?></td>
                  <td>+<?= $ext['days_extended'] ?></td>
                  <td><?= date('M d, Y', strtotime($ext['new_check_out'])) ?></td>
                  <td>₱<?= number_format($ext['additional_cost'], 0) ?></td>
                  <td><span class="extension-badge badge-<?= $ext['status'] ?>"><?= ucfirst($ext['status']) ?></span></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <!-- ══════════════════════════════════════════════════════════════
       EXTENSION STATUS SECTION
  ═══════════════════════════════════════════════════════════════ -->
  <?php if (!empty($userExtensions)): ?>
  <div id="extensions" class="row mb-5">
    <div class="col-12">
      <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h5><i class="bi bi-calendar-plus me-2"></i>Your Extension Requests</h5>
          <div>
            <span class="badge bg-warning me-1"><?= count($pendingExtensions) ?> Pending</span>
            <span class="badge bg-success me-1"><?= count($approvedExtensions) ?> Approved</span>
            <span class="badge bg-danger me-1"><?= count($rejectedExtensions) ?> Rejected</span>
            <span class="badge bg-secondary"><?= count($completedExtensions) ?> Completed</span>
          </div>
        </div>
        <div class="card-body p-0">
          <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
              <thead>
                <tr>
                  <th>Room</th><th>Original Check-out</th><th>New Check-out</th>
                  <th>Days</th><th>Extra Cost</th><th>Status</th><th>Requested</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($userExtensions as $ext): ?>
                <tr>
                  <td><span class="badge" style="background:var(--primary)"><?= sanitize($ext['room_number']) ?></span></td>
                  <td><?= date('M d, Y', strtotime($ext['original_check_out'])) ?></td>
                  <td><?= date('M d, Y', strtotime($ext['new_check_out'])) ?></td>
                  <td><span class="badge bg-info">+<?= $ext['days_extended'] ?></span></td>
                  <td class="fw-bold text-primary">₱<?= number_format($ext['additional_cost'], 2) ?></td>
                  <td><span class="extension-badge badge-<?= $ext['status'] ?>"><?= ucfirst($ext['status']) ?></span></td>
                  <td><small class="text-muted"><?= date('M d, Y', strtotime($ext['created_at'])) ?></small></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <!-- ══════════════════════════════════════════════════════════════
       ROOM CHANGE REQUESTS SECTION
  ═══════════════════════════════════════════════════════════════ -->
  <?php if (!empty($userRoomChanges)): ?>
  <div id="room-changes" class="row mb-5">
    <div class="col-12">
      <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h5><i class="bi bi-arrow-left-right me-2"></i>Your Room Change Requests</h5>
          <div>
            <span class="badge bg-warning me-1"><?= count($pendingRoomChanges) ?> Pending</span>
            <span class="badge bg-success me-1"><?= count($approvedRoomChanges) ?> Approved</span>
            <span class="badge bg-danger"><?= count($rejectedRoomChanges) ?> Rejected</span>
          </div>
        </div>
        <div class="card-body p-0">
          <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
              <thead>
                <tr>
                  <th>From Room</th><th>To Room</th><th>Room Type</th>
                  <th>Reason</th><th>Status</th><th>Admin Notes</th><th>Requested</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($userRoomChanges as $rc): ?>
                <tr>
                  <td><span class="badge bg-secondary"><?= sanitize($rc['current_room_number']) ?></span></td>
                  <td><span class="badge" style="background:var(--primary)"><?= sanitize($rc['requested_room_number']) ?></span></td>
                  <td><?= ucfirst(sanitize($rc['requested_room_type'])) ?></td>
                  <td><small><?= $rc['reason'] ? sanitize(mb_strimwidth($rc['reason'], 0, 40, '…')) : '—' ?></small></td>
                  <td>
                    <span class="extension-badge badge-<?= $rc['status'] === 'completed' ? 'completed' : $rc['status'] ?>">
                      <?= ucfirst($rc['status']) ?>
                    </span>
                  </td>
                  <td><small class="text-muted"><?= $rc['admin_notes'] ? sanitize(mb_strimwidth($rc['admin_notes'], 0, 40, '…')) : '—' ?></small></td>
                  <td><small class="text-muted"><?= date('M d, Y', strtotime($rc['created_at'])) ?></small></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <!-- ══════════════════════════════════════════════════════════════
       BOOKING FORM — always shown
  ═══════════════════════════════════════════════════════════════ -->
  <div id="quick-booking" class="row justify-content-center mb-5">
    <div class="col-12">
      <div class="booking-card-compact">
        <h5 class="text-center text-md-start">Quick Reservation</h5>
        <div id="availabilityMessage" class="availability-checker" style="display:none"></div>
        <form method="POST" action="process-booking.php" id="bookingForm" onsubmit="return validateBooking()">
          <div class="row g-3">
            <div class="col-md-2">
              <label class="form-label">ARRIVAL</label>
              <input type="date" class="form-control" name="arrival" id="arrival" required
                     min="<?= date('Y-m-d') ?>"
                     value="<?= date('Y-m-d') ?>"
                     onchange="onDateChange()">
            </div>
            <div class="col-md-2">
              <label class="form-label">DEPARTURE</label>
              <input type="date" class="form-control" name="departure" id="departure" required
                     min="<?= date('Y-m-d', strtotime('+1 day')) ?>"
                     value="<?= date('Y-m-d', strtotime('+1 day')) ?>"
                     onchange="onDateChange()">
            </div>
            <div class="col-md-2">
              <label class="form-label">GUESTS</label>
              <select class="form-select" name="guests" id="guests">
                <option value="1">1 Guest</option>
                <option value="2" selected>2 Guests</option>
                <option value="3">3 Guests</option>
                <option value="4">4 Guests</option>
                <option value="5">5+ Guests</option>
              </select>
            </div>
            <div class="col-md-3">
              <label class="form-label">ROOM TYPE</label>
              <select class="form-select" name="room_type" id="room_type" required onchange="onDateChange()">
                <option value="" disabled selected>Select room</option>
                <option value="Standard Room"               data-price="1800">Standard Room (₱1,800/night)</option>
                <option value="Deluxe Room"                 data-price="2300">Deluxe Room (₱2,300/night)</option>
                <option value="Garden Room"                 data-price="2300">Garden Room (₱2,300/night)</option>
                <option value="Tudor Apartelle"             data-price="4600">Tudor Apartelle (₱4,600/night)</option>
                <option value="Swiss Apartelle"             data-price="4400">Swiss Apartelle (₱4,400/night)</option>
                <option value="Mediterranean Apartelle"     data-price="4400">Mediterranean Apartelle (₱4,400/night)</option>
              </select>
            </div>
            <div class="col-md-3">
              <label class="form-label">PAYMENT METHOD</label>
              <select class="form-select" name="payment_method" required>
                <option value="" disabled selected>Select method</option>
                <option value="cash">Cash on Arrival</option>
                <option value="gcash">GCash</option>
                <option value="bank_transfer">Bank Transfer</option>
              </select>
            </div>
            <div class="col-12">
              <label class="form-label">SPECIAL REQUESTS (optional)</label>
              <input type="text" class="form-control" name="special_requests" placeholder="e.g., early check-in, extra pillows…">
            </div>
          </div>
          <div class="row mt-4 align-items-center">
            <div class="col-md-6">
              <span class="text-white-50 me-3">Estimated Total:</span>
              <span class="total-display-compact" id="totalDisplay">₱0.00</span>
            </div>
            <div class="col-md-6 text-md-end mt-3 mt-md-0">
              <button type="submit" class="btn btn-book-compact" id="bookNowBtn">
                <i class="bi bi-check-circle me-2"></i>BOOK NOW
              </button>
            </div>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- ── Stats ── -->
  <div id="stats" class="row g-4 mb-5">
    <div class="col-md-3">
      <div class="stat-card">
        <i class="bi bi-building"></i>
        <div class="stat-value"><?= $totalRooms ?></div>
        <div class="stat-label">Total Rooms</div>
        <small><?= $occupiedRooms ?> occupied</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <i class="bi bi-percent"></i>
        <div class="stat-value"><?= $occupancyRate ?>%</div>
        <div class="stat-label">Occupancy Rate</div>
        <small>Today</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <i class="bi bi-calendar-check"></i>
        <div class="stat-value"><?= $pendingCheckins ?></div>
        <div class="stat-label">Check-ins Today</div>
        <small>Expected</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <i class="bi bi-star"></i>
        <div class="stat-value">
          <?php
            $avgR = $pdo->query("SELECT AVG(rating) FROM reviews WHERE is_approved = 1")->fetchColumn();
            echo $avgR ? number_format($avgR, 1) : '4.8';
          ?>
        </div>
        <div class="stat-label">Guest Rating</div>
        <small>Overall</small>
      </div>
    </div>
  </div>

  <!-- ── Recent bookings + Available rooms ── -->
  <div class="row g-4 mb-5">
    <div id="recent-bookings" class="col-lg-6">
      <div class="card h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h5><i class="bi bi-clock-history"></i>Recent Bookings</h5>
          <a href="my-bookings.php" class="btn btn-sm btn-outline-light">View All</a>
        </div>
        <div class="card-body">
          <?php if (empty($recentBookings)): ?>
            <div class="text-center py-5">
              <i class="bi bi-calendar-x fs-1 text-muted d-block mb-3"></i>
              <p class="text-muted">No bookings yet</p>
              <a href="rooms.php" class="btn btn-primary btn-sm">Browse Rooms</a>
            </div>
          <?php else: ?>
            <div class="list-group">
              <?php foreach ($recentBookings as $b):
                $chkChange = $pdo->prepare("SELECT COUNT(*) FROM room_change_requests WHERE booking_id = ? AND status = 'pending'");
                $chkChange->execute([$b['id']]);
                $hasPendingChangeOnThis = $chkChange->fetchColumn() > 0;
              ?>
                <div class="list-group-item d-flex justify-content-between align-items-center">
                  <div>
                    <h6 class="mb-1 fw-bold">Room <?= sanitize($b['room_number'] ?? 'N/A') ?></h6>
                    <small class="text-muted">
                      <i class="bi bi-calendar3 me-1"></i>
                      <?= date('M d', strtotime($b['check_in'])) ?> – <?= date('M d', strtotime($b['check_out'])) ?>
                    </small>
                    <?php if ($b['status'] === 'checked_in'): ?>
                      <span class="badge ms-1" style="background:var(--primary);color:#fff">Active</span>
                    <?php endif; ?>
                    <?php if ($hasPendingChangeOnThis): ?>
                      <br><small class="text-warning"><i class="bi bi-arrow-left-right"></i> Room change pending</small>
                    <?php endif; ?>
                  </div>
                  <div class="text-end">
                    <?= getStatusBadge($b['status']) ?>
                    <br><small class="text-muted fw-bold">₱<?= number_format($b['total_price'], 0) ?></small>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div id="available-rooms" class="col-lg-6">
      <div class="card h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h5><i class="bi bi-door-open"></i>Available Now</h5>
          <span class="badge bg-success"><?= count($availRooms) ?> rooms</span>
        </div>
        <div class="card-body p-0 position-relative">
          <?php if (empty($availRooms)): ?>
            <div class="text-center py-5">
              <i class="bi bi-building fs-1 text-muted d-block mb-3"></i>
              <p class="text-muted">No rooms currently available</p>
            </div>
          <?php else: ?>
            <div class="scroll-controls">
              <button class="scroll-btn" onclick="pauseScroll()" id="pauseBtn" title="Pause/Resume"><i class="bi bi-pause-fill"></i></button>
              <button class="scroll-btn" onclick="resetSpeed()" title="Reset"><i class="bi bi-arrow-repeat"></i></button>
            </div>
            <div class="rooms-scroll-container">
              <div class="rooms-scroll-content" id="scrollContent">
                <?php foreach ([0,1] as $pass): ?>
                <table class="table rooms-table mb-0">
                  <?php if ($pass === 0): ?>
                  <thead><tr><th>Room</th><th>Type</th><th>Price/night</th><th>Floor</th></tr></thead>
                  <?php endif; ?>
                  <tbody>
                    <?php foreach ($availRooms as $r): ?>
                      <tr>
                        <td class="fw-bold"><?= sanitize($r['room_number']) ?></td>
                        <td><?= ucfirst($r['room_type']) ?></td>
                        <td class="text-primary fw-bold">₱<?= number_format($r['price_per_night'], 0) ?></td>
                        <td>Floor <?= (int)($r['floor'] ?? 1) ?></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
                <?php endforeach; ?>
              </div>
            </div>
            <div class="scroll-indicator"><i class="bi bi-chevron-down me-1"></i> Scroll to see all</div>
          <?php endif; ?>
        </div>
        <div class="card-footer text-center">
          <a href="rooms.php" class="btn btn-outline-primary btn-sm">View All Rooms</a>
        </div>
      </div>
    </div>
  </div>

  <!-- ── Reviews pending ── -->
  <div id="reviews" class="row mb-5">
    <div class="col-12">
      <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h5><i class="bi bi-star me-2"></i>Share Your Experience</h5>
          <span class="badge bg-primary"><?= count($reviewableBookings) ?> pending</span>
        </div>
        <div class="card-body">
          <?php if (!empty($reviewableBookings)): ?>
            <p class="text-muted mb-3">You have completed stays waiting for your review.</p>
            <div class="row">
              <?php foreach ($reviewableBookings as $bk): ?>
              <div class="col-md-4 mb-3">
                <div class="card bg-dark text-white h-100">
                  <div class="card-body">
                    <h6 class="fw-bold">Room <?= sanitize($bk['room_number']) ?></h6>
                    <small class="text-white-50"><?= ucfirst($bk['room_type_label'] ?? '') ?></small>
                    <p class="mt-2 small">
                      <i class="bi bi-calendar3 me-1"></i>
                      <?= date('M d', strtotime($bk['check_in'])) ?> – <?= date('M d', strtotime($bk['check_out'])) ?>
                    </p>
                    <button class="btn btn-primary btn-sm w-100"
                            data-bs-toggle="modal" data-bs-target="#reviewModal<?= $bk['id'] ?>">
                      <i class="bi bi-pencil-square me-2"></i>Write Review
                    </button>
                  </div>
                </div>
              </div>

              <!-- Review modal -->
              <div class="modal fade" id="reviewModal<?= $bk['id'] ?>" tabindex="-1">
                <div class="modal-dialog modal-lg">
                  <div class="modal-content">
                    <div class="modal-header">
                      <h5 class="modal-title">Review – Room <?= sanitize($bk['room_number']) ?></h5>
                      <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <form method="POST">
                      <input type="hidden" name="booking_id" value="<?= $bk['id'] ?>">
                      <input type="hidden" name="room_id"    value="<?= $bk['room_id'] ?>">
                      <div class="modal-body">
                        <div class="row">
                          <div class="col-md-6 mb-3">
                            <label class="form-label">Overall Rating</label>
                            <div class="rating-input">
                              <?php for ($s = 5; $s >= 1; $s--): ?>
                                <input type="radio" name="rating" value="<?= $s ?>" id="star<?= $s ?>_<?= $bk['id'] ?>" <?= $s === 5 ? 'required' : '' ?>>
                                <label for="star<?= $s ?>_<?= $bk['id'] ?>"><i class="bi bi-star-fill"></i></label>
                              <?php endfor; ?>
                            </div>
                          </div>
                          <div class="col-md-6 mb-3">
                            <label class="form-label">Review Title</label>
                            <input type="text" class="form-control" name="review_title" required>
                          </div>
                        </div>
                        <?php
                        $cats = ['cleanliness'=>'Cleanliness','service'=>'Service','value'=>'Value','location'=>'Location','comfort'=>'Comfort','amenities'=>'Amenities'];
                        $i = 0;
                        foreach ($cats as $field => $label):
                          if ($i % 3 === 0) echo '<div class="row">';
                        ?>
                          <div class="col-md-4 mb-3">
                            <label class="form-label"><?= $label ?></label>
                            <select class="form-select" name="<?= $field ?>" required>
                              <?php for ($v = 5; $v >= 1; $v--): ?>
                                <option value="<?= $v ?>"><?= $v ?> – <?= ['','Terrible','Poor','Average','Good','Excellent'][$v] ?></option>
                              <?php endfor; ?>
                            </select>
                          </div>
                        <?php
                          $i++;
                          if ($i % 3 === 0) echo '</div>';
                        endforeach;
                        if ($i % 3 !== 0) echo '</div>';
                        ?>
                        <div class="mb-3">
                          <label class="form-label">Your Review</label>
                          <textarea class="form-control" name="review_comment" rows="4" required></textarea>
                        </div>
                        <div class="row">
                          <div class="col-md-6 mb-3">
                            <label class="form-label">Pros</label>
                            <textarea class="form-control" name="pros" rows="2"></textarea>
                          </div>
                          <div class="col-md-6 mb-3">
                            <label class="form-label">Cons</label>
                            <textarea class="form-control" name="cons" rows="2"></textarea>
                          </div>
                        </div>
                      </div>
                      <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="submit_review" class="btn btn-primary">Submit Review</button>
                      </div>
                    </form>
                  </div>
                </div>
              </div>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <div class="text-center py-4">
              <i class="bi bi-star fs-1 text-muted d-block mb-3"></i>
              <p class="text-muted">No pending reviews – thank you!</p>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <!-- ── About ── -->
  <div id="about" class="row justify-content-center mb-5">
    <div class="col-12">
      <div class="card">
        <div class="card-header"><h4><i class="bi bi-info-circle"></i>About Bayawan Mini Hotel</h4></div>
        <div class="card-body">
          <div class="row align-items-center">
            <div class="col-lg-7">
              <h5 class="fw-bold mb-3">Your Home Away from Home in Bayawan City</h5>
              <p class="text-muted">Experience genuine Filipino hospitality in the heart of Bayawan City, Negros Oriental.</p>
              <ul class="list-unstyled">
                <li class="mb-2"><i class="bi bi-check-circle-fill text-success me-2"></i>Affordable rates, premium comfort</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill text-success me-2"></i>Convenient city-centre location</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill text-success me-2"></i>Modern rooms with essential amenities</li>
                <li class="mb-2"><i class="bi bi-check-circle-fill text-success me-2"></i>Free WiFi &amp; parking</li>
                <li><i class="bi bi-check-circle-fill text-success me-2"></i>24/7 friendly staff &amp; security</li>
              </ul>
            </div>
            <div class="col-lg-5 text-center">
              <img src="pics/new.jpg" alt="Bayawan Mini Hotel" class="img-fluid rounded-4 shadow" style="max-height:250px;object-fit:cover">
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>

 <!-- ── Feedback ── -->
<div id="feedback" class="row mb-5">
    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h5><i class="bi bi-chat-dots me-2"></i>Send Us Feedback</h5>
            </div>
            <div class="card-body">
                <?php if (isset($_SESSION['feedback_success'])): ?>
                    <div class="alert alert-success alert-dismissible fade show">
                        <i class="bi bi-check-circle-fill me-2"></i>
                        <?= sanitize($_SESSION['feedback_success']) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                    <?php unset($_SESSION['feedback_success']); ?>
                <?php endif; ?>

                <?php if (isset($_SESSION['feedback_error'])): ?>
                    <div class="alert alert-danger alert-dismissible fade show">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <?= sanitize($_SESSION['feedback_error']) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                    <?php unset($_SESSION['feedback_error']); ?>
                <?php endif; ?>

                <form method="POST" action="">
                    <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Name</label>
                            <input type="text" class="form-control" name="name" value="<?= sanitize($user['full_name']) ?>" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Email</label>
                            <input type="email" class="form-control" name="email" value="<?= sanitize($user['email']) ?>" required>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label">Type</label>
                            <select class="form-select" name="feedback_type" required>
                                <option value="suggestion">Suggestion</option>
                                <option value="complaint">Complaint</option>
                                <option value="compliment">Compliment</option>
                                <option value="question">Question</option>
                                <option value="other">Other</option>
                            </select>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label">Satisfaction Rating</label>
                            <select class="form-select" name="satisfaction_rating">
                                <option value="">Select rating</option>
                                <option value="5">5 – Very Satisfied</option>
                                <option value="4">4 – Satisfied</option>
                                <option value="3">3 – Neutral</option>
                                <option value="2">2 – Dissatisfied</option>
                                <option value="1">1 – Very Dissatisfied</option>
                            </select>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label">Subject</label>
                            <input type="text" class="form-control" name="subject" required>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Message</label>
                        <textarea class="form-control" name="feedback_message" rows="4" required></textarea>
                    </div>
                    <button type="submit" name="submit_feedback" class="btn btn-primary">
                        <i class="bi bi-send me-2"></i>Send Feedback
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

  <!-- ── Quick action buttons ── -->
  <div class="row g-3 mb-4">
    <div class="col-md-4">
      <a href="my-bookings.php" class="btn btn-outline-light w-100 py-3">
        <i class="bi bi-calendar-check me-2"></i>View My Bookings
      </a>
    </div>
    <div class="col-md-4">
      <a href="rooms.php" class="btn btn-primary w-100 py-3">
        <i class="bi bi-door-open me-2"></i>Browse Rooms
      </a>
    </div>
    <div class="col-md-4">
      <a href="reviews.php" class="btn btn-outline-light w-100 py-3">
        <i class="bi bi-star me-2"></i>My Reviews
      </a>
    </div>
    <?php if ($hasActiveBooking): ?>
    <div class="col-12 mt-2">
      <a href="foods.php" class="btn btn-food w-100 py-3">
        <i class="bi bi-egg-fried me-2"></i>Order Food &amp; Beverages
      </a>
    </div>
    <?php endif; ?>
  </div>

  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i>
    by <strong>Klyde M Castro</strong> · <?= date('Y') ?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<!-- ════════════════════════════════════════════════════════════
     MODALS — only rendered when user is checked_in
════════════════════════════════════════════════════════════ -->
<?php if ($hasActiveBooking): ?>

<!-- ── Change Room Modal ── -->
<div class="modal fade" id="changeRoomModal" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="bi bi-arrow-left-right me-2"></i>Request Room Change</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <form method="POST">
        <div class="modal-body">
          <?php if ($hasPendingChange): ?>
            <div class="alert alert-warning">
              <i class="bi bi-clock-fill me-2"></i>
              You already have a pending room change request for Room <strong><?= sanitize($pendingChange['requested_room_number']) ?></strong>.
              Please wait for admin approval before submitting another.
            </div>
          <?php elseif (empty($availableRoomsForChange)): ?>
            <div class="alert alert-warning">
              <i class="bi bi-exclamation-triangle-fill me-2"></i>No other rooms are currently available for a change.
            </div>
          <?php else: ?>
            <div class="alert alert-info">
              <i class="bi bi-info-circle-fill me-2"></i>
              Your request will be reviewed by our staff. You will be notified once approved.
              <strong>Your current room will not change until the request is approved.</strong>
            </div>
            <div class="mb-3">
              <label class="form-label">Reason for change (optional)</label>
              <textarea class="form-control" name="reason" rows="2" placeholder="Why would you like to change rooms?"></textarea>
            </div>
            <div class="row">
              <?php foreach ($availableRoomsForChange as $r): ?>
              <div class="col-md-6 mb-3">
                <div class="card bg-dark text-white">
                  <div class="card-body">
                    <div class="form-check">
                      <input class="form-check-input" type="radio" name="new_room_id"
                             value="<?= $r['id'] ?>" id="room<?= $r['id'] ?>" required>
                      <label class="form-check-label w-100" for="room<?= $r['id'] ?>">
                        <div class="d-flex justify-content-between align-items-center">
                          <div>
                            <h6 class="fw-bold mb-0">Room <?= sanitize($r['room_number']) ?></h6>
                            <small class="text-white-50"><?= ucfirst($r['room_type']) ?> · Floor <?= (int)($r['floor'] ?? 1) ?></small>
                          </div>
                          <span class="badge bg-primary">₱<?= number_format($r['price_per_night'], 0) ?>/night</span>
                        </div>
                        <small class="text-white-50 d-block mt-1">
                          <i class="bi bi-people me-1"></i>Capacity: <?= $r['capacity'] ?> guests
                        </small>
                      </label>
                    </div>
                  </div>
                </div>
              </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
          <?php if (!empty($availableRoomsForChange) && !$hasPendingChange): ?>
            <button type="submit" name="change_room" class="btn btn-primary">
              <i class="bi bi-send me-2"></i>Submit Request
            </button>
          <?php endif; ?>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ── Extend Stay Modal ── -->
<div class="modal fade" id="extendStayModal" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="bi bi-calendar-plus me-2"></i>Extend Your Stay</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <form method="POST">
        <div class="modal-body">
          <div class="info-box mb-4">
            <div class="info-label">Current Check-out</div>
            <div class="info-value"><?= date('F d, Y', strtotime($activeBooking['check_out'])) ?></div>
            <div class="info-label mt-2">Room Rate</div>
            <div class="info-value">₱<?= number_format($activeBooking['price_per_night'], 0) ?>/night</div>
          </div>
          <div class="mb-3">
            <label for="additional_days" class="form-label">Extra nights</label>
            <input type="number" class="form-control" id="additional_days" name="additional_days"
                   min="1" max="30" value="1" required onchange="calcExtCost()">
            <small class="text-white-50">Maximum 30 extra nights</small>
          </div>
          <div class="mb-3">
            <label class="form-label">Reason (optional)</label>
            <textarea class="form-control" name="extend_reason" rows="2" placeholder="Why would you like to extend?"></textarea>
          </div>
          <div class="alert alert-info" id="extensionCostBox">
            Additional cost: <strong>₱<?= number_format($activeBooking['price_per_night'], 0) ?></strong>
          </div>
          <div class="alert alert-warning mt-2">
            <i class="bi bi-info-circle-fill me-2"></i>
            Extension requests are subject to admin approval. You'll be notified once processed.
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" name="extend_stay" class="btn btn-primary">
            <i class="bi bi-send me-2"></i>Submit Request
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ── Food Order Modal ── -->
<?php if (!empty($foodMenu)): ?>
<div class="modal fade" id="foodOrderModal" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="bi bi-egg-fried me-2"></i>Order Food &amp; Beverages</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <?php foreach ($foodByCategory as $category => $items): ?>
          <h6 class="food-category"><?= ucfirst($category) ?></h6>
          <div class="row">
            <?php foreach ($items as $item): ?>
            <div class="col-md-6">
              <div class="food-card-item" onclick="selectFood(<?= $item['id'] ?>, '<?= addslashes($item['name']) ?>', <?= $item['price'] ?>, this)">
                <div class="d-flex justify-content-between align-items-center">
                  <div>
                    <h6 class="fw-bold mb-1"><?= sanitize($item['name']) ?></h6>
                    <?php if ($item['description']): ?>
                      <small class="text-white-50"><?= sanitize($item['description']) ?></small>
                    <?php endif; ?>
                    <?php if ($item['preparation_time']): ?>
                      <small class="d-block text-white-50"><i class="bi bi-clock me-1"></i><?= $item['preparation_time'] ?> min</small>
                    <?php endif; ?>
                  </div>
                  <span class="badge bg-primary">₱<?= number_format($item['price'], 0) ?></span>
                </div>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
        <?php endforeach; ?>

        <form method="POST" id="foodOrderForm" class="mt-4">
          <input type="hidden" name="food_id" id="selected_food_id">
          <div class="row">
            <div class="col-md-6 mb-3">
              <label class="form-label">Selected Item</label>
              <input type="text" class="form-control" id="selected_item_display" readonly placeholder="Click an item above">
            </div>
            <div class="col-md-3 mb-3">
              <label class="form-label">Price</label>
              <input type="text" class="form-control" id="selected_price_display" readonly placeholder="₱0">
            </div>
            <div class="col-md-3 mb-3">
              <label class="form-label">Qty</label>
              <input type="number" class="form-control" name="quantity" min="1" value="1" required>
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label">Special Instructions</label>
            <textarea class="form-control" name="special_instructions" rows="2" placeholder="e.g., no onions, extra spicy…"></textarea>
          </div>
          <div class="text-end">
            <button type="submit" name="order_food" class="btn btn-primary">
              <i class="bi bi-cart-check me-2"></i>Place Order
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<?php endif; /* end $hasActiveBooking modals */ ?>

<!-- ── JavaScript ── -->
<script>
// ── Booking form ──────────────────────────────────────────────────
function onDateChange() { calculateTotal(); checkAvailability(); }

function calculateTotal() {
    const arrival   = document.getElementById('arrival').value;
    const departure = document.getElementById('departure').value;
    const sel       = document.getElementById('room_type');
    const opt       = sel.options[sel.selectedIndex];
    const display   = document.getElementById('totalDisplay');
    if (arrival && departure && opt && opt.value) {
        const nights = Math.ceil((new Date(departure) - new Date(arrival)) / 86400000);
        if (nights > 0) {
            const total = nights * parseFloat(opt.dataset.price);
            display.textContent = '₱' + total.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
            return;
        }
    }
    display.textContent = '₱0.00';
}

let availCheckTimer = null;
function checkAvailability() {
    clearTimeout(availCheckTimer);
    availCheckTimer = setTimeout(_doCheck, 500);
}
function _doCheck() {
    const arrival   = document.getElementById('arrival').value;
    const departure = document.getElementById('departure').value;
    const roomType  = document.getElementById('room_type').value;
    const guests    = document.getElementById('guests').value;
    const msgDiv    = document.getElementById('availabilityMessage');
    const btn       = document.getElementById('bookNowBtn');
    if (!arrival || !departure || !roomType) { msgDiv.style.display='none'; btn.disabled=false; return; }
    msgDiv.style.display='block';
    msgDiv.innerHTML='<span class="text-info"><i class="bi bi-hourglass-split me-2"></i>Checking availability...</span>';
    msgDiv.style.borderColor='#3498db';
    btn.disabled=true;
    fetch('check-availability.php',{
        method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body:'arrival='+encodeURIComponent(arrival)+'&departure='+encodeURIComponent(departure)+'&room_type='+encodeURIComponent(roomType)+'&guests='+encodeURIComponent(guests)
    }).then(r=>r.json()).then(data=>{
        if(data.available){
            msgDiv.innerHTML='<span class="text-success"><i class="bi bi-check-circle-fill me-2"></i>'+data.message+'</span>';
            msgDiv.style.borderColor='#27ae60'; btn.disabled=false;
        } else {
            msgDiv.innerHTML='<span class="text-danger"><i class="bi bi-x-circle-fill me-2"></i>'+data.message+'</span>';
            msgDiv.style.borderColor='#e74c3c'; btn.disabled=true;
        }
    }).catch(()=>{ msgDiv.innerHTML='<span class="text-warning"><i class="bi bi-exclamation-triangle me-2"></i>Could not check availability.</span>'; btn.disabled=false; });
}
function validateBooking() {
    const a=document.getElementById('arrival').value, d=document.getElementById('departure').value, r=document.getElementById('room_type').value;
    if (!a||!d||!r){alert('Please fill in all required fields.');return false;}
    if (new Date(d)<=new Date(a)){alert('Departure must be after arrival.');return false;}
    return true;
}

// ── Extend stay cost preview ──────────────────────────────────────
function calcExtCost() {
    const days = parseInt(document.getElementById('additional_days').value)||1;
    const rate = <?= (float)($activeBooking['price_per_night'] ?? 0) ?>;
    document.getElementById('extensionCostBox').innerHTML =
        'Additional cost: <strong>₱'+( days*rate ).toLocaleString()+'</strong>';
}

// ── Food item selection ───────────────────────────────────────────
function selectFood(id, name, price, el) {
    document.getElementById('selected_food_id').value = id;
    document.getElementById('selected_item_display').value = name;
    document.getElementById('selected_price_display').value = '₱'+price.toLocaleString();
    document.querySelectorAll('.food-card-item').forEach(c=>c.style.borderColor='rgba(255,255,255,.2)');
    el.style.borderColor='var(--primary)';
}

// ── Scroll controls ───────────────────────────────────────────────
let isPaused = false;
const scrollContent = document.getElementById('scrollContent');
const pauseBtn      = document.getElementById('pauseBtn');
function pauseScroll(){
    isPaused=!isPaused;
    if(scrollContent) scrollContent.style.animationPlayState=isPaused?'paused':'running';
    if(pauseBtn) pauseBtn.innerHTML=isPaused?'<i class="bi bi-play-fill"></i>':'<i class="bi bi-pause-fill"></i>';
}
function resetSpeed(){
    if(!scrollContent)return;
    scrollContent.style.animation='none'; scrollContent.offsetHeight;
    scrollContent.style.animation='scrollLoop 25s linear infinite';
    isPaused=false; if(pauseBtn) pauseBtn.innerHTML='<i class="bi bi-pause-fill"></i>';
}

// ── Movable quick-nav ─────────────────────────────────────────────
const quickNav=document.getElementById('quickNav');
let isDragging=false,startX,startY,initL,initT;
if(quickNav){
    quickNav.addEventListener('mousedown',e=>{
        if(e.target.tagName==='A')return;
        isDragging=true; quickNav.classList.add('dragging');
        startX=e.clientX; startY=e.clientY;
        const r=quickNav.getBoundingClientRect(); initL=r.left; initT=r.top; e.preventDefault();
    });
    document.addEventListener('mousemove',e=>{
        if(!isDragging)return;
        const vw=window.innerWidth,vh=window.innerHeight,r=quickNav.getBoundingClientRect();
        let nl=Math.max(10,Math.min(vw-r.width-10,initL+e.clientX-startX));
        let nt=Math.max(10,Math.min(vh-r.height-10,initT+e.clientY-startY));
        quickNav.style.position='fixed'; quickNav.style.left=nl+'px'; quickNav.style.top=nt+'px'; e.preventDefault();
    });
    document.addEventListener('mouseup',()=>{isDragging=false; quickNav.classList.remove('dragging');});
    quickNav.addEventListener('dblclick',()=>{ quickNav.style.position=''; quickNav.style.left=''; quickNav.style.top=''; });
    quickNav.querySelectorAll('.quick-nav-item').forEach(a=>{
        a.addEventListener('click',e=>{
            const target=document.querySelector(a.getAttribute('href'));
            if(target){e.preventDefault(); target.scrollIntoView({behavior:'smooth'});}
        });
    });
}

// ── Auto-dismiss alerts ───────────────────────────────────────────
setTimeout(()=>{
    document.querySelectorAll('.alert').forEach(el=>bootstrap.Alert.getOrCreateInstance(el).close());
},6000);
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>