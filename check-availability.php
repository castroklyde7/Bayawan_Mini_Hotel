<?php
// check-availability.php - AJAX endpoint for real-time availability checking
require_once 'config.php';

// Add right after require_once 'config.php';
try {
    $test = $pdo->query("SELECT 1")->fetch();
    error_log("Database connection OK");
} catch (Exception $e) {
    error_log("Database connection failed: " . $e->getMessage());
    echo json_encode(['available' => false, 'message' => 'Database error']);
    exit;
}

header('Content-Type: application/json');

// Only allow logged-in users
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['available' => false, 'message' => 'Please log in to check availability']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['available' => false, 'message' => 'Invalid request method']);
    exit;
}

// Get POST data
$arrival = trim($_POST['arrival'] ?? '');
$departure = trim($_POST['departure'] ?? '');
$room_type = trim($_POST['room_type'] ?? '');
$guests = max(1, (int)($_POST['guests'] ?? 1));

// Validate input
if (empty($arrival) || empty($departure) || empty($room_type)) {
    echo json_encode(['available' => false, 'message' => 'Missing required fields']);
    exit;
}

// Validate dates
$today = date('Y-m-d');
if ($arrival < $today) {
    echo json_encode(['available' => false, 'message' => 'Arrival date cannot be in the past']);
    exit;
}

if ($departure <= $arrival) {
    echo json_encode(['available' => false, 'message' => 'Departure must be after arrival']);
    exit;
}

// Room type mapping
$roomTypeMap = [
    'Standard Room' => 'standard',
    'Deluxe Room' => 'deluxe',
    'Garden Room' => 'garden',
    'Tudor Apartelle' => 'tudor apartelle',
    'Swiss Apartelle' => 'swiss apartelle',
    'Mediterranean Apartelle' => 'mediterranean apartelle',
];

$db_room_type = $roomTypeMap[$room_type] ?? strtolower($room_type);

try {
    // Check for user's conflicting bookings
    $userStmt = $pdo->prepare("
        SELECT COUNT(*) FROM bookings 
        WHERE user_id = ? 
        AND status IN ('confirmed', 'checked_in', 'pending')
        AND (
            (check_in <= ? AND check_out >= ?) OR
            (check_in <= ? AND check_out >= ?) OR
            (check_in >= ? AND check_out <= ?)
        )
    ");
    $userStmt->execute([$_SESSION['user_id'], $arrival, $arrival, $departure, $departure, $arrival, $departure]);
    $userHasConflict = $userStmt->fetchColumn() > 0;

    if ($userHasConflict) {
        echo json_encode([
            'available' => false,
            'message' => 'You already have a booking that overlaps with these dates'
        ]);
        exit;
    }

    // Check room availability with CORRECT overlap logic
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM rooms r
        WHERE r.is_active = 1 
          AND r.status = 'available'
          AND r.capacity >= ?
          AND (
            LOWER(r.room_type) = LOWER(?) 
            OR LOWER(r.room_type) LIKE ?
          )
          AND NOT EXISTS (
              SELECT 1 FROM bookings b
              WHERE b.room_id = r.id
                AND b.status NOT IN ('cancelled', 'checked_out', 'no_show')
                AND b.check_in < ?  -- Existing check_in < new check_out
                AND b.check_out > ?  -- Existing check_out > new check_in
          )
    ");
    
    $searchLike = '%' . str_replace(' ', '%', $db_room_type) . '%';
    $stmt->execute([$guests, $db_room_type, $searchLike, $departure, $arrival]);
    $count = (int)$stmt->fetchColumn();

    // Get available room types for suggestion
    $typeStmt = $pdo->prepare("
        SELECT DISTINCT room_type, COUNT(*) as available_count
        FROM rooms r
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
        GROUP BY room_type
    ");
    $typeStmt->execute([$guests, $departure, $arrival]);
    $availableTypes = $typeStmt->fetchAll();

    $message = $count > 0 
        ? "✓ {$count} room(s) available for your selected dates!" 
        : "✗ No {$room_type} rooms available for these dates.";

    echo json_encode([
        'available' => $count > 0,
        'count' => $count,
        'message' => $message,
        'available_types' => $availableTypes
    ]);

} catch (PDOException $e) {
    error_log("Availability check error: " . $e->getMessage());
    echo json_encode([
        'available' => false,
        'message' => 'Error checking availability. Please try again.'
    ]);
}
?>