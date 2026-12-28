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
            t.activity_id,
            COALESCE(act.activity_name, '') AS activity_name,
            t.activity_start_date,
            t.activity_end_date,
            t.credit_amount,
            t.created_at,
            sct.credit_type_name
        FROM service_credit_transactions t
        LEFT JOIN activities act
            ON act.activity_id = t.activity_id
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

    $resolveCreditTypeLabel = static function (?string $rawName, int $typeId): string {
        $rawType = strtoupper(trim((string) ($rawName ?? '')));
        if ($rawType === 'LOCAL' || $typeId === 1) {
            return 'Local';
        }
        if ($rawType === 'NATIONAL' || $typeId === 2) {
            return 'National';
        }
        if ($rawType === 'WELLNESS' || $typeId === 3) {
            return 'Wellness';
        }
        if ($rawType !== '') {
            return ucfirst(strtolower($rawType));
        }
        return '—';
    };

    $formatDateRange = static function (?string $startRaw, ?string $endRaw): string {
        $s = trim((string) ($startRaw ?? ''));
        $e = trim((string) ($endRaw ?? ''));

        $startFmt = $s !== '' && strtotime($s) !== false ? date('M j, Y', strtotime($s)) : '';
        $endFmt   = $e !== '' && strtotime($e) !== false ? date('M j, Y', strtotime($e)) : '';

        if ($startFmt !== '' && $endFmt !== '' && $startFmt !== $endFmt) {
            return $startFmt . ' – ' . $endFmt;
        }
        if ($startFmt !== '') {
            return $startFmt;
        }
        if ($endFmt !== '') {
            return $endFmt;
        }
        return '—';
    };

    $activities = [];
    foreach ($rows as $row) {
        $startRaw = trim((string) ($row['activity_start_date'] ?? ''));
        $endRaw   = trim((string) ($row['activity_end_date'] ?? ''));

        $activities[] = [
            'transaction_id'      => (int) $row['transaction_id'],
            'activity_name'       => trim((string) ($row['activity_name'] ?? '')) ?: '—',
            'activity_start_date' => $startRaw,
            'activity_end_date'   => $endRaw,
            'date_display'        => $formatDateRange($startRaw, $endRaw),
            'credit_amount'       => (float) ($row['credit_amount'] ?? 0),
            'credit_type'         => $resolveCreditTypeLabel($row['credit_type_name'] ?? null, (int) ($row['credit_type_id'] ?? 0))
        ];
    }

    // Fetch Deduction History (Approved Leave Requests deducted from this employee's service credits)
    $deductionsStmt = $pdo->prepare("
        SELECT
            t.transaction_id,
            t.credit_type_id,
            t.leave_request_id,
            COALESCE(
                act.activity_name,
                CASE
                    WHEN lr.request_number IS NOT NULL
                    THEN CONCAT('Leave deduction - ', lr.request_number)
                    ELSE 'Leave deduction'
                END
            ) AS activity_name,
            t.activity_start_date,
            t.activity_end_date,
            t.credit_amount,
            t.created_at,
            sct.credit_type_name,
            lr.request_number,
            lr.date_filed,
            lr.start_datetime,
            lr.end_datetime,
            lt.leave_type_name
        FROM service_credit_transactions t
        LEFT JOIN activities act
            ON act.activity_id = t.activity_id
        LEFT JOIN service_credit_types sct
            ON sct.credit_type_id = t.credit_type_id
        LEFT JOIN leave_requests lr
            ON lr.leave_request_id = t.leave_request_id
        LEFT JOIN leave_types lt
            ON lt.leave_type_id = lr.leave_type_id
        WHERE t.employee_id = ?
          AND t.transaction_type = 'DEDUCTED'
        ORDER BY
            COALESCE(t.activity_start_date, DATE(lr.start_datetime), DATE(t.created_at)) DESC,
            t.transaction_id DESC
    ");
    $deductionsStmt->execute([$employeeId]);
    $deductionRows = $deductionsStmt->fetchAll(PDO::FETCH_ASSOC);

    $deductions = [];
    foreach ($deductionRows as $row) {
        $startRaw = trim((string) ($row['activity_start_date'] ?? ''));
        if ($startRaw === '' && !empty($row['start_datetime'])) {
            $startRaw = substr(trim((string) $row['start_datetime']), 0, 10);
        }
        $endRaw = trim((string) ($row['activity_end_date'] ?? ''));
        if ($endRaw === '' && !empty($row['end_datetime'])) {
            $endRaw = substr(trim((string) $row['end_datetime']), 0, 10);
        }

        $reqNo = trim((string) ($row['request_number'] ?? ''));
        $actName = trim((string) ($row['activity_name'] ?? ''));
        if ($actName === '') {
            $actName = $reqNo !== '' ? ('Leave deduction - ' . $reqNo) : 'Leave deduction';
        }

        $dateFiledRaw = trim((string) ($row['date_filed'] ?? ($row['created_at'] ?? '')));
        $dateFiledFmt = $dateFiledRaw !== '' && strtotime($dateFiledRaw) !== false
            ? date('M j, Y', strtotime($dateFiledRaw))
            : '—';

        $deductions[] = [
            'transaction_id'      => (int) $row['transaction_id'],
            'leave_request_id'    => $row['leave_request_id'] !== null ? (int) $row['leave_request_id'] : null,
            'request_number'      => $reqNo !== '' ? $reqNo : null,
            'leave_type_name'     => trim((string) ($row['leave_type_name'] ?? '')) ?: null,
            'activity_name'       => $actName,
            'date_filed_display'  => $dateFiledFmt,
            'activity_start_date' => $startRaw,
            'activity_end_date'   => $endRaw,
            'date_display'        => $formatDateRange($startRaw, $endRaw),
            'credit_amount'       => (float) ($row['credit_amount'] ?? 0),
            'credit_type'         => $resolveCreditTypeLabel($row['credit_type_name'] ?? null, (int) ($row['credit_type_id'] ?? 0)),
            'status'              => 'DEDUCTED'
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
            'activities' => $activities,
            'deductions' => $deductions
        ]
    ]);
} catch (Throwable $e) {
    error_log('PERSYS employeeActivities error: ' . $e->getMessage());
    send_employee_activities_json(500, [
        'success' => false,
        'message' => 'Unable to load employee service credit activities.'
    ]);
}
