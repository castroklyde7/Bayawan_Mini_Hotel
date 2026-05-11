<?php
// /project1/functions.php - Global helper functions for entire application

// ─────────────────────────────────────────────────────────────────
// Badge helpers
// ─────────────────────────────────────────────────────────────────

if (!function_exists('getStatusBadge')) {
    function getStatusBadge($status) {
        $map = [
            'pending'     => ['bg-warning text-dark', 'Pending'],
            'confirmed'   => ['bg-success', 'Confirmed'],
            'cancelled'   => ['bg-danger', 'Cancelled'],
            'checked_in'  => ['bg-info', 'Checked In'],
            'checked_out' => ['bg-secondary', 'Checked Out'],
            'no_show'     => ['bg-dark', 'No Show']
        ];
        $class = $map[$status][0] ?? 'bg-secondary';
        $label = $map[$status][1] ?? ucfirst(str_replace('_', ' ', $status));
        return "<span class=\"badge $class\">$label</span>";
    }
}

if (!function_exists('getPaymentBadge')) {
    function getPaymentBadge($status) {
        $map = [
            'paid'     => ['bg-success', 'Paid'],
            'pending'  => ['bg-warning text-dark', 'Pending'],
            'refunded' => ['bg-info', 'Refunded'],
            'failed'   => ['bg-danger', 'Failed'],
            'partial'  => ['bg-primary', 'Partial']
        ];
        $class = $map[$status][0] ?? 'bg-secondary';
        $label = $map[$status][1] ?? ucfirst($status);
        return "<span class=\"badge $class\">$label</span>";
    }
}

if (!function_exists('getOrderStatusBadge')) {
    function getOrderStatusBadge($status) {
        $map = [
            'pending'   => ['bg-warning text-dark', 'Pending'],
            'preparing' => ['bg-info', 'Preparing'],
            'served'    => ['bg-success', 'Served'],
            'cancelled' => ['bg-danger', 'Cancelled']
        ];
        $class = $map[$status][0] ?? 'bg-secondary';
        $label = $map[$status][1] ?? ucfirst($status);
        return "<span class=\"badge $class\">$label</span>";
    }
}

if (!function_exists('getRoomStatusBadge')) {
    function getRoomStatusBadge($status) {
        $map = [
            'available'   => ['bg-success', 'Available'],
            'occupied'    => ['bg-warning text-dark', 'Occupied'],
            'maintenance' => ['bg-danger', 'Maintenance'],
            'cleaning'    => ['bg-info', 'Cleaning'],
            'booked'      => ['bg-primary', 'Booked']
        ];
        $class = $map[$status][0] ?? 'bg-secondary';
        $label = $map[$status][1] ?? ucfirst($status);
        return "<span class=\"badge $class\">$label</span>";
    }
}

// ─────────────────────────────────────────────────────────────────
// Formatting helpers
// ─────────────────────────────────────────────────────────────────

if (!function_exists('formatCurrency')) {
    function formatCurrency($amount) {
        return '₱' . number_format($amount, 2);
    }
}

if (!function_exists('formatDate')) {
    function formatDate($date, $format = 'F d, Y') {
        if (empty($date)) return '—';
        return date($format, strtotime($date));
    }
}

if (!function_exists('formatDateTime')) {
    function formatDateTime($datetime, $format = 'F d, Y h:i A') {
        if (empty($datetime)) return '—';
        return date($format, strtotime($datetime));
    }
}

if (!function_exists('calculateNights')) {
    function calculateNights($checkIn, $checkOut) {
        $start = new DateTime($checkIn);
        $end = new DateTime($checkOut);
        return $start->diff($end)->days;
    }
}

if (!function_exists('calculateTotalPrice')) {
    function calculateTotalPrice($pricePerNight, $checkIn, $checkOut) {
        return $pricePerNight * calculateNights($checkIn, $checkOut);
    }
}

if (!function_exists('sanitize')) {
    function sanitize($input) {
        if (is_array($input)) {
            return array_map('sanitize', $input);
        }
        return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
    }
}

// ─────────────────────────────────────────────────────────────────
// Auth helpers
// ─────────────────────────────────────────────────────────────────

