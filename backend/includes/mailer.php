<?php
/**
 * BusNstay Email Mailer via Resend HTTP API (zero external dependencies).
 * Configure RESEND_API_KEY, MAIL_FROM_EMAIL, and MAIL_FROM_NAME in backend/.env.
 */

function send_resend_email(string $to, string $subject, string $html, string $text = ''): array {
    $apiKey = defined('RESEND_API_KEY') ? RESEND_API_KEY : (getenv('RESEND_API_KEY') ?: '');
    $fromEmail = defined('MAIL_FROM_EMAIL') ? MAIL_FROM_EMAIL : (getenv('MAIL_FROM_EMAIL') ?: 'no-reply@boigrify.store');
    $fromName  = defined('MAIL_FROM_NAME') ? MAIL_FROM_NAME : (getenv('MAIL_FROM_NAME') ?: 'busNstay');

    if ($apiKey === '' || str_starts_with($apiKey, 'YOUR_')) {
        return ['ok' => false, 'error' => 'RESEND_API_KEY is not configured in backend/.env'];
    }

    $payload = [
        'from'    => "{$fromName} <{$fromEmail}>",
        'to'      => [$to],
        'subject' => $subject,
        'html'    => $html,
    ];
    if ($text !== '') {
        $payload['text'] = $text;
    }

    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload),
    ]);

    $response = curl_exec($ch);
    $curlErr  = curl_error($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($curlErr) {
        return ['ok' => false, 'error' => 'Email network error: ' . $curlErr];
    }

    $decoded = json_decode((string) $response, true);
    if ($httpCode >= 200 && $httpCode < 300) {
        return ['ok' => true, 'id' => $decoded['id'] ?? null, 'error' => null];
    }

    $msg = $decoded['message'] ?? $decoded['error'] ?? ('Resend API error (HTTP ' . $httpCode . ')');
    return ['ok' => false, 'error' => $msg];
}

function build_busnstay_code_email_html(string $title, string $subtitle, string $code, string $footerNote): string {
    $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $safeSub   = htmlspecialchars($subtitle, ENT_QUOTES, 'UTF-8');
    $safeCode  = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
    $safeFoot  = htmlspecialchars($footerNote, ENT_QUOTES, 'UTF-8');

    return <<<HTML
<!DOCTYPE html>
<html>
<body style="margin:0;padding:24px;background:#F6F8FC;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#0F172A;">
  <div style="max-width:460px;margin:0 auto;background:#FFFFFF;border:1px solid #E2E8F0;border-radius:16px;overflow:hidden;">
    <div style="background:#0B2545;padding:20px 24px;text-align:center;">
      <span style="font-size:24px;font-weight:700;color:#FFFFFF;letter-spacing:-0.02em;">bus<span style="color:#F97316;">N</span>stay</span>
    </div>
    <div style="padding:26px 24px;text-align:center;">
      <h2 style="margin:0 0 8px;font-size:20px;color:#0B2545;">{$safeTitle}</h2>
      <p style="margin:0 0 20px;font-size:14px;color:#64748B;">{$safeSub}</p>
      <div style="background:#0B2545;color:#F97316;font-family:monospace;font-size:34px;font-weight:700;letter-spacing:0.18em;padding:16px 20px;border-radius:12px;display:inline-block;">
        {$safeCode}
      </div>
      <p style="margin:20px 0 0;font-size:12px;color:#64748B;">{$safeFoot}</p>
    </div>
  </div>
</body>
</html>
HTML;
}

/**
 * Generates a 6-digit code, saves it in email_codes (15 min expiry), and sends via Resend.
 */
function create_and_send_email_code(PDO $pdo, string $userId, string $email, string $fullName, string $purpose): array {
    $cleanEmail = strtolower(trim($email));

    // Invalidate any previous unused codes for this email + purpose
    $pdo->prepare("UPDATE email_codes SET used_at = now() WHERE LOWER(email) = ? AND purpose = ? AND used_at IS NULL")
        ->execute([$cleanEmail, $purpose]);

    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $pdo->prepare(
        "INSERT INTO email_codes (user_id, email, purpose, code, expires_at)
         VALUES (?, ?, ?, ?, now() + interval '15 minutes')"
    )->execute([$userId, $cleanEmail, $purpose, $code]);

    if ($purpose === 'reset_password') {
        $subject = 'busNstay Password Reset Code: ' . $code;
        $html = build_busnstay_code_email_html(
            'Reset Your Password',
            "Hi {$fullName}, use this code to reset your busNstay password:",
            $code,
            'This code expires in 15 minutes. If you did not request a reset, ignore this email.'
        );
        $text = "Hi {$fullName},\n\nYour busNstay password reset code is: {$code}\n\nThis code expires in 15 minutes.";
    } else {
        $subject = 'busNstay Verification Code: ' . $code;
        $html = build_busnstay_code_email_html(
            'Verify Your Email',
            "Welcome {$fullName}! Enter this 6-digit code to finish creating your busNstay account:",
            $code,
            'This code expires in 15 minutes.'
        );
        $text = "Welcome {$fullName}!\n\nYour busNstay email verification code is: {$code}\n\nThis code expires in 15 minutes.";
    }

    $sent = send_resend_email($cleanEmail, $subject, $html, $text);
    $sent['code'] = $code;
    return $sent;
}

/**
 * Validates the latest unused, unexpired 6-digit code for (email, purpose).
 * Returns the email_codes row on success, or null on failure.
 */
