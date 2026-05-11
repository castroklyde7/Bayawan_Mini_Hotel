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

$today      = date('Y-m-d');
$thisMonth  = date('Y-m');

// ── Navbar counts ────────────────────────────────────────────────
$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
$unreadStmt->execute([$_SESSION['user_id']]);
$unreadCount = (int)$unreadStmt->fetchColumn();

$notifStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
$notifStmt->execute([$_SESSION['user_id']]);
$notificationCount = (int)$notifStmt->fetchColumn();

// ── Active booking ───────────────────────────────────────────────
$abS = $pdo->prepare("SELECT b.*,r.room_number,r.room_type,r.floor FROM bookings b LEFT JOIN rooms r ON b.room_id=r.id WHERE b.user_id=? AND b.status='checked_in' AND b.check_in<=? AND b.check_out>? LIMIT 1");
$abS->execute([$_SESSION['user_id'],$today,$today]);
$activeBooking    = $abS->fetch();
$hasActiveBooking = (bool)$activeBooking;

$hour     = (int)date('H');
$greeting = $hour < 12 ? 'Good Morning' : ($hour < 17 ? 'Good Afternoon' : 'Good Evening');

// ── Core stats ───────────────────────────────────────────────────
$s=$pdo->prepare("SELECT COUNT(*) FROM bookings WHERE user_id=?");                                          $s->execute([$_SESSION['user_id']]); $totalBookings   =(int)$s->fetchColumn();
$s=$pdo->prepare("SELECT COUNT(*) FROM food_orders WHERE user_id=?");                                       $s->execute([$_SESSION['user_id']]); $totalFoodOrders =(int)$s->fetchColumn();
$s=$pdo->prepare("SELECT COUNT(*) FROM reviews WHERE user_id=?");                                           $s->execute([$_SESSION['user_id']]); $totalReviews    =(int)$s->fetchColumn();
$s=$pdo->prepare("SELECT COUNT(*) FROM messages WHERE sender_id=?");                                        $s->execute([$_SESSION['user_id']]); $totalMessages   =(int)$s->fetchColumn();
$s=$pdo->prepare("SELECT COALESCE(SUM(total_price),0) FROM bookings WHERE user_id=? AND status NOT IN('cancelled','pending')"); $s->execute([$_SESSION['user_id']]); $totalSpent=(float)$s->fetchColumn();
$s=$pdo->prepare("SELECT COALESCE(AVG(rating),0) FROM reviews WHERE user_id=? AND is_approved=1");         $s->execute([$_SESSION['user_id']]); $avgRating=round((float)$s->fetchColumn(),1);
$s=$pdo->prepare("SELECT COUNT(*) FROM bookings WHERE user_id=? AND status='checked_out'");                 $s->execute([$_SESSION['user_id']]); $completedStays  =(int)$s->fetchColumn();
$s=$pdo->prepare("SELECT COUNT(*) FROM bookings WHERE user_id=? AND status='cancelled'");                   $s->execute([$_SESSION['user_id']]); $cancelledCount  =(int)$s->fetchColumn();
$s=$pdo->prepare("SELECT COUNT(*) FROM bookings WHERE user_id=? AND status IN('pending','confirmed')");     $s->execute([$_SESSION['user_id']]); $upcomingCount   =(int)$s->fetchColumn();
$accountAgeDays=max(0,(int)floor((time()-strtotime($user['created_at']))/86400));

// ── Recent data ──────────────────────────────────────────────────
$rbS=$pdo->prepare("SELECT b.*,r.room_number,r.room_type FROM bookings b LEFT JOIN rooms r ON b.room_id=r.id WHERE b.user_id=? ORDER BY b.created_at DESC LIMIT 6"); $rbS->execute([$_SESSION['user_id']]); $recentBookings=$rbS->fetchAll();
$rfoS=$pdo->prepare("SELECT * FROM food_orders WHERE user_id=? ORDER BY order_date DESC LIMIT 5");          $rfoS->execute([$_SESSION['user_id']]); $recentFood=$rfoS->fetchAll();
$rvS=$pdo->prepare("SELECT r.*,rm.room_number FROM reviews r JOIN rooms rm ON r.room_id=rm.id WHERE r.user_id=? ORDER BY r.created_at DESC LIMIT 4"); $rvS->execute([$_SESSION['user_id']]); $myReviews=$rvS->fetchAll();
$nfS=$pdo->prepare("SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 10");       $nfS->execute([$_SESSION['user_id']]); $notifFeed=$nfS->fetchAll();

// ── Pending requests ─────────────────────────────────────────────
$peS=$pdo->prepare("SELECT se.*,r.room_number FROM stay_extensions se JOIN bookings b ON se.booking_id=b.id JOIN rooms r ON b.room_id=r.id WHERE b.user_id=? AND se.status='pending'");
$peS->execute([$_SESSION['user_id']]); $pendingExts=$peS->fetchAll();
$prS=$pdo->prepare("SELECT rcr.*,rc.room_number AS cur_room,rr.room_number AS req_room FROM room_change_requests rcr JOIN rooms rc ON rcr.current_room_id=rc.id JOIN rooms rr ON rcr.requested_room_id=rr.id WHERE rcr.user_id=? AND rcr.status='pending'");
$prS->execute([$_SESSION['user_id']]); $pendingRoomChanges=$prS->fetchAll();

// ── Chart data ───────────────────────────────────────────────────
$bcS=$pdo->prepare("SELECT DATE_FORMAT(created_at,'%b') as m,MONTH(created_at) as mn,COUNT(*) as cnt FROM bookings WHERE user_id=? AND created_at>=DATE_SUB(CURDATE(),INTERVAL 6 MONTH) GROUP BY DATE_FORMAT(created_at,'%b'),MONTH(created_at) ORDER BY mn");
$bcS->execute([$_SESSION['user_id']]); $bkChartData=$bcS->fetchAll();
$bkMonths=array_column($bkChartData,'m'); $bkCounts=array_map(fn($r)=>(int)$r['cnt'],$bkChartData);

$spS=$pdo->prepare("SELECT DATE_FORMAT(check_in,'%b') as m,MONTH(check_in) as mn,COALESCE(SUM(total_price),0) as amt FROM bookings WHERE user_id=? AND status NOT IN('cancelled','pending') AND check_in>=DATE_SUB(CURDATE(),INTERVAL 6 MONTH) GROUP BY DATE_FORMAT(check_in,'%b'),MONTH(check_in) ORDER BY mn");
$spS->execute([$_SESSION['user_id']]); $spChartData=$spS->fetchAll();
$spMonths=array_column($spChartData,'m'); $spAmounts=array_map(fn($r)=>(float)$r['amt'],$spChartData);

$bsData=['Completed'=>$completedStays,'Upcoming'=>$upcomingCount,'Cancelled'=>$cancelledCount,'Active'=>$hasActiveBooking?1:0];
$bsData=array_filter($bsData);

// ── Security score ───────────────────────────────────────────────
$secScore=0; $secItems=[];
if($user['is_verified'])              {$secScore+=25;$secItems[]=['Email verified','success'];}
else                                   {              $secItems[]=['Email not verified','warning'];}
if(!empty($user['phone']))             {$secScore+=20;$secItems[]=['Phone number added','success'];}
else                                   {              $secItems[]=['No phone number','warning'];}
if(!empty($user['profile_image']))     {$secScore+=15;$secItems[]=['Profile photo set','success'];}
else                                   {              $secItems[]=['No profile photo','warning'];}
if(!empty($user['address']))           {$secScore+=15;$secItems[]=['Address on file','success'];}
else                                   {              $secItems[]=['No address saved','warning'];}
if(strlen($user['password'])>=60)      {$secScore+=25;$secItems[]=['Password secured (bcrypt)','success'];}
$secColor=$secScore>=75?'#27ae60':($secScore>=50?'#f39c12':'#e74c3c');
$secLabel=$secScore>=75?'Strong':($secScore>=50?'Fair':'Needs Work');

// ══════════════════════════════════════════════════════════════════
// POST HANDLERS
// ══════════════════════════════════════════════════════════════════
$flashMsg=''; $flashType='';

