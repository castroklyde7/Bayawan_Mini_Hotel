<?php
// admin/booking-action.php
require_once '../config.php';
require_once 'functions.php'; // Admin-specific functions

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    $_SESSION['booking_flash'] = ['type' => 'danger', 'message' => "Unauthorized access."];
    header("Location: ../login.php");
    exit;
}

$booking_id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$action     = $_GET['action'] ?? $_POST['action'] ?? '';

if ($booking_id <= 0 || empty($action)) {
    $_SESSION['booking_flash'] = ['type' => 'danger', 'message' => "Invalid request."];
    header("Location: bookings.php");
    exit;
}

try {
    $pdo->beginTransaction();

    // Fetch current booking with details
    $stmt = $pdo->prepare("
        SELECT b.*, r.room_number, r.id as room_id, u.full_name as guest_name, u.id as user_id 
        FROM bookings b 
        LEFT JOIN rooms r ON b.room_id = r.id 
        LEFT JOIN users u ON b.user_id = u.id
        WHERE b.id = ?
    ");
    $stmt->execute([$booking_id]);
    $booking = $stmt->fetch();

    if (!$booking) {
        $pdo->rollBack();
        $_SESSION['booking_flash'] = ['type' => 'danger', 'message' => "Booking #$booking_id not found."];
        header("Location: bookings.php");
        exit;
    }

    $room_id    = (int)$booking['room_id'];
    $user_id    = (int)$booking['user_id'];
    $old_status = $booking['status'];
    $room_label = $booking['room_number'] ?? "Room #$room_id";

    // Handle delete action
    if ($action === 'delete') {
        // Delete in correct order (child tables first)
        $pdo->prepare("DELETE FROM review_reports WHERE review_id IN (SELECT id FROM reviews WHERE booking_id = ?)")->execute([$booking_id]);
        $pdo->prepare("DELETE FROM review_votes WHERE review_id IN (SELECT id FROM reviews WHERE booking_id = ?)")->execute([$booking_id]);
        $pdo->prepare("DELETE FROM reviews WHERE booking_id = ?")->execute([$booking_id]);
        $pdo->prepare("DELETE FROM food_orders WHERE booking_id = ?")->execute([$booking_id]);
        $pdo->prepare("DELETE FROM payments WHERE booking_id = ?")->execute([$booking_id]);
        $pdo->prepare("DELETE FROM room_change_requests WHERE booking_id = ?")->execute([$booking_id]);
        $pdo->prepare("DELETE FROM stay_extensions WHERE booking_id = ?")->execute([$booking_id]);
        $pdo->prepare("DELETE FROM booking_history WHERE booking_id = ?")->execute([$booking_id]);
        $pdo->prepare("DELETE FROM room_availability WHERE booking_id = ?")->execute([$booking_id]);
        $pdo->prepare("DELETE FROM notifications WHERE message LIKE ?")->execute(["%#$booking_id%"]);
        $pdo->prepare("DELETE FROM bookings WHERE id = ?")->execute([$booking_id]);

        $pdo->commit();
        logActivity($pdo, $_SESSION['user_id'], 'booking_deleted', "Booking #$booking_id deleted");
        $_SESSION['booking_flash'] = ['type' => 'success', 'message' => "Booking #$booking_id and all related records deleted successfully."];
        header("Location: bookings.php");
        exit;
    }

    // Map action to new status
    $statusMap = [
        'confirm'    => 'confirmed',
        'cancel'     => 'cancelled',
        'checkin'    => 'checked_in',
        'check_in'   => 'checked_in',
        'checkout'   => 'checked_out',
        'check_out'  => 'checked_out',
    ];

    if (!isset($statusMap[$action])) {
        $pdo->rollBack();
        $_SESSION['booking_flash'] = ['type' => 'danger', 'message' => "Invalid action: $action"];
        header("Location: bookings.php");
        exit;
    }

    $new_status = $statusMap[$action];

    // Validate status transitions
    $validTransitions = [
        'pending'     => ['confirmed', 'cancelled'],
        'confirmed'   => ['checked_in', 'cancelled'],
        'checked_in'  => ['checked_out'],
        'checked_out' => [],
        'cancelled'   => [],
        'no_show'     => []
    ];

    if (!in_array($new_status, $validTransitions[$old_status] ?? [])) {
        $pdo->rollBack();
        $_SESSION['booking_flash'] = [
            'type'    => 'danger',
            'message' => "Cannot change booking #$booking_id from " . ucfirst(str_replace('_', ' ', $old_status)) . " to " . ucfirst(str_replace('_', ' ', $new_status)) . "."
        ];
        header("Location: bookings.php");
        exit;
    }

    // Update booking status with timestamps
    if ($new_status === 'checked_in') {
        $pdo->prepare("UPDATE bookings SET status = 'checked_in', checked_in_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$booking_id]);
        // Update room status
        if ($room_id) {
            $pdo->prepare("UPDATE rooms SET status = 'occupied' WHERE id = ?")->execute([$room_id]);
        }
    } elseif ($new_status === 'checked_out') {
        $pdo->prepare("UPDATE bookings SET status = 'checked_out', checked_out_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$booking_id]);
        // Update room status to cleaning
        if ($room_id) {
            $pdo->prepare("UPDATE rooms SET status = 'cleaning', last_cleaned = CURDATE() WHERE id = ?")->execute([$room_id]);
        }
    } elseif ($new_status === 'cancelled') {
        $pdo->prepare("UPDATE bookings SET status = 'cancelled', updated_at = NOW() WHERE id = ?")->execute([$booking_id]);
        // Free up the room
        if ($room_id) {
            $pdo->prepare("UPDATE rooms SET status = 'available' WHERE id = ?")->execute([$room_id]);
        }
        // Remove from room_availability
        $pdo->prepare("DELETE FROM room_availability WHERE booking_id = ?")->execute([$booking_id]);
    } else {
        $pdo->prepare("UPDATE bookings SET status = ?, updated_at = NOW() WHERE id = ?")->execute([$new_status, $booking_id]);
    }

    // Add to booking history
    $historyNotes = [
        'confirmed'   => 'Booking confirmed by admin',
        'cancelled'   => 'Booking cancelled by admin',
        'checked_in'  => 'Guest checked in',
        'checked_out' => 'Guest checked out',
    ];

    $historyStmt = $pdo->prepare("
        INSERT INTO booking_history (booking_id, user_id, action, old_value, new_value, notes)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $historyStmt->execute([
        $booking_id,
        $_SESSION['user_id'],
        $new_status,
        $old_status,
        $new_status,
        $historyNotes[$new_status] ?? "Status updated by admin"
    ]);

    // Create notification for guest
    $notifMessages = [
        'confirmed'   => "Your booking #$booking_id for $room_label has been confirmed! We look forward to welcoming you.",
        'cancelled'   => "Your booking #$booking_id has been cancelled. Please contact us if you have questions.",
        'checked_in'  => "You have been checked in successfully for booking #$booking_id. Enjoy your stay!",
        'checked_out' => "Thank you for staying with us! Your booking #$booking_id is now complete. Please leave a review.",
    ];

    $notifLinks = [
        'confirmed'   => 'my-bookings.php',
        'cancelled'   => 'my-bookings.php',
        'checked_in'  => 'dashboard.php',
        'checked_out' => 'reviews.php',
    ];

    $notifTitles = [
        'confirmed'   => 'Booking Confirmed',
        'cancelled'   => 'Booking Cancelled',
        'checked_in'  => 'Check-in Successful',
        'checked_out' => 'Check-out Successful',
    ];

    if (isset($notifMessages[$new_status])) {
        createNotification(
            $pdo,
            $user_id,
            'booking',
            $notifTitles[$new_status] ?? 'Booking Updated',
            $notifMessages[$new_status],
            $notifLinks[$new_status] ?? 'my-bookings.php'
        );
    }

    // Log activity
    logActivity($pdo, $_SESSION['user_id'], 'booking_status_changed', 
        "Booking #$booking_id status changed from $old_status to $new_status");

    $pdo->commit();

    $_SESSION['booking_flash'] = [
        'type'    => 'success',
        'message' => "Booking #$booking_id " . ($new_status === 'checked_in' ? 'checked in' : ($new_status === 'checked_out' ? 'checked out' : ucfirst($new_status))) . " successfully."
    ];

} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log("Booking action error: " . $e->getMessage());
    $_SESSION['booking_flash'] = ['type' => 'danger', 'message' => "Error: " . $e->getMessage()];
}

header("Location: bookings.php");
exit;
?>