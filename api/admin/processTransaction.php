<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/mailer.php';
require_once dirname(__DIR__, 2) . '/GoogleCalendarService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_process_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    send_process_json(405, ['success' => false, 'message' => 'POST requests only.']);
}

start_app_session();

if (!is_logged_in()) {
    send_process_json(401, ['success' => false, 'message' => 'Please log in to continue.']);
}

// Only the admin view can access this endpoint.
require_view_json(VIEW_ADMIN);

// Accept both JSON and form-encoded bodies
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

$requestId        = isset($input['request_id'])
    ? filter_var($input['request_id'], FILTER_VALIDATE_INT)
    : false;
$targetStatus     = trim((string) ($input['target_status'] ?? ''));
$allowOverride    = !empty($input['allow_override']);
$disapprovalNotes = trim((string) ($input['disapproval_notes'] ?? ($input['notes'] ?? '')));
if (strlen($disapprovalNotes) > 1000) {
    $disapprovalNotes = substr($disapprovalNotes, 0, 1000);
}
$adminId          = (int) ($_SESSION['account_id'] ?? 0);

if (!$adminId || !$requestId || $requestId < 1) {
    send_process_json(400, ['success' => false, 'message' => 'Invalid request or admin session.']);
}

if (!in_array($targetStatus, ['Approved', 'Rejected'], true)) {
    send_process_json(400, ['success' => false, 'message' => 'Choose Approved or Rejected.']);
}

$rawCreditTypeId = isset($input['credit_type_id']) && $input['credit_type_id'] !== '' && $input['credit_type_id'] !== null
    ? filter_var($input['credit_type_id'], FILTER_VALIDATE_INT)
    : null;

function ensure_leave_disapproval_notes_column(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    try {
        $colStmt = $pdo->query("SHOW COLUMNS FROM `leave_requests` LIKE 'disapproval_notes'");
        if (!$colStmt || $colStmt->fetch() === false) {
            $pdo->exec("ALTER TABLE `leave_requests` ADD COLUMN `disapproval_notes` TEXT NULL DEFAULT NULL AFTER `status`");
        }
    } catch (Throwable $e) {
        error_log('PERSYS disapproval_notes column check error: ' . $e->getMessage());
    }
    $checked = true;
}

function is_no_deduction_leave_type(string $leaveTypeName): bool
{
    $norm = strtolower(trim($leaveTypeName));
    return str_contains($norm, 'maternity') || str_contains($norm, 'paternity');
}

