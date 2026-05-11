<?php
require_once 'config.php';

if (isset($_SESSION['user_id'])) {
    header("Location: dashboard.php");
    exit;
}

$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email      = trim($_POST['email'] ?? '');
    $password   = $_POST['password'] ?? '';
    $full_name  = trim($_POST['full_name'] ?? '');
    $agree      = isset($_POST['agree_terms']) ? true : false;

    if (!$agree) {
        $message = "You must agree to the Terms and Conditions to register.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $message = "Invalid email format.";
    } elseif (strlen($password) < 6) {
        $message = "Password must be at least 6 characters.";
    } else {
        // Check if email exists
        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            $message = "Email already registered.";
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $code = sprintf("%06d", mt_rand(0, 999999));
            $expires = date('Y-m-d H:i:s', time() + 1800);

            $stmt = $pdo->prepare("
                INSERT INTO users (email, password, full_name, verification_code, verification_expires)
                VALUES (?, ?, ?, ?, ?)
            ");
            if ($stmt->execute([$email, $hash, $full_name, $code, $expires])) {
                require_once 'send_verification_email.php';
                sendVerificationEmail($email, $full_name, $code);

                $_SESSION['pending_email'] = $email;
                header("Location: verify.php");
                exit;
            } else {
                $message = "Registration failed. Try again.";
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Register - Bayawan Mini Hotel</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <style>
    :root {
      --primary: #e67e22;
      --dark: #2c3e50;
      --light-bg: rgba(255, 255, 255, 0.95);
      --success: #27ae60;
      --danger: #e74c3c;
    }
    body {
      background: linear-gradient(rgba(0,0,0,0.6), rgba(0,0,0,0.6)),
                  url('pics/new.jpg') center/cover no-repeat fixed;
      min-height: 100vh;
      display: flex;
      align-items: center;
      font-family: 'Segoe UI', sans-serif;
      padding: 20px 0;
    }
    .register-container {
      max-width: 650px;
      margin: 0 auto;
      width: 100%;
      padding: 20px;
    }
    .register-card {
      background: var(--light-bg);
      backdrop-filter: blur(10px);
      border: none;
      border-radius: 24px;
      box-shadow: 0 20px 60px rgba(0,0,0,0.3);
      overflow: hidden;
      animation: slideUp 0.5s ease;
    }
    @keyframes slideUp {
      from { opacity: 0; transform: translateY(20px); }
      to { opacity: 1; transform: translateY(0); }
    }
    .register-header {
      background: linear-gradient(135deg, var(--dark), #34495e);
      color: white;
      padding: 2rem 1.5rem;
      text-align: center;
      border-bottom: 4px solid var(--primary);
    }
    .register-header h4 {
      margin: 0;
      font-size: 1.8rem;
      font-weight: 700;
    }
    .register-header p {
      margin: 0.5rem 0 0;
      opacity: 0.9;
      font-size: 0.9rem;
    }
    .register-body {
      padding: 2rem;
    }
    .form-label {
      font-weight: 600;
      color: var(--dark);
      font-size: 0.9rem;
      margin-bottom: 0.3rem;
    }
    .form-label i {
      color: var(--primary);
      margin-right: 6px;
    }
    .form-control {
      border-radius: 12px;
      padding: 0.75rem 1rem;
      border: 1px solid rgba(0,0,0,0.1);
      transition: all 0.3s ease;
    }
    .form-control:focus {
      border-color: var(--primary);
      box-shadow: 0 0 0 0.25rem rgba(230, 126, 34, 0.25);
    }
    .input-group-text {
      background: white;
      border-radius: 12px 0 0 12px;
      border: 1px solid rgba(0,0,0,0.1);
      border-right: none;
    }
    .input-group .form-control {
      border-radius: 0 12px 12px 0;
    }
    .btn-register {
      background: linear-gradient(135deg, var(--primary), #d35400);
      border: none;
      color: white;
      padding: 0.75rem;
      font-weight: 600;
      border-radius: 12px;
      transition: all 0.3s ease;
      margin-top: 0.5rem;
    }
    .btn-register:hover:not(:disabled) {
      transform: translateY(-2px);
      box-shadow: 0 8px 20px rgba(230, 126, 34, 0.4);
    }
    .btn-register:disabled {
      opacity: 0.6;
      cursor: not-allowed;
    }
    .register-footer {
      text-align: center;
      margin-top: 1.5rem;
      padding-top: 1.5rem;
      border-top: 1px solid rgba(0,0,0,0.1);
    }
    .register-footer a {
      color: var(--primary);
      text-decoration: none;
      font-weight: 600;
      transition: all 0.3s ease;
    }
    .register-footer a:hover {
      color: #d35400;
      text-decoration: underline;
    }
    .alert-custom {
      border-radius: 12px;
      border-left: 4px solid var(--danger);
      background: rgba(220, 53, 69, 0.1);
      color: #721c24;
      padding: 1rem;
      margin-bottom: 1.5rem;
      display: flex;
      align-items: center;
      gap: 10px;
    }
    .alert-custom i {
      font-size: 1.2rem;
      color: var(--danger);
    }
    .hotel-brand {
      text-align: center;
      margin-bottom: 1.5rem;
    }
    .hotel-brand h2 {
      color: white;
      font-weight: 700;
      text-shadow: 2px 2px 4px rgba(0,0,0,0.3);
    }
    .hotel-brand p {
      color: rgba(255,255,255,0.8);
    }
    .password-toggle {
      position: absolute;
      right: 15px;
      top: 50%;
      transform: translateY(-50%);
      cursor: pointer;
      color: #666;
      z-index: 10;
    }
    .password-toggle:hover {
      color: var(--primary);
    }
    
    /* Terms Box Styling */
    .terms-box {
      max-height: 400px;
      overflow-y: auto;
      border: 1px solid rgba(0,0,0,0.1);
      padding: 1.2rem;
      background: rgba(255,255,255,0.95);
      border-radius: 12px;
      font-size: 0.85rem;
      margin-bottom: 1rem;
      scrollbar-width: thin;
      scrollbar-color: var(--primary) #f1f1f1;
      line-height: 1.6;
    }
    .terms-box::-webkit-scrollbar {
      width: 8px;
    }
    .terms-box::-webkit-scrollbar-track {
      background: #f1f1f1;
      border-radius: 10px;
    }
    .terms-box::-webkit-scrollbar-thumb {
      background: var(--primary);
      border-radius: 10px;
    }
    .terms-box h6 {
      color: var(--dark);
      font-weight: 700;
      font-size: 1rem;
      margin-bottom: 0.8rem;
      border-bottom: 2px solid var(--primary);
      padding-bottom: 0.5rem;
    }
    .terms-box h5 {
      color: var(--primary);
      font-weight: 600;
      font-size: 0.9rem;
      margin-top: 1rem;
      margin-bottom: 0.5rem;
    }
    .terms-box ul, .terms-box ol {
      padding-left: 1.2rem;
      margin-bottom: 0.8rem;
    }
    .terms-box li {
      margin-bottom: 0.3rem;
    }
    .terms-box li strong {
      color: var(--primary);
    }
    .terms-box hr {
      margin: 0.8rem 0;
      border-top: 1px dashed rgba(0,0,0,0.1);
    }
    .terms-box .section-icon {
      margin-right: 8px;
      color: var(--primary);
    }
    
    .form-check {
      padding-left: 1.8rem;
    }
    .form-check-input {
      border-radius: 4px;
      border: 2px solid rgba(0,0,0,0.2);
      transition: all 0.2s ease;
    }
    .form-check-input:checked {
      background-color: var(--primary);
      border-color: var(--primary);
    }
    .form-check-input:focus {
      box-shadow: 0 0 0 0.25rem rgba(230, 126, 34, 0.25);
      border-color: var(--primary);
    }
    .form-check-label {
      font-size: 0.9rem;
      color: var(--dark);
    }
    .form-check-label strong {
      color: var(--primary);
    }
    
    /* Password strength indicator */
    .password-strength {
      height: 4px;
      background: #e0e0e0;
      border-radius: 2px;
      margin-top: 5px;
      overflow: hidden;
    }
    .password-strength-bar {
      height: 100%;
      width: 0;
      transition: width 0.3s ease;
    }
    .strength-weak { background: #e74c3c; width: 33.33%; }
    .strength-medium { background: #f39c12; width: 66.66%; }
    .strength-strong { background: #27ae60; width: 100%; }
    .strength-text {
      font-size: 0.75rem;
      margin-top: 2px;
      display: block;
    }
    
    .developer-credit {
      text-align: center;
      margin-top: 1.5rem;
      color: rgba(255,255,255,0.6);
      font-size: 0.85rem;
      border-top: 1px solid rgba(255,255,255,0.2);
      padding-top: 1rem;
    }
    .developer-credit i {
      color: #e74c3c;
      font-size: 0.8rem;
    }
    .developer-credit strong {
      color: var(--primary);
      font-weight: 600;
    }
  </style>
</head>
<body>

<div class="container">
  <div class="register-container">
    
    <!-- Hotel Brand -->
    <div class="hotel-brand">
      <h2><i class="bi bi-building me-2"></i>BAYAWAN MINI HOTEL</h2>
      <p>Create your account to start booking</p>
    </div>

    <!-- Register Card -->
    <div class="register-card">
      <div class="register-header">
        <h4>Create Account</h4>
        <p>Join us and enjoy exclusive benefits</p>
      </div>
      
      <div class="register-body">
        
        <?php if ($message): ?>
          <div class="alert-custom">
            <i class="bi bi-exclamation-triangle-fill"></i>
            <span><?= htmlspecialchars($message) ?></span>
          </div>
        <?php endif; ?>

        <form method="post" id="registerForm">

          <!-- Full Name Field -->
          <div class="mb-4">
            <label class="form-label">
              <i class="bi bi-person-fill"></i>Full Name
            </label>
            <div class="input-group">
              <span class="input-group-text"><i class="bi bi-person"></i></span>
              <input type="text" name="full_name" class="form-control" 
                     placeholder="Enter your full name" required>
            </div>
          </div>

          <!-- Email Field -->
          <div class="mb-4">
            <label class="form-label">
              <i class="bi bi-envelope-fill"></i>Email Address
            </label>
            <div class="input-group">
              <span class="input-group-text"><i class="bi bi-envelope"></i></span>
              <input type="email" name="email" class="form-control" 
                     placeholder="Enter your email" required>
            </div>
          </div>

          <!-- Password Field with Strength Meter -->
          <div class="mb-4">
            <label class="form-label">
              <i class="bi bi-lock-fill"></i>Password
            </label>
            <div class="position-relative">
              <div class="input-group">
                <span class="input-group-text"><i class="bi bi-key"></i></span>
                <input type="password" name="password" id="password" class="form-control" 
                       placeholder="Create a password (min. 6 characters)" 
                       required minlength="6" onkeyup="checkPasswordStrength()">
              </div>
              <i class="bi bi-eye-slash password-toggle" id="togglePassword" 
                 onclick="togglePasswordVisibility()"></i>
            </div>
            <div class="password-strength mt-2">
              <div class="password-strength-bar" id="strengthBar"></div>
            </div>
            <small class="text-muted" id="strengthText">Enter a password</small>
          </div>

          <!-- Terms & Conditions - Tailored to the System -->
          <div class="mb-4">
            <label class="form-label">
              <i class="bi bi-file-text-fill"></i>Terms & Conditions
            </label>
            <div class="terms-box">
              <h6>BAYAWAN MINI HOTEL - TERMS OF SERVICE</h6>
              <p><small class="text-muted">Last updated: <?= date('F d, Y') ?></small></p>

              <p>Welcome to Bayawan Mini Hotel Management System. By registering an account, you agree to these Terms of Service.</p>

              <h5><i class="bi bi-person-plus section-icon"></i>1. USER ACCOUNT</h5>
              <ul>
                <li>You must provide accurate, complete, and current information during registration.</li>
                <li>You are solely responsible for maintaining the confidentiality of your account credentials.</li>
                <li>You agree to notify hotel staff immediately of any unauthorized use of your account.</li>
                <li>Bayawan Mini Hotel reserves the right to suspend or terminate accounts that violate these terms.</li>
              </ul>

              <h5><i class="bi bi-calendar-check section-icon"></i>2. BOOKING & RESERVATION POLICY</h5>
              <ul>
                <li>All room reservations are subject to availability at the time of booking.</li>
                <li>Room rates are displayed in Philippine Pesos (₱ PHP) and include applicable taxes.</li>
                <li>Check-in time: <strong>2:00 PM</strong> | Check-out time: <strong>12:00 PM (Noon)</strong></li>
                <li>Early check-in and late check-out requests are subject to availability and may incur additional charges.</li>
                <li>A valid government-issued ID is required upon check-in for identity verification.</li>
              </ul>

              <h5><i class="bi bi-cash-stack section-icon"></i>3. PAYMENT TERMS</h5>
              <ul>
                <li>Accepted payment methods: <strong>Cash on Arrival, GCash, Bank Transfer</strong></li>
                <li>For online bookings, a payment record is created with "pending" status until payment is confirmed.</li>
                <li>Room rates are charged according to the selected room type and number of nights.</li>
                <li>Additional charges (food orders, room extensions, etc.) will be added to your booking total.</li>
                <li>All transactions are processed securely in compliance with Philippine banking regulations.</li>
              </ul>

              <h5><i class="bi bi-x-circle section-icon"></i>4. CANCELLATION & REFUND POLICY</h5>
              <ul>
                <li><strong>Standard Rate:</strong> Free cancellation up to 48 hours before check-in.</li>
                <li>Cancellations within 48 hours of check-in will incur a one-night charge.</li>
                <li><strong>No-Show Policy:</strong> Failure to arrive on scheduled check-in date will result in full charges for the entire booking.</li>
                <li>Refunds, when applicable, will be processed within 7-14 business days to the original payment method.</li>
                <li>To cancel a booking, please use the "My Bookings" section in your dashboard or contact hotel staff.</li>
              </ul>

              <h5><i class="bi bi-egg-fried section-icon"></i>5. FOOD & BEVERAGE ORDERS</h5>
              <ul>
                <li>Food orders can only be placed while you are <strong>actively checked in</strong> to a room.</li>
                <li>Orders are processed based on availability and preparation times shown on the menu.</li>
                <li>Special dietary requests or allergies should be noted in the "Special Instructions" field.</li>
                <li>Food order payments are processed separately and can be paid online or upon delivery.</li>
                <li>For alcoholic beverages, you confirm that you are of legal drinking age (18+ in the Philippines).</li>
              </ul>

              <h5><i class="bi bi-door-closed section-icon"></i>6. STAY EXTENSIONS & ROOM CHANGES</h5>
              <ul>
                <li>Stay extension requests are subject to room availability and require staff approval.</li>
                <li>Additional costs for extensions will be calculated based on the current room rate.</li>
                <li>Room change requests are reviewed by staff and must be approved before moving to the new room.</li>
                <li>Approved room changes may affect your total price if the new room has a different rate.</li>
                <li>You will receive notifications about the status of your extension and room change requests.</li>
              </ul>

              <h5><i class="bi bi-chat-dots section-icon"></i>7. GUEST CONDUCT & LIABILITY</h5>
              <ul>
                <li>Guests are expected to behave respectfully towards hotel staff and other guests.</li>
                <li>Any damage to hotel property caused by guests will be charged to the guest's account.</li>
                <li>Smoking is strictly prohibited in all indoor areas. A cleaning fee will be charged for violations.</li>
                <li>The hotel is not liable for loss, theft, or damage to personal belongings. Please secure valuables.</li>
              </ul>

              <h5><i class="bi bi-star section-icon"></i>8. REVIEWS & FEEDBACK</h5>
              <ul>
                <li>Guests may submit reviews and ratings after checking out from their stay.</li>
                <li>Reviews are subject to admin approval before being publicly visible.</li>
                <li>Feedback submissions help us improve our services and will be reviewed by management.</li>
                <li>Offensive or inappropriate reviews will be removed without notice.</li>
              </ul>

              <h5><i class="bi bi-shield-lock section-icon"></i>9. PRIVACY & DATA PROTECTION</h5>
              <ul>
                <li>We collect and process personal data in accordance with the <strong>Data Privacy Act of 2012 (RA 10173)</strong>.</li>
                <li>Your information is used for reservation management, communication, and service improvement.</li>
                <li>We do not sell or share your personal information with third parties.</li>
                <li>You have the right to access, correct, or request deletion of your personal data by contacting us.</li>
              </ul>

              <h5><i class="bi bi-megaphone section-icon"></i>10. NOTIFICATIONS & COMMUNICATIONS</h5>
              <ul>
                <li>By registering, you agree to receive notifications about your bookings, payments, and promotions.</li>
                <li>You can manage your notification preferences in your account settings.</li>
                <li>Important booking-related notifications cannot be disabled as they are necessary for service delivery.</li>
              </ul>

              <h5><i class="bi bi-arrow-left-right section-icon"></i>11. MODIFICATIONS TO TERMS</h5>
              <ul>
                <li>Bayawan Mini Hotel reserves the right to modify these Terms at any time without prior notice.</li>
                <li>Continued use of our services after changes constitutes acceptance of the modified terms.</li>
                <li>Material changes will be communicated via email or dashboard notifications.</li>
              </ul>

              <h5><i class="bi bi-gavel section-icon"></i>12. GOVERNING LAW</h5>
              <ul>
                <li>These Terms shall be governed by the laws of the <strong>Republic of the Philippines</strong>.</li>
                <li>Any disputes shall be subject to the exclusive jurisdiction of the courts of <strong>Bayawan City, Negros Oriental, Philippines</strong>.</li>
              </ul>

              <h5><i class="bi bi-telephone section-icon"></i>13. CONTACT INFORMATION</h5>
              <ul>
                <li>📧 Email: <strong>bayawanminihotel@gmail.com</strong></li>
                <li>📞 Phone: <strong>+63 977 022 2489</strong></li>
                <li>📍 Address: <strong>Bayawan City, Negros Oriental, Philippines</strong></li>
              </ul>

              <hr>
              <p class="text-center"><em>By checking the box below, you acknowledge that you have read, understood, and agree to be bound by these Terms and Conditions.</em></p>
            </div>

            <div class="form-check">
              <input 
                class="form-check-input" 
                type="checkbox" 
                name="agree_terms" 
                id="agreeTerms" 
                required
                onchange="document.getElementById('registerBtn').disabled = !this.checked;"
              >
              <label class="form-check-label" for="agreeTerms">
                I have read and agree to the <strong>Terms and Conditions</strong> of Bayawan Mini Hotel *
              </label>
            </div>
          </div>

          <!-- Register Button -->
          <button 
            type="submit" 
            id="registerBtn" 
            class="btn btn-register w-100" 
            disabled
          >
            <i class="bi bi-person-plus me-2"></i>Create Account
          </button>

        </form>

        <!-- Footer Links -->
        <div class="register-footer">
          <p class="mb-2">Already have an account?</p>
          <a href="login.php" class="btn btn-outline-primary w-100">
            <i class="bi bi-box-arrow-in-right me-2"></i>Sign In
          </a>
          
          <!-- Back to Home Link -->
          <div class="mt-3">
            <a href="index.php" class="text-muted small">
              <i class="bi bi-arrow-left me-1"></i>Back to Home
            </a>
          </div>
        </div>
      </div>
    </div>

    <!-- Developer Credit -->
    <div class="developer-credit">
        <i class="bi bi-code-slash me-1"></i> 
        Developed by <strong>Klyde M Castro</strong> 
        <?= date("Y") ?> • 
        <i class="bi bi-telephone-fill me-1" style="font-size: 0.9rem;"></i> 0977 022 2489
    </div>

  </div>
</div>

<script>
// Toggle password visibility
function togglePasswordVisibility() {
    const passwordInput = document.getElementById('password');
    const toggleIcon = document.getElementById('togglePassword');
    
    if (passwordInput.type === 'password') {
        passwordInput.type = 'text';
        toggleIcon.classList.remove('bi-eye-slash');
        toggleIcon.classList.add('bi-eye');
    } else {
        passwordInput.type = 'password';
        toggleIcon.classList.remove('bi-eye');
        toggleIcon.classList.add('bi-eye-slash');
    }
}

// Password strength checker
function checkPasswordStrength() {
    const password = document.getElementById('password').value;
    const strengthBar = document.getElementById('strengthBar');
    const strengthText = document.getElementById('strengthText');
    
    strengthBar.classList.remove('strength-weak', 'strength-medium', 'strength-strong');
    
    if (password.length === 0) {
        strengthBar.style.width = '0';
        strengthText.textContent = 'Enter a password';
        strengthText.style.color = '#666';
    } else if (password.length < 6) {
        strengthBar.classList.add('strength-weak');
        strengthText.textContent = 'Too short (min. 6 characters)';
        strengthText.style.color = '#e74c3c';
    } else {
        const hasNumbers = /\d/.test(password);
        const hasLetters = /[a-zA-Z]/.test(password);
        const hasSpecial = /[!@#$%^&*(),.?":{}|<>]/.test(password);
        
        if (password.length >= 8 && hasNumbers && hasLetters && hasSpecial) {
            strengthBar.classList.add('strength-strong');
            strengthText.textContent = 'Strong password';
            strengthText.style.color = '#27ae60';
        } else if (password.length >= 6 && ((hasNumbers && hasLetters) || (hasLetters && hasSpecial))) {
            strengthBar.classList.add('strength-medium');
            strengthText.textContent = 'Medium strength';
            strengthText.style.color = '#f39c12';
        } else {
            strengthBar.classList.add('strength-weak');
            strengthText.textContent = 'Weak password (add numbers & special chars)';
            strengthText.style.color = '#e74c3c';
        }
    }
}

// Floating label effect
document.querySelectorAll('.form-control').forEach(input => {
    input.addEventListener('focus', function() {
        const inputGroupText = this.parentElement?.querySelector('.input-group-text');
        if (inputGroupText) inputGroupText.style.borderColor = '#e67e22';
    });
    input.addEventListener('blur', function() {
        const inputGroupText = this.parentElement?.querySelector('.input-group-text');
        if (inputGroupText) inputGroupText.style.borderColor = 'rgba(0,0,0,0.1)';
    });
});
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>