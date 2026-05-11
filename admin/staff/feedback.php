<?php
// admin/staff/feedback.php - Redesigned to match index dashboard style
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../functions.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'staff') {
    header("Location: ../login.php");
    exit;
}

$staffStmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$staffStmt->execute([$_SESSION['user_id']]);
$staff = $staffStmt->fetch();

// Count notifications and messages
$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$_SESSION['user_id']]);
$notificationCount = $notifStmt->fetchColumn();

$msgStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$msgStmt->execute([$_SESSION['user_id']]);
$unreadMessages = $msgStmt->fetchColumn();

// Count pending items for sidebar badges
$pendingFoods = (int)$pdo->query("SELECT COUNT(*) FROM food_orders WHERE order_status = 'pending'")->fetchColumn();
$pendingBookings = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'pending'")->fetchColumn();
$pendingExtensions = (int)$pdo->query("SELECT COUNT(*) FROM stay_extensions WHERE status = 'pending'")->fetchColumn();
$pendingRoomChg = (int)$pdo->query("SELECT COUNT(*) FROM room_change_requests WHERE status = 'pending'")->fetchColumn();
$pendingFeedback = (int)$pdo->query("SELECT COUNT(*) FROM feedback WHERE is_resolved = 0")->fetchColumn();

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $feedback_id = (int)($_POST['feedback_id'] ?? 0);
    
    if ($action === 'resolve' && $feedback_id) {
        $pdo->prepare("
            UPDATE feedback 
            SET is_resolved = 1, resolved_by = ?, resolved_at = NOW(), admin_notes = ?
            WHERE id = ?
        ")->execute([$_SESSION['user_id'], $_POST['admin_notes'] ?? '', $feedback_id]);
        
        createNotification($pdo, $_SESSION['user_id'], 'system', 'Feedback Resolved',
            "Feedback #$feedback_id has been marked as resolved.", 'feedback.php');
        
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Feedback marked as resolved.'];
        header("Location: feedback.php");
        exit;
    }
    
    if ($action === 'delete' && $feedback_id) {
        $pdo->prepare("DELETE FROM feedback WHERE id = ?")->execute([$feedback_id]);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Feedback deleted.'];
        header("Location: feedback.php");
        exit;
    }
}

