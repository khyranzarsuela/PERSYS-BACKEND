<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

/**
 * Load environment variables from .env (if present) and merge with system env.
 *
 * @return array<string, string>
 */
function load_persys_env(): array
{
    static $env = null;

    if ($env !== null) {
        return $env;
    }

    $env = [];
    $envPath = __DIR__ . '/.env';

    if (is_file($envPath) && is_readable($envPath)) {
        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($lines)) {
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    continue;
                }

                $pos = strpos($trimmed, '=');
                if ($pos === false) {
                    continue;
                }

                $key = trim(substr($trimmed, 0, $pos));
                $val = trim(substr($trimmed, $pos + 1));

                // Strip surrounding single or double quotes if present.
                if (
                    strlen($val) >= 2 &&
                    (($val[0] === '"' && $val[strlen($val) - 1] === '"') ||
                     ($val[0] === "'" && $val[strlen($val) - 1] === "'"))
                ) {
                    $val = substr($val, 1, -1);
                }

                if ($key !== '') {
                    $env[$key] = $val;
                }
            }
        }
    }

    return $env;
}

/**
 * Read a configuration variable from system environment or .env file.
 */
function persys_env(string $key, string $default = ''): string
{
    $sysVal = getenv($key);
    if ($sysVal !== false && trim((string) $sysVal) !== '') {
        return trim((string) $sysVal);
    }

    if (isset($_ENV[$key]) && trim((string) $_ENV[$key]) !== '') {
        return trim((string) $_ENV[$key]);
    }

    $fileEnv = load_persys_env();
    if (isset($fileEnv[$key]) && $fileEnv[$key] !== '') {
        return $fileEnv[$key];
    }

    return $default;
}

/**
 * Ensure the `email_queue` table exists in MySQL before enqueueing or processing.
 */
function ensure_email_queue_table(?PDO $pdo = null): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $pdo = $pdo ?? db();
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS email_queue (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            recipient_email VARCHAR(255) NOT NULL,
            subject VARCHAR(255) NOT NULL,
            body_html MEDIUMTEXT NULL,
            body_text MEDIUMTEXT NULL,
            attachments_json TEXT NULL,
            status ENUM('pending', 'processing', 'sent', 'failed') NOT NULL DEFAULT 'pending',
            attempts INT NOT NULL DEFAULT 0,
            max_attempts INT NOT NULL DEFAULT 5,
            last_error TEXT NULL,
            next_retry_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            sent_at DATETIME NULL,
            INDEX idx_email_queue_worker (status, next_retry_at, id),
            INDEX idx_email_queue_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Idempotent upgrade for existing installations without `attachments_json`
    try {
        $colStmt = $pdo->query("SHOW COLUMNS FROM `email_queue` LIKE 'attachments_json'");
        $hasAttachments = $colStmt && $colStmt->fetch() !== false;
        if (!$hasAttachments) {
            $pdo->exec("ALTER TABLE `email_queue` ADD COLUMN attachments_json TEXT NULL AFTER body_text");
        }
    } catch (Throwable $e) {
        error_log('PERSYS EmailQueue attachments_json column check error: ' . $e->getMessage());
    }

    $ensured = true;
}

/**
 * Enqueue an email into `email_queue` so HTTP requests never block on synchronous SMTP calls.
 * Returns the inserted queue ID on success, or null if skipped/invalid.
 *
 * @param array<int, string|array{path: string, name?: string}> $attachments
 */