if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['upload_image'])){
    if(isset($_FILES['profile_image'])&&$_FILES['profile_image']['error']===UPLOAD_ERR_OK){
        $file=$_FILES['profile_image'];
        $allowed=['image/jpeg','image/png','image/gif','image/webp'];
        if(!in_array($file['type'],$allowed)){$flashMsg='Only JPG, PNG, GIF, WebP allowed.';$flashType='danger';}
        elseif($file['size']>5*1024*1024){$flashMsg='Max file size is 5 MB.';$flashType='danger';}
        else{
            $dir='uploads/profiles/';
            if(!is_dir($dir))mkdir($dir,0775,true);
            $ext=pathinfo($file['name'],PATHINFO_EXTENSION);
            $name='user_'.$_SESSION['user_id'].'_'.time().'.'.$ext;
            if(move_uploaded_file($file['tmp_name'],$dir.$name)){
                if($user['profile_image']&&file_exists($user['profile_image']))@unlink($user['profile_image']);
                $pdo->prepare("UPDATE users SET profile_image=? WHERE id=?")->execute([$dir.$name,$_SESSION['user_id']]);
                $stmt->execute([$_SESSION['user_id']]);$user=$stmt->fetch();
                $flashMsg='Profile photo updated!';$flashType='success';
            }else{$flashMsg='Upload failed. Check folder permissions.';$flashType='danger';}
        }
    }else{$flashMsg='Please select an image file.';$flashType='danger';}
}

if($_SERVER['REQUEST_METHOD']==='POST'&&isset($_POST['remove_image'])){
    if($user['profile_image']&&file_exists($user['profile_image']))@unlink($user['profile_image']);
    $pdo->prepare("UPDATE users SET profile_image=NULL WHERE id=?")->execute([$_SESSION['user_id']]);
    $stmt->execute([$_SESSION['user_id']]);$user=$stmt->fetch();
    $flashMsg='Profile photo removed.';$flashType='success';
}

if($_SERVER['REQUEST_METHOD']==='POST'&&isset($_POST['update_profile'])){
    $full_name=trim($_POST['full_name']??'');
    $email=trim($_POST['email']??'');
    $phone=trim($_POST['phone']??'');
    $address=trim($_POST['address']??'');
    if(!$full_name||!$email){$flashMsg='Full name and email are required.';$flashType='danger';}
    elseif(!filter_var($email,FILTER_VALIDATE_EMAIL)){$flashMsg='Invalid email format.';$flashType='danger';}
    else{
        $chk=$pdo->prepare("SELECT id FROM users WHERE email=? AND id!=?");$chk->execute([$email,$_SESSION['user_id']]);
        if($chk->fetch()){$flashMsg='Email already in use.';$flashType='danger';}
        else{
            $pdo->prepare("UPDATE users SET full_name=?,email=?,phone=?,address=? WHERE id=?")->execute([$full_name,$email,$phone,$address,$_SESSION['user_id']]);
            $pdo->prepare("INSERT INTO notifications (user_id,type,title,message,link) VALUES (?,'system','Profile Updated','Your profile has been updated.','profile.php')")->execute([$_SESSION['user_id']]);
            $stmt->execute([$_SESSION['user_id']]);$user=$stmt->fetch();
            $flashMsg='Profile updated successfully!';$flashType='success';
        }
    }
}

