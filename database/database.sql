-- ═══════════════════════════════════════════════════════════════════
--  BAYAWAN MINI HOTEL - COMPLETE DATABASE
--  Safe to import from phpMyAdmin top level (no database needed)
--  No triggers, no DELIMITER, fully functional
-- ═══════════════════════════════════════════════════════════════════

CREATE DATABASE IF NOT EXISTS auth_system
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE auth_system;

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS feedback_attachments;
DROP TABLE IF EXISTS feedback;
DROP TABLE IF EXISTS review_reports;
DROP TABLE IF EXISTS review_votes;
DROP TABLE IF EXISTS room_ratings;
DROP TABLE IF EXISTS reviews;
DROP TABLE IF EXISTS message_attachments;
DROP TABLE IF EXISTS messages;
DROP TABLE IF EXISTS notifications;
DROP TABLE IF EXISTS food_payments;
DROP TABLE IF EXISTS food_orders;
DROP TABLE IF EXISTS food_menu;
DROP TABLE IF EXISTS payments;
DROP TABLE IF EXISTS daily_occupancy;
DROP TABLE IF EXISTS room_availability;
DROP TABLE IF EXISTS stay_extensions;
DROP TABLE IF EXISTS room_change_requests;
DROP TABLE IF EXISTS booking_history;
DROP TABLE IF EXISTS bookings;
DROP TABLE IF EXISTS rooms;
DROP TABLE IF EXISTS users;

SET FOREIGN_KEY_CHECKS = 1;

