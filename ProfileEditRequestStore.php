<?php
declare(strict_types=1);

/**
 * ProfileEditRequestStore
 * -----------------------
 * 100% offline-ready local JSON storage helper for PERSYS profile edit requests.
 * Zero database schema changes.
 *
 * File path: <PERSYS-BACKEND>/storage/profile_edit_requests.json
 * Lock path: <PERSYS-BACKEND>/storage/profile_edit_requests.lock
 *
 * Mandatory Safeguards Implemented:
 * 1. Separate lock file held across the full read-modify-write cycle.
 * 2. Atomic writes via .tmp file + fflush/fsync + rename.
 * 3. Fail loudly on JSON parse errors (never silently reset corrupt file to []).
 * 4. Strict input validation & sanitization.
 */
final class ProfileEditRequestStore
{
    public const ALLOWED_CATEGORIES = [
        'Personal Information',
        'Employee Information',
        'Both'
    ];

    public const ALLOWED_STATUSES = [
        'PENDING',
        'RESOLVED',
        'DECLINED'
    ];

    public const MIN_MESSAGE_LENGTH = 5;
    public const MAX_MESSAGE_LENGTH = 1000;
    public const MAX_ADMIN_NOTE_LENGTH = 500;

    private string $storageDir;
    private string $jsonFilePath;
    private string $lockFilePath;

    public function __construct(?string $storageDir = null)
    {
        $primaryDir = $storageDir ?? (__DIR__ . DIRECTORY_SEPARATOR . 'storage');
        $resolvedDir = $this->resolveWritableStorageDir($primaryDir);

        $this->storageDir   = $resolvedDir;
        $this->jsonFilePath = $this->storageDir . DIRECTORY_SEPARATOR . 'profile_edit_requests.json';
        $this->lockFilePath = $this->storageDir . DIRECTORY_SEPARATOR . 'profile_edit_requests.lock';

        $this->ensureInitialized();
    }

    /**
     * Ensure the storage directory and lock/json files are writable by the PHP worker process
     * (e.g. www-data on Render/Linux Docker). If the repo storage/ folder is read-only,
     * transparently fall back to sys_get_temp_dir()/persys_storage while preserving seed data.
     */
    private function resolveWritableStorageDir(string $primaryDir): string
    {
        if (!is_dir($primaryDir)) {
            @mkdir($primaryDir, 0775, true);
        }

        if (is_dir($primaryDir)) {
            @chmod($primaryDir, 0775);
            $testLock = $primaryDir . DIRECTORY_SEPARATOR . 'profile_edit_requests.lock';
            $testJson = $primaryDir . DIRECTORY_SEPARATOR . 'profile_edit_requests.json';

            if (file_exists($testLock)) {
                @chmod($testLock, 0664);
            }
            if (file_exists($testJson)) {
                @chmod($testJson, 0664);
            }

            $fp = @fopen($testLock, 'c+');
            $jsonWritable = !file_exists($testJson)
                ? is_writable($primaryDir)
                : (is_writable($testJson) && is_writable($primaryDir));

            if ($fp !== false && $jsonWritable) {
                @fclose($fp);
                return $primaryDir;
            }
            if ($fp !== false) {
                @fclose($fp);
            }
        }

        // Fallback to OS temp storage directory if container repo directory is read-only
        $fallbackDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'persys_storage';
        if (!is_dir($fallbackDir)) {
            @mkdir($fallbackDir, 0775, true);
        }

        $primaryJson  = $primaryDir . DIRECTORY_SEPARATOR . 'profile_edit_requests.json';
        $fallbackJson = $fallbackDir . DIRECTORY_SEPARATOR . 'profile_edit_requests.json';

        if (!file_exists($fallbackJson) && file_exists($primaryJson) && is_readable($primaryJson)) {
            $seedContent = @file_get_contents($primaryJson);
            if (is_string($seedContent) && trim($seedContent) !== '') {
                @file_put_contents($fallbackJson, $seedContent);
            }
        }

        return $fallbackDir;
    }

    /**
     * Auto-initialize storage/, .htaccess protection, and profile_edit_requests.json if missing.
     */
    private function ensureInitialized(): void
    {
        if (!is_dir($this->storageDir)) {
            if (!@mkdir($this->storageDir, 0750, true) && !is_dir($this->storageDir)) {
                throw new RuntimeException('Unable to create profile edit requests storage directory.');
            }
        }

        // Block direct HTTP access via Apache .htaccess
        $htaccessPath = $this->storageDir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!file_exists($htaccessPath)) {
            $htaccessContent = <<<HTACCESS
# Block all direct HTTP access to local storage files
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order deny,allow
    Deny from all
</IfModule>
HTACCESS;
            @file_put_contents($htaccessPath, $htaccessContent);
        }

