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

// ══════════════════════════════════════════════════════════════════
// POST handlers — Reviews
// ══════════════════════════════════════════════════════════════════

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approve_review'])) {
    $review_id = (int)$_POST['review_id'];
    try {
        $pdo->prepare("UPDATE reviews SET is_approved = 1, updated_at = NOW() WHERE id = ?")->execute([$review_id]);
        $rv = $pdo->prepare("SELECT r.user_id, r.room_id, rm.room_number FROM reviews r JOIN rooms rm ON r.room_id = rm.id WHERE r.id = ?");
        $rv->execute([$review_id]);
        $rv = $rv->fetch();
        if ($rv) {
            $pdo->prepare("INSERT INTO notifications (user_id,type,title,message,link) VALUES (?,'review','Review Approved','Your review for Room ".$rv['room_number']." has been approved and published.','reviews.php')")->execute([$rv['user_id']]);
        }
        $_SESSION['review_flash'] = ['type'=>'success','message'=>"Review #$review_id approved and published."];
    } catch (Exception $e) {
        $_SESSION['review_flash'] = ['type'=>'danger','message'=>"Failed: ".$e->getMessage()];
    }
    header("Location: reviews.php?tab=reviews"); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reject_review'])) {
    $review_id  = (int)$_POST['review_id'];
    $admin_note = trim($_POST['admin_note'] ?? '');
    try {
        $pdo->prepare("UPDATE reviews SET is_approved = 0, updated_at = NOW() WHERE id = ?")->execute([$review_id]);
        $rv = $pdo->prepare("SELECT r.user_id, rm.room_number FROM reviews r JOIN rooms rm ON r.room_id = rm.id WHERE r.id = ?");
        $rv->execute([$review_id]);
        $rv = $rv->fetch();
        if ($rv) {
            $msg = "Your review for Room {$rv['room_number']} was not approved." . ($admin_note ? " Reason: $admin_note" : "");
            $pdo->prepare("INSERT INTO notifications (user_id,type,title,message,link) VALUES (?,'review','Review Not Approved',?,'reviews.php')")->execute([$rv['user_id'],$msg]);
        }
        $_SESSION['review_flash'] = ['type'=>'success','message'=>"Review #$review_id unpublished."];
    } catch (Exception $e) {
        $_SESSION['review_flash'] = ['type'=>'danger','message'=>"Failed: ".$e->getMessage()];
    }
    header("Location: reviews.php?tab=reviews"); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_featured'])) {
    $review_id = (int)$_POST['review_id'];
    $current   = (int)$_POST['current_featured'];
    $new       = $current ? 0 : 1;
    $pdo->prepare("UPDATE reviews SET is_featured = ?, updated_at = NOW() WHERE id = ?")->execute([$new, $review_id]);
    $_SESSION['review_flash'] = ['type'=>'success','message'=>"Review #$review_id ".($new?'featured':'unfeatured')."."];
    header("Location: reviews.php?tab=reviews"); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_response'])) {
    $review_id = (int)$_POST['review_id'];
    $response  = trim($_POST['staff_response'] ?? '');
    if ($response) {
        $pdo->prepare("UPDATE reviews SET staff_response=?, responded_by=?, responded_at=NOW(), updated_at=NOW() WHERE id=?")->execute([$response, $_SESSION['user_id'], $review_id]);
        $_SESSION['review_flash'] = ['type'=>'success','message'=>"Response saved for review #$review_id."];
    }
    header("Location: reviews.php?tab=reviews"); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_review'])) {
    $review_id = (int)$_POST['review_id'];
    try {
        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM review_votes   WHERE review_id=?")->execute([$review_id]);
        $pdo->prepare("DELETE FROM review_reports WHERE review_id=?")->execute([$review_id]);
        $pdo->prepare("DELETE FROM reviews WHERE id=?")->execute([$review_id]);
        $pdo->commit();
        $_SESSION['review_flash'] = ['type'=>'success','message'=>"Review #$review_id deleted."];
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['review_flash'] = ['type'=>'danger','message'=>"Delete failed: ".$e->getMessage()];
    }
    header("Location: reviews.php?tab=reviews"); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['handle_report'])) {
    $report_id = (int)$_POST['report_id'];
    $action    = $_POST['report_action'];
    $pdo->prepare("UPDATE review_reports SET status=?, processed_by=?, processed_at=NOW() WHERE id=?")->execute([$action, $_SESSION['user_id'], $report_id]);
    $_SESSION['review_flash'] = ['type'=>'success','message'=>"Report #$report_id marked as $action."];
    header("Location: reviews.php?tab=reviews"); exit;
}