function enqueueEmail(
    string $recipientEmail,
    string $subject,
    ?string $bodyHtml = null,
    ?string $bodyText = null,
    int $maxAttempts = 5,
    array $attachments = []
): ?int {
    $recipientEmail = trim($recipientEmail);
    $subject = trim($subject);

    if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        error_log(sprintf('PERSYS EmailQueue: Skipped invalid email address "%s".', $recipientEmail));
        return null;
    }

    if ($subject === '') {
        $subject = 'PERSYS Notification';
    }

    if (($bodyHtml === null || trim($bodyHtml) === '') && ($bodyText === null || trim($bodyText) === '')) {
        error_log(sprintf('PERSYS EmailQueue: Skipped empty email body for "%s".', $recipientEmail));
        return null;
    }

    if ($bodyText === null || trim($bodyText) === '') {
        $bodyText = trim(strip_tags((string) $bodyHtml));
    }

    $maxAttempts = max(1, min(10, $maxAttempts));

    $normalizedAttachments = [];
    foreach ($attachments as $att) {
        if (is_string($att) && trim($att) !== '') {
            $normalizedAttachments[] = [
                'path' => trim($att),
                'name' => basename(trim($att)),
            ];
        } elseif (is_array($att) && !empty($att['path'])) {
            $path = trim((string) $att['path']);
            if ($path !== '') {
                $name = isset($att['name']) && trim((string) $att['name']) !== ''
                    ? trim((string) $att['name'])
                    : basename($path);
                $normalizedAttachments[] = [
                    'path' => $path,
                    'name' => $name,
                ];
            }
        }
    }

    $attachmentsJson = !empty($normalizedAttachments)
        ? json_encode($normalizedAttachments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        : null;

    try {
        $pdo = db();
        ensure_email_queue_table($pdo);

        $stmt = $pdo->prepare("
            INSERT INTO email_queue (
                recipient_email,
                subject,
                body_html,
                body_text,
                attachments_json,
                status,
                attempts,
                max_attempts,
                last_error,
                next_retry_at,
                created_at,
                sent_at
            ) VALUES (?, ?, ?, ?, ?, 'pending', 0, ?, NULL, NULL, NOW(), NULL)
        ");

        $stmt->execute([
            $recipientEmail,
            $subject,
            $bodyHtml,
            $bodyText,
            $attachmentsJson,
            $maxAttempts
        ]);

        return (int) $pdo->lastInsertId();
    } catch (Throwable $e) {
        error_log(sprintf('PERSYS EmailQueue insert error for "%s": %s', $recipientEmail, $e->getMessage()));
        return null;
    }
}

/**
 * Send an email via Brevo Transactional Email HTTPS API v3 (port 443).
 * Ideal for cloud platforms like Render Free Tier where outbound SMTP ports (25/465/587) are blocked.
 *
 * @param array<int, string|array{path: string, name?: string}> $attachments
 * @return array{success: bool, error: ?string}
 */
function send_via_brevo_api(
    string $apiKey,
    string $senderEmail,
    string $senderName,
    string $recipientEmail,
    string $subject,
    ?string $bodyHtml = null,
    ?string $bodyText = null,
    string $recipientName = '',
    array $attachments = []
): array {
    if ($senderEmail === '' || !filter_var($senderEmail, FILTER_VALIDATE_EMAIL)) {
        return [
            'success' => false,
            'error'   => 'Brevo sender email (BREVO_SENDER_EMAIL or SMTP_USERNAME) is missing or invalid.'
        ];
    }

    $toEntry = ['email' => $recipientEmail];
    if (trim($recipientName) !== '') {
        $toEntry['name'] = trim($recipientName);
    }

    $payload = [
        'sender'  => [
            'email' => $senderEmail,
            'name'  => $senderName !== '' ? $senderName : 'PERSYS – Personnel Information Management System',
        ],
        'to'      => [$toEntry],
        'subject' => $subject,
    ];

    $hasHtml = $bodyHtml !== null && trim($bodyHtml) !== '';
    $hasText = $bodyText !== null && trim($bodyText) !== '';
    if ($hasHtml) {
        $payload['htmlContent'] = $bodyHtml;
        $payload['textContent'] = $hasText ? $bodyText : trim(strip_tags($bodyHtml));
    } elseif ($hasText) {
        $payload['textContent'] = $bodyText;
    } else {
        $payload['textContent'] = $subject;
    }

    // Encode any file attachments as Base64 for Brevo's `attachment` array
    $encodedAttachments = [];
    foreach ($attachments as $att) {
        $attPath = is_string($att) ? trim($att) : trim((string) ($att['path'] ?? ''));
        $attName = is_array($att) && !empty($att['name'])
            ? trim((string) $att['name'])
            : basename($attPath);

        if ($attPath === '') {
            continue;
        }
        if (!is_file($attPath) || !is_readable($attPath)) {
            return [
                'success' => false,
                'error'   => sprintf('Email attachment missing or unreadable: %s', $attName ?: $attPath)
            ];
        }
        $bytes = @file_get_contents($attPath);
        if (!is_string($bytes)) {
            return [
                'success' => false,
                'error'   => sprintf('Failed to read email attachment: %s', $attName ?: $attPath)
            ];
        }
        $encodedAttachments[] = [
            'name'    => $attName ?: basename($attPath),
            'content' => base64_encode($bytes),
        ];
    }
    if (!empty($encodedAttachments)) {
        $payload['attachment'] = $encodedAttachments;
    }

    $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($jsonBody)) {
        return [
            'success' => false,
            'error'   => 'Failed to encode Brevo email JSON payload.'
        ];
    }

    $endpoint = 'https://api.brevo.com/v3/smtp/email';

    if (function_exists('curl_init')) {
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'api-key: ' . $apiKey,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS     => $jsonBody,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 15,
        ]);

        $responseBody = curl_exec($ch);
        $curlErrno    = curl_errno($ch);
        $curlError    = curl_error($ch);
        $httpStatus   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($curlErrno !== 0 || !is_string($responseBody)) {
            $errMsg = 'Brevo API connection error: ' . ($curlError !== '' ? $curlError : ('cURL errno ' . $curlErrno));
            error_log(sprintf('PERSYS Brevo API error for "%s": %s', $recipientEmail, $errMsg));
            return ['success' => false, 'error' => $errMsg];
        }
    } else {
        $context = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => "api-key: {$apiKey}\r\nContent-Type: application/json\r\nAccept: application/json\r\n",
                'content'       => $jsonBody,
                'timeout'       => 15,
                'ignore_errors' => true,
            ],
        ]);
        $responseBody = @file_get_contents($endpoint, false, $context);
        $httpStatus   = 0;
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $hdr) {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/i', $hdr, $m)) {
                    $httpStatus = (int) $m[1];
                }
            }
        }
        if (!is_string($responseBody)) {
            $errMsg = 'Brevo API request failed (unable to reach api.brevo.com).';
            error_log(sprintf('PERSYS Brevo API error for "%s": %s', $recipientEmail, $errMsg));
            return ['success' => false, 'error' => $errMsg];
        }
    }

    if ($httpStatus >= 200 && $httpStatus < 300) {
        return ['success' => true, 'error' => null];
    }

    $decoded = json_decode($responseBody, true);
    $apiCode = is_array($decoded) ? trim((string) ($decoded['code'] ?? '')) : '';
    $apiMsg  = is_array($decoded) ? trim((string) ($decoded['message'] ?? '')) : trim(substr($responseBody, 0, 220));
    $errMsg  = sprintf(
        'Brevo API HTTP %d%s: %s',
        $httpStatus,
        $apiCode !== '' ? " [{$apiCode}]" : '',
        $apiMsg !== '' ? $apiMsg : 'Unknown error'
    );
    error_log(sprintf('PERSYS Brevo API error for "%s": %s', $recipientEmail, $errMsg));

    return ['success' => false, 'error' => $errMsg];
}

