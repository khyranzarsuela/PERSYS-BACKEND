<?php

require_once dirname(__DIR__, 3) . '/database.php';
require_once dirname(__DIR__, 3) . '/session.php';
require_once dirname(__DIR__, 3) . '/mailer.php';
require_once dirname(__DIR__, 3) . '/GoogleCalendarService.php';
require_once dirname(__DIR__, 3) . '/DateValidator.php';

header('Content-Type: application/json; charset=utf-8');

start_app_session();

/*
|--------------------------------------------------------------------------
| JSON RESPONSE HELPER
|--------------------------------------------------------------------------
*/

function respond(array $data, int $status = 200): void
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

/*
|--------------------------------------------------------------------------
| AUTHENTICATION AND AUTHORIZATION
|--------------------------------------------------------------------------
*/

if (!is_logged_in()) {
    respond([
        'success' => false,
        'message' => 'Unauthorized. Please log in.'
    ], 401);
}

// Only the admin view can access this endpoint.
require_view_json(VIEW_ADMIN);
require_principal_feature_json('can_upload_service_credits', 'Service credit uploads are disabled for Principal accounts.');

/*
|--------------------------------------------------------------------------
| REQUEST METHOD
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond([
        'success' => false,
        'message' => 'Invalid request method.'
    ], 405);
}

/*
|--------------------------------------------------------------------------
| READ JSON REQUEST
|--------------------------------------------------------------------------
*/

$rawInput = file_get_contents('php://input');

if ($rawInput === false || trim($rawInput) === '') {
    respond([
        'success' => false,
        'message' => 'No service credit data was received.'
    ], 400);
}

$data = json_decode($rawInput, true);

if (
    !is_array($data) ||
    !isset($data['rows']) ||
    !is_array($data['rows'])
) {
    respond([
        'success' => false,
        'message' => 'Invalid service credit data.'
    ], 400);
}

$rows = $data['rows'];

if (count($rows) === 0) {
    respond([
        'success' => false,
        'message' => 'There are no service credit records to post.'
    ], 400);
}

/*
|--------------------------------------------------------------------------
| HELPER FUNCTIONS
|--------------------------------------------------------------------------
*/

function cleanValue($value): string
{
    if (!is_scalar($value) && $value !== null) {
        return '';
    }

    return trim((string) $value);
}

function validateDateValue($value): ?string
{
    $value = cleanValue($value);

    if ($value === '') {
        return null;
    }

    $date = DateTime::createFromFormat('!Y-m-d', $value);

    if (
        $date === false ||
        $date->format('Y-m-d') !== $value
    ) {
        return null;
    }

    return $value;
}

function normalizeEmployeeName(string $name): string
{
    $name = strtoupper(trim($name));
    $name = preg_replace('/[^A-Z0-9\s-]/', '', $name);
    $name = preg_replace('/\s+/', ' ', $name);

    return trim($name);
}

/*
|--------------------------------------------------------------------------
| DATABASE
|--------------------------------------------------------------------------
*/

