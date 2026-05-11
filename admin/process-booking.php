<?php
// /project1/admin/process-booking.php - Admin booking management
require_once '../config.php';
require_once 'functions.php';

// Only allow admin access
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    $_SESSION['error'] = "Unauthorized access.";
    header("Location: ../login.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: bookings.php");
    exit;
}

$action = $_POST['action'] ?? '';

try {
    switch ($action) {
        case 'create':
            // Create new booking for guest
            $user_id = (int)($_POST['user_id'] ?? 0);
            $room_id = (int)($_POST['room_id'] ?? 0);
            $check_in = $_POST['check_in'] ?? '';
            $check_out = $_POST['check_out'] ?? '';
            $guests = (int)($_POST['guests'] ?? 1);
            $room_type = $_POST['room_type'] ?? '';
            $total_price = (float)($_POST['total_price'] ?? 0);
            $payment_method = $_POST['payment_method'] ?? 'cash';
            $notes = trim($_POST['notes'] ?? '');

            // Validate
            if (!$user_id || !$room_id || !$check_in || !$check_out || !$room_type) {
                throw new Exception("Missing required fields");
            }

            // Check room availability
            if (!isRoomAvailable($pdo, $room_id, $check_in, $check_out)) {
                throw new Exception("Room is not available for selected dates");
            }

            $pdo->beginTransaction();

            // Insert booking
            $stmt = $pdo->prepare("
                INSERT INTO bookings 
                (user_id, room_id, room_type, check_in, check_out, guests, total_price, status, notes, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'confirmed', ?, NOW())
            ");
            $stmt->execute([$user_id, $room_id, $room_type, $check_in, $check_out, $guests, $total_price, $notes]);
            $booking_id = $pdo->lastInsertId();

            // Insert payment record
            $stmt = $pdo->prepare("
                INSERT INTO payments (booking_id, user_id, amount, payment_method, payment_status, created_at)
                VALUES (?, ?, ?, ?, 'paid', NOW())
            ");
            $stmt->execute([$booking_id, $user_id, $total_price, $payment_method]);

            // Update room status
            $pdo->prepare("UPDATE rooms SET status = 'booked' WHERE id = ?")->execute([$room_id]);

            // Add to booking history
            $pdo->prepare("
                INSERT INTO booking_history (booking_id, user_id, action, notes)
                VALUES (?, ?, 'created', 'Booking created by admin')
            ")->execute([$booking_id, $_SESSION['user_id']]);

            // Notify guest
            createNotification($pdo, $user_id, 'booking', 'Booking Confirmed', 
                "Your booking #$booking_id has been created by our staff.", 'my-bookings.php');

            $pdo->commit();

            $_SESSION['success'] = "Booking #$booking_id created successfully";
            break;

        case 'edit':
            // Edit existing booking
            $booking_id = (int)($_POST['booking_id'] ?? 0);
            $check_in = $_POST['check_in'] ?? '';
            $check_out = $_POST['check_out'] ?? '';
            $guests = (int)($_POST['guests'] ?? 1);
            $total_price = (float)($_POST['total_price'] ?? 0);
            $notes = trim($_POST['notes'] ?? '');

            if (!$booking_id) {
                throw new Exception("Invalid booking ID");
            }

            $pdo->beginTransaction();

            // Get current booking
            $stmt = $pdo->prepare("SELECT room_id, status FROM bookings WHERE id = ?");
            $stmt->execute([$booking_id]);
            $booking = $stmt->fetch();

            if (!$booking) {
                throw new Exception("Booking not found");
            }

            // Check availability if dates changed
            $stmt = $pdo->prepare("SELECT check_in, check_out FROM bookings WHERE id = ?");
            $stmt->execute([$booking_id]);
            $current = $stmt->fetch();

            if ($current['check_in'] != $check_in || $current['check_out'] != $check_out) {
                if (!isRoomAvailable($pdo, $booking['room_id'], $check_in, $check_out, $booking_id)) {
                    throw new Exception("Room is not available for selected dates");
                }
            }

            // Update booking
            $stmt = $pdo->prepare("
                UPDATE bookings 
                SET check_in = ?, check_out = ?, guests = ?, total_price = ?, notes = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$check_in, $check_out, $guests, $total_price, $notes, $booking_id]);

            // Add to history
            $pdo->prepare("
                INSERT INTO booking_history (booking_id, user_id, action, notes)
                VALUES (?, ?, 'modified', 'Booking updated by admin')
            ")->execute([$booking_id, $_SESSION['user_id']]);

            $pdo->commit();

            $_SESSION['success'] = "Booking #$booking_id updated successfully";
            break;

        case 'update_status':
            // Quick status update
            $booking_id = (int)($_POST['booking_id'] ?? 0);
            $status = $_POST['status'] ?? '';

            if (!$booking_id || !$status) {
                throw new Exception("Missing required fields");
            }

            $pdo->beginTransaction();

            // Get current booking
            $stmt = $pdo->prepare("SELECT room_id, user_id, status FROM bookings WHERE id = ?");
            $stmt->execute([$booking_id]);
            $booking = $stmt->fetch();

            if (!$booking) {
                throw new Exception("Booking not found");
            }

            $old_status = $booking['status'];

            // Update status
            $stmt = $pdo->prepare("UPDATE bookings SET status = ?, updated_at = NOW() WHERE id = ?");
            $stmt->execute([$status, $booking_id]);

            // Update room status based on booking status
            if ($status === 'checked_in') {
                $pdo->prepare("UPDATE rooms SET status = 'occupied' WHERE id = ?")->execute([$booking['room_id']]);
            } elseif ($status === 'checked_out' || $status === 'cancelled') {
                $pdo->prepare("UPDATE rooms SET status = 'available' WHERE id = ?")->execute([$booking['room_id']]);
            }

            // Add to history
            $pdo->prepare("
                INSERT INTO booking_history (booking_id, user_id, action, old_value, new_value, notes)
                VALUES (?, ?, ?, ?, ?, 'Status updated by admin')
            ")->execute([$booking_id, $_SESSION['user_id'], $status, $old_status, $status]);

            // Notify guest
            $messages = [
                'confirmed' => "Your booking #$booking_id has been confirmed",
                'cancelled' => "Your booking #$booking_id has been cancelled",
                'checked_in' => "You have been checked in",
                'checked_out' => "Thank you for staying with us"
            ];

            if (isset($messages[$status])) {
                createNotification($pdo, $booking['user_id'], 'booking', 'Booking Updated', 
                    $messages[$status] . " for booking #$booking_id", 'my-bookings.php');
            }

            $pdo->commit();

            $_SESSION['success'] = "Booking #$booking_id status updated to $status";
            break;

        case 'delete':
            // Delete booking
            $booking_id = (int)($_POST['booking_id'] ?? 0);

            if (!$booking_id) {
                throw new Exception("Invalid booking ID");
            }

            $pdo->beginTransaction();

            // Get booking details
            $stmt = $pdo->prepare("SELECT room_id, user_id FROM bookings WHERE id = ?");
            $stmt->execute([$booking_id]);
            $booking = $stmt->fetch();

            // Delete related records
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

            // Free up the room
            if ($booking) {
                $pdo->prepare("UPDATE rooms SET status = 'available' WHERE id = ?")->execute([$booking['room_id']]);
            }

            // Delete booking
            $pdo->prepare("DELETE FROM bookings WHERE id = ?")->execute([$booking_id]);

            $pdo->commit();

            $_SESSION['success'] = "Booking #$booking_id deleted successfully";
            break;

        case 'add_payment':
            // Add payment to booking
            $booking_id = (int)($_POST['booking_id'] ?? 0);
            $amount = (float)($_POST['amount'] ?? 0);
            $payment_method = $_POST['payment_method'] ?? 'cash';

            if (!$booking_id || $amount <= 0) {
                throw new Exception("Invalid payment data");
            }

            // Get booking details
            $stmt = $pdo->prepare("SELECT user_id FROM bookings WHERE id = ?");
            $stmt->execute([$booking_id]);
            $booking = $stmt->fetch();

            if (!$booking) {
                throw new Exception("Booking not found");
            }

            $pdo->prepare("
                INSERT INTO payments (booking_id, user_id, amount, payment_method, payment_status, paid_at, created_at)
                VALUES (?, ?, ?, ?, 'paid', NOW(), NOW())
            ")->execute([$booking_id, $booking['user_id'], $amount, $payment_method]);

            $_SESSION['success'] = "Payment of " . formatCurrency($amount) . " added to booking #$booking_id";
            break;

        default:
            throw new Exception("Invalid action");
    }

} catch (Exception $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['error'] = $e->getMessage();
}

// Redirect back
header("Location: " . ($_POST['redirect'] ?? 'bookings.php'));
exit;
?>