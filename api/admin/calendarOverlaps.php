<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/GoogleCalendarService.php';
require_once dirname(__DIR__, 2) . '/DateValidator.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_overlap_json(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    send_overlap_json(405, [
        'success' => false,
        'message' => 'Method not allowed. GET requests only.'
    ]);
}

start_app_session();

if (!is_logged_in()) {
    send_overlap_json(401, [
        'success' => false,
        'message' => 'Please log in to continue.'
    ]);
}

// Accessible to Admin and Principal (role_id === ADMIN_ROLE_ID in Admin view)
if ((int) ($_SESSION['role_id'] ?? 0) !== ADMIN_ROLE_ID || !is_active_view(VIEW_ADMIN)) {
    send_overlap_json(403, [
        'success' => false,
        'message' => 'Forbidden. Administrator or Principal access is required.'
    ]);
}

session_write_close();

try {
    $startDate = isset($_GET['start']) ? trim((string) $_GET['start']) : '';
    $endDate   = isset($_GET['end'])   ? trim((string) $_GET['end'])   : '';
    $leaveId   = isset($_GET['leave_id']) && is_numeric($_GET['leave_id'])
        ? (int) $_GET['leave_id']
        : null;

    if ($startDate === '' && $leaveId !== null && $leaveId > 0) {
        $pdo = db();
        $stmt = $pdo->prepare("
            SELECT DATE(start_datetime) AS s, DATE(end_datetime) AS e
            FROM leave_requests
            WHERE leave_request_id = ?
            LIMIT 1
        ");
        $stmt->execute([$leaveId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $startDate = (string) $row['s'];
            $endDate   = (string) $row['e'];
        }
    }

    if ($startDate === '') {
        send_overlap_json(422, [
            'success' => false,
            'message' => 'Start date is required to check leave overlaps.'
        ]);
    }
    if ($endDate === '') {
        $endDate = $startDate;
    }

    $overlapRangeCheck = DateValidator::validateRange(
        $startDate,
        $endDate,
        DateValidator::RULE_FILTER,
        [
            'start_required' => true,
            'end_required'   => true,
            'start_label'    => 'Start date',
            'end_label'      => 'End date',
        ]
    );
    if (!$overlapRangeCheck['valid']) {
        send_overlap_json(422, [
            'success' => false,
            'message' => $overlapRangeCheck['error'] ?? 'Invalid overlap date range.'
        ]);
    }

    $calService = new GoogleCalendarService();
    $overlaps   = $calService->getLeaveOverlaps($startDate, $endDate, $leaveId);

    send_overlap_json(200, [
        'success' => true,
        'data'    => $overlaps
    ]);
} catch (Throwable $e) {
    error_log('PERSYS calendar overlaps API error: ' . $e->getMessage());
    send_overlap_json(500, [
        'success' => false,
        'message' => 'Unable to check leave overlaps.'
    ]);
}