try {
    $pdo = db();
    ensure_leave_disapproval_notes_column($pdo);
    $pdo->beginTransaction();

    // Lock the leave request to prevent concurrent finalization.
    $stmt = $pdo->prepare("
        SELECT
            lr.*,
            e.employee_id,
            e.first_name,
            e.middle_name,
            e.last_name,
            e.deped_email,
            e.personnel_type,
            lt.leave_type_name
        FROM leave_requests lr
        INNER JOIN employees e  ON e.employee_id  = lr.employee_id
        INNER JOIN leave_types lt ON lt.leave_type_id = lr.leave_type_id
        WHERE lr.leave_request_id = ?
        FOR UPDATE
    ");
    $stmt->execute([$requestId]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$request) {
        $pdo->rollBack();
        send_process_json(404, ['success' => false, 'message' => 'Leave request not found.']);
    }

    $currentStatus = (string) ($request['status'] ?? '');
    $isOverride    = $allowOverride && $currentStatus !== 'Pending';

    if (!$allowOverride && $currentStatus !== 'Pending') {
        $pdo->rollBack();
        send_process_json(409, [
            'success' => false,
            'message' => 'Only Pending requests can be finalized.'
        ]);
    }

    if (!in_array($currentStatus, ['Pending', 'Approved', 'Rejected'], true)) {
        $pdo->rollBack();
        send_process_json(409, [
            'success' => false,
            'message' => 'This leave request cannot be updated from its current status.'
        ]);
    }

    if ($currentStatus === $targetStatus) {
        $pdo->rollBack();
        send_process_json(409, [
            'success' => false,
            'message' => $targetStatus === 'Approved'
                ? 'This leave request is already Approved.'
                : 'This leave request is already Disapproved.'
        ]);
    }

    // ── REJECTION / DISAPPROVAL ──────────────────────────────
    if ($targetStatus === 'Rejected') {
        $notesToSave     = $disapprovalNotes !== '' ? $disapprovalNotes : null;
        $refundedCredits = 0.0;

        // When reversing an Approved request to Disapproved, refund any deducted service credits.
        if ($currentStatus === 'Approved') {
            $lockEmpStmt = $pdo->prepare(
                "SELECT employee_id FROM employees WHERE employee_id = ? FOR UPDATE"
            );
            $lockEmpStmt->execute([$request['employee_id']]);

            $sumStmt = $pdo->prepare("
                SELECT COALESCE(SUM(credit_amount), 0)
                FROM service_credit_transactions
                WHERE leave_request_id = ?
                  AND transaction_type = 'DEDUCTED'
            ");
            $sumStmt->execute([$requestId]);
            $refundedCredits = (float) $sumStmt->fetchColumn();

            if ($refundedCredits > 0) {
                $delStmt = $pdo->prepare("
                    DELETE FROM service_credit_transactions
                    WHERE leave_request_id = ?
                      AND transaction_type = 'DEDUCTED'
                ");
                $delStmt->execute([$requestId]);
            }
        }

        $stmt = $pdo->prepare("
            UPDATE leave_requests
            SET status            = 'Rejected',
                credit_type_id    = NULL,
                disapproval_notes = ?,
                reviewed_by       = ?,
                reviewed_at       = NOW()
            WHERE leave_request_id = ?
              AND status = ?
        ");
        $stmt->execute([$notesToSave, $adminId, $requestId, $currentStatus]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('The request could not be marked Rejected.');
        }

        $pdo->commit();

        // Remove/cancel Google Calendar event if previously approved or already synced
        if ($currentStatus === 'Approved' || !empty($request['google_event_id'])) {
            try {
                (new GoogleCalendarService($pdo))->syncLeaveCancellation($request);
            } catch (Throwable $calErr) {
                error_log('PERSYS calendar cancellation sync error: ' . $calErr->getMessage());
            }
        }

        // Enqueue asynchronous leave disapproval notice into email_queue
        $empFullName = trim(implode(' ', array_filter([
            trim((string) ($request['first_name'] ?? '')),
            trim((string) ($request['middle_name'] ?? '')),
            trim((string) ($request['last_name'] ?? ''))
        ])));
        $startFmtEmail = !empty($request['start_datetime'])
            ? date('Y-m-d', strtotime((string) $request['start_datetime']))
            : 'TBD';
        $endFmtEmail = !empty($request['end_datetime'])
            ? date('Y-m-d', strtotime((string) $request['end_datetime']))
            : $startFmtEmail;

        enqueue_leave_status_email(
            (string) ($request['deped_email'] ?? ''),
            $empFullName,
            (string) ($request['request_number'] ?? ('#' . $requestId)),
            (string) ($request['leave_type_name'] ?? 'Leave'),
            $startFmtEmail,
            $endFmtEmail,
            (float) ($request['total_leave_days'] ?? 0),
            'Rejected',
            null,
            $notesToSave
        );

        if ($isOverride) {
            $respMessage = $refundedCredits > 0
                ? sprintf(
                    'Leave request changed to Disapproved. %.2f service credit(s) refunded.',
                    $refundedCredits
                )
                : 'Leave request changed to Disapproved. No service credits needed to be refunded.';
        } else {
            $respMessage = 'Leave request disapproved. No service credits were deducted.';
        }

        send_process_json(200, [
            'success'           => true,
            'status'            => 'Rejected',
            'override'          => $isOverride,
            'refunded_credits'  => $refundedCredits,
            'disapproval_notes' => $notesToSave,
            'message'           => $respMessage
        ]);
    }

    // ── APPROVAL ─────────────────────────────────────────────
    $leaveTypeName      = (string) ($request['leave_type_name'] ?? '');
    $isNoDeductionLeave = is_no_deduction_leave_type($leaveTypeName);
    $leaveDays          = (float) ($request['total_leave_days'] ?? 0);

    // Rule: Maternity Leave & Paternity Leave are approved with NO service credits deduction
    // (and may be submitted with blank/TBD dates where total_leave_days = 0)
    if ($isNoDeductionLeave) {
        $stmt = $pdo->prepare("
            UPDATE leave_requests
            SET status            = 'Approved',
                credit_type_id    = NULL,
                disapproval_notes = NULL,
                reviewed_by       = ?,
                reviewed_at       = NOW()
            WHERE leave_request_id = ?
              AND status = ?
        ");
        $stmt->execute([$adminId, $requestId, $currentStatus]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('The request could not be marked Approved.');
        }

        $pdo->commit();

        // Sync approved leave request to Global Read-Only Google Calendar only if dates are set
        if (!empty($request['start_datetime']) && !empty($request['end_datetime'])) {
            try {
                $calService = new GoogleCalendarService($pdo);
                $calService->syncLeaveApproval((int) $requestId);
            } catch (Throwable $calErr) {
                error_log('PERSYS calendar approval sync error: ' . $calErr->getMessage());
            }
        }

        $empFullName = trim(implode(' ', array_filter([
            trim((string) ($request['first_name'] ?? '')),
            trim((string) ($request['middle_name'] ?? '')),
            trim((string) ($request['last_name'] ?? ''))
        ])));
        $startFmtEmail = !empty($request['start_datetime'])
            ? date('Y-m-d', strtotime((string) $request['start_datetime']))
            : 'TBD';
        $endFmtEmail = !empty($request['end_datetime'])
            ? date('Y-m-d', strtotime((string) $request['end_datetime']))
            : $startFmtEmail;

        enqueue_leave_status_email(
            (string) ($request['deped_email'] ?? ''),
            $empFullName,
            (string) ($request['request_number'] ?? ('#' . $requestId)),
            $leaveTypeName !== '' ? $leaveTypeName : 'Leave',
            $startFmtEmail,
            $endFmtEmail,
            $leaveDays,
            'Approved',
            'NO_DEDUCTION',
            null
        );

        send_process_json(200, [
            'success'      => true,
            'status'       => 'Approved',
            'override'     => $isOverride,
            'no_deduction' => true,
            'deduction'    => 0,
            'message'      => sprintf(
                $isOverride
                    ? '%s changed to Approved with no service credits deduction.'
                    : '%s approved with no service credits deduction.',
                $leaveTypeName !== '' ? $leaveTypeName : 'Leave request'
            )
        ]);
    }

    if ($leaveDays <= 0) {
        $pdo->rollBack();
        throw new RuntimeException('The request has an invalid number of leave days.');
    }

    // Standard leave types require a valid service credit pool from `service_credit_types`
    $creditTypeId = $rawCreditTypeId;
    if (!$creditTypeId || $creditTypeId < 1) {
        $pdo->rollBack();
        send_process_json(400, [
            'success' => false,
            'message' => 'Please select a valid Service Credit Type.'
        ]);
    }

    $ctStmt = $pdo->prepare("SELECT credit_type_id, credit_type_name FROM service_credit_types WHERE credit_type_id = ? LIMIT 1");
    $ctStmt->execute([$creditTypeId]);
    $creditTypeRow = $ctStmt->fetch(PDO::FETCH_ASSOC);
    if (!$creditTypeRow) {
        $pdo->rollBack();
        send_process_json(422, [
            'success' => false,
            'message' => 'The selected Service Credit Type does not exist in Reference Data.'
        ]);
    }
    $resolvedCreditTypeName = trim((string) ($creditTypeRow['credit_type_name'] ?? 'Service Credit'));

    // Rule: Non-Teaching personnel have no National service credits (always 0, no deduction allowed)
    $empPersonnelType = trim((string) ($request['personnel_type'] ?? ''));
    if (
        (strcasecmp($empPersonnelType, 'Non-Teaching') === 0 || strcasecmp($empPersonnelType, 'Non Teaching') === 0) &&
        ((int) $creditTypeId === 2 || strcasecmp($resolvedCreditTypeName, 'National') === 0)
    ) {
        $pdo->rollBack();
        send_process_json(422, [
            'success' => false,
            'message' => 'Non-Teaching personnel do not have National service credits. Please select another credit pool.'
        ]);
    }

    // Lock the employee row to serialize credit-balance changes.
    $stmt = $pdo->prepare(
        "SELECT employee_id FROM employees WHERE employee_id = ? FOR UPDATE"
    );
    $stmt->execute([$request['employee_id']]);

    if (!$stmt->fetch()) {
        throw new RuntimeException('Employee record not found.');
    }

    // Calculate current balance for the chosen pool.
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(
            CASE
                WHEN transaction_type = 'EARNED'   THEN  credit_amount
                WHEN transaction_type = 'DEDUCTED' THEN -credit_amount
                ELSE 0
            END
        ), 0) AS balance
        FROM service_credit_transactions
        WHERE employee_id    = ?
          AND credit_type_id = ?
    ");
    $stmt->execute([$request['employee_id'], $creditTypeId]);
    $balance = (float) $stmt->fetchColumn();

    if ($balance < $leaveDays) {
        $pdo->rollBack();
        send_process_json(422, [
            'success' => false,
            'message' => sprintf(
                'Insufficient service credits. Available: %.2f; required: %.2f.',
                $balance,
                $leaveDays
            )
        ]);
    }

    // Update the leave request to Approved (clear any previous disapproval notes).
    $stmt = $pdo->prepare("
        UPDATE leave_requests
        SET status            = 'Approved',
            credit_type_id    = ?,
            disapproval_notes = NULL,
            reviewed_by       = ?,
            reviewed_at       = NOW()
        WHERE leave_request_id = ?
          AND status = ?
    ");
    $stmt->execute([$creditTypeId, $adminId, $requestId, $currentStatus]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('The request could not be marked Approved.');
    }

    // Defensive cleanup to guarantee no duplicate DEDUCTED rows exist for this request.
    $cleanupStmt = $pdo->prepare("
        DELETE FROM service_credit_transactions
        WHERE leave_request_id = ?
          AND transaction_type = 'DEDUCTED'
    ");
    $cleanupStmt->execute([$requestId]);

    // Record exactly one DEDUCTED transaction (activity_id is NULL for leave deductions).
    $stmt = $pdo->prepare("
        INSERT INTO service_credit_transactions (
            employee_id,
            credit_type_id,
            upload_batch_id,
            leave_request_id,
            activity_id,
            activity_start_date,
            activity_end_date,
            credit_amount,
            transaction_type,
            created_by
        ) VALUES (?, ?, NULL, ?, NULL, ?, ?, ?, 'DEDUCTED', ?)
    ");
    $stmt->execute([
        $request['employee_id'],
        $creditTypeId,
        $requestId,
        date('Y-m-d', strtotime($request['start_datetime'])),
        date('Y-m-d', strtotime($request['end_datetime'])),
        number_format($leaveDays, 2, '.', ''),
        $adminId,
    ]);

    $pdo->commit();

    // Sync approved leave request to Global Read-Only Google Calendar (offline-resilient)
    $calendarSyncResult = null;
    try {
        $calService = new GoogleCalendarService($pdo);
        $calendarSyncResult = $calService->syncLeaveApproval((int) $requestId);
    } catch (Throwable $calErr) {
        error_log('PERSYS calendar approval sync error: ' . $calErr->getMessage());
    }

    // Enqueue asynchronous leave approval notice into email_queue
    $poolNames = [1 => 'Local', 2 => 'National', 3 => 'Wellness'];
    $poolLabel = $poolNames[(int) $creditTypeId] ?? 'Service Credits';
    $empFullName = trim(implode(' ', array_filter([
        trim((string) ($request['first_name'] ?? '')),
        trim((string) ($request['middle_name'] ?? '')),
        trim((string) ($request['last_name'] ?? ''))
    ])));
    enqueue_leave_status_email(
        (string) ($request['deped_email'] ?? ''),
        $empFullName,
        (string) ($request['request_number'] ?? ('#' . $requestId)),
        (string) ($request['leave_type_name'] ?? 'Leave'),
        date('Y-m-d', strtotime((string) $request['start_datetime'])),
        date('Y-m-d', strtotime((string) $request['end_datetime'])),
        $leaveDays,
        'Approved',
        $poolLabel,
        null
    );

    send_process_json(200, [
        'success'           => true,
        'status'            => 'Approved',
        'override'          => $isOverride,
        'no_deduction'      => false,
        'credit_type_id'    => $creditTypeId,
        'credit_type_name'  => $poolLabel,
        'balance'           => $balance,
        'deduction'         => $leaveDays,
        'remaining_balance' => $balance - $leaveDays,
        'message'           => $isOverride
            ? sprintf(
                'Leave request changed to Approved and %.2f %s service credit(s) deducted.',
                $leaveDays,
                $poolLabel
            )
            : 'Leave request approved and service credits deducted successfully.'
    ]);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('PERSYS processTransaction error: ' . $e->getMessage());
    send_process_json(500, [
        'success' => false,
        'message' => 'The status could not be updated. Please try again.'
    ]);
}
