<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/GoogleCalendarService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_calendar_events_json(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    send_calendar_events_json(405, [
        'success' => false,
        'message' => 'Method not allowed. GET requests only.'
    ]);
}

start_app_session();

if (!is_logged_in()) {
    send_calendar_events_json(401, [
        'success' => false,
        'message' => 'Please log in to view the global calendar.'
    ]);
}

// Release session lock before external/database fetch
session_write_close();

try {
    $startParam = isset($_GET['start']) ? trim((string) $_GET['start']) : '';
    $endParam   = isset($_GET['end'])   ? trim((string) $_GET['end'])   : '';

    if ($startParam === '') {
        $startParam = date('Y-m-01');
    }
    if ($endParam === '') {
        $endParam = date('Y-m-t', strtotime($startParam));
    }

    $calService = new GoogleCalendarService();
    $result     = $calService->getGlobalEvents($startParam, $endParam);

    send_calendar_events_json(200, [
        'success' => true,
        'data'    => $result
    ]);
} catch (Throwable $e) {
    error_log('PERSYS calendar events API error: ' . $e->getMessage());
    send_calendar_events_json(500, [
        'success' => false,
        'message' => 'Unable to load calendar events.'
    ]);
}
