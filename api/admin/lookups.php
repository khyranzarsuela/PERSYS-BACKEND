<?php
declare(strict_types=1);

/**
 * PERSYS — Admin Reference Lookups API
 * ------------------------------------
 * Lightweight read-only endpoint returning active reference records
 * for populating Admin UI dropdowns:
 *   - positions (position_id, position_name, plantilla_code)
 *   - roles (role_id, role_name)
 *   - leave_types (active leave_type_id, leave_type_name)
 *   - service_credit_types (credit_type_id, credit_type_name)
 *   - activities (active activity_id, activity_name)
 */

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

start_app_session();

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Please log in to continue.']);
    exit;
}

require_view_json(VIEW_ADMIN);
$selfEmployeeId = (int) ($_SESSION['employee_id'] ?? 0);
$selfAccountId  = (int) ($_SESSION['account_id'] ?? 0);
session_write_close();

try {
    $pdo = db();

    $positions = $pdo->query("
        SELECT position_id, position_name, plantilla_code
        FROM positions
        ORDER BY position_name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $roles = $pdo->query("
        SELECT role_id, role_name
        FROM roles
        ORDER BY role_id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $leaveTypes = $pdo->query("
        SELECT leave_type_id, leave_type_name, description
        FROM leave_types
        WHERE is_active = 1
        ORDER BY leave_type_id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $creditTypes = $pdo->query("
        SELECT credit_type_id, credit_type_name
        FROM service_credit_types
        ORDER BY credit_type_id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $activities = $pdo->query("
        SELECT activity_id, activity_name, description
        FROM activities
        WHERE is_active = 1
        ORDER BY activity_name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $excludeSelf = isset($_GET['exclude_self']) && (string) $_GET['exclude_self'] === '1';

    $empIdsStmt = $excludeSelf && $selfEmployeeId > 0
        ? $pdo->prepare('SELECT employee_number, deped_email, plantilla_item_number FROM employees WHERE employee_id <> ?')
        : $pdo->prepare('SELECT employee_number, deped_email, plantilla_item_number FROM employees');
    $empIdsStmt->execute($excludeSelf && $selfEmployeeId > 0 ? [$selfEmployeeId] : []);
    $empIdRows = $empIdsStmt->fetchAll(PDO::FETCH_ASSOC);

    $takenEmpNumbers = [];
    $takenEmails     = [];
    $takenPlantillas = [];
    foreach ($empIdRows as $er) {
        if (!empty($er['employee_number'])) {
            $takenEmpNumbers[] = strtolower(trim((string) $er['employee_number']));
        }
        if (!empty($er['deped_email'])) {
            $takenEmails[] = strtolower(trim((string) $er['deped_email']));
        }
        if (!empty($er['plantilla_item_number'])) {
            $takenPlantillas[] = strtoupper(trim((string) $er['plantilla_item_number']));
        }
    }

    $accStmt = $excludeSelf && $selfAccountId > 0
        ? $pdo->prepare('SELECT username FROM accounts WHERE account_id <> ?')
        : $pdo->prepare('SELECT username FROM accounts');
    $accStmt->execute($excludeSelf && $selfAccountId > 0 ? [$selfAccountId] : []);
    $takenUsernames = array_values(array_filter(array_map(
        static fn($u): string => strtolower(trim((string) $u)),
        $accStmt->fetchAll(PDO::FETCH_COLUMN) ?: []
    )));

    echo json_encode([
        'success' => true,
        'data'    => [
            'positions'            => $positions,
            'roles'                => $roles,
            'leave_types'          => $leaveTypes,
            'service_credit_types' => $creditTypes,
            'activities'           => $activities,
            'taken_identifiers'    => [
                'employee_numbers'  => $takenEmpNumbers,
                'deped_emails'      => $takenEmails,
                'plantilla_numbers' => $takenPlantillas,
                'usernames'         => $takenUsernames,
            ],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    error_log('PERSYS lookups API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to load reference lookups.']);
}