/**
 * Low-level synchronous email dispatch used by Job 3 (Email Queue & Auto-Retry Worker),
 * real-time Email Queue drawer, and Forgot Password OTP.
 *
 * Dual-mode transport:
 *  - If BREVO_API_KEY is configured (e.g. Render staging), sends over HTTPS (port 443) via Brevo API.
 *  - Otherwise (e.g. local school LAN XAMPP), sends via PHPMailer SMTP (Gmail).
 *
 * @param array<int, string|array{path: string, name?: string}> $attachments
 * @return array{success: bool, error: ?string}
 */
function send_raw_smtp_email(
    string $recipientEmail,
    string $subject,
    ?string $bodyHtml = null,
    ?string $bodyText = null,
    string $recipientName = '',
    array $attachments = []
): array {
    $recipientEmail = trim($recipientEmail);

    if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        return [
            'success' => false,
            'error'   => sprintf('Invalid recipient email address "%s".', $recipientEmail)
        ];
    }

    $smtpFromName = persys_env(
        'SMTP_FROM_NAME',
        'PERSYS – Personnel Information Management System'
    );

    // 1. Prefer Brevo HTTPS API (port 443) when BREVO_API_KEY is configured
    $brevoApiKey = persys_env('BREVO_API_KEY');
    if ($brevoApiKey !== '') {
        $brevoSenderEmail = persys_env('BREVO_SENDER_EMAIL', persys_env('SMTP_USERNAME'));
        $brevoSenderName  = persys_env('BREVO_SENDER_NAME', $smtpFromName);
        return send_via_brevo_api(
            $brevoApiKey,
            $brevoSenderEmail,
            $brevoSenderName,
            $recipientEmail,
            $subject,
            $bodyHtml,
            $bodyText,
            $recipientName,
            $attachments
        );
    }

    // 2. Fallback to existing Gmail SMTP (used on Local / School LAN XAMPP)
    $smtpHost = persys_env('SMTP_HOST');
    $smtpPort = (int) persys_env('SMTP_PORT', '587');
    $smtpUsername = persys_env('SMTP_USERNAME');
    $smtpPassword = persys_env('SMTP_PASSWORD');

    if ($smtpHost === '' || $smtpPort <= 0 || $smtpUsername === '' || $smtpPassword === '') {
        return [
            'success' => false,
            'error'   => 'SMTP credentials (SMTP_HOST, SMTP_PORT, SMTP_USERNAME, SMTP_PASSWORD) are not configured.'
        ];
    }

    $mail = null;
    try {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $smtpHost;
        $mail->Port = $smtpPort;
        $mail->SMTPAuth = true;
        $mail->Username = $smtpUsername;
        $mail->Password = $smtpPassword;
        $mail->Timeout = 15;
        $mail->SMTPSecure = ($smtpPort === 465)
            ? PHPMailer::ENCRYPTION_SMTPS
            : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->CharSet = PHPMailer::CHARSET_UTF8;

        $mail->setFrom($smtpUsername, $smtpFromName);
        $mail->addAddress($recipientEmail, $recipientName);
        $mail->Subject = $subject;

        $hasHtml = $bodyHtml !== null && trim($bodyHtml) !== '';
        if ($hasHtml) {
            $mail->isHTML(true);
            $mail->Body = $bodyHtml;
            $mail->AltBody = ($bodyText !== null && trim($bodyText) !== '')
                ? $bodyText
                : trim(strip_tags($bodyHtml));
        } else {
            $mail->isHTML(false);
            $mail->Body = (string) $bodyText;
        }

        // Attach any specified files (e.g. separate Excel reports for Automated Monthly Admin Reports)
        foreach ($attachments as $att) {
            $attPath = is_string($att) ? trim($att) : trim((string) ($att['path'] ?? ''));
            $attName = is_array($att) && !empty($att['name'])
                ? trim((string) $att['name'])
                : basename($attPath);

            if ($attPath === '') {
                continue;
            }
            if (!is_file($attPath) || !is_readable($attPath)) {
                return [
                    'success' => false,
                    'error'   => sprintf('Email attachment missing or unreadable: %s', $attName ?: $attPath)
                ];
            }
            $mail->addAttachment($attPath, $attName);
        }

        $sent = $mail->send();
        return [
            'success' => (bool) $sent,
            'error'   => $sent ? null : 'PHPMailer returned false.'
        ];
    } catch (PHPMailerException $e) {
        $errMsg = trim($e->getMessage());
        if ($mail instanceof PHPMailer) {
            try {
                $smtpErr = $mail->getSMTPInstance()->getError();
                if (is_array($smtpErr)) {
                    $code   = trim((string) ($smtpErr['smtp_code'] ?? ''));
                    $codeEx = trim((string) ($smtpErr['smtp_code_ex'] ?? ''));
                    $detail = trim((string) ($smtpErr['detail'] ?? ''));
                    $extraParts = array_filter([$code, $codeEx, $detail], static fn(string $p): bool => $p !== '');
                    if (!empty($extraParts)) {
                        $extraStr = preg_replace('/\s+/', ' ', implode(' ', $extraParts));
                        if ($extraStr !== '' && stripos($errMsg, $extraStr) === false) {
                            $errMsg .= ' [' . $extraStr . ']';
                        }
                    }
                }
            } catch (Throwable $ignore) {
            }
        }
        error_log(sprintf('PERSYS Mailer PHPMailerException for "%s": %s', $recipientEmail, $errMsg));
        return [
            'success' => false,
            'error'   => $errMsg
        ];
    } catch (Throwable $e) {
        error_log(sprintf('PERSYS Mailer Error for "%s": %s', $recipientEmail, $e->getMessage()));
        return [
            'success' => false,
            'error'   => $e->getMessage()
        ];
    }
}

