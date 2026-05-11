<?php
// admin/staff/rooms.php - Redesigned to match index dashboard style (COMPLETE NAVBAR)
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../functions.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'staff') {
    header("Location: ../login.php");
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$staff = $stmt->fetch();

$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$_SESSION['user_id']]);
$notificationCount = $notifStmt->fetchColumn();

$msgStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$msgStmt->execute([$_SESSION['user_id']]);
$unreadMessages = $msgStmt->fetchColumn();

$pendingFoods = (int)$pdo->query("SELECT COUNT(*) FROM food_orders WHERE order_status = 'pending'")->fetchColumn();
$pendingBookings = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'pending'")->fetchColumn();
$pendingExtensions = (int)$pdo->query("SELECT COUNT(*) FROM stay_extensions WHERE status = 'pending'")->fetchColumn();
$pendingRoomChg = (int)$pdo->query("SELECT COUNT(*) FROM room_change_requests WHERE status = 'pending'")->fetchColumn();
$pendingFeedback = (int)$pdo->query("SELECT COUNT(*) FROM feedback WHERE is_resolved = 0")->fetchColumn();

// POST: update room status
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rid = (int)$_POST['room_id'];
    $newStatus = $_POST['new_status'] ?? '';
    $allowed = ['available', 'cleaning', 'maintenance'];
    if ($rid && in_array($newStatus, $allowed)) {
        $pdo->prepare("UPDATE rooms SET status = ? WHERE id = ?")->execute([$newStatus, $rid]);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => "Room status updated to $newStatus."];
    }
    header("Location: rooms.php");
    exit;
}

