<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../backend/includes/mailer.php';
admin_require_login();
$pdo = admin_db();

function generate_restaurant_code(PDO $pdo): string {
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

$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form = $_POST['form'] ?? 'new_vendor';

    if ($form === 'save_download_url') {
        $dlUrl = trim($_POST['download_url'] ?? '');
        $pdo->prepare(
            "INSERT INTO system_settings (key, value, updated_by, updated_at)
             VALUES ('restaurant_app_download_url', ?, ?, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_by = EXCLUDED.updated_by, updated_at = now()"
        )->execute([$dlUrl, $_SESSION['admin_id']]);
        $message = 'Restaurant App download link updated.';
    } elseif ($form === 'new_vendor') {
        try {
            $pdo->beginTransaction();
            $ownerEmail = trim($_POST['owner_email'] ?? '');
            $ownerName  = trim($_POST['owner_name'] ?? '');
            $ownerPhone = trim($_POST['owner_phone'] ?? '');
            $tempPass   = $_POST['temp_password'] ?? '';

            if ($ownerEmail !== '' && $ownerPhone !== '') {
                $existing = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = LOWER(?) OR phone = ? LIMIT 1');
                $existing->execute([$ownerEmail, $ownerPhone]);
                $ownerId = $existing->fetchColumn();
                if (!$ownerId) {
                    $userStmt = $pdo->prepare(
                        "INSERT INTO users (full_name, phone, email, password_hash, role, email_verified, email_verified_at)
                         VALUES (?, ?, ?, ?, 'vendor', true, now()) RETURNING id"
                    );
                    $userStmt->execute([
                        $ownerName ?: $_POST['restaurant_name'],
                        $ownerPhone,
                        $ownerEmail,
                        password_hash($tempPass ?: bin2hex(random_bytes(8)), PASSWORD_BCRYPT),
                    ]);
                    $ownerId = $userStmt->fetchColumn();
                }
            } else {
                $ownerId = $_SESSION['admin_id'];
            }

            $loginCode = generate_restaurant_code($pdo);
            $restStmt = $pdo->prepare(
                "INSERT INTO restaurants (owner_user_id, name, description, stop_id, avg_prep_minutes, station_location, is_open, approval_status, login_code)
                 VALUES (?, ?, ?, ?, ?, ?, true, 'approved', ?)"
            );
            $restStmt->execute([
                $ownerId,
                trim($_POST['restaurant_name']),
                trim($_POST['description'] ?? '') ?: null,
                $_POST['stop_id'],
                (int) ($_POST['avg_prep_minutes'] ?: 15),
                (int) ($_POST['station_location'] ?? 1),
                $loginCode,
            ]);
            $pdo->commit();
            $message = 'Restaurant "' . trim($_POST['restaurant_name']) . '" added! Restaurant Login Code: ' . $loginCode;
        } catch (Exception $e) {
            $pdo->rollBack();
            $message = 'Error: ' . $e->getMessage();
        }
    } elseif ($form === 'regen_code') {
        $newCode = generate_restaurant_code($pdo);
        $pdo->prepare('UPDATE restaurants SET login_code = ? WHERE id = ?')->execute([$newCode, $_POST['restaurant_id']]);
        $message = 'New Restaurant Login Code generated: ' . $newCode;
    } elseif ($form === 'send_invite_email') {
        $toEmail   = trim($_POST['to_email'] ?? '');
        $restName  = trim($_POST['rest_name'] ?? '');
        $loginCode = trim($_POST['login_code'] ?? '');
        $dlUrl     = trim($_POST['download_url'] ?? '');
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            $message = 'Error: No valid email on file for this restaurant.';
        } else {
            $subject = "Your busNstay Restaurant App & Login Code ({$loginCode})";
            $html = build_busnstay_code_email_html(
                "Welcome {$restName}!",
                "Download the busNstay Restaurant App and sign in using your Restaurant Code below:",
                $loginCode,
                "Download link: {$dlUrl}"
            );
            $text = "Welcome {$restName} to busNstay!\n\n"
                  . "1. Download the Restaurant App:\n{$dlUrl}\n\n"
                  . "2. Open the app and sign in with your Restaurant Code:\n{$loginCode}\n";
            $sent = send_resend_email($toEmail, $subject, $html, $text);
            $message = $sent['ok']
                ? "Invite & Restaurant Code sent to {$toEmail}!"
                : 'Email failed: ' . ($sent['error'] ?? 'Check RESEND_API_KEY');
        }
    } elseif ($form === 'update_vendor') {
        $pdo->prepare('UPDATE restaurants SET name = ?, description = ?, stop_id = ?, avg_prep_minutes = ?, station_location = ? WHERE id = ?')
            ->execute([
                trim($_POST['name']),
                trim($_POST['description'] ?? '') ?: null,
                $_POST['stop_id'],
                (int) ($_POST['avg_prep_minutes'] ?: 15),
                (int) ($_POST['station_location'] ?? 1),
                $_POST['restaurant_id'],
            ]);
        $message = 'Restaurant updated.';
    } elseif ($form === 'toggle_open') {
        $pdo->prepare('UPDATE restaurants SET is_open = NOT is_open WHERE id = ?')
            ->execute([$_POST['restaurant_id']]);
        $message = 'Restaurant open/closed status updated.';
    } elseif ($form === 'toggle_freeze') {
        $pdo->prepare("UPDATE users SET is_frozen = NOT is_frozen WHERE id = (SELECT owner_user_id FROM restaurants WHERE id = ?) AND role != 'admin'")
            ->execute([$_POST['restaurant_id']]);
        $message = 'Vendor account status updated.';
    } elseif ($form === 'delete_vendor') {
        $pdo->prepare('DELETE FROM restaurants WHERE id = ?')->execute([$_POST['restaurant_id']]);
        $message = 'Restaurant deleted.';
    }
}

