<?php
// admin/staff/bookings.php — Staff Booking Management (Redesigned to match index)
require_once '../../config.php';
require_once '../../functions.php';

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin','staff'])) {
    header("Location: ../../login.php"); exit;
}

$staffStmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$staffStmt->execute([$_SESSION['user_id']]);
$staff = $staffStmt->fetch();

$hour     = (int)date('H');
$greeting = $hour < 12 ? 'Good Morning' : ($hour < 17 ? 'Good Afternoon' : 'Good Evening');
$today    = date('Y-m-d');

$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$_SESSION['user_id']]);
$notificationCount = (int)$notifStmt->fetchColumn();

$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$_SESSION['user_id']]);
$unreadCount = (int)$unreadStmt->fetchColumn();

// Count pending items for sidebar badges
$pendingFoods = (int)$pdo->query("SELECT COUNT(*) FROM food_orders WHERE order_status = 'pending'")->fetchColumn();
$pendingBookings = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'pending'")->fetchColumn();
$pendingExtensions = (int)$pdo->query("SELECT COUNT(*) FROM stay_extensions WHERE status = 'pending'")->fetchColumn();
$pendingRoomChg = (int)$pdo->query("SELECT COUNT(*) FROM room_change_requests WHERE status = 'pending'")->fetchColumn();
$pendingFeedback = (int)$pdo->query("SELECT COUNT(*) FROM feedback WHERE is_resolved = 0")->fetchColumn();

if (!function_exists('timeAgo')) {
    function timeAgo($dt) {
        $d = time()-strtotime($dt);
        if ($d<60) return $d.'s ago';
        if ($d<3600) return floor($d/60).'m ago';
        if ($d<86400) return floor($d/3600).'h ago';
        return floor($d/86400).'d ago';
    }
}

function staffNotif(PDO $pdo, int $uid, string $type, string $title, string $msg, string $link='my-bookings.php'): void {
    $pdo->prepare("INSERT INTO notifications (user_id,type,title,message,link) VALUES (?,?,?,?,?)")
        ->execute([$uid,$type,$title,$msg,$link]);
}

// ══════════════ POST HANDLERS ══════════════

// Update booking status
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['update_status'])) {
    $bid    = (int)$_POST['booking_id'];
    $status = $_POST['status'];
    $allowed = ['pending','confirmed','checked_in','checked_out','cancelled','no_show'];
    if (in_array($status,$allowed)) {
        try {
            $pdo->beginTransaction();
            $cur = $pdo->prepare("SELECT status,user_id,room_id FROM bookings WHERE id=?"); $cur->execute([$bid]); $cur=$cur->fetch();
            if ($cur) {
                $pdo->prepare("UPDATE bookings SET status=?,updated_at=NOW() WHERE id=?")->execute([$status,$bid]);
                if ($status==='checked_in')  $pdo->prepare("UPDATE rooms SET status='occupied'  WHERE id=?")->execute([$cur['room_id']]);
                elseif ($status==='checked_out') $pdo->prepare("UPDATE rooms SET status='available' WHERE id=?")->execute([$cur['room_id']]);
                elseif (in_array($status,['cancelled','no_show'])) $pdo->prepare("UPDATE rooms SET status='available' WHERE id=?")->execute([$cur['room_id']]);
                staffNotif($pdo,$cur['user_id'],'booking','Booking Updated',"Your booking #$bid status is now ".ucfirst(str_replace('_',' ',$status)).".");
            }
            $pdo->commit();
            $_SESSION['sf']=['t'=>'success','m'=>"Booking #$bid → ".ucfirst($status)];
        } catch(Exception $e){ $pdo->rollBack(); $_SESSION['sf']=['t'=>'danger','m'=>$e->getMessage()]; }
    }
    header("Location: bookings.php"); exit;
}

// Update payment status
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['update_payment'])) {
    $bid    = (int)$_POST['booking_id'];
    $pstatus= $_POST['payment_status'];
    $method = $_POST['payment_method'] ?? 'cash';
    $allowed = ['pending','paid','partial','refunded','failed'];
    if (in_array($pstatus,$allowed)) {
        try {
            $pdo->beginTransaction();
            $chk=$pdo->prepare("SELECT id FROM payments WHERE booking_id=?"); $chk->execute([$bid]);
            if ($chk->fetch()) {
                $pdo->prepare("UPDATE payments SET payment_status=?,payment_method=?,paid_at=NOW() WHERE booking_id=?")->execute([$pstatus,$method,$bid]);
            } else {
                $bk=$pdo->prepare("SELECT total_price,user_id FROM bookings WHERE id=?"); $bk->execute([$bid]); $bk=$bk->fetch();
                if ($bk) $pdo->prepare("INSERT INTO payments (booking_id,user_id,amount,payment_method,payment_status,paid_at) VALUES (?,?,?,?,?,NOW())")->execute([$bid,$bk['user_id'],$bk['total_price'],$method,$pstatus]);
            }
            $uid=$pdo->query("SELECT user_id FROM bookings WHERE id=$bid")->fetchColumn();
            if ($uid) staffNotif($pdo,(int)$uid,'payment','Payment Updated',"Your payment for booking #$bid is now ".ucfirst($pstatus).".");
            $pdo->commit();
            $_SESSION['sf']=['t'=>'success','m'=>"Payment for #$bid → ".ucfirst($pstatus)];
        } catch(Exception $e){ $pdo->rollBack(); $_SESSION['sf']=['t'=>'danger','m'=>$e->getMessage()]; }
    }
    header("Location: bookings.php"); exit;
}

// Handle extension approve/reject
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['handle_extension'])) {
    $eid=$_POST['extension_id']; $action=$_POST['extension_action']; $notes=trim($_POST['admin_notes']??'');
    try {
        $pdo->beginTransaction();
        $ext=$pdo->prepare("SELECT se.*,b.user_id,b.room_id,b.id AS bid,r.room_number FROM stay_extensions se JOIN bookings b ON se.booking_id=b.id JOIN rooms r ON b.room_id=r.id WHERE se.id=?"); $ext->execute([$eid]); $ext=$ext->fetch();
        if (!$ext) throw new Exception("Not found.");
        if ($action==='approve') {
            $pdo->prepare("UPDATE stay_extensions SET status='approved',approved_by=?,approved_at=NOW() WHERE id=?")->execute([$_SESSION['user_id'],$eid]);
            $pdo->prepare("UPDATE bookings SET check_out=?,total_price=total_price+?,updated_at=NOW() WHERE id=?")->execute([$ext['new_check_out'],$ext['additional_cost'],$ext['bid']]);
            staffNotif($pdo,$ext['user_id'],'booking','Extension Approved',"Your stay extended to ".date('M d, Y',strtotime($ext['new_check_out'])).". Extra: ₱".number_format($ext['additional_cost'],2).".");
        } else {
            $pdo->prepare("UPDATE stay_extensions SET status='rejected',approved_by=?,approved_at=NOW() WHERE id=?")->execute([$_SESSION['user_id'],$eid]);
            staffNotif($pdo,$ext['user_id'],'booking','Extension Rejected',"Your extension was rejected.".($notes?" Reason: $notes":''));
        }
        $pdo->commit();
        $_SESSION['sf']=['t'=>'success','m'=>"Extension #$eid ".($action==='approve'?'approved':'rejected')];
    } catch(Exception $e){ $pdo->rollBack(); $_SESSION['sf']=['t'=>'danger','m'=>$e->getMessage()]; }
    header("Location: bookings.php"); exit;
}

