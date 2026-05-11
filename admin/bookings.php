<?php
require_once '../config.php';
require_once 'functions.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../login.php");
    exit;
}

$hour = date('H');
if ($hour < 12)      $greeting = "Good Morning";
elseif ($hour < 17)  $greeting = "Good Afternoon";
else                 $greeting = "Good Evening";

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$admin = $stmt->fetch();

$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$_SESSION['user_id']]);
$notificationCount = $notifStmt->fetchColumn();

$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$_SESSION['user_id']]);
$unreadCount = $unreadStmt->fetchColumn();

// ── Safe timeAgo helper (in case admin/functions.php omits it) ────
if (!function_exists('timeAgo')) {
    function timeAgo($datetime) {
        $diff = time() - strtotime($datetime);
        if ($diff < 60)    return $diff . 's ago';
        if ($diff < 3600)  return floor($diff/60)   . 'm ago';
        if ($diff < 86400) return floor($diff/3600)  . 'h ago';
        if ($diff < 604800)return floor($diff/86400) . 'd ago';
        return date('M d, Y', strtotime($datetime));
    }
}

// ── Reusable: insert a notification row correctly ─────────────────
// Columns: user_id, type, title, message, link
// This helper exists solely to avoid repeating the INSERT and
// to guarantee column count always matches value count.
function insertNotif(PDO $pdo, int $userId, string $type, string $title, string $message, string $link = 'my-bookings.php'): void {
    $pdo->prepare("
        INSERT INTO notifications (user_id, type, title, message, link)
        VALUES (?, ?, ?, ?, ?)
    ")->execute([$userId, $type, $title, $message, $link]);
}

// ══════════════════════════════════════════════════════════════════
// POST handlers
// ══════════════════════════════════════════════════════════════════

// ── Update booking status ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_status'])) {
    $booking_id = (int)$_POST['booking_id'];
    $new_status = $_POST['status'];
    $allowed    = ['pending','confirmed','checked_in','checked_out','cancelled','no_show'];
    if (!in_array($new_status, $allowed)) {
        $_SESSION['booking_flash'] = ['type'=>'danger','message'=>'Invalid status value.'];
        header("Location: bookings.php"); exit;
    }
    try {
        $pdo->beginTransaction();
        $cur = $pdo->prepare("SELECT status, user_id, room_id FROM bookings WHERE id = ?");
        $cur->execute([$booking_id]);
        $current = $cur->fetch();
        if ($current) {
            $pdo->prepare("UPDATE bookings SET status = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$new_status, $booking_id]);
            $pdo->prepare("INSERT INTO booking_history (booking_id, user_id, action, old_value, new_value, notes) VALUES (?,?,?,?,?,'Status updated by admin')")
                ->execute([$booking_id, $_SESSION['user_id'], $new_status, $current['status'], $new_status]);

            // Sync room status
            if ($new_status === 'checked_in')
                $pdo->prepare("UPDATE rooms SET status='occupied'  WHERE id=?")->execute([$current['room_id']]);
            elseif ($new_status === 'checked_out')
                $pdo->prepare("UPDATE rooms SET status='cleaning'  WHERE id=?")->execute([$current['room_id']]);
            elseif (in_array($new_status, ['cancelled','no_show']))
                $pdo->prepare("UPDATE rooms SET status='available' WHERE id=?")->execute([$current['room_id']]);

            insertNotif($pdo, $current['user_id'], 'booking', 'Booking Updated',
                "Your booking #$booking_id status has been updated to " . ucfirst(str_replace('_',' ',$new_status)) . ".");
        }
        $pdo->commit();
        $_SESSION['booking_flash'] = ['type'=>'success','message'=>"Booking #$booking_id updated to " . ucfirst($new_status)];
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['booking_flash'] = ['type'=>'danger','message'=>"Failed: ".$e->getMessage()];
    }
    header("Location: bookings.php"); exit;
}

// ── Update payment status ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_payment'])) {
    $booking_id     = (int)$_POST['booking_id'];
    $payment_status = $_POST['payment_status'];
    $allowed        = ['pending','paid','partial','refunded','failed'];
    if (!in_array($payment_status, $allowed)) {
        $_SESSION['booking_flash'] = ['type'=>'danger','message'=>'Invalid payment status.'];
        header("Location: bookings.php"); exit;
    }
    try {
        $pdo->beginTransaction();
        $chk = $pdo->prepare("SELECT id FROM payments WHERE booking_id = ?");
        $chk->execute([$booking_id]);
        if ($chk->fetch()) {
            $pdo->prepare("UPDATE payments SET payment_status=?, paid_at=NOW() WHERE booking_id=?")
                ->execute([$payment_status, $booking_id]);
        } else {
            $bkStmt = $pdo->prepare("SELECT total_price, user_id FROM bookings WHERE id = ?");
            $bkStmt->execute([$booking_id]);
            $bk = $bkStmt->fetch();
            if ($bk) {
                $pdo->prepare("INSERT INTO payments (booking_id,user_id,amount,payment_method,payment_status,paid_at) VALUES (?,?,?,'cash',?,NOW())")
                    ->execute([$booking_id, $bk['user_id'], $bk['total_price'], $payment_status]);
            }
        }
        // Notify the guest — get their user_id from bookings
        $uidStmt = $pdo->prepare("SELECT user_id FROM bookings WHERE id = ?");
        $uidStmt->execute([$booking_id]);
        $uid = (int)$uidStmt->fetchColumn();
        if ($uid) {
            insertNotif($pdo, $uid, 'payment', 'Payment Updated',
                "Your payment for booking #$booking_id is now " . ucfirst($payment_status) . ".");
        }
        $pdo->commit();
        $_SESSION['booking_flash'] = ['type'=>'success','message'=>"Payment updated for booking #$booking_id"];
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['booking_flash'] = ['type'=>'danger','message'=>"Failed: ".$e->getMessage()];
    }
    header("Location: bookings.php"); exit;
}

// ── Handle stay extension: approve / reject ───────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['handle_extension'])) {
    $extension_id = (int)$_POST['extension_id'];
    $action       = $_POST['extension_action']; // 'approve' or 'reject'
    $admin_notes  = trim($_POST['admin_notes'] ?? '');

    try {
        $pdo->beginTransaction();

        $extStmt = $pdo->prepare("
            SELECT se.*,
                   b.user_id, b.room_id, b.id AS booking_id,
                   u.full_name, r.room_number, r.price_per_night
            FROM   stay_extensions se
            JOIN   bookings b ON se.booking_id = b.id
            JOIN   users    u ON b.user_id     = u.id
            JOIN   rooms    r ON b.room_id     = r.id
            WHERE  se.id = ?
        ");
        $extStmt->execute([$extension_id]);
        $extension = $extStmt->fetch();
        if (!$extension) throw new Exception("Extension #$extension_id not found.");

        if ($action === 'approve') {
            // Mark extension approved
            $pdo->prepare("UPDATE stay_extensions SET status='approved', approved_by=?, approved_at=NOW() WHERE id=?")
                ->execute([$_SESSION['user_id'], $extension_id]);

            // Update booking check_out and total_price
            $pdo->prepare("UPDATE bookings SET check_out=?, total_price=total_price+?, updated_at=NOW() WHERE id=?")
                ->execute([$extension['new_check_out'], $extension['additional_cost'], $extension['booking_id']]);

            // Log history
            $pdo->prepare("INSERT INTO booking_history (booking_id,user_id,action,old_value,new_value,notes) VALUES (?,?,'extended',?,?,'Stay extended by admin')")
                ->execute([$extension['booking_id'], $_SESSION['user_id'], $extension['original_check_out'], $extension['new_check_out']]);

            // Fill room_availability for the extended nights
            $cur = new DateTime($extension['original_check_out']);
            $end = new DateTime($extension['new_check_out']);
            $ins = $pdo->prepare("
                INSERT INTO room_availability (room_id, date, is_available, booking_id, status)
                VALUES (?, ?, 0, ?, 'booked')
                ON DUPLICATE KEY UPDATE is_available=0, booking_id=?, status='booked'
            ");
            while ($cur < $end) {
                $ds = $cur->format('Y-m-d');
                $ins->execute([$extension['room_id'], $ds, $extension['booking_id'], $extension['booking_id']]);
                $cur->modify('+1 day');
            }

            $notifTitle = 'Stay Extension Approved';
            $notifMsg   = "Your stay extension to " . date('M d, Y', strtotime($extension['new_check_out'])) . " has been APPROVED! Additional cost: ₱" . number_format($extension['additional_cost'], 2) . ".";

        } else {
            // Reject
            $pdo->prepare("UPDATE stay_extensions SET status='rejected', approved_by=?, approved_at=NOW() WHERE id=?")
                ->execute([$_SESSION['user_id'], $extension_id]);

            $notifTitle = 'Stay Extension Rejected';
            $notifMsg   = "Your stay extension request was REJECTED." . ($admin_notes ? " Reason: $admin_notes" : " Please contact the front desk.");
        }

        // ── THE FIX: use insertNotif() — 5 columns, 5 values ─────────
        insertNotif($pdo, $extension['user_id'], 'booking', $notifTitle, $notifMsg);

        $pdo->commit();
        $_SESSION['booking_flash'] = ['type'=>'success','message'=>"Extension #$extension_id " . ($action === 'approve' ? 'approved' : 'rejected') . " successfully."];

    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['booking_flash'] = ['type'=>'danger','message'=>"Failed: " . $e->getMessage()];
    }
    header("Location: bookings.php"); exit;
}

// ── Delete extension ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_extension'])) {
    $extension_id = (int)$_POST['extension_id'];
    try {
        $pdo->beginTransaction();
        $extStmt = $pdo->prepare("SELECT se.*, b.user_id FROM stay_extensions se JOIN bookings b ON se.booking_id=b.id WHERE se.id=?");
        $extStmt->execute([$extension_id]);
        $ext = $extStmt->fetch();
        $pdo->prepare("DELETE FROM stay_extensions WHERE id=?")->execute([$extension_id]);
        if ($ext && $ext['status'] === 'pending') {
            insertNotif($pdo, $ext['user_id'], 'booking', 'Extension Request Removed',
                'Your stay extension request has been removed by admin.');
        }
        $pdo->commit();
        $_SESSION['booking_flash'] = ['type'=>'success','message'=>"Extension #$extension_id deleted."];
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['booking_flash'] = ['type'=>'danger','message'=>"Delete failed: ".$e->getMessage()];
    }
    header("Location: bookings.php"); exit;
}

