<?php
declare(strict_types=1);

/*
 * GET /api/auth/accounts.php
 *
 * Lists the accounts (views) the logged-in person can switch between.
 * Admin  -> their Admin view + their own User view (Teaching / Non-Teaching)
 * Users  -> just their own User view (can_switch = false)
 */

require_once dirname(__DIR__, 2) . '/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_accounts_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');

    send_accounts_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    if (!is_logged_in()) {
        send_accounts_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    $stmt = db()->prepare(
        'SELECT first_name, last_name, personnel_type
         FROM employees
         WHERE employee_id = ?
         LIMIT 1'
    );
    $stmt->execute([(int) $_SESSION['employee_id']]);
    $employee = $stmt->fetch() ?: [];

    $fullName = trim(
        ((string) ($employee['first_name'] ?? '')) . ' ' .
        ((string) ($employee['last_name'] ?? ''))
    );

    if ($fullName === '') {
        $fullName = (string) $_SESSION['username'];
    }

    $activeView = get_active_view();
    $accounts   = [];

    foreach (allowed_views() as $view) {
        $accounts[] = [
            'view'       => $view,
            'name'       => $fullName,
            'username'   => $_SESSION['username'],
            'label'      => $view === VIEW_ADMIN
                ? (string) $_SESSION['role_name']
                : ((string) ($employee['personnel_type'] ?? '') ?: (string) $_SESSION['role_name']),
            'is_current' => $view === $activeView,
            'redirect'   => view_dashboard_path($view)
        ];
    }

    send_accounts_json(200, [
        'success' => true,
        'data' => [
            'active_view' => $activeView,
            'can_switch'  => can_switch_view(),
            'accounts'    => $accounts
        ]
    ]);

} catch (Throwable $e) {
    error_log('PERSYS accounts API error: ' . $e->getMessage());

    send_accounts_json(500, [
        'success' => false,
        'message' => 'Unable to load your accounts.'
    ]);
}
