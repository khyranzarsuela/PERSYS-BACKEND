<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/mailer.php';
if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

/**
 * GoogleCalendarService
 * ---------------------
 * Global Read-Only Google Calendar API v3 Integration for PERSYS.
 *
 * Features:
 *   - Strictly Backend-Driven: Service Account writes Approved Leave Requests
 *     and Manual Service Credit Upload batch counts to the shared Google Calendar.
 *   - Privacy-Preserving: Never sends medical notes, diagnoses, private leave reasons,
 *     or individual service credit balances to Google Calendar.
 *   - Offline-First Resilience: Local MySQL is always the source of truth. If the school
 *     LAN internet is offline or Google API times out, operations succeed locally, queue
 *     sync jobs into `calendar_sync_queue`, and serve dashboards via `local_fallback`.
 */
final class GoogleCalendarService
{
    public const ENTITY_LEAVE                 = 'LEAVE';
    public const ENTITY_SERVICE_CREDIT_UPLOAD = 'SERVICE_CREDIT_UPLOAD';

    public const ACTION_CREATE = 'CREATE';
    public const ACTION_UPDATE = 'UPDATE';
    public const ACTION_DELETE = 'DELETE';

    public const STATUS_NOT_APPLICABLE = 'NOT_APPLICABLE';
    public const STATUS_PENDING        = 'PENDING';
    public const STATUS_SYNCED         = 'SYNCED';
    public const STATUS_FAILED         = 'FAILED';

    public const MAX_RETRY_COUNT      = 10;
    public const HTTP_TIMEOUT_SECONDS = 6;
    public const CONNECT_TIMEOUT_SEC  = 4;
    public const CACHE_TTL_SECONDS    = 45;

    private PDO $pdo;
    private bool $enabled;
    private string $calendarId;
    private string $keyPath;
    private string $timezone;
    private string $cacheDir;

    /** @var array<string, mixed>|null */
    private ?array $serviceAccountCredentials = null;
    private ?string $cachedAccessToken = null;
    private int $cachedTokenExpiry = 0;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? db();

        $rawEnabled = strtolower(trim(persys_env('GOOGLE_CALENDAR_ENABLED', 'true')));
        $this->enabled = in_array($rawEnabled, ['1', 'true', 'yes', 'on'], true);

        $this->calendarId = trim(persys_env('GOOGLE_CALENDAR_ID', ''));
        $this->timezone   = trim(persys_env('GOOGLE_CALENDAR_TIMEZONE', 'Asia/Manila')) ?: 'Asia/Manila';

        $relKeyPath = trim(persys_env('GOOGLE_SERVICE_ACCOUNT_KEY_PATH', 'storage/keys/google-service-account.json'));
        $this->keyPath = $this->resolveKeyPath($relKeyPath);

        $this->cacheDir = $this->resolveCacheDir();

