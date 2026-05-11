<?php
require_once 'config.php';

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

$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$_SESSION['user_id']]);
$unreadCount = $unreadStmt->fetchColumn();

$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$_SESSION['user_id']]);
$notificationCount = $notifStmt->fetchColumn();

$today = date('Y-m-d');

$activeBookingStmt = $pdo->prepare("
    SELECT COUNT(*) FROM bookings
    WHERE user_id = ? AND status = 'checked_in'
      AND check_in <= ? AND check_out > ?
");
$activeBookingStmt->execute([$_SESSION['user_id'], $today, $today]);
$hasActiveBooking = $activeBookingStmt->fetchColumn() > 0;

if ($hasActiveBooking) {
    $activeBookingDetails = $pdo->prepare("
        SELECT b.*, r.room_number, r.room_type, r.floor
        FROM bookings b
        LEFT JOIN rooms r ON b.room_id = r.id
        WHERE b.user_id = ? AND b.status = 'checked_in'
          AND b.check_in <= ? AND b.check_out > ?
        LIMIT 1
    ");
    $activeBookingDetails->execute([$_SESSION['user_id'], $today, $today]);
    $activeBooking = $activeBookingDetails->fetch();
}

$hour = date('H');
if ($hour < 12)      $greeting = "Good Morning";
elseif ($hour < 17)  $greeting = "Good Afternoon";
else                 $greeting = "Good Evening";

// ── Handle cancellation ───────────────────────────────────────────
if (isset($_GET['cancel_booking'])) {
    $bookingId = (int)$_GET['cancel_booking'];
    $checkStmt = $pdo->prepare("SELECT id, status, check_in, room_id FROM bookings WHERE id = ? AND user_id = ?");
    $checkStmt->execute([$bookingId, $_SESSION['user_id']]);
    $booking = $checkStmt->fetch();
    if ($booking) {
        if ($booking['status'] === 'pending' ||
            ($booking['status'] === 'confirmed' && strtotime($booking['check_in']) > time())) {
            $pdo->beginTransaction();
            try {
                $pdo->prepare("UPDATE bookings SET status='cancelled' WHERE id=?")->execute([$bookingId]);
                $pdo->prepare("UPDATE payments SET payment_status='refunded' WHERE booking_id=?")->execute([$bookingId]);
                $pdo->prepare("UPDATE rooms SET status='available' WHERE id=?")->execute([$booking['room_id']]);
                $pdo->prepare("INSERT INTO booking_history (booking_id,user_id,action,old_value,new_value,notes) VALUES (?,?,'cancelled',?,'cancelled','Booking cancelled by user')")->execute([$bookingId,$_SESSION['user_id'],$booking['status']]);
                $pdo->prepare("INSERT INTO notifications (user_id,type,title,message,link) VALUES (?,'booking','Booking Cancelled',?,'my-bookings.php')")->execute([$_SESSION['user_id'],"Booking #$bookingId has been cancelled."]);
                $pdo->commit();
                $_SESSION['booking_message'] = "Booking #$bookingId has been cancelled successfully.";
                $_SESSION['message_type'] = 'success';
            } catch (Exception $e) {
                $pdo->rollBack();
                $_SESSION['booking_message'] = "Error cancelling booking: " . $e->getMessage();
                $_SESSION['message_type'] = 'danger';
            }
        } else {
            $_SESSION['booking_message'] = "Unable to cancel this booking. It may be too late to cancel or already processed.";
            $_SESSION['message_type'] = 'danger';
        }
    } else {
        $_SESSION['booking_message'] = "Booking not found.";
        $_SESSION['message_type'] = 'danger';
    }
    header("Location: my-bookings.php"); exit;
}

// ── Handle delete (cancelled bookings only) ───────────────────────
if (isset($_GET['delete_booking'])) {
    $bookingId = (int)$_GET['delete_booking'];
    $checkStmt = $pdo->prepare("SELECT id, status FROM bookings WHERE id = ? AND user_id = ?");
    $checkStmt->execute([$bookingId, $_SESSION['user_id']]);
    $booking = $checkStmt->fetch();
    if ($booking && $booking['status'] === 'cancelled') {
        try {
            $pdo->beginTransaction();
            foreach ([
                "DELETE FROM payments WHERE booking_id=?",
                "DELETE FROM booking_history WHERE booking_id=?",
                "DELETE FROM room_change_requests WHERE booking_id=?",
                "DELETE FROM stay_extensions WHERE booking_id=?",
                "DELETE FROM bookings WHERE id=?",
            ] as $sql) { $pdo->prepare($sql)->execute([$bookingId]); }
            $pdo->commit();
            $_SESSION['booking_message'] = "Booking #$bookingId removed from your history.";
            $_SESSION['message_type'] = 'success';
        } catch (PDOException $e) {
            $pdo->rollBack();
            $_SESSION['booking_message'] = "Error deleting booking: " . $e->getMessage();
            $_SESSION['message_type'] = 'danger';
        }
    } else {
        $_SESSION['booking_message'] = "You can only delete cancelled bookings.";
        $_SESSION['message_type'] = 'danger';
    }
    header("Location: my-bookings.php"); exit;
}

// ── Handle rebook ─────────────────────────────────────────────────
if (isset($_GET['rebook'])) {
    $bookingId = (int)$_GET['rebook'];
    $bookingStmt = $pdo->prepare("SELECT b.*, r.room_type, r.price_per_night FROM bookings b LEFT JOIN rooms r ON b.room_id=r.id WHERE b.id=? AND b.user_id=?");
    $bookingStmt->execute([$bookingId, $_SESSION['user_id']]);
    $oldBooking = $bookingStmt->fetch();
    if ($oldBooking) {
        $_SESSION['rebook_details'] = ['room_type'=>$oldBooking['room_type'],'guests'=>$oldBooking['guests'],'price'=>$oldBooking['price_per_night']];
    }
    header("Location: rooms.php?rebook=true"); exit;
}

// ── Handle review submission ──────────────────────────────────────
if (isset($_POST['submit_review'])) {
    $bookingId  = (int)$_POST['booking_id'];
    $bookingStmt = $pdo->prepare("SELECT b.*, r.id as room_id, r.room_type FROM bookings b LEFT JOIN rooms r ON b.room_id=r.id WHERE b.id=? AND b.user_id=?");
    $bookingStmt->execute([$bookingId, $_SESSION['user_id']]);
    $booking = $bookingStmt->fetch();
    if ($booking && $booking['status'] === 'checked_out') {
        try {
            $pdo->beginTransaction();
            $pdo->prepare("
                INSERT INTO reviews (booking_id,user_id,room_id,rating,title,comment,pros,cons,
                    cleanliness_rating,service_rating,value_rating,location_rating,
                    comfort_rating,amenities_rating,stay_date,room_type,is_verified)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1)
            ")->execute([
                $bookingId,$_SESSION['user_id'],$booking['room_id'],
                (float)$_POST['rating'],
                trim($_POST['review_title']??''),trim($_POST['review_comment']??''),
                trim($_POST['pros']??''),trim($_POST['cons']??''),
                (int)$_POST['cleanliness'],(int)$_POST['service'],(int)$_POST['value'],
                (int)$_POST['location'],(int)$_POST['comfort'],(int)$_POST['amenities'],
                $booking['check_in'],$booking['room_type'],
            ]);
            $adminStmt = $pdo->prepare("SELECT id FROM users WHERE role='admin' LIMIT 1");
            $adminStmt->execute();
            $admin = $adminStmt->fetch();
            if ($admin) {
                $pdo->prepare("INSERT INTO notifications (user_id,type,title,message,link) VALUES (?,'review','New Review Submitted',?,'admin/reviews.php')")->execute([$admin['id'],"New review by {$user['full_name']} for booking #$bookingId."]);
            }
            $pdo->prepare("INSERT INTO notifications (user_id,type,title,message,link) VALUES (?,'review','Review Submitted','Thank you for your review! It has been submitted for approval.','my-bookings.php')")->execute([$_SESSION['user_id']]);
            $pdo->commit();
            $_SESSION['booking_message'] = "Thank you for your review! It has been submitted for approval.";
            $_SESSION['message_type'] = 'success';
        } catch (Exception $e) {
            $pdo->rollBack();
            $_SESSION['booking_message'] = "Error submitting review: " . $e->getMessage();
            $_SESSION['message_type'] = 'danger';
        }
    } else {
        $_SESSION['booking_message'] = "You can only review completed stays.";
        $_SESSION['message_type'] = 'danger';
    }
    header("Location: my-bookings.php"); exit;
}