$rooms = $pdo->query("
    SELECT r.*,
        b.id AS booking_id, b.check_in, b.check_out, b.status AS booking_status, b.guests,
        u.full_name AS guest_name, u.phone AS guest_phone
    FROM rooms r
    LEFT JOIN bookings b ON r.id = b.room_id AND b.status IN('checked_in','confirmed')
        AND b.check_in <= CURDATE() AND b.check_out > CURDATE()
    LEFT JOIN users u ON b.user_id = u.id
    WHERE r.is_active = 1
    ORDER BY r.floor, r.room_number
")->fetchAll();

$byCounts = ['available' => 0, 'occupied' => 0, 'cleaning' => 0, 'maintenance' => 0, 'booked' => 0];
foreach ($rooms as $r) {
    $s = $r['booking_status'] === 'checked_in' ? 'occupied' : ($r['booking_status'] === 'confirmed' ? 'booked' : $r['status']);
    if (isset($byCounts[$s]))
        $byCounts[$s]++;
}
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
    <title>Rooms – Staff | Bayawan Mini Hotel</title>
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
        .stat-card{background:rgba(255,255,255,.95);border-radius:20px;padding:1.5rem 1rem;text-align:center;transition:all .3s;border-bottom:4px solid var(--primary);box-shadow:0 10px 25px rgba(0,0,0,.1);height:100%;}
        .stat-card:hover{transform:translateY(-6px);}
        .stat-icon{font-size:2.2rem;color:var(--primary);margin-bottom:.6rem;}
        .stat-value{font-size:2rem;font-weight:800;color:var(--primary);}
        .stat-label{color:#495057;font-weight:600;font-size:.85rem;text-transform:uppercase;margin-top:.3rem;}
        
        /* Room cards */
        .room-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:1.2rem;margin-bottom:2rem;}
        .room-card{background:rgba(255,255,255,.95);border-radius:20px;padding:1.2rem;transition:all .3s;border-bottom:4px solid var(--primary);box-shadow:0 5px 15px rgba(0,0,0,.08);cursor:pointer;}
        .room-card:hover{transform:translateY(-5px);box-shadow:0 15px 35px rgba(230,126,34,.2);}
        .room-card.available{border-bottom-color:#27ae60;}
        .room-card.occupied{border-bottom-color:#f97316;}
        .room-card.cleaning{border-bottom-color:#3498db;}
        .room-card.maintenance{border-bottom-color:#e74c3c;}
        .room-card.booked{border-bottom-color:#a855f7;}
        
        .room-number{font-size:1.4rem;font-weight:800;color:var(--secondary);margin-bottom:.2rem;}
        .room-type{font-size:.75rem;color:#888;margin-bottom:.5rem;}
        .room-status-badge{display:inline-block;padding:.2rem .6rem;border-radius:50px;font-size:.65rem;font-weight:600;}
        .status-available{background:#e5f9e7;color:#15803d;}
        .status-occupied{background:#fff3e6;color:#c2410c;}
        .status-cleaning{background:#e0f2fe;color:#075985;}
        .status-maintenance{background:#fee2e2;color:#b91c1c;}
        .status-booked{background:#f3e8ff;color:#6b21a5;}
        
        .guest-info{font-size:.75rem;color:#555;margin-top:.5rem;padding-top:.5rem;border-top:1px solid #eee;}
        .price{font-size:.9rem;font-weight:700;color:var(--primary);margin-top:.5rem;}
        
        /* Modal */
        .modal-content{background:rgba(255,255,255,.98);border-radius:20px;border:none;}
        .modal-header{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;border-radius:20px 20px 0 0;border-bottom:3px solid var(--primary);}
        .modal-header .btn-close{filter:brightness(0) invert(1);}
        
        /* Buttons */
        .btn{border-radius:50px;font-weight:600;padding:.5rem 1.2rem;transition:all .3s;}
        .btn-primary{background:linear-gradient(135deg,var(--primary),var(--primary-dark));border:none;}
        .btn-primary:hover{transform:translateY(-2px);box-shadow:0 10px 20px rgba(230,126,34,.4);}
        .btn-sm{padding:.3rem .8rem;font-size:.8rem;}
        
        /* Action grid */
        .action-grid{display:grid;grid-template-columns:repeat(6,1fr);gap:1rem;margin-bottom:2rem;}
        @media(max-width:992px){.action-grid{grid-template-columns:repeat(3,1fr);}}
        @media(max-width:576px){.action-grid{grid-template-columns:repeat(2,1fr);}}
        .action-tile{background:rgba(255,255,255,.95);border-radius:20px;padding:1rem;text-align:center;text-decoration:none;color:var(--secondary);transition:all .3s;border-bottom:4px solid var(--primary);box-shadow:0 5px 12px rgba(0,0,0,.08);position:relative;}
        .action-tile:hover{transform:translateY(-5px);box-shadow:0 15px 30px rgba(230,126,34,.2);color:var(--primary);}
        .action-tile i{font-size:1.8rem;color:var(--primary);margin-bottom:.5rem;display:block;}
        .action-tile .tile-label{font-weight:600;font-size:.8rem;}
        .action-tile .tile-badge{position:absolute;top:8px;right:8px;background:var(--danger);color:#fff;border-radius:50px;padding:.15rem .5rem;font-size:.65rem;font-weight:700;}
        
        /* Sections */
        .section-title{display:flex;justify-content:space-between;align-items:center;margin-bottom:1.2rem;}
        .section-title h5{margin:0;font-weight:700;color:var(--secondary);}
        
        /* Developer credit */
        .developer-credit{text-align:center;margin:3rem auto;color:rgba(255,255,255,.6);font-size:.9rem;padding-top:1.5rem;border-top:1px solid rgba(255,255,255,.1);}
        .developer-credit i.bi-heart-fill{color:#e74c3c;animation:heartbeat 1.5s ease infinite;}
        .developer-credit strong{color:var(--primary);}
        @keyframes heartbeat{0%,100%{transform:scale(1)}25%{transform:scale(1.1)}35%{transform:scale(1.15)}45%{transform:scale(1.1)}}
        
        @media(max-width:768px){.hero h1{font-size:1.8rem;}.quick-nav-item{padding:.5rem 1rem;font-size:.8rem;}}
    </style>
</head>
<body>

<!-- COMPLETE NAVBAR matching index dashboard -->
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
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item" href="bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings 
                            <?php if($pendingBookings>0):?><span class="badge bg-danger float-end"><?=$pendingBookings?></span><?php endif;?>
                        </a></li>
                        <li><a class="dropdown-item" href="food-orders.php"><i class="bi bi-egg-fried me-2"></i>Food Orders 
                            <?php if($pendingFoods>0):?><span class="badge bg-danger float-end"><?=$pendingFoods?></span><?php endif;?>
                        </a></li>
                        <li><a class="dropdown-item active" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
                        <li><a class="dropdown-item" href="extensions.php"><i class="bi bi-calendar-plus me-2"></i>Extensions 
                            <?php if($pendingExtensions>0):?><span class="badge bg-warning float-end"><?=$pendingExtensions?></span><?php endif;?>
                        </a></li>
                        <li><a class="dropdown-item" href="room-changes.php"><i class="bi bi-arrow-left-right me-2"></i>Room Changes 
                            <?php if($pendingRoomChg>0):?><span class="badge bg-warning float-end"><?=$pendingRoomChg?></span><?php endif;?>
                        </a></li>
                        <li><a class="dropdown-item" href="feedback.php"><i class="bi bi-chat-dots me-2"></i>Feedback 
                            <?php if($pendingFeedback>0):?><span class="badge bg-warning float-end"><?=$pendingFeedback?></span><?php endif;?>
                        </a></li>
                        <li><a class="dropdown-item" href="messages.php"><i class="bi bi-envelope me-2"></i>Messages 
                            <?php if($unreadMessages>0):?><span class="badge bg-danger float-end"><?=$unreadMessages?></span><?php endif;?>
                        </a></li>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item" href="notifications.php"><i class="bi bi-bell me-2"></i>Notifications 
                            <?php if($notificationCount>0):?><span class="badge bg-danger float-end"><?=$notificationCount?></span><?php endif;?>
                        </a></li>
                        <?php if($_SESSION['role']==='admin'):?>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="../index.php"><i class="bi bi-shield-lock me-2"></i>Admin Panel</a></li>
                        <?php endif;?>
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
        <div class="hero-badge"><i class="bi bi-door-open me-2"></i><?=$greeting?>, <?=htmlspecialchars(explode(' ',$staff['full_name'])[0])?>!</div>
        <h1 class="display-4 fw-bold">Room Management</h1>
        <p class="lead">Monitor room status, view occupancy, and update room conditions</p>
    </div>
</section>

<div class="container mt-4 pb-5">

    <!-- Quick Nav -->
    <div class="quick-nav" id="quickNav">
        <a href="#stats" class="quick-nav-item"><i class="bi bi-graph-up"></i> Stats</a>
        <a href="#rooms-list" class="quick-nav-item"><i class="bi bi-grid-3x3"></i> Rooms</a>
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
    <div id="stats" class="row g-3 mb-4">
        <div class="col-6 col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-door-open"></i></div><div class="stat-value"><?=$byCounts['available']??0?></div><div class="stat-label">Available</div></div></div>
        <div class="col-6 col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-person-fill"></i></div><div class="stat-value"><?=$byCounts['occupied']??0?></div><div class="stat-label">Occupied</div></div></div>
        <div class="col-6 col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-brush"></i></div><div class="stat-value"><?=$byCounts['cleaning']??0?></div><div class="stat-label">Cleaning</div></div></div>
        <div class="col-6 col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-tools"></i></div><div class="stat-value"><?=$byCounts['maintenance']??0?></div><div class="stat-label">Maintenance</div></div></div>
        <div class="col-6 col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-calendar-check"></i></div><div class="stat-value"><?=$byCounts['booked']??0?></div><div class="stat-label">Booked</div></div></div>
        <div class="col-6 col-md-2"><div class="stat-card"><div class="stat-icon"><i class="bi bi-building"></i></div><div class="stat-value"><?=array_sum($byCounts)?></div><div class="stat-label">Total Rooms</div></div></div>
    </div>

    <!-- Quick Actions -->
    <div class="action-grid mb-4">
        <a href="bookings.php#extensions-table" class="action-tile">
            <i class="bi bi-calendar-plus"></i>
            <div class="tile-label">Extensions</div>
            <?php if($pendingExtensions>0):?><span class="tile-badge"><?=$pendingExtensions?></span><?php endif;?>
        </a>
        <a href="bookings.php#room-changes-table" class="action-tile">
            <i class="bi bi-arrow-left-right"></i>
            <div class="tile-label">Room Changes</div>
            <?php if($pendingRoomChg>0):?><span class="tile-badge"><?=$pendingRoomChg?></span><?php endif;?>
        </a>
        <a href="food-orders.php" class="action-tile">
            <i class="bi bi-egg-fried"></i>
            <div class="tile-label">Food Orders</div>
            <?php if($pendingFoods>0):?><span class="tile-badge"><?=$pendingFoods?></span><?php endif;?>
        </a>
        <a href="bookings.php" class="action-tile">
            <i class="bi bi-calendar-check"></i>
            <div class="tile-label">Bookings</div>
            <?php if($pendingBookings>0):?><span class="tile-badge"><?=$pendingBookings?></span><?php endif;?>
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

    <!-- Rooms List by Floor -->
    <div id="rooms-list">
        <div class="section-title">
            <h5><i class="bi bi-grid-3x3-gap-fill me-2" style="color:var(--primary);"></i>Rooms by Floor</h5>
        </div>

        <?php
        $floors = [];
        foreach($rooms as $r) $floors[$r['floor']][] = $r;
        ksort($floors);
        foreach($floors as $floorNum => $floorRooms):
        ?>
        <div class="mb-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h6 style="color:var(--secondary);font-weight:700;"><i class="bi bi-layers me-2" style="color:var(--primary);"></i>Floor <?=$floorNum?></h6>
                <span class="badge bg-secondary"><?=count($floorRooms)?> rooms</span>
            </div>
            <div class="room-grid">
                <?php foreach($floorRooms as $r):
                    $dispStatus = $r['booking_status'] === 'checked_in' ? 'occupied' : ($r['booking_status'] === 'confirmed' ? 'booked' : $r['status']);
                    $statusBadgeClass = '';
                    switch($dispStatus){
                        case 'available': $statusBadgeClass = 'status-available'; break;
                        case 'occupied': $statusBadgeClass = 'status-occupied'; break;
                        case 'cleaning': $statusBadgeClass = 'status-cleaning'; break;
                        case 'maintenance': $statusBadgeClass = 'status-maintenance'; break;
                        case 'booked': $statusBadgeClass = 'status-booked'; break;
                    }
                ?>
                <div class="room-card <?=$dispStatus?>" data-bs-toggle="modal" data-bs-target="#roomModal<?=$r['id']?>">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <div class="room-number"><?=htmlspecialchars($r['room_number'])?></div>
                            <div class="room-type"><?=ucfirst($r['room_type'])?></div>
                        </div>
                        <span class="room-status-badge <?=$statusBadgeClass?>"><?=ucfirst($dispStatus)?></span>
                    </div>
                    <?php if($r['guest_name']):?>
                        <div class="guest-info">
                            <i class="bi bi-person-fill me-1" style="color:var(--primary);"></i>
                            <strong><?=htmlspecialchars($r['guest_name'])?></strong>
                            <?php if($r['check_out']):?>
                                <br><small><i class="bi bi-calendar3 me-1"></i>Checkout: <?=date('M d',strtotime($r['check_out']))?></small>
                            <?php endif;?>
                        </div>
                    <?php endif;?>
                    <div class="price">₱<?=number_format($r['price_per_night'],0)?> / night</div>
                </div>

                <!-- Room Detail Modal -->
                <div class="modal fade" id="roomModal<?=$r['id']?>" tabindex="-1">
                    <div class="modal-dialog modal-dialog-centered">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title">Room <?=htmlspecialchars($r['room_number'])?> <small style="opacity:.7;">· <?=ucfirst($r['room_type'])?></small></h5>
                                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body">
                                <div class="row g-3 mb-3">
                                    <div class="col-6"><small class="text-muted">Status</small><br><strong><?=ucfirst($dispStatus)?></strong></div>
                                    <div class="col-6"><small class="text-muted">Floor</small><br><strong>Floor <?=$r['floor']?></strong></div>
                                    <div class="col-6"><small class="text-muted">Capacity</small><br><strong><?=$r['capacity']?> guests</strong></div>
                                    <div class="col-6"><small class="text-muted">Rate</small><br><strong>₱<?=number_format($r['price_per_night'],0)?>/night</strong></div>
                                </div>
                                <?php if($r['amenities']):?>
                                    <div class="mb-3"><small class="text-muted">Amenities</small><p class="mb-0"><?=htmlspecialchars($r['amenities'])?></p></div>
                                <?php endif;?>
                                <?php if($r['guest_name']):?>
                                    <div class="bg-light p-3 rounded mb-3">
                                        <strong><i class="bi bi-person-fill me-2" style="color:var(--primary);"></i>Current Guest</strong>
                                        <div class="mt-1"><?=htmlspecialchars($r['guest_name'])?></div>
                                        <?php if($r['guest_phone']):?><div class="small text-muted"><?=htmlspecialchars($r['guest_phone'])?></div><?php endif;?>
                                        <?php if($r['check_in']):?><div class="small text-muted mt-1"><i class="bi bi-calendar3 me-1"></i><?=date('M d',strtotime($r['check_in']))?> – <?=date('M d, Y',strtotime($r['check_out']))?></div><?php endif;?>
                                    </div>
                                <?php endif;?>
                                <?php if(!$r['guest_name'] && $dispStatus !== 'occupied'):?>
                                    <div>
                                        <small class="text-muted">Update Status</small>
                                        <form method="POST" class="d-flex gap-2 flex-wrap mt-2">
                                            <input type="hidden" name="room_id" value="<?=$r['id']?>">
                                            <?php foreach(['available','cleaning','maintenance'] as $ns): if($ns !== $dispStatus):?>
                                                <button type="submit" name="new_status" value="<?=$ns?>" class="btn btn-sm btn-outline-primary" onclick="return confirm('Set room to <?=$ns?>?')"><?=ucfirst($ns)?></button>
                                            <?php endif; endforeach;?>
                                        </form>
                                    </div>
                                <?php endif;?>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endforeach;?>
            </div>
        </div>
        <?php endforeach;?>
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