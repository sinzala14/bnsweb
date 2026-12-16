<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../backend/includes/mailer.php';
admin_require_login(false);
$pdo = admin_db();

$appDownloadUrl = trim((string) ($pdo->query("SELECT value FROM system_settings WHERE key = 'restaurant_app_download_url'")->fetchColumn() ?: 'https://boigrify.store/downloads/busnstay-restaurant.apk'));

$message = '';
$waInviteLink = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $restId = $_POST['restaurant_id'] ?? '';
    if (($_POST['action'] ?? '') === 'approve' && $restId) {
        $rStmt = $pdo->prepare(
            "SELECT r.id, r.name, r.login_code, u.email AS owner_email, u.phone AS owner_phone
             FROM restaurants r JOIN users u ON u.id = r.owner_user_id WHERE r.id = ?"
        );
        $rStmt->execute([$restId]);
        $rest = $rStmt->fetch();

        if ($rest) {
            $code = $rest['login_code'] ?: ('RST-' . strtoupper(substr(str_replace('-', '', $rest['id']), 0, 6)));
            $pdo->prepare("UPDATE restaurants SET approval_status = 'approved', is_open = true, login_code = ?, rejection_reason = NULL WHERE id = ?")
                ->execute([$code, $restId]);

            $emailNote = '';
            if (!empty($rest['owner_email']) && filter_var($rest['owner_email'], FILTER_VALIDATE_EMAIL)) {
                $subject = "Approved! Your busNstay Restaurant Login Code ({$code})";
                $html = build_busnstay_code_email_html(
                    "Welcome {$rest['name']}!",
                    "Your restaurant has been approved on busNstay! Open the Restaurant App and sign in with your Restaurant Code:",
                    $code,
                    "App download link: {$appDownloadUrl}"
                );
                $sent = send_resend_email(
                    $rest['owner_email'],
                    $subject,
                    $html,
                    "Congratulations {$rest['name']}! Your restaurant is approved.\n\nRestaurant Login Code: {$code}\nDownload App: {$appDownloadUrl}"
                );
                $emailNote = $sent['ok'] ? " Approval email + code sent to {$rest['owner_email']}." : ' (Email warning: ' . ($sent['error'] ?? '') . ')';
            }

            $shareMsg = "Congratulations {$rest['name']}! Your busNstay restaurant is APPROVED.\n\n"
                      . "1. Download the Restaurant App:\n{$appDownloadUrl}\n\n"
                      . "2. Sign in using your Restaurant Code:\n*{$code}*";
            $waDigits = preg_replace('/\D+/', '', (string) ($rest['owner_phone'] ?? ''));
            if (str_starts_with($waDigits, '0') && strlen($waDigits) === 10) {
                $waDigits = '260' . substr($waDigits, 1);
            }
            $waInviteLink = 'https://wa.me/' . $waDigits . '?text=' . rawurlencode($shareMsg);
            $message = "Restaurant \"{$rest['name']}\" approved! Login Code: {$code}.{$emailNote}";
        }
    } elseif (($_POST['action'] ?? '') === 'reject' && $restId) {
        $pdo->prepare("UPDATE restaurants SET approval_status = 'rejected', rejection_reason = ? WHERE id = ?")
            ->execute([$_POST['reason'] ?: null, $restId]);
        $message = 'Restaurant application rejected.';
    }
}

$pending = $pdo->query(
    "SELECT r.id, r.name, r.description, r.created_at, r.business_doc_url, r.owner_id_doc_url,
            s.name AS stop_name, u.full_name AS owner_name, u.email AS owner_email, u.phone AS owner_phone
     FROM restaurants r JOIN stops s ON s.id = r.stop_id JOIN users u ON u.id = r.owner_user_id
     WHERE r.approval_status = 'pending' ORDER BY r.created_at ASC"
)->fetchAll();

$pageTitle = 'Pending Restaurants — BusNstay Admin';
$active = 'pending';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header"><h1>Pending Restaurants</h1></div>
<p class="subtle" style="margin-bottom:20px;">Review submitted business documents and owner IDs. Approving automatically emails their Restaurant Login Code + app download link.</p>

<?php if ($message): ?>
  <div class="card" style="background:#DCFCE7;border-color:#86EFAC;color:#14532D;font-weight:600;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
    <span><?= htmlspecialchars($message) ?></span>
    <?php if ($waInviteLink): ?>
      <a href="<?= htmlspecialchars($waInviteLink) ?>" target="_blank" rel="noopener" class="btn" style="background:#22C55E;color:#fff;">Send Code on WhatsApp &rarr;</a>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php if (!$pending): ?>
  <div class="card subtle">No pending restaurant applications right now.</div>
<?php endif; ?>

<?php foreach ($pending as $r): ?>
<div class="card">
  <h2 style="margin-top:0;font-size:17px;"><?= htmlspecialchars($r['name']) ?></h2>
  <p class="subtle" style="margin:4px 0 12px;"><?= htmlspecialchars($r['description'] ?? 'No description provided.') ?></p>
  <table style="margin-bottom:14px;">
    <tr><td class="subtle" style="width:150px;">Stop</td><td><?= htmlspecialchars($r['stop_name']) ?></td></tr>
    <tr><td class="subtle">Owner</td><td><?= htmlspecialchars($r['owner_name']) ?></td></tr>
    <tr><td class="subtle">Email</td><td><a href="mailto:<?= htmlspecialchars($r['owner_email']) ?>"><?= htmlspecialchars($r['owner_email']) ?></a></td></tr>
    <tr><td class="subtle">Phone / WhatsApp</td><td><a href="tel:<?= htmlspecialchars($r['owner_phone']) ?>"><?= htmlspecialchars($r['owner_phone']) ?></a></td></tr>
    <tr>
      <td class="subtle">Business Document</td>
      <td>
        <?php if (!empty($r['business_doc_url'])): ?>
          <a href="doc.php?file=<?= rawurlencode(basename($r['business_doc_url'])) ?>" target="_blank" class="btn btn-outline" style="padding:4px 10px;font-size:12px;">View Business Doc &nearr;</a>
        <?php else: ?>
          <span class="subtle">Not uploaded</span>
        <?php endif; ?>
      </td>
    </tr>
    <tr>
      <td class="subtle">Owner National ID</td>
      <td>
        <?php if (!empty($r['owner_id_doc_url'])): ?>
          <a href="doc.php?file=<?= rawurlencode(basename($r['owner_id_doc_url'])) ?>" target="_blank" class="btn btn-outline" style="padding:4px 10px;font-size:12px;">View Owner ID &nearr;</a>
        <?php else: ?>
          <span class="subtle">Not uploaded</span>
        <?php endif; ?>
      </td>
    </tr>
    <tr><td class="subtle">Submitted</td><td><?= date('d M Y, H:i', strtotime($r['created_at'])) ?></td></tr>
  </table>
  <div style="display:flex;gap:10px;flex-wrap:wrap;">
    <form method="post">
      <input type="hidden" name="action" value="approve">
      <input type="hidden" name="restaurant_id" value="<?= $r['id'] ?>">
      <button type="submit" class="btn" style="background:#15803D;color:#fff;">Approve &amp; Send Login Code</button>
    </form>
    <form method="post" style="display:flex;gap:8px;align-items:center;flex:1;">
      <input type="hidden" name="action" value="reject">
      <input type="hidden" name="restaurant_id" value="<?= $r['id'] ?>">
      <input type="text" name="reason" placeholder="Rejection reason (optional)" style="flex:1;">
      <button type="submit" class="btn btn-outline">Reject</button>
    </form>
  </div>
</div>
<?php endforeach; ?>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
