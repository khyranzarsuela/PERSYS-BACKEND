<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/HolidayService.php';
require_once dirname(__DIR__, 2) . '/DateValidator.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_request_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

start_app_session();

// ── Auth guard ──────────────────────────────────────────────
if (!is_logged_in()) {
    send_request_json(401, [
        'success' => false,
        'message' => 'Please log in to continue.'
    ]);
}

// Only the user view (regular users, or an admin switched to user view).
require_view_json(VIEW_USER);

$empId = (int) $_SESSION['employee_id'];

try {
    $pdo = db();

    // Read logged-in employee's sex from `employees` table (never asked on the leave form)
    $empSexStmt = $pdo->prepare("SELECT sex FROM employees WHERE employee_id = ? LIMIT 1");
    $empSexStmt->execute([$empId]);
    $empSex = trim((string) ($empSexStmt->fetchColumn() ?: ''));

    $isLeaveAllowedForSex = static function (string $leaveName, string $sex): bool {
        $normName = strtolower(trim($leaveName));
        $normSex  = strtolower(trim($sex));
        if ($normSex === '') {
            return true;
        }
        $isFemaleOnly =
            str_contains($normName, 'maternity') ||
            str_contains($normName, 'benefits for women') ||
            str_contains($normName, 'vawc');
        $isMaleOnly = str_contains($normName, 'paternity');

        if ($isFemaleOnly && $normSex !== 'female') {
            return false;
        }
        if ($isMaleOnly && $normSex !== 'male') {
            return false;
        }
        return true;
    };

    try {
        $colStmt = $pdo->query("SHOW COLUMNS FROM `leave_requests` LIKE 'disapproval_notes'");
        if (!$colStmt || $colStmt->fetch() === false) {
            $pdo->exec("ALTER TABLE `leave_requests` ADD COLUMN `disapproval_notes` TEXT NULL DEFAULT NULL AFTER `status`");
        }
        $startColStmt = $pdo->query("SHOW COLUMNS FROM `leave_requests` LIKE 'start_datetime'");
        $startCol = $startColStmt ? $startColStmt->fetch(PDO::FETCH_ASSOC) : null;
        if (is_array($startCol) && strtoupper((string) ($startCol['Null'] ?? '')) === 'NO') {
            $pdo->exec("
                ALTER TABLE `leave_requests`
                    MODIFY COLUMN `start_datetime` DATETIME NULL DEFAULT NULL,
                    MODIFY COLUMN `end_datetime` DATETIME NULL DEFAULT NULL
            ");
        }

        // Ensure `chk_leave_days` allows 0.00 (for Maternity/Paternity TBD requests)
        $createRow = $pdo->query("SHOW CREATE TABLE `leave_requests`")->fetch(PDO::FETCH_ASSOC);
        $createSql = (string) ($createRow['Create Table'] ?? '');
        if ($createSql !== '' && preg_match('/CONSTRAINT\s+`?chk_leave_days`?\s+CHECK\s*\([^)]*>\s*0\s*\)/i', $createSql)) {
            try {
                $pdo->exec("ALTER TABLE `leave_requests` DROP CONSTRAINT `chk_leave_days`");
            } catch (Throwable $ignoreDrop1) {
                try {
                    $pdo->exec("ALTER TABLE `leave_requests` DROP CHECK `chk_leave_days`");
                } catch (Throwable $ignoreDrop2) {
                }
            }
            try {
                $pdo->exec("ALTER TABLE `leave_requests` ADD CONSTRAINT `chk_leave_days` CHECK (`total_leave_days` >= 0)");
            } catch (Throwable $ignoreAdd) {
            }
        }
        if ($createSql !== '' && preg_match('/CONSTRAINT\s+`?chk_leave_dates`?\s+CHECK\s*\(\s*`?end_datetime`?\s*>=\s*`?start_datetime`?\s*\)/i', $createSql)) {
            try {
                $pdo->exec("ALTER TABLE `leave_requests` DROP CONSTRAINT `chk_leave_dates`");
            } catch (Throwable $ignoreDrop3) {
                try {
                    $pdo->exec("ALTER TABLE `leave_requests` DROP CHECK `chk_leave_dates`");
                } catch (Throwable $ignoreDrop4) {
                }
            }
            try {
                $pdo->exec("
                    ALTER TABLE `leave_requests`
                    ADD CONSTRAINT `chk_leave_dates` CHECK (
                        `start_datetime` IS NULL
                        OR `end_datetime` IS NULL
                        OR `end_datetime` >= `start_datetime`
                    )
                ");
            } catch (Throwable $ignoreAdd2) {
            }
        }
    } catch (Throwable $schemaErr) {
        error_log('PERSYS leave_requests auto-schema check warning: ' . $schemaErr->getMessage());
    }

    // ── GET — fetch leave types + all requests for this employee ──
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {

        // Active leave types for the form dropdown (filtered automatically by employee's sex)
        $stmtLT = $pdo->prepare(
            "SELECT leave_type_id, leave_type_name
             FROM leave_types
             WHERE is_active = 1
             ORDER BY leave_type_id ASC"
        );
        $stmtLT->execute();
        $leaveTypes = array_values(array_filter(
            $stmtLT->fetchAll(PDO::FETCH_ASSOC),
            static fn(array $lt): bool => $isLeaveAllowedForSex((string) ($lt['leave_type_name'] ?? ''), $empSex)
        ));

        // All leave requests for this employee
        $stmtReqs = $pdo->prepare(
            "SELECT
                lr.leave_request_id,
                lr.request_number,
                lr.date_filed,
                lr.start_datetime,
                lr.end_datetime,
                lr.total_leave_days,
                lr.status,
                lr.disapproval_notes,
                lr.credit_type_id,
                lt.leave_type_name
             FROM leave_requests lr
             INNER JOIN leave_types lt
                 ON lt.leave_type_id = lr.leave_type_id
             WHERE lr.employee_id = ?
             ORDER BY lr.created_at DESC"
        );
        $stmtReqs->execute([$empId]);
        $requests = $stmtReqs->fetchAll(PDO::FETCH_ASSOC);

        send_request_json(200, [
            'success' => true,
            'data'    => [
                'user' => [
                    'username'  => $_SESSION['username'],
                    'role_name' => display_role_name(),
                ],
                'leave_types' => $leaveTypes,
                'requests'    => $requests,
            ]
        ]);
    }

    // ── POST — submit a new leave request ──────────────────────
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        $input = json_decode(file_get_contents('php://input'), true);

        // Fall back to form-encoded body if JSON is not provided
        if (!is_array($input)) {
            $input = $_POST;
        }

        $leaveTypeId   = isset($input['leave_type_id'])
            ? filter_var($input['leave_type_id'], FILTER_VALIDATE_INT)
            : false;
        $startDate     = trim((string) ($input['start_date']       ?? ''));
        $endDate       = trim((string) ($input['end_date']         ?? ''));
        $reasonDetails = trim((string) ($input['reason_details']   ?? ''));

        if (!$leaveTypeId) {
            send_request_json(422, [
                'success' => false,
                'message' => 'Please select a leave type.'
            ]);
        }

        // Validate that the chosen leave type is active and fetch its name first
        $stmtCheck = $pdo->prepare(
            "SELECT leave_type_name FROM leave_types
             WHERE leave_type_id = ? AND is_active = 1"
        );
        $stmtCheck->execute([$leaveTypeId]);
        $leaveTypeName = $stmtCheck->fetchColumn();

        if ($leaveTypeName === false) {
            send_request_json(422, [
                'success' => false,
                'message' => 'The selected leave type is not available.'
            ]);
        }

        if (!$isLeaveAllowedForSex((string) $leaveTypeName, $empSex)) {
            send_request_json(422, [
                'success' => false,
                'message' => sprintf('%s is not applicable to your employee record.', (string) $leaveTypeName)
            ]);
        }

        $leaveTypeLow     = strtolower(trim((string) $leaveTypeName));
        $isMaternityLeave = str_contains($leaveTypeLow, 'maternity');
        $isPaternityLeave = str_contains($leaveTypeLow, 'paternity');

        $startDatetimeVal = null;
        $endDatetimeVal   = null;
        $totalDays        = 0.0;
        $excludedHolidays = [];

        if ($isMaternityLeave) {
            // Maternity Leave rule: Start Date is required; End Date auto-defaults to +104 days
            // (105 inclusive calendar days) and may be edited up to a maximum of 105 calendar days.
            // Counts ALL calendar days (working days, weekends, and holidays).
            if ($startDate === '') {
                send_request_json(422, [
                    'success' => false,
                    'message' => 'Start date is required for Maternity Leave.'
                ]);
            }

            $startCheck = DateValidator::validate($startDate, DateValidator::RULE_LEAVE, [
                'required' => true,
                'label'    => 'Start Date',
            ]);
            if (!$startCheck['valid']) {
                send_request_json(422, [
                    'success' => false,
                    'message' => $startCheck['error']
                ]);
            }
            $startYmd = $startCheck['value'];

            $tz      = new DateTimeZone(DateValidator::TIMEZONE);
            $startDt = new DateTimeImmutable($startYmd . ' 00:00:00', $tz);

            if ($endDate === '') {
                $endDt  = $startDt->modify('+104 days');
                $endYmd = $endDt->format('Y-m-d');
            } else {
                $endCheck = DateValidator::validate($endDate, DateValidator::RULE_LEAVE, [
                    'required' => true,
                    'label'    => 'End Date',
                ]);
                if (!$endCheck['valid']) {
                    send_request_json(422, [
                        'success' => false,
                        'message' => $endCheck['error']
                    ]);
                }
                $endYmd = $endCheck['value'];
                if ($endYmd < $startYmd) {
                    send_request_json(422, [
                        'success' => false,
                        'message' => 'End date cannot be earlier than start date.'
                    ]);
                }
                $endDt = new DateTimeImmutable($endYmd . ' 00:00:00', $tz);
            }

            $calendarDays = (int) $startDt->diff($endDt)->days + 1;
            if ($calendarDays > 105) {
                send_request_json(422, [
                    'success' => false,
                    'message' => sprintf(
                        'Maternity Leave cannot exceed 105 calendar days. You selected %d calendar days.',
                        $calendarDays
                    )
                ]);
            }

            $startDatetimeVal = $startYmd . ' 08:00:00';
            $endDatetimeVal   = $endYmd . ' 17:00:00';
            $totalDays        = (float) $calendarDays;
            $excludedHolidays = [];
        } elseif ($isPaternityLeave) {
            // Paternity Leave rule: Start Date is required; End Date auto-defaults to 7 working days
            // (excluding weekends & holidays) and remains editable up to a maximum of 7 working days.
            if ($startDate === '') {
                send_request_json(422, [
                    'success' => false,
                    'message' => 'Start date is required for Paternity Leave.'
                ]);
            }

            $startCheck = DateValidator::validate($startDate, DateValidator::RULE_LEAVE, [
                'required' => true,
                'label'    => 'Start Date',
            ]);
            if (!$startCheck['valid']) {
                send_request_json(422, [
                    'success' => false,
                    'message' => $startCheck['error']
                ]);
            }
            $startYmd = $startCheck['value'];

            $holidayService = new HolidayService($pdo);
            if ($endDate !== '') {
                $endCheck = DateValidator::validateRange($startYmd, $endDate, DateValidator::RULE_LEAVE, [
                    'start_required' => true,
                    'end_required'   => true,
                    'start_label'    => 'Start Date',
                    'end_label'      => 'End Date',
                ]);
                if (!$endCheck['valid']) {
                    send_request_json(422, [
                        'success' => false,
                        'message' => $endCheck['error']
                    ]);
                }
                $effectiveEnd = $endCheck['end'];
            } else {
                $effectiveEnd = $holidayService->findEndDateForWorkingDays($startYmd, 7);
            }

            try {
                $leaveCalc = $holidayService->calculateLeaveDays($startYmd, $effectiveEnd);
            } catch (InvalidArgumentException $e) {
                send_request_json(422, [
                    'success' => false,
                    'message' => $e->getMessage()
                ]);
            }

            $netWorkingDays = (int) $leaveCalc['net_working_days'];
            if ($netWorkingDays <= 0) {
                send_request_json(422, [
                    'success' => false,
                    'message' => HolidayService::buildZeroWorkingDaysMessage($leaveCalc),
                    'data'    => $leaveCalc
                ]);
            }

            if ($netWorkingDays > 7) {
                send_request_json(422, [
                    'success' => false,
                    'message' => sprintf(
                        'Paternity Leave cannot exceed 7 working days (weekends and holidays excluded). You selected %d working day(s).',
                        $netWorkingDays
                    ),
                    'data'    => $leaveCalc
                ]);
            }

            $startDatetimeVal = $leaveCalc['start_date'] . ' 08:00:00';
            $endDatetimeVal   = $leaveCalc['end_date']   . ' 17:00:00';
            $totalDays        = (float) $netWorkingDays;
            $excludedHolidays = $leaveCalc['excluded_holidays'];
        } else {
            if ($startDate === '' || $endDate === '') {
                send_request_json(422, [
                    'success' => false,
                    'message' => 'Leave type, start date, and end date are required.'
                ]);
            }

            $leaveRangeCheck = DateValidator::validateRange(
                $startDate,
                $endDate,
                DateValidator::RULE_LEAVE,
                [
                    'start_required' => true,
                    'end_required'   => true,
                    'start_label'    => 'Start Date',
                    'end_label'      => 'End Date',
                ]
            );
            if (!$leaveRangeCheck['valid']) {
                send_request_json(422, [
                    'success' => false,
                    'message' => $leaveRangeCheck['error']
                ]);
            }

            // Compute exact net working days using local MySQL `holidays` cache
            // (excludes Saturday, Sunday, and any cached official/manual holiday)
            $holidayService = new HolidayService($pdo);
            try {
                $leaveCalc = $holidayService->calculateLeaveDays($leaveRangeCheck['start'], $leaveRangeCheck['end']);
            } catch (InvalidArgumentException $e) {
                send_request_json(422, [
                    'success' => false,
                    'message' => $e->getMessage()
                ]);
            }

            // Guard 1: Block leave requests with 0 working days (holiday-only or weekend-only span)
            if ((int) $leaveCalc['net_working_days'] <= 0) {
                send_request_json(422, [
                    'success' => false,
                    'message' => HolidayService::buildZeroWorkingDaysMessage($leaveCalc),
                    'data'    => $leaveCalc
                ]);
            }

            // Guard 2: Authoritatively use net working days for deduction & policy checks
            $startDatetimeVal = $leaveCalc['start_date'] . ' 08:00:00';
            $endDatetimeVal   = $leaveCalc['end_date']   . ' 17:00:00';
            $totalDays        = (float) $leaveCalc['net_working_days'];
            $excludedHolidays = $leaveCalc['excluded_holidays'];
        }

        // Reason is required only when leave type is "Others"
        $isOthers = $leaveTypeLow === 'others';
        if ($isOthers && $reasonDetails === '') {
            send_request_json(422, [
                'success' => false,
                'message' => 'Reason / Details is required for "Others" leave type.'
            ]);
        }

        // Guard 3: Working-day policy check — Wellness cap ("Others" + "wellness" → max 3 working days)
        if ($isOthers
            && stripos($reasonDetails, 'wellness') !== false
            && $totalDays > 3
        ) {
            send_request_json(422, [
                'success' => false,
                'message' => sprintf(
                    'Wellness leave is limited to a maximum of 3 working days. You requested %.0f working day(s).',
                    $totalDays
                )
            ]);
        }

        // Generate request number: LR-YYYY-NNNN (with safe auto-retry on 1062 duplicate key)
        $year    = date('Y');
        $stmtMax = $pdo->prepare(
            "SELECT MAX(CAST(SUBSTRING_INDEX(request_number, '-', -1) AS UNSIGNED))
             FROM leave_requests
             WHERE request_number LIKE ?"
        );
        $stmtIns = $pdo->prepare(
            "INSERT INTO leave_requests
               (request_number, employee_id, leave_type_id, date_filed,
                start_datetime, end_datetime, total_leave_days, reason_details, status)
             VALUES (?, ?, ?, CURDATE(), ?, ?, ?, ?, 'Pending')"
        );

        $reqNum = '';
        $inserted = false;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $stmtMax->execute(['LR-' . $year . '-%']);
            $maxSeq = (int) $stmtMax->fetchColumn();
            $reqNum = 'LR-' . $year . '-' . str_pad((string) ($maxSeq + 1 + $attempt), 4, '0', STR_PAD_LEFT);

            try {
                $stmtIns->execute([
                    $reqNum,
                    $empId,
                    $leaveTypeId,
                    $startDatetimeVal,
                    $endDatetimeVal,
                    $totalDays,
                    $reasonDetails,
                ]);
                $inserted = true;
                break;
            } catch (PDOException $e) {
                $driverCode = (int) ($e->errorInfo[1] ?? 0);
                // Only retry on genuine duplicate key (1062) for request_number
                if ($driverCode === 1062 && $attempt < 2) {
                    continue;
                }
                error_log(sprintf(
                    'PERSYS leave_requests insert PDOException [SQLSTATE %s / Code %d]: %s',
                    (string) $e->getCode(),
                    $driverCode,
                    $e->getMessage()
                ));
                if ($driverCode === 1062) {
                    send_request_json(409, [
                        'success' => false,
                        'message' => 'A duplicate request number conflict occurred. Please try again.'
                    ]);
                }
                throw $e;
            }
        }

        if (!$inserted) {
            send_request_json(409, [
                'success' => false,
                'message' => 'A submission conflict occurred. Please try again.'
            ]);
        }

        send_request_json(201, [
            'success'           => true,
            'message'           => 'Leave request submitted successfully.',
            'request_number'    => $reqNum,
            'status'            => 'Pending',
            'net_working_days'  => (int) $totalDays,
            'excluded_holidays' => $excludedHolidays,
        ]);
    }

    // Any other method
    header('Allow: GET, POST');
    send_request_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);

} catch (Throwable $e) {
    error_log('PERSYS user request API error: ' . $e->getMessage());

    send_request_json(500, [
        'success' => false,
        'message' => 'A server error occurred. Please try again later.'
    ]);
}
