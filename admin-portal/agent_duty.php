<?php
/**
 * Admin Console — Agents on Duty, Stop Dispatch (Round-Robin), Off-Duty Approvals,
 * Personal Keys & 1-Tap WhatsApp Sharing of Agent App + Personal Key.
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../backend/includes/mailer.php';
require_once __DIR__ . '/../backend/includes/agent_dispatch.php';
admin_require_login(false); // Full admin only
$pdo = admin_db();
ensure_agent_dispatch_schema($pdo);

$flash = '';
$flashIsError = false;
$flashWhatsappUrl = '';
$flashWhatsappLabel = '';

$allStops = $pdo->query('SELECT id, name, sequence_no FROM stops ORDER BY sequence_no ASC, name ASC')->fetchAll();
$stopsById = [];
foreach ($allStops as $st) {
    $stopsById[$st['id']] = $st['name'];
}

$agentApkUrl = trim((string) ($pdo->query("SELECT value FROM system_settings WHERE key = 'agent_app_download_url'")->fetchColumn() ?: 'https://boigrify.store/downloads/busnstay-agent.apk'));

function format_whatsapp_digits(string $phone): string {
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (str_starts_with($digits, '00')) {
        $digits = substr($digits, 2);
    }
    if (str_starts_with($digits, '0') && strlen($digits) === 10) {
        $digits = '260' . substr($digits, 1);
    } elseif (strlen($digits) === 9 && preg_match('/^[79]/', $digits)) {
        $digits = '260' . $digits;
    }
    return $digits;
}

function build_agent_share_message(string $fullName, ?string $stopName, ?int $agentNum, string $pinCode, string $apkUrl): string {
    $roleLine = $stopName
        ? "Assigned Stop: *{$stopName}*" . ($agentNum ? " (Stop Agent *#{$agentNum}*)" : '')
        : 'Role: *busNstay Agent*';
    return "Hello {$fullName}, welcome to the busNstay Agent team!\n\n"
         . "{$roleLine}\n\n"
         . "1. Download the *busNstay Agent App*:\n{$apkUrl}\n\n"
         . "2. Open the app and sign in using your *Personal Key*:\n*{$pinCode}*\n"
         . "_(Use this same Personal Key for order payment approvals.)_\n\n"
         . "Keep notifications enabled so you receive instant stop delivery alerts.";
}

function build_agent_whatsapp_url(string $phone, string $message): string {
    $waDigits = format_whatsapp_digits($phone);
    $base = $waDigits !== '' ? ('https://wa.me/' . $waDigits) : 'https://wa.me/';
    return $base . '?text=' . rawurlencode($message);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'set_duty_email') {
        $email = strtolower(trim($_POST['agent_email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $flash = 'Please enter a valid email address (or leave blank to pause web ordering).';
            $flashIsError = true;
        } else {
            $pdo->prepare(
                "INSERT INTO system_settings (key, value, updated_by, updated_at)
                 VALUES ('agent_on_duty_email', ?, ?, now())
                 ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_by = EXCLUDED.updated_by, updated_at = now()"
            )->execute([$email, $_SESSION['admin_id']]);

            $flash = $email !== ''
                ? 'Approval Code email set to ' . $email . '. Customers can place web orders.'
                : 'Approval Code email cleared. Customer web checkout is paused until set.';
        }
    } elseif ($action === 'save_agent_apk_url') {
        $dlUrl = trim($_POST['agent_app_download_url'] ?? '');
        $pdo->prepare(
            "INSERT INTO system_settings (key, value, updated_by, updated_at)
             VALUES ('agent_app_download_url', ?, ?, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_by = EXCLUDED.updated_by, updated_at = now()"
        )->execute([$dlUrl, $_SESSION['admin_id']]);
        $agentApkUrl = $dlUrl ?: $agentApkUrl;
        $flash = 'Agent App download link updated.';
    } elseif ($action === 'set_employee_pin' || $action === 'regen_employee_pin') {
        $userId = trim($_POST['user_id'] ?? '');
        $pin = $action === 'regen_employee_pin'
            ? generate_unique_personal_key($pdo, $userId ?: null)
            : trim($_POST['employee_pin'] ?? '');

        if (!$userId || !preg_match('/^[0-9]{4,8}$/', $pin)) {
            $flash = 'Personal Key (Employee PIN) must be 4 to 8 digits.';
            $flashIsError = true;
        } else {
            $conflict = find_conflicting_personal_key($pdo, $pin, $userId);
            if ($conflict) {
                $flash = 'That Personal Key is already assigned to ' . $conflict['full_name'] . '. Choose a unique key so Agent App login identifies each agent.';
                $flashIsError = true;
            } else {
                $pinHash = password_hash($pin, PASSWORD_BCRYPT);
                $pdo->prepare(
                    "UPDATE users
                     SET employee_pin_hash = ?, employee_pin_code = ?, updated_at = now()
                     WHERE id = ? AND role IN ('admin', 'agent')"
                )->execute([$pinHash, $pin, $userId]);

                $uStmt = $pdo->prepare(
                    'SELECT u.full_name, u.phone, u.agent_number, s.name AS stop_name
                     FROM users u LEFT JOIN stops s ON s.id = u.agent_stop_id WHERE u.id = ?'
                );
                $uStmt->execute([$userId]);
                $uInfo = $uStmt->fetch();

                $flash = 'Personal Key updated to ' . $pin . ($uInfo ? ' for ' . $uInfo['full_name'] : '') . '!';
                if ($uInfo && !empty($uInfo['phone'])) {
                    $msg = build_agent_share_message(
                        $uInfo['full_name'],
                        $uInfo['stop_name'] ?? null,
                        $uInfo['agent_number'] !== null ? (int) $uInfo['agent_number'] : null,
                        $pin,
                        $agentApkUrl
                    );
                    $flashWhatsappUrl = build_agent_whatsapp_url((string) $uInfo['phone'], $msg);
                    $flashWhatsappLabel = 'Share App & Key on WhatsApp to ' . $uInfo['full_name'];
                }
            }
        }
    } elseif ($action === 'update_agent_phone') {
        $userId = trim($_POST['user_id'] ?? '');
        $phone  = trim($_POST['phone'] ?? '');
        if ($userId === '' || $phone === '') {
            $flash = 'Enter a valid WhatsApp / phone number.';
            $flashIsError = true;
        } else {
            try {
                $pdo->prepare("UPDATE users SET phone = ?, updated_at = now() WHERE id = ? AND role IN ('agent', 'admin')")
                    ->execute([$phone, $userId]);
                $flash = 'Agent WhatsApp / phone number updated.';
            } catch (Throwable $e) {
                $flash = 'Could not update phone (may already belong to another user): ' . $e->getMessage();
                $flashIsError = true;
            }
        }
    } elseif ($action === 'send_agent_invite_email') {
        $toEmail   = trim($_POST['to_email'] ?? '');
        $agentName = trim($_POST['agent_name'] ?? '');
        $pinCode   = trim($_POST['pin_code'] ?? '');
        $stopLabel = trim($_POST['stop_label'] ?? '');
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL) || $pinCode === '') {
            $flash = 'Valid agent email and Personal Key are required to send email invite.';
            $flashIsError = true;
        } else {
            $subject = "Your busNstay Agent App & Personal Key ({$pinCode})";
            $intro = ($stopLabel !== '' ? "Assigned to {$stopLabel}. " : '')
                   . 'Download the busNstay Agent App and sign in using your Personal Key below:';
            $html = build_busnstay_code_email_html("Welcome {$agentName}!", $intro, $pinCode, "Download link: {$agentApkUrl}");
            $text = build_agent_share_message($agentName, $stopLabel ?: null, null, $pinCode, $agentApkUrl);
            $sent = send_resend_email($toEmail, $subject, $html, str_replace('*', '', $text));
            if ($sent['ok']) {
                $flash = "Agent App link & Personal Key emailed to {$toEmail}!";
            } else {
                $flash = 'Email failed: ' . ($sent['error'] ?? 'Check RESEND_API_KEY');
                $flashIsError = true;
            }
        }
    } elseif ($action === 'create_agent') {
        $fullName    = trim($_POST['full_name'] ?? '');
        $email       = strtolower(trim($_POST['email'] ?? ''));
        $phone       = trim($_POST['phone'] ?? '');
        $password    = trim($_POST['password'] ?? '');
        $pinInput    = trim($_POST['employee_pin'] ?? '');
        $stopId      = trim($_POST['agent_stop_id'] ?? '');
        $agentNumRaw = trim($_POST['agent_number'] ?? '');
        $startOnDuty = !empty($_POST['start_on_duty']);

        if ($fullName === '' || $email === '' || $phone === '') {
            $flash = 'Fill in agent full name, email, and WhatsApp phone number.';
            $flashIsError = true;
        } elseif ($stopId === '' || !isset($stopsById[$stopId])) {
            $flash = 'Select the Stop this agent is linked to.';
            $flashIsError = true;
        } elseif ($pinInput !== '' && !preg_match('/^[0-9]{4,8}$/', $pinInput)) {
            $flash = 'Personal Key must be 4 to 8 digits (or leave blank to auto-generate).';
            $flashIsError = true;
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $flash = 'Enter a valid email address.';
            $flashIsError = true;
        } else {
            $existingStmt = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1');
            $existingStmt->execute([$email]);
            $existingUserId = $existingStmt->fetchColumn() ?: null;

            $pin = $pinInput !== ''
                ? $pinInput
                : generate_unique_personal_key($pdo, $existingUserId ? (string) $existingUserId : null);

            $conflict = find_conflicting_personal_key($pdo, $pin, $existingUserId ? (string) $existingUserId : null);
            if ($conflict) {
                $flash = 'Personal Key is already used by ' . $conflict['full_name'] . '. Every agent must have a unique Personal Key.';
                $flashIsError = true;
            } else {
                $agentNumber = ($agentNumRaw !== '' && ctype_digit($agentNumRaw) && (int) $agentNumRaw > 0)
                    ? (int) $agentNumRaw
                    : next_available_agent_number($pdo, $stopId, $existingUserId ? (string) $existingUserId : null);

                try {
                    $effectivePass = strlen($password) >= 6 ? $password : bin2hex(random_bytes(6));
                    $hash    = password_hash($effectivePass, PASSWORD_BCRYPT);
                    $pinHash = password_hash($pin, PASSWORD_BCRYPT);

                    $stmt = $pdo->prepare(
                        "INSERT INTO users (
                            full_name, phone, email, password_hash, employee_pin_hash, employee_pin_code,
                            role, agent_stop_id, agent_number, is_on_duty, cycle_handled_count,
                            email_verified, email_verified_at
                         ) VALUES (?, ?, ?, ?, ?, ?, 'agent', ?, ?, ?, 0, true, now())
                         ON CONFLICT (email) DO UPDATE
                         SET full_name = EXCLUDED.full_name,
                             phone = EXCLUDED.phone,
                             password_hash = EXCLUDED.password_hash,
                             employee_pin_hash = EXCLUDED.employee_pin_hash,
                             employee_pin_code = EXCLUDED.employee_pin_code,
                             role = 'agent',
                             agent_stop_id = EXCLUDED.agent_stop_id,
                             agent_number = EXCLUDED.agent_number,
                             is_on_duty = EXCLUDED.is_on_duty,
                             is_frozen = false,
                             email_verified = true,
                             updated_at = now()"
                    );
                    $stmt->execute([
                        $fullName,
                        $phone,
                        $email,
                        $hash,
                        $pinHash,
                        $pin,
                        $stopId,
                        $agentNumber,
                        $startOnDuty ? 'true' : 'false',
                    ]);

                    if (!empty($_POST['set_on_duty_email'])) {
                        $pdo->prepare(
                            "INSERT INTO system_settings (key, value, updated_by, updated_at)
                             VALUES ('agent_on_duty_email', ?, ?, now())
                             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_by = EXCLUDED.updated_by, updated_at = now()"
                        )->execute([$email, $_SESSION['admin_id']]);
                    }

                    $stopName = $stopsById[$stopId];
                    $flash = "Stop Agent #{$agentNumber} ({$fullName}) linked to {$stopName} — Personal Key: {$pin}";
                    $msg = build_agent_share_message($fullName, $stopName, $agentNumber, $pin, $agentApkUrl);
                    $flashWhatsappUrl = build_agent_whatsapp_url($phone, $msg);
                    $flashWhatsappLabel = "Send App & Key ({$pin}) on WhatsApp to {$fullName}";
                } catch (Throwable $e) {
                    if (str_contains($e->getMessage(), 'idx_users_stop_agent_number')) {
                        $flash = "Agent #{$agentNumber} is already taken at {$stopsById[$stopId]}. Leave Agent # blank to auto-assign the lowest free number.";
                    } else {
                        $flash = 'Could not save agent: ' . $e->getMessage();
                    }
                    $flashIsError = true;
                }
            }
        }
    } elseif ($action === 'update_stop_assignment') {
        $userId      = trim($_POST['user_id'] ?? '');
        $stopId      = trim($_POST['agent_stop_id'] ?? '');
        $agentNumRaw = trim($_POST['agent_number'] ?? '');

        if (!$userId) {
            $flash = 'Missing agent ID.';
            $flashIsError = true;
        } elseif ($stopId === '') {
            $pdo->prepare("UPDATE users SET agent_stop_id = NULL, agent_number = NULL, cycle_handled_count = 0, updated_at = now() WHERE id = ? AND role = 'agent'")
                ->execute([$userId]);
            $flash = 'Agent unlinked from stop.';
        } elseif (!isset($stopsById[$stopId])) {
            $flash = 'Invalid stop selected.';
            $flashIsError = true;
        } else {
            $agentNumber = ($agentNumRaw !== '' && ctype_digit($agentNumRaw) && (int) $agentNumRaw > 0)
                ? (int) $agentNumRaw
                : next_available_agent_number($pdo, $stopId, $userId);
            try {
                $pdo->prepare(
                    "UPDATE users
                     SET agent_stop_id = ?, agent_number = ?, cycle_handled_count = 0, updated_at = now()
                     WHERE id = ?"
                )->execute([$stopId, $agentNumber, $userId]);
                $flash = "Updated to {$stopsById[$stopId]} — Agent #{$agentNumber}.";
            } catch (Throwable $e) {
                $flash = "Agent #{$agentNumber} is already assigned at {$stopsById[$stopId]}. Choose another number.";
                $flashIsError = true;
            }
        }
    } elseif ($action === 'set_agent_duty_state') {
        $userId    = trim($_POST['user_id'] ?? '');
        $newOnDuty = ($_POST['is_on_duty'] ?? '') === '1';

        $uStmt = $pdo->prepare(
            "SELECT u.id, u.full_name, u.firebase_device_token, u.agent_stop_id, s.name AS stop_name
             FROM users u LEFT JOIN stops s ON s.id = u.agent_stop_id
             WHERE u.id = ? LIMIT 1"
        );
        $uStmt->execute([$userId]);
        $ag = $uStmt->fetch();

        if ($ag) {
            $pdo->prepare('UPDATE users SET is_on_duty = ?, cycle_handled_count = 0, updated_at = now() WHERE id = ?')
                ->execute([$newOnDuty ? 'true' : 'false', $userId]);

            $reassigned = 0;
            if (!$newOnDuty) {
                $reassigned = reassign_pending_orders_for_agent($pdo, $userId);
            }

            if (!empty($ag['firebase_device_token'])) {
                $stopLabel = $ag['stop_name'] ?: 'your stop';
                firebase_send_push(
                    (string) $ag['firebase_device_token'],
                    $newOnDuty ? 'You Are Now On Duty' : 'Marked Off Duty by Admin',
                    $newOnDuty
                        ? "Admin put you On Duty at {$stopLabel}. You will now receive orders in rotation."
                        : "Admin marked you Off Duty at {$stopLabel}.",
                    ['type' => 'duty_status_changed', 'is_on_duty' => $newOnDuty ? '1' : '0']
                );
            }

            $flash = $ag['full_name'] . ' is now ' . ($newOnDuty ? 'ON DUTY' : 'OFF DUTY')
                   . ($reassigned > 0 ? " ({$reassigned} pending order(s) reassigned to next agent)." : '.');
        }
    } elseif ($action === 'review_leave_request') {
        $reqId       = trim($_POST['request_id'] ?? '');
        $decision    = ($_POST['decision'] ?? '') === 'approve' ? 'approved' : 'rejected';
        $adminNote   = trim($_POST['admin_note'] ?? '');
        $doReassign  = !empty($_POST['reassign_orders']);

        $rStmt = $pdo->prepare(
            "SELECT lr.*, u.full_name, u.firebase_device_token, s.name AS stop_name
             FROM agent_leave_requests lr
             JOIN users u ON u.id = lr.agent_id
             LEFT JOIN stops s ON s.id = COALESCE(lr.stop_id, u.agent_stop_id)
             WHERE lr.id = ? AND lr.status = 'pending'
             LIMIT 1"
        );
        $rStmt->execute([$reqId]);
        $req = $rStmt->fetch();

        if (!$req) {
            $flash = 'Leave request not found or already processed.';
            $flashIsError = true;
        } else {
            $pdo->prepare(
                "UPDATE agent_leave_requests
                 SET status = ?, admin_note = ?, reviewed_by = ?, reviewed_at = now()
                 WHERE id = ?"
            )->execute([$decision, $adminNote !== '' ? $adminNote : null, $_SESSION['admin_id'], $reqId]);

            $reassigned = 0;
            if ($decision === 'approved') {
                $pdo->prepare('UPDATE users SET is_on_duty = false, cycle_handled_count = 0, updated_at = now() WHERE id = ?')
                    ->execute([$req['agent_id']]);
                if ($doReassign) {
                    $reassigned = reassign_pending_orders_for_agent($pdo, $req['agent_id']);
                }
            }

            if (!empty($req['firebase_device_token'])) {
                $title = $decision === 'approved' ? 'Off-Duty Approved' : 'Off-Duty Request Declined';
                $body  = $decision === 'approved'
                    ? 'Admin approved your off-duty request.' . ($adminNote !== '' ? " Note: {$adminNote}" : '')
                    : 'Admin declined your off-duty request — you remain On Duty.' . ($adminNote !== '' ? " Note: {$adminNote}" : '');
                firebase_send_push(
                    (string) $req['firebase_device_token'],
                    $title,
                    $body,
                    ['type' => 'leave_request_reviewed', 'status' => $decision]
                );
            }

            $flash = ($decision === 'approved'
                ? 'Approved off-duty request for ' . $req['full_name'] . ' — marked OFF DUTY'
                : 'Declined off-duty request for ' . $req['full_name'] . ' — remains ON DUTY')
                . ($reassigned > 0 ? " ({$reassigned} pending order(s) reassigned)." : '.');
        }
    } elseif ($action === 'reset_stop_circle') {
        $stopId = trim($_POST['stop_id'] ?? '');
        if ($stopId && isset($stopsById[$stopId])) {
            $pdo->prepare("UPDATE users SET cycle_handled_count = 0 WHERE role = 'agent' AND agent_stop_id = ?")
                ->execute([$stopId]);
            $flash = "Round-robin circle reset for {$stopsById[$stopId]} — next order starts from lowest Agent #.";
        }
    } elseif ($action === 'toggle_agent_freeze') {
        $pdo->prepare("UPDATE users SET is_frozen = NOT is_frozen, updated_at = now() WHERE id = ? AND role = 'agent'")
            ->execute([$_POST['user_id'] ?? '']);
        $flash = 'Agent account freeze status updated.';
    }
}

$currentDutyEmail = trim((string) ($pdo->query("SELECT value FROM system_settings WHERE key = 'agent_on_duty_email'")->fetchColumn() ?: ''));

$pendingLeaves = $pdo->query(
    "SELECT lr.*, u.full_name, u.phone, u.agent_number, s.name AS stop_name,
            (SELECT COUNT(*) FROM orders o
             WHERE o.assigned_agent_id = u.id
               AND o.delivery_status = 'pending'
               AND o.status IN ('confirmed', 'preparing', 'ready')) AS pending_orders_count
     FROM agent_leave_requests lr
     JOIN users u ON u.id = lr.agent_id
     LEFT JOIN stops s ON s.id = COALESCE(lr.stop_id, u.agent_stop_id)
     WHERE lr.status = 'pending'
     ORDER BY lr.created_at ASC"
)->fetchAll();

$recentLeaves = $pdo->query(
    "SELECT lr.*, u.full_name, u.agent_number, s.name AS stop_name, adm.full_name AS reviewer_name
     FROM agent_leave_requests lr
     JOIN users u ON u.id = lr.agent_id
     LEFT JOIN stops s ON s.id = COALESCE(lr.stop_id, u.agent_stop_id)
     LEFT JOIN users adm ON adm.id = lr.reviewed_by
     WHERE lr.status <> 'pending'
     ORDER BY lr.reviewed_at DESC NULLS LAST
     LIMIT 10"
)->fetchAll();

$agents = $pdo->query(
    "SELECT u.id, u.full_name, u.email, u.phone, u.role, u.is_frozen,
            u.employee_pin_code, u.agent_stop_id, u.agent_number, u.is_on_duty,
            u.cycle_handled_count, u.total_assigned_orders,
            (u.employee_pin_hash IS NOT NULL) AS has_pin,
            (u.firebase_device_token IS NOT NULL AND u.firebase_device_token <> '') AS has_push,
            s.name AS stop_name, s.sequence_no
     FROM users u
     LEFT JOIN stops s ON s.id = u.agent_stop_id
     WHERE u.role IN ('agent', 'admin')
     ORDER BY
        CASE WHEN u.role = 'agent' THEN 0 ELSE 1 END,
        COALESCE(s.sequence_no, 999) ASC,
        COALESCE(u.agent_number, 999999) ASC,
        u.full_name ASC"
)->fetchAll();

// Summary per stop for visual round-robin circle overview
$stopSummaries = [];
foreach ($allStops as $st) {
    $stopSummaries[$st['id']] = [
        'name'       => $st['name'],
        'on_duty'    => 0,
        'off_duty'   => 0,
        'next_agent' => null,
    ];
}
foreach ($agents as $ag) {
    if ($ag['role'] !== 'agent' || empty($ag['agent_stop_id']) || !isset($stopSummaries[$ag['agent_stop_id']])) {
        continue;
    }
    $sid = $ag['agent_stop_id'];
    if ($ag['is_on_duty'] && !$ag['is_frozen']) {
        $stopSummaries[$sid]['on_duty']++;
        if ((int) $ag['cycle_handled_count'] === 0 && $stopSummaries[$sid]['next_agent'] === null) {
            $stopSummaries[$sid]['next_agent'] = '#' . ($ag['agent_number'] ?? '?') . ' ' . $ag['full_name'];
        }
    } else {
        $stopSummaries[$sid]['off_duty']++;
    }
}
foreach ($agents as $ag) {
    if ($ag['role'] === 'agent' && !empty($ag['agent_stop_id']) && $ag['is_on_duty'] && !$ag['is_frozen']) {
        $sid = $ag['agent_stop_id'];
        if (isset($stopSummaries[$sid]) && $stopSummaries[$sid]['next_agent'] === null) {
            $stopSummaries[$sid]['next_agent'] = '#' . ($ag['agent_number'] ?? '?') . ' ' . $ag['full_name'] . ' (new circle)';
        }
    }
}

$pageTitle = 'Agents on Duty & Stop Dispatch — BusNstay | Admin';
$active = 'agent_duty';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="page-header">
  <div>
    <h1>Agents on Duty &amp; Stop Dispatch</h1>
    <p class="subtle" style="margin:4px 0 0;">
      Link Stop Agents to their station (<strong>#1, #2, #3…</strong>), manage On-Duty status, and share the <strong>Agent App + Personal Key</strong> directly to their <strong>WhatsApp</strong> in one click.
    </p>
  </div>
</div>

<?php if ($flash): ?>
  <div class="card" style="background:<?= $flashIsError ? '#FEE2E2' : '#DCFCE7' ?>;border-color:<?= $flashIsError ? '#FCA5A5' : '#86EFAC' ?>;color:<?= $flashIsError ? '#991B1B' : '#14532D' ?>;font-weight:600;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
    <span><?= htmlspecialchars($flash) ?></span>
    <?php if ($flashWhatsappUrl !== ''): ?>
      <a href="<?= htmlspecialchars($flashWhatsappUrl) ?>" target="_blank" rel="noopener" class="btn btn-sm" style="background:#16A34A;color:#fff;">
        <?= htmlspecialchars($flashWhatsappLabel ?: 'Send on WhatsApp') ?> &rarr;
      </a>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php if ($pendingLeaves): ?>
  <div class="card" style="border:2px solid #F97316;background:#FFF7ED;">
    <h2 style="margin-top:0;font-size:17px;color:#9A3412;">
      Pending Agent Off-Duty / Sick Requests (<?= count($pendingLeaves) ?>)
    </h2>
    <p class="subtle" style="margin-top:0;">Review reasons submitted from the Agent App. Approving immediately sets the agent Off Duty and notifies their device.</p>
    <?php foreach ($pendingLeaves as $pl): ?>
      <div style="background:#FFFFFF;border:1px solid #FED7AA;border-radius:12px;padding:14px;margin-bottom:10px;">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;">
          <div>
            <strong><?= htmlspecialchars($pl['full_name']) ?></strong>
            <?php if ($pl['agent_number']): ?>
              <span class="badge badge-preparing">Agent #<?= (int) $pl['agent_number'] ?></span>
            <?php endif; ?>
            <?php if ($pl['stop_name']): ?>
              <span class="badge badge-confirmed"><?= htmlspecialchars($pl['stop_name']) ?></span>
            <?php endif; ?>
            <div class="subtle" style="margin-top:3px;">
              Phone: <?= htmlspecialchars($pl['phone']) ?> &middot; Requested <?= date('H:i, d M Y', strtotime($pl['created_at'])) ?>
              <?php if ((int) $pl['pending_orders_count'] > 0): ?>
                &middot; <strong style="color:#DC2626;"><?= (int) $pl['pending_orders_count'] ?> active pending order(s)</strong>
              <?php endif; ?>
            </div>
            <div style="margin-top:8px;padding:8px 12px;background:#FFFBF2;border-left:3px solid #F97316;border-radius:6px;">
              <strong>Reason:</strong> <?= nl2br(htmlspecialchars($pl['reason'])) ?>
            </div>
          </div>
          <form method="post" style="display:flex;flex-direction:column;gap:8px;min-width:260px;">
            <input type="hidden" name="action" value="review_leave_request">
            <input type="hidden" name="request_id" value="<?= htmlspecialchars($pl['id']) ?>">
            <input type="text" name="admin_note" placeholder="Optional note to agent..." style="padding:7px 10px;font-size:13px;">
            <label style="display:flex;align-items:center;gap:6px;font-size:12px;font-weight:500;">
              <input type="checkbox" name="reassign_orders" value="1" checked style="width:auto;">
              Reassign pending orders to next agent at stop
            </label>
            <div style="display:flex;gap:8px;">
              <button type="submit" name="decision" value="approve" class="btn btn-sm" style="background:#15803D;color:#fff;flex:1;">Approve Off Duty</button>
              <button type="submit" name="decision" value="reject" class="btn btn-outline btn-sm" style="color:#DC2626;border-color:#FCA5A5;">Decline</button>
            </div>
          </form>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">Stop Round-Robin Circle Overview</h2>
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;">
    <?php foreach ($stopSummaries as $sid => $sum): ?>
      <div style="border:1px solid var(--line);border-radius:12px;padding:12px;background:<?= $sum['on_duty'] > 0 ? '#F8FAFC' : '#FEF2F2' ?>;">
        <div style="display:flex;justify-content:space-between;align-items:center;">
          <strong><?= htmlspecialchars($sum['name']) ?></strong>
          <span class="badge badge-<?= $sum['on_duty'] > 0 ? 'picked_up' : 'cancelled' ?>">
            <?= (int) $sum['on_duty'] ?> On Duty
          </span>
        </div>
        <div class="subtle" style="font-size:12px;margin-top:6px;">
          Next Order Goes To:<br>
          <strong style="color:#0B2545;"><?= htmlspecialchars($sum['next_agent'] ?? 'No agent on duty') ?></strong>
        </div>
        <?php if ($sum['on_duty'] > 0): ?>
          <form method="post" style="margin-top:8px;">
            <input type="hidden" name="action" value="reset_stop_circle">
            <input type="hidden" name="stop_id" value="<?= htmlspecialchars($sid) ?>">
            <button type="submit" class="btn btn-outline btn-sm" style="padding:3px 8px;font-size:11px;">Restart Circle</button>
          </form>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">Add Stop Delivery Agent (Linked to Stop + Personal Key)</h2>
  <form method="post">
    <input type="hidden" name="action" value="create_agent">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;">
      <div class="form-row"><label>Full Name *</label><input type="text" name="full_name" required placeholder="e.g. Kelvin Phiri"></div>
      <div class="form-row">
        <label>Assigned Stop *</label>
        <select name="agent_stop_id" required>
          <option value="">Select stop...</option>
          <?php foreach ($allStops as $st): ?>
            <option value="<?= htmlspecialchars($st['id']) ?>"><?= htmlspecialchars($st['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-row"><label>Agent # at Stop (blank = auto)</label><input type="number" name="agent_number" min="1" placeholder="Auto lowest (1, 2...)"></div>
      <div class="form-row"><label>WhatsApp / Phone *</label><input type="text" name="phone" required placeholder="0977000111 or +260977..."></div>
      <div class="form-row"><label>Personal Key (blank = auto 6-digit)</label><input type="text" name="employee_pin" pattern="[0-9]{4,8}" inputmode="numeric" placeholder="Auto or 4–8 digits"></div>
      <div class="form-row"><label>Email *</label><input type="email" name="email" required placeholder="agent1@boigrify.store"></div>
      <div class="form-row"><label>Web Portal Password (optional)</label><input type="text" name="password" placeholder="Auto if left blank"></div>
    </div>
    <div style="display:flex;gap:20px;flex-wrap:wrap;margin:8px 0 14px;">
      <label style="display:inline-flex;align-items:center;gap:8px;font-weight:500;">
        <input type="checkbox" name="start_on_duty" value="1" checked style="width:auto;">
        Start On Duty at Stop immediately
      </label>
      <label style="display:inline-flex;align-items:center;gap:8px;font-weight:500;">
        <input type="checkbox" name="set_on_duty_email" value="1" style="width:auto;">
        Also set as Web Payment Approval Email
      </label>
    </div>
    <button type="submit" class="btn">Create Stop Agent &amp; Prepare WhatsApp Invite</button>
  </form>
</div>

<div class="card">
  <h2 style="margin-top:0;font-size:16px;">Stop Agents &amp; Duty Roster (<?= count($agents) ?>)</h2>
  <table>
    <thead>
      <tr>
        <th>Agent &amp; WhatsApp</th>
        <th>Stop &amp; Agent #</th>
        <th>Circle / Orders</th>
        <th>Personal Key</th>
        <th>Share App &amp; Key</th>
        <th>On-Duty Control</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($agents as $ag): ?>
        <?php
          $pinCode = trim((string) ($ag['employee_pin_code'] ?? ''));
          $stopLabel = !empty($ag['stop_name'])
              ? $ag['stop_name'] . ($ag['agent_number'] !== null ? ' (Agent #' . (int) $ag['agent_number'] . ')' : '')
              : '';
          $waHref = '';
          if ($pinCode !== '') {
              $shareMsg = build_agent_share_message(
                  (string) $ag['full_name'],
                  $ag['stop_name'] ?? null,
                  $ag['agent_number'] !== null ? (int) $ag['agent_number'] : null,
                  $pinCode,
                  $agentApkUrl
              );
              $waHref = build_agent_whatsapp_url((string) ($ag['phone'] ?? ''), $shareMsg);
          }
        ?>
        <tr>
          <td>
            <strong><?= htmlspecialchars($ag['full_name']) ?></strong>
            <span class="badge badge-<?= $ag['role'] === 'admin' ? 'confirmed' : 'preparing' ?>" style="margin-left:4px;"><?= ucfirst($ag['role']) ?></span>
            <?php if ($ag['has_push']): ?>
              <span class="badge badge-picked_up" title="Agent App FCM Push Active">Push Active</span>
            <?php endif; ?>
            <form method="post" style="display:flex;gap:5px;align-items:center;margin-top:5px;">
              <input type="hidden" name="action" value="update_agent_phone">
              <input type="hidden" name="user_id" value="<?= htmlspecialchars($ag['id']) ?>">
              <input type="text" name="phone" value="<?= htmlspecialchars($ag['phone']) ?>" placeholder="WhatsApp #" style="width:128px;padding:4px 7px;font-size:12px;">
              <button type="submit" class="btn btn-outline btn-sm" style="padding:3px 7px;font-size:11px;" title="Save WhatsApp number">Save #</button>
            </form>
            <?php if (!empty($ag['email'])): ?>
              <span class="subtle" style="font-size:11.5px;"><?= htmlspecialchars($ag['email']) ?></span>
            <?php endif; ?>
          </td>
          <td>
            <?php if ($ag['role'] === 'agent'): ?>
              <form method="post" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                <input type="hidden" name="action" value="update_stop_assignment">
                <input type="hidden" name="user_id" value="<?= htmlspecialchars($ag['id']) ?>">
                <select name="agent_stop_id" style="width:120px;padding:5px 8px;font-size:12px;">
                  <option value="">Unlinked</option>
                  <?php foreach ($allStops as $st): ?>
                    <option value="<?= htmlspecialchars($st['id']) ?>" <?= ($ag['agent_stop_id'] ?? '') === $st['id'] ? 'selected' : '' ?>>
                      <?= htmlspecialchars($st['name']) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
                <input type="number" name="agent_number" min="1" value="<?= $ag['agent_number'] !== null ? (int) $ag['agent_number'] : '' ?>" placeholder="#" title="Agent Number at Stop" style="width:58px;padding:5px 7px;font-size:12px;">
                <button type="submit" class="btn btn-outline btn-sm">Save</button>
              </form>
            <?php else: ?>
              <span class="subtle">Admin (Global)</span>
            <?php endif; ?>
          </td>
          <td>
            <?php if ($ag['role'] === 'agent' && $ag['agent_stop_id']): ?>
              <span class="badge badge-<?= (int) $ag['cycle_handled_count'] === 0 ? 'ready' : 'confirmed' ?>">
                <?= (int) $ag['cycle_handled_count'] === 0 ? '0/1 · Ready' : '1/1 · Handled' ?>
              </span>
              <div class="subtle" style="font-size:12px;margin-top:3px;">Total: <?= (int) $ag['total_assigned_orders'] ?></div>
            <?php else: ?>
              <span class="subtle">—</span>
            <?php endif; ?>
          </td>
          <td>
            <div style="display:flex;align-items:center;gap:6px;margin-bottom:6px;flex-wrap:wrap;">
              <?php if ($pinCode !== ''): ?>
                <span style="background:#0B2545;color:#F97316;padding:4px 9px;border-radius:6px;font-weight:700;font-family:monospace;letter-spacing:0.08em;">
                  <?= htmlspecialchars($pinCode) ?>
                </span>
              <?php elseif ($ag['has_pin']): ?>
                <span class="badge badge-confirmed" title="Set or regenerate key below to view & share on WhatsApp">Key Hidden (Reset to Share)</span>
              <?php else: ?>
                <span class="badge badge-cancelled">No Key</span>
              <?php endif; ?>
              <form method="post" style="display:inline;">
                <input type="hidden" name="action" value="regen_employee_pin">
                <input type="hidden" name="user_id" value="<?= htmlspecialchars($ag['id']) ?>">
                <button type="submit" class="btn btn-outline btn-sm" title="Generate new unique 6-digit Personal Key">&#8635;</button>
              </form>
            </div>
            <form method="post" style="display:flex;gap:5px;align-items:center;">
              <input type="hidden" name="action" value="set_employee_pin">
              <input type="hidden" name="user_id" value="<?= htmlspecialchars($ag['id']) ?>">
              <input type="text" name="employee_pin" pattern="[0-9]{4,8}" inputmode="numeric" placeholder="4–8 digit key" required style="width:108px;padding:5px 7px;font-size:12px;">
              <button type="submit" class="btn btn-outline btn-sm">Set</button>
            </form>
          </td>
          <td>
            <?php if ($pinCode !== ''): ?>
              <div class="actions-wrap">
                <a href="<?= htmlspecialchars($waHref) ?>" target="_blank" rel="noopener" class="btn btn-sm" style="background:#16A34A;color:#fff;">
                  WhatsApp
                </a>
                <?php if (!empty($ag['email'])): ?>
                  <form method="post" style="display:inline;">
                    <input type="hidden" name="action" value="send_agent_invite_email">
                    <input type="hidden" name="to_email" value="<?= htmlspecialchars($ag['email']) ?>">
                    <input type="hidden" name="agent_name" value="<?= htmlspecialchars($ag['full_name']) ?>">
                    <input type="hidden" name="pin_code" value="<?= htmlspecialchars($pinCode) ?>">
                    <input type="hidden" name="stop_label" value="<?= htmlspecialchars($stopLabel) ?>">
                    <button type="submit" class="btn btn-outline btn-sm">Email</button>
                  </form>
                <?php endif; ?>
              </div>
            <?php else: ?>
              <span class="subtle" style="font-size:12px;">Click &#8635; or Set Key to enable WhatsApp share</span>
            <?php endif; ?>
          </td>
          <td>
            <div class="actions-wrap">
              <?php if ($ag['role'] === 'agent'): ?>
                <?php if ($ag['is_on_duty'] && !$ag['is_frozen']): ?>
                  <span class="badge badge-picked_up">On Duty</span>
                  <form method="post" style="display:inline;">
                    <input type="hidden" name="action" value="set_agent_duty_state">
                    <input type="hidden" name="user_id" value="<?= htmlspecialchars($ag['id']) ?>">
                    <input type="hidden" name="is_on_duty" value="0">
                    <button type="submit" class="btn btn-outline btn-sm" style="color:#DC2626;border-color:#FCA5A5;">Set Off Duty</button>
                  </form>
                <?php else: ?>
                  <span class="badge badge-cancelled"><?= $ag['is_frozen'] ? 'Frozen' : 'Off Duty' ?></span>
                  <?php if (!$ag['is_frozen']): ?>
                    <form method="post" style="display:inline;">
                      <input type="hidden" name="action" value="set_agent_duty_state">
                      <input type="hidden" name="user_id" value="<?= htmlspecialchars($ag['id']) ?>">
                      <input type="hidden" name="is_on_duty" value="1">
                      <button type="submit" class="btn btn-sm" style="background:#15803D;color:#fff;">Put On Duty</button>
                    </form>
                  <?php endif; ?>
                <?php endif; ?>

                <form method="post" style="display:inline;">
                  <input type="hidden" name="action" value="toggle_agent_freeze">
                  <input type="hidden" name="user_id" value="<?= htmlspecialchars($ag['id']) ?>">
                  <button type="submit" class="btn btn-outline btn-sm"><?= $ag['is_frozen'] ? 'Unfreeze' : 'Freeze' ?></button>
                </form>
              <?php else: ?>
                <span class="badge badge-confirmed">Always Active</span>
              <?php endif; ?>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php if ($recentLeaves): ?>
  <div class="card">
    <h2 style="margin-top:0;font-size:16px;">Recent Off-Duty Request History</h2>
    <table>
      <thead><tr><th>Agent</th><th>Stop</th><th>Reason</th><th>Decision</th><th>Reviewed</th></tr></thead>
      <tbody>
        <?php foreach ($recentLeaves as $rl): ?>
          <tr>
            <td><strong><?= htmlspecialchars($rl['full_name']) ?></strong><?= $rl['agent_number'] ? ' (#' . (int) $rl['agent_number'] . ')' : '' ?></td>
            <td><?= htmlspecialchars($rl['stop_name'] ?? '—') ?></td>
            <td>
              <?= htmlspecialchars($rl['reason']) ?>
              <?php if (!empty($rl['admin_note'])): ?>
                <br><span class="subtle">Admin note: <?= htmlspecialchars($rl['admin_note']) ?></span>
              <?php endif; ?>
            </td>
            <td><span class="badge badge-<?= $rl['status'] === 'approved' ? 'picked_up' : 'cancelled' ?>"><?= ucfirst($rl['status']) ?></span></td>
            <td class="subtle"><?= $rl['reviewed_at'] ? date('d M H:i', strtotime($rl['reviewed_at'])) : '—' ?><?= $rl['reviewer_name'] ? ' by ' . htmlspecialchars($rl['reviewer_name']) : '' ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;">
  <div class="card" style="border:2px solid <?= $currentDutyEmail ? '#16A34A' : '#DC2626' ?>;">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px;">
      <div>
        <div class="subtle">Web Payment Approval Email</div>
        <strong style="color:<?= $currentDutyEmail ? '#15803D' : '#DC2626' ?>;">
          <?= $currentDutyEmail ? htmlspecialchars($currentDutyEmail) : 'PAUSED — No Approval Email Set' ?>
        </strong>
      </div>
      <span class="badge badge-<?= $currentDutyEmail ? 'picked_up' : 'cancelled' ?>">
        <?= $currentDutyEmail ? 'Web Checkout Active' : 'Checkout Paused' ?>
      </span>
    </div>
    <form method="post" style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;">
      <input type="hidden" name="action" value="set_duty_email">
      <div class="form-row" style="margin:0;flex:1;min-width:200px;">
        <label for="agent_email">Email Receiving Payment Approval Codes</label>
        <input type="email" id="agent_email" name="agent_email" value="<?= htmlspecialchars($currentDutyEmail) ?>" placeholder="approvals@boigrify.store">
      </div>
      <button type="submit" class="btn btn-sm">Save</button>
    </form>
  </div>

  <div class="card">
    <div class="subtle">Agent Mobile App APK</div>
    <strong style="display:block;margin-bottom:10px;">Download Link Included in WhatsApp Invites</strong>
    <form method="post" style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;">
      <input type="hidden" name="action" value="save_agent_apk_url">
      <div class="form-row" style="margin:0;flex:1;min-width:200px;">
        <label for="agent_app_download_url">APK URL</label>
        <input type="url" id="agent_app_download_url" name="agent_app_download_url" value="<?= htmlspecialchars($agentApkUrl) ?>">
      </div>
      <button type="submit" class="btn btn-outline btn-sm">Update Link</button>
    </form>
  </div>
</div>

<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