try {

    $pdo = db();

    /*
    |--------------------------------------------------------------------------
    | LOAD SERVICE CREDIT TYPES
    |--------------------------------------------------------------------------
    |
    | Local and National IDs are retrieved from the database.
    | Their IDs are not hard-coded.
    |
    */

    $typeStatement = $pdo->query("
        SELECT
            credit_type_id,
            credit_type_name
        FROM service_credit_types
    ");

    $creditTypes = $typeStatement->fetchAll(PDO::FETCH_ASSOC);

    // Load active activities lookup map (by ID and normalized uppercase name)
    $actStatement = $pdo->query("
        SELECT activity_id, activity_name
        FROM activities
        WHERE is_active = 1
    ");
    $activeActivities = $actStatement ? $actStatement->fetchAll(PDO::FETCH_ASSOC) : [];
    $activityById = [];
    $activityByName = [];
    foreach ($activeActivities as $actRow) {
        $aid = (int) $actRow['activity_id'];
        $aname = trim((string) $actRow['activity_name']);
        $activityById[$aid] = $aname;
        $activityByName[strtoupper($aname)] = ['id' => $aid, 'name' => $aname];
    }

    $creditTypeMap = [];

    foreach ($creditTypes as $type) {

        $creditTypeMap[
            strtoupper(trim($type['credit_type_name']))
        ] = (int) $type['credit_type_id'];

    }

    if (
        !isset($creditTypeMap['LOCAL']) ||
        !isset($creditTypeMap['NATIONAL'])
    ) {
        respond([
            'success' => false,
            'message' => 'Local and National service credit types could not be found.'
        ], 500);
    }

    // Ensure WELLNESS exists in service_credit_types for Manual Upload / Wellness credits
    if (!isset($creditTypeMap['WELLNESS'])) {
        try {
            $insertWellness = $pdo->prepare("
                INSERT INTO service_credit_types (credit_type_name)
                VALUES ('Wellness')
            ");
            $insertWellness->execute();
            $creditTypeMap['WELLNESS'] = (int) $pdo->lastInsertId();
        } catch (Throwable $ignoreErr) {
            // Re-query in case of concurrent insert or fixed credit_type_id = 3
            $wStmt = $pdo->query("
                SELECT credit_type_id
                FROM service_credit_types
                WHERE UPPER(TRIM(credit_type_name)) = 'WELLNESS'
                LIMIT 1
            ");
            $wRow = $wStmt ? $wStmt->fetch(PDO::FETCH_ASSOC) : false;
            if ($wRow) {
                $creditTypeMap['WELLNESS'] = (int) $wRow['credit_type_id'];
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | PREPARE EMPLOYEE LOOKUP
    |--------------------------------------------------------------------------
    */

    $employeeStatement = $pdo->prepare("
        SELECT
            employee_id,
            employee_number,
            deped_email,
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
            ) AS employee_name
        FROM employees
        WHERE employee_number = ?
        LIMIT 1
    ");

    // Statement to check annual WELLNESS credits earned by an employee in a given calendar year (max 5.00/year)
    $wellnessYearlyStmt = $pdo->prepare("
        SELECT COALESCE(SUM(credit_amount), 0)
        FROM service_credit_transactions
        WHERE employee_id = ?
          AND credit_type_id = ?
          AND transaction_type = 'EARNED'
          AND YEAR(COALESCE(activity_start_date, DATE(created_at))) = ?
    ");
    $batchWellnessTracker = [];

    /*
    |--------------------------------------------------------------------------
    | VALIDATE EVERY ROW
    |--------------------------------------------------------------------------
    */

    $validatedRows = [];

    $errors = [];

    foreach ($rows as $index => $row) {

        $rowNumber = $index + 1;

        $rowErrors = [];

        if (!is_array($row)) {

            $errors[] = [
                'row' => $rowNumber,
                'employee_number' => '',
                'errors' => [
                    'Invalid service credit row data.'
                ]
            ];

            continue;
        }

        /*
         * Get submitted values.
         */

        $employeeNumber = cleanValue(
            $row['employee_number'] ?? ''
        );

        $employeeName = cleanValue(
            $row['employee_name'] ?? ''
        );

        $activityIdRaw = isset($row['activity_id']) && $row['activity_id'] !== ''
            ? (int) $row['activity_id']
            : 0;

        $activityName = cleanValue(
            $row['name_of_activity'] ?? ''
        );

        $activityStartDate = validateDateValue(
            $row['activity_start_date'] ?? ''
        );

        $activityEndDate = validateDateValue(
            $row['activity_end_date'] ?? ''
        );

        $creditAmount = $row['number_of_service_credits'] ?? '';

        $nature = strtoupper(
            cleanValue(
                $row['nature_of_service_credits'] ?? ''
            )
        );

        /*
        |--------------------------------------------------------------------------
        | EMPLOYEE NUMBER
        |--------------------------------------------------------------------------
        */

        if ($employeeNumber === '') {

            $rowErrors[] = 'Employee Number is required.';

            $employee = false;

        } else {

            $employeeStatement->execute([
                $employeeNumber
            ]);

            $employee = $employeeStatement->fetch(PDO::FETCH_ASSOC);

            if (!$employee) {
                $rowErrors[] =
                    'Employee Number does not exist in the employee records.';
            }
            else{
                 // Validate employee name against the database.
                    $submittedName = normalizeEmployeeName($employeeName);

                    $databaseName = normalizeEmployeeName(
                        $employee['employee_name']
                    );

                    if ($submittedName === '') {
                        $rowErrors[] = 'Employee name is required.';
                    } elseif ($submittedName !== $databaseName) {
                        $rowErrors[] =
                            'Employee name does not match the employee number.';
                    }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | ACTIVITY
        |--------------------------------------------------------------------------
        */

        $resolvedActivityId = null;
        $resolvedActivityName = $activityName;
        if ($activityIdRaw > 0 && isset($activityById[$activityIdRaw])) {
            $resolvedActivityId = $activityIdRaw;
            $resolvedActivityName = $activityById[$activityIdRaw];
        } elseif ($activityName !== '') {
            $actKey = strtoupper($activityName);
            if (isset($activityByName[$actKey])) {
                $resolvedActivityId = $activityByName[$actKey]['id'];
                $resolvedActivityName = $activityByName[$actKey]['name'];
            } else {
                $rowErrors[] = sprintf(
                    'Activity "%s" is not in the active Activities list. Please select or add it in Reference Data first.',
                    $activityName
                );
            }
        } else {
            $rowErrors[] = 'Activity is required.';
        }

        /*
        |--------------------------------------------------------------------------
        | ACTIVITY START & END DATE (centralized server-driven past_event preset)
        |--------------------------------------------------------------------------
        */

        $actDateCheck = DateValidator::validateRange(
            cleanValue($row['activity_start_date'] ?? ''),
            cleanValue($row['activity_end_date'] ?? ''),
            DateValidator::RULE_PAST_EVENT,
            [
                'start_required' => true,
                'end_required'   => true,
                'start_label'    => 'Activity start date',
                'end_label'      => 'Activity end date',
            ]
        );
        if (!$actDateCheck['valid']) {
            $rowErrors[] = $actDateCheck['error'];
        } else {
            $activityStartDate = $actDateCheck['start'];
            $activityEndDate   = $actDateCheck['end'];
        }

        /*
        |--------------------------------------------------------------------------
        | SERVICE CREDIT AMOUNT
        |--------------------------------------------------------------------------
        */

        if (
            $creditAmount === '' ||
            !is_numeric($creditAmount) ||
            !is_finite((float) $creditAmount)
        ) {

            $rowErrors[] =
                'Number of service credits must be a valid number.';

        } else {

            $creditAmount = (float) $creditAmount;

            if ($creditAmount <= 0) {
                $rowErrors[] =
                    'Number of service credits must be greater than 0.';
            }
        }

        /*
        |--------------------------------------------------------------------------
        | NATURE OF SERVICE CREDIT
        |--------------------------------------------------------------------------
        */

        $isManualUploadReq = strtolower(cleanValue($data['upload_source'] ?? '')) === 'manual';

        if ($nature === '') {
            $rowErrors[] = 'Nature of service credit is required.';
        } elseif ($isManualUploadReq && $nature === 'WELLNESS') {
            $rowErrors[] = 'Wellness credits cannot be added via Manual Upload.';
        } elseif (!isset($creditTypeMap[$nature])) {
            $rowErrors[] =
                "Service credit type \"{$nature}\" is not configured in the Service Credit Types table.";
        } elseif ($employee) {
            $empRole = strtolower(trim((string) ($employee['personnel_type'] ?? '')));
            $isNonTeaching = in_array($empRole, ['non-teaching', 'non teaching', 'nt'], true);

            // Rule 1: Non-Teaching personnel cannot receive NATIONAL service credits (National is always 0)
            if ($nature === 'NATIONAL' && $isNonTeaching) {
                $rowErrors[] =
                    'Non-Teaching personnel cannot receive National service credits (National is always 0 for Non-Teaching).';
            }

            // Rule 2: Wellness service credits max 5.00 credits per year per employee
            if (count($rowErrors) === 0 && $nature === 'WELLNESS' && is_float($creditAmount) && $creditAmount > 0) {
                $actYear = $activityStartDate !== null
                    ? (int) substr($activityStartDate, 0, 4)
                    : (int) date('Y');
                $empIdInt = (int) $employee['employee_id'];
                $wKey = $empIdInt . '_' . $actYear;

                if (!isset($batchWellnessTracker[$wKey])) {
                    $wellnessYearlyStmt->execute([$empIdInt, $creditTypeMap['WELLNESS'], $actYear]);
                    $batchWellnessTracker[$wKey] = (float) $wellnessYearlyStmt->fetchColumn();
                }

                $projectedWellness = $batchWellnessTracker[$wKey] + $creditAmount;
                if ($projectedWellness > 5.0001) {
                    $remainingAllowance = max(0.0, 5.0 - $batchWellnessTracker[$wKey]);
                    $rowErrors[] = sprintf(
                        'Wellness service credits cannot exceed 5.00 credits per year (already earned %.2f in %d; remaining allowance: %.2f).',
                        $batchWellnessTracker[$wKey],
                        $actYear,
                        $remainingAllowance
                    );
                } else {
                    $batchWellnessTracker[$wKey] = $projectedWellness;
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | STOP VALIDATION FOR THIS ROW IF INVALID
        |--------------------------------------------------------------------------
        */

        if (count($rowErrors) > 0) {

            $errors[] = [
                'row' => $rowNumber,
                'employee_number' => $employeeNumber,
                'errors' => $rowErrors
            ];

            continue;
        }

        /*
        |--------------------------------------------------------------------------
        | STORE VALIDATED ROW
        |--------------------------------------------------------------------------
        */

        $validatedRows[] = [

            'employee_id' =>
                (int) $employee['employee_id'],

            'employee_number' =>
                $employee['employee_number'],

            'employee_name' =>
                $employee['employee_name'],

            'deped_email' =>
                trim((string) ($employee['deped_email'] ?? '')),

            'activity_id' =>
                $resolvedActivityId,

            'activity_name' =>
                $resolvedActivityName,

            'activity_start_date' =>
                $activityStartDate,

            'activity_end_date' =>
                $activityEndDate,

            'credit_amount' =>
                $creditAmount,

            'credit_type_id' =>
                $creditTypeMap[$nature]

        ];
    }

    /*
    |--------------------------------------------------------------------------
    | STOP IF ANY ROW IS INVALID
    |--------------------------------------------------------------------------
    */

    if (count($errors) > 0) {

        respond([
            'success' => false,
            'message' =>
                'Some service credit records are invalid. No records were posted.',
            'invalid_count' => count($errors),
            'errors' => $errors
        ], 422);
    }

    /*
    |--------------------------------------------------------------------------
    | BEGIN DATABASE TRANSACTION
    |--------------------------------------------------------------------------
    */

    $pdo->beginTransaction();

    /*
    |--------------------------------------------------------------------------
    | CREATE UPLOAD BATCH
    |--------------------------------------------------------------------------
    */

    $fileName = cleanValue($data['file_name'] ?? '');

    if ($fileName === '') {
        $fileName = 'service_credits.xlsx';
    }

    $batchStatement = $pdo->prepare("
        INSERT INTO credit_upload_batches
        (
            uploaded_by,
            file_name,
            status,
            uploaded_at,
            posted_at
        )
        VALUES
        (
            ?,
            ?,
            ?,
            NOW(),
            NOW()
        )
    ");

    $batchStatement->execute([

        $_SESSION['account_id'],

        $fileName,

        'POSTED'

    ]);

    $uploadBatchId = (int) $pdo->lastInsertId();

    /*
    |--------------------------------------------------------------------------
    | PREPARE SERVICE CREDIT TRANSACTION INSERT
    |--------------------------------------------------------------------------
    */

    $transactionStatement = $pdo->prepare("
        INSERT INTO service_credit_transactions
        (
            employee_id,
            credit_type_id,
            upload_batch_id,
            activity_id,
            activity_start_date,
            activity_end_date,
            credit_amount,
            transaction_type,
            created_by
        )
        VALUES
        (
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?
        )
    ");

    /*
    |--------------------------------------------------------------------------
    | INSERT ALL VALIDATED RECORDS
    |--------------------------------------------------------------------------
    */

    foreach ($validatedRows as $row) {

        $transactionStatement->execute([

            $row['employee_id'],

            $row['credit_type_id'],

            $uploadBatchId,

            $row['activity_id'],

            $row['activity_start_date'],

            $row['activity_end_date'],

            $row['credit_amount'],

            'EARNED',

            $_SESSION['account_id']

        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | COMMIT DATABASE TRANSACTION
    |--------------------------------------------------------------------------
    */

    $pdo->commit();

    /*
    |--------------------------------------------------------------------------
    | SYNC SERVICE CREDIT UPLOAD BATCH TO GLOBAL GOOGLE CALENDAR
    |--------------------------------------------------------------------------
    |
    | Offline-first: never blocks or fails the upload if internet is down.
    | Only the batch employee count is sent (never individual credit balances).
    |
    */
    try {
        $uniqueEmpIds = [];
        foreach ($validatedRows as $vRow) {
            $uniqueEmpIds[(int) $vRow['employee_id']] = true;
        }
        $calService = new GoogleCalendarService($pdo);
        $calService->syncServiceCreditUpload(
            $uploadBatchId,
            date('Y-m-d'),
            max(1, count($uniqueEmpIds))
        );
    } catch (Throwable $calErr) {
        error_log('PERSYS Service Credits calendar sync error: ' . $calErr->getMessage());
    }

    /*
    |--------------------------------------------------------------------------
    | DISPATCH EMAIL NOTIFICATIONS TO UNIQUE AFFECTED EMPLOYEES
    |--------------------------------------------------------------------------
    |
    | Executed after commit so any email error is logged without rolling back
    | the database changes or interrupting the remaining recipients.
    |
    */

    $uniqueRecipients = [];
    foreach ($validatedRows as $row) {
        $empId = (int) $row['employee_id'];
        if (!isset($uniqueRecipients[$empId])) {
            $uniqueRecipients[$empId] = [
                'employee_number' => (string) ($row['employee_number'] ?? ''),
                'email'           => (string) ($row['deped_email'] ?? ''),
                'name'            => (string) ($row['employee_name'] ?? '')
            ];
        }
    }

    $emailsSent = 0;
    $emailsFailed = 0;
    $digestRecipients = [];

    foreach ($uniqueRecipients as $recipient) {
        $queueId = null;
        $initialErr = null;
        try {
            $queueId = enqueue_service_credit_update_email(
                $recipient['email'],
                $recipient['name']
            );

            if ($queueId !== null) {
                $emailsSent++;
            } else {
                $emailsFailed++;
                $initialErr = 'Missing or invalid DepEd email address.';
            }
        } catch (Throwable $mailErr) {
            $emailsFailed++;
            $initialErr = $mailErr->getMessage();
            error_log(sprintf(
                'PERSYS Service Credits email dispatch error for "%s": %s',
                $recipient['email'],
                $mailErr->getMessage()
            ));
        }

        $digestRecipients[] = [
            'employee_number' => $recipient['employee_number'],
            'name'            => $recipient['name'],
            'email'           => $recipient['email'],
            'queue_id'        => $queueId,
            'initial_error'   => $initialErr,
        ];
    }

    // Register completion digest for the uploading Administrator (sent once all affected users' emails finish)
    try {
        $uploaderAccountId = (int) ($_SESSION['account_id'] ?? 0);
        if ($uploaderAccountId > 0 && !empty($digestRecipients)) {
            $uStmt = $pdo->prepare("
                SELECT
                    e.deped_email,
                    CONCAT(
                        e.first_name,
                        CASE
                            WHEN e.middle_name IS NOT NULL AND e.middle_name <> ''
                            THEN CONCAT(' ', e.middle_name)
                            ELSE ''
                        END,
                        ' ',
                        e.last_name
                    ) AS full_name
                FROM accounts a
                INNER JOIN employees e ON e.employee_id = a.employee_id
                WHERE a.account_id = ?
                LIMIT 1
            ");
            $uStmt->execute([$uploaderAccountId]);
            $uploaderRow = $uStmt->fetch(PDO::FETCH_ASSOC);

            if ($uploaderRow && !empty($uploaderRow['deped_email'])) {
                $uploadSourceRaw = strtolower(cleanValue($data['upload_source'] ?? ''));
                $uploadSource = ($uploadSourceRaw === 'manual' || stripos($fileName, 'manual') !== false)
                    ? 'manual'
                    : 'excel';

                register_service_credit_email_digest(
                    $pdo,
                    $uploadBatchId,
                    $uploaderAccountId,
                    (string) $uploaderRow['deped_email'],
                    (string) ($uploaderRow['full_name'] ?? 'Administrator'),
                    $uploadSource,
                    $fileName,
                    count($validatedRows),
                    $digestRecipients
                );

                // If 0 emails were queued (e.g., all recipients had invalid emails), finalize digest immediately
                if ($emailsSent === 0) {
                    process_pending_service_credit_digests($pdo);
                }
            }
        }
    } catch (Throwable $digestErr) {
        error_log('PERSYS Service Credits digest registration error: ' . $digestErr->getMessage());
    }

    $totalRecipients = count($uniqueRecipients);
    $emailSummaryText = $emailsFailed === 0
        ? "{$emailsSent} email notification(s) queued for delivery. You will receive a summary digest once all emails are processed."
        : "{$emailsSent} of {$totalRecipients} email notification(s) queued for delivery. You will receive a summary digest once processing completes.";

    respond([
        'success' => true,
        'message' => "Service credits were successfully posted. {$emailSummaryText}",
        'upload_batch_id' => $uploadBatchId,
        'posted_count' => count($validatedRows),
        'emails_sent' => $emailsSent,
        'emails_failed' => $emailsFailed
    ]);

} catch (Throwable $e) {

    /*
     * Roll back all database changes if anything fails.
     */

    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Service Credits Posting API Error: ' . $e->getMessage());

    respond([
        'success' => false,
        'message' => 'The service credits could not be posted.'
    ], 500);
}

?>
