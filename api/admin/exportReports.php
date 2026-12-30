<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/ReportExportHelper.php';
require_once dirname(__DIR__, 2) . '/DateValidator.php';

function send_export_error(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'success' => false,
        'message' => $message
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    send_export_error(405, 'Method not allowed.');
}

start_app_session();

if (!is_logged_in()) {
    send_export_error(401, 'Unauthorized. Please log in.');
}

require_view_json(VIEW_ADMIN);

// Release the session lock before heavy DB / spreadsheet generation
session_write_close();

$reportType = trim((string) ($_GET['type'] ?? ''));
$monthParam = (int) ($_GET['month'] ?? 0);
$startDate  = trim((string) ($_GET['start_date'] ?? ''));
$endDate    = trim((string) ($_GET['end_date'] ?? ''));

if ($reportType !== 'summary_available_leave' && $reportType !== 'leave_reports') {
    send_export_error(422, 'Invalid report type.');
}

$rangeCheck = DateValidator::validateRange(
    $startDate,
    $endDate,
    DateValidator::RULE_FILTER,
    [
        'start_required' => true,
        'end_required'   => true,
        'start_label'    => 'Start Date',
        'end_label'      => 'End Date',
    ]
);
if (!$rangeCheck['valid']) {
    send_export_error(422, $rangeCheck['error'] ?? 'Invalid report date range.');
}

$startDt = DateValidator::parseStrictDate($startDate);
$endDt   = DateValidator::parseStrictDate($endDate);

if ($monthParam >= 1 && $monthParam <= 12 && $startDt !== null && $endDt !== null) {
    $startMonth = (int) $startDt->format('n');
    $endMonth   = (int) $endDt->format('n');
    if ($startMonth !== $monthParam || $endMonth !== $monthParam) {
        send_export_error(422, 'Start Date and End Date must be within the selected Month.');
    }
}

try {
    $pdo = db();

    if ($reportType === 'summary_available_leave') {
        $built = ReportExportHelper::buildSummaryAvailableLeaveXlsx($pdo, $startDate, $endDate);
        $xlsxBytes = $built['bytes'];
        $downloadName = sprintf(
            'Summary_of_Available_Leave_Report_%s_to_%s.xlsx',
            $startDate,
            $endDate
        );
    } else {
        $built = ReportExportHelper::buildLeaveReportsXlsx($pdo, $startDate, $endDate);
        $xlsxBytes = $built['bytes'];
        $downloadName = sprintf(
            'Leave_Reports_%s_to_%s.xlsx',
            $startDate,
            $endDate
        );
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code(200);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('Content-Length: ' . strlen($xlsxBytes));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('Pragma: public');

    echo $xlsxBytes;
    exit;

} catch (Throwable $e) {
    error_log('PERSYS exportReports API error: ' . $e->getMessage());
    send_export_error(500, 'An error occurred while generating the Excel report.');
}
