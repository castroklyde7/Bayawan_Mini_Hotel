<?php
require_once 'config.php';

if (isset($_SESSION['user_id'])) {
    header("Location: dashboard.php");
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if ($user && password_verify($password, $user['password'])) {

        if ($user['is_verified'] == 0) {
            $_SESSION['pending_email'] = $email;
            header("Location: verify.php");
            exit;
        }

        $_SESSION['user_id']   = $user['id'];
        $_SESSION['role']      = $user['role'];
        $_SESSION['full_name'] = $user['full_name'];

        $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")
            ->execute([$user['id']]);

        // Role-based smart redirect
        if ($user['role'] === 'admin') {
            header("Location: admin/index.php");
            exit;
        } elseif ($user['role'] === 'staff') {
            header("Location: admin/staff/index.php");
            exit;
        } else {
            header("Location: dashboard.php");
            exit;
        }

    } else {
        $error = "Invalid email or password.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Login - Bayawan Mini Hotel</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <style>
    :root {
      --primary: #e67e22;
      --dark: #2c3e50;
      --light-bg: rgba(255, 255, 255, 0.95);
    }
    body {
      background: linear-gradient(rgba(0,0,0,0.6), rgba(0,0,0,0.6)),
                  url('pics/new.jpg') center/cover no-repeat fixed;
      min-height: 100vh;
      display: flex;
      align-items: center;
      font-family: 'Segoe UI', sans-serif;
    }
    .login-container {
      max-width: 450px;
      margin: 0 auto;
      width: 100%;
      padding: 20px;
    }
    .login-card {
      background: var(--light-bg);
      backdrop-filter: blur(10px);
      border: none;
      border-radius: 24px;
      box-shadow: 0 20px 60px rgba(0,0,0,0.3);
      overflow: hidden;
      animation: slideUp 0.5s ease;
    }
    @keyframes slideUp {
      from {
        opacity: 0;
        transform: translateY(20px);
      }
      to {
        opacity: 1;
        transform: translateY(0);
      }
    }
    .login-header {
      background: linear-gradient(135deg, var(--dark), #34495e);
      color: white;
      padding: 2rem 1.5rem;
      text-align: center;
      border-bottom: 4px solid var(--primary);
    }
    .login-header h4 {
      margin: 0;
      font-size: 1.8rem;
      font-weight: 700;
    }
    .login-header p {
      margin: 0.5rem 0 0;
      opacity: 0.9;
      font-size: 0.9rem;
    }
    .login-body {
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
    .btn-login {
      background: linear-gradient(135deg, var(--primary), #d35400);
      border: none;
      color: white;
      padding: 0.75rem;
      font-weight: 600;
      border-radius: 12px;
      transition: all 0.3s ease;
      margin-top: 0.5rem;
    }
    .btn-login:hover {
      transform: translateY(-2px);
      box-shadow: 0 8px 20px rgba(230, 126, 34, 0.4);
    }
    .btn-login:active {
      transform: translateY(0);
    }
    .login-footer {
      text-align: center;
      margin-top: 1.5rem;
      padding-top: 1.5rem;
      border-top: 1px solid rgba(0,0,0,0.1);
    }
    .login-footer a {
      color: var(--primary);
      text-decoration: none;
      font-weight: 600;
      transition: all 0.3s ease;
    }
    .login-footer a:hover {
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
  <div class="login-container">
    
    <!-- Hotel Brand -->
    <div class="hotel-brand">
      <h2><i class="bi bi-building me-2"></i>BAYAWAN MINI HOTEL</h2>
      <p>Your home away from home</p>
    </div>

    <!-- Login Card -->
    <div class="login-card">
      <div class="login-header">
        <h4>Welcome Back</h4>
        <p>Sign in to continue to your account</p>
      </div>
      
      <div class="login-body">
        
        <?php if ($error): ?>
          <div class="alert-custom">
            <i class="bi bi-exclamation-triangle-fill"></i>
            <span><?= htmlspecialchars($error) ?></span>
          </div>
        <?php endif; ?>

        <form method="post">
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

          <!-- Password Field with Toggle -->
          <div class="mb-4">
            <label class="form-label">
              <i class="bi bi-lock-fill"></i>Password
            </label>
            <div class="position-relative">
              <div class="input-group">
                <span class="input-group-text"><i class="bi bi-key"></i></span>
                <input type="password" name="password" id="password" class="form-control" 
                       placeholder="Enter your password" required>
              </div>
              <i class="bi bi-eye-slash password-toggle" id="togglePassword" 
                 onclick="togglePasswordVisibility()"></i>
            </div>
          </div>

          <!-- Forgot Password Link -->
          <div class="text-end mb-3">
            <a href="forgot-password.php" class="text-muted small" style="text-decoration: none;">
              Forgot password?
            </a>
          </div>

          <!-- Login Button -->
          <button type="submit" class="btn btn-login w-100">
            <i class="bi bi-box-arrow-in-right me-2"></i>Sign In
          </button>
        </form>

        <!-- Footer Links -->
        <div class="login-footer">
          <p class="mb-2">Don't have an account?</p>
          <a href="register.php" class="btn btn-outline-primary w-100">
            <i class="bi bi-person-plus me-2"></i>Create New Account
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

// Optional: Add floating label effect on focus
document.querySelectorAll('.form-control').forEach(input => {
    input.addEventListener('focus', function() {
        this.parentElement.querySelector('.input-group-text').style.borderColor = '#e67e22';
    });
    input.addEventListener('blur', function() {
        this.parentElement.querySelector('.input-group-text').style.borderColor = 'rgba(0,0,0,0.1)';
    });
});
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>