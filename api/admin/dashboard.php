<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_dashboard_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');

    send_dashboard_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    // Verify the session and current account status in MySQL.
    if (!is_logged_in()) {
        send_dashboard_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    // Only the admin view can access this endpoint.
    require_view_json(VIEW_ADMIN);

    $pdo = db();

    // Count active teaching personnel.
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM employees e
        INNER JOIN accounts a
            ON a.employee_id = e.employee_id
        WHERE a.is_active = 1
          AND e.personnel_type = 'Teaching'
    ");
    $stmt->execute();
    $teachingCount = (int) $stmt->fetchColumn();

    // Count active non-teaching personnel.
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM employees e
        INNER JOIN accounts a
            ON a.employee_id = e.employee_id
        WHERE a.is_active = 1
          AND e.personnel_type = 'Non-Teaching'
    ");
    $stmt->execute();
    $nonTeachingCount = (int) $stmt->fetchColumn();

    // Count pending leave requests.
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM leave_requests
        WHERE status = 'Pending'
    ");
    $stmt->execute();
    $pendingLeaveCount = (int) $stmt->fetchColumn();

    // Get all pending leave requests (newest first) with full details for the View modal.
    $stmt = $pdo->prepare("
        SELECT
            lr.leave_request_id,
            lr.request_number,
            lr.date_filed,
            lr.start_datetime,
            lr.end_datetime,
            lr.total_leave_days,
            lr.reason_details,
            lr.status,
            lr.credit_type_id,
            sct.credit_type_name,
            e.employee_id,
            e.employee_number,
            e.first_name,
            e.middle_name,
            e.last_name,
            p.position_name AS position,
            e.personnel_type,
            lt.leave_type_name
        FROM leave_requests lr
        INNER JOIN employees e
            ON lr.employee_id = e.employee_id
        LEFT JOIN positions p
            ON p.position_id = e.position_id
        INNER JOIN leave_types lt
            ON lr.leave_type_id = lt.leave_type_id
        LEFT JOIN service_credit_types sct
            ON sct.credit_type_id = lr.credit_type_id
        WHERE lr.status = 'Pending'
        ORDER BY
            lr.date_filed DESC,
            lr.leave_request_id DESC
    ");
    $stmt->execute();

    $recentLeaveRequests = $stmt->fetchAll();

    send_dashboard_json(200, [
        'success' => true,
        'data' => [
            'admin' => [
                'username' => $_SESSION['username'],
                'role_name' => display_role_name()
            ],
            'statistics' => [
                'active_teaching' => $teachingCount,
                'active_non_teaching' => $nonTeachingCount,
                'pending_leave' => $pendingLeaveCount
            ],
            'recent_leave_requests' => $recentLeaveRequests
        ]
    ]);

} catch (Throwable $e) {
    error_log('PERSYS dashboard API error: ' . $e->getMessage());

    send_dashboard_json(500, [
        'success' => false,
        'message' => 'Unable to load dashboard data.'
    ]);
}