-- ─────────────────────────────────────────────
-- Users
-- ─────────────────────────────────────────────
CREATE TABLE users (
    id                   INT AUTO_INCREMENT PRIMARY KEY,
    email                VARCHAR(255) UNIQUE NOT NULL,
    password             VARCHAR(255) NOT NULL,
    full_name            VARCHAR(100) NOT NULL,
    phone                VARCHAR(20) DEFAULT NULL,
    address              TEXT DEFAULT NULL,
    role                 ENUM('guest','staff','admin') DEFAULT 'guest',
    is_verified          TINYINT(1) DEFAULT 0,
    verification_code    VARCHAR(6) DEFAULT NULL,
    verification_expires DATETIME DEFAULT NULL,
    created_at           TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_login           TIMESTAMP NULL DEFAULT NULL,
    profile_image        VARCHAR(500) DEFAULT NULL,
    INDEX idx_email (email),
    INDEX idx_role  (role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO users (email, password, full_name, role, is_verified, phone) VALUES
('bayawanminihotel@gmail.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Bayawan Mini Hotel Administrator', 'admin', 1, '+63 977 022 2489'),
('staffoffice@gmail.com',      '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Office Staff',                    'staff', 1, '+63 977 022 2490');

-- ─────────────────────────────────────────────
-- Rooms
-- ─────────────────────────────────────────────
CREATE TABLE rooms (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    room_number      VARCHAR(10) UNIQUE NOT NULL,
    room_type        ENUM('standard','deluxe','garden','tudor apartelle','swiss apartelle','mediterranean apartelle') NOT NULL,
    price_per_night  DECIMAL(10,2) NOT NULL,
    capacity         TINYINT UNSIGNED NOT NULL DEFAULT 2,
    description      TEXT DEFAULT NULL,
    amenities        VARCHAR(255) DEFAULT NULL,
    status           ENUM('available','occupied','maintenance','booked','cleaning') DEFAULT 'available',
    floor            TINYINT DEFAULT 1,
    has_wifi         BOOLEAN DEFAULT TRUE,
    has_tv           BOOLEAN DEFAULT TRUE,
    has_ac           BOOLEAN DEFAULT TRUE,
    has_minibar      BOOLEAN DEFAULT FALSE,
    is_active        TINYINT(1) DEFAULT 1,
    last_cleaned     DATE DEFAULT NULL,
    next_maintenance DATE DEFAULT NULL,
    created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_room_number (room_number),
    INDEX idx_status      (status),
    INDEX idx_room_type   (room_type),
    INDEX idx_occupancy   (status, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO rooms (room_number, room_type, price_per_night, capacity, description, amenities, floor, status, last_cleaned) VALUES
('G101', 'standard',                1800.00, 2, 'Cozy standard room with city view',    'WiFi, TV, AC, Private Bathroom',                 1, 'available', CURDATE()),
('G102', 'standard',                1800.00, 2, 'Cozy standard room with garden view',  'WiFi, TV, AC, Private Bathroom',                 1, 'available', CURDATE()),
('G103', 'standard',                1800.00, 2, 'Cozy standard room',                   'WiFi, TV, AC, Private Bathroom',                 1, 'available', CURDATE()),
('G201', 'deluxe',                  2300.00, 3, 'Spacious deluxe room with balcony',    'WiFi, TV, AC, Mini-bar, Private Bathroom',        2, 'available', CURDATE()),
('G202', 'deluxe',                  2300.00, 3, 'Spacious deluxe room',                 'WiFi, TV, AC, Mini-bar, Private Bathroom',        2, 'available', CURDATE()),
('G203', 'deluxe',                  2300.00, 3, 'Spacious deluxe room with ocean view', 'WiFi, TV, AC, Mini-bar, Private Bathroom',        2, 'available', CURDATE()),
('S301', 'garden',                  2300.00, 3, 'Room with garden access',              'WiFi, TV, AC, Garden View, Private Bathroom',     3, 'available', CURDATE()),
('S302', 'garden',                  2300.00, 3, 'Room with garden access',              'WiFi, TV, AC, Garden View, Private Bathroom',     3, 'available', CURDATE()),
('S401', 'tudor apartelle',         4600.00, 5, 'Luxurious Tudor style apartelle',      'WiFi, TV, AC, Kitchen, Living Room, 2 Bedrooms', 4, 'available', CURDATE()),
('S402', 'swiss apartelle',         4400.00, 4, 'Swiss style apartelle',                'WiFi, TV, AC, Kitchen, Living Room',              4, 'available', CURDATE()),
('S403', 'mediterranean apartelle', 4400.00, 4, 'Mediterranean style apartelle',        'WiFi, TV, AC, Kitchen, Living Room',              4, 'available', CURDATE());

-- ─────────────────────────────────────────────
-- Bookings
-- ─────────────────────────────────────────────
CREATE TABLE bookings (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    user_id          INT NOT NULL,
    room_id          INT NOT NULL,
    room_type        VARCHAR(100) DEFAULT NULL,
    check_in         DATE NOT NULL,
    check_out        DATE NOT NULL,
    guests           TINYINT UNSIGNED NOT NULL DEFAULT 1,
    total_price      DECIMAL(10,2) NOT NULL,
    status           ENUM('pending','confirmed','cancelled','checked_in','checked_out','no_show') DEFAULT 'pending',
    notes            TEXT DEFAULT NULL,
    special_requests TEXT DEFAULT NULL,
    created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    checked_in_at    TIMESTAMP NULL DEFAULT NULL,
    checked_out_at   TIMESTAMP NULL DEFAULT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE RESTRICT,
    INDEX idx_dates             (check_in, check_out),
    INDEX idx_status            (status),
    INDEX idx_user_id           (user_id),
    INDEX idx_room_id           (room_id),
    INDEX idx_room_type         (room_type),
    INDEX idx_current_occupancy (status, check_in, check_out)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Booking History
-- ─────────────────────────────────────────────
CREATE TABLE booking_history (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    user_id    INT NOT NULL,
    action     ENUM('created','confirmed','cancelled','checked_in','checked_out','room_changed','extended','modified','no_show') NOT NULL,
    old_value  TEXT DEFAULT NULL,
    new_value  TEXT DEFAULT NULL,
    notes      TEXT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE,
    INDEX idx_booking_id (booking_id),
    INDEX idx_user_id    (user_id),
    INDEX idx_action     (action),
    INDEX idx_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Room Change Requests
-- ─────────────────────────────────────────────
CREATE TABLE room_change_requests (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    booking_id        INT NOT NULL,
    user_id           INT NOT NULL,
    current_room_id   INT NOT NULL,
    requested_room_id INT NOT NULL,
    reason            TEXT DEFAULT NULL,
    status            ENUM('pending','approved','rejected','completed') DEFAULT 'pending',
    admin_notes       TEXT DEFAULT NULL,
    processed_by      INT DEFAULT NULL,
    created_at        TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    processed_at      TIMESTAMP NULL DEFAULT NULL,
    FOREIGN KEY (booking_id)        REFERENCES bookings(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id)           REFERENCES users(id)    ON DELETE CASCADE,
    FOREIGN KEY (current_room_id)   REFERENCES rooms(id)    ON DELETE RESTRICT,
    FOREIGN KEY (requested_room_id) REFERENCES rooms(id)    ON DELETE RESTRICT,
    FOREIGN KEY (processed_by)      REFERENCES users(id)    ON DELETE SET NULL,
    INDEX idx_booking_id (booking_id),
    INDEX idx_user_id    (user_id),
    INDEX idx_status     (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Stay Extensions
-- ─────────────────────────────────────────────
CREATE TABLE stay_extensions (
    id                 INT AUTO_INCREMENT PRIMARY KEY,
    booking_id         INT NOT NULL,
    user_id            INT NOT NULL,
    original_check_out DATE NOT NULL,
    new_check_out      DATE NOT NULL,
    days_extended      INT NOT NULL,
    additional_cost    DECIMAL(10,2) NOT NULL,
    reason             TEXT DEFAULT NULL,
    status             ENUM('pending','approved','rejected','completed') DEFAULT 'completed',
    approved_by        INT DEFAULT NULL,
    created_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    approved_at        TIMESTAMP NULL DEFAULT NULL,
    FOREIGN KEY (booking_id)  REFERENCES bookings(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id)     REFERENCES users(id)    ON DELETE CASCADE,
    FOREIGN KEY (approved_by) REFERENCES users(id)    ON DELETE SET NULL,
    INDEX idx_booking_id (booking_id),
    INDEX idx_user_id    (user_id),
    INDEX idx_dates      (original_check_out, new_check_out)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Room Availability Calendar
-- ─────────────────────────────────────────────
CREATE TABLE room_availability (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    room_id        INT NOT NULL,
    date           DATE NOT NULL,
    is_available   BOOLEAN DEFAULT TRUE,
    booking_id     INT DEFAULT NULL,
    price_override DECIMAL(10,2) DEFAULT NULL,
    status         ENUM('available','booked','occupied','maintenance','blocked') DEFAULT 'available',
    notes          TEXT DEFAULT NULL,
    FOREIGN KEY (room_id)    REFERENCES rooms(id)    ON DELETE CASCADE,
    FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE SET NULL,
    UNIQUE KEY unique_room_date (room_id, date),
    INDEX idx_date        (date),
    INDEX idx_room_id     (room_id),
    INDEX idx_status_date (status, date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Daily Occupancy Summary
-- ─────────────────────────────────────────────
CREATE TABLE daily_occupancy (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    date              DATE NOT NULL UNIQUE,
    total_rooms       INT NOT NULL,
    occupied_rooms    INT NOT NULL,
    available_rooms   INT NOT NULL,
    maintenance_rooms INT NOT NULL,
    occupancy_rate    DECIMAL(5,2) NOT NULL,
    revenue           DECIMAL(10,2) DEFAULT 0,
    check_ins         INT DEFAULT 0,
    check_outs        INT DEFAULT 0,
    created_at        TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_date (date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Payments
-- ─────────────────────────────────────────────
CREATE TABLE payments (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    booking_id       INT NULL,
    user_id          INT NOT NULL,
    amount           DECIMAL(10,2) NOT NULL,
    payment_method   ENUM('cash','gcash','bank_transfer','card','paypal') NOT NULL,
    payment_status   ENUM('pending','paid','refunded','failed','partial') DEFAULT 'pending',
    paid_at          TIMESTAMP NULL DEFAULT NULL,
    transaction_id   VARCHAR(100) DEFAULT NULL,
    reference_number VARCHAR(100) DEFAULT NULL,
    receipt_number   VARCHAR(100) DEFAULT NULL,
    notes            TEXT DEFAULT NULL,
    created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE SET NULL,
    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE,
    INDEX idx_booking_id     (booking_id),
    INDEX idx_user_id        (user_id),
    INDEX idx_payment_status (payment_status),
    INDEX idx_payment_method (payment_method),
    INDEX idx_paid_at        (paid_at),
    INDEX idx_transaction_id (transaction_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Food Menu
-- ─────────────────────────────────────────────
CREATE TABLE food_menu (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    category         ENUM('breakfast','lunch','dinner','beverages','snacks') NOT NULL,
    name             VARCHAR(100) NOT NULL,
    description      TEXT DEFAULT NULL,
    price            DECIMAL(10,2) NOT NULL,
    is_available     TINYINT(1) DEFAULT 1,
    image_url        VARCHAR(500) DEFAULT NULL,
    preparation_time INT DEFAULT 15,
    created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_category  (category),
    INDEX idx_available (is_available)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Food Orders
-- ─────────────────────────────────────────────
CREATE TABLE food_orders (
    id                   INT AUTO_INCREMENT PRIMARY KEY,
    user_id              INT NOT NULL,
    booking_id           INT NULL,
    food_name            VARCHAR(100) NOT NULL,
    quantity             INT DEFAULT 1,
    price                DECIMAL(10,2) NOT NULL,
    total_amount         DECIMAL(10,2) NOT NULL,
    order_status         ENUM('pending','preparing','served','cancelled') DEFAULT 'pending',
    special_instructions TEXT DEFAULT NULL,
    order_date           TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    served_at            TIMESTAMP NULL DEFAULT NULL,
    room_number          VARCHAR(10) DEFAULT NULL,
    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE,
    FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE SET NULL,
    INDEX idx_user_id      (user_id),
    INDEX idx_booking_id   (booking_id),
    INDEX idx_order_status (order_status),
    INDEX idx_order_date   (order_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Food Payments
-- ─────────────────────────────────────────────
CREATE TABLE food_payments (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    food_order_id INT NOT NULL,
    payment_id    INT NOT NULL,
    amount        DECIMAL(10,2) NOT NULL,
    FOREIGN KEY (food_order_id) REFERENCES food_orders(id) ON DELETE CASCADE,
    FOREIGN KEY (payment_id)    REFERENCES payments(id)    ON DELETE CASCADE,
    INDEX idx_food_order_id (food_order_id),
    INDEX idx_payment_id    (payment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Messages
-- ─────────────────────────────────────────────
CREATE TABLE messages (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    sender_id         INT NOT NULL,
    receiver_id       INT NOT NULL,
    subject           VARCHAR(255) NOT NULL,
    message           TEXT NOT NULL,
    is_read           TINYINT(1) DEFAULT 0,
    parent_message_id INT NULL,
    booking_id        INT NULL,
    created_at        TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (sender_id)         REFERENCES users(id)    ON DELETE CASCADE,
    FOREIGN KEY (receiver_id)       REFERENCES users(id)    ON DELETE CASCADE,
    FOREIGN KEY (parent_message_id) REFERENCES messages(id) ON DELETE CASCADE,
    FOREIGN KEY (booking_id)        REFERENCES bookings(id) ON DELETE SET NULL,
    INDEX idx_sender     (sender_id),
    INDEX idx_receiver   (receiver_id),
    INDEX idx_read       (is_read),
    INDEX idx_booking_id (booking_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Message Attachments
-- ─────────────────────────────────────────────
CREATE TABLE message_attachments (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    message_id  INT NOT NULL,
    file_name   VARCHAR(255) NOT NULL,
    file_path   VARCHAR(500) NOT NULL,
    file_size   INT DEFAULT NULL,
    file_type   VARCHAR(50) DEFAULT NULL,
    uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
    INDEX idx_message_id (message_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Notifications
-- ─────────────────────────────────────────────
CREATE TABLE notifications (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    user_id     INT NOT NULL,
    type        ENUM('booking','payment','food','message','system','promotion','review','check_in','check_out') NOT NULL,
    title       VARCHAR(255) NOT NULL,
    message     TEXT NOT NULL,
    link        VARCHAR(500) DEFAULT NULL,
    is_read     TINYINT(1) DEFAULT 0,
    is_archived TINYINT(1) DEFAULT 0,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    read_at     TIMESTAMP NULL DEFAULT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_user_id    (user_id),
    INDEX idx_user_read  (user_id, is_read),
    INDEX idx_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Reviews
-- ─────────────────────────────────────────────
CREATE TABLE reviews (
    id                 INT AUTO_INCREMENT PRIMARY KEY,
    booking_id         INT NOT NULL,
    user_id            INT NOT NULL,
    room_id            INT NOT NULL,
    rating             DECIMAL(2,1) NOT NULL,
    cleanliness_rating TINYINT NOT NULL,
    service_rating     TINYINT NOT NULL,
    value_rating       TINYINT NOT NULL,
    location_rating    TINYINT NOT NULL,
    comfort_rating     TINYINT NOT NULL,
    amenities_rating   TINYINT NOT NULL,
    title              VARCHAR(255) DEFAULT NULL,
    comment            TEXT NOT NULL,
    pros               TEXT DEFAULT NULL,
    cons               TEXT DEFAULT NULL,
    images             TEXT DEFAULT NULL,
    stay_date          DATE NOT NULL,
    room_type          VARCHAR(100) NOT NULL,
    is_approved        TINYINT(1) DEFAULT 0,
    is_featured        TINYINT(1) DEFAULT 0,
    is_verified        TINYINT(1) DEFAULT 1,
    helpful_votes      INT DEFAULT 0,
    not_helpful_votes  INT DEFAULT 0,
    staff_response     TEXT DEFAULT NULL,
    responded_by       INT DEFAULT NULL,
    responded_at       TIMESTAMP NULL DEFAULT NULL,
    created_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (booking_id)   REFERENCES bookings(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id)      REFERENCES users(id)    ON DELETE CASCADE,
    FOREIGN KEY (room_id)      REFERENCES rooms(id)    ON DELETE CASCADE,
    FOREIGN KEY (responded_by) REFERENCES users(id)    ON DELETE SET NULL,
    UNIQUE KEY unique_booking_review (booking_id),
    INDEX idx_user_id    (user_id),
    INDEX idx_room_id    (room_id),
    INDEX idx_rating     (rating),
    INDEX idx_approved   (is_approved),
    INDEX idx_featured   (is_featured),
    INDEX idx_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Review Votes
-- ─────────────────────────────────────────────
CREATE TABLE review_votes (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    review_id  INT NOT NULL,
    user_id    INT NOT NULL,
    vote_type  ENUM('helpful','not_helpful') NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (review_id) REFERENCES reviews(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE CASCADE,
    UNIQUE KEY unique_user_review_vote (review_id, user_id),
    INDEX idx_review_id (review_id),
    INDEX idx_user_id   (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Review Reports
-- ─────────────────────────────────────────────
CREATE TABLE review_reports (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    review_id    INT NOT NULL,
    user_id      INT NOT NULL,
    reason       ENUM('spam','inappropriate','offensive','fake','other') NOT NULL,
    comment      TEXT DEFAULT NULL,
    status       ENUM('pending','reviewed','dismissed') DEFAULT 'pending',
    processed_by INT DEFAULT NULL,
    processed_at TIMESTAMP NULL DEFAULT NULL,
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (review_id)    REFERENCES reviews(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id)      REFERENCES users(id)   ON DELETE CASCADE,
    FOREIGN KEY (processed_by) REFERENCES users(id)   ON DELETE SET NULL,
    INDEX idx_review_id (review_id),
    INDEX idx_status    (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Room Rating Aggregates
-- ─────────────────────────────────────────────
CREATE TABLE room_ratings (
    room_id             INT PRIMARY KEY,
    total_reviews       INT DEFAULT 0,
    average_rating      DECIMAL(3,2) DEFAULT 0,
    average_cleanliness DECIMAL(3,2) DEFAULT 0,
    average_service     DECIMAL(3,2) DEFAULT 0,
    average_value       DECIMAL(3,2) DEFAULT 0,
    average_location    DECIMAL(3,2) DEFAULT 0,
    average_comfort     DECIMAL(3,2) DEFAULT 0,
    average_amenities   DECIMAL(3,2) DEFAULT 0,
    last_updated        TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Feedback
-- ─────────────────────────────────────────────
CREATE TABLE feedback (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    user_id     INT DEFAULT NULL,
    name        VARCHAR(100) DEFAULT NULL,
    email       VARCHAR(255) DEFAULT NULL,
    type        ENUM('suggestion','complaint','compliment','question','other') NOT NULL,
    subject     VARCHAR(255) NOT NULL,
    message     TEXT NOT NULL,
    rating      TINYINT DEFAULT NULL,
    is_resolved TINYINT(1) DEFAULT 0,
    resolved_by INT DEFAULT NULL,
    resolved_at TIMESTAMP NULL DEFAULT NULL,
    admin_notes TEXT DEFAULT NULL,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id)     REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_user_id  (user_id),
    INDEX idx_type     (type),
    INDEX idx_resolved (is_resolved)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Feedback Attachments
-- ─────────────────────────────────────────────
CREATE TABLE feedback_attachments (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    feedback_id INT NOT NULL,
    file_name   VARCHAR(255) NOT NULL,
    file_path   VARCHAR(500) NOT NULL,
    file_size   INT DEFAULT NULL,
    file_type   VARCHAR(50) DEFAULT NULL,
    uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (feedback_id) REFERENCES feedback(id) ON DELETE CASCADE,
    INDEX idx_feedback_id (feedback_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────
-- Current Occupancy View
-- ─────────────────────────────────────────────
CREATE OR REPLACE VIEW current_occupancy AS
SELECT
    r.id          AS room_id,
    r.room_number,
    r.room_type,
    r.floor,
    CASE
        WHEN b.id IS NOT NULL AND b.status = 'checked_in'                             THEN 'occupied'
        WHEN b.id IS NOT NULL AND b.status = 'confirmed' AND b.check_in <= CURDATE()  THEN 'checking_in_today'
        WHEN b.id IS NOT NULL AND b.status = 'confirmed' AND b.check_in >  CURDATE() THEN 'reserved'
        ELSE r.status
    END           AS current_status,
    b.id          AS booking_id,
    u.full_name   AS guest_name,
    u.id          AS guest_id,
    b.check_in,
    b.check_out,
    b.guests,
    DATEDIFF(b.check_out, CURDATE()) AS nights_remaining,
    CASE
        WHEN b.check_out = CURDATE() THEN 'checking_out_today'
        WHEN b.check_out < CURDATE() THEN 'overdue'
        ELSE NULL
    END AS checkout_status
FROM rooms r
LEFT JOIN bookings b
    ON  r.id = b.room_id
    AND b.status IN ('confirmed','checked_in')
    AND b.check_in  <= CURDATE()
    AND b.check_out >= CURDATE()
LEFT JOIN users u ON b.user_id = u.id
WHERE r.is_active = 1;

-- ═══════════════════════════════════════════════════════════════════
--  Done!
--  admin : bayawanminihotel@gmail.com / password
--  staff : staffoffice@gmail.com      / password
-- ═══════════════════════════════════════════════════════════════════