// ── Handle room change request: approve / reject ──────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['handle_room_change'])) {
    $change_id   = (int)$_POST['change_id'];
    $action      = $_POST['room_change_action'];
    $admin_notes = trim($_POST['admin_notes'] ?? '');
    try {
        $pdo->beginTransaction();
        $chgStmt = $pdo->prepare("
            SELECT rcr.*,
                   b.user_id, b.check_out, b.id AS booking_id,
                   r_new.room_number     AS new_room_number,
                   r_new.price_per_night AS new_price,
                   r_new.status          AS new_room_status,
                   u.full_name
            FROM   room_change_requests rcr
            JOIN   bookings b   ON rcr.booking_id        = b.id
            JOIN   rooms    r_new ON rcr.requested_room_id = r_new.id
            JOIN   users    u   ON b.user_id              = u.id
            WHERE  rcr.id = ?
        ");
        $chgStmt->execute([$change_id]);
        $chg = $chgStmt->fetch();
        if (!$chg) throw new Exception("Room change request #$change_id not found.");

        if ($action === 'approve') {
            if ($chg['new_room_status'] !== 'available')
                throw new Exception("Room {$chg['new_room_number']} is no longer available.");

            $today           = date('Y-m-d');
            $remainingNights = max(1, (int)(new DateTime($chg['check_out']))->diff(new DateTime($today))->days);
            $newTotal        = $remainingNights * (float)$chg['new_price'];

            $pdo->prepare("UPDATE bookings SET room_id=?, total_price=?, updated_at=NOW() WHERE id=?")
                ->execute([$chg['requested_room_id'], $newTotal, $chg['booking_id']]);
            $pdo->prepare("UPDATE rooms SET status='available' WHERE id=?")->execute([$chg['current_room_id']]);
            $pdo->prepare("UPDATE rooms SET status='occupied'  WHERE id=?")->execute([$chg['requested_room_id']]);
            $pdo->prepare("INSERT INTO booking_history (booking_id,user_id,action,old_value,new_value,notes) VALUES (?,?,'room_changed',?,?,'Room change approved by admin')")
                ->execute([$chg['booking_id'], $_SESSION['user_id'], $chg['current_room_id'], $chg['requested_room_id']]);
            $pdo->prepare("UPDATE room_change_requests SET status='completed', processed_by=?, processed_at=NOW(), admin_notes=? WHERE id=?")
                ->execute([$_SESSION['user_id'], $admin_notes, $change_id]);

            $notifTitle = 'Room Change Approved';
            $notifMsg   = "Your room change to Room {$chg['new_room_number']} has been APPROVED. Please proceed to your new room.";

        } else {
            $pdo->prepare("UPDATE room_change_requests SET status='rejected', processed_by=?, processed_at=NOW(), admin_notes=? WHERE id=?")
                ->execute([$_SESSION['user_id'], $admin_notes, $change_id]);

            $notifTitle = 'Room Change Rejected';
            $notifMsg   = "Your room change request was REJECTED." . ($admin_notes ? " Reason: $admin_notes" : " Please contact the front desk.");
        }

        // ── THE FIX: 5 columns, 5 values ─────────────────────────────
        insertNotif($pdo, $chg['user_id'], 'booking', $notifTitle, $notifMsg);

        $pdo->commit();
        $_SESSION['booking_flash'] = ['type'=>'success','message'=>"Room change #$change_id {$action}d successfully."];
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['booking_flash'] = ['type'=>'danger','message'=>"Failed: ".$e->getMessage()];
    }
    header("Location: bookings.php"); exit;
}

// ── Delete room change request ────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_room_change'])) {
    $change_id = (int)$_POST['change_id'];
    try {
        $pdo->beginTransaction();
        $cStmt = $pdo->prepare("SELECT rcr.*, b.user_id FROM room_change_requests rcr JOIN bookings b ON rcr.booking_id=b.id WHERE rcr.id=?");
        $cStmt->execute([$change_id]);
        $chg = $cStmt->fetch();
        $pdo->prepare("DELETE FROM room_change_requests WHERE id=?")->execute([$change_id]);
        if ($chg && $chg['status'] === 'pending') {
            insertNotif($pdo, $chg['user_id'], 'booking', 'Room Change Removed',
                'Your room change request has been removed by admin.');
        }
        $pdo->commit();
        $_SESSION['booking_flash'] = ['type'=>'success','message'=>"Room change #$change_id deleted."];
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['booking_flash'] = ['type'=>'danger','message'=>"Delete failed: ".$e->getMessage()];
    }
    header("Location: bookings.php"); exit;
}

// ── Delete booking ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_booking'])) {
    $booking_id = (int)$_POST['booking_id'];
    try {
        $pdo->beginTransaction();
        foreach ([
            "DELETE rr FROM review_reports rr JOIN reviews r ON rr.review_id=r.id WHERE r.booking_id=?",
            "DELETE rv FROM review_votes rv JOIN reviews r ON rv.review_id=r.id WHERE r.booking_id=?",
            "DELETE FROM reviews WHERE booking_id=?",
            "DELETE FROM food_orders WHERE booking_id=?",
            "DELETE FROM payments WHERE booking_id=?",
            "DELETE FROM room_change_requests WHERE booking_id=?",
            "DELETE FROM stay_extensions WHERE booking_id=?",
            "DELETE FROM booking_history WHERE booking_id=?",
            "DELETE FROM messages WHERE booking_id=?",
            "DELETE FROM room_availability WHERE booking_id=?",
            "DELETE FROM bookings WHERE id=?",
        ] as $sql) { $pdo->prepare($sql)->execute([$booking_id]); }
        $pdo->commit();
        $_SESSION['booking_flash'] = ['type'=>'success','message'=>"Booking #$booking_id and all related records deleted."];
    } catch (PDOException $e) {
        $pdo->rollBack();
        $_SESSION['booking_flash'] = ['type'=>'danger','message'=>"Delete failed: ".$e->getMessage()];
    }
    header("Location: bookings.php"); exit;
}

// ── Check-in action ───────────────────────────────────────────────
if (isset($_GET['action']) && $_GET['action'] === 'checkin' && isset($_GET['id'])) {
    $booking_id = (int)$_GET['id'];
    try {
        $pdo->beginTransaction();
        $bkStmt = $pdo->prepare("SELECT user_id, room_id FROM bookings WHERE id=? AND status='confirmed'");
        $bkStmt->execute([$booking_id]);
        $bk = $bkStmt->fetch();
        if ($bk) {
            $pdo->prepare("UPDATE bookings SET status='checked_in', checked_in_at=NOW() WHERE id=?")->execute([$booking_id]);
            $pdo->prepare("UPDATE rooms SET status='occupied' WHERE id=?")->execute([$bk['room_id']]);
            $pdo->prepare("INSERT INTO booking_history (booking_id,user_id,action,notes) VALUES (?,?,'checked_in','Guest checked in')")
                ->execute([$booking_id, $_SESSION['user_id']]);
            insertNotif($pdo, $bk['user_id'], 'check_in', 'Check-in Successful',
                'You have been checked in successfully. Enjoy your stay!', 'dashboard.php');
            $pdo->commit();
            $_SESSION['booking_flash'] = ['type'=>'success','message'=>"Guest checked in for booking #$booking_id"];
        } else {
            $_SESSION['booking_flash'] = ['type'=>'danger','message'=>"Check-in failed — booking not confirmed."];
        }
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['booking_flash'] = ['type'=>'danger','message'=>"Error: ".$e->getMessage()];
    }
    header("Location: bookings.php"); exit;
}

// ── Check-out action ──────────────────────────────────────────────
if (isset($_GET['action']) && $_GET['action'] === 'checkout' && isset($_GET['id'])) {
    $booking_id = (int)$_GET['id'];
    try {
        $pdo->beginTransaction();
        $bkStmt = $pdo->prepare("SELECT user_id, room_id FROM bookings WHERE id=? AND status='checked_in'");
        $bkStmt->execute([$booking_id]);
        $bk = $bkStmt->fetch();
        if ($bk) {
            $pdo->prepare("UPDATE bookings SET status='checked_out', checked_out_at=NOW() WHERE id=?")->execute([$booking_id]);
            // After cleaning, room returns to available
            $pdo->prepare("UPDATE rooms SET status='available', last_cleaned=CURDATE() WHERE id=?")->execute([$bk['room_id']]);
            $pdo->prepare("INSERT INTO booking_history (booking_id,user_id,action,notes) VALUES (?,?,'checked_out','Guest checked out')")
                ->execute([$booking_id, $_SESSION['user_id']]);
            insertNotif($pdo, $bk['user_id'], 'check_out', 'Check-out Successful',
                'Thank you for staying with us! We hope to see you again. Please leave us a review.', 'reviews.php');
            $pdo->commit();
            $_SESSION['booking_flash'] = ['type'=>'success','message'=>"Guest checked out for booking #$booking_id"];
        } else {
            $_SESSION['booking_flash'] = ['type'=>'danger','message'=>"Check-out failed — guest not checked in."];
        }
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['booking_flash'] = ['type'=>'danger','message'=>"Error: ".$e->getMessage()];
    }
    header("Location: bookings.php"); exit;
}

