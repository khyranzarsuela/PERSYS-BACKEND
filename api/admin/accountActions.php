<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_account_action_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    send_account_action_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    // Require logged-in Admin currently in the Admin view.
    require_view_json(VIEW_ADMIN);
    require_principal_feature_json('can_view_accounts_subtab', 'Account management is disabled for Principal accounts.');

    $rawBody = file_get_contents('php://input');
    $input = json_decode($rawBody ?: '', true);

    if (!is_array($input)) {
        send_account_action_json(400, [
            'success' => false,
            'message' => 'Invalid JSON request body.'
        ]);
    }

    $accountId = (int) ($input['account_id'] ?? 0);
    $action = strtolower(trim((string) ($input['action'] ?? '')));

    if ($accountId <= 0) {
        send_account_action_json(422, [
            'success' => false,
            'message' => 'A valid account ID is required.'
        ]);
    }

    $allowedActions = ['promote', 'demote', 'deactivate', 'activate'];
    if (!in_array($action, $allowedActions, true)) {
        send_account_action_json(422, [
            'success' => false,
            'message' => 'Unsupported account action.'
        ]);
    }

    $currentAdminAccountId = (int) ($_SESSION['account_id'] ?? 0);

    // Prevent the logged-in admin from deactivating or demoting their own account.
    if (
        $accountId === $currentAdminAccountId &&
        in_array($action, ['demote', 'deactivate'], true)
    ) {
        send_account_action_json(422, [
            'success' => false,
            'message' => 'You cannot demote or deactivate your own currently logged-in account.'
        ]);
    }

    $pdo = db();

    $stmt = $pdo->prepare("
        SELECT
            a.account_id,
            a.employee_id,
            a.role_id,
            a.username,
            a.is_active,
            e.personnel_type,
            e.first_name,
            e.last_name,
            r.role_name
        FROM accounts a
        INNER JOIN employees e
            ON e.employee_id = a.employee_id
        INNER JOIN roles r
            ON r.role_id = a.role_id
        WHERE a.account_id = ?
        LIMIT 1
    ");
    $stmt->execute([$accountId]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$account) {
        send_account_action_json(404, [
            'success' => false,
            'message' => 'Employee account not found.'
        ]);
    }

    $newRoleId = (int) $account['role_id'];
    $newIsActive = (int) $account['is_active'];
    $message = '';

    if ($action === 'promote') {
        if ($newRoleId === ADMIN_ROLE_ID) {
            send_account_action_json(422, [
                'success' => false,
                'message' => 'This account already has Admin privileges.'
            ]);
        }

        $newRoleId = ADMIN_ROLE_ID;

        $updateStmt = $pdo->prepare("
            UPDATE accounts
            SET role_id = ?
            WHERE account_id = ?
        ");
        $updateStmt->execute([$newRoleId, $accountId]);

        $message = 'Account has been promoted to Admin. Switch Account is now enabled for this user.';
    } elseif ($action === 'demote') {
        if ($newRoleId !== ADMIN_ROLE_ID) {
            send_account_action_json(422, [
                'success' => false,
                'message' => 'This account is already a standard user account.'
            ]);
        }

        $personnelType = (string) ($account['personnel_type'] ?? '');
        $newRoleId = $personnelType === 'Teaching'
            ? USER_TEACHING_ROLE_ID
            : USER_NONTEACHING_ROLE_ID;

        $updateStmt = $pdo->prepare("
            UPDATE accounts
            SET role_id = ?
            WHERE account_id = ?
        ");
        $updateStmt->execute([$newRoleId, $accountId]);

        // Reset saved view to 'user' if column exists.
        save_last_active_view($accountId, VIEW_USER);

        $message = 'Admin privileges removed. Account has been returned to the ' . $personnelType . ' user role.';
    } elseif ($action === 'deactivate') {
        if ($newIsActive === 0) {
            send_account_action_json(422, [
                'success' => false,
                'message' => 'This account is already inactive.'
            ]);
        }

        $newIsActive = 0;

        $updateStmt = $pdo->prepare("
            UPDATE accounts
            SET is_active = 0
            WHERE account_id = ?
        ");
        $updateStmt->execute([$accountId]);

        $message = 'Account has been deactivated.';
    } elseif ($action === 'activate') {
        if ($newIsActive === 1) {
            send_account_action_json(422, [
                'success' => false,
                'message' => 'This account is already active.'
            ]);
        }

        $newIsActive = 1;

        $updateStmt = $pdo->prepare("
            UPDATE accounts
            SET is_active = 1
            WHERE account_id = ?
        ");
        $updateStmt->execute([$accountId]);

        $message = 'Account has been activated.';
    }

    // Fetch updated role name.
    $roleStmt = $pdo->prepare("
        SELECT role_name
        FROM roles
        WHERE role_id = ?
        LIMIT 1
    ");
    $roleStmt->execute([$newRoleId]);
    $newRoleName = (string) ($roleStmt->fetchColumn() ?: $account['role_name']);

    send_account_action_json(200, [
        'success' => true,
        'message' => $message,
        'data' => [
            'account_id'  => $accountId,
            'employee_id' => (int) $account['employee_id'],
            'role_id'     => $newRoleId,
            'role_name'   => $newRoleName,
            'is_active'   => $newIsActive
        ]
    ]);
} catch (Throwable $e) {
    error_log('PERSYS accountActions API error: ' . $e->getMessage());

    send_account_action_json(500, [
        'success' => false,
        'message' => 'Unable to process account action right now.'
    ]);
}