/**
 * Enqueue the Service Credits Updated notification email for an employee.
 * Replaces blocking SMTP calls during bulk/manual service credit posting.
 */
function send_service_credit_update_email(string $recipientEmail, string $recipientName = ''): bool
{
    $recipientEmail = trim($recipientEmail);
    $greetingName = trim($recipientName) !== '' ? trim($recipientName) : 'Employee';

    $subject = 'Service Credits Updated – PERSYS';
    $bodyText =
        "Hello {$greetingName}!\n\n" .
        "Good news! Your Service Credits have been successfully updated. Your newly added service credits are now reflected in your account.\n\n" .
        "You can now log in to your PERSYS account and check your updated Service Credits balance.\n\n" .
        "Thank you!\n" .
        "PERSYS – Personnel Information Management System";

    $safeName = htmlspecialchars($greetingName, ENT_QUOTES, 'UTF-8');
    $bodyHtml = <<<HTML
<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #e5dff5; border-radius: 12px; overflow: hidden;">
  <div style="background: #2D0057; color: #ffffff; padding: 18px 24px;">
    <h2 style="margin: 0; font-size: 18px; color: #F5C518;">PERSYS — Service Credits Updated</h2>
  </div>
  <div style="padding: 22px 24px; color: #1f2937; line-height: 1.6;">
    <p style="margin-top: 0;">Hello <strong>{$safeName}</strong>,</p>
    <p>Good news! Your Service Credits have been successfully updated. Your newly added service credits are now reflected in your account.</p>
    <p>You can now log in to your PERSYS account and check your updated Service Credits balance.</p>
    <p style="margin-bottom: 0; color: #6b7280; font-size: 13px;">Thank you,<br><strong>PERSYS – Personnel Information Management System</strong></p>
  </div>
</div>
HTML;

    $queueId = enqueueEmail($recipientEmail, $subject, $bodyHtml, $bodyText);
    return $queueId !== null;
}

/**
 * Enqueue a Leave Request status notification email (Approved or Disapproved/Rejected).
 */
