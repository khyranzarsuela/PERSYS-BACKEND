<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/GoogleCalendarService.php';

/**
 * JobManager
 * ----------
 * Shared Background Job Management, Concurrency Locking, Scheduler, and Execution Logging
 * for PERSYS (Personnel Information Management System).
 *
 * Registered Jobs:
 *   1. monthly_report_generator      — Monthly on the 1st at 1:00 AM
 *   2. auto_archive_history          — Monthly on the 1st at 2:00 AM
 *   3. pending_leave_reminder_digest — Daily at 8:00 AM
 *   4. email_queue_worker            — Every 2 minutes
 *   5. automated_database_backup     — Weekends (Sat & Sun) at 2:00 AM
 */
final class JobManager
{
    public const JOB_MONTHLY_REPORT       = 'monthly_report_generator';
    public const JOB_AUTO_ARCHIVE         = 'auto_archive_history';
    public const JOB_LEAVE_DIGEST         = 'pending_leave_reminder_digest';
    public const JOB_EMAIL_QUEUE          = 'email_queue_worker';
    public const JOB_DB_BACKUP            = 'automated_database_backup';
    public const JOB_GOOGLE_CALENDAR_SYNC = 'google_calendar_sync';

    public const DEFAULT_RETENTION_DAYS = 90;
    public const MAX_BACKUP_FILES       = 30;
    public const EMAIL_BATCH_LIMIT      = 15;

    private PDO $pdo;
    private string $lockDir;
    private string $backupDir;

    public function __construct(?PDO $pdo = null)
    {
        date_default_timezone_set('Asia/Manila');
        $this->pdo = $pdo ?? db();
        $this->lockDir = $this->resolveWritableDir(
            __DIR__ . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'job_locks',
            'persys_job_locks'
        );
        $this->backupDir = $this->resolveWritableDir(
            __DIR__ . DIRECTORY_SEPARATOR . 'backups',
            'persys_backups'
        );

        $this->protectDirectory($this->lockDir);
        $this->protectDirectory($this->backupDir);
        self::ensureSchema($this->pdo);
    }

    /**
     * Metadata catalog of all scheduled system jobs.
     *
     * @return array<string, array{job_name: string, display_name: string, schedule: string, description: string}>
     */
    public static function getJobDefinitions(): array
    {
        return [
            self::JOB_MONTHLY_REPORT => [
                'job_name'     => self::JOB_MONTHLY_REPORT,
                'display_name' => 'Monthly Report Generator',
                'schedule'     => 'Monthly on the 1st at 1:00 AM',
                'description'  => 'Prepares full previous-month Summary of Available Leave and Leave Reports datasets for the 3-day download window.'
            ],
            self::JOB_AUTO_ARCHIVE => [
                'job_name'     => self::JOB_AUTO_ARCHIVE,
                'display_name' => 'Auto-Archive Finalized History',
                'schedule'     => 'Monthly on the 1st at 2:00 AM',
                'description'  => 'Archives finalized Approved/Disapproved leave requests (whose end date has passed) and Service Credit upload history older than the retention window without altering active balances.'
            ],
            self::JOB_LEAVE_DIGEST => [
                'job_name'     => self::JOB_LEAVE_DIGEST,
                'display_name' => 'Pending Leave Reminder Digest',
                'schedule'     => 'Daily at 8:00 AM',
                'description'  => 'Bundles pending leave requests waiting 2+ days or starting within 2 days (or overdue) into one summary digest email per active Admin.'
            ],
            self::JOB_EMAIL_QUEUE => [
                'job_name'     => self::JOB_EMAIL_QUEUE,
                'display_name' => 'Email Queue & Auto-Retry',
                'schedule'     => 'Every 2 minutes',
                'description'  => 'Processes queued outgoing emails in batches via Gmail SMTP with progressive retry backoff (+5m, +15m, +30m, +60m) up to 5 attempts.'
            ],
            self::JOB_DB_BACKUP => [
                'job_name'     => self::JOB_DB_BACKUP,
                'display_name' => 'Automated Database Backup',
                'schedule'     => 'Weekends at 2:00 AM',
                'description'  => 'Exports a timestamped .sql dump of the PERSYS MySQL database into backups/ and rotates files to keep the latest 30 backups.'
            ],
            self::JOB_GOOGLE_CALENDAR_SYNC => [
                'job_name'     => self::JOB_GOOGLE_CALENDAR_SYNC,
                'display_name' => 'Google Calendar Queue Sync',
                'schedule'     => 'Every 2 minutes',
                'description'  => 'Retries pending or failed Google Calendar events (Approved Leaves and Service Credit Upload dates) from calendar_sync_queue when internet connectivity returns.'
            ],
        ];
    }