// Handle room change approve/reject
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['handle_room_change'])) {
    $cid=$_POST['change_id']; $action=$_POST['room_change_action']; $notes=trim($_POST['admin_notes']??'');
    try {
        $pdo->beginTransaction();
        $chg=$pdo->prepare("SELECT rcr.*,b.user_id,b.check_out,b.id AS bid,rr.room_number AS new_rn,rr.price_per_night AS new_price,rr.status AS new_rs FROM room_change_requests rcr JOIN bookings b ON rcr.booking_id=b.id JOIN rooms rr ON rcr.requested_room_id=rr.id WHERE rcr.id=?"); $chg->execute([$cid]); $chg=$chg->fetch();
        if (!$chg) throw new Exception("Not found.");
        if ($action==='approve') {
            if ($chg['new_rs']!=='available') throw new Exception("Room {$chg['new_rn']} is no longer available.");
            $remaining=max(1,(int)(new DateTime($chg['check_out']))->diff(new DateTime($today))->days);
            $newTotal=$remaining*(float)$chg['new_price'];
            $pdo->prepare("UPDATE bookings SET room_id=?,total_price=? WHERE id=?")->execute([$chg['requested_room_id'],$newTotal,$chg['bid']]);
            $pdo->prepare("UPDATE rooms SET status='available' WHERE id=?")->execute([$chg['current_room_id']]);
            $pdo->prepare("UPDATE rooms SET status='occupied'  WHERE id=?")->execute([$chg['requested_room_id']]);
            $pdo->prepare("UPDATE room_change_requests SET status='completed',processed_by=?,processed_at=NOW(),admin_notes=? WHERE id=?")->execute([$_SESSION['user_id'],$notes,$cid]);
            staffNotif($pdo,$chg['user_id'],'booking','Room Change Approved',"Room changed to {$chg['new_rn']}. Please proceed to your new room.");
        } else {
            $pdo->prepare("UPDATE room_change_requests SET status='rejected',processed_by=?,processed_at=NOW(),admin_notes=? WHERE id=?")->execute([$_SESSION['user_id'],$notes,$cid]);
            staffNotif($pdo,$chg['user_id'],'booking','Room Change Rejected',"Your room change was rejected.".($notes?" Reason: $notes":''));
        }
        $pdo->commit();
        $_SESSION['sf']=['t'=>'success','m'=>"Room change #$cid ".($action==='approve'?'approved':'rejected')];
    } catch(Exception $e){ $pdo->rollBack(); $_SESSION['sf']=['t'=>'danger','m'=>$e->getMessage()]; }
    header("Location: bookings.php"); exit;
}

// Check-in
if (isset($_GET['action']) && $_GET['action']==='checkin' && isset($_GET['id'])) {
    $bid=(int)$_GET['id'];
    try {
        $pdo->beginTransaction();
        $bk=$pdo->prepare("SELECT user_id,room_id FROM bookings WHERE id=? AND status='confirmed'"); $bk->execute([$bid]); $bk=$bk->fetch();
        if ($bk) {
            $pdo->prepare("UPDATE bookings SET status='checked_in',checked_in_at=NOW() WHERE id=?")->execute([$bid]);
            $pdo->prepare("UPDATE rooms SET status='occupied' WHERE id=?")->execute([$bk['room_id']]);
            staffNotif($pdo,$bk['user_id'],'check_in','Check-in Successful','You have been checked in. Enjoy your stay!','dashboard.php');
            $pdo->commit();
            $_SESSION['sf']=['t'=>'success','m'=>"Guest checked in for #$bid"];
        } else { $_SESSION['sf']=['t'=>'danger','m'=>"Check-in failed."]; }
    } catch(Exception $e){ $pdo->rollBack(); $_SESSION['sf']=['t'=>'danger','m'=>$e->getMessage()]; }
    header("Location: bookings.php"); exit;
}

// Check-out
if (isset($_GET['action']) && $_GET['action']==='checkout' && isset($_GET['id'])) {
    $bid=(int)$_GET['id'];
    try {
        $pdo->beginTransaction();
        $bk=$pdo->prepare("SELECT user_id,room_id FROM bookings WHERE id=? AND status='checked_in'"); $bk->execute([$bid]); $bk=$bk->fetch();
        if ($bk) {
            $pdo->prepare("UPDATE bookings SET status='checked_out',checked_out_at=NOW() WHERE id=?")->execute([$bid]);
            $pdo->prepare("UPDATE rooms SET status='available',last_cleaned=CURDATE() WHERE id=?")->execute([$bk['room_id']]);
            staffNotif($pdo,$bk['user_id'],'check_out','Check-out Complete','Thank you for staying! Please leave a review.','reviews.php');
            $pdo->commit();
            $_SESSION['sf']=['t'=>'success','m'=>"Guest checked out for #$bid"];
        } else { $_SESSION['sf']=['t'=>'danger','m'=>"Check-out failed."]; }
    } catch(Exception $e){ $pdo->rollBack(); $_SESSION['sf']=['t'=>'danger','m'=>$e->getMessage()]; }
    header("Location: bookings.php"); exit;
}

