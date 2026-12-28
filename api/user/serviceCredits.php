<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_user_sc_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');

    send_user_sc_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    // Verify the session and current account status in MySQL.
    if (!is_logged_in()) {
        send_user_sc_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    // Only the user view (regular users, or an admin switched to user view).
    require_view_json(VIEW_USER);

    $pdo   = db();
    $empId = (int) $_SESSION['employee_id'];

    // --- Local service credit balance (EARNED - DEDUCTED) ---
    $stmtLocal = $pdo->prepare("
        SELECT COALESCE(SUM(
            CASE
                WHEN transaction_type = 'EARNED'   THEN  credit_amount
                WHEN transaction_type = 'DEDUCTED' THEN -credit_amount
                ELSE 0
            END
        ), 0) AS total_local_credits
        FROM service_credit_transactions
        WHERE employee_id = ?
          AND credit_type_id = 1
    ");
    $stmtLocal->execute([$empId]);
    $totalLocalCredits = (float) $stmtLocal->fetchColumn();

    // --- National service credit balance (EARNED - DEDUCTED) ---
    $stmtNational = $pdo->prepare("
        SELECT COALESCE(SUM(
            CASE
                WHEN transaction_type = 'EARNED'   THEN  credit_amount
                WHEN transaction_type = 'DEDUCTED' THEN -credit_amount
                ELSE 0
            END
        ), 0) AS total_national_credits
        FROM service_credit_transactions
        WHERE employee_id = ?
          AND credit_type_id = 2
    ");
    $stmtNational->execute([$empId]);
    $totalNationalCredits = (float) $stmtNational->fetchColumn();

    // --- Wellness service credit balance (EARNED - DEDUCTED) ---
    $stmtWellness = $pdo->prepare("
        SELECT COALESCE(SUM(
            CASE
                WHEN transaction_type = 'EARNED'   THEN  credit_amount
                WHEN transaction_type = 'DEDUCTED' THEN -credit_amount
                ELSE 0
            END
        ), 0) AS total_wellness_credits
        FROM service_credit_transactions
        WHERE employee_id = ?
          AND credit_type_id = 3
    ");
    $stmtWellness->execute([$empId]);
    $totalWellnessCredits = (float) $stmtWellness->fetchColumn();

    // --- All transactions for this employee (newest first) ---
    $stmtTx = $pdo->prepare("
        SELECT
            sct.transaction_id,
            sct.credit_type_id,
            sct.activity_id,
            COALESCE(
                act.activity_name,
                CASE
                    WHEN sct.transaction_type = 'DEDUCTED' AND lr.request_number IS NOT NULL
                    THEN CONCAT('Leave deduction - ', lr.request_number)
                    WHEN sct.transaction_type = 'DEDUCTED'
                    THEN 'Leave deduction'
                    ELSE ''
                END
            ) AS activity_name,
            sct.activity_start_date,
            sct.activity_end_date,
            sct.credit_amount,
            sct.transaction_type,
            sct.created_at,
            COALESCE(sty.credit_type_name,
                CASE sct.credit_type_id
                    WHEN 1 THEN 'Local'
                    WHEN 2 THEN 'National'
                    WHEN 3 THEN 'Wellness'
                    ELSE 'Service Credit'
                END
            ) AS credit_type_name
        FROM service_credit_transactions sct
        LEFT JOIN activities act
            ON act.activity_id = sct.activity_id
        LEFT JOIN leave_requests lr
            ON lr.leave_request_id = sct.leave_request_id
        LEFT JOIN service_credit_types sty
            ON sty.credit_type_id = sct.credit_type_id
        WHERE sct.employee_id = ?
        ORDER BY sct.created_at DESC, sct.transaction_id DESC
    ");
    $stmtTx->execute([$empId]);
    $transactions = $stmtTx->fetchAll(PDO::FETCH_ASSOC);

    $pType = (string) (current_personnel_type() ?? '');
    $isNonTeaching = (
        strcasecmp(trim($pType), 'Non-Teaching') === 0 ||
        strcasecmp(trim($pType), 'Non Teaching') === 0
    );
    if ($isNonTeaching) {
        $totalNationalCredits = 0.0;
        $transactions = array_values(array_filter(
            $transactions,
            static fn(array $t): bool =>
                strcasecmp(trim((string) ($t['credit_type_name'] ?? '')), 'National') !== 0 &&
                (int) ($t['credit_type_id'] ?? 0) !== 2
        ));
    }

    send_user_sc_json(200, [
        'success' => true,
        'data' => [
            'user' => [
                'username'       => $_SESSION['username'],
                'role_name'      => display_role_name(),
                'personnel_type' => $pType,
            ],
            'total_local_credits'    => $totalLocalCredits,
            'total_national_credits' => $totalNationalCredits,
            'total_wellness_credits' => $totalWellnessCredits,
            'transactions'           => $transactions,
        ]
    ]);

} catch (Throwable $e) {
    error_log('PERSYS user service credits API error: ' . $e->getMessage());

    send_user_sc_json(500, [
        'success' => false,
        'message' => 'Unable to load service credits data.'
    ]);
}
