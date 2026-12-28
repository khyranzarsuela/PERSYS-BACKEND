<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/JobManager.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_tx_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    send_tx_json(405, ['success' => false, 'message' => 'Method not allowed.']);
}

start_app_session();

if (!is_logged_in()) {
    send_tx_json(401, ['success' => false, 'message' => 'Please log in to continue.']);
}

// Only the admin view can access this endpoint.
require_view_json(VIEW_ADMIN);

try {
    $pdo = db();
    JobManager::ensureSchema($pdo);

    try {
        $colStmt = $pdo->query("SHOW COLUMNS FROM `leave_requests` LIKE 'disapproval_notes'");
        if (!$colStmt || $colStmt->fetch() === false) {
            $pdo->exec("ALTER TABLE `leave_requests` ADD COLUMN `disapproval_notes` TEXT NULL DEFAULT NULL AFTER `status`");
        }
    } catch (Throwable $ignore) {
    }

    $includeArchived = isset($_GET['include_archived']) && (string) $_GET['include_archived'] === '1';
    $archiveWhereSql = $includeArchived ? '' : 'WHERE COALESCE(lr.is_archived, 0) = 0';

    $stmt = $pdo->query("
        SELECT
            lr.leave_request_id,
            lr.request_number,
            lr.date_filed,
            lr.start_datetime,
            lr.end_datetime,
            lr.total_leave_days,
            lr.reason_details,
            lr.status,
            lr.disapproval_notes,
            lr.credit_type_id,
            lr.reviewed_by,
            lr.reviewed_at,
            COALESCE(lr.is_archived, 0) AS is_archived,
            lr.archived_at,

            CONCAT(
                reviewer_emp.first_name, ' ',
                COALESCE(CONCAT(reviewer_emp.middle_name, ' '), ''),
                reviewer_emp.last_name
            ) AS reviewer_name,

            COALESCE((
                SELECT SUM(
                    CASE
                        WHEN sct2.transaction_type = 'EARNED'   THEN  sct2.credit_amount
                        WHEN sct2.transaction_type = 'DEDUCTED' THEN -sct2.credit_amount
                        ELSE 0
                    END
                )
                FROM service_credit_transactions sct2
                WHERE sct2.employee_id = lr.employee_id
                  AND sct2.credit_type_id = 1
            ), 0) AS local_balance,

            CASE
                WHEN LOWER(TRIM(COALESCE(e.personnel_type, ''))) IN ('non-teaching', 'non teaching')
                THEN 0
                ELSE COALESCE((
                    SELECT SUM(
                        CASE
                            WHEN sct2.transaction_type = 'EARNED'   THEN  sct2.credit_amount
                            WHEN sct2.transaction_type = 'DEDUCTED' THEN -sct2.credit_amount
                            ELSE 0
                        END
                    )
                    FROM service_credit_transactions sct2
                    WHERE sct2.employee_id = lr.employee_id
                      AND sct2.credit_type_id = 2
                ), 0)
            END AS national_balance,

            COALESCE((
                SELECT SUM(
                    CASE
                        WHEN sct2.transaction_type = 'EARNED'   THEN  sct2.credit_amount
                        WHEN sct2.transaction_type = 'DEDUCTED' THEN -sct2.credit_amount
                        ELSE 0
                    END
                )
                FROM service_credit_transactions sct2
                WHERE sct2.employee_id = lr.employee_id
                  AND sct2.credit_type_id = 3
            ), 0) AS wellness_balance,

            e.employee_id,
            e.employee_number,
            e.first_name,
            e.middle_name,
            e.last_name,
            p.position_name AS position,
            e.personnel_type,

            lt.leave_type_name,
            sct.credit_type_name

        FROM leave_requests lr
        INNER JOIN employees e
            ON e.employee_id = lr.employee_id
        LEFT JOIN positions p
            ON p.position_id = e.position_id
        INNER JOIN leave_types lt
            ON lt.leave_type_id = lr.leave_type_id
        LEFT JOIN service_credit_types sct
            ON sct.credit_type_id = lr.credit_type_id
        LEFT JOIN accounts AS reviewer_account
            ON reviewer_account.account_id = lr.reviewed_by
        LEFT JOIN employees AS reviewer_emp
            ON reviewer_emp.employee_id = reviewer_account.employee_id
        {$archiveWhereSql}

        ORDER BY
            CASE WHEN lr.status = 'Pending' THEN 0 ELSE 1 END,
            lr.date_filed DESC,
            lr.leave_request_id DESC
    ");

    $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch all available service credit types dynamically for the Deduct From dropdown
    $creditTypes = $pdo->query("
        SELECT credit_type_id, credit_type_name
        FROM service_credit_types
        ORDER BY credit_type_id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Build per-employee dynamic balance map across all service_credit_types
    $balRows = $pdo->query("
        SELECT
            employee_id,
            credit_type_id,
            COALESCE(SUM(
                CASE
                    WHEN transaction_type = 'EARNED'   THEN  credit_amount
                    WHEN transaction_type = 'DEDUCTED' THEN -credit_amount
                    ELSE 0
                END
            ), 0) AS balance
        FROM service_credit_transactions
        GROUP BY employee_id, credit_type_id
    ")->fetchAll(PDO::FETCH_ASSOC);

    $balByEmp = [];
    foreach ($balRows as $br) {
        $eid = (int) $br['employee_id'];
        $cid = (int) $br['credit_type_id'];
        $balByEmp[$eid][(string) $cid] = (float) $br['balance'];
    }

    foreach ($requests as &$reqRow) {
        $eid = (int) ($reqRow['employee_id'] ?? 0);
        $isNt = in_array(strtolower(trim((string) ($reqRow['personnel_type'] ?? ''))), ['non-teaching', 'non teaching'], true);
        $empMap = [];
        foreach ($creditTypes as $ct) {
            $cidStr = (string) ((int) $ct['credit_type_id']);
            $isNat = ((int) $ct['credit_type_id'] === 2 || strcasecmp(trim((string) $ct['credit_type_name']), 'National') === 0);
            $empMap[$cidStr] = ($isNt && $isNat) ? 0.0 : ($balByEmp[$eid][$cidStr] ?? 0.0);
        }
        $reqRow['credit_balances'] = $empMap;
    }
    unset($reqRow);

    send_tx_json(200, [
        'success' => true,
        'data'    => [
            'admin'    => [
                'username'  => $_SESSION['username'],
                'role_name' => display_role_name(),
            ],
            'service_credit_types' => $creditTypes,
            'requests' => $requests,
        ]
    ]);

} catch (Throwable $e) {
    error_log('PERSYS transactions API error: ' . $e->getMessage());
    send_tx_json(500, ['success' => false, 'message' => 'Unable to load transactions.']);
}
