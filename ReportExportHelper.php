<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/HolidayService.php';
require_once __DIR__ . '/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * ReportExportHelper
 * ------------------
 * Shared PhpSpreadsheet Excel (.xlsx) builders used by both:
 *   1. Manual Excel exports (`api/admin/exportReports.php`)
 *   2. Automated Monthly Admin Reports background job (`JobManager.php`)
 *
 * Offline-first: reads exclusively from local MySQL (including cached `holidays`).
 */
final class ReportExportHelper
{
    public static function formatShortDayMonth(?string $rawDate): string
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

    public static function formatCreditNumber(float $val): int|float
    {
        $rounded = round($val, 2);
        if (abs($rounded - round($rounded)) < 0.0001) {
            return (int) round($rounded);
        }
        return $rounded;
    }

    /**
     * Build the "Summary of Available Leave" workbook (.xlsx bytes) for [$startDate, $endDate].
     *
     * @return array{bytes: string, row_count: int}
     */
    public static function buildSummaryAvailableLeaveXlsx(
        PDO $pdo,
        string $startDate,
        string $endDate
    ): array {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Aptos Narrow')->setSize(11);
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Sheet1');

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
            $sheet->setCellValue('C' . $rowNum, self::formatCreditNumber($localVal));
            $sheet->setCellValue('D' . $rowNum, self::formatCreditNumber($nationalVal));
            $sheet->setCellValue('E' . $rowNum, self::formatCreditNumber($wellnessVal));
            $rowNum++;
        }

        foreach (['A', 'B', 'C', 'D', 'E'] as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        return [
            'bytes'     => self::renderSpreadsheetBytes($spreadsheet),
            'row_count' => count($rows),
        ];
    }

    /**
     * Build the "Leave Reports" workbook (.xlsx bytes) for [$startDate, $endDate],
     * annotating cached weekday holidays inline and appending the Notes footer.
     *
     * @return array{bytes: string, row_count: int, leave_request_count: int, holidays_count: int}
     */
    public static function buildLeaveReportsXlsx(
        PDO $pdo,
        string $startDate,
        string $endDate
    ): array {
        $startDt = DateTime::createFromFormat('!Y-m-d', $startDate);
        $endDt   = DateTime::createFromFormat('!Y-m-d', $endDate);
        if (!$startDt || !$endDt) {
            throw new InvalidArgumentException('Invalid start or end date for Leave Reports export.');
        }

        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Aptos Narrow')->setSize(11);
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Sheet1');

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

        $stmt = $pdo->prepare("
            SELECT
                lr.leave_request_id,
                lr.date_filed,
                lr.start_datetime,
                lr.end_datetime,
                lr.credit_type_id,
                sct.credit_type_name,
                lt.leave_type_name,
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
            LEFT JOIN leave_types lt
                ON lt.leave_type_id = lr.leave_type_id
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

        // Fetch cached holidays within the report date range (local MySQL only — offline-safe)
        $holidayService  = new HolidayService($pdo);
        $holidaysInRange = $holidayService->getHolidaysInRange($startDate, $endDate);
        $holidayDateSet  = [];
        foreach ($holidaysInRange as $h) {
            $holidayDateSet[$h['holiday_date']] = $h;
        }

        $rowNum = 2;
        $dataRowCount = 0;
        foreach ($requests as $req) {
            $empNumber   = (string) ($req['employee_number'] ?? '');
            $empName     = trim((string) ($req['employee_name'] ?? ''));
            $dateApplied = self::formatShortDayMonth((string) ($req['date_filed'] ?? ''));

            $rawCreditName = strtoupper(trim((string) ($req['credit_type_name'] ?? '')));
            $rawLeaveType  = strtolower(trim((string) ($req['leave_type_name'] ?? '')));
            $creditTypeId  = (int) ($req['credit_type_id'] ?? 0);
            if ($rawCreditName !== '') {
                $typeOfLeave = $rawCreditName;
            } elseif ($creditTypeId === 1) {
                $typeOfLeave = 'LOCAL';
            } elseif ($creditTypeId === 2) {
                $typeOfLeave = 'NATIONAL';
            } elseif ($creditTypeId === 3) {
                $typeOfLeave = 'WELLNESS';
            } elseif (str_contains($rawLeaveType, 'maternity')) {
                $typeOfLeave = 'MATERNITY';
            } elseif (str_contains($rawLeaveType, 'paternity')) {
                $typeOfLeave = 'PATERNITY';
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

            // Maternity & Paternity Leave are compressed into a single date-range row (e.g. December 7, 2026 - March 21, 2027)
            $isCompressedMaternity = str_contains($rawLeaveType, 'maternity') || $typeOfLeave === 'MATERNITY';
            $isCompressedPaternity = str_contains($rawLeaveType, 'paternity') || $typeOfLeave === 'PATERNITY';
            if ($isCompressedMaternity || $isCompressedPaternity) {
                $startFmt = $cursor->format('F j, Y');
                $endFmt   = $finalDt->format('F j, Y');
                $rangeStr = $startFmt === $endFmt ? $startFmt : ($startFmt . ' - ' . $endFmt);

                $sheet->setCellValueExplicit('A' . $rowNum, $empNumber, DataType::TYPE_STRING);
                $sheet->setCellValue('B' . $rowNum, $empName);
                $sheet->setCellValueExplicit('C' . $rowNum, $dateApplied, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('D' . $rowNum, $rangeStr, DataType::TYPE_STRING);
                $sheet->setCellValue('E' . $rowNum, $isCompressedMaternity ? 'MATERNITY' : 'PATERNITY');
                $rowNum++;
                $dataRowCount++;
                continue;
            }

            $safety = 0;
            while ($cursor <= $finalDt && $safety < 366) {
                $dayOfWeek = (int) $cursor->format('N'); // 1=Mon .. 6=Sat, 7=Sun
                $cursorYmd = $cursor->format('Y-m-d');

                // Exclude weekends; show cached holidays inline with an excluded note so admins have a clear visual guide
                if (
                    $cursor >= $startDt &&
                    $cursor <= $endDt &&
                    $dayOfWeek < 6
                ) {
                    $isHoliday = isset($holidayDateSet[$cursorYmd]);
                    $inclusiveLabel = $isHoliday
                        ? sprintf(
                            '%s — %s (Holiday — Excluded from leave count)',
                            $cursor->format('j-M'),
                            (string) $holidayDateSet[$cursorYmd]['name']
                        )
                        : $cursor->format('j-M');

                    $sheet->setCellValueExplicit('A' . $rowNum, $empNumber, DataType::TYPE_STRING);
                    $sheet->setCellValue('B' . $rowNum, $empName);
                    $sheet->setCellValueExplicit('C' . $rowNum, $dateApplied, DataType::TYPE_STRING);
                    $sheet->setCellValueExplicit('D' . $rowNum, $inclusiveLabel, DataType::TYPE_STRING);
                    $sheet->setCellValue('E' . $rowNum, $typeOfLeave);

                    if ($isHoliday) {
                        $sheet->getStyle('D' . $rowNum)->getFont()->setItalic(true);
                    }

                    $rowNum++;
                    $dataRowCount++;
                }

                $cursor->modify('+1 day');
                $safety++;
            }
        }

        // Append clean Notes footer if any holidays fall within the report's date range
        if (!empty($holidaysInRange)) {
            $rowNum++; // 1 blank row after final data row
            $sheet->setCellValue('A' . $rowNum, 'Notes:');
            $sheet->getStyle('A' . $rowNum)->getFont()->setBold(true);
            $rowNum++;

            foreach ($holidaysInRange as $h) {
                $formattedDate = HolidayService::formatReadableDate((string) $h['holiday_date']);
                $noteText = sprintf(
                    '- %s: %s (Holiday — Excluded from leave count)',
                    $formattedDate,
                    (string) $h['name']
                );
                $sheet->mergeCells("A{$rowNum}:E{$rowNum}");
                $sheet->setCellValue('A' . $rowNum, $noteText);
                $rowNum++;
            }
        }

        foreach (['A', 'B', 'C', 'D', 'E'] as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        return [
            'bytes'               => self::renderSpreadsheetBytes($spreadsheet),
            'row_count'           => $dataRowCount,
            'leave_request_count' => count($requests),
            'holidays_count'      => count($holidaysInRange),
        ];
    }

    private static function renderSpreadsheetBytes(Spreadsheet $spreadsheet): string
    {
        ob_start();
        $writer = new Xlsx($spreadsheet);
        $writer->save('php://output');
        return (string) ob_get_clean();
    }
}
