<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/OtpRequestStore.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_fp_reset_json(int $status, array $payload): never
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
    send_fp_reset_json(405, [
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

$identifier      = trim((string) ($input['identifier'] ?? ''));
$resetToken      = trim((string) ($input['reset_token'] ?? ''));
$newPassword     = (string) ($input['new_password'] ?? '');
$confirmPassword = (string) ($input['confirm_password'] ?? '');

if ($identifier === '' || $resetToken === '') {
    send_fp_reset_json(422, [
        'success' => false,
        'message' => 'Missing account identifier or password reset token.'
    ]);
}

if (strlen($newPassword) < PERSYS_MIN_PASSWORD_LENGTH) {
    send_fp_reset_json(422, [
        'success' => false,
        'message' => 'New password must be at least ' . PERSYS_MIN_PASSWORD_LENGTH . ' characters long.'
    ]);
}

if ($newPassword !== $confirmPassword) {
    send_fp_reset_json(422, [
        'success' => false,
        'message' => 'New password and confirm password do not match.'
    ]);
}

try {
    $pdo = db();
    ensure_temp_password_column($pdo);
    $stmt = $pdo->prepare("
        SELECT
            a.account_id,
            a.username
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
        send_fp_reset_json(422, [
            'success' => false,
            'message' => 'Invalid or expired password reset session. Please start over.'
        ]);
    }

    $userId = (int) $account['account_id'];
    $store  = new OtpRequestStore();
    $tokenCheck = $store->validateResetToken($userId, $resetToken);

    if (!$tokenCheck['valid']) {
        send_fp_reset_json(422, [
            'success' => false,
            'message' => $tokenCheck['message']
        ]);
    }

    // Update password in MySQL via password_hash() and clear any temporary password expiry
    $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
    $updStmt = $pdo->prepare("
        UPDATE accounts
        SET password_hash = ?,
            temp_password_expires_at = NULL
        WHERE account_id = ?
    ");
    $updStmt->execute([$newHash, $userId]);

    // Delete the JSON OTP entry immediately after use
    $store->deleteRecordByUserId($userId);

    send_fp_reset_json(200, [
        'success' => true,
        'message' => 'Your password has been reset successfully. You can now log in with your new password.'
    ]);
} catch (Throwable $e) {
    error_log('PERSYS forgotPasswordReset error: ' . $e->getMessage());
    send_fp_reset_json(500, [
        'success' => false,
        'message' => 'A server error occurred while resetting your password. Please try again.'
    ]);
}
