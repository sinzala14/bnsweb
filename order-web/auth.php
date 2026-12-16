<?php
/**
 * busNstay Ordering Web ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â‚¬Å¡Ã‚Â¬ÃƒÂ¢Ã¢â€šÂ¬Ã‚Â Customer Sign In & Create Account.
 * Sends a 6-digit email verification code via Resend on sign-up, and links
 * to reset_password.php for password recovery.
 */
require_once __DIR__ . '/includes/bootstrap.php';

$next  = safe_next_page($_REQUEST['next'] ?? 'checkout.php', 'checkout.php');
$mode  = ($_REQUEST['mode'] ?? 'register') === 'login' ? 'login' : 'register';
$error = '';
$info  = !empty($_GET['reset']) ? 'Password updated! Sign in with your new password.' : '';

if (customer_user()) {
    header('Location: ' . $next);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = order_db();
    $action = $_POST['action'] ?? 'register';
    $mode = $action === 'login' ? 'login' : 'register';

    if ($action === 'login') {
        $email    = strtolower(trim($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';

        if ($email === '' || $password === '') {
            $error = 'Enter your email and password.';
        } else {
            $stmt = $pdo->prepare('SELECT id, full_name, email, phone, password_hash, is_frozen, email_verified FROM users WHERE LOWER(email) = ? LIMIT 1');
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user['password_hash'])) {
                $error = 'Invalid email or password.';
            } elseif (!empty($user['is_frozen'])) {
                $error = 'This account is suspended. Contact support.';
            } elseif (empty($user['email_verified'])) {
                create_and_send_email_code($pdo, $user['id'], $user['email'], $user['full_name'], 'verify_email');
                header('Location: verify_email.php?sent=1&email=' . rawurlencode($user['email']) . '&next=' . rawurlencode($next));
                exit;
            } else {
                customer_login($user);
                header('Location: ' . $next);
                exit;
            }
        }
    } else {
        $fullName = trim($_POST['full_name'] ?? '');
        $phone    = trim($_POST['phone'] ?? '');
        $email    = strtolower(trim($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';

        if ($fullName === '' || $phone === '' || $email === '' || strlen($password) < 6) {
            $error = 'Fill in all fields (password min 6 characters).';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter a valid email address.';
        } else {
            $dup = $pdo->prepare('SELECT id, email, phone, email_verified, full_name FROM users WHERE LOWER(email) = ? OR phone = ? LIMIT 1');
            $dup->execute([$email, $phone]);
            $existing = $dup->fetch();
            if ($existing) {
                if (strtolower((string) $existing['email']) === $email && empty($existing['email_verified'])) {
                    // Resend code if they started signup earlier and didn't verify yet
                    create_and_send_email_code($pdo, $existing['id'], $email, $existing['full_name'], 'verify_email');
                    header('Location: verify_email.php?sent=1&email=' . rawurlencode($email) . '&next=' . rawurlencode($next));
                    exit;
                }
                $error = 'An account with that email or phone already exists. Sign in instead.';
            } else {
                $hash = password_hash($password, PASSWORD_BCRYPT);
                $ins = $pdo->prepare(
                    "INSERT INTO users (full_name, phone, email, password_hash, role, email_verified)
                     VALUES (?, ?, ?, ?, 'traveler', false)
                     RETURNING id, full_name, email, phone"
                );
                $ins->execute([$fullName, $phone, $email, $hash]);
                $newUser = $ins->fetch();

                $sent = create_and_send_email_code($pdo, $newUser['id'], $newUser['email'], $newUser['full_name'], 'verify_email');
                if (!$sent['ok']) {
                    $error = 'Account created, but email failed: ' . ($sent['error'] ?? 'Check RESEND_API_KEY') . '. You can resend on the verify screen.';
                } else {
                    header('Location: verify_email.php?sent=1&email=' . rawurlencode($newUser['email']) . '&next=' . rawurlencode($next));
                    exit;
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <title>busNstay ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â‚¬Å¡Ã‚Â¬ÃƒÂ¢Ã¢â€šÂ¬Ã‚Â Account</title>
  <link rel="icon" type="image/jpeg" href="assets/img/busnstay-logo.jpg">
  <link rel="stylesheet" href="assets/css/style.css?v=8">
</head>
<body>
  <header class="topbar">
    <div class="container topbar-inner">
      <a href="index.php" class="brand-stack">
        <span class="brand-wordmark">bus<span class="brand-n">N</span>stay</span>
        <span class="brand-sub">Account</span>
      </a>
      <div class="nav-actions">
        <a href="<?= h($next) ?>" class="icon-btn">
          <svg class="ico" viewBox="0 0 24 24"><path d="M19 12H5M11 18l-6-6 6-6"/></svg>
          <span>Back</span>
        </a>
      </div>
    </div>
  </header>

  <main class="container" style="max-width:480px;margin-top:18px;">
    <div class="card">
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:16px;">
        <a href="auth.php?mode=register&amp;next=<?= h($next) ?>"
           class="btn <?= $mode === 'register' ? '' : 'btn-outline' ?>" style="width:100%;">
          Create Account
        </a>
        <a href="auth.php?mode=login&amp;next=<?= h($next) ?>"
           class="btn <?= $mode === 'login' ? '' : 'btn-outline' ?>" style="width:100%;">
          Sign In
        </a>
      </div>

      <?php if ($info): ?>
        <div class="info-box green">
          <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M20 6L9 17l-5-5"/></svg>
          <span><?= h($info) ?></span>
        </div>
      <?php endif; ?>

      <?php if ($error): ?>
        <div class="error-box"><?= h($error) ?></div>
      <?php endif; ?>

      <?php if ($mode === 'register'): ?>
        <form method="post">
          <input type="hidden" name="action" value="register">
          <input type="hidden" name="next" value="<?= h($next) ?>">

          <div class="form-row">
            <label for="full_name">
              <svg class="ico ico-sm" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 20a8 8 0 0 1 16 0"/></svg>
              Full Name *
            </label>
            <input type="text" id="full_name" name="full_name" required placeholder="e.g. Chanda Banda" value="<?= h($_POST['full_name'] ?? '') ?>">
          </div>

          <div class="form-row">
            <label for="phone">
              <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M22 16.9v3a2 2 0 0 1-2.2 2A19.8 19.8 0 0 1 3 5.2 2 2 0 0 1 5 3h3a2 2 0 0 1 2 1.7c.1 1 .4 2 .7 2.9a2 2 0 0 1-.4 2.1L9 11a16 16 0 0 0 4 4l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.9.6 2.9.7A2 2 0 0 1 22 16.9z"/></svg>
              Phone *
            </label>
            <input type="tel" id="phone" name="phone" required placeholder="0977123456" value="<?= h($_POST['phone'] ?? '') ?>">
          </div>

          <div class="form-row">
            <label for="email">
              <svg class="ico ico-sm" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/></svg>
              Email *
            </label>
            <input type="email" id="email" name="email" required placeholder="you@example.com" value="<?= h($_POST['email'] ?? '') ?>">
          </div>

          <div class="form-row">
            <label for="reg_password">
              <svg class="ico ico-sm" viewBox="0 0 24 24"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
              Password *
            </label>
            <div class="pwd-wrap">
              <input type="password" id="reg_password" name="password" required minlength="6" placeholder="Min 6 characters">
              <button type="button" class="pwd-toggle" onclick="togglePwd('reg_password', this)" aria-label="Show password">
                <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/></svg>
              </button>
            </div>
          </div>

          <button type="submit" class="btn" style="width:100%;font-size:15px;">
            <svg class="ico" viewBox="0 0 24 24"><path d="M20 6L9 17l-5-5"/></svg>
            Send Verification Code
          </button>
        </form>
      <?php else: ?>
        <form method="post">
          <input type="hidden" name="action" value="login">
          <input type="hidden" name="next" value="<?= h($next) ?>">

          <div class="form-row">
            <label for="email">
              <svg class="ico ico-sm" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/></svg>
              Email *
            </label>
            <input type="email" id="email" name="email" required placeholder="you@example.com" value="<?= h($_POST['email'] ?? '') ?>">
          </div>

          <div class="form-row">
            <label for="login_password">
              <svg class="ico ico-sm" viewBox="0 0 24 24"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
              Password *
            </label>
            <div class="pwd-wrap">
              <input type="password" id="login_password" name="password" required placeholder="Your password">
              <button type="button" class="pwd-toggle" onclick="togglePwd('login_password', this)" aria-label="Show password">
                <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/></svg>
              </button>
            </div>
          </div>

          <div style="text-align:right;margin:-4px 0 14px;">
            <a href="reset_password.php?next=<?= h($next) ?>" class="subtle" style="color:var(--blue);font-weight:600;">Forgot password?</a>
          </div>

          <button type="submit" class="btn" style="width:100%;font-size:15px;">
            <svg class="ico" viewBox="0 0 24 24"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4M10 17l5-5-5-5M15 12H3"/></svg>
            Sign In
          </button>
        </form>
      <?php endif; ?>
    </div>
  </main>

  <script>
    function togglePwd(id, btn) {
      const inp = document.getElementById(id);
      if (!inp) return;
      const show = inp.type === 'password';
      inp.type = show ? 'text' : 'password';
      btn.classList.toggle('active', show);
    }
  </script>
</body>
</html>
