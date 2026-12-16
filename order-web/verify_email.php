<?php
/**
 * busNstay Ordering Web ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â‚¬Å¡Ã‚Â¬ÃƒÂ¢Ã¢â€šÂ¬Ã‚Â 6-Digit Email Verification (via Resend).
 */
require_once __DIR__ . '/includes/bootstrap.php';

$email = strtolower(trim($_REQUEST['email'] ?? ''));
$next  = safe_next_page($_REQUEST['next'] ?? 'checkout.php', 'checkout.php');
$error = '';
$info  = !empty($_GET['sent']) ? 'Verification code sent to ' . $email . '.' : '';

if ($email === '') {
    header('Location: auth.php?mode=register&next=' . rawurlencode($next));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = order_db();
    $action = $_POST['action'] ?? 'verify';

    $uStmt = $pdo->prepare('SELECT id, full_name, email, phone, email_verified, is_frozen FROM users WHERE LOWER(email) = ? LIMIT 1');
    $uStmt->execute([$email]);
    $user = $uStmt->fetch();

    if (!$user) {
        $error = 'Account not found.';
    } elseif (!empty($user['is_frozen'])) {
        $error = 'This account is suspended.';
    } elseif ($action === 'resend') {
        $sent = create_and_send_email_code($pdo, $user['id'], $user['email'], $user['full_name'], 'verify_email');
        if ($sent['ok']) {
            $info = 'A new 6-digit code was sent to ' . $user['email'] . '.';
        } else {
            $error = 'Could not send email: ' . ($sent['error'] ?? 'Unknown error');
        }
    } else {
        $codeInput = trim($_POST['code'] ?? '');
        $codeRow = verify_email_code($pdo, $email, $codeInput, 'verify_email');
        if (!$codeRow) {
            $error = 'Invalid or expired code. Tap Resend Code to get a fresh one.';
        } else {
            $pdo->beginTransaction();
            try {
                $pdo->prepare('UPDATE email_codes SET used_at = now() WHERE id = ?')->execute([$codeRow['id']]);
                $pdo->prepare('UPDATE users SET email_verified = true, email_verified_at = now(), updated_at = now() WHERE id = ?')
                    ->execute([$user['id']]);
                $pdo->commit();
                customer_login($user);
                header('Location: ' . $next);
                exit;
            } catch (Exception $e) {
                $pdo->rollBack();
                $error = 'Verification failed. Please try again.';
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
  <title>busNstay ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â‚¬Å¡Ã‚Â¬ÃƒÂ¢Ã¢â€šÂ¬Ã‚Â Verify Email</title>
  <link rel="icon" type="image/jpeg" href="assets/img/busnstay-logo.jpg">
  <link rel="stylesheet" href="assets/css/style.css?v=8">
</head>
<body>
  <header class="topbar">
    <div class="container topbar-inner">
      <a href="index.php" class="brand-stack">
        <span class="brand-wordmark">bus<span class="brand-n">N</span>stay</span>
        <span class="brand-sub">Verify</span>
      </a>
      <div class="nav-actions">
        <a href="auth.php?mode=login&amp;next=<?= h($next) ?>" class="icon-btn">
          <svg class="ico" viewBox="0 0 24 24"><path d="M19 12H5M11 18l-6-6 6-6"/></svg>
          <span>Back</span>
        </a>
      </div>
    </div>
  </header>

  <main class="container" style="max-width:460px;margin-top:18px;">
    <div class="card">
      <div style="text-align:center;margin-bottom:16px;">
        <svg class="ico ico-lg" style="color:var(--orange);margin-bottom:6px;" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/></svg>
        <h2 style="font-size:20px;color:var(--blue-dark);">Verify Email</h2>
        <p class="subtle" style="margin:4px 0 0;">Enter the 6-digit code sent to <strong><?= h($email) ?></strong></p>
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

      <form method="post">
        <input type="hidden" name="action" value="verify">
        <input type="hidden" name="email" value="<?= h($email) ?>">
        <input type="hidden" name="next" value="<?= h($next) ?>">

        <div class="form-row">
          <label for="code">6-Digit Code</label>
          <input type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code"
                 maxlength="6" pattern="[0-9]{6}" required placeholder="000000"
                 style="text-align:center;font-size:24px;font-weight:700;letter-spacing:0.25em;height:52px;">
        </div>

        <button type="submit" class="btn" style="width:100%;font-size:15px;">
          <svg class="ico" viewBox="0 0 24 24"><path d="M20 6L9 17l-5-5"/></svg>
          Verify &amp; Continue
        </button>
      </form>

      <form method="post" style="margin-top:12px;text-align:center;">
        <input type="hidden" name="action" value="resend">
        <input type="hidden" name="email" value="<?= h($email) ?>">
        <input type="hidden" name="next" value="<?= h($next) ?>">
        <button type="submit" class="btn btn-outline btn-sm" style="width:100%;">
          Resend Code
        </button>
      </form>
    </div>
  </main>
</body>
</html>
