<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/ProfileMediaHelper.php';
require_once dirname(__DIR__, 2) . '/DateValidator.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_auth_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');

    send_auth_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    if (!is_logged_in()) {
        send_auth_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    $pdo = db();
    $accountId = (int) $_SESSION['account_id'];
    $employeeId = (int) $_SESSION['employee_id'];
    $mediaMeta = get_account_media_meta($pdo, $accountId);

    $firstName = '';
    $lastName  = '';
    try {
        $nameStmt = $pdo->prepare('SELECT first_name, last_name FROM employees WHERE employee_id = ? LIMIT 1');
        $nameStmt->execute([$employeeId]);
        $empRow = $nameStmt->fetch(PDO::FETCH_ASSOC);
        if ($empRow) {
            $firstName = trim((string) ($empRow['first_name'] ?? ''));
            $lastName  = trim((string) ($empRow['last_name'] ?? ''));
        }
    } catch (Throwable $ignore) {
        // Non-fatal
    }

    send_auth_json(200, [
        'success' => true,
        'data' => [
            'account_id' => $accountId,
            'employee_id' => $employeeId,
            'role_id' => (int) $_SESSION['role_id'],
            'role_name' => $_SESSION['role_name'],
            'username' => $_SESSION['username'],
            'first_name' => $firstName,
            'last_name' => $lastName,

            // Profile media metadata (stored in `accounts`)
            'has_profile_picture' => $mediaMeta['has_profile_picture'],
            'has_profile_banner' => $mediaMeta['has_profile_banner'],
            'media_version' => $mediaMeta['media_version'],

            // Switch Account & Principal Feature Flags
            'active_view' => get_active_view(),
            'allowed_views' => allowed_views(),
            'can_switch' => can_switch_view(),
            'display_role_name' => display_role_name(),
            'personnel_type' => current_personnel_type(),
            'position' => current_employee_position(),
            'is_principal' => is_principal_admin(),
            'principal_features' => get_principal_feature_flags(),
            'show_system_jobs_ui' => session_env_bool('SHOW_SYSTEM_JOBS_UI', false),
            'server_date' => DateValidator::serverToday()
        ]
    ]);

} catch (Throwable $e) {
    error_log(
        'PERSYS session validation error: ' . $e->getMessage()
    );

    send_auth_json(500, [
        'success' => false,
        'message' => 'Unable to verify your session. Please try again.'
    ]);
}
