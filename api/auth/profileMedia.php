<?php
declare(strict_types=1);

// Buffer any accidental output from included files so binary image bytes stay pristine.
ob_start();

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/ProfileMediaHelper.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Allow: GET');
    http_response_code(405);
    exit;
}

start_app_session();

try {
    if (!is_logged_in()) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code(401);
        exit;
    }

    $accountId = (int) ($_SESSION['account_id'] ?? 0);
    // Release session lock early so avatar and banner requests load in parallel.
    session_write_close();

    if ($accountId <= 0) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code(401);
        exit;
    }

    $type = strtolower(trim((string) ($_GET['type'] ?? 'avatar')));
    if (!in_array($type, ['avatar', 'banner'], true)) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code(400);
        exit;
    }

    $pdo = db();
    ensure_account_media_columns($pdo);

    if ($type === 'avatar') {
        $stmt = $pdo->prepare("
            SELECT profile_picture AS blob_data, profile_picture_mime AS mime_type
            FROM accounts
            WHERE account_id = ?
              AND is_active = 1
            LIMIT 1
        ");
    } else {
        $stmt = $pdo->prepare("
            SELECT profile_banner AS blob_data, profile_banner_mime AS mime_type
            FROM accounts
            WHERE account_id = ?
              AND is_active = 1
            LIMIT 1
        ");
    }

    $stmt->execute([$accountId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row || empty($row['blob_data'])) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code(404);
        exit;
    }

    $bytes = $row['blob_data'];
    if (is_resource($bytes)) {
        $bytes = stream_get_contents($bytes);
    }
    if (!is_string($bytes) || $bytes === '') {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code(404);
        exit;
    }

    $mime = strtolower(trim((string) ($row['mime_type'] ?? 'image/jpeg')));
    if (!in_array($mime, PERSYS_ALLOWED_IMAGE_MIMES, true)) {
        $mime = 'image/jpeg';
    }

    // Discard any stray whitespace/bytes buffered before streaming the image
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($bytes));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=3600');
    echo $bytes;
    exit;
} catch (Throwable $e) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    error_log('PERSYS profileMedia error: ' . $e->getMessage());
    http_response_code(500);
    exit;
}
