<?php
require_once '../config.php';
require_once 'functions.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../login.php"); exit;
}

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$admin = $stmt->fetch();

$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$_SESSION['user_id']]);
$notificationCount = $notifStmt->fetchColumn();

$hour = date('H');
if ($hour < 12)     $greeting = "Good Morning";
elseif ($hour < 17) $greeting = "Good Afternoon";
else                $greeting = "Good Evening";

// ── POST handlers ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Mark as resolved
    if (isset($_POST['resolve_feedback'])) {
        $fb_id      = (int)$_POST['feedback_id'];
        $admin_note = trim($_POST['admin_notes'] ?? '');
        try {
            $pdo->prepare("
                UPDATE feedback
                SET is_resolved = 1, resolved_by = ?, resolved_at = NOW(), admin_notes = ?
                WHERE id = ?
            ")->execute([$_SESSION['user_id'], $admin_note, $fb_id]);

            // Notify user their feedback was resolved
            $fb = $pdo->prepare("SELECT user_id, subject, type FROM feedback WHERE id = ?");
            $fb->execute([$fb_id]);
            $fb = $fb->fetch();
            if ($fb && $fb['user_id']) {
                $msg = "Your {$fb['type']} \"{$fb['subject']}\" has been reviewed and resolved.";
                if ($admin_note) $msg .= " Note: {$admin_note}";
                createNotification($pdo, $fb['user_id'], 'system', 'Feedback Resolved', $msg, null);
            }

            $_SESSION['fb_flash'] = ['type' => 'success', 'message' => "Feedback #{$fb_id} marked as resolved."];
        } catch (Exception $e) {
            $_SESSION['fb_flash'] = ['type' => 'danger', 'message' => "Error: " . $e->getMessage()];
        }
        header("Location: feedback.php"); exit;
    }

    // Reopen feedback
    if (isset($_POST['reopen_feedback'])) {
        $fb_id = (int)$_POST['feedback_id'];
        $pdo->prepare("UPDATE feedback SET is_resolved = 0, resolved_by = NULL, resolved_at = NULL WHERE id = ?")->execute([$fb_id]);
        $_SESSION['fb_flash'] = ['type' => 'success', 'message' => "Feedback #{$fb_id} reopened."];
        header("Location: feedback.php"); exit;
    }

    // Delete feedback
    if (isset($_POST['delete_feedback'])) {
        $fb_id = (int)$_POST['feedback_id'];
        try {
            $pdo->prepare("DELETE FROM feedback_attachments WHERE feedback_id = ?")->execute([$fb_id]);
            $pdo->prepare("DELETE FROM feedback WHERE id = ?")->execute([$fb_id]);
            $_SESSION['fb_flash'] = ['type' => 'success', 'message' => "Feedback #{$fb_id} deleted."];
        } catch (Exception $e) {
            $_SESSION['fb_flash'] = ['type' => 'danger', 'message' => "Error: " . $e->getMessage()];
        }
        header("Location: feedback.php"); exit;
    }
}

// ── Data ─────────────────────────────────────────────────────────
$filter_type     = $_GET['type']     ?? '';
$filter_resolved = $_GET['resolved'] ?? '';
$filter_id       = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$totalFeedback    = (int)$pdo->query("SELECT COUNT(*) FROM feedback")->fetchColumn();
$unresolvedCount  = (int)$pdo->query("SELECT COUNT(*) FROM feedback WHERE is_resolved = 0")->fetchColumn();
$resolvedCount    = (int)$pdo->query("SELECT COUNT(*) FROM feedback WHERE is_resolved = 1")->fetchColumn();
$avgRating        = $pdo->query("SELECT ROUND(AVG(rating), 1) FROM feedback WHERE rating IS NOT NULL")->fetchColumn() ?? 0;