// ── Fetch all bookings ────────────────────────────────────────────
$userBookingsStmt = $pdo->prepare("
    SELECT b.*,
           r.room_number,
           r.room_type AS actual_room_type,
           r.floor,
           p.payment_method,
           p.payment_status,
           p.paid_at,
           p.amount as paid_amount,
           (SELECT COUNT(*) FROM reviews WHERE booking_id=b.id) as has_review,
           (SELECT COUNT(*) FROM stay_extensions WHERE booking_id=b.id AND status='pending') as pending_extensions,
           (SELECT COUNT(*) FROM room_change_requests WHERE booking_id=b.id AND status='pending') as pending_room_changes
    FROM bookings b
    LEFT JOIN rooms r ON b.room_id = r.id
    LEFT JOIN (
        SELECT p1.* FROM payments p1
        INNER JOIN (SELECT booking_id, MAX(id) as max_id FROM payments WHERE booking_id IS NOT NULL GROUP BY booking_id) p2
        ON p1.id = p2.max_id
    ) p ON b.id = p.booking_id
    WHERE b.user_id = ?
    ORDER BY
        CASE WHEN b.status='pending'     THEN 1
             WHEN b.status='confirmed'   THEN 2
             WHEN b.status='checked_in'  THEN 3
             WHEN b.status='checked_out' THEN 4
             WHEN b.status='cancelled'   THEN 5
             WHEN b.status='no_show'     THEN 6
             ELSE 7 END,
        b.check_in DESC
");
$userBookingsStmt->execute([$_SESSION['user_id']]);
$userBookings = $userBookingsStmt->fetchAll();

// ── Fetch all stay extension requests ────────────────────────────
$extensionsStmt = $pdo->prepare("
    SELECT se.*,
           r.room_number, r.room_type,
           b.check_in, b.check_out
    FROM stay_extensions se
    JOIN bookings b ON se.booking_id = b.id
    LEFT JOIN rooms r ON b.room_id = r.id
    WHERE b.user_id = ?
    ORDER BY se.created_at DESC
");
$extensionsStmt->execute([$_SESSION['user_id']]);
$userExtensions = $extensionsStmt->fetchAll();

// ── Fetch all room change requests ───────────────────────────────
$roomChangesStmt = $pdo->prepare("
    SELECT rcr.*,
           r_cur.room_number AS current_room_number,
           r_cur.room_type   AS current_room_type,
           r_req.room_number AS requested_room_number,
           r_req.room_type   AS requested_room_type,
           r_req.price_per_night AS requested_price,
           b.check_in, b.check_out
    FROM room_change_requests rcr
    JOIN bookings b    ON rcr.booking_id        = b.id
    JOIN rooms r_cur   ON rcr.current_room_id   = r_cur.id
    JOIN rooms r_req   ON rcr.requested_room_id = r_req.id
    WHERE rcr.user_id = ?
    ORDER BY rcr.created_at DESC
");
$roomChangesStmt->execute([$_SESSION['user_id']]);
$userRoomChanges = $roomChangesStmt->fetchAll();

// ── Statistics ────────────────────────────────────────────────────
$totalBookings     = count($userBookings);
$pendingBookings   = array_filter($userBookings, fn($b) => $b['status']==='pending');
$confirmedBookings = array_filter($userBookings, fn($b) => $b['status']==='confirmed');
$checkedInBookings = array_filter($userBookings, fn($b) => $b['status']==='checked_in');
$completedBookings = array_filter($userBookings, fn($b) => $b['status']==='checked_out');
$cancelledBookings = array_filter($userBookings, fn($b) => $b['status']==='cancelled');
$totalSpent        = array_sum(array_column(array_filter($userBookings, fn($b) => in_array($b['status'],['checked_out','checked_in','confirmed'])),'total_price'));
$upcomingStays     = array_filter($userBookings, fn($b) => $b['check_in']>=$today && in_array($b['status'],['confirmed','pending']));

$pendingExtensions  = array_filter($userExtensions, fn($e) => $e['status']==='pending');
$pendingRoomChanges = array_filter($userRoomChanges, fn($c) => $c['status']==='pending');

$flashMessage = $_SESSION['booking_message'] ?? '';
$messageType  = $_SESSION['message_type'] ?? '';
unset($_SESSION['booking_message'], $_SESSION['message_type']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>My Bookings - Bayawan Mini Hotel</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root {
      --primary:#e67e22; --primary-dark:#d35400; --primary-light:#f39c12;
      --secondary:#2c3e50; --secondary-dark:#1a252f; --secondary-light:#34495e;
      --success:#27ae60; --danger:#e74c3c; --warning:#f39c12; --info:#3498db;
    }
    body { background:linear-gradient(135deg,rgba(0,0,0,.7),rgba(0,0,0,.5)),url('pics/new.jpg') center/cover no-repeat fixed; min-height:100vh; color:#343a40; font-family:'Inter',sans-serif; }
    .navbar { position:relative; z-index:1060; }
    .dropdown-menu { background:rgba(26,37,47,.96); backdrop-filter:blur(10px); border:1px solid rgba(255,255,255,.1); border-radius:16px; padding:.8rem; margin-top:.5rem; z-index:1080!important; }
    .dropdown-item { color:rgba(255,255,255,.85); padding:.7rem 1.2rem; border-radius:12px; transition:all .3s; font-weight:500; }
    .dropdown-item:hover { background:rgba(230,126,34,.15); color:#fff; transform:translateX(5px); }
    .dropdown-item i { color:var(--primary); width:1.5rem; }
    .dropdown-divider { border-top:1px solid rgba(255,255,255,.1); margin:.5rem 0; }

    /* Hero */
    .hero { position:relative; min-height:25vh; display:flex; align-items:center; justify-content:center; text-align:center; color:#fff; margin-bottom:1rem; z-index:1; }
    .hero::before { content:""; position:absolute; inset:0; background:linear-gradient(to bottom,rgba(0,0,0,.3),rgba(0,0,0,.5)); pointer-events:none; }
    .hero-content { position:relative; z-index:2; max-width:800px; padding:2rem; }
    .hero h1 { font-size:2.8rem; font-weight:800; text-shadow:2px 2px 20px rgba(0,0,0,.3); }
    .hero-badge { background:rgba(230,126,34,.2); backdrop-filter:blur(10px); padding:.5rem 1.5rem; border-radius:50px; display:inline-block; margin-bottom:1rem; border:1px solid rgba(255,255,255,.15); font-weight:500; }
    .active-stay-badge { background:rgba(230,126,34,.2); backdrop-filter:blur(10px); padding:.5rem 1.5rem; border-radius:50px; display:inline-block; margin-top:1rem; border:1px solid rgba(255,255,255,.15); font-weight:500; color:#fff; }

    /* Quick nav */
    .quick-nav { background:rgba(20,30,40,.95)!important; backdrop-filter:blur(10px); border-radius:60px; padding:.6rem; margin:1.5rem auto 2rem; max-width:1000px; display:flex; justify-content:center; flex-wrap:wrap; gap:.4rem; border:1px solid rgba(255,255,255,.25); position:sticky; top:10px; z-index:1050; cursor:move; user-select:none; box-shadow:0 10px 30px rgba(0,0,0,.5); }
    .quick-nav-item { color:#fff; padding:.7rem 1.8rem; border-radius:50px; text-decoration:none; font-weight:700; font-size:.95rem; display:inline-flex; align-items:center; gap:8px; transition:all .3s; }
    .quick-nav-item i { color:var(--primary); font-size:1.1rem; }
    .quick-nav-item:hover { background:var(--primary); color:#fff; transform:translateY(-2px); }
    .quick-nav-item:hover i { color:#fff; }

    /* Cards */
    .card { background:rgba(255,255,255,.95); backdrop-filter:blur(10px); border:none; border-radius:20px; box-shadow:0 15px 35px rgba(0,0,0,.15); overflow:hidden; transition:all .3s; margin-bottom:1.5rem; }
    .card:hover { transform:translateY(-5px); box-shadow:0 25px 45px rgba(230,126,34,.2); }
    .card-header { background:linear-gradient(135deg,var(--secondary),var(--secondary-light)); color:#fff; font-weight:600; padding:1.2rem 1.5rem; border-bottom:3px solid var(--primary); }
    .card-header h5 { margin:0; display:flex; align-items:center; gap:10px; font-weight:700; }
    .card-header i { color:var(--primary); }
    .card-footer { background:rgba(255,255,255,.5); border-top:1px solid rgba(0,0,0,.05); padding:1rem 1.5rem; }

    /* Stat cards */
    .stat-card { background:rgba(255,255,255,.95); border-radius:20px; padding:1.8rem 1.2rem; text-align:center; transition:all .3s; border-bottom:4px solid var(--primary); box-shadow:0 10px 25px rgba(0,0,0,.1); height:100%; }
    .stat-card:hover { transform:translateY(-8px); box-shadow:0 20px 40px rgba(230,126,34,.2); }
    .stat-card i { font-size:2.5rem; color:var(--primary); margin-bottom:1rem; }
    .stat-value { font-size:2.2rem; font-weight:800; color:var(--primary); }
    .stat-label { color:#495057; font-weight:600; margin-top:.3rem; font-size:.9rem; text-transform:uppercase; }

    /* Booking cards */
    .booking-card { background:#fff; border-radius:16px; padding:1.5rem; margin-bottom:1rem; box-shadow:0 5px 15px rgba(0,0,0,.08); transition:all .3s; border-left:4px solid transparent; }
    .booking-card:hover { transform:translateX(5px); box-shadow:0 10px 25px rgba(0,0,0,.15); }
    .booking-card.pending    { border-left-color:var(--warning); }
    .booking-card.confirmed  { border-left-color:var(--success); }
    .booking-card.checked_in { border-left-color:var(--info); }
    .booking-card.checked_out{ border-left-color:#95a5a6; }
    .booking-card.cancelled  { border-left-color:var(--danger); }
    .booking-card.no_show    { border-left-color:#7f8c8d; }

    /* Room number badge */
    .room-number-badge { background:linear-gradient(135deg,var(--primary),var(--primary-dark)); color:#fff; padding:.4rem 1rem; border-radius:50px; font-size:.9rem; font-weight:700; display:inline-block; }

    /* Status badges for requests */
    .req-badge { display:inline-block; padding:.3rem .8rem; border-radius:50px; font-weight:600; font-size:.75rem; color:#fff; }
    .req-badge-pending   { background:linear-gradient(135deg,#f39c12,#e67e22); }
    .req-badge-approved  { background:linear-gradient(135deg,#27ae60,#2ecc71); }
    .req-badge-completed { background:linear-gradient(135deg,#27ae60,#2ecc71); }
    .req-badge-rejected  { background:linear-gradient(135deg,#e74c3c,#c0392b); }

    /* Request status cards (colored left border) */
    .request-item { background:#fff; border-radius:12px; padding:1rem 1.2rem; margin-bottom:.8rem; box-shadow:0 3px 10px rgba(0,0,0,.07); border-left:4px solid transparent; transition:all .3s; }
    .request-item:hover { transform:translateX(4px); box-shadow:0 6px 18px rgba(0,0,0,.12); }
    .request-item.pending   { border-left-color:#f39c12; }
    .request-item.approved  { border-left-color:#27ae60; }
    .request-item.completed { border-left-color:#27ae60; }
    .request-item.rejected  { border-left-color:#e74c3c; }

    /* Table */
    .table th { background:var(--secondary); color:#fff; font-weight:600; font-size:.82rem; text-transform:uppercase; padding:.9rem; border-bottom:3px solid var(--primary); }
    .table td { padding:.9rem; vertical-align:middle; border-bottom:1px solid rgba(0,0,0,.05); }
    .table tbody tr:hover { background:rgba(230,126,34,.04); }

    /* Filter */
    .filter-section { background:rgba(255,255,255,.1); backdrop-filter:blur(10px); border-radius:16px; padding:1.5rem; margin-bottom:2rem; border:1px solid rgba(255,255,255,.1); }
    .filter-section .form-control,.filter-section .form-select { border-radius:50px; background:rgba(255,255,255,.15); border:1px solid rgba(255,255,255,.2); color:#fff; }
    .filter-section .form-control:focus,.filter-section .form-select:focus { background:rgba(255,255,255,.2); border-color:var(--primary); color:#fff; }
    .filter-section .form-control::placeholder { color:rgba(255,255,255,.5); }
    .filter-section .form-select option { background:var(--secondary-dark); color:#fff; }

    /* Badges */
    .badge { padding:.5rem 1rem; border-radius:50px; font-weight:600; font-size:.75rem; }
    .badge.bg-success  { background:linear-gradient(135deg,#27ae60,#2ecc71)!important; }
    .badge.bg-warning  { background:linear-gradient(135deg,#f39c12,#e67e22)!important; }
    .badge.bg-danger   { background:linear-gradient(135deg,#e74c3c,#c0392b)!important; }
    .badge.bg-info     { background:linear-gradient(135deg,#3498db,#2980b9)!important; }
    .badge.bg-secondary{ background:linear-gradient(135deg,#95a5a6,#7f8c8d)!important; }

    /* Buttons */
    .btn { border-radius:50px; font-weight:600; padding:.6rem 1.5rem; transition:all .3s; }
    .btn-primary { background:linear-gradient(135deg,var(--primary),var(--primary-dark)); border:none; box-shadow:0 8px 20px rgba(230,126,34,.3); }
    .btn-primary:hover { transform:translateY(-3px); box-shadow:0 15px 30px rgba(230,126,34,.4); }
    .btn-outline-primary { border:2px solid var(--primary); color:var(--primary); }
    .btn-outline-primary:hover { background:var(--primary); color:#fff; }
    .btn-outline-light  { border:2px solid rgba(255,255,255,.5); color:#fff; }
    .btn-outline-light:hover { background:#fff; color:var(--secondary-dark); }
    .btn-outline-warning { border:2px solid var(--warning); color:var(--warning); }
    .btn-outline-warning:hover { background:var(--warning); color:#fff; }
    .btn-outline-danger  { border:2px solid var(--danger); color:var(--danger); }
    .btn-outline-danger:hover  { background:var(--danger); color:#fff; }
    .btn-outline-success { border:2px solid var(--success); color:var(--success); }
    .btn-outline-success:hover { background:var(--success); color:#fff; }
    .btn-outline-info    { border:2px solid var(--info); color:var(--info); }
    .btn-outline-info:hover    { background:var(--info); color:#fff; }
    .btn-sm  { padding:.4rem 1rem; font-size:.8rem; }
    .btn-lg  { padding:.8rem 2.5rem; font-size:1rem; }
    .btn-food { background:linear-gradient(135deg,var(--primary),var(--primary-dark)); border:none; color:#fff; }
    .btn-food:hover { transform:translateY(-3px); color:#fff; }
    .action-btn { transition:all .3s; margin:2px; }
    .action-btn:hover { transform:translateY(-2px); }

    /* Alert */
    .alert { border-radius:16px; border:none; animation:slideDown .5s ease; }
    @keyframes slideDown { from{opacity:0;transform:translateY(-10px)} to{opacity:1;transform:translateY(0)} }

    /* Modal */
    .modal-content { background:rgba(255,255,255,.97); border:none; border-radius:24px; }
    .modal-header { border-radius:24px 24px 0 0; border-bottom:none; }
    .modal-header.bg-warning { background:linear-gradient(135deg,#f39c12,#e67e22)!important; }
    .modal-header.bg-danger  { background:linear-gradient(135deg,#e74c3c,#c0392b)!important; }
    .modal-header.bg-primary { background:linear-gradient(135deg,var(--primary),var(--primary-dark))!important; }
    .modal-header .btn-close { filter:brightness(0) invert(1); }
    .star-rating { cursor:pointer; transition:transform .2s; }
    .star-rating:hover { transform:scale(1.2); }

    /* Developer credit */
    .developer-credit { text-align:center; margin:4rem auto 3rem; color:rgba(255,255,255,.65); font-size:.9rem; padding-top:1.5rem; border-top:1px solid rgba(255,255,255,.1); max-width:800px; }
    .developer-credit i.bi-heart-fill { color:var(--danger); animation:heartbeat 1.5s ease infinite; }
    .developer-credit strong { color:var(--primary); }
    @keyframes heartbeat { 0%,100%{transform:scale(1)}25%{transform:scale(1.1)}35%{transform:scale(1.15)}45%{transform:scale(1.1)} }

    #stats,#upcoming,#bookings-list,#extensions-section,#room-changes-section,#actions { scroll-margin-top:100px; }

    @media(max-width:768px) {
      .hero h1 { font-size:2rem; }
      .stat-card { padding:1.2rem; }
      .stat-value { font-size:1.8rem; }
      .table { font-size:.82rem; }
      .quick-nav-item { padding:.5rem 1rem; font-size:.85rem; }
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
      <div class="navbar-nav ms-auto">
        <div class="nav-item position-relative me-2">
          <a class="nav-link" href="notifications.php"><i class="bi bi-bell"></i>
            <?php if($notificationCount>0):?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.6rem;"><?=$notificationCount?></span><?php endif;?>
          </a>
        </div>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle active" href="#" role="button" data-bs-toggle="dropdown"><i class="bi bi-grid-3x3-gap-fill me-1"></i>Management</a>
          <ul class="dropdown-menu dropdown-menu-end">
            <?php if($_SESSION['role']==='admin'):?>
              <li><a class="dropdown-item" href="admin/index.php"><i class="bi bi-shield-lock me-2"></i>Admin Panel</a></li>
              <li><hr class="dropdown-divider"></li>
            <?php endif;?>
            <li><a class="dropdown-item" href="dashboard.php"><i class="bi bi-speedometer2 me-2"></i>Dashboard</a></li>
            <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
            <?php if($hasActiveBooking):?>
              <li><a class="dropdown-item" href="foods.php"><i class="bi bi-egg-fried me-2"></i>Foods <span class="badge ms-1" style="background:var(--primary);color:#fff">Available</span></a></li>
            <?php endif;?>
            <li><a class="dropdown-item active" href="my-bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings</a></li>
            <li>
              <a class="dropdown-item" href="messages.php"><i class="bi bi-envelope me-2"></i>Messages
                <?php if($unreadCount>0):?><span class="badge bg-danger rounded-pill float-end"><?=$unreadCount?></span><?php endif;?>
              </a>
            </li>
            <li><a class="dropdown-item" href="reviews.php"><i class="bi bi-star me-2"></i>My Reviews</a></li>
            <li><a class="dropdown-item" href="profile.php"><i class="bi bi-person me-2"></i>Profile</a></li>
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
    <div class="hero-badge"><i class="bi bi-calendar-check me-2"></i><?=$greeting?>, <?=htmlspecialchars(explode(' ',$user['full_name'])[0])?>!</div>
    <h1 class="display-4 fw-bold">My Bookings</h1>
    <p class="lead">Track and manage your reservations at Bayawan Mini Hotel</p>
    <?php if($hasActiveBooking && isset($activeBooking)):?>
      <div class="active-stay-badge">
        <i class="bi bi-check-circle-fill me-2" style="color:var(--primary)"></i>
        Checked in · Room <?=htmlspecialchars($activeBooking['room_number']??'')?>
        <?php if(count($pendingExtensions)>0):?><span class="badge bg-warning ms-2"><?=count($pendingExtensions)?> Extension Pending</span><?php endif;?>
        <?php if(count($pendingRoomChanges)>0):?><span class="badge bg-danger ms-2"><?=count($pendingRoomChanges)?> Change Pending</span><?php endif;?>
      </div>
    <?php endif;?>
  </div>
</section>

<div class="container mt-4 pb-5">

  <!-- ── Quick nav ── -->
  <div class="quick-nav" id="quickNav">
    <a href="#stats"              class="quick-nav-item"><i class="bi bi-graph-up"></i> Statistics</a>
    <a href="#upcoming"           class="quick-nav-item"><i class="bi bi-calendar-heart"></i> Upcoming</a>
    <a href="#bookings-list"      class="quick-nav-item"><i class="bi bi-list-columns"></i> All Bookings</a>
    <?php if(!empty($userExtensions)):?>
      <a href="#extensions-section" class="quick-nav-item">
        <i class="bi bi-calendar-plus"></i> Extensions
        <?php if(count($pendingExtensions)>0):?><span class="badge bg-warning ms-1"><?=count($pendingExtensions)?></span><?php endif;?>
      </a>
    <?php endif;?>
    <?php if(!empty($userRoomChanges)):?>
      <a href="#room-changes-section" class="quick-nav-item">
        <i class="bi bi-arrow-left-right"></i> Room Changes
        <?php if(count($pendingRoomChanges)>0):?><span class="badge bg-danger ms-1"><?=count($pendingRoomChanges)?></span><?php endif;?>
      </a>
    <?php endif;?>
    <a href="#actions" class="quick-nav-item"><i class="bi bi-door-open"></i> Book Room</a>
  </div>

  <!-- ── Flash message ── -->
  <?php if($flashMessage):?>
    <div class="alert alert-<?=$messageType?> alert-dismissible fade show">
      <i class="bi bi-<?=$messageType==='success'?'check-circle':'exclamation-triangle'?>-fill me-2"></i>
      <?=htmlspecialchars($flashMessage)?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
  <?php endif;?>

  <!-- ── Statistics ── -->
  <div id="stats" class="row g-4 mb-5">
    <div class="col-md-3"><div class="stat-card"><i class="bi bi-calendar-check"></i><div class="stat-value"><?=$totalBookings?></div><div class="stat-label">Total Bookings</div></div></div>
    <div class="col-md-3"><div class="stat-card"><i class="bi bi-hourglass-split"></i><div class="stat-value"><?=count($pendingBookings)?></div><div class="stat-label">Pending</div></div></div>
    <div class="col-md-3"><div class="stat-card"><i class="bi bi-check-circle"></i><div class="stat-value"><?=count($confirmedBookings)?></div><div class="stat-label">Confirmed</div></div></div>
    <div class="col-md-3"><div class="stat-card"><i class="bi bi-cash-stack"></i><div class="stat-value">₱<?=number_format($totalSpent,0)?></div><div class="stat-label">Total Spent</div></div></div>
  </div>

  <!-- ── Upcoming stays ── -->
  <div id="upcoming">
    <?php if(count($upcomingStays)>0):?>
      <div class="alert alert-info alert-dismissible fade show">
        <i class="bi bi-calendar-heart me-2"></i>
        <strong>You have <?=count($upcomingStays)?> upcoming stay<?=count($upcomingStays)>1?'s':''?>!</strong>
        <?php foreach(array_slice($upcomingStays,0,2) as $stay):?>
          <br><small>• Room <?=htmlspecialchars($stay['room_number']??'N/A')?> · <?=date('M d',strtotime($stay['check_in']))?> – <?=date('M d, Y',strtotime($stay['check_out']))?></small>
        <?php endforeach;?>
        <?php if(count($upcomingStays)>2):?><br><small>and <?=count($upcomingStays)-2?> more…</small><?php endif;?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
      </div>
    <?php endif;?>
  </div>

  <!-- ── Filter section ── -->
  <div class="filter-section">
    <div class="row g-3 align-items-center">
      <div class="col-md-4"><input type="text" class="form-control" id="searchInput" placeholder="Search by room or booking ID…"></div>
      <div class="col-md-3">
        <select class="form-select" id="statusFilter">
          <option value="">All Status</option>
          <option value="pending">Pending</option><option value="confirmed">Confirmed</option>
          <option value="checked_in">Checked In</option><option value="checked_out">Checked Out</option>
          <option value="cancelled">Cancelled</option><option value="no_show">No Show</option>
        </select>
      </div>
      <div class="col-md-3">
        <select class="form-select" id="sortFilter">
          <option value="newest">Newest First</option>
          <option value="oldest">Oldest First</option>
          <option value="checkin">Check-in Date</option>
          <option value="price">Price High–Low</option>
        </select>
      </div>
      <div class="col-md-2"><button class="btn btn-primary w-100" onclick="applyFilters()">Apply</button></div>
    </div>
  </div>

  <!-- ════════════════════════════════════════════════════════════
       BOOKINGS — Mobile card view
  ════════════════════════════════════════════════════════════ -->
  <div id="bookings-list" class="d-block d-xl-none">
    <?php if(empty($userBookings)):?>
      <div class="card"><div class="card-body text-center py-5">
        <i class="bi bi-calendar-x fs-1 text-muted d-block mb-3"></i>
        <h5>No bookings yet</h5><p class="text-muted">Check out our rooms!</p>
        <a href="rooms.php" class="btn btn-primary"><i class="bi bi-door-open me-2"></i>Browse Rooms</a>
      </div></div>
    <?php else:?>
      <?php foreach($userBookings as $b):
        $nights = ceil((strtotime($b['check_out'])-strtotime($b['check_in']))/86400);
        $canCancel = ($b['status']==='pending')||($b['status']==='confirmed'&&strtotime($b['check_in'])>time());
        $canRebook = in_array($b['status'],['checked_out','cancelled','no_show']);
        $canReview = $b['status']==='checked_out' && !$b['has_review'];
        $canDelete = $b['status']==='cancelled';
        $statusColor = $b['status']==='confirmed'?'success':($b['status']==='pending'?'warning':($b['status']==='cancelled'?'danger':($b['status']==='checked_in'?'info':'secondary')));
      ?>
        <div class="booking-card <?=$b['status']?>">
          <div class="row align-items-center">
            <div class="col-md-8">
              <div class="d-flex justify-content-between align-items-start mb-2">
                <h5 class="mb-0">
                  <span class="room-number-badge me-2">#<?=$b['id']?></span>
                  Room <?=htmlspecialchars($b['room_number']??'TBA')?>
                  <?php if($b['floor']):?><small class="text-muted">(Floor <?=$b['floor']?>)</small><?php endif;?>
                </h5>
                <span class="badge bg-<?=$statusColor?>"><?=ucfirst(str_replace('_',' ',$b['status']))?></span>
              </div>
              <small class="text-muted d-block"><i class="bi bi-calendar-event me-1"></i><?=date('M d, Y',strtotime($b['check_in']))?> → <?=date('M d, Y',strtotime($b['check_out']))?></small>
              <small class="text-muted d-block"><i class="bi bi-moon-stars me-1"></i><?=$nights?> night<?=$nights>1?'s':''?> &nbsp;·&nbsp; <i class="bi bi-people me-1"></i><?=$b['guests']?> guest<?=$b['guests']>1?'s':''?></small>
              <?php if($b['pending_extensions']>0||$b['pending_room_changes']>0):?>
                <div class="mt-1">
                  <?php if($b['pending_extensions']>0):?><span class="badge bg-warning me-1"><i class="bi bi-clock-history me-1"></i>Extension Pending</span><?php endif;?>
                  <?php if($b['pending_room_changes']>0):?><span class="badge bg-danger"><i class="bi bi-arrow-left-right me-1"></i>Change Pending</span><?php endif;?>
                </div>
              <?php endif;?>
            </div>
            <div class="col-md-4 text-md-end mt-3 mt-md-0">
              <h4 class="text-primary mb-2">₱<?=number_format($b['total_price'],2)?></h4>
              <?php if($b['payment_status']):?>
                <span class="badge bg-<?=$b['payment_status']==='paid'?'success':($b['payment_status']==='partial'?'warning':'secondary')?>"><?=ucfirst($b['payment_status'])?></span>
                <br><small class="text-muted">via <?=ucfirst($b['payment_method']??'cash')?></small>
              <?php endif;?>
              <div class="mt-2 d-flex flex-wrap gap-1 justify-content-end">
                <a href="booking-details.php?id=<?=$b['id']?>" class="btn btn-outline-info btn-sm action-btn" title="View"><i class="bi bi-eye"></i></a>
                <?php if($canCancel):?><button class="btn btn-outline-warning btn-sm action-btn" onclick="openCancelModal(<?=$b['id']?>,'<?=htmlspecialchars($b['room_number']??'Room')?>')" title="Cancel"><i class="bi bi-x-circle"></i></button><?php endif;?>
                <?php if($canRebook):?><a href="?rebook=<?=$b['id']?>" class="btn btn-outline-success btn-sm action-btn" title="Rebook"><i class="bi bi-arrow-repeat"></i></a><?php endif;?>
                <?php if($canReview):?><button class="btn btn-outline-primary btn-sm action-btn" onclick="openReviewModal(<?=$b['id']?>,'<?=htmlspecialchars($b['room_number']??'Room')?>')" title="Review"><i class="bi bi-star"></i></button><?php endif;?>
                <?php if($canDelete):?><button class="btn btn-outline-danger btn-sm action-btn" onclick="openDeleteModal(<?=$b['id']?>,'<?=htmlspecialchars($b['room_number']??'Room')?>')" title="Delete"><i class="bi bi-trash"></i></button><?php endif;?>
              </div>
            </div>
          </div>
        </div>
      <?php endforeach;?>
    <?php endif;?>
  </div>

  <!-- ════════════════════════════════════════════════════════════
       BOOKINGS — Desktop table view
  ════════════════════════════════════════════════════════════ -->
  <div class="card d-none d-xl-block">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-list-columns me-2"></i>My Reservations</h5>
      <span class="badge bg-primary"><?=$totalBookings?> total</span>
    </div>
    <div class="card-body p-0">
      <?php if(empty($userBookings)):?>
        <div class="text-center py-5">
          <i class="bi bi-calendar-x fs-1 text-muted d-block mb-3"></i>
          <h5 class="text-muted">No bookings yet</h5>
          <a href="rooms.php" class="btn btn-primary mt-2"><i class="bi bi-door-open me-2"></i>Browse Rooms</a>
        </div>
      <?php else:?>
        <div class="table-responsive">
          <table class="table table-hover mb-0" id="bookingsTable">
            <thead>
              <tr><th>ID</th><th>Room</th><th>Floor</th><th>Type</th><th>Check-in</th><th>Check-out</th><th>Nights</th><th>Guests</th><th>Total</th><th>Status</th><th>Payment</th><th>Requests</th><th>Actions</th></tr>
            </thead>
            <tbody>
              <?php foreach($userBookings as $b):
                $nights = ceil((strtotime($b['check_out'])-strtotime($b['check_in']))/86400);
                $canCancel = ($b['status']==='pending')||($b['status']==='confirmed'&&strtotime($b['check_in'])>time());
                $canRebook = in_array($b['status'],['checked_out','cancelled','no_show']);
                $canReview = $b['status']==='checked_out' && !$b['has_review'];
                $canDelete = $b['status']==='cancelled';
                $statusColor = $b['status']==='confirmed'?'success':($b['status']==='pending'?'warning':($b['status']==='cancelled'?'danger':($b['status']==='checked_in'?'info':'secondary')));
              ?>
              <tr>
                <td><span class="fw-bold">#<?=$b['id']?></span></td>
                <td><span class="room-number-badge"><?=htmlspecialchars($b['room_number']??'TBA')?></span></td>
                <td><?=$b['floor']??'—'?></td>
                <td>
                  <?php if($b['room_type']):?><span class="badge bg-info"><?=htmlspecialchars($b['room_type'])?></span><?php else:?><?=htmlspecialchars($b['actual_room_type']??'Standard')?><?php endif;?>
                </td>
                <td><?=date('M d, Y',strtotime($b['check_in']))?></td>
                <td><?=date('M d, Y',strtotime($b['check_out']))?></td>
                <td><span class="badge bg-secondary"><?=$nights?></span></td>
                <td><?=$b['guests']?></td>
                <td class="fw-bold text-primary">₱<?=number_format($b['total_price'],2)?></td>
                <td><span class="badge bg-<?=$statusColor?>"><?=ucfirst(str_replace('_',' ',$b['status']))?></span></td>
                <td>
                  <?php if($b['payment_status']):?>
                    <span class="badge bg-<?=$b['payment_status']==='paid'?'success':($b['payment_status']==='partial'?'warning':'secondary')?>"><?=ucfirst($b['payment_status'])?></span>
                    <br><small class="text-muted"><?=ucfirst($b['payment_method']??'cash')?></small>
                    <?php if($b['paid_at']):?><br><small class="text-muted"><?=date('M d',strtotime($b['paid_at']))?></small><?php endif;?>
                  <?php else:?><span class="badge bg-secondary">Pending</span><?php endif;?>
                </td>
                <td class="text-center">
                  <?php if($b['pending_extensions']>0):?><span class="badge bg-warning mb-1" title="Extension pending"><i class="bi bi-clock-history me-1"></i>Ext.</span><br><?php endif;?>
                  <?php if($b['pending_room_changes']>0):?><span class="badge bg-danger" title="Room change pending"><i class="bi bi-arrow-left-right me-1"></i>Chg.</span><?php endif;?>
                  <?php if(!$b['pending_extensions']&&!$b['pending_room_changes']):?>—<?php endif;?>
                </td>
                <td>
                  <div class="btn-group btn-group-sm">
                    <a href="booking-details.php?id=<?=$b['id']?>" class="btn btn-outline-info action-btn" title="View"><i class="bi bi-eye"></i></a>
                    <?php if($canCancel):?><button class="btn btn-outline-warning action-btn" onclick="openCancelModal(<?=$b['id']?>,'<?=htmlspecialchars($b['room_number']??'Room')?>')" title="Cancel"><i class="bi bi-x-circle"></i></button><?php endif;?>
                    <?php if($canRebook):?><a href="?rebook=<?=$b['id']?>" class="btn btn-outline-success action-btn" title="Rebook"><i class="bi bi-arrow-repeat"></i></a><?php endif;?>
                    <?php if($canReview):?><button class="btn btn-outline-primary action-btn" onclick="openReviewModal(<?=$b['id']?>,'<?=htmlspecialchars($b['room_number']??'Room')?>')" title="Review"><i class="bi bi-star"></i></button><?php endif;?>
                    <?php if($canDelete):?><button class="btn btn-outline-danger action-btn" onclick="openDeleteModal(<?=$b['id']?>,'<?=htmlspecialchars($b['room_number']??'Room')?>')" title="Delete"><i class="bi bi-trash"></i></button><?php endif;?>
                  </div>
                </td>
              </tr>
              <?php endforeach;?>
            </tbody>
          </table>
        </div>
        <div class="card-footer text-end">
          <div class="row">
            <div class="col-md-6 offset-md-6">
              <table class="table table-sm table-borderless mb-0">
                <tr><td class="fw-bold">Total Bookings:</td><td class="text-primary fw-bold"><?=$totalBookings?></td></tr>
                <tr><td class="fw-bold">Total Spent:</td><td class="text-success fw-bold">₱<?=number_format($totalSpent,2)?></td></tr>
                <tr><td class="fw-bold">Active Stays:</td><td class="text-info fw-bold"><?=count($checkedInBookings)?></td></tr>
                <tr><td class="fw-bold">Cancelled:</td><td class="text-danger fw-bold"><?=count($cancelledBookings)?></td></tr>
              </table>
            </div>
          </div>
        </div>
      <?php endif;?>
    </div>
  </div>

  <!-- ════════════════════════════════════════════════════════════
       STAY EXTENSION REQUESTS
  ════════════════════════════════════════════════════════════ -->
  <?php if(!empty($userExtensions)):?>
  <div id="extensions-section" class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-calendar-plus me-2"></i>My Stay Extension Requests</h5>
      <div>
        <?php
          $extCounts = array_count_values(array_column($userExtensions,'status'));
          if(!empty($extCounts['pending'])):  ?><span class="badge bg-warning me-1"><?=$extCounts['pending']?> Pending</span><?php endif;?>
        <?php if(!empty($extCounts['approved'])): ?><span class="badge bg-success me-1"><?=$extCounts['approved']?> Approved</span><?php endif;?>
        <?php if(!empty($extCounts['rejected'])): ?><span class="badge bg-danger me-1"><?=$extCounts['rejected']?> Rejected</span><?php endif;?>
        <?php if(!empty($extCounts['completed'])):?><span class="badge bg-secondary"><?=$extCounts['completed']?> Completed</span><?php endif;?>
      </div>
    </div>
    <div class="card-body">
      <?php foreach($userExtensions as $ext):
        $sc = in_array($ext['status'],['approved','completed'])?'approved':$ext['status'];
      ?>
        <div class="request-item <?=$sc?>">
          <div class="row align-items-center">
            <div class="col-md-2 mb-2 mb-md-0">
              <?php
                $extIcon = ['pending'=>'clock-history text-warning','approved'=>'check-circle-fill text-success','rejected'=>'x-circle-fill text-danger','completed'=>'check2-circle text-info'];
                $ic = $extIcon[$ext['status']] ?? 'info-circle text-muted';
              ?>
              <i class="bi bi-<?=$ic?> fs-3"></i>
            </div>
            <div class="col-md-5 mb-2 mb-md-0">
              <div class="d-flex align-items-center gap-2 mb-1">
                <span class="room-number-badge" style="font-size:.75rem;padding:.2rem .7rem;"><?=htmlspecialchars($ext['room_number']??'N/A')?></span>
                <span class="req-badge req-badge-<?=$sc?>"><?=ucfirst($ext['status'])?></span>
              </div>
              <small class="text-muted d-block">
                Booking #<?=$ext['booking_id']?> &nbsp;·&nbsp;
                <?=date('M d, Y',strtotime($ext['original_check_out']))?> → <?=date('M d, Y',strtotime($ext['new_check_out']))?>
              </small>
              <?php if($ext['reason']):?>
                <small class="text-muted"><i class="bi bi-chat me-1"></i><?=htmlspecialchars(mb_strimwidth($ext['reason'],0,60,'…'))?></small>
              <?php endif;?>
            </div>
            <div class="col-md-3 mb-2 mb-md-0 text-md-center">
              <span class="badge bg-info me-1">+<?=$ext['days_extended']?> nights</span>
              <span class="fw-bold text-primary">₱<?=number_format($ext['additional_cost'],2)?></span>
            </div>
            <div class="col-md-2 text-md-end">
              <small class="text-muted d-block"><?=date('M d, Y',strtotime($ext['created_at']))?></small>
              <?php if($ext['status']==='pending'):?>
                <small class="text-warning fw-bold"><i class="bi bi-clock me-1"></i>Awaiting approval</small>
              <?php elseif($ext['status']==='approved'):?>
                <small class="text-success fw-bold"><i class="bi bi-check me-1"></i>Approved</small>
              <?php elseif($ext['status']==='rejected'):?>
                <small class="text-danger fw-bold"><i class="bi bi-x me-1"></i>Rejected</small>
              <?php endif;?>
            </div>
          </div>
          <?php if($ext['status']==='pending'):?>
            <div class="mt-2 p-2 rounded" style="background:rgba(243,156,18,.08);border:1px dashed #f39c12;">
              <small class="text-muted"><i class="bi bi-info-circle me-1 text-warning"></i>Your request to extend your stay by <strong><?=$ext['days_extended']?> night<?=$ext['days_extended']>1?'s':''?></strong> until <strong><?=date('M d, Y',strtotime($ext['new_check_out']))?></strong> is pending admin review.</small>
            </div>
          <?php elseif($ext['status']==='approved'):?>
            <div class="mt-2 p-2 rounded" style="background:rgba(39,174,96,.08);border:1px dashed #27ae60;">
              <small class="text-muted"><i class="bi bi-check-circle me-1 text-success"></i>Stay extended to <strong><?=date('M d, Y',strtotime($ext['new_check_out']))?></strong>. Additional charge of <strong>₱<?=number_format($ext['additional_cost'],2)?></strong> has been added to your booking.</small>
            </div>
          <?php elseif($ext['status']==='rejected'):?>
            <div class="mt-2 p-2 rounded" style="background:rgba(231,76,60,.08);border:1px dashed #e74c3c;">
              <small class="text-muted"><i class="bi bi-x-circle me-1 text-danger"></i>Extension request was not approved. Please contact the front desk for more information.</small>
            </div>
          <?php endif;?>
        </div>
      <?php endforeach;?>
    </div>
  </div>
  <?php endif;?>

  <!-- ════════════════════════════════════════════════════════════
       ROOM CHANGE REQUESTS
  ════════════════════════════════════════════════════════════ -->
  <?php if(!empty($userRoomChanges)):?>
  <div id="room-changes-section" class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-arrow-left-right me-2"></i>My Room Change Requests</h5>
      <div>
        <?php
          $rcCounts = array_count_values(array_column($userRoomChanges,'status'));
          if(!empty($rcCounts['pending'])):   ?><span class="badge bg-warning me-1"><?=$rcCounts['pending']?> Pending</span><?php endif;?>
        <?php if(!empty($rcCounts['completed'])):?><span class="badge bg-success me-1"><?=$rcCounts['completed']?> Approved</span><?php endif;?>
        <?php if(!empty($rcCounts['rejected'])):  ?><span class="badge bg-danger"><?=$rcCounts['rejected']?> Rejected</span><?php endif;?>
      </div>
    </div>
    <div class="card-body">
      <?php foreach($userRoomChanges as $rc):
        $sc = $rc['status']==='completed'?'completed':$rc['status'];
      ?>
        <div class="request-item <?=$sc?>">
          <div class="row align-items-center">
            <div class="col-md-2 mb-2 mb-md-0">
              <?php
                $rcIcon = ['pending'=>'clock-history text-warning','completed'=>'house-check-fill text-success','rejected'=>'x-circle-fill text-danger'];
                $ic = $rcIcon[$rc['status']] ?? 'arrow-left-right text-muted';
              ?>
              <i class="bi bi-<?=$ic?> fs-3"></i>
            </div>
            <div class="col-md-5 mb-2 mb-md-0">
              <div class="d-flex align-items-center gap-2 flex-wrap mb-1">
                <span class="badge bg-secondary"><?=htmlspecialchars($rc['current_room_number'])?></span>
                <i class="bi bi-arrow-right text-primary"></i>
                <span class="room-number-badge" style="font-size:.75rem;padding:.2rem .7rem;"><?=htmlspecialchars($rc['requested_room_number'])?></span>
                <span class="req-badge req-badge-<?=$sc?>"><?=$rc['status']==='completed'?'Approved':ucfirst($rc['status'])?></span>
              </div>
              <small class="text-muted d-block"><?=ucfirst($rc['current_room_type'])?> → <?=ucfirst($rc['requested_room_type'])?></small>
              <small class="text-muted d-block">Booking #<?=$rc['booking_id']?> &nbsp;·&nbsp; <?=date('M d',strtotime($rc['check_in']))?> – <?=date('M d, Y',strtotime($rc['check_out']))?></small>
              <?php if($rc['reason']):?>
                <small class="text-muted"><i class="bi bi-chat me-1"></i><?=htmlspecialchars(mb_strimwidth($rc['reason'],0,60,'…'))?></small>
              <?php endif;?>
            </div>
            <div class="col-md-3 mb-2 mb-md-0 text-md-center">
              <?php if($rc['admin_notes']):?>
                <small class="d-block text-muted"><i class="bi bi-person-fill me-1"></i>Admin: <?=htmlspecialchars(mb_strimwidth($rc['admin_notes'],0,50,'…'))?></small>
              <?php endif;?>
            </div>
            <div class="col-md-2 text-md-end">
              <small class="text-muted d-block"><?=date('M d, Y',strtotime($rc['created_at']))?></small>
              <?php if($rc['status']==='pending'):?>
                <small class="text-warning fw-bold"><i class="bi bi-clock me-1"></i>Awaiting approval</small>
              <?php elseif($rc['status']==='completed'):?>
                <small class="text-success fw-bold"><i class="bi bi-check me-1"></i>Change Approved</small>
              <?php elseif($rc['status']==='rejected'):?>
                <small class="text-danger fw-bold"><i class="bi bi-x me-1"></i>Rejected</small>
              <?php endif;?>
            </div>
          </div>
          <?php if($rc['status']==='pending'):?>
            <div class="mt-2 p-2 rounded" style="background:rgba(243,156,18,.08);border:1px dashed #f39c12;">
              <small class="text-muted"><i class="bi bi-info-circle me-1 text-warning"></i>Your request to move from Room <strong><?=htmlspecialchars($rc['current_room_number'])?></strong> to Room <strong><?=htmlspecialchars($rc['requested_room_number'])?></strong> is pending admin approval. Your current room assignment has not changed.</small>
            </div>
          <?php elseif($rc['status']==='completed'):?>
            <div class="mt-2 p-2 rounded" style="background:rgba(39,174,96,.08);border:1px dashed #27ae60;">
              <small class="text-muted"><i class="bi bi-check-circle me-1 text-success"></i>Room change approved! You have been moved to Room <strong><?=htmlspecialchars($rc['requested_room_number'])?></strong> (<?=ucfirst($rc['requested_room_type'])?>). Please proceed to your new room.</small>
            </div>
          <?php elseif($rc['status']==='rejected'):?>
            <div class="mt-2 p-2 rounded" style="background:rgba(231,76,60,.08);border:1px dashed #e74c3c;">
              <small class="text-muted"><i class="bi bi-x-circle me-1 text-danger"></i>Room change request was not approved. You will remain in Room <strong><?=htmlspecialchars($rc['current_room_number'])?></strong>. Please contact the front desk for more information.</small>
            </div>
          <?php endif;?>
        </div>
      <?php endforeach;?>
    </div>
  </div>
  <?php endif;?>

  <!-- ── Action buttons ── -->
  <div id="actions" class="row mt-5">
    <div class="col-12 text-center">
      <a href="dashboard.php" class="btn btn-outline-light btn-lg px-5 me-3">
        <i class="bi bi-arrow-left me-2"></i>Back to Dashboard
      </a>
      <a href="rooms.php" class="btn btn-primary btn-lg px-5">
        <i class="bi bi-door-open me-2"></i>Book Another Room
      </a>
      <?php if($hasActiveBooking):?>
        <a href="foods.php" class="btn btn-food btn-lg px-5 mt-3 mt-md-0 ms-md-3">
          <i class="bi bi-egg-fried me-2"></i>Order Food
        </a>
      <?php endif;?>
    </div>
  </div>

  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i>
    by <strong>Klyde M Castro</strong> · <?=date('Y')?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<!-- ── Cancel Modal ── -->
<div class="modal fade" id="cancelModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-warning text-white">
        <h5 class="modal-title"><i class="bi bi-exclamation-triangle-fill me-2"></i>Confirm Cancellation</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <p>Cancel your booking for <strong id="cancelRoomName"></strong>?</p>
        <div class="alert alert-warning"><i class="bi bi-info-circle-fill me-2"></i><strong>Note:</strong><ul class="mb-0 mt-2"><li>Cancellations may be subject to fees</li><li>This action cannot be undone</li><li>Payments will be refunded per policy</li></ul></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-circle me-2"></i>Keep Booking</button>
        <a href="#" id="confirmCancelBtn" class="btn btn-warning"><i class="bi bi-check-circle me-2"></i>Yes, Cancel</a>
      </div>
    </div>
  </div>
</div>

<!-- ── Delete Modal ── -->
<div class="modal fade" id="deleteModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-danger text-white">
        <h5 class="modal-title"><i class="bi bi-exclamation-triangle-fill me-2"></i>Confirm Delete</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <p>Permanently delete cancelled booking for <strong id="deleteRoomName"></strong>?</p>
        <div class="alert alert-danger"><i class="bi bi-exclamation-triangle-fill me-2"></i>This action cannot be undone.</div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep</button>
        <a href="#" id="confirmDeleteBtn" class="btn btn-danger"><i class="bi bi-trash me-2"></i>Delete</a>
      </div>
    </div>
  </div>
</div>

<!-- ── Review Modal ── -->
<div class="modal fade" id="reviewModal" tabindex="-1">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-primary text-white">
        <h5 class="modal-title"><i class="bi bi-star-fill me-2"></i>Leave a Review</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <form method="POST" action="my-bookings.php">
        <div class="modal-body">
          <input type="hidden" name="booking_id" id="review_booking_id">
          <p>How was your stay at <strong id="reviewRoomName"></strong>?</p>
          <div class="row">
            <div class="col-md-6 mb-3">
              <label class="form-label fw-bold">Overall Rating</label>
              <div class="rating-stars mb-2">
                <?php for($s=1;$s<=5;$s++):?><i class="bi bi-star-fill fs-3 text-warning star-rating" onclick="setRating(<?=$s?>)"></i><?php endfor;?>
              </div>
              <input type="hidden" name="rating" id="rating_value" value="5">
            </div>
            <div class="col-md-6 mb-3">
              <label class="form-label fw-bold">Review Title</label>
              <input type="text" class="form-control" name="review_title" placeholder="Summarize your experience">
            </div>
          </div>
          <div class="row">
            <?php foreach(['cleanliness'=>'Cleanliness','service'=>'Service','value'=>'Value for Money','location'=>'Location','comfort'=>'Comfort','amenities'=>'Amenities'] as $f=>$l):?>
            <div class="col-md-4 mb-3">
              <label class="form-label"><?=$l?></label>
              <select class="form-select" name="<?=$f?>" required>
                <option value="5">5 – Excellent</option><option value="4">4 – Good</option>
                <option value="3">3 – Average</option><option value="2">2 – Poor</option>
                <option value="1">1 – Terrible</option>
              </select>
            </div>
            <?php endforeach;?>
          </div>
          <div class="mb-3">
            <label class="form-label fw-bold">Your Review</label>
            <textarea name="review_comment" class="form-control" rows="3" placeholder="Tell us about your experience…" required></textarea>
          </div>
          <div class="row">
            <div class="col-md-6 mb-3"><label class="form-label">Pros</label><textarea class="form-control" name="pros" rows="2" placeholder="e.g., Friendly staff…"></textarea></div>
            <div class="col-md-6 mb-3"><label class="form-label">Cons</label><textarea class="form-control" name="cons" rows="2" placeholder="e.g., Slow wifi…"></textarea></div>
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

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// ── Movable quick-nav ─────────────────────────────────────────────
const qn=document.getElementById('quickNav');
let dragging=false,sx,sy,il,it;
if(qn){
    qn.addEventListener('mousedown',e=>{
        if(e.target===qn||e.target.classList.contains('quick-nav')){
            dragging=true;qn.classList.add('dragging');sx=e.clientX;sy=e.clientY;
            const r=qn.getBoundingClientRect();il=r.left;it=r.top;e.preventDefault();
        }
    });
    document.addEventListener('mousemove',e=>{
        if(!dragging)return;
        const vw=window.innerWidth,vh=window.innerHeight,r=qn.getBoundingClientRect();
        qn.style.position='fixed';
        qn.style.left=Math.max(10,Math.min(vw-r.width-10,il+e.clientX-sx))+'px';
        qn.style.top=Math.max(10,Math.min(vh-r.height-10,it+e.clientY-sy))+'px';
        e.preventDefault();
    });
    document.addEventListener('mouseup',()=>{dragging=false;qn.classList.remove('dragging');});
    qn.addEventListener('dblclick',()=>{qn.style.position='';qn.style.left='';qn.style.top='';});
    qn.querySelectorAll('.quick-nav-item').forEach(a=>{
        a.addEventListener('click',e=>{
            const t=document.querySelector(a.getAttribute('href'));
            if(t){e.preventDefault();t.scrollIntoView({behavior:'smooth'});}
        });
    });
}

// ── Filters ───────────────────────────────────────────────────────
function applyFilters(){
    const search=document.getElementById('searchInput').value.toLowerCase();
    const status=document.getElementById('statusFilter').value.toLowerCase();
    // Table view
    const tbl=document.getElementById('bookingsTable');
    if(tbl){
        tbl.querySelectorAll('tbody tr').forEach(row=>{
            let show=true;
            if(search&&!row.textContent.toLowerCase().includes(search))show=false;
            if(show&&status&&!row.cells[9]?.textContent.toLowerCase().includes(status))show=false;
            row.style.display=show?'':'none';
        });
    }
    // Card view
    document.querySelectorAll('.booking-card').forEach(card=>{
        let show=true;
        if(search&&!card.textContent.toLowerCase().includes(search))show=false;
        if(show&&status&&!card.classList.contains(status))show=false;
        card.style.display=show?'':'none';
    });
}
document.getElementById('searchInput')?.addEventListener('keyup',applyFilters);
document.getElementById('statusFilter')?.addEventListener('change',applyFilters);

// ── Modals ────────────────────────────────────────────────────────
function openCancelModal(id,room){
    document.getElementById('cancelRoomName').textContent=room;
    document.getElementById('confirmCancelBtn').href='?cancel_booking='+id;
    new bootstrap.Modal(document.getElementById('cancelModal')).show();
}
function openDeleteModal(id,room){
    document.getElementById('deleteRoomName').textContent=room;
    document.getElementById('confirmDeleteBtn').href='?delete_booking='+id;
    new bootstrap.Modal(document.getElementById('deleteModal')).show();
}
function openReviewModal(id,room){
    document.getElementById('review_booking_id').value=id;
    document.getElementById('reviewRoomName').textContent=room;
    document.getElementById('rating_value').value=5;
    document.querySelectorAll('.star-rating').forEach(s=>{s.classList.remove('bi-star');s.classList.add('bi-star-fill');});
    new bootstrap.Modal(document.getElementById('reviewModal')).show();
}
function setRating(r){
    document.getElementById('rating_value').value=r;
    document.querySelectorAll('.star-rating').forEach((s,i)=>{
        if(i<r){s.classList.remove('bi-star');s.classList.add('bi-star-fill');}
        else{s.classList.remove('bi-star-fill');s.classList.add('bi-star');}
    });
}

// ── Auto-dismiss alerts ───────────────────────────────────────────
setTimeout(()=>document.querySelectorAll('.alert').forEach(a=>bootstrap.Alert.getOrCreateInstance(a).close()),5000);
</script>
</body>
</html>