if (!function_exists('isLoggedIn')) {
    function isLoggedIn() {
        return isset($_SESSION['user_id']);
    }
}

if (!function_exists('isAdmin')) {
    function isAdmin() {
        return isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
    }
}

if (!function_exists('isStaff')) {
    function isStaff() {
        return isset($_SESSION['role']) && $_SESSION['role'] === 'staff';
    }
}

if (!function_exists('isGuest')) {
    function isGuest() {
        return isset($_SESSION['role']) && $_SESSION['role'] === 'guest';
    }
}

if (!function_exists('requireLogin')) {
    function requireLogin() {
        if (!isLoggedIn()) {
            $_SESSION['error'] = "Please log in to access this page.";
            header("Location: login.php");
            exit;
        }
    }
}

if (!function_exists('requireAdmin')) {
    function requireAdmin() {
        requireLogin();
        if (!isAdmin()) {
            $_SESSION['error'] = "You don't have permission to access this page.";
            header("Location: dashboard.php");
            exit;
        }
    }
}

if (!function_exists('redirectWithMessage')) {
    function redirectWithMessage($url, $message, $type = 'success') {
        $_SESSION['flash_message'] = ['type' => $type, 'message' => $message];
        header("Location: $url");
        exit;
    }
}

if (!function_exists('displayFlashMessage')) {
    function displayFlashMessage() {
        if (isset($_SESSION['flash_message'])) {
            $msg = $_SESSION['flash_message'];
            $alertClass = $msg['type'] === 'success' ? 'alert-success' : 'alert-danger';
            $icon = $msg['type'] === 'success' ? 'check-circle' : 'exclamation-triangle';
            
            echo "<div class='alert $alertClass alert-dismissible fade show' role='alert'>";
            echo "<i class='bi bi-$icon-fill me-2'></i>";
            echo sanitize($msg['message']);
            echo "<button type='button' class='btn-close' data-bs-dismiss='alert' aria-label='Close'></button>";
            echo "</div>";
            
            unset($_SESSION['flash_message']);
        }
    }
}

// ─────────────────────────────────────────────────────────────────
// Booking helpers
// ─────────────────────────────────────────────────────────────────

if (!function_exists('isRoomAvailable')) {
    function isRoomAvailable($pdo, $roomId, $checkIn, $checkOut, $excludeBookingId = 0) {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM bookings
            WHERE room_id = ?
            AND id != ?
            AND status NOT IN ('cancelled', 'checked_out', 'no_show')
            AND check_in < ?
            AND check_out > ?
        ");
        $stmt->execute([$roomId, $excludeBookingId, $checkOut, $checkIn]);
        return $stmt->fetchColumn() == 0;
    }
}

