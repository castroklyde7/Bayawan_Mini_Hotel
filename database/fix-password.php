<?php
require_once 'config.php';

$adminHash = password_hash('administrator', PASSWORD_BCRYPT);
$staffHash = password_hash('officestaff',   PASSWORD_BCRYPT);

$pdo->prepare("UPDATE users SET password = ? WHERE email = ?")
    ->execute([$adminHash, 'bayawanminihotel@gmail.com']);

$pdo->prepare("UPDATE users SET password = ? WHERE email = ?")
    ->execute([$staffHash, 'staffoffice@gmail.com']);

echo "✅ Passwords updated successfully!<br>";
echo "Admin hash: " . $adminHash . "<br>";
echo "Staff hash: " . $staffHash . "<br>";

// Verify they work
$stmt = $pdo->prepare("SELECT password FROM users WHERE email = ?");
$stmt->execute(['bayawanminihotel@gmail.com']);
$row = $stmt->fetch();
echo "<br>Admin verify test: " . (password_verify('administrator', $row['password']) ? '✅ PASS' : '❌ FAIL');

$stmt->execute(['staffoffice@gmail.com']);
$row = $stmt->fetch();
echo "<br>Staff verify test: " . (password_verify('officestaff', $row['password']) ? '✅ PASS' : '❌ FAIL');
?>
```

**Step 2** — Open it in your browser:
```
http://localhost/your-project/fix_password.php