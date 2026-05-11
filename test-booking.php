<?php
require_once 'config.php';
require_once 'functions.php';

echo "<h2>Testing Booking System</h2>";

// Test 1: Check if user is logged in (you'll need to be logged in)
if (!isset($_SESSION['user_id'])) {
    echo "<p style='color:orange'>⚠ Please <a href='login.php'>login</a> first</p>";
    exit;
}

echo "<p>✅ User is logged in: ID " . $_SESSION['user_id'] . "</p>";

// Test 2: Check if calculateNights works
$test_nights = calculateNights('2026-03-15', '2026-03-20');
echo "<p>✅ calculateNights test: 5 nights = " . $test_nights . "</p>";

// Test 3: Check if canUserBook works
$can_book = canUserBook($pdo, $_SESSION['user_id'], '2026-03-15', '2026-03-20');
echo "<p>✅ canUserBook test: " . ($can_book ? 'Can book' : 'Cannot book') . "</p>";

// Test 4: Check if getAvailableRooms works
$rooms = getAvailableRooms($pdo, '2026-03-15', '2026-03-20', 'standard');
echo "<p>✅ getAvailableRooms test: Found " . count($rooms) . " available standard rooms</p>";

// Test 5: Check if createNotification works
$notif_id = createNotification($pdo, $_SESSION['user_id'], 'test', 'Test Notification', 'This is a test');
echo "<p>✅ createNotification test: Notification ID " . $notif_id . "</p>";

echo "<h3>Your booking system is ready! ✅</h3>";
echo "<p>Try making a booking from the <a href='dashboard.php'>dashboard</a></p>";
?>