// ══════════════ DATA ══════════════
$extensions = $pdo->query("
    SELECT se.*,b.user_id,b.id AS booking_id,u.full_name AS guest_name,r.room_number,a.full_name AS approved_by_name
    FROM stay_extensions se JOIN bookings b ON se.booking_id=b.id JOIN users u ON b.user_id=u.id JOIN rooms r ON b.room_id=r.id LEFT JOIN users a ON se.approved_by=a.id
    ORDER BY FIELD(se.status,'pending','approved','rejected','completed'),se.created_at DESC
")->fetchAll();

$roomChanges = $pdo->query("
    SELECT rcr.*,u.full_name AS guest_name,rc.room_number AS current_room_number,rc.room_type AS current_room_type,rr.room_number AS requested_room_number,rr.room_type AS requested_room_type,rr.price_per_night AS requested_price,rr.status AS requested_room_status,a.full_name AS processed_by_name,b.check_in,b.check_out,b.id AS booking_id
    FROM room_change_requests rcr JOIN bookings b ON rcr.booking_id=b.id JOIN users u ON rcr.user_id=u.id JOIN rooms rc ON rcr.current_room_id=rc.id JOIN rooms rr ON rcr.requested_room_id=rr.id LEFT JOIN users a ON rcr.processed_by=a.id
    ORDER BY FIELD(rcr.status,'pending','approved','completed','rejected'),rcr.created_at DESC
")->fetchAll();

$bookings = $pdo->query("
    SELECT b.*,u.full_name AS guest_name,u.email AS guest_email,u.phone AS guest_phone,
           r.room_number,r.room_type AS actual_room_type,r.price_per_night,
           p.payment_method,p.payment_status,p.amount AS payment_amount,p.paid_at,
           (SELECT COUNT(*) FROM stay_extensions WHERE booking_id=b.id AND status='pending') AS pending_ext,
           (SELECT COUNT(*) FROM room_change_requests WHERE booking_id=b.id AND status='pending') AS pending_rc
    FROM bookings b LEFT JOIN users u ON b.user_id=u.id LEFT JOIN rooms r ON b.room_id=r.id
    LEFT JOIN (SELECT p1.* FROM payments p1 INNER JOIN (SELECT booking_id,MAX(id) AS mid FROM payments WHERE booking_id IS NOT NULL GROUP BY booking_id) p2 ON p1.id=p2.mid) p ON b.id=p.booking_id
    ORDER BY CASE WHEN b.status='pending' THEN 1 WHEN b.status='confirmed' THEN 2 WHEN b.status='checked_in' THEN 3 WHEN b.status='checked_out' THEN 4 ELSE 5 END,b.check_in ASC
")->fetchAll(PDO::FETCH_ASSOC);

$pendingExt   = array_filter($extensions,  fn($e)=>$e['status']==='pending');
$pendingRC    = array_filter($roomChanges, fn($c)=>$c['status']==='pending');
$todayCI      = array_filter($bookings,    fn($b)=>$b['check_in']===$today  && in_array($b['status'],['confirmed','pending']));
$todayCO      = array_filter($bookings,    fn($b)=>$b['check_out']===$today && $b['status']==='checked_in');
$overdue      = array_filter($bookings,    fn($b)=>$b['check_out']<$today   && $b['status']==='checked_in');

$totalPaid    = array_sum(array_map(fn($b)=>($b['payment_status']==='paid'?($b['payment_amount']??$b['total_price']):0), $bookings));
$unpaidCount  = count(array_filter($bookings, fn($b)=>in_array($b['status'],['checked_in','confirmed']) && ($b['payment_status']??'pending')!=='paid'));
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">
  <title>Manage Bookings – Staff Panel | Bayawan Mini Hotel</title>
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
    .stat-card{background:rgba(255,255,255,.95);border-radius:20px;padding:1.2rem 1rem;text-align:center;transition:all .3s;border-bottom:4px solid var(--primary);box-shadow:0 10px 25px rgba(0,0,0,.1);}
    .stat-card:hover{transform:translateY(-5px);}
    .stat-card i{font-size:1.8rem;color:var(--primary);margin-bottom:.4rem;}
    .stat-value{font-size:1.6rem;font-weight:800;color:var(--primary);}
    .stat-label{color:#495057;font-weight:600;font-size:.8rem;text-transform:uppercase;}
    
    /* Cards */
    .card{background:rgba(255,255,255,.95);border:none;border-radius:20px;box-shadow:0 15px 35px rgba(0,0,0,.15);overflow:hidden;transition:all .3s;margin-bottom:1.5rem;}
    .card:hover{transform:translateY(-3px);box-shadow:0 25px 45px rgba(230,126,34,.2);}
    .card-header{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;font-weight:600;padding:1rem 1.5rem;border-bottom:3px solid var(--primary);}
    .card-header h5{margin:0;display:flex;align-items:center;gap:10px;font-weight:700;}
    .card-header i{color:var(--primary);}
    
    /* Badges */
    .room-badge{background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff;padding:.25rem .7rem;border-radius:50px;font-weight:600;font-size:.78rem;display:inline-block;}
    .status-badge{display:inline-block;padding:.3rem .7rem;border-radius:50px;font-weight:600;font-size:.72rem;color:#fff;min-width:80px;text-align:center;}
    .sb-pending   {background:linear-gradient(135deg,#f39c12,#e67e22);}
    .sb-confirmed {background:linear-gradient(135deg,#27ae60,#2ecc71);}
    .sb-checked_in{background:linear-gradient(135deg,#3498db,#2980b9);}
    .sb-checked_out{background:linear-gradient(135deg,#95a5a6,#7f8c8d);}
    .sb-cancelled {background:linear-gradient(135deg,#e74c3c,#c0392b);}
    
    .pay-badge{display:inline-block;padding:.25rem .65rem;border-radius:50px;font-weight:700;font-size:.72rem;color:#fff;}
    .pb-paid     {background:linear-gradient(135deg,#27ae60,#2ecc71);}
    .pb-pending  {background:linear-gradient(135deg,#f39c12,#e67e22);}
    .pb-partial  {background:linear-gradient(135deg,#9b59b6,#8e44ad);}
    .pb-refunded {background:linear-gradient(135deg,#3498db,#2980b9);}
    .pb-failed   {background:linear-gradient(135deg,#e74c3c,#c0392b);}
    
    .eb-pending  {background:linear-gradient(135deg,#f39c12,#e67e22);color:#fff;display:inline-block;padding:.2rem .6rem;border-radius:50px;font-size:.7rem;font-weight:600;}
    .eb-approved {background:linear-gradient(135deg,#27ae60,#2ecc71);color:#fff;display:inline-block;padding:.2rem .6rem;border-radius:50px;font-size:.7rem;font-weight:600;}
    .eb-rejected {background:linear-gradient(135deg,#e74c3c,#c0392b);color:#fff;display:inline-block;padding:.2rem .6rem;border-radius:50px;font-size:.7rem;font-weight:600;}
    .eb-completed{background:linear-gradient(135deg,#95a5a6,#7f8c8d);color:#fff;display:inline-block;padding:.2rem .6rem;border-radius:50px;font-size:.7rem;font-weight:600;}
    
    /* Table */
    .table th{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;font-weight:600;font-size:.78rem;text-transform:uppercase;padding:.85rem;border-bottom:3px solid var(--primary);}
    .table td{padding:.85rem;vertical-align:middle;border-bottom:1px solid rgba(0,0,0,.05);font-size:.875rem;}
    .table tbody tr:hover{background:rgba(230,126,34,.04);}
    
    /* Action buttons */
    .act-btn{padding:.25rem .7rem;font-size:.72rem;border-radius:50px;text-align:center;transition:all .2s;display:inline-block;border:none;cursor:pointer;font-weight:600;text-decoration:none;}
    .act-btn:hover{transform:translateY(-1px);}
    
    .pay-quick{display:flex;gap:.25rem;flex-wrap:wrap;margin-top:.3rem;}
    .pay-btn{border:none;border-radius:50px;padding:.2rem .7rem;font-size:.68rem;font-weight:700;cursor:pointer;transition:all .2s;}
    .pay-btn:hover{transform:translateY(-1px);filter:brightness(1.1);}
    .pay-btn.paid    {background:#27ae60;color:#fff;}
    .pay-btn.pending {background:#f39c12;color:#fff;}
    .pay-btn.partial {background:#9b59b6;color:#fff;}
    .pay-btn.refunded{background:#3498db;color:#fff;}
    
    .status-sel{width:100%;padding:.25rem .5rem;border-radius:50px;border:1px solid rgba(0,0,0,.1);font-weight:600;font-size:.73rem;cursor:pointer;margin-bottom:.25rem;}
    
    .overdue-row{background:rgba(231,76,60,.06)!important;border-left:3px solid #e74c3c;}
    
    /* Filter section */
    .filter-section{background:rgba(255,255,255,.1);backdrop-filter:blur(10px);border-radius:20px;padding:1.2rem;margin-bottom:1.5rem;border:1px solid rgba(255,255,255,.1);}
    .filter-section .form-control,.filter-section .form-select{border-radius:50px;background:rgba(255,255,255,.15);border:1px solid rgba(255,255,255,.2);color:#fff;}
    .filter-section .form-control::placeholder{color:rgba(255,255,255,.5);}
    .filter-section .form-select option{background:#2c3e50;}
    
    /* Buttons */
    .btn{border-radius:50px;font-weight:600;padding:.5rem 1.2rem;transition:all .3s;}
    .btn-primary{background:linear-gradient(135deg,var(--primary),var(--primary-dark));border:none;}
    .btn-primary:hover{transform:translateY(-2px);box-shadow:0 8px 20px rgba(230,126,34,.4);}
    .btn-sm{padding:.3rem .8rem;font-size:.78rem;}
    
    /* Modal */
    .modal-content{background:rgba(255,255,255,.97);border:none;border-radius:20px;}
    .modal-header.grad-success{background:linear-gradient(135deg,#27ae60,#2ecc71)!important;color:#fff;}
    .modal-header.grad-warning{background:linear-gradient(135deg,#f39c12,#e67e22)!important;color:#fff;}
    .modal-header.grad-info{background:linear-gradient(135deg,#3498db,#2980b9)!important;color:#fff;}
    .modal-header .btn-close{filter:brightness(0) invert(1);}
    
    /* Developer credit */
    .developer-credit{text-align:center;margin:3rem auto;color:rgba(255,255,255,.6);font-size:.9rem;padding-top:1.5rem;border-top:1px solid rgba(255,255,255,.1);}
    .developer-credit i.bi-heart-fill{color:#e74c3c;animation:heartbeat 1.5s ease infinite;}
    .developer-credit strong{color:var(--primary);}
    @keyframes heartbeat{0%,100%{transform:scale(1)}25%{transform:scale(1.1)}35%{transform:scale(1.15)}45%{transform:scale(1.1)}}
    
    #today,#extensions-table,#room-changes-table,#filters,#bookings-table{scroll-margin-top:80px;}
    @media(max-width:768px){.hero h1{font-size:1.8rem;}.quick-nav-item{padding:.5rem 1rem;font-size:.8rem;}}
  </style>
</head>
<body>

<!-- Complete Navbar matching index -->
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
            <li><a class="dropdown-item active" href="bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings 
              <?php if($pendingBookings>0):?><span class="badge bg-danger float-end"><?=$pendingBookings?></span><?php endif;?>
            </a></li>
            <li><a class="dropdown-item" href="food-orders.php"><i class="bi bi-egg-fried me-2"></i>Food Orders 
              <?php if($pendingFoods>0):?><span class="badge bg-danger float-end"><?=$pendingFoods?></span><?php endif;?>
            </a></li>
            <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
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
              <?php if($unreadCount>0):?><span class="badge bg-danger float-end"><?=$unreadCount?></span><?php endif;?>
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
    <div class="hero-badge"><i class="bi bi-calendar-check me-2"></i><?=$greeting?>, <?=htmlspecialchars(explode(' ',$staff['full_name'])[0])?>!</div>
    <h1 class="display-4 fw-bold">Manage Bookings</h1>
    <p class="lead">Check-ins · Check-outs · Payments · Room Changes · Extensions</p>
  </div>
</section>

<div class="container mt-4 pb-5">

  <!-- Quick Nav -->
  <div class="quick-nav" id="quickNav">
    <a href="#today"              class="quick-nav-item"><i class="bi bi-calendar-day"></i> Today</a>
    <a href="#room-changes-table" class="quick-nav-item"><i class="bi bi-arrow-left-right"></i> Room Changes<?php if(count($pendingRC)>0):?><span class="badge bg-warning ms-1"><?=count($pendingRC)?></span><?php endif;?></a>
    <a href="#extensions-table"   class="quick-nav-item"><i class="bi bi-calendar-plus"></i> Extensions<?php if(count($pendingExt)>0):?><span class="badge bg-warning ms-1"><?=count($pendingExt)?></span><?php endif;?></a>
    <a href="#filters"            class="quick-nav-item"><i class="bi bi-funnel"></i> Filters</a>
    <a href="#bookings-table"     class="quick-nav-item"><i class="bi bi-list-columns"></i> All Bookings</a>
  </div>

  <!-- Flash Message -->
  <?php if(isset($_SESSION['sf'])): ?>
    <div class="alert alert-<?=$_SESSION['sf']['t']?> alert-dismissible fade show" style="border-radius:16px;">
      <i class="bi bi-<?=$_SESSION['sf']['t']==='success'?'check-circle':'exclamation-triangle'?>-fill me-2"></i>
      <?=htmlspecialchars($_SESSION['sf']['m'])?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php unset($_SESSION['sf']); ?>
  <?php endif; ?>

  <!-- Payment Summary Stats -->
  <div class="row g-3 mb-4">
    <div class="col-6 col-md-3"><div class="stat-card"><i class="bi bi-cash-stack"></i><div class="stat-value">₱<?=number_format($totalPaid,0)?></div><div class="stat-label">Collected</div></div></div>
    <div class="col-6 col-md-3"><div class="stat-card"><i class="bi bi-exclamation-circle"></i><div class="stat-value"><?=$unpaidCount?></div><div class="stat-label">Unpaid Stays</div></div></div>
    <div class="col-6 col-md-3"><div class="stat-card"><i class="bi bi-box-arrow-in-right"></i><div class="stat-value"><?=count($todayCI)?></div><div class="stat-label">Check-ins Today</div></div></div>
    <div class="col-6 col-md-3"><div class="stat-card"><i class="bi bi-box-arrow-right"></i><div class="stat-value"><?=count($todayCO)+count($overdue)?></div><div class="stat-label">Check-outs</div></div></div>
  </div>

  <!-- Today's Check-ins & Check-outs -->
  <div id="today" class="row g-4 mb-5">
    <div class="col-lg-6">
      <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center"><h5><i class="bi bi-box-arrow-in-right"></i>Today's Check-ins</h5><span class="badge bg-primary"><?=count($todayCI)?></span></div>
        <div class="card-body p-0">
          <?php if(empty($todayCI)):?><div class="text-center py-4 text-muted"><i class="bi bi-calendar-x fs-2 d-block mb-2"></i>No check-ins today</div>
          <?php else:?><div class="list-group list-group-flush">
            <?php foreach($todayCI as $b):?>
              <div class="list-group-item d-flex justify-content-between align-items-center">
                <div><strong><?=htmlspecialchars($b['guest_name']??'Guest')?></strong> <span class="room-badge ms-1"><?=htmlspecialchars($b['room_number']??'—')?></span><br><small class="text-muted"><?=ucfirst($b['status'])?></small></div>
                <div class="d-flex gap-1 flex-wrap">
                  <?php if($b['status']==='pending'):?>
                    <form method="POST"><input type="hidden" name="booking_id" value="<?=$b['id']?>"><input type="hidden" name="status" value="confirmed"><input type="hidden" name="update_status" value="1"><button class="act-btn" style="background:#27ae60;color:#fff;" onclick="return confirm('Confirm?')"><i class="bi bi-check-lg"></i> Confirm</button></form>
                  <?php elseif($b['status']==='confirmed'):?>
                    <a href="?action=checkin&id=<?=$b['id']?>" class="act-btn" style="background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff;" onclick="return confirm('Check in?')"><i class="bi bi-box-arrow-in-right"></i> Check In</a>
                  <?php endif;?>
                </div>
              </div>
            <?php endforeach;?></div>
          <?php endif;?>
        </div>
      </div>
    </div>
    <div class="col-lg-6">
      <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center"><h5><i class="bi bi-box-arrow-right"></i>Today's Check-outs</h5><span class="badge bg-secondary"><?=count($todayCO)+count($overdue)?></span></div>
        <div class="card-body p-0">
          <?php if(empty($todayCO)&&empty($overdue)):?><div class="text-center py-4 text-muted"><i class="bi bi-calendar-x fs-2 d-block mb-2"></i>No check-outs today</div>
          <?php else:?><div class="list-group list-group-flush">
            <?php foreach($todayCO as $b):?><div class="list-group-item d-flex justify-content-between align-items-center"><div><strong><?=htmlspecialchars($b['guest_name']??'Guest')?></strong> <span class="room-badge ms-1"><?=htmlspecialchars($b['room_number']??'—')?></span><br><small class="text-muted">₱<?=number_format($b['total_price'],0)?> · <span class="pay-badge pb-<?=$b['payment_status']??'pending'?>"><?=ucfirst($b['payment_status']??'Unpaid')?></span></small></div><a href="?action=checkout&id=<?=$b['id']?>" class="act-btn" style="background:#7f8c8d;color:#fff;" onclick="return confirm('Check out?')"><i class="bi bi-box-arrow-right"></i> Check Out</a></div><?php endforeach;?>
            <?php foreach($overdue as $b):?><div class="list-group-item d-flex justify-content-between align-items-center overdue-row"><div><strong><?=htmlspecialchars($b['guest_name']??'Guest')?></strong> <span class="badge bg-danger ms-1">Overdue</span><br><small class="text-muted">Should've checked out <?=date('M d',strtotime($b['check_out']))?> · <span class="pay-badge pb-<?=$b['payment_status']??'pending'?>"><?=ucfirst($b['payment_status']??'Unpaid')?></span></small></div><a href="?action=checkout&id=<?=$b['id']?>" class="act-btn" style="background:#e74c3c;color:#fff;" onclick="return confirm('Force check out?')"><i class="bi bi-exclamation-triangle"></i> Check Out</a></div><?php endforeach;?>
          </div><?php endif;?>
        </div>
      </div>
    </div>
  </div>

  <!-- Room Changes Table -->
  <div id="room-changes-table" class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-arrow-left-right"></i>Room Change Requests</h5>
      <div><span class="badge bg-warning me-1"><?=count($pendingRC)?> pending</span></div>
    </div>
    <div class="card-body p-0">
      <?php if(empty($roomChanges)):?><div class="text-center py-4 text-muted"><i class="bi bi-check-circle fs-2 d-block mb-2 text-success"></i>No room change requests</div>
      <?php else:?><div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>ID</th><th>Guest</th><th>From</th><th>To</th><th>Status</th><th>Requested</th><th>Actions</th></tr></thead>
        <tbody>
          <?php foreach($roomChanges as $rc):?>
          <tr>
            <td><strong>#<?=$rc['id']?></strong></td>
            <td><strong><?=htmlspecialchars($rc['guest_name'])?></strong><br><small class="text-muted">Booking #<?=$rc['booking_id']?></small></td>
            <td><span class="badge bg-secondary"><?=htmlspecialchars($rc['current_room_number'])?></span></td>
            <td><span class="room-badge"><?=htmlspecialchars($rc['requested_room_number'])?></span><br><small class="text-muted"><?=ucfirst($rc['requested_room_type'])?></small><?php if($rc['status']==='pending'&&$rc['requested_room_status']!=='available'):?><br><small class="text-danger"><i class="bi bi-exclamation-triangle-fill"></i> Not available</small><?php endif;?></td>
            <td><span class="eb-<?=$rc['status']==='completed'?'completed':$rc['status']?>"><?=ucfirst($rc['status'])?></span></td>
            <td><small class="text-muted"><?=timeAgo($rc['created_at'])?></small></td>
            <td>
              <?php if($rc['status']==='pending'):?>
                <div class="d-flex flex-column gap-1">
                  <button class="act-btn" style="background:#27ae60;color:#fff;" onclick="openApproveRC(<?=$rc['id']?>,'<?=addslashes($rc['guest_name'])?>','<?=$rc['current_room_number']?>','<?=$rc['requested_room_number']?>','<?=addslashes($rc['requested_room_type'])?>')" <?=$rc['requested_room_status']!=='available'?'disabled':''?>><i class="bi bi-check-circle me-1"></i>Approve</button>
                  <button class="act-btn" style="background:#f39c12;color:#fff;" onclick="openRejectRC(<?=$rc['id']?>,'<?=addslashes($rc['guest_name'])?>')"><i class="bi bi-x-circle me-1"></i>Reject</button>
                </div>
              <?php else:?>—<?php endif;?>
            </td>
          </tr>
          <?php endforeach;?>
        </tbody>
      </tr></div><?php endif;?>
    </div>
  </div>

  <!-- Extensions Table -->
  <div id="extensions-table" class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-calendar-plus"></i>Stay Extension Requests</h5>
      <div><span class="badge bg-warning me-1"><?=count($pendingExt)?> pending</span></div>
    </div>
    <div class="card-body p-0">
      <?php if(empty($extensions)):?><div class="text-center py-4 text-muted"><i class="bi bi-check-circle fs-2 d-block mb-2 text-success"></i>No extension requests</div>
      <?php else:?><div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>ID</th><th>Guest</th><th>Room</th><th>Original C/O</th><th>New C/O</th><th>Extra Nights</th><th>Add. Cost</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
          <?php foreach($extensions as $ext):?>
          <tr>
            <td><strong>#<?=$ext['id']?></strong></td>
            <td><strong><?=htmlspecialchars($ext['guest_name'])?></strong><br><small class="text-muted">Booking #<?=$ext['booking_id']?></small></td>
            <td><span class="room-badge"><?=htmlspecialchars($ext['room_number'])?></span></td>
            <td><?=date('M d, Y',strtotime($ext['original_check_out']))?></td>
            <td><?=date('M d, Y',strtotime($ext['new_check_out']))?></td>
            <td><span class="badge bg-info">+<?=$ext['days_extended']?></span></td>
            <td class="fw-bold text-primary">₱<?=number_format($ext['additional_cost'],2)?></td>
            <td><span class="eb-<?=$ext['status']?>"><?=ucfirst($ext['status'])?><?php if($ext['approved_by_name']):?><br><small>by <?=htmlspecialchars($ext['approved_by_name'])?></small><?php endif;?></span></td>
            <td>
              <?php if($ext['status']==='pending'):?>
                <div class="d-flex flex-column gap-1">
                  <button class="act-btn" style="background:#27ae60;color:#fff;" onclick="openApproveExt(<?=$ext['id']?>,'<?=addslashes($ext['guest_name'])?>','<?=$ext['room_number']?>',<?=$ext['days_extended']?>,<?=$ext['additional_cost']?>)"><i class="bi bi-check-circle me-1"></i>Approve</button>
                  <button class="act-btn" style="background:#f39c12;color:#fff;" onclick="openRejectExt(<?=$ext['id']?>,'<?=addslashes($ext['guest_name'])?>')"><i class="bi bi-x-circle me-1"></i>Reject</button>
                </div>
              <?php else:?>—<?php endif;?>
            </td>
          </tr>
          <?php endforeach;?>
        </tbody>
      </table></div><?php endif;?>
    </div>
  </div>

  <!-- Filters -->
  <div id="filters" class="filter-section">
    <div class="row g-3 align-items-center">
      <div class="col-md-4"><input type="text" class="form-control" id="searchInput" placeholder="Search guest, room, booking ID…"></div>
      <div class="col-md-3"><select class="form-select" id="statusFilter"><option value="">All Status</option><option value="pending">Pending</option><option value="confirmed">Confirmed</option><option value="checked_in">Checked In</option><option value="checked_out">Checked Out</option><option value="cancelled">Cancelled</option></select></div>
      <div class="col-md-3"><select class="form-select" id="payFilter"><option value="">All Payments</option><option value="paid">Paid</option><option value="pending">Unpaid/Pending</option><option value="partial">Partial</option><option value="refunded">Refunded</option></select></div>
      <div class="col-md-2"><button class="btn btn-primary w-100" onclick="applyFilters()"><i class="bi bi-funnel me-1"></i>Filter</button></div>
    </div>
  </div>

  <!-- All Bookings Table -->
  <div id="bookings-table" class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h5><i class="bi bi-list-columns"></i>All Reservations</h5>
      <div><button class="btn btn-sm btn-outline-light me-2" onclick="window.location.reload()"><i class="bi bi-arrow-clockwise"></i></button><span class="badge bg-primary"><?=count($bookings)?> total</span></div>
    </div>
    <div class="card-body p-0">
      <?php if(empty($bookings)):?><div class="text-center py-5 text-muted"><i class="bi bi-calendar-x fs-1 d-block mb-3"></i>No bookings yet</div>
      <?php else:?>
      <div class="table-responsive">
        <table class="table table-hover align-middle" id="bookingsTable">
          <thead><tr><th>ID</th><th>Guest</th><th>Room</th><th>Check-in</th><th>Check-out</th><th>Nts</th><th>Total</th><th>Status</th><th>Payment</th><th>Req.</th><th>Actions</th></tr></thead>
          <tbody>
            <?php foreach($bookings as $b):
              $nights=ceil((strtotime($b['check_out'])-strtotime($b['check_in']))/86400);
              $pstatus=$b['payment_status']??'pending';
            ?>
            <tr>
              <td><strong>#<?=$b['id']?></strong></td>
              <td><strong><?=htmlspecialchars($b['guest_name']??'Guest')?></strong><br><small class="text-muted"><?=htmlspecialchars($b['guest_email']??'')?></small></td>
              <td><?php if(!empty($b['room_number'])):?><span class="room-badge"><?=htmlspecialchars($b['room_number'])?></span><?php else:?>—<?php endif;?></td>
              <td><?=date('M d',strtotime($b['check_in']))?></td>
              <td><?=date('M d, Y',strtotime($b['check_out']))?></td>
              <td><span class="badge bg-secondary"><?=$nights?></span></td>
              <td class="fw-bold text-primary">₱<?=number_format($b['total_price'],0)?></td>
              <td>
                <form method="POST">
                  <input type="hidden" name="booking_id" value="<?=$b['id']?>">
                  <input type="hidden" name="update_status" value="1">
                  <select name="status" class="status-sel" onchange="this.form.submit()" style="background:<?=
                    $b['status']==='pending'?'#f39c12':($b['status']==='confirmed'?'#27ae60':($b['status']==='checked_in'?'#3498db':($b['status']==='checked_out'?'#95a5a6':'#e74c3c')));?>;color:#fff;">
                    <option value="pending"     <?=$b['status']==='pending'   ?'selected':''?> style="background:#f39c12;">Pending</option>
                    <option value="confirmed"   <?=$b['status']==='confirmed' ?'selected':''?> style="background:#27ae60;">Confirmed</option>
                    <option value="checked_in"  <?=$b['status']==='checked_in'?'selected':''?> style="background:#3498db;">Checked In</option>
                    <option value="checked_out" <?=$b['status']==='checked_out'?'selected':''?> style="background:#95a5a6;">Checked Out</option>
                    <option value="cancelled"   <?=$b['status']==='cancelled' ?'selected':''?> style="background:#e74c3c;">Cancelled</option>
                  </select>
                </form>
                <span class="status-badge sb-<?=$b['status']?>"><?=ucfirst(str_replace('_',' ',$b['status']))?></span>
              </td>
              <td>
                <span class="pay-badge pb-<?=$pstatus?>"><?=ucfirst($pstatus)?></span>
                <?php if(!empty($b['payment_method'])):?>
                  <span class="badge bg-light text-dark ms-1" style="font-size:.65rem;"><?=ucfirst($b['payment_method'])?></span>
                <?php endif;?>
                <?php if(!empty($b['paid_at'])):?>
                  <br><small class="text-muted"><?=date('M d, Y',strtotime($b['paid_at']))?></small>
                <?php endif;?>
                <div class="pay-quick mt-1">
                  <?php foreach(['paid'=>'✓ Paid','pending'=>'Unpaid','partial'=>'Partial','refunded'=>'Refunded'] as $ps=>$lbl):?>
                    <?php if($pstatus!==$ps):?>
                      <form method="POST" style="display:inline;">
                        <input type="hidden" name="booking_id" value="<?=$b['id']?>">
                        <input type="hidden" name="update_payment" value="1">
                        <input type="hidden" name="payment_status" value="<?=$ps?>">
                        <input type="hidden" name="payment_method" value="<?=htmlspecialchars($b['payment_method']??'cash')?>">
                        <button type="submit" class="pay-btn <?=$ps?>" onclick="return confirm('Mark as <?=$lbl?>?')"><?=$lbl?></button>
                      </form>
                    <?php endif;?>
                  <?php endforeach;?>
                </div>
                <button class="act-btn mt-1" style="background:rgba(0,0,0,.08);color:#333;font-size:.65rem;" onclick="openPayModal(<?=$b['id']?>,'<?=$pstatus?>','<?=htmlspecialchars($b['payment_method']??'cash')?>','<?=number_format($b['total_price'],2)?>','<?=htmlspecialchars($b['guest_name']??'Guest')?>')"><i class="bi bi-pencil me-1"></i>Edit Payment</button>
              </td>
              <td class="text-center">
                <?php if($b['pending_ext']>0):?><span class="badge bg-warning mb-1 d-block" title="Pending extensions"><i class="bi bi-calendar-plus"></i> <?=$b['pending_ext']?></span><?php endif;?>
                <?php if($b['pending_rc']>0):?><span class="badge bg-danger d-block" title="Pending room changes"><i class="bi bi-arrow-left-right"></i> <?=$b['pending_rc']?></span><?php elseif($b['pending_ext']==0):?>—<?php endif;?>
              </td>
              <td>
                <div class="d-flex flex-column gap-1">
                  <?php if($b['status']==='pending'):?>
                    <form method="POST"><input type="hidden" name="booking_id" value="<?=$b['id']?>"><input type="hidden" name="status" value="confirmed"><input type="hidden" name="update_status" value="1"><button type="submit" class="act-btn" style="background:#27ae60;color:#fff;" onclick="return confirm('Confirm?')"><i class="bi bi-check-lg"></i> Confirm</button></form>
                  <?php endif;?>
                  <?php if($b['status']==='confirmed' && $b['check_in']===$today):?>
                    <a href="?action=checkin&id=<?=$b['id']?>" class="act-btn" style="background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff;" onclick="return confirm('Check in?')"><i class="bi bi-box-arrow-in-right"></i> Check In</a>
                  <?php endif;?>
                  <?php if($b['status']==='checked_in'):?>
                    <a href="?action=checkout&id=<?=$b['id']?>" class="act-btn" style="border:1px solid #95a5a6;color:#666;" onclick="return confirm('Check out?')"><i class="bi bi-box-arrow-right"></i> Check Out</a>
                  <?php endif;?>
                </div>
              </tr>
            </tr>
            <?php endforeach;?>
          </tbody>
        </table>
      </div>
      <?php endif;?>
      <div class="card-footer"><a href="index.php" class="btn btn-outline-primary btn-sm"><i class="bi bi-arrow-left me-1"></i>Back to Dashboard</a></div>
    </div>
  </div>

  <!-- Developer Credit -->
  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i>
    by <strong>Klyde M Castro</strong> · <?=date('Y')?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<!-- Modals -->
<div class="modal fade" id="approveRCModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header grad-success"><h5 class="modal-title text-white"><i class="bi bi-check-circle-fill me-2"></i>Approve Room Change</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <form method="POST"><input type="hidden" name="change_id" id="arc_id"><input type="hidden" name="room_change_action" value="approve">
    <div class="modal-body"><p>Approve room change for <strong id="arc_guest"></strong>?</p>
      <div class="alert alert-info py-2"><div class="row text-center"><div class="col-5"><small>From</small><br><strong id="arc_from"></strong></div><div class="col-2"><i class="bi bi-arrow-right fs-4 text-primary"></i></div><div class="col-5"><small>To</small><br><strong id="arc_to" class="text-success"></strong></div></div><div class="text-center mt-1"><small class="text-muted" id="arc_type"></small></div></div>
      <div class="mb-3"><label class="form-label fw-bold">Notes (optional)</label><textarea name="admin_notes" class="form-control" rows="2"></textarea></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" name="handle_room_change" class="btn btn-success"><i class="bi bi-check-circle me-1"></i>Approve</button></div>
  </form>
</div></div></div>

<div class="modal fade" id="rejectRCModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header grad-warning"><h5 class="modal-title text-white"><i class="bi bi-x-circle-fill me-2"></i>Reject Room Change</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <form method="POST"><input type="hidden" name="change_id" id="rrc_id"><input type="hidden" name="room_change_action" value="reject">
    <div class="modal-body"><p>Reject change for <strong id="rrc_guest"></strong>?</p><div class="mb-3"><label class="form-label fw-bold">Reason</label><textarea name="admin_notes" class="form-control" rows="3" required></textarea></div></div>
    <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" name="handle_room_change" class="btn btn-warning">Reject</button></div>
  </form>
</div></div></div>

<div class="modal fade" id="approveExtModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header grad-success"><h5 class="modal-title text-white"><i class="bi bi-check-circle-fill me-2"></i>Approve Extension</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <form method="POST"><input type="hidden" name="extension_id" id="aext_id"><input type="hidden" name="extension_action" value="approve">
    <div class="modal-body"><p>Approve extension for <strong id="aext_guest"></strong> (Room <span id="aext_room"></span>)?</p>
      <div class="alert alert-info py-2"><div class="row"><div class="col-6"><small>Extra nights</small><br><strong id="aext_days"></strong></div><div class="col-6"><small>Add. cost</small><br><strong class="text-primary" id="aext_cost"></strong></div></div></div>
      <div class="mb-3"><label class="form-label fw-bold">Notes (optional)</label><textarea name="admin_notes" class="form-control" rows="2"></textarea></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" name="handle_extension" class="btn btn-success">Approve Extension</button></div>
  </form>
</div></div></div>

<div class="modal fade" id="rejectExtModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header grad-warning"><h5 class="modal-title text-white"><i class="bi bi-x-circle-fill me-2"></i>Reject Extension</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <form method="POST"><input type="hidden" name="extension_id" id="rext_id"><input type="hidden" name="extension_action" value="reject">
    <div class="modal-body"><p>Reject extension for <strong id="rext_guest"></strong>?</p><div class="mb-3"><label class="form-label fw-bold">Reason</label><textarea name="admin_notes" class="form-control" rows="3" required></textarea></div></div>
    <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" name="handle_extension" class="btn btn-warning">Reject Extension</button></div>
  </form>
</div></div></div>

<div class="modal fade" id="payModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header grad-info"><h5 class="modal-title text-white"><i class="bi bi-cash-stack me-2"></i>Update Payment</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <form method="POST">
    <input type="hidden" name="booking_id" id="pay_bid">
    <input type="hidden" name="update_payment" value="1">
    <div class="modal-body">
      <p>Update payment for <strong id="pay_guest"></strong> — Total: <strong class="text-primary" id="pay_total"></strong></p>
      <div class="mb-3"><label class="form-label fw-bold">Payment Status</label>
        <div class="d-flex flex-wrap gap-2" id="pay_status_btns">
          <?php foreach(['pending'=>['#f39c12','Unpaid / Pending'],'paid'=>['#27ae60','Paid ✓'],'partial'=>['#9b59b6','Partial'],'refunded'=>['#3498db','Refunded'],'failed'=>['#e74c3c','Failed']] as $ps=>[$col,$lbl]):?>
            <label style="cursor:pointer;"><input type="radio" name="payment_status" value="<?=$ps?>" style="display:none;" onchange="highlightPayBtn(this)"><span class="pay-btn <?=$ps?> pay-radio-btn" id="pay_radio_<?=$ps?>"><?=$lbl?></span></label>
          <?php endforeach;?>
        </div>
      </div>
      <div class="mb-3"><label class="form-label fw-bold">Payment Method</label><select name="payment_method" id="pay_method" class="form-select"><option value="cash">Cash</option><option value="gcash">GCash</option><option value="bank_transfer">Bank Transfer</option><option value="credit_card">Credit Card</option></select></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i>Save Payment</button></div>
  </form>
</div></div></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function openApproveRC(id,guest,from,to,type){document.getElementById('arc_id').value=id;document.getElementById('arc_guest').textContent=guest;document.getElementById('arc_from').textContent=from;document.getElementById('arc_to').textContent=to;document.getElementById('arc_type').textContent=type;new bootstrap.Modal(document.getElementById('approveRCModal')).show();}
function openRejectRC(id,guest){document.getElementById('rrc_id').value=id;document.getElementById('rrc_guest').textContent=guest;new bootstrap.Modal(document.getElementById('rejectRCModal')).show();}
function openApproveExt(id,guest,room,days,cost){document.getElementById('aext_id').value=id;document.getElementById('aext_guest').textContent=guest;document.getElementById('aext_room').textContent=room;document.getElementById('aext_days').textContent=days+' night'+(days!=1?'s':'');document.getElementById('aext_cost').textContent='₱'+parseFloat(cost).toLocaleString(undefined,{minimumFractionDigits:2});new bootstrap.Modal(document.getElementById('approveExtModal')).show();}
function openRejectExt(id,guest){document.getElementById('rext_id').value=id;document.getElementById('rext_guest').textContent=guest;new bootstrap.Modal(document.getElementById('rejectExtModal')).show();}
function openPayModal(bid,pstatus,pmethod,total,guest){
    document.getElementById('pay_bid').value=bid;
    document.getElementById('pay_guest').textContent=guest;
    document.getElementById('pay_total').textContent='₱'+total;
    document.getElementById('pay_method').value=pmethod||'cash';
    document.querySelectorAll('[name="payment_status"]').forEach(r=>{r.checked=r.value===pstatus;});
    highlightPayBtns(pstatus);
    new bootstrap.Modal(document.getElementById('payModal')).show();
}
function highlightPayBtn(el){highlightPayBtns(el.value);}
function highlightPayBtns(val){document.querySelectorAll('.pay-radio-btn').forEach(b=>{b.style.opacity=b.id==='pay_radio_'+val?'1':'0.35';b.style.transform=b.id==='pay_radio_'+val?'scale(1.1)':'scale(1)';});}
function applyFilters(){const s=document.getElementById('searchInput').value.toLowerCase(),st=document.getElementById('statusFilter').value.toLowerCase(),pm=document.getElementById('payFilter').value.toLowerCase();document.querySelectorAll('#bookingsTable tbody tr').forEach(r=>{let show=true;if(s&&!r.textContent.toLowerCase().includes(s))show=false;if(show&&st&&!r.cells[7]?.textContent.toLowerCase().includes(st))show=false;if(show&&pm&&!r.cells[8]?.textContent.toLowerCase().includes(pm))show=false;r.style.display=show?'':'none';});}
document.getElementById('searchInput').addEventListener('keyup',applyFilters);
document.getElementById('statusFilter').addEventListener('change',applyFilters);
document.getElementById('payFilter').addEventListener('change',applyFilters);

// Draggable quick-nav
const qn=document.getElementById('quickNav');let drag=false,sx,sy,il,it;if(qn){qn.addEventListener('mousedown',e=>{if(e.target.tagName==='A')return;drag=true;qn.classList.add('dragging');sx=e.clientX;sy=e.clientY;const r=qn.getBoundingClientRect();il=r.left;it=r.top;e.preventDefault();});document.addEventListener('mousemove',e=>{if(!drag)return;const vw=window.innerWidth,vh=window.innerHeight,r=qn.getBoundingClientRect();qn.style.position='fixed';qn.style.left=Math.max(10,Math.min(vw-r.width-10,il+e.clientX-sx))+'px';qn.style.top=Math.max(10,Math.min(vh-r.height-10,it+e.clientY-sy))+'px';e.preventDefault();});document.addEventListener('mouseup',()=>{drag=false;qn.classList.remove('dragging');});qn.addEventListener('dblclick',()=>{qn.style.position='';qn.style.left='';qn.style.top='';});qn.querySelectorAll('.quick-nav-item').forEach(a=>{a.addEventListener('click',e=>{const t=document.querySelector(a.getAttribute('href'));if(t){e.preventDefault();t.scrollIntoView({behavior:'smooth'});}});});}

setTimeout(()=>document.querySelectorAll('.alert').forEach(el=>bootstrap.Alert.getOrCreateInstance(el).close()),6000);
</script>
</body>
</html>