function verify_email_code(PDO $pdo, string $email, string $code, string $purpose): ?array {
    $cleanEmail = strtolower(trim($email));
    $cleanCode  = preg_replace('/\D+/', '', $code);
    if ($cleanEmail === '' || strlen($cleanCode) !== 6) {
        return null;
    }

    $stmt = $pdo->prepare(
        "SELECT id, user_id, email, code, expires_at
         FROM email_codes
         WHERE LOWER(email) = ?
           AND purpose = ?
           AND used_at IS NULL
           AND expires_at > now()
         ORDER BY created_at DESC
         LIMIT 1"
    );
    $stmt->execute([$cleanEmail, $purpose]);
    $row = $stmt->fetch();

    if (!$row || !hash_equals((string) $row['code'], $cleanCode)) {
        return null;
    }
    return $row;
}

/**
 * Sends the secret order Approval Code + direct approval link to the Agent on Duty email.
 */
function send_agent_approval_code_email(
    string $agentEmail,
    array $order,
    array $items,
    string $approvalCode,
    string $approveLink
): array {
    $orderRef   = '#' . strtoupper(substr((string) $order['id'], 0, 8));
    $totalFmt   = 'K' . number_format((float) $order['total_amount'], 2);
    $customer   = htmlspecialchars((string) ($order['traveler_name'] ?? ''), ENT_QUOTES, 'UTF-8');
    $phone      = htmlspecialchars((string) ($order['traveler_phone'] ?? ''), ENT_QUOTES, 'UTF-8');
    $restaurant = htmlspecialchars((string) ($order['restaurant_name'] ?? ''), ENT_QUOTES, 'UTF-8');
    $stop       = htmlspecialchars((string) ($order['stop_name'] ?? ''), ENT_QUOTES, 'UTF-8');
    $bus        = htmlspecialchars((string) ($order['bus_name'] ?? ''), ENT_QUOTES, 'UTF-8');
    $safeCode   = htmlspecialchars($approvalCode, ENT_QUOTES, 'UTF-8');
    $safeLink   = htmlspecialchars($approveLink, ENT_QUOTES, 'UTF-8');

    $itemsHtml = '';
    $itemsText = [];
    foreach ($items as $it) {
        $name = htmlspecialchars((string) $it['item_name'], ENT_QUOTES, 'UTF-8');
        $qty  = (int) $it['quantity'];
        $line = 'K' . number_format((float) $it['line_total'], 2);
        $itemsHtml .= "<tr><td style=\"padding:6px 0;border-bottom:1px solid #E2E8F0;\">{$qty}x {$name}</td><td style=\"padding:6px 0;border-bottom:1px solid #E2E8F0;text-align:right;\">{$line}</td></tr>";
        $itemsText[] = "- {$qty}x {$it['item_name']} ({$line})";
    }

    $subject = "busNstay Approval Code {$approvalCode} — Order {$orderRef} ({$totalFmt})";
    $html = <<<HTML
<!DOCTYPE html>
<html>
<body style="margin:0;padding:24px;background:#F2F5FA;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#0F172A;">
  <div style="max-width:500px;margin:0 auto;background:#FFFFFF;border:1px solid #E2E8F0;border-radius:16px;overflow:hidden;">
    <div style="background:#0B2545;padding:18px 24px;text-align:center;">
      <span style="font-size:24px;font-weight:700;color:#FFFFFF;">bus<span style="color:#F97316;">N</span>stay</span>
      <div style="font-size:11px;color:#93C5FD;text-transform:uppercase;letter-spacing:0.12em;margin-top:2px;">Agent Approval Code</div>
    </div>
    <div style="padding:24px;">
      <p style="margin:0 0 12px;font-size:14px;color:#334155;">New order <strong>{$orderRef}</strong> requires payment verification ({$totalFmt}). Once payment is in your account, enter this code on the approval page:</p>
      <div style="text-align:center;margin:18px 0;">
        <div style="background:#0B2545;color:#F97316;font-family:monospace;font-size:32px;font-weight:700;letter-spacing:0.12em;padding:14px 22px;border-radius:12px;display:inline-block;">
          {$safeCode}
        </div>
      </div>
      <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:12px;padding:14px;font-size:13px;margin-bottom:16px;">
        <div><strong>Customer:</strong> {$customer} ({$phone})</div>
        <div><strong>Restaurant:</strong> {$restaurant} &middot; Stop: {$stop}</div>
        <div><strong>Bus:</strong> {$bus}</div>
        <div style="margin-top:6px;"><strong>Amount to Verify:</strong> <span style="color:#F97316;font-weight:700;">{$totalFmt}</span></div>
      </div>
      <table style="width:100%;border-collapse:collapse;font-size:13px;margin-bottom:20px;">{$itemsHtml}</table>
      <div style="text-align:center;">
        <a href="{$safeLink}" style="display:inline-block;background:#F97316;color:#FFFFFF;text-decoration:none;font-weight:700;padding:13px 24px;border-radius:12px;font-size:14px;">
          Open Approval Form &rarr;
        </a>
      </div>
    </div>
  </div>
</body>
</html>
HTML;

    $text = "busNstay Agent Approval Code\n"
          . "Order: {$orderRef}\n"
          . "Approval Code: {$approvalCode}\n"
          . "Amount to Verify: {$totalFmt}\n"
          . "Customer: " . ($order['traveler_name'] ?? '') . " (" . ($order['traveler_phone'] ?? '') . ")\n"
          . "Restaurant: " . ($order['restaurant_name'] ?? '') . " | Stop: " . ($order['stop_name'] ?? '') . "\n"
          . "Bus: " . ($order['bus_name'] ?? '') . "\n\n"
          . "Items:\n" . implode("\n", $itemsText) . "\n\n"
          . "Open Approval Form:\n{$approveLink}\n";

    return send_resend_email($agentEmail, $subject, $html, $text);
}
