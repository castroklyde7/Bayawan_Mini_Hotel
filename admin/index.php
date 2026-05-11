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

$today      = date('Y-m-d');
$thisMonth  = date('Y-m');
$lastMonth  = date('Y-m', strtotime('-1 month'));

// ── Core counts ───────────────────────────────────────────────────
$totalRooms       = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE is_active=1")->fetchColumn();
$availableRooms   = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE status='available' AND is_active=1")->fetchColumn();
$occupiedRooms    = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE status='occupied' AND is_active=1")->fetchColumn();
$cleaningRooms    = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE status='cleaning' AND is_active=1")->fetchColumn();
$maintenanceRooms = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE status='maintenance' AND is_active=1")->fetchColumn();
$bookedRooms      = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE status='booked' AND is_active=1")->fetchColumn();

$s = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE check_in=? OR check_out=?"); $s->execute([$today,$today]); $todayBookings = (int)$s->fetchColumn();
$pendingBookings  = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status='pending'")->fetchColumn();
$confirmedBookings= (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status='confirmed'")->fetchColumn();
$checkedInCount   = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status='checked_in'")->fetchColumn();
$totalUsers       = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='guest'")->fetchColumn();
$newUsersToday    = (int)$pdo->prepare("SELECT COUNT(*) FROM users WHERE role='guest' AND DATE(created_at)=?")->execute([$today]) ? 0 : 0;
$nuS = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role='guest' AND DATE(created_at)=?"); $nuS->execute([$today]); $newUsersToday=(int)$nuS->fetchColumn();

$pendingPayments  = (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE payment_status='pending'")->fetchColumn();
$totalRevenue     = (float)($pdo->query("SELECT COALESCE(SUM(amount),0) FROM payments WHERE payment_status='paid'")->fetchColumn());
$monthRevenue     = (float)($pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE payment_status='paid' AND DATE_FORMAT(paid_at,'%Y-%m')=?")->execute([$thisMonth]) ? 0 : 0);
$mrS = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE payment_status='paid' AND DATE_FORMAT(paid_at,'%Y-%m')=?"); $mrS->execute([$thisMonth]); $monthRevenue=(float)$mrS->fetchColumn();
$lastMonthRevenue = 0; $lmrS = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE payment_status='paid' AND DATE_FORMAT(paid_at,'%Y-%m')=?"); $lmrS->execute([$lastMonth]); $lastMonthRevenue=(float)$lmrS->fetchColumn();
$revenueGrowth    = $lastMonthRevenue > 0 ? round(($monthRevenue - $lastMonthRevenue) / $lastMonthRevenue * 100, 1) : 0;

$unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id=? AND is_read=0"); $unreadStmt->execute([$_SESSION['user_id']]); $unreadCount=(int)$unreadStmt->fetchColumn();
$pendingReviews   = (int)$pdo->query("SELECT COUNT(*) FROM reviews WHERE is_approved=0")->fetchColumn();
$avgRating        = round((float)$pdo->query("SELECT COALESCE(AVG(rating),0) FROM reviews WHERE is_approved=1")->fetchColumn(), 1);
$todayFoodOrders  = 0; $tfoS=$pdo->prepare("SELECT COUNT(*) FROM food_orders WHERE DATE(order_date)=?"); $tfoS->execute([$today]); $todayFoodOrders=(int)$tfoS->fetchColumn();
$pendingFoodOrders= (int)$pdo->query("SELECT COUNT(*) FROM food_orders WHERE order_status='pending'")->fetchColumn();
$todayFoodRevenue = 0; $tfrS=$pdo->prepare("SELECT COALESCE(SUM(total_amount),0) FROM food_orders WHERE DATE(order_date)=? AND order_status!='cancelled'"); $tfrS->execute([$today]); $todayFoodRevenue=(float)$tfrS->fetchColumn();

// ── Today's check-ins / check-outs ────────────────────────────────
$ciS = $pdo->prepare("SELECT b.*,u.full_name,r.room_number,r.room_type FROM bookings b JOIN users u ON b.user_id=u.id JOIN rooms r ON b.room_id=r.id WHERE b.check_in=? AND b.status IN('confirmed','checked_in')"); $ciS->execute([$today]); $todayCheckins=$ciS->fetchAll();
$coS = $pdo->prepare("SELECT b.*,u.full_name,r.room_number FROM bookings b JOIN users u ON b.user_id=u.id JOIN rooms r ON b.room_id=r.id WHERE b.check_out=? AND b.status='checked_in'"); $coS->execute([$today]); $todayCheckouts=$coS->fetchAll();
$overdueS = $pdo->prepare("SELECT b.*,u.full_name,r.room_number FROM bookings b JOIN users u ON b.user_id=u.id JOIN rooms r ON b.room_id=r.id WHERE b.check_out<? AND b.status='checked_in'"); $overdueS->execute([$today]); $overdueCheckouts=$overdueS->fetchAll();

// ── Recent bookings ───────────────────────────────────────────────
$rbS = $pdo->prepare("SELECT b.*,u.full_name,r.room_number FROM bookings b LEFT JOIN users u ON b.user_id=u.id LEFT JOIN rooms r ON b.room_id=r.id ORDER BY b.created_at DESC LIMIT 8"); $rbS->execute(); $recentBookings=$rbS->fetchAll(PDO::FETCH_ASSOC);

// ── Pending reviews ───────────────────────────────────────────────
$rvS = $pdo->prepare("SELECT r.*,u.full_name,rm.room_number FROM reviews r JOIN users u ON r.user_id=u.id JOIN rooms rm ON r.room_id=rm.id WHERE r.is_approved=0 ORDER BY r.created_at DESC LIMIT 5"); $rvS->execute(); $recentReviews=$rvS->fetchAll();

// ── Room grid ─────────────────────────────────────────────────────
$roomGrid = $pdo->query("SELECT r.*,b.check_out,u.full_name FROM rooms r LEFT JOIN bookings b ON r.id=b.room_id AND b.status='checked_in' LEFT JOIN users u ON b.user_id=u.id WHERE r.is_active=1 ORDER BY r.floor,r.room_number")->fetchAll();

// ── Pending extensions & room changes ────────────────────────────
$pendingExtensions   = (int)$pdo->query("SELECT COUNT(*) FROM stay_extensions WHERE status='pending'")->fetchColumn();
$pendingRoomChanges  = (int)$pdo->query("SELECT COUNT(*) FROM room_change_requests WHERE status='pending'")->fetchColumn();
$extListS = $pdo->prepare("SELECT se.*,u.full_name,r.room_number FROM stay_extensions se JOIN bookings b ON se.booking_id=b.id JOIN users u ON b.user_id=u.id JOIN rooms r ON b.room_id=r.id WHERE se.status='pending' ORDER BY se.created_at DESC LIMIT 5"); $extListS->execute(); $pendingExtList=$extListS->fetchAll();
$rcListS  = $pdo->prepare("SELECT rcr.*,u.full_name,rc.room_number AS cur_room,rr.room_number AS req_room FROM room_change_requests rcr JOIN bookings b ON rcr.booking_id=b.id JOIN users u ON rcr.user_id=u.id JOIN rooms rc ON rcr.current_room_id=rc.id JOIN rooms rr ON rcr.requested_room_id=rr.id WHERE rcr.status='pending' ORDER BY rcr.created_at DESC LIMIT 5"); $rcListS->execute(); $pendingRCList=$rcListS->fetchAll();

// ── Recent activity feed ──────────────────────────────────────────
$activityS = $pdo->prepare("SELECT n.*,u.full_name FROM notifications n LEFT JOIN users u ON n.user_id=u.id WHERE n.user_id=? ORDER BY n.created_at DESC LIMIT 12"); $activityS->execute([$_SESSION['user_id']]); $activityFeed=$activityS->fetchAll();

// ── Payment breakdown ─────────────────────────────────────────────
$payBreakS = $pdo->query("SELECT payment_method,COUNT(*) as cnt,COALESCE(SUM(amount),0) as total FROM payments WHERE payment_status='paid' GROUP BY payment_method")->fetchAll();

// ── Top guests (most bookings) ────────────────────────────────────
$topGuestsS = $pdo->query("SELECT u.full_name,u.email,COUNT(b.id) as booking_count,COALESCE(SUM(b.total_price),0) as total_spent FROM users u JOIN bookings b ON u.id=b.user_id WHERE u.role='guest' AND b.status IN('confirmed','checked_in','checked_out') GROUP BY u.id ORDER BY booking_count DESC LIMIT 5")->fetchAll();

// ── Food category breakdown ───────────────────────────────────────
$foodCatS = $pdo->query("SELECT fm.category,COUNT(fo.id) as orders,COALESCE(SUM(fo.total_amount),0) as revenue FROM food_menu fm LEFT JOIN food_orders fo ON fm.name=fo.food_name AND fo.order_status!='cancelled' GROUP BY fm.category")->fetchAll();

// ═══════════════════════════════════════════════════════════════
// Chart data
// ═══════════════════════════════════════════════════════════════

// Monthly revenue 6 months
$mrS2 = $pdo->prepare("SELECT DATE_FORMAT(paid_at,'%b') as month,MONTH(paid_at) as mnum,COALESCE(SUM(amount),0) as revenue FROM payments WHERE payment_status='paid' AND paid_at>=DATE_SUB(CURDATE(),INTERVAL 6 MONTH) GROUP BY DATE_FORMAT(paid_at,'%b'),MONTH(paid_at) ORDER BY mnum"); $mrS2->execute(); $monthlyTrendData=$mrS2->fetchAll();
$months=[]; $monthlyRevenueData=[];
foreach($monthlyTrendData as $d){ $months[]=$d['month']; $monthlyRevenueData[]=(float)$d['revenue']; }

// Revenue by room type
$rrtS=$pdo->prepare("SELECT r.room_type,COALESCE(SUM(p.amount),0) as total_revenue FROM rooms r LEFT JOIN bookings b ON r.id=b.room_id AND b.status IN('confirmed','checked_in','checked_out') LEFT JOIN payments p ON b.id=p.booking_id AND p.payment_status='paid' WHERE r.is_active=1 GROUP BY r.room_type ORDER BY total_revenue DESC"); $rrtS->execute(); $revenueByRoomTypeData=$rrtS->fetchAll();
$roomTypeLabels=[]; $roomTypeRevenue=[];
foreach($revenueByRoomTypeData as $d){ $roomTypeLabels[]=ucfirst(str_replace('_',' ',$d['room_type'])); $roomTypeRevenue[]=(float)$d['total_revenue']; }

// Weekly bookings
$wbS=$pdo->prepare("SELECT DAYNAME(created_at) as day_name,DAYOFWEEK(created_at) as day_num,COUNT(*) as booking_count,SUM(CASE WHEN status='confirmed' THEN 1 ELSE 0 END) as confirmed,SUM(CASE WHEN status='pending' THEN 1 ELSE 0 END) as pending,SUM(CASE WHEN status='checked_in' THEN 1 ELSE 0 END) as checked_in FROM bookings WHERE created_at>=DATE_SUB(CURDATE(),INTERVAL 7 DAY) GROUP BY DAYNAME(created_at),DAYOFWEEK(created_at) ORDER BY day_num"); $wbS->execute(); $weeklyBookingsData=$wbS->fetchAll();
$weekDays=['Mon','Tue','Wed','Thu','Fri','Sat','Sun'];
$confirmedData=[0,0,0,0,0,0,0]; $pendingData=[0,0,0,0,0,0,0]; $checkedInData=[0,0,0,0,0,0,0];
$dayMap=['Monday'=>0,'Tuesday'=>1,'Wednesday'=>2,'Thursday'=>3,'Friday'=>4,'Saturday'=>5,'Sunday'=>6];
foreach($weeklyBookingsData as $d){ $di=$dayMap[$d['day_name']]??0; $confirmedData[$di]=(int)$d['confirmed']; $pendingData[$di]=(int)$d['pending']; $checkedInData[$di]=(int)$d['checked_in']; }

// Booking time distribution
$btS=$pdo->prepare("SELECT CASE WHEN HOUR(created_at) BETWEEN 0 AND 3 THEN '12am-4am' WHEN HOUR(created_at) BETWEEN 4 AND 7 THEN '4am-8am' WHEN HOUR(created_at) BETWEEN 8 AND 11 THEN '8am-12pm' WHEN HOUR(created_at) BETWEEN 12 AND 15 THEN '12pm-4pm' WHEN HOUR(created_at) BETWEEN 16 AND 19 THEN '4pm-8pm' ELSE '8pm-12am' END as time_slot,COUNT(*) as cnt FROM bookings WHERE created_at>=DATE_SUB(CURDATE(),INTERVAL 30 DAY) GROUP BY time_slot ORDER BY FIELD(time_slot,'12am-4am','4am-8am','8am-12pm','12pm-4pm','4pm-8pm','8pm-12am')"); $btS->execute(); $checkinTimesData=$btS->fetchAll();
$timeSlots=[]; $timeSlotData=[];
foreach($checkinTimesData as $d){ $timeSlots[]=$d['time_slot']; $timeSlotData[]=(int)$d['cnt']; }

// Food orders trend 7 days
$ftS=$pdo->prepare("SELECT DATE_FORMAT(order_date,'%b %d') as day,COUNT(*) as order_count,COALESCE(SUM(total_amount),0) as revenue FROM food_orders WHERE order_date>=DATE_SUB(CURDATE(),INTERVAL 7 DAY) GROUP BY DATE(order_date) ORDER BY order_date"); $ftS->execute(); $foodOrdersTrendData=$ftS->fetchAll();
$foodDays=[]; $foodOrderCounts=[]; $foodRevenue=[];
foreach($foodOrdersTrendData as $d){ $foodDays[]=$d['day']; $foodOrderCounts[]=(int)$d['order_count']; $foodRevenue[]=(float)$d['revenue']; }

// Lead times
$ltS=$pdo->prepare("SELECT CASE WHEN DATEDIFF(check_in,created_at)=0 THEN 'Same Day' WHEN DATEDIFF(check_in,created_at) BETWEEN 1 AND 3 THEN '1-3 Days' WHEN DATEDIFF(check_in,created_at) BETWEEN 4 AND 7 THEN '4-7 Days' WHEN DATEDIFF(check_in,created_at) BETWEEN 8 AND 14 THEN '1-2 Wks' ELSE '2+ Wks' END as lead_time,COUNT(*) as cnt FROM bookings WHERE created_at>=DATE_SUB(CURDATE(),INTERVAL 90 DAY) GROUP BY lead_time"); $ltS->execute(); $leadTimesData=$ltS->fetchAll();
$leadTimeLabels=[]; $leadTimeCounts=[];
foreach($leadTimesData as $d){ $leadTimeLabels[]=$d['lead_time']; $leadTimeCounts[]=(int)$d['cnt']; }

// Room status donut
$roomStatusLabels=['Available','Occupied','Booked','Cleaning','Maintenance'];
$roomStatusData=[$availableRooms,$occupiedRooms,$bookedRooms,$cleaningRooms,$maintenanceRooms];

// Booking status 30 days
$bsS=$pdo->prepare("SELECT status,COUNT(*) as cnt FROM bookings WHERE created_at>=DATE_SUB(CURDATE(),INTERVAL 30 DAY) GROUP BY status"); $bsS->execute(); $bookingStatusData=$bsS->fetchAll();
$bsLabels=[]; $bsCounts=[];
foreach($bookingStatusData as $d){ $bsLabels[]=ucfirst(str_replace('_',' ',$d['status'])); $bsCounts[]=(int)$d['cnt']; }

// Daily revenue last 14 days
$drS=$pdo->prepare("SELECT DATE_FORMAT(paid_at,'%b %d') as day,COALESCE(SUM(amount),0) as rev FROM payments WHERE payment_status='paid' AND paid_at>=DATE_SUB(CURDATE(),INTERVAL 14 DAY) GROUP BY DATE(paid_at) ORDER BY paid_at"); $drS->execute(); $dailyRevData=$drS->fetchAll();
$dailyRevDays=[]; $dailyRevAmts=[];
foreach($dailyRevData as $d){ $dailyRevDays[]=$d['day']; $dailyRevAmts[]=(float)$d['rev']; }

// Guest satisfaction trend (avg rating last 6 months)
$gsS=$pdo->prepare("SELECT DATE_FORMAT(created_at,'%b') as month,MONTH(created_at) as mnum,ROUND(AVG(rating),2) as avg_rating FROM reviews WHERE is_approved=1 AND created_at>=DATE_SUB(CURDATE(),INTERVAL 6 MONTH) GROUP BY DATE_FORMAT(created_at,'%b'),MONTH(created_at) ORDER BY mnum"); $gsS->execute(); $gsTrendData=$gsS->fetchAll();
$gsMonths=[]; $gsRatings=[];
foreach($gsTrendData as $d){ $gsMonths[]=$d['month']; $gsRatings[]=(float)$d['avg_rating']; }

// Funnel
$totalViews=1500;
$totalInquiries=(int)$pdo->query("SELECT COUNT(*) FROM messages WHERE created_at>=DATE_SUB(CURDATE(),INTERVAL 30 DAY) AND sender_id!=receiver_id")->fetchColumn();
$totalBookings30=(int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE created_at>=DATE_SUB(CURDATE(),INTERVAL 30 DAY)")->fetchColumn();
$totalCheckins30=(int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status='checked_in' AND created_at>=DATE_SUB(CURDATE(),INTERVAL 30 DAY)")->fetchColumn();
$totalCompleted30=(int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE status='checked_out' AND created_at>=DATE_SUB(CURDATE(),INTERVAL 30 DAY)")->fetchColumn();

// Occupancy rate last 7 days
$occDailyS=$pdo->prepare("SELECT dates.d, COUNT(b.id) as occupied FROM (SELECT DATE_SUB(CURDATE(),INTERVAL seq DAY) as d FROM (SELECT 0 seq UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6) n) dates LEFT JOIN bookings b ON b.check_in<=dates.d AND b.check_out>dates.d AND b.status IN('checked_in','confirmed') GROUP BY dates.d ORDER BY dates.d"); $occDailyS->execute(); $occDailyData=$occDailyS->fetchAll();
$occDays=[]; $occRates=[];
foreach($occDailyData as $d){ $occDays[]=date('D',strtotime($d['d'])); $occRates[]=$totalRooms>0?round($d['occupied']/$totalRooms*100):0; }

$totalPending = $pendingBookings + $pendingFoodOrders + $pendingPayments + $pendingReviews + $pendingExtensions + $pendingRoomChanges;
$occupancyRate = $totalRooms > 0 ? round($occupiedRooms / $totalRooms * 100) : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Admin Dashboard - Bayawan Mini Hotel</title>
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
    body{background:linear-gradient(135deg,rgba(0,0,0,.7),rgba(0,0,0,.5)),url('../pics/new.jpg') center/cover no-repeat fixed;min-height:100vh;font-family:'Inter',sans-serif;color:#343a40;}
    .navbar{position:relative;z-index:1060;}
    .dropdown-menu{background:rgba(26,37,47,.96);backdrop-filter:blur(10px);border:1px solid rgba(255,255,255,.1);border-radius:16px;padding:.8rem;margin-top:.5rem;z-index:1080!important;box-shadow:0 20px 40px rgba(0,0,0,.3);}
    .dropdown-item{color:rgba(255,255,255,.85);padding:.7rem 1.2rem;border-radius:12px;transition:all .3s;font-weight:500;}
    .dropdown-item:hover{background:rgba(230,126,34,.15);color:#fff;transform:translateX(5px);}
    .dropdown-item i{color:var(--primary);width:1.5rem;}
    .dropdown-divider{border-top:1px solid rgba(255,255,255,.1);margin:.5rem 0;}

    /* Hero */
    .hero{position:relative;min-height:22vh;display:flex;align-items:center;justify-content:center;text-align:center;color:#fff;margin-bottom:1rem;z-index:1;}
    .hero::before{content:"";position:absolute;inset:0;background:linear-gradient(to bottom,rgba(0,0,0,.3),rgba(0,0,0,.5));pointer-events:none;}
    .hero-content{position:relative;z-index:2;max-width:800px;padding:1.5rem;}
    .hero h1{font-size:2.4rem;font-weight:800;text-shadow:2px 2px 20px rgba(0,0,0,.3);}
    .hero-badge{background:rgba(230,126,34,.2);backdrop-filter:blur(10px);padding:.4rem 1.2rem;border-radius:50px;display:inline-block;margin-bottom:.8rem;border:1px solid rgba(255,255,255,.15);font-weight:500;font-size:.9rem;}

    /* Quick nav */
    .quick-nav{background:rgba(20,30,40,.95)!important;backdrop-filter:blur(10px);border-radius:60px;padding:.5rem;margin:1rem auto 1.5rem;max-width:1300px;display:flex;justify-content:center;flex-wrap:wrap;gap:.3rem;border:1px solid rgba(255,255,255,.25);position:sticky;top:8px;z-index:1050;cursor:move;user-select:none;box-shadow:0 8px 25px rgba(0,0,0,.5);}
    .quick-nav-item{color:#fff;padding:.55rem 1.2rem;border-radius:50px;text-decoration:none;font-weight:700;font-size:.82rem;display:inline-flex;align-items:center;gap:6px;transition:all .3s;}
    .quick-nav-item i{color:var(--primary);font-size:.95rem;}
    .quick-nav-item:hover{background:var(--primary);color:#fff;transform:translateY(-2px);}
    .quick-nav-item:hover i{color:#fff;}

    /* Cards */
    .card{background:rgba(255,255,255,.95);backdrop-filter:blur(10px);border:none;border-radius:20px;box-shadow:0 15px 35px rgba(0,0,0,.15);overflow:hidden;transition:all .3s;margin-bottom:1rem;}
    .card:hover{transform:translateY(-3px);box-shadow:0 25px 50px rgba(230,126,34,.18);}
    .card-header{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;font-weight:600;padding:1rem 1.3rem;border-bottom:3px solid var(--primary);}
    .card-header h5,.card-header h6{margin:0;display:flex;align-items:center;gap:8px;font-weight:700;}
    .card-header i{color:var(--primary);}
    .card-body{padding:1.2rem;}

    /* Compact stat cards */
    .stat-card{background:rgba(255,255,255,.95);border-radius:18px;padding:1.2rem 1rem;text-align:center;transition:all .3s;border-bottom:3px solid var(--primary);box-shadow:0 8px 20px rgba(0,0,0,.08);height:100%;}
    .stat-card:hover{transform:translateY(-6px);box-shadow:0 18px 40px rgba(230,126,34,.2);}
    .stat-icon{font-size:2rem;color:var(--primary);margin-bottom:.6rem;display:block;}
    .stat-value{font-size:2rem;font-weight:800;color:var(--primary);line-height:1.1;}
    .stat-label{color:#495057;font-weight:600;margin-top:.3rem;font-size:.78rem;text-transform:uppercase;letter-spacing:.5px;}
    .stat-card small{color:#adb5bd;font-size:.75rem;}

    /* Mini stat cards (6-col) */
    .mini-stat{background:rgba(255,255,255,.95);border-radius:14px;padding:.9rem .8rem;text-align:center;transition:all .3s;border-left:3px solid var(--primary);box-shadow:0 5px 15px rgba(0,0,0,.07);height:100%;}
    .mini-stat:hover{transform:translateY(-4px);box-shadow:0 12px 28px rgba(230,126,34,.15);}
    .mini-stat .ms-val{font-size:1.5rem;font-weight:800;color:var(--primary);line-height:1;}
    .mini-stat .ms-lbl{font-size:.7rem;text-transform:uppercase;letter-spacing:.5px;color:#6c757d;font-weight:600;margin-top:.2rem;}
    .mini-stat.success{border-left-color:var(--success);}  .mini-stat.success .ms-val{color:var(--success);}
    .mini-stat.danger {border-left-color:var(--danger);}   .mini-stat.danger .ms-val{color:var(--danger);}
    .mini-stat.info   {border-left-color:var(--info);}     .mini-stat.info .ms-val{color:var(--info);}
    .mini-stat.warning{border-left-color:var(--warning);}  .mini-stat.warning .ms-val{color:var(--warning);}
    .mini-stat.purple {border-left-color:#9b59b6;}         .mini-stat.purple .ms-val{color:#9b59b6;}

    /* Chart cards */
    .chart-card{background:#fff;border-radius:16px;padding:1.2rem;height:100%;box-shadow:0 8px 25px rgba(0,0,0,.09);}
    .chart-card-header{display:flex;justify-content:space-between;align-items:center;margin-bottom:.8rem;}
    .chart-card-header h6{font-weight:700;color:#343a40;margin:0;font-size:.88rem;}
    .chart-card-header .badge{background:var(--primary);color:#fff;padding:.25rem .7rem;border-radius:50px;font-weight:600;font-size:.72rem;}
    .chart-sm{position:relative;height:160px;width:100%;}
    .chart-md{position:relative;height:210px;width:100%;}
    .chart-lg{position:relative;height:250px;width:100%;}

    /* KPI cards */
    .kpi-card{background:#fff;border-radius:16px;padding:1rem;text-align:center;box-shadow:0 8px 22px rgba(0,0,0,.08);height:100%;transition:all .3s;}
    .kpi-card:hover{transform:translateY(-4px);box-shadow:0 15px 35px rgba(230,126,34,.18);}
    .kpi-value{font-size:1.6rem;font-weight:700;color:var(--primary);line-height:1.1;}
    .kpi-label{color:#6c757d;font-size:.72rem;text-transform:uppercase;letter-spacing:.5px;margin-top:.2rem;}
    .kpi-trend{font-size:.7rem;margin-top:.2rem;}
    .kpi-trend.up{color:var(--success);}
    .kpi-trend.down{color:var(--danger);}
    .kpi-trend.warn{color:var(--warning);}

    /* Summary card (glass) */
    .summary-card{background:rgba(255,255,255,.12);backdrop-filter:blur(10px);border-radius:16px;padding:1rem;border:1px solid rgba(255,255,255,.15);}
    .summary-item{display:flex;justify-content:space-between;align-items:center;padding:.45rem 0;color:#fff;border-bottom:1px solid rgba(255,255,255,.08);font-size:.85rem;}
    .summary-item:last-child{border-bottom:none;}
    .summary-item i{color:var(--primary);}

    /* Room grid */
    .room-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(80px,1fr));gap:.5rem;}
    .room-cell{border-radius:10px;padding:.5rem .3rem;text-align:center;font-size:.7rem;font-weight:700;cursor:default;transition:all .2s;position:relative;}
    .room-cell:hover{transform:scale(1.06);}
    .room-cell .rnum{font-size:.85rem;font-weight:800;display:block;}
    .room-cell .rtype{font-size:.6rem;opacity:.8;display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
    .room-cell.available  {background:rgba(39,174,96,.12); color:#27ae60; border:1.5px solid rgba(39,174,96,.3);}
    .room-cell.occupied   {background:rgba(231,76,60,.12);  color:#e74c3c; border:1.5px solid rgba(231,76,60,.3);}
    .room-cell.booked     {background:rgba(52,152,219,.12); color:#3498db; border:1.5px solid rgba(52,152,219,.3);}
    .room-cell.cleaning   {background:rgba(243,156,18,.12); color:#c8880a; border:1.5px solid rgba(243,156,18,.3);}
    .room-cell.maintenance{background:rgba(149,165,166,.15);color:#7f8c8d; border:1.5px solid rgba(149,165,166,.3);}
    .room-floor-label{font-size:.7rem;font-weight:700;color:rgba(255,255,255,.7);text-transform:uppercase;letter-spacing:1px;margin:.6rem 0 .3rem;}

    /* Activity feed */
    .activity-item{display:flex;gap:.8rem;padding:.7rem 0;border-bottom:1px solid rgba(0,0,0,.05);}
    .activity-item:last-child{border-bottom:none;}
    .activity-dot{width:32px;height:32px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:.85rem;flex-shrink:0;}
    .activity-dot.booking  {background:rgba(52,152,219,.15); color:#3498db;}
    .activity-dot.payment  {background:rgba(39,174,96,.15);  color:#27ae60;}
    .activity-dot.food     {background:rgba(230,126,34,.15); color:var(--primary);}
    .activity-dot.review   {background:rgba(241,196,15,.15); color:#c8a000;}
    .activity-dot.system   {background:rgba(44,62,80,.15);   color:#34495e;}
    .activity-dot.check_in {background:rgba(39,174,96,.15);  color:#27ae60;}
    .activity-dot.check_out{background:rgba(231,76,60,.15);  color:#e74c3c;}
    .activity-content{flex:1;min-width:0;}
    .activity-title{font-weight:600;font-size:.82rem;color:#343a40;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
    .activity-time{font-size:.7rem;color:#adb5bd;}

    /* Pending requests */
    .request-item{background:#fff;border-radius:12px;padding:.8rem 1rem;margin-bottom:.6rem;border-left:3px solid var(--warning);box-shadow:0 3px 10px rgba(0,0,0,.06);transition:all .2s;}
    .request-item:hover{transform:translateX(4px);}
    .request-item.change{border-left-color:var(--info);}

    /* Table compact */
    .table-compact th{background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;font-size:.72rem;text-transform:uppercase;padding:.65rem .8rem;border-bottom:2px solid var(--primary);}
    .table-compact td{padding:.65rem .8rem;font-size:.82rem;vertical-align:middle;border-bottom:1px solid rgba(0,0,0,.04);}
    .table-compact tbody tr:hover{background:rgba(230,126,34,.04);}

    /* Badges */
    .badge{padding:.35rem .8rem;border-radius:50px;font-weight:600;font-size:.7rem;}
    .badge.bg-success{background:linear-gradient(135deg,#27ae60,#2ecc71)!important;}
    .badge.bg-warning{background:linear-gradient(135deg,#f39c12,#e67e22)!important;}
    .badge.bg-danger {background:linear-gradient(135deg,#e74c3c,#c0392b)!important;}
    .badge.bg-info   {background:linear-gradient(135deg,#3498db,#2980b9)!important;}
    .badge.bg-secondary{background:linear-gradient(135deg,#95a5a6,#7f8c8d)!important;}
    .badge.bg-primary{background:linear-gradient(135deg,var(--primary),var(--primary-dark))!important;}
    .badge-stat{font-size:.78rem;padding:.4rem 1rem;border-radius:50px;font-weight:600;}
    .badge-rooms    {background:linear-gradient(135deg,var(--primary),var(--primary-dark));color:#fff;}
    .badge-bookings {background:linear-gradient(135deg,var(--success),#2ecc71);color:#fff;}
    .badge-payments {background:linear-gradient(135deg,var(--info),#2980b9);color:#fff;}
    .badge-users    {background:linear-gradient(135deg,var(--secondary),var(--secondary-light));color:#fff;}
    .badge-reviews  {background:linear-gradient(135deg,#9b59b6,#8e44ad);color:#fff;}

    /* Quick action btns */
    .quick-action-btn{background:rgba(255,255,255,.95);border:2px solid transparent;border-radius:16px;padding:1.2rem .8rem;text-align:center;transition:all .3s;text-decoration:none;color:#343a40;display:block;box-shadow:0 8px 18px rgba(0,0,0,.09);height:100%;}
    .quick-action-btn:hover{transform:translateY(-6px);border-color:var(--primary);box-shadow:0 18px 38px rgba(230,126,34,.2);color:#343a40;}
    .quick-action-btn i{font-size:2rem;color:var(--primary);margin-bottom:.7rem;display:block;}
    .quick-action-btn h6{font-weight:700;margin-bottom:.2rem;font-size:.85rem;}
    .quick-action-btn small{color:#6c757d;font-size:.72rem;}

    /* Progress */
    .progress{height:6px;border-radius:3px;background:rgba(0,0,0,.06);}

    /* List group */
    .list-group-item{background:rgba(255,255,255,.95);border:none;border-radius:12px!important;margin-bottom:.6rem;padding:1rem 1.2rem;transition:all .3s;border-left:3px solid transparent;box-shadow:0 3px 10px rgba(0,0,0,.05);}
    .list-group-item:hover{background:#fff;transform:translateX(6px);border-left-color:var(--primary);box-shadow:0 10px 25px rgba(230,126,34,.12);}

    /* System overview */
    .overview-cell{text-align:center;padding:1rem;}
    .overview-num{font-size:2rem;font-weight:800;}
    .overview-lbl{font-size:.78rem;color:#6c757d;font-weight:600;text-transform:uppercase;}

    /* Legend */
    .leg{display:flex;align-items:center;font-size:.75rem;margin-bottom:.3rem;}
    .leg-dot{width:10px;height:10px;border-radius:3px;margin-right:6px;flex-shrink:0;}
    .leg-lbl{color:#6c757d;flex:1;}
    .leg-val{font-weight:700;color:#343a40;font-size:.78rem;}

    /* Status summary bar */
    .status-bar{height:10px;border-radius:5px;overflow:hidden;background:#e9ecef;display:flex;}
    .status-bar-seg{height:100%;transition:width .5s;}

    /* Buttons */
    .btn{border-radius:50px;font-weight:600;padding:.5rem 1.2rem;transition:all .3s;font-size:.85rem;}
    .btn-primary{background:linear-gradient(135deg,var(--primary),var(--primary-dark));border:none;}
    .btn-primary:hover{transform:translateY(-2px);box-shadow:0 10px 25px rgba(230,126,34,.4);}
    .btn-outline-light{border:2px solid rgba(255,255,255,.4);color:#fff;}
    .btn-outline-light:hover{background:#fff;color:var(--secondary-dark);}
    .btn-sm{padding:.3rem .8rem;font-size:.75rem;}

    /* Dev credit */
    .developer-credit{text-align:center;margin:3rem auto 2rem;color:rgba(255,255,255,.6);font-size:.85rem;padding-top:1.2rem;border-top:1px solid rgba(255,255,255,.1);max-width:800px;}
    .developer-credit i.bi-heart-fill{color:#e74c3c;animation:heartbeat 1.5s ease infinite;}
    .developer-credit strong{color:var(--primary);}
    @keyframes heartbeat{0%,100%{transform:scale(1)}25%{transform:scale(1.1)}35%{transform:scale(1.15)}45%{transform:scale(1.1)}}

    /* Section scroll margin */
    #today-summary,#stats,#mini-stats,#quick-actions,#management-tools,
    #room-grid-section,#pending-requests,#analytics-dashboard,
    #activity-section,#system-overview{scroll-margin-top:80px;}

    @media(max-width:768px){
      .hero h1{font-size:1.8rem;}
      .stat-value{font-size:1.6rem;}
      .quick-nav-item{padding:.4rem .8rem;font-size:.76rem;}
      .chart-sm{height:130px;}
      .chart-md{height:170px;}
    }
  </style>
</head>
<body>

<!-- ── Navbar ── -->
<nav class="navbar navbar-expand-lg navbar-dark">
  <div class="container">
    <a class="navbar-brand fw-bold" href="../dashboard.php"><i class="bi bi-building me-1"></i>BAYAWAN HOTEL ADMIN</a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav"><span class="navbar-toggler-icon"></span></button>
    <div class="collapse navbar-collapse" id="navbarNav">
      <div class="navbar-nav ms-auto">
        <div class="nav-item position-relative me-2">
          <a class="nav-link" href="notifications.php"><i class="bi bi-bell"></i>
            <?php if($notificationCount>0):?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.6rem;" id="notificationBadge"><?=$notificationCount?></span><?php else:?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:.6rem;display:none;" id="notificationBadge">0</span><?php endif;?>
          </a>
        </div>
        <a class="nav-link active" href="index.php"><i class="bi bi-speedometer2 me-1"></i>Dashboard</a>
        <div class="nav-item dropdown">
          <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"><i class="bi bi-grid-3x3-gap-fill me-1"></i>Management</a>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item" href="messages.php"><i class="bi bi-envelope me-2"></i>Messages <?php if($unreadCount>0):?><span class="badge bg-danger float-end"><?=$unreadCount?></span><?php endif;?></a></li>
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="rooms.php"><i class="bi bi-door-open me-2"></i>Rooms</a></li>
            <li><a class="dropdown-item" href="bookings.php"><i class="bi bi-calendar-check me-2"></i>Bookings</a></li>
            <li><a class="dropdown-item" href="food-orders.php"><i class="bi bi-egg-fried me-2"></i>Food Orders</a></li>
            <li><a class="dropdown-item" href="payments.php"><i class="bi bi-cash-stack me-2"></i>Payments</a></li>
            <li><a class="dropdown-item" href="reviews.php"><i class="bi bi-star me-2"></i>Reviews <?php if($pendingReviews>0):?><span class="badge bg-warning float-end"><?=$pendingReviews?></span><?php endif;?></a></li>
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

<!-- ── Hero ── -->
<section class="hero">
  <div class="hero-content">
    <div class="hero-badge"><i class="bi bi-shield-lock me-2"></i><?=$greeting?>, Admin <?=htmlspecialchars(explode(' ',$admin['full_name'])[0])?>!</div>
    <h1 class="fw-bold">Bayawan Mini Hotel — Admin Dashboard</h1>
    <p class="lead opacity-75"><?=date('l, F j, Y')?> &nbsp;·&nbsp; <?=$occupancyRate?>% occupancy &nbsp;·&nbsp; <?=$totalPending?> pending actions</p>
  </div>
</section>

<div class="container mt-3 pb-5">

  <!-- ── Quick nav ── -->
  <div class="quick-nav" id="quickNav">
    <a href="#today-summary"     class="quick-nav-item"><i class="bi bi-calendar-day"></i> Today</a>
    <a href="#stats"             class="quick-nav-item"><i class="bi bi-graph-up"></i> Stats</a>
    <a href="#mini-stats"        class="quick-nav-item"><i class="bi bi-grid-1x2"></i> KPIs</a>
    <a href="#quick-actions"     class="quick-nav-item"><i class="bi bi-lightning-charge"></i> Actions</a>
    <a href="#room-grid-section" class="quick-nav-item"><i class="bi bi-grid-3x3"></i> Rooms</a>
    <a href="#pending-requests"  class="quick-nav-item"><i class="bi bi-clock-history"></i> Requests
      <?php if($pendingExtensions+$pendingRoomChanges>0):?><span class="badge bg-warning ms-1" style="font-size:.65rem;padding:.2rem .5rem;"><?=$pendingExtensions+$pendingRoomChanges?></span><?php endif;?>
    </a>
    <a href="#management-tools"  class="quick-nav-item"><i class="bi bi-grid-3x3-gap-fill"></i> Manage</a>
    <a href="#analytics-dashboard" class="quick-nav-item"><i class="bi bi-bar-chart"></i> Analytics</a>
    <a href="#activity-section"  class="quick-nav-item"><i class="bi bi-activity"></i> Activity</a>
    <a href="#system-overview"   class="quick-nav-item"><i class="bi bi-pie-chart"></i> Overview</a>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       TODAY SUMMARY
  ═════════════════════════════════════════════════════════════ -->
  <div id="today-summary" class="row g-3 mb-4">
    <div class="col-md-4">
      <div class="summary-card h-100">
        <h6 class="text-white mb-2" style="font-size:.82rem;"><i class="bi bi-box-arrow-in-right me-2"></i>Check-ins Today (<?=count($todayCheckins)?>)</h6>
        <?php if(empty($todayCheckins)): ?><p class="text-white-50 small mb-0">None scheduled.</p>
        <?php else: foreach($todayCheckins as $c): ?>
          <div class="summary-item"><span><i class="bi bi-person me-1"></i><?=htmlspecialchars($c['full_name'])?></span><span class="badge bg-info">Rm <?=$c['room_number']?></span></div>
        <?php endforeach; endif; ?>
      </div>
    </div>
    <div class="col-md-4">
      <div class="summary-card h-100">
        <h6 class="text-white mb-2" style="font-size:.82rem;"><i class="bi bi-box-arrow-right me-2"></i>Check-outs Today (<?=count($todayCheckouts)?>)
          <?php if(count($overdueCheckouts)>0):?><span class="badge bg-danger ms-1"><?=count($overdueCheckouts)?> Overdue</span><?php endif;?>
        </h6>
        <?php if(empty($todayCheckouts) && empty($overdueCheckouts)): ?><p class="text-white-50 small mb-0">None scheduled.</p>
        <?php else:
          foreach($todayCheckouts as $c): ?>
            <div class="summary-item"><span><i class="bi bi-person me-1"></i><?=htmlspecialchars($c['full_name'])?></span><span class="badge bg-warning">Rm <?=$c['room_number']?></span></div>
          <?php endforeach;
          foreach($overdueCheckouts as $c): ?>
            <div class="summary-item"><span><i class="bi bi-exclamation-triangle-fill text-danger me-1"></i><?=htmlspecialchars($c['full_name'])?></span><span class="badge bg-danger">Rm <?=$c['room_number']?></span></div>
          <?php endforeach;
        endif; ?>
      </div>
    </div>
    <div class="col-md-4">
      <div class="summary-card h-100">
        <h6 class="text-white mb-2" style="font-size:.82rem;"><i class="bi bi-egg-fried me-2"></i>Food & Alerts Today</h6>
        <div class="summary-item"><span><i class="bi bi-bag-check me-1"></i>Food Orders</span><span class="badge bg-warning"><?=$todayFoodOrders?></span></div>
        <div class="summary-item"><span><i class="bi bi-cash me-1"></i>Food Revenue</span><span class="badge bg-success">₱<?=number_format($todayFoodRevenue,0)?></span></div>
        <div class="summary-item"><span><i class="bi bi-calendar-plus me-1"></i>Ext. Requests</span><span class="badge <?=$pendingExtensions>0?'bg-danger':'bg-success'?>"><?=$pendingExtensions?></span></div>
        <div class="summary-item"><span><i class="bi bi-arrow-left-right me-1"></i>Room Changes</span><span class="badge <?=$pendingRoomChanges>0?'bg-danger':'bg-success'?>"><?=$pendingRoomChanges?></span></div>
      </div>
    </div>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       MAIN STAT CARDS (4 col)
  ═════════════════════════════════════════════════════════════ -->
  <div id="stats" class="row g-3 mb-4">
    <div class="col-md-3 col-6">
      <div class="stat-card">
        <span class="stat-icon"><i class="bi bi-door-open"></i></span>
        <div class="stat-value"><?=$totalRooms?></div>
        <div class="stat-label">Total Rooms</div>
        <!-- status bar -->
        <div class="status-bar mt-2 mb-1">
          <?php if($totalRooms>0): $ap=round($availableRooms/$totalRooms*100); $op=round($occupiedRooms/$totalRooms*100); $bp=round($bookedRooms/$totalRooms*100); $cp=round($cleaningRooms/$totalRooms*100); $mp=round($maintenanceRooms/$totalRooms*100); ?>
          <div class="status-bar-seg" style="width:<?=$ap?>%;background:#27ae60;" title="Available"></div>
          <div class="status-bar-seg" style="width:<?=$op?>%;background:#e74c3c;" title="Occupied"></div>
          <div class="status-bar-seg" style="width:<?=$bp?>%;background:#3498db;" title="Booked"></div>
          <div class="status-bar-seg" style="width:<?=$cp?>%;background:#f39c12;" title="Cleaning"></div>
          <div class="status-bar-seg" style="width:<?=$mp?>%;background:#95a5a6;" title="Maintenance"></div>
          <?php endif;?>
        </div>
        <small><?=$availableRooms?> avail · <?=$occupiedRooms?> occ · <?=$maintenanceRooms?> maint</small>
      </div>
    </div>
    <div class="col-md-3 col-6">
      <div class="stat-card">
        <span class="stat-icon"><i class="bi bi-calendar-check"></i></span>
        <div class="stat-value"><?=$todayBookings?></div>
        <div class="stat-label">Today's Bookings</div>
        <div class="progress mt-2 mb-1"><div class="progress-bar bg-primary" style="width:<?=min(100,$pendingBookings*5)?>%"></div></div>
        <small><?=$pendingBookings?> pending · <?=$confirmedBookings?> confirmed</small>
      </div>
    </div>
    <div class="col-md-3 col-6">
      <div class="stat-card">
        <span class="stat-icon"><i class="bi bi-cash-stack"></i></span>
        <div class="stat-value" style="font-size:1.5rem;">₱<?=number_format($monthRevenue,0)?></div>
        <div class="stat-label">This Month Revenue</div>
        <div class="progress mt-2 mb-1"><div class="progress-bar <?=$revenueGrowth>=0?'bg-success':'bg-danger'?>" style="width:<?=min(100,abs($revenueGrowth)*2)?>%"></div></div>
        <small class="<?=$revenueGrowth>=0?'text-success':'text-danger'?>"><i class="bi bi-arrow-<?=$revenueGrowth>=0?'up':'down'?>"></i> <?=abs($revenueGrowth)?>% vs last month</small>
      </div>
    </div>
    <div class="col-md-3 col-6">
      <div class="stat-card">
        <span class="stat-icon"><i class="bi bi-star-fill"></i></span>
        <div class="stat-value"><?=$avgRating?></div>
        <div class="stat-label">Avg Guest Rating</div>
        <div class="d-flex justify-content-center mt-1 mb-1">
          <?php for($s=1;$s<=5;$s++): ?><i class="bi bi-star<?=$s<=$avgRating?'-fill':($s-0.5<=$avgRating?'-half':'')?>  text-warning" style="font-size:.8rem;"></i><?php endfor;?>
        </div>
        <small><?=$pendingReviews?> pending approval</small>
      </div>
    </div>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       MINI KPI ROW (6 col)
  ═════════════════════════════════════════════════════════════ -->
  <div id="mini-stats" class="row g-2 mb-4">
    <div class="col-md-2 col-4"><div class="mini-stat"><div class="ms-val"><?=$occupancyRate?>%</div><div class="ms-lbl">Occupancy</div></div></div>
    <div class="col-md-2 col-4"><div class="mini-stat success"><div class="ms-val"><?=$checkedInCount?></div><div class="ms-lbl">Checked In</div></div></div>
    <div class="col-md-2 col-4"><div class="mini-stat warning"><div class="ms-val"><?=$pendingFoodOrders?></div><div class="ms-lbl">Food Pending</div></div></div>
    <div class="col-md-2 col-4"><div class="mini-stat info"><div class="ms-val"><?=$totalUsers?></div><div class="ms-lbl">Guests</div></div></div>
    <div class="col-md-2 col-4"><div class="mini-stat danger"><div class="ms-val"><?=$pendingPayments?></div><div class="ms-lbl">Unpaid</div></div></div>
    <div class="col-md-2 col-4"><div class="mini-stat purple"><div class="ms-val"><?=$newUsersToday?></div><div class="ms-lbl">New Today</div></div></div>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       QUICK ACTIONS
  ═════════════════════════════════════════════════════════════ -->
  <h6 id="quick-actions" class="text-white mb-3 mt-2"><i class="bi bi-lightning-charge-fill me-2"></i>Quick Actions</h6>
  <div class="row g-3 mb-4">
    <div class="col-md-2 col-4"><a href="rooms.php?action=add" class="quick-action-btn"><i class="bi bi-plus-circle"></i><h6>Add Room</h6><small>New listing</small></a></div>
    <div class="col-md-2 col-4"><a href="bookings.php?filter=pending" class="quick-action-btn"><i class="bi bi-clock-history"></i><h6>Pending</h6><small><?=$pendingBookings?> bookings</small></a></div>
    <div class="col-md-2 col-4"><a href="reviews.php?filter=pending" class="quick-action-btn"><i class="bi bi-star"></i><h6>Reviews</h6><small><?=$pendingReviews?> pending</small></a></div>
    <div class="col-md-2 col-4"><a href="payments.php?filter=pending" class="quick-action-btn"><i class="bi bi-cash"></i><h6>Payments</h6><small><?=$pendingPayments?> unpaid</small></a></div>
    <div class="col-md-2 col-4"><a href="bookings.php#extensions-table" class="quick-action-btn"><i class="bi bi-calendar-plus"></i><h6>Extensions</h6><small><?=$pendingExtensions?> pending</small></a></div>
    <div class="col-md-2 col-4"><a href="bookings.php#room-changes-table" class="quick-action-btn"><i class="bi bi-arrow-left-right"></i><h6>Rm Changes</h6><small><?=$pendingRoomChanges?> pending</small></a></div>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       ROOM STATUS GRID
  ═════════════════════════════════════════════════════════════ -->
  <div id="room-grid-section" class="row g-3 mb-4">
    <div class="col-12">
      <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h6><i class="bi bi-grid-3x3 me-2"></i>Live Room Status Grid</h6>
          <div class="d-flex gap-2 flex-wrap">
            <span style="font-size:.72rem;" class="badge" style="background:rgba(39,174,96,.15);color:#27ae60;border:1px solid rgba(39,174,96,.3);">● Available <?=$availableRooms?></span>
            <span class="badge" style="background:rgba(231,76,60,.15);color:#e74c3c;border:1px solid rgba(231,76,60,.3);font-size:.72rem;">● Occupied <?=$occupiedRooms?></span>
            <span class="badge" style="background:rgba(52,152,219,.15);color:#3498db;border:1px solid rgba(52,152,219,.3);font-size:.72rem;">● Booked <?=$bookedRooms?></span>
            <span class="badge" style="background:rgba(243,156,18,.15);color:#c8880a;border:1px solid rgba(243,156,18,.3);font-size:.72rem;">● Cleaning <?=$cleaningRooms?></span>
            <span class="badge" style="background:rgba(149,165,166,.15);color:#7f8c8d;border:1px solid rgba(149,165,166,.3);font-size:.72rem;">● Maint <?=$maintenanceRooms?></span>
          </div>
        </div>
        <div class="card-body">
          <?php
          $floors = [];
          foreach($roomGrid as $rm) { $floors[$rm['floor']][] = $rm; }
          ksort($floors);
          foreach($floors as $floor => $rms):
          ?>
          <div class="room-floor-label">Floor <?=$floor?></div>
          <div class="room-grid mb-2">
            <?php foreach($rms as $rm):
              $st = $rm['status']; ?>
            <div class="room-cell <?=$st?>" title="<?=htmlspecialchars($rm['room_number'])?> · <?=ucfirst($rm['room_type'])?><?=$rm['full_name']?' · '.$rm['full_name']:''?><?=$rm['check_out']?' · Out: '.date('M d',strtotime($rm['check_out'])):''?>">
              <span class="rnum"><?=htmlspecialchars($rm['room_number'])?></span>
              <span class="rtype"><?=ucfirst(str_replace(['_',' apartelle',' room'],['','',''],$rm['room_type']))?></span>
            </div>
            <?php endforeach;?>
          </div>
          <?php endforeach;?>
        </div>
      </div>
    </div>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       PENDING REQUESTS (Extensions + Room Changes)
  ═════════════════════════════════════════════════════════════ -->
  <?php if(!empty($pendingExtList) || !empty($pendingRCList)): ?>
  <div id="pending-requests" class="row g-3 mb-4">
    <?php if(!empty($pendingExtList)): ?>
    <div class="col-md-6">
      <div class="card h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h6><i class="bi bi-calendar-plus me-2"></i>Pending Extensions</h6>
          <a href="bookings.php#extensions-table" class="btn btn-sm btn-outline-light">View All</a>
        </div>
        <div class="card-body">
          <?php foreach($pendingExtList as $e): ?>
          <div class="request-item">
            <div class="d-flex justify-content-between align-items-start">
              <div>
                <div class="fw-bold" style="font-size:.82rem;"><?=htmlspecialchars($e['full_name'])?></div>
                <small class="text-muted">Room <?=$e['room_number']?> &nbsp;·&nbsp; +<?=$e['days_extended']?> nights &nbsp;·&nbsp; ₱<?=number_format($e['additional_cost'],0)?></small>
              </div>
              <a href="bookings.php#extensions-table" class="btn btn-sm btn-warning" style="font-size:.7rem;border-radius:50px;color:#000;">Review</a>
            </div>
          </div>
          <?php endforeach;?>
        </div>
      </div>
    </div>
    <?php endif;?>
    <?php if(!empty($pendingRCList)): ?>
    <div class="col-md-6">
      <div class="card h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h6><i class="bi bi-arrow-left-right me-2"></i>Pending Room Changes</h6>
          <a href="bookings.php#room-changes-table" class="btn btn-sm btn-outline-light">View All</a>
        </div>
        <div class="card-body">
          <?php foreach($pendingRCList as $rc): ?>
          <div class="request-item change">
            <div class="d-flex justify-content-between align-items-start">
              <div>
                <div class="fw-bold" style="font-size:.82rem;"><?=htmlspecialchars($rc['full_name'])?></div>
                <small class="text-muted">Room <strong><?=$rc['cur_room']?></strong> → <strong><?=$rc['req_room']?></strong></small>
                <?php if($rc['reason']):?><br><small class="text-muted"><?=htmlspecialchars(mb_strimwidth($rc['reason'],0,45,'…'))?></small><?php endif;?>
              </div>
              <a href="bookings.php#room-changes-table" class="btn btn-sm btn-info text-white" style="font-size:.7rem;border-radius:50px;">Review</a>
            </div>
          </div>
          <?php endforeach;?>
        </div>
      </div>
    </div>
    <?php endif;?>
  </div>
  <?php endif;?>

  <!-- ══════════════════════════════════════════════════════════
       MANAGEMENT TOOLS + RECENT BOOKINGS/REVIEWS
  ═════════════════════════════════════════════════════════════ -->
  <div id="management-tools" class="row g-3 mb-4">
    <div class="col-md-4">
      <div class="card h-100">
        <div class="card-header"><h6><i class="bi bi-grid-3x3-gap-fill me-2"></i>Management Tools</h6></div>
        <div class="card-body p-2">
          <div class="list-group list-group-flush">
            <a href="rooms.php"      class="list-group-item d-flex justify-content-between align-items-center py-2"><span><i class="bi bi-door-open text-primary me-2"></i><small class="fw-bold">Rooms</small></span><span class="badge badge-stat badge-rooms"><?=$totalRooms?></span></a>
            <a href="bookings.php"   class="list-group-item d-flex justify-content-between align-items-center py-2"><span><i class="bi bi-calendar-check text-success me-2"></i><small class="fw-bold">Bookings</small></span><span class="badge badge-stat badge-bookings"><?=$pendingBookings?> Pend</span></a>
            <a href="food-orders.php"class="list-group-item d-flex justify-content-between align-items-center py-2"><span><i class="bi bi-egg-fried text-warning me-2"></i><small class="fw-bold">Food Orders</small></span><span class="badge badge-stat badge-warning"><?=$pendingFoodOrders?> Pend</span></a>
            <a href="payments.php"   class="list-group-item d-flex justify-content-between align-items-center py-2"><span><i class="bi bi-cash-stack text-info me-2"></i><small class="fw-bold">Payments</small></span><span class="badge badge-stat badge-payments">₱<?=number_format($totalRevenue,0)?></span></a>
            <a href="users.php"      class="list-group-item d-flex justify-content-between align-items-center py-2"><span><i class="bi bi-people text-secondary me-2"></i><small class="fw-bold">Users</small></span><span class="badge badge-stat badge-users"><?=$totalUsers?></span></a>
            <a href="reviews.php"    class="list-group-item d-flex justify-content-between align-items-center py-2"><span><i class="bi bi-star text-warning me-2"></i><small class="fw-bold">Reviews</small></span><span class="badge badge-stat badge-reviews"><?=$pendingReviews?> Pend</span></a>
            <a href="reports.php"    class="list-group-item d-flex justify-content-between align-items-center py-2"><span><i class="bi bi-graph-up text-primary me-2"></i><small class="fw-bold">Reports</small></span><span class="badge badge-stat badge-rooms">View</span></a>
          </div>
        </div>
      </div>
    </div>
    <div class="col-md-4">
      <div class="card h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h6><i class="bi bi-clock-history me-2"></i>Recent Bookings</h6>
          <a href="bookings.php" class="btn btn-sm btn-outline-light">All</a>
        </div>
        <div class="card-body p-0">
          <table class="table table-compact table-hover mb-0">
            <thead><tr><th>#</th><th>Guest</th><th>Rm</th><th>In</th><th>Status</th></tr></thead>
            <tbody>
              <?php foreach($recentBookings as $b): $sc=$b['status']==='confirmed'?'success':($b['status']==='pending'?'warning':($b['status']==='cancelled'?'danger':($b['status']==='checked_in'?'info':'secondary'))); ?>
              <tr>
                <td class="fw-bold">#<?=$b['id']?></td>
                <td><?=htmlspecialchars(mb_strimwidth($b['full_name']??'N/A',0,12,'…'))?></td>
                <td><span class="badge bg-secondary" style="font-size:.65rem;"><?=htmlspecialchars($b['room_number']??'—')?></span></td>
                <td><?=date('M d',strtotime($b['check_in']))?></td>
                <td><span class="badge bg-<?=$sc?>"><?=ucfirst($b['status'])?></span></td>
              </tr>
              <?php endforeach;?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
    <div class="col-md-4">
      <div class="card h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h6><i class="bi bi-star me-2"></i>Pending Reviews</h6>
          <a href="reviews.php?filter=pending" class="btn btn-sm btn-outline-light">All</a>
        </div>
        <div class="card-body p-0">
          <?php if(empty($recentReviews)): ?>
            <div class="text-center py-4 text-muted"><i class="bi bi-star fs-3 d-block mb-2"></i><small>No pending reviews</small></div>
          <?php else: ?>
          <table class="table table-compact table-hover mb-0">
            <thead><tr><th>Guest</th><th>Rm</th><th>Rating</th><th>Date</th></tr></thead>
            <tbody>
              <?php foreach($recentReviews as $rv): ?>
              <tr>
                <td><?=htmlspecialchars(mb_strimwidth($rv['full_name']??'',0,12,'…'))?></td>
                <td><span class="badge bg-secondary" style="font-size:.65rem;"><?=$rv['room_number']?></span></td>
                <td>
                  <?php for($i=1;$i<=5;$i++): ?><i class="bi bi-star<?=$i<=$rv['rating']?'-fill':''?> text-warning" style="font-size:.65rem;"></i><?php endfor;?>
                </td>
                <td><?=date('M d',strtotime($rv['created_at']))?></td>
              </tr>
              <?php endforeach;?>
            </tbody>
          </table>
          <?php endif;?>
        </div>
        <!-- Top guests panel below if space -->
        <?php if(!empty($topGuestsS)): ?>
        <div class="card-header mt-1" style="border-top:1px solid rgba(0,0,0,.08);background:transparent;padding:.7rem 1rem;border-bottom:none;">
          <h6 class="text-dark m-0" style="font-size:.8rem;"><i class="bi bi-person-badge me-2 text-primary"></i>Top Guests</h6>
        </div>
        <div class="card-body pt-0">
          <?php foreach(array_slice($topGuestsS,0,3) as $g): ?>
          <div class="d-flex justify-content-between align-items-center mb-1" style="font-size:.78rem;">
            <span class="text-truncate me-2"><?=htmlspecialchars(mb_strimwidth($g['full_name'],0,18,'…'))?></span>
            <span class="badge bg-primary"><?=$g['booking_count']?> stays</span>
          </div>
          <?php endforeach;?>
        </div>
        <?php endif;?>
      </div>
    </div>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       SYSTEM OVERVIEW
  ═════════════════════════════════════════════════════════════ -->
  <div id="system-overview" class="row g-3 mb-4">
    <div class="col-12">
      <div class="card">
        <div class="card-header"><h6><i class="bi bi-pie-chart-fill me-2"></i>System Overview</h6></div>
        <div class="card-body">
          <div class="row g-3">
            <div class="col-md-3 col-6"><div class="overview-cell"><div class="overview-num text-primary"><?=$availableRooms?></div><div class="overview-lbl">Available</div><div class="progress mt-1"><div class="progress-bar bg-primary" style="width:<?=$totalRooms>0?round($availableRooms/$totalRooms*100):0?>%"></div></div></div></div>
            <div class="col-md-3 col-6"><div class="overview-cell"><div class="overview-num text-success"><?=$occupiedRooms?></div><div class="overview-lbl">Occupied</div><div class="progress mt-1"><div class="progress-bar bg-success" style="width:<?=$totalRooms>0?round($occupiedRooms/$totalRooms*100):0?>%"></div></div></div></div>
            <div class="col-md-3 col-6"><div class="overview-cell"><div class="overview-num text-warning"><?=$totalPending?></div><div class="overview-lbl">Total Pending</div><div class="progress mt-1"><div class="progress-bar bg-warning" style="width:<?=min(100,$totalPending*3)?>%"></div></div></div></div>
            <div class="col-md-3 col-6"><div class="overview-cell"><div class="overview-num text-info"><?=date('M Y')?></div><div class="overview-lbl">Current Month</div><div class="text-muted" style="font-size:.75rem;"><?=date('l, F jS')?></div></div></div>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       ANALYTICS DASHBOARD — all compact charts
  ═════════════════════════════════════════════════════════════ -->
  <div id="analytics-dashboard" class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
      <h6><i class="bi bi-bar-chart-steps me-2"></i>Analytics Dashboard</h6>
      <button class="btn btn-sm btn-outline-light" onclick="location.reload()"><i class="bi bi-arrow-repeat me-1"></i>Refresh</button>
    </div>
    <div class="card-body">

      <!-- KPI row -->
      <div class="row g-2 mb-3">
        <div class="col-md-3 col-6"><div class="kpi-card"><div class="kpi-value">₱<?=number_format(array_sum($monthlyRevenueData),0)?></div><div class="kpi-label">6-Month Revenue</div><div class="kpi-trend up"><i class="bi bi-arrow-up"></i> <?=$revenueGrowth>0?'+'.$revenueGrowth:'Flat'?>%</div></div></div>
        <div class="col-md-3 col-6"><div class="kpi-card"><div class="kpi-value"><?=$occupancyRate?>%</div><div class="kpi-label">Occupancy Rate</div><div class="kpi-trend up"><i class="bi bi-house-check"></i> <?=$occupiedRooms?>/<?=$totalRooms?> rooms</div></div></div>
        <div class="col-md-3 col-6"><div class="kpi-card"><div class="kpi-value"><?=$totalBookings30?></div><div class="kpi-label">Bookings (30d)</div><div class="kpi-trend warn"><i class="bi bi-clock"></i> <?=$pendingBookings?> pending</div></div></div>
        <div class="col-md-3 col-6"><div class="kpi-card"><div class="kpi-value"><?=$avgRating?> ★</div><div class="kpi-label">Avg Rating</div><div class="kpi-trend up"><i class="bi bi-shield-check"></i> <?=$pendingReviews?> to approve</div></div></div>
      </div>

      <!-- Row 1: Revenue trend + Room status donut + Occupancy 7d -->
      <div class="row g-3 mb-3">
        <div class="col-md-5">
          <div class="chart-card">
            <div class="chart-card-header"><h6><i class="bi bi-graph-up text-primary me-1"></i>Revenue (6 Months)</h6><span class="badge">₱<?=number_format(array_sum($monthlyRevenueData),0)?></span></div>
            <div class="chart-md"><canvas id="revenueLineChart"></canvas></div>
          </div>
        </div>
        <div class="col-md-3">
          <div class="chart-card">
            <div class="chart-card-header"><h6><i class="bi bi-pie-chart me-1 text-success"></i>Room Status</h6></div>
            <div class="chart-sm"><canvas id="roomStatusChart"></canvas></div>
            <div class="mt-2">
              <?php $rc=['#27ae60','#e74c3c','#3498db','#f39c12','#95a5a6']; $ri=0; foreach(['Available'=>$availableRooms,'Occupied'=>$occupiedRooms,'Booked'=>$bookedRooms,'Cleaning'=>$cleaningRooms,'Maint.'=>$maintenanceRooms] as $lbl=>$val): if($val>0): ?>
              <div class="leg"><span class="leg-dot" style="background:<?=$rc[$ri]?>"></span><span class="leg-lbl"><?=$lbl?></span><span class="leg-val"><?=$val?></span></div>
              <?php endif; $ri++; endforeach;?>
            </div>
          </div>
        </div>
        <div class="col-md-4">
          <div class="chart-card">
            <div class="chart-card-header"><h6><i class="bi bi-activity me-1 text-info"></i>Occupancy % (7d)</h6></div>
            <div class="chart-md"><canvas id="occupancyChart"></canvas></div>
          </div>
        </div>
      </div>

      <!-- Row 2: Daily revenue 14d + Booking status pie + Weekly bookings -->
      <div class="row g-3 mb-3">
        <div class="col-md-4">
          <div class="chart-card">
            <div class="chart-card-header"><h6><i class="bi bi-cash me-1 text-success"></i>Daily Revenue (14d)</h6></div>
            <div class="chart-md"><canvas id="dailyRevenueChart"></canvas></div>
          </div>
        </div>
        <div class="col-md-3">
          <div class="chart-card">
            <div class="chart-card-header"><h6><i class="bi bi-pie-chart me-1 text-warning"></i>Booking Status (30d)</h6></div>
            <div class="chart-sm"><canvas id="bookingStatusChart"></canvas></div>
            <div class="mt-2">
              <?php $bc=['#27ae60','#f39c12','#3498db','#95a5a6','#e74c3c','#2c3e50']; $bi=0; foreach($bookingStatusData as $d): ?>
              <div class="leg"><span class="leg-dot" style="background:<?=$bc[$bi%6]?>"></span><span class="leg-lbl"><?=ucfirst(str_replace('_',' ',$d['status']))?></span><span class="leg-val"><?=$d['cnt']?></span></div>
              <?php $bi++; endforeach;?>
            </div>
          </div>
        </div>
        <div class="col-md-5">
          <div class="chart-card">
            <div class="chart-card-header"><h6><i class="bi bi-bar-chart-stacked me-1 text-info"></i>Weekly Bookings</h6>
              <div class="d-flex gap-2">
                <span style="font-size:.68rem;display:flex;align-items:center;gap:3px;"><span style="width:8px;height:8px;background:#27ae60;border-radius:2px;display:inline-block;"></span>Confirmed</span>
                <span style="font-size:.68rem;display:flex;align-items:center;gap:3px;"><span style="width:8px;height:8px;background:#f39c12;border-radius:2px;display:inline-block;"></span>Pending</span>
                <span style="font-size:.68rem;display:flex;align-items:center;gap:3px;"><span style="width:8px;height:8px;background:#3498db;border-radius:2px;display:inline-block;"></span>In</span>
              </div>
            </div>
            <div class="chart-md"><canvas id="bookingsStackedChart"></canvas></div>
          </div>
        </div>
      </div>

      <!-- Row 3: Revenue by room type + Food orders + Guest rating trend -->
      <div class="row g-3 mb-3">
        <div class="col-md-4">
          <div class="chart-card">
            <div class="chart-card-header"><h6><i class="bi bi-pie-chart me-1 text-primary"></i>Revenue by Room Type</h6></div>
            <div class="chart-sm"><canvas id="revenueDonutChart"></canvas></div>
            <div class="mt-2">
              <?php $colors=['#e67e22','#27ae60','#3498db','#f39c12','#9b59b6','#e74c3c']; $ci=0;
              foreach($revenueByRoomTypeData as $d): if((float)$d['total_revenue']>0): ?>
              <div class="leg"><span class="leg-dot" style="background:<?=$colors[$ci%6]?>"></span><span class="leg-lbl"><?=ucfirst(str_replace('_',' ',$d['room_type']))?></span><span class="leg-val">₱<?=number_format($d['total_revenue'],0)?></span></div>
              <?php endif; $ci++; endforeach;?>
            </div>
          </div>
        </div>
        <div class="col-md-4">
          <div class="chart-card">
            <div class="chart-card-header"><h6><i class="bi bi-egg-fried me-1 text-warning"></i>Food Orders (7d)</h6></div>
            <div class="chart-md">
              <?php if(!empty($foodDays)): ?><canvas id="foodOrdersChart"></canvas>
              <?php else: ?><div class="text-center py-5 text-muted"><i class="bi bi-egg-fried fs-3 d-block mb-2"></i><small>No food data yet</small></div><?php endif;?>
            </div>
          </div>
        </div>
        <div class="col-md-4">
          <div class="chart-card">
            <div class="chart-card-header"><h6><i class="bi bi-star-fill me-1 text-warning"></i>Guest Satisfaction Trend</h6></div>
            <div class="chart-md">
              <?php if(!empty($gsMonths)): ?><canvas id="ratingTrendChart"></canvas>
              <?php else: ?><div class="text-center py-5 text-muted"><i class="bi bi-star fs-3 d-block mb-2"></i><small>No rating data yet</small></div><?php endif;?>
            </div>
          </div>
        </div>
      </div>

      <!-- Row 4: Peak times + Lead times + Booking funnel -->
      <div class="row g-3 mb-3">
        <div class="col-md-4">
          <div class="chart-card">
            <div class="chart-card-header"><h6><i class="bi bi-bar-chart me-1 text-warning"></i>Peak Booking Times (30d)</h6></div>
            <div class="chart-md"><canvas id="checkinsHistogram"></canvas></div>
          </div>
        </div>
        <div class="col-md-4">
          <div class="chart-card">
            <div class="chart-card-header"><h6><i class="bi bi-clock-history me-1 text-info"></i>Booking Lead Times</h6></div>
            <div class="chart-sm"><canvas id="leadTimesChart"></canvas></div>
            <div class="mt-2">
              <?php $ltc=['#e67e22','#3498db','#27ae60','#f39c12','#9b59b6']; $li=0;
              foreach($leadTimesData as $d): ?>
              <div class="leg"><span class="leg-dot" style="background:<?=$ltc[$li%5]?>"></span><span class="leg-lbl"><?=$d['lead_time']?></span><span class="leg-val"><?=$d['cnt']?></span></div>
              <?php $li++; endforeach;?>
            </div>
          </div>
        </div>
        <div class="col-md-4">
          <div class="chart-card">
            <div class="chart-card-header"><h6><i class="bi bi-funnel me-1 text-danger"></i>Booking Funnel (30d)</h6></div>
            <div class="chart-md"><canvas id="bookingFunnelChart"></canvas></div>
          </div>
        </div>
      </div>

      <!-- Row 5: Payment method breakdown + Food category + Guest demographics -->
      <div class="row g-3">
        <div class="col-md-4">
          <div class="chart-card">
            <div class="chart-card-header"><h6><i class="bi bi-credit-card me-1 text-success"></i>Payment Methods</h6></div>
            <div class="chart-sm"><canvas id="paymentMethodChart"></canvas></div>
            <div class="mt-2">
              <?php $pmc=['#27ae60','#3498db','#9b59b6','#e67e22','#e74c3c']; $pmi=0;
              foreach($payBreakS as $p): ?>
              <div class="leg"><span class="leg-dot" style="background:<?=$pmc[$pmi%5]?>"></span><span class="leg-lbl"><?=ucfirst($p['payment_method'])?></span><span class="leg-val">₱<?=number_format($p['total'],0)?></span></div>
              <?php $pmi++; endforeach;?>
            </div>
          </div>
        </div>
        <div class="col-md-4">
          <div class="chart-card">
            <div class="chart-card-header"><h6><i class="bi bi-list-ul me-1 text-warning"></i>Food Category Orders</h6></div>
            <div class="chart-sm"><canvas id="foodCategoryChart"></canvas></div>
            <div class="mt-2">
              <?php $fcc=['#e67e22','#27ae60','#3498db','#f39c12','#9b59b6']; $fci=0;
              foreach($foodCatS as $f): ?>
              <div class="leg"><span class="leg-dot" style="background:<?=$fcc[$fci%5]?>"></span><span class="leg-lbl"><?=ucfirst($f['category'])?></span><span class="leg-val"><?=$f['orders']?></span></div>
              <?php $fci++; endforeach;?>
            </div>
          </div>
        </div>
        <div class="col-md-4">
          <div class="chart-card">
            <div class="chart-card-header"><h6><i class="bi bi-people me-1 text-secondary"></i>Guest Account Age Groups</h6></div>
            <div class="chart-md">
              <?php
              $agS=$pdo->prepare("SELECT CASE WHEN TIMESTAMPDIFF(YEAR,created_at,CURDATE())<1 THEN '< 1yr' WHEN TIMESTAMPDIFF(YEAR,created_at,CURDATE()) BETWEEN 1 AND 2 THEN '1-2yr' WHEN TIMESTAMPDIFF(YEAR,created_at,CURDATE()) BETWEEN 2 AND 3 THEN '2-3yr' ELSE '3+yr' END as grp,COUNT(*) as cnt FROM users WHERE role='guest' GROUP BY grp");
              $agS->execute(); $agData=$agS->fetchAll();
              $agLabels=array_column($agData,'grp'); $agCounts=array_map(fn($r)=>(int)$r['cnt'],$agData);
              ?>
              <canvas id="guestAgeChart"></canvas>
            </div>
          </div>
        </div>
      </div>

    </div>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       ACTIVITY FEED
  ═════════════════════════════════════════════════════════════ -->
  <div id="activity-section" class="row g-3 mb-4">
    <div class="col-md-8">
      <div class="card h-100">
        <div class="card-header d-flex justify-content-between align-items-center">
          <h6><i class="bi bi-activity me-2"></i>Recent Activity Feed</h6>
          <a href="notifications.php" class="btn btn-sm btn-outline-light">All Notifications</a>
        </div>
        <div class="card-body">
          <?php if(empty($activityFeed)): ?>
            <div class="text-center py-3 text-muted"><i class="bi bi-bell-slash fs-3 d-block mb-2"></i><small>No recent activity</small></div>
          <?php else: foreach($activityFeed as $a): $atype=$a['type']??'system'; ?>
          <div class="activity-item">
            <div class="activity-dot <?=$atype?>">
              <i class="bi bi-<?=$atype==='booking'?'calendar-check':($atype==='payment'?'cash-stack':($atype==='food'?'egg-fried':($atype==='review'?'star':($atype==='check_in'?'box-arrow-in-right':($atype==='check_out'?'box-arrow-right':'bell')))))?>"></i>
            </div>
            <div class="activity-content">
              <div class="activity-title"><?=htmlspecialchars($a['title'])?> — <?=htmlspecialchars(mb_strimwidth($a['message'],0,60,'…'))?></div>
              <div class="activity-time"><i class="bi bi-clock me-1"></i><?=timeAgo($a['created_at'])?> <?=$a['is_read']?'':'· <span class="badge bg-primary" style="font-size:.6rem;padding:.15rem .5rem;">New</span>'?></div>
            </div>
            <?php if($a['link']): ?><a href="../<?=$a['link']?>" class="btn btn-sm btn-outline-primary" style="flex-shrink:0;font-size:.7rem;border-radius:50px;padding:.2rem .6rem;">Go</a><?php endif;?>
          </div>
          <?php endforeach; endif;?>
        </div>
      </div>
    </div>
    <div class="col-md-4">
      <div class="card h-100">
        <div class="card-header"><h6><i class="bi bi-trophy me-2"></i>Top Guests</h6></div>
        <div class="card-body p-0">
          <table class="table table-compact table-hover mb-0">
            <thead><tr><th>Guest</th><th>Stays</th><th>Spent</th></tr></thead>
            <tbody>
              <?php foreach($topGuestsS as $g): ?>
              <tr>
                <td><?=htmlspecialchars(mb_strimwidth($g['full_name'],0,14,'…'))?></td>
                <td><span class="badge bg-primary"><?=$g['booking_count']?></span></td>
                <td class="text-success fw-bold" style="font-size:.75rem;">₱<?=number_format($g['total_spent'],0)?></td>
              </tr>
              <?php endforeach;?>
            </tbody>
          </table>
        </div>
        <!-- Payment method quick table -->
        <div class="card-header mt-0" style="border-top:1px solid rgba(0,0,0,.06);background:transparent;border-bottom:2px solid var(--primary);padding:.7rem 1rem;">
          <h6 class="text-dark m-0" style="font-size:.8rem;"><i class="bi bi-credit-card me-2 text-primary"></i>Payment Methods</h6>
        </div>
        <div class="card-body p-0">
          <table class="table table-compact table-hover mb-0">
            <thead><tr><th>Method</th><th>Count</th><th>Total</th></tr></thead>
            <tbody>
              <?php foreach($payBreakS as $p): ?>
              <tr>
                <td><?=ucfirst($p['payment_method'])?></td>
                <td><span class="badge bg-info"><?=$p['cnt']?></span></td>
                <td class="fw-bold text-success" style="font-size:.75rem;">₱<?=number_format($p['total'],0)?></td>
              </tr>
              <?php endforeach;?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>

  <!-- Back button -->
  <div class="text-center mt-4 mb-3">
    <a href="../dashboard.php" class="btn btn-outline-light px-5"><i class="bi bi-arrow-left me-2"></i>Back to Main Dashboard</a>
  </div>

  <div class="developer-credit">
    <i class="bi bi-code-slash me-1"></i> Developed with <i class="bi bi-heart-fill mx-1"></i>
    by <strong>Klyde M Castro</strong> · <?=date('Y')?> · <i class="bi bi-telephone-fill me-1"></i>0977 022 2489
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// ── Global chart defaults (compact/readable) ──────────────────────
Chart.defaults.font.family = "'Inter', sans-serif";
Chart.defaults.font.size   = 10;
Chart.defaults.color       = '#6c757d';

const chartOpts = (extra={}) => ({
    responsive:true, maintainAspectRatio:false,
    plugins:{ legend:{display:false}, tooltip:{callbacks:{}} },
    scales:{ y:{beginAtZero:true,grid:{color:'rgba(0,0,0,.04)'},ticks:{font:{size:9}}}, x:{grid:{display:false},ticks:{font:{size:9}}} },
    ...extra
});
const noScales = {scales:{y:{display:false},x:{display:false}}};
const phpNum = v => '₱' + Number(v).toLocaleString();

document.addEventListener('DOMContentLoaded', () => {

    // 1. Revenue line (6 months)
    new Chart('revenueLineChart', {type:'line', data:{
        labels:<?=json_encode($months)?>,
        datasets:[{label:'Revenue',data:<?=json_encode($monthlyRevenueData)?>,borderColor:'#e67e22',backgroundColor:'rgba(230,126,34,.08)',tension:.4,fill:true,pointBackgroundColor:'#e67e22',pointBorderColor:'#fff',pointBorderWidth:2,pointRadius:4}]
    }, options:{...chartOpts(),plugins:{legend:{display:false},tooltip:{callbacks:{label:c=>phpNum(c.raw)}}}}});

    // 2. Room status donut
    new Chart('roomStatusChart', {type:'doughnut', data:{
        labels:['Available','Occupied','Booked','Cleaning','Maintenance'],
        datasets:[{data:[<?=$availableRooms?>,<?=$occupiedRooms?>,<?=$bookedRooms?>,<?=$cleaningRooms?>,<?=$maintenanceRooms?>],backgroundColor:['#27ae60','#e74c3c','#3498db','#f39c12','#95a5a6'],borderWidth:0,hoverOffset:6}]
    }, options:{responsive:true,maintainAspectRatio:false,cutout:'60%',plugins:{legend:{display:false}}}});

    // 3. Occupancy 7-day line
    new Chart('occupancyChart', {type:'line', data:{
        labels:<?=json_encode($occDays)?>,
        datasets:[{label:'Occupancy %',data:<?=json_encode($occRates)?>,borderColor:'#3498db',backgroundColor:'rgba(52,152,219,.08)',tension:.4,fill:true,pointBackgroundColor:'#3498db',pointBorderColor:'#fff',pointBorderWidth:2,pointRadius:4}]
    }, options:{...chartOpts(),plugins:{legend:{display:false},tooltip:{callbacks:{label:c=>c.raw+'%'}}},scales:{y:{min:0,max:100,grid:{color:'rgba(0,0,0,.04)'},ticks:{font:{size:9},callback:v=>v+'%'}},x:{grid:{display:false},ticks:{font:{size:9}}}}}});

    // 4. Daily revenue 14d bar
    new Chart('dailyRevenueChart', {type:'bar', data:{
        labels:<?=json_encode($dailyRevDays)?>,
        datasets:[{label:'Revenue',data:<?=json_encode($dailyRevAmts)?>,backgroundColor:'rgba(39,174,96,.6)',borderRadius:5,hoverBackgroundColor:'#27ae60'}]
    }, options:{...chartOpts(),plugins:{legend:{display:false},tooltip:{callbacks:{label:c=>phpNum(c.raw)}}}}});

    // 5. Booking status pie
    new Chart('bookingStatusChart', {type:'pie', data:{
        labels:<?=json_encode($bsLabels)?>,
        datasets:[{data:<?=json_encode($bsCounts)?>,backgroundColor:['#27ae60','#f39c12','#3498db','#95a5a6','#e74c3c','#2c3e50'],borderWidth:0,hoverOffset:6}]
    }, options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}}}});

    // 6. Weekly stacked bar
    new Chart('bookingsStackedChart', {type:'bar', data:{
        labels:<?=json_encode($weekDays)?>,
        datasets:[
            {label:'Confirmed',data:<?=json_encode($confirmedData)?>,backgroundColor:'#27ae60',borderRadius:3},
            {label:'Pending',  data:<?=json_encode($pendingData)?>,  backgroundColor:'#f39c12',borderRadius:3},
            {label:'Checked-in',data:<?=json_encode($checkedInData)?>,backgroundColor:'#3498db',borderRadius:3}
        ]
    }, options:{...chartOpts(),plugins:{legend:{display:false},tooltip:{mode:'index',intersect:false}},scales:{x:{stacked:true,grid:{display:false},ticks:{font:{size:9}}},y:{stacked:true,beginAtZero:true,grid:{color:'rgba(0,0,0,.04)'},ticks:{font:{size:9}}}}}});

    // 7. Revenue donut by room type
    new Chart('revenueDonutChart', {type:'doughnut', data:{
        labels:<?=json_encode($roomTypeLabels)?>,
        datasets:[{data:<?=json_encode($roomTypeRevenue)?>,backgroundColor:['#e67e22','#27ae60','#3498db','#f39c12','#9b59b6','#e74c3c'],borderWidth:0,hoverOffset:8}]
    }, options:{responsive:true,maintainAspectRatio:false,cutout:'60%',plugins:{legend:{display:false},tooltip:{callbacks:{label:c=>c.label+': '+phpNum(c.raw)}}}}});

    // 8. Food orders
    <?php if(!empty($foodDays)): ?>
    new Chart('foodOrdersChart', {type:'line', data:{
        labels:<?=json_encode($foodDays)?>,
        datasets:[
            {label:'Orders',data:<?=json_encode($foodOrderCounts)?>,borderColor:'#f39c12',backgroundColor:'rgba(243,156,18,.08)',tension:.4,fill:true,yAxisID:'y',pointRadius:3},
            {label:'Revenue',data:<?=json_encode($foodRevenue)?>,borderColor:'#27ae60',backgroundColor:'rgba(39,174,96,.08)',tension:.4,fill:true,yAxisID:'y1',pointRadius:3}
        ]
    }, options:{responsive:true,maintainAspectRatio:false,interaction:{mode:'index',intersect:false},plugins:{legend:{display:true,position:'top',labels:{font:{size:9},boxWidth:10}}},scales:{y:{type:'linear',display:true,position:'left',grid:{color:'rgba(0,0,0,.04)'},ticks:{font:{size:9}}},y1:{type:'linear',display:true,position:'right',grid:{drawOnChartArea:false},ticks:{font:{size:9},callback:v=>phpNum(v)}},x:{grid:{display:false},ticks:{font:{size:9}}}}}});
    <?php endif;?>

    // 9. Rating trend
    <?php if(!empty($gsMonths)): ?>
    new Chart('ratingTrendChart', {type:'line', data:{
        labels:<?=json_encode($gsMonths)?>,
        datasets:[{label:'Avg Rating',data:<?=json_encode($gsRatings)?>,borderColor:'#f39c12',backgroundColor:'rgba(243,156,18,.08)',tension:.4,fill:true,pointBackgroundColor:'#f39c12',pointBorderColor:'#fff',pointBorderWidth:2,pointRadius:4}]
    }, options:{...chartOpts(),plugins:{legend:{display:false}},scales:{y:{min:1,max:5,grid:{color:'rgba(0,0,0,.04)'},ticks:{font:{size:9}}},x:{grid:{display:false},ticks:{font:{size:9}}}}}});
    <?php endif;?>

    // 10. Peak booking times
    new Chart('checkinsHistogram', {type:'bar', data:{
        labels:<?=json_encode($timeSlots)?>,
        datasets:[{label:'Bookings',data:<?=json_encode($timeSlotData)?>,backgroundColor:'rgba(230,126,34,.7)',borderRadius:5,hoverBackgroundColor:'#e67e22'}]
    }, options:chartOpts()});

    // 11. Lead times pie
    new Chart('leadTimesChart', {type:'pie', data:{
        labels:<?=json_encode($leadTimeLabels)?>,
        datasets:[{data:<?=json_encode($leadTimeCounts)?>,backgroundColor:['#e67e22','#3498db','#27ae60','#f39c12','#9b59b6'],borderWidth:0,hoverOffset:6}]
    }, options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}}}});

    // 12. Booking funnel
    new Chart('bookingFunnelChart', {type:'bar', data:{
        labels:['Views','Inquiries','Bookings','Check-ins','Completed'],
        datasets:[{data:[<?=$totalViews?>,<?=$totalInquiries?>,<?=$totalBookings30?>,<?=$totalCheckins30?>,<?=$totalCompleted30?>],backgroundColor:['#3498db','#e67e22','#27ae60','#f39c12','#2c3e50'],borderRadius:5}]
    }, options:{...chartOpts(),indexAxis:'y',plugins:{legend:{display:false}},scales:{x:{grid:{color:'rgba(0,0,0,.04)'},ticks:{font:{size:9}}},y:{grid:{display:false},ticks:{font:{size:9}}}}}});

    // 13. Payment method bar
    new Chart('paymentMethodChart', {type:'bar', data:{
        labels:<?=json_encode(array_map(fn($p)=>ucfirst($p['payment_method']),$payBreakS))?>,
        datasets:[{label:'Revenue',data:<?=json_encode(array_map(fn($p)=>(float)$p['total'],$payBreakS))?>,backgroundColor:['#27ae60','#3498db','#9b59b6','#e67e22','#e74c3c'],borderRadius:5}]
    }, options:{...chartOpts(),plugins:{legend:{display:false},tooltip:{callbacks:{label:c=>phpNum(c.raw)}}}}});

    // 14. Food category
    new Chart('foodCategoryChart', {type:'doughnut', data:{
        labels:<?=json_encode(array_map(fn($f)=>ucfirst($f['category']),$foodCatS))?>,
        datasets:[{data:<?=json_encode(array_map(fn($f)=>(int)$f['orders'],$foodCatS))?>,backgroundColor:['#e67e22','#27ae60','#3498db','#f39c12','#9b59b6'],borderWidth:0,hoverOffset:6}]
    }, options:{responsive:true,maintainAspectRatio:false,cutout:'55%',plugins:{legend:{display:false}}}});

    // 15. Guest account age groups
    new Chart('guestAgeChart', {type:'bar', data:{
        labels:<?=json_encode($agLabels)?>,
        datasets:[{label:'Guests',data:<?=json_encode($agCounts)?>,backgroundColor:'rgba(230,126,34,.7)',borderRadius:5,hoverBackgroundColor:'#e67e22'}]
    }, options:chartOpts()});

});

// ── Notification auto-refresh ─────────────────────────────────────
function updateNotificationCount() {
    fetch('get-notification-count.php').then(r=>r.json()).then(data=>{
        const b=document.getElementById('notificationBadge');
        if(b){ b.textContent=data.unread; b.style.display=data.unread>0?'inline':'none'; }
        const pb=document.querySelector('.badge-stat.badge-bookings');
        if(pb) pb.textContent=(data.pendingBookings??0)+' Pend';
    }).catch(()=>{});
}
setInterval(updateNotificationCount, 30000);

// ── Movable quick-nav ─────────────────────────────────────────────
const qn=document.getElementById('quickNav');
let dragging=false,sx,sy,il,it;
if(qn){
    qn.addEventListener('mousedown',e=>{
        if(e.target===qn||e.target.classList.contains('quick-nav')){dragging=true;qn.classList.add('dragging');sx=e.clientX;sy=e.clientY;const r=qn.getBoundingClientRect();il=r.left;it=r.top;e.preventDefault();}
    });
    document.addEventListener('mousemove',e=>{if(!dragging)return;const vw=window.innerWidth,vh=window.innerHeight,r=qn.getBoundingClientRect();qn.style.position='fixed';qn.style.left=Math.max(10,Math.min(vw-r.width-10,il+e.clientX-sx))+'px';qn.style.top=Math.max(10,Math.min(vh-r.height-10,it+e.clientY-sy))+'px';e.preventDefault();});
    document.addEventListener('mouseup',()=>{dragging=false;qn.classList.remove('dragging');});
    qn.addEventListener('dblclick',()=>{qn.style.position='';qn.style.left='';qn.style.top='';});
    qn.querySelectorAll('.quick-nav-item').forEach(a=>{a.addEventListener('click',e=>{const t=document.querySelector(a.getAttribute('href'));if(t){e.preventDefault();t.scrollIntoView({behavior:'smooth'});}});});
}
</script>
</body>
</html>