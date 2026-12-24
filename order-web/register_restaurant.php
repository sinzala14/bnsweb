<?php
/**
 * busNstay Ordering Web — Restaurant Partner Registration.
 * Restaurants submit details + required Business Document & Owner ID for admin review,
 * and can download the busNstay Restaurant App immediately while awaiting approval.
 */
require_once __DIR__ . '/includes/bootstrap.php';

$pdo = order_db();
$stops = $pdo->query('SELECT id, name FROM stops ORDER BY sequence_no ASC, name ASC')->fetchAll();
$appDownloadUrl = trim((string) ($pdo->query("SELECT value FROM system_settings WHERE key = 'restaurant_app_download_url'")->fetchColumn() ?: 'https://boigrify.store/downloads/busnstay-restaurant.apk'));

$docsDir = realpath(__DIR__ . '/..') . '/uploads/docs';
if (!is_dir($docsDir)) {
    mkdir($docsDir, 0755, true);
}
$storefrontDir = realpath(__DIR__ . '/..') . '/uploads/storefront';
if (!is_dir($storefrontDir)) {
    mkdir($storefrontDir, 0755, true);
}

function save_storefront_image(string $field, string $storefrontDir, ?string &$err): ?string {
    $err = null;
    if (empty($_FILES[$field]['name'])) {
        return null; // optional
    }
    if ($_FILES[$field]['error'] !== UPLOAD_ERR_OK) {
        $err = 'Storefront image upload failed (code ' . $_FILES[$field]['error'] . ').';
        return null;
    }
    if ($_FILES[$field]['size'] > 5 * 1024 * 1024) {
        $err = 'Storefront image must be under 5 MB.';
        return null;
    }
    $ext = strtolower(pathinfo($_FILES[$field]['name'], PATHINFO_EXTENSION));
    $allowed = ['jpg', 'jpeg', 'png', 'webp', 'jfif'];
    if (!in_array($ext, $allowed, true)) {
        $err = 'Storefront image must be JPG, PNG, WEBP, or JFIF.';
        return null;
    }
    $filename = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($_FILES[$field]['tmp_name'], "$storefrontDir/$filename")) {
        $err = 'Could not save storefront image.';
        return null;
    }
    return '/uploads/storefront/' . $filename;
}

function save_verification_doc(string $field, string $docsDir, string $label, ?string &$err): ?string {
    $err = null;
    if (empty($_FILES[$field]['name'])) {
        $err = $label . ' is required.';
        return null;
    }
    if ($_FILES[$field]['error'] !== UPLOAD_ERR_OK) {
        $err = $label . ' upload failed (code ' . $_FILES[$field]['error'] . ').';
        return null;
    }
    if ($_FILES[$field]['size'] > 8 * 1024 * 1024) {
        $err = $label . ' must be under 8 MB.';
        return null;
    }
    $ext = strtolower(pathinfo($_FILES[$field]['name'], PATHINFO_EXTENSION));
    $allowed = ['jpg', 'jpeg', 'png', 'webp', 'pdf', 'jfif'];
    if (!in_array($ext, $allowed, true)) {
        $err = $label . ' must be JPG, PNG, WEBP, or PDF.';
        return null;
    }
    $filename = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($_FILES[$field]['tmp_name'], "$docsDir/$filename")) {
        $err = 'Could not save ' . $label . '.';
        return null;
    }
    return '/uploads/docs/' . $filename;
}

function make_pending_restaurant_code(PDO $pdo): string {
    $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $len = strlen($alphabet);
    for ($i = 0; $i < 20; $i++) {
        $code = 'RST-';
        for ($j = 0; $j < 6; $j++) {
            $code .= $alphabet[random_int(0, $len - 1)];
        }
        $exists = $pdo->prepare('SELECT 1 FROM restaurants WHERE UPPER(login_code) = ?');
        $exists->execute([$code]);
        if (!$exists->fetchColumn()) {
            return $code;
        }
    }
    return 'RST-' . strtoupper(bin2hex(random_bytes(3)));
}

