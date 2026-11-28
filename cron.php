<?php
declare(strict_types=1);

/**
 * PERSYS CLI Cron Runner
 * ----------------------
 * Usage:
 *   1. Run all due scheduled jobs:
 *      php cron.php
 *
 *   2. Force-run a specific job immediately via CLI:
 *      php cron.php <job_name>
 *      (e.g., php cron.php auto_archive_history)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

require_once __DIR__ . '/JobManager.php';

try {
    $manager = new JobManager();
    $requestedJob = isset($argv[1]) ? trim((string) $argv[1]) : '';

    if ($requestedJob !== '') {
        $result = $manager->runJob($requestedJob, 'manual');
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
        exit(($result['status'] ?? '') === 'failed' ? 1 : 0);
    }

    $executed = $manager->runDueScheduledJobs();
    echo json_encode([
        'timestamp'      => date('Y-m-d H:i:s P'),
        'executed_count' => count($executed),
        'executed_jobs'  => $executed
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'PERSYS cron runner error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