// ══════════════════════════════════════════════════════════════════
// POST handlers — Feedback
// ══════════════════════════════════════════════════════════════════

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['resolve_feedback'])) {
    $fb_id      = (int)$_POST['feedback_id'];
    $admin_note = trim($_POST['admin_notes'] ?? '');
    try {
        $pdo->prepare("
            UPDATE feedback
            SET is_resolved = 1, resolved_by = ?, resolved_at = NOW(), admin_notes = ?
            WHERE id = ?
        ")->execute([$_SESSION['user_id'], $admin_note, $fb_id]);

        $fb = $pdo->prepare("SELECT user_id, subject, type FROM feedback WHERE id = ?");
        $fb->execute([$fb_id]);
        $fb = $fb->fetch();
        if ($fb && $fb['user_id']) {
            $msg = "Your {$fb['type']} \"{$fb['subject']}\" has been reviewed and resolved.";
            if ($admin_note) $msg .= " Note: {$admin_note}";
            createNotification($pdo, $fb['user_id'], 'system', 'Feedback Resolved', $msg, null);
        }
        $_SESSION['review_flash'] = ['type'=>'success','message'=>"Feedback #{$fb_id} marked as resolved and guest notified."];
    } catch (Exception $e) {
        $_SESSION['review_flash'] = ['type'=>'danger','message'=>"Error: ".$e->getMessage()];
    }
    header("Location: reviews.php?tab=feedback"); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reopen_feedback'])) {
    $fb_id = (int)$_POST['feedback_id'];
    $pdo->prepare("UPDATE feedback SET is_resolved = 0, resolved_by = NULL, resolved_at = NULL WHERE id = ?")->execute([$fb_id]);
    $_SESSION['review_flash'] = ['type'=>'success','message'=>"Feedback #{$fb_id} reopened."];
    header("Location: reviews.php?tab=feedback"); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_feedback'])) {
    $fb_id = (int)$_POST['feedback_id'];
    try {
        $pdo->prepare("DELETE FROM feedback_attachments WHERE feedback_id = ?")->execute([$fb_id]);
        $pdo->prepare("DELETE FROM feedback WHERE id = ?")->execute([$fb_id]);
        $_SESSION['review_flash'] = ['type'=>'success','message'=>"Feedback #{$fb_id} deleted."];
    } catch (Exception $e) {
        $_SESSION['review_flash'] = ['type'=>'danger','message'=>"Error: ".$e->getMessage()];
    }
    header("Location: reviews.php?tab=feedback"); exit;
}

// ══════════════════════════════════════════════════════════════════
// Active tab
// ══════════════════════════════════════════════════════════════════
$activeTab = $_GET['tab'] ?? 'reviews';

// ══════════════════════════════════════════════════════════════════
// Data — Reviews
// ══════════════════════════════════════════════════════════════════
$totalReviews    = (int)$pdo->query("SELECT COUNT(*) FROM reviews")->fetchColumn();
$pendingReviews  = (int)$pdo->query("SELECT COUNT(*) FROM reviews WHERE is_approved=0")->fetchColumn();
$approvedReviews = (int)$pdo->query("SELECT COUNT(*) FROM reviews WHERE is_approved=1")->fetchColumn();
$featuredReviews = (int)$pdo->query("SELECT COUNT(*) FROM reviews WHERE is_featured=1")->fetchColumn();
$avgRating       = $pdo->query("SELECT ROUND(AVG(rating),2) FROM reviews WHERE is_approved=1")->fetchColumn() ?? 0;
$pendingReports  = (int)$pdo->query("SELECT COUNT(*) FROM review_reports WHERE status='pending'")->fetchColumn();

$ratingDist = $pdo->query("
    SELECT FLOOR(rating) as star, COUNT(*) as cnt
    FROM reviews WHERE is_approved=1
    GROUP BY FLOOR(rating) ORDER BY star DESC
")->fetchAll();
$ratingDistMap = [];
foreach ($ratingDist as $r) $ratingDistMap[(int)$r['star']] = (int)$r['cnt'];

$subRatings = $pdo->query("
    SELECT
        ROUND(AVG(cleanliness_rating),1) as cleanliness,
        ROUND(AVG(service_rating),1) as service,
        ROUND(AVG(value_rating),1) as value,
        ROUND(AVG(location_rating),1) as location,
        ROUND(AVG(comfort_rating),1) as comfort,
        ROUND(AVG(amenities_rating),1) as amenities
    FROM reviews WHERE is_approved=1
")->fetch();

$reviewsStmt = $pdo->prepare("
    SELECT rv.*,
           u.full_name AS guest_name, u.email AS guest_email,
           r.room_number, r.room_type AS actual_room_type,
           a.full_name AS responded_by_name,
           (SELECT COUNT(*) FROM review_votes WHERE review_id=rv.id AND vote_type='helpful')     AS helpful_count,
           (SELECT COUNT(*) FROM review_votes WHERE review_id=rv.id AND vote_type='not_helpful') AS not_helpful_count,
           (SELECT COUNT(*) FROM review_reports WHERE review_id=rv.id AND status='pending')      AS pending_reports
    FROM reviews rv
    LEFT JOIN users u  ON rv.user_id     = u.id
    LEFT JOIN rooms r  ON rv.room_id     = r.id
    LEFT JOIN users a  ON rv.responded_by= a.id
    ORDER BY CASE WHEN rv.is_approved=0 THEN 1 ELSE 2 END, rv.created_at DESC
");
$reviewsStmt->execute();
$reviews = $reviewsStmt->fetchAll();

$reportsStmt = $pdo->prepare("
    SELECT rr.*,
           rv.rating, rv.comment, rv.title AS review_title,
           u_reporter.full_name AS reporter_name,
           u_author.full_name   AS author_name,
           rm.room_number
    FROM review_reports rr
    JOIN reviews rv ON rr.review_id = rv.id
    JOIN users u_reporter ON rr.user_id  = u_reporter.id
    JOIN users u_author   ON rv.user_id  = u_author.id
    JOIN rooms rm         ON rv.room_id  = rm.id
    WHERE rr.status = 'pending'
    ORDER BY rr.created_at DESC
");
$reportsStmt->execute();
$reports = $reportsStmt->fetchAll();

$reviewTrendStmt = $pdo->prepare("
    SELECT DATE_FORMAT(created_at,'%b') as month, MONTH(created_at) as mnum,
           COUNT(*) as total,
           SUM(CASE WHEN is_approved=1 THEN 1 ELSE 0 END) as approved
    FROM reviews
    WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
    GROUP BY DATE_FORMAT(created_at,'%b'), MONTH(created_at)
    ORDER BY mnum
");
$reviewTrendStmt->execute();
$reviewTrend   = $reviewTrendStmt->fetchAll();
$trendMonths   = array_column($reviewTrend,'month');
$trendTotal    = array_column($reviewTrend,'total');
$trendApproved = array_column($reviewTrend,'approved');

$ratingByRoomType = $pdo->query("
    SELECT rv.room_type, ROUND(AVG(rv.rating),2) as avg_rating, COUNT(*) as cnt
    FROM reviews rv
    WHERE rv.is_approved=1
    GROUP BY rv.room_type
    ORDER BY avg_rating DESC
")->fetchAll();

// ══════════════════════════════════════════════════════════════════
// Data — Feedback
// ══════════════════════════════════════════════════════════════════
$totalFeedback   = (int)$pdo->query("SELECT COUNT(*) FROM feedback")->fetchColumn();
$unresolvedCount = (int)$pdo->query("SELECT COUNT(*) FROM feedback WHERE is_resolved = 0")->fetchColumn();
$resolvedCount   = (int)$pdo->query("SELECT COUNT(*) FROM feedback WHERE is_resolved = 1")->fetchColumn();
$avgFbRating     = $pdo->query("SELECT ROUND(AVG(rating),1) FROM feedback WHERE rating IS NOT NULL")->fetchColumn() ?? 0;

$typeCounts = $pdo->query("
    SELECT type, COUNT(*) as cnt FROM feedback GROUP BY type
")->fetchAll(PDO::FETCH_KEY_PAIR);

$highlightId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$feedbackStmt = $pdo->prepare("
    SELECT f.*,
           u.full_name AS user_name, u.email AS user_email,
           a.full_name AS resolver_name
    FROM feedback f
    LEFT JOIN users u ON f.user_id = u.id
    LEFT JOIN users a ON f.resolved_by = a.id
    ORDER BY f.is_resolved ASC, f.created_at DESC
");
$feedbackStmt->execute();
$feedbackList = $feedbackStmt->fetchAll();

$today = date('Y-m-d');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Reviews & Feedback - Bayawan Mini Hotel Admin</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
  <style>
    :root {
      --primary:#e67e22; --primary-dark:#d35400; --primary-light:#f39c12;
      --secondary:#2c3e50; --secondary-dark:#1a252f; --secondary-light:#34495e;
      --success:#27ae60; --danger:#e74c3c; --warning:#f39c12; --info:#3498db;
    }
    body { background:linear-gradient(135deg,rgba(0,0,0,.7),rgba(0,0,0,.5)),url('../pics/new.jpg') center/cover no-repeat fixed; min-height:100vh; font-family:'Inter',sans-serif; }
    .navbar { position:relative; z-index:1060; }
    .dropdown-menu { background:rgba(26,37,47,.96); backdrop-filter:blur(10px); border:1px solid rgba(255,255,255,.1); border-radius:16px; padding:.8rem; margin-top:.5rem; z-index:1080!important; }
    .dropdown-item { color:rgba(255,255,255,.85); padding:.7rem 1.2rem; border-radius:12px; transition:all .3s; font-weight:500; }
    .dropdown-item:hover { background:rgba(230,126,34,.15); color:#fff; transform:translateX(5px); }
    .dropdown-item i { color:var(--primary); width:1.5rem; }
    .dropdown-divider { border-top:1px solid rgba(255,255,255,.1); margin:.5rem 0; }

    .hero { position:relative; min-height:22vh; display:flex; align-items:center; justify-content:center; text-align:center; color:#fff; margin-bottom:1rem; z-index:1; }
    .hero::before { content:""; position:absolute; inset:0; background:linear-gradient(to bottom,rgba(0,0,0,.3),rgba(0,0,0,.5)); pointer-events:none; }
    .hero-content { position:relative; z-index:2; max-width:800px; padding:2rem; }
    .hero h1 { font-size:2.8rem; font-weight:800; text-shadow:2px 2px 20px rgba(0,0,0,.3); }
    .hero-badge { background:rgba(230,126,34,.2); backdrop-filter:blur(10px); padding:.5rem 1.5rem; border-radius:50px; display:inline-block; margin-bottom:1rem; border:1px solid rgba(255,255,255,.15); font-weight:500; }

    /* Tab switcher */
    .tab-switcher { background:rgba(20,30,40,.9); backdrop-filter:blur(10px); border-radius:60px; padding:.5rem; display:inline-flex; gap:.3rem; border:1px solid rgba(255,255,255,.2); margin:0 auto 2rem; }
    .tab-btn { color:rgba(255,255,255,.7); padding:.7rem 2rem; border-radius:50px; text-decoration:none; font-weight:700; font-size:.95rem; display:inline-flex; align-items:center; gap:8px; transition:all .3s; border:none; background:transparent; cursor:pointer; }
    .tab-btn i { color:var(--primary); }
    .tab-btn:hover { color:#fff; background:rgba(255,255,255,.08); }
    .tab-btn.active { background:linear-gradient(135deg,var(--primary),var(--primary-dark)); color:#fff; }
    .tab-btn.active i { color:#fff; }

    .quick-nav { background:rgba(20,30,40,.95)!important; backdrop-filter:blur(10px); border-radius:60px; padding:.6rem; margin:0 auto 2rem; max-width:1100px; display:flex; justify-content:center; flex-wrap:wrap; gap:.4rem; border:1px solid rgba(255,255,255,.25); position:sticky; top:10px; z-index:1050; cursor:move; user-select:none; box-shadow:0 10px 30px rgba(0,0,0,.5); }
    .quick-nav-item { color:#fff; padding:.7rem 1.8rem; border-radius:50px; text-decoration:none; font-weight:700; font-size:.95rem; display:inline-flex; align-items:center; gap:8px; transition:all .3s; }
    .quick-nav-item i { color:var(--primary); font-size:1.1rem; }
    .quick-nav-item:hover { background:var(--primary); color:#fff; transform:translateY(-2px); }
    .quick-nav-item:hover i { color:#fff; }

    .card { background:rgba(255,255,255,.95); backdrop-filter:blur(10px); border:none; border-radius:24px; box-shadow:0 20px 40px rgba(0,0,0,.2); overflow:hidden; transition:all .3s; margin-bottom:1.5rem; }
    .card:hover { transform:translateY(-3px); box-shadow:0 30px 60px rgba(230,126,34,.2); }
    .card-header { background:linear-gradient(135deg,var(--secondary),var(--secondary-light)); color:#fff; font-weight:600; padding:1.2rem 1.5rem; border-bottom:3px solid var(--primary); }
    .card-header h5 { margin:0; display:flex; align-items:center; gap:10px; font-weight:700; }
    .card-header i { color:var(--primary); }

    .stat-card { background:rgba(255,255,255,.95); border-radius:24px; padding:2rem 1.5rem; text-align:center; transition:all .3s; border-bottom:4px solid var(--primary); box-shadow:0 15px 30px rgba(0,0,0,.1); height:100%; }
    .stat-card:hover { transform:translateY(-8px); box-shadow:0 25px 50px rgba(230,126,34,.2); }
    .stat-icon { font-size:3rem; color:var(--primary); margin-bottom:1rem; }
    .stat-value { font-size:2.5rem; font-weight:800; color:var(--primary); }
    .stat-label { color:#495057; font-weight:600; margin-top:.5rem; font-size:1rem; text-transform:uppercase; }

    .chart-card { background:#fff; border-radius:20px; padding:1.5rem; height:100%; box-shadow:0 10px 30px rgba(0,0,0,.1); }
    .chart-card-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem; }
    .chart-card-header h6 { font-weight:700; color:#343a40; margin:0; font-size:1rem; }
    .chart-container { position:relative; height:250px; width:100%; }

    .stars-display { color:#f39c12; font-size:1rem; letter-spacing:2px; }
    .stars-sm { font-size:.85rem; }
    .rating-big { font-size:4rem; font-weight:800; color:var(--primary); line-height:1; }
    .rating-bar-row { display:flex; align-items:center; gap:.8rem; margin-bottom:.5rem; }
    .rating-bar-label { min-width:30px; font-size:.85rem; color:#495057; font-weight:600; }
    .rating-bar-track { flex:1; height:8px; background:#e9ecef; border-radius:4px; overflow:hidden; }
    .rating-bar-fill { height:100%; background:linear-gradient(135deg,var(--primary),var(--primary-light)); border-radius:4px; transition:width .6s ease; }
    .rating-bar-count { min-width:30px; text-align:right; font-size:.8rem; color:#6c757d; }

    .review-card { background:#fff; border-radius:16px; padding:1.5rem; margin-bottom:1rem; box-shadow:0 5px 15px rgba(0,0,0,.08); transition:all .3s; border-left:4px solid transparent; }
    .review-card:hover { transform:translateX(4px); box-shadow:0 10px 25px rgba(0,0,0,.12); }
    .review-card.pending  { border-left-color:var(--warning); }
    .review-card.approved { border-left-color:var(--success); }
    .review-card.featured { border-left-color:#9b59b6; }
    .review-card.reported { border-left-color:var(--danger); }

    /* Feedback items */
    .feedback-item { background:#fff; border-radius:16px; padding:1.5rem; margin-bottom:1rem; box-shadow:0 5px 15px rgba(0,0,0,.08); border-left:4px solid transparent; transition:all .3s; }
    .feedback-item:hover { transform:translateX(4px); box-shadow:0 10px 25px rgba(0,0,0,.12); }
    .feedback-item.unresolved { border-left-color:var(--primary); }
    .feedback-item.resolved   { border-left-color:var(--success); opacity:.88; }
    .feedback-item.highlight  { box-shadow:0 0 0 3px var(--primary), 0 10px 25px rgba(230,126,34,.3); }
    .type-badge { display:inline-block; padding:.3rem .9rem; border-radius:50px; font-weight:600; font-size:.75rem; }
    .type-suggestion  { background:#e3f2fd; color:#1565c0; }
    .type-complaint   { background:#fce4ec; color:#b71c1c; }
    .type-compliment  { background:#e8f5e9; color:#1b5e20; }
    .type-question    { background:#fff3e0; color:#e65100; }
    .type-other       { background:#f3e5f5; color:#4a148c; }
    .fb-type-card { background:rgba(255,255,255,.95); border-radius:16px; padding:1.2rem 1rem; text-align:center; cursor:pointer; transition:all .3s; border:2px solid transparent; }
    .fb-type-card:hover { transform:translateY(-4px); border-color:var(--primary); }
    .fb-type-card.active { border-color:var(--primary); background:rgba(230,126,34,.08); }
    .fb-type-card .count { font-size:1.8rem; font-weight:800; color:var(--primary); }
    .fb-type-card .label { font-size:.8rem; font-weight:600; color:#495057; text-transform:uppercase; margin-top:.2rem; }

    .btn { border-radius:50px; font-weight:600; padding:.6rem 1.5rem; transition:all .3s; }
    .btn-primary { background:linear-gradient(135deg,var(--primary),var(--primary-dark)); border:none; }
    .btn-primary:hover { transform:translateY(-2px); box-shadow:0 10px 25px rgba(230,126,34,.4); }
    .btn-sm { padding:.35rem .9rem; font-size:.8rem; }
    .btn-outline-light { border:2px solid rgba(255,255,255,.4); color:#fff; }
    .btn-outline-light:hover { background:#fff; color:var(--secondary-dark); }

    .table th { background:linear-gradient(135deg,var(--secondary),var(--secondary-light)); color:#fff; font-weight:600; font-size:.8rem; text-transform:uppercase; padding:.9rem; border-bottom:3px solid var(--primary); }
    .table td { padding:.9rem; vertical-align:middle; border-bottom:1px solid rgba(0,0,0,.05); }
    .table tbody tr:hover { background:rgba(230,126,34,.04); }

    .filter-section { background:rgba(255,255,255,.1); backdrop-filter:blur(10px); border-radius:16px; padding:1.5rem; margin-bottom:2rem; border:1px solid rgba(255,255,255,.1); }
    .filter-section .form-control, .filter-section .form-select { border-radius:50px; background:rgba(255,255,255,.15); border:1px solid rgba(255,255,255,.2); color:#fff; }
    .filter-section .form-control:focus, .filter-section .form-select:focus { background:rgba(255,255,255,.2); border-color:var(--primary); color:#fff; }
    .filter-section .form-control::placeholder { color:rgba(255,255,255,.5); }
    .filter-section .form-select option { background:var(--secondary-dark); color:#fff; }

    .badge { padding:.4rem .9rem; border-radius:50px; font-weight:600; font-size:.75rem; }
    .badge.bg-success { background:linear-gradient(135deg,#27ae60,#2ecc71)!important; }
    .badge.bg-warning { background:linear-gradient(135deg,#f39c12,#e67e22)!important; }
    .badge.bg-danger  { background:linear-gradient(135deg,#e74c3c,#c0392b)!important; }
    .badge.bg-info    { background:linear-gradient(135deg,#3498db,#2980b9)!important; }
    .badge.bg-purple  { background:linear-gradient(135deg,#9b59b6,#8e44ad); color:#fff; }

    .modal-content { background:rgba(255,255,255,.97); border:none; border-radius:24px; }
    .modal-header { border-radius:24px 24px 0 0; border-bottom:none; }
    .modal-header.bg-danger  { background:linear-gradient(135deg,#e74c3c,#c0392b)!important; }
    .modal-header.bg-warning { background:linear-gradient(135deg,#f39c12,#e67e22)!important; }
    .modal-header.bg-success { background:linear-gradient(135deg,#27ae60,#2ecc71)!important; }
    .modal-header.bg-primary { background:linear-gradient(135deg,var(--primary),var(--primary-dark))!important; }
    .modal-header .btn-close { filter:brightness(0) invert(1); }

    #stats,#overview,#filters,#reviews-list,#reports-section,#analytics,
    #fb-stats,#fb-list { scroll-margin-top:80px; }

    .developer-credit { text-align:center; margin:3rem auto; color:rgba(255,255,255,.6); font-size:.9rem; padding-top:1.5rem; border-top:1px solid rgba(255,255,255,.1); max-width:800px; }
    .developer-credit i.bi-heart-fill { color:#e74c3c; animation:heartbeat 1.5s ease infinite; }
    .developer-credit strong { color:var(--primary); }
    @keyframes heartbeat { 0%,100%{transform:scale(1)}25%{transform:scale(1.1)}35%{transform:scale(1.15)}45%{transform:scale(1.1)} }
    @media(max-width:768px) { .hero h1{font-size:2rem;} .stat-value{font-size:2rem;} .quick-nav-item{padding:.5rem 1rem;font-size:.85rem;} .chart-container{height:200px;} .tab-btn{padding:.6rem 1.2rem;font-size:.85rem;} }
  </style>
</head>
<body>

<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand fw-bold" href="../dashboard.php"><i class="bi bi-building me-2"></i>BAYAWAN HOTEL ADMIN</a>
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
          <a class="nav-link dropdown-toggle active" href="#" role="button" data-bs-toggle="dropdown"><i class="bi bi-grid-3x3-gap-fill me-1"></i>Management</a>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item" href="messages.php"><i class="bi bi-envelope me-2"></i>Messages <?php if($unreadCount>0):?><span class="badge bg-danger float-end"><?=$unreadCount?></span><?php endif;?></a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
            <li><a class="dropdown-item" href="bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings</a></li>
            <li><a class="dropdown-item" href="food-orders.php"><i class="bi bi-egg-fried me-2"></i>Food Orders</a></li>
            <li><a class="dropdown-item" href="payments.php"><i class="bi bi-cash-stack me-2"></i>Payments</a></li>
            <li><a class="dropdown-item active" href="reviews.php"><i class="bi bi-star me-2"></i>Reviews & Feedback</a></li>
            <li><a class="dropdown-item" href="reports.php"><i class="bi bi-graph-up me-2"></i>Reports</a></li>
          </ul>
        </div>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"><i class="bi bi-person-circle me-1"></i>Admin</a>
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

<section class="hero">
  <div class="hero-content">
    <div class="hero-badge"><i class="bi bi-star me-2"></i><?=$greeting?>, Admin <?=htmlspecialchars(explode(' ',$admin['full_name'])[0])?>!</div>
    <h1 class="display-4 fw-bold">Reviews & Feedback</h1>
    <p class="lead">Moderate guest reviews, manage feedback, and track ratings</p>
  </div>
</section>

<div class="container mt-4 pb-5">

  <!-- ── Tab Switcher ── -->
  <div class="text-center mb-3">
    <div class="tab-switcher">
      <button class="tab-btn <?=$activeTab==='reviews'?'active':''?>" onclick="switchTab('reviews')">
        <i class="bi bi-star-fill"></i> Reviews
        <?php if($pendingReviews>0):?><span class="badge bg-warning ms-1" style="font-size:.7rem;"><?=$pendingReviews?></span><?php endif;?>
      </button>
      <button class="tab-btn <?=$activeTab==='feedback'?'active':''?>" onclick="switchTab('feedback')">
        <i class="bi bi-chat-dots-fill"></i> Feedback
        <?php if($unresolvedCount>0):?><span class="badge bg-danger ms-1" style="font-size:.7rem;"><?=$unresolvedCount?></span><?php endif;?>
      </button>
    </div>
  </div>

  <?php if(isset($_SESSION['review_flash'])): ?>
    <div class="alert alert-<?=$_SESSION['review_flash']['type']?> alert-dismissible fade show">
      <i class="bi bi-<?=$_SESSION['review_flash']['type']==='success'?'check-circle':'exclamation-triangle'?>-fill me-2"></i>
      <?=htmlspecialchars($_SESSION['review_flash']['message'])?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php unset($_SESSION['review_flash']); ?>
  <?php endif; ?>

  <!-- ══════════════════════════════════════════════════════════════
       REVIEWS TAB
  ═══════════════════════════════════════════════════════════════ -->
  <div id="tab-reviews" class="tab-content-panel" style="display:<?=$activeTab==='reviews'?'block':'none'?>">

    <!-- Quick nav -->
    <div class="quick-nav" id="quickNavReviews">
      <a href="#stats"           class="quick-nav-item"><i class="bi bi-graph-up"></i> Statistics</a>
      <a href="#overview"        class="quick-nav-item"><i class="bi bi-star-half"></i> Rating Overview</a>
      <a href="#filters"         class="quick-nav-item"><i class="bi bi-funnel"></i> Filters</a>
      <a href="#reviews-list"    class="quick-nav-item"><i class="bi bi-list-stars"></i> All Reviews
        <?php if($pendingReviews>0):?><span class="badge bg-warning ms-1"><?=$pendingReviews?></span><?php endif;?>
      </a>
      <?php if(count($reports)>0):?>
      <a href="#reports-section" class="quick-nav-item"><i class="bi bi-flag"></i> Reports
        <span class="badge bg-danger ms-1"><?=count($reports)?></span>
      </a>
      <?php endif;?>
      <a href="#analytics"       class="quick-nav-item"><i class="bi bi-bar-chart"></i> Analytics</a>
    </div>

    <!-- Statistics -->
    <div id="stats" class="row g-4 mb-5">
      <div class="col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-chat-square-text"></i></div><div class="stat-value"><?=$totalReviews?></div><div class="stat-label">Total</div><small>All reviews</small></div></div>
      <div class="col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-hourglass-split"></i></div><div class="stat-value"><?=$pendingReviews?></div><div class="stat-label">Pending</div><small>Need approval</small></div></div>
      <div class="col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-check-circle"></i></div><div class="stat-value"><?=$approvedReviews?></div><div class="stat-label">Approved</div><small>Published</small></div></div>
      <div class="col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-star-fill"></i></div><div class="stat-value"><?=$avgRating?></div><div class="stat-label">Avg Rating</div><small>Out of 5.0</small></div></div>
      <div class="col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-bookmark-star"></i></div><div class="stat-value"><?=$featuredReviews?></div><div class="stat-label">Featured</div><small>Highlighted</small></div></div>
      <div class="col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-flag"></i></div><div class="stat-value"><?=$pendingReports?></div><div class="stat-label">Reports</div><small>Pending review</small></div></div>
    </div>

    <!-- Rating Overview -->
    <div id="overview" class="row g-4 mb-5">
      <div class="col-lg-4">
        <div class="card h-100">
          <div class="card-header"><h5><i class="bi bi-star-fill"></i>Overall Rating</h5></div>
          <div class="card-body text-center">
            <div class="rating-big"><?=$avgRating?></div>
            <div class="stars-display mt-2 mb-3">
              <?php for($s=1;$s<=5;$s++): if($s<=$avgRating):?><i class="bi bi-star-fill"></i><?php elseif($s-0.5<=$avgRating):?><i class="bi bi-star-half"></i><?php else:?><i class="bi bi-star" style="color:#ced4da"></i><?php endif; endfor;?>
            </div>
            <p class="text-muted mb-4">Based on <?=$approvedReviews?> approved review<?=$approvedReviews!==1?'s':''?></p>
            <?php for($star=5;$star>=1;$star--): $cnt=$ratingDistMap[$star]??0; $pct=$approvedReviews>0?round($cnt/$approvedReviews*100):0; ?>
            <div class="rating-bar-row">
              <span class="rating-bar-label"><?=$star?> <i class="bi bi-star-fill" style="color:#f39c12;font-size:.7rem;"></i></span>
              <div class="rating-bar-track"><div class="rating-bar-fill" style="width:<?=$pct?>%"></div></div>
              <span class="rating-bar-count"><?=$cnt?></span>
            </div>
            <?php endfor;?>
          </div>
        </div>
      </div>
      <div class="col-lg-4">
        <div class="card h-100">
          <div class="card-header"><h5><i class="bi bi-sliders"></i>Category Ratings</h5></div>
          <div class="card-body">
            <?php $cats=['cleanliness'=>['Cleanliness','bi-stars'],'service'=>['Service','bi-person-check'],'value'=>['Value for Money','bi-cash-coin'],'location'=>['Location','bi-geo-alt'],'comfort'=>['Comfort','bi-house-heart'],'amenities'=>['Amenities','bi-wifi']];
            foreach($cats as $key=>[$label,$icon]): $score=$subRatings[$key]??0; $pct=$score/5*100; ?>
            <div class="d-flex align-items-center mb-3">
              <i class="bi <?=$icon?> me-2 text-primary" style="font-size:1.1rem;min-width:1.4rem;"></i>
              <div class="flex-grow-1">
                <div class="d-flex justify-content-between mb-1"><span style="font-size:.85rem;font-weight:600;"><?=$label?></span><span class="fw-bold text-primary"><?=$score?></span></div>
                <div class="rating-bar-track"><div class="rating-bar-fill" style="width:<?=$pct?>%"></div></div>
              </div>
            </div>
            <?php endforeach;?>
          </div>
        </div>
      </div>
      <div class="col-lg-4">
        <div class="card h-100">
          <div class="card-header"><h5><i class="bi bi-door-open"></i>Rating by Room Type</h5></div>
          <div class="card-body">
            <?php if(empty($ratingByRoomType)): ?><div class="text-center py-4 text-muted"><i class="bi bi-bar-chart fs-1 d-block mb-2"></i>No data yet</div>
            <?php else: foreach($ratingByRoomType as $rt): $pct=$rt['avg_rating']/5*100; ?>
            <div class="mb-3">
              <div class="d-flex justify-content-between mb-1"><span style="font-size:.85rem;font-weight:600;"><?=ucfirst(str_replace('_',' ',$rt['room_type']))?></span><span class="fw-bold text-primary"><?=$rt['avg_rating']?> <small class="text-muted fw-normal">(<?=$rt['cnt']?>)</small></span></div>
              <div class="rating-bar-track"><div class="rating-bar-fill" style="width:<?=$pct?>%"></div></div>
            </div>
            <?php endforeach; endif;?>
          </div>
        </div>
      </div>
    </div>

    <!-- Filter -->
    <div id="filters" class="filter-section">
      <div class="row g-3 align-items-center">
        <div class="col-md-3"><input type="text" class="form-control" id="searchInput" placeholder="Search guest, room, comment…"></div>
        <div class="col-md-2"><select class="form-select" id="statusFilter"><option value="">All Status</option><option value="pending">Pending</option><option value="approved">Approved</option></select></div>
        <div class="col-md-2"><select class="form-select" id="ratingFilter"><option value="">All Ratings</option><option value="5">5 Stars</option><option value="4">4 Stars</option><option value="3">3 Stars</option><option value="2">2 Stars</option><option value="1">1 Star</option></select></div>
        <div class="col-md-2"><select class="form-select" id="featuredFilter"><option value="">All Reviews</option><option value="featured">Featured Only</option><option value="reported">Has Reports</option></select></div>
        <div class="col-md-2"><button class="btn btn-primary w-100" onclick="applyFilters()"><i class="bi bi-funnel me-1"></i>Filter</button></div>
        <div class="col-md-1"><button class="btn btn-outline-light w-100" onclick="clearFilters()"><i class="bi bi-x-circle"></i></button></div>
      </div>
    </div>

    <!-- All Reviews -->
    <div id="reviews-list" class="card mb-5">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h5><i class="bi bi-list-stars me-2"></i>All Reviews</h5>
        <div>
          <span class="badge bg-warning me-1"><?=$pendingReviews?> Pending</span>
          <span class="badge bg-success me-1"><?=$approvedReviews?> Approved</span>
          <span class="badge bg-purple"><?=$featuredReviews?> Featured</span>
        </div>
      </div>
      <div class="card-body">
        <?php if(empty($reviews)): ?>
          <div class="text-center py-5"><i class="bi bi-chat-square-text fs-1 text-muted d-block mb-3"></i><h5 class="text-muted">No reviews yet</h5><p class="text-muted">Guest reviews will appear here after check-out.</p></div>
        <?php else: ?>
          <!-- Desktop table -->
          <div class="table-responsive d-none d-xl-block mb-4">
            <table class="table table-hover align-middle" id="reviewsTable">
              <thead><tr><th>ID</th><th>Guest</th><th>Room</th><th>Rating</th><th>Title</th><th>Stay Date</th><th>Votes</th><th>Status</th><th>Featured</th><th>Reports</th><th>Actions</th></tr></thead>
              <tbody>
                <?php foreach($reviews as $rv): $statusClass=$rv['is_approved']?'success':'warning'; $statusLabel=$rv['is_approved']?'Approved':'Pending'; ?>
                <tr data-status="<?=$rv['is_approved']?'approved':'pending'?>" data-rating="<?=floor($rv['rating'])?>" data-featured="<?=$rv['is_featured']?'featured':''?>" data-reported="<?=$rv['pending_reports']>0?'reported':''?>">
                  <td><span class="fw-bold">#<?=$rv['id']?></span></td>
                  <td><strong><?=htmlspecialchars($rv['guest_name']??'N/A')?></strong><br><small class="text-muted"><?=htmlspecialchars($rv['guest_email']??'')?></small></td>
                  <td><span class="badge bg-secondary"><?=htmlspecialchars($rv['room_number']??'N/A')?></span></td>
                  <td>
                    <div class="stars-display stars-sm"><?php for($s=1;$s<=5;$s++):?><?php if($s<=$rv['rating']):?><i class="bi bi-star-fill"></i><?php else:?><i class="bi bi-star" style="color:#ced4da"></i><?php endif;?><?php endfor;?></div>
                    <small class="text-muted fw-bold"><?=$rv['rating']?>/5</small>
                  </td>
                  <td><span class="fw-bold" style="font-size:.85rem;"><?=htmlspecialchars(mb_strimwidth($rv['title']??'',0,30,'…'))?></span><br><small class="text-muted"><?=htmlspecialchars(mb_strimwidth($rv['comment']??'',0,50,'…'))?></small></td>
                  <td><small><?=date('M d, Y',strtotime($rv['stay_date']))?></small></td>
                  <td><small class="text-success"><i class="bi bi-hand-thumbs-up me-1"></i><?=$rv['helpful_count']?></small><br><small class="text-danger"><i class="bi bi-hand-thumbs-down me-1"></i><?=$rv['not_helpful_count']?></small></td>
                  <td><span class="badge bg-<?=$statusClass?>"><?=$statusLabel?></span></td>
                  <td><?php if($rv['is_featured']):?><span class="badge bg-purple"><i class="bi bi-bookmark-star me-1"></i>Featured</span><?php else:?><span class="text-muted">—</span><?php endif;?></td>
                  <td><?php if($rv['pending_reports']>0):?><span class="badge bg-danger"><i class="bi bi-flag me-1"></i><?=$rv['pending_reports']?></span><?php else:?><span class="text-muted">—</span><?php endif;?></td>
                  <td>
                    <div class="d-flex flex-column gap-1" style="min-width:110px;">
                      <button type="button" class="btn btn-outline-info btn-sm" onclick="openViewModal(<?=$rv['id']?>)" style="border-radius:20px;"><i class="bi bi-eye me-1"></i>View</button>
                      <?php if(!$rv['is_approved']):?>
                        <form method="POST"><input type="hidden" name="review_id" value="<?=$rv['id']?>"><button type="submit" name="approve_review" class="btn btn-success btn-sm" style="border-radius:20px;" onclick="return confirm('Approve this review?')"><i class="bi bi-check me-1"></i>Approve</button></form>
                      <?php else:?>
                        <button type="button" class="btn btn-warning btn-sm" onclick="openRejectModal(<?=$rv['id']?>)" style="border-radius:20px;color:#000;"><i class="bi bi-x me-1"></i>Unpublish</button>
                      <?php endif;?>
                      <form method="POST"><input type="hidden" name="review_id" value="<?=$rv['id']?>"><input type="hidden" name="current_featured" value="<?=$rv['is_featured']?>"><button type="submit" name="toggle_featured" class="btn btn-sm" style="border-radius:20px;background:<?=$rv['is_featured']?'linear-gradient(135deg,#9b59b6,#8e44ad)':'#f8f9fa'?>;color:<?=$rv['is_featured']?'#fff':'#495057'?>;border:1px solid #dee2e6;"><i class="bi bi-bookmark<?=$rv['is_featured']?'-star-fill':'-star'?> me-1"></i><?=$rv['is_featured']?'Unfeature':'Feature'?></button></form>
                      <button type="button" class="btn btn-outline-primary btn-sm" onclick="openResponseModal(<?=$rv['id']?>, '<?=htmlspecialchars(addslashes($rv['staff_response']??''))?>')" style="border-radius:20px;"><i class="bi bi-reply me-1"></i>Reply</button>
                      <button type="button" class="btn btn-danger btn-sm" onclick="openDeleteModal(<?=$rv['id']?>, '<?=htmlspecialchars(addslashes($rv['guest_name']??'Guest'))?>')" style="border-radius:20px;"><i class="bi bi-trash me-1"></i>Delete</button>
                    </div>
                  </td>
                </tr>
                <?php endforeach;?>
              </tbody>
            </table>
          </div>
          <!-- Mobile cards -->
          <div class="d-block d-xl-none" id="reviewCardView">
            <?php foreach($reviews as $rv): ?>
            <div class="review-card <?=$rv['is_approved']?'approved':'pending'?> <?=$rv['is_featured']?'featured':''?> <?=$rv['pending_reports']>0?'reported':''?>"
                 data-status="<?=$rv['is_approved']?'approved':'pending'?>" data-rating="<?=floor($rv['rating'])?>" data-featured="<?=$rv['is_featured']?'featured':''?>" data-reported="<?=$rv['pending_reports']>0?'reported':''?>">
              <div class="row">
                <div class="col-8">
                  <div class="d-flex align-items-center gap-2 mb-1 flex-wrap">
                    <strong><?=htmlspecialchars($rv['guest_name']??'Guest')?></strong>
                    <span class="badge bg-secondary" style="font-size:.7rem;"><?=htmlspecialchars($rv['room_number']??'N/A')?></span>
                    <span class="badge bg-<?=$rv['is_approved']?'success':'warning'?>" style="font-size:.7rem;"><?=$rv['is_approved']?'Approved':'Pending'?></span>
                    <?php if($rv['is_featured']):?><span class="badge bg-purple" style="font-size:.7rem;">Featured</span><?php endif;?>
                    <?php if($rv['pending_reports']>0):?><span class="badge bg-danger" style="font-size:.7rem;"><i class="bi bi-flag"></i> <?=$rv['pending_reports']?></span><?php endif;?>
                  </div>
                  <div class="stars-display stars-sm mb-1"><?php for($s=1;$s<=5;$s++):?><?php if($s<=$rv['rating']):?><i class="bi bi-star-fill"></i><?php else:?><i class="bi bi-star" style="color:#ced4da"></i><?php endif;?><?php endfor;?><small class="text-muted ms-1"><?=$rv['rating']?>/5</small></div>
                  <?php if($rv['title']):?><p class="fw-bold mb-1" style="font-size:.9rem;"><?=htmlspecialchars($rv['title'])?></p><?php endif;?>
                  <p class="text-muted mb-0" style="font-size:.82rem;"><?=htmlspecialchars(mb_strimwidth($rv['comment']??'',0,80,'…'))?></p>
                  <small class="text-muted">Stay: <?=date('M d, Y',strtotime($rv['stay_date']))?></small>
                </div>
                <div class="col-4 d-flex flex-column gap-1 align-items-end">
                  <button type="button" class="btn btn-outline-info btn-sm w-100" onclick="openViewModal(<?=$rv['id']?>)" style="border-radius:20px;font-size:.75rem;"><i class="bi bi-eye"></i></button>
                  <?php if(!$rv['is_approved']):?><form method="POST" class="w-100"><input type="hidden" name="review_id" value="<?=$rv['id']?>"><button type="submit" name="approve_review" class="btn btn-success btn-sm w-100" style="border-radius:20px;font-size:.75rem;"><i class="bi bi-check"></i></button></form>
                  <?php else:?><button type="button" class="btn btn-warning btn-sm w-100" onclick="openRejectModal(<?=$rv['id']?>)" style="border-radius:20px;font-size:.75rem;color:#000;"><i class="bi bi-x"></i></button><?php endif;?>
                  <button type="button" class="btn btn-outline-primary btn-sm w-100" onclick="openResponseModal(<?=$rv['id']?>, '<?=htmlspecialchars(addslashes($rv['staff_response']??''))?>')" style="border-radius:20px;font-size:.75rem;"><i class="bi bi-reply"></i></button>
                  <button type="button" class="btn btn-danger btn-sm w-100" onclick="openDeleteModal(<?=$rv['id']?>, '<?=htmlspecialchars(addslashes($rv['guest_name']??'Guest'))?>')" style="border-radius:20px;font-size:.75rem;"><i class="bi bi-trash"></i></button>
                </div>
              </div>
            </div>
            <?php endforeach;?>
          </div>
        <?php endif;?>
      </div>
    </div>

    <!-- Pending Reports -->
    <?php if(!empty($reports)):?>
    <div id="reports-section" class="card mb-5">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h5><i class="bi bi-flag-fill me-2"></i>Pending Review Reports</h5>
        <span class="badge bg-danger"><?=count($reports)?> Pending</span>
      </div>
      <div class="card-body p-0">
        <div class="table-responsive">
          <table class="table table-hover align-middle">
            <thead><tr><th>ID</th><th>Review</th><th>Reported By</th><th>Reason</th><th>Snippet</th><th>Reported</th><th>Actions</th></tr></thead>
            <tbody>
              <?php foreach($reports as $rp):?>
              <tr>
                <td><span class="fw-bold">#<?=$rp['id']?></span></td>
                <td><small class="text-muted d-block">Review #<?=$rp['review_id']?></small><span class="badge bg-secondary"><?=htmlspecialchars($rp['room_number'])?></span><span class="ms-1 fw-bold" style="font-size:.85rem;"><?=$rp['author_name']?></span><div class="stars-display stars-sm"><small><?=str_repeat('★',(int)$rp['rating']).'('.number_format($rp['rating'],1).')'?></small></div></td>
                <td><?=htmlspecialchars($rp['reporter_name'])?></td>
                <td><span class="badge bg-warning" style="color:#000;"><?=ucfirst($rp['reason'])?></span><?php if($rp['comment']):?><br><small class="text-muted"><?=htmlspecialchars(mb_strimwidth($rp['comment'],0,40,'…'))?></small><?php endif;?></td>
                <td><small class="text-muted">"<?=htmlspecialchars(mb_strimwidth($rp['comment_excerpt']??$rp['review_title']??$rp['comment']??'',0,60,'…'))?>"</small></td>
                <td><small class="text-muted"><?=date('M d, Y',strtotime($rp['created_at']))?></small></td>
                <td>
                  <div class="d-flex gap-1 flex-column" style="min-width:100px;">
                    <form method="POST"><input type="hidden" name="report_id" value="<?=$rp['id']?>"><input type="hidden" name="report_action" value="reviewed"><button type="submit" name="handle_report" class="btn btn-success btn-sm" style="border-radius:20px;" onclick="return confirm('Mark as reviewed?')"><i class="bi bi-check me-1"></i>Reviewed</button></form>
                    <form method="POST"><input type="hidden" name="report_id" value="<?=$rp['id']?>"><input type="hidden" name="report_action" value="dismissed"><button type="submit" name="handle_report" class="btn btn-secondary btn-sm" style="border-radius:20px;" onclick="return confirm('Dismiss?')"><i class="bi bi-x me-1"></i>Dismiss</button></form>
                  </div>
                </td>
              </tr>
              <?php endforeach;?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
    <?php endif;?>

    <!-- Analytics -->
    <div id="analytics" class="card mb-5">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h5><i class="bi bi-bar-chart-steps me-2"></i>Reviews Analytics</h5>
        <button class="btn btn-sm btn-outline-light" onclick="location.reload()"><i class="bi bi-arrow-repeat me-1"></i>Refresh</button>
      </div>
      <div class="card-body">
        <div class="row g-4">
          <div class="col-md-8">
            <div class="chart-card">
              <div class="chart-card-header"><h6><i class="bi bi-graph-up text-primary me-2"></i>Review Submissions (Last 6 Months)</h6><span class="badge" style="background:var(--primary);color:#fff;border-radius:50px;padding:.3rem .8rem;">Total: <?=$totalReviews?></span></div>
              <div class="chart-container"><canvas id="reviewTrendChart"></canvas></div>
            </div>
          </div>
          <div class="col-md-4">
            <div class="chart-card">
              <div class="chart-card-header"><h6><i class="bi bi-pie-chart text-success me-2"></i>Rating Distribution</h6></div>
              <div class="chart-container" style="height:200px;"><canvas id="ratingPieChart"></canvas></div>
              <div class="mt-3">
                <?php for($s=5;$s>=1;$s--): $cnt=$ratingDistMap[$s]??0; ?>
                <div class="d-flex align-items-center mb-1" style="font-size:.82rem;"><span style="width:10px;height:10px;border-radius:3px;background:<?=['#27ae60','#2ecc71','#f39c12','#e67e22','#e74c3c'][5-$s]?>;margin-right:8px;display:inline-block;"></span><span class="text-muted"><?=$s?> Star<?=$s>1?'s':''?></span><span class="ms-auto fw-bold"><?=$cnt?></span></div>
                <?php endfor;?>
              </div>
            </div>
          </div>
        </div>
        <div class="row g-4 mt-2">
          <div class="col-md-6"><div class="chart-card"><div class="chart-card-header"><h6><i class="bi bi-bar-chart text-warning me-2"></i>Average Rating by Room Type</h6></div><div class="chart-container" style="height:220px;"><canvas id="roomTypeRatingChart"></canvas></div></div></div>
          <div class="col-md-6"><div class="chart-card"><div class="chart-card-header"><h6><i class="bi bi-sliders text-info me-2"></i>Category Score Breakdown</h6></div><div class="chart-container" style="height:220px;"><canvas id="subRatingsChart"></canvas></div></div></div>
        </div>
      </div>
    </div>

  </div><!-- /tab-reviews -->

  <!-- ══════════════════════════════════════════════════════════════
       FEEDBACK TAB
  ═══════════════════════════════════════════════════════════════ -->
  <div id="tab-feedback" class="tab-content-panel" style="display:<?=$activeTab==='feedback'?'block':'none'?>">

    <!-- Quick nav -->
    <div class="quick-nav" id="quickNavFeedback">
      <a href="#fb-stats"  class="quick-nav-item"><i class="bi bi-graph-up"></i> Statistics</a>
      <a href="#fb-list"   class="quick-nav-item"><i class="bi bi-chat-dots"></i> All Feedback
        <?php if($unresolvedCount>0):?><span class="badge bg-warning ms-1"><?=$unresolvedCount?></span><?php endif;?>
      </a>
    </div>

    <!-- Feedback Stats -->
    <div id="fb-stats" class="row g-4 mb-5">
      <div class="col-md-3"><div class="stat-card"><div class="stat-icon"><i class="bi bi-chat-dots"></i></div><div class="stat-value"><?=$totalFeedback?></div><div class="stat-label">Total</div><small>All submissions</small></div></div>
      <div class="col-md-3"><div class="stat-card"><div class="stat-icon"><i class="bi bi-hourglass-split"></i></div><div class="stat-value"><?=$unresolvedCount?></div><div class="stat-label">Unresolved</div><small>Needs attention</small></div></div>
      <div class="col-md-3"><div class="stat-card"><div class="stat-icon"><i class="bi bi-check-circle"></i></div><div class="stat-value"><?=$resolvedCount?></div><div class="stat-label">Resolved</div><small>Completed</small></div></div>
      <div class="col-md-3"><div class="stat-card"><div class="stat-icon"><i class="bi bi-star-fill"></i></div><div class="stat-value"><?=$avgFbRating?:0?></div><div class="stat-label">Avg Rating</div><small>Satisfaction</small></div></div>
    </div>

    <!-- Type breakdown -->
    <?php
    $typeInfo = ['suggestion'=>['bi-lightbulb','#3498db'],'complaint'=>['bi-exclamation-triangle','#e74c3c'],'compliment'=>['bi-emoji-smile','#27ae60'],'question'=>['bi-question-circle','#f39c12'],'other'=>['bi-three-dots','#95a5a6']];
    ?>
    <div class="row g-3 mb-4">
      <?php foreach($typeInfo as $type=>[$icon,$color]): $cnt=$typeCounts[$type]??0; ?>
      <div class="col">
        <div class="fb-type-card" onclick="filterFeedbackByType('<?=$type?>')" id="fbtype-<?=$type?>">
          <i class="bi <?=$icon?> fs-3 mb-2 d-block" style="color:<?=$color?>"></i>
          <div class="count"><?=$cnt?></div>
          <div class="label"><?=ucfirst($type)?></div>
        </div>
      </div>
      <?php endforeach; ?>
      <div class="col-auto d-flex align-items-center">
        <button class="btn btn-sm btn-outline-light" onclick="filterFeedbackByType('')" title="Show all"><i class="bi bi-x-circle me-1"></i>All</button>
      </div>
    </div>

    <!-- Feedback filter bar -->
    <div class="filter-section mb-4">
      <div class="row g-3 align-items-center">
        <div class="col-md-4"><input type="text" class="form-control" id="fbSearchInput" placeholder="Search name, subject, message…" oninput="applyFeedbackFilters()"></div>
        <div class="col-md-3">
          <select class="form-select" id="fbStatusFilter" onchange="applyFeedbackFilters()">
            <option value="">All status</option>
            <option value="0">Unresolved</option>
            <option value="1">Resolved</option>
          </select>
        </div>
        <div class="col-md-3">
          <select class="form-select" id="fbTypeFilter" onchange="applyFeedbackFilters()">
            <option value="">All types</option>
            <?php foreach(array_keys($typeInfo) as $t): ?><option value="<?=$t?>"><?=ucfirst($t)?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-2"><button class="btn btn-outline-light w-100" onclick="clearFeedbackFilters()"><i class="bi bi-x-circle me-1"></i>Clear</button></div>
      </div>
    </div>

    <!-- Feedback list -->
    <div id="fb-list" class="card mb-5">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h5><i class="bi bi-chat-dots me-2"></i>All Feedback</h5>
        <div>
          <span class="badge bg-warning me-1"><?=$unresolvedCount?> Unresolved</span>
          <span class="badge bg-success"><?=$resolvedCount?> Resolved</span>
        </div>
      </div>
      <div class="card-body">
        <?php if(empty($feedbackList)): ?>
          <div class="text-center py-5"><i class="bi bi-chat-square-text fs-1 text-muted d-block mb-3"></i><h5 class="text-muted">No feedback yet</h5></div>
        <?php else: ?>
          <?php foreach($feedbackList as $fb): ?>
          <div class="feedback-item <?=$fb['is_resolved']?'resolved':'unresolved'?> <?=($highlightId===(int)$fb['id'])?'highlight':''?>"
               id="fb-<?=$fb['id']?>"
               data-search="<?=htmlspecialchars(strtolower(($fb['user_name']??'').($fb['name']??'').' '.$fb['subject'].' '.$fb['message']))?>"
               data-type="<?=$fb['type']?>"
               data-resolved="<?=$fb['is_resolved']?>">
            <div class="row align-items-start">
              <div class="col-md-8">
                <div class="d-flex align-items-center gap-2 flex-wrap mb-2">
                  <strong><?=htmlspecialchars($fb['user_name'] ?? $fb['name'] ?? 'Anonymous')?></strong>
                  <small class="text-muted"><?=htmlspecialchars($fb['email'] ?? '')?></small>
                  <span class="type-badge type-<?=$fb['type']?>"><?=ucfirst($fb['type'])?></span>
                  <?php if($fb['is_resolved']): ?>
                    <span class="badge bg-success">Resolved</span>
                  <?php else: ?>
                    <span class="badge bg-warning text-dark">Unresolved</span>
                  <?php endif; ?>
                  <?php if($fb['rating']): ?>
                    <span style="color:#f39c12;font-size:.85rem;"><?=str_repeat('★',$fb['rating']).str_repeat('☆',5-$fb['rating'])?> <small class="text-muted">(<?=$fb['rating']?>/5)</small></span>
                  <?php endif; ?>
                </div>
                <h6 class="fw-bold mb-1"><?=htmlspecialchars($fb['subject'])?></h6>
                <p class="text-muted mb-2" style="font-size:.9rem;"><?=htmlspecialchars(mb_strimwidth($fb['message'],0,200,'…'))?></p>
                <?php if($fb['admin_notes']): ?>
                  <div class="p-2 rounded" style="background:#f0fdf4;border-left:3px solid #27ae60;font-size:.85rem;">
                    <i class="bi bi-reply me-1 text-success"></i><strong>Admin note:</strong> <?=htmlspecialchars($fb['admin_notes'])?>
                  </div>
                <?php endif; ?>
              </div>
              <div class="col-md-4 text-md-end">
                <small class="text-muted d-block mb-2"><i class="bi bi-clock me-1"></i><?=date('M d, Y H:i',strtotime($fb['created_at']))?></small>
                <?php if($fb['is_resolved']): ?>
                  <small class="text-success d-block mb-2">
                    <i class="bi bi-check-circle-fill me-1"></i>Resolved by <?=htmlspecialchars($fb['resolver_name']??'Admin')?><br>
                    <span class="text-muted"><?=date('M d, Y',strtotime($fb['resolved_at']))?></span>
                  </small>
                  <div class="d-flex gap-2 justify-content-md-end mt-2 flex-wrap">
                    <form method="POST"><input type="hidden" name="feedback_id" value="<?=$fb['id']?>"><button type="submit" name="reopen_feedback" class="btn btn-outline-warning btn-sm" onclick="return confirm('Reopen this feedback?')"><i class="bi bi-arrow-clockwise me-1"></i>Reopen</button></form>
                    <button type="button" class="btn btn-danger btn-sm" onclick="openFbDeleteModal(<?=$fb['id']?>)"><i class="bi bi-trash me-1"></i>Delete</button>
                  </div>
                <?php else: ?>
                  <div class="d-flex gap-2 justify-content-md-end mt-2 flex-wrap">
                    <button type="button" class="btn btn-success btn-sm" onclick="openFbResolveModal(<?=$fb['id']?>, '<?=htmlspecialchars(addslashes($fb['subject']))?>')"><i class="bi bi-check-circle me-1"></i>Resolve</button>
                    <button type="button" class="btn btn-danger btn-sm" onclick="openFbDeleteModal(<?=$fb['id']?>)"><i class="bi bi-trash me-1"></i>Delete</button>
                  </div>
                <?php endif; ?>
              </div>
            </div>
          </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>

  </div><!-- /tab-feedback -->

  <div class="text-center mt-4">
    <a href="index.php" class="btn btn-outline-light btn-lg px-5"><i class="bi bi-arrow-left me-2"></i>Back to Dashboard</a>
  </div>

  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i>
    by <strong>Klyde M Castro</strong> · <?=date('Y')?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<!-- ══════════════════════════════════════════════════════════════
     MODALS — Reviews
════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="viewReviewModal" tabindex="-1">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-primary text-white"><h5 class="modal-title"><i class="bi bi-star-fill me-2"></i>Review Details</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body" id="viewModalContent"><div class="text-center py-4"><div class="spinner-border text-primary"></div></div></div>
      <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div>
    </div>
  </div>
</div>

<div class="modal fade" id="responseModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-primary text-white"><h5 class="modal-title"><i class="bi bi-reply me-2"></i>Staff Response</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <form method="POST">
        <input type="hidden" name="review_id" id="response_review_id">
        <div class="modal-body"><label class="form-label fw-bold">Your Response</label><textarea name="staff_response" id="staff_response_text" class="form-control" rows="5" placeholder="Write a professional response…" required></textarea><small class="text-muted d-block mt-2"><i class="bi bi-info-circle me-1"></i>Visible publicly alongside the guest's review.</small></div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" name="submit_response" class="btn btn-primary"><i class="bi bi-send me-2"></i>Publish</button></div>
      </form>
    </div>
  </div>
</div>

<div class="modal fade" id="rejectModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-warning text-dark"><h5 class="modal-title"><i class="bi bi-eye-slash me-2"></i>Unpublish Review</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <form method="POST">
        <input type="hidden" name="review_id" id="reject_review_id">
        <div class="modal-body"><p>Unpublish this review? The guest will be notified.</p><div class="mb-3"><label class="form-label fw-bold">Reason (optional)</label><textarea name="admin_note" class="form-control" rows="3" placeholder="Reason…"></textarea></div><div class="alert alert-warning"><i class="bi bi-info-circle-fill me-2"></i>Hidden from public but not deleted.</div></div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" name="reject_review" class="btn btn-warning" style="color:#000;"><i class="bi bi-eye-slash me-2"></i>Unpublish</button></div>
      </form>
    </div>
  </div>
</div>

<div class="modal fade" id="deleteModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-danger text-white"><h5 class="modal-title"><i class="bi bi-trash me-2"></i>Delete Review</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <form method="POST">
        <input type="hidden" name="review_id" id="delete_review_id">
        <div class="modal-body"><p>Permanently delete the review by <strong id="delete_guest_name"></strong>?</p><div class="alert alert-danger"><i class="bi bi-exclamation-triangle-fill me-2"></i>This cannot be undone. All votes and reports will also be deleted.</div></div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" name="delete_review" class="btn btn-danger"><i class="bi bi-trash me-2"></i>Delete</button></div>
      </form>
    </div>
  </div>
</div>

<!-- ══════════════════════════════════════════════════════════════
     MODALS — Feedback
════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="fbResolveModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-success text-white"><h5 class="modal-title"><i class="bi bi-check-circle me-2"></i>Resolve Feedback</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <form method="POST">
        <input type="hidden" name="feedback_id" id="fb_resolve_id">
        <div class="modal-body">
          <p class="mb-3">Resolve: <strong id="fb_resolve_subject"></strong></p>
          <div class="mb-3">
            <label class="form-label fw-bold">Note for guest (optional)</label>
            <textarea name="admin_notes" class="form-control" rows="3" placeholder="e.g., We've addressed your concern and updated our policy…"></textarea>
            <small class="text-muted">The guest will receive a notification with this note.</small>
          </div>
          <div class="alert alert-info py-2"><i class="bi bi-bell me-2"></i>Guest will be automatically notified when you resolve.</div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" name="resolve_feedback" class="btn btn-success"><i class="bi bi-check-circle me-2"></i>Resolve & Notify</button></div>
      </form>
    </div>
  </div>
</div>

<div class="modal fade" id="fbDeleteModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-danger text-white"><h5 class="modal-title"><i class="bi bi-trash me-2"></i>Delete Feedback</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <form method="POST">
        <input type="hidden" name="feedback_id" id="fb_delete_id">
        <div class="modal-body"><div class="alert alert-danger mb-0"><i class="bi bi-exclamation-triangle-fill me-2"></i>This feedback will be permanently deleted. This cannot be undone.</div></div>
        <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" name="delete_feedback" class="btn btn-danger"><i class="bi bi-trash me-2"></i>Delete</button></div>
      </form>
    </div>
  </div>
</div>

<!-- Review data for view modal -->
<script>
const reviewData = {
  <?php foreach($reviews as $rv): ?>
  <?=$rv['id']?>: {
    id: <?=$rv['id']?>, guest: <?=json_encode($rv['guest_name']??'Guest')?>, email: <?=json_encode($rv['guest_email']??'')?>,
    room: <?=json_encode($rv['room_number']??'N/A')?>, roomType: <?=json_encode(ucfirst(str_replace('_',' ',$rv['actual_room_type']??'')))?>,
    rating: <?=$rv['rating']?>, title: <?=json_encode($rv['title']??'')?>, comment: <?=json_encode($rv['comment']??'')?>,
    pros: <?=json_encode($rv['pros']??'')?>, cons: <?=json_encode($rv['cons']??'')?>,
    stayDate: <?=json_encode(date('M d, Y',strtotime($rv['stay_date'])))?>,
    cleanliness: <?=$rv['cleanliness_rating']?>, service: <?=$rv['service_rating']?>, value: <?=$rv['value_rating']?>,
    location: <?=$rv['location_rating']?>, comfort: <?=$rv['comfort_rating']?>, amenities: <?=$rv['amenities_rating']?>,
    staffResponse: <?=json_encode($rv['staff_response']??'')?>, respondedBy: <?=json_encode($rv['responded_by_name']??'')?>,
    helpfulCount: <?=$rv['helpful_count']?>, notHelpfulCount: <?=$rv['not_helpful_count']?>,
    isApproved: <?=$rv['is_approved']?>, isFeatured: <?=$rv['is_featured']?>,
    createdAt: <?=json_encode(date('M d, Y',strtotime($rv['created_at'])))?>,
  },
  <?php endforeach;?>
};
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// ── Tab switching ─────────────────────────────────────────────────
function switchTab(tab) {
    document.querySelectorAll('.tab-content-panel').forEach(p => p.style.display = 'none');
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.getElementById('tab-' + tab).style.display = 'block';
    document.querySelectorAll('.tab-btn').forEach(b => {
        if (b.textContent.toLowerCase().includes(tab === 'reviews' ? 'review' : 'feedback')) b.classList.add('active');
    });
    history.replaceState(null, '', '?tab=' + tab);
}

// ── Review modals ─────────────────────────────────────────────────
function openViewModal(id) {
    const rv = reviewData[id];
    if (!rv) return;
    const sub = (label, score) => `<div class="d-flex align-items-center mb-2"><span style="min-width:130px;font-size:.85rem;">${label}</span><div style="flex:1;height:6px;background:#e9ecef;border-radius:3px;overflow:hidden;"><div style="width:${score/5*100}%;height:100%;background:linear-gradient(135deg,#e67e22,#f39c12);border-radius:3px;"></div></div><span class="ms-2 fw-bold text-primary">${score}</span></div>`;
    document.getElementById('viewModalContent').innerHTML = `
        <div class="row mb-3">
            <div class="col-md-6"><h6 class="fw-bold">${rv.guest}</h6><small class="text-muted">${rv.email}</small><br><small class="text-muted">Room ${rv.room} · ${rv.roomType}</small><br><small class="text-muted">Stay: ${rv.stayDate} · Submitted: ${rv.createdAt}</small></div>
            <div class="col-md-6 text-md-end"><div style="font-size:1.8rem;color:#f39c12;">${'★'.repeat(Math.round(rv.rating))}${'☆'.repeat(5-Math.round(rv.rating))}</div><span class="fw-bold text-primary">${rv.rating}/5</span><div class="mt-1">${rv.isApproved?'<span class="badge bg-success">Approved</span>':'<span class="badge bg-warning">Pending</span>'}${rv.isFeatured?'<span class="badge ms-1" style="background:linear-gradient(135deg,#9b59b6,#8e44ad);color:#fff;">Featured</span>':''}</div><small class="text-muted d-block mt-1"><i class="bi bi-hand-thumbs-up me-1"></i>${rv.helpfulCount} helpful &nbsp; <i class="bi bi-hand-thumbs-down ms-1 me-1"></i>${rv.notHelpfulCount}</small></div>
        </div>
        ${rv.title?`<h5 class="fw-bold mb-2">${rv.title}`:''}</h5>
        <p class="mb-3">${rv.comment}</p>
        ${rv.pros?`<div class="alert alert-success py-2"><strong><i class="bi bi-plus-circle me-1"></i>Pros:</strong> ${rv.pros}</div>`:''}
        ${rv.cons?`<div class="alert alert-warning py-2"><strong><i class="bi bi-dash-circle me-1"></i>Cons:</strong> ${rv.cons}</div>`:''}
        <hr><h6 class="fw-bold mb-3">Category Ratings</h6>
        ${sub('Cleanliness',rv.cleanliness)}${sub('Service',rv.service)}${sub('Value for Money',rv.value)}${sub('Location',rv.location)}${sub('Comfort',rv.comfort)}${sub('Amenities',rv.amenities)}
        ${rv.staffResponse?`<hr><div class="p-3 rounded" style="background:#f8f9fa;border-left:4px solid #e67e22;"><h6 class="fw-bold"><i class="bi bi-reply me-2 text-primary"></i>Staff Response${rv.respondedBy?' by '+rv.respondedBy:''}</h6><p class="mb-0">${rv.staffResponse}</p></div>`:''}`;
    new bootstrap.Modal(document.getElementById('viewReviewModal')).show();
}
function openResponseModal(id, current) {
    document.getElementById('response_review_id').value = id;
    document.getElementById('staff_response_text').value = current || '';
    new bootstrap.Modal(document.getElementById('responseModal')).show();
}
function openRejectModal(id) {
    document.getElementById('reject_review_id').value = id;
    new bootstrap.Modal(document.getElementById('rejectModal')).show();
}
function openDeleteModal(id, guest) {
    document.getElementById('delete_review_id').value = id;
    document.getElementById('delete_guest_name').textContent = guest;
    new bootstrap.Modal(document.getElementById('deleteModal')).show();
}

// ── Feedback modals ───────────────────────────────────────────────
function openFbResolveModal(id, subject) {
    document.getElementById('fb_resolve_id').value = id;
    document.getElementById('fb_resolve_subject').textContent = subject;
    new bootstrap.Modal(document.getElementById('fbResolveModal')).show();
}
function openFbDeleteModal(id) {
    document.getElementById('fb_delete_id').value = id;
    new bootstrap.Modal(document.getElementById('fbDeleteModal')).show();
}

// ── Review filters ────────────────────────────────────────────────
function applyFilters() {
    const search = document.getElementById('searchInput').value.toLowerCase();
    const status = document.getElementById('statusFilter').value;
    const rating = document.getElementById('ratingFilter').value;
    const featured = document.getElementById('featuredFilter').value;
    document.querySelectorAll('#reviewsTable tbody tr, #reviewCardView .review-card').forEach(el => {
        let show = true;
        const text = el.textContent.toLowerCase();
        if (search && !text.includes(search)) show = false;
        if (show && status) { if (status==='pending' && el.dataset.status!=='pending') show=false; if (status==='approved' && el.dataset.status!=='approved') show=false; }
        if (show && rating && el.dataset.rating !== rating) show = false;
        if (show && featured==='featured' && el.dataset.featured!=='featured') show = false;
        if (show && featured==='reported' && el.dataset.reported!=='reported') show = false;
        el.style.display = show ? '' : 'none';
    });
}
function clearFilters() {
    ['searchInput','statusFilter','ratingFilter','featuredFilter'].forEach(id => { const el=document.getElementById(id); if(el) el.value=''; });
    applyFilters();
}
document.getElementById('searchInput')?.addEventListener('keyup', applyFilters);
document.getElementById('statusFilter')?.addEventListener('change', applyFilters);
document.getElementById('ratingFilter')?.addEventListener('change', applyFilters);
document.getElementById('featuredFilter')?.addEventListener('change', applyFilters);

// ── Feedback filters ──────────────────────────────────────────────
function applyFeedbackFilters() {
    const search   = (document.getElementById('fbSearchInput')?.value || '').toLowerCase();
    const resolved = document.getElementById('fbStatusFilter')?.value ?? '';
    const type     = document.getElementById('fbTypeFilter')?.value || '';
    document.querySelectorAll('.feedback-item').forEach(el => {
        let show = true;
        if (search && !el.dataset.search.includes(search)) show = false;
        if (show && resolved !== '' && el.dataset.resolved !== resolved) show = false;
        if (show && type && el.dataset.type !== type) show = false;
        el.style.display = show ? '' : 'none';
    });
    // Update type card active state
    document.querySelectorAll('[id^="fbtype-"]').forEach(c => c.classList.remove('active'));
    if (type) document.getElementById('fbtype-' + type)?.classList.add('active');
}
function filterFeedbackByType(type) {
    const sel = document.getElementById('fbTypeFilter');
    if (sel) sel.value = type;
    applyFeedbackFilters();
}
function clearFeedbackFilters() {
    ['fbSearchInput','fbStatusFilter','fbTypeFilter'].forEach(id => { const el=document.getElementById(id); if(el) el.value=''; });
    applyFeedbackFilters();
}

// ── Quick nav (draggable, works for both) ─────────────────────────
['quickNavReviews','quickNavFeedback'].forEach(navId => {
    const qn = document.getElementById(navId);
    if (!qn) return;
    let dragging=false,sx,sy,il,it;
    qn.addEventListener('mousedown',e=>{
        if(e.target.tagName==='A')return;
        dragging=true; sx=e.clientX; sy=e.clientY;
        const r=qn.getBoundingClientRect(); il=r.left; it=r.top; e.preventDefault();
    });
    document.addEventListener('mousemove',e=>{
        if(!dragging)return;
        const vw=window.innerWidth,vh=window.innerHeight,r=qn.getBoundingClientRect();
        qn.style.position='fixed';
        qn.style.left=Math.max(10,Math.min(vw-r.width-10,il+e.clientX-sx))+'px';
        qn.style.top=Math.max(10,Math.min(vh-r.height-10,it+e.clientY-sy))+'px';
        e.preventDefault();
    });
    document.addEventListener('mouseup',()=>dragging=false);
    qn.addEventListener('dblclick',()=>{qn.style.position='';qn.style.left='';qn.style.top='';});
    qn.querySelectorAll('.quick-nav-item').forEach(a=>{
        a.addEventListener('click',e=>{
            const t=document.querySelector(a.getAttribute('href'));
            if(t){e.preventDefault();t.scrollIntoView({behavior:'smooth'});}
        });
    });
});

// ── Scroll to highlighted feedback ───────────────────────────────
<?php if($highlightId && $activeTab==='feedback'): ?>
setTimeout(()=>{
    const el=document.getElementById('fb-<?=$highlightId?>');
    if(el) el.scrollIntoView({behavior:'smooth',block:'center'});
},400);
<?php endif; ?>

// ── Auto-dismiss alerts ───────────────────────────────────────────
setTimeout(()=>document.querySelectorAll('.alert-success,.alert-info').forEach(a=>{ try{bootstrap.Alert.getOrCreateInstance(a).close();}catch(e){} }),5000);

// ── Charts ────────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', function() {
    new Chart(document.getElementById('reviewTrendChart').getContext('2d'),{type:'line',data:{labels:<?=json_encode($trendMonths)?>,datasets:[{label:'Total',data:<?=json_encode(array_map('intval',$trendTotal))?>,borderColor:'#e67e22',backgroundColor:'rgba(230,126,34,0.1)',tension:0.4,fill:true,pointBackgroundColor:'#e67e22',pointBorderColor:'#fff',pointBorderWidth:2,pointRadius:5},{label:'Approved',data:<?=json_encode(array_map('intval',$trendApproved))?>,borderColor:'#27ae60',backgroundColor:'rgba(39,174,96,0.1)',tension:0.4,fill:true,pointBackgroundColor:'#27ae60',pointBorderColor:'#fff',pointBorderWidth:2,pointRadius:5}]},options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{position:'top',labels:{font:{size:11}}}},scales:{y:{beginAtZero:true,grid:{color:'rgba(0,0,0,0.05)'},ticks:{stepSize:1}},x:{grid:{display:false}}}}});

    new Chart(document.getElementById('ratingPieChart').getContext('2d'),{type:'doughnut',data:{labels:['5 Stars','4 Stars','3 Stars','2 Stars','1 Star'],datasets:[{data:[<?=$ratingDistMap[5]??0?>,<?=$ratingDistMap[4]??0?>,<?=$ratingDistMap[3]??0?>,<?=$ratingDistMap[2]??0?>,<?=$ratingDistMap[1]??0?>],backgroundColor:['#27ae60','#2ecc71','#f39c12','#e67e22','#e74c3c'],borderWidth:0,hoverOffset:8}]},options:{responsive:true,maintainAspectRatio:false,cutout:'60%',plugins:{legend:{display:false}}}});

    new Chart(document.getElementById('roomTypeRatingChart').getContext('2d'),{type:'bar',data:{labels:<?=json_encode(array_map(fn($r)=>ucfirst(str_replace('_',' ',$r['room_type'])),$ratingByRoomType))?>,datasets:[{label:'Avg Rating',data:<?=json_encode(array_map(fn($r)=>(float)$r['avg_rating'],$ratingByRoomType))?>,backgroundColor:'#e67e22',borderRadius:8}]},options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{y:{min:0,max:5,grid:{color:'rgba(0,0,0,0.05)'},ticks:{stepSize:1}},x:{grid:{display:false}}}}});

    new Chart(document.getElementById('subRatingsChart').getContext('2d'),{type:'bar',data:{labels:['Cleanliness','Service','Value','Location','Comfort','Amenities'],datasets:[{label:'Score',data:[<?=$subRatings['cleanliness']??0?>,<?=$subRatings['service']??0?>,<?=$subRatings['value']??0?>,<?=$subRatings['location']??0?>,<?=$subRatings['comfort']??0?>,<?=$subRatings['amenities']??0?>],backgroundColor:['#3498db','#27ae60','#f39c12','#e67e22','#9b59b6','#e74c3c'],borderRadius:8}]},options:{responsive:true,maintainAspectRatio:false,indexAxis:'y',plugins:{legend:{display:false}},scales:{x:{min:0,max:5,grid:{color:'rgba(0,0,0,0.05)'},ticks:{stepSize:1}},y:{grid:{display:false}}}}});
});
</script>
</body>
</html>