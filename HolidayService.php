<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';

/**
 * HolidayService
 * --------------
 * Offline-first Philippine Holiday integration for PERSYS using the free
 * Nager.Date Community WebApi v4 (`GET https://nagerholidays.com/api/v4/Holidays/PH/{year}`).
 *
 * Rules:
 *   - Uses native PHP cURL with short timeouts (5s connect, 8s total) wrapped in try/catch.
 *   - Never called during daily leave filing, dashboard loading, or report generation:
 *     all runtime methods read strictly from the local MySQL `holidays` table.
 *   - Re-syncing from API preserves admin `MANUAL` holiday entries on the same date.
 */
final class HolidayService
{
    public const API_BASE_URL = 'https://nagerholidays.com/api/v4/Holidays/PH/';
    public const CONNECT_TIMEOUT_SECONDS = 5;
    public const REQUEST_TIMEOUT_SECONDS = 8;

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        date_default_timezone_set('Asia/Manila');
        $this->pdo = $pdo ?? db();
        self::ensureSchema($this->pdo);
    }

    /**
     * Idempotently ensure the `holidays` table exists in MySQL / MariaDB.
     */
    public static function ensureSchema(?PDO $pdo = null): void
    {
        static $initialized = false;
        if ($initialized) {
            return;
        }

        $pdo = $pdo ?? db();
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `holidays` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `holiday_date` DATE NOT NULL UNIQUE,
                `name` VARCHAR(150) NOT NULL,
                `year` SMALLINT NOT NULL,
                `source` VARCHAR(20) NOT NULL DEFAULT 'API',
                `created_by` VARCHAR(64) NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX `idx_holidays_year` (`year`),
                INDEX `idx_holidays_source` (`source`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $initialized = true;
    }

    /**
     * Sync Philippine public holidays for a specific year from Nager.Date v4 API
     * into the local MySQL `holidays` table while preserving `MANUAL` overrides.
     *
     * @return array<string, mixed>
     */
    public function syncYear(int $year): array
    {
        if ($year < 2000 || $year > 2100) {
            return [
                'success' => false,
                'offline' => false,
                'year'    => $year,
                'synced'  => 0,
                'message' => 'Year must be between 2000 and 2100.',
            ];
        }

        if (!function_exists('curl_init')) {
            return [
                'success' => false,
                'offline' => true,
                'year'    => $year,
                'synced'  => 0,
                'message' => 'PHP cURL extension is not enabled on this server. Existing cached holidays remain intact.',
            ];
        }

        $url = self::API_BASE_URL . $year;

        try {
            $ch = curl_init($url);
            if ($ch === false) {
                throw new RuntimeException('Failed to initialize cURL session.');
            }

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 3,
                CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
                CURLOPT_TIMEOUT        => self::REQUEST_TIMEOUT_SECONDS,
                CURLOPT_HTTPHEADER     => [
                    'Accept: application/json',
                    'User-Agent: PERSYS-HolidaySync/1.0',
                ],
            ]);

            $responseBody = curl_exec($ch);
            $curlErrno    = curl_errno($ch);
            $curlError    = curl_error($ch);
            $httpCode     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($responseBody === false || $curlErrno !== 0) {
                return [
                    'success' => false,
                    'offline' => true,
                    'year'    => $year,
                    'synced'  => 0,
                    'message' => sprintf(
                        'Unable to reach the Philippine Holiday API (offline or connection timed out: %s). Existing cached holidays were preserved.',
                        $curlError !== '' ? $curlError : 'network unreachable'
                    ),
                ];
            }

            if ($httpCode !== 200) {
                return [
                    'success' => false,
                    'offline' => $httpCode === 0 || $httpCode >= 500,
                    'year'    => $year,
                    'synced'  => 0,
                    'message' => sprintf(
                        'Holiday API returned HTTP %d for %d. Existing cached holidays were preserved.',
                        $httpCode,
                        $year
                    ),
                ];
            }

            $decoded = json_decode((string) $responseBody, true);
            if (!is_array($decoded)) {
                return [
                    'success' => false,
                    'offline' => false,
                    'year'    => $year,
                    'synced'  => 0,
                    'message' => 'Holiday API returned an invalid JSON payload. Existing cached holidays were preserved.',
                ];
            }

            // Deduplicate by YYYY-MM-DD (keep national / primary entries cleanly)
            $normalizedByDate = [];
            foreach ($decoded as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $rawDate = trim((string) ($item['date'] ?? ''));
                $rawName = trim((string) ($item['name'] ?? ($item['localName'] ?? '')));

                if ($rawDate === '' || $rawName === '') {
                    continue;
                }

                $ymd = self::normalizeDateYMD($rawDate);
                if ($ymd === null) {
                    continue;
                }

                // Truncate safely to column limit (VARCHAR 150)
                if (function_exists('mb_substr')) {
                    $cleanName = mb_substr($rawName, 0, 150, 'UTF-8');
                } else {
                    $cleanName = substr($rawName, 0, 150);
                }

                $itemYear = (int) substr($ymd, 0, 4);
                if (!isset($normalizedByDate[$ymd])) {
                    $normalizedByDate[$ymd] = [
                        'date' => $ymd,
                        'name' => $cleanName,
                        'year' => $itemYear,
                    ];
                } elseif (stripos($normalizedByDate[$ymd]['name'], $cleanName) === false) {
                    $combined = $normalizedByDate[$ymd]['name'] . ' / ' . $cleanName;
                    $normalizedByDate[$ymd]['name'] = function_exists('mb_substr')
                        ? mb_substr($combined, 0, 150, 'UTF-8')
                        : substr($combined, 0, 150);
                }
            }

            if (empty($normalizedByDate)) {
                return [
                    'success' => false,
                    'offline' => false,
                    'year'    => $year,
                    'synced'  => 0,
                    'message' => "Holiday API returned 0 valid holiday records for {$year}. Existing cached holidays were preserved.",
                ];
            }

            // Upsert into local `holidays` while strictly preserving MANUAL entries
            $upsertStmt = $this->pdo->prepare("
                INSERT INTO holidays (holiday_date, name, year, source, created_by, created_at, updated_at)
                VALUES (:holiday_date, :name, :year, 'API', NULL, NOW(), NOW())
                ON DUPLICATE KEY UPDATE
                    name       = IF(source = 'API', VALUES(name), name),
                    year       = IF(source = 'API', VALUES(year), year),
                    updated_at = IF(source = 'API', NOW(), updated_at)
            ");

            $this->pdo->beginTransaction();
            try {
                $processedCount = 0;
                foreach ($normalizedByDate as $entry) {
                    $upsertStmt->execute([
                        ':holiday_date' => $entry['date'],
                        ':name'         => $entry['name'],
                        ':year'         => $entry['year'],
                    ]);
                    $processedCount++;
                }
                $this->pdo->commit();
            } catch (Throwable $dbErr) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $dbErr;
            }

            $this->recordLastSyncTimestamp($year);

            return [
                'success' => true,
                'offline' => false,
                'year'    => $year,
                'synced'  => $processedCount,
                'message' => sprintf(
                    'Synced %d official Philippine holiday(s) for %d (manual school holidays preserved).',
                    $processedCount,
                    $year
                ),
            ];
        } catch (Throwable $e) {
            error_log("PERSYS HolidayService::syncYear({$year}) error: " . $e->getMessage());
            return [
                'success' => false,
                'offline' => true,
                'year'    => $year,
                'synced'  => 0,
                'message' => 'Unable to sync Philippine holidays right now (server offline or API unreachable). Existing cached holidays remain intact.',
            ];
        }
    }

    /**
     * Sync both the current year and next year so December–January leave spans
     * always calculate accurately.
     *
     * @return array<string, mixed>
     */
    public function syncCurrentAndNextYear(): array
    {
        $currentYear = (int) date('Y');
        $nextYear    = $currentYear + 1;

        $resCurrent = $this->syncYear($currentYear);
        $resNext    = $this->syncYear($nextYear);

        $totalSynced = (int) ($resCurrent['synced'] ?? 0) + (int) ($resNext['synced'] ?? 0);
        $bothOk      = !empty($resCurrent['success']) && !empty($resNext['success']);
        $anyOk       = !empty($resCurrent['success']) || !empty($resNext['success']);
        $anyOffline  = !empty($resCurrent['offline']) || !empty($resNext['offline']);

        if ($bothOk) {
            $message = sprintf(
                'Synced %d Philippine holiday(s) across %d (%d) and %d (%d). Manual school holidays were preserved.',
                $totalSynced,
                $currentYear,
                (int) ($resCurrent['synced'] ?? 0),
                $nextYear,
                (int) ($resNext['synced'] ?? 0)
            );
        } elseif ($anyOk) {
            $message = trim(
                ($resCurrent['message'] ?? '') . ' ' . ($resNext['message'] ?? '')
            );
        } else {
            $message = (string) ($resCurrent['message'] ?? 'Unable to sync Philippine holidays (offline).');
        }

        return [
            'success'      => $anyOk,
            'all_success'  => $bothOk,
            'offline'      => !$anyOk && $anyOffline,
            'years'        => [$currentYear, $nextYear],
            'total_synced' => $totalSynced,
            'results'      => [
                (string) $currentYear => $resCurrent,
                (string) $nextYear    => $resNext,
            ],
            'message'      => $message,
        ];
    }

    /**
     * Fetch cached holidays from local MySQL within [$startDate, $endDate] inclusive.
     *
     * @return array<int, array{id: int, holiday_date: string, date: string, name: string, year: int, source: string, created_by: ?string}>
     */
    public function getHolidaysInRange(string $startDate, string $endDate): array
    {
        $startYmd = self::normalizeDateYMD($startDate);
        $endYmd   = self::normalizeDateYMD($endDate);

        if ($startYmd === null || $endYmd === null) {
            return [];
        }
        if ($endYmd < $startYmd) {
            [$startYmd, $endYmd] = [$endYmd, $startYmd];
        }

        $stmt = $this->pdo->prepare("
            SELECT id, holiday_date, name, year, source, created_by
            FROM holidays
            WHERE holiday_date BETWEEN ? AND ?
            ORDER BY holiday_date ASC
        ");
        $stmt->execute([$startYmd, $endYmd]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static function (array $row): array {
            $d = (string) $row['holiday_date'];
            return [
                'id'           => (int) $row['id'],
                'holiday_date' => $d,
                'date'         => $d,
                'name'         => (string) $row['name'],
                'year'         => (int) $row['year'],
                'source'       => strtoupper((string) ($row['source'] ?? 'API')),
                'created_by'   => $row['created_by'] !== null ? (string) $row['created_by'] : null,
            ];
        }, $rows);
    }

    /**
     * Fetch all cached holidays for a specific year (or all years if null).
     *
     * @return array<int, array{id: int, holiday_date: string, date: string, name: string, year: int, source: string, created_by: ?string}>
     */
    public function getHolidaysByYear(?int $year = null): array
    {
        if ($year !== null && $year > 0) {
            $stmt = $this->pdo->prepare("
                SELECT id, holiday_date, name, year, source, created_by
                FROM holidays
                WHERE year = ?
                ORDER BY holiday_date ASC
            ");
            $stmt->execute([$year]);
        } else {
            $stmt = $this->pdo->query("
                SELECT id, holiday_date, name, year, source, created_by
                FROM holidays
                ORDER BY holiday_date ASC
            ");
        }

        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return array_map(static function (array $row): array {
            $d = (string) $row['holiday_date'];
            return [
                'id'           => (int) $row['id'],
                'holiday_date' => $d,
                'date'         => $d,
                'name'         => (string) $row['name'],
                'year'         => (int) $row['year'],
                'source'       => strtoupper((string) ($row['source'] ?? 'API')),
                'created_by'   => $row['created_by'] !== null ? (string) $row['created_by'] : null,
            ];
        }, $rows);
    }

    /**
     * Return summary metadata for Admin Settings (cached counts, years, last synced timestamp).
     *
     * @return array<string, mixed>
     */
    public function getStatusSummary(): array
    {
        $stmt = $this->pdo->query("
            SELECT
                COUNT(*) AS total_count,
                SUM(CASE WHEN source = 'API' THEN 1 ELSE 0 END) AS api_count,
                SUM(CASE WHEN source = 'MANUAL' THEN 1 ELSE 0 END) AS manual_count,
                MAX(CASE WHEN source = 'API' THEN updated_at ELSE NULL END) AS last_api_updated
            FROM holidays
        ");
        $counts = $stmt ? ($stmt->fetch(PDO::FETCH_ASSOC) ?: []) : [];

        $yearsStmt = $this->pdo->query("
            SELECT year, COUNT(*) AS cnt
            FROM holidays
            GROUP BY year
            ORDER BY year ASC
        ");
        $yearRows = $yearsStmt ? $yearsStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        $years    = array_map(static fn(array $r): int => (int) $r['year'], $yearRows);

        $lastSyncedAt = $this->getRecordedLastSyncTimestamp();
        if (!$lastSyncedAt && !empty($counts['last_api_updated'])) {
            $lastSyncedAt = (string) $counts['last_api_updated'];
        }

        return [
            'total_count'    => (int) ($counts['total_count'] ?? 0),
            'api_count'      => (int) ($counts['api_count'] ?? 0),
            'manual_count'   => (int) ($counts['manual_count'] ?? 0),
            'years'          => $years,
            'last_synced_at' => $lastSyncedAt,
        ];
    }

    /**
     * Calculate exact net working leave days between [$startDate, $endDate] inclusive.
     * Excludes Saturdays, Sundays, AND any weekday matching a cached `holiday_date` in MySQL.
     *
     * @return array{
     *   start_date: string,
     *   end_date: string,
     *   total_calendar_days: int,
     *   net_working_days: int,
     *   excluded_weekends: array<int, string>,
     *   excluded_holidays: array<int, array{date: string, name: string, source: string}>,
     *   valid_leave_dates: array<int, string>
     * }
     */
    public function calculateLeaveDays(string $startDate, string $endDate): array
    {
        $startYmd = self::normalizeDateYMD($startDate);
        $endYmd   = self::normalizeDateYMD($endDate);

        if ($startYmd === null || $endYmd === null) {
            throw new InvalidArgumentException('Please provide valid start and end dates (YYYY-MM-DD).');
        }

        if ($endYmd < $startYmd) {
            throw new InvalidArgumentException('End date cannot be earlier than start date.');
        }

        $startDt = new DateTimeImmutable($startYmd . ' 00:00:00', new DateTimeZone('Asia/Manila'));
        $endDt   = new DateTimeImmutable($endYmd . ' 00:00:00', new DateTimeZone('Asia/Manila'));

        $diffDays = (int) $startDt->diff($endDt)->days;
        if ($diffDays > 366) {
            throw new InvalidArgumentException('Leave date range cannot exceed 366 days.');
        }

        $holidaysInRange = $this->getHolidaysInRange($startYmd, $endYmd);
        $holidayMap = [];
        foreach ($holidaysInRange as $h) {
            $holidayMap[$h['holiday_date']] = $h;
        }

        $totalCalendarDays = 0;
        $excludedWeekends  = [];
        $excludedHolidays  = [];
        $validLeaveDates   = [];

        $cursor = $startDt;
        while ($cursor <= $endDt) {
            $totalCalendarDays++;
            $ymd = $cursor->format('Y-m-d');
            $dayOfWeek = (int) $cursor->format('N'); // 1=Mon .. 6=Sat, 7=Sun

            if ($dayOfWeek >= 6) {
                $excludedWeekends[] = $ymd;
                if (isset($holidayMap[$ymd])) {
                    $excludedHolidays[] = [
                        'date'   => $ymd,
                        'name'   => $holidayMap[$ymd]['name'],
                        'source' => $holidayMap[$ymd]['source'],
                    ];
                }
            } elseif (isset($holidayMap[$ymd])) {
                $excludedHolidays[] = [
                    'date'   => $ymd,
                    'name'   => $holidayMap[$ymd]['name'],
                    'source' => $holidayMap[$ymd]['source'],
                ];
            } else {
                $validLeaveDates[] = $ymd;
            }

            $cursor = $cursor->modify('+1 day');
        }

        return [
            'start_date'          => $startYmd,
            'end_date'            => $endYmd,
            'total_calendar_days' => $totalCalendarDays,
            'net_working_days'    => count($validLeaveDates),
            'excluded_weekends'   => $excludedWeekends,
            'excluded_holidays'   => $excludedHolidays,
            'valid_leave_dates'   => $validLeaveDates,
        ];
    }

    /**
     * Find the inclusive end date (YYYY-MM-DD) that yields `$workingDays` net working days
     * starting from `$startDate`, skipping Saturdays, Sundays, and cached holidays.
     */
    public function findEndDateForWorkingDays(string $startDate, int $workingDays): string
    {
        $startYmd = self::normalizeDateYMD($startDate);
        if ($startYmd === null) {
            throw new InvalidArgumentException('Please provide a valid start date (YYYY-MM-DD).');
        }
        $target = max(1, $workingDays);

        $tz      = new DateTimeZone('Asia/Manila');
        $startDt = new DateTimeImmutable($startYmd . ' 00:00:00', $tz);
        $lookaheadDays = max(45, $target * 4);
        $lookaheadEnd  = $startDt->modify('+' . $lookaheadDays . ' days')->format('Y-m-d');

        $holidaysInRange = $this->getHolidaysInRange($startYmd, $lookaheadEnd);
        $holidaySet = [];
        foreach ($holidaysInRange as $h) {
            $holidaySet[$h['holiday_date']] = true;
        }

        $counted = 0;
        $cursor  = $startDt;
        $safety  = 0;
        while ($safety < 366) {
            $safety++;
            $ymd = $cursor->format('Y-m-d');
            $dow = (int) $cursor->format('N');
            if ($dow < 6 && !isset($holidaySet[$ymd])) {
                $counted++;
                if ($counted >= $target) {
                    return $ymd;
                }
            }
            $cursor = $cursor->modify('+1 day');
        }

        return $cursor->format('Y-m-d');
    }

    /**
     * Build a clear, human-readable error message when `net_working_days === 0`.
     *
     * @param array<string, mixed> $calc
     */
    public static function buildZeroWorkingDaysMessage(array $calc): string
    {
        $excludedHolidays = $calc['excluded_holidays'] ?? [];
        $startDate = (string) ($calc['start_date'] ?? '');
        $endDate   = (string) ($calc['end_date'] ?? '');

        if (!empty($excludedHolidays)) {
            if ($startDate === $endDate && count($excludedHolidays) === 1) {
                $h = $excludedHolidays[0];
                $fmtDate = self::formatReadableDate((string) $h['date']);
                $hName = (string) $h['name'];
                $kind = strtoupper((string) ($h['source'] ?? 'API')) === 'MANUAL'
                    ? 'school / local holiday'
                    : 'public holiday';
                return "{$fmtDate} is a {$kind} ({$hName}). You cannot file a leave on a non-working holiday.";
            }

            $names = array_map(
                static fn(array $h): string => sprintf('%s (%s)', $h['name'], self::formatReadableDate((string) $h['date'])),
                $excludedHolidays
            );
            return 'The selected dates contain 0 working days because they fall solely on weekends and/or holidays: '
                . implode(', ', $names)
                . '. Please choose working days.';
        }

        if ($startDate === $endDate && $startDate !== '') {
            $fmtDate = self::formatReadableDate($startDate);
            return "{$fmtDate} falls on a weekend. Leave requests must include at least 1 working day.";
        }

        return 'The selected date range contains 0 working days (weekends only). Please choose at least 1 working day.';
    }

    /**
     * Add or override a manual school/local holiday (`source = 'MANUAL'`).
     *
     * @return array{id: int, holiday_date: string, date: string, name: string, year: int, source: string, created_by: ?string}
     */
    public function addManualHoliday(string $date, string $name, string $adminId): array
    {
        $ymd = self::normalizeDateYMD($date);
        if ($ymd === null) {
            throw new InvalidArgumentException('Please provide a valid holiday date (YYYY-MM-DD).');
        }

        $cleanName = trim($name);
        if ($cleanName === '') {
            throw new InvalidArgumentException('Holiday name is required.');
        }

        if (function_exists('mb_strlen') ? mb_strlen($cleanName, 'UTF-8') > 150 : strlen($cleanName) > 150) {
            throw new InvalidArgumentException('Holiday name must be 150 characters or fewer.');
        }

        $year = (int) substr($ymd, 0, 4);
        $cleanAdminId = trim($adminId) !== '' ? substr(trim($adminId), 0, 64) : null;

        // Upsert: allows an admin to add a new manual date or explicitly override an API holiday with a MANUAL entry
        $stmt = $this->pdo->prepare("
            INSERT INTO holidays (holiday_date, name, year, source, created_by, created_at, updated_at)
            VALUES (:holiday_date, :name, :year, 'MANUAL', :created_by, NOW(), NOW())
            ON DUPLICATE KEY UPDATE
                name       = VALUES(name),
                year       = VALUES(year),
                source     = 'MANUAL',
                created_by = VALUES(created_by),
                updated_at = NOW()
        ");
        $stmt->execute([
            ':holiday_date' => $ymd,
            ':name'         => $cleanName,
            ':year'         => $year,
            ':created_by'   => $cleanAdminId,
        ]);

        $fetchStmt = $this->pdo->prepare("
            SELECT id, holiday_date, name, year, source, created_by
            FROM holidays
            WHERE holiday_date = ?
            LIMIT 1
        ");
        $fetchStmt->execute([$ymd]);
        $row = $fetchStmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new RuntimeException('Unable to retrieve saved manual holiday.');
        }

        return [
            'id'           => (int) $row['id'],
            'holiday_date' => (string) $row['holiday_date'],
            'date'         => (string) $row['holiday_date'],
            'name'         => (string) $row['name'],
            'year'         => (int) $row['year'],
            'source'       => (string) $row['source'],
            'created_by'   => $row['created_by'] !== null ? (string) $row['created_by'] : null,
        ];
    }

    /**
     * Retroactively reconcile overlapping Approved and Pending leave requests
     * after a new holiday is added on `$holidayDate`.
     *
     * Rules:
     *  - Only ever reduces `total_leave_days` / `DEDUCTED` credits (100% idempotent; never increases).
     *  - Weekends are already excluded from working days, so weekend holidays produce 0 adjustments.
     *  - Approved leaves: adjusts `leave_requests.total_leave_days` and updates the existing
     *    `DEDUCTED` row in `service_credit_transactions` (or deletes it if reduced to 0.00,
     *    keeping the leave `Approved` with 0.00 deducted).
     *  - Pending leaves: recalculates `leave_requests.total_leave_days` so future approval deducts accurately.
     *
     * @return array{
     *   holiday_date: string,
     *   holiday_name: string,
     *   approved_adjusted_count: int,
     *   pending_adjusted_count: int,
     *   total_credits_refunded: float,
     *   refunded_items: array<int, array<string, mixed>>
     * }
     */
    public function reconcileOverlappingLeavesForHoliday(string $holidayDate, string $holidayName): array
    {
        $ymd = self::normalizeDateYMD($holidayDate);
        $result = [
            'holiday_date'            => $ymd ?? $holidayDate,
            'holiday_name'            => trim($holidayName),
            'approved_adjusted_count' => 0,
            'pending_adjusted_count'  => 0,
            'total_credits_refunded'  => 0.0,
            'refunded_items'          => [],
        ];

        if ($ymd === null) {
            return $result;
        }

        // Weekends are already excluded from leave working-day calculations.
        $dt = new DateTimeImmutable($ymd . ' 00:00:00', new DateTimeZone('Asia/Manila'));
        if ((int) $dt->format('N') >= 6) {
            return $result;
        }

        $startedTx = false;
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            $stmt = $this->pdo->prepare("
                SELECT
                    lr.leave_request_id,
                    lr.request_number,
                    lr.employee_id,
                    lr.start_datetime,
                    lr.end_datetime,
                    lr.total_leave_days,
                    lr.status,
                    lr.credit_type_id,
                    e.first_name,
                    e.middle_name,
                    e.last_name,
                    e.deped_email,
                    lt.leave_type_name,
                    sct.credit_type_name
                FROM leave_requests lr
                INNER JOIN employees e ON e.employee_id = lr.employee_id
                INNER JOIN leave_types lt ON lt.leave_type_id = lr.leave_type_id
                LEFT JOIN service_credit_types sct ON sct.credit_type_id = lr.credit_type_id
                WHERE lr.status IN ('Approved', 'Pending')
                  AND lr.start_datetime IS NOT NULL
                  AND lr.end_datetime IS NOT NULL
                  AND DATE(lr.start_datetime) <= ?
                  AND DATE(lr.end_datetime) >= ?
                  AND lr.total_leave_days > 0
                FOR UPDATE
            ");
            $stmt->execute([$ymd, $ymd]);
            $overlapping = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $updateLeaveStmt = $this->pdo->prepare("
                UPDATE leave_requests
                SET total_leave_days = ?
                WHERE leave_request_id = ?
            ");
            $lockEmpStmt = $this->pdo->prepare("
                SELECT employee_id FROM employees WHERE employee_id = ? FOR UPDATE
            ");
            $fetchDeductedStmt = $this->pdo->prepare("
                SELECT transaction_id, credit_amount
                FROM service_credit_transactions
                WHERE leave_request_id = ?
                  AND transaction_type = 'DEDUCTED'
                ORDER BY transaction_id ASC
                FOR UPDATE
            ");
            $updateDeductedStmt = $this->pdo->prepare("
                UPDATE service_credit_transactions
                SET credit_amount = ?
                WHERE transaction_id = ?
            ");
            $deleteDeductedByLeaveStmt = $this->pdo->prepare("
                DELETE FROM service_credit_transactions
                WHERE leave_request_id = ?
                  AND transaction_type = 'DEDUCTED'
            ");
            $deleteDeductedByIdStmt = $this->pdo->prepare("
                DELETE FROM service_credit_transactions
                WHERE transaction_id = ?
            ");

            foreach ($overlapping as $lr) {
                // Maternity Leave counts ALL calendar days (including holidays & weekends), so never reduce it
                if (str_contains(strtolower(trim((string) ($lr['leave_type_name'] ?? ''))), 'maternity')) {
                    continue;
                }

                $startYmd = self::normalizeDateYMD((string) ($lr['start_datetime'] ?? ''));
                $endYmd   = self::normalizeDateYMD((string) ($lr['end_datetime'] ?? ''));
                if ($startYmd === null || $endYmd === null) {
                    continue;
                }

                $calc       = $this->calculateLeaveDays($startYmd, $endYmd);
                $newNetDays = (float) ($calc['net_working_days'] ?? 0);
                $oldDays    = (float) ($lr['total_leave_days'] ?? 0);

                // Strictly reduce only — idempotent when re-saving or renaming a holiday
                if ($newNetDays >= $oldDays - 0.0001) {
                    continue;
                }

                $leaveId = (int) $lr['leave_request_id'];
                $status  = (string) ($lr['status'] ?? '');

                if ($status === 'Pending') {
                    $updateLeaveStmt->execute([
                        number_format($newNetDays, 2, '.', ''),
                        $leaveId,
                    ]);
                    $result['pending_adjusted_count']++;
                    continue;
                }

                if ($status === 'Approved') {
                    $lockEmpStmt->execute([(int) $lr['employee_id']]);

                    $updateLeaveStmt->execute([
                        number_format($newNetDays, 2, '.', ''),
                        $leaveId,
                    ]);

                    $fetchDeductedStmt->execute([$leaveId]);
                    $deductRows = $fetchDeductedStmt->fetchAll(PDO::FETCH_ASSOC);

                    $oldDeducted = 0.0;
                    foreach ($deductRows as $dr) {
                        $oldDeducted += (float) ($dr['credit_amount'] ?? 0);
                    }

                    $refundAmount = 0.0;
                    $newDeducted  = 0.0;

                    if ($oldDeducted > 0.0001) {
                        $newDeducted  = min($oldDeducted, $newNetDays);
                        $refundAmount = round($oldDeducted - $newDeducted, 2);

                        if ($refundAmount > 0.0001) {
                            if ($newDeducted <= 0.0001) {
                                // Full refund: remove the DEDUCTED transaction row cleanly (0.00 deducted)
                                $deleteDeductedByLeaveStmt->execute([$leaveId]);
                                $newDeducted = 0.0;
                            } else {
                                // Partial refund: update the primary DEDUCTED row to the reduced amount
                                $primaryTxId = (int) $deductRows[0]['transaction_id'];
                                $updateDeductedStmt->execute([
                                    number_format($newDeducted, 2, '.', ''),
                                    $primaryTxId,
                                ]);
                                // Clean up any duplicate rows if ever present
                                for ($i = 1; $i < count($deductRows); $i++) {
                                    $deleteDeductedByIdStmt->execute([(int) $deductRows[$i]['transaction_id']]);
                                }
                            }

                            $result['total_credits_refunded'] = round(
                                $result['total_credits_refunded'] + $refundAmount,
                                2
                            );

                            $empFullName = trim(implode(' ', array_filter([
                                trim((string) ($lr['first_name'] ?? '')),
                                trim((string) ($lr['middle_name'] ?? '')),
                                trim((string) ($lr['last_name'] ?? '')),
                            ])));

                            $result['refunded_items'][] = [
                                'leave_request_id'   => $leaveId,
                                'request_number'     => (string) ($lr['request_number'] ?: ('#' . $leaveId)),
                                'employee_id'        => (int) $lr['employee_id'],
                                'employee_name'      => $empFullName,
                                'deped_email'        => trim((string) ($lr['deped_email'] ?? '')),
                                'leave_type_name'    => (string) ($lr['leave_type_name'] ?? 'Leave'),
                                'start_date'         => $startYmd,
                                'end_date'           => $endYmd,
                                'credit_pool'        => $lr['credit_type_name'] !== null ? (string) $lr['credit_type_name'] : null,
                                'previous_deduction' => round($oldDeducted, 2),
                                'refunded_amount'    => $refundAmount,
                                'new_deduction'      => round($newDeducted, 2),
                            ];
                        }
                    }

                    $result['approved_adjusted_count']++;
                }
            }

            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $result;
    }

    /**
     * Delete a manual holiday by ID. Refuses to delete `'API'` holidays.
     *
     * @return array{deleted: bool, message: string}
     */
    public function deleteManualHoliday(int $id): array
    {
        if ($id <= 0) {
            throw new InvalidArgumentException('Invalid holiday ID.');
        }

        $checkStmt = $this->pdo->prepare("
            SELECT id, name, source
            FROM holidays
            WHERE id = ?
            LIMIT 1
        ");
        $checkStmt->execute([$id]);
        $row = $checkStmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return [
                'deleted' => false,
                'status'  => 404,
                'message' => 'Holiday record not found.',
            ];
        }

        if (strtoupper((string) ($row['source'] ?? 'API')) !== 'MANUAL') {
            return [
                'deleted' => false,
                'status'  => 403,
                'message' => 'Official API holidays cannot be deleted. Only manually added school/local holidays can be removed.',
            ];
        }

        $delStmt = $this->pdo->prepare("DELETE FROM holidays WHERE id = ? AND source = 'MANUAL'");
        $delStmt->execute([$id]);

        return [
            'deleted' => $delStmt->rowCount() > 0,
            'status'  => 200,
            'message' => sprintf('Removed manual holiday "%s".', (string) $row['name']),
        ];
    }

    /* =========================================================================
       HELPERS
       ========================================================================= */

    public static function normalizeDateYMD(string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        $ymd = substr($trimmed, 0, 10);
        $dt  = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new DateTimeZone('Asia/Manila'));
        if ($dt === false || $dt->format('Y-m-d') !== $ymd) {
            return null;
        }
        return $ymd;
    }

    public static function formatReadableDate(string $ymd): string
    {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', substr(trim($ymd), 0, 10), new DateTimeZone('Asia/Manila'));
        if ($dt === false) {
            return $ymd;
        }
        return $dt->format('M j, Y');
    }

    private function recordLastSyncTimestamp(int $year): void
    {
        try {
            $nowStr = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
            $stmt = $this->pdo->prepare("
                INSERT INTO system_job_settings (setting_key, setting_value, updated_at)
                VALUES ('ph_holidays_last_synced_at', ?, NOW())
                ON DUPLICATE KEY UPDATE
                    setting_value = VALUES(setting_value),
                    updated_at = NOW()
            ");
            $stmt->execute([$nowStr]);
        } catch (Throwable $ignore) {
            // system_job_settings may not exist yet before JobManager initializes; non-fatal
        }
    }

    private function getRecordedLastSyncTimestamp(): ?string
    {
        try {
            $stmt = $this->pdo->prepare("
                SELECT setting_value
                FROM system_job_settings
                WHERE setting_key = 'ph_holidays_last_synced_at'
                LIMIT 1
            ");
            $stmt->execute();
            $val = $stmt->fetchColumn();
            return ($val !== false && trim((string) $val) !== '') ? trim((string) $val) : null;
        } catch (Throwable $ignore) {
            return null;
        }
    }
}
