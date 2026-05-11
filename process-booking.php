<?php


// process-booking.php - COMPLETELY FIXED VERSION
require_once 'config.php';
require_once 'functions.php';

// Enable error reporting for debugging (remove in production)
//ini_set('display_errors', 1);
//ini_set('display_startup_errors', 1);
//error_reporting(E_ALL);

// Only allow logged-in users to book
if (!isset($_SESSION['user_id'])) {
    $_SESSION['booking_error'] = "Please log in to make a booking.";
    header("Location: login.php");
    exit;
}

// Get user details for notifications
$stmt = $pdo->prepare("SELECT full_name, email FROM users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch();

if (!$user) {
    $_SESSION['booking_error'] = "User not found.";
    header("Location: login.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: dashboard.php");
    exit;
}

// Get and sanitize form data
$arrival       = trim($_POST['arrival'] ?? '');
$departure     = trim($_POST['departure'] ?? '');
$guests        = max(1, (int)($_POST['guests'] ?? 1));
$room_type     = trim($_POST['room_type'] ?? '');
$payment_method = trim($_POST['payment_method'] ?? '');
$special_requests = trim($_POST['special_requests'] ?? '');

// Log received data for debugging
error_log("===== BOOKING ATTEMPT =====");
error_log("User ID: " . $_SESSION['user_id']);
error_log("Arrival: $arrival, Departure: $departure, Guests: $guests");
error_log("Room Type: $room_type, Payment: $payment_method");

// Room type mapping for database lookup
$roomTypeMap = [
    'Standard Room' => 'standard',
    'Deluxe Room' => 'deluxe',
    'Garden Room' => 'garden',
    'Tudor Apartelle' => 'tudor apartelle',
    'Swiss Apartelle' => 'swiss apartelle',
    'Mediterranean Apartelle' => 'mediterranean apartelle',
    'standard' => 'standard',
    'deluxe' => 'deluxe',
    'garden' => 'garden',
    'tudor apartelle' => 'tudor apartelle',
    'swiss apartelle' => 'swiss apartelle',
    'mediterranean apartelle' => 'mediterranean apartelle',
];

$db_room_type = $roomTypeMap[strtolower($room_type)] ?? strtolower($room_type);
error_log("Mapped room type: $db_room_type");

// Basic validation
if (empty($arrival) || empty($departure) || $guests < 1 || empty($room_type) || empty($payment_method)) {
    error_log("Validation failed: Missing required fields");
    $_SESSION['booking_error'] = "Please fill in all required fields correctly.";
    header("Location: dashboard.php");
    exit;
}

// Validate dates
$today = date('Y-m-d');
if ($arrival < $today) {
    error_log("Validation failed: Arrival date in past");
    $_SESSION['booking_error'] = "Arrival date cannot be in the past.";
    header("Location: dashboard.php");
    exit;
}

if ($departure <= $arrival) {
    error_log("Validation failed: Departure not after arrival");
    $_SESSION['booking_error'] = "Departure date must be after arrival date.";
    header("Location: dashboard.php");
    exit;
}

// Calculate nights
function calculateNights($checkIn, $checkOut) {
    $start = new DateTime($checkIn);
    $end = new DateTime($checkOut);
    return $start->diff($end)->days;
}

$nights = calculateNights($arrival, $departure);
error_log("Nights calculated: $nights");

if ($nights <= 0) {
    $_SESSION['booking_error'] = "Invalid booking duration.";
    header("Location: dashboard.php");
    exit;
}

try {
    $pdo->beginTransaction();

    // DEBUG: Check what rooms exist in database
    $debugStmt = $pdo->query("SELECT id, room_number, room_type, status, capacity, price_per_night FROM rooms WHERE is_active = 1");
    $debugRooms = $debugStmt->fetchAll();
    error_log("Active rooms in database: " . count($debugRooms));
    foreach ($debugRooms as $r) {
        error_log("Room: {$r['room_number']} - Type: {$r['room_type']} - Status: {$r['status']} - Price: {$r['price_per_night']}");
    }

    // Check if user already has conflicting bookings
    $userConflictStmt = $pdo->prepare("
        SELECT COUNT(*) FROM bookings 
        WHERE user_id = ? 
        AND status IN ('confirmed', 'checked_in', 'pending')
        AND check_in < ? 
        AND check_out > ?
    ");
    $userConflictStmt->execute([$_SESSION['user_id'], $departure, $arrival]);
    $userHasConflict = $userConflictStmt->fetchColumn() > 0;
    error_log("User has conflicting bookings: " . ($userHasConflict ? 'YES' : 'NO'));

    if ($userHasConflict) {
        $pdo->rollBack();
        $_SESSION['booking_error'] = "You already have a booking that overlaps with these dates. Please check your existing bookings.";
        header("Location: dashboard.php");
        exit;
    }

    // SIMPLE APPROACH: Find an available room
    error_log("Looking for available rooms...");
    
    // First, get all rooms that are marked as 'available' and have sufficient capacity
    $roomStmt = $pdo->prepare("
        SELECT r.*
        FROM rooms r
        WHERE r.is_active = 1 
          AND r.status = 'available'
          AND r.capacity >= ?
          AND (
              LOWER(r.room_type) = LOWER(?) 
              OR LOWER(r.room_type) LIKE ?
          )
        ORDER BY r.price_per_night
    ");
    
    $searchLike = '%' . str_replace(' ', '%', $db_room_type) . '%';
    $roomStmt->execute([$guests, $db_room_type, $searchLike]);
    $potentialRooms = $roomStmt->fetchAll();
    
    error_log("Found " . count($potentialRooms) . " potential rooms with matching type and status='available'");
    
    // Now check each potential room for date conflicts
    $availableRoom = null;
    foreach ($potentialRooms as $potentialRoom) {
        // Check if this room has any conflicting bookings
        $conflictStmt = $pdo->prepare("
            SELECT COUNT(*) FROM bookings
            WHERE room_id = ?
            AND status NOT IN ('cancelled', 'checked_out', 'no_show')
            AND check_in < ?
            AND check_out > ?
        ");
        $conflictStmt->execute([$potentialRoom['id'], $departure, $arrival]);
        $conflictCount = $conflictStmt->fetchColumn();
        
        error_log("Room {$potentialRoom['room_number']} has $conflictCount conflicting bookings");
        
        if ($conflictCount == 0) {
            $availableRoom = $potentialRoom;
            error_log("Found available room: {$potentialRoom['room_number']}");
            break;
        }
    }
    
    // If no room found with matching type, try any available room
    if (!$availableRoom) {
        error_log("No rooms of requested type available, trying any room type");
        
        $roomStmt = $pdo->prepare("
            SELECT r.*
            FROM rooms r
            WHERE r.is_active = 1 
              AND r.status = 'available'
              AND r.capacity >= ?
            ORDER BY r.price_per_night
        ");
        
        $roomStmt->execute([$guests]);
        $potentialRooms = $roomStmt->fetchAll();
        
        foreach ($potentialRooms as $potentialRoom) {
            $conflictStmt = $pdo->prepare("
                SELECT COUNT(*) FROM bookings
                WHERE room_id = ?
                AND status NOT IN ('cancelled', 'checked_out', 'no_show')
                AND check_in < ?
                AND check_out > ?
            ");
            $conflictStmt->execute([$potentialRoom['id'], $departure, $arrival]);
            $conflictCount = $conflictStmt->fetchColumn();
            
            if ($conflictCount == 0) {
                $availableRoom = $potentialRoom;
                error_log("Found available room (any type): {$potentialRoom['room_number']}");
                break;
            }
        }
    }

    if (!$availableRoom) {
        $pdo->rollBack();
        
        // Check if there are any rooms at all
        $anyRoomStmt = $pdo->query("SELECT COUNT(*) FROM rooms WHERE is_active = 1");
        $anyRoom = $anyRoomStmt->fetchColumn();
        
        if ($anyRoom == 0) {
            $_SESSION['booking_error'] = "No rooms are currently available in the system. Please contact management.";
        } else {
            $_SESSION['booking_error'] = "Sorry, no rooms are available for your selected dates. Please try different dates.";
        }
        
        header("Location: dashboard.php");
        exit;
    }

    $roomId = $availableRoom['id'];
    $room_number = $availableRoom['room_number'];
    $price_per_night = $availableRoom['price_per_night'];
    
    error_log("Selected room: ID=$roomId, Number=$room_number, Type={$availableRoom['room_type']}, Price=$price_per_night");

    // Calculate total price
    $totalPrice = $price_per_night * $nights;
    error_log("Total price calculated: $totalPrice (₱$price_per_night × $nights nights)");

    // Insert booking - USING CORRECT COLUMN NAMES from your schema
    error_log("Inserting booking record...");
    $insert = $pdo->prepare("
        INSERT INTO bookings 
        (user_id, room_id, room_type, check_in, check_out, guests, total_price, status, special_requests, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?, NOW())
    ");
    
    $insertResult = $insert->execute([
        $_SESSION['user_id'],
        $roomId,
        $room_type, // Store the original selected room type
        $arrival,   // check_in (with underscore)
        $departure, // check_out (with underscore)
        $guests,
        $totalPrice,
        $special_requests
    ]);
    
    if (!$insertResult) {
        $errorInfo = $insert->errorInfo();
        error_log("PDO Error Info: " . print_r($errorInfo, true));
        throw new Exception("Failed to insert booking: " . ($errorInfo[2] ?? 'Unknown error'));
    }

    $booking_id = $pdo->lastInsertId();
    error_log("Booking created with ID: $booking_id");

    // Insert payment record
    error_log("Inserting payment record...");
    $paymentStmt = $pdo->prepare("
        INSERT INTO payments 
        (booking_id, user_id, amount, payment_method, payment_status, created_at)
        VALUES (?, ?, ?, ?, 'pending', NOW())
    ");
    $paymentResult = $paymentStmt->execute([
        $booking_id,
        $_SESSION['user_id'],
        $totalPrice,
        $payment_method
    ]);
    
    if (!$paymentResult) {
        $errorInfo = $paymentStmt->errorInfo();
        error_log("Payment PDO Error Info: " . print_r($errorInfo, true));
        throw new Exception("Failed to insert payment: " . ($errorInfo[2] ?? 'Unknown error'));
    }
    
    error_log("Payment record created");

    // Add to booking history
    error_log("Adding booking history...");
    $historyStmt = $pdo->prepare("
        INSERT INTO booking_history (booking_id, user_id, action, old_value, new_value, notes)
        VALUES (?, ?, 'created', NULL, 'pending', 'Booking created via online form')
    ");
    $historyStmt->execute([$booking_id, $_SESSION['user_id']]);

    // Update room status to 'booked'
    error_log("Updating room status to 'booked'...");
    $updateRoom = $pdo->prepare("UPDATE rooms SET status = 'booked' WHERE id = ?");
    $updateRoom->execute([$roomId]);

    // Update room availability calendar
    error_log("Updating room availability calendar...");
    $currentDate = new DateTime($arrival);
    $endDate = new DateTime($departure);
    $interval = new DateInterval('P1D');
    $availabilityCount = 0;
    
    while ($currentDate < $endDate) {
        $dateStr = $currentDate->format('Y-m-d');
        
        // Check if entry exists
        $checkAvail = $pdo->prepare("SELECT id FROM room_availability WHERE room_id = ? AND date = ?");
        $checkAvail->execute([$roomId, $dateStr]);
        
        if ($checkAvail->fetch()) {
            // Update existing
            $availStmt = $pdo->prepare("
                UPDATE room_availability 
                SET is_available = 0, booking_id = ?, status = 'booked'
                WHERE room_id = ? AND date = ?
            ");
            $availStmt->execute([$booking_id, $roomId, $dateStr]);
        } else {
            // Insert new
            $availStmt = $pdo->prepare("
                INSERT INTO room_availability (room_id, date, is_available, booking_id, status)
                VALUES (?, ?, 0, ?, 'booked')
            ");
            $availStmt->execute([$roomId, $dateStr, $booking_id]);
        }
        
        $availabilityCount++;
        $currentDate->add($interval);
    }
    error_log("Updated $availabilityCount days in availability calendar");

    $pdo->commit();
    error_log("Transaction committed successfully");

    // Create notification for user
    if (function_exists('createNotification')) {
        createNotification($pdo, $_SESSION['user_id'], 'booking', 'Booking Submitted', 
            "Your booking request for Room $room_number ($nights nights) has been submitted and is pending approval.", 
            'my-bookings.php');
    }

    $_SESSION['booking_success'] = "Booking request submitted successfully! Booking ID: #$booking_id for Room $room_number. Total: ₱" . number_format($totalPrice, 2);
    
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("PDOException: " . $e->getMessage());
    error_log("Error Code: " . $e->getCode());
    error_log("File: " . $e->getFile() . " Line: " . $e->getLine());
    $_SESSION['booking_error'] = "Database error: " . $e->getMessage();
    
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Exception: " . $e->getMessage());
    $_SESSION['booking_error'] = "Error: " . $e->getMessage();
}

header("Location: dashboard.php");
exit;
?>