        // Fallback index.php guard
        $indexPath = $this->storageDir . DIRECTORY_SEPARATOR . 'index.php';
        if (!file_exists($indexPath)) {
            @file_put_contents($indexPath, "<?php\nhttp_response_code(403);\nexit('Forbidden');\n");
        }

        // Initialize JSON file with [] if it does not exist yet
        if (!file_exists($this->jsonFilePath)) {
            $this->withExclusiveLock(function (): void {
                if (!file_exists($this->jsonFilePath)) {
                    $this->atomicWriteArray([]);
                }
            });
        }
    }

    /**
     * Validate and create a new profile edit request record.
     */
    public function createRequest(
        string $employeeNumber,
        string $employeeName,
        string $category,
        string $message
    ): array {
        $employeeNumber = trim($employeeNumber);
        $employeeName   = trim($employeeName);
        $category       = trim($category);
        $message        = trim($message);

        if ($employeeNumber === '' || $employeeName === '') {
            throw new InvalidArgumentException('Authenticated employee identity is missing.');
        }

        if (!in_array($category, self::ALLOWED_CATEGORIES, true)) {
            throw new InvalidArgumentException(
                'Invalid category. Allowed values: ' . implode(', ', self::ALLOWED_CATEGORIES) . '.'
            );
        }

        $msgLen = mb_strlen($message, 'UTF-8');
        if ($msgLen < self::MIN_MESSAGE_LENGTH || $msgLen > self::MAX_MESSAGE_LENGTH) {
            throw new InvalidArgumentException(
                sprintf(
                    'Request message must be between %d and %d characters.',
                    self::MIN_MESSAGE_LENGTH,
                    self::MAX_MESSAGE_LENGTH
                )
            );
        }

        return $this->withExclusiveLock(function () use (
            $employeeNumber,
            $employeeName,
            $category,
            $message
        ): array {
            $records = $this->readArrayUnlocked();

            $tz  = new DateTimeZone('Asia/Manila');
            $now = new DateTimeImmutable('now', $tz);
            $ymd = $now->format('Ymd');
            $prefix = 'REQ-' . $ymd . '-';

            $maxSeq = 0;
            $existingIds = [];
            foreach ($records as $item) {
                $rid = (string) ($item['request_id'] ?? '');
                $existingIds[$rid] = true;
                if (str_starts_with($rid, $prefix)) {
                    $seqPart = substr($rid, strlen($prefix));
                    if (ctype_digit($seqPart)) {
                        $seqNum = (int) $seqPart;
                        if ($seqNum > $maxSeq) {
                            $maxSeq = $seqNum;
                        }
                    }
                }
            }

            $nextSeq = $maxSeq + 1;
            do {
                $requestId = sprintf('%s%03d', $prefix, $nextSeq);
                $nextSeq++;
            } while (isset($existingIds[$requestId]));

            $newRecord = [
                'request_id'    => $requestId,
                'employee_id'   => $employeeNumber,
                'employee_name' => $employeeName,
                'category'      => $category,
                'message'       => $message,
                'status'        => 'PENDING',
                'admin_note'    => null,
                'created_at'    => $now->format('Y-m-d\TH:i:sP'),
                'resolved_at'   => null,
                'resolved_by'   => null,
            ];

            $records[] = $newRecord;
            $this->atomicWriteArray($records);

            return $newRecord;
        });
    }

    /**
     * Get all requests belonging to a specific employee_id (employee_number), sorted newest first.
     */
    public function getRequestsByEmployee(string $employeeNumber): array
    {
        $employeeNumber = trim($employeeNumber);

        $records = $this->withExclusiveLock(function (): array {
            return $this->readArrayUnlocked();
        });

        $filtered = array_values(array_filter(
            $records,
            static fn(array $r): bool => strcasecmp((string) ($r['employee_id'] ?? ''), $employeeNumber) === 0
        ));

        usort($filtered, static function (array $a, array $b): int {
            $timeA = strtotime((string) ($a['created_at'] ?? '')) ?: 0;
            $timeB = strtotime((string) ($b['created_at'] ?? '')) ?: 0;
            if ($timeB !== $timeA) {
                return $timeB <=> $timeA;
            }
            return strcmp((string) ($b['request_id'] ?? ''), (string) ($a['request_id'] ?? ''));
        });

        return $filtered;
    }

    /**
     * List requests for Admin with optional status & search filters, plus overall pending_count.
     *
     * @return array{requests: array, pending_count: int}
     */
    public function listAllForAdmin(?string $statusFilter = null, ?string $search = null): array
    {
        $records = $this->withExclusiveLock(function (): array {
            return $this->readArrayUnlocked();
        });

        $pendingCount = 0;
        foreach ($records as $rec) {
            if (strtoupper((string) ($rec['status'] ?? '')) === 'PENDING') {
                $pendingCount++;
            }
        }

        $normStatus = $statusFilter !== null ? strtoupper(trim($statusFilter)) : '';
        if ($normStatus === 'ALL') {
            $normStatus = '';
        }
        if ($normStatus !== '' && !in_array($normStatus, self::ALLOWED_STATUSES, true)) {
            throw new InvalidArgumentException('Invalid status filter.');
        }

        $normSearch = $search !== null ? mb_strtolower(trim($search), 'UTF-8') : '';

        $filtered = array_values(array_filter(
            $records,
            static function (array $r) use ($normStatus, $normSearch): bool {
                $st = strtoupper((string) ($r['status'] ?? ''));
                if ($normStatus !== '' && $st !== $normStatus) {
                    return false;
                }

                if ($normSearch !== '') {
                    $haystack = mb_strtolower(
                        implode(' ', [
                            (string) ($r['request_id'] ?? ''),
                            (string) ($r['employee_id'] ?? ''),
                            (string) ($r['employee_name'] ?? ''),
                            (string) ($r['category'] ?? ''),
                            (string) ($r['message'] ?? '')
                        ]),
                        'UTF-8'
                    );
                    if (!str_contains($haystack, $normSearch)) {
                        return false;
                    }
                }

                return true;
            }
        ));

        // Sort with PENDING first, then newest created_at on top
        usort($filtered, static function (array $a, array $b): int {
            $isPendingA = strtoupper((string) ($a['status'] ?? '')) === 'PENDING' ? 0 : 1;
            $isPendingB = strtoupper((string) ($b['status'] ?? '')) === 'PENDING' ? 0 : 1;
            if ($isPendingA !== $isPendingB) {
                return $isPendingA <=> $isPendingB;
            }

            $timeA = strtotime((string) ($a['created_at'] ?? '')) ?: 0;
            $timeB = strtotime((string) ($b['created_at'] ?? '')) ?: 0;
            if ($timeB !== $timeA) {
                return $timeB <=> $timeA;
            }

            return strcmp((string) ($b['request_id'] ?? ''), (string) ($a['request_id'] ?? ''));
        });

        return [
            'requests'      => $filtered,
            'pending_count' => $pendingCount,
        ];
    }

    /**
     * Resolve or Decline a request by request_id (Admin only).
     * Returns null if request_id does not exist.
     */
    public function updateRequestStatus(
        string $requestId,
        string $newStatus,
        ?string $adminNote,
        string $resolvedBy
    ): ?array {
        $requestId  = trim($requestId);
        $newStatus  = strtoupper(trim($newStatus));
        $resolvedBy = trim($resolvedBy);
        $adminNote  = $adminNote !== null ? trim($adminNote) : null;

        if ($requestId === '') {
            throw new InvalidArgumentException('Request ID is required.');
        }

        if ($newStatus !== 'RESOLVED' && $newStatus !== 'DECLINED') {
            throw new InvalidArgumentException('Status must be RESOLVED or DECLINED.');
        }

        if ($adminNote !== null && $adminNote !== '') {
            if (mb_strlen($adminNote, 'UTF-8') > self::MAX_ADMIN_NOTE_LENGTH) {
                throw new InvalidArgumentException(
                    sprintf('Admin note must not exceed %d characters.', self::MAX_ADMIN_NOTE_LENGTH)
                );
            }
        } else {
            $adminNote = null;
        }

        return $this->withExclusiveLock(function () use (
            $requestId,
            $newStatus,
            $adminNote,
            $resolvedBy
        ): ?array {
            $records = $this->readArrayUnlocked();
            $updatedRecord = null;

            $tz  = new DateTimeZone('Asia/Manila');
            $now = new DateTimeImmutable('now', $tz);

            foreach ($records as $idx => $rec) {
                if ((string) ($rec['request_id'] ?? '') === $requestId) {
                    $existingStatus = strtoupper(trim((string) ($rec['status'] ?? 'PENDING')));
                    if ($existingStatus === 'RESOLVED' || $existingStatus === 'DECLINED') {
                        throw new DomainException(
                            sprintf('Request %s is already %s and is view-only.', $requestId, $existingStatus)
                        );
                    }
                    $records[$idx]['status']      = $newStatus;
                    $records[$idx]['admin_note']  = $adminNote;
                    $records[$idx]['resolved_at'] = $now->format('Y-m-d\TH:i:sP');
                    $records[$idx]['resolved_by'] = $resolvedBy !== '' ? $resolvedBy : 'Admin';
                    $updatedRecord = $records[$idx];
                    break;
                }
            }

            if ($updatedRecord === null) {
                return null;
            }

            $this->atomicWriteArray($records);
            return $updatedRecord;
        });
    }

    /**
     * Safeguard 1: Acquire an exclusive lock on storage/profile_edit_requests.lock
     * with retry/timeout handling across the full read-modify-write cycle.
     */
    private function withExclusiveLock(callable $callback): mixed
    {
        $fp = @fopen($this->lockFilePath, 'c+');
        if ($fp === false) {
            throw new RuntimeException('Unable to open lock file for profile edit requests.');
        }

        $acquired = false;
        $maxWaitMicros = 5_000_000; // 5 seconds timeout
        $waitedMicros  = 0;
        $stepMicros    = 25_000;    // 25ms retry interval

        try {
            while ($waitedMicros < $maxWaitMicros) {
                if (@flock($fp, LOCK_EX | LOCK_NB)) {
                    $acquired = true;
                    break;
                }
                usleep($stepMicros);
                $waitedMicros += $stepMicros;
            }

            if (!$acquired) {
                throw new RuntimeException('Timed out waiting for profile edit requests file lock.');
            }

            return $callback();
        } finally {
            if ($acquired) {
                @flock($fp, LOCK_UN);
            }
            @fclose($fp);
        }
    }

    /**
     * Safeguard 3: Fail loudly on JSON parse errors.
     * Never silently reset a corrupt non-empty file to [].
     */
    private function readArrayUnlocked(): array
    {
        if (!file_exists($this->jsonFilePath)) {
            return [];
        }

        clearstatcache(true, $this->jsonFilePath);
        $raw = @file_get_contents($this->jsonFilePath);
        if ($raw === false) {
            error_log('PERSYS ProfileEditRequestStore: failed to read ' . $this->jsonFilePath);
            throw new RuntimeException('Unable to read profile edit requests storage file.');
        }

        if (trim($raw) === '') {
            error_log('PERSYS ProfileEditRequestStore: empty/corrupt file at ' . $this->jsonFilePath);
            throw new RuntimeException('Profile edit requests storage file is corrupt (empty content).');
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            error_log('PERSYS ProfileEditRequestStore JSON parse error: ' . $e->getMessage());
            throw new RuntimeException('Profile edit requests storage file contains invalid JSON.');
        }

        if (!is_array($decoded) || (!empty($decoded) && !array_is_list($decoded))) {
            error_log('PERSYS ProfileEditRequestStore: root JSON value is not a list array.');
            throw new RuntimeException('Profile edit requests storage root must be a JSON array.');
        }

        return $decoded;
    }

    /**
     * Safeguard 2: Atomic writes via .tmp file in the same directory + flush/fsync + rename.
     */
    private function atomicWriteArray(array $records): void
    {
        $tmpPath = $this->jsonFilePath . '.tmp';

        try {
            $json = json_encode(
                array_values($records),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            );
        } catch (JsonException $e) {
            error_log('PERSYS ProfileEditRequestStore JSON encode error: ' . $e->getMessage());
            throw new RuntimeException('Failed to encode profile edit requests to JSON.');
        }

        $fp = @fopen($tmpPath, 'wb');
        if ($fp === false) {
            throw new RuntimeException('Unable to open temporary storage file for writing.');
        }

        try {
            $bytesWritten = @fwrite($fp, $json . "\n");
            if ($bytesWritten === false || $bytesWritten < strlen($json)) {
                throw new RuntimeException('Failed to write complete JSON payload to temporary file.');
            }

            if (!@fflush($fp)) {
                throw new RuntimeException('Failed to flush temporary storage file.');
            }

            if (function_exists('fsync')) {
                @fsync($fp);
            }
        } catch (Throwable $writeErr) {
            @fclose($fp);
            if (file_exists($tmpPath)) {
                @unlink($tmpPath);
            }
            throw $writeErr;
        }

        @fclose($fp);

        // Atomic replace over profile_edit_requests.json
        if (!@rename($tmpPath, $this->jsonFilePath)) {
            if (!@copy($tmpPath, $this->jsonFilePath)) {
                @unlink($tmpPath);
                throw new RuntimeException('Failed to atomically replace profile edit requests storage file.');
            }
            @unlink($tmpPath);
        }
    }
}
