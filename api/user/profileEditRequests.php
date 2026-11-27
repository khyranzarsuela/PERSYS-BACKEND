<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/ProfileEditRequestStore.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_user_edit_req_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    send_user_edit_req_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    if (!is_logged_in()) {
        send_user_edit_req_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    // Authenticated employee/user view
    require_view_json(VIEW_USER);

    $employeeDbId = (int) ($_SESSION['employee_id'] ?? 0);
    if ($employeeDbId <= 0) {
        send_user_edit_req_json(401, [
            'success' => false,
            'message' => 'Invalid user session.'
        ]);
    }

    // Derive employee_number and full name strictly from the database using the server-side session
    $pdo = db();
    $empStmt = $pdo->prepare("
        SELECT
            employee_id,
            employee_number,
            first_name,
            middle_name,
            last_name
        FROM employees
        WHERE employee_id = ?
        LIMIT 1
    ");
    $empStmt->execute([$employeeDbId]);
    $emp = $empStmt->fetch(PDO::FETCH_ASSOC);

    if (!$emp) {
        send_user_edit_req_json(404, [
            'success' => false,
            'message' => 'Employee profile not found.'
        ]);
    }

    $employeeNumber = trim((string) ($emp['employee_number'] ?? ''));
    $fullNameParts = array_filter([
        trim((string) ($emp['first_name'] ?? '')),
        trim((string) ($emp['middle_name'] ?? '')),
        trim((string) ($emp['last_name'] ?? ''))
    ], static fn(string $p): bool => $p !== '');
    $employeeName = implode(' ', $fullNameParts);

    $store = new ProfileEditRequestStore();

    if ($method === 'GET') {
        $myRequests = $store->getRequestsByEmployee($employeeNumber);

        send_user_edit_req_json(200, [
            'success' => true,
            'data'    => [
                'requests' => $myRequests
            ]
        ]);
    }

    // POST — Submit a new Profile Edit Request
    $rawBody = file_get_contents('php://input');
    $payload = [];
    if (is_string($rawBody) && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            $payload = $decoded;
        }
    }
    if (empty($payload) && !empty($_POST)) {
        $payload = $_POST;
    }

    $category = is_string($payload['category'] ?? null) ? trim($payload['category']) : '';
    $message  = is_string($payload['message'] ?? null) ? trim($payload['message']) : '';

    try {
        $created = $store->createRequest(
            $employeeNumber,
            $employeeName,
            $category,
            $message
        );
    } catch (InvalidArgumentException $validationErr) {
        send_user_edit_req_json(422, [
            'success' => false,
            'message' => $validationErr->getMessage()
        ]);
    }

    send_user_edit_req_json(201, [
        'success' => true,
        'message' => 'Your profile edit request has been submitted to the administrator.',
        'data'    => [
            'request' => $created
        ]
    ]);

} catch (Throwable $e) {
    error_log('PERSYS user profileEditRequests API error: ' . $e->getMessage());
    send_user_edit_req_json(500, [
        'success' => false,
        'message' => 'Unable to process profile edit request.'
    ]);
}
