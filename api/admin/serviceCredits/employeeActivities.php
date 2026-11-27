<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/database.php';
require_once dirname(__DIR__, 3) . '/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_employee_activities_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    send_employee_activities_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    if (!is_logged_in()) {
        send_employee_activities_json(401, [
            'success' => false,
            'message' => 'Unauthorized. Please log in.'
        ]);
    }

    require_view_json(VIEW_ADMIN);

    $employeeId = (int) ($_GET['employee_id'] ?? 0);

    if ($employeeId <= 0) {
        send_employee_activities_json(422, [
            'success' => false,
            'message' => 'A valid employee ID is required.'
        ]);
    }

    $pdo = db();

    $empStmt = $pdo->prepare("
        SELECT
            employee_id,
            employee_number,
            first_name,
            middle_name,
            last_name,
            personnel_type
        FROM employees
        WHERE employee_id = ?
        LIMIT 1
    ");
    $empStmt->execute([$employeeId]);
    $employee = $empStmt->fetch(PDO::FETCH_ASSOC);

    if (!$employee) {
        send_employee_activities_json(404, [
            'success' => false,
            'message' => 'Employee record not found.'
        ]);
    }

    $fullNameParts = array_filter([
        trim((string) ($employee['first_name'] ?? '')),
        trim((string) ($employee['middle_name'] ?? '')),
        trim((string) ($employee['last_name'] ?? ''))
    ], static fn(string $part): bool => $part !== '');

    $employeeFullName = implode(' ', $fullNameParts);

    $activitiesStmt = $pdo->prepare("
        SELECT
            t.transaction_id,
            t.credit_type_id,
            t.activity_name,
            t.activity_start_date,
            t.activity_end_date,
            t.credit_amount,
            t.created_at,
            sct.credit_type_name
        FROM service_credit_transactions t
        LEFT JOIN service_credit_types sct
            ON sct.credit_type_id = t.credit_type_id
        WHERE t.employee_id = ?
          AND t.transaction_type = 'EARNED'
        ORDER BY
            COALESCE(t.activity_start_date, DATE(t.created_at)) DESC,
            t.transaction_id DESC
    ");
    $activitiesStmt->execute([$employeeId]);
    $rows = $activitiesStmt->fetchAll(PDO::FETCH_ASSOC);

    $activities = [];
    foreach ($rows as $row) {
        $rawType = strtoupper(trim((string) ($row['credit_type_name'] ?? '')));
        $typeId  = (int) ($row['credit_type_id'] ?? 0);

        if ($rawType === 'LOCAL' || $typeId === 1) {
            $creditTypeLabel = 'Local';
        } elseif ($rawType === 'NATIONAL' || $typeId === 2) {
            $creditTypeLabel = 'National';
        } elseif ($rawType === 'WELLNESS' || $typeId === 3) {
            $creditTypeLabel = 'Wellness';
        } elseif ($rawType !== '') {
            $creditTypeLabel = ucfirst(strtolower($rawType));
        } else {
            $creditTypeLabel = '—';
        }

        $startRaw = trim((string) ($row['activity_start_date'] ?? ''));
        $endRaw   = trim((string) ($row['activity_end_date'] ?? ''));

        $startFmt = $startRaw !== '' && strtotime($startRaw) !== false
            ? date('M j, Y', strtotime($startRaw))
            : '';
        $endFmt = $endRaw !== '' && strtotime($endRaw) !== false
            ? date('M j, Y', strtotime($endRaw))
            : '';

        if ($startFmt !== '' && $endFmt !== '' && $startFmt !== $endFmt) {
            $dateDisplay = $startFmt . ' – ' . $endFmt;
        } elseif ($startFmt !== '') {
            $dateDisplay = $startFmt;
        } elseif ($endFmt !== '') {
            $dateDisplay = $endFmt;
        } else {
            $dateDisplay = '—';
        }

        $activities[] = [
            'transaction_id'      => (int) $row['transaction_id'],
            'activity_name'       => trim((string) ($row['activity_name'] ?? '')) ?: '—',
            'activity_start_date' => $startRaw,
            'activity_end_date'   => $endRaw,
            'date_display'        => $dateDisplay,
            'credit_amount'       => (float) ($row['credit_amount'] ?? 0),
            'credit_type'         => $creditTypeLabel
        ];
    }

    send_employee_activities_json(200, [
        'success' => true,
        'data' => [
            'employee' => [
                'employee_id'     => (int) $employee['employee_id'],
                'employee_number' => (string) $employee['employee_number'],
                'employee_name'   => $employeeFullName
            ],
            'activities' => $activities
        ]
    ]);
} catch (Throwable $e) {
    error_log('PERSYS employeeActivities error: ' . $e->getMessage());
    send_employee_activities_json(500, [
        'success' => false,
        'message' => 'Unable to load employee service credit activities.'
    ]);
}
