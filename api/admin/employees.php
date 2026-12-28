<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_employees_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

// Employee records can only be retrieved using GET.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');

    send_employees_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    // Validate session against the current database account.
    if (!is_logged_in()) {
        send_employees_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    // Only the admin view can retrieve personnel records.
    require_view_json(VIEW_ADMIN);

    $pdo = db();

    $stmt = $pdo->prepare("
        SELECT
            e.employee_id,
            e.employee_number,
            e.last_name,
            e.first_name,
            e.middle_name,
            e.plantilla_item_number,
            e.position_id,
            p.position_name AS position,
            p.plantilla_code,
            e.sex,
            e.salary_grade,
            e.step_increment,
            e.date_original_appointment,
            e.date_last_promotion,
            e.deped_email,
            e.personnel_type,

            a.account_id,
            a.role_id,
            a.username,
            a.created_at AS account_created_at,
            a.is_active,
            r.role_name

        FROM employees e

        LEFT JOIN positions p
            ON p.position_id = e.position_id

        LEFT JOIN accounts a
            ON a.employee_id = e.employee_id

        LEFT JOIN roles r
            ON r.role_id = a.role_id

        ORDER BY
            e.created_at DESC,
            e.employee_id DESC
    ");

    $stmt->execute();

    $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $teaching = [];
    $nonTeaching = [];
    $accounts = [];

    foreach ($employees as $employee) {
        if ($employee['personnel_type'] === 'Teaching') {
            $teaching[] = $employee;
        } elseif ($employee['personnel_type'] === 'Non-Teaching') {
            $nonTeaching[] = $employee;
        }

        $accounts[] = $employee;
    }

    // Default Accounts ordering: newly added employees with No Account first (newest employee_id first),
    // followed by employees who already have accounts (newest first).
    usort($accounts, static function (array $a, array $b): int {
        $noAccA = empty($a['account_id']) ? 0 : 1;
        $noAccB = empty($b['account_id']) ? 0 : 1;
        if ($noAccA !== $noAccB) {
            return $noAccA <=> $noAccB;
        }

        $idA = (int) ($a['employee_id'] ?? 0);
        $idB = (int) ($b['employee_id'] ?? 0);
        if ($idB !== $idA) {
            return $idB <=> $idA;
        }

        return strcasecmp((string) ($a['last_name'] ?? ''), (string) ($b['last_name'] ?? ''));
    });

    send_employees_json(200, [
        'success' => true,
        'data' => [
            'teaching' => $teaching,
            'non_teaching' => $nonTeaching,
            'accounts' => $accounts,
            'statistics' => [
                'teaching' => count($teaching),
                'non_teaching' => count($nonTeaching),
                'total' => count($employees)
            ]
        ]
    ]);

} catch (Throwable $e) {
    error_log(
        'PERSYS employees API error: ' . $e->getMessage()
    );

    send_employees_json(500, [
        'success' => false,
        'message' => 'Unable to load employee records.'
    ]);
}