    /**
     * Idempotently ensure `job_logs`, `email_queue`, `system_job_settings`, and archiving columns exist.
     * Compatible with both MySQL 8.0 (Render/Aiven) and MariaDB 10.4 (XAMPP).
     */
    public static function ensureSchema(?PDO $pdo = null): void
    {
        static $initialized = false;
        if ($initialized) {
            return;
        }

        $pdo = $pdo ?? db();

        // 1. job_logs
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS job_logs (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                job_name VARCHAR(100) NOT NULL,
                trigger_type ENUM('scheduled', 'manual') NOT NULL DEFAULT 'scheduled',
                status ENUM('running', 'success', 'failed') NOT NULL DEFAULT 'running',
                records_processed INT NOT NULL DEFAULT 0,
                message TEXT NULL,
                error_details TEXT NULL,
                started_at DATETIME NOT NULL,
                finished_at DATETIME NULL,
                INDEX idx_job_logs_name_started (job_name, started_at),
                INDEX idx_job_logs_status (status),
                INDEX idx_job_logs_started (started_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 2. email_queue
        ensure_email_queue_table($pdo);

        // 3. system_job_settings
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS system_job_settings (
                setting_key VARCHAR(100) PRIMARY KEY,
                setting_value VARCHAR(255) NOT NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            INSERT IGNORE INTO system_job_settings (setting_key, setting_value)
            VALUES ('archive_retention_days', '90')
        ");

        // 4. Non-destructive archiving columns on leave_requests, service_credit_transactions, credit_upload_batches
        self::ensureArchiveColumnsOnTable($pdo, 'leave_requests', 'idx_leave_requests_archived', '(is_archived, status, end_datetime)');
        self::ensureArchiveColumnsOnTable($pdo, 'service_credit_transactions', 'idx_sc_tx_archived', '(is_archived, transaction_type, created_at)');
        self::ensureArchiveColumnsOnTable($pdo, 'credit_upload_batches', 'idx_sc_batches_archived', '(is_archived, uploaded_at)');

        // 5. Google Calendar sync columns and calendar_sync_queue table
        GoogleCalendarService::ensureSchema($pdo);

        $initialized = true;
    }

    private static function ensureArchiveColumnsOnTable(
        PDO $pdo,
        string $table,
        string $indexName,
        string $indexCols
    ): void {
        try {
            $colStmt = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE 'is_archived'");
            $hasIsArchived = $colStmt && $colStmt->fetch() !== false;

            if (!$hasIsArchived) {
                $pdo->exec("
                    ALTER TABLE `{$table}`
                    ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0,
                    ADD COLUMN archived_at DATETIME NULL DEFAULT NULL
                ");
            }

            $idxStmt = $pdo->query("SHOW INDEX FROM `{$table}` WHERE Key_name = " . $pdo->quote($indexName));
            $hasIdx = $idxStmt && $idxStmt->fetch() !== false;
            if (!$hasIdx) {
                $pdo->exec("CREATE INDEX `{$indexName}` ON `{$table}` {$indexCols}");
            }
        } catch (Throwable $e) {
            error_log("PERSYS JobManager schema check on {$table}: " . $e->getMessage());
        }
    }

    /**
     * Get the configured archive retention window in days (default: 90).
     */
    public function getArchiveRetentionDays(): int
    {
        try {
            $stmt = $this->pdo->prepare("
                SELECT setting_value
                FROM system_job_settings
                WHERE setting_key = 'archive_retention_days'
                LIMIT 1
            ");
            $stmt->execute();
            $val = $stmt->fetchColumn();
            if ($val !== false && is_numeric($val)) {
                return max(0, min(3650, (int) $val));
            }
        } catch (Throwable $ignore) {
        }
        return self::DEFAULT_RETENTION_DAYS;
    }

    /**
     * Update the archive retention window in days (0 to 3650 days; 0 allows immediate demo archiving).
     */
    public function setArchiveRetentionDays(int $days): int
    {
        $days = max(0, min(3650, $days));
        $stmt = $this->pdo->prepare("
            INSERT INTO system_job_settings (setting_key, setting_value, updated_at)
            VALUES ('archive_retention_days', ?, NOW())
            ON DUPLICATE KEY UPDATE
                setting_value = VALUES(setting_value),
                updated_at = NOW()
        ");
        $stmt->execute([(string) $days]);
        return $days;
    }

    /**
     * Execute a registered job with concurrency locking and full `job_logs` recording.
     *
     * @param string $jobName     One of the JOB_* constants.
     * @param string $triggerType 'scheduled' or 'manual'.
     * @return array<string, mixed>
     */
    public function runJob(string $jobName, string $triggerType = 'manual'): array
    {
        $definitions = self::getJobDefinitions();
        if (!isset($definitions[$jobName])) {
            throw new InvalidArgumentException("Unknown system job: {$jobName}");
        }

        $triggerType = ($triggerType === 'scheduled') ? 'scheduled' : 'manual';

        // Clear any stale 'running' logs older than 10 minutes
        $this->clearStaleRunningLogs($jobName);

        // Acquire exclusive concurrency lock (file lock + DB running check)
        $lockHandle = $this->acquireJobLock($jobName);
        if ($lockHandle === null) {
            return [
                'skipped'           => true,
                'job_name'          => $jobName,
                'display_name'      => $definitions[$jobName]['display_name'],
                'trigger_type'      => $triggerType,
                'status'            => 'running',
                'records_processed' => 0,
                'message'           => 'Job is already running in another process. Overlapping run skipped.'
            ];
        }

        $startedAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
        $logId = $this->insertRunningLog($jobName, $triggerType, $startedAt);

        try {
            $outcome = match ($jobName) {
                self::JOB_MONTHLY_REPORT       => $this->executeMonthlyReportGenerator(),
                self::JOB_AUTO_ARCHIVE         => $this->executeAutoArchiveHistory(),
                self::JOB_LEAVE_DIGEST         => $this->executePendingLeaveReminderDigest(),
                self::JOB_EMAIL_QUEUE          => $this->executeEmailQueueWorker(),
                self::JOB_DB_BACKUP            => $this->executeAutomatedDatabaseBackup(),
                self::JOB_GOOGLE_CALENDAR_SYNC => $this->executeGoogleCalendarSync(),
            };

            $recordsProcessed = (int) ($outcome['records_processed'] ?? 0);
            $message = (string) ($outcome['message'] ?? 'Job completed successfully.');
            $finishedAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');

            $this->finalizeJobLog($logId, 'success', $recordsProcessed, $message, null, $finishedAt);
            $this->setSettingValue('last_run_' . $jobName, $finishedAt);

            return [
                'id'                => $logId,
                'job_name'          => $jobName,
                'display_name'      => $definitions[$jobName]['display_name'],
                'trigger_type'      => $triggerType,
                'status'            => 'success',
                'records_processed' => $recordsProcessed,
                'message'           => $message,
                'error_details'     => null,
                'started_at'        => $startedAt,
                'finished_at'       => $finishedAt,
                'details'           => $outcome['details'] ?? null,
            ];
        } catch (Throwable $e) {
            $finishedAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
            $errorMsg = $e->getMessage();
            $summaryMsg = 'Job failed: ' . $errorMsg;

            $this->finalizeJobLog($logId, 'failed', 0, $summaryMsg, $errorMsg, $finishedAt);

            return [
                'id'                => $logId,
                'job_name'          => $jobName,
                'display_name'      => $definitions[$jobName]['display_name'],
                'trigger_type'      => $triggerType,
                'status'            => 'failed',
                'records_processed' => 0,
                'message'           => $summaryMsg,
                'error_details'     => $errorMsg,
                'started_at'        => $startedAt,
                'finished_at'       => $finishedAt,
            ];
        } finally {
            $this->releaseJobLock($lockHandle);
        }
    }

    /* =========================================================================
       EXISTING JOB: MONTHLY REPORT GENERATOR (1st of Month @ 1:00 AM)
       ========================================================================= */

    private function executeMonthlyReportGenerator(): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
        $prevMonthDt = $now->modify('first day of last month');
        $year  = (int) $prevMonthDt->format('Y');
        $month = (int) $prevMonthDt->format('n');
        $monthName = $prevMonthDt->format('F');
        $startDate = $prevMonthDt->format('Y-m-01');
        $endDate   = $prevMonthDt->format('Y-m-t');

        // Count active employees covered in Summary of Available Leave
        $empCount = (int) $this->pdo->query("SELECT COUNT(*) FROM employees")->fetchColumn();

        // Count approved leave requests overlapping previous month
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM leave_requests
            WHERE status = 'Approved'
              AND DATE(start_datetime) <= ?
              AND DATE(end_datetime) >= ?
        ");
        $stmt->execute([$endDate, $startDate]);
        $approvedLeaveCount = (int) $stmt->fetchColumn();

        $totalRecords = $empCount + $approvedLeaveCount;
        $msg = sprintf(
            'Prepared automated Monthly Reports for %s %d (%s to %s): %d employee balance summaries and %d approved leave records ready for Excel export.',
            $monthName,
            $year,
            $startDate,
            $endDate,
            $empCount,
            $approvedLeaveCount
        );

        return [
            'records_processed' => $totalRecords,
            'message'           => $msg,
            'details'           => [
                'report_month'          => $month,
                'report_year'           => $year,
                'month_name'            => $monthName,
                'start_date'            => $startDate,
                'end_date'              => $endDate,
                'employees_count'       => $empCount,
                'approved_leaves_count' => $approvedLeaveCount
            ]
        ];
    }

    /* =========================================================================
       JOB 1: AUTO-ARCHIVE FINALIZED HISTORY (1st of Month @ 2:00 AM)
       =========================================================================
       Rules:
       - Archive ONLY finalized Leave Requests ('Approved', 'Disapproved', 'Rejected')
         whose leave end date has already passed AND that are older than the
         configured retention period (default: 90 days).
       - NEVER archive 'Pending' leave requests.
       - Also archive finalized Service Credit Upload history logs older than
         the same retention period.
       - NEVER delete or recalculate an employee's current Service Credit balance.
    */
    private function executeAutoArchiveHistory(): array
    {
        $retentionDays = $this->getArchiveRetentionDays();

        $this->pdo->beginTransaction();
        try {
            // 1. Archive finalized Leave Requests whose end_datetime has passed AND are older than retentionDays
            // Note: When retentionDays === 0 (for demo testing), any finalized leave request whose end date has passed (<= today) is archived.
            if ($retentionDays === 0) {
                $leaveStmt = $this->pdo->prepare("
                    UPDATE leave_requests
                    SET is_archived = 1,
                        archived_at = NOW()
                    WHERE is_archived = 0
                      AND status IN ('Approved', 'Rejected', 'Disapproved')
                      AND DATE(end_datetime) <= CURDATE()
                ");
                $leaveStmt->execute();
            } else {
                $leaveStmt = $this->pdo->prepare("
                    UPDATE leave_requests
                    SET is_archived = 1,
                        archived_at = NOW()
                    WHERE is_archived = 0
                      AND status IN ('Approved', 'Rejected', 'Disapproved')
                      AND DATE(end_datetime) < CURDATE()
                      AND COALESCE(reviewed_at, end_datetime, date_filed) <= DATE_SUB(NOW(), INTERVAL ? DAY)
                ");
                $leaveStmt->execute([$retentionDays]);
            }
            $archivedLeaves = $leaveStmt->rowCount();

            // 2. Archive finalized Service Credit Upload transactions (EARNED history rows) older than retentionDays.
            // IMPORTANT: Row remains in `service_credit_transactions` with `is_archived = 1`, so all balance queries
            // (`SUM(EARNED) - SUM(DEDUCTED)`) remain 100% unchanged!
            if ($retentionDays === 0) {
                $scTxStmt = $this->pdo->prepare("
                    UPDATE service_credit_transactions
                    SET is_archived = 1,
                        archived_at = NOW()
                    WHERE is_archived = 0
                      AND transaction_type = 'EARNED'
                ");
                $scTxStmt->execute();

                $batchStmt = $this->pdo->prepare("
                    UPDATE credit_upload_batches
                    SET is_archived = 1,
                        archived_at = NOW()
                    WHERE is_archived = 0
                ");
                $batchStmt->execute();
            } else {
                $scTxStmt = $this->pdo->prepare("
                    UPDATE service_credit_transactions
                    SET is_archived = 1,
                        archived_at = NOW()
                    WHERE is_archived = 0
                      AND transaction_type = 'EARNED'
                      AND created_at <= DATE_SUB(NOW(), INTERVAL ? DAY)
                ");
                $scTxStmt->execute([$retentionDays]);

                $batchStmt = $this->pdo->prepare("
                    UPDATE credit_upload_batches
                    SET is_archived = 1,
                        archived_at = NOW()
                    WHERE is_archived = 0
                      AND uploaded_at <= DATE_SUB(NOW(), INTERVAL ? DAY)
                ");
                $batchStmt->execute([$retentionDays]);
            }
            $archivedScUploads = $scTxStmt->rowCount();

            $this->pdo->commit();

            $totalArchived = $archivedLeaves + $archivedScUploads;
            $msg = sprintf(
                'Archived %d record(s) older than %d day(s) (%d finalized leave request(s), %d service credit upload history log(s)). Active service credit balances were preserved.',
                $totalArchived,
                $retentionDays,
                $archivedLeaves,
                $archivedScUploads
            );

            return [
                'records_processed' => $totalArchived,
                'message'           => $msg,
                'details'           => [
                    'retention_days'          => $retentionDays,
                    'archived_leave_requests' => $archivedLeaves,
                    'archived_sc_uploads'     => $archivedScUploads,
                ]
            ];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /* =========================================================================
       JOB 2: PENDING LEAVE REMINDER DIGEST (Daily @ 8:00 AM)
       =========================================================================
       Rules:
       - Query all Leave Requests with status 'Pending' meeting at least one condition:
         1. Submitted and waiting unacted for 2 or more days, OR
         2. Leave start date is within the next 2 days, OR
         3. Leave start date has already passed without admin action.
       - Do NOT auto-expire, cancel, or change status.
       - If 0 requests match, log records_processed = 0 and send no email.
       - If >= 1 match, bundle into ONE single summary digest email per active Admin
         and enqueue via `email_queue`.
    */
    private function executePendingLeaveReminderDigest(): array
    {
        $stmt = $this->pdo->query("
            SELECT
                lr.leave_request_id,
                lr.request_number,
                lr.date_filed,
                lr.start_datetime,
                lr.end_datetime,
                lr.total_leave_days,
                DATEDIFF(CURDATE(), DATE(lr.date_filed)) AS days_pending,
                DATEDIFF(DATE(lr.start_datetime), CURDATE()) AS days_until_start,
                e.employee_number,
                CONCAT(
                    e.first_name,
                    CASE
                        WHEN e.middle_name IS NOT NULL AND e.middle_name <> ''
                        THEN CONCAT(' ', e.middle_name)
                        ELSE ''
                    END,
                    ' ',
                    e.last_name
                ) AS employee_name,
                lt.leave_type_name
            FROM leave_requests lr
            INNER JOIN employees e
                ON e.employee_id = lr.employee_id
            INNER JOIN leave_types lt
                ON lt.leave_type_id = lr.leave_type_id
            WHERE lr.status = 'Pending'
              AND (
                  DATEDIFF(CURDATE(), DATE(lr.date_filed)) >= 2
                  OR DATEDIFF(DATE(lr.start_datetime), CURDATE()) BETWEEN 0 AND 2
                  OR DATE(lr.start_datetime) < CURDATE()
              )
            ORDER BY
                DATE(lr.start_datetime) ASC,
                lr.date_filed ASC,
                lr.leave_request_id ASC
        ");

        $matchingRequests = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $matchCount = count($matchingRequests);

        if ($matchCount === 0) {
            return [
                'records_processed' => 0,
                'message'           => '0 pending leave requests matched reminder criteria. No digest email sent.'
            ];
        }

        // Fetch all active Admin accounts with valid email addresses
        $adminStmt = $this->pdo->query("
            SELECT DISTINCT
                e.deped_email,
                CONCAT(e.first_name, ' ', e.last_name) AS admin_name
            FROM accounts a
            INNER JOIN employees e
                ON e.employee_id = a.employee_id
            WHERE a.is_active = 1
              AND a.role_id = 1
              AND e.deped_email IS NOT NULL
              AND TRIM(e.deped_email) <> ''
        ");
        $admins = $adminStmt->fetchAll(PDO::FETCH_ASSOC);

        // Deduplicate by email address so an admin with multiple accounts gets strictly ONE digest email
        $uniqueAdmins = [];
        foreach ($admins as $adm) {
            $email = strtolower(trim((string) ($adm['deped_email'] ?? '')));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $uniqueAdmins[$email] = [
                    'email' => trim((string) $adm['deped_email']),
                    'name'  => trim((string) ($adm['admin_name'] ?? 'Administrator'))
                ];
            }
        }

        // Build plain-text and HTML summary tables
        $textLines = [];
        $htmlRows  = [];

        foreach ($matchingRequests as $req) {
            $reqNo    = (string) ($req['request_number'] ?: ('#' . $req['leave_request_id']));
            $empName  = trim((string) ($req['employee_name'] ?? 'Employee'));
            $typeName = (string) ($req['leave_type_name'] ?? 'Leave');
            $startYmd = substr((string) ($req['start_datetime'] ?? ''), 0, 10);
            $endYmd   = substr((string) ($req['end_datetime'] ?? ''), 0, 10);
            $datesFmt = ($startYmd === $endYmd) ? $startYmd : "{$startYmd} to {$endYmd}";
            $daysPend = max(0, (int) ($req['days_pending'] ?? 0));
            $untilSt  = (int) ($req['days_until_start'] ?? 0);

            $urgencyNotes = [];
            if ($daysPend >= 2) {
                $urgencyNotes[] = "Waiting {$daysPend} days";
            }
            if ($untilSt < 0) {
                $urgencyNotes[] = 'Start date passed (' . abs($untilSt) . 'd ago)';
            } elseif ($untilSt === 0) {
                $urgencyNotes[] = 'Starts today';
            } elseif ($untilSt <= 2) {
                $urgencyNotes[] = "Starts in {$untilSt} day(s)";
            }
            $urgencyLabel = !empty($urgencyNotes) ? implode(' • ', $urgencyNotes) : "{$daysPend} day(s) pending";

            $textLines[] = sprintf(
                "- [%s] %s | %s | Dates: %s | Pending: %d day(s) (%s)",
                $reqNo,
                $empName,
                $typeName,
                $datesFmt,
                $daysPend,
                $urgencyLabel
            );

            $safeReqNo   = htmlspecialchars($reqNo, ENT_QUOTES, 'UTF-8');
            $safeName    = htmlspecialchars($empName, ENT_QUOTES, 'UTF-8');
            $safeType    = htmlspecialchars($typeName, ENT_QUOTES, 'UTF-8');
            $safeDates   = htmlspecialchars($datesFmt, ENT_QUOTES, 'UTF-8');
            $safeUrgency = htmlspecialchars($urgencyLabel, ENT_QUOTES, 'UTF-8');

            $htmlRows[] = <<<HTML
<tr>
  <td style="padding: 9px 10px; border-bottom: 1px solid #ece7f8; font-weight: 700; color: #2D0057;">{$safeReqNo}</td>
  <td style="padding: 9px 10px; border-bottom: 1px solid #ece7f8;">{$safeName}</td>
  <td style="padding: 9px 10px; border-bottom: 1px solid #ece7f8;">{$safeType}</td>
  <td style="padding: 9px 10px; border-bottom: 1px solid #ece7f8;">{$safeDates}</td>
  <td style="padding: 9px 10px; border-bottom: 1px solid #ece7f8; text-align: center;">{$daysPend}d</td>
  <td style="padding: 9px 10px; border-bottom: 1px solid #ece7f8; color: #92400E; font-weight: 600;">{$safeUrgency}</td>
</tr>
HTML;
        }

        $subject = sprintf(
            'PERSYS Daily Digest: %d Pending Leave Request(s) Require Review',
            $matchCount
        );
        $htmlRowsCombined = implode("\n", $htmlRows);
        $textRowsCombined = implode("\n", $textLines);

        $queuedAdmins = 0;
        foreach ($uniqueAdmins as $admin) {
            $adminName = $admin['name'] !== '' ? $admin['name'] : 'Administrator';
            $safeAdmin = htmlspecialchars($adminName, ENT_QUOTES, 'UTF-8');

            $bodyText =
                "Hello {$adminName},\n\n" .
                "There are currently {$matchCount} pending leave request(s) in PERSYS that require your review (waiting 2+ days or starting soon/overdue):\n\n" .
                $textRowsCombined . "\n\n" .
                "Please log in to the PERSYS Admin Leave Request tab to review and process these applications.\n\n" .
                "Thank you,\n" .
                "PERSYS – Personnel Information Management System";

            $bodyHtml = <<<HTML
<div style="font-family: Arial, sans-serif; max-width: 720px; margin: 0 auto; border: 1px solid #e5dff5; border-radius: 12px; overflow: hidden;">
  <div style="background: #2D0057; color: #ffffff; padding: 18px 24px;">
    <h2 style="margin: 0; font-size: 18px; color: #F5C518;">PERSYS — Pending Leave Reminder Digest ({$matchCount})</h2>
  </div>
  <div style="padding: 22px 24px; color: #1f2937; line-height: 1.6;">
    <p style="margin-top: 0;">Hello <strong>{$safeAdmin}</strong>,</p>
    <p>You have <strong>{$matchCount}</strong> pending leave request(s) in PERSYS that require your attention:</p>
    <table style="width: 100%; border-collapse: collapse; font-size: 13px; margin: 16px 0;">
      <thead>
        <tr style="background: #f3e8ff; color: #2D0057; text-align: left;">
          <th style="padding: 9px 10px;">Request #</th>
          <th style="padding: 9px 10px;">Employee</th>
          <th style="padding: 9px 10px;">Leave Type</th>
          <th style="padding: 9px 10px;">Inclusive Dates</th>
          <th style="padding: 9px 10px; text-align: center;">Days Pending</th>
          <th style="padding: 9px 10px;">Attention Note</th>
        </tr>
      </thead>
      <tbody>
        {$htmlRowsCombined}
      </tbody>
    </table>
    <p>Please log in to the <strong>PERSYS Admin &gt; Leave Request</strong> tab to review and take action on these requests.</p>
    <p style="margin-bottom: 0; color: #6b7280; font-size: 12px;">Thank you,<br><strong>PERSYS – Personnel Information Management System</strong></p>
  </div>
</div>
HTML;

            if (enqueueEmail($admin['email'], $subject, $bodyHtml, $bodyText) !== null) {
                $queuedAdmins++;
            }
        }

        $msg = sprintf(
            'Found %d pending leave request(s) requiring attention. Enqueued %d summary digest email(s) to active administrator(s).',
            $matchCount,
            $queuedAdmins
        );

        return [
            'records_processed' => $matchCount,
            'message'           => $msg,
            'details'           => [
                'matching_requests' => $matchCount,
                'digests_enqueued'  => $queuedAdmins
            ]
        ];
    }

    /* =========================================================================
       JOB 3: EMAIL QUEUE & AUTO-RETRY (Every 2 Minutes)
       =========================================================================
       Rules:
       - Pick up a batch (up to 15 records) where status = 'pending' and
         (next_retry_at IS NULL OR next_retry_at <= NOW()).
       - Mark each record 'processing' before sending via Gmail SMTP.
       - On success: status = 'sent', sent_at = NOW().
       - On failure: increment attempts, save last_error, and if attempts < max_attempts,
         revert to 'pending' with progressive backoff (+5m, +15m, +30m, +60m);
         otherwise mark 'failed'.
    */
    private function executeEmailQueueWorker(): array
    {
        // Recover any stuck 'processing' rows older than 10 minutes
        $this->pdo->exec("
            UPDATE email_queue
            SET status = 'pending'
            WHERE status = 'processing'
              AND created_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)
        ");

        $limit = self::EMAIL_BATCH_LIMIT;
        $stmt = $this->pdo->query("
            SELECT
                id,
                recipient_email,
                subject,
                body_html,
                body_text,
                attempts,
                max_attempts
            FROM email_queue
            WHERE status = 'pending'
              AND (next_retry_at IS NULL OR next_retry_at <= NOW())
            ORDER BY id ASC
            LIMIT {$limit}
        ");

        $batch = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($batch)) {
            return [
                'records_processed' => 0,
                'message'           => 'Email queue is empty (0 pending emails ready to send).'
            ];
        }

        $claimStmt = $this->pdo->prepare("
            UPDATE email_queue
            SET status = 'processing'
            WHERE id = ?
              AND status = 'pending'
        ");

        $sentStmt = $this->pdo->prepare("
            UPDATE email_queue
            SET status = 'sent',
                attempts = ?,
                last_error = NULL,
                next_retry_at = NULL,
                sent_at = NOW()
            WHERE id = ?
        ");

        $retryStmt = $this->pdo->prepare("
            UPDATE email_queue
            SET status = 'pending',
                attempts = ?,
                last_error = ?,
                next_retry_at = DATE_ADD(NOW(), INTERVAL ? MINUTE)
            WHERE id = ?
        ");

        $failStmt = $this->pdo->prepare("
            UPDATE email_queue
            SET status = 'failed',
                attempts = ?,
                last_error = ?,
                next_retry_at = NULL
            WHERE id = ?
        ");

        // Progressive backoff intervals in minutes: 1st fail -> +5m, 2nd -> +15m, 3rd -> +30m, 4th+ -> +60m
        $backoffMinutes = [
            1 => 5,
            2 => 15,
            3 => 30,
            4 => 60,
        ];

        $processedCount = 0;
        $sentCount      = 0;
        $retriedCount   = 0;
        $failedCount    = 0;

        foreach ($batch as $item) {
            $queueId = (int) $item['id'];

            // Atomically claim the row as 'processing'
            $claimStmt->execute([$queueId]);
            if ($claimStmt->rowCount() !== 1) {
                continue;
            }

            $processedCount++;
            $newAttempts = ((int) $item['attempts']) + 1;
            $maxAttempts = max(1, (int) ($item['max_attempts'] ?? 5));

            $sendResult = send_raw_smtp_email(
                (string) $item['recipient_email'],
                (string) $item['subject'],
                $item['body_html'] !== null ? (string) $item['body_html'] : null,
                $item['body_text'] !== null ? (string) $item['body_text'] : null
            );

            if ($sendResult['success']) {
                $sentStmt->execute([$newAttempts, $queueId]);
                $sentCount++;
            } else {
                $errText = (string) ($sendResult['error'] ?? 'Unknown SMTP error');
                if ($newAttempts < $maxAttempts) {
                    $delayMins = $backoffMinutes[$newAttempts] ?? 60;
                    $retryStmt->execute([$newAttempts, $errText, $delayMins, $queueId]);
                    $retriedCount++;
                } else {
                    $failStmt->execute([$newAttempts, $errText, $queueId]);
                    $failedCount++;
                }
            }
        }

        $msg = sprintf(
            'Processed %d queued email(s): %d sent, %d scheduled for auto-retry, %d permanently failed.',
            $processedCount,
            $sentCount,
            $retriedCount,
            $failedCount
        );

        return [
            'records_processed' => $processedCount,
            'message'           => $msg,
            'details'           => [
                'processed' => $processedCount,
                'sent'      => $sentCount,
                'retried'   => $retriedCount,
                'failed'    => $failedCount
            ]
        ];
    }

    /* =========================================================================
       JOB 4: AUTOMATED DATABASE BACKUP (Weekends @ 2:00 AM)
       =========================================================================
       Rules:
       - Export a timestamped .sql dump (persys_backup_YYYY-MM-DD_HH-mm-ss.sql)
         into backups/ outside any publicly served folder.
       - Support configuring mysqldump binary path via environment variable
         (with sensible default fallback + PDO SQL dump fallback if binary is absent).
       - Automatic backup rotation: keep only the latest 30 .sql backup files.
       - Verify the generated file exists and is non-empty before logging success.
    */
    private function executeAutomatedDatabaseBackup(): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
        $filename = 'persys_backup_' . $now->format('Y-m-d_H-i-s') . '.sql';
        $targetPath = $this->backupDir . DIRECTORY_SEPARATOR . $filename;

        $mysqldumpBin = $this->resolveMysqldumpBinary();
        $usedMethod = 'mysqldump';
        $tablesCount = 0;

        $dumpSucceeded = false;
        $dumpError = null;

        if ($mysqldumpBin !== null && function_exists('exec')) {
            $host = getenv('DB_HOST') ?: persys_env('DB_HOST', 'localhost');
            $port = getenv('DB_PORT') ?: persys_env('DB_PORT', '3306');
            $dbName = getenv('DB_NAME') ?: persys_env('DB_NAME', 'db_persys');
            $user = getenv('DB_USER') ?: persys_env('DB_USER', 'root');
            $pass = getenv('DB_PASSWORD');
            if ($pass === false) {
                $pass = persys_env('DB_PASSWORD', '');
            }
            $sslCa = getenv('DB_SSL_CA') ?: persys_env('DB_SSL_CA', '');

            // Create a temporary MySQL defaults-extra-file so password is never exposed on the command line
            $cnfPath = $this->lockDir . DIRECTORY_SEPARATOR . 'mysqldump_' . uniqid('', true) . '.cnf';
            $cnfLines = [
                '[client]',
                'host=' . $host,
                'port=' . $port,
                'user=' . $user,
                'password="' . addcslashes((string) $pass, '"\\') . '"',
            ];
            if ($sslCa !== '' && file_exists($sslCa)) {
                $cnfLines[] = 'ssl-ca="' . addcslashes($sslCa, '"\\') . '"';
            }
            @file_put_contents($cnfPath, implode("\n", $cnfLines) . "\n");
            @chmod($cnfPath, 0600);

            try {
                $cmd = sprintf(
                    '%s --defaults-extra-file=%s --single-transaction --routines --triggers --hex-blob --result-file=%s %s 2>&1',
                    escapeshellarg($mysqldumpBin),
                    escapeshellarg($cnfPath),
                    escapeshellarg($targetPath),
                    escapeshellarg($dbName)
                );

                $outputLines = [];
                $exitCode = 1;
                @exec($cmd, $outputLines, $exitCode);

                clearstatcache(true, $targetPath);
                if ($exitCode === 0 && is_file($targetPath) && (int) @filesize($targetPath) > 0) {
                    $dumpSucceeded = true;
                    $tablesStmt = $this->pdo->query('SHOW TABLES');
                    $tablesCount = $tablesStmt ? count($tablesStmt->fetchAll(PDO::FETCH_COLUMN)) : 1;
                } else {
                    $dumpError = trim(implode("\n", $outputLines)) ?: "mysqldump exited with code {$exitCode}";
                    if (is_file($targetPath)) {
                        @unlink($targetPath);
                    }
                }
            } finally {
                if (is_file($cnfPath)) {
                    @unlink($cnfPath);
                }
            }
        }

        // Clean PDO SQL dump fallback if mysqldump binary is not installed in the container or failed
        if (!$dumpSucceeded) {
            $usedMethod = 'PDO SQL Dump Generator';
            $tablesCount = $this->generatePdoSqlBackup($targetPath);
            $dumpSucceeded = true;
        }

        clearstatcache(true, $targetPath);
        if (!is_file($targetPath) || (int) @filesize($targetPath) <= 0) {
            throw new RuntimeException(
                'Database backup file verification failed (file missing or 0 bytes).' .
                ($dumpError ? " Details: {$dumpError}" : '')
            );
        }

        $fileSizeBytes = (int) @filesize($targetPath);
        $removedOldCount = $this->rotateBackupFiles(self::MAX_BACKUP_FILES);

        $sizeKb = round($fileSizeBytes / 1024, 1);
        $msg = sprintf(
            'Created database backup "%s" (%.1f KB, %d table(s) via %s). Rotation kept latest %d backups (%d older file(s) removed).',
            $filename,
            $sizeKb,
            $tablesCount,
            $usedMethod,
            self::MAX_BACKUP_FILES,
            $removedOldCount
        );

        return [
            'records_processed' => $tablesCount,
            'message'           => $msg,
            'details'           => [
                'file_name'       => $filename,
                'file_size_bytes' => $fileSizeBytes,
                'tables_exported' => $tablesCount,
                'method'          => $usedMethod,
                'rotated_removed' => $removedOldCount
            ]
        ];
    }

    /**
     * Resolve `mysqldump` binary path from MYSQLDUMP_PATH env var or standard Windows/Linux paths.
     */
    private function resolveMysqldumpBinary(): ?string
    {
        $configured = persys_env('MYSQLDUMP_PATH');
        if ($configured !== '' && is_file($configured)) {
            return $configured;
        }

        $candidates = [
            'C:\\xampp\\mysql\\bin\\mysqldump.exe',
            '/usr/bin/mysqldump',
            '/usr/local/bin/mysqldump',
            '/usr/bin/mariadb-dump',
        ];

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Pure-PHP PDO SQL dump generator fallback so backups succeed 100% of the time
     * even inside minimal Docker containers without `mysqldump` installed.
     */
    private function generatePdoSqlBackup(string $targetPath): int
    {
        $fp = @fopen($targetPath, 'wb');
        if ($fp === false) {
            throw new RuntimeException('Unable to open backup destination file for writing: ' . $targetPath);
        }

        try {
            $tables = $this->pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
            $tableCount = count($tables);

            $header = "-- ============================================================================\n"
                    . "-- PERSYS Automated MySQL Database Backup\n"
                    . "-- Generated At: " . date('Y-m-d H:i:s P') . "\n"
                    . "-- Tables: {$tableCount}\n"
                    . "-- ============================================================================\n\n"
                    . "SET NAMES utf8mb4;\n"
                    . "SET FOREIGN_KEY_CHECKS = 0;\n"
                    . "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n";
            fwrite($fp, $header);

            foreach ($tables as $tRow) {
                $table = (string) $tRow[0];
                $createStmt = $this->pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_ASSOC);
                $createSql = (string) ($createStmt['Create Table'] ?? array_values($createStmt)[1] ?? '');

                fwrite($fp, "-- --------------------------------------------------------\n");
                fwrite($fp, "-- Table structure for `{$table}`\n");
                fwrite($fp, "-- --------------------------------------------------------\n");
                fwrite($fp, "DROP TABLE IF EXISTS `{$table}`;\n");
                fwrite($fp, $createSql . ";\n\n");

                $rowsStmt = $this->pdo->query("SELECT * FROM `{$table}`");
                $firstRow = $rowsStmt ? $rowsStmt->fetch(PDO::FETCH_ASSOC) : false;

                if ($firstRow !== false) {
                    $cols = array_map(static fn(string $c): string => "`{$c}`", array_keys($firstRow));
                    $colList = implode(', ', $cols);

                    fwrite($fp, "-- Dumping data for table `{$table}`\n");
                    $batchValues = [];
                    $row = $firstRow;

                    while ($row !== false) {
                        $escapedVals = [];
                        foreach ($row as $val) {
                            if ($val === null) {
                                $escapedVals[] = 'NULL';
                            } elseif (is_int($val) || is_float($val)) {
                                $escapedVals[] = (string) $val;
                            } else {
                                $escapedVals[] = $this->pdo->quote((string) $val);
                            }
                        }
                        $batchValues[] = '(' . implode(', ', $escapedVals) . ')';

                        if (count($batchValues) >= 100) {
                            fwrite($fp, "INSERT INTO `{$table}` ({$colList}) VALUES\n" . implode(",\n", $batchValues) . ";\n");
                            $batchValues = [];
                        }

                        $row = $rowsStmt->fetch(PDO::FETCH_ASSOC);
                    }

                    if (!empty($batchValues)) {
                        fwrite($fp, "INSERT INTO `{$table}` ({$colList}) VALUES\n" . implode(",\n", $batchValues) . ";\n");
                    }
                    fwrite($fp, "\n");
                }
            }

            fwrite($fp, "SET FOREIGN_KEY_CHECKS = 1;\n");
            fflush($fp);
            fclose($fp);

            return $tableCount;
        } catch (Throwable $e) {
            @fclose($fp);
            if (is_file($targetPath)) {
                @unlink($targetPath);
            }
            throw $e;
        }
    }

    /**
     * Keep only the latest $keepCount .sql backup files in $this->backupDir.
     */
    private function rotateBackupFiles(int $keepCount = 30): int
    {
        $files = glob($this->backupDir . DIRECTORY_SEPARATOR . 'persys_backup_*.sql');
        if (!is_array($files) || count($files) <= $keepCount) {
            return 0;
        }

        // Sort newest first by modification time & filename
        usort($files, static function (string $a, string $b): int {
            $mtimeDiff = (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0);
            if ($mtimeDiff !== 0) {
                return $mtimeDiff;
            }
            return strcmp(basename($b), basename($a));
        });

        $toRemove = array_slice($files, $keepCount);
        $removed = 0;
        foreach ($toRemove as $oldFile) {
            if (@unlink($oldFile)) {
                $removed++;
            }
        }

        return $removed;
    }

    /* =========================================================================
       SCHEDULER EVALUATION (Runs due scheduled jobs automatically)
       ========================================================================= */

    /**
     * Evaluate all 5 jobs against their schedule and execute any that are due.
     *
     * @return array<int, array<string, mixed>>
     */
    public function runDueScheduledJobs(): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
        $results = [];

        // 1. Job 3: Email Queue & Auto-Retry — Every 2 minutes
        if ($this->isIntervalDue(self::JOB_EMAIL_QUEUE, 120, $now)) {
            $results[] = $this->runJob(self::JOB_EMAIL_QUEUE, 'scheduled');
        }

        // 2. Existing Job: Monthly Report Generator — 1st of month at/after 01:00 AM
        if ((int) $now->format('j') === 1 && (int) $now->format('G') >= 1) {
            if (!$this->hasJobRunSuccessfullySince(self::JOB_MONTHLY_REPORT, $now->format('Y-m-01 00:00:00'))) {
                $results[] = $this->runJob(self::JOB_MONTHLY_REPORT, 'scheduled');
            }
        }

        // 3. Job 1: Auto-Archive Finalized History — 1st of month at/after 02:00 AM
        if ((int) $now->format('j') === 1 && (int) $now->format('G') >= 2) {
            if (!$this->hasJobRunSuccessfullySince(self::JOB_AUTO_ARCHIVE, $now->format('Y-m-01 00:00:00'))) {
                $results[] = $this->runJob(self::JOB_AUTO_ARCHIVE, 'scheduled');
            }
        }

        // 4. Job 2: Pending Leave Reminder Digest — Daily at/after 08:00 AM
        if ((int) $now->format('G') >= 8) {
            if (!$this->hasJobRunSuccessfullySince(self::JOB_LEAVE_DIGEST, $now->format('Y-m-d 00:00:00'))) {
                $results[] = $this->runJob(self::JOB_LEAVE_DIGEST, 'scheduled');
            }
        }

        // 5. Job 4: Automated Database Backup — Weekends (Sat=6, Sun=7) at/after 02:00 AM
        $dayOfWeek = (int) $now->format('N');
        if (($dayOfWeek === 6 || $dayOfWeek === 7) && (int) $now->format('G') >= 2) {
            if (!$this->hasJobRunSuccessfullySince(self::JOB_DB_BACKUP, $now->format('Y-m-d 00:00:00'))) {
                $results[] = $this->runJob(self::JOB_DB_BACKUP, 'scheduled');
            }
        }

        // 6. Job 5: Google Calendar Queue Sync — Every 2 minutes
        if ($this->isIntervalDue(self::JOB_GOOGLE_CALENDAR_SYNC, 120, $now)) {
            $results[] = $this->runJob(self::JOB_GOOGLE_CALENDAR_SYNC, 'scheduled');
        }

        return $results;
    }

    /**
     * Execute Google Calendar Queue Sync job (`calendar_sync_queue`).
     */
    private function executeGoogleCalendarSync(): array
    {
        $calService = new GoogleCalendarService($this->pdo);
        $res = $calService->processPendingQueue(25);

        return [
            'records_processed' => (int) ($res['processed'] ?? 0),
            'message'           => (string) ($res['message'] ?? 'Google Calendar queue sync completed.'),
            'details'           => $res,
        ];
    }

    private function isIntervalDue(string $jobName, int $intervalSeconds, DateTimeImmutable $now): bool
    {
        $stmt = $this->pdo->prepare("
            SELECT started_at
            FROM job_logs
            WHERE job_name = ?
            ORDER BY started_at DESC, id DESC
            LIMIT 1
        ");
        $stmt->execute([$jobName]);
        $lastStarted = $stmt->fetchColumn();
        if ($lastStarted === false || !$lastStarted) {
            return true;
        }

        $lastTs = strtotime((string) $lastStarted);
        if ($lastTs === false) {
            return true;
        }

        return ($now->getTimestamp() - $lastTs) >= $intervalSeconds;
    }

    private function hasJobRunSuccessfullySince(string $jobName, string $sinceDatetime): bool
    {
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM job_logs
            WHERE job_name = ?
              AND status = 'success'
              AND started_at >= ?
        ");
        $stmt->execute([$jobName, $sinceDatetime]);
        return ((int) $stmt->fetchColumn()) > 0;
    }

    /* =========================================================================
       DASHBOARD & SETTINGS DATA QUERYING
       ========================================================================= */

    /**
     * Get the complete System Jobs & Logs overview for Admin Settings.
     */
    public function getJobsOverview(
        int $page = 1,
        int $perPage = 10,
        ?string $jobFilter = null,
        ?string $statusFilter = null
    ): array {
        $definitions = self::getJobDefinitions();
        $jobsSummary = [];

        foreach ($definitions as $jobKey => $meta) {
            $stmt = $this->pdo->prepare("
                SELECT
                    id,
                    trigger_type,
                    status,
                    records_processed,
                    message,
                    error_details,
                    started_at,
                    finished_at
                FROM job_logs
                WHERE job_name = ?
                ORDER BY started_at DESC, id DESC
                LIMIT 1
            ");
            $stmt->execute([$jobKey]);
            $lastLog = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

            $jobsSummary[] = [
                'job_name'          => $jobKey,
                'display_name'      => $meta['display_name'],
                'schedule'          => $meta['schedule'],
                'description'       => $meta['description'],
                'last_run_time'     => $lastLog ? ($lastLog['finished_at'] ?: $lastLog['started_at']) : null,
                'last_status'       => $lastLog ? $lastLog['status'] : null,
                'last_trigger_type' => $lastLog ? $lastLog['trigger_type'] : null,
                'records_processed' => $lastLog ? (int) $lastLog['records_processed'] : null,
                'last_message'      => $lastLog ? $lastLog['message'] : null,
            ];
        }

        // Paginated job_logs query
        $page = max(1, $page);
        $perPage = in_array($perPage, [5, 10, 20, 50], true) ? $perPage : 10;

        $whereClauses = [];
        $params = [];

        if ($jobFilter !== null && trim($jobFilter) !== '' && strtolower(trim($jobFilter)) !== 'all') {
            $whereClauses[] = 'job_name = ?';
            $params[] = trim($jobFilter);
        }

        if ($statusFilter !== null && trim($statusFilter) !== '' && strtolower(trim($statusFilter)) !== 'all') {
            $whereClauses[] = 'status = ?';
            $params[] = strtolower(trim($statusFilter));
        }

        $whereSql = !empty($whereClauses) ? ('WHERE ' . implode(' AND ', $whereClauses)) : '';

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM job_logs {$whereSql}");
        $countStmt->execute($params);
        $totalLogs = (int) $countStmt->fetchColumn();

        $totalPages = max(1, (int) ceil($totalLogs / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $logsStmt = $this->pdo->prepare("
            SELECT
                id,
                job_name,
                trigger_type,
                status,
                records_processed,
                message,
                error_details,
                started_at,
                finished_at
            FROM job_logs
            {$whereSql}
            ORDER BY started_at DESC, id DESC
            LIMIT {$perPage} OFFSET {$offset}
        ");
        $logsStmt->execute($params);
        $rawLogs = $logsStmt->fetchAll(PDO::FETCH_ASSOC);

        $formattedLogs = [];
        foreach ($rawLogs as $row) {
            $jKey = (string) $row['job_name'];
            $formattedLogs[] = [
                'id'                => (int) $row['id'],
                'job_name'          => $jKey,
                'display_name'      => $definitions[$jKey]['display_name'] ?? $jKey,
                'trigger_type'      => (string) $row['trigger_type'],
                'status'            => (string) $row['status'],
                'records_processed' => (int) $row['records_processed'],
                'message'           => (string) ($row['message'] ?? ''),
                'error_details'     => $row['error_details'] !== null ? (string) $row['error_details'] : null,
                'started_at'        => (string) $row['started_at'],
                'finished_at'       => $row['finished_at'] !== null ? (string) $row['finished_at'] : null,
            ];
        }

        // Email queue quick stats
        $queueStats = [
            'pending'    => 0,
            'processing' => 0,
            'sent'       => 0,
            'failed'     => 0,
        ];
        try {
            $qStmt = $this->pdo->query("
                SELECT status, COUNT(*) AS cnt
                FROM email_queue
                GROUP BY status
            ");
            foreach ($qStmt->fetchAll(PDO::FETCH_ASSOC) as $qRow) {
                $st = strtolower((string) $qRow['status']);
                if (isset($queueStats[$st])) {
                    $queueStats[$st] = (int) $qRow['cnt'];
                }
            }
        } catch (Throwable $ignore) {
        }

        // Count existing SQL backups
        $backupFiles = glob($this->backupDir . DIRECTORY_SEPARATOR . 'persys_backup_*.sql');
        $backupCount = is_array($backupFiles) ? count($backupFiles) : 0;

        // Google Calendar sync status
        $calendarSyncStatus = (new GoogleCalendarService($this->pdo))->getSyncStatus();

        return [
            'archive_retention_days' => $this->getArchiveRetentionDays(),
            'jobs'                   => $jobsSummary,
            'email_queue_stats'      => $queueStats,
            'backup_files_count'     => $backupCount,
            'calendar_sync_status'   => $calendarSyncStatus,
            'logs'                   => [
                'items'       => $formattedLogs,
                'total'       => $totalLogs,
                'page'        => $page,
                'per_page'    => $perPage,
                'total_pages' => $totalPages,
            ]
        ];
    }

    /* =========================================================================
       INTERNAL HELPERS: LOCKING, LOGGING, & DIRECTORIES
       ========================================================================= */

    private function clearStaleRunningLogs(string $jobName): void
    {
        try {
            $stmt = $this->pdo->prepare("
                UPDATE job_logs
                SET status = 'failed',
                    error_details = 'Job timed out or was interrupted before completion.',
                    finished_at = NOW()
                WHERE job_name = ?
                  AND status = 'running'
                  AND started_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)
            ");
            $stmt->execute([$jobName]);
        } catch (Throwable $ignore) {
        }
    }

    /**
     * Acquire a non-blocking exclusive lock for $jobName.
     *
     * @return resource|null
     */
    private function acquireJobLock(string $jobName)
    {
        // Check database for an active running log within the last 10 minutes
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM job_logs
            WHERE job_name = ?
              AND status = 'running'
              AND started_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)
        ");
        $stmt->execute([$jobName]);
        if (((int) $stmt->fetchColumn()) > 0) {
            return null;
        }

        $safeKey = preg_replace('/[^a-zA-Z0-9_-]/', '_', $jobName);
        $lockPath = $this->lockDir . DIRECTORY_SEPARATOR . $safeKey . '.lock';
        $fp = @fopen($lockPath, 'c+');
        if ($fp === false) {
            return null;
        }

        if (!@flock($fp, LOCK_EX | LOCK_NB)) {
            @fclose($fp);
            return null;
        }

        return $fp;
    }

    /**
     * @param resource|null $lockHandle
     */
    private function releaseJobLock($lockHandle): void
    {
        if (is_resource($lockHandle)) {
            @flock($lockHandle, LOCK_UN);
            @fclose($lockHandle);
        }
    }

    private function insertRunningLog(string $jobName, string $triggerType, string $startedAt): int
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO job_logs (
                job_name,
                trigger_type,
                status,
                records_processed,
                message,
                error_details,
                started_at,
                finished_at
            ) VALUES (?, ?, 'running', 0, 'Job execution in progress...', NULL, ?, NULL)
        ");
        $stmt->execute([$jobName, $triggerType, $startedAt]);
        return (int) $this->pdo->lastInsertId();
    }

    private function finalizeJobLog(
        int $logId,
        string $status,
        int $recordsProcessed,
        string $message,
        ?string $errorDetails,
        string $finishedAt
    ): void {
        $stmt = $this->pdo->prepare("
            UPDATE job_logs
            SET status = ?,
                records_processed = ?,
                message = ?,
                error_details = ?,
                finished_at = ?
            WHERE id = ?
        ");
        $stmt->execute([
            $status,
            $recordsProcessed,
            $message,
            $errorDetails,
            $finishedAt,
            $logId
        ]);
    }

    private function setSettingValue(string $key, string $value): void
    {
        try {
            $stmt = $this->pdo->prepare("
                INSERT INTO system_job_settings (setting_key, setting_value, updated_at)
                VALUES (?, ?, NOW())
                ON DUPLICATE KEY UPDATE
                    setting_value = VALUES(setting_value),
                    updated_at = NOW()
            ");
            $stmt->execute([$key, $value]);
        } catch (Throwable $ignore) {
        }
    }

    private function resolveWritableDir(string $primaryDir, string $fallbackFolderName): string
    {
        if (!is_dir($primaryDir)) {
            @mkdir($primaryDir, 0775, true);
        }

        if (is_dir($primaryDir)) {
            @chmod($primaryDir, 0775);
            $probe = $primaryDir . DIRECTORY_SEPARATOR . '.write_probe';
            if (@file_put_contents($probe, 'ok') !== false) {
                @unlink($probe);
                return $primaryDir;
            }
        }

        $fallbackDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . $fallbackFolderName;
        if (!is_dir($fallbackDir)) {
            @mkdir($fallbackDir, 0775, true);
        }
        return $fallbackDir;
    }

    private function protectDirectory(string $dir): void
    {
        $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!file_exists($htaccess)) {
            $content = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";
            @file_put_contents($htaccess, $content);
        }

        $index = $dir . DIRECTORY_SEPARATOR . 'index.php';
        if (!file_exists($index)) {
            @file_put_contents($index, "<?php\nhttp_response_code(403);\nexit('Forbidden');\n");
        }
    }
}
