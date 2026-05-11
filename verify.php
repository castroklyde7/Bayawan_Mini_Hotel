<?php
session_start();
require_once 'config.php';

// Redirect if no pending verification
if (!isset($_SESSION['pending_email'])) {
    header("Location: register.php");
    exit;
}

$email   = $_SESSION['pending_email'];
$message = '';
$resend_message = '';

$pdo = getPDO(); // ← assuming you added getPDO() in config.php as recommended earlier

// Handle form submission (verify code)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['verify'])) {
    $code = trim($_POST['code'] ?? '');

    if (!preg_match('/^\d{6}$/', $code)) {
        $message = "Please enter a valid 6-digit code.";
    } else {
        $stmt = $pdo->prepare("
            SELECT id, role, verification_expires
            FROM users 
            WHERE email = ? 
              AND verification_code = ?
              AND is_verified = 0
        ");
        $stmt->execute([$email, $code]);
        $user = $stmt->fetch();

        if ($user) {
            if (strtotime($user['verification_expires']) < time()) {
                $message = "This code has expired. Please request a new one.";
            } else {
                // Verify success
                $pdo->prepare("
                    UPDATE users 
                    SET is_verified = 1, 
                        verification_code = NULL, 
                        verification_expires = NULL,
                        last_login = NOW()
                    WHERE id = ?
                ")->execute([$user['id']]);

                $_SESSION['user_id'] = $user['id'];
                $_SESSION['role']   = $user['role'];
                unset($_SESSION['pending_email']);

                session_regenerate_id(true);

                header("Location: dashboard.php");
                exit;
            }
        } else {
            $message = "Invalid or already used code.";
        }
    }
}

// Handle resend (only via POST – safer)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['resend'])) {
    $can_resend = (!isset($_SESSION['last_resend']) || (time() - $_SESSION['last_resend'] > 60));

    if ($can_resend) {
        $new_code   = sprintf("%06d", random_int(100000, 999999));
        $expires    = date('Y-m-d H:i:s', time() + 1800); // 30 min

        $stmt = $pdo->prepare("
            UPDATE users 
            SET verification_code = ?, 
                verification_expires = ?
            WHERE email = ? AND is_verified = 0
        ");
        $stmt->execute([$new_code, $expires, $email]);

        if ($stmt->rowCount() > 0) {
            // TODO: send email here
            // send_verification_email($email, $new_code);

            $_SESSION['last_resend'] = time();
            $resend_message = "New code sent to your email.";
        } else {
            $resend_message = "Cannot resend — please try registering again.";
        }
    } else {
        $remaining = 60 - (time() - $_SESSION['last_resend']);
        $resend_message = "Wait {$remaining} seconds before resending.";
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Verify Email - Cebu Mini Hotel</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root {
      --primary: #e67e22;
      --primary-dark: #d35400;
      --primary-light: #f39c12;
      --secondary: #2c3e50;
      --secondary-dark: #1a252f;
      --secondary-light: #34495e;
      --success: #27ae60;
      --danger: #e74c3c;
      --warning: #f39c12;
      --info: #3498db;
      --light: #f8f9fa;
      --dark: #2c3e50;
    }
    
    body {
      background: linear-gradient(135deg, rgba(0,0,0,0.7) 0%, rgba(0,0,0,0.5) 100%), 
                  url('pics/front3.jpg') center/cover no-repeat fixed;
      min-height: 100vh;
      font-family: 'Inter', sans-serif;
      display: flex;
      align-items: center;
      justify-content: center;
      margin: 0;
      padding: 20px;
    }
    
    .verification-card {
      background: rgba(255, 255, 255, 0.95);
      backdrop-filter: blur(10px);
      border: none;
      border-radius: 30px;
      box-shadow: 0 30px 60px rgba(0,0,0,0.3);
      overflow: hidden;
      width: 100%;
      max-width: 500px;
      animation: fadeInUp 0.6s ease;
    }
    
    @keyframes fadeInUp {
      from {
        opacity: 0;
        transform: translateY(30px);
      }
      to {
        opacity: 1;
        transform: translateY(0);
      }
    }
    
    .verification-header {
      background: linear-gradient(135deg, var(--secondary), var(--secondary-light));
      color: white;
      padding: 2rem 2rem 1.5rem;
      text-align: center;
      border-bottom: 4px solid var(--primary);
    }
    
    .verification-header .icon {
      font-size: 3.5rem;
      color: var(--primary);
      margin-bottom: 1rem;
      filter: drop-shadow(0 10px 15px rgba(0,0,0,0.2));
    }
    
    .verification-header h2 {
      font-weight: 800;
      font-size: 2rem;
      margin-bottom: 0.5rem;
      letter-spacing: -0.5px;
    }
    
    .verification-header p {
      opacity: 0.9;
      font-size: 0.95rem;
      margin: 0;
    }
    
    .verification-body {
      padding: 2.5rem 2rem;
    }
    
    .email-info {
      background: rgba(230, 126, 34, 0.1);
      border-radius: 16px;
      padding: 1.2rem;
      text-align: center;
      margin-bottom: 2rem;
      border: 1px dashed var(--primary);
    }
    
    .email-info i {
      color: var(--primary);
      font-size: 1.2rem;
      margin-right: 8px;
    }
    
    .email-info strong {
      color: var(--primary-dark);
      font-size: 1.1rem;
      background: white;
      padding: 0.3rem 1rem;
      border-radius: 50px;
      display: inline-block;
      margin-top: 0.5rem;
      border: 1px solid var(--primary-light);
    }
    
    .code-container {
      display: flex;
      justify-content: center;
      gap: 10px;
      margin-bottom: 1.5rem;
    }
    
    .code-input {
      width: 70px;
      height: 80px;
      text-align: center;
      font-size: 2.5rem;
      font-weight: 700;
      font-family: monospace;
      border: 2px solid #e0e0e0;
      border-radius: 16px;
      background: white;
      color: var(--secondary);
      transition: all 0.3s ease;
    }
    
    .code-input:focus {
      border-color: var(--primary);
      box-shadow: 0 0 0 4px rgba(230, 126, 34, 0.2);
      outline: none;
    }
    
    .code-input:not(:placeholder-shown) {
      border-color: var(--primary);
    }
    
    .timer-container {
      background: var(--light);
      border-radius: 50px;
      padding: 0.8rem;
      margin: 1.5rem 0;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 10px;
    }
    
    .timer {
      color: var(--primary);
      font-weight: 700;
      font-size: 1.2rem;
    }
    
    .btn-verify {
      background: linear-gradient(135deg, var(--primary), var(--primary-dark));
      color: white;
      border: none;
      border-radius: 16px;
      padding: 1rem;
      font-weight: 700;
      font-size: 1.1rem;
      width: 100%;
      transition: all 0.3s ease;
      box-shadow: 0 8px 20px rgba(230, 126, 34, 0.3);
    }
    
    .btn-verify:hover:not(:disabled) {
      transform: translateY(-3px);
      box-shadow: 0 15px 30px rgba(230, 126, 34, 0.4);
    }
    
    .btn-verify:disabled {
      opacity: 0.6;
      cursor: not-allowed;
    }
    
    .btn-resend {
      background: transparent;
      border: 2px solid var(--primary);
      color: var(--primary);
      border-radius: 50px;
      padding: 0.5rem 1.5rem;
      font-weight: 600;
      transition: all 0.3s ease;
    }
    
    .btn-resend:hover:not(:disabled) {
      background: var(--primary);
      color: white;
      transform: translateY(-2px);
      box-shadow: 0 5px 15px rgba(230, 126, 34, 0.3);
    }
    
    .btn-resend:disabled {
      opacity: 0.5;
      cursor: not-allowed;
    }
    
    .back-link {
      color: var(--gray-600);
      text-decoration: none;
      font-size: 0.95rem;
      transition: color 0.3s ease;
    }
    
    .back-link:hover {
      color: var(--primary);
    }
    
    .back-link i {
      transition: transform 0.3s ease;
    }
    
    .back-link:hover i {
      transform: translateX(-3px);
    }
    
    .alert {
      border-radius: 16px;
      border: none;
      padding: 1rem;
      font-weight: 500;
    }
    
    .alert-success {
      background: rgba(39, 174, 96, 0.15);
      color: #27ae60;
      border-left: 4px solid #27ae60;
    }
    
    .alert-danger {
      background: rgba(231, 76, 60, 0.15);
      color: #e74c3c;
      border-left: 4px solid #e74c3c;
    }
    
    .alert-warning {
      background: rgba(243, 156, 18, 0.15);
      color: #f39c12;
      border-left: 4px solid #f39c12;
    }
    
    .alert-info {
      background: rgba(52, 152, 219, 0.15);
      color: #3498db;
      border-left: 4px solid #3498db;
    }
    
    .digit-boxes {
      display: flex;
      justify-content: center;
      gap: 10px;
      margin: 2rem 0;
    }
    
    .digit-box {
      width: 60px;
      height: 70px;
      border: 2px solid #e0e0e0;
      border-radius: 16px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 2rem;
      font-weight: 700;
      color: var(--primary);
      background: white;
      transition: all 0.3s ease;
    }
    
    .digit-box.filled {
      border-color: var(--primary);
      transform: scale(1.05);
      box-shadow: 0 5px 15px rgba(230, 126, 34, 0.2);
    }
    
    @media (max-width: 576px) {
      .verification-body {
        padding: 1.5rem;
      }
      
      .code-input {
        width: 50px;
        height: 60px;
        font-size: 2rem;
      }
      
      .digit-box {
        width: 45px;
        height: 55px;
        font-size: 1.5rem;
      }
    }
  </style>
</head>
<body>

<div class="verification-card">
  <div class="verification-header">
    <div class="icon">
      <i class="bi bi-envelope-check-fill"></i>
    </div>
    <h2>Verify Email</h2>
    <p>Please check your inbox for the verification code</p>
  </div>

  <div class="verification-body">
    
    <div class="email-info">
      <i class="bi bi-envelope-fill"></i> Code sent to<br>
      <strong><?= htmlspecialchars($email) ?></strong>
    </div>

    <?php if ($resend_message): ?>
      <div class="alert <?= str_contains($resend_message, 'sent') ? 'alert-success' : 'alert-warning' ?> mb-4">
        <i class="bi <?= str_contains($resend_message, 'sent') ? 'bi-check-circle-fill' : 'bi-exclamation-triangle-fill' ?> me-2"></i>
        <?= htmlspecialchars($resend_message) ?>
      </div>
    <?php endif; ?>

    <?php if ($message): ?>
      <div class="alert alert-danger mb-4">
        <i class="bi bi-exclamation-circle-fill me-2"></i>
        <?= htmlspecialchars($message) ?>
      </div>
    <?php endif; ?>

    <form method="post" id="verificationForm">
      
      <!-- Visual digit boxes (for show) -->
      <div class="digit-boxes" id="digitBoxes">
        <div class="digit-box" data-index="0">-</div>
        <div class="digit-box" data-index="1">-</div>
        <div class="digit-box" data-index="2">-</div>
        <div class="digit-box" data-index="3">-</div>
        <div class="digit-box" data-index="4">-</div>
        <div class="digit-box" data-index="5">-</div>
      </div>
      
      <!-- Hidden input for actual code -->
      <div class="mb-4 text-center">
        <input 
          type="text" 
          name="code" 
          id="codeInput" 
          class="form-control code-input text-center" 
          maxlength="6" 
          pattern="\d{6}" 
          inputmode="numeric" 
          required 
          placeholder="000000"
          style="opacity: 0; height: 0; padding: 0; margin: 0; position: absolute;"
        >
        
        <!-- Fake input field that users will actually type into -->
        <div class="d-flex justify-content-center">
          <input 
            type="text" 
            id="fakeInput" 
            class="form-control code-input text-center" 
            maxlength="6" 
            placeholder="000000"
            autofocus
          >
        </div>
        
        <div class="timer-container mt-3">
          <i class="bi bi-clock-history text-primary"></i>
          <span class="timer" id="timer">30:00</span>
          <span class="text-muted small">remaining</span>
        </div>
        
        <small class="text-muted">
          <i class="bi bi-info-circle me-1"></i>
          Enter the 6-digit code sent to your email
        </small>
      </div>

      <button type="submit" name="verify" class="btn-verify mb-3" id="verifyBtn">
        <i class="bi bi-check-lg me-2"></i>Verify Account
      </button>
      
      <div class="d-flex justify-content-between align-items-center">
        <form method="post" class="d-inline">
          <button type="submit" name="resend" class="btn-resend" id="resendBtn">
            <i class="bi bi-arrow-repeat me-1"></i>Resend Code
          </button>
        </form>
        
        <a href="register.php" class="back-link">
          <i class="bi bi-arrow-left me-1"></i>Back
        </a>
      </div>
    </form>

  </div>
</div>

<script>
  // Get elements
  const fakeInput = document.getElementById('fakeInput');
  const realInput = document.getElementById('codeInput');
  const digitBoxes = document.querySelectorAll('.digit-box');
  const verifyBtn = document.getElementById('verifyBtn');
  const timerDisplay = document.getElementById('timer');
  
  // Timer functionality (30 minutes)
  let timeLeft = 30 * 60; // 30 minutes in seconds
  const expiryTime = <?= isset($_SESSION['last_resend']) ? (time() + 1800 - $_SESSION['last_resend']) : 1800 ?>;
  
  function updateTimer() {
    if (timeLeft <= 0) {
      timerDisplay.textContent = 'Expired';
      timerDisplay.style.color = '#e74c3c';
      verifyBtn.disabled = true;
      return;
    }
    
    const minutes = Math.floor(timeLeft / 60);
    const seconds = timeLeft % 60;
    timerDisplay.textContent = `${minutes.toString().padStart(2, '0')}:${seconds.toString().padStart(2, '0')}`;
    timerDisplay.style.color = timeLeft < 300 ? '#e74c3c' : '#e67e22'; // Red if less than 5 minutes
    timeLeft--;
  }
  
  // Start timer
  timeLeft = expiryTime;
  setInterval(updateTimer, 1000);
  
  // Sync fake input with real input and update digit boxes
  fakeInput.addEventListener('input', function(e) {
    let value = this.value.replace(/\D/g, '').slice(0, 6);
    this.value = value;
    realInput.value = value;
    
    // Update digit boxes
    const digits = value.split('');
    digitBoxes.forEach((box, index) => {
      if (digits[index]) {
        box.textContent = digits[index];
        box.classList.add('filled');
      } else {
        box.textContent = '-';
        box.classList.remove('filled');
      }
    });
    
    // Auto-submit if 6 digits entered
    if (value.length === 6) {
      // Optional: auto-submit after a small delay
      setTimeout(() => {
        document.getElementById('verificationForm').submit();
      }, 500);
    }
  });
  
  // Handle paste event
  fakeInput.addEventListener('paste', function(e) {
    e.preventDefault();
    const pastedText = (e.clipboardData || window.clipboardData).getData('text');
    const digits = pastedText.replace(/\D/g, '').slice(0, 6);
    this.value = digits;
    realInput.value = digits;
    
    // Update digit boxes
    digits.split('').forEach((digit, index) => {
      if (digit && digitBoxes[index]) {
        digitBoxes[index].textContent = digit;
        digitBoxes[index].classList.add('filled');
      }
    });
    
    // Fill remaining boxes with dashes
    for (let i = digits.length; i < 6; i++) {
      digitBoxes[i].textContent = '-';
      digitBoxes[i].classList.remove('filled');
    }
  });
  
  // Prevent form submission if code is not complete
  document.getElementById('verificationForm').addEventListener('submit', function(e) {
    if (realInput.value.length !== 6) {
      e.preventDefault();
      alert('Please enter the complete 6-digit code');
    }
  });
  
  // Resend button cooldown
  <?php if (isset($_SESSION['last_resend'])): ?>
    const lastResend = <?= $_SESSION['last_resend'] ?>;
    const now = <?= time() ?>;
    const timeSinceResend = now - lastResend;
    const resendBtn = document.getElementById('resendBtn');
    
    if (timeSinceResend < 60) {
      const waitTime = 60 - timeSinceResend;
      resendBtn.disabled = true;
      resendBtn.innerHTML = `<i class="bi bi-hourglass-split me-1"></i>Wait ${waitTime}s`;
      
      const interval = setInterval(() => {
        const currentWait = Math.ceil(60 - (Date.now()/1000 - lastResend));
        if (currentWait <= 0) {
          clearInterval(interval);
          resendBtn.disabled = false;
          resendBtn.innerHTML = '<i class="bi bi-arrow-repeat me-1"></i>Resend Code';
        } else {
          resendBtn.innerHTML = `<i class="bi bi-hourglass-split me-1"></i>Wait ${currentWait}s`;
        }
      }, 1000);
    }
  <?php endif; ?>
</script>

</body>
</html>