$appDownloadUrl = trim((string) ($pdo->query("SELECT value FROM system_settings WHERE key = 'restaurant_app_download_url'")->fetchColumn() ?: 'https://boigrify.store/downloads/busnstay-restaurant.apk'));

$vendors = $pdo->query(
    "SELECT r.id, r.name, r.description, r.is_open, r.avg_prep_minutes, r.stop_id, r.approval_status, r.station_location, r.login_code,
            s.name AS stop_name, u.id AS owner_id, u.full_name AS owner_name, u.phone AS owner_phone, u.email AS owner_email, u.role AS owner_role, u.is_frozen
     FROM restaurants r JOIN stops s ON s.id = r.stop_id JOIN users u ON u.id = r.owner_user_id ORDER BY r.name"
)->fetchAll();
$stops = $pdo->query('SELECT id, name FROM stops ORDER BY sequence_no, name')->fetchAll();

$pageTitle = 'Restaurants — BusNstay Admin';
$active = 'vendors';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header"><h1>Restaurants &amp; Vendors</h1></div>
<p class="subtle" style="margin-bottom:20px;">Add restaurants, generate their <strong>Restaurant Login Code</strong>, and share the Restaurant App download link via WhatsApp or Gmail.</p>

<?php if ($message): ?><div class="card" style="border-color:var(--yellow);font-weight:600;"><?= htmlspecialchars($message) ?></div><?php endif; ?>

<div class="card">
  <h2 style="margin-top:0;font-size:15px;">Restaurant App Download Link (Shared in WhatsApp &amp; Email Invites)</h2>
  <form method="post" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
    <input type="hidden" name="form" value="save_download_url">
    <div class="form-row" style="margin:0;flex:1;min-width:260px;">
      <label>APK / App Download URL</label>
      <input type="url" name="download_url" value="<?= htmlspecialchars($appDownloadUrl) ?>" placeholder="https://boigrify.store/downloads/busnstay-restaurant.apk" required>
    </div>
    <button type="submit" class="btn">Save Link</button>
  </form>
