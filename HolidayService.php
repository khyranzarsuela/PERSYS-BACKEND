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
