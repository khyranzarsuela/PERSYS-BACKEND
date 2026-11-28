<?php
declare(strict_types=1);

/**
 * OtpRequestStore
 * ---------------
 * Local JSON storage engine for PERSYS Forgot Password 6-digit OTP & reset tokens.
 * Zero MySQL database schema changes.
 *
 * File path: <PERSYS-BACKEND>/storage/otp_requests.json
 * Lock path: <PERSYS-BACKEND>/storage/otp_requests.lock
 *
 * Safeguards:
 *   1. Exclusive lock file (`flock(LOCK_EX)`) held across the entire read-modify-write cycle.
 *   2. Atomic writes via `.tmp` file + `fflush`/`fsync` + `rename`.
 *   3. Automatic purging of expired records (`expires_at < time()`) on every read and write.
 *   4. Direct web access blocked in `storage/` via `.htaccess` and `index.php`.
 */
final class OtpRequestStore
{
    public const OTP_EXPIRY_SECONDS         = 600; // 10 minutes
    public const RESET_TOKEN_EXPIRY_SECONDS = 300; // 5 minutes
    public const RESEND_COOLDOWN_SECONDS    = 60;  // 60 seconds
    public const MAX_OTP_ATTEMPTS           = 5;

    private string $storageDir;
    private string $jsonFilePath;
    private string $lockFilePath;

    public function __construct(?string $storageDir = null)
    {
        $primaryDir  = $storageDir ?? (__DIR__ . DIRECTORY_SEPARATOR . 'storage');
        $resolvedDir = $this->resolveWritableStorageDir($primaryDir);

        $this->storageDir   = $resolvedDir;
        $this->jsonFilePath = $this->storageDir . DIRECTORY_SEPARATOR . 'otp_requests.json';
        $this->lockFilePath = $this->storageDir . DIRECTORY_SEPARATOR . 'otp_requests.lock';

        $this->ensureInitialized();
    }