</div>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">Add a Restaurant</h2>
  <form method="post">
    <input type="hidden" name="form" value="new_vendor">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;">
      <div class="form-row"><label>Restaurant name *</label><input type="text" name="restaurant_name" required></div>
      <div class="form-row">
        <label>Serves stop *</label>
        <select name="stop_id" required>
          <?php foreach ($stops as $s): ?><option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['name']) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="form-row"><label>Avg prep time (min)</label><input type="number" name="avg_prep_minutes" value="15" min="1"></div>
      <div class="form-row"><label>Restaurant WhatsApp / Phone</label><input type="text" name="owner_phone" placeholder="+260977..."></div>
      <div class="form-row"><label>Restaurant Email (for Gmail invite)</label><input type="email" name="owner_email" placeholder="kitchen@restaurant.com"></div>
      <div class="form-row"><label>Contact Name</label><input type="text" name="owner_name" placeholder="Manager name"></div>
    </div>
    <div class="form-row"><label>Description (optional)</label><textarea name="description" rows="2"></textarea></div>
    <button type="submit" class="btn">Add Restaurant &amp; Generate Code</button>
  </form>
</div>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">All Restaurants (<?= count($vendors) ?>)</h2>
  <table>
    <thead><tr><th>Restaurant</th><th>Login Code</th><th>Contact</th><th>Status</th><th>Share App &amp; Code</th><th>Actions</th></tr></thead>
    <tbody>
      <?php foreach ($vendors as $v): ?>
      <?php
        $code = $v['login_code'] ?: '—';
        $shareMsg = "Welcome {$v['name']} to busNstay!\n\n"
                  . "1. Download the busNstay Restaurant App:\n{$appDownloadUrl}\n\n"
                  . "2. Open the app and sign in with your Restaurant Code:\n*{$code}*\n\n"
                  . "You will receive instant order notifications once payments are approved.";
        $waDigits = preg_replace('/\D+/', '', (string) ($v['owner_phone'] ?? ''));
        if (str_starts_with($waDigits, '0') && strlen($waDigits) === 10) {
            $waDigits = '260' . substr($waDigits, 1);
        }
        $waHref = 'https://wa.me/' . $waDigits . '?text=' . rawurlencode($shareMsg);
        $mailtoHref = 'mailto:' . rawurlencode((string) ($v['owner_email'] ?? ''))
                    . '?subject=' . rawurlencode("busNstay Restaurant App & Login Code ({$code})")
                    . '&body=' . rawurlencode(str_replace('*', '', $shareMsg));
      ?>
      <tr>
        <td>
          <strong><?= htmlspecialchars($v['name']) ?></strong><br>
          <span class="subtle"><?= htmlspecialchars($v['stop_name']) ?> &middot; <?= (int) $v['avg_prep_minutes'] ?>m</span>
        </td>
        <td>
          <span style="background:#0B2545;color:#F97316;padding:4px 9px;border-radius:6px;font-weight:700;font-family:monospace;letter-spacing:0.05em;">
            <?= htmlspecialchars($code) ?>
          </span>
          <form method="post" style="display:inline;margin-left:4px;">
            <input type="hidden" name="form" value="regen_code"><input type="hidden" name="restaurant_id" value="<?= $v['id'] ?>">
            <button type="submit" class="btn btn-outline" style="padding:2px 7px;font-size:11px;" title="Generate new code">&#8635;</button>
          </form>
        </td>
        <td>
          <?= htmlspecialchars($v['owner_phone'] ?: '—') ?><br>
          <span class="subtle"><?= htmlspecialchars($v['owner_email'] ?: '') ?></span>
        </td>
        <td>
          <span class="badge badge-<?= $v['is_open'] ? 'picked_up' : 'cancelled' ?>"><?= $v['is_open'] ? 'Open' : 'Closed' ?></span>
          <?php if ($v['is_frozen']): ?><span class="badge badge-cancelled">Frozen</span><?php endif; ?>
        </td>
        <td style="white-space:nowrap;">
          <a href="<?= htmlspecialchars($waHref) ?>" target="_blank" rel="noopener" class="btn" style="background:#22C55E;color:#fff;padding:4px 10px;font-size:12px;">WhatsApp</a>
          <?php if (!empty($v['owner_email'])): ?>
            <form method="post" style="display:inline;">
              <input type="hidden" name="form" value="send_invite_email">
              <input type="hidden" name="to_email" value="<?= htmlspecialchars($v['owner_email']) ?>">
              <input type="hidden" name="rest_name" value="<?= htmlspecialchars($v['name']) ?>">
              <input type="hidden" name="login_code" value="<?= htmlspecialchars($code) ?>">
              <input type="hidden" name="download_url" value="<?= htmlspecialchars($appDownloadUrl) ?>">
              <button type="submit" class="btn btn-outline" style="padding:4px 10px;font-size:12px;">Send Email</button>
            </form>
          <?php else: ?>
            <a href="<?= htmlspecialchars($mailtoHref) ?>" class="btn btn-outline" style="padding:4px 10px;font-size:12px;">Gmail</a>
          <?php endif; ?>
        </td>
        <td style="white-space:nowrap;">
          <a href="menu_items.php?restaurant_id=<?= rawurlencode($v['id']) ?>" class="btn" style="padding:4px 10px;font-size:12px;">Menu</a>
          <form method="post" style="display:inline;">
            <input type="hidden" name="form" value="toggle_open"><input type="hidden" name="restaurant_id" value="<?= $v['id'] ?>">
            <button type="submit" class="btn btn-outline" style="padding:4px 10px;font-size:12px;"><?= $v['is_open'] ? 'Close' : 'Open' ?></button>
          </form>
          <button type="button" class="btn btn-outline" style="padding:4px 10px;font-size:12px;" onclick="const r=document.getElementById('edit-<?= $v['id'] ?>');r.style.display=r.style.display==='table-row'?'none':'table-row'">Edit</button>
          <form method="post" style="display:inline;" onsubmit="return confirm('Delete this restaurant?');">
            <input type="hidden" name="form" value="delete_vendor"><input type="hidden" name="restaurant_id" value="<?= $v['id'] ?>">
            <button type="submit" class="btn btn-danger" style="padding:4px 10px;font-size:12px;">Delete</button>
          </form>
        </td>
      </tr>
      <tr id="edit-<?= $v['id'] ?>" style="display:none;background:var(--cream);">
        <td colspan="6">
          <form method="post" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;padding:10px 0;">
            <input type="hidden" name="form" value="update_vendor"><input type="hidden" name="restaurant_id" value="<?= $v['id'] ?>">
            <div class="form-row" style="margin:0;"><label>Name</label><input type="text" name="name" value="<?= htmlspecialchars($v['name']) ?>" required></div>
            <div class="form-row" style="margin:0;"><label>Description</label><input type="text" name="description" value="<?= htmlspecialchars($v['description'] ?? '') ?>"></div>
            <div class="form-row" style="margin:0;">
              <label>Stop</label>
              <select name="stop_id">
                <?php foreach ($stops as $s): ?><option value="<?= $s['id'] ?>" <?= $s['id'] === $v['stop_id'] ? 'selected' : '' ?>><?= htmlspecialchars($s['name']) ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="form-row" style="margin:0;"><label>Prep (min)</label><input type="number" name="avg_prep_minutes" value="<?= (int) $v['avg_prep_minutes'] ?>" style="width:80px;"></div>
            <button type="submit" class="btn">Save</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$vendors): ?><tr><td colspan="6" class="subtle">No restaurants yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
