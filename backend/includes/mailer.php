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
