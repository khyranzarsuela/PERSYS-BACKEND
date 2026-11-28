<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_change_user_json(int $status, array $payload): never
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
    send_change_user_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    if (!is_logged_in()) {
        send_change_user_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    $accountId = (int) ($_SESSION['account_id'] ?? 0);
    if ($accountId <= 0) {
        send_change_user_json(401, [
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

    $newUsername     = trim((string) ($input['new_username'] ?? ''));
    $currentPassword = (string) ($input['current_password'] ?? '');

    if ($newUsername === '') {
        send_change_user_json(422, [
            'success' => false,
            'message' => 'New username is required.'
        ]);
    }

    if (strlen($newUsername) < 3 || strlen($newUsername) > 50) {
        send_change_user_json(422, [
            'success' => false,
            'message' => 'New username must be between 3 and 50 characters.'
        ]);
    }

    if (!preg_match('/^[A-Za-z0-9_.-]+$/', $newUsername)) {
        send_change_user_json(422, [
            'success' => false,
            'message' => 'Username may only contain letters, numbers, dots (.), underscores (_), and hyphens (-).'
        ]);
    }

    if ($currentPassword === '') {
        send_change_user_json(422, [
            'success' => false,
            'message' => 'Please enter your current password to confirm this change.'
        ]);
    }

    $pdo = db();
    $stmt = $pdo->prepare("
        SELECT account_id, username, password_hash
        FROM accounts
        WHERE account_id = ?
          AND is_active = 1
        LIMIT 1
    ");
    $stmt->execute([$accountId]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$account) {
        send_change_user_json(404, [
            'success' => false,
            'message' => 'Account not found.'
        ]);
    }

    // 1. Verify current_password via password_verify()
    if (!password_verify($currentPassword, (string) $account['password_hash'])) {
        send_change_user_json(422, [
            'success' => false,
            'message' => 'Current password is incorrect.'
        ]);
    }

    // 2. Ensure new_username is different from current username
    $currentUsername = trim((string) $account['username']);
    if ($newUsername === $currentUsername) {
        send_change_user_json(422, [
            'success' => false,
            'message' => 'New username must be different from your current username.'
        ]);
    }

    // 3. Ensure new_username is unique across all users in MySQL
    $dupStmt = $pdo->prepare("
        SELECT 1
        FROM accounts
        WHERE LOWER(username) = LOWER(?)
          AND account_id <> ?
        LIMIT 1
    ");
    $dupStmt->execute([$newUsername, $accountId]);
    if ($dupStmt->fetchColumn()) {
        send_change_user_json(409, [
            'success' => false,
            'message' => 'That username is already taken by another account.'
        ]);
    }

    // 4. Update MySQL and active session
    $updStmt = $pdo->prepare("
        UPDATE accounts
        SET username = ?
        WHERE account_id = ?
    ");
    $updStmt->execute([$newUsername, $accountId]);

    $_SESSION['username'] = $newUsername;

    send_change_user_json(200, [
        'success' => true,
        'message' => 'Username updated successfully.',
        'data'    => [
            'username' => $newUsername
        ]
    ]);
} catch (PDOException $e) {
    error_log('PERSYS changeUsername DB error: ' . $e->getMessage());
    if ($e->getCode() === '23000') {
        send_change_user_json(409, [
            'success' => false,
            'message' => 'That username is already taken by another account.'
        ]);
    }
    send_change_user_json(500, [
        'success' => false,
        'message' => 'Unable to update username. Please try again.'
    ]);
} catch (Throwable $e) {
    error_log('PERSYS changeUsername error: ' . $e->getMessage());
    send_change_user_json(500, [
        'success' => false,
        'message' => 'An unexpected error occurred while updating your username.'
    ]);
}