function enqueue_leave_status_email(
    string $recipientEmail,
    string $recipientName,
    string $requestNumber,
    string $leaveType,
    string $startDate,
    string $endDate,
    float $totalDays,
    string $status,
    ?string $creditPool = null,
    ?string $disapprovalNotes = null
): bool {
    $recipientEmail = trim($recipientEmail);
    if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $isApproved = strcasecmp($status, 'Approved') === 0;
    $displayStatus = $isApproved ? 'Approved' : 'Disapproved';
    $greetingName = trim($recipientName) !== '' ? trim($recipientName) : 'Employee';
    $daysFmt = number_format($totalDays, 2);
    $dateRange = ($startDate === $endDate) ? $startDate : "{$startDate} to {$endDate}";

    $subject = "Leave Request {$displayStatus} ({$requestNumber}) – PERSYS";

    $cleanNotes = $disapprovalNotes !== null ? trim($disapprovalNotes) : '';

    $poolNoteText = '';
    if ($isApproved && $creditPool !== null && trim($creditPool) !== '') {
        if (strtoupper(trim($creditPool)) === 'NO_DEDUCTION') {
            $poolNoteText = "Service Credit Deduction: None (No service credits deducted for {$leaveType})\n";
        } else {
            $poolNoteText = "Deducted From: {$creditPool} Service Credits ({$daysFmt} day(s))\n";
        }
    }

    $notesText = (!$isApproved && $cleanNotes !== '')
        ? "Disapproval Notes: {$cleanNotes}\n"
        : '';

    $bodyText =
        "Hello {$greetingName},\n\n" .
        "Your leave request ({$requestNumber}) has been reviewed and marked as {$displayStatus}.\n\n" .
        "Leave Type: {$leaveType}\n" .
        "Inclusive Dates: {$dateRange}\n" .
        "Total Days: {$daysFmt}\n" .
        $poolNoteText .
        $notesText . "\n" .
        "Please log in to PERSYS to view your leave request details.\n\n" .
        "Thank you,\n" .
        "PERSYS – Personnel Information Management System";

    $safeName   = htmlspecialchars($greetingName, ENT_QUOTES, 'UTF-8');
    $safeReqNo  = htmlspecialchars($requestNumber, ENT_QUOTES, 'UTF-8');
    $safeType   = htmlspecialchars($leaveType, ENT_QUOTES, 'UTF-8');
    $safeDates  = htmlspecialchars($dateRange, ENT_QUOTES, 'UTF-8');
    $statusColor = $isApproved ? '#166534' : '#991B1B';
    $statusBg    = $isApproved ? '#DCFCE7' : '#FEE2E2';

    $poolHtml = '';
    if ($isApproved && $creditPool !== null && trim($creditPool) !== '') {
        if (strtoupper(trim($creditPool)) === 'NO_DEDUCTION') {
            $poolHtml = '<tr><td style="padding: 6px 0; color: #6b7280;">Service Credit Deduction:</td><td style="padding: 6px 0; font-weight: 700; color: #166534;">No deduction (Statutory Leave)</td></tr>';
        } else {
            $poolHtml = '<tr><td style="padding: 6px 0; color: #6b7280;">Deducted From:</td><td style="padding: 6px 0; font-weight: 700;">' .
                htmlspecialchars($creditPool, ENT_QUOTES, 'UTF-8') . " ({$daysFmt} day(s))</td></tr>";
        }
    }

    $notesHtml = '';
    if (!$isApproved && $cleanNotes !== '') {
        $safeNotes = nl2br(htmlspecialchars($cleanNotes, ENT_QUOTES, 'UTF-8'));
        $notesHtml = '<div style="margin: 14px 0; padding: 12px 14px; border-radius: 8px; background: #FEF2F2; border-left: 4px solid #DC2626; color: #7F1D1D; font-size: 13.5px;">' .
            '<strong style="display:block; margin-bottom: 4px;">Disapproval Notes:</strong>' . $safeNotes . '</div>';
    }

    $bodyHtml = <<<HTML
<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #e5dff5; border-radius: 12px; overflow: hidden;">
  <div style="background: #2D0057; color: #ffffff; padding: 18px 24px;">
    <h2 style="margin: 0; font-size: 18px; color: #F5C518;">PERSYS — Leave Request {$displayStatus}</h2>
  </div>
  <div style="padding: 22px 24px; color: #1f2937; line-height: 1.6;">
    <p style="margin-top: 0;">Hello <strong>{$safeName}</strong>,</p>
    <p>Your leave request <strong>{$safeReqNo}</strong> has been reviewed by an administrator:</p>
    <p>
      <span style="display: inline-block; padding: 4px 12px; border-radius: 999px; font-weight: 700; font-size: 13px; background: {$statusBg}; color: {$statusColor};">
        {$displayStatus}
      </span>
    </p>
    <table style="width: 100%; border-collapse: collapse; font-size: 14px; margin: 14px 0;">
      <tr><td style="padding: 6px 0; color: #6b7280; width: 150px;">Leave Type:</td><td style="padding: 6px 0; font-weight: 700;">{$safeType}</td></tr>
      <tr><td style="padding: 6px 0; color: #6b7280;">Inclusive Dates:</td><td style="padding: 6px 0; font-weight: 700;">{$safeDates}</td></tr>
      <tr><td style="padding: 6px 0; color: #6b7280;">Total Days:</td><td style="padding: 6px 0; font-weight: 700;">{$daysFmt}</td></tr>
      {$poolHtml}
    </table>
    {$notesHtml}
    <p style="margin-bottom: 0; color: #6b7280; font-size: 13px;">Thank you,<br><strong>PERSYS – Personnel Information Management System</strong></p>
  </div>
</div>
HTML;

    return enqueueEmail($recipientEmail, $subject, $bodyHtml, $bodyText) !== null;
}

/**
 * Enqueue a Service Credit Refund email notification when a newly added holiday
 * overlaps with an employee's already-approved leave request.
 */
