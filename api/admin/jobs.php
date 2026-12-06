<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/JobManager.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_jobs_json(int $status, array $payload): never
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
    send_jobs_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    if (!is_logged_in()) {
        send_jobs_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    // Only Admin role in Admin view can access System Jobs & Logs
    if ((int) ($_SESSION['role_id'] ?? 0) !== ADMIN_ROLE_ID || !is_active_view(VIEW_ADMIN)) {
        send_jobs_json(403, [
            'success' => false,
            'message' => 'Forbidden. Administrator access is required.'
        ]);
    }

    $showSystemJobsUi = session_env_bool('SHOW_SYSTEM_JOBS_UI', false);

    // Release PHP session lock before running jobs or database queries
    session_write_close();

    $manager = new JobManager();

    if ($method === 'GET') {
        if (!$showSystemJobsUi) {
            send_jobs_json(403, [
                'success' => false,
                'message' => 'System Jobs & Logs UI is disabled in production.'
            ]);
        }

        $page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
        $perPage = isset($_GET['per_page']) ? (int) $_GET['per_page'] : 10;
        $jobFilter = isset($_GET['job_name']) ? (string) $_GET['job_name'] : null;
        $statusFilter = isset($_GET['status']) ? (string) $_GET['status'] : null;

        $overview = $manager->getJobsOverview($page, $perPage, $jobFilter, $statusFilter);

        send_jobs_json(200, [
            'success' => true,
            'data'    => $overview
        ]);
    }

    // POST actions: run_now | update_settings | tick
    $rawBody = file_get_contents('php://input');
    $input = [];
    if (is_string($rawBody) && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            $input = $decoded;
        }
    }
    if (empty($input) && !empty($_POST)) {
        $input = $_POST;
    }

    $action = strtolower(trim((string) ($input['action'] ?? '')));

    if ($action === 'run_now') {
        if (!$showSystemJobsUi) {
            send_jobs_json(403, [
                'success' => false,
                'message' => 'Manual job triggers are disabled in production.'
            ]);
        }

        $jobName = trim((string) ($input['job_name'] ?? ''));
        $definitions = JobManager::getJobDefinitions();
        if ($jobName === '' || !isset($definitions[$jobName])) {
            send_jobs_json(422, [
                'success' => false,
                'message' => 'Invalid or unknown job name.'
            ]);
        }

        $runResult = $manager->runJob($jobName, 'manual');
        $overview = $manager->getJobsOverview(1, 10, null, null);

        $isFailed = ($runResult['status'] ?? '') === 'failed';
        send_jobs_json($isFailed ? 500 : 200, [
            'success' => !$isFailed,
            'message' => (string) ($runResult['message'] ?? 'Job executed.'),
            'data'    => [
                'run_result' => $runResult,
                'overview'   => $overview
            ]
        ]);
    }

    if ($action === 'update_settings') {
        if (!$showSystemJobsUi) {
            send_jobs_json(403, [
                'success' => false,
                'message' => 'System job settings are disabled in production.'
            ]);
        }

        if (!isset($input['archive_retention_days']) || !is_numeric($input['archive_retention_days'])) {
            send_jobs_json(422, [
                'success' => false,
                'message' => 'Please enter a valid number of days (0 to 3650) for the archive retention window.'
            ]);
        }

        $days = (int) $input['archive_retention_days'];
        if ($days < 0 || $days > 3650) {
            send_jobs_json(422, [
                'success' => false,
                'message' => 'Archive retention period must be between 0 and 3,650 days.'
            ]);
        }

        $savedDays = $manager->setArchiveRetentionDays($days);

        send_jobs_json(200, [
            'success' => true,
            'message' => "Archive retention window updated to {$savedDays} day(s).",
            'data'    => [
                'archive_retention_days' => $savedDays
            ]
        ]);
    }

    if ($action === 'tick') {
        $executed = $manager->runDueScheduledJobs();
        send_jobs_json(200, [
            'success' => true,
            'data'    => [
                'executed_count' => count($executed),
                'executed_jobs'  => $executed
            ]
        ]);
    }

    send_jobs_json(422, [
        'success' => false,
        'message' => 'Unsupported action.'
    ]);
} catch (Throwable $e) {
    error_log('PERSYS jobs API error: ' . $e->getMessage());
    send_jobs_json(500, [
        'success' => false,
        'message' => 'An unexpected error occurred while processing the job request.'
    ]);
}