if (!function_exists('getAvailableRooms')) {
    function getAvailableRooms($pdo, $checkIn, $checkOut, $roomType = null, $minCapacity = 1) {
        $sql = "
            SELECT r.* FROM rooms r
            WHERE r.is_active = 1 
            AND r.status = 'available'
            AND r.capacity >= ?
            AND NOT EXISTS (
                SELECT 1 FROM bookings b
                WHERE b.room_id = r.id
                AND b.status NOT IN ('cancelled', 'checked_out', 'no_show')
                AND b.check_in < ?
                AND b.check_out > ?
            )
        ";
        
        $params = [$minCapacity, $checkOut, $checkIn];
        
        if ($roomType) {
            $sql .= " AND LOWER(r.room_type) = LOWER(?)";
            $params[] = $roomType;
        }
        
        $sql .= " ORDER BY r.price_per_night";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
}

if (!function_exists('getActiveBooking')) {
    function getActiveBooking($pdo, $userId) {
        $today = date('Y-m-d');
        $stmt = $pdo->prepare("
            SELECT b.*, r.room_number, r.room_type, r.price_per_night, r.floor, r.id as room_id
            FROM bookings b
            LEFT JOIN rooms r ON b.room_id = r.id
            WHERE b.user_id = ? 
            AND b.status = 'checked_in'
            AND b.check_in <= ?
            AND b.check_out > ?
            LIMIT 1
        ");
        $stmt->execute([$userId, $today, $today]);
        return $stmt->fetch();
    }
}

if (!function_exists('hasActiveCheckIn')) {
    function hasActiveCheckIn($pdo, $userId) {
        return (bool) getActiveBooking($pdo, $userId);
    }
}

if (!function_exists('canUserBook')) {
    function canUserBook($pdo, $userId, $checkIn, $checkOut) {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM bookings 
            WHERE user_id = ? 
            AND status IN ('confirmed', 'checked_in', 'pending')
            AND (
                (check_in <= ? AND check_out >= ?) OR
                (check_in <= ? AND check_out >= ?) OR
                (check_in >= ? AND check_out <= ?)
            )
        ");
        $stmt->execute([$userId, $checkIn, $checkIn, $checkOut, $checkOut, $checkIn, $checkOut]);
        return $stmt->fetchColumn() == 0;
    }
}

if (!function_exists('canChangeRoom')) {
    function canChangeRoom($pdo, $userId) {
        return (bool) getActiveBooking($pdo, $userId);
    }
}

if (!function_exists('canExtendStay')) {
    function canExtendStay($pdo, $userId) {
        return (bool) getActiveBooking($pdo, $userId);
    }
}

if (!function_exists('canOrderFood')) {
    function canOrderFood($pdo, $userId) {
        return (bool) getActiveBooking($pdo, $userId);
    }
}

// ─────────────────────────────────────────────────────────────────
// Notification helpers
// ─────────────────────────────────────────────────────────────────

if (!function_exists('createNotification')) {
    function createNotification($pdo, $userId, $type, $title, $message, $link = null) {
        try {
            $stmt = $pdo->prepare("
                INSERT INTO notifications (user_id, type, title, message, link, created_at)
                VALUES (?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([$userId, $type, $title, $message, $link]);
            return $pdo->lastInsertId();
        } catch (PDOException $e) {
            error_log("Failed to create notification: " . $e->getMessage());
            return false;
        }
    }
}

/**
 * Send notification to all admins
 */
if (!function_exists('notifyAdmins')) {
    function notifyAdmins($pdo, $type, $title, $message, $link = null) {
        try {
            $admins = $pdo->query("SELECT id FROM users WHERE role = 'admin'")->fetchAll();
            foreach ($admins as $admin) {
                createNotification($pdo, $admin['id'], $type, $title, $message, $link);
            }
        } catch (PDOException $e) {
            error_log("Failed to notify admins: " . $e->getMessage());
        }
    }
}

/**
 * Get unread notification count for a user
 */
if (!function_exists('getUnreadNotificationCount')) {
    function getUnreadNotificationCount($pdo, $userId) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
        $stmt->execute([$userId]);
        return (int)$stmt->fetchColumn();
    }
}

// ─────────────────────────────────────────────────────────────────
// Logging helpers
// ─────────────────────────────────────────────────────────────────

if (!function_exists('logActivity')) {
    function logActivity($pdo, $userId, $action, $details = null) {
        try {
            // Create activity_logs table if not exists
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS activity_logs (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT,
                    action VARCHAR(100),
                    details TEXT,
                    ip_address VARCHAR(45),
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_user_id (user_id),
                    INDEX idx_created_at (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            
            $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
            $stmt = $pdo->prepare("
                INSERT INTO activity_logs (user_id, action, details, ip_address, created_at)
                VALUES (?, ?, ?, ?, NOW())
            ");
            $stmt->execute([$userId, $action, $details, $ip]);
            return true;
        } catch (PDOException $e) {
            error_log("Failed to log activity: " . $e->getMessage());
            return false;
        }
    }
}

// ─────────────────────────────────────────────────────────────────
// User helpers
// ─────────────────────────────────────────────────────────────────

if (!function_exists('getUserName')) {
    function getUserName($pdo, $userId) {
        $stmt = $pdo->prepare("SELECT full_name FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        return $stmt->fetchColumn() ?: 'Unknown User';
    }
}

if (!function_exists('getRoomNumber')) {
    function getRoomNumber($pdo, $roomId) {
        $stmt = $pdo->prepare("SELECT room_number FROM rooms WHERE id = ?");
        $stmt->execute([$roomId]);
        return $stmt->fetchColumn() ?: 'N/A';
    }
}

if (!function_exists('getUserData')) {
    function getUserData($pdo, $userId) {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        return $stmt->fetch();
    }
}

// ─────────────────────────────────────────────────────────────────
// Utility helpers
// ─────────────────────────────────────────────────────────────────

if (!function_exists('generateRandomString')) {
    function generateRandomString($length = 10) {
        return bin2hex(random_bytes($length / 2));
    }
}

if (!function_exists('generateVerificationCode')) {
    function generateVerificationCode($length = 6) {
        return str_pad(random_int(0, pow(10, $length) - 1), $length, '0', STR_PAD_LEFT);
    }
}

if (!function_exists('getUserIP')) {
    function getUserIP() {
        if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
            return $_SERVER['HTTP_CLIENT_IP'];
        } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            return $_SERVER['HTTP_X_FORWARDED_FOR'];
        } else {
            return $_SERVER['REMOTE_ADDR'];
        }
    }
}

if (!function_exists('timeAgo')) {
    function timeAgo($datetime) {
        $time = strtotime($datetime);
        $now = time();
        $diff = $now - $time;
        
        if ($diff < 60) {
            return $diff . ' second' . ($diff != 1 ? 's' : '') . ' ago';
        }
        
        $diff = round($diff / 60);
        if ($diff < 60) {
            return $diff . ' minute' . ($diff != 1 ? 's' : '') . ' ago';
        }
        
        $diff = round($diff / 60);
        if ($diff < 24) {
            return $diff . ' hour' . ($diff != 1 ? 's' : '') . ' ago';
        }
        
        $diff = round($diff / 24);
        if ($diff < 30) {
            return $diff . ' day' . ($diff != 1 ? 's' : '') . ' ago';
        }
        
        $diff = round($diff / 30);
        if ($diff < 12) {
            return $diff . ' month' . ($diff != 1 ? 's' : '') . ' ago';
        }
        
        $diff = round($diff / 12);
        return $diff . ' year' . ($diff != 1 ? 's' : '') . ' ago';
    }
}

if (!function_exists('starRating')) {
    function starRating($rating, $max = 5) {
        $html = '<div class="star-rating">';
        for ($i = 1; $i <= $max; $i++) {
            if ($i <= floor($rating)) {
                $html .= '<i class="bi bi-star-fill text-warning"></i>';
            } elseif ($i - 0.5 <= $rating) {
                $html .= '<i class="bi bi-star-half text-warning"></i>';
            } else {
                $html .= '<i class="bi bi-star text-warning"></i>';
            }
        }
        $html .= '</div>';
        return $html;
    }
}

if (!function_exists('isValidEmail')) {
    function isValidEmail($email) {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}

if (!function_exists('isValidPhone')) {
    function isValidPhone($phone) {
        return preg_match('/^(09|\+639)\d{9}$/', $phone);
    }
}

if (!function_exists('debug')) {
    function debug($data) {
        echo '<pre>';
        print_r($data);
        echo '</pre>';
    }
}
// ─────────────────────────────────────────────────────────────────
// CSRF Protection Functions
// ─────────────────────────────────────────────────────────────────

if (!function_exists('generateCsrfToken')) {
    /**
     * Generate or retrieve CSRF token
     * @return string CSRF token
     */
    function generateCsrfToken() {
        if (!isset($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }
}

if (!function_exists('validateCsrfToken')) {
    /**
     * Validate CSRF token
     * @param string $token Token to validate
     * @return bool True if valid, false otherwise
     */
    function validateCsrfToken($token) {
        if (!isset($_SESSION['csrf_token']) || empty($token)) {
            return false;
        }
        return hash_equals($_SESSION['csrf_token'], $token);
    }
}

if (!function_exists('regenerateCsrfToken')) {
    /**
     * Regenerate CSRF token (use after successful form submission)
     */
    function regenerateCsrfToken() {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        return $_SESSION['csrf_token'];
    }
}
?>