    /**
     * Resolve writable storage directory (falls back to sys_get_temp_dir()/persys_storage if container repo is read-only).
     */
    private function resolveWritableStorageDir(string $primaryDir): string
    {
        if (!is_dir($primaryDir)) {
            @mkdir($primaryDir, 0775, true);
        }

        if (is_dir($primaryDir)) {
            @chmod($primaryDir, 0775);
            $testLock = $primaryDir . DIRECTORY_SEPARATOR . 'otp_requests.lock';
            $testJson = $primaryDir . DIRECTORY_SEPARATOR . 'otp_requests.json';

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

        $fallbackDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'persys_storage';
        if (!is_dir($fallbackDir)) {
            @mkdir($fallbackDir, 0775, true);
        }
        return $fallbackDir;
    }

    private function ensureInitialized(): void
    {
        if (!is_dir($this->storageDir)) {
            @mkdir($this->storageDir, 0750, true);
        }

        $htaccessPath = $this->storageDir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!file_exists($htaccessPath)) {
            $htaccessContent = <<<'HTACCESS'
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

        $indexGuardPath = $this->storageDir . DIRECTORY_SEPARATOR . 'index.php';
        if (!file_exists($indexGuardPath)) {
            @file_put_contents($indexGuardPath, "<?php\nhttp_response_code(403);\nexit('Forbidden');\n");
        }

        if (!file_exists($this->jsonFilePath)) {
            $this->withExclusiveLock(function (): void {
                if (!file_exists($this->jsonFilePath)) {
                    $this->atomicWriteUnlocked([]);
                }
            });
        }
    }

    /**
     * Check if a user is currently in the 60-second resend cooldown window.
     * Also purges expired entries.
     *
     * @return int Remaining cooldown seconds (0 if ready to send).
     */
    public function getRemainingCooldownSeconds(int $userId): int
    {
        return $this->withExclusiveLock(function () use ($userId): int {
            $records = $this->readAndPurgeUnlocked();
            $now = time();

            foreach ($records as $rec) {
                if ((int) ($rec['user_id'] ?? 0) === $userId) {
                    $lastSent = (int) ($rec['last_sent_at'] ?? 0);
                    $elapsed  = $now - $lastSent;
                    if ($elapsed < self::RESEND_COOLDOWN_SECONDS) {
                        return self::RESEND_COOLDOWN_SECONDS - $elapsed;
                    }
                }
            }

            return 0;
        });
    }

    /**
     * Save or replace an OTP record for `$userId`.
     *
     * @return array<string, mixed>
     */
    public function saveOtpRecord(int $userId, string $email, string $plainOtp): array
    {
        return $this->withExclusiveLock(function () use ($userId, $email, $plainOtp): array {
            $records = $this->readAndPurgeUnlocked();
            $now     = time();

            // Remove any existing record for this user_id
            $filtered = array_values(array_filter(
                $records,
                static fn(array $r): bool => (int) ($r['user_id'] ?? 0) !== $userId
            ));

            $newRecord = [
                'user_id'          => $userId,
                'email'            => trim($email),
                'otp_hash'         => password_hash($plainOtp, PASSWORD_DEFAULT),
                'reset_token_hash' => null,
                'expires_at'       => $now + self::OTP_EXPIRY_SECONDS,
                'last_sent_at'     => $now,
                'attempts'         => 0,
                'verified'         => false,
            ];

            $filtered[] = $newRecord;
            $this->atomicWriteUnlocked($filtered);

            return $newRecord;
        });
    }

    /**
     * Remove an OTP record for `$userId` (used on SMTP failure, 5th failed attempt, or successful password reset).
     */
    public function deleteRecordByUserId(int $userId): void
    {
        $this->withExclusiveLock(function () use ($userId): void {
            $records = $this->readAndPurgeUnlocked();
            $filtered = array_values(array_filter(
                $records,
                static fn(array $r): bool => (int) ($r['user_id'] ?? 0) !== $userId
            ));

            if (count($filtered) !== count($records)) {
                $this->atomicWriteUnlocked($filtered);
            }
        });
    }

    /**
     * Verify a 6-digit OTP for `$userId`.
     * - Rejects if missing, expired, or `attempts >= 5`.
     * - On mismatch: increments `attempts` (and deletes record if `attempts >= 5`).
     * - On match: sets `verified = true`, generates a 64-hex `reset_token`, stores its SHA-256 hash
     *   in `reset_token_hash` with a 5-minute window, and returns the plain `reset_token`.
     *
     * @return array{success: bool, message: string, reset_token?: string, attempts_remaining?: int}
     */
    public function verifyOtpAndIssueResetToken(int $userId, string $submittedOtp): array
    {
        return $this->withExclusiveLock(function () use ($userId, $submittedOtp): array {
            $records = $this->readAndPurgeUnlocked();
            $now     = time();
            $targetIndex = null;

            foreach ($records as $idx => $rec) {
                if ((int) ($rec['user_id'] ?? 0) === $userId) {
                    $targetIndex = $idx;
                    break;
                }
            }

            if ($targetIndex === null) {
                return [
                    'success' => false,
                    'message' => 'Your verification code has expired or was not found. Please request a new code.'
                ];
            }

            $record = $records[$targetIndex];
            $attempts = (int) ($record['attempts'] ?? 0);

            if ((int) ($record['expires_at'] ?? 0) < $now || $attempts >= self::MAX_OTP_ATTEMPTS) {
                array_splice($records, $targetIndex, 1);
                $this->atomicWriteUnlocked($records);
                return [
                    'success' => false,
                    'message' => 'Too many failed attempts or code expired. Please request a new 6-digit code.'
                ];
            }

            $otpHash = (string) ($record['otp_hash'] ?? '');
            if ($otpHash === '' || !password_verify($submittedOtp, $otpHash)) {
                $attempts++;
                if ($attempts >= self::MAX_OTP_ATTEMPTS) {
                    array_splice($records, $targetIndex, 1);
                    $this->atomicWriteUnlocked($records);
                    return [
                        'success'            => false,
                        'attempts_remaining' => 0,
                        'message'            => 'Maximum verification attempts (5) reached. Your code has been invalidated. Please request a new code.'
                    ];
                }

                $records[$targetIndex]['attempts'] = $attempts;
                $this->atomicWriteUnlocked($records);
                $remaining = self::MAX_OTP_ATTEMPTS - $attempts;

                return [
                    'success'            => false,
                    'attempts_remaining' => $remaining,
                    'message'            => sprintf(
                        'Invalid verification code. You have %d attempt%s remaining.',
                        $remaining,
                        $remaining === 1 ? '' : 's'
                    )
                ];
            }

            // OTP matched! Issue a random 32-byte (64-hex) reset token valid for 5 minutes.
            $resetToken = bin2hex(random_bytes(32));
            $records[$targetIndex]['verified']         = true;
            $records[$targetIndex]['reset_token_hash'] = hash('sha256', $resetToken);
            $records[$targetIndex]['expires_at']       = $now + self::RESET_TOKEN_EXPIRY_SECONDS;

            $this->atomicWriteUnlocked($records);

            return [
                'success'     => true,
                'message'     => 'Verification successful. You may now set your new password.',
                'reset_token' => $resetToken
            ];
        });
    }

    /**
     * Validate `$resetToken` for `$userId` before updating the password in MySQL.
     *
     * @return array{valid: bool, message: string}
     */
    public function validateResetToken(int $userId, string $resetToken): array
    {
        return $this->withExclusiveLock(function () use ($userId, $resetToken): array {
            $records = $this->readAndPurgeUnlocked();
            $now     = time();

            foreach ($records as $rec) {
                if ((int) ($rec['user_id'] ?? 0) !== $userId) {
                    continue;
                }

                if (empty($rec['verified']) || $rec['verified'] !== true) {
                    return [
                        'valid'   => false,
                        'message' => 'OTP verification has not been completed.'
                    ];
                }

                if ((int) ($rec['expires_at'] ?? 0) < $now) {
                    return [
                        'valid'   => false,
                        'message' => 'Your password reset session has expired (5-minute limit). Please request a new OTP.'
                    ];
                }

                $storedHash = (string) ($rec['reset_token_hash'] ?? '');
                $givenHash  = hash('sha256', $resetToken);

                if ($storedHash === '' || !hash_equals($storedHash, $givenHash)) {
                    return [
                        'valid'   => false,
                        'message' => 'Invalid or expired password reset token.'
                    ];
                }

                return [
                    'valid'   => true,
                    'message' => 'Valid reset token.'
                ];
            }

            return [
                'valid'   => false,
                'message' => 'Your password reset session has expired or was not found. Please start over.'
            ];
        });
    }

    /* =========================================================================
       INTERNAL LOCKING, AUTO-PURGE, AND ATOMIC FILE I/O
       ========================================================================= */

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withExclusiveLock(callable $callback)
    {
        $lockHandle = @fopen($this->lockFilePath, 'c+');
        if ($lockHandle === false) {
            throw new RuntimeException('Unable to open OTP lock file.');
        }

        try {
            if (!@flock($lockHandle, LOCK_EX)) {
                throw new RuntimeException('Unable to acquire exclusive lock on OTP store.');
            }
            return $callback();
        } finally {
            @flock($lockHandle, LOCK_UN);
            @fclose($lockHandle);
        }
    }

    /**
     * Read `storage/otp_requests.json`, purge expired records (`expires_at < time()`),
     * and persist the cleaned array if any expired records were removed.
     *
     * @return array<int, array<string, mixed>>
     */
    private function readAndPurgeUnlocked(): array
    {
        clearstatcache(true, $this->jsonFilePath);

        if (!file_exists($this->jsonFilePath)) {
            return [];
        }

        $raw = @file_get_contents($this->jsonFilePath);
        if ($raw === false || trim($raw) === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            error_log('PERSYS corrupt otp_requests.json: ' . $e->getMessage());
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        $now = time();
        $active = [];
        $purgedAny = false;

        foreach ($decoded as $item) {
            if (!is_array($item)) {
                $purgedAny = true;
                continue;
            }
            $expiresAt = (int) ($item['expires_at'] ?? 0);
            if ($expiresAt < $now) {
                $purgedAny = true;
                continue;
            }
            $active[] = $item;
        }

        if ($purgedAny) {
            $this->atomicWriteUnlocked($active);
        }

        return $active;
    }

    /**
     * @param array<int, array<string, mixed>> $records
     */
    private function atomicWriteUnlocked(array $records): void
    {
        $encoded = json_encode(
            array_values($records),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        $tmpPath = $this->jsonFilePath . '.' . uniqid('tmp_', true);
        $fp = @fopen($tmpPath, 'wb');
        if ($fp === false) {
            throw new RuntimeException('Unable to create temporary file for atomic OTP write.');
        }

        $bytesWritten = @fwrite($fp, $encoded . PHP_EOL);
        if ($bytesWritten === false) {
            @fclose($fp);
            @unlink($tmpPath);
            throw new RuntimeException('Failed to write OTP data to temporary file.');
        }

        @fflush($fp);
        if (function_exists('fsync')) {
            @fsync($fp);
        }
        @fclose($fp);

        if (!@rename($tmpPath, $this->jsonFilePath)) {
            if (!@copy($tmpPath, $this->jsonFilePath)) {
                @unlink($tmpPath);
                throw new RuntimeException('Failed to atomically replace otp_requests.json.');
            }
            @unlink($tmpPath);
        }
    }
}
