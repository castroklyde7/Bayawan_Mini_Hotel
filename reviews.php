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

// ── Active booking check ───────────────────────────────────────────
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

$hour = (int)date('H');
$greeting = $hour < 12 ? 'Good Morning' : ($hour < 17 ? 'Good Afternoon' : 'Good Evening');

// ══════════════════════════════════════════════════════════════════
// POST: Submit Review
// ══════════════════════════════════════════════════════════════════
if (isset($_POST['submit_review'])) {
    $booking_id  = (int)$_POST['booking_id'];
    $room_id     = (int)$_POST['room_id'];
    $rating      = floatval($_POST['rating']);
    $title       = trim($_POST['review_title'] ?? '');
    $comment     = trim($_POST['review_comment'] ?? '');
    $pros        = trim($_POST['pros'] ?? '');
    $cons        = trim($_POST['cons'] ?? '');
    $cleanliness = (int)$_POST['cleanliness'];
    $service     = (int)$_POST['service'];
    $value       = (int)$_POST['value'];
    $location    = (int)$_POST['location'];
    $comfort     = (int)$_POST['comfort'];
    $amenities   = (int)$_POST['amenities'];

    // Validate booking belongs to this user and is checked_out
    $bookingStmt = $pdo->prepare("
        SELECT b.*, r.room_type, r.room_number
        FROM bookings b
        LEFT JOIN rooms r ON b.room_id = r.id
        WHERE b.id = ? AND b.user_id = ? AND b.status = 'checked_out'
    ");
    $bookingStmt->execute([$booking_id, $_SESSION['user_id']]);
    $booking = $bookingStmt->fetch();

    if (!$booking) {
        $_SESSION['error_message'] = "You can only review completed stays.";
        header("Location: reviews.php"); exit;
    }

    // Check for duplicate review
    $dupStmt = $pdo->prepare("SELECT id FROM reviews WHERE booking_id = ?");
    $dupStmt->execute([$booking_id]);
    if ($dupStmt->fetch()) {
        $_SESSION['error_message'] = "You have already reviewed this booking.";
        header("Location: reviews.php"); exit;
    }

    try {
        $pdo->beginTransaction();

        // Handle image uploads
        $uploadedImages = [];
        if (!empty($_FILES['review_images']['name'][0])) {
            $targetDir = "uploads/reviews/";
            if (!file_exists($targetDir)) mkdir($targetDir, 0777, true);

            foreach ($_FILES['review_images']['tmp_name'] as $key => $tmp_name) {
                if ($_FILES['review_images']['error'][$key] === UPLOAD_ERR_OK) {
                    $ext      = strtolower(pathinfo($_FILES['review_images']['name'][$key], PATHINFO_EXTENSION));
                    $allowed  = ['jpg','jpeg','png','webp','gif'];
                    if (!in_array($ext, $allowed)) continue;
                    if ($_FILES['review_images']['size'][$key] > 5 * 1024 * 1024) continue;
                    $fileName   = time() . '_' . $key . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                    $targetFile = $targetDir . $fileName;
                    if (move_uploaded_file($tmp_name, $targetFile)) {
                        $uploadedImages[] = $targetFile;
                    }
                }
            }
        }

        $reviewStmt = $pdo->prepare("
            INSERT INTO reviews (
                booking_id, user_id, room_id, rating, title, comment, pros, cons,
                cleanliness_rating, service_rating, value_rating, location_rating,
                comfort_rating, amenities_rating, stay_date, room_type, is_verified, images
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)
        ");
        $reviewStmt->execute([
            $booking_id, $_SESSION['user_id'], $room_id, $rating, $title, $comment, $pros, $cons,
            $cleanliness, $service, $value, $location, $comfort, $amenities,
            $booking['check_in'], $booking['room_type'],
            !empty($uploadedImages) ? json_encode($uploadedImages) : null
        ]);

        $reviewId = $pdo->lastInsertId();

        // Notify all admins
        $admins = $pdo->query("SELECT id FROM users WHERE role = 'admin'")->fetchAll();
        foreach ($admins as $admin) {
            $pdo->prepare("
                INSERT INTO notifications (user_id, type, title, message, link)
                VALUES (?, 'review', 'New Review Submitted', ?, ?)
            ")->execute([
                $admin['id'],
                "New review by {$user['full_name']} for Room {$booking['room_number']}.",
                "admin/reviews.php?id={$reviewId}"
            ]);
        }

        // Confirm to user
        $pdo->prepare("
            INSERT INTO notifications (user_id, type, title, message, link)
            VALUES (?, 'review', 'Review Submitted', 'Thank you! Your review has been submitted for approval.', 'reviews.php')
        ")->execute([$_SESSION['user_id']]);

        $pdo->commit();
        $_SESSION['success_message'] = "Thank you for your review! It will appear after admin approval.";
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Review submit error: " . $e->getMessage());
        $_SESSION['error_message'] = "Error submitting review. Please try again.";
    }

    header("Location: reviews.php"); exit;
}

// ══════════════════════════════════════════════════════════════════
// GET: Vote on review
// ══════════════════════════════════════════════════════════════════
if (isset($_GET['vote'], $_GET['id'], $_GET['type'])) {
    $reviewId = (int)$_GET['id'];
    $voteType = $_GET['type'] === 'helpful' ? 'helpful' : 'not_helpful';

    $checkVote = $pdo->prepare("SELECT id, vote_type FROM review_votes WHERE review_id = ? AND user_id = ?");
    $checkVote->execute([$reviewId, $_SESSION['user_id']]);
    $existing = $checkVote->fetch();

    if ($existing) {
        if ($existing['vote_type'] !== $voteType) {
            $pdo->prepare("UPDATE review_votes SET vote_type = ? WHERE id = ?")->execute([$voteType, $existing['id']]);
            if ($voteType === 'helpful') {
                $pdo->prepare("UPDATE reviews SET helpful_votes = helpful_votes + 1, not_helpful_votes = GREATEST(0, not_helpful_votes - 1) WHERE id = ?")->execute([$reviewId]);
            } else {
                $pdo->prepare("UPDATE reviews SET helpful_votes = GREATEST(0, helpful_votes - 1), not_helpful_votes = not_helpful_votes + 1 WHERE id = ?")->execute([$reviewId]);
            }
            $_SESSION['success_message'] = "Your vote has been updated.";
        } else {
            $_SESSION['error_message'] = "You have already voted this way.";
        }
    } else {
        $pdo->prepare("INSERT INTO review_votes (review_id, user_id, vote_type) VALUES (?, ?, ?)")->execute([$reviewId, $_SESSION['user_id'], $voteType]);
        $col = $voteType === 'helpful' ? 'helpful_votes' : 'not_helpful_votes';
        $pdo->prepare("UPDATE reviews SET $col = $col + 1 WHERE id = ?")->execute([$reviewId]);
        $_SESSION['success_message'] = "Thank you for your feedback!";
    }

    $redirect = 'reviews.php' . (isset($_GET['page']) && $_GET['page'] > 1 ? '?page=' . (int)$_GET['page'] : '');
    header("Location: $redirect"); exit;
}

// ══════════════════════════════════════════════════════════════════
// POST: Report review
// ══════════════════════════════════════════════════════════════════
if (isset($_POST['report_review'])) {
    $reviewId = (int)$_POST['review_id'];
    $reason   = $_POST['report_reason'];
    $comment  = trim($_POST['report_comment'] ?? '');

    $checkReport = $pdo->prepare("SELECT id FROM review_reports WHERE review_id = ? AND user_id = ?");
    $checkReport->execute([$reviewId, $_SESSION['user_id']]);

    if (!$checkReport->fetch()) {
        $pdo->prepare("INSERT INTO review_reports (review_id, user_id, reason, comment, status) VALUES (?, ?, ?, ?, 'pending')")
            ->execute([$reviewId, $_SESSION['user_id'], $reason, $comment]);

        $admins = $pdo->query("SELECT id FROM users WHERE role = 'admin'")->fetchAll();
        foreach ($admins as $admin) {
            $pdo->prepare("INSERT INTO notifications (user_id, type, title, message, link) VALUES (?, 'review', 'Review Reported', ?, 'admin/reviews.php')")
                ->execute([$admin['id'], "A review was reported: {$reason}"]);
        }
        $_SESSION['success_message'] = "Thank you for reporting. Our team will review it.";
    } else {
        $_SESSION['error_message'] = "You have already reported this review.";
    }

    header("Location: reviews.php" . (isset($_GET['page']) ? '?page=' . (int)$_GET['page'] : '')); exit;
}

// ══════════════════════════════════════════════════════════════════
// Data: Pending reviews (checked_out bookings with no review yet)
// ══════════════════════════════════════════════════════════════════
$pendingStmt = $pdo->prepare("
    SELECT b.id, b.check_in, b.check_out, b.room_id,
           r.room_number, r.room_type
    FROM bookings b
    LEFT JOIN rooms r ON b.room_id = r.id
    WHERE b.user_id = ?
    AND b.status = 'checked_out'
    AND NOT EXISTS (SELECT 1 FROM reviews rv WHERE rv.booking_id = b.id)
    ORDER BY b.check_out DESC
");
$pendingStmt->execute([$_SESSION['user_id']]);
$pendingReviews = $pendingStmt->fetchAll();

// ══════════════════════════════════════════════════════════════════
// Data: Room types for filter dropdown
// ══════════════════════════════════════════════════════════════════
$roomTypes = $pdo->query("
    SELECT DISTINCT room_type FROM reviews WHERE is_approved = 1 ORDER BY room_type
")->fetchAll();

// ══════════════════════════════════════════════════════════════════
// Data: Filter + sort params
// ══════════════════════════════════════════════════════════════════
$filter   = $_GET['filter']    ?? 'approved';
$sort     = $_GET['sort']      ?? 'recent';
$roomType = $_GET['room_type'] ?? '';
$rating   = isset($_GET['rating']) ? (int)$_GET['rating'] : 0;
$page     = isset($_GET['page'])   ? max(1, (int)$_GET['page']) : 1;
$perPage  = 6;

$whereConditions = ["r.is_approved = 1"];
$params = [];

if ($filter === 'my_reviews') {
    $whereConditions[] = "r.user_id = ?";
    $params[] = $_SESSION['user_id'];
}
if (!empty($roomType)) {
    $whereConditions[] = "r.room_type = ?";
    $params[] = $roomType;
}
if ($rating > 0) {
    $whereConditions[] = "FLOOR(r.rating) = ?";
    $params[] = $rating;
}

$whereClause = implode(" AND ", $whereConditions);

// Total count
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM reviews r WHERE $whereClause");
$countStmt->execute($params);
$totalReviews = (int)$countStmt->fetchColumn();
$totalPages   = max(1, ceil($totalReviews / $perPage));
$page         = min($page, $totalPages);
$offset       = ($page - 1) * $perPage;

$orderBy = match($sort) {
    'highest' => 'r.rating DESC',
    'lowest'  => 'r.rating ASC',
    'helpful' => 'r.helpful_votes DESC, r.created_at DESC',
    default   => 'r.created_at DESC'
};

// ══════════════════════════════════════════════════════════════════
// Data: Reviews (use positional params to avoid named param conflicts)
// ══════════════════════════════════════════════════════════════════
$reviewQuery = "
    SELECT r.*,
           u.full_name, u.profile_image,
           rm.room_number,
           (SELECT COUNT(*) FROM review_votes WHERE review_id = r.id AND vote_type = 'helpful')     AS helpful_count,
           (SELECT COUNT(*) FROM review_votes WHERE review_id = r.id AND vote_type = 'not_helpful') AS not_helpful_count,
           (SELECT vote_type FROM review_votes WHERE review_id = r.id AND user_id = ?)              AS user_vote,
           (SELECT id        FROM review_reports  WHERE review_id = r.id AND user_id = ?)              AS user_reported
    FROM reviews r
    JOIN users u   ON r.user_id  = u.id
    LEFT JOIN rooms rm ON r.room_id = rm.id
    WHERE $whereClause
    ORDER BY $orderBy
    LIMIT ? OFFSET ?
";

$reviewsStmt = $pdo->prepare($reviewQuery);
// Build final param array: user_id x2 first, then filter params, then limit/offset
$finalParams = array_merge(
    [$_SESSION['user_id'], $_SESSION['user_id']],
    $params,
    [$perPage, $offset]
);
$reviewsStmt->execute($finalParams);
$reviews = $reviewsStmt->fetchAll();

// ══════════════════════════════════════════════════════════════════
// Data: User stats
// ══════════════════════════════════════════════════════════════════
$userStatsStmt = $pdo->prepare("
    SELECT COUNT(*) as total_reviews,
           AVG(rating) as avg_rating,
           SUM(helpful_votes) as total_helpful
    FROM reviews
    WHERE user_id = ? AND is_approved = 1
");
$userStatsStmt->execute([$_SESSION['user_id']]);
$userStats = $userStatsStmt->fetch();

$flashSuccess = $_SESSION['success_message'] ?? '';
$flashError   = $_SESSION['error_message']   ?? '';
unset($_SESSION['success_message'], $_SESSION['error_message']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Reviews - Bayawan Mini Hotel</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root {
      --primary:#e67e22; --primary-dark:#d35400; --primary-light:#f39c12;
      --secondary:#2c3e50; --secondary-dark:#1a252f; --secondary-light:#34495e;
      --success:#27ae60; --danger:#e74c3c; --warning:#f39c12; --info:#3498db;
    }
    body { background:linear-gradient(135deg,rgba(0,0,0,.7),rgba(0,0,0,.5)),url('pics/new.jpg') center/cover no-repeat fixed; min-height:100vh; font-family:'Inter',sans-serif; }
    .navbar { position:relative; z-index:1060; }
    .dropdown-menu { background:rgba(26,37,47,.95); backdrop-filter:blur(10px); border:1px solid rgba(255,255,255,.1); border-radius:16px; padding:.8rem; margin-top:.5rem; z-index:1080!important; }
    .dropdown-item { color:rgba(255,255,255,.85); padding:.7rem 1.2rem; border-radius:12px; transition:all .3s; font-weight:500; }
    .dropdown-item:hover { background:rgba(230,126,34,.15); color:#fff; transform:translateX(5px); }
    .dropdown-item i { color:var(--primary); width:1.5rem; }
    .dropdown-divider { border-top:1px solid rgba(255,255,255,.1); margin:.5rem 0; }

    .hero { position:relative; min-height:20vh; display:flex; align-items:center; justify-content:center; text-align:center; color:#fff; margin-bottom:1rem; }
    .hero::before { content:""; position:absolute; inset:0; background:linear-gradient(to bottom,rgba(0,0,0,.3),rgba(0,0,0,.5)); pointer-events:none; }
    .hero-content { position:relative; z-index:2; max-width:800px; padding:2rem; }
    .hero h1 { font-size:2.5rem; font-weight:800; text-shadow:2px 2px 20px rgba(0,0,0,.3); }
    .hero-badge { background:rgba(230,126,34,.2); backdrop-filter:blur(10px); padding:.5rem 1.5rem; border-radius:50px; display:inline-block; margin-bottom:1rem; border:1px solid rgba(255,255,255,.15); font-weight:500; }
    .active-stay-badge { background:rgba(230,126,34,.2); backdrop-filter:blur(10px); padding:.5rem 1.5rem; border-radius:50px; display:inline-block; margin-top:1rem; border:1px solid rgba(255,255,255,.15); font-weight:500; color:#fff; }

    .quick-nav { background:rgba(20,30,40,.95)!important; backdrop-filter:blur(10px); border-radius:60px; padding:.6rem; margin:1.5rem auto 2rem; max-width:900px; display:flex; justify-content:center; flex-wrap:wrap; gap:.4rem; border:1px solid rgba(255,255,255,.25); position:sticky; top:10px; z-index:1050; cursor:move; user-select:none; box-shadow:0 10px 30px rgba(0,0,0,.5); }
    .quick-nav-item { color:#fff; padding:.7rem 1.8rem; border-radius:50px; text-decoration:none; font-weight:700; font-size:.95rem; display:inline-flex; align-items:center; gap:8px; transition:all .3s; }
    .quick-nav-item i { color:var(--primary); font-size:1.1rem; }
    .quick-nav-item:hover { background:var(--primary); color:#fff; transform:translateY(-2px); }
    .quick-nav-item:hover i { color:#fff; }

    /* Review cards */
    .review-card { background:#fff; border-radius:20px; padding:1.5rem; box-shadow:0 10px 25px rgba(0,0,0,.07); transition:all .3s; border:1px solid rgba(0,0,0,.05); height:100%; display:flex; flex-direction:column; }
    .review-card:hover { transform:translateY(-5px); box-shadow:0 20px 40px rgba(230,126,34,.15); }
    .review-avatar { width:50px; height:50px; background:linear-gradient(135deg,var(--primary),var(--primary-dark)); border-radius:50%; display:flex; align-items:center; justify-content:center; color:#fff; font-weight:700; font-size:1.2rem; flex-shrink:0; overflow:hidden; }
    .review-avatar img { width:100%; height:100%; object-fit:cover; }
    .review-rating { color:var(--warning); font-size:1.05rem; }
    .review-title { font-weight:700; color:#343a40; margin:.5rem 0 .3rem; }
    .review-text { color:#6c757d; line-height:1.65; font-size:.95rem; flex-grow:1; }
    .review-pros { background:rgba(39,174,96,.08); border-left:4px solid var(--success); padding:.7rem; border-radius:8px; margin:.8rem 0; }
    .review-cons { background:rgba(231,76,60,.08); border-left:4px solid var(--danger); padding:.7rem; border-radius:8px; margin:.8rem 0; }
    .review-images { display:flex; gap:8px; overflow-x:auto; padding:.8rem 0; }
    .review-image { width:90px; height:90px; object-fit:cover; border-radius:10px; cursor:pointer; transition:all .3s; flex-shrink:0; }
    .review-image:hover { transform:scale(1.06); box-shadow:0 8px 20px rgba(0,0,0,.2); }
    .staff-response { background:rgba(52,152,219,.08); border-radius:12px; padding:.9rem; margin-top:.8rem; border-left:4px solid var(--info); }

    /* Pending cards */
    .pending-card { background:rgba(255,255,255,.1); border:2px dashed var(--warning); border-radius:20px; padding:1.5rem; margin-bottom:1.2rem; transition:all .3s; }
    .pending-card:hover { background:rgba(255,255,255,.15); }

    /* Stats card */
    .stats-card { background:linear-gradient(135deg,var(--secondary),var(--secondary-dark)); border-radius:20px; padding:2rem; color:#fff; text-align:center; box-shadow:0 15px 35px rgba(0,0,0,.2); }
    .stats-card .stat-value { font-size:3rem; font-weight:800; color:var(--primary); }
    .stats-card .stat-label { font-size:.85rem; opacity:.8; text-transform:uppercase; letter-spacing:.5px; margin-top:.3rem; }

    /* Filter bar */
    .filter-section { background:rgba(255,255,255,.1); backdrop-filter:blur(10px); border-radius:20px; padding:1.5rem; margin-bottom:2rem; border:1px solid rgba(255,255,255,.1); }
    .filter-section .form-control, .filter-section .form-select { background:rgba(255,255,255,.15); border:1px solid rgba(255,255,255,.2); color:#fff; border-radius:12px; }
    .filter-section .form-control:focus, .filter-section .form-select:focus { background:rgba(255,255,255,.22); border-color:var(--primary); color:#fff; }
    .filter-section .form-control::placeholder { color:rgba(255,255,255,.5); }
    .filter-section .form-select option { background:var(--secondary-dark); color:#fff; }
    .filter-section label { color:rgba(255,255,255,.8); font-size:.85rem; font-weight:600; margin-bottom:.3rem; }

    /* Vote buttons */
    .vote-btn { background:transparent; border:2px solid #dee2e6; color:#6c757d; padding:.35rem .9rem; border-radius:50px; font-size:.82rem; font-weight:600; transition:all .3s; cursor:pointer; }
    .vote-btn:hover { border-color:var(--success); color:var(--success); }
    .vote-btn.active { background:var(--success); border-color:var(--success); color:#fff; }
    .vote-btn.not-helpful:hover { border-color:var(--danger); color:var(--danger); }
    .vote-btn.not-helpful.active { background:var(--danger); border-color:var(--danger); color:#fff; }
    .report-btn { background:transparent; border:none; color:#adb5bd; font-size:.8rem; transition:all .3s; cursor:pointer; padding:.2rem .5rem; }
    .report-btn:hover { color:var(--danger); }

    /* Rating stars input */
    .rating-stars-input { display:flex; flex-direction:row-reverse; justify-content:flex-end; gap:4px; }
    .rating-stars-input input { display:none; }
    .rating-stars-input label { font-size:2rem; color:#ced4da; cursor:pointer; transition:all .2s; }
    .rating-stars-input label:hover, .rating-stars-input label:hover ~ label, .rating-stars-input input:checked ~ label { color:var(--warning); }

    /* Sub-rating rows */
    .sub-rating-row { display:flex; align-items:center; gap:1rem; margin-bottom:.5rem; }
    .sub-rating-row label { min-width:130px; font-size:.85rem; font-weight:600; color:#495057; }
    .sub-rating-select { flex:1; border-radius:10px; }

    /* Pagination */
    .pagination { gap:4px; }
    .page-link { background:rgba(255,255,255,.15); border:1px solid rgba(255,255,255,.2); color:#fff; border-radius:50px!important; padding:.5rem 1rem; transition:all .3s; }
    .page-link:hover { background:var(--primary); border-color:var(--primary); color:#fff; }
    .page-item.active .page-link { background:var(--primary); border-color:var(--primary); }
    .page-item.disabled .page-link { opacity:.4; }

    /* Buttons */
    .btn { border-radius:50px; font-weight:600; transition:all .3s; }
    .btn-primary { background:linear-gradient(135deg,var(--primary),var(--primary-dark)); border:none; }
    .btn-primary:hover { transform:translateY(-2px); box-shadow:0 10px 25px rgba(230,126,34,.4); }
    .btn-outline-light { border:2px solid rgba(255,255,255,.5); color:#fff; }
    .btn-outline-light:hover { background:#fff; color:var(--secondary-dark); }
    .btn-food { background:linear-gradient(135deg,var(--primary),var(--primary-dark)); border:none; color:#fff; }
    .btn-food:hover { transform:translateY(-2px); color:#fff; }

    /* Modals */
    .modal-content { background:rgba(255,255,255,.97); border:none; border-radius:24px; }
    .modal-header { border-radius:24px 24px 0 0; border-bottom:none; }
    .modal-header.bg-primary { background:linear-gradient(135deg,var(--primary),var(--primary-dark))!important; }
    .modal-header.bg-warning { background:linear-gradient(135deg,#f39c12,#e67e22)!important; }
    .modal-header .btn-close { filter:brightness(0) invert(1); }

    /* Empty state */
    .empty-state { text-align:center; padding:4rem 2rem; }
    .empty-state i { font-size:4rem; color:rgba(255,255,255,.3); margin-bottom:1rem; }

    /* No-review approved badge */
    .approved-badge { background:rgba(39,174,96,.15); border:1px solid rgba(39,174,96,.3); color:#2ecc71; padding:.2rem .7rem; border-radius:50px; font-size:.75rem; font-weight:600; }
    .pending-approval-badge { background:rgba(243,156,18,.15); border:1px solid rgba(243,156,18,.3); color:#f39c12; padding:.2rem .7rem; border-radius:50px; font-size:.75rem; font-weight:600; }

    .developer-credit { text-align:center; margin:4rem auto 3rem; color:rgba(255,255,255,.65); font-size:.9rem; padding-top:1.5rem; border-top:1px solid rgba(255,255,255,.1); max-width:800px; }
    .developer-credit i.bi-heart-fill { color:var(--danger); animation:heartbeat 1.5s ease infinite; }
    .developer-credit strong { color:var(--primary); }
    @keyframes heartbeat { 0%,100%{transform:scale(1)} 25%{transform:scale(1.1)} 35%{transform:scale(1.15)} 45%{transform:scale(1.1)} }

    @media(max-width:768px) {
      .hero h1 { font-size:2rem; }
      .quick-nav-item { padding:.5rem 1rem; font-size:.85rem; }
      .review-card { padding:1.1rem; }
    }
  </style>
</head>
<body>

<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand fw-bold" href="dashboard.php"><i class="bi bi-building me-2"></i>BAYAWAN MINI HOTEL</a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav"><span class="navbar-toggler-icon"></span></button>
    <div class="collapse navbar-collapse" id="navbarNav">
      <div class="navbar-nav ms-auto align-items-center">
        <div class="nav-item position-relative me-2">
          <a class="nav-link" href="notifications.php"><i class="bi bi-bell"></i>
            <?php if($notificationCount>0):?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.6rem;"><?=$notificationCount?></span><?php endif;?>
          </a>
        </div>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle active" href="#" role="button" data-bs-toggle="dropdown"><i class="bi bi-grid-3x3-gap-fill me-1"></i>Management</a>
          <ul class="dropdown-menu dropdown-menu-end">
            <?php if($_SESSION['role']==='admin'):?><li><a class="dropdown-item" href="admin/index.php"><i class="bi bi-shield-lock me-2"></i>Admin Panel</a></li><li><hr class="dropdown-divider"></li><?php endif;?>
            <li><a class="dropdown-item" href="dashboard.php"><i class="bi bi-speedometer2 me-2"></i>Dashboard</a></li>
            <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
            <?php if($hasActiveBooking):?><li><a class="dropdown-item" href="foods.php"><i class="bi bi-egg-fried me-2"></i>Foods <span class="badge ms-1" style="background:var(--primary);color:#fff;font-size:.7rem;">Active</span></a></li><?php endif;?>
            <li><a class="dropdown-item" href="my-bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings</a></li>
            <li><a class="dropdown-item" href="messages.php"><i class="bi bi-envelope me-2"></i>Messages <?php if($unreadCount>0):?><span class="badge bg-danger rounded-pill float-end"><?=$unreadCount?></span><?php endif;?></a></li>
            <li><a class="dropdown-item active" href="reviews.php"><i class="bi bi-star me-2"></i>Reviews</a></li>
            <li><a class="dropdown-item" href="profile.php"><i class="bi bi-person me-2"></i>Profile</a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item text-danger" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
          </ul>
        </div>
      </div>
    </div>
  </div>
</nav>

<section class="hero">
  <div class="hero-content">
    <div class="hero-badge"><i class="bi bi-star me-2"></i><?=$greeting?>, <?=htmlspecialchars(explode(' ',$user['full_name'])[0])?>!</div>
    <h1 class="display-4 fw-bold">My Reviews</h1>
    <p class="lead">Share your experience and read what others say about Bayawan Mini Hotel</p>
    <?php if($hasActiveBooking && isset($activeBooking)):?>
      <div class="active-stay-badge"><i class="bi bi-check-circle-fill me-2" style="color:var(--primary)"></i>Checked in · Room <?=htmlspecialchars($activeBooking['room_number']??'')?></div>
    <?php endif;?>
  </div>
</section>

<div class="container mt-4 pb-5">

  <!-- Quick Nav -->
  <div class="quick-nav" id="quickNav">
    <?php if(!empty($pendingReviews)):?><a href="#pending" class="quick-nav-item"><i class="bi bi-pencil-square"></i> Write Review <span class="badge bg-warning ms-1" style="font-size:.7rem;"><?=count($pendingReviews)?></span></a><?php endif;?>
    <a href="#reviews"  class="quick-nav-item"><i class="bi bi-star"></i> All Reviews</a>
    <?php if($filter==='my_reviews' && $userStats['total_reviews']>0):?><a href="#stats" class="quick-nav-item"><i class="bi bi-graph-up"></i> My Stats</a><?php endif;?>
    <a href="dashboard.php" class="quick-nav-item"><i class="bi bi-arrow-left"></i> Dashboard</a>
  </div>

  <!-- Flash messages -->
  <?php if($flashSuccess):?>
    <div class="alert alert-success alert-dismissible fade show"><i class="bi bi-check-circle-fill me-2"></i><?=htmlspecialchars($flashSuccess)?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
  <?php endif;?>
  <?php if($flashError):?>
    <div class="alert alert-danger alert-dismissible fade show"><i class="bi bi-exclamation-triangle-fill me-2"></i><?=htmlspecialchars($flashError)?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
  <?php endif;?>

  <!-- ── Pending Reviews ── -->
  <?php if(!empty($pendingReviews)):?>
  <div id="pending" class="mb-5">
    <h3 class="text-white mb-4 fw-bold"><i class="bi bi-pencil-square me-2"></i>Pending Reviews
      <span class="badge bg-warning ms-2" style="font-size:.9rem;"><?=count($pendingReviews)?></span>
    </h3>
    <div class="row g-3">
      <?php foreach($pendingReviews as $b):?>
        <div class="col-md-6 col-lg-4">
          <div class="pending-card">
            <div class="d-flex justify-content-between align-items-start gap-3">
              <div>
                <h5 class="text-white fw-bold mb-1">Room <?=htmlspecialchars($b['room_number']??'N/A')?></h5>
                <p class="mb-1" style="color:rgba(255,255,255,.7);font-size:.9rem;"><i class="bi bi-door-open me-1"></i><?=ucfirst(htmlspecialchars($b['room_type']??''))?></p>
                <p class="mb-2" style="color:rgba(255,255,255,.6);font-size:.85rem;"><i class="bi bi-calendar3 me-1"></i><?=date('M d, Y',strtotime($b['check_in']))?> – <?=date('M d, Y',strtotime($b['check_out']))?></p>
                <span class="badge bg-warning text-dark">Awaiting Your Review</span>
              </div>
              <button class="btn btn-primary btn-sm flex-shrink-0"
                      onclick="openReviewModal(<?=$b['id']?>, <?=$b['room_id']?>, '<?=htmlspecialchars(addslashes($b['room_number']))?>')">
                <i class="bi bi-star me-1"></i>Write
              </button>
            </div>
          </div>
        </div>
      <?php endforeach;?>
    </div>
  </div>
  <?php else:?>
  <!-- No pending — show info if user has completed stays -->
  <div id="pending"></div>
  <?php endif;?>

  <!-- ── Filters ── -->
  <div class="filter-section">
    <form method="GET" class="row g-3 align-items-end">
      <div class="col-md-3">
        <label>Filter</label>
        <select name="filter" class="form-select">
          <option value="approved" <?=$filter==='approved'?'selected':''?>>All Approved Reviews</option>
          <option value="my_reviews" <?=$filter==='my_reviews'?'selected':''?>>My Reviews Only</option>
        </select>
      </div>
      <div class="col-md-3">
        <label>Room Type</label>
        <select name="room_type" class="form-select">
          <option value="">All Room Types</option>
          <?php foreach($roomTypes as $rt):?>
            <option value="<?=htmlspecialchars($rt['room_type'])?>" <?=$roomType===$rt['room_type']?'selected':''?>><?=htmlspecialchars(ucfirst($rt['room_type']))?></option>
          <?php endforeach;?>
        </select>
      </div>
      <div class="col-md-2">
        <label>Rating</label>
        <select name="rating" class="form-select">
          <option value="0">All Ratings</option>
          <?php for($s=5;$s>=1;$s--):?><option value="<?=$s?>" <?=$rating===$s?'selected':''?>><?=$s?> Stars</option><?php endfor;?>
        </select>
      </div>
      <div class="col-md-2">
        <label>Sort By</label>
        <select name="sort" class="form-select">
          <option value="recent"  <?=$sort==='recent'? 'selected':''?>>Most Recent</option>
          <option value="highest" <?=$sort==='highest'?'selected':''?>>Highest Rated</option>
          <option value="lowest"  <?=$sort==='lowest'? 'selected':''?>>Lowest Rated</option>
          <option value="helpful" <?=$sort==='helpful'?'selected':''?>>Most Helpful</option>
        </select>
      </div>
      <div class="col-md-2">
        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-funnel me-1"></i>Filter</button>
      </div>
    </form>
  </div>

  <!-- ── My Stats ── -->
  <?php if($filter==='my_reviews' && $userStats['total_reviews']>0):?>
  <div id="stats" class="stats-card mb-5">
    <div class="row text-center">
      <div class="col-4"><div class="stat-value"><?=$userStats['total_reviews']?></div><div class="stat-label">Reviews Written</div></div>
      <div class="col-4"><div class="stat-value"><?=number_format($userStats['avg_rating'],1)?></div><div class="stat-label">Avg Rating</div></div>
      <div class="col-4"><div class="stat-value"><?=$userStats['total_helpful']??0?></div><div class="stat-label">Helpful Votes</div></div>
    </div>
  </div>
  <?php endif;?>

  <!-- ── Reviews Grid ── -->
  <div id="reviews">
    <div class="d-flex justify-content-between align-items-center mb-4">
      <h3 class="text-white fw-bold mb-0">
        <i class="bi bi-star-fill me-2" style="color:var(--primary)"></i>
        <?=$filter==='my_reviews'?'My Reviews':'Guest Reviews'?>
      </h3>
      <span class="badge" style="background:rgba(255,255,255,.2);color:#fff;padding:.5rem 1rem;border-radius:50px;font-size:.9rem;">
        <?=$totalReviews?> review<?=$totalReviews!==1?'s':''?>
      </span>
    </div>

    <?php if(empty($reviews)):?>
      <div class="empty-state">
        <i class="bi bi-star d-block"></i>
        <h5 class="text-white mt-3">No reviews found</h5>
        <p class="text-white-50"><?=$filter==='my_reviews'?'You haven\'t written any reviews yet.':'Be the first to share your experience!'?></p>
        <?php if(!empty($pendingReviews)):?><button class="btn btn-primary mt-2" onclick="document.getElementById('pending').scrollIntoView({behavior:'smooth'})"><i class="bi bi-pencil-square me-2"></i>Write a Review</button><?php endif;?>
      </div>
    <?php else:?>
      <div class="row g-4">
        <?php foreach($reviews as $review):
          $images = !empty($review['images']) ? json_decode($review['images'], true) : [];
          $isOwn  = ($review['user_id'] == $_SESSION['user_id']);
        ?>
        <div class="col-md-6 col-lg-4">
          <div class="review-card">
            <!-- Header -->
            <div class="d-flex align-items-center gap-3 mb-3">
              <div class="review-avatar">
                <?php if(!empty($review['profile_image']) && file_exists($review['profile_image'])):?>
                  <img src="<?=htmlspecialchars($review['profile_image'])?>" alt="">
                <?php else:?>
                  <?=strtoupper(substr($review['full_name'],0,1))?>
                <?php endif;?>
              </div>
              <div class="flex-grow-1 min-width-0">
                <h6 class="fw-bold mb-0" style="font-size:.95rem;"><?=htmlspecialchars($review['full_name'])?></h6>
                <small class="text-muted">Room <?=htmlspecialchars($review['room_number']??'N/A')?> &nbsp;·&nbsp; <?=ucfirst(htmlspecialchars($review['room_type']??''))?></small>
              </div>
              <?php if($isOwn):?><span class="badge bg-primary" style="font-size:.7rem;">You</span><?php endif;?>
            </div>

            <!-- Rating -->
            <div class="review-rating mb-2">
              <?php for($i=1;$i<=5;$i++): if($i<=floor($review['rating'])):?><i class="bi bi-star-fill"></i><?php elseif($i-0.5<=$review['rating']):?><i class="bi bi-star-half"></i><?php else:?><i class="bi bi-star"></i><?php endif; endfor;?>
              <small class="text-muted ms-2 fw-bold"><?=number_format($review['rating'],1)?>/5</small>
            </div>

            <!-- Title -->
            <h5 class="review-title"><?=htmlspecialchars($review['title']??'Great Stay!')?></h5>

            <!-- Comment -->
            <p class="review-text"><?=nl2br(htmlspecialchars($review['comment']))?></p>

            <!-- Pros & Cons -->
            <?php if(!empty($review['pros'])):?><div class="review-pros"><small class="text-success fw-bold"><i class="bi bi-plus-circle me-1"></i>Pros:</small><p class="mb-0 small mt-1"><?=htmlspecialchars($review['pros'])?></p></div><?php endif;?>
            <?php if(!empty($review['cons'])):?><div class="review-cons"><small class="text-danger fw-bold"><i class="bi bi-dash-circle me-1"></i>Cons:</small><p class="mb-0 small mt-1"><?=htmlspecialchars($review['cons'])?></p></div><?php endif;?>

            <!-- Images -->
            <?php if(!empty($images)):?>
              <div class="review-images">
                <?php foreach($images as $img):?>
                  <img src="<?=htmlspecialchars($img)?>" class="review-image" alt="Review photo" onclick="window.open('<?=htmlspecialchars($img)?>', '_blank')">
                <?php endforeach;?>
              </div>
            <?php endif;?>

            <!-- Staff Response -->
            <?php if(!empty($review['staff_response'])):?>
              <div class="staff-response">
                <small class="fw-bold" style="color:var(--info)"><i class="bi bi-chat me-1"></i>Staff Response</small>
                <p class="mb-0 small mt-1"><?=nl2br(htmlspecialchars($review['staff_response']))?></p>
              </div>
            <?php endif;?>

            <!-- Footer -->
            <div class="d-flex justify-content-between align-items-center mt-auto pt-3 border-top">
              <div class="d-flex gap-2">
                <button class="vote-btn <?=$review['user_vote']==='helpful'?'active':''?>"
                        onclick="location.href='?vote=1&id=<?=$review['id']?>&type=helpful<?=$page>1?'&page='.$page:''?>'">
                  <i class="bi bi-hand-thumbs-up me-1"></i><?=$review['helpful_count']?>
                </button>
                <button class="vote-btn not-helpful <?=$review['user_vote']==='not_helpful'?'active':''?>"
                        onclick="location.href='?vote=1&id=<?=$review['id']?>&type=not_helpful<?=$page>1?'&page='.$page:''?>'">
                  <i class="bi bi-hand-thumbs-down me-1"></i><?=$review['not_helpful_count']?>
                </button>
              </div>
              <?php if(!$review['user_reported'] && !$isOwn):?>
                <button class="report-btn" onclick="openReportModal(<?=$review['id']?>)"><i class="bi bi-flag me-1"></i>Report</button>
              <?php elseif($review['user_reported']):?>
                <small class="text-muted" style="font-size:.75rem;"><i class="bi bi-flag-fill me-1"></i>Reported</small>
              <?php endif;?>
            </div>
            <small class="text-muted d-block mt-2" style="font-size:.78rem;">
              <i class="bi bi-calendar3 me-1"></i><?=date('M d, Y',strtotime($review['created_at']))?>
            </small>
          </div>
        </div>
        <?php endforeach;?>
      </div>
    <?php endif;?>
  </div>

  <!-- ── Pagination ── -->
  <?php if($totalPages>1):?>
    <nav class="mt-5">
      <ul class="pagination justify-content-center flex-wrap">
        <li class="page-item <?=$page<=1?'disabled':''?>">
          <a class="page-link" href="?<?=http_build_query(array_merge($_GET,['page'=>$page-1]))?>"><i class="bi bi-chevron-left"></i></a>
        </li>
        <?php
          $start = max(1, $page - 2);
          $end   = min($totalPages, $page + 2);
          if($start > 1): ?><li class="page-item"><a class="page-link" href="?<?=http_build_query(array_merge($_GET,['page'=>1]))?>">1</a></li><?php if($start>2):?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; endif;
          for($i=$start;$i<=$end;$i++):?>
          <li class="page-item <?=$i===$page?'active':''?>">
            <a class="page-link" href="?<?=http_build_query(array_merge($_GET,['page'=>$i]))?>"><?=$i?></a>
          </li>
        <?php endfor;
          if($end<$totalPages): if($end<$totalPages-1):?><li class="page-item disabled"><span class="page-link">…</span></li><?php endif; ?><li class="page-item"><a class="page-link" href="?<?=http_build_query(array_merge($_GET,['page'=>$totalPages]))?>"><?=$totalPages?></a></li><?php endif;?>
        <li class="page-item <?=$page>=$totalPages?'disabled':''?>">
          <a class="page-link" href="?<?=http_build_query(array_merge($_GET,['page'=>$page+1]))?>"><i class="bi bi-chevron-right"></i></a>
        </li>
      </ul>
    </nav>
  <?php endif;?>

  <!-- Back -->
  <div id="back" class="text-center mt-5">
    <a href="dashboard.php" class="btn btn-outline-light btn-lg px-5 me-3"><i class="bi bi-arrow-left me-2"></i>Back to Dashboard</a>
    <?php if($hasActiveBooking):?><a href="foods.php" class="btn btn-food btn-lg px-5"><i class="bi bi-egg-fried me-2"></i>Order Food</a><?php endif;?>
  </div>

  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i> by <strong>Klyde M Castro</strong> · <?=date('Y')?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<!-- ── Review Modal ── -->
<div class="modal fade" id="reviewModal" tabindex="-1">
  <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header bg-primary text-white">
        <h5 class="modal-title"><i class="bi bi-star-fill me-2"></i>Write a Review – Room <span id="review_room_display"></span></h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <form method="POST" enctype="multipart/form-data" id="reviewForm">
        <input type="hidden" name="booking_id" id="review_booking_id">
        <input type="hidden" name="room_id"    id="review_room_id">
        <div class="modal-body">

          <!-- Overall rating -->
          <div class="mb-4 text-center">
            <label class="form-label fw-bold d-block mb-2">Overall Rating</label>
            <div class="rating-stars-input justify-content-center">
              <?php for($s=5;$s>=1;$s--):?>
                <input type="radio" name="rating" value="<?=$s?>" id="star<?=$s?>" <?=$s===5?'required':''; $s===5?'checked':''; ?>>
                <label for="star<?=$s?>"><i class="bi bi-star-fill"></i></label>
              <?php endfor;?>
            </div>
          </div>

          <!-- Title -->
          <div class="mb-3">
            <label class="form-label fw-bold">Review Title</label>
            <input type="text" class="form-control" name="review_title" placeholder="Summarize your stay in one line" required maxlength="255">
          </div>

          <!-- Category ratings -->
          <div class="mb-3">
            <label class="form-label fw-bold">Category Ratings</label>
            <?php
            $cats = ['cleanliness'=>'Cleanliness','service'=>'Service','value'=>'Value for Money','location'=>'Location','comfort'=>'Comfort','amenities'=>'Amenities'];
            foreach($cats as $field=>$label):?>
            <div class="sub-rating-row">
              <label><?=$label?></label>
              <select class="form-select sub-rating-select" name="<?=$field?>" required>
                <option value="5">5 – Excellent</option>
                <option value="4">4 – Good</option>
                <option value="3">3 – Average</option>
                <option value="2">2 – Poor</option>
                <option value="1">1 – Terrible</option>
              </select>
            </div>
            <?php endforeach;?>
          </div>

          <!-- Comment -->
          <div class="mb-3">
            <label class="form-label fw-bold">Your Review <span class="text-danger">*</span></label>
            <textarea class="form-control" name="review_comment" rows="4" placeholder="Tell us about your experience…" required minlength="20"></textarea>
            <small class="text-muted">Minimum 20 characters</small>
          </div>

          <!-- Pros & Cons -->
          <div class="row g-3 mb-3">
            <div class="col-md-6">
              <label class="form-label fw-bold">What did you like? (Pros)</label>
              <textarea class="form-control" name="pros" rows="2" placeholder="e.g., Friendly staff, clean room…" maxlength="500"></textarea>
            </div>
            <div class="col-md-6">
              <label class="form-label fw-bold">What could improve? (Cons)</label>
              <textarea class="form-control" name="cons" rows="2" placeholder="e.g., Noisy corridor…" maxlength="500"></textarea>
            </div>
          </div>

          <!-- Images -->
          <div class="mb-3">
            <label class="form-label fw-bold">Photos (Optional)</label>
            <input type="file" class="form-control" name="review_images[]" multiple accept="image/jpeg,image/png,image/webp,image/gif" id="imageInput" onchange="previewImages(this)">
            <small class="text-muted">Max 5 images · JPG, PNG, WebP · 5 MB each</small>
            <div id="imagePreview" class="d-flex flex-wrap gap-2 mt-2"></div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" name="submit_review" class="btn btn-primary"><i class="bi bi-send me-2"></i>Submit Review</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ── Report Modal ── -->
<div class="modal fade" id="reportModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-warning text-white">
        <h5 class="modal-title"><i class="bi bi-flag-fill me-2"></i>Report Review</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <form method="POST">
        <input type="hidden" name="review_id" id="report_review_id">
        <div class="modal-body">
          <div class="mb-3">
            <label class="form-label fw-bold">Reason for reporting</label>
            <select class="form-select" name="report_reason" required>
              <option value="">Select a reason…</option>
              <option value="spam">Spam</option>
              <option value="inappropriate">Inappropriate content</option>
              <option value="offensive">Offensive language</option>
              <option value="fake">Fake review</option>
              <option value="other">Other</option>
            </select>
          </div>
          <div class="mb-3">
            <label class="form-label">Additional comments (optional)</label>
            <textarea class="form-control" name="report_comment" rows="3" placeholder="Please provide more detail…" maxlength="500"></textarea>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" name="report_review" class="btn btn-warning text-dark fw-bold"><i class="bi bi-flag me-2"></i>Submit Report</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Open review modal
function openReviewModal(bookingId, roomId, roomNumber) {
    document.getElementById('review_booking_id').value = bookingId;
    document.getElementById('review_room_id').value    = roomId;
    document.getElementById('review_room_display').textContent = roomNumber;
    // Reset form
    document.getElementById('reviewForm').reset();
    document.getElementById('imagePreview').innerHTML = '';
    new bootstrap.Modal(document.getElementById('reviewModal')).show();
}

// Open report modal
function openReportModal(reviewId) {
    document.getElementById('report_review_id').value = reviewId;
    new bootstrap.Modal(document.getElementById('reportModal')).show();
}

// Image preview
function previewImages(input) {
    const container = document.getElementById('imagePreview');
    container.innerHTML = '';
    const files = Array.from(input.files).slice(0, 5);
    files.forEach(file => {
        if (!file.type.startsWith('image/')) return;
        const reader = new FileReader();
        reader.onload = e => {
            const img = document.createElement('img');
            img.src = e.target.result;
            img.style.cssText = 'width:80px;height:80px;object-fit:cover;border-radius:10px;border:2px solid #dee2e6;';
            container.appendChild(img);
        };
        reader.readAsDataURL(file);
    });
}

// Draggable quick nav
const quickNav = document.getElementById('quickNav');
let isDragging = false, startX, startY, initL, initT;
if (quickNav) {
    quickNav.addEventListener('mousedown', e => {
        if (e.target.tagName === 'A') return;
        isDragging = true;
        startX = e.clientX; startY = e.clientY;
        const r = quickNav.getBoundingClientRect();
        initL = r.left; initT = r.top;
        e.preventDefault();
    });
    document.addEventListener('mousemove', e => {
        if (!isDragging) return;
        const vw = window.innerWidth, vh = window.innerHeight;
        const r  = quickNav.getBoundingClientRect();
        quickNav.style.position = 'fixed';
        quickNav.style.left = Math.max(10, Math.min(vw - r.width  - 10, initL + e.clientX - startX)) + 'px';
        quickNav.style.top  = Math.max(10, Math.min(vh - r.height - 10, initT + e.clientY - startY)) + 'px';
        e.preventDefault();
    });
    document.addEventListener('mouseup', () => isDragging = false);
    quickNav.addEventListener('dblclick', () => {
        quickNav.style.position = ''; quickNav.style.left = ''; quickNav.style.top = '';
    });
    quickNav.querySelectorAll('.quick-nav-item[href^="#"]').forEach(a => {
        a.addEventListener('click', e => {
            const t = document.querySelector(a.getAttribute('href'));
            if (t) { e.preventDefault(); t.scrollIntoView({ behavior: 'smooth' }); }
        });
    });
}

// Auto-dismiss alerts
setTimeout(() => {
    document.querySelectorAll('.alert').forEach(a => { try { bootstrap.Alert.getOrCreateInstance(a).close(); } catch(e){} });
}, 5000);
</script>
</body>
</html>