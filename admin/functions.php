<?php
// /project1/admin/functions.php - Admin-specific helper functions

/**
 * Get all users for dropdown
 */
function getUsersForDropdown($pdo) {
    $stmt = $pdo->query("
        SELECT id, full_name, email 
        FROM users 
        WHERE role IN ('guest', 'staff')
        ORDER BY full_name
    ");
    return $stmt->fetchAll();
}

/**
 * Get all rooms for dropdown with availability check
 */
function getRoomsForDropdown($pdo) {
    $stmt = $pdo->query("
        SELECT id, room_number, room_type, price_per_night, capacity, floor
        FROM rooms 
        WHERE is_active = 1 
        ORDER BY room_number
    ");
    return $stmt->fetchAll();
}

/**
 * Check if room is available for specific dates
 */
function checkRoomAvailability($pdo, $room_id, $check_in, $check_out, $exclude_booking_id = 0) {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM bookings
        WHERE room_id = ?
        AND id != ?
        AND status NOT IN ('cancelled', 'checked_out', 'no_show')
        AND check_in < ?
        AND check_out > ?
    ");
    $stmt->execute([$room_id, $exclude_booking_id, $check_out, $check_in]);
    return $stmt->fetchColumn() == 0;
}

/**
 * Get admin dashboard statistics
 */
function getAdminStats($pdo) {
    $stats = [];
    
    // Total bookings
    $stats['total_bookings'] = $pdo->query("SELECT COUNT(*) FROM bookings")->fetchColumn();
    
    // Today's check-ins
    $today = date('Y-m-d');
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE check_in = ? AND status IN ('confirmed', 'pending')");
    $stmt->execute([$today]);
    $stats['today_checkins'] = $stmt->fetchColumn();
    
    // Today's check-outs
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE check_out = ? AND status = 'checked_in'");
    $stmt->execute([$today]);
    $stats['today_checkouts'] = $stmt->fetchColumn();
    
    // Occupied rooms
    $stats['occupied_rooms'] = $pdo->query("SELECT COUNT(*) FROM rooms WHERE status = 'occupied'")->fetchColumn();
    
    // Available rooms
    $stats['available_rooms'] = $pdo->query("SELECT COUNT(*) FROM rooms WHERE status = 'available'")->fetchColumn();
    
    // Total revenue (paid)
    $stats['total_revenue'] = $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payment_status = 'paid'")->fetchColumn();
    
    // Pending bookings
    $stats['pending_bookings'] = $pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'pending'")->fetchColumn();
    
    // Active guests (checked in)
    $stats['active_guests'] = $pdo->query("SELECT COUNT(*) FROM bookings WHERE status = 'checked_in'")->fetchColumn();
    
    return $stats;
}

/**
 * Get recent activities
 */
function getRecentActivities($pdo, $limit = 10) {
    try {
        $stmt = $pdo->prepare("
            SELECT al.*, u.full_name 
            FROM activity_logs al
            LEFT JOIN users u ON al.user_id = u.id
            ORDER BY al.created_at DESC
            LIMIT ?
        ");
        $stmt->execute([$limit]);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * Export bookings to CSV
 */
function exportBookingsToCSV($pdo, $bookings) {
    $filename = 'bookings_export_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    
    $output = fopen('php://output', 'w');
    
    // Add headers
    fputcsv($output, ['ID', 'Guest', 'Room', 'Check In', 'Check Out', 'Guests', 'Total', 'Status', 'Payment']);
    
    // Add data
    foreach ($bookings as $booking) {
        fputcsv($output, [
            $booking['id'],
            $booking['guest_name'] ?? 'N/A',
            $booking['room_number'] ?? 'N/A',
            $booking['check_in'],
            $booking['check_out'],
            $booking['guests'],
            $booking['total_price'],
            $booking['status'],
            $booking['payment_status'] ?? 'N/A'
        ]);
    }
    
    fclose($output);
    exit;
}

/**
 * Get monthly revenue summary
 */
function getMonthlyRevenue($pdo, $year = null) {
    if (!$year) $year = date('Y');
    
    $stmt = $pdo->prepare("
        SELECT 
            MONTH(paid_at) as month,
            SUM(amount) as total
        FROM payments
        WHERE payment_status = 'paid'
        AND YEAR(paid_at) = ?
        GROUP BY MONTH(paid_at)
        ORDER BY month
    ");
    $stmt->execute([$year]);
    
    $revenue = [];
    for ($i = 1; $i <= 12; $i++) {
        $revenue[$i] = 0;
    }
    
    while ($row = $stmt->fetch()) {
        $revenue[(int)$row['month']] = (float)$row['total'];
    }
    
    return $revenue;
}

/**
 * Get room occupancy stats
 */
function getRoomOccupancyStats($pdo) {
    $stats = [];
    
    $result = $pdo->query("
        SELECT 
            room_type,
            COUNT(*) as total,
            SUM(CASE WHEN status = 'occupied' THEN 1 ELSE 0 END) as occupied,
            SUM(CASE WHEN status = 'available' THEN 1 ELSE 0 END) as available,
            SUM(CASE WHEN status = 'maintenance' THEN 1 ELSE 0 END) as maintenance,
            SUM(CASE WHEN status = 'cleaning' THEN 1 ELSE 0 END) as cleaning
        FROM rooms
        WHERE is_active = 1
        GROUP BY room_type
    ");
    
    while ($row = $result->fetch()) {
        $stats[] = $row;
    }
    
    return $stats;
}

/**
 * Get booking status counts
 */
function getBookingStatusCounts($pdo) {
    $result = $pdo->query("
        SELECT 
            status,
            COUNT(*) as count
        FROM bookings
        GROUP BY status
    ");
    
    $counts = [];
    while ($row = $result->fetch()) {
        $counts[$row['status']] = $row['count'];
    }
    
    return $counts;
}

/**
 * Create admin notification
 */
function createAdminNotification($pdo, $type, $title, $message, $link = null) {
    try {
        $admins = $pdo->query("SELECT id FROM users WHERE role = 'admin'")->fetchAll();
        foreach ($admins as $admin) {
            $stmt = $pdo->prepare("
                INSERT INTO notifications (user_id, type, title, message, link, created_at)
                VALUES (?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([$admin['id'], $type, $title, $message, $link]);
        }
        return true;
    } catch (PDOException $e) {
        error_log("Failed to create admin notification: " . $e->getMessage());
        return false;
    }
}

// Resolve feedback
if (isset($_POST['resolve_feedback'])) {
    if (!validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $_SESSION['review_flash'] = ['type'=>'danger', 'message'=>'Security check failed'];
        header("Location: reviews.php"); exit;
    }
    $id = (int)$_POST['feedback_id'];
    $notes = trim($_POST['admin_notes'] ?? '');
    $pdo->prepare("UPDATE feedback SET is_resolved=1, resolved_by=?, resolved_at=NOW(), admin_notes=? WHERE id=?")
        ->execute([$_SESSION['user_id'], $notes, $id]);

    $_SESSION['review_flash'] = ['type'=>'success', 'message'=>"Feedback #$id marked resolved."];
    header("Location: reviews.php#feedback-tab"); exit;
}
?>