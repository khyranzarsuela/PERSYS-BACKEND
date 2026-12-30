<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/GoogleCalendarService.php';
require_once dirname(__DIR__, 2) . '/HolidayService.php';
require_once dirname(__DIR__, 2) . '/DateValidator.php';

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

// Determine leave visibility scope from the server-side session:
// - Regular Admin & Principal (role_id === ADMIN_ROLE_ID in VIEW_ADMIN): see all global Approved Leaves + global Service Credit Uploads.
// - Users (Teaching, Non-Teaching, or Admin switched to VIEW_USER): see only their own Approved Leaves + global Service Credit Uploads.
$isAdminOrPrincipalView = (
    (int) ($_SESSION['role_id'] ?? 0) === ADMIN_ROLE_ID &&
    is_active_view(VIEW_ADMIN)
);
$onlyEmployeeId = $isAdminOrPrincipalView
    ? null
    : max(1, (int) ($_SESSION['employee_id'] ?? 0));

// Release session lock before external/database fetch
session_write_close();

try {
    $startParam = isset($_GET['start']) ? trim((string) $_GET['start']) : '';
    $endParam   = isset($_GET['end'])   ? trim((string) $_GET['end'])   : '';

    $serverNow = DateValidator::serverNow();
    if ($startParam === '') {
        $startParam = $serverNow->format('Y-m-01');
    }
    if ($endParam === '') {
        $startParsed = DateValidator::parseStrictDate($startParam);
        $endParam = $startParsed ? $startParsed->format('Y-m-t') : $serverNow->format('Y-m-t');
    }

    $calRangeCheck = DateValidator::validateRange(
        $startParam,
        $endParam,
        DateValidator::RULE_FILTER,
        [
            'start_required' => true,
            'end_required'   => true,
            'start_label'    => 'Calendar start date',
            'end_label'      => 'Calendar end date',
        ]
    );
    if (!$calRangeCheck['valid']) {
        send_calendar_events_json(422, [
            'success' => false,
            'message' => $calRangeCheck['error'] ?? 'Invalid calendar date range.'
        ]);
    }

    $calService = new GoogleCalendarService();
    $result     = $calService->getGlobalEvents($startParam, $endParam, $onlyEmployeeId);

    // Append Philippine & School/Local Holidays from local MySQL `holidays` table
    // (always works offline even when Google Calendar is in local_fallback mode)
    try {
        $holidayService = new HolidayService();
        $holidays = $holidayService->getHolidaysInRange($startParam, $endParam);

        $existingEvents = isset($result['events']) && is_array($result['events'])
            ? $result['events']
            : [];

        foreach ($holidays as $h) {
            $srcCode = strtoupper((string) ($h['source'] ?? 'API'));
            $existingEvents[] = [
                'id'        => 'holiday_' . $h['id'],
                'entity_id' => (string) $h['id'],
                'type'      => 'holiday',
                'title'     => (string) $h['name'],
                'start'     => (string) $h['holiday_date'],
                'end'       => (string) $h['holiday_date'],
                'all_day'   => true,
                'source'    => $srcCode,
                'details'   => [
                    'source'       => $srcCode,
                    'source_label' => $srcCode === 'MANUAL'
                        ? 'School / Local Holiday'
                        : 'Official PH Holiday',
                    'holiday_date' => (string) $h['holiday_date'],
                ],
            ];
        }

        usort($existingEvents, static function (array $a, array $b): int {
            $cmp = strcmp((string) ($a['start'] ?? ''), (string) ($b['start'] ?? ''));
            if ($cmp !== 0) {
                return $cmp;
            }
            // Display holidays first on a given day so they stand out cleanly
            $rankA = ($a['type'] ?? '') === 'holiday' ? 0 : 1;
            $rankB = ($b['type'] ?? '') === 'holiday' ? 0 : 1;
            if ($rankA !== $rankB) {
                return $rankA <=> $rankB;
            }
            return strcmp((string) ($a['title'] ?? ''), (string) ($b['title'] ?? ''));
        });

        $result['events'] = $existingEvents;
    } catch (Throwable $holErr) {
        error_log('PERSYS calendar events holiday merge warning: ' . $holErr->getMessage());
    }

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