function enqueue_holiday_credit_refund_email(
    string $recipientEmail,
    string $recipientName,
    string $requestNumber,
    string $leaveType,
    string $startDate,
    string $endDate,
    string $holidayDate,
    string $holidayName,
    float $previousDeduction,
    float $refundedAmount,
    float $newDeduction,
    ?string $creditPool = null
): bool {
    $recipientEmail = trim($recipientEmail);
    if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $greetingName = trim($recipientName) !== '' ? trim($recipientName) : 'Employee';
    $poolLabel    = ($creditPool !== null && trim($creditPool) !== '') ? trim($creditPool) : 'Service Credits';

    $fmtDate = static function (string $ymd): string {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', substr(trim($ymd), 0, 10));
        return $dt ? $dt->format('F j, Y') : $ymd;
    };

    $startDisp   = $fmtDate($startDate);
    $endDisp     = $fmtDate($endDate);
    $datesRange  = $startDisp === $endDisp ? $startDisp : "{$startDisp} to {$endDisp}";
    $holidayDisp = $fmtDate($holidayDate);

    $prevFmt   = number_format($previousDeduction, 2);
    $refundFmt = number_format($refundedAmount, 2);
    $newFmt    = number_format($newDeduction, 2);

    $subject = "Service Credit Refund – Holiday Overlap ({$requestNumber}) – PERSYS";

    $bodyText =
        "Hello {$greetingName},\n\n" .
        "A holiday ({$holidayName} on {$holidayDisp}) was added to the PERSYS calendar that overlaps with your approved leave request ({$requestNumber}).\n" .
        "Your deducted service credits have been automatically adjusted and refunded:\n\n" .
        "Request Number: {$requestNumber}\n" .
        "Leave Type: {$leaveType}\n" .
        "Inclusive Dates: {$datesRange}\n" .
        "Holiday Added: {$holidayName} ({$holidayDisp})\n" .
        "Credit Pool: {$poolLabel}\n" .
        "Previous Deduction: -{$prevFmt} credit(s)\n" .
        "Refunded Credits: +{$refundFmt} credit(s)\n" .
        "Updated Deduction: -{$newFmt} credit(s)\n\n" .
        "You can log in to PERSYS to view your updated Service Credits balance and leave details.\n\n" .
        "Thank you,\n" .
        "PERSYS – Personnel Information Management System";

    $safeName        = htmlspecialchars($greetingName, ENT_QUOTES, 'UTF-8');
    $safeReqNo       = htmlspecialchars($requestNumber, ENT_QUOTES, 'UTF-8');
    $safeType        = htmlspecialchars($leaveType, ENT_QUOTES, 'UTF-8');
    $safeDates       = htmlspecialchars($datesRange, ENT_QUOTES, 'UTF-8');
    $safeHolidayName = htmlspecialchars($holidayName, ENT_QUOTES, 'UTF-8');
    $safeHolidayDate = htmlspecialchars($holidayDisp, ENT_QUOTES, 'UTF-8');
    $safePool        = htmlspecialchars($poolLabel, ENT_QUOTES, 'UTF-8');

    $bodyHtml = <<<HTML
<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #e5dff5; border-radius: 12px; overflow: hidden;">
  <div style="background: #2D0057; color: #ffffff; padding: 18px 24px;">
    <h2 style="margin: 0; font-size: 18px; color: #F5C518;">PERSYS — Service Credit Refunded</h2>
  </div>
  <div style="padding: 22px 24px; color: #1f2937; line-height: 1.6;">
    <p style="margin-top: 0;">Hello <strong>{$safeName}</strong>,</p>
    <p>A holiday (<strong>{$safeHolidayName}</strong> on <strong>{$safeHolidayDate}</strong>) was added to the PERSYS schedule and overlaps with your approved leave request <strong>{$safeReqNo}</strong>. Your service credit deduction has been automatically adjusted:</p>
    <p>
      <span style="display: inline-block; padding: 5px 14px; border-radius: 999px; font-weight: 700; font-size: 13px; background: #DCFCE7; color: #166534;">
        +{$refundFmt} {$safePool} Credit(s) Refunded
      </span>
    </p>
    <table style="width: 100%; border-collapse: collapse; font-size: 14px; margin: 14px 0;">
      <tr><td style="padding: 6px 0; color: #6b7280; width: 170px;">Request Number:</td><td style="padding: 6px 0; font-weight: 700;">{$safeReqNo}</td></tr>
      <tr><td style="padding: 6px 0; color: #6b7280;">Leave Type:</td><td style="padding: 6px 0; font-weight: 700;">{$safeType}</td></tr>
      <tr><td style="padding: 6px 0; color: #6b7280;">Inclusive Dates:</td><td style="padding: 6px 0; font-weight: 700;">{$safeDates}</td></tr>
      <tr><td style="padding: 6px 0; color: #6b7280;">Holiday Added:</td><td style="padding: 6px 0; font-weight: 700;">{$safeHolidayName} ({$safeHolidayDate})</td></tr>
      <tr><td style="padding: 6px 0; color: #6b7280;">Previous Deduction:</td><td style="padding: 6px 0; font-weight: 700; color: #6b7280;">-{$prevFmt} credit(s)</td></tr>
      <tr><td style="padding: 6px 0; color: #6b7280;">Updated Deduction:</td><td style="padding: 6px 0; font-weight: 700; color: #166534;">-{$newFmt} credit(s)</td></tr>
    </table>
    <p style="margin-bottom: 0; color: #6b7280; font-size: 13px;">Thank you,<br><strong>PERSYS – Personnel Information Management System</strong></p>
  </div>
</div>
HTML;

    return enqueueEmail($recipientEmail, $subject, $bodyHtml, $bodyText) !== null;
}

/**
 * Enqueue a Password / Account Reset email notification.
 */