$error = '';
$submitted = false;
$submittedRestaurant = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $restName   = trim($_POST['restaurant_name'] ?? '');
    $stopId     = trim($_POST['stop_id'] ?? '');
    $prepMin    = max(5, (int) ($_POST['avg_prep_minutes'] ?? 15));
    $desc       = trim($_POST['description'] ?? '');
    $ownerName  = trim($_POST['owner_name'] ?? '');
    $ownerPhone = trim($_POST['owner_phone'] ?? '');
    $ownerEmail = strtolower(trim($_POST['owner_email'] ?? ''));

    if ($restName === '' || $stopId === '' || $ownerName === '' || $ownerPhone === '' || $ownerEmail === '') {
        $error = 'Fill in all required restaurant and owner details.';
    } elseif (!filter_var($ownerEmail, FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter a valid email address.';
    } else {
        $bizErr = null;
        $idErr  = null;
        $sfErr  = null;
        $bizDoc = save_verification_doc('business_doc', $docsDir, 'Business document', $bizErr);
        $idDoc  = $bizErr ? null : save_verification_doc('owner_id_doc', $docsDir, 'Owner National ID', $idErr);
        $logoUrl = ($bizErr || $idErr) ? null : save_storefront_image('storefront_image', $storefrontDir, $sfErr);

        if ($bizErr) {
            $error = $bizErr;
        } elseif ($idErr) {
            $error = $idErr;
        } elseif ($sfErr) {
            $error = $sfErr;
        } else {
            $pdo->beginTransaction();
            try {
                // Find or create vendor owner account
                $uStmt = $pdo->prepare('SELECT id FROM users WHERE TRIM(LOWER(email)) = ? OR phone = ? LIMIT 1');
                $uStmt->execute([$ownerEmail, $ownerPhone]);
                $ownerId = $uStmt->fetchColumn();
                if (!$ownerId) {
                    $insU = $pdo->prepare(
                        "INSERT INTO users (full_name, phone, email, password_hash, role, email_verified, email_verified_at)
                         VALUES (?, ?, ?, ?, 'vendor', true, now()) RETURNING id"
                    );
                    $insU->execute([$ownerName, $ownerPhone, $ownerEmail, password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT)]);
                    $ownerId = $insU->fetchColumn();
                }

                $loginCode = make_pending_restaurant_code($pdo);
                $insR = $pdo->prepare(
                    "INSERT INTO restaurants (
                        owner_user_id, name, description, stop_id, avg_prep_minutes,
                        station_location, is_open, approval_status, login_code,
                        logo_url, business_doc_url, owner_id_doc_url
                     ) VALUES (?, ?, ?, ?, ?, 1, false, 'pending', ?, ?, ?, ?)"
                );
                $insR->execute([$ownerId, $restName, $desc ?: null, $stopId, $prepMin, $loginCode, $logoUrl, $bizDoc, $idDoc]);

                $pdo->commit();
                $submitted = true;
                $submittedRestaurant = $restName;

                // Send "Application Received" email via Resend with app download link (code is sent ONLY after admin approves)
                $subject = "busNstay Partner Application Received — {$restName}";
                $safeRest = htmlspecialchars($restName, ENT_QUOTES, 'UTF-8');
                $safeDl   = htmlspecialchars($appDownloadUrl, ENT_QUOTES, 'UTF-8');
                $html = <<<HTML
<!DOCTYPE html>
<html>
<body style="margin:0;padding:24px;background:#F2F5FA;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#0F172A;">
  <div style="max-width:480px;margin:0 auto;background:#FFFFFF;border:1px solid #E2E8F0;border-radius:16px;overflow:hidden;">
    <div style="background:#0B2545;padding:18px 24px;text-align:center;">
      <span style="font-size:24px;font-weight:700;color:#FFFFFF;">bus<span style="color:#F97316;">N</span>stay</span>
    </div>
    <div style="padding:24px;text-align:center;">
      <h2 style="margin:0 0 8px;color:#0B2545;">Application Received!</h2>
      <p style="margin:0 0 18px;font-size:14px;color:#475569;">Thanks for registering <strong>{$safeRest}</strong>. Our admin team is reviewing your business documents and ID. Once approved, we will email &amp; WhatsApp your <strong>Restaurant Login Code</strong>.</p>
      <p style="margin:0 0 18px;font-size:13px;color:#475569;">In the meantime, download and install the busNstay Restaurant App:</p>
      <a href="{$safeDl}" style="display:inline-block;background:#F97316;color:#FFFFFF;text-decoration:none;font-weight:700;padding:13px 22px;border-radius:12px;">Download Restaurant App &rarr;</a>
    </div>
  </div>
</body>
</html>
HTML;
                send_resend_email(
                    $ownerEmail,
                    $subject,
                    $html,
                    "Thanks for registering {$restName} on busNstay! Our admin team is reviewing your documents. Once approved, we'll send your Restaurant Login Code. Download the app in the meantime: {$appDownloadUrl}"
                );
            } catch (Exception $e) {
                $pdo->rollBack();
                $error = 'Could not submit application: ' . $e->getMessage();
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
  <title>busNstay | Register Restaurant</title>
  <link rel="icon" type="image/jpeg" href="assets/img/busnstay-logo.jpg">
  <link rel="stylesheet" href="assets/css/style.css?v=8">
</head>
<body>
  <header class="topbar">
    <div class="container topbar-inner">
      <a href="index.php" class="brand-stack">
        <span class="brand-wordmark">bus<span class="brand-n">N</span>stay</span>
        <span class="brand-sub">Partner</span>
      </a>
      <div class="nav-actions">
        <a href="index.php" class="icon-btn">
          <svg class="ico" viewBox="0 0 24 24"><path d="M19 12H5M11 18l-6-6 6-6"/></svg>
          <span>Orders</span>
        </a>
      </div>
    </div>
  </header>

  <main class="container" style="max-width:600px;margin-top:18px;">
    <?php if ($submitted): ?>
      <div class="card" style="text-align:center;padding:28px 20px;">
        <div style="width:58px;height:58px;border-radius:18px;background:var(--green-soft);color:var(--green);display:inline-flex;align-items:center;justify-content:center;margin-bottom:12px;">
          <svg class="ico ico-lg" viewBox="0 0 24 24"><path d="M20 6L9 17l-5-5"/></svg>
        </div>
        <h2 style="font-size:22px;color:var(--blue-dark);margin-bottom:6px;">Application Submitted!</h2>
        <p class="subtle" style="margin:0 0 18px;font-size:13.5px;">
          <strong><?= h($submittedRestaurant) ?></strong> is now under admin verification. Once approved, we'll send your <strong>Restaurant Login Code</strong> to your email &amp; WhatsApp.
        </p>

        <div class="info-box orange" style="text-align:left;">
          <svg class="ico" viewBox="0 0 24 24"><rect x="6" y="2" width="12" height="20" rx="2"/><path d="M12 18h.01"/></svg>
          <span>Download the <strong>busNstay Restaurant App</strong> now so you're ready to sign in the moment your code arrives.</span>
        </div>

        <div style="display:grid;gap:10px;margin-top:14px;">
          <a href="<?= h($appDownloadUrl) ?>" class="btn" style="width:100%;">
            <svg class="ico" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/></svg>
            Download Restaurant App (Android)
          </a>
          <a href="index.php" class="btn btn-outline" style="width:100%;">Back to Storefront</a>
        </div>
      </div>
    <?php else: ?>
      <div class="card">
        <div style="margin-bottom:16px;">
          <h2 style="font-size:21px;color:var(--blue-dark);margin-bottom:4px;">Register Your Restaurant</h2>
          <p class="subtle" style="margin:0;">Submit your restaurant &amp; verification documents. Download the app while admin approves and sends your login code.</p>
        </div>

        <?php if ($error): ?>
          <div class="error-box"><?= h($error) ?></div>
        <?php endif; ?>

        <form method="post" enctype="multipart/form-data">
          <div class="form-grid">
            <div class="form-row">
              <label for="restaurant_name">Restaurant Name *</label>
              <input type="text" id="restaurant_name" name="restaurant_name" required placeholder="e.g. Lusaka Grill" value="<?= h($_POST['restaurant_name'] ?? '') ?>">
            </div>
            <div class="form-row">
              <label for="stop_id">Bus Stop *</label>
              <select id="stop_id" name="stop_id" required>
                <?php foreach ($stops as $s): ?>
                  <option value="<?= h($s['id']) ?>" <?= ($_POST['stop_id'] ?? '') === $s['id'] ? 'selected' : '' ?>><?= h($s['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <div class="form-grid">
            <div class="form-row">
              <label for="owner_name">Owner / Manager Name *</label>
              <input type="text" id="owner_name" name="owner_name" required placeholder="Full name" value="<?= h($_POST['owner_name'] ?? '') ?>">
            </div>
            <div class="form-row">
              <label for="avg_prep_minutes">Avg Prep Time (min)</label>
              <input type="number" id="avg_prep_minutes" name="avg_prep_minutes" min="5" max="120" value="<?= h($_POST['avg_prep_minutes'] ?? '15') ?>">
            </div>
          </div>

          <div class="form-grid">
            <div class="form-row">
              <label for="owner_phone">WhatsApp / Phone *</label>
              <input type="tel" id="owner_phone" name="owner_phone" required placeholder="0977123456" value="<?= h($_POST['owner_phone'] ?? '') ?>">
            </div>
            <div class="form-row">
              <label for="owner_email">Email *</label>
              <input type="email" id="owner_email" name="owner_email" required placeholder="kitchen@restaurant.com" value="<?= h($_POST['owner_email'] ?? '') ?>">
            </div>
          </div>

          <div class="form-row">
            <label for="description">Short Description (optional)</label>
            <input type="text" id="description" name="description" placeholder="Grilled chicken, nshima, cold drinks..." value="<?= h($_POST['description'] ?? '') ?>">
          </div>

          <div class="form-row">
            <label>Storefront / Brand Image (recommended)</label>
            <label class="upload-card" id="card_storefront_image">
              <input type="file" id="storefront_image" name="storefront_image" accept=".jpg,.jpeg,.png,.webp,.jfif" onchange="previewUpload(this, 'storefront_image')">
              <div class="upload-icon" id="icon_storefront_image">
                <svg class="ico" viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>
              </div>
              <div class="upload-text">
                <div class="upload-title" id="title_storefront_image">Tap to upload Storefront Logo or Photo</div>
                <div class="upload-sub" id="sub_storefront_image">Displayed on Home &amp; Storefronts &middot; JPG, PNG, WEBP</div>
              </div>
              <span class="upload-pill" id="pill_storefront_image">Optional</span>
            </label>
          </div>

          <div class="info-box" style="margin-top:8px;">
            <svg class="ico" viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M16 13H8M16 17H8"/></svg>
            <span><strong>Required Documents</strong> (JPG, PNG, WEBP, or PDF &middot; max 8 MB each)</span>
          </div>

          <div class="form-row">
            <label>Business Registration / License Document *</label>
            <label class="upload-card" id="card_business_doc">
              <input type="file" id="business_doc" name="business_doc" required accept=".jpg,.jpeg,.png,.webp,.pdf,.jfif" onchange="previewUpload(this, 'business_doc')">
              <div class="upload-icon" id="icon_business_doc">
                <svg class="ico" viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M12 18v-6M9 15l3-3 3 3"/></svg>
              </div>
              <div class="upload-text">
                <div class="upload-title" id="title_business_doc">Tap to upload Business Document</div>
                <div class="upload-sub" id="sub_business_doc">PACRA / License &middot; JPG, PNG, PDF</div>
              </div>
              <span class="upload-pill" id="pill_business_doc">Choose</span>
            </label>
          </div>

          <div class="form-row">
            <label>Owner National ID (NRC / Passport) *</label>
            <label class="upload-card" id="card_owner_id_doc">
              <input type="file" id="owner_id_doc" name="owner_id_doc" required accept=".jpg,.jpeg,.png,.webp,.pdf,.jfif" onchange="previewUpload(this, 'owner_id_doc')">
              <div class="upload-icon" id="icon_owner_id_doc">
                <svg class="ico" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="11" r="2"/><path d="M14 10h4M14 14h4M6 16c.8-1.2 1.8-1.8 3-1.8s2.2.6 3 1.8"/></svg>
              </div>
              <div class="upload-text">
                <div class="upload-title" id="title_owner_id_doc">Tap to upload National ID</div>
                <div class="upload-sub" id="sub_owner_id_doc">NRC or Passport &middot; JPG, PNG, PDF</div>
              </div>
              <span class="upload-pill" id="pill_owner_id_doc">Choose</span>
            </label>
          </div>

          <button type="submit" class="btn" style="width:100%;font-size:15px;">
            <svg class="ico" viewBox="0 0 24 24"><path d="M20 6L9 17l-5-5"/></svg>
            Submit Application
          </button>
        </form>
      </div>
    <?php endif; ?>
  </main>

  <script>
    function previewUpload(input, key) {
      const file = input.files && input.files[0];
      if (!file) return;
      const card  = document.getElementById('card_' + key);
      const title = document.getElementById('title_' + key);
      const sub   = document.getElementById('sub_' + key);
      const pill  = document.getElementById('pill_' + key);
      const icon  = document.getElementById('icon_' + key);

      card.classList.add('has-file');
      title.textContent = file.name;
      const mb = (file.size / (1024 * 1024)).toFixed(2);
      sub.textContent = (file.type === 'application/pdf' ? 'PDF Document' : 'Image Ready') + ' · ' + mb + ' MB';
      pill.textContent = 'Ready';

      if (file.type && file.type.startsWith('image/')) {
        const reader = new FileReader();
        reader.onload = (e) => {
          icon.innerHTML = '<img src="' + e.target.result + '" alt="Preview">';
        };
        reader.readAsDataURL(file);
      } else {
        icon.innerHTML = '<svg class="ico" viewBox="0 0 24 24"><path d="M20 6L9 17l-5-5"/></svg>';
      }
    }
  </script>
</body>
</html>