$typeCounts = $pdo->query("
    SELECT type, COUNT(*) as cnt FROM feedback GROUP BY type ORDER BY cnt DESC
")->fetchAll(PDO::FETCH_KEY_PAIR);

// Build query
$where   = [];
$params  = [];
if ($filter_type !== '')     { $where[] = 'f.type = ?';        $params[] = $filter_type; }
if ($filter_resolved !== '') { $where[] = 'f.is_resolved = ?'; $params[] = (int)$filter_resolved; }
$whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$feedbackStmt = $pdo->prepare("
    SELECT f.*,
           u.full_name AS user_name, u.email AS user_email,
           a.full_name AS resolver_name
    FROM feedback f
    LEFT JOIN users u ON f.user_id = u.id
    LEFT JOIN users a ON f.resolved_by = a.id
    {$whereSQL}
    ORDER BY f.is_resolved ASC, f.created_at DESC
");
$feedbackStmt->execute($params);
$feedbackList = $feedbackStmt->fetchAll();

// Highlight a specific feedback if ?id= was in the URL (from notification link)
$highlightId = $filter_id;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Feedback Management - Admin</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root { --primary:#e67e22; --primary-dark:#d35400; --secondary:#2c3e50; --secondary-light:#34495e; }
    body { background:linear-gradient(135deg,rgba(0,0,0,.7),rgba(0,0,0,.5)),url('../pics/new.jpg') center/cover no-repeat fixed; min-height:100vh; font-family:'Inter',sans-serif; }
    .navbar { position:relative; z-index:1060; }
    .dropdown-menu { background:rgba(26,37,47,.96); backdrop-filter:blur(10px); border:1px solid rgba(255,255,255,.1); border-radius:16px; padding:.8rem; z-index:1080!important; }
    .dropdown-item { color:rgba(255,255,255,.85); padding:.7rem 1.2rem; border-radius:12px; transition:all .3s; font-weight:500; }
    .dropdown-item:hover { background:rgba(230,126,34,.15); color:#fff; transform:translateX(5px); }
    .dropdown-item i { color:var(--primary); width:1.5rem; }
    .dropdown-divider { border-top:1px solid rgba(255,255,255,.1); }

    .hero { min-height:20vh; display:flex; align-items:center; justify-content:center; text-align:center; color:#fff; position:relative; }
    .hero::before { content:""; position:absolute; inset:0; background:linear-gradient(to bottom,rgba(0,0,0,.3),rgba(0,0,0,.5)); pointer-events:none; }
    .hero-content { position:relative; z-index:2; max-width:800px; padding:2rem; }
    .hero-badge { background:rgba(230,126,34,.2); backdrop-filter:blur(10px); padding:.5rem 1.5rem; border-radius:50px; display:inline-block; margin-bottom:1rem; border:1px solid rgba(255,255,255,.15); font-weight:500; }

    .card { background:rgba(255,255,255,.95); border:none; border-radius:24px; box-shadow:0 20px 40px rgba(0,0,0,.2); overflow:hidden; transition:all .3s; margin-bottom:1.5rem; }
    .card:hover { transform:translateY(-3px); }
    .card-header { background:linear-gradient(135deg,var(--secondary),var(--secondary-light)); color:#fff; font-weight:600; padding:1.2rem 1.5rem; border-bottom:3px solid var(--primary); }
    .card-header h5 { margin:0; display:flex; align-items:center; gap:10px; font-weight:700; }
    .card-header i { color:var(--primary); }

    .stat-card { background:rgba(255,255,255,.95); border-radius:24px; padding:2rem 1.5rem; text-align:center; transition:all .3s; border-bottom:4px solid var(--primary); box-shadow:0 15px 30px rgba(0,0,0,.1); height:100%; }
    .stat-card:hover { transform:translateY(-8px); }
    .stat-icon { font-size:3rem; color:var(--primary); margin-bottom:1rem; }
    .stat-value { font-size:2.5rem; font-weight:800; color:var(--primary); }
    .stat-label { color:#495057; font-weight:600; margin-top:.5rem; font-size:1rem; text-transform:uppercase; }

    .feedback-item { background:#fff; border-radius:16px; padding:1.5rem; margin-bottom:1rem; box-shadow:0 5px 15px rgba(0,0,0,.08); border-left:4px solid transparent; transition:all .3s; }
    .feedback-item:hover { transform:translateX(4px); box-shadow:0 10px 25px rgba(0,0,0,.12); }
    .feedback-item.unresolved { border-left-color:var(--primary); }
    .feedback-item.resolved   { border-left-color:#27ae60; opacity:.85; }
    .feedback-item.highlight  { box-shadow:0 0 0 3px var(--primary), 0 10px 25px rgba(230,126,34,.3); }

    .type-badge { display:inline-block; padding:.3rem .9rem; border-radius:50px; font-weight:600; font-size:.75rem; }
    .type-suggestion  { background:#e3f2fd; color:#1565c0; }
    .type-complaint   { background:#fce4ec; color:#b71c1c; }
    .type-compliment  { background:#e8f5e9; color:#1b5e20; }
    .type-question    { background:#fff3e0; color:#e65100; }
    .type-other       { background:#f3e5f5; color:#4a148c; }

    .rating-stars { color:#f39c12; }
    .btn { border-radius:50px; font-weight:600; padding:.6rem 1.5rem; transition:all .3s; }
    .btn-primary { background:linear-gradient(135deg,var(--primary),var(--primary-dark)); border:none; }
    .btn-sm { padding:.35rem .9rem; font-size:.8rem; }
    .badge { padding:.4rem .9rem; border-radius:50px; font-weight:600; font-size:.75rem; }

    .filter-section { background:rgba(255,255,255,.1); backdrop-filter:blur(10px); border-radius:16px; padding:1.5rem; margin-bottom:2rem; border:1px solid rgba(255,255,255,.1); }
    .filter-section .form-control, .filter-section .form-select { border-radius:50px; background:rgba(255,255,255,.15); border:1px solid rgba(255,255,255,.2); color:#fff; }
    .filter-section .form-select option { background:#1a252f; color:#fff; }

    .modal-content { background:rgba(255,255,255,.97); border:none; border-radius:24px; }
    .modal-header { border-bottom:none; border-radius:24px 24px 0 0; }
    .modal-header.bg-success { background:linear-gradient(135deg,#27ae60,#2ecc71)!important; }
    .modal-header.bg-danger  { background:linear-gradient(135deg,#e74c3c,#c0392b)!important; }
    .modal-header .btn-close { filter:brightness(0) invert(1); }

    .developer-credit { text-align:center; margin:3rem auto; color:rgba(255,255,255,.6); font-size:.9rem; padding-top:1.5rem; border-top:1px solid rgba(255,255,255,.1); max-width:800px; }
    .developer-credit strong { color:var(--primary); }
    @keyframes heartbeat { 0%,100%{transform:scale(1)} 25%{transform:scale(1.1)} 45%{transform:scale(1.1)} }
    .bi-heart-fill { animation:heartbeat 1.5s ease infinite; }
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
            <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
            <li><a class="dropdown-item" href="bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings</a></li>
            <li><a class="dropdown-item" href="food-orders.php"><i class="bi bi-egg-fried me-2"></i>Food Orders</a></li>
            <li><a class="dropdown-item" href="payments.php"><i class="bi bi-cash-stack me-2"></i>Payments</a></li>
            <li><a class="dropdown-item" href="reviews.php"><i class="bi bi-star me-2"></i>Reviews</a></li>
            <li><a class="dropdown-item active" href="feedback.php"><i class="bi bi-chat-dots me-2"></i>Feedback</a></li>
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
    <div class="hero-badge"><i class="bi bi-chat-dots me-2"></i><?=$greeting?>, <?=htmlspecialchars(explode(' ',$admin['full_name'])[0])?>!</div>
    <h1 class="display-4 fw-bold">Feedback Management</h1>
    <p class="lead">Review and respond to guest feedback submissions</p>
  </div>
</section>

<div class="container mt-4 pb-5">

  <?php if(isset($_SESSION['fb_flash'])): ?>
    <div class="alert alert-<?=$_SESSION['fb_flash']['type']?> alert-dismissible fade show">
      <i class="bi bi-<?=$_SESSION['fb_flash']['type']==='success'?'check-circle':'exclamation-triangle'?>-fill me-2"></i>
      <?=htmlspecialchars($_SESSION['fb_flash']['message'])?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php unset($_SESSION['fb_flash']); ?>
  <?php endif; ?>

  <!-- Stats -->
  <div class="row g-4 mb-5">
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-chat-dots"></i></div>
        <div class="stat-value"><?=$totalFeedback?></div>
        <div class="stat-label">Total</div>
        <small>All submissions</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-hourglass-split"></i></div>
        <div class="stat-value"><?=$unresolvedCount?></div>
        <div class="stat-label">Unresolved</div>
        <small>Needs attention</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-check-circle"></i></div>
        <div class="stat-value"><?=$resolvedCount?></div>
        <div class="stat-label">Resolved</div>
        <small>Completed</small>
      </div>
    </div>
    <div class="col-md-3">
      <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-star-fill"></i></div>
        <div class="stat-value"><?=$avgRating?:0?></div>
        <div class="stat-label">Avg Rating</div>
        <small>Satisfaction score</small>
      </div>
    </div>
  </div>

  <!-- Type breakdown -->
  <div class="row g-3 mb-4">
    <?php
    $typeInfo = [
      'suggestion' => ['bg-primary','bi-lightbulb'],
      'complaint'  => ['bg-danger', 'bi-exclamation-triangle'],
      'compliment' => ['bg-success','bi-emoji-smile'],
      'question'   => ['bg-warning','bi-question-circle'],
      'other'      => ['bg-secondary','bi-three-dots'],
    ];
    foreach($typeInfo as $type => [$bg, $icon]):
      $cnt = $typeCounts[$type] ?? 0;
    ?>
    <div class="col">
      <a href="?type=<?=$type?>" class="text-decoration-none">
        <div class="card text-center py-3 <?=($filter_type===$type)?'border border-warning':''?>" style="border-radius:16px;">
          <div class="card-body py-2">
            <i class="bi <?=$icon?> fs-3 mb-2 d-block" style="color:var(--primary)"></i>
            <div class="fw-bold fs-5"><?=$cnt?></div>
            <small class="text-muted"><?=ucfirst($type)?></small>
          </div>
        </div>
      </a>
    </div>
    <?php endforeach; ?>
    <?php if($filter_type||$filter_resolved!==''): ?>
    <div class="col-auto d-flex align-items-center">
      <a href="feedback.php" class="btn btn-sm btn-outline-light">
        <i class="bi bi-x-circle me-1"></i>Clear filters
      </a>
    </div>
    <?php endif; ?>
  </div>

  <!-- Filter bar -->
  <div class="filter-section">
    <div class="row g-3 align-items-center">
      <div class="col-md-3">
        <input type="text" class="form-control" id="searchInput" placeholder="Search by name, subject, message…">
      </div>
      <div class="col-md-2">
        <select class="form-select" id="resolvedFilter" onchange="location.href='?resolved='+this.value+'&type=<?=$filter_type?>'">
          <option value="" <?=$filter_resolved===''?'selected':''?>>All status</option>
          <option value="0" <?=$filter_resolved==='0'?'selected':''?>>Unresolved</option>
          <option value="1" <?=$filter_resolved==='1'?'selected':''?>>Resolved</option>
        </select>
      </div>
      <div class="col-md-2">
        <select class="form-select" id="typeFilter" onchange="location.href='?type='+this.value+'&resolved=<?=$filter_resolved?>'">
          <option value="">All types</option>
          <?php foreach(array_keys($typeInfo) as $t): ?>
          <option value="<?=$t?>" <?=$filter_type===$t?'selected':''?>><?=ucfirst($t)?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
  </div>

  <!-- Feedback list -->
  <div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-chat-dots me-2"></i>Feedback Submissions</h5>
      <div>
        <span class="badge bg-warning me-1"><?=$unresolvedCount?> Unresolved</span>
        <span class="badge bg-success"><?=$resolvedCount?> Resolved</span>
      </div>
    </div>
    <div class="card-body">
      <?php if(empty($feedbackList)): ?>
        <div class="text-center py-5">
          <i class="bi bi-chat-square-text fs-1 text-muted d-block mb-3"></i>
          <h5 class="text-muted">No feedback found</h5>
        </div>
      <?php else: ?>
        <?php foreach($feedbackList as $fb): ?>
        <div class="feedback-item <?=$fb['is_resolved']?'resolved':'unresolved'?> <?=($highlightId===$fb['id'])?'highlight':''?>"
             id="fb-<?=$fb['id']?>"
             data-search="<?=htmlspecialchars(strtolower(($fb['user_name']??'').' '.($fb['name']??'').' '.$fb['subject'].' '.$fb['message']))?>">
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
                  <span class="rating-stars">
                    <?=str_repeat('★',$fb['rating']).str_repeat('☆',5-$fb['rating'])?>
                  </span>
                <?php endif; ?>
              </div>
              <h6 class="fw-bold mb-1"><?=htmlspecialchars($fb['subject'])?></h6>
              <p class="text-muted mb-2" style="font-size:.9rem;"><?=htmlspecialchars(mb_strimwidth($fb['message'],0,200,'…'))?></p>
              <?php if($fb['admin_notes']): ?>
                <div class="p-2 rounded" style="background:#f8f9fa;border-left:3px solid #27ae60;font-size:.85rem;">
                  <strong><i class="bi bi-reply me-1"></i>Admin note:</strong> <?=htmlspecialchars($fb['admin_notes'])?>
                </div>
              <?php endif; ?>
            </div>
            <div class="col-md-4 text-md-end">
              <small class="text-muted d-block mb-2">
                <i class="bi bi-clock me-1"></i><?=date('M d, Y H:i',strtotime($fb['created_at']))?>
              </small>
              <?php if($fb['is_resolved']): ?>
                <small class="text-success d-block mb-2">
                  <i class="bi bi-check-circle-fill me-1"></i>Resolved by <?=htmlspecialchars($fb['resolver_name']??'Admin')?>
                  <br><span class="text-muted"><?=date('M d, Y',strtotime($fb['resolved_at']))?></span>
                </small>
                <div class="d-flex gap-2 justify-content-md-end mt-2">
                  <form method="POST"><input type="hidden" name="feedback_id" value="<?=$fb['id']?>">
                    <button type="submit" name="reopen_feedback" class="btn btn-outline-warning btn-sm">
                      <i class="bi bi-arrow-clockwise me-1"></i>Reopen
                    </button>
                  </form>
                  <button type="button" class="btn btn-danger btn-sm" onclick="openDeleteModal(<?=$fb['id']?>)">
                    <i class="bi bi-trash me-1"></i>Delete
                  </button>
                </div>
              <?php else: ?>
                <button type="button" class="btn btn-success btn-sm mt-2"
                        onclick="openResolveModal(<?=$fb['id']?>, '<?=htmlspecialchars(addslashes($fb['subject']))?>')">
                  <i class="bi bi-check-circle me-1"></i>Mark Resolved
                </button>
                <button type="button" class="btn btn-danger btn-sm mt-2"
                        onclick="openDeleteModal(<?=$fb['id']?>)">
                  <i class="bi bi-trash me-1"></i>Delete
                </button>
              <?php endif; ?>
            </div>
          </div>
        </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </div>

  <div class="text-center mt-4">
    <a href="index.php" class="btn btn-outline-light btn-lg px-5"><i class="bi bi-arrow-left me-2"></i>Back to Dashboard</a>
  </div>

  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1 text-danger"></i>
    by <strong>Klyde M Castro</strong> · <?=date('Y')?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<!-- Resolve Modal -->
<div class="modal fade" id="resolveModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-success text-white">
        <h5 class="modal-title"><i class="bi bi-check-circle me-2"></i>Resolve Feedback</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <form method="POST">
        <input type="hidden" name="feedback_id" id="resolve_id">
        <div class="modal-body">
          <p>Mark this feedback as resolved: <strong id="resolve_subject"></strong></p>
          <div class="mb-3">
            <label class="form-label fw-bold">Admin note for the guest (optional)</label>
            <textarea name="admin_notes" class="form-control" rows="3"
                      placeholder="e.g., We've addressed your concern and updated our policy…"></textarea>
            <small class="text-muted">The guest will receive a notification with this note.</small>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" name="resolve_feedback" class="btn btn-success">
            <i class="bi bi-check-circle me-2"></i>Mark Resolved &amp; Notify Guest
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Delete Modal -->
<div class="modal fade" id="deleteModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-danger text-white">
        <h5 class="modal-title"><i class="bi bi-trash me-2"></i>Delete Feedback</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <form method="POST">
        <input type="hidden" name="feedback_id" id="delete_id">
        <div class="modal-body">
          <div class="alert alert-danger"><i class="bi bi-exclamation-triangle-fill me-2"></i>This cannot be undone.</div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" name="delete_feedback" class="btn btn-danger">
            <i class="bi bi-trash me-2"></i>Delete
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function openResolveModal(id, subject) {
    document.getElementById('resolve_id').value = id;
    document.getElementById('resolve_subject').textContent = subject;
    new bootstrap.Modal(document.getElementById('resolveModal')).show();
}
function openDeleteModal(id) {
    document.getElementById('delete_id').value = id;
    new bootstrap.Modal(document.getElementById('deleteModal')).show();
}

// Search filter
document.getElementById('searchInput')?.addEventListener('keyup', function() {
    const q = this.value.toLowerCase();
    document.querySelectorAll('.feedback-item').forEach(el => {
        el.style.display = (!q || el.dataset.search.includes(q)) ? '' : 'none';
    });
});

// Scroll to highlighted feedback if ?id= is set
<?php if($highlightId): ?>
setTimeout(() => {
    const el = document.getElementById('fb-<?=$highlightId?>');
    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
}, 500);
<?php endif; ?>

// Auto-dismiss alerts
setTimeout(() => document.querySelectorAll('.alert').forEach(a => bootstrap.Alert.getOrCreateInstance(a).close()), 6000);
</script>
</body>
</html>