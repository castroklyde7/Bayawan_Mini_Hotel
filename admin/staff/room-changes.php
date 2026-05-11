<?php
// admin/staff/room-changes.php - Redesigned to match index dashboard style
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
    $request_id = (int)($_POST['request_id'] ?? 0);
    
    if ($action === 'approve' && $request_id) {
        try {
            $pdo->beginTransaction();
            
            // Get request details
            $reqStmt = $pdo->prepare("
                SELECT rcr.*, b.room_id AS current_room_id, b.user_id, b.status AS booking_status
                FROM room_change_requests rcr
                JOIN bookings b ON rcr.booking_id = b.id
                WHERE rcr.id = ?
            ");
            $reqStmt->execute([$request_id]);
            $request = $reqStmt->fetch();
            
            if ($request && $request['status'] === 'pending') {
                $new_room_id = $request['requested_room_id'];
                $booking_id = $request['booking_id'];
                $old_room_id = $request['current_room_id'];
                
                // Check if new room is still available
                $checkRoom = $pdo->prepare("SELECT status FROM rooms WHERE id = ? AND is_active = 1");
                $checkRoom->execute([$new_room_id]);
                $newRoom = $checkRoom->fetch();
                
                if ($newRoom && $newRoom['status'] === 'available') {
                    // Update booking with new room
                    $pdo->prepare("UPDATE bookings SET room_id = ? WHERE id = ?")->execute([$new_room_id, $booking_id]);
                    
                    // Update room statuses
                    $pdo->prepare("UPDATE rooms SET status = 'available' WHERE id = ?")->execute([$old_room_id]);
                    $pdo->prepare("UPDATE rooms SET status = 'occupied' WHERE id = ?")->execute([$new_room_id]);
                    
                    // Update request status
                    $pdo->prepare("
                        UPDATE room_change_requests 
                        SET status = 'approved', processed_by = ?, processed_at = NOW() 
                        WHERE id = ?
                    ")->execute([$_SESSION['user_id'], $request_id]);
                    
                    // Notify guest
                    createNotification($pdo, $request['user_id'], 'booking', 'Room Change Approved',
                        "Your request to change rooms has been approved. You have been moved to the new room.",
                        '../my-bookings.php');
                    
                    $pdo->commit();
                    $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Room change request approved.'];
                } else {
                    throw new Exception("Requested room is no longer available.");
                }
            }
        } catch (Exception $e) {
            $pdo->rollBack();
            $_SESSION['flash'] = ['type' => 'danger', 'msg' => 'Error: ' . $e->getMessage()];
        }
        header("Location: room-changes.php");
        exit;
    }
    
    if ($action === 'reject' && $request_id) {
        $pdo->prepare("
            UPDATE room_change_requests 
            SET status = 'rejected', processed_by = ?, processed_at = NOW(), admin_notes = ?
            WHERE id = ?
        ")->execute([$_SESSION['user_id'], $_POST['admin_notes'] ?? '', $request_id]);
        
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Room change request rejected.'];
        header("Location: room-changes.php");
        exit;
    }
}

// Fetch all room change requests
$requests = $pdo->query("
    SELECT rcr.*, 
           u.full_name AS guest_name, u.email AS guest_email,
           r_cur.room_number AS current_room,
           r_req.room_number AS requested_room,
           r_req.room_type AS requested_room_type,
           r_req.price_per_night AS requested_price,
           b.check_in, b.check_out
    FROM room_change_requests rcr
    JOIN bookings b ON rcr.booking_id = b.id
    JOIN users u ON b.user_id = u.id
    JOIN rooms r_cur ON rcr.current_room_id = r_cur.id
    JOIN rooms r_req ON rcr.requested_room_id = r_req.id
    ORDER BY CASE WHEN rcr.status = 'pending' THEN 0 ELSE 1 END, rcr.created_at DESC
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
    <title>Room Changes – Staff | Bayawan Mini Hotel</title>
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
        
        /* Stat cards */
        .stat-card{background:rgba(255,255,255,.95);border-radius:20px;padding:1rem;text-align:center;transition:all .3s;border-bottom:4px solid var(--primary);box-shadow:0 10px 25px rgba(0,0,0,.1);height:100%;}
        .stat-card:hover{transform:translateY(-6px);}
        .stat-icon{font-size:2rem;color:var(--primary);margin-bottom:.5rem;}
        .stat-value{font-size:1.6rem;font-weight:800;color:var(--primary);}
        .stat-label{color:#495057;font-weight:600;font-size:.75rem;text-transform:uppercase;margin-top:.3rem;}
        
        /* Action grid */
        .action-grid{display:grid;grid-template-columns:repeat(6,1fr);gap:1rem;margin-bottom:2rem;}
        @media(max-width:992px){.action-grid{grid-template-columns:repeat(3,1fr);}}
        @media(max-width:576px){.action-grid{grid-template-columns:repeat(2,1fr);}}
        .action-tile{background:rgba(255,255,255,.95);border-radius:20px;padding:1rem;text-align:center;text-decoration:none;color:var(--secondary);transition:all .3s;border-bottom:4px solid var(--primary);box-shadow:0 5px 12px rgba(0,0,0,.08);position:relative;}
        .action-tile:hover{transform:translateY(-5px);box-shadow:0 15px 30px rgba(230,126,34,.2);color:var(--primary);}
        .action-tile i{font-size:1.8rem;color:var(--primary);margin-bottom:.5rem;display:block;}
        .action-tile .tile-label{font-weight:600;font-size:.8rem;}
        .action-tile .tile-badge{position:absolute;top:8px;right:8px;background:var(--danger);color:#fff;border-radius:50px;padding:.15rem .5rem;font-size:.65rem;font-weight:700;}
        
        /* Request cards */
        .request-card{background:rgba(255,255,255,.95);border-radius:16px;margin-bottom:1rem;transition:all .3s;border-left:4px solid var(--warning);box-shadow:0 2px 8px rgba(0,0,0,.05);}
        .request-card.approved{border-left-color:var(--success);}
        .request-card.rejected{border-left-color:var(--danger);}
        .request-card:hover{transform:translateX(3px);box-shadow:0 5px 15px rgba(0,0,0,.1);}
        
        /* Section title */
        .section-title{display:flex;justify-content:space-between;align-items:center;margin-bottom:1rem;}
        .section-title h5{margin:0;font-weight:700;color:var(--secondary);}
        
        /* Status badges */
        .badge-status{padding:.25rem .6rem;border-radius:50px;font-size:.7rem;font-weight:600;}
        .badge-pending{background:#fef3c7;color:#d97706;}
        .badge-approved{background:#d1fae5;color:#059669;}
        .badge-rejected{background:#fee2e2;color:#dc2626;}
        
        /* Room change arrow */
        .room-arrow{display:inline-flex;align-items:center;font-size:.8rem;}
        .room-badge{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;padding:.2rem .6rem;border-radius:50px;font-size:.7rem;font-weight:500;}
        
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
        
        /* Developer credit */
        .developer-credit{text-align:center;margin:3rem auto;color:rgba(255,255,255,.6);font-size:.9rem;padding-top:1.5rem;border-top:1px solid rgba(255,255,255,.1);}
        .developer-credit i.bi-heart-fill{color:#e74c3c;animation:heartbeat 1.5s ease infinite;}
        .developer-credit strong{color:var(--primary);}
        @keyframes heartbeat{0%,100%{transform:scale(1)}25%{transform:scale(1.1)}35%{transform:scale(1.15)}45%{transform:scale(1.1)}}
        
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
                        <li><a class="dropdown-item" href="extensions.php"><i class="bi bi-calendar-plus me-2"></i>Extensions<?php if($pendingExtensions>0):?><span class="badge bg-danger float-end"><?=$pendingExtensions?></span><?php endif;?></a></li>
                        <li><a class="dropdown-item active" href="room-changes.php"><i class="bi bi-arrow-left-right me-2"></i>Room Changes<?php if($pendingRoomChg>0):?><span class="badge bg-danger float-end"><?=$pendingRoomChg?></span><?php endif;?></a></li>
                        <li><a class="dropdown-item" href="feedback.php"><i class="bi bi-chat-dots me-2"></i>Feedback<?php if($pendingFeedback>0):?><span class="badge bg-danger float-end"><?=$pendingFeedback?></span><?php endif;?></a></li>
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
        <div class="hero-badge"><i class="bi bi-arrow-left-right me-2"></i><?=$greeting?>, <?=htmlspecialchars(explode(' ',$staff['full_name'])[0])?>!</div>
        <h1 class="display-4 fw-bold">Room Change Requests</h1>
        <p class="lead">Manage guest room transfer requests and approve or reject changes</p>
    </div>
</section>

<div class="container mt-4 pb-5">

    <!-- Quick Nav -->
    <div class="quick-nav" id="quickNav">
        <a href="#pending" class="quick-nav-item"><i class="bi bi-clock-history"></i> Pending</a>
        <a href="#processed" class="quick-nav-item"><i class="bi bi-check2-all"></i> Processed</a>
        <a href="bookings.php" class="quick-nav-item"><i class="bi bi-calendar-check"></i> Bookings</a>
        <a href="rooms.php" class="quick-nav-item"><i class="bi bi-door-open"></i> Rooms</a>
        <a href="extensions.php" class="quick-nav-item"><i class="bi bi-calendar-plus"></i> Extensions</a>
    </div>

    <!-- Flash Message -->
    <?php if($flash):?>
        <div class="alert alert-<?=$flash['type']?> alert-dismissible fade show" style="border-radius:16px;">
            <i class="bi bi-<?=$flash['type']==='success'?'check-circle':'exclamation-triangle'?>-fill me-2"></i>
            <?=htmlspecialchars($flash['msg'])?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif;?>

    <!-- Statistics Cards -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-3">
            <div class="stat-card">
                <div class="stat-icon"><i class="bi bi-clock-history"></i></div>
                <div class="stat-value"><?=count(array_filter($requests, fn($r)=>$r['status']==='pending'))?></div>
                <div class="stat-label">Pending</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card">
                <div class="stat-icon"><i class="bi bi-check2-all"></i></div>
                <div class="stat-value"><?=count(array_filter($requests, fn($r)=>$r['status']!=='pending'))?></div>
                <div class="stat-label">Processed</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card">
                <div class="stat-icon"><i class="bi bi-arrow-left-right"></i></div>
                <div class="stat-value"><?=count($requests)?></div>
                <div class="stat-label">Total Requests</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="stat-card">
                <div class="stat-icon"><i class="bi bi-door-open"></i></div>
                <div class="stat-value"><?=$pendingRoomChg?></div>
                <div class="stat-label">Awaiting Action</div>
            </div>
        </div>
    </div>

    <!-- Quick Actions -->
    <div class="action-grid mb-4">
        <a href="bookings.php" class="action-tile">
            <i class="bi bi-calendar-check"></i>
            <div class="tile-label">Bookings</div>
            <?php if($pendingBookings>0):?><span class="tile-badge"><?=$pendingBookings?></span><?php endif;?>
        </a>
        <a href="rooms.php" class="action-tile">
            <i class="bi bi-door-open"></i>
            <div class="tile-label">Rooms</div>
        </a>
        <a href="extensions.php" class="action-tile">
            <i class="bi bi-calendar-plus"></i>
            <div class="tile-label">Extensions</div>
            <?php if($pendingExtensions>0):?><span class="tile-badge"><?=$pendingExtensions?></span><?php endif;?>
        </a>
        <a href="food-orders.php" class="action-tile">
            <i class="bi bi-egg-fried"></i>
            <div class="tile-label">Food Orders</div>
            <?php if($pendingFoods>0):?><span class="tile-badge"><?=$pendingFoods?></span><?php endif;?>
        </a>
        <a href="feedback.php" class="action-tile">
            <i class="bi bi-chat-dots"></i>
            <div class="tile-label">Feedback</div>
            <?php if($pendingFeedback>0):?><span class="tile-badge"><?=$pendingFeedback?></span><?php endif;?>
        </a>
        <a href="messages.php" class="action-tile">
            <i class="bi bi-envelope"></i>
            <div class="tile-label">Messages</div>
            <?php if($unreadMessages>0):?><span class="tile-badge"><?=$unreadMessages?></span><?php endif;?>
        </a>
    </div>

    <!-- Pending Room Changes -->
    <div id="pending">
        <div class="section-title">
            <h5><i class="bi bi-clock-history me-2" style="color:var(--warning);"></i>Pending Room Change Requests</h5>
            <span class="badge bg-warning"><?=count(array_filter($requests, fn($r)=>$r['status']==='pending'))?> pending</span>
        </div>

        <?php 
        $pendings = array_filter($requests, fn($r)=>$r['status']==='pending');
        if(empty($pendings)): ?>
            <div class="text-center py-5 bg-white rounded-4 mb-4">
                <i class="bi bi-check-circle-fill fs-1 text-success d-block mb-3"></i>
                <p class="text-muted">No pending room change requests. All requests have been processed.</p>
            </div>
        <?php else: foreach($pendings as $req): ?>
            <div class="request-card p-3 mb-3">
                <div class="row">
                    <div class="col-md-8">
                        <div class="d-flex align-items-center gap-2 mb-2 flex-wrap">
                            <h6 class="mb-0"><?=htmlspecialchars($req['guest_name'])?></h6>
                            <span class="badge-status badge-pending">Pending</span>
                        </div>
                        <small class="text-muted d-block mb-2"><?=htmlspecialchars($req['guest_email'])?></small>
                        
                        <!-- Room change visualization -->
                        <div class="d-flex align-items-center gap-2 mb-3">
                            <span class="room-badge"><?=htmlspecialchars($req['current_room'])?></span>
                            <i class="bi bi-arrow-right text-primary"></i>
                            <span class="room-badge" style="background:var(--primary);"><?=htmlspecialchars($req['requested_room'])?></span>
                            <span class="badge bg-secondary"><?=ucfirst($req['requested_room_type'])?></span>
                        </div>
                        
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <small class="text-muted">Stay Dates:</small>
                                <div class="fw-semibold"><?=date('M d', strtotime($req['check_in']))?> – <?=date('M d, Y', strtotime($req['check_out']))?></div>
                            </div>
                            <div class="col-6">
                                <small class="text-muted">New Room Rate:</small>
                                <div class="fw-semibold text-success">₱<?=number_format($req['requested_price'], 0)?>/night</div>
                            </div>
                        </div>
                        
                        <?php if($req['reason']):?>
                            <div class="bg-light p-2 rounded mb-2">
                                <small class="text-muted"><i class="bi bi-chat me-1"></i> Reason:</small>
                                <div class="small"><?=htmlspecialchars($req['reason'])?></div>
                            </div>
                        <?php endif;?>
                        
                        <small class="text-muted"><i class="bi bi-clock me-1"></i>Requested: <?=date('M d, Y g:i A', strtotime($req['created_at']))?></small>
                    </div>
                    <div class="col-md-4 text-end mt-3 mt-md-0">
                        <form method="POST" onsubmit="return confirm('Approve this room change request? The guest will be moved immediately.')" class="d-inline">
                            <input type="hidden" name="action" value="approve">
                            <input type="hidden" name="request_id" value="<?=$req['id']?>">
                            <button type="submit" class="btn btn-sm btn-success me-2">
                                <i class="bi bi-check-lg me-1"></i>Approve
                            </button>
                        </form>
                        <button class="btn btn-sm btn-danger" data-bs-toggle="modal" data-bs-target="#rejectModal<?=$req['id']?>">
                            <i class="bi bi-x-lg me-1"></i>Reject
                        </button>
                    </div>
                </div>
            </div>

            <!-- Reject Modal -->
            <div class="modal fade" id="rejectModal<?=$req['id']?>" tabindex="-1">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <form method="POST">
                            <div class="modal-header bg-danger text-white">
                                <h5 class="modal-title"><i class="bi bi-x-circle me-2"></i>Reject Room Change Request</h5>
                                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body">
                                <input type="hidden" name="action" value="reject">
                                <input type="hidden" name="request_id" value="<?=$req['id']?>">
                                <p>Reject request from <strong><?=htmlspecialchars($req['guest_name'])?></strong> for Room <?=htmlspecialchars($req['requested_room'])?>?</p>
                                <div class="mb-3">
                                    <label class="form-label">Reason (optional - will be visible to admin only)</label>
                                    <textarea name="admin_notes" class="form-control" rows="3" placeholder="Reason for rejection..."></textarea>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                <button type="submit" class="btn btn-danger">Confirm Reject</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        <?php endforeach; endif; ?>
    </div>

    <!-- Processed Room Changes -->
    <div id="processed" class="mt-5">
        <div class="section-title">
            <h5><i class="bi bi-check2-all me-2" style="color:var(--success);"></i>Processed Room Change Requests</h5>
            <span class="badge bg-success"><?=count(array_filter($requests, fn($r)=>$r['status']!=='pending'))?> processed</span>
        </div>

        <?php 
        $processed = array_filter($requests, fn($r)=>$r['status']!=='pending');
        if(empty($processed)): ?>
            <div class="text-center py-5 bg-white rounded-4 mb-4">
                <i class="bi bi-inbox fs-1 text-muted d-block mb-3"></i>
                <p class="text-muted">No processed room change requests yet.</p>
            </div>
        <?php else: foreach($processed as $req):
            $statusClass = $req['status'] === 'approved' ? 'badge-approved' : 'badge-rejected';
        ?>
            <div class="request-card <?=$req['status']?> p-3 mb-2">
                <div class="row">
                    <div class="col-md-9">
                        <div class="d-flex align-items-center gap-2 mb-2 flex-wrap">
                            <h6 class="mb-0"><?=htmlspecialchars($req['guest_name'])?></h6>
                            <span class="badge-status <?=$statusClass?>"><?=ucfirst($req['status'])?></span>
                        </div>
                        <div class="d-flex align-items-center gap-2 mb-2">
                            <span class="badge bg-secondary"><?=htmlspecialchars($req['current_room'])?></span>
                            <i class="bi bi-arrow-right text-muted"></i>
                            <span class="badge" style="background:var(--primary);"><?=htmlspecialchars($req['requested_room'])?></span>
                        </div>
                        <?php if($req['admin_notes']):?>
                            <small class="text-muted d-block mt-1"><i class="bi bi-pencil-square me-1"></i>Note: <?=htmlspecialchars($req['admin_notes'])?></small>
                        <?php endif;?>
                    </div>
                    <div class="col-md-3 text-end mt-2 mt-md-0">
                        <small class="text-muted">
                            <i class="bi bi-calendar-check me-1"></i>
                            Processed: <?=date('M d, Y', strtotime($req['processed_at']??$req['created_at']))?>
                        </small>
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