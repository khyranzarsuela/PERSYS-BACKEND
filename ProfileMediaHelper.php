<?php
declare(strict_types=1);

/**
 * ProfileMediaHelper.php
 * ----------------------
 * Shared database storage & validation helpers for account Profile Picture
 * and Profile Banner images stored directly in the MySQL `accounts` table.
 *
 * Columns in `accounts`:
 *   - profile_picture      MEDIUMBLOB NULL DEFAULT NULL
 *   - profile_picture_mime VARCHAR(64) NULL DEFAULT NULL
 *   - profile_banner       MEDIUMBLOB NULL DEFAULT NULL
 *   - profile_banner_mime  VARCHAR(64) NULL DEFAULT NULL
 *   - media_updated_at     DATETIME NULL DEFAULT NULL
 *
 * When a column is NULL (including for newly created accounts), the frontend
 * automatically displays the system's default letter avatar and default banner.
 */

const PERSYS_MAX_AVATAR_BYTES = 2 * 1024 * 1024; // 2 MB
const PERSYS_MAX_BANNER_BYTES = 5 * 1024 * 1024; // 5 MB

const PERSYS_ALLOWED_IMAGE_MIMES = [
    'image/jpeg',
    'image/png',
    'image/webp',
];

/**
 * Idempotently ensure the profile media columns exist on the `accounts` table.
 * Runs at most once per PHP request so both XAMPP and Render/Aiven stay synced.
 */
function ensure_account_media_columns(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }

    try {
        $stmt = $pdo->query("
            SELECT COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'accounts'
              AND COLUMN_NAME IN (
                  'profile_picture',
                  'profile_picture_mime',
                  'profile_banner',
                  'profile_banner_mime',
                  'media_updated_at'
              )
        ");
        $existing = array_flip($stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

        $alterParts = [];
        if (!isset($existing['profile_picture'])) {
            $alterParts[] = 'ADD COLUMN `profile_picture` MEDIUMBLOB NULL DEFAULT NULL';
        }
        if (!isset($existing['profile_picture_mime'])) {
            $alterParts[] = 'ADD COLUMN `profile_picture_mime` VARCHAR(64) NULL DEFAULT NULL';
        }
        if (!isset($existing['profile_banner'])) {
            $alterParts[] = 'ADD COLUMN `profile_banner` MEDIUMBLOB NULL DEFAULT NULL';
        }
        if (!isset($existing['profile_banner_mime'])) {
            $alterParts[] = 'ADD COLUMN `profile_banner_mime` VARCHAR(64) NULL DEFAULT NULL';
        }
        if (!isset($existing['media_updated_at'])) {
            $alterParts[] = 'ADD COLUMN `media_updated_at` DATETIME NULL DEFAULT NULL';
        }

        if (!empty($alterParts)) {
            $pdo->exec('ALTER TABLE `accounts` ' . implode(', ', $alterParts));
        }

        $checked = true;
    } catch (Throwable $e) {
        error_log('PERSYS ensure_account_media_columns warning: ' . $e->getMessage());
    }
}

/**
 * Return lightweight metadata about whether an account has a custom
 * profile picture or banner (without transferring BLOB bytes in JSON).
 *
 * @return array{has_profile_picture: bool, has_profile_banner: bool, media_version: ?string}
 */
function get_account_media_meta(PDO $pdo, int $accountId): array
{
    if ($accountId <= 0) {
        return [
            'has_profile_picture' => false,
            'has_profile_banner'  => false,
            'media_version'       => null,
        ];
    }

    ensure_account_media_columns($pdo);

    try {
        $stmt = $pdo->prepare("
            SELECT
                (profile_picture IS NOT NULL AND OCTET_LENGTH(profile_picture) > 0) AS has_pic,
                (profile_banner IS NOT NULL AND OCTET_LENGTH(profile_banner) > 0) AS has_banner,
                UNIX_TIMESTAMP(media_updated_at) AS media_ts
            FROM accounts
            WHERE account_id = ?
            LIMIT 1
        ");
        $stmt->execute([$accountId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return [
                'has_profile_picture' => false,
                'has_profile_banner'  => false,
                'media_version'       => null,
            ];
        }

        $hasPic    = !empty($row['has_pic']);
        $hasBanner = !empty($row['has_banner']);
        $ts        = isset($row['media_ts']) && $row['media_ts'] !== null
            ? (string) $row['media_ts']
            : (($hasPic || $hasBanner) ? '1' : null);

        return [
            'has_profile_picture' => $hasPic,
            'has_profile_banner'  => $hasBanner,
            'media_version'       => $ts,
        ];
    } catch (Throwable $e) {
        error_log('PERSYS get_account_media_meta error: ' . $e->getMessage());
        return [
            'has_profile_picture' => false,
            'has_profile_banner'  => false,
            'media_version'       => null,
        ];
    }
}

/**
 * Validate an uploaded image from `$_FILES` and return its binary bytes and MIME type.
 *
 * @param array<string, mixed> $file
 * @return array{bytes: string, mime: string}
 * @throws InvalidArgumentException on validation failure
 */
function validate_and_read_uploaded_image(array $file, int $maxBytes, string $label): array
{
    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode !== UPLOAD_ERR_OK) {
        if ($errorCode === UPLOAD_ERR_INI_SIZE || $errorCode === UPLOAD_ERR_FORM_SIZE) {
            $maxMb = round($maxBytes / (1024 * 1024), 1);
            throw new InvalidArgumentException("{$label} exceeds the maximum allowed size of {$maxMb} MB.");
        }
        throw new InvalidArgumentException("Failed to upload {$label}. Please try again.");
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        throw new InvalidArgumentException("Invalid {$label} upload.");
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0) {
        throw new InvalidArgumentException("{$label} file is empty.");
    }
    if ($size > $maxBytes) {
        $maxMb = round($maxBytes / (1024 * 1024), 1);
        throw new InvalidArgumentException("{$label} must be {$maxMb} MB or smaller.");
    }

    $detectedMime = '';
    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $detectedMime = (string) (@finfo_file($finfo, $tmpPath) ?: '');
            @finfo_close($finfo);
        }
    }

    $imgInfo = @getimagesize($tmpPath);
    if ($imgInfo === false) {
        throw new InvalidArgumentException("{$label} must be a valid JPG, PNG, or WebP image.");
    }
    if ($detectedMime === '' && !empty($imgInfo['mime'])) {
        $detectedMime = (string) $imgInfo['mime'];
    }

    $detectedMime = strtolower(trim($detectedMime));
    if ($detectedMime === 'image/jpg') {
        $detectedMime = 'image/jpeg';
    }

    if (!in_array($detectedMime, PERSYS_ALLOWED_IMAGE_MIMES, true)) {
        throw new InvalidArgumentException("{$label} must be a JPG, PNG, or WebP image.");
    }

    $bytes = @file_get_contents($tmpPath);
    if ($bytes === false || $bytes === '') {
        throw new InvalidArgumentException("Unable to read uploaded {$label}.");
    }

    return [
        'bytes' => $bytes,
        'mime'  => $detectedMime,
    ];
}

/**
 * Apply profile picture and/or banner uploads or resets from `$_FILES` and `$_POST`
 * to the logged-in account's row in `accounts`.
 *
 * @param array<string, mixed> $files
 * @param array<string, mixed> $post
 * @return array{changed: bool, meta: array{has_profile_picture: bool, has_profile_banner: bool, media_version: ?string}}
 * @throws InvalidArgumentException on validation error
 */
function save_account_media_from_request(PDO $pdo, int $accountId, array $files, array $post): array
{
    ensure_account_media_columns($pdo);

    $removeAvatar = !empty($post['remove_profile_picture']) && (string) $post['remove_profile_picture'] === '1';
    $removeBanner = !empty($post['remove_banner_image']) && (string) $post['remove_banner_image'] === '1';

    $hasAvatarUpload = isset($files['profile_picture'])
        && is_array($files['profile_picture'])
        && (int) ($files['profile_picture']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

    $hasBannerUpload = isset($files['banner_image'])
        && is_array($files['banner_image'])
        && (int) ($files['banner_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

    $setClauses = [];
    $params     = [];

    if ($hasAvatarUpload) {
        $avatar = validate_and_read_uploaded_image(
            $files['profile_picture'],
            PERSYS_MAX_AVATAR_BYTES,
            'Profile Picture'
        );
        $setClauses[] = 'profile_picture = :profile_picture';
        $setClauses[] = 'profile_picture_mime = :profile_picture_mime';
        $params[':profile_picture']      = [$avatar['bytes'], PDO::PARAM_LOB];
        $params[':profile_picture_mime'] = [$avatar['mime'], PDO::PARAM_STR];
    } elseif ($removeAvatar) {
        $setClauses[] = 'profile_picture = NULL';
        $setClauses[] = 'profile_picture_mime = NULL';
    }

    if ($hasBannerUpload) {
        $banner = validate_and_read_uploaded_image(
            $files['banner_image'],
            PERSYS_MAX_BANNER_BYTES,
            'Banner Image'
        );
        $setClauses[] = 'profile_banner = :profile_banner';
        $setClauses[] = 'profile_banner_mime = :profile_banner_mime';
        $params[':profile_banner']      = [$banner['bytes'], PDO::PARAM_LOB];
        $params[':profile_banner_mime'] = [$banner['mime'], PDO::PARAM_STR];
    } elseif ($removeBanner) {
        $setClauses[] = 'profile_banner = NULL';
        $setClauses[] = 'profile_banner_mime = NULL';
    }

    $changed = !empty($setClauses);
    if ($changed) {
        $setClauses[] = 'media_updated_at = NOW()';
        $sql = 'UPDATE accounts SET ' . implode(', ', $setClauses) . ' WHERE account_id = :account_id';
        $stmt = $pdo->prepare($sql);
        foreach ($params as $key => [$val, $type]) {
            $stmt->bindValue($key, $val, $type);
        }
        $stmt->bindValue(':account_id', $accountId, PDO::PARAM_INT);
        $stmt->execute();
    }

    return [
        'changed' => $changed,
        'meta'    => get_account_media_meta($pdo, $accountId),
    ];
}
