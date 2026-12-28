<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_change_pw_json(int $status, array $payload): never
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
    send_change_pw_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    if (!is_logged_in()) {
        send_change_pw_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    $accountId = (int) ($_SESSION['account_id'] ?? 0);
    if ($accountId <= 0) {
        send_change_pw_json(401, [
            'success' => false,
            'message' => 'Invalid user session.'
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

    $currentPassword = (string) ($input['current_password'] ?? '');
    $newPassword     = (string) ($input['new_password'] ?? '');
    $confirmPassword = (string) ($input['confirm_password'] ?? '');

    if ($currentPassword === '') {
        send_change_pw_json(422, [
            'success' => false,
            'message' => 'Current password is required.'
        ]);
    }

    if (strlen($newPassword) < PERSYS_MIN_PASSWORD_LENGTH) {
        send_change_pw_json(422, [
            'success' => false,
            'message' => 'New password must be at least ' . PERSYS_MIN_PASSWORD_LENGTH . ' characters long.'
        ]);
    }

    if ($newPassword !== $confirmPassword) {
        send_change_pw_json(422, [
            'success' => false,
            'message' => 'New password and confirm password do not match.'
        ]);
    }

    $pdo = db();
    ensure_temp_password_column($pdo);
    $stmt = $pdo->prepare("
        SELECT account_id, password_hash
        FROM accounts
        WHERE account_id = ?
          AND is_active = 1
        LIMIT 1
    ");
    $stmt->execute([$accountId]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$account) {
        send_change_pw_json(404, [
            'success' => false,
            'message' => 'Account not found.'
        ]);
    }

    $currentHash = (string) $account['password_hash'];

    // 1. Verify current_password via password_verify()
    if (!password_verify($currentPassword, $currentHash)) {
        send_change_pw_json(422, [
            'success' => false,
            'message' => 'Current password is incorrect.'
        ]);
    }

    // 2. Ensure new_password differs from current password
    if (password_verify($newPassword, $currentHash)) {
        send_change_pw_json(422, [
            'success' => false,
            'message' => 'New password must be different from your current password.'
        ]);
    }

    // 3. Update MySQL via password_hash() and clear any temporary password expiry
    $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
    $updStmt = $pdo->prepare("
        UPDATE accounts
        SET password_hash = ?,
            temp_password_expires_at = NULL
        WHERE account_id = ?
    ");
    $updStmt->execute([$newHash, $accountId]);

    // 4. Destroy the active session and return relogin_required flag
    logout_session();

    send_change_pw_json(200, [
        'success'          => true,
        'relogin_required' => true,
        'message'          => 'Password updated. Please log in again.'
    ]);
} catch (Throwable $e) {
    error_log('PERSYS changePassword error: ' . $e->getMessage());
    send_change_pw_json(500, [
        'success' => false,
        'message' => 'An unexpected error occurred while updating your password.'
    ]);
}