// Fetch all feedback
$feedback = $pdo->query("
    SELECT f.*, u.full_name AS user_name
    FROM feedback f
    LEFT JOIN users u ON f.user_id = u.id
    ORDER BY CASE WHEN f.is_resolved = 0 THEN 0 ELSE 1 END, f.created_at DESC
")->fetchAll();

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$hour = (int)date('H');
$greeting = $hour < 12 ? 'Good Morning' : ($hour < 17 ? 'Good Afternoon' : 'Good Evening');
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Feedback – Staff | Bayawan Mini Hotel</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root{--primary:#e67e22;--primary-dark:#d35400;--primary-light:#f39c12;--secondary:#2c3e50;--secondary-dark:#1a252f;--secondary-light:#34495e;--success:#27ae60;--danger:#e74c3c;--warning:#f39c12;--info:#3498db;}
        body{background:linear-gradient(135deg,rgba(0,0,0,.7),rgba(0,0,0,.5)),url('../../pics/new.jpg') center/cover no-repeat fixed;min-height:100vh;font-family:'Inter',sans-serif;}
        
        /* Navbar */
        .navbar{position:relative;z-index:1060;}
        .dropdown-menu{background:rgba(26,37,47,.96);backdrop-filter:blur(10px);border:1px solid rgba(255,255,255,.1);border-radius:16px;padding:.8rem;margin-top:.5rem;z-index:1080!important;}
        .dropdown-item{color:rgba(255,255,255,.85);padding:.7rem 1.2rem;border-radius:12px;transition:all .3s;}
        .dropdown-item:hover{background:rgba(230,126,34,.15);color:#fff;transform:translateX(5px);}
        .dropdown-item i{color:var(--primary);width:1.5rem;}
        .dropdown-divider{border-top:1px solid rgba(255,255,255,.1);}
        
        /* Hero */
        .hero{position:relative;min-height:28vh;display:flex;align-items:center;justify-content:center;text-align:center;color:#fff;}
        .hero::before{content:"";position:absolute;inset:0;background:linear-gradient(to bottom,rgba(0,0,0,.3),rgba(0,0,0,.5));pointer-events:none;}
        .hero-content{position:relative;z-index:2;max-width:800px;padding:2rem;}
        .hero h1{font-size:2.5rem;font-weight:800;text-shadow:2px 2px 20px rgba(0,0,0,.3);}
        .hero-badge{background:rgba(230,126,34,.2);backdrop-filter:blur(10px);padding:.5rem 1.5rem;border-radius:50px;display:inline-block;margin-bottom:1rem;border:1px solid rgba(255,255,255,.15);font-weight:500;}
        
        /* Quick nav */
        .quick-nav{background:rgba(20,30,40,.95)!important;backdrop-filter:blur(10px);border-radius:60px;padding:.6rem;margin:1.5rem auto 2rem;max-width:1200px;display:flex;justify-content:center;flex-wrap:wrap;gap:.4rem;border:1px solid rgba(255,255,255,.25);position:sticky;top:10px;z-index:1050;cursor:move;user-select:none;box-shadow:0 10px 30px rgba(0,0,0,.5);}
        .quick-nav-item{color:#fff;padding:.7rem 1.8rem;border-radius:50px;text-decoration:none;font-weight:700;font-size:.95rem;display:inline-flex;align-items:center;gap:8px;transition:all .3s;}
        .quick-nav-item i{color:var(--primary);}
        .quick-nav-item:hover{background:var(--primary);color:#fff;transform:translateY(-2px);}
        .quick-nav-item:hover i{color:#fff;}
        
        /* Stat cards - matching index */
        .stat-card{background:rgba(255,255,255,.95);border-radius:20px;padding:1rem;text-align:center;transition:all .3s;border-bottom:4px solid var(--primary);box-shadow:0 10px 25px rgba(0,0,0,.1);height:100%;}
        .stat-card:hover{transform:translateY(-6px);}
        .stat-icon{font-size:2rem;color:var(--primary);margin-bottom:.5rem;}
        .stat-value{font-size:1.6rem;font-weight:800;color:var(--primary);}
        .stat-label{color:#495057;font-weight:600;font-size:.75rem;text-transform:uppercase;margin-top:.3rem;}
        
        /* Action grid - matching index */
        .action-grid{display:grid;grid-template-columns:repeat(6,1fr);gap:1rem;margin-bottom:2rem;}
        @media(max-width:992px){.action-grid{grid-template-columns:repeat(3,1fr);}}
        @media(max-width:576px){.action-grid{grid-template-columns:repeat(2,1fr);}}
        .action-tile{background:rgba(255,255,255,.95);border-radius:20px;padding:1rem;text-align:center;text-decoration:none;color:var(--secondary);transition:all .3s;border-bottom:4px solid var(--primary);box-shadow:0 5px 12px rgba(0,0,0,.08);position:relative;}
        .action-tile:hover{transform:translateY(-5px);box-shadow:0 15px 30px rgba(230,126,34,.2);color:var(--primary);}
        .action-tile i{font-size:1.8rem;color:var(--primary);margin-bottom:.5rem;display:block;}
        .action-tile .tile-label{font-weight:600;font-size:.8rem;}
        .action-tile .tile-badge{position:absolute;top:8px;right:8px;background:var(--danger);color:#fff;border-radius:50px;padding:.15rem .5rem;font-size:.65rem;font-weight:700;}
        
        /* Feedback cards */
        .feedback-card{background:rgba(255,255,255,.95);border-radius:16px;margin-bottom:1rem;transition:all .3s;border-left:4px solid var(--danger);box-shadow:0 2px 8px rgba(0,0,0,.05);}
        .feedback-card.resolved{border-left-color:var(--success);}
        .feedback-card:hover{transform:translateX(3px);box-shadow:0 5px 15px rgba(0,0,0,.1);}
        
        .star-rating{color:var(--warning);font-size:.8rem;}
        
        /* Section title */
        .section-title{display:flex;justify-content:space-between;align-items:center;margin-bottom:1rem;}
        .section-title h5{margin:0;font-weight:700;color:var(--secondary);}
        
        /* Developer credit */
        .developer-credit{text-align:center;margin:3rem auto;color:rgba(255,255,255,.6);font-size:.9rem;padding-top:1.5rem;border-top:1px solid rgba(255,255,255,.1);}
        .developer-credit i.bi-heart-fill{color:#e74c3c;animation:heartbeat 1.5s ease infinite;}
        .developer-credit strong{color:var(--primary);}
        @keyframes heartbeat{0%,100%{transform:scale(1)}25%{transform:scale(1.1)}35%{transform:scale(1.15)}45%{transform:scale(1.1)}}
        
        /* Badges */
        .badge-feedback-type{padding:.25rem .6rem;border-radius:50px;font-size:.65rem;font-weight:600;}
        .badge-suggestion{background:#e0f2fe;color:#075985;}
        .badge-complaint{background:#fee2e2;color:#b91c1c;}
        .badge-compliment{background:#e5f9e7;color:#15803d;}
        .badge-question{background:#f3e8ff;color:#6b21a5;}
        .badge-other{background:#f1f5f9;color:#475569;}
        
        /* Modal */
        .modal-content{background:rgba(255,255,255,.98);border-radius:20px;border:none;}
        .modal-header{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;border-radius:20px 20px 0 0;border-bottom:3px solid var(--primary);}
        .modal-header.bg-danger{background:linear-gradient(135deg,var(--danger),#c0392b)!important;}
        .modal-header .btn-close{filter:brightness(0) invert(1);}
        
        /* Buttons */
        .btn{border-radius:50px;font-weight:600;padding:.5rem 1.2rem;transition:all .3s;}
        .btn-primary{background:linear-gradient(135deg,var(--primary),var(--primary-dark));border:none;}
        .btn-primary:hover{transform:translateY(-2px);box-shadow:0 10px 20px rgba(230,126,34,.4);}
        .btn-sm{padding:.3rem .8rem;font-size:.8rem;}
        .btn-success{background:linear-gradient(135deg,#27ae60,#2ecc71);border:none;}
        .btn-danger{background:linear-gradient(135deg,#e74c3c,#c0392b);border:none;}
        
        @media(max-width:768px){.hero h1{font-size:1.8rem;}.quick-nav-item{padding:.5rem 1rem;font-size:.8rem;}}
    </style>
</head>
<body>

<!-- Navbar matching index -->
<nav class="navbar navbar-expand-lg navbar-dark">
    <div class="container">
        <a class="navbar-brand fw-bold" href="index.php"><i class="bi bi-building me-2"></i>BAYAWAN HOTEL STAFF</a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav"><span class="navbar-toggler-icon"></span></button>
        <div class="collapse navbar-collapse" id="navbarNav">
            <div class="navbar-nav ms-auto align-items-center">
                <div class="nav-item position-relative me-2">
                    <a class="nav-link" href="notifications.php"><i class="bi bi-bell"></i>
                        <?php if($notificationCount>0):?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.6rem;"><?=$notificationCount?></span><?php endif;?>
                    </a>
                </div>
                <div class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"><i class="bi bi-grid-3x3-gap-fill me-1"></i>Management</a>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><a class="dropdown-item" href="index.php"><i class="bi bi-speedometer2 me-2"></i>Dashboard</a></li>
                        <li><a class="dropdown-item" href="bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings<?php if($pendingBookings>0):?><span class="badge bg-danger float-end"><?=$pendingBookings?></span><?php endif;?></a></li>
                        <li><a class="dropdown-item" href="food-orders.php"><i class="bi bi-egg-fried me-2"></i>Food Orders<?php if($pendingFoods>0):?><span class="badge bg-danger float-end"><?=$pendingFoods?></span><?php endif;?></a></li>
                        <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
                        <li><a class="dropdown-item active" href="feedback.php"><i class="bi bi-chat-dots me-2"></i>Feedback<?php if($pendingFeedback>0):?><span class="badge bg-danger float-end"><?=$pendingFeedback?></span><?php endif;?></a></li>
                        <li><a class="dropdown-item" href="messages.php"><i class="bi bi-envelope me-2"></i>Messages<?php if($unreadMessages>0):?><span class="badge bg-danger float-end"><?=$unreadMessages?></span><?php endif;?></a></li>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item text-danger" href="../../logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</nav>

<!-- Hero Section -->
<section class="hero">
    <div class="hero-content">
        <div class="hero-badge"><i class="bi bi-chat-dots me-2"></i><?=$greeting?>, <?=htmlspecialchars(explode(' ',$staff['full_name'])[0])?>!</div>
        <h1 class="display-4 fw-bold">Guest Feedback</h1>
        <p class="lead">Review, respond to, and manage guest feedback and suggestions</p>
    </div>
</section>

<div class="container mt-4 pb-5">

    <!-- Quick Nav -->
    <div class="quick-nav" id="quickNav">
        <a href="#unresolved" class="quick-nav-item"><i class="bi bi-envelope-exclamation"></i> Unresolved</a>
        <a href="#resolved" class="quick-nav-item"><i class="bi bi-check2-circle"></i> Resolved</a>
        <a href="index.php" class="quick-nav-item"><i class="bi bi-speedometer2"></i> Dashboard</a>
        <a href="bookings.php" class="quick-nav-item"><i class="bi bi-calendar-check"></i> Bookings</a>
        <a href="food-orders.php" class="quick-nav-item"><i class="bi bi-egg-fried"></i> Food Orders</a>
    </div>

    <!-- Flash Message -->
    <?php if($flash):?>
        <div class="alert alert-<?=$flash['type']?> alert-dismissible fade show" style="border-radius:16px;">
            <?=htmlspecialchars($flash['msg'])?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif;?>

    <!-- Statistics Cards -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-3">
            <div class="stat-card">
                <div class="stat-icon"><i class="bi bi-envelope-exclamation"></i></div>
                <div class="stat-value"><?=count(array_filter($feedback, fn($f)=>!$f['is_resolved']))?></div>
                <div class="stat-label">Unresolved</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card">
                <div class="stat-icon"><i class="bi bi-check2-circle"></i></div>
                <div class="stat-value"><?=count(array_filter($feedback, fn($f)=>$f['is_resolved']))?></div>
                <div class="stat-label">Resolved</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card">
                <div class="stat-icon"><i class="bi bi-chat-dots"></i></div>
                <div class="stat-value"><?=count($feedback)?></div>
                <div class="stat-label">Total</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card">
                <div class="stat-icon"><i class="bi bi-star"></i></div>
                <div class="stat-value">
                    <?php
                    $avgRating = $pdo->query("SELECT AVG(rating) FROM feedback WHERE rating IS NOT NULL")->fetchColumn();
                    echo $avgRating ? number_format($avgRating, 1) : '—';
                    ?>
                </div>
                <div class="stat-label">Avg Rating</div>
            </div>
        </div>
    </div>

    <!-- Quick Actions -->
    <div class="action-grid mb-4">
        <a href="#unresolved" class="action-tile">
            <i class="bi bi-envelope-exclamation"></i>
            <div class="tile-label">Unresolved</div>
            <?php if(count(array_filter($feedback, fn($f)=>!$f['is_resolved']))>0):?><span class="tile-badge"><?=count(array_filter($feedback, fn($f)=>!$f['is_resolved']))?></span><?php endif;?>
        </a>
        <a href="#resolved" class="action-tile">
            <i class="bi bi-check2-circle"></i>
            <div class="tile-label">Resolved</div>
        </a>
        <a href="bookings.php" class="action-tile">
            <i class="bi bi-calendar-check"></i>
            <div class="tile-label">Bookings</div>
        </a>
        <a href="food-orders.php" class="action-tile">
            <i class="bi bi-egg-fried"></i>
            <div class="tile-label">Food Orders</div>
        </a>
        <a href="rooms.php" class="action-tile">
            <i class="bi bi-door-open"></i>
            <div class="tile-label">Rooms</div>
        </a>
        <a href="messages.php" class="action-tile">
            <i class="bi bi-envelope"></i>
            <div class="tile-label">Messages</div>
        </a>
    </div>

    <!-- Unresolved Feedback -->
    <div id="unresolved">
        <div class="section-title">
            <h5><i class="bi bi-envelope-exclamation me-2" style="color:var(--primary);"></i>Unresolved Feedback</h5>
            <span class="badge bg-danger"><?=count(array_filter($feedback, fn($f)=>!$f['is_resolved']))?> pending</span>
        </div>

        <?php 
        $unresolved = array_filter($feedback, fn($f)=>!$f['is_resolved']);
        if(empty($unresolved)): ?>
            <div class="text-center py-5 bg-white rounded-4 mb-4">
                <i class="bi bi-check-circle-fill fs-1 text-success d-block mb-3"></i>
                <p class="text-muted">All feedback has been resolved. Great job!</p>
            </div>
        <?php else: foreach($unresolved as $fb):
            $typeClass = '';
            switch($fb['type']){
                case 'suggestion': $typeClass = 'badge-suggestion'; break;
                case 'complaint': $typeClass = 'badge-complaint'; break;
                case 'compliment': $typeClass = 'badge-compliment'; break;
                case 'question': $typeClass = 'badge-question'; break;
                default: $typeClass = 'badge-other';
            }
        ?>
            <div class="feedback-card p-3 mb-3">
                <div class="row">
                    <div class="col-md-8">
                        <div class="d-flex align-items-center gap-2 mb-2 flex-wrap">
                            <h6 class="mb-0"><?=htmlspecialchars($fb['user_name'] ?? 'Anonymous')?></h6>
                            <span class="badge-feedback-type <?=$typeClass?>"><?=ucfirst($fb['type'])?></span>
                        </div>
                        <small class="text-muted d-block mb-2"><?=htmlspecialchars($fb['email'] ?? 'No email provided')?></small>
                        <div class="fw-bold mb-1"><?=htmlspecialchars($fb['subject'])?></div>
                        <p class="text-muted mb-2" style="font-size:.85rem;"><?=nl2br(htmlspecialchars($fb['message']))?></p>
                        <?php if($fb['rating']):?>
                            <div class="star-rating mb-2">
                                <?php for($i=1;$i<=5;$i++):?>
                                    <i class="bi bi-star<?=$i<=$fb['rating']?'-fill':''?>"></i>
                                <?php endfor;?>
                                <span class="text-muted ms-2"><?=$fb['rating']?>/5</span>
                            </div>
                        <?php endif;?>
                        <small class="text-muted"><i class="bi bi-clock me-1"></i><?=date('M d, Y g:i A', strtotime($fb['created_at']))?></small>
                    </div>
                    <div class="col-md-4 text-end mt-3 mt-md-0">
                        <button class="btn btn-sm btn-success me-2" data-bs-toggle="modal" data-bs-target="#resolveModal<?=$fb['id']?>">
                            <i class="bi bi-check-lg me-1"></i>Resolve
                        </button>
                        <button class="btn btn-sm btn-danger" data-bs-toggle="modal" data-bs-target="#deleteModal<?=$fb['id']?>">
                            <i class="bi bi-trash me-1"></i>Delete
                        </button>
                    </div>
                </div>
            </div>

            <!-- Resolve Modal -->
            <div class="modal fade" id="resolveModal<?=$fb['id']?>" tabindex="-1">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <form method="POST">
                            <div class="modal-header">
                                <h5 class="modal-title"><i class="bi bi-check-circle me-2"></i>Resolve Feedback</h5>
                                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body">
                                <input type="hidden" name="action" value="resolve">
                                <input type="hidden" name="feedback_id" value="<?=$fb['id']?>">
                                <p>Mark this feedback as resolved?</p>
                                <div class="mb-3">
                                    <label class="form-label">Admin Notes (internal)</label>
                                    <textarea name="admin_notes" class="form-control" rows="3" placeholder="Add resolution notes..."></textarea>
                                </div>
                                <div class="alert alert-info">
                                    <i class="bi bi-info-circle me-2"></i>
                                    The guest will not see your notes. This is for internal tracking only.
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                <button type="submit" class="btn btn-success">Mark Resolved</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <!-- Delete Modal -->
            <div class="modal fade" id="deleteModal<?=$fb['id']?>" tabindex="-1">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <form method="POST">
                            <div class="modal-header bg-danger text-white">
                                <h5 class="modal-title"><i class="bi bi-exclamation-triangle me-2"></i>Delete Feedback</h5>
                                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="feedback_id" value="<?=$fb['id']?>">
                                <p>Are you sure you want to permanently delete this feedback?</p>
                                <div class="bg-light p-3 rounded">
                                    <small class="text-muted">"<?=htmlspecialchars(mb_strimwidth($fb['message'],0,100,'...'))?>"</small>
                                </div>
                                <p class="text-danger mt-3"><small>This action cannot be undone.</small></p>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                <button type="submit" class="btn btn-danger">Delete Permanently</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        <?php endforeach; endif; ?>
    </div>

    <!-- Resolved Feedback -->
    <div id="resolved" class="mt-5">
        <div class="section-title">
            <h5><i class="bi bi-check2-circle me-2" style="color:var(--success);"></i>Resolved Feedback</h5>
            <span class="badge bg-success"><?=count(array_filter($feedback, fn($f)=>$f['is_resolved']))?> resolved</span>
        </div>

        <?php 
        $resolved = array_filter($feedback, fn($f)=>$f['is_resolved']);
        if(empty($resolved)): ?>
            <div class="text-center py-5 bg-white rounded-4 mb-4">
                <i class="bi bi-inbox fs-1 text-muted d-block mb-3"></i>
                <p class="text-muted">No resolved feedback yet.</p>
            </div>
        <?php else: foreach($resolved as $fb):
            $typeClass = '';
            switch($fb['type']){
                case 'suggestion': $typeClass = 'badge-suggestion'; break;
                case 'complaint': $typeClass = 'badge-complaint'; break;
                case 'compliment': $typeClass = 'badge-compliment'; break;
                case 'question': $typeClass = 'badge-question'; break;
                default: $typeClass = 'badge-other';
            }
        ?>
            <div class="feedback-card resolved p-3 mb-3">
                <div class="row">
                    <div class="col-md-9">
                        <div class="d-flex align-items-center gap-2 mb-2 flex-wrap">
                            <h6 class="mb-0"><?=htmlspecialchars($fb['user_name'] ?? 'Anonymous')?></h6>
                            <span class="badge-feedback-type <?=$typeClass?>"><?=ucfirst($fb['type'])?></span>
                        </div>
                        <div class="fw-bold mb-1"><?=htmlspecialchars($fb['subject'])?></div>
                        <p class="text-muted mb-1" style="font-size:.85rem;"><?=nl2br(htmlspecialchars(mb_strimwidth($fb['message'],0,120,'...')))?></p>
                        <?php if($fb['admin_notes']):?>
                            <small class="text-muted d-block mt-1"><i class="bi bi-pencil-square me-1"></i>Notes: <?=htmlspecialchars($fb['admin_notes'])?></small>
                        <?php endif;?>
                        <small class="text-muted"><i class="bi bi-check-circle me-1" style="color:var(--success);"></i>Resolved: <?=date('M d, Y', strtotime($fb['resolved_at']??$fb['created_at']))?></small>
                    </div>
                    <div class="col-md-3 text-end mt-3 mt-md-0">
                        <small class="text-muted d-block">Submitted: <?=date('M d', strtotime($fb['created_at']))?></small>
                    </div>
                </div>
            </div>
        <?php endforeach; endif; ?>
    </div>

    <!-- Developer Credit -->
    <div class="developer-credit">
        <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i>
        by <strong>Klyde M Castro</strong> · <?=date('Y')?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Movable Quick Navigation
const qn = document.getElementById('quickNav');
let drag = false, sx, sy, il, it;
if(qn){
    qn.addEventListener('mousedown', e => {
        if(e.target === qn || e.target.classList.contains('quick-nav')){
            drag = true;
            qn.classList.add('dragging');
            sx = e.clientX;
            sy = e.clientY;
            const r = qn.getBoundingClientRect();
            il = r.left;
            it = r.top;
            e.preventDefault();
        }
    });
    document.addEventListener('mousemove', e => {
        if(!drag) return;
        const vw = window.innerWidth, vh = window.innerHeight, r = qn.getBoundingClientRect();
        qn.style.position = 'fixed';
        qn.style.left = Math.max(10, Math.min(vw - r.width - 10, il + e.clientX - sx)) + 'px';
        qn.style.top = Math.max(10, Math.min(vh - r.height - 10, it + e.clientY - sy)) + 'px';
        e.preventDefault();
    });
    document.addEventListener('mouseup', () => { drag = false; qn.classList.remove('dragging'); });
    qn.addEventListener('dblclick', () => { qn.style.position = ''; qn.style.left = ''; qn.style.top = ''; });
    qn.querySelectorAll('.quick-nav-item').forEach(a => {
        a.addEventListener('click', e => {
            const t = document.querySelector(a.getAttribute('href'));
            if(t){ e.preventDefault(); t.scrollIntoView({ behavior: 'smooth' }); }
        });
    });
}

// Auto-dismiss alerts
setTimeout(() => {
    document.querySelectorAll('.alert').forEach(el => {
        let bsAlert = bootstrap.Alert.getOrCreateInstance(el);
        bsAlert.close();
    });
}, 4000);
</script>
</body>
</html>