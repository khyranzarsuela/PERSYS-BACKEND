<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/JobManager.php';
require_once dirname(__DIR__, 2) . '/GoogleCalendarService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_cal_sync_json(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    send_cal_sync_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

if (!is_logged_in()) {
    send_cal_sync_json(401, [
        'success' => false,
        'message' => 'Please log in to continue.'
    ]);
}

// Admin only (reject non-admins with 403)
if ((int) ($_SESSION['role_id'] ?? 0) !== ADMIN_ROLE_ID || !is_active_view(VIEW_ADMIN)) {
    send_cal_sync_json(403, [
        'success' => false,
        'message' => 'Forbidden. Administrator access is required.'
    ]);
}

session_write_close();

try {
    $pdo = db();
    $calService = new GoogleCalendarService($pdo);

    if ($method === 'GET') {
        send_cal_sync_json(200, [
            'success' => true,
            'data'    => $calService->getSyncStatus()
        ]);
    }

    // POST: trigger manual Google Calendar Queue Sync via JobManager so it logs to job_logs
    $jobManager = new JobManager($pdo);
    $runResult  = $jobManager->runJob(JobManager::JOB_GOOGLE_CALENDAR_SYNC, 'manual');
    $syncStatus = $calService->getSyncStatus();

    $isFailed = ($runResult['status'] ?? '') === 'failed';
    send_cal_sync_json($isFailed ? 500 : 200, [
        'success' => !$isFailed,
        'message' => (string) ($runResult['message'] ?? 'Google Calendar sync completed.'),
        'data'    => [
            'run_result'  => $runResult,
            'sync_status' => $syncStatus,
        ]
    ]);
} catch (Throwable $e) {
    error_log('PERSYS calendar sync API error: ' . $e->getMessage());
    send_cal_sync_json(500, [
        'success' => false,
        'message' => 'An unexpected error occurred while syncing Google Calendar.'
    ]);
}