        date_default_timezone_set($this->timezone);
        self::ensureSchema($this->pdo);
    }

    /**
     * Idempotently ensure `leave_requests` has `google_event_id` and `calendar_sync_status`,
     * and that `calendar_sync_queue` exists.
     */
    public static function ensureSchema(?PDO $pdo = null): void
    {
        static $initialized = false;
        if ($initialized) {
            return;
        }

        $pdo = $pdo ?? db();

        try {
            // 1. calendar_sync_queue table
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `calendar_sync_queue` (
                    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `entity_type` VARCHAR(40) NOT NULL,
                    `entity_id` VARCHAR(64) NOT NULL,
                    `action` VARCHAR(20) NOT NULL,
                    `google_event_id` VARCHAR(255) NULL DEFAULT NULL,
                    `payload_json` TEXT NOT NULL,
                    `status` VARCHAR(20) NOT NULL DEFAULT 'PENDING',
                    `retry_count` INT NOT NULL DEFAULT 0,
                    `last_error` TEXT NULL DEFAULT NULL,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `synced_at` DATETIME NULL DEFAULT NULL,
                    INDEX `idx_cal_sync_status_retry` (`status`, `retry_count`, `id`),
                    INDEX `idx_cal_sync_entity` (`entity_type`, `entity_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            // 2. leave_requests.google_event_id
            $colEventStmt = $pdo->query("SHOW COLUMNS FROM `leave_requests` LIKE 'google_event_id'");
            if (!$colEventStmt || $colEventStmt->fetch() === false) {
                $pdo->exec("
                    ALTER TABLE `leave_requests`
                    ADD COLUMN `google_event_id` VARCHAR(255) NULL DEFAULT NULL
                ");
            }

            // 3. leave_requests.calendar_sync_status
            $colStatusStmt = $pdo->query("SHOW COLUMNS FROM `leave_requests` LIKE 'calendar_sync_status'");
            if (!$colStatusStmt || $colStatusStmt->fetch() === false) {
                $pdo->exec("
                    ALTER TABLE `leave_requests`
                    ADD COLUMN `calendar_sync_status` VARCHAR(20) NOT NULL DEFAULT 'NOT_APPLICABLE'
                ");
            }

            $initialized = true;
        } catch (Throwable $e) {
            error_log('PERSYS GoogleCalendarService schema check error: ' . $e->getMessage());
        }
    }

    /**
     * Check whether Google Calendar integration is enabled and credentials are present.
     */
    public function isConfiguredAndEnabled(): bool
    {
        if (!$this->enabled || $this->calendarId === '') {
            return false;
        }
        return $this->loadServiceAccountCredentials() !== null;
    }

    /* =========================================================================
       1. SYNC LEAVE APPROVAL (CREATE OR UPDATE)
       ========================================================================= */

    /**
     * Sync an approved leave request to Google Calendar.
     * Title format: "On Leave - LastName, FirstInitial. (Leave Type)"
     * Privacy rule: Never includes medical notes, diagnoses, or private reasons.
     *
     * @param array<string, mixed>|int $leaveRecord Leave request associative array or leave_request_id.
     * @return array{synced: bool, status: string, google_event_id: ?string, queued: bool, error: ?string}
     */
    public function syncLeaveApproval(array|int $leaveRecord): array
    {
        $record = is_int($leaveRecord)
            ? $this->fetchLeaveRecordById($leaveRecord)
            : $leaveRecord;

        if (!$record || empty($record['leave_request_id'])) {
            return [
                'synced'          => false,
                'status'          => self::STATUS_FAILED,
                'google_event_id' => null,
                'queued'          => false,
                'error'           => 'Leave request record not found.'
            ];
        }

        $leaveId = (int) $record['leave_request_id'];

        // Ensure we have employee name and leave_type_name
        if (!isset($record['last_name']) || !isset($record['leave_type_name'])) {
            $full = $this->fetchLeaveRecordById($leaveId);
            if ($full) {
                $record = array_merge($full, $record);
            }
        }

        $summary   = self::buildLeaveEventTitle($record);
        $startDate = self::normalizeDateYMD((string) ($record['start_datetime'] ?? $record['start_date'] ?? ''));
        $endDate   = self::normalizeDateYMD((string) ($record['end_datetime'] ?? $record['end_date'] ?? $startDate));
        if ($endDate < $startDate) {
            $endDate = $startDate;
        }

        $existingEventId = trim((string) ($record['google_event_id'] ?? ''));
        $action = $existingEventId !== '' ? self::ACTION_UPDATE : self::ACTION_CREATE;

        $payload = [
            'summary'            => $summary,
            'description'        => sprintf(
                'Approved %s (%s to %s)',
                trim((string) ($record['leave_type_name'] ?? 'Leave')),
                $startDate,
                $endDate
            ),
            'start_date'         => $startDate,
            'end_date'           => $endDate,
            'exclusive_end'      => self::toExclusiveEndDate($endDate),
            'persys_type'        => 'leave',
            'persys_entity_id'   => (string) $leaveId,
            'persys_employee_id' => (string) ($record['employee_id'] ?? ''),
            'leave_type_name'    => trim((string) ($record['leave_type_name'] ?? 'Leave')),
            'employee_label'     => self::formatLastNameFirstInitial($record),
        ];

        // Mark leave request as PENDING before attempting external call
        $this->updateLeaveSyncColumns($leaveId, $existingEventId ?: null, self::STATUS_PENDING);

        if (!$this->isConfiguredAndEnabled()) {
            $reason = !$this->enabled
                ? 'GOOGLE_CALENDAR_ENABLED is false in .env.'
                : 'Google Calendar ID or Service Account key file is not configured.';
            $this->enqueueSyncJob(
                self::ENTITY_LEAVE,
                (string) $leaveId,
                $action,
                $existingEventId ?: null,
                $payload,
                $reason
            );
            $this->invalidateCache();

            return [
                'synced'          => false,
                'status'          => self::STATUS_PENDING,
                'google_event_id' => $existingEventId ?: null,
                'queued'          => true,
                'error'           => $reason
            ];
        }

        try {
            if ($existingEventId !== '') {
                $googleEventId = $this->patchGoogleAllDayEvent($existingEventId, $payload);
            } else {
                $googleEventId = $this->insertGoogleAllDayEvent($payload);
            }

            $this->updateLeaveSyncColumns($leaveId, $googleEventId, self::STATUS_SYNCED);
            $this->markEntityQueueJobsSynced(self::ENTITY_LEAVE, (string) $leaveId, $googleEventId);
            $this->invalidateCache();

            return [
                'synced'          => true,
                'status'          => self::STATUS_SYNCED,
                'google_event_id' => $googleEventId,
                'queued'          => false,
                'error'           => null
            ];
        } catch (Throwable $e) {
            $errMsg = $e->getMessage();
            error_log("PERSYS GoogleCalendarService::syncLeaveApproval failed for leave #{$leaveId}: {$errMsg}");

            $this->updateLeaveSyncColumns($leaveId, $existingEventId ?: null, self::STATUS_PENDING);
            $this->enqueueSyncJob(
                self::ENTITY_LEAVE,
                (string) $leaveId,
                $action,
                $existingEventId ?: null,
                $payload,
                $errMsg
            );
            $this->invalidateCache();

            return [
                'synced'          => false,
                'status'          => self::STATUS_PENDING,
                'google_event_id' => $existingEventId ?: null,
                'queued'          => true,
                'error'           => $errMsg
            ];
        }
    }

    /* =========================================================================
       2. SYNC LEAVE CANCELLATION (DELETE)
       ========================================================================= */

    /**
     * Delete a cancelled/revoked leave event from Google Calendar if `google_event_id` is present.
     *
     * @param array<string, mixed>|int $leaveRecord
     * @return array{synced: bool, status: string, queued: bool, error: ?string}
     */
    public function syncLeaveCancellation(array|int $leaveRecord): array
    {
        $record = is_int($leaveRecord)
            ? $this->fetchLeaveRecordById($leaveRecord)
            : $leaveRecord;

        if (!$record || empty($record['leave_request_id'])) {
            return [
                'synced' => false,
                'status' => self::STATUS_NOT_APPLICABLE,
                'queued' => false,
                'error'  => 'Leave request record not found.'
            ];
        }

        $leaveId = (int) $record['leave_request_id'];
        $googleEventId = trim((string) ($record['google_event_id'] ?? ''));

        // Remove any unsynced CREATE/UPDATE jobs for this leave from the queue
        $this->cancelPendingCreateUpdateJobs(self::ENTITY_LEAVE, (string) $leaveId);

        if ($googleEventId === '') {
            $this->updateLeaveSyncColumns($leaveId, null, self::STATUS_NOT_APPLICABLE);
            $this->invalidateCache();

            return [
                'synced' => true,
                'status' => self::STATUS_NOT_APPLICABLE,
                'queued' => false,
                'error'  => null
            ];
        }

        $payload = [
            'summary'          => self::buildLeaveEventTitle($record),
            'persys_type'      => 'leave',
            'persys_entity_id' => (string) $leaveId,
            'google_event_id'  => $googleEventId,
        ];

        if (!$this->isConfiguredAndEnabled()) {
            $reason = 'Google Calendar offline or disabled; queued DELETE job.';
            $this->updateLeaveSyncColumns($leaveId, $googleEventId, self::STATUS_PENDING);
            $this->enqueueSyncJob(
                self::ENTITY_LEAVE,
                (string) $leaveId,
                self::ACTION_DELETE,
                $googleEventId,
                $payload,
                $reason
            );
            $this->invalidateCache();

            return [
                'synced' => false,
                'status' => self::STATUS_PENDING,
                'queued' => true,
                'error'  => $reason
            ];
        }

        try {
            $this->deleteGoogleEvent($googleEventId);
            $this->updateLeaveSyncColumns($leaveId, null, self::STATUS_NOT_APPLICABLE);
            $this->markEntityQueueJobsSynced(self::ENTITY_LEAVE, (string) $leaveId, null);
            $this->invalidateCache();

            return [
                'synced' => true,
                'status' => self::STATUS_NOT_APPLICABLE,
                'queued' => false,
                'error'  => null
            ];
        } catch (Throwable $e) {
            $errMsg = $e->getMessage();
            error_log("PERSYS GoogleCalendarService::syncLeaveCancellation failed for leave #{$leaveId}: {$errMsg}");

            $this->updateLeaveSyncColumns($leaveId, $googleEventId, self::STATUS_PENDING);
            $this->enqueueSyncJob(
                self::ENTITY_LEAVE,
                (string) $leaveId,
                self::ACTION_DELETE,
                $googleEventId,
                $payload,
                $errMsg
            );
            $this->invalidateCache();

            return [
                'synced' => false,
                'status' => self::STATUS_PENDING,
                'queued' => true,
                'error'  => $errMsg
            ];
        }
    }

    /* =========================================================================
       3. SYNC SERVICE CREDIT UPLOAD (CREATE)
       ========================================================================= */

    /**
     * Sync a manual Service Credit upload batch date to Google Calendar.
     * Title format: "Service Credits Uploaded (X Employee(s))"
     * Privacy rule: Only batch employee count is shown; no individual balances.
     *
     * @param int|string $batchId
     * @param string     $uploadDate    YYYY-MM-DD
     * @param int        $employeeCount Number of unique employees in the batch
     * @return array{synced: bool, status: string, google_event_id: ?string, queued: bool, error: ?string}
     */
    public function syncServiceCreditUpload(int|string $batchId, string $uploadDate, int $employeeCount): array
    {
        $batchKey = (string) $batchId;
        $dateYmd  = self::normalizeDateYMD($uploadDate);
        $empCount = max(1, $employeeCount);
        $summary  = sprintf('Service Credits Uploaded (%d Employee(s))', $empCount);

        $payload = [
            'summary'          => $summary,
            'description'      => sprintf('Service credit batch #%s posted for %d employee(s).', $batchKey, $empCount),
            'start_date'       => $dateYmd,
            'end_date'         => $dateYmd,
            'exclusive_end'    => self::toExclusiveEndDate($dateYmd),
            'persys_type'      => 'service_credit_upload',
            'persys_entity_id' => $batchKey,
            'employee_count'   => $empCount,
        ];

        if (!$this->isConfiguredAndEnabled()) {
            $reason = !$this->enabled
                ? 'GOOGLE_CALENDAR_ENABLED is false in .env.'
                : 'Google Calendar ID or Service Account key file is not configured.';
            $this->enqueueSyncJob(
                self::ENTITY_SERVICE_CREDIT_UPLOAD,
                $batchKey,
                self::ACTION_CREATE,
                null,
                $payload,
                $reason
            );
            $this->invalidateCache();

            return [
                'synced'          => false,
                'status'          => self::STATUS_PENDING,
                'google_event_id' => null,
                'queued'          => true,
                'error'           => $reason
            ];
        }

        try {
            $googleEventId = $this->insertGoogleAllDayEvent($payload);

            // Record a SYNCED audit entry in calendar_sync_queue so sync history & local mapping track it
            $this->recordCompletedSyncJob(
                self::ENTITY_SERVICE_CREDIT_UPLOAD,
                $batchKey,
                self::ACTION_CREATE,
                $googleEventId,
                $payload
            );
            $this->invalidateCache();

            return [
                'synced'          => true,
                'status'          => self::STATUS_SYNCED,
                'google_event_id' => $googleEventId,
                'queued'          => false,
                'error'           => null
            ];
        } catch (Throwable $e) {
            $errMsg = $e->getMessage();
            error_log("PERSYS GoogleCalendarService::syncServiceCreditUpload failed for batch #{$batchKey}: {$errMsg}");

            $this->enqueueSyncJob(
                self::ENTITY_SERVICE_CREDIT_UPLOAD,
                $batchKey,
                self::ACTION_CREATE,
                null,
                $payload,
                $errMsg
            );
            $this->invalidateCache();

            return [
                'synced'          => false,
                'status'          => self::STATUS_PENDING,
                'google_event_id' => null,
                'queued'          => true,
                'error'           => $errMsg
            ];
        }
    }

    /* =========================================================================
       4. GET LEAVE OVERLAPS (ADMIN REVIEW WARNINGS)
       ========================================================================= */

    /**
     * Check approved leaves overlapping [$startDate, $endDate].
     * Queries Google Calendar if online and enriches with local MySQL approved leaves
     * (or falls back seamlessly to local MySQL if offline).
     *
     * @return array{source: string, start_date: string, end_date: string, overlap_count: int, overlaps: array<int, array<string, mixed>>}
     */
    public function getLeaveOverlaps(string $startDate, string $endDate, ?int $excludeLeaveId = null): array
    {
        $startYmd = self::normalizeDateYMD($startDate);
        $endYmd   = self::normalizeDateYMD($endDate);
        if ($endYmd < $startYmd) {
            $endYmd = $startYmd;
        }

        $source = 'local_fallback';
        $googleLeaveMap = [];

        if ($this->isConfiguredAndEnabled()) {
            try {
                $gEvents = $this->fetchGoogleEventsFromApi($startYmd, $endYmd);
                $source = 'google_calendar';
                foreach ($gEvents as $ev) {
                    if (($ev['type'] ?? '') !== 'leave') {
                        continue;
                    }
                    $entId = isset($ev['entity_id']) && is_numeric($ev['entity_id'])
                        ? (int) $ev['entity_id']
                        : null;
                    if ($excludeLeaveId !== null && $entId !== null && $entId === $excludeLeaveId) {
                        continue;
                    }
                    // Verify inclusive date overlap
                    if (($ev['start'] ?? '') <= $endYmd && ($ev['end'] ?? '') >= $startYmd) {
                        $key = $entId ? ('leave_' . $entId) : ('g_' . $ev['id']);
                        $googleLeaveMap[$key] = [
                            'leave_request_id' => $entId,
                            'employee_name'    => $ev['details']['employee_label'] ?? $ev['title'],
                            'department'       => $ev['details']['department'] ?? 'Personnel',
                            'position'         => $ev['details']['position'] ?? '',
                            'leave_type_name'  => $ev['details']['leave_type_name'] ?? 'Approved Leave',
                            'start_date'       => $ev['start'],
                            'end_date'         => $ev['end'],
                            'title'            => $ev['title'],
                        ];
                    }
                }
            } catch (Throwable $e) {
                error_log('PERSYS GoogleCalendarService::getLeaveOverlaps fallback to MySQL: ' . $e->getMessage());
                $source = 'local_fallback';
            }
        }

        // Query local MySQL approved leaves (source of truth + enriches department/position details)
        $sql = "
            SELECT
                lr.leave_request_id,
                lr.request_number,
                DATE(lr.start_datetime) AS start_date,
                DATE(lr.end_datetime)   AS end_date,
                lr.total_leave_days,
                e.first_name,
                e.middle_name,
                e.last_name,
                p.position_name AS position,
                e.personnel_type,
                d.department_name,
                lt.leave_type_name
            FROM leave_requests lr
            INNER JOIN employees e   ON e.employee_id = lr.employee_id
            LEFT JOIN positions p    ON p.position_id = e.position_id
            LEFT JOIN departments d  ON d.department_id = e.department_id
            INNER JOIN leave_types lt ON lt.leave_type_id = lr.leave_type_id
            WHERE lr.status = 'Approved'
              AND DATE(lr.start_datetime) <= ?
              AND DATE(lr.end_datetime)   >= ?
        ";
        $params = [$endYmd, $startYmd];

        if ($excludeLeaveId !== null && $excludeLeaveId > 0) {
            $sql .= " AND lr.leave_request_id <> ?";
            $params[] = $excludeLeaveId;
        }

        $sql .= " ORDER BY lr.start_datetime ASC, e.last_name ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $localRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($localRows as $row) {
            $lid = (int) $row['leave_request_id'];
            $key = 'leave_' . $lid;
            $shortName = self::formatLastNameFirstInitial($row);
            $dept = trim((string) ($row['department_name'] ?? ''))
                ?: (trim((string) ($row['personnel_type'] ?? '')) ?: 'Personnel');
            $pos = trim((string) ($row['position'] ?? ''));

            $googleLeaveMap[$key] = [
                'leave_request_id' => $lid,
                'request_number'   => (string) ($row['request_number'] ?? ''),
                'employee_name'    => $shortName,
                'department'       => $dept,
                'position'         => $pos,
                'leave_type_name'  => (string) ($row['leave_type_name'] ?? 'Leave'),
                'start_date'       => (string) $row['start_date'],
                'end_date'         => (string) $row['end_date'],
                'title'            => self::buildLeaveEventTitle($row),
            ];
        }

        $overlaps = array_values($googleLeaveMap);

        return [
            'source'        => $source,
            'start_date'    => $startYmd,
            'end_date'      => $endYmd,
            'overlap_count' => count($overlaps),
            'overlaps'      => $overlaps,
        ];
    }

    /* =========================================================================
       5. GET GLOBAL EVENTS (DASHBOARD CALENDAR FEED WITH FALLBACK)
       ========================================================================= */

    /**
     * Fetch global read-only events for [$startDate, $endDate].
     * When $onlyEmployeeId is provided (User view), only that employee's Approved Leave
     * events are returned alongside global Service Credit Upload dates.
     * When $onlyEmployeeId is null (Admin & Principal views), all Approved Leave events
     * and all Service Credit Upload dates are returned globally.
     *
     * @return array{
     *   source: string,
     *   scope: string,
     *   calendar_enabled: bool,
     *   timezone: string,
     *   start_date: string,
     *   end_date: string,
     *   events: array<int, array<string, mixed>>
     * }
     */
    public function getGlobalEvents(string $startDate, string $endDate, ?int $onlyEmployeeId = null): array
    {
        $startYmd = self::normalizeDateYMD($startDate);
        $endYmd   = self::normalizeDateYMD($endDate);
        if ($endYmd < $startYmd) {
            $endYmd = $startYmd;
        }

        $isPersonalScope = ($onlyEmployeeId !== null && $onlyEmployeeId > 0);
        $scopeLabel      = $isPersonalScope ? 'personal_leaves' : 'global';

        $localEvents = $this->fetchLocalEventsFromMySql($startYmd, $endYmd, $onlyEmployeeId);

        if (!$this->isConfiguredAndEnabled()) {
            return [
                'source'           => 'local_fallback',
                'scope'            => $scopeLabel,
                'calendar_enabled' => $this->enabled,
                'timezone'         => $this->timezone,
                'start_date'       => $startYmd,
                'end_date'         => $endYmd,
                'events'           => $localEvents,
            ];
        }

        // Check short file cache first (45s TTL)
        $cacheFile = $this->getCacheFilePath($startYmd, $endYmd);
        if (is_file($cacheFile) && (time() - (int) @filemtime($cacheFile)) <= self::CACHE_TTL_SECONDS) {
            $rawCached = @file_get_contents($cacheFile);
            if (is_string($rawCached) && $rawCached !== '') {
                $decoded = json_decode($rawCached, true);
                if (is_array($decoded) && isset($decoded['events']) && is_array($decoded['events'])) {
                    $scopedGoogle = $isPersonalScope
                        ? $this->filterGoogleEventsForEmployee($decoded['events'], $localEvents, $onlyEmployeeId)
                        : $decoded['events'];

                    return [
                        'source'           => 'google_calendar',
                        'scope'            => $scopeLabel,
                        'calendar_enabled' => true,
                        'timezone'         => $this->timezone,
                        'start_date'       => $startYmd,
                        'end_date'         => $endYmd,
                        'events'           => $this->mergeGoogleAndLocalUnsyncedEvents($scopedGoogle, $localEvents),
                    ];
                }
            }
        }

        try {
            $googleEvents = $this->fetchGoogleEventsFromApi($startYmd, $endYmd);

            @file_put_contents(
                $cacheFile,
                json_encode(['cached_at' => time(), 'events' => $googleEvents], JSON_UNESCAPED_UNICODE)
            );

            $scopedGoogle = $isPersonalScope
                ? $this->filterGoogleEventsForEmployee($googleEvents, $localEvents, $onlyEmployeeId)
                : $googleEvents;

            $mergedEvents = $this->mergeGoogleAndLocalUnsyncedEvents($scopedGoogle, $localEvents);

            return [
                'source'           => 'google_calendar',
                'scope'            => $scopeLabel,
                'calendar_enabled' => true,
                'timezone'         => $this->timezone,
                'start_date'       => $startYmd,
                'end_date'         => $endYmd,
                'events'           => $mergedEvents,
            ];
        } catch (Throwable $e) {
            error_log('PERSYS GoogleCalendarService::getGlobalEvents fallback to MySQL: ' . $e->getMessage());

            return [
                'source'           => 'local_fallback',
                'scope'            => $scopeLabel,
                'calendar_enabled' => $this->enabled,
                'timezone'         => $this->timezone,
                'start_date'       => $startYmd,
                'end_date'         => $endYmd,
                'events'           => $localEvents,
            ];
        }
    }

    /* =========================================================================
       6. PROCESS PENDING SYNC QUEUE (CRON & MANUAL SYNC)
       ========================================================================= */

    /**
     * Process pending or retryable failed rows in `calendar_sync_queue`.
     *
     * @return array{
     *   processed: int,
     *   synced: int,
     *   failed: int,
     *   skipped: bool,
     *   message: string
     * }
     */
    public function processPendingQueue(int $limit = 25): array
    {
        $limit = max(1, min(100, $limit));

        if (!$this->isConfiguredAndEnabled()) {
            $msg = !$this->enabled
                ? 'Google Calendar sync skipped: GOOGLE_CALENDAR_ENABLED is false.'
                : 'Google Calendar sync skipped: Service Account key or Calendar ID is not configured.';
            return [
                'processed' => 0,
                'synced'    => 0,
                'failed'    => 0,
                'skipped'   => true,
                'message'   => $msg,
            ];
        }

        $stmt = $this->pdo->prepare("
            SELECT *
            FROM calendar_sync_queue
            WHERE status IN ('PENDING', 'FAILED')
              AND retry_count < ?
            ORDER BY id ASC
            LIMIT {$limit}
        ");
        $stmt->execute([self::MAX_RETRY_COUNT]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows)) {
            return [
                'processed' => 0,
                'synced'    => 0,
                'failed'    => 0,
                'skipped'   => false,
                'message'   => 'Google Calendar sync queue is empty (0 pending items).',
            ];
        }

        $processed = 0;
        $synced    = 0;
        $failed    = 0;

        $markSyncedStmt = $this->pdo->prepare("
            UPDATE calendar_sync_queue
            SET status = 'SYNCED',
                google_event_id = ?,
                last_error = NULL,
                synced_at = NOW()
            WHERE id = ?
        ");

        $markFailedStmt = $this->pdo->prepare("
            UPDATE calendar_sync_queue
            SET status = ?,
                retry_count = retry_count + 1,
                last_error = ?
            WHERE id = ?
        ");

        foreach ($rows as $row) {
            $processed++;
            $queueId       = (int) $row['id'];
            $entityType    = strtoupper(trim((string) $row['entity_type']));
            $entityId      = trim((string) $row['entity_id']);
            $action        = strtoupper(trim((string) $row['action']));
            $googleEventId = trim((string) ($row['google_event_id'] ?? ''));
            $payload       = json_decode((string) $row['payload_json'], true);
            if (!is_array($payload)) {
                $payload = [];
            }

            try {
                $resultEventId = $googleEventId ?: null;

                if ($action === self::ACTION_DELETE) {
                    if ($googleEventId !== '') {
                        $this->deleteGoogleEvent($googleEventId);
                    }
                    $resultEventId = null;

                    if ($entityType === self::ENTITY_LEAVE && is_numeric($entityId)) {
                        $this->updateLeaveSyncColumns((int) $entityId, null, self::STATUS_NOT_APPLICABLE);
                    }
                } elseif ($action === self::ACTION_UPDATE && $googleEventId !== '') {
                    $resultEventId = $this->patchGoogleAllDayEvent($googleEventId, $payload);

                    if ($entityType === self::ENTITY_LEAVE && is_numeric($entityId)) {
                        $this->updateLeaveSyncColumns((int) $entityId, $resultEventId, self::STATUS_SYNCED);
                    }
                } else {
                    // ACTION_CREATE (or UPDATE without existing google_event_id)
                    if ($entityType === self::ENTITY_LEAVE && is_numeric($entityId)) {
                        $freshLeave = $this->fetchLeaveRecordById((int) $entityId);
                        if ($freshLeave && !empty($freshLeave['google_event_id'])) {
                            $resultEventId = $this->patchGoogleAllDayEvent((string) $freshLeave['google_event_id'], $payload);
                        } else {
                            $resultEventId = $this->insertGoogleAllDayEvent($payload);
                        }
                        $this->updateLeaveSyncColumns((int) $entityId, $resultEventId, self::STATUS_SYNCED);
                    } else {
                        $resultEventId = $this->insertGoogleAllDayEvent($payload);
                    }
                }

                $markSyncedStmt->execute([$resultEventId, $queueId]);
                $synced++;
            } catch (Throwable $e) {
                $failed++;
                $errText = $e->getMessage();
                $newRetryCount = ((int) $row['retry_count']) + 1;
                $nextQueueStatus = $newRetryCount >= self::MAX_RETRY_COUNT
                    ? self::STATUS_FAILED
                    : self::STATUS_PENDING;

                $markFailedStmt->execute([$nextQueueStatus, $errText, $queueId]);

                if ($entityType === self::ENTITY_LEAVE && is_numeric($entityId)) {
                    $this->updateLeaveSyncColumns(
                        (int) $entityId,
                        $googleEventId ?: null,
                        $nextQueueStatus
                    );
                }
            }
        }

        if ($synced > 0) {
            $this->invalidateCache();
        }

        $msg = sprintf(
            'Processed %d Google Calendar sync item(s): %d synced, %d failed/queued for retry.',
            $processed,
            $synced,
            $failed
        );

        return [
            'processed' => $processed,
            'synced'    => $synced,
            'failed'    => $failed,
            'skipped'   => false,
            'message'   => $msg,
        ];
    }

    /**
     * Return current Google Calendar sync queue statistics for Admin Settings.
     *
     * @return array<string, mixed>
     */
    public function getSyncStatus(): array
    {
        $pendingCount = 0;
        $failedCount  = 0;
        $syncedCount  = 0;
        $lastSyncedAt = null;
        $lastError    = null;

        try {
            $stmt = $this->pdo->query("
                SELECT
                    status,
                    COUNT(*) AS cnt,
                    MAX(synced_at) AS max_synced_at
                FROM calendar_sync_queue
                GROUP BY status
            ");
            if ($stmt) {
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $st = strtoupper(trim((string) $row['status']));
                    $cnt = (int) $row['cnt'];
                    if ($st === self::STATUS_PENDING) {
                        $pendingCount += $cnt;
                    } elseif ($st === self::STATUS_FAILED) {
                        $failedCount += $cnt;
                    } elseif ($st === self::STATUS_SYNCED) {
                        $syncedCount += $cnt;
                        if (!empty($row['max_synced_at'])) {
                            $lastSyncedAt = (string) $row['max_synced_at'];
                        }
                    }
                }
            }

            if ($lastSyncedAt === null) {
                $lrStmt = $this->pdo->query("
                    SELECT MAX(reviewed_at)
                    FROM leave_requests
                    WHERE calendar_sync_status = 'SYNCED'
                ");
                $lrSynced = $lrStmt ? $lrStmt->fetchColumn() : false;
                if ($lrSynced) {
                    $lastSyncedAt = (string) $lrSynced;
                }
            }

            $errStmt = $this->pdo->query("
                SELECT last_error
                FROM calendar_sync_queue
                WHERE last_error IS NOT NULL AND last_error <> ''
                ORDER BY id DESC
                LIMIT 1
            ");
            $errVal = $errStmt ? $errStmt->fetchColumn() : false;
            if ($errVal) {
                $lastError = (string) $errVal;
            }
        } catch (Throwable $ignore) {
        }

        return [
            'enabled'        => $this->enabled,
            'configured'     => $this->isConfiguredAndEnabled(),
            'calendar_id'    => $this->calendarId !== '' ? $this->calendarId : null,
            'timezone'       => $this->timezone,
            'pending_count'  => $pendingCount,
            'failed_count'   => $failedCount,
            'synced_count'   => $syncedCount,
            'last_synced_at' => $lastSyncedAt,
            'last_error'     => $lastError,
        ];
    }

    /* =========================================================================
       FORMATTING & PRIVACY HELPERS
       ========================================================================= */

    /**
     * Format employee name strictly as "LastName, FirstInitial." (e.g., "Santos, M.").
     *
     * @param array<string, mixed> $record
     */
    public static function formatLastNameFirstInitial(array $record): string
    {
        $lastName  = trim((string) ($record['last_name'] ?? ''));
        $firstName = trim((string) ($record['first_name'] ?? ''));

        if ($lastName === '' && $firstName === '') {
            return 'Personnel';
        }
        if ($firstName === '') {
            return $lastName;
        }
        $initial = mb_strtoupper(mb_substr($firstName, 0, 1, 'UTF-8'), 'UTF-8');
        if ($lastName === '') {
            return $initial . '.';
        }
        return sprintf('%s, %s.', $lastName, $initial);
    }

    /**
     * Build the privacy-safe Leave event summary:
     * "On Leave - LastName, FirstInitial. (Leave Type)"
     *
     * @param array<string, mixed> $record
     */
    public static function buildLeaveEventTitle(array $record): string
    {
        $empLabel  = self::formatLastNameFirstInitial($record);
        $leaveType = trim((string) ($record['leave_type_name'] ?? 'Leave')) ?: 'Leave';
        return sprintf('On Leave - %s (%s)', $empLabel, $leaveType);
    }

    /**
     * Normalize any date/datetime string into 'YYYY-MM-DD'.
     */
    public static function normalizeDateYMD(string $dateStr): string
    {
        $trimmed = trim($dateStr);
        if ($trimmed === '') {
            return date('Y-m-d');
        }
        $ymd = substr($trimmed, 0, 10);
        $dt  = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
        if ($dt && $dt->format('Y-m-d') === $ymd) {
            return $ymd;
        }
        $ts = strtotime($trimmed);
        return $ts !== false ? date('Y-m-d', $ts) : date('Y-m-d');
    }

    /**
     * Google Calendar API v3 all-day events require an EXCLUSIVE end.date (+1 day).
     */
    public static function toExclusiveEndDate(string $inclusiveEndDate): string
    {
        $ymd = self::normalizeDateYMD($inclusiveEndDate);
        return date('Y-m-d', strtotime($ymd . ' +1 day'));
    }

    /**
     * Convert Google Calendar API v3 exclusive end.date back to inclusive end date (-1 day).
     */
    public static function toInclusiveEndDate(string $startDate, string $exclusiveEndDate): string
    {
        $startYmd = self::normalizeDateYMD($startDate);
        $exclYmd  = self::normalizeDateYMD($exclusiveEndDate);
        if ($exclYmd <= $startYmd) {
            return $startYmd;
        }
        $inclusive = date('Y-m-d', strtotime($exclYmd . ' -1 day'));
        return $inclusive < $startYmd ? $startYmd : $inclusive;
    }

    /* =========================================================================
       GOOGLE CALENDAR API v3 CLIENT (Google\Client + Direct REST Fallback)
       ========================================================================= */

    /**
     * Insert an all-day event into Google Calendar and return the created Google event ID.
     *
     * @param array<string, mixed> $payload
     */
    private function insertGoogleAllDayEvent(array $payload): string
    {
        $startDate    = self::normalizeDateYMD((string) ($payload['start_date'] ?? ''));
        $inclusiveEnd = self::normalizeDateYMD((string) ($payload['end_date'] ?? $startDate));
        $exclusiveEnd = self::toExclusiveEndDate($inclusiveEnd);

        $privateProps = [
            'persys_type'          => (string) ($payload['persys_type'] ?? 'leave'),
            'persys_entity_id'     => (string) ($payload['persys_entity_id'] ?? ''),
            'persys_inclusive_end' => $inclusiveEnd,
        ];
        if (!empty($payload['persys_employee_id'])) {
            $privateProps['persys_employee_id'] = (string) $payload['persys_employee_id'];
        }
        if (!empty($payload['leave_type_name'])) {
            $privateProps['persys_leave_type'] = (string) $payload['leave_type_name'];
        }
        if (!empty($payload['employee_label'])) {
            $privateProps['persys_employee_label'] = (string) $payload['employee_label'];
        }
        if (isset($payload['employee_count'])) {
            $privateProps['persys_employee_count'] = (string) $payload['employee_count'];
        }

        $eventBody = [
            'summary'      => (string) ($payload['summary'] ?? 'PERSYS Event'),
            'description'  => (string) ($payload['description'] ?? ''),
            'start'        => ['date' => $startDate],
            'end'          => ['date' => $exclusiveEnd],
            'transparency' => 'transparent',
            'extendedProperties' => [
                'private' => $privateProps,
            ],
        ];

        if (class_exists('\\Google\\Client') && class_exists('\\Google\\Service\\Calendar')) {
            $service = $this->createGoogleCalendarSdkService();
            $gEvent  = new \Google\Service\Calendar\Event($eventBody);
            $created = $service->events->insert($this->calendarId, $gEvent);
            $id = trim((string) $created->getId());
            if ($id === '') {
                throw new RuntimeException('Google Calendar API returned an empty event ID on insert.');
            }
            return $id;
        }

        $url = sprintf(
            'https://www.googleapis.com/calendar/v3/calendars/%s/events',
            rawurlencode($this->calendarId)
        );
        $resp = $this->googleApiRestRequest('POST', $url, $eventBody);
        $id = trim((string) ($resp['id'] ?? ''));
        if ($id === '') {
            throw new RuntimeException('Google Calendar REST API returned an empty event ID on insert.');
        }
        return $id;
    }

    /**
     * Update/patch an existing all-day event in Google Calendar; if not found (404/410), re-creates it.
     *
     * @param array<string, mixed> $payload
     */
    private function patchGoogleAllDayEvent(string $googleEventId, array $payload): string
    {
        $startDate    = self::normalizeDateYMD((string) ($payload['start_date'] ?? ''));
        $inclusiveEnd = self::normalizeDateYMD((string) ($payload['end_date'] ?? $startDate));
        $exclusiveEnd = self::toExclusiveEndDate($inclusiveEnd);

        $privateProps = [
            'persys_type'          => (string) ($payload['persys_type'] ?? 'leave'),
            'persys_entity_id'     => (string) ($payload['persys_entity_id'] ?? ''),
            'persys_inclusive_end' => $inclusiveEnd,
        ];
        if (!empty($payload['persys_employee_id'])) {
            $privateProps['persys_employee_id'] = (string) $payload['persys_employee_id'];
        }
        if (!empty($payload['leave_type_name'])) {
            $privateProps['persys_leave_type'] = (string) $payload['leave_type_name'];
        }
        if (!empty($payload['employee_label'])) {
            $privateProps['persys_employee_label'] = (string) $payload['employee_label'];
        }

        $eventBody = [
            'summary'      => (string) ($payload['summary'] ?? 'PERSYS Event'),
            'description'  => (string) ($payload['description'] ?? ''),
            'start'        => ['date' => $startDate],
            'end'          => ['date' => $exclusiveEnd],
            'transparency' => 'transparent',
            'extendedProperties' => [
                'private' => $privateProps,
            ],
        ];

        try {
            if (class_exists('\\Google\\Client') && class_exists('\\Google\\Service\\Calendar')) {
                $service = $this->createGoogleCalendarSdkService();
                $gEvent  = new \Google\Service\Calendar\Event($eventBody);
                $updated = $service->events->update($this->calendarId, $googleEventId, $gEvent);
                return trim((string) $updated->getId()) ?: $googleEventId;
            }

            $url = sprintf(
                'https://www.googleapis.com/calendar/v3/calendars/%s/events/%s',
                rawurlencode($this->calendarId),
                rawurlencode($googleEventId)
            );
            $resp = $this->googleApiRestRequest('PUT', $url, $eventBody);
            return trim((string) ($resp['id'] ?? '')) ?: $googleEventId;
        } catch (Throwable $e) {
            if (str_contains($e->getMessage(), '404') || str_contains($e->getMessage(), '410')) {
                return $this->insertGoogleAllDayEvent($payload);
            }
            throw $e;
        }
    }

    /**
     * Delete an event from Google Calendar (treats 404/410 Already Deleted as success).
     */
    private function deleteGoogleEvent(string $googleEventId): void
    {
        try {
            if (class_exists('\\Google\\Client') && class_exists('\\Google\\Service\\Calendar')) {
                $service = $this->createGoogleCalendarSdkService();
                $service->events->delete($this->calendarId, $googleEventId);
                return;
            }

            $url = sprintf(
                'https://www.googleapis.com/calendar/v3/calendars/%s/events/%s',
                rawurlencode($this->calendarId),
                rawurlencode($googleEventId)
            );
            $this->googleApiRestRequest('DELETE', $url, null);
        } catch (Throwable $e) {
            if (str_contains($e->getMessage(), '404') || str_contains($e->getMessage(), '410')) {
                return;
            }
            throw $e;
        }
    }

    /**
     * Fetch events for [$startYmd, $endYmd] from Google Calendar API v3.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchGoogleEventsFromApi(string $startYmd, string $endYmd): array
    {
        $tz = new DateTimeZone($this->timezone);
        $timeMin = (new DateTimeImmutable($startYmd . ' 00:00:00', $tz))->format(DateTimeInterface::RFC3339);
        $timeMax = (new DateTimeImmutable(self::toExclusiveEndDate($endYmd) . ' 00:00:00', $tz))->format(DateTimeInterface::RFC3339);

        $rawItems = [];

        if (class_exists('\\Google\\Client') && class_exists('\\Google\\Service\\Calendar')) {
            $service = $this->createGoogleCalendarSdkService();
            $list = $service->events->listEvents($this->calendarId, [
                'timeMin'      => $timeMin,
                'timeMax'      => $timeMax,
                'singleEvents' => true,
                'orderBy'      => 'startTime',
                'maxResults'   => 250,
            ]);

            foreach ($list->getItems() as $item) {
                if ($item->getStatus() === 'cancelled') {
                    continue;
                }
                $startObj = $item->getStart();
                $endObj   = $item->getEnd();
                $extProps = $item->getExtendedProperties();
                $priv     = $extProps ? ($extProps->getPrivate() ?? []) : [];

                $rawItems[] = [
                    'id'          => (string) $item->getId(),
                    'summary'     => (string) ($item->getSummary() ?? ''),
                    'description' => (string) ($item->getDescription() ?? ''),
                    'start_date'  => (string) ($startObj ? ($startObj->getDate() ?: substr((string) $startObj->getDateTime(), 0, 10)) : $startYmd),
                    'end_date'    => (string) ($endObj ? ($endObj->getDate() ?: substr((string) $endObj->getDateTime(), 0, 10)) : ''),
                    'is_all_day'  => (bool) ($startObj && $startObj->getDate()),
                    'private'     => is_array($priv) ? $priv : [],
                ];
            }
        } else {
            $query = http_build_query([
                'timeMin'      => $timeMin,
                'timeMax'      => $timeMax,
                'singleEvents' => 'true',
                'orderBy'      => 'startTime',
                'maxResults'   => 250,
            ]);
            $url = sprintf(
                'https://www.googleapis.com/calendar/v3/calendars/%s/events?%s',
                rawurlencode($this->calendarId),
                $query
            );
            $resp = $this->googleApiRestRequest('GET', $url, null);
            $items = isset($resp['items']) && is_array($resp['items']) ? $resp['items'] : [];

            foreach ($items as $item) {
                if (($item['status'] ?? '') === 'cancelled') {
                    continue;
                }
                $startRaw = (string) ($item['start']['date'] ?? substr((string) ($item['start']['dateTime'] ?? ''), 0, 10));
                $endRaw   = (string) ($item['end']['date'] ?? substr((string) ($item['end']['dateTime'] ?? ''), 0, 10));
                $priv     = isset($item['extendedProperties']['private']) && is_array($item['extendedProperties']['private'])
                    ? $item['extendedProperties']['private']
                    : [];

                $rawItems[] = [
                    'id'          => (string) ($item['id'] ?? ''),
                    'summary'     => (string) ($item['summary'] ?? ''),
                    'description' => (string) ($item['description'] ?? ''),
                    'start_date'  => $startRaw ?: $startYmd,
                    'end_date'    => $endRaw ?: $startRaw,
                    'is_all_day'  => isset($item['start']['date']),
                    'private'     => $priv,
                ];
            }
        }

        $normalized = [];
        foreach ($rawItems as $raw) {
            $priv    = $raw['private'];
            $summary = trim($raw['summary']);

            // Determine event type from extendedProperties.private or title prefix
            $type = (string) ($priv['persys_type'] ?? '');
            if ($type !== 'leave' && $type !== 'service_credit_upload') {
                if (stripos($summary, 'Service Credits Uploaded') !== false) {
                    $type = 'service_credit_upload';
                } else {
                    $type = 'leave';
                }
            }

            $evStart = self::normalizeDateYMD($raw['start_date']);
            $evEnd   = $raw['is_all_day'] && $raw['end_date'] !== ''
                ? self::toInclusiveEndDate($evStart, $raw['end_date'])
                : ($raw['end_date'] !== '' ? self::normalizeDateYMD($raw['end_date']) : $evStart);

            if (!empty($priv['persys_inclusive_end'])) {
                $evEnd = self::normalizeDateYMD((string) $priv['persys_inclusive_end']);
            }

            $entityId   = isset($priv['persys_entity_id']) ? (string) $priv['persys_entity_id'] : null;
            $employeeId = isset($priv['persys_employee_id']) ? (string) $priv['persys_employee_id'] : null;

            $normalized[] = [
                'id'            => $raw['id'],
                'google_id'     => $raw['id'],
                'entity_id'     => $entityId,
                'employee_id'   => $employeeId,
                'title'         => $summary ?: ($type === 'service_credit_upload' ? 'Service Credits Uploaded' : 'On Leave'),
                'start'         => $evStart,
                'end'           => $evEnd,
                'end_exclusive' => self::toExclusiveEndDate($evEnd),
                'type'          => $type,
                'sync_status'   => self::STATUS_SYNCED,
                'details'       => [
                    'type_label'      => $type === 'service_credit_upload' ? 'Service Credit Upload' : 'Approved Leave',
                    'leave_type_name' => $priv['persys_leave_type'] ?? null,
                    'employee_label'  => $priv['persys_employee_label'] ?? null,
                    'employee_count'  => isset($priv['persys_employee_count']) ? (int) $priv['persys_employee_count'] : null,
                ],
            ];
        }

        return $normalized;
    }

    /**
     * Initialize official `Google\Service\Calendar` using `Google\Client` with short timeouts.
     */
    private function createGoogleCalendarSdkService(): \Google\Service\Calendar
    {
        if (!is_file($this->keyPath) || !is_readable($this->keyPath)) {
            throw new RuntimeException('Google Service Account JSON key file not found at: ' . $this->keyPath);
        }

        $client = new \Google\Client();
        $client->setApplicationName('PERSYS Global Calendar');
        $client->setAuthConfig($this->keyPath);
        $client->setScopes([\Google\Service\Calendar::CALENDAR]);

        if (class_exists('\\GuzzleHttp\\Client')) {
            $httpClient = new \GuzzleHttp\Client([
                'timeout'         => self::HTTP_TIMEOUT_SECONDS,
                'connect_timeout' => self::CONNECT_TIMEOUT_SEC,
            ]);
            $client->setHttpClient($httpClient);
        }

        return new \Google\Service\Calendar($client);
    }

    /**
     * Native PHP Service Account OAuth2 + REST API fallback when `google/apiclient` is not yet installed.
     *
     * @param array<string, mixed>|null $jsonBody
     * @return array<string, mixed>
     */
    private function googleApiRestRequest(string $method, string $url, ?array $jsonBody = null): array
    {
        $token = $this->getServiceAccountAccessToken();

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL for Google Calendar API.');
        }

        $headers = [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
        ];

        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SEC);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::HTTP_TIMEOUT_SECONDS);

        if ($jsonBody !== null) {
            $encoded = json_encode($jsonBody, JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, $encoded);
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $rawResp  = curl_exec($ch);
        $curlErr  = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($rawResp === false) {
            throw new RuntimeException('Google Calendar HTTP request failed: ' . ($curlErr ?: 'Network timeout'));
        }

        if ($httpCode === 204 && $method === 'DELETE') {
            return [];
        }

        $decoded = is_string($rawResp) && $rawResp !== '' ? json_decode($rawResp, true) : [];
        if ($httpCode < 200 || $httpCode >= 300) {
            $apiMsg = is_array($decoded) && isset($decoded['error']['message'])
                ? (string) $decoded['error']['message']
                : substr((string) $rawResp, 0, 220);
            throw new RuntimeException("Google Calendar API HTTP {$httpCode}: {$apiMsg}");
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Exchange Service Account RSA private key for an OAuth2 Bearer access token.
     */
    private function getServiceAccountAccessToken(): string
    {
        if ($this->cachedAccessToken !== null && time() < ($this->cachedTokenExpiry - 60)) {
            return $this->cachedAccessToken;
        }

        $creds = $this->loadServiceAccountCredentials();
        if (!$creds) {
            throw new RuntimeException('Service Account key JSON is missing or invalid.');
        }

        $clientEmail = (string) ($creds['client_email'] ?? '');
        $privateKey  = (string) ($creds['private_key'] ?? '');
        $tokenUri    = (string) ($creds['token_uri'] ?? 'https://oauth2.googleapis.com/token');

        if ($clientEmail === '' || $privateKey === '') {
            throw new RuntimeException('Service Account JSON is missing client_email or private_key.');
        }

        $now = time();
        $header  = self::base64UrlEncode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claim   = self::base64UrlEncode((string) json_encode([
            'iss'   => $clientEmail,
            'scope' => 'https://www.googleapis.com/auth/calendar',
            'aud'   => $tokenUri,
            'iat'   => $now,
            'exp'   => $now + 3600,
        ]));

        $signingInput = $header . '.' . $claim;
        $signature = '';
        if (!openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Failed to sign Google Service Account JWT with OpenSSL.');
        }

        $jwt = $signingInput . '.' . self::base64UrlEncode($signature);

        $ch = curl_init($tokenUri);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL for OAuth2 token request.');
        }

        $postFields = http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt,
        ]);

        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $postFields,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SEC,
            CURLOPT_TIMEOUT        => self::HTTP_TIMEOUT_SECONDS,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        ]);

        $rawResp  = curl_exec($ch);
        $curlErr  = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($rawResp === false) {
            throw new RuntimeException('Google OAuth2 token request failed: ' . ($curlErr ?: 'Network timeout'));
        }

        $decoded = json_decode((string) $rawResp, true);
        if ($httpCode < 200 || $httpCode >= 300 || !is_array($decoded) || empty($decoded['access_token'])) {
            $errDesc = is_array($decoded) ? (string) ($decoded['error_description'] ?? $decoded['error'] ?? '') : '';
            throw new RuntimeException("Google OAuth2 HTTP {$httpCode}: " . ($errDesc ?: 'Unable to obtain access token.'));
        }

        $this->cachedAccessToken = (string) $decoded['access_token'];
        $this->cachedTokenExpiry = $now + (int) ($decoded['expires_in'] ?? 3600);

        return $this->cachedAccessToken;
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadServiceAccountCredentials(): ?array
    {
        if ($this->serviceAccountCredentials !== null) {
            return $this->serviceAccountCredentials;
        }

        if (!is_file($this->keyPath) || !is_readable($this->keyPath)) {
            return null;
        }

        $raw = @file_get_contents($this->keyPath);
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
            return null;
        }

        $this->serviceAccountCredentials = $decoded;
        return $this->serviceAccountCredentials;
    }

    /* =========================================================================
       LOCAL MYSQL QUERIES & QUEUE PERSISTENCE HELPERS
       ========================================================================= */

    /**
     * Build the normalized events list directly from local MySQL
     * (Approved Leaves + Service Credit Upload Batches).
     * When $onlyEmployeeId is passed, only that employee's Approved Leaves are queried,
     * while Service Credit Upload Batches remain global.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchLocalEventsFromMySql(string $startYmd, string $endYmd, ?int $onlyEmployeeId = null): array
    {
        $events = [];

        // 1. Approved Leave Requests overlapping [$startYmd, $endYmd]
        $leaveSql = "
            SELECT
                lr.leave_request_id,
                lr.employee_id,
                lr.request_number,
                DATE(lr.start_datetime) AS start_date,
                DATE(lr.end_datetime)   AS end_date,
                lr.total_leave_days,
                lr.google_event_id,
                lr.calendar_sync_status,
                e.first_name,
                e.middle_name,
                e.last_name,
                p.position_name AS position,
                e.personnel_type,
                lt.leave_type_name
            FROM leave_requests lr
            INNER JOIN employees e    ON e.employee_id = lr.employee_id
            LEFT JOIN positions p     ON p.position_id = e.position_id
            INNER JOIN leave_types lt ON lt.leave_type_id = lr.leave_type_id
            WHERE lr.status = 'Approved'
              AND DATE(lr.start_datetime) <= ?
              AND DATE(lr.end_datetime)   >= ?
        ";
        $leaveParams = [$endYmd, $startYmd];

        if ($onlyEmployeeId !== null && $onlyEmployeeId > 0) {
            $leaveSql .= " AND lr.employee_id = ?";
            $leaveParams[] = $onlyEmployeeId;
        }

        $leaveSql .= " ORDER BY lr.start_datetime ASC, lr.leave_request_id ASC";

        $leaveStmt = $this->pdo->prepare($leaveSql);
        $leaveStmt->execute($leaveParams);
        $leaveRows = $leaveStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($leaveRows as $r) {
            $lid      = (int) $r['leave_request_id'];
            $empId    = (int) ($r['employee_id'] ?? 0);
            $sDate    = self::normalizeDateYMD((string) $r['start_date']);
            $eDate    = self::normalizeDateYMD((string) $r['end_date']);
            $title    = self::buildLeaveEventTitle($r);
            $empLabel = self::formatLastNameFirstInitial($r);

            $events[] = [
                'id'            => !empty($r['google_event_id']) ? (string) $r['google_event_id'] : ('local_leave_' . $lid),
                'google_id'     => !empty($r['google_event_id']) ? (string) $r['google_event_id'] : null,
                'entity_id'     => (string) $lid,
                'employee_id'   => (string) $empId,
                'title'         => $title,
                'start'         => $sDate,
                'end'           => $eDate,
                'end_exclusive' => self::toExclusiveEndDate($eDate),
                'type'          => 'leave',
                'sync_status'   => (string) ($r['calendar_sync_status'] ?? self::STATUS_NOT_APPLICABLE),
                'details'       => [
                    'type_label'      => 'Approved Leave',
                    'leave_type_name' => (string) ($r['leave_type_name'] ?? 'Leave'),
                    'employee_label'  => $empLabel,
                    'total_days'      => (float) ($r['total_leave_days'] ?? 1),
                ],
            ];
        }

        // 2. Service Credit Upload Batches in [$startYmd, $endYmd] — Admin & Principal views ONLY
        if ($onlyEmployeeId === null || $onlyEmployeeId <= 0) {
            $batchStmt = $this->pdo->prepare("
                SELECT
                    b.upload_batch_id,
                    DATE(COALESCE(b.posted_at, b.uploaded_at)) AS upload_date,
                    COUNT(DISTINCT t.employee_id) AS employee_count
                FROM credit_upload_batches b
                INNER JOIN service_credit_transactions t
                    ON t.upload_batch_id = b.upload_batch_id
                   AND t.transaction_type = 'EARNED'
                WHERE DATE(COALESCE(b.posted_at, b.uploaded_at)) BETWEEN ? AND ?
                GROUP BY b.upload_batch_id, DATE(COALESCE(b.posted_at, b.uploaded_at))
                ORDER BY upload_date ASC, b.upload_batch_id ASC
            ");
            $batchStmt->execute([$startYmd, $endYmd]);
            $batchRows = $batchStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($batchRows as $b) {
                $bid      = (int) $b['upload_batch_id'];
                $uDate    = self::normalizeDateYMD((string) $b['upload_date']);
                $empCount = max(1, (int) ($b['employee_count'] ?? 1));
                $title    = sprintf('Service Credits Uploaded (%d Employee(s))', $empCount);

                $events[] = [
                    'id'            => 'local_sc_batch_' . $bid,
                    'google_id'     => null,
                    'entity_id'     => (string) $bid,
                    'title'         => $title,
                    'start'         => $uDate,
                    'end'           => $uDate,
                    'end_exclusive' => self::toExclusiveEndDate($uDate),
                    'type'          => 'service_credit_upload',
                    'sync_status'   => self::STATUS_SYNCED,
                    'details'       => [
                        'type_label'     => 'Service Credit Upload',
                        'employee_count' => $empCount,
                    ],
                ];
            }
        }

        return $events;
    }

    /**
     * Filter Google Calendar API events for a specific employee (User view):
     * - Excludes global `service_credit_upload` events (Admin & Principal views only).
     * - Keeps `leave` events only if they belong to $onlyEmployeeId (matched via
     *   persys_employee_id or the employee's local MySQL leave_request_id / google_event_id).
     *
     * @param array<int, array<string, mixed>> $googleEvents
     * @param array<int, array<string, mixed>> $employeeLocalEvents
     * @return array<int, array<string, mixed>>
     */
    private function filterGoogleEventsForEmployee(
        array $googleEvents,
        array $employeeLocalEvents,
        int $onlyEmployeeId
    ): array {
        $ownedLeaveIds  = [];
        $ownedGoogleIds = [];
        $empIdStr       = (string) $onlyEmployeeId;

        foreach ($employeeLocalEvents as $lEv) {
            if (($lEv['type'] ?? '') !== 'leave') {
                continue;
            }
            if (!empty($lEv['entity_id'])) {
                $ownedLeaveIds[(string) $lEv['entity_id']] = true;
            }
            if (!empty($lEv['google_id'])) {
                $ownedGoogleIds[(string) $lEv['google_id']] = true;
            }
        }

        $filtered = [];
        foreach ($googleEvents as $gEv) {
            // Global Service Credit Upload dates are restricted to Admin & Principal views only
            if (($gEv['type'] ?? '') === 'service_credit_upload') {
                continue;
            }

            // Leave events: keep only if owned by $onlyEmployeeId
            $evEmpId    = (string) ($gEv['employee_id'] ?? '');
            $evEntityId = (string) ($gEv['entity_id'] ?? '');
            $evGoogleId = (string) ($gEv['google_id'] ?? $gEv['id'] ?? '');

            if (
                ($evEmpId !== '' && $evEmpId === $empIdStr) ||
                ($evEntityId !== '' && isset($ownedLeaveIds[$evEntityId])) ||
                ($evGoogleId !== '' && isset($ownedGoogleIds[$evGoogleId]))
            ) {
                $filtered[] = $gEv;
            }
        }

        return $filtered;
    }

    /**
     * Merge Google Calendar events with any local MySQL events that haven't synced to Google yet
     * so newly approved leaves or pre-existing local records always appear on the calendar.
     *
     * @param array<int, array<string, mixed>> $googleEvents
     * @param array<int, array<string, mixed>> $localEvents
     * @return array<int, array<string, mixed>>
     */
    private function mergeGoogleAndLocalUnsyncedEvents(array $googleEvents, array $localEvents): array
    {
        $seenEntityKeys = [];
        $seenGoogleIds  = [];

        foreach ($googleEvents as $gEv) {
            if (!empty($gEv['google_id'])) {
                $seenGoogleIds[(string) $gEv['google_id']] = true;
            }
            if (!empty($gEv['entity_id']) && !empty($gEv['type'])) {
                $seenEntityKeys[$gEv['type'] . ':' . $gEv['entity_id']] = true;
            }
        }

        $merged = $googleEvents;

        foreach ($localEvents as $lEv) {
            $gId = (string) ($lEv['google_id'] ?? '');
            $eKey = ($lEv['type'] ?? '') . ':' . ($lEv['entity_id'] ?? '');

            if (($gId !== '' && isset($seenGoogleIds[$gId])) || isset($seenEntityKeys[$eKey])) {
                continue;
            }
            $merged[] = $lEv;
        }

        usort($merged, static function (array $a, array $b): int {
            $cmp = strcmp((string) ($a['start'] ?? ''), (string) ($b['start'] ?? ''));
            if ($cmp !== 0) {
                return $cmp;
            }
            return strcmp((string) ($a['title'] ?? ''), (string) ($b['title'] ?? ''));
        });

        return $merged;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchLeaveRecordById(int $leaveId): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT
                lr.leave_request_id,
                lr.request_number,
                lr.employee_id,
                lr.leave_type_id,
                lr.start_datetime,
                lr.end_datetime,
                lr.total_leave_days,
                lr.status,
                lr.google_event_id,
                lr.calendar_sync_status,
                e.first_name,
                e.middle_name,
                e.last_name,
                p.position_name AS position,
                e.personnel_type,
                lt.leave_type_name
            FROM leave_requests lr
            INNER JOIN employees e    ON e.employee_id = lr.employee_id
            LEFT JOIN positions p     ON p.position_id = e.position_id
            INNER JOIN leave_types lt ON lt.leave_type_id = lr.leave_type_id
            WHERE lr.leave_request_id = ?
            LIMIT 1
        ");
        $stmt->execute([$leaveId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function updateLeaveSyncColumns(int $leaveId, ?string $googleEventId, string $syncStatus): void
    {
        try {
            $stmt = $this->pdo->prepare("
                UPDATE leave_requests
                SET google_event_id = ?,
                    calendar_sync_status = ?
                WHERE leave_request_id = ?
            ");
            $stmt->execute([$googleEventId, $syncStatus, $leaveId]);
        } catch (Throwable $e) {
            error_log("PERSYS GoogleCalendarService::updateLeaveSyncColumns error: " . $e->getMessage());
        }
    }

    /**
     * Insert or update a pending job in `calendar_sync_queue`.
     *
     * @param array<string, mixed> $payload
     */
    private function enqueueSyncJob(
        string $entityType,
        string $entityId,
        string $action,
        ?string $googleEventId,
        array $payload,
        ?string $lastError = null
    ): void {
        try {
            $payloadJson = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);

            // Check if an active PENDING/FAILED job already exists for this entity
            $findStmt = $this->pdo->prepare("
                SELECT id
                FROM calendar_sync_queue
                WHERE entity_type = ?
                  AND entity_id = ?
                  AND status IN ('PENDING', 'FAILED')
                ORDER BY id DESC
                LIMIT 1
            ");
            $findStmt->execute([$entityType, $entityId]);
            $existingId = $findStmt->fetchColumn();

            if ($existingId !== false && $existingId) {
                $updStmt = $this->pdo->prepare("
                    UPDATE calendar_sync_queue
                    SET action = ?,
                        google_event_id = COALESCE(?, google_event_id),
                        payload_json = ?,
                        status = 'PENDING',
                        last_error = ?
                    WHERE id = ?
                ");
                $updStmt->execute([$action, $googleEventId, $payloadJson, $lastError, (int) $existingId]);
                return;
            }

            $insStmt = $this->pdo->prepare("
                INSERT INTO calendar_sync_queue (
                    entity_type,
                    entity_id,
                    action,
                    google_event_id,
                    payload_json,
                    status,
                    retry_count,
                    last_error,
                    created_at
                ) VALUES (?, ?, ?, ?, ?, 'PENDING', 0, ?, NOW())
            ");
            $insStmt->execute([
                $entityType,
                $entityId,
                $action,
                $googleEventId,
                $payloadJson,
                $lastError,
            ]);
        } catch (Throwable $e) {
            error_log('PERSYS GoogleCalendarService::enqueueSyncJob error: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function recordCompletedSyncJob(
        string $entityType,
        string $entityId,
        string $action,
        string $googleEventId,
        array $payload
    ): void {
        try {
            $payloadJson = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
            $stmt = $this->pdo->prepare("
                INSERT INTO calendar_sync_queue (
                    entity_type,
                    entity_id,
                    action,
                    google_event_id,
                    payload_json,
                    status,
                    retry_count,
                    last_error,
                    created_at,
                    synced_at
                ) VALUES (?, ?, ?, ?, ?, 'SYNCED', 0, NULL, NOW(), NOW())
            ");
            $stmt->execute([$entityType, $entityId, $action, $googleEventId, $payloadJson]);
        } catch (Throwable $ignore) {
        }
    }

    private function markEntityQueueJobsSynced(string $entityType, string $entityId, ?string $googleEventId): void
    {
        try {
            $stmt = $this->pdo->prepare("
                UPDATE calendar_sync_queue
                SET status = 'SYNCED',
                    google_event_id = COALESCE(?, google_event_id),
                    last_error = NULL,
                    synced_at = NOW()
                WHERE entity_type = ?
                  AND entity_id = ?
                  AND status IN ('PENDING', 'FAILED')
            ");
            $stmt->execute([$googleEventId, $entityType, $entityId]);
        } catch (Throwable $ignore) {
        }
    }

    private function cancelPendingCreateUpdateJobs(string $entityType, string $entityId): void
    {
        try {
            $stmt = $this->pdo->prepare("
                DELETE FROM calendar_sync_queue
                WHERE entity_type = ?
                  AND entity_id = ?
                  AND action IN ('CREATE', 'UPDATE')
                  AND status IN ('PENDING', 'FAILED')
            ");
            $stmt->execute([$entityType, $entityId]);
        } catch (Throwable $ignore) {
        }
    }

    private function resolveKeyPath(string $configuredPath): string
    {
        // 1. Check Render Secret File path directly at runtime first
        $renderSecretPath = '/etc/secrets/google-service-account.json';
        if (is_file($renderSecretPath) && is_readable($renderSecretPath)) {
            return $renderSecretPath;
        }

        // 2. Fall back to configured or default local backend path
        if ($configuredPath === '') {
            return __DIR__ . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'keys' . DIRECTORY_SEPARATOR . 'google-service-account.json';
        }
        // Check if already an absolute path (Windows or Linux)
        if (
            str_starts_with($configuredPath, '/') ||
            preg_match('/^[A-Za-z]:[\\\\\\/]/', $configuredPath) === 1
        ) {
            return $configuredPath;
        }
        return __DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $configuredPath);
    }

    private function resolveCacheDir(): string
    {
        $primary = __DIR__ . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'calendar_cache';
        if (!is_dir($primary)) {
            @mkdir($primary, 0775, true);
        }
        if (is_dir($primary) && is_writable($primary)) {
            return $primary;
        }
        $fallback = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'persys_calendar_cache';
        if (!is_dir($fallback)) {
            @mkdir($fallback, 0775, true);
        }
        return $fallback;
    }

    private function getCacheFilePath(string $startYmd, string $endYmd): string
    {
        $hash = md5($this->calendarId . ':' . $startYmd . ':' . $endYmd);
        return $this->cacheDir . DIRECTORY_SEPARATOR . 'gcal_' . $hash . '.json';
    }

    public function invalidateCache(): void
    {
        $files = glob($this->cacheDir . DIRECTORY_SEPARATOR . 'gcal_*.json');
        if (is_array($files)) {
            foreach ($files as $file) {
                @unlink($file);
            }
        }
    }
}
