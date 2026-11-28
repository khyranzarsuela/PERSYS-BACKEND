<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/OtpRequestStore.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_fp_verify_json(int $status, array $payload): never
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
    send_fp_verify_json(405, [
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
$otp        = preg_replace('/\s+/', '', trim((string) ($input['otp'] ?? '')));

if ($identifier === '' || $otp === '' || !preg_match('/^\d{6}$/', $otp)) {
    send_fp_verify_json(422, [
        'success' => false,
        'message' => 'Please enter a valid 6-digit verification code.'
    ]);
}

try {
    $pdo = db();
    $stmt = $pdo->prepare("
        SELECT
            a.account_id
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

    if (!$account) {
        send_fp_verify_json(422, [
            'success' => false,
            'message' => 'Invalid or expired verification code. Please check your email or request a new code.'
        ]);
    }

    $userId = (int) $account['account_id'];
    $store  = new OtpRequestStore();
    $result = $store->verifyOtpAndIssueResetToken($userId, $otp);

    if (!$result['success']) {
        send_fp_verify_json(422, $result);
    }

    send_fp_verify_json(200, [
        'success'     => true,
        'message'     => $result['message'],
        'reset_token' => $result['reset_token'],
        'data'        => [
            'reset_token' => $result['reset_token']
        ]
    ]);
} catch (Throwable $e) {
    error_log('PERSYS forgotPasswordVerifyOtp error: ' . $e->getMessage());
    send_fp_verify_json(500, [
        'success' => false,
        'message' => 'A server error occurred while verifying your code. Please try again.'
    ]);
}