function enqueue_password_reset_email(
    string $recipientEmail,
    string $recipientName,
    string $username,
    string $noticeMessage = 'Your PERSYS account credentials have been updated by the administrator.'
): bool {
    $recipientEmail = trim($recipientEmail);
    if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $greetingName = trim($recipientName) !== '' ? trim($recipientName) : 'Employee';
    $subject = 'Account Security Notice – PERSYS';
    $bodyText =
        "Hello {$greetingName},\n\n" .
        "{$noticeMessage}\n" .
        "Account Username: {$username}\n\n" .
        "If you did not request this action, please contact your school PERSYS administrator immediately.\n\n" .
        "Thank you,\n" .
        "PERSYS – Personnel Information Management System";

    $safeName = htmlspecialchars($greetingName, ENT_QUOTES, 'UTF-8');
    $safeUser = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
    $safeMsg  = htmlspecialchars($noticeMessage, ENT_QUOTES, 'UTF-8');

    $bodyHtml = <<<HTML
<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #e5dff5; border-radius: 12px; overflow: hidden;">
  <div style="background: #2D0057; color: #ffffff; padding: 18px 24px;">
    <h2 style="margin: 0; font-size: 18px; color: #F5C518;">PERSYS — Account Security Notice</h2>
  </div>
  <div style="padding: 22px 24px; color: #1f2937; line-height: 1.6;">
    <p style="margin-top: 0;">Hello <strong>{$safeName}</strong>,</p>
    <p>{$safeMsg}</p>
    <p><strong>Username:</strong> {$safeUser}</p>
    <p style="margin-bottom: 0; color: #6b7280; font-size: 13px;">Thank you,<br><strong>PERSYS – Personnel Information Management System</strong></p>
  </div>
</div>
HTML;

    return enqueueEmail($recipientEmail, $subject, $bodyHtml, $bodyText) !== null;
}

/**
 * Enqueue (and attempt immediate non-blocking delivery of) a Profile Edit Request
 * update email notification when an Administrator resolves (or reviews) a request.
 */
function send_profile_edit_resolved_email(
    string $recipientEmail,
    string $recipientName,
    string $requestId,
    string $category,
    string $status,
    ?string $adminNote = null,
    ?string $resolvedBy = null
): bool {
    $recipientEmail = trim($recipientEmail);
    if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $isResolved    = strcasecmp($status, 'RESOLVED') === 0;
    $displayStatus = $isResolved ? 'Resolved' : 'Declined';
    $greetingName  = trim($recipientName) !== '' ? trim($recipientName) : 'Employee';
    $categoryLabel = trim($category) !== '' ? trim($category) : 'Profile Information';
    $reviewerLabel = ($resolvedBy !== null && trim($resolvedBy) !== '') ? trim($resolvedBy) : 'Administrator';
    $cleanNote     = ($adminNote !== null && trim($adminNote) !== '') ? trim($adminNote) : null;

    $subject = "Profile Edit Request {$displayStatus} ({$requestId}) – PERSYS";

    $introText = $isResolved
        ? "Good news! Your Profile Edit Request ({$requestId}) has been resolved by the administrator, and your profile record has been updated in PERSYS."
        : "Your Profile Edit Request ({$requestId}) has been reviewed by the administrator and marked as {$displayStatus}.";

    $noteLineText = $cleanNote !== null ? "Admin Note: {$cleanNote}\n" : '';

    $bodyText =
        "Hello {$greetingName},\n\n" .
        "{$introText}\n\n" .
        "Request ID: {$requestId}\n" .
        "Section: {$categoryLabel}\n" .
        "Status: {$displayStatus}\n" .
        "Reviewed By: {$reviewerLabel}\n" .
        $noteLineText . "\n" .
        "You can now log in to your PERSYS account to check your profile details.\n\n" .
        "Thank you,\n" .
        "PERSYS – Personnel Information Management System";

    $safeName     = htmlspecialchars($greetingName, ENT_QUOTES, 'UTF-8');
    $safeReqId    = htmlspecialchars($requestId, ENT_QUOTES, 'UTF-8');
    $safeCategory = htmlspecialchars($categoryLabel, ENT_QUOTES, 'UTF-8');
    $safeReviewer = htmlspecialchars($reviewerLabel, ENT_QUOTES, 'UTF-8');
    $safeIntro    = htmlspecialchars($introText, ENT_QUOTES, 'UTF-8');
    $statusColor  = $isResolved ? '#166534' : '#991B1B';
    $statusBg     = $isResolved ? '#DCFCE7' : '#FEE2E2';

    $noteRowHtml = $cleanNote !== null
        ? '<tr><td style="padding: 6px 0; color: #6b7280; vertical-align: top;">Admin Note:</td><td style="padding: 6px 0; font-weight: 600; color: #1f2937;">' .
          nl2br(htmlspecialchars($cleanNote, ENT_QUOTES, 'UTF-8')) . '</td></tr>'
        : '';

    $bodyHtml = <<<HTML
<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #e5dff5; border-radius: 12px; overflow: hidden;">
  <div style="background: #2D0057; color: #ffffff; padding: 18px 24px;">
    <h2 style="margin: 0; font-size: 18px; color: #F5C518;">PERSYS — Profile Edit Request {$displayStatus}</h2>
  </div>
  <div style="padding: 22px 24px; color: #1f2937; line-height: 1.6;">
    <p style="margin-top: 0;">Hello <strong>{$safeName}</strong>,</p>
    <p>{$safeIntro}</p>
    <p>
      <span style="display: inline-block; padding: 4px 12px; border-radius: 999px; font-weight: 700; font-size: 13px; background: {$statusBg}; color: {$statusColor};">
        {$displayStatus}
      </span>
    </p>
    <table style="width: 100%; border-collapse: collapse; font-size: 14px; margin: 14px 0;">
      <tr><td style="padding: 6px 0; color: #6b7280; width: 140px;">Request ID:</td><td style="padding: 6px 0; font-weight: 700;">{$safeReqId}</td></tr>
      <tr><td style="padding: 6px 0; color: #6b7280;">Section:</td><td style="padding: 6px 0; font-weight: 700;">{$safeCategory}</td></tr>
      <tr><td style="padding: 6px 0; color: #6b7280;">Reviewed By:</td><td style="padding: 6px 0; font-weight: 700;">{$safeReviewer}</td></tr>
      {$noteRowHtml}
    </table>
    <p>You can now log in to your PERSYS account to view your updated profile information.</p>
    <p style="margin-bottom: 0; color: #6b7280; font-size: 13px;">Thank you,<br><strong>PERSYS – Personnel Information Management System</strong></p>
  </div>
</div>
HTML;

    $queueId = enqueueEmail($recipientEmail, $subject, $bodyHtml, $bodyText);
    if ($queueId === null) {
        return false;
    }

    // Attempt immediate delivery so the employee gets the email right away;
    // if offline or SMTP fails, the row remains 'pending' in email_queue for automatic background retry.
    try {
        $sendResult = send_raw_smtp_email($recipientEmail, $subject, $bodyHtml, $bodyText);
        if (!empty($sendResult['success'])) {
            $pdo = db();
            $stmt = $pdo->prepare("
                UPDATE email_queue
                SET status = 'sent',
                    attempts = 1,
                    last_error = NULL,
                    next_retry_at = NULL,
                    sent_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$queueId]);
        }
    } catch (Throwable $ignore) {
        // Leaves row as 'pending' in email_queue for JobManager auto-retry
    }

    return true;
}

/**
 * Send a 6-digit Forgot Password OTP synchronously via Gmail SMTP.
 * Does NOT queue for later retry because OTPs are interactive and expire in 10 minutes;
 * if offline or SMTP fails, returns `['success' => false, 'error' => ...]` so the caller
 * can clean up the JSON OTP entry and display a friendly offline error.
 *
 * @return array{success: bool, error: ?string}
 */
function send_forgot_password_otp_email(
    string $recipientEmail,
    string $recipientName,
    string $username,
    string $otpCode
): array {
    $recipientEmail = trim($recipientEmail);
    if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        return [
            'success' => false,
            'error'   => 'Recipient does not have a valid DepEd email address.'
        ];
    }

    $greetingName = trim($recipientName) !== '' ? trim($recipientName) : ($username ?: 'PERSYS User');
    $subject = 'Your Password Reset Verification Code (OTP) – PERSYS';

    $bodyText =
        "Hello {$greetingName},\n\n" .
        "We received a request to reset the password for your PERSYS account (Username: {$username}).\n\n" .
        "Your 6-digit verification code is:\n\n" .
        "    {$otpCode}\n\n" .
        "This code is valid for 10 minutes. Do not share this code with anyone.\n" .
        "If you did not request a password reset, you can safely ignore this email.\n\n" .
        "Thank you,\n" .
        "PERSYS – Personnel Information Management System";

    $safeName = htmlspecialchars($greetingName, ENT_QUOTES, 'UTF-8');
    $safeUser = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
    $safeOtp  = htmlspecialchars($otpCode, ENT_QUOTES, 'UTF-8');

    $bodyHtml = <<<HTML
<div style="font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #e5dff5; border-radius: 12px; overflow: hidden;">
  <div style="background: #2D0057; color: #ffffff; padding: 18px 24px;">
    <h2 style="margin: 0; font-size: 18px; color: #F5C518;">PERSYS — Password Reset Verification Code</h2>
  </div>
  <div style="padding: 22px 24px; color: #1f2937; line-height: 1.6;">
    <p style="margin-top: 0;">Hello <strong>{$safeName}</strong>,</p>
    <p>We received a request to reset the password for your PERSYS account (Username: <strong>{$safeUser}</strong>).</p>
    <p style="margin-bottom: 8px;">Enter the 6-digit verification code below to continue:</p>
    <div style="margin: 16px 0; padding: 16px 20px; background: #f5f0ff; border: 2px dashed #6B0FBA; border-radius: 10px; text-align: center;">
      <span style="font-size: 28px; font-weight: 800; letter-spacing: 8px; color: #2D0057; font-family: 'Courier New', monospace;">{$safeOtp}</span>
    </div>
    <p style="font-size: 13px; color: #4b5563;">This code will expire in <strong>10 minutes</strong>. For your security, never share this code with anyone.</p>
    <p style="font-size: 13px; color: #6b7280;">If you did not request a password reset, you may safely ignore this email.</p>
    <p style="margin-bottom: 0; color: #6b7280; font-size: 13px;">Thank you,<br><strong>PERSYS – Personnel Information Management System</strong></p>
  </div>
</div>
HTML;

    return send_raw_smtp_email($recipientEmail, $subject, $bodyHtml, $bodyText);
}
