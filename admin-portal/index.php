<?php
/** Admin login page. */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $stmt = admin_db()->prepare("SELECT * FROM users WHERE LOWER(email) = LOWER(?) AND role IN ('admin', 'agent') LIMIT 1");
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    if ($user && !empty($user['is_frozen'])) {
        $error = 'This account is frozen. Contact the main admin.';
    } elseif ($user && password_verify($password, $user['password_hash'])) {
        admin_login($user);
        header('Location: ' . admin_consume_redirect());
        exit;
    } else {
        $error = 'Invalid email or password.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>BusNstay | Admin — Sign in</title>
<link rel="stylesheet" href="assets/css/style.css?v=3">
</head>
<body class="login-page">
  <div class="login-card">
    <div class="brand-name" style="color:#0B2545;font-size:26px;margin-bottom:4px;">bus<span style="color:#F97316;">N</span>stay</div>
    <h1 style="margin:8px 0 4px;font-size:20px;">BusNstay | Admin</h1>
    <p class="subtle" style="margin-bottom:24px;">Sign in to manage vendors, routes, and orders.</p>
    <?php if ($error): ?><div class="error-msg"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <form method="post">
      <div class="form-row">
        <label for="email">Email</label>
        <input type="email" id="email" name="email" required>
      </div>
      <div class="form-row">
        <label for="password">Password</label>
        <div style="position:relative; display:flex; align-items:center;">
          <input type="password" id="password" name="password" required style="width:100%; padding-right:75px;">
          <button type="button" onclick="togglePasswordVisibility()" id="togglePwdBtn" style="position:absolute; right:8px; background:none; border:none; color:#0b57d0; font-size:12px; cursor:pointer; font-weight:600;">Show</button>
        </div>
      </div>
      <button type="submit" class="btn" style="width:100%;">Sign in</button>
    </form>
  </div>
  <script>
    function togglePasswordVisibility() {
      const pwdInput = document.getElementById('password');
      const toggleBtn = document.getElementById('togglePwdBtn');
      if (pwdInput.type === 'password') {
        pwdInput.type = 'text';
        toggleBtn.textContent = 'Hide';
      } else {
        pwdInput.type = 'password';
        toggleBtn.textContent = 'Show';
      }
    }
  </script>
</body>
</html>
