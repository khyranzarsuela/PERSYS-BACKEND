<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/mailer.php';
require_once dirname(__DIR__, 2) . '/OtpRequestStore.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_fp_req_json(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    send_fp_req_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

$rawBody = file_get_contents('php://input');
$input = [];
if (is_string($rawBody) && trim($rawBody) !== '') {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $input = $decoded;
    }
}
if (empty($input) && !empty($_POST)) {
    $input = $_POST;
}

$identifier = trim((string) ($input['identifier'] ?? ''));

if ($identifier === '') {
    send_fp_req_json(422, [
        'success' => false,
        'message' => 'Please enter your DepEd email address or username.'
    ]);
}

$genericSuccessMessage =
    'If an active account matches that email or username, a 6-digit verification code has been sent to its registered DepEd email.';

try {
    $pdo = db();
    $stmt = $pdo->prepare("
        SELECT
            a.account_id,
            a.username,
            a.is_active,
            e.deped_email,
            e.first_name,
            e.middle_name,
            e.last_name
        FROM accounts a
        INNER JOIN employees e ON e.employee_id = a.employee_id
        WHERE a.is_active = 1
          AND (
              LOWER(a.username) = LOWER(?)
              OR LOWER(e.deped_email) = LOWER(?)
          )
        ORDER BY a.account_id ASC
        LIMIT 1
    ");
    $stmt->execute([$identifier, $identifier]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);

    // Return a generic success response even if the account does not exist
    if (!$account) {
        send_fp_req_json(200, [
            'success'          => true,
            'message'          => $genericSuccessMessage,
            'cooldown_seconds' => OtpRequestStore::RESEND_COOLDOWN_SECONDS,
            'data'             => [
                'cooldown_seconds' => OtpRequestStore::RESEND_COOLDOWN_SECONDS
            ]
        ]);
    }

    $userId = (int) $account['account_id'];
    $email  = trim((string) ($account['deped_email'] ?? ''));
    $fullName = trim(implode(' ', array_filter([
        trim((string) ($account['first_name'] ?? '')),
        trim((string) ($account['middle_name'] ?? '')),
        trim((string) ($account['last_name'] ?? '')),
    ])));

    $store = new OtpRequestStore();

    // Enforce 60-second resend cooldown
    $remainingCooldown = $store->getRemainingCooldownSeconds($userId);
    if ($remainingCooldown > 0) {
        send_fp_req_json(429, [
            'success'          => false,
            'retry_after'      => $remainingCooldown,
            'cooldown_seconds' => $remainingCooldown,
            'data'             => [
                'retry_after'      => $remainingCooldown,
                'cooldown_seconds' => $remainingCooldown
            ],
            'message'          => sprintf(
                'Please wait %d second%s before requesting another verification code.',
                $remainingCooldown,
                $remainingCooldown === 1 ? '' : 's'
            )
        ]);
    }

    // Generate 6-digit OTP via random_int(100000, 999999)
    $otpCode = (string) random_int(100000, 999999);
    $store->saveOtpRecord($userId, $email, $otpCode);

    // Email the OTP via existing Gmail SMTP config
    $mailResult = send_forgot_password_otp_email(
        $email,
        $fullName,
        (string) ($account['username'] ?? ''),
        $otpCode
    );

    if (empty($mailResult['success'])) {
        // Offline / SMTP failure: remove the JSON record and return a friendly offline message
        $store->deleteRecordByUserId($userId);
        send_fp_req_json(503, [
            'success' => false,
            'offline' => true,
            'message' => 'Unable to send the verification email while the server is offline or email service is unreachable. Please contact your PERSYS Administrator to reset your password.'
        ]);
    }

    send_fp_req_json(200, [
        'success'          => true,
        'message'          => $genericSuccessMessage,
        'cooldown_seconds' => OtpRequestStore::RESEND_COOLDOWN_SECONDS,
        'data'             => [
            'cooldown_seconds' => OtpRequestStore::RESEND_COOLDOWN_SECONDS
        ]
    ]);
} catch (Throwable $e) {
    error_log('PERSYS forgotPasswordRequestOtp error: ' . $e->getMessage());
    send_fp_req_json(500, [
        'success' => false,
        'message' => 'A server error occurred while processing your request. Please try again.'
    ]);
}
