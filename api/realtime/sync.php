<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/ProfileEditRequestStore.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

function send_realtime_json(int $status, array $payload): never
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
    send_realtime_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    // Validates session AND checks accounts.is_active = 1 in MySQL.
    // If an admin deactivated the account, validate_account_session() destroys the session
    // and we immediately return 401 so the client can sign out gracefully.
    if (!is_logged_in()) {
        send_realtime_json(401, [
            'success' => false,
            'code'    => 'SESSION_INVALID',
            'message' => 'Your session has ended or your account has been deactivated.'
        ]);
    }

    $accountId     = (int) ($_SESSION['account_id'] ?? 0);
    $employeeId    = (int) ($_SESSION['employee_id'] ?? 0);
    $roleId        = (int) ($_SESSION['role_id'] ?? 0);
    $activeView    = (string) ($_SESSION['active_view'] ?? VIEW_USER);
    $isAdminRole   = ($roleId === ADMIN_ROLE_ID);
    $isAdminView   = ($isAdminRole && $activeView === VIEW_ADMIN);
    $isPrincipal   = function_exists('is_principal_user') ? is_principal_user() : false;
    $personnelType = (string) (current_personnel_type() ?? '');
    $isNonTeaching = (
        strcasecmp(trim($personnelType), 'Non-Teaching') === 0 ||
        strcasecmp(trim($personnelType), 'Non Teaching') === 0
    );

    // Release PHP session file lock immediately so concurrent requests never stall on XAMPP/Apache
    session_write_close();

    $pdo = db();

    // ------------------------------------------------------------------
    // 1. PROFILE FINGERPRINT (logged-in employee + account + avatar)
    // ------------------------------------------------------------------
    $stmtProf = $pdo->prepare("
        SELECT
            e.employee_id,
            e.employee_number,
            e.last_name,
            e.first_name,
            e.middle_name,
            e.plantilla_item_number,
            p.position_name AS position,
            e.salary_grade,
            e.step_increment,
            e.date_original_appointment,
            e.date_last_promotion,
            e.deped_email,
            e.personnel_type,
            a.username,
            a.role_id,
            a.is_active
        FROM employees e
        LEFT JOIN positions p ON p.position_id = e.position_id
        INNER JOIN accounts a ON a.employee_id = e.employee_id
        WHERE e.employee_id = ? AND a.account_id = ?
        LIMIT 1
    ");
    $stmtProf->execute([$employeeId, $accountId]);
    $profRow = $stmtProf->fetch(PDO::FETCH_ASSOC) ?: [];

    $employeeNumber = trim((string) ($profRow['employee_number'] ?? ''));
    $mediaMeta = function_exists('get_account_media_meta')
        ? get_account_media_meta($pdo, $accountId)
        : [];
    $profileToken = sha1(json_encode([$profRow, $mediaMeta]) ?: '');

    // ------------------------------------------------------------------
    // 2. SERVICE CREDITS FINGERPRINT + USER BALANCES
    // ------------------------------------------------------------------
    $stmtMySc = $pdo->prepare("
        SELECT
            COUNT(*) AS cnt,
            COALESCE(MAX(transaction_id), 0) AS max_id,
            COALESCE(SUM(CASE WHEN credit_type_id = 1 AND transaction_type = 'EARNED'   THEN credit_amount ELSE 0 END), 0)
              - COALESCE(SUM(CASE WHEN credit_type_id = 1 AND transaction_type = 'DEDUCTED' THEN credit_amount ELSE 0 END), 0) AS local_bal,
            COALESCE(SUM(CASE WHEN credit_type_id = 2 AND transaction_type = 'EARNED'   THEN credit_amount ELSE 0 END), 0)
              - COALESCE(SUM(CASE WHEN credit_type_id = 2 AND transaction_type = 'DEDUCTED' THEN credit_amount ELSE 0 END), 0) AS national_bal,
            COALESCE(SUM(CASE WHEN credit_type_id = 3 AND transaction_type = 'EARNED'   THEN credit_amount ELSE 0 END), 0)
              - COALESCE(SUM(CASE WHEN credit_type_id = 3 AND transaction_type = 'DEDUCTED' THEN credit_amount ELSE 0 END), 0) AS wellness_bal,
            COALESCE(SUM(credit_amount), 0) AS total_vol
        FROM service_credit_transactions
        WHERE employee_id = ?
    ");
    $stmtMySc->execute([$employeeId]);
    $mySc = $stmtMySc->fetch(PDO::FETCH_ASSOC) ?: [];

    $myBalances = [
        'local'    => round((float) ($mySc['local_bal'] ?? 0), 2),
        'national' => $isNonTeaching ? 0.0 : round((float) ($mySc['national_bal'] ?? 0), 2),
        'wellness' => round((float) ($mySc['wellness_bal'] ?? 0), 2),
    ];

    if ($isAdminView && !$isPrincipal) {
        try {
            $gSc = $pdo->query("
                SELECT
                    COUNT(*) AS cnt,
                    COALESCE(MAX(transaction_id), 0) AS max_id,
                    COALESCE(SUM(credit_amount), 0) AS total_vol,
                    COALESCE(SUM(COALESCE(is_archived, 0)), 0) AS arch_cnt
                FROM service_credit_transactions
            ")->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            $gSc = $pdo->query("
                SELECT
                    COUNT(*) AS cnt,
                    COALESCE(MAX(transaction_id), 0) AS max_id,
                    COALESCE(SUM(credit_amount), 0) AS total_vol,
                    0 AS arch_cnt
                FROM service_credit_transactions
            ")->fetch(PDO::FETCH_ASSOC) ?: [];
        }
        $serviceCreditsToken = sha1(implode('|', [
            'admin',
            $gSc['cnt'] ?? 0,
            $gSc['max_id'] ?? 0,
            round((float) ($gSc['total_vol'] ?? 0), 2),
            $gSc['arch_cnt'] ?? 0
        ]));
    } else {
        $serviceCreditsToken = sha1(implode('|', [
            'user',
            $employeeId,
            $mySc['cnt'] ?? 0,
            $mySc['max_id'] ?? 0,
            $myBalances['local'],
            $myBalances['national'],
            $myBalances['wellness'],
            round((float) ($mySc['total_vol'] ?? 0), 2)
        ]));
    }

    // ------------------------------------------------------------------
    // 3. LEAVE REQUESTS FINGERPRINT + SUMMARY COUNTS
    // ------------------------------------------------------------------
    $leaveSummary = [];
    if ($isAdminView && !$isPrincipal) {
        try {
            $gLr = $pdo->query("
                SELECT
                    COUNT(*) AS cnt,
                    COALESCE(MAX(leave_request_id), 0) AS max_id,
                    COALESCE(SUM(CASE WHEN status = 'Pending'  AND COALESCE(is_archived, 0) = 0 THEN 1 ELSE 0 END), 0) AS pending_cnt,
                    COALESCE(SUM(CASE WHEN status = 'Approved' AND COALESCE(is_archived, 0) = 0 THEN 1 ELSE 0 END), 0) AS approved_cnt,
                    COALESCE(SUM(CASE WHEN status = 'Rejected' AND COALESCE(is_archived, 0) = 0 THEN 1 ELSE 0 END), 0) AS rejected_cnt,
                    COALESCE(SUM(COALESCE(is_archived, 0)), 0) AS arch_cnt,
                    COALESCE(MAX(reviewed_at), '') AS max_rev,
                    COALESCE(BIT_XOR(CRC32(CONCAT_WS('|', leave_request_id, status, COALESCE(reviewed_at, ''), COALESCE(is_archived, 0)))), 0) AS row_xor
                FROM leave_requests
            ")->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            $gLr = $pdo->query("
                SELECT
                    COUNT(*) AS cnt,
                    COALESCE(MAX(leave_request_id), 0) AS max_id,
                    COALESCE(SUM(CASE WHEN status = 'Pending'  THEN 1 ELSE 0 END), 0) AS pending_cnt,
                    COALESCE(SUM(CASE WHEN status = 'Approved' THEN 1 ELSE 0 END), 0) AS approved_cnt,
                    COALESCE(SUM(CASE WHEN status = 'Rejected' THEN 1 ELSE 0 END), 0) AS rejected_cnt,
                    0 AS arch_cnt,
                    COALESCE(MAX(reviewed_at), '') AS max_rev,
                    COALESCE(BIT_XOR(CRC32(CONCAT_WS('|', leave_request_id, status, COALESCE(reviewed_at, '')))), 0) AS row_xor
                FROM leave_requests
            ")->fetch(PDO::FETCH_ASSOC) ?: [];
        }

        $latestPending = $pdo->query("
            SELECT lr.request_number, CONCAT_WS(' ', e.first_name, e.last_name) AS emp_name
            FROM leave_requests lr
            INNER JOIN employees e ON e.employee_id = lr.employee_id
            WHERE lr.status = 'Pending'
            ORDER BY lr.leave_request_id DESC
            LIMIT 1
        ")->fetch(PDO::FETCH_ASSOC) ?: null;

        $leaveSummary = [
            'pending'        => (int) ($gLr['pending_cnt'] ?? 0),
            'approved'       => (int) ($gLr['approved_cnt'] ?? 0),
            'rejected'       => (int) ($gLr['rejected_cnt'] ?? 0),
            'latest_pending' => $latestPending ? [
                'request_number' => (string) ($latestPending['request_number'] ?? ''),
                'employee_name'  => trim((string) ($latestPending['emp_name'] ?? ''))
            ] : null
        ];

        $leaveRequestsToken = sha1(implode('|', [
            'admin',
            $gLr['cnt'] ?? 0,
            $gLr['max_id'] ?? 0,
            $gLr['pending_cnt'] ?? 0,
            $gLr['approved_cnt'] ?? 0,
            $gLr['rejected_cnt'] ?? 0,
            $gLr['arch_cnt'] ?? 0,
            $gLr['max_rev'] ?? '',
            $gLr['row_xor'] ?? 0
        ]));
    } else {
        $stmtMyLr = $pdo->prepare("
            SELECT
                COUNT(*) AS cnt,
                COALESCE(MAX(leave_request_id), 0) AS max_id,
                COALESCE(SUM(CASE WHEN status = 'Pending'  THEN 1 ELSE 0 END), 0) AS pending_cnt,
                COALESCE(SUM(CASE WHEN status = 'Approved' THEN 1 ELSE 0 END), 0) AS approved_cnt,
                COALESCE(SUM(CASE WHEN status = 'Rejected' THEN 1 ELSE 0 END), 0) AS rejected_cnt,
                COALESCE(MAX(reviewed_at), '') AS max_rev,
                COALESCE(BIT_XOR(CRC32(CONCAT_WS('|', leave_request_id, status, COALESCE(reviewed_at, '')))), 0) AS row_xor
            FROM leave_requests
            WHERE employee_id = ?
        ");
        $stmtMyLr->execute([$employeeId]);
        $myLr = $stmtMyLr->fetch(PDO::FETCH_ASSOC) ?: [];

        $stmtLatestRev = $pdo->prepare("
            SELECT request_number, status
            FROM leave_requests
            WHERE employee_id = ? AND status IN ('Approved', 'Rejected')
            ORDER BY COALESCE(reviewed_at, date_filed) DESC, leave_request_id DESC
            LIMIT 1
        ");
        $stmtLatestRev->execute([$employeeId]);
        $latestRev = $stmtLatestRev->fetch(PDO::FETCH_ASSOC) ?: null;

        $leaveSummary = [
            'pending'         => (int) ($myLr['pending_cnt'] ?? 0),
            'approved'        => (int) ($myLr['approved_cnt'] ?? 0),
            'rejected'        => (int) ($myLr['rejected_cnt'] ?? 0),
            'latest_reviewed' => $latestRev ? [
                'request_number' => (string) ($latestRev['request_number'] ?? ''),
                'status'         => (string) ($latestRev['status'] ?? '')
            ] : null
        ];

        $leaveRequestsToken = sha1(implode('|', [
            'user',
            $employeeId,
            $myLr['cnt'] ?? 0,
            $myLr['max_id'] ?? 0,
            $myLr['pending_cnt'] ?? 0,
            $myLr['approved_cnt'] ?? 0,
            $myLr['rejected_cnt'] ?? 0,
            $myLr['max_rev'] ?? '',
            $myLr['row_xor'] ?? 0
        ]));
    }

    // ------------------------------------------------------------------
    // 4. PROFILE EDIT REQUESTS FINGERPRINT (ProfileEditRequestStore JSON)
    // ------------------------------------------------------------------
    $editReqToken   = 'empty';
    $editReqSummary = ['pending' => 0, 'resolved' => 0, 'declined' => 0, 'latest' => null];
    try {
        $store = new ProfileEditRequestStore();
        if ($isAdminView && !$isPrincipal) {
            $allEdit = $store->listAllForAdmin(null, null);
            $reqs    = is_array($allEdit['requests'] ?? null) ? $allEdit['requests'] : [];
            $sig     = [];
            $resCnt  = 0;
            $decCnt  = 0;
            $latestPendingEdit = null;
            foreach ($reqs as $r) {
                $st = strtoupper((string) ($r['status'] ?? 'PENDING'));
                if ($st === 'RESOLVED') $resCnt++;
                elseif ($st === 'DECLINED') $decCnt++;
                elseif ($st === 'PENDING' && $latestPendingEdit === null) {
                    $latestPendingEdit = [
                        'request_id'    => (string) ($r['request_id'] ?? ''),
                        'employee_name' => (string) ($r['employee_name'] ?? ''),
                        'category'      => (string) ($r['category'] ?? '')
                    ];
                }
                $sig[] = ($r['request_id'] ?? '') . ':' . $st . ':' . ($r['resolved_at'] ?? '') . ':' . ($r['admin_note'] ?? '');
            }
            $editReqToken = sha1('admin|' . implode(';', $sig));
            $editReqSummary = [
                'pending'  => (int) ($allEdit['pending_count'] ?? 0),
                'resolved' => $resCnt,
                'declined' => $decCnt,
                'latest'   => $latestPendingEdit
            ];
        } elseif ($employeeNumber !== '') {
            $myEdits = $store->listByEmployeeNumber($employeeNumber);
            $sig     = [];
            $pCnt    = 0;
            $rCnt    = 0;
            $dCnt    = 0;
            $latestDecided = null;
            foreach ($myEdits as $r) {
                $st = strtoupper((string) ($r['status'] ?? 'PENDING'));
                if ($st === 'PENDING') $pCnt++;
                elseif ($st === 'RESOLVED') $rCnt++;
                elseif ($st === 'DECLINED') $dCnt++;
                if (($st === 'RESOLVED' || $st === 'DECLINED') && $latestDecided === null) {
                    $latestDecided = [
                        'request_id' => (string) ($r['request_id'] ?? ''),
                        'status'     => $st,
                        'category'   => (string) ($r['category'] ?? '')
                    ];
                }
                $sig[] = ($r['request_id'] ?? '') . ':' . $st . ':' . ($r['resolved_at'] ?? '') . ':' . ($r['admin_note'] ?? '');
            }
            $editReqToken = sha1('user|' . $employeeNumber . '|' . implode(';', $sig));
            $editReqSummary = [
                'pending'  => $pCnt,
                'resolved' => $rCnt,
                'declined' => $dCnt,
                'latest'   => $latestDecided
            ];
        }
    } catch (Throwable $e) {
        $editReqToken = 'err';
    }

    // ------------------------------------------------------------------
    // 5. EMPLOYEES & ACCOUNTS FINGERPRINT (Admin view only)
    // ------------------------------------------------------------------
    $employeesToken = 'na';
    if ($isAdminView && !$isPrincipal) {
        $empAgg = $pdo->query("
            SELECT
                COUNT(*) AS emp_cnt,
                COALESCE(BIT_XOR(CRC32(CONCAT_WS('|',
                    e.employee_id,
                    COALESCE(e.employee_number, ''),
                    COALESCE(e.last_name, ''),
                    COALESCE(e.first_name, ''),
                    COALESCE(e.middle_name, ''),
                    COALESCE(e.plantilla_item_number, ''),
                    COALESCE(p.position_name, ''),
                    COALESCE(e.salary_grade, ''),
                    COALESCE(e.step_increment, ''),
                    COALESCE(e.date_original_appointment, ''),
                    COALESCE(e.date_last_promotion, ''),
                    COALESCE(e.deped_email, ''),
                    COALESCE(e.personnel_type, ''),
                    COALESCE(a.account_id, 0),
                    COALESCE(a.username, ''),
                    COALESCE(a.role_id, 0),
                    COALESCE(a.is_active, -1)
                ))), 0) AS row_xor
            FROM employees e
            LEFT JOIN positions p ON p.position_id = e.position_id
            LEFT JOIN accounts a ON a.employee_id = e.employee_id
        ")->fetch(PDO::FETCH_ASSOC) ?: [];

        $employeesToken = sha1(implode('|', [
            $empAgg['emp_cnt'] ?? 0,
            $empAgg['row_xor'] ?? 0
        ]));
    }

    // ------------------------------------------------------------------
    // 6. HOLIDAYS FINGERPRINT
    // ------------------------------------------------------------------
    $holidaysToken = 'none';
    try {
        $holAgg = $pdo->query("
            SELECT
                COUNT(*) AS cnt,
                COALESCE(MAX(id), 0) AS max_id,
                COALESCE(MAX(updated_at), '') AS max_upd
            FROM holidays
        ")->fetch(PDO::FETCH_ASSOC) ?: [];
        $holidaysToken = sha1(implode('|', [
            $holAgg['cnt'] ?? 0,
            $holAgg['max_id'] ?? 0,
            $holAgg['max_upd'] ?? ''
        ]));
    } catch (Throwable $e) {
        $holidaysToken = 'none';
    }

    // ------------------------------------------------------------------
    // 7. SYSTEM JOBS FINGERPRINT (Admin view only)
    // ------------------------------------------------------------------
    $jobsToken = 'na';
    if ($isAdminView && !$isPrincipal) {
        try {
            $jl = $pdo->query("SELECT COUNT(*) AS cnt, COALESCE(MAX(id), 0) AS max_id FROM job_logs")->fetch(PDO::FETCH_ASSOC) ?: [];
            $js = $pdo->query("SELECT COUNT(*) AS cnt, COALESCE(MAX(updated_at), '') AS max_upd FROM system_job_settings")->fetch(PDO::FETCH_ASSOC) ?: [];
            $jobsToken = sha1(implode('|', [
                $jl['cnt'] ?? 0,
                $jl['max_id'] ?? 0,
                $js['cnt'] ?? 0,
                $js['max_upd'] ?? ''
            ]));
        } catch (Throwable $e) {
            $jobsToken = 'none';
        }
    }

    send_realtime_json(200, [
        'success' => true,
        'data'    => [
            'view'        => $isAdminView ? ($isPrincipal ? 'principal' : 'admin') : 'user',
            'server_time' => gmdate('Y-m-d\TH:i:s\Z'),
            'tokens'      => [
                'service_credits'       => $serviceCreditsToken,
                'leave_requests'        => $leaveRequestsToken,
                'profile_edit_requests' => $editReqToken,
                'profile'               => $profileToken,
                'employees'             => $employeesToken,
                'holidays'              => $holidaysToken,
                'jobs'                  => $jobsToken,
            ],
            'summary'     => [
                'balances'              => $myBalances,
                'leave_requests'        => $leaveSummary,
                'profile_edit_requests' => $editReqSummary,
            ]
        ]
    ]);
} catch (Throwable $e) {
    error_log('PERSYS realtime sync error: ' . $e->getMessage());
    send_realtime_json(500, [
        'success' => false,
        'message' => 'Unable to check real-time sync state.'
    ]);
}
