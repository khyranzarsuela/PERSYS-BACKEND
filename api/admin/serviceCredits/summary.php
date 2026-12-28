<?php

require_once dirname(__DIR__, 3) . '/database.php';
require_once dirname(__DIR__, 3) . '/session.php';
require_once dirname(__DIR__, 3) . '/JobManager.php';

header('Content-Type: application/json; charset=utf-8');

start_app_session();

/*
|--------------------------------------------------------------------------
| 1. AUTHENTICATION AND AUTHORIZATION
|--------------------------------------------------------------------------
*/

if (!is_logged_in()) {
    http_response_code(401);

    echo json_encode([
        'success' => false,
        'message' => 'Unauthorized. Please log in.'
    ]);

    exit;
}

// Only the admin view can access this endpoint.
require_view_json(VIEW_ADMIN);

/*
|--------------------------------------------------------------------------
| 2. REQUEST METHOD
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);

    echo json_encode([
        'success' => false,
        'message' => 'Method not allowed.'
    ]);

    exit;
}

/*
|--------------------------------------------------------------------------
| 3. GET DATABASE CONNECTION
|--------------------------------------------------------------------------
*/

try {

    $pdo = db();
    JobManager::ensureSchema($pdo);

    $includeArchived = isset($_GET['include_archived']) && (string) $_GET['include_archived'] === '1';

    $employeeId = (int) $_SESSION['employee_id'];


    /*
    |--------------------------------------------------------------------------
    | 4. GET LOCAL SERVICE CREDIT BALANCE
    |--------------------------------------------------------------------------
    */

    $localCreditsStatement = $pdo->prepare("
        SELECT COALESCE(
            SUM(
                CASE
                    WHEN transaction_type = 'EARNED'
                        THEN credit_amount
                    WHEN transaction_type = 'DEDUCTED'
                        THEN -credit_amount
                    ELSE 0
                END
            ), 0
        ) AS total_local_credits
        FROM service_credit_transactions
        WHERE employee_id = ?
          AND credit_type_id = 1
    ");

    $localCreditsStatement->execute([
        $employeeId
    ]);

    $localResult = $localCreditsStatement->fetch(PDO::FETCH_ASSOC);

    $totalLocalCredits = (float) $localResult['total_local_credits'];


    /*
    |--------------------------------------------------------------------------
    | 5. GET NATIONAL SERVICE CREDIT BALANCE
    |--------------------------------------------------------------------------
    */

    $nationalCreditsStatement = $pdo->prepare("
        SELECT COALESCE(
            SUM(
                CASE
                    WHEN transaction_type = 'EARNED'
                        THEN credit_amount
                    WHEN transaction_type = 'DEDUCTED'
                        THEN -credit_amount
                    ELSE 0
                END
            ), 0
        ) AS total_national_credits
        FROM service_credit_transactions
        WHERE employee_id = ?
          AND credit_type_id = 2
    ");

    $nationalCreditsStatement->execute([
        $employeeId
    ]);

    $nationalResult = $nationalCreditsStatement->fetch(PDO::FETCH_ASSOC);

    $totalNationalCredits = (float) $nationalResult['total_national_credits'];


    /*
    |--------------------------------------------------------------------------
    | 6. GET TOTAL SERVICE CREDIT UPLOAD RECORDS
    |--------------------------------------------------------------------------
    */

    $uploadServiceStatement = $pdo->query("
        SELECT COUNT(*) AS total_upload_records
        FROM service_credit_transactions
    ");

    $uploadService = $uploadServiceStatement->fetch(PDO::FETCH_ASSOC);


    /*
    |--------------------------------------------------------------------------
    | 7. GET SERVICE CREDIT UPLOAD HISTORY
    |--------------------------------------------------------------------------
    */

    $batchArchiveWhere = $includeArchived ? '' : 'WHERE COALESCE(b.is_archived, 0) = 0';

    $historyStatement = $pdo->query("
        SELECT
            b.upload_batch_id,
            b.file_name,
            b.uploaded_at,
            b.status,
            b.posted_at,
            COALESCE(b.is_archived, 0) AS is_archived,
            b.archived_at,

            CONCAT(
                e.first_name,
                ' ',
                e.last_name
            ) AS uploaded_by_name,

            COUNT(t.transaction_id) AS record_count

        FROM credit_upload_batches b

        INNER JOIN accounts a
            ON a.account_id = b.uploaded_by

        INNER JOIN employees e
            ON e.employee_id = a.employee_id

        LEFT JOIN service_credit_transactions t
            ON t.upload_batch_id = b.upload_batch_id

        {$batchArchiveWhere}

        GROUP BY
            b.upload_batch_id,
            b.file_name,
            b.uploaded_at,
            b.status,
            b.posted_at,
            b.is_archived,
            b.archived_at,
            e.first_name,
            e.last_name

        ORDER BY
            b.uploaded_at DESC,
            b.upload_batch_id DESC
    ");

    $uploadHistory = $historyStatement->fetchAll(PDO::FETCH_ASSOC);


    /*
    |--------------------------------------------------------------------------
    | 7B. GET EMPLOYEES LIST FOR MANUAL SERVICE CREDIT UPLOAD
    |--------------------------------------------------------------------------
    */

    $employeesStatement = $pdo->query("
        SELECT
            employee_id,
            employee_number,
            personnel_type,
            CONCAT(
                last_name,
                ', ',
                first_name,
                CASE
                    WHEN middle_name IS NOT NULL
                         AND middle_name <> ''
                    THEN CONCAT(' ', middle_name)
                    ELSE ''
                END
            ) AS employee_name,
            CONCAT(
                first_name,
                CASE
                    WHEN middle_name IS NOT NULL
                         AND middle_name <> ''
                    THEN CONCAT(' ', middle_name)
                    ELSE ''
                END,
                ' ',
                last_name
            ) AS display_name
        FROM employees
        ORDER BY last_name ASC, first_name ASC
    ");

    $employeesList = $employeesStatement->fetchAll(PDO::FETCH_ASSOC);


    /*
    |--------------------------------------------------------------------------
    | 7C. GET PERSONNEL SERVICE CREDITS RECORDS (ALL EMPLOYEES TRACKER)
    |--------------------------------------------------------------------------
    */

    $personnelRecordsStatement = $pdo->query("
        SELECT
            e.employee_id,
            e.employee_number,
            e.personnel_type,
            CONCAT(
                e.first_name,
                CASE
                    WHEN e.middle_name IS NOT NULL
                         AND e.middle_name <> ''
                    THEN CONCAT(' ', e.middle_name)
                    ELSE ''
                END,
                ' ',
                e.last_name
            ) AS employee_name,

            COALESCE(SUM(CASE
                WHEN t.transaction_type = 'EARNED'
                 AND (t.credit_type_id = 1 OR UPPER(TRIM(sct.credit_type_name)) = 'LOCAL')
                THEN t.credit_amount ELSE 0 END), 0) AS earned_local,

            COALESCE(SUM(CASE
                WHEN t.transaction_type = 'EARNED'
                 AND (t.credit_type_id = 2 OR UPPER(TRIM(sct.credit_type_name)) = 'NATIONAL')
                THEN t.credit_amount ELSE 0 END), 0) AS earned_national,

            COALESCE(SUM(CASE
                WHEN t.transaction_type = 'EARNED'
                 AND (t.credit_type_id = 3 OR UPPER(TRIM(sct.credit_type_name)) = 'WELLNESS')
                THEN t.credit_amount ELSE 0 END), 0) AS earned_wellness,

            COALESCE(SUM(CASE
                WHEN t.transaction_type = 'DEDUCTED'
                 AND (t.credit_type_id = 1 OR UPPER(TRIM(sct.credit_type_name)) = 'LOCAL')
                THEN t.credit_amount ELSE 0 END), 0) AS used_local,

            COALESCE(SUM(CASE
                WHEN t.transaction_type = 'DEDUCTED'
                 AND (t.credit_type_id = 2 OR UPPER(TRIM(sct.credit_type_name)) = 'NATIONAL')
                THEN t.credit_amount ELSE 0 END), 0) AS used_national,

            COALESCE(SUM(CASE
                WHEN t.transaction_type = 'DEDUCTED'
                 AND (t.credit_type_id = 3 OR UPPER(TRIM(sct.credit_type_name)) = 'WELLNESS')
                THEN t.credit_amount ELSE 0 END), 0) AS used_wellness

        FROM employees e
        LEFT JOIN service_credit_transactions t
            ON t.employee_id = e.employee_id
        LEFT JOIN service_credit_types sct
            ON sct.credit_type_id = t.credit_type_id
        GROUP BY
            e.employee_id,
            e.employee_number,
            e.personnel_type,
            e.first_name,
            e.middle_name,
            e.last_name
        ORDER BY
            e.last_name ASC,
            e.first_name ASC
    ");

    $rawPersonnelRecords = $personnelRecordsStatement->fetchAll(PDO::FETCH_ASSOC);
    $personnelRecords = [];

    foreach ($rawPersonnelRecords as $rec) {
        $earnedLocal    = (float) $rec['earned_local'];
        $earnedNational = (float) $rec['earned_national'];
        $earnedWellness = (float) $rec['earned_wellness'];

        $usedLocal      = (float) $rec['used_local'];
        $usedNational   = (float) $rec['used_national'];
        $usedWellness   = (float) $rec['used_wellness'];

        $rawRole = trim((string) ($rec['personnel_type'] ?? ''));
        $isNonTeachingRole = false;
        if (strcasecmp($rawRole, 'Teaching') === 0) {
            $roleLabel = 'Teaching';
        } elseif (strcasecmp($rawRole, 'Non-Teaching') === 0 || strcasecmp($rawRole, 'Non Teaching') === 0) {
            $roleLabel = 'Non-Teaching';
            $isNonTeachingRole = true;
        } else {
            $roleLabel = $rawRole !== '' ? $rawRole : '—';
        }

        // Rule: Non-Teaching personnel always have 0.00 National credits (no add, no deduction)
        if ($isNonTeachingRole) {
            $earnedNational = 0.0;
            $usedNational   = 0.0;
        }

        $personnelRecords[] = [
            'employee_id'      => (int) $rec['employee_id'],
            'employee_number'  => (string) $rec['employee_number'],
            'employee_name'    => trim((string) $rec['employee_name']),
            'role'             => $roleLabel,
            'balance_local'    => $earnedLocal - $usedLocal,
            'balance_national' => $earnedNational - $usedNational,
            'balance_wellness' => $earnedWellness - $usedWellness,
            'earned_local'     => $earnedLocal,
            'earned_national'  => $earnedNational,
            'earned_wellness'  => $earnedWellness,
            'used_local'       => $usedLocal,
            'used_national'    => $usedNational,
            'used_wellness'    => $usedWellness,
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | 7D. GET INDIVIDUAL SERVICE CREDIT UPLOAD TRANSACTIONS HISTORY
    |--------------------------------------------------------------------------
    */

    $txArchiveCondition = $includeArchived ? '' : 'AND COALESCE(t.is_archived, 0) = 0';

    $uploadTxStmt = $pdo->query("
        SELECT
            t.transaction_id,
            t.employee_id,
            t.credit_type_id,
            t.upload_batch_id,
            t.activity_id,
            COALESCE(act.activity_name, '') AS activity_name,
            t.activity_start_date,
            t.activity_end_date,
            t.credit_amount,
            t.created_at,
            COALESCE(t.is_archived, 0) AS is_archived,
            t.archived_at,
            b.file_name AS batch_file_name,
            b.uploaded_at AS batch_uploaded_at,
            b.status AS batch_status,
            b.posted_at AS batch_posted_at,
            emp.employee_number,
            emp.personnel_type,
            CONCAT(
                emp.first_name,
                CASE
                    WHEN emp.middle_name IS NOT NULL AND emp.middle_name <> ''
                    THEN CONCAT(' ', emp.middle_name)
                    ELSE ''
                END,
                ' ',
                emp.last_name
            ) AS employee_name,
            CONCAT(
                up_emp.first_name,
                CASE
                    WHEN up_emp.middle_name IS NOT NULL AND up_emp.middle_name <> ''
                    THEN CONCAT(' ', up_emp.middle_name)
                    ELSE ''
                END,
                ' ',
                up_emp.last_name
            ) AS uploaded_by_name,
            sct.credit_type_name
        FROM service_credit_transactions t
        INNER JOIN employees emp
            ON emp.employee_id = t.employee_id
        LEFT JOIN activities act
            ON act.activity_id = t.activity_id
        LEFT JOIN credit_upload_batches b
            ON b.upload_batch_id = t.upload_batch_id
        LEFT JOIN accounts up_acc
            ON up_acc.account_id = COALESCE(b.uploaded_by, t.created_by)
        LEFT JOIN employees up_emp
            ON up_emp.employee_id = up_acc.employee_id
        LEFT JOIN service_credit_types sct
            ON sct.credit_type_id = t.credit_type_id
        WHERE t.transaction_type = 'EARNED'
          {$txArchiveCondition}
        ORDER BY
            COALESCE(b.uploaded_at, t.created_at) DESC,
            t.transaction_id DESC
    ");

    $rawUploadTxRows = $uploadTxStmt->fetchAll(PDO::FETCH_ASSOC);
    $uploadTransactionsHistory = [];

    foreach ($rawUploadTxRows as $txRow) {
        $rawRole = trim((string) ($txRow['personnel_type'] ?? ''));
        if (strcasecmp($rawRole, 'Teaching') === 0 || strcasecmp($rawRole, 'T') === 0) {
            $roleFull = 'Teaching';
        } elseif (
            strcasecmp($rawRole, 'Non-Teaching') === 0 ||
            strcasecmp($rawRole, 'Non Teaching') === 0 ||
            strcasecmp($rawRole, 'NT') === 0
        ) {
            $roleFull = 'Non-Teaching';
        } else {
            $roleFull = $rawRole !== '' ? $rawRole : '—';
        }

        $rawCreditName = strtoupper(trim((string) ($txRow['credit_type_name'] ?? '')));
        $creditTypeId = (int) ($txRow['credit_type_id'] ?? 0);
        if ($rawCreditName === 'LOCAL' || $creditTypeId === 1) {
            $creditTypeFull = 'Local';
        } elseif ($rawCreditName === 'NATIONAL' || $creditTypeId === 2) {
            $creditTypeFull = 'National';
        } elseif ($rawCreditName === 'WELLNESS' || $creditTypeId === 3) {
            $creditTypeFull = 'Wellness';
        } elseif ($rawCreditName !== '') {
            $creditTypeFull = ucfirst(strtolower($rawCreditName));
        } else {
            $creditTypeFull = '—';
        }

        $rawBatchFile = trim((string) ($txRow['batch_file_name'] ?? ''));
        $isManual = ($rawBatchFile === '' || strcasecmp($rawBatchFile, 'Manual Upload') === 0);
        $uploadTypeLabel = $isManual ? 'Manual Upload' : 'Excel Upload';
        $displayFileName = $isManual ? 'N/A' : $rawBatchFile;

        $uploadedAtRaw = trim((string) ($txRow['batch_uploaded_at'] ?? ''));
        if ($uploadedAtRaw === '') {
            $uploadedAtRaw = trim((string) ($txRow['created_at'] ?? ''));
        }

        $uploadTransactionsHistory[] = [
            'transaction_id'      => (int) $txRow['transaction_id'],
            'upload_batch_id'     => (int) ($txRow['upload_batch_id'] ?? 0),
            'employee_id'         => (int) $txRow['employee_id'],
            'employee_number'     => (string) ($txRow['employee_number'] ?? ''),
            'employee_name'       => trim((string) ($txRow['employee_name'] ?? '')),
            'role'                => $roleFull,
            'credit_type'         => $creditTypeFull,
            'credit_amount'       => (float) ($txRow['credit_amount'] ?? 0),
            'activity_name'       => trim((string) ($txRow['activity_name'] ?? '')),
            'activity_start_date' => trim((string) ($txRow['activity_start_date'] ?? '')),
            'activity_end_date'   => trim((string) ($txRow['activity_end_date'] ?? '')),
            'uploaded_at'         => $uploadedAtRaw,
            'uploaded_by_name'    => trim((string) ($txRow['uploaded_by_name'] ?? '')) ?: 'Admin',
            'upload_type'         => $uploadTypeLabel,
            'file_name'           => $displayFileName,
            'is_archived'         => (int) ($txRow['is_archived'] ?? 0),
            'archived_at'         => $txRow['archived_at'] ?? null,
        ];
    }


    /*
    |--------------------------------------------------------------------------
    | 8. RETURN JSON RESPONSE
    |--------------------------------------------------------------------------
    */

    echo json_encode([
        'success' => true,
        'data' => [
            'admin' => [
                'username'  => $_SESSION['username'],
                'role_name' => display_role_name(),
            ],
            'total_local_credits' => $totalLocalCredits,
            'total_national_credits' => $totalNationalCredits,
            'total_upload_records' => (int) $uploadService['total_upload_records'],
            'total_uploaded_files' => count($uploadHistory),
            'upload_history' => $uploadHistory,
            'upload_transactions_history' => $uploadTransactionsHistory,
            'employees' => $employeesList,
            'personnel_records' => $personnelRecords
        ]
    ]);

} catch (Throwable $e) {

    error_log('Service Credits Summary API Error: ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'An error occurred while retrieving service credit information.'
    ]);

}

?>