<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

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

$startDt = DateTime::createFromFormat('!Y-m-d', $startDate);
$endDt   = DateTime::createFromFormat('!Y-m-d', $endDate);

if (!$startDt || $startDt->format('Y-m-d') !== $startDate) {
    send_export_error(422, 'Please provide a valid Start Date.');
}

if (!$endDt || $endDt->format('Y-m-d') !== $endDate) {
    send_export_error(422, 'Please provide a valid End Date.');
}

if ($endDt < $startDt) {
    send_export_error(422, 'End Date cannot be earlier than Start Date.');
}

if ($monthParam >= 1 && $monthParam <= 12) {
    $startMonth = (int) $startDt->format('n');
    $endMonth   = (int) $endDt->format('n');
    if ($startMonth !== $monthParam || $endMonth !== $monthParam) {
        send_export_error(422, 'Start Date and End Date must be within the selected Month.');
    }
}

function format_short_day_month(?string $rawDate): string
{
    if ($rawDate === null || trim($rawDate) === '') {
        return '-';
    }
    $ymd = substr(trim($rawDate), 0, 10);
    $dt = DateTime::createFromFormat('!Y-m-d', $ymd);
    if (!$dt) {
        try {
            $dt = new DateTime($rawDate);
        } catch (Throwable $ignore) {
            return $rawDate;
        }
    }
    return $dt->format('j-M');
}

function format_credit_number(float $val): int|float
{
    $rounded = round($val, 2);
    if (abs($rounded - round($rounded)) < 0.0001) {
        return (int) round($rounded);
    }
    return $rounded;
}

try {
    $pdo = db();

    $spreadsheet = new Spreadsheet();
    $spreadsheet->getDefaultStyle()->getFont()->setName('Aptos Narrow')->setSize(11);
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Sheet1');

    if ($reportType === 'summary_available_leave') {
        // Headers matching Summary of Available Leave Report.xlsx
        $headers = [
            'A1' => 'EMPLOYEE NUMBER',
            'B1' => 'EMPLOYEE NAME',
            'C1' => 'LOCAL',
            'D1' => 'NATIONAL',
            'E1' => 'WELLNESS',
        ];

        foreach ($headers as $cellRef => $text) {
            $sheet->setCellValue($cellRef, $text);
            $sheet->getStyle($cellRef)->getFont()->setBold(true);
        }

        // Compute each employee's available Local, National, and Wellness credits
        // for transactions within the chosen Start Date and End Date
        $stmt = $pdo->prepare("
            SELECT
                e.employee_id,
                e.employee_number,
                CONCAT(
                    e.first_name,
                    CASE
                        WHEN e.middle_name IS NOT NULL AND e.middle_name <> ''
                        THEN CONCAT(' ', e.middle_name)
                        ELSE ''
                    END,
                    ' ',
                    e.last_name
                ) AS employee_name,

                COALESCE(SUM(CASE
                    WHEN t.transaction_id IS NOT NULL
                     AND COALESCE(t.activity_start_date, DATE(t.created_at)) BETWEEN :start_local AND :end_local
                     AND (t.credit_type_id = 1 OR UPPER(TRIM(sct.credit_type_name)) = 'LOCAL')
                    THEN CASE
                        WHEN t.transaction_type = 'EARNED'   THEN  t.credit_amount
                        WHEN t.transaction_type = 'DEDUCTED' THEN -t.credit_amount
                        ELSE 0
                    END
                    ELSE 0
                END), 0) AS avail_local,

                COALESCE(SUM(CASE
                    WHEN t.transaction_id IS NOT NULL
                     AND COALESCE(t.activity_start_date, DATE(t.created_at)) BETWEEN :start_nat AND :end_nat
                     AND (t.credit_type_id = 2 OR UPPER(TRIM(sct.credit_type_name)) = 'NATIONAL')
                    THEN CASE
                        WHEN t.transaction_type = 'EARNED'   THEN  t.credit_amount
                        WHEN t.transaction_type = 'DEDUCTED' THEN -t.credit_amount
                        ELSE 0
                    END
                    ELSE 0
                END), 0) AS avail_national,

                COALESCE(SUM(CASE
                    WHEN t.transaction_id IS NOT NULL
                     AND COALESCE(t.activity_start_date, DATE(t.created_at)) BETWEEN :start_well AND :end_well
                     AND (t.credit_type_id = 3 OR UPPER(TRIM(sct.credit_type_name)) = 'WELLNESS')
                    THEN CASE
                        WHEN t.transaction_type = 'EARNED'   THEN  t.credit_amount
                        WHEN t.transaction_type = 'DEDUCTED' THEN -t.credit_amount
                        ELSE 0
                    END
                    ELSE 0
                END), 0) AS avail_wellness,

                COUNT(CASE
                    WHEN t.transaction_id IS NOT NULL
                     AND COALESCE(t.activity_start_date, DATE(t.created_at)) BETWEEN :start_cnt AND :end_cnt
                    THEN 1
                END) AS tx_count_in_range

            FROM employees e
            LEFT JOIN service_credit_transactions t
                ON t.employee_id = e.employee_id
            LEFT JOIN service_credit_types sct
                ON sct.credit_type_id = t.credit_type_id
            GROUP BY
                e.employee_id,
                e.employee_number,
                e.first_name,
                e.middle_name,
                e.last_name
            HAVING tx_count_in_range > 0
            ORDER BY
                e.employee_number ASC,
                e.last_name ASC
        ");

        $stmt->execute([
            ':start_local' => $startDate,
            ':end_local'   => $endDate,
            ':start_nat'   => $startDate,
            ':end_nat'     => $endDate,
            ':start_well'  => $startDate,
            ':end_well'    => $endDate,
            ':start_cnt'   => $startDate,
            ':end_cnt'     => $endDate,
        ]);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rowNum = 2;
        foreach ($rows as $row) {
            $localVal    = max(0.0, (float) ($row['avail_local'] ?? 0));
            $nationalVal = max(0.0, (float) ($row['avail_national'] ?? 0));
            $wellnessVal = max(0.0, (float) ($row['avail_wellness'] ?? 0));

            $sheet->setCellValueExplicit(
                'A' . $rowNum,
                (string) ($row['employee_number'] ?? ''),
                DataType::TYPE_STRING
            );
            $sheet->setCellValue('B' . $rowNum, trim((string) ($row['employee_name'] ?? '')));
            $sheet->setCellValue('C' . $rowNum, format_credit_number($localVal));
            $sheet->setCellValue('D' . $rowNum, format_credit_number($nationalVal));
            $sheet->setCellValue('E' . $rowNum, format_credit_number($wellnessVal));
            $rowNum++;
        }

        $downloadName = sprintf(
            'Summary_of_Available_Leave_Report_%s_to_%s.xlsx',
            $startDate,
            $endDate
        );

    } else {
        // Headers matching Leave Reports.xlsx
        $headers = [
            'A1' => 'EMPLOYEE NUMBER',
            'B1' => 'EMPLOYEE NAME',
            'C1' => 'DATE APPLIED',
            'D1' => 'INCLUSIVE DATES',
            'E1' => 'TYPE OF LEAVE',
        ];

        foreach ($headers as $cellRef => $text) {
            $sheet->setCellValue($cellRef, $text);
            $sheet->getStyle($cellRef)->getFont()->setBold(true);
        }

        // Fetch approved leave requests that overlap with [startDate, endDate]
        $stmt = $pdo->prepare("
            SELECT
                lr.leave_request_id,
                lr.date_filed,
                lr.start_datetime,
                lr.end_datetime,
                lr.credit_type_id,
                sct.credit_type_name,
                e.employee_number,
                CONCAT(
                    e.first_name,
                    CASE
                        WHEN e.middle_name IS NOT NULL AND e.middle_name <> ''
                        THEN CONCAT(' ', e.middle_name)
                        ELSE ''
                    END,
                    ' ',
                    e.last_name
                ) AS employee_name
            FROM leave_requests lr
            INNER JOIN employees e
                ON e.employee_id = lr.employee_id
            LEFT JOIN service_credit_types sct
                ON sct.credit_type_id = lr.credit_type_id
            WHERE LOWER(TRIM(lr.status)) = 'approved'
              AND DATE(lr.start_datetime) <= :end_date
              AND DATE(lr.end_datetime)   >= :start_date
            ORDER BY
                DATE(lr.start_datetime) ASC,
                lr.leave_request_id ASC
        ");

        $stmt->execute([
            ':start_date' => $startDate,
            ':end_date'   => $endDate,
        ]);

        $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rowNum = 2;
        foreach ($requests as $req) {
            $empNumber   = (string) ($req['employee_number'] ?? '');
            $empName     = trim((string) ($req['employee_name'] ?? ''));
            $dateApplied = format_short_day_month((string) ($req['date_filed'] ?? ''));

            $rawCreditName = strtoupper(trim((string) ($req['credit_type_name'] ?? '')));
            $creditTypeId  = (int) ($req['credit_type_id'] ?? 0);
            if ($rawCreditName !== '') {
                $typeOfLeave = $rawCreditName;
            } elseif ($creditTypeId === 1) {
                $typeOfLeave = 'LOCAL';
            } elseif ($creditTypeId === 2) {
                $typeOfLeave = 'NATIONAL';
            } elseif ($creditTypeId === 3) {
                $typeOfLeave = 'WELLNESS';
            } else {
                $typeOfLeave = 'LOCAL';
            }

            $reqStartYmd = substr(trim((string) ($req['start_datetime'] ?? '')), 0, 10);
            $reqEndYmd   = substr(trim((string) ($req['end_datetime'] ?? '')), 0, 10);

            $cursor  = DateTime::createFromFormat('!Y-m-d', $reqStartYmd);
            $finalDt = DateTime::createFromFormat('!Y-m-d', $reqEndYmd) ?: $cursor;

            if (!$cursor) {
                continue;
            }

            if ($finalDt < $cursor) {
                $finalDt = clone $cursor;
            }

            $safety = 0;
            while ($cursor <= $finalDt && $safety < 366) {
                // Only include daily rows whose Inclusive Date falls within [startDt, endDt]
                if ($cursor >= $startDt && $cursor <= $endDt) {
                    $sheet->setCellValueExplicit('A' . $rowNum, $empNumber, DataType::TYPE_STRING);
                    $sheet->setCellValue('B' . $rowNum, $empName);
                    $sheet->setCellValueExplicit('C' . $rowNum, $dateApplied, DataType::TYPE_STRING);
                    $sheet->setCellValueExplicit('D' . $rowNum, $cursor->format('j-M'), DataType::TYPE_STRING);
                    $sheet->setCellValue('E' . $rowNum, $typeOfLeave);
                    $rowNum++;
                }

                $cursor->modify('+1 day');
                $safety++;
            }
        }

        $downloadName = sprintf(
            'Leave_Reports_%s_to_%s.xlsx',
            $startDate,
            $endDate
        );
    }

    foreach (['A', 'B', 'C', 'D', 'E'] as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    // Buffer the .xlsx output cleanly
    ob_start();
    $writer = new Xlsx($spreadsheet);
    $writer->save('php://output');
    $xlsxBytes = (string) ob_get_clean();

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