$users = getUsersForDropdown($pdo);
$rooms = getRoomsForDropdown($pdo);

// ── AJAX availability check ───────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'check_availability') {
    header('Content-Type: application/json');
    $room_id    = (int)($_GET['room_id']  ?? 0);
    $check_in   = $_GET['check_in']  ?? '';
    $check_out  = $_GET['check_out'] ?? '';
    $exclude_id = (int)($_GET['exclude_id'] ?? 0);
    if (!$room_id || !$check_in || !$check_out) {
        echo json_encode(['available'=>false,'message'=>'Missing parameters']); exit;
    }
    $available = checkRoomAvailability($pdo, $room_id, $check_in, $check_out, $exclude_id);
    $rStmt = $pdo->prepare("SELECT room_number, room_type, price_per_night, capacity FROM rooms WHERE id=?");
    $rStmt->execute([$room_id]);
    echo json_encode(['available'=>$available,'room'=>$rStmt->fetch(),'message'=>$available?'Available':'Not available']);
    exit;
}

// ══════════════════════════════════════════════════════════════════
// Data queries
// ══════════════════════════════════════════════════════════════════

$extensionsStmt = $pdo->prepare("
    SELECT se.*,
           b.user_id, b.id AS booking_id,
           u.full_name AS guest_name,
           r.room_number, r.room_type,
           a.full_name AS approved_by_name
    FROM   stay_extensions se
    JOIN   bookings b ON se.booking_id = b.id
    JOIN   users    u ON b.user_id     = u.id
    JOIN   rooms    r ON b.room_id     = r.id
    LEFT   JOIN users a ON se.approved_by = a.id
    ORDER  BY FIELD(se.status,'pending','approved','rejected','completed'), se.created_at DESC
");
$extensionsStmt->execute();
$extensions = $extensionsStmt->fetchAll();

$roomChangesStmt = $pdo->prepare("
    SELECT rcr.*,
           u.full_name        AS guest_name,
           u.email            AS guest_email,
           r_cur.room_number  AS current_room_number,
           r_cur.room_type    AS current_room_type,
           r_req.room_number  AS requested_room_number,
           r_req.room_type    AS requested_room_type,
           r_req.price_per_night AS requested_price,
           r_req.status       AS requested_room_status,
           a.full_name        AS processed_by_name,
           b.check_in, b.check_out, b.id AS booking_id
    FROM   room_change_requests rcr
    JOIN   bookings b    ON rcr.booking_id        = b.id
    JOIN   users    u    ON rcr.user_id           = u.id
    JOIN   rooms r_cur   ON rcr.current_room_id   = r_cur.id
    JOIN   rooms r_req   ON rcr.requested_room_id = r_req.id
    LEFT   JOIN users a  ON rcr.processed_by      = a.id
    ORDER  BY FIELD(rcr.status,'pending','approved','completed','rejected'), rcr.created_at DESC
");
$roomChangesStmt->execute();
$roomChanges = $roomChangesStmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT b.*,
           u.full_name AS guest_name,
           u.email     AS guest_email,
           u.phone     AS guest_phone,
           r.room_number,
           r.room_type        AS actual_room_type,
           r.price_per_night  AS room_price,
           r.floor,
           p.id               AS payment_id,
           p.payment_method,
           p.payment_status,
           p.amount           AS payment_amount,
           p.paid_at,
           p.transaction_id,
           p.reference_number,
           (SELECT COUNT(*) FROM reviews              WHERE booking_id=b.id)                AS has_review,
           (SELECT COUNT(*) FROM stay_extensions      WHERE booking_id=b.id AND status='pending') AS pending_extensions,
           (SELECT COUNT(*) FROM room_change_requests WHERE booking_id=b.id AND status='pending') AS pending_room_changes
    FROM bookings b
    LEFT JOIN users u ON b.user_id = u.id
    LEFT JOIN rooms r ON b.room_id = r.id
    LEFT JOIN (
        SELECT p1.* FROM payments p1
        INNER JOIN (
            SELECT booking_id, MAX(id) AS max_id FROM payments
            WHERE booking_id IS NOT NULL GROUP BY booking_id
        ) p2 ON p1.id = p2.max_id
    ) p ON b.id = p.booking_id
    ORDER BY
        CASE WHEN b.status='pending'     THEN 1
             WHEN b.status='confirmed'   THEN 2
             WHEN b.status='checked_in'  THEN 3
             WHEN b.status='checked_out' THEN 4
             WHEN b.status='cancelled'   THEN 5
             ELSE 6 END,
        b.check_in ASC, b.created_at DESC
");
$stmt->execute();
$bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Statistics
$today               = date('Y-m-d');
$totalBookings       = count($bookings);
$pendingBookings     = array_filter($bookings, fn($b)=>$b['status']==='pending');
$confirmedBookings   = array_filter($bookings, fn($b)=>$b['status']==='confirmed');
$checkedInBookings   = array_filter($bookings, fn($b)=>$b['status']==='checked_in');
$cancelledBookings   = array_filter($bookings, fn($b)=>$b['status']==='cancelled');
$totalRevenue        = array_sum(array_column(array_filter($bookings, fn($b)=>$b['payment_status']==='paid'), 'payment_amount'));

$pendingExtensions   = array_filter($extensions,   fn($e)=>$e['status']==='pending');
$approvedExtensions  = array_filter($extensions,   fn($e)=>$e['status']==='approved');
$rejectedExtensions  = array_filter($extensions,   fn($e)=>$e['status']==='rejected');
$pendingRoomChanges  = array_filter($roomChanges,  fn($c)=>$c['status']==='pending');
$approvedRoomChanges = array_filter($roomChanges,  fn($c)=>in_array($c['status'],['approved','completed']));
$rejectedRoomChanges = array_filter($roomChanges,  fn($c)=>$c['status']==='rejected');

$todayCheckins    = array_filter($bookings, fn($b)=>$b['check_in']===$today  && in_array($b['status'],['confirmed','pending']));
$todayCheckouts   = array_filter($bookings, fn($b)=>$b['check_out']===$today && $b['status']==='checked_in');
$overdueCheckouts = array_filter($bookings, fn($b)=>$b['check_out']<$today   && $b['status']==='checked_in');
$expectedCheckins = array_filter($bookings, fn($b)=>$b['check_in']===$today  && $b['status']==='confirmed');
$upcomingBookings = array_filter($bookings, fn($b)=>$b['check_in']>$today
    && $b['check_in']<=date('Y-m-d',strtotime('+7 days'))
    && in_array($b['status'],['confirmed','pending']));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Manage Bookings – Bayawan Mini Hotel Admin</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root{--primary:#e67e22;--primary-dark:#d35400;--primary-light:#f39c12;--secondary:#2c3e50;--secondary-dark:#1a252f;--secondary-light:#34495e;--success:#27ae60;--danger:#e74c3c;--warning:#f39c12;--info:#3498db;}
    body{background:linear-gradient(135deg,rgba(0,0,0,.7),rgba(0,0,0,.5)),url('../pics/new.jpg') center/cover no-repeat fixed;min-height:100vh;font-family:'Inter',sans-serif;}
    .navbar{position:relative;z-index:1060;}
    .dropdown-menu{background:rgba(26,37,47,.96);backdrop-filter:blur(10px);border:1px solid rgba(255,255,255,.1);border-radius:16px;padding:.8rem;margin-top:.5rem;z-index:1080!important;}
    .dropdown-item{color:rgba(255,255,255,.85);padding:.7rem 1.2rem;border-radius:12px;transition:all .3s;}
    .dropdown-item:hover{background:rgba(230,126,34,.15);color:#fff;transform:translateX(5px);}
    .dropdown-item i{color:var(--primary);width:1.5rem;}
    .dropdown-divider{border-top:1px solid rgba(255,255,255,.1);}
    .hero{position:relative;min-height:25vh;display:flex;align-items:center;justify-content:center;text-align:center;color:#fff;}
    .hero::before{content:"";position:absolute;inset:0;background:linear-gradient(to bottom,rgba(0,0,0,.3),rgba(0,0,0,.5));pointer-events:none;}
    .hero-content{position:relative;z-index:2;max-width:800px;padding:2rem;}
    .hero h1{font-size:2.8rem;font-weight:800;text-shadow:2px 2px 20px rgba(0,0,0,.3);}
    .hero-badge{background:rgba(230,126,34,.2);backdrop-filter:blur(10px);padding:.5rem 1.5rem;border-radius:50px;display:inline-block;margin-bottom:1rem;border:1px solid rgba(255,255,255,.15);font-weight:500;}
    .quick-nav{background:rgba(20,30,40,.95)!important;backdrop-filter:blur(10px);border-radius:60px;padding:.6rem;margin:1.5rem auto 2rem;max-width:1100px;display:flex;justify-content:center;flex-wrap:wrap;gap:.4rem;border:1px solid rgba(255,255,255,.25);position:sticky;top:10px;z-index:1050;cursor:move;user-select:none;box-shadow:0 10px 30px rgba(0,0,0,.5);}
    .quick-nav-item{color:#fff;padding:.7rem 1.8rem;border-radius:50px;text-decoration:none;font-weight:700;font-size:.95rem;display:inline-flex;align-items:center;gap:8px;transition:all .3s;}
    .quick-nav-item i{color:var(--primary);}
    .quick-nav-item:hover{background:var(--primary);color:#fff;transform:translateY(-2px);}
    .quick-nav-item:hover i{color:#fff;}
    .card{background:rgba(255,255,255,.95);border:none;border-radius:20px;box-shadow:0 15px 35px rgba(0,0,0,.15);overflow:hidden;transition:all .3s;margin-bottom:1.5rem;}
    .card:hover{transform:translateY(-3px);box-shadow:0 25px 45px rgba(230,126,34,.2);}
    .card-header{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;font-weight:600;padding:1.2rem 1.5rem;border-bottom:3px solid var(--primary);}
    .card-header h5{margin:0;display:flex;align-items:center;gap:10px;font-weight:700;}
    .card-header i{color:var(--primary);}
    .stat-card{background:rgba(255,255,255,.95);border-radius:20px;padding:1.8rem 1.5rem;text-align:center;transition:all .3s;border-bottom:4px solid var(--primary);box-shadow:0 10px 25px rgba(0,0,0,.1);}
    .stat-card:hover{transform:translateY(-8px);}
    .stat-icon{font-size:3rem;color:var(--primary);margin-bottom:1rem;}
    .stat-value{font-size:2.5rem;font-weight:800;color:var(--primary);}
    .stat-label{color:#495057;font-weight:600;margin-top:.5rem;font-size:1rem;text-transform:uppercase;}
    .table th{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;font-weight:600;font-size:.8rem;text-transform:uppercase;padding:.9rem;border-bottom:3px solid var(--primary);}
    .table td{padding:.9rem;vertical-align:middle;border-bottom:1px solid rgba(0,0,0,.05);}
    .table tbody tr:hover{background:rgba(230,126,34,.04);}
    .room-number-badge{background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff;padding:.3rem .8rem;border-radius:50px;font-weight:600;font-size:.85rem;display:inline-block;}
    .status-badge{display:inline-block;padding:.35rem .8rem;border-radius:50px;font-weight:600;font-size:.75rem;color:#fff;min-width:85px;text-align:center;}
    .status-badge-pending   {background:linear-gradient(135deg,#f39c12,#e67e22);}
    .status-badge-confirmed {background:linear-gradient(135deg,#27ae60,#2ecc71);}
    .status-badge-checked_in{background:linear-gradient(135deg,#3498db,#2980b9);}
    .status-badge-checked_out{background:linear-gradient(135deg,#95a5a6,#7f8c8d);}
    .status-badge-cancelled {background:linear-gradient(135deg,#e74c3c,#c0392b);}
    .payment-badge{display:inline-block;padding:.25rem .6rem;border-radius:50px;font-weight:600;font-size:.7rem;color:#fff;}
    .payment-badge-paid     {background:linear-gradient(135deg,#27ae60,#2ecc71);}
    .payment-badge-pending  {background:linear-gradient(135deg,#f39c12,#e67e22);}
    .payment-badge-refunded {background:linear-gradient(135deg,#3498db,#2980b9);}
    .payment-badge-failed   {background:linear-gradient(135deg,#e74c3c,#c0392b);}
    .payment-badge-partial  {background:linear-gradient(135deg,#9b59b6,#8e44ad);}
    .payment-badge-none     {background:linear-gradient(135deg,#95a5a6,#7f8c8d);}
    .extension-badge{display:inline-block;padding:.2rem .6rem;border-radius:50px;font-weight:600;font-size:.7rem;color:#fff;}
    .badge-pending   {background:linear-gradient(135deg,#f39c12,#e67e22);}
    .badge-approved  {background:linear-gradient(135deg,#27ae60,#2ecc71);}
    .badge-rejected  {background:linear-gradient(135deg,#e74c3c,#c0392b);}
    .badge-completed {background:linear-gradient(135deg,#95a5a6,#7f8c8d);}
    .status-dropdown,.payment-dropdown{width:100%;padding:.25rem .5rem;border-radius:50px;border:1px solid rgba(0,0,0,.1);font-weight:600;font-size:.75rem;cursor:pointer;margin-bottom:.25rem;}
    .action-btns{display:flex;flex-direction:column;gap:.25rem;min-width:100px;}
    .action-btn{padding:.25rem .5rem;font-size:.7rem;border-radius:50px;text-decoration:none;text-align:center;transition:all .2s;display:inline-block;width:100%;border:none;cursor:pointer;}
    .action-btn:hover{transform:translateY(-2px);}
    .filter-section{background:rgba(255,255,255,.1);backdrop-filter:blur(10px);border-radius:20px;padding:1.5rem;margin-bottom:2rem;border:1px solid rgba(255,255,255,.1);}
    .filter-section .form-control,.filter-section .form-select{border-radius:50px;background:rgba(255,255,255,.15);border:1px solid rgba(255,255,255,.2);color:#fff;}
    .filter-section .form-control:focus,.filter-section .form-select:focus{background:rgba(255,255,255,.2);border-color:var(--primary);color:#fff;}
    .filter-section .form-control::placeholder{color:rgba(255,255,255,.5);}
    .filter-section .form-select option{background:var(--secondary-dark);color:#fff;}
    .overdue-item{background:rgba(231,76,60,.06);border-left:3px solid var(--danger);}
    .btn{border-radius:50px;font-weight:600;padding:.6rem 1.5rem;transition:all .3s;}
    .btn-primary{background:linear-gradient(135deg,var(--primary),var(--primary-dark));border:none;}
    .btn-primary:hover{transform:translateY(-3px);box-shadow:0 15px 30px rgba(230,126,34,.4);}
    .btn-sm{padding:.4rem 1rem;font-size:.8rem;}
    .btn-outline-light{border:2px solid rgba(255,255,255,.4);color:#fff;}
    .list-group-item{background:transparent;border:none;border-bottom:1px solid rgba(0,0,0,.05);padding:1rem 1.2rem;transition:all .3s;}
    .list-group-item:hover{background:rgba(230,126,34,.05);}
    .modal-content{background:rgba(255,255,255,.97);border:none;border-radius:20px;}
    .modal-header.bg-danger{background:linear-gradient(135deg,var(--danger),#c0392b)!important;}
    .modal-header.bg-warning{background:linear-gradient(135deg,var(--warning),var(--primary))!important;}
    .modal-header.bg-success{background:linear-gradient(135deg,var(--success),#2ecc71)!important;}
    .modal-header.bg-info{background:linear-gradient(135deg,var(--info),#2980b9)!important;}
    .modal-header .btn-close{filter:brightness(0) invert(1);}
    .developer-credit{text-align:center;margin:3rem auto;color:rgba(255,255,255,.6);font-size:.9rem;padding-top:1.5rem;border-top:1px solid rgba(255,255,255,.1);max-width:800px;}
    .developer-credit i.bi-heart-fill{color:#e74c3c;animation:heartbeat 1.5s ease infinite;}
    .developer-credit strong{color:var(--primary);}
    @keyframes heartbeat{0%,100%{transform:scale(1)}25%{transform:scale(1.1)}35%{transform:scale(1.15)}45%{transform:scale(1.1)}}
    #stats,#today-summary,#room-changes-table,#extensions-table,#filters,#bookings-table{scroll-margin-top:80px;}
    @media(max-width:768px){.hero h1{font-size:2rem;}.table{font-size:.82rem;}.quick-nav-item{padding:.5rem 1rem;font-size:.85rem;}}
  </style>
</head>
<body>

<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand fw-bold" href="index.php"><i class="bi bi-building me-2"></i>BAYAWAN HOTEL ADMIN</a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav"><span class="navbar-toggler-icon"></span></button>
    <div class="collapse navbar-collapse" id="navbarNav">
      <div class="navbar-nav ms-auto">
        <div class="nav-item position-relative me-2">
          <a class="nav-link" href="notifications.php"><i class="bi bi-bell"></i>
            <?php if($notificationCount>0): ?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.6rem;"><?=$notificationCount?></span><?php endif; ?>
          </a>
        </div>
        <a class="nav-link" href="index.php"><i class="bi bi-speedometer2 me-1"></i>Dashboard</a>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle active" href="#" role="button" data-bs-toggle="dropdown"><i class="bi bi-grid-3x3-gap-fill me-1"></i>Management</a>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item" href="messages.php"><i class="bi bi-envelope me-2"></i>Messages<?php if($unreadCount>0):?><span class="badge bg-danger float-end"><?=$unreadCount?></span><?php endif;?></a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
            <li><a class="dropdown-item active" href="bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings</a></li>
            <li><a class="dropdown-item" href="payments.php"><i class="bi bi-cash-stack me-2"></i>Payments</a></li>
            <li><a class="dropdown-item" href="reports.php"><i class="bi bi-graph-up me-2"></i>Reports</a></li>
            <li><a class="dropdown-item" href="food-orders.php"><i class="bi bi-egg-fried me-2"></i>Food Orders</a></li>
            <li><a class="dropdown-item" href="reviews.php"><i class="bi bi-star me-2"></i>Reviews</a></li>
          </ul>
        </div>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"><i class="bi bi-person-circle me-1"></i>Admin</a>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item" href="profile.php"><i class="bi bi-person me-2"></i>Profile</a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="../dashboard.php"><i class="bi bi-house me-2"></i>Main Dashboard</a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item text-danger" href="../logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
          </ul>
        </div>
      </div>
    </div>
  </div>
</nav>

<section class="hero">
  <div class="hero-content">
    <div class="hero-badge"><i class="bi bi-calendar-check me-2"></i><?=$greeting?>, Admin <?=htmlspecialchars(explode(' ',$admin['full_name'])[0])?>!</div>
    <h1 class="display-4 fw-bold">Manage Bookings</h1>
    <p class="lead">View, confirm, and manage all reservations</p>
  </div>
</section>

<div class="container mt-4 pb-5">

  <div class="quick-nav" id="quickNav">
    <a href="#stats"             class="quick-nav-item"><i class="bi bi-graph-up"></i> Statistics</a>
    <a href="#today-summary"     class="quick-nav-item"><i class="bi bi-calendar-day"></i> Today</a>
    <a href="#room-changes-table" class="quick-nav-item"><i class="bi bi-arrow-left-right"></i> Room Changes<?php if(count($pendingRoomChanges)>0):?><span class="badge bg-warning ms-1"><?=count($pendingRoomChanges)?></span><?php endif;?></a>
    <a href="#extensions-table"  class="quick-nav-item"><i class="bi bi-calendar-plus"></i> Extensions<?php if(count($pendingExtensions)>0):?><span class="badge bg-warning ms-1"><?=count($pendingExtensions)?></span><?php endif;?></a>
    <a href="#filters"           class="quick-nav-item"><i class="bi bi-funnel"></i> Filters</a>
    <a href="#bookings-table"    class="quick-nav-item"><i class="bi bi-list-columns"></i> All Bookings</a>
  </div>

  <?php if(isset($_SESSION['booking_flash'])): ?>
    <div class="alert alert-<?=$_SESSION['booking_flash']['type']==='success'?'success':'danger'?> alert-dismissible fade show">
      <i class="bi bi-<?=$_SESSION['booking_flash']['type']==='success'?'check-circle':'exclamation-triangle'?>-fill me-2"></i>
      <?=htmlspecialchars($_SESSION['booking_flash']['message'])?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php unset($_SESSION['booking_flash']); ?>
  <?php endif; ?>

  <!-- Statistics -->
  <div id="stats" class="row g-4 mb-5">
    <div class="col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-calendar-check"></i></div><div class="stat-value"><?=$totalBookings?></div><div class="stat-label">Total</div></div></div>
    <div class="col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-hourglass-split"></i></div><div class="stat-value"><?=count($pendingBookings)?></div><div class="stat-label">Pending</div></div></div>
    <div class="col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-check-circle"></i></div><div class="stat-value"><?=count($confirmedBookings)?></div><div class="stat-label">Confirmed</div></div></div>
    <div class="col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-person-check"></i></div><div class="stat-value"><?=count($checkedInBookings)?></div><div class="stat-label">Checked In</div></div></div>
    <div class="col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-cash-stack"></i></div><div class="stat-value" style="font-size:1.6rem;">₱<?=number_format($totalRevenue,0)?></div><div class="stat-label">Revenue</div></div></div>
    <div class="col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-x-circle"></i></div><div class="stat-value"><?=count($cancelledBookings)?></div><div class="stat-label">Cancelled</div></div></div>
  </div>

  <!-- Counter row -->
  <div class="row g-3 mb-4">
    <div class="col-md-3"><div class="card text-white" style="background:linear-gradient(135deg,#f39c12,#e67e22)"><div class="card-body d-flex justify-content-between align-items-center py-3"><div><div class="fw-bold">Pending Extensions</div><div class="fs-3 fw-bold"><?=count($pendingExtensions)?></div></div><i class="bi bi-clock-history fs-1 opacity-50"></i></div></div></div>
    <div class="col-md-3"><div class="card text-white" style="background:linear-gradient(135deg,#e74c3c,#c0392b)"><div class="card-body d-flex justify-content-between align-items-center py-3"><div><div class="fw-bold">Pending Room Changes</div><div class="fs-3 fw-bold"><?=count($pendingRoomChanges)?></div></div><i class="bi bi-arrow-left-right fs-1 opacity-50"></i></div></div></div>
    <div class="col-md-3"><div class="card text-white" style="background:linear-gradient(135deg,#27ae60,#2ecc71)"><div class="card-body d-flex justify-content-between align-items-center py-3"><div><div class="fw-bold">Ext. Approved</div><div class="fs-3 fw-bold"><?=count($approvedExtensions)?></div></div><i class="bi bi-check-circle fs-1 opacity-50"></i></div></div></div>
    <div class="col-md-3"><div class="card text-white" style="background:linear-gradient(135deg,#3498db,#2980b9)"><div class="card-body d-flex justify-content-between align-items-center py-3"><div><div class="fw-bold">Changes Approved</div><div class="fs-3 fw-bold"><?=count($approvedRoomChanges)?></div></div><i class="bi bi-house-check fs-1 opacity-50"></i></div></div></div>
  </div>

  <!-- Today's Summary -->
  <div id="today-summary" class="row g-4 mb-5">
    <div class="col-md-6">
      <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h5><i class="bi bi-box-arrow-in-right"></i>Today's Check-ins</h5>
          <span class="badge bg-primary"><?=count($todayCheckins)?></span>
        </div>
        <div class="card-body p-0">
          <?php if(empty($todayCheckins)): ?><div class="text-center py-4"><i class="bi bi-calendar-x fs-1 text-muted d-block mb-2"></i><p class="text-muted mb-0">No check-ins today.</p></div>
          <?php else: ?><div class="list-group list-group-flush">
            <?php foreach($todayCheckins as $b): ?>
              <div class="list-group-item d-flex justify-content-between align-items-center">
                <div>
                  <strong><?=htmlspecialchars($b['guest_name']??'Guest')?></strong><br>
                  <small class="text-muted">Room <?=htmlspecialchars($b['room_number']??'N/A')?> · <?=ucfirst($b['actual_room_type']??'')?></small>
                  <?php if($b['status']==='pending'):?><span class="badge status-badge-pending ms-2">Pending</span><?php endif;?>
                </div>
                <?php if($b['status']==='confirmed'): ?>
                  <a href="?action=checkin&id=<?=$b['id']?>" class="btn btn-sm btn-success" onclick="return confirm('Check in this guest?')"><i class="bi bi-check-circle"></i> Check In</a>
                <?php elseif($b['status']==='pending'): ?>
                  <form method="POST"><input type="hidden" name="booking_id" value="<?=$b['id']?>"><input type="hidden" name="status" value="confirmed"><input type="hidden" name="update_status" value="1"><button type="submit" class="btn btn-sm btn-warning" onclick="return confirm('Confirm?')"><i class="bi bi-check-lg"></i> Confirm</button></form>
                <?php endif;?>
              </div>
            <?php endforeach;?></div>
          <?php endif;?>
        </div>
      </div>
    </div>
    <div class="col-md-6">
      <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h5><i class="bi bi-box-arrow-right"></i>Today's Check-outs</h5>
          <span class="badge bg-secondary"><?=count($todayCheckouts)+count($overdueCheckouts)?></span>
        </div>
        <div class="card-body p-0">
          <?php if(empty($todayCheckouts)&&empty($overdueCheckouts)): ?><div class="text-center py-4"><i class="bi bi-calendar-x fs-1 text-muted d-block mb-2"></i><p class="text-muted mb-0">No check-outs today.</p></div>
          <?php else: ?><div class="list-group list-group-flush">
            <?php foreach($todayCheckouts as $b): ?>
              <div class="list-group-item d-flex justify-content-between align-items-center">
                <div><strong><?=htmlspecialchars($b['guest_name']??'Guest')?></strong><br><small class="text-muted">Room <?=htmlspecialchars($b['room_number']??'N/A')?></small></div>
                <a href="?action=checkout&id=<?=$b['id']?>" class="btn btn-sm btn-secondary" onclick="return confirm('Check out?')"><i class="bi bi-box-arrow-right"></i> Check Out</a>
              </div>
            <?php endforeach;?>
            <?php foreach($overdueCheckouts as $b): ?>
              <div class="list-group-item d-flex justify-content-between align-items-center overdue-item">
                <div><strong><?=htmlspecialchars($b['guest_name']??'Guest')?></strong><span class="badge bg-danger ms-2">Overdue</span><br><small class="text-muted">Room <?=htmlspecialchars($b['room_number']??'N/A')?> · Should have checked out <?=date('M d',strtotime($b['check_out']))?></small></div>
                <a href="?action=checkout&id=<?=$b['id']?>" class="btn btn-sm btn-danger" onclick="return confirm('Force check out?')"><i class="bi bi-exclamation-triangle"></i> Check Out</a>
              </div>
            <?php endforeach;?></div>
          <?php endif;?>
        </div>
      </div>
    </div>
  </div>

  <?php if(count($expectedCheckins)>0||count($overdueCheckouts)>0||count($upcomingBookings)>0):?>
  <div class="alert alert-info mb-4">
    <i class="bi bi-info-circle-fill me-2"></i><strong>Today:</strong>
    <?=count($expectedCheckins)?> confirmed check-in<?=count($expectedCheckins)!==1?'s':'?>'?>.
    <?php if(count($upcomingBookings)>0):?><span class="ms-2"><i class="bi bi-calendar-week me-1"></i><?=count($upcomingBookings)?> upcoming this week.</span><?php endif;?>
    <?php if(count($overdueCheckouts)>0):?><span class="ms-2 text-danger fw-bold"><i class="bi bi-exclamation-triangle-fill me-1"></i><?=count($overdueCheckouts)?> overdue check-out<?=count($overdueCheckouts)!==1?'s':'?>'?>!</span><?php endif;?>
  </div>
  <?php endif;?>

  <!-- Room Change Requests -->
  <div id="room-changes-table" class="card mb-5">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-arrow-left-right me-2"></i>Room Change Requests</h5>
      <div>
        <span class="badge bg-warning me-1"><?=count($pendingRoomChanges)?> Pending</span>
        <span class="badge bg-success me-1"><?=count($approvedRoomChanges)?> Approved</span>
        <span class="badge bg-danger"><?=count($rejectedRoomChanges)?> Rejected</span>
      </div>
    </div>
    <div class="card-body p-0">
      <?php if(empty($roomChanges)): ?>
        <div class="text-center py-5"><i class="bi bi-arrow-left-right fs-1 text-muted d-block mb-3"></i><h5 class="text-muted">No room change requests yet</h5></div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-hover align-middle">
            <thead><tr><th>ID</th><th>Guest</th><th>From</th><th>To</th><th>Stay Dates</th><th>Reason</th><th>Status</th><th>Admin Notes</th><th>Processed By</th><th>Requested</th><th>Actions</th></tr></thead>
            <tbody>
              <?php foreach($roomChanges as $rc): $sc=$rc['status']==='completed'?'completed':$rc['status']; ?>
              <tr>
                <td><span class="fw-bold">#<?=$rc['id']?></span></td>
                <td><strong><?=htmlspecialchars($rc['guest_name'])?></strong><br><small class="text-muted">Booking #<?=$rc['booking_id']?></small></td>
                <td><span class="badge bg-secondary"><?=htmlspecialchars($rc['current_room_number'])?></span><br><small class="text-muted"><?=ucfirst($rc['current_room_type'])?></small></td>
                <td>
                  <span class="room-number-badge"><?=htmlspecialchars($rc['requested_room_number'])?></span><br>
                  <small class="text-muted"><?=ucfirst($rc['requested_room_type'])?></small>
                  <?php if($rc['status']==='pending' && $rc['requested_room_status']!=='available'): ?><br><small class="text-danger"><i class="bi bi-exclamation-triangle-fill me-1"></i>No longer available</small><?php endif;?>
                </td>
                <td><small><?=date('M d',strtotime($rc['check_in']))?> – <?=date('M d, Y',strtotime($rc['check_out']))?></small></td>
                <td><small><?=$rc['reason']?htmlspecialchars(mb_strimwidth($rc['reason'],0,50,'…')):'—'?></small></td>
                <td><span class="extension-badge badge-<?=$sc?>"><?=ucfirst($rc['status'])?></span></td>
                <td><small class="text-muted"><?=$rc['admin_notes']?htmlspecialchars(mb_strimwidth($rc['admin_notes'],0,40,'…')):'—'?></small></td>
                <td><small class="text-muted"><?=$rc['processed_by_name']??'—'?></small></td>
                <td><small class="text-muted"><?=date('M d, Y',strtotime($rc['created_at']))?><br><?=timeAgo($rc['created_at'])?></small></td>
                <td>
                  <div class="d-flex flex-column gap-1" style="min-width:110px;">
                    <?php if($rc['status']==='pending'): ?>
                      <button type="button" class="btn btn-success btn-sm" style="border-radius:20px;"
                              onclick="openApproveRCModal(<?=$rc['id']?>,'<?=htmlspecialchars(addslashes($rc['guest_name']))?>','<?=$rc['current_room_number']?>','<?=$rc['requested_room_number']?>','<?=htmlspecialchars(addslashes($rc['requested_room_type']))?>')"
                              <?=$rc['requested_room_status']!=='available'?'disabled title="Room no longer available"':''?>>
                        <i class="bi bi-check-circle me-1"></i>Approve
                      </button>
                      <button type="button" class="btn btn-warning btn-sm" style="border-radius:20px;color:#000;"
                              onclick="openRejectRCModal(<?=$rc['id']?>,'<?=htmlspecialchars(addslashes($rc['guest_name']))?>')">
                        <i class="bi bi-x-circle me-1"></i>Reject
                      </button>
                    <?php endif;?>
                    <button type="button" class="btn btn-danger btn-sm" style="border-radius:20px;"
                            onclick="openDeleteRCModal(<?=$rc['id']?>,'<?=htmlspecialchars(addslashes($rc['guest_name']))?>')">
                      <i class="bi bi-trash me-1"></i>Delete
                    </button>
                  </div>
                </td>
              </tr>
              <?php endforeach;?>
            </tbody>
          </table>
        </div>
      <?php endif;?>
    </div>
  </div>

  <!-- Stay Extensions -->
  <div id="extensions-table" class="card mb-5">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-calendar-plus me-2"></i>Stay Extension Requests</h5>
      <div>
        <span class="badge bg-warning me-1"><?=count($pendingExtensions)?> Pending</span>
        <span class="badge bg-success me-1"><?=count($approvedExtensions)?> Approved</span>
        <span class="badge bg-danger"><?=count($rejectedExtensions)?> Rejected</span>
      </div>
    </div>
    <div class="card-body p-0">
      <?php if(empty($extensions)): ?>
        <div class="text-center py-5"><i class="bi bi-calendar-plus fs-1 text-muted d-block mb-3"></i><h5 class="text-muted">No extension requests yet</h5></div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-hover align-middle">
            <thead><tr><th>ID</th><th>Guest</th><th>Room</th><th>Original Check-out</th><th>New Check-out</th><th>Days</th><th>Add. Cost</th><th>Status</th><th>Requested</th><th>Actions</th></tr></thead>
            <tbody>
              <?php foreach($extensions as $ext): $sc=$ext['status']==='pending'?'warning':($ext['status']==='approved'?'success':($ext['status']==='rejected'?'danger':'secondary')); ?>
              <tr>
                <td><span class="fw-bold">#<?=$ext['id']?></span></td>
                <td><strong><?=htmlspecialchars($ext['guest_name'])?></strong><br><small class="text-muted">Booking #<?=$ext['booking_id']?></small></td>
                <td><span class="room-number-badge"><?=htmlspecialchars($ext['room_number'])?></span></td>
                <td><?=date('M d, Y',strtotime($ext['original_check_out']))?></td>
                <td><?=date('M d, Y',strtotime($ext['new_check_out']))?></td>
                <td><span class="badge bg-info">+<?=$ext['days_extended']?></span></td>
                <td class="fw-bold text-primary">₱<?=number_format($ext['additional_cost'],2)?></td>
                <td>
                  <span class="badge bg-<?=$sc?>"><?=ucfirst($ext['status'])?></span>
                  <?php if($ext['approved_by_name']):?><br><small class="text-muted">by <?=htmlspecialchars($ext['approved_by_name'])?></small><?php endif;?>
                </td>
                <td><small><?=date('M d, Y',strtotime($ext['created_at']))?><br><?=timeAgo($ext['created_at'])?></small></td>
                <td>
                  <div class="d-flex flex-column gap-1" style="min-width:110px;">
                    <?php if($ext['status']==='pending'): ?>
                      <button type="button" class="btn btn-success btn-sm" style="border-radius:20px;"
                              onclick="openApproveExtModal(<?=$ext['id']?>,'<?=htmlspecialchars(addslashes($ext['guest_name']))?>','<?=$ext['room_number']?>',<?=$ext['days_extended']?>,<?=$ext['additional_cost']?>)">
                        <i class="bi bi-check-circle me-1"></i>Approve
                      </button>
                      <button type="button" class="btn btn-warning btn-sm" style="border-radius:20px;color:#000;"
                              onclick="openRejectExtModal(<?=$ext['id']?>,'<?=htmlspecialchars(addslashes($ext['guest_name']))?>')">
                        <i class="bi bi-x-circle me-1"></i>Reject
                      </button>
                    <?php endif;?>
                    <button type="button" class="btn btn-danger btn-sm" style="border-radius:20px;"
                            onclick="openDeleteExtModal(<?=$ext['id']?>,'<?=htmlspecialchars(addslashes($ext['guest_name']))?>')">
                      <i class="bi bi-trash me-1"></i>Delete
                    </button>
                  </div>
                </td>
              </tr>
              <?php endforeach;?>
            </tbody>
          </table>
        </div>
      <?php endif;?>
    </div>
  </div>

  <!-- Filters -->
  <div id="filters" class="filter-section">
    <div class="row g-3 align-items-center">
      <div class="col-md-4"><input type="text" class="form-control" id="searchInput" placeholder="Search guest, room, booking ID…"></div>
      <div class="col-md-3">
        <select class="form-select" id="statusFilter">
          <option value="">All Status</option>
          <option value="pending">Pending</option><option value="confirmed">Confirmed</option>
          <option value="checked_in">Checked In</option><option value="checked_out">Checked Out</option>
          <option value="cancelled">Cancelled</option>
        </select>
      </div>
      <div class="col-md-3">
        <select class="form-select" id="paymentFilter">
          <option value="">All Payments</option>
          <option value="paid">Paid</option><option value="pending">Pending</option>
          <option value="refunded">Refunded</option><option value="failed">Failed</option><option value="partial">Partial</option>
        </select>
      </div>
      <div class="col-md-2"><button class="btn btn-primary w-100" onclick="applyFilters()">Filter</button></div>
    </div>
  </div>

  <!-- All Bookings -->
  <div id="bookings-table" class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-list-columns"></i>All Reservations</h5>
      <div>
        <button class="btn btn-sm btn-outline-light me-2" onclick="window.location.reload()"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button>
        <span class="badge bg-primary"><?=count($bookings)?> total</span>
      </div>
    </div>
    <div class="card-body p-0">
      <?php if(empty($bookings)): ?>
        <div class="text-center py-5"><i class="bi bi-calendar-x fs-1 text-muted d-block mb-3"></i><h5 class="text-muted">No bookings yet</h5></div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-hover align-middle" id="bookingsTable">
            <thead><tr><th>ID</th><th>Guest</th><th>Room</th><th>Floor</th><th>Type</th><th>Check-in</th><th>Check-out</th><th>Nts</th><th>Guests</th><th>Total</th><th>Status</th><th>Payment</th><th>Requests</th><th>Actions</th></tr></thead>
            <tbody>
              <?php foreach($bookings as $b):
                $nights=ceil((strtotime($b['check_out'])-strtotime($b['check_in']))/86400); ?>
              <tr>
                <td><span class="fw-bold">#<?=$b['id']?></span></td>
                <td>
                  <strong><?=htmlspecialchars($b['guest_name']??'Guest')?></strong><br>
                  <small class="text-muted"><?=htmlspecialchars($b['guest_email']??'—')?></small>
                  <?php if($b['has_review']):?><br><span class="badge bg-success" style="font-size:.6rem;">Reviewed</span><?php endif;?>
                </td>
                <td><?php if(!empty($b['room_number'])):?><span class="room-number-badge"><?=htmlspecialchars($b['room_number'])?></span><?php else:?>—<?php endif;?></td>
                <td><?=$b['floor']??1?></td>
                <td><?php if(!empty($b['room_type'])):?><span class="text-primary fw-bold" style="font-size:.85rem;"><?=htmlspecialchars($b['room_type'])?></span><?php elseif(!empty($b['actual_room_type'])):?><?=ucfirst($b['actual_room_type'])?><?php else:?>—<?php endif;?></td>
                <td><?=date('M d, Y',strtotime($b['check_in']))?></td>
                <td><?=date('M d, Y',strtotime($b['check_out']))?></td>
                <td><span class="badge bg-secondary"><?=$nights?></span></td>
                <td><?=$b['guests']?></td>
                <td class="fw-bold text-primary">₱<?=number_format($b['total_price'],2)?></td>
                <td>
                  <form method="POST" class="mb-1">
                    <input type="hidden" name="booking_id" value="<?=$b['id']?>">
                    <input type="hidden" name="update_status" value="1">
                    <select name="status" class="status-dropdown" onchange="this.form.submit()" style="background:<?=
                      $b['status']==='pending'?'linear-gradient(135deg,#f39c12,#e67e22)':
                     ($b['status']==='confirmed'?'linear-gradient(135deg,#27ae60,#2ecc71)':
                     ($b['status']==='checked_in'?'linear-gradient(135deg,#3498db,#2980b9)':
                     ($b['status']==='checked_out'?'linear-gradient(135deg,#95a5a6,#7f8c8d)':
                      'linear-gradient(135deg,#e74c3c,#c0392b)')));?>;color:#fff;">
                      <option value="pending"     <?=$b['status']==='pending'    ?'selected':''?> style="background:#f39c12;">Pending</option>
                      <option value="confirmed"   <?=$b['status']==='confirmed'  ?'selected':''?> style="background:#27ae60;">Confirmed</option>
                      <option value="checked_in"  <?=$b['status']==='checked_in' ?'selected':''?> style="background:#3498db;">Checked In</option>
                      <option value="checked_out" <?=$b['status']==='checked_out'?'selected':''?> style="background:#95a5a6;">Checked Out</option>
                      <option value="cancelled"   <?=$b['status']==='cancelled'  ?'selected':''?> style="background:#e74c3c;">Cancelled</option>
                    </select>
                  </form>
                  <span class="status-badge status-badge-<?=$b['status']?>"><?=ucfirst(str_replace('_',' ',$b['status']))?></span>
                </td>
                <td>
                  <?php if(!empty($b['payment_method'])):?><span class="badge bg-info mb-1" style="font-size:.65rem;"><?=ucfirst($b['payment_method'])?></span><br><?php endif;?>
                  <?php if(!empty($b['payment_status'])):?>
                    <form method="POST" class="mb-1">
                      <input type="hidden" name="booking_id" value="<?=$b['id']?>">
                      <input type="hidden" name="update_payment" value="1">
                      <select name="payment_status" class="payment-dropdown" onchange="this.form.submit()" style="background:<?=
                        $b['payment_status']==='paid'?'linear-gradient(135deg,#27ae60,#2ecc71)':
                       ($b['payment_status']==='pending'?'linear-gradient(135deg,#f39c12,#e67e22)':
                       ($b['payment_status']==='refunded'?'linear-gradient(135deg,#3498db,#2980b9)':
                       ($b['payment_status']==='partial'?'linear-gradient(135deg,#9b59b6,#8e44ad)':
                        'linear-gradient(135deg,#e74c3c,#c0392b)')));?>;color:#fff;">
                        <option value="pending"  <?=$b['payment_status']==='pending' ?'selected':''?> style="background:#f39c12;">Pending</option>
                        <option value="paid"     <?=$b['payment_status']==='paid'    ?'selected':''?> style="background:#27ae60;">Paid</option>
                        <option value="partial"  <?=$b['payment_status']==='partial' ?'selected':''?> style="background:#9b59b6;">Partial</option>
                        <option value="refunded" <?=$b['payment_status']==='refunded'?'selected':''?> style="background:#3498db;">Refunded</option>
                        <option value="failed"   <?=$b['payment_status']==='failed'  ?'selected':''?> style="background:#e74c3c;">Failed</option>
                      </select>
                    </form>
                    <span class="payment-badge payment-badge-<?=$b['payment_status']?>"><?=ucfirst($b['payment_status'])?></span>
                  <?php else:?><span class="payment-badge payment-badge-none">No payment</span><?php endif;?>
                  <?php if(!empty($b['paid_at'])):?><br><small class="text-muted"><?=date('M d, Y',strtotime($b['paid_at']))?></small><?php endif;?>
                </td>
                <td class="text-center">
                  <?php if($b['pending_extensions']>0):?><span class="badge bg-warning mb-1" title="Pending extension"><i class="bi bi-clock-history me-1"></i><?=$b['pending_extensions']?></span><br><?php endif;?>
                  <?php if($b['pending_room_changes']>0):?><span class="badge bg-danger" title="Pending room change"><i class="bi bi-arrow-left-right me-1"></i><?=$b['pending_room_changes']?></span><?php elseif($b['pending_extensions']==0):?>—<?php endif;?>
                </td>
                <td>
                  <div class="action-btns">
                    <a href="booking-view.php?id=<?=$b['id']?>" class="action-btn" style="border:1px solid #3498db;color:#3498db;"><i class="bi bi-eye"></i> View</a>
                    <?php if($b['status']==='pending'):?><form method="POST"><input type="hidden" name="booking_id" value="<?=$b['id']?>"><input type="hidden" name="status" value="confirmed"><input type="hidden" name="update_status" value="1"><button type="submit" class="action-btn" style="background:linear-gradient(135deg,#27ae60,#2ecc71);color:#fff;" onclick="return confirm('Confirm?')"><i class="bi bi-check-lg"></i> Confirm</button></form><?php endif;?>
                    <?php if($b['status']==='confirmed' && $b['check_in']===$today):?><a href="?action=checkin&id=<?=$b['id']?>" class="action-btn" style="background:linear-gradient(135deg,#e67e22,#d35400);color:#fff;" onclick="return confirm('Check in?')"><i class="bi bi-box-arrow-in-right"></i> Check In</a><?php endif;?>
                    <?php if($b['status']==='checked_in'):?><a href="?action=checkout&id=<?=$b['id']?>" class="action-btn" style="border:1px solid #95a5a6;color:#95a5a6;" onclick="return confirm('Check out?')"><i class="bi bi-box-arrow-right"></i> Check Out</a><?php endif;?>
                    <button class="action-btn delete-btn" data-id="<?=$b['id']?>" data-guest="<?=htmlspecialchars($b['guest_name']??'this booking')?>" style="background:linear-gradient(135deg,#e74c3c,#c0392b);color:#fff;"><i class="bi bi-trash"></i> Delete</button>
                  </div>
                </td>
              </tr>
              <?php endforeach;?>
            </tbody>
          </table>
        </div>
      <?php endif;?>
      <div class="card-footer d-flex justify-content-between align-items-center">
        <a href="index.php" class="btn btn-outline-primary"><i class="bi bi-arrow-left me-2"></i>Back to Dashboard</a>
        <?php if(!empty($bookings)):?><a href="export-bookings.php" class="btn btn-success"><i class="bi bi-download me-2"></i>Export CSV</a><?php endif;?>
      </div>
    </div>
  </div>

  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i>
    by <strong>Klyde M Castro</strong> · <?=date('Y')?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<!-- MODALS -->

<!-- Delete Booking -->
<div class="modal fade" id="deleteModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <div class="modal-header bg-danger text-white"><h5 class="modal-title"><i class="bi bi-exclamation-triangle-fill me-2"></i>Confirm Deletion</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body"><p>Delete booking for <strong id="delete_guest_name"></strong>?</p><div class="alert alert-warning"><i class="bi bi-info-circle-fill me-2"></i>This cannot be undone. All related records will be deleted.</div></div>
    <form method="POST" id="deleteForm"><input type="hidden" name="delete_booking" value="1"><input type="hidden" name="booking_id" id="delete_booking_id"></form>
    <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" form="deleteForm" class="btn btn-danger"><i class="bi bi-trash me-2"></i>Delete</button></div>
  </div></div>
</div>

<!-- Approve Room Change -->
<div class="modal fade" id="approveRCModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <div class="modal-header bg-success text-white"><h5 class="modal-title"><i class="bi bi-check-circle-fill me-2"></i>Approve Room Change</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <form method="POST">
      <input type="hidden" name="change_id" id="approve_rc_id">
      <input type="hidden" name="room_change_action" value="approve">
      <div class="modal-body">
        <p>Approve room change for <strong id="approve_rc_guest"></strong>?</p>
        <div class="alert alert-info">
          <div class="row text-center">
            <div class="col-5"><small class="text-muted d-block">From</small><strong id="approve_rc_from" class="fs-5"></strong></div>
            <div class="col-2 d-flex align-items-center justify-content-center"><i class="bi bi-arrow-right fs-4 text-primary"></i></div>
            <div class="col-5"><small class="text-muted d-block">To</small><strong id="approve_rc_to" class="fs-5 text-success"></strong></div>
          </div>
          <div class="text-center mt-2"><small class="text-muted" id="approve_rc_type"></small></div>
        </div>
        <div class="mb-3"><label class="form-label fw-bold">Admin Notes (optional)</label><textarea name="admin_notes" class="form-control" rows="2"></textarea></div>
        <div class="alert alert-success"><i class="bi bi-info-circle-fill me-2"></i>Booking will be moved immediately. Old room freed.</div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" name="handle_room_change" class="btn btn-success"><i class="bi bi-check-circle me-2"></i>Approve</button></div>
    </form>
  </div></div>
</div>

<!-- Reject Room Change -->
<div class="modal fade" id="rejectRCModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <div class="modal-header bg-warning text-dark"><h5 class="modal-title"><i class="bi bi-x-circle-fill me-2"></i>Reject Room Change</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <form method="POST">
      <input type="hidden" name="change_id" id="reject_rc_id">
      <input type="hidden" name="room_change_action" value="reject">
      <div class="modal-body">
        <p>Reject room change for <strong id="reject_rc_guest"></strong>?</p>
        <div class="mb-3"><label class="form-label fw-bold">Reason for rejection</label><textarea name="admin_notes" class="form-control" rows="3" required></textarea></div>
        <div class="alert alert-warning"><i class="bi bi-exclamation-triangle-fill me-2"></i>Guest will be notified. Current room stays unchanged.</div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" name="handle_room_change" class="btn btn-warning"><i class="bi bi-x-circle me-2"></i>Reject</button></div>
    </form>
  </div></div>
</div>

<!-- Delete Room Change -->
<div class="modal fade" id="deleteRCModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <div class="modal-header bg-danger text-white"><h5 class="modal-title"><i class="bi bi-trash me-2"></i>Delete Room Change Request</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <form method="POST">
      <input type="hidden" name="change_id" id="delete_rc_id">
      <div class="modal-body"><p>Delete room change request for <strong id="delete_rc_guest"></strong>?</p><div class="alert alert-danger"><i class="bi bi-exclamation-triangle-fill me-2"></i>This cannot be undone.</div></div>
      <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" name="delete_room_change" class="btn btn-danger"><i class="bi bi-trash me-2"></i>Delete</button></div>
    </form>
  </div></div>
</div>

<!-- Approve Extension -->
<div class="modal fade" id="approveExtModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <div class="modal-header bg-success text-white"><h5 class="modal-title"><i class="bi bi-check-circle-fill me-2"></i>Approve Extension</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <form method="POST">
      <input type="hidden" name="extension_id" id="approve_ext_id">
      <input type="hidden" name="extension_action" value="approve">
      <div class="modal-body">
        <p>Approve extension for <strong id="approve_ext_guest"></strong> (Room <span id="approve_ext_room"></span>)?</p>
        <div class="alert alert-info">
          <div class="row">
            <div class="col-6"><small>Extra nights:</small><br><strong id="approve_ext_days"></strong></div>
            <div class="col-6"><small>Additional cost:</small><br><strong class="text-primary" id="approve_ext_cost"></strong></div>
          </div>
        </div>
        <div class="mb-3"><label class="form-label fw-bold">Admin Notes (optional)</label><textarea name="admin_notes" class="form-control" rows="2"></textarea></div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" name="handle_extension" class="btn btn-success">Approve Extension</button></div>
    </form>
  </div></div>
</div>

<!-- Reject Extension -->
<div class="modal fade" id="rejectExtModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <div class="modal-header bg-warning text-dark"><h5 class="modal-title"><i class="bi bi-x-circle-fill me-2"></i>Reject Extension</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <form method="POST">
      <input type="hidden" name="extension_id" id="reject_ext_id">
      <input type="hidden" name="extension_action" value="reject">
      <div class="modal-body">
        <p>Reject extension for <strong id="reject_ext_guest"></strong>?</p>
        <div class="mb-3"><label class="form-label fw-bold">Reason</label><textarea name="admin_notes" class="form-control" rows="3" required></textarea></div>
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" name="handle_extension" class="btn btn-warning">Reject Extension</button></div>
    </form>
  </div></div>
</div>

<!-- Delete Extension -->
<div class="modal fade" id="deleteExtModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <div class="modal-header bg-danger text-white"><h5 class="modal-title"><i class="bi bi-trash me-2"></i>Delete Extension</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <form method="POST">
      <input type="hidden" name="extension_id" id="delete_ext_id">
      <div class="modal-body"><p>Delete extension request for <strong id="delete_ext_guest"></strong>?</p><div class="alert alert-danger"><i class="bi bi-exclamation-triangle-fill me-2"></i>This cannot be undone.</div></div>
      <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" name="delete_extension" class="btn btn-danger"><i class="bi bi-trash me-2"></i>Delete</button></div>
    </form>
  </div></div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Delete booking
document.querySelectorAll('.delete-btn').forEach(btn=>{
    btn.addEventListener('click',function(){
        document.getElementById('delete_booking_id').value=this.dataset.id;
        document.getElementById('delete_guest_name').textContent=this.dataset.guest;
        new bootstrap.Modal(document.getElementById('deleteModal')).show();
    });
});

// Room Change modals
function openApproveRCModal(id,guest,from,to,type){
    document.getElementById('approve_rc_id').value=id;
    document.getElementById('approve_rc_guest').textContent=guest;
    document.getElementById('approve_rc_from').textContent=from;
    document.getElementById('approve_rc_to').textContent=to;
    document.getElementById('approve_rc_type').textContent=type;
    new bootstrap.Modal(document.getElementById('approveRCModal')).show();
}
function openRejectRCModal(id,guest){
    document.getElementById('reject_rc_id').value=id;
    document.getElementById('reject_rc_guest').textContent=guest;
    new bootstrap.Modal(document.getElementById('rejectRCModal')).show();
}
function openDeleteRCModal(id,guest){
    document.getElementById('delete_rc_id').value=id;
    document.getElementById('delete_rc_guest').textContent=guest;
    new bootstrap.Modal(document.getElementById('deleteRCModal')).show();
}

// Extension modals
function openApproveExtModal(id,guest,room,days,cost){
    document.getElementById('approve_ext_id').value=id;
    document.getElementById('approve_ext_guest').textContent=guest;
    document.getElementById('approve_ext_room').textContent=room;
    document.getElementById('approve_ext_days').textContent=days+' night'+(days!==1?'s':'');
    document.getElementById('approve_ext_cost').textContent='₱'+parseFloat(cost).toLocaleString(undefined,{minimumFractionDigits:2});
    new bootstrap.Modal(document.getElementById('approveExtModal')).show();
}
function openRejectExtModal(id,guest){
    document.getElementById('reject_ext_id').value=id;
    document.getElementById('reject_ext_guest').textContent=guest;
    new bootstrap.Modal(document.getElementById('rejectExtModal')).show();
}
function openDeleteExtModal(id,guest){
    document.getElementById('delete_ext_id').value=id;
    document.getElementById('delete_ext_guest').textContent=guest;
    new bootstrap.Modal(document.getElementById('deleteExtModal')).show();
}

// Filter
function applyFilters(){
    const s=document.getElementById('searchInput').value.toLowerCase();
    const st=document.getElementById('statusFilter').value.toLowerCase();
    const pm=document.getElementById('paymentFilter').value.toLowerCase();
    document.querySelectorAll('#bookingsTable tbody tr').forEach(row=>{
        let show=true;
        if(s&&!row.textContent.toLowerCase().includes(s))show=false;
        if(show&&st&&!row.cells[10]?.textContent.toLowerCase().includes(st))show=false;
        if(show&&pm&&!row.cells[11]?.textContent.toLowerCase().includes(pm))show=false;
        row.style.display=show?'':'none';
    });
}
document.getElementById('searchInput').addEventListener('keyup',applyFilters);
document.getElementById('statusFilter').addEventListener('change',applyFilters);
document.getElementById('paymentFilter').addEventListener('change',applyFilters);

// Movable quick-nav
const qn=document.getElementById('quickNav');
let drag=false,sx,sy,il,it;
if(qn){
    qn.addEventListener('mousedown',e=>{if(e.target===qn||e.target.classList.contains('quick-nav')){drag=true;qn.classList.add('dragging');sx=e.clientX;sy=e.clientY;const r=qn.getBoundingClientRect();il=r.left;it=r.top;e.preventDefault();}});
    document.addEventListener('mousemove',e=>{if(!drag)return;const vw=window.innerWidth,vh=window.innerHeight,r=qn.getBoundingClientRect();qn.style.position='fixed';qn.style.left=Math.max(10,Math.min(vw-r.width-10,il+e.clientX-sx))+'px';qn.style.top=Math.max(10,Math.min(vh-r.height-10,it+e.clientY-sy))+'px';e.preventDefault();});
    document.addEventListener('mouseup',()=>{drag=false;qn.classList.remove('dragging');});
    qn.addEventListener('dblclick',()=>{qn.style.position='';qn.style.left='';qn.style.top='';});
    qn.querySelectorAll('.quick-nav-item').forEach(a=>{a.addEventListener('click',e=>{const t=document.querySelector(a.getAttribute('href'));if(t){e.preventDefault();t.scrollIntoView({behavior:'smooth'});}});});
}

setTimeout(()=>document.querySelectorAll('.alert').forEach(el=>bootstrap.Alert.getOrCreateInstance(el).close()),6000);
</script>
</body>
</html>