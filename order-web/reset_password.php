<?php
/**
 * busNstay Ordering Web Ã¢â‚¬â€ Reset Password with 6-Digit Email Code (via Resend).
 */
require_once __DIR__ . '/includes/bootstrap.php';

$next  = safe_next_page($_REQUEST['next'] ?? 'checkout.php', 'checkout.php');
$email = strtolower(trim($_REQUEST['email'] ?? ''));
$step  = ($email !== '' && !empty($_REQUEST['step']) && $_REQUEST['step'] === 'confirm') ? 'confirm' : 'request';
$error = '';
$info  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = order_db();
    $action = $_POST['action'] ?? 'send_code';

    if ($action === 'send_code') {
        $email = strtolower(trim($_POST['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter a valid email address.';
        } else {
            $stmt = $pdo->prepare('SELECT id, full_name, email, is_frozen FROM users WHERE TRIM(LOWER(email)) = ? LIMIT 1');
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if (!$user) {
                $error = 'No account found with that email address. Please check the spelling or create an account.';
            } elseif (!empty($user['is_frozen']) && $user['is_frozen'] !== 'f') {
                $error = 'This account is suspended. Contact BusNstay support.';
            } else {
                $sent = create_and_send_email_code($pdo, $user['id'], $user['email'], $user['full_name'], 'reset_password');
                if (!$sent['ok']) {
                    $error = 'Could not send reset email: ' . ($sent['error'] ?? 'Unknown email error');
                } else {
                    $step = 'confirm';
                    $info = 'A 6-digit reset code was sent to ' . $user['email'] . '. Check your inbox (and spam folder).';
                }
            }
        }
    } elseif ($action === 'reset') {
        $step     = 'confirm';
        $email    = strtolower(trim($_POST['email'] ?? ''));
        $code     = trim($_POST['code'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirm  = $_POST['confirm_password'] ?? '';

        if (strlen($password) < 6) {
            $error = 'Password must be at least 6 characters.';
        } elseif ($password !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            $codeRow = verify_email_code($pdo, $email, $code, 'reset_password');
            if (!$codeRow) {
                $error = 'Invalid or expired reset code. Tap Resend Code to get a fresh one.';
            } else {
                $pdo->beginTransaction();
                try {
                    $hash = password_hash($password, PASSWORD_BCRYPT);
                    $pdo->prepare('UPDATE email_codes SET used_at = now() WHERE id = ?')->execute([$codeRow['id']]);
                    $pdo->prepare('UPDATE users SET password_hash = ?, email_verified = true, email_verified_at = COALESCE(email_verified_at, now()), updated_at = now() WHERE id = ?')
                        ->execute([$hash, $codeRow['user_id']]);
                    $pdo->commit();
                    header('Location: auth.php?mode=login&reset=1&next=' . rawurlencode($next));
                    exit;
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $error = 'Could not update password. Please try again.';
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
  <title>busNstay Ã¢â‚¬â€ Reset Password</title>
  <link rel="icon" type="image/jpeg" href="assets/img/busnstay-logo.jpg">
  <link rel="stylesheet" href="assets/css/style.css?v=8">
</head>
<body>
  <header class="topbar">
    <div class="container topbar-inner">
      <a href="index.php" class="brand-stack">
        <span class="brand-wordmark">bus<span class="brand-n">N</span>stay</span>
        <span class="brand-sub">Reset Password</span>
      </a>
      <div class="nav-actions">
        <a href="auth.php?mode=login&amp;next=<?= h($next) ?>" class="icon-btn">
          <svg class="ico" viewBox="0 0 24 24"><path d="M19 12H5M11 18l-6-6 6-6"/></svg>
          <span>Sign In</span>
        </a>
      </div>
    </div>
  </header>

  <main class="container" style="max-width:460px;margin-top:18px;">
    <div class="card">
      <div style="text-align:center;margin-bottom:16px;">
        <svg class="ico ico-lg" style="color:var(--orange);margin-bottom:6px;" viewBox="0 0 24 24"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
        <h2 style="font-size:20px;color:var(--blue-dark);">Reset Password</h2>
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

      <?php if ($step === 'request'): ?>
        <form method="post">
          <input type="hidden" name="action" value="send_code">
          <input type="hidden" name="next" value="<?= h($next) ?>">
          <div class="form-row">
            <label for="email">
              <svg class="ico ico-sm" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/></svg>
              Account Email *
            </label>
            <input type="email" id="email" name="email" required placeholder="you@example.com" value="<?= h($email) ?>">
          </div>
          <button type="submit" class="btn" style="width:100%;font-size:15px;">
            Send Reset Code
          </button>
        </form>
      <?php else: ?>
        <form method="post">
          <input type="hidden" name="action" value="reset">
          <input type="hidden" name="email" value="<?= h($email) ?>">
          <input type="hidden" name="next" value="<?= h($next) ?>">

          <div class="form-row">
            <label for="code">6-Digit Reset Code *</label>
            <input type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code"
                   maxlength="6" pattern="[0-9]{6}" required placeholder="000000"
                   style="text-align:center;font-size:22px;font-weight:700;letter-spacing:0.22em;height:48px;">
          </div>

          <div class="form-row">
            <label for="password">New Password *</label>
            <div class="pwd-wrap">
              <input type="password" id="password" name="password" required minlength="6" placeholder="Min 6 characters">
              <button type="button" class="pwd-toggle" onclick="togglePwd('password', this)" aria-label="Show password">
                <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/></svg>
              </button>
            </div>
          </div>

          <div class="form-row">
            <label for="confirm_password">Confirm Password *</label>
            <div class="pwd-wrap">
              <input type="password" id="confirm_password" name="confirm_password" required minlength="6" placeholder="Re-enter password">
              <button type="button" class="pwd-toggle" onclick="togglePwd('confirm_password', this)" aria-label="Show password">
                <svg class="ico ico-sm" viewBox="0 0 24 24"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/></svg>
              </button>
            </div>
          </div>

          <button type="submit" class="btn" style="width:100%;font-size:15px;">
            Update Password
          </button>
        </form>

        <form method="post" style="margin-top:10px;">
          <input type="hidden" name="action" value="send_code">
          <input type="hidden" name="email" value="<?= h($email) ?>">
          <input type="hidden" name="next" value="<?= h($next) ?>">
          <button type="submit" class="btn btn-outline btn-sm" style="width:100%;">Resend Code</button>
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