if($_SERVER['REQUEST_METHOD']==='POST'&&isset($_POST['change_password'])){
    $cur=$_POST['current_password']??'';
    $new=$_POST['new_password']??'';
    $con=$_POST['confirm_password']??'';
    if(!$cur||!$new||!$con){$flashMsg='All password fields are required.';$flashType='danger';}
    elseif(!password_verify($cur,$user['password'])){$flashMsg='Current password is incorrect.';$flashType='danger';}
    elseif(strlen($new)<8){$flashMsg='New password must be at least 8 characters.';$flashType='danger';}
    elseif($new!==$con){$flashMsg='New passwords do not match.';$flashType='danger';}
    else{
        $pdo->prepare("UPDATE users SET password=? WHERE id=?")->execute([password_hash($new,PASSWORD_BCRYPT),$_SESSION['user_id']]);
        $pdo->prepare("INSERT INTO notifications (user_id,type,title,message,link) VALUES (?,'system','Password Changed','Your password has been changed.','profile.php')")->execute([$_SESSION['user_id']]);
        $flashMsg='Password changed successfully!';$flashType='success';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>My Profile — Bayawan Mini Hotel</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
  <style>
    :root{
      --primary:#e67e22;--primary-dark:#d35400;--primary-light:#f39c12;
      --secondary:#2c3e50;--secondary-dark:#1a252f;--secondary-light:#34495e;
      --success:#27ae60;--danger:#e74c3c;--warning:#f39c12;--info:#3498db;
    }
    body{background:linear-gradient(135deg,rgba(0,0,0,.72),rgba(0,0,0,.52)),url('pics/new.jpg') center/cover no-repeat fixed;min-height:100vh;font-family:'Inter',sans-serif;color:#343a40;}

    /* Navbar */
    .navbar{position:relative;z-index:1060;}
    .navbar-nav{position:relative;z-index:1070;}
    .dropdown-menu{background:rgba(26,37,47,.96);backdrop-filter:blur(14px);border:1px solid rgba(255,255,255,.1);border-radius:18px;padding:.8rem;margin-top:.5rem;z-index:1080!important;box-shadow:0 22px 44px rgba(0,0,0,.35);}
    .dropdown-item{color:rgba(255,255,255,.85);padding:.7rem 1.2rem;border-radius:12px;transition:all .3s;font-weight:500;}
    .dropdown-item:hover{background:rgba(230,126,34,.15);color:#fff;transform:translateX(5px);}
    .dropdown-item i{color:var(--primary);width:1.5rem;}
    .dropdown-divider{border-top:1px solid rgba(255,255,255,.1);margin:.5rem 0;}

    /* Hero */
    .hero{position:relative;min-height:22vh;display:flex;align-items:center;justify-content:center;text-align:center;color:#fff;margin-bottom:1rem;z-index:1;}
    .hero::before{content:"";position:absolute;inset:0;background:linear-gradient(to bottom,rgba(0,0,0,.3),rgba(0,0,0,.52));pointer-events:none;}
    .hero-content{position:relative;z-index:2;max-width:820px;padding:1.8rem;}
    .hero h1{font-size:2.5rem;font-weight:800;text-shadow:2px 2px 20px rgba(0,0,0,.35);}
    .hero .lead{font-size:1.05rem;opacity:.88;font-weight:300;}
    .hero-badge{background:rgba(230,126,34,.2);backdrop-filter:blur(10px);padding:.45rem 1.4rem;border-radius:50px;display:inline-block;margin-bottom:.9rem;border:1px solid rgba(255,255,255,.15);font-weight:500;font-size:.9rem;}
    .active-stay-badge{background:rgba(39,174,96,.2);backdrop-filter:blur(10px);padding:.4rem 1.2rem;border-radius:50px;display:inline-block;margin-top:.7rem;border:1px solid rgba(255,255,255,.15);font-weight:500;color:#fff;font-size:.84rem;}

    /* Quick nav */
    .quick-nav{background:rgba(20,30,40,.95)!important;backdrop-filter:blur(12px);border-radius:60px;padding:.55rem;margin:1rem auto 1.8rem;max-width:1020px;display:flex;justify-content:center;flex-wrap:wrap;gap:.35rem;border:1px solid rgba(255,255,255,.25);position:sticky;top:8px;z-index:1050;cursor:move;user-select:none;box-shadow:0 10px 28px rgba(0,0,0,.55);}
    .quick-nav.dragging{opacity:.95;transform:scale(1.02);box-shadow:0 20px 50px rgba(0,0,0,.8);}
    .quick-nav-item{color:#fff;padding:.6rem 1.4rem;border-radius:50px;text-decoration:none;font-weight:700;font-size:.83rem;display:inline-flex;align-items:center;gap:7px;transition:all .3s;}
    .quick-nav-item i{color:var(--primary);font-size:.92rem;}
    .quick-nav-item:hover{background:var(--primary);color:#fff;transform:translateY(-2px);}
    .quick-nav-item:hover i{color:#fff;}

    /* Cards */
    .card{background:rgba(255,255,255,.96);backdrop-filter:blur(12px);border:none;border-radius:22px;box-shadow:0 16px 38px rgba(0,0,0,.14);overflow:hidden;transition:all .3s cubic-bezier(.4,0,.2,1);margin-bottom:1.3rem;}
    .card:hover{transform:translateY(-4px);box-shadow:0 28px 52px rgba(230,126,34,.18);}
    .card-header{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;font-weight:600;padding:1.05rem 1.4rem;border-bottom:3px solid var(--primary);}
    .card-header h5,.card-header h6{margin:0;display:flex;align-items:center;gap:9px;font-weight:700;}
    .card-header i{color:var(--primary);}
    .card-body{padding:1.4rem;}

    /* Profile banner */
    .profile-banner{height:110px;background:linear-gradient(135deg,var(--secondary-dark),var(--secondary-light));position:relative;overflow:hidden;}
    .profile-banner::after{content:"";position:absolute;inset:0;background:url('pics/new.jpg') center/cover;opacity:.12;}
    .profile-banner-overlay{position:absolute;inset:0;background:linear-gradient(135deg,rgba(230,126,34,.25),transparent);}
    .avatar-wrap{position:relative;display:inline-block;margin-top:-58px;}
    .profile-avatar-img{width:115px;height:115px;border-radius:50%;object-fit:cover;border:4px solid #fff;box-shadow:0 8px 24px rgba(230,126,34,.32);display:block;}
    .profile-avatar-placeholder{width:115px;height:115px;border-radius:50%;background:linear-gradient(135deg,var(--primary),var(--primary-dark));border:4px solid #fff;display:flex;align-items:center;justify-content:center;font-size:3rem;color:#fff;box-shadow:0 8px 24px rgba(230,126,34,.32);}
    .avatar-cam{position:absolute;bottom:4px;right:4px;width:32px;height:32px;border-radius:50%;background:var(--primary);border:2.5px solid #fff;display:flex;align-items:center;justify-content:center;cursor:pointer;color:#fff;font-size:.8rem;transition:all .22s;}
    .avatar-cam:hover{background:var(--primary-dark);transform:scale(1.12);}
    .role-badge{display:inline-flex;align-items:center;gap:.35rem;background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff;padding:.28rem .95rem;border-radius:50px;font-size:.72rem;font-weight:700;box-shadow:0 4px 10px rgba(230,126,34,.3);}

    /* Stat cards */
    .stat-card{background:#fff;border-radius:18px;padding:1.1rem .9rem;text-align:center;border-bottom:3px solid var(--primary);box-shadow:0 6px 16px rgba(0,0,0,.07);transition:all .3s;height:100%;}
    .stat-card:hover{transform:translateY(-6px);box-shadow:0 16px 32px rgba(230,126,34,.16);}
    .stat-card .si{font-size:2rem;color:var(--primary);margin-bottom:.5rem;display:block;}
    .stat-card .sv{font-size:1.65rem;font-weight:800;color:var(--primary);line-height:1.1;}
    .stat-card .sl{font-size:.68rem;text-transform:uppercase;letter-spacing:.5px;color:#6c757d;font-weight:600;margin-top:.2rem;}

    /* Mini stat */
    .mini-stat{background:#fff;border-radius:13px;padding:.8rem 1rem;border-left:3px solid var(--primary);box-shadow:0 4px 12px rgba(0,0,0,.06);height:100%;display:flex;align-items:center;gap:.85rem;transition:all .25s;}
    .mini-stat:hover{transform:translateY(-3px);box-shadow:0 10px 22px rgba(230,126,34,.14);}
    .mini-stat .ms-ic{font-size:1.6rem;color:var(--primary);}
    .mini-stat .ms-v{font-size:1.3rem;font-weight:800;color:var(--primary);line-height:1;}
    .mini-stat .ms-l{font-size:.66rem;text-transform:uppercase;color:#6c757d;font-weight:600;}
    .mini-stat.suc{border-left-color:#27ae60;} .mini-stat.suc .ms-ic,.mini-stat.suc .ms-v{color:#27ae60;}
    .mini-stat.inf{border-left-color:#3498db;} .mini-stat.inf .ms-ic,.mini-stat.inf .ms-v{color:#3498db;}
    .mini-stat.wrn{border-left-color:#c8880a;} .mini-stat.wrn .ms-ic,.mini-stat.wrn .ms-v{color:#c8880a;}
    .mini-stat.dng{border-left-color:#e74c3c;} .mini-stat.dng .ms-ic,.mini-stat.dng .ms-v{color:#e74c3c;}
    .mini-stat.pur{border-left-color:#9b59b6;} .mini-stat.pur .ms-ic,.mini-stat.pur .ms-v{color:#9b59b6;}

    /* Info rows */
    .info-row{display:flex;align-items:flex-start;padding:.62rem 0;border-bottom:1px solid rgba(0,0,0,.05);font-size:.85rem;}
    .info-row:last-child{border-bottom:none;}
    .info-lbl{font-weight:700;font-size:.72rem;text-transform:uppercase;letter-spacing:.5px;color:#6c757d;min-width:115px;padding-top:.1rem;}
    .info-val{color:#343a40;font-weight:500;flex:1;}

    /* Booking items */
    .booking-item{background:#f8f9fa;border-radius:13px;padding:.85rem 1rem;margin-bottom:.6rem;border-left:3px solid var(--primary);transition:all .22s;}
    .booking-item:hover{transform:translateX(5px);background:#fff;box-shadow:0 5px 14px rgba(0,0,0,.09);}
    .booking-item.confirmed {border-left-color:#27ae60;}
    .booking-item.checked_in{border-left-color:#3498db;}
    .booking-item.checked_out{border-left-color:#95a5a6;}
    .booking-item.cancelled {border-left-color:#e74c3c;}
    .booking-item.pending   {border-left-color:#f39c12;}

    /* Chart */
    .chart-card{background:#fff;border-radius:16px;padding:1.15rem;box-shadow:0 8px 22px rgba(0,0,0,.08);}
    .chart-hdr{display:flex;justify-content:space-between;align-items:center;margin-bottom:.75rem;}
    .chart-hdr h6{font-weight:700;color:#343a40;margin:0;font-size:.87rem;}
    .chart-sm{position:relative;height:145px;}
    .chart-md{position:relative;height:195px;}

    /* Notifications */
    .notif-item{display:flex;align-items:flex-start;gap:.75rem;padding:.65rem 0;border-bottom:1px solid rgba(0,0,0,.04);}
    .notif-item:last-child{border-bottom:none;}
    .notif-dot{width:32px;height:32px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:.82rem;flex-shrink:0;}
    .notif-dot.booking  {background:rgba(52,152,219,.14);color:#3498db;}
    .notif-dot.payment  {background:rgba(39,174,96,.14);color:#27ae60;}
    .notif-dot.food     {background:rgba(230,126,34,.14);color:var(--primary);}
    .notif-dot.review   {background:rgba(243,156,18,.14);color:#c8a000;}
    .notif-dot.system   {background:rgba(44,62,80,.14);color:#34495e;}
    .notif-dot.check_in {background:rgba(39,174,96,.14);color:#27ae60;}
    .notif-dot.check_out{background:rgba(231,76,60,.14);color:#e74c3c;}
    .notif-title{font-weight:600;font-size:.8rem;color:#343a40;}
    .notif-time{font-size:.69rem;color:#adb5bd;margin-top:.1rem;}

    /* Quick actions */
    .quick-action{background:#fff;border:2px solid transparent;border-radius:16px;padding:1.1rem .75rem;text-align:center;transition:all .3s;text-decoration:none;color:#343a40;display:block;box-shadow:0 6px 16px rgba(0,0,0,.08);height:100%;}
    .quick-action:hover{transform:translateY(-6px);border-color:var(--primary);box-shadow:0 16px 34px rgba(230,126,34,.18);color:#343a40;}
    .quick-action i{font-size:1.9rem;color:var(--primary);margin-bottom:.55rem;display:block;}
    .quick-action h6{font-weight:700;font-size:.82rem;margin-bottom:.15rem;}
    .quick-action small{color:#6c757d;font-size:.7rem;}
    .quick-action.highlight{border-color:var(--primary);background:linear-gradient(135deg,rgba(230,126,34,.04),rgba(230,126,34,.01));}

    /* Security score ring */
    .score-ring{width:85px;height:85px;border-radius:50%;border:5px solid;display:flex;flex-direction:column;align-items:center;justify-content:center;flex-shrink:0;}

    /* Danger zone */
    .danger-zone{background:rgba(231,76,60,.05);border:1px solid rgba(231,76,60,.2);border-radius:14px;padding:1rem 1.2rem;}

    /* Form */
    .form-control,.form-select{border-radius:13px;border:1.5px solid #dee2e6;padding:.65rem 1rem;font-size:.87rem;transition:all .3s;}
    .form-control:focus,.form-select:focus{border-color:var(--primary);box-shadow:0 0 0 4px rgba(230,126,34,.12);}
    .form-label{font-weight:600;font-size:.82rem;color:#495057;margin-bottom:.38rem;}
    .input-group-text{background:#f8f9fa;border-radius:13px 0 0 13px;border-color:#dee2e6;font-size:.85rem;}

    /* Strength bar */
    .str-bar{height:5px;border-radius:3px;background:#e9ecef;margin-top:.4rem;}
    .str-fill{height:100%;border-radius:3px;transition:width .3s,background .3s;}

    /* Buttons */
    .btn{border-radius:50px;font-weight:600;padding:.58rem 1.4rem;transition:all .3s;font-size:.87rem;}
    .btn-primary{background:linear-gradient(135deg,var(--primary),var(--primary-dark));border:none;box-shadow:0 7px 20px rgba(230,126,34,.32);}
    .btn-primary:hover{transform:translateY(-2px);box-shadow:0 14px 30px rgba(230,126,34,.42);}
    .btn-success{background:linear-gradient(135deg,#27ae60,#2ecc71);border:none;}
    .btn-success:hover{transform:translateY(-2px);}
    .btn-outline-primary{border:2px solid var(--primary);color:var(--primary);}
    .btn-outline-primary:hover{background:var(--primary);color:#fff;}
    .btn-outline-light{border:2px solid rgba(255,255,255,.42);color:#fff;}
    .btn-outline-light:hover{background:#fff;color:var(--secondary-dark);}
    .btn-outline-danger{border:2px solid var(--danger);color:var(--danger);}
    .btn-outline-danger:hover{background:var(--danger);color:#fff;}
    .btn-food{background:linear-gradient(135deg,var(--primary),var(--primary-dark));border:none;color:#fff;box-shadow:0 7px 20px rgba(230,126,34,.3);}
    .btn-food:hover{transform:translateY(-2px);color:#fff;box-shadow:0 14px 30px rgba(230,126,34,.42);}
    .btn-sm{padding:.3rem .85rem;font-size:.76rem;}
    .btn-lg{padding:.85rem 2rem;}

    /* Badges */
    .badge{padding:.35rem .82rem;border-radius:50px;font-weight:600;font-size:.7rem;}
    .badge.bg-success{background:linear-gradient(135deg,#27ae60,#2ecc71)!important;}
    .badge.bg-warning{background:linear-gradient(135deg,#f39c12,#e67e22)!important;}
    .badge.bg-danger {background:linear-gradient(135deg,#e74c3c,#c0392b)!important;}
    .badge.bg-info   {background:linear-gradient(135deg,#3498db,#2980b9)!important;}
    .badge.bg-secondary{background:linear-gradient(135deg,#95a5a6,#7f8c8d)!important;}
    .badge.bg-primary{background:linear-gradient(135deg,var(--primary),var(--primary-dark))!important;}

    /* Progress */
    .progress{height:6px;border-radius:3px;background:#e9ecef;}

    /* Alert */
    .alert{border-radius:14px;border:none;animation:slideDown .4s ease;}
    @keyframes slideDown{from{opacity:0;transform:translateY(-8px)}to{opacity:1;transform:translateY(0)}}

    /* Dev credit */
    .developer-credit{text-align:center;margin:3.5rem auto 2rem;color:rgba(255,255,255,.62);font-size:.87rem;padding-top:1.3rem;border-top:1px solid rgba(255,255,255,.1);max-width:780px;}
    .developer-credit i.bi-heart-fill{color:#e74c3c;animation:heartbeat 1.5s ease infinite;}
    .developer-credit strong{color:var(--primary);}
    @keyframes heartbeat{0%,100%{transform:scale(1)}25%{transform:scale(1.1)}35%{transform:scale(1.15)}45%{transform:scale(1.1)}}

    #overview,#info,#edit-profile,#security,#activity,#bookings-section,#food-section,#reviews-section,#notifications-section,#quick-links{scroll-margin-top:78px;}

    @media(max-width:768px){
      .hero h1{font-size:1.95rem;}
      .profile-avatar-img,.profile-avatar-placeholder{width:88px;height:88px;font-size:2.2rem;}
      .quick-nav-item{padding:.4rem .85rem;font-size:.77rem;}
      .card-body{padding:1.1rem;}
    }
  </style>
</head>
<body>

<!-- ── Navbar ── -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand fw-bold" href="dashboard.php"><i class="bi bi-building me-1"></i>BAYAWAN MINI HOTEL</a>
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
            <?php if($_SESSION['role']==='admin'):?>
              <li><a class="dropdown-item" href="admin/index.php"><i class="bi bi-shield-lock me-2"></i>Admin Panel</a></li>
              <li><hr class="dropdown-divider"></li>
            <?php endif;?>
            <li><a class="dropdown-item" href="dashboard.php"><i class="bi bi-speedometer2 me-2"></i>Dashboard</a></li>
            <li><a class="dropdown-item active" href="profile.php"><i class="bi bi-person-circle me-2"></i>Profile</a></li>
            <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
            <?php if($hasActiveBooking):?><li><a class="dropdown-item" href="foods.php"><i class="bi bi-egg-fried me-2"></i>Foods <span class="badge ms-1" style="background:var(--primary);color:#fff;">Available</span></a></li><?php endif;?>
            <li><a class="dropdown-item" href="my-bookings.php"><i class="bi bi-calendar-check me-2"></i>My Bookings</a></li>
            <li><a class="dropdown-item" href="messages.php"><i class="bi bi-envelope me-2"></i>Messages <?php if($unreadCount>0):?><span class="badge bg-danger float-end"><?=$unreadCount?></span><?php endif;?></a></li>
            <li><a class="dropdown-item" href="reviews.php"><i class="bi bi-star me-2"></i>My Reviews</a></li>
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
    <div class="hero-badge"><i class="bi bi-person-circle me-2"></i><?=$greeting?>, <?=htmlspecialchars(explode(' ',$user['full_name'])[0])?>!</div>
    <h1 class="fw-bold">My Profile</h1>
    <p class="lead">Manage your personal information, security &amp; account activity</p>
    <?php if($hasActiveBooking&&$activeBooking):?>
      <div class="active-stay-badge"><i class="bi bi-check-circle-fill me-2" style="color:#2ecc71;"></i>Currently checked in · Room <?=htmlspecialchars($activeBooking['room_number']??'')?> (<?=ucfirst($activeBooking['room_type']??'')?>)</div>
    <?php endif;?>
  </div>
</section>

<div class="container mt-3 pb-5">

  <!-- Quick nav -->
  <div class="quick-nav" id="quickNav">
    <a href="#overview"              class="quick-nav-item"><i class="bi bi-person-circle"></i> Overview</a>
    <a href="#edit-profile"          class="quick-nav-item"><i class="bi bi-pencil-square"></i> Edit</a>
    <a href="#security"              class="quick-nav-item"><i class="bi bi-shield-lock"></i> Security</a>
    <a href="#activity"              class="quick-nav-item"><i class="bi bi-bar-chart"></i> Activity</a>
    <a href="#bookings-section"      class="quick-nav-item"><i class="bi bi-calendar-check"></i> Bookings</a>
    <a href="#food-section"          class="quick-nav-item"><i class="bi bi-egg-fried"></i> Food</a>
    <a href="#reviews-section"       class="quick-nav-item"><i class="bi bi-star"></i> Reviews</a>
    <a href="#notifications-section" class="quick-nav-item"><i class="bi bi-bell"></i> Alerts<?php if($notificationCount>0):?> <span class="badge ms-1" style="background:var(--primary);color:#fff;font-size:.6rem;padding:.15rem .48rem;"><?=$notificationCount?></span><?php endif;?></a>
    <a href="#quick-links"           class="quick-nav-item"><i class="bi bi-lightning-charge"></i> Actions</a>
  </div>

  <!-- Flash -->
  <?php if($flashMsg):?>
    <div class="alert alert-<?=$flashType?> alert-dismissible fade show" style="border-radius:14px;border:none;">
      <i class="bi bi-<?=$flashType==='success'?'check-circle':'exclamation-triangle'?>-fill me-2"></i><?=htmlspecialchars($flashMsg)?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
  <?php endif;?>

  <!-- ══ SECTION 1: OVERVIEW ══ -->
  <div id="overview" class="row g-3 mb-4">

    <!-- Profile card with banner -->
    <div class="col-md-4">
      <div class="card h-100" style="overflow:visible;">
        <div class="profile-banner"><div class="profile-banner-overlay"></div></div>
        <div class="card-body text-center pt-0">
          <div class="avatar-wrap mb-2 mx-auto d-block" style="width:fit-content;">
            <?php if(!empty($user['profile_image'])&&file_exists($user['profile_image'])):?>
              <img src="<?=htmlspecialchars($user['profile_image'])?>" alt="Profile" class="profile-avatar-img" id="previewImg">
            <?php else:?>
              <div class="profile-avatar-placeholder mx-auto" id="previewImg"><i class="bi bi-person-fill"></i></div>
            <?php endif;?>
            <label for="avatarInput" class="avatar-cam" title="Change photo"><i class="bi bi-camera-fill"></i></label>
          </div>

          <form method="POST" enctype="multipart/form-data" id="avatarForm">
            <input type="file" id="avatarInput" name="profile_image" accept="image/*" class="d-none" onchange="submitAvatar(this)">
            <button type="submit" name="upload_image" id="avatarSubmitBtn" class="d-none"></button>
          </form>

          <h5 class="fw-bold mb-1"><?=htmlspecialchars($user['full_name'])?></h5>
          <div class="mb-2"><span class="role-badge"><i class="bi bi-shield-fill"></i><?=ucfirst($user['role'])?></span></div>
          <p class="text-muted mb-1" style="font-size:.82rem;"><i class="bi bi-envelope me-1"></i><?=htmlspecialchars($user['email'])?></p>
          <?php if($user['phone']):?><p class="text-muted mb-1" style="font-size:.82rem;"><i class="bi bi-telephone me-1"></i><?=htmlspecialchars($user['phone'])?></p><?php endif;?>
          <p class="text-muted mb-2" style="font-size:.8rem;"><i class="bi bi-calendar3 me-1"></i>Member <?=$accountAgeDays?> days · since <?=date('M Y',strtotime($user['created_at']))?></p>
          <?php if($user['is_verified']):?><span class="badge bg-success mb-3"><i class="bi bi-patch-check-fill me-1"></i>Verified Account</span><?php else:?><span class="badge bg-warning mb-3 text-dark">Not Verified</span><?php endif;?>
          <?php if(!empty($user['profile_image'])):?>
          <div class="mt-1">
            <form method="POST" onsubmit="return confirm('Remove profile photo?')">
              <button type="submit" name="remove_image" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1"></i>Remove Photo</button>
            </form>
          </div>
          <?php endif;?>
        </div>
      </div>
    </div>

    <!-- Stats + info -->
    <div class="col-md-8">
      <div class="row g-2 mb-3">
        <div class="col-6 col-md-3"><div class="stat-card"><span class="si"><i class="bi bi-calendar-check"></i></span><div class="sv"><?=$totalBookings?></div><div class="sl">Bookings</div></div></div>
        <div class="col-6 col-md-3"><div class="stat-card"><span class="si"><i class="bi bi-egg-fried"></i></span><div class="sv"><?=$totalFoodOrders?></div><div class="sl">Food Orders</div></div></div>
        <div class="col-6 col-md-3"><div class="stat-card"><span class="si"><i class="bi bi-star-fill"></i></span><div class="sv"><?=$avgRating?:'-'?></div><div class="sl">Avg Rating</div></div></div>
        <div class="col-6 col-md-3"><div class="stat-card"><span class="si"><i class="bi bi-cash-stack"></i></span><div class="sv" style="font-size:1.2rem;">₱<?=number_format($totalSpent,0)?></div><div class="sl">Total Spent</div></div></div>
      </div>
      <div class="row g-2 mb-3">
        <div class="col-6 col-md-4"><div class="mini-stat suc"><i class="bi bi-house-check ms-ic"></i><div><div class="ms-v"><?=$completedStays?></div><div class="ms-l">Completed Stays</div></div></div></div>
        <div class="col-6 col-md-4"><div class="mini-stat inf"><i class="bi bi-calendar-plus ms-ic"></i><div><div class="ms-v"><?=$upcomingCount?></div><div class="ms-l">Upcoming</div></div></div></div>
        <div class="col-6 col-md-4"><div class="mini-stat dng"><i class="bi bi-x-circle ms-ic"></i><div><div class="ms-v"><?=$cancelledCount?></div><div class="ms-l">Cancelled</div></div></div></div>
        <div class="col-6 col-md-4"><div class="mini-stat pur"><i class="bi bi-chat-square-text ms-ic"></i><div><div class="ms-v"><?=$totalReviews?></div><div class="ms-l">Reviews</div></div></div></div>
        <div class="col-6 col-md-4"><div class="mini-stat wrn"><i class="bi bi-envelope ms-ic"></i><div><div class="ms-v"><?=$totalMessages?></div><div class="ms-l">Messages Sent</div></div></div></div>
        <div class="col-6 col-md-4"><div class="mini-stat inf"><i class="bi bi-bell ms-ic"></i><div><div class="ms-v"><?=$notificationCount?></div><div class="ms-l">Unread Alerts</div></div></div></div>
      </div>
      <div id="info" class="card">
        <div class="card-header py-2"><h6 style="font-size:.85rem;"><i class="bi bi-info-circle me-2"></i>Account Details</h6></div>
        <div class="card-body py-2">
          <div class="info-row"><span class="info-lbl">Full Name</span><span class="info-val fw-bold"><?=htmlspecialchars($user['full_name'])?></span></div>
          <div class="info-row"><span class="info-lbl">Email</span><span class="info-val"><?=htmlspecialchars($user['email'])?></span></div>
          <div class="info-row"><span class="info-lbl">Phone</span><span class="info-val"><?=htmlspecialchars($user['phone']??'—')?></span></div>
          <div class="info-row"><span class="info-lbl">Address</span><span class="info-val"><?=htmlspecialchars($user['address']??'—')?></span></div>
          <div class="info-row"><span class="info-lbl">Role</span><span class="info-val"><span class="badge bg-primary"><?=ucfirst($user['role'])?></span></span></div>
          <div class="info-row"><span class="info-lbl">Verified</span><span class="info-val"><span class="badge bg-<?=$user['is_verified']?'success':'warning text-dark'?>"><?=$user['is_verified']?'Yes':'No'?></span></span></div>
          <div class="info-row"><span class="info-lbl">Joined</span><span class="info-val"><?=date('F j, Y',strtotime($user['created_at']))?></span></div>
          <div class="info-row"><span class="info-lbl">Last Login</span><span class="info-val"><?=$user['last_login']?date('M j, Y · g:i A',strtotime($user['last_login'])):'Never'?></span></div>
        </div>
      </div>
    </div>
  </div>

  <!-- Pending requests -->
  <?php if(!empty($pendingExts)||!empty($pendingRoomChanges)):?>
  <div class="row g-3 mb-4">
    <?php if(!empty($pendingExts)):?>
    <div class="col-md-6">
      <div class="card">
        <div class="card-header d-flex justify-content-between py-2"><h6 style="font-size:.82rem;"><i class="bi bi-clock-history me-2"></i>Pending Extensions</h6><span class="badge bg-warning text-dark"><?=count($pendingExts)?></span></div>
        <div class="card-body py-2">
          <?php foreach($pendingExts as $e):?>
          <div class="d-flex justify-content-between align-items-center mb-2 p-2 rounded" style="background:#fffbf5;border:1px dashed #f39c12;"><div><span class="fw-bold" style="font-size:.82rem;">Room <?=htmlspecialchars($e['room_number'])?></span><br><small class="text-muted">+<?=$e['days_extended']?> nights · ₱<?=number_format($e['additional_cost'],0)?></small></div><span class="badge bg-warning text-dark">Awaiting</span></div>
          <?php endforeach;?>
        </div>
      </div>
    </div>
    <?php endif;?>
    <?php if(!empty($pendingRoomChanges)):?>
    <div class="col-md-6">
      <div class="card">
        <div class="card-header d-flex justify-content-between py-2"><h6 style="font-size:.82rem;"><i class="bi bi-arrow-left-right me-2"></i>Pending Room Changes</h6><span class="badge bg-info"><?=count($pendingRoomChanges)?></span></div>
        <div class="card-body py-2">
          <?php foreach($pendingRoomChanges as $rc):?>
          <div class="d-flex justify-content-between align-items-center mb-2 p-2 rounded" style="background:#f0f8ff;border:1px dashed #3498db;"><div><span class="fw-bold" style="font-size:.82rem;">Rm <?=$rc['cur_room']?> → Rm <?=$rc['req_room']?></span><br><small class="text-muted">Awaiting admin approval</small></div><span class="badge bg-info">Pending</span></div>
          <?php endforeach;?>
        </div>
      </div>
    </div>
    <?php endif;?>
  </div>
  <?php endif;?>

  <!-- ══ SECTION 2: EDIT PROFILE ══ -->
  <div id="edit-profile" class="card mb-4">
    <div class="card-header"><h6><i class="bi bi-pencil-square me-2"></i>Edit Profile Information</h6></div>
    <div class="card-body">
      <form method="POST">
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label">Full Name <span class="text-danger">*</span></label>
            <div class="input-group"><span class="input-group-text"><i class="bi bi-person"></i></span><input type="text" class="form-control" name="full_name" value="<?=htmlspecialchars($user['full_name'])?>" required style="border-radius:0 13px 13px 0;"></div>
          </div>
          <div class="col-md-6">
            <label class="form-label">Email Address <span class="text-danger">*</span></label>
            <div class="input-group"><span class="input-group-text"><i class="bi bi-envelope"></i></span><input type="email" class="form-control" name="email" value="<?=htmlspecialchars($user['email'])?>" required style="border-radius:0 13px 13px 0;"></div>
          </div>
          <div class="col-md-6">
            <label class="form-label">Phone Number</label>
            <div class="input-group"><span class="input-group-text"><i class="bi bi-telephone"></i></span><input type="tel" class="form-control" name="phone" value="<?=htmlspecialchars($user['phone']??'')?>" placeholder="+63 912 345 6789" style="border-radius:0 13px 13px 0;"></div>
          </div>
          <div class="col-md-6">
            <label class="form-label">Member Since</label>
            <div class="input-group"><span class="input-group-text"><i class="bi bi-calendar3"></i></span><input type="text" class="form-control" value="<?=date('F d, Y',strtotime($user['created_at']))?>" readonly disabled style="border-radius:0 13px 13px 0;background:#f8f9fa;"></div>
          </div>
          <div class="col-12">
            <label class="form-label">Address</label>
            <div class="input-group"><span class="input-group-text"><i class="bi bi-geo-alt"></i></span><textarea class="form-control" name="address" rows="2" placeholder="Street, Barangay, City, Province" style="border-radius:0 13px 13px 0;"><?=htmlspecialchars($user['address']??'')?></textarea></div>
          </div>
          <div class="col-12">
            <button type="submit" name="update_profile" class="btn btn-primary px-4"><i class="bi bi-check-circle me-2"></i>Save Changes</button>
          </div>
        </div>
      </form>
    </div>
  </div>

  <!-- ══ SECTION 3: SECURITY ══ -->
  <div id="security" class="row g-3 mb-4">
    <div class="col-md-7">
      <div class="card h-100">
        <div class="card-header"><h6><i class="bi bi-key me-2"></i>Change Password</h6></div>
        <div class="card-body">
          <form method="POST">
            <div class="mb-3">
              <label class="form-label">Current Password <span class="text-danger">*</span></label>
              <div class="input-group"><span class="input-group-text"><i class="bi bi-lock"></i></span><input type="password" class="form-control" name="current_password" id="cp" required style="border-radius:0 13px 0 0;"><button type="button" class="btn btn-outline-secondary" onclick="toggleP('cp',this)" style="border-radius:0 13px 13px 0;font-size:.82rem;"><i class="bi bi-eye"></i></button></div>
            </div>
            <div class="mb-3">
              <label class="form-label">New Password <span class="text-danger">*</span></label>
              <div class="input-group"><span class="input-group-text"><i class="bi bi-lock-fill"></i></span><input type="password" class="form-control" name="new_password" id="np" required placeholder="Min. 8 characters" oninput="pwStrength(this.value)" style="border-radius:0 13px 0 0;"><button type="button" class="btn btn-outline-secondary" onclick="toggleP('np',this)" style="border-radius:0 13px 13px 0;font-size:.82rem;"><i class="bi bi-eye"></i></button></div>
              <div class="str-bar"><div class="str-fill" id="sFill" style="width:0%;background:#e74c3c;"></div></div>
              <small id="sTxt" class="text-muted d-block mt-1"></small>
            </div>
            <div class="mb-3">
              <label class="form-label">Confirm Password <span class="text-danger">*</span></label>
              <div class="input-group"><span class="input-group-text"><i class="bi bi-lock-fill"></i></span><input type="password" class="form-control" name="confirm_password" id="cf" required oninput="pwMatch()" style="border-radius:0 13px 0 0;"><button type="button" class="btn btn-outline-secondary" onclick="toggleP('cf',this)" style="border-radius:0 13px 13px 0;font-size:.82rem;"><i class="bi bi-eye"></i></button></div>
              <small id="mTxt" class="d-block mt-1"></small>
            </div>
            <button type="submit" name="change_password" class="btn btn-success px-4"><i class="bi bi-shield-check me-2"></i>Update Password</button>
          </form>
        </div>
      </div>
    </div>
    <div class="col-md-5">
      <div class="card h-100">
        <div class="card-header"><h6><i class="bi bi-shield-check me-2"></i>Account Security</h6></div>
        <div class="card-body">
          <div class="d-flex align-items-center gap-3 mb-3">
            <div class="score-ring" style="border-color:<?=$secColor?>;color:<?=$secColor?>;"><span style="font-size:1.5rem;font-weight:800;"><?=$secScore?></span><span style="font-size:.52rem;text-transform:uppercase;letter-spacing:.5px;"><?=$secLabel?></span></div>
            <div><div class="fw-bold" style="font-size:.9rem;">Security Score</div><div class="progress mt-1" style="width:130px;"><div class="progress-bar" style="width:<?=$secScore?>%;background:<?=$secColor?>;border-radius:3px;"></div></div><small class="text-muted"><?=$secScore?>/100</small></div>
          </div>
          <?php foreach($secItems as [$lbl,$type]):?>
          <div class="d-flex align-items-center gap-2 mb-2" style="font-size:.8rem;"><i class="bi bi-<?=$type==='success'?'check-circle-fill text-success':'exclamation-triangle-fill text-warning'?>"></i><span><?=$lbl?></span></div>
          <?php endforeach;?>
          <div class="d-flex align-items-center gap-3 p-2 rounded mt-2" style="background:#f8f9fa;"><i class="bi bi-clock-history fs-4 text-info"></i><div><small class="text-muted d-block">Last Login</small><span class="fw-bold" style="font-size:.8rem;"><?=$user['last_login']?date('M j, Y g:i A',strtotime($user['last_login'])):'Never'?></span></div></div>
          <hr class="my-2">
          <div class="danger-zone"><div class="fw-bold text-danger mb-1" style="font-size:.8rem;"><i class="bi bi-exclamation-triangle-fill me-1"></i>Danger Zone</div><a href="logout.php" class="btn btn-sm btn-outline-danger" onclick="return confirm('Sign out now?')"><i class="bi bi-box-arrow-right me-1"></i>Sign Out</a></div>
        </div>
      </div>
    </div>
  </div>

  <!-- ══ SECTION 4: ACTIVITY CHARTS ══ -->
  <div id="activity" class="row g-3 mb-4">
    <div class="col-md-5">
      <div class="chart-card h-100">
        <div class="chart-hdr"><h6><i class="bi bi-graph-up text-primary me-2"></i>Bookings (6 Months)</h6><span style="background:var(--primary);color:#fff;border-radius:50px;padding:.2rem .7rem;font-size:.7rem;font-weight:600;"><?=$totalBookings?> total</span></div>
        <div class="chart-md"><?php if(!empty($bkMonths)):?><canvas id="bkChart"></canvas><?php else:?><div class="text-center py-5 text-muted"><i class="bi bi-calendar-x fs-3 d-block mb-2"></i><small>No booking data yet</small></div><?php endif;?></div>
      </div>
    </div>
    <div class="col-md-4">
      <div class="chart-card h-100">
        <div class="chart-hdr"><h6><i class="bi bi-cash text-success me-2"></i>Spending (6 Months)</h6><span style="background:#27ae60;color:#fff;border-radius:50px;padding:.2rem .7rem;font-size:.7rem;font-weight:600;">₱<?=number_format($totalSpent,0)?></span></div>
        <div class="chart-md"><?php if(!empty($spMonths)):?><canvas id="spChart"></canvas><?php else:?><div class="text-center py-5 text-muted"><i class="bi bi-cash fs-3 d-block mb-2"></i><small>No spending data yet</small></div><?php endif;?></div>
      </div>
    </div>
    <div class="col-md-3">
      <div class="chart-card h-100">
        <div class="chart-hdr"><h6><i class="bi bi-pie-chart text-warning me-2"></i>Booking Status</h6></div>
        <div class="chart-sm mb-2"><canvas id="statusChart"></canvas></div>
        <div><?php $bsc=['Completed'=>'#27ae60','Upcoming'=>'#3498db','Cancelled'=>'#e74c3c','Active'=>'#e67e22']; foreach($bsData as $lbl=>$val):?><div class="d-flex align-items-center mb-1" style="font-size:.73rem;"><span style="width:9px;height:9px;border-radius:3px;background:<?=$bsc[$lbl]??'#ccc'?>;margin-right:6px;display:inline-block;"></span><span class="text-muted flex-grow-1"><?=$lbl?></span><span class="fw-bold"><?=$val?></span></div><?php endforeach;?></div>
      </div>
    </div>
  </div>

  <!-- ══ SECTION 5: RECENT BOOKINGS ══ -->
  <div id="bookings-section" class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center"><h6><i class="bi bi-calendar-check me-2"></i>Recent Bookings</h6><a href="my-bookings.php" class="btn btn-sm btn-outline-light">View All</a></div>
    <div class="card-body">
      <?php if(empty($recentBookings)):?>
        <div class="text-center py-4 text-muted"><i class="bi bi-calendar-x fs-3 d-block mb-2"></i><small>No bookings yet — <a href="rooms.php" class="text-primary">browse rooms!</a></small></div>
      <?php else:?>
        <div class="row g-2">
          <?php foreach($recentBookings as $b):
            $nights=max(1,ceil((strtotime($b['check_out'])-strtotime($b['check_in']))/86400));
            $sc=$b['status']==='confirmed'?'success':($b['status']==='pending'?'warning':($b['status']==='cancelled'?'danger':($b['status']==='checked_in'?'info':'secondary')));
          ?>
          <div class="col-md-6">
            <div class="booking-item <?=$b['status']?>">
              <div class="d-flex justify-content-between align-items-start">
                <div>
                  <span class="fw-bold" style="font-size:.85rem;">Room <?=htmlspecialchars($b['room_number']??'N/A')?></span>
                  <?php if($b['room_type']):?><span class="text-muted ms-1" style="font-size:.74rem;">(<?=ucfirst(str_replace('_',' ',$b['room_type']))?>)</span><?php endif;?>
                  <span class="badge bg-<?=$sc?> ms-1" style="font-size:.62rem;"><?=ucfirst(str_replace('_',' ',$b['status']))?></span>
                  <div class="text-muted mt-1" style="font-size:.74rem;"><i class="bi bi-calendar3 me-1"></i><?=date('M d',strtotime($b['check_in']))?> – <?=date('M d, Y',strtotime($b['check_out']))?> · <?=$nights?> night<?=$nights>1?'s':''?></div>
                </div>
                <span class="fw-bold text-primary" style="font-size:.84rem;white-space:nowrap;">₱<?=number_format($b['total_price'],0)?></span>
              </div>
            </div>
          </div>
          <?php endforeach;?>
        </div>
      <?php endif;?>
    </div>
  </div>

  <!-- ══ SECTION 6: FOOD ORDERS ══ -->
  <div id="food-section" class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center"><h6><i class="bi bi-egg-fried me-2"></i>Recent Food Orders</h6><a href="my-food-orders.php" class="btn btn-sm btn-outline-light">View All</a></div>
    <div class="card-body">
      <?php if(empty($recentFood)):?>
        <div class="text-center py-4 text-muted"><i class="bi bi-egg-fried fs-3 d-block mb-2"></i><small>No food orders yet.</small><?php if($hasActiveBooking):?><br><a href="foods.php" class="btn btn-sm btn-primary mt-2"><i class="bi bi-egg-fried me-1"></i>Order Food Now</a><?php endif;?></div>
      <?php else:?>
        <div class="row g-2">
          <?php foreach($recentFood as $fo): $fosc=$fo['order_status']==='served'?'success':($fo['order_status']==='preparing'?'warning':($fo['order_status']==='cancelled'?'danger':'info'));?>
          <div class="col-md-4 col-6">
            <div style="background:#f8f9fa;border-radius:13px;padding:.8rem;border-left:3px solid var(--primary);transition:all .2s;" onmouseover="this.style.transform='translateX(4px)'" onmouseout="this.style.transform=''">
              <div class="fw-bold" style="font-size:.82rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?=htmlspecialchars($fo['food_name'])?></div>
              <div class="text-muted" style="font-size:.74rem;">Qty: <?=$fo['quantity']?> · <?=date('M d',strtotime($fo['order_date']))?></div>
              <div class="d-flex justify-content-between align-items-center mt-1"><span class="fw-bold text-primary" style="font-size:.82rem;">₱<?=number_format($fo['total_amount'],0)?></span><span class="badge bg-<?=$fosc?>" style="font-size:.62rem;"><?=ucfirst($fo['order_status'])?></span></div>
            </div>
          </div>
          <?php endforeach;?>
        </div>
      <?php endif;?>
    </div>
  </div>

  <!-- ══ SECTION 7: MY REVIEWS ══ -->
  <div id="reviews-section" class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center"><h6><i class="bi bi-star me-2"></i>My Reviews</h6><a href="reviews.php" class="btn btn-sm btn-outline-light">Write a Review</a></div>
    <div class="card-body">
      <?php if(empty($myReviews)):?>
        <div class="text-center py-4 text-muted"><i class="bi bi-star fs-3 d-block mb-2"></i><small>No reviews yet.</small></div>
      <?php else:?>
        <div class="row g-2">
          <?php foreach($myReviews as $rv):?>
          <div class="col-md-6">
            <div style="background:#f8f9fa;border-radius:13px;padding:.9rem;border-left:3px solid #f39c12;">
              <div class="d-flex justify-content-between align-items-start mb-1"><span class="badge bg-secondary" style="font-size:.65rem;">Room <?=$rv['room_number']?></span><span class="badge bg-<?=$rv['is_approved']?'success':'warning text-dark'?>" style="font-size:.62rem;"><?=$rv['is_approved']?'Published':'Pending'?></span></div>
              <div class="fw-bold" style="font-size:.82rem;"><?=htmlspecialchars($rv['title']??'Review')?></div>
              <div style="font-size:.7rem;"><?php for($s=1;$s<=5;$s++):?><i class="bi bi-star<?=$s<=$rv['rating']?'-fill':''?> text-warning" style="font-size:.65rem;"></i><?php endfor;?> <span class="text-muted"><?=$rv['rating']?>/5</span></div>
              <?php if($rv['comment']):?><div class="text-muted mt-1" style="font-size:.74rem;"><?=htmlspecialchars(mb_strimwidth($rv['comment'],0,65,'…'))?></div><?php endif;?>
              <?php if(!empty($rv['staff_response'])):?><div class="mt-1 p-1 rounded" style="background:rgba(230,126,34,.08);font-size:.72rem;"><i class="bi bi-reply-fill text-primary me-1"></i><strong>Staff:</strong> <?=htmlspecialchars(mb_strimwidth($rv['staff_response'],0,55,'…'))?></div><?php endif;?>
              <div class="text-muted mt-1" style="font-size:.68rem;"><i class="bi bi-clock me-1"></i><?=date('M d, Y',strtotime($rv['created_at']))?></div>
            </div>
          </div>
          <?php endforeach;?>
        </div>
      <?php endif;?>
    </div>
  </div>

  <!-- ══ SECTION 8: NOTIFICATIONS ══ -->
  <div id="notifications-section" class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h6><i class="bi bi-bell me-2"></i>Recent Notifications <?php if($notificationCount>0):?><span class="badge bg-danger ms-1"><?=$notificationCount?> new</span><?php endif;?></h6>
      <a href="notifications.php" class="btn btn-sm btn-outline-light">All Notifications</a>
    </div>
    <div class="card-body">
      <?php if(empty($notifFeed)):?>
        <div class="text-center py-4 text-muted"><i class="bi bi-bell-slash fs-3 d-block mb-2"></i><small>No notifications yet.</small></div>
      <?php else: foreach($notifFeed as $n): $nt=$n['type']??'system';?>
        <div class="notif-item">
          <div class="notif-dot <?=$nt?>"><i class="bi bi-<?=$nt==='booking'?'calendar-check':($nt==='payment'?'cash-stack':($nt==='food'?'egg-fried':($nt==='review'?'star':($nt==='check_in'?'box-arrow-in-right':($nt==='check_out'?'box-arrow-right':'bell')))))?>"></i></div>
          <div class="flex-grow-1 min-w-0">
            <div class="notif-title"><?=htmlspecialchars($n['title'])?></div>
            <div class="text-muted" style="font-size:.74rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?=htmlspecialchars($n['message'])?></div>
            <div class="notif-time"><i class="bi bi-clock me-1"></i><?=timeAgo($n['created_at'])?><?=$n['is_read']?'':' &nbsp;<span class="badge bg-primary" style="font-size:.58rem;padding:.12rem .48rem;">New</span>'?></div>
          </div>
          <?php if($n['link']):?><a href="<?=htmlspecialchars($n['link'])?>" class="btn btn-sm btn-outline-primary" style="flex-shrink:0;font-size:.7rem;border-radius:50px;padding:.2rem .62rem;">Go</a><?php endif;?>
        </div>
      <?php endforeach; endif;?>
    </div>
  </div>

  <!-- ══ SECTION 9: QUICK LINKS ══ -->
  <h6 id="quick-links" class="text-white mb-3"><i class="bi bi-lightning-charge-fill me-2"></i>Quick Actions</h6>
  <div class="row g-3 mb-4">
    <div class="col-6 col-md-2"><a href="my-bookings.php"   class="quick-action"><i class="bi bi-calendar-check"></i><h6>Bookings</h6><small>View all</small></a></div>
    <div class="col-6 col-md-2"><a href="my-food-orders.php"class="quick-action"><i class="bi bi-basket"></i><h6>Food Orders</h6><small>Track</small></a></div>
    <div class="col-6 col-md-2"><a href="reviews.php"       class="quick-action"><i class="bi bi-star"></i><h6>Reviews</h6><small><?=$totalReviews?> written</small></a></div>
    <div class="col-6 col-md-2"><a href="messages.php"      class="quick-action"><i class="bi bi-envelope"></i><h6>Messages</h6><small><?=$unreadCount?> unread</small></a></div>
    <div class="col-6 col-md-2"><a href="rooms.php"         class="quick-action"><i class="bi bi-door-open"></i><h6>Rooms</h6><small>Book a stay</small></a></div>
    <div class="col-6 col-md-2"><a href="notifications.php" class="quick-action"><i class="bi bi-bell"></i><h6>Alerts</h6><small><?=$notificationCount?> new</small></a></div>
    <?php if($hasActiveBooking):?>
    <div class="col-12"><a href="foods.php" class="quick-action highlight"><i class="bi bi-egg-fried"></i><h6>Order Food Now</h6><small>Available during your stay · Room <?=htmlspecialchars($activeBooking['room_number']??'')?></small></a></div>
    <?php endif;?>
  </div>

  <!-- Buttons -->
  <div class="text-center mt-4 mb-3">
    <a href="dashboard.php" class="btn btn-outline-light btn-lg px-5 me-3"><i class="bi bi-arrow-left me-2"></i>Back to Dashboard</a>
    <?php if($hasActiveBooking):?><a href="foods.php" class="btn btn-food btn-lg px-5"><i class="bi bi-egg-fried me-2"></i>Order Food</a><?php endif;?>
  </div>

  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i>
    by <strong>Klyde M Castro</strong> · <?=date('Y')?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// ── Avatar ────────────────────────────────────────────────────────
function submitAvatar(input) {
    if (!input.files||!input.files[0]) return;
    if (input.files[0].size > 5*1024*1024) { alert('Max file size is 5 MB.'); input.value=''; return; }
    const reader = new FileReader();
    reader.onload = e => {
        const prev = document.getElementById('previewImg');
        if (prev.tagName==='IMG') { prev.src = e.target.result; }
        else {
            const img = document.createElement('img');
            img.src = e.target.result; img.className='profile-avatar-img'; img.id='previewImg';
            prev.replaceWith(img);
        }
    };
    reader.readAsDataURL(input.files[0]);
    document.getElementById('avatarSubmitBtn').click();
}

// ── Password ──────────────────────────────────────────────────────
function toggleP(id,btn){const i=document.getElementById(id);const t=i.type==='text';i.type=t?'password':'text';btn.innerHTML=t?'<i class="bi bi-eye"></i>':'<i class="bi bi-eye-slash"></i>';}
function pwStrength(v){const f=document.getElementById('sFill'),t=document.getElementById('sTxt');let s=0;if(v.length>=8)s++;if(/[A-Z]/.test(v))s++;if(/[0-9]/.test(v))s++;if(/[^A-Za-z0-9]/.test(v))s++;const m=[{p:0,c:'#e9ecef',l:''},{p:25,c:'#e74c3c',l:'Weak'},{p:50,c:'#f39c12',l:'Fair'},{p:75,c:'#3498db',l:'Good'},{p:100,c:'#27ae60',l:'Strong'}];f.style.width=m[s].p+'%';f.style.background=m[s].c;t.textContent=m[s].l;t.style.color=m[s].c;}
function pwMatch(){const n=document.getElementById('np').value,c=document.getElementById('cf').value,el=document.getElementById('mTxt');if(!c){el.textContent='';return;}el.textContent=n===c?'✓ Passwords match':'✗ Do not match';el.style.color=n===c?'#27ae60':'#e74c3c';}

// ── Charts ────────────────────────────────────────────────────────
Chart.defaults.font.family="'Inter',sans-serif";
Chart.defaults.font.size=10;
Chart.defaults.color='#6c757d';

document.addEventListener('DOMContentLoaded',()=>{
    <?php if(!empty($bkMonths)):?>
    new Chart('bkChart',{type:'bar',data:{labels:<?=json_encode($bkMonths)?>,datasets:[{label:'Bookings',data:<?=json_encode($bkCounts)?>,backgroundColor:'rgba(230,126,34,.65)',borderRadius:5,hoverBackgroundColor:'#e67e22'}]},options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{y:{beginAtZero:true,grid:{color:'rgba(0,0,0,.04)'},ticks:{stepSize:1,font:{size:9}}},x:{grid:{display:false},ticks:{font:{size:9}}}}}});
    <?php endif;?>
    <?php if(!empty($spMonths)):?>
    new Chart('spChart',{type:'line',data:{labels:<?=json_encode($spMonths)?>,datasets:[{label:'Spending',data:<?=json_encode($spAmounts)?>,borderColor:'#27ae60',backgroundColor:'rgba(39,174,96,.08)',tension:.4,fill:true,pointBackgroundColor:'#27ae60',pointBorderColor:'#fff',pointBorderWidth:2,pointRadius:4}]},options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false},tooltip:{callbacks:{label:c=>'₱'+c.raw.toLocaleString()}}},scales:{y:{beginAtZero:true,grid:{color:'rgba(0,0,0,.04)'},ticks:{font:{size:9},callback:v=>'₱'+v.toLocaleString()}},x:{grid:{display:false},ticks:{font:{size:9}}}}}});
    <?php endif;?>
    const bsV=[<?=implode(',',array_values($bsData))?>];
    const bsL=[<?=implode(',',array_map('json_encode',array_keys($bsData)))?>];
    if(bsV.some(v=>v>0)){new Chart('statusChart',{type:'doughnut',data:{labels:bsL,datasets:[{data:bsV,backgroundColor:['#27ae60','#3498db','#e74c3c','#e67e22'],borderWidth:0,hoverOffset:6}]},options:{responsive:true,maintainAspectRatio:false,cutout:'58%',plugins:{legend:{display:false}}}});}
});

// ── Draggable quick nav ───────────────────────────────────────────
const qn=document.getElementById('quickNav');
let d=false,sx,sy,il,it;
if(qn){
    qn.addEventListener('mousedown',e=>{if(e.target===qn||e.target.classList.contains('quick-nav')){d=true;qn.classList.add('dragging');sx=e.clientX;sy=e.clientY;const r=qn.getBoundingClientRect();il=r.left;it=r.top;e.preventDefault();}});
    document.addEventListener('mousemove',e=>{if(!d)return;const vw=window.innerWidth,vh=window.innerHeight,r=qn.getBoundingClientRect();qn.style.position='fixed';qn.style.left=Math.max(10,Math.min(vw-r.width-10,il+e.clientX-sx))+'px';qn.style.top=Math.max(10,Math.min(vh-r.height-10,it+e.clientY-sy))+'px';e.preventDefault();});
    document.addEventListener('mouseup',()=>{d=false;qn.classList.remove('dragging');});
    qn.addEventListener('dblclick',()=>{qn.style.position='';qn.style.left='';qn.style.top='';});
    qn.querySelectorAll('.quick-nav-item').forEach(a=>{a.addEventListener('click',e=>{const t=document.querySelector(a.getAttribute('href'));if(t){e.preventDefault();t.scrollIntoView({behavior:'smooth'});}});});
}

// ── Auto-dismiss alerts ───────────────────────────────────────────
setTimeout(()=>document.querySelectorAll('.alert').forEach(a=>bootstrap.Alert.getOrCreateInstance(a).close()),5000);
</script>
</body>
</html>