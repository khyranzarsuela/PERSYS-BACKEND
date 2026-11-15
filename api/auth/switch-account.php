<?php
declare(strict_types=1);

/*
 * POST /api/auth/switch-account.php
 * Body (JSON or form): { "view": "admin" | "user" }
 *
 * Switches the active view of the logged-in account without signing in
 * again. Only views returned by allowed_views() are accepted, so regular
 * users can never switch to the admin view.
 */

require_once dirname(__DIR__, 2) . '/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_switch_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');

    send_switch_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    if (!is_logged_in()) {
        send_switch_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    $input = json_decode((string) file_get_contents('php://input'), true);

    if (!is_array($input)) {
        $input = $_POST;
    }

    $view = strtolower(trim((string) ($input['view'] ?? '')));

    if (!in_array($view, [VIEW_ADMIN, VIEW_USER], true)) {
        send_switch_json(400, [
            'success' => false,
            'message' => 'Invalid account view.'
        ]);
    }

    if (!in_array($view, allowed_views(), true)) {
        send_switch_json(403, [
            'success' => false,
            'message' => 'Your account is not allowed to switch to this view.'
        ]);
    }

    // New session id whenever the privilege level changes.
    session_regenerate_id(true);

    $_SESSION['active_view'] = $view;

    if ((int) $_SESSION['role_id'] === ADMIN_ROLE_ID) {
        save_last_active_view((int) $_SESSION['account_id'], $view);
    }

    send_switch_json(200, [
        'success' => true,
        'message' => 'Account switched.',
        'data' => [
            'active_view'       => $view,
            'display_role_name' => display_role_name()
        ],
        'redirect' => view_dashboard_path($view)
    ]);

} catch (Throwable $e) {
    error_log('PERSYS switch account API error: ' . $e->getMessage());

    send_switch_json(500, [
        'success' => false,
        'message' => 'Unable to switch accounts. Please try again.'
    ]);
}
