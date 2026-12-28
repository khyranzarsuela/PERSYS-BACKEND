<?php
declare(strict_types=1);

// ── Autoloader (backend vendor — has FPDI + FPDF) ──────────────
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/session.php';

use setasign\Fpdi\Fpdi;

start_app_session();

// Only admins may generate Form 6 (strictly Admin view, excluding Principal accounts).
if (!is_logged_in() || !is_active_view(VIEW_ADMIN) || is_principal_admin()) {
    http_response_code(403);
    exit('Access denied.');
}

// Release the session lock early so concurrent requests aren't blocked.
session_write_close();

$pdo = db();

// ── Validate request_id ─────────────────────────────────────────
$requestId = filter_input(INPUT_GET, 'request_id', FILTER_VALIDATE_INT);

if (!$requestId || $requestId < 1) {
    http_response_code(400);
    exit('Invalid leave request ID.');
}

// ── Fetch leave request + employee information ──────────────────
$stmt = $pdo->prepare("
    SELECT
        lr.leave_request_id,
        lr.request_number,
        lr.date_filed,
        lr.reason_details,
        lr.start_datetime,
        lr.end_datetime,
        lr.total_leave_days,
        lr.status,
        lt.leave_type_name,
        e.employee_id,
        e.last_name,
        e.first_name,
        e.middle_name,
        p.position_name AS position,
        EXISTS (
            SELECT 1
            FROM accounts AS a
            INNER JOIN roles AS r
                ON r.role_id = a.role_id
            WHERE a.employee_id = e.employee_id
              AND LOWER(TRIM(r.role_name)) = 'principal'
        ) AS has_principal_role
    FROM leave_requests AS lr
    INNER JOIN employees AS e
        ON e.employee_id = lr.employee_id
    LEFT JOIN positions AS p
        ON p.position_id = e.position_id
    INNER JOIN leave_types AS lt
        ON lt.leave_type_id = lr.leave_type_id
    WHERE lr.leave_request_id = :request_id
    LIMIT 1
");
$stmt->execute(['request_id' => $requestId]);
$request = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$request) {
    http_response_code(404);
    exit('Leave request not found.');
}

// Form 6 is only available for Pending and Approved requests.
$statusNorm = strtolower(trim((string) $request['status']));
if ($statusNorm === 'rejected' || $statusNorm === 'disapproved') {
    http_response_code(403);
    exit('Form 6 is unavailable for rejected leave requests.');
}

// ── Select PDF template based on leave type & applicant role/position ──
//
// 1. Principal / School Head + Maternity Leave        → Form6_SH_MATERNITY_LEAVE.pdf
// 2. Other employees + Maternity Leave                → Form6_Maternity_Leave.pdf
// 3. Principal / School Head (all other leave types)  → Form6_SH_Leave.pdf
// 4. All other employees & leave types                → Form6_Regular_Leave.pdf
//
$leaveTypeNorm    = strtolower(trim((string) $request['leave_type_name']));
$empPosition      = trim((string) ($request['position'] ?? ''));
$principalKeyword = session_env('PRINCIPAL_POSITION_KEYWORD', 'Principal');

$isPrincipalApplicant =
    ((int) ($request['has_principal_role'] ?? 0) === 1) ||
    ($principalKeyword !== '' && $empPosition !== '' && stripos($empPosition, $principalKeyword) !== false) ||
    ($empPosition !== '' && stripos($empPosition, 'school head') !== false);

$isMaternityLeave = ($leaveTypeNorm === 'maternity leave');

$templateFile = match (true) {
    $isPrincipalApplicant && $isMaternityLeave => 'FORM6_SH_LEAVE_REQUEST.pdf',
    $isMaternityLeave                          => 'FORM6_MATERNITY_LEAVE_REQUEST.pdf',
    $isPrincipalApplicant                      => 'FORM6_SH_LEAVE_REQUEST.pdf',
    default                                    => 'FORM6_REGULAR_LEAVE_REQUEST.pdf',
};

$templatePath = dirname(__DIR__, 2) . '/Documents/' . $templateFile;

if (!file_exists($templatePath)) {
    http_response_code(500);
    exit('Form 6 template not found on the server.');
}

// ── Build the populated PDF ─────────────────────────────────────
$pdf = new Fpdi();
$pdf->SetAutoPageBreak(false);
$pdf->SetMargins(0, 0, 0);
$pdf->setSourceFile($templatePath);
$templateId = $pdf->importPage(1);
$pageSize   = $pdf->getTemplateSize($templateId);

$pdf->AddPage(
    $pageSize['orientation'],
    [$pageSize['width'], $pageSize['height']]
);

$pdf->useTemplate($templateId);
$pdf->SetTextColor(0, 0, 0);

// Office / Department
$pdf->SetFont('Arial', 'B', 8);
if ($templateFile === 'FORM6_SH_LEAVE_REQUEST.pdf') {
    $pdf->SetXY(28, 54);
    $pdf->Write(5, 'BCSHS- SAN ANTONIO CAMPUS');
}

// Employee name (Last | First | Middle)
$pdf->SetXY(110, 54);
$pdf->Write(5, strtoupper($request['last_name']));

$pdf->SetXY(145, 54);
$pdf->Write(5, strtoupper($request['first_name']));

$pdf->SetXY(175, 54);
$pdf->Write(5, strtoupper($request['middle_name'] ?? ''));

// Date of Filing
$pdf->SetXY(53, 63);
$pdf->Write(5, date('m/d/Y', strtotime($request['date_filed'])));

// Position
$pdf->SetXY(130, 63);
$pdf->Write(5, strtoupper($request['position']));

// Leave type checkbox — reuses $leaveTypeNorm from template selection above
$leaveType = $leaveTypeNorm;

$pdf->SetFont('Arial', 'B', 12);

$checkboxPositions = [
    'vacation leave'                      => [8, 83],// PAST - 70 NEW - 83
    'mandatory/forced leave'              => [8, 90],// PAST - 75 NEW - 90
    'sick leave'                          => [8, 96], // PAST - 80NEW - 96
    'maternity leave'                     => [8, 102],// PAST - 85 NEW - 102
    'paternity leave'                     => [8, 108],// PAST - 90 NEW - 108
    'special privilege leave'             => [8, 114], // PAST - 95 NEW - 114
    'solo parent leave'                   => [8, 120], // PAST - 100 NEW - 120
    'study leave'                         => [8, 126],// PAST - 105 NEW - 126
    '10-day vawc leave'                   => [8, 132],// PAST - 110 NEW - 132
    'rehabilitation privilege leave'      => [8, 138], // PAST - 115 NEW - 138
    'special leave benefits for women'    => [8, 144], // PAST - 120 NEW - 144
    'special emergency (calamity) leave'  => [8, 150], // PAST - 125 NEW - 150
    'adoption leave'                      => [8, 156], // PAST - 130 NEW - 156
];

if (isset($checkboxPositions[$leaveType])) {
    [$cx, $cy] = $checkboxPositions[$leaveType];
    $pdf->SetXY($cx, $cy);
    $pdf->Write(5, 'X');
}

// "Others" line — only when leave type is Others
if ($leaveType === 'others') {
    $otherDescription = trim($request['reason_details'] ?? '');
    if ($otherDescription !== '' && strtolower($otherDescription) !== 'n/a') {
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->SetXY(30, 173);
        $pdf->Write(5, $otherDescription);
    }
}

/**
 * Convert a non-negative integer into uppercase English words (0..999,999).
 */
function number_to_english_words(int $num): string
{
    $ones = [
        0 => 'ZERO', 1 => 'ONE', 2 => 'TWO', 3 => 'THREE', 4 => 'FOUR',
        5 => 'FIVE', 6 => 'SIX', 7 => 'SEVEN', 8 => 'EIGHT', 9 => 'NINE',
        10 => 'TEN', 11 => 'ELEVEN', 12 => 'TWELVE', 13 => 'THIRTEEN',
        14 => 'FOURTEEN', 15 => 'FIFTEEN', 16 => 'SIXTEEN',
        17 => 'SEVENTEEN', 18 => 'EIGHTEEN', 19 => 'NINETEEN',
    ];
    $tens = [
        20 => 'TWENTY', 30 => 'THIRTY', 40 => 'FORTY', 50 => 'FIFTY',
        60 => 'SIXTY', 70 => 'SEVENTY', 80 => 'EIGHTY', 90 => 'NINETY',
    ];

    if ($num < 20) {
        return $ones[$num] ?? (string) $num;
    }

    if ($num < 100) {
        $ten = (int) (floor($num / 10) * 10);
        $rem = $num % 10;
        return $rem === 0 ? $tens[$ten] : $tens[$ten] . '-' . $ones[$rem];
    }

    if ($num < 1000) {
        $hundreds = (int) floor($num / 100);
        $rem = $num % 100;
        $base = $ones[$hundreds] . ' HUNDRED';
        return $rem === 0 ? $base : $base . ' ' . number_to_english_words($rem);
    }

    $thousands = (int) floor($num / 1000);
    $rem = $num % 1000;
    $base = number_to_english_words($thousands) . ' THOUSAND';
    return $rem === 0 ? $base : $base . ' ' . number_to_english_words($rem);
}

/**
 * Format working days as "<WORDS> (<NUMBER>) DAY(S)", e.g.:
 *   1   -> "ONE (1) DAY"
 *   2   -> "TWO (2) DAYS"
 *   20  -> "TWENTY (20) DAYS"
 *   0.5 -> "HALF (0.5) DAY"
 *   1.5 -> "ONE AND A HALF (1.5) DAYS"
 */
function format_working_days_in_words(float $days): string
{
    $numStr = rtrim(rtrim(number_format($days, 2, '.', ''), '0'), '.');
    $intPart = (int) floor($days);
    $fracPart = round($days - $intPart, 2);

    if ($fracPart <= 0.0) {
        $words = number_to_english_words($intPart);
        $unit = ($intPart === 1) ? 'DAY' : 'DAYS';
        return sprintf('%s (%s) %s', $words, $numStr, $unit);
    }

    if (abs($fracPart - 0.5) < 0.001) {
        if ($intPart === 0) {
            return sprintf('HALF (%s) DAY', $numStr);
        }
        return sprintf('%s AND A HALF (%s) DAYS', number_to_english_words($intPart), $numStr);
    }

    $digitWords = [
        '0' => 'ZERO', '1' => 'ONE', '2' => 'TWO', '3' => 'THREE', '4' => 'FOUR',
        '5' => 'FIVE', '6' => 'SIX', '7' => 'SEVEN', '8' => 'EIGHT', '9' => 'NINE',
    ];
    $parts = explode('.', $numStr);
    $decDigits = array_map(
        static fn(string $d): string => $digitWords[$d] ?? $d,
        str_split($parts[1] ?? '')
    );
    $words = number_to_english_words($intPart) . ' POINT ' . implode(' ', $decDigits);
    $unit = ($days <= 1.0) ? 'DAY' : 'DAYS';

    return sprintf('%s (%s) %s', $words, $numStr, $unit);
}

// Total Working Days (leave blank when optional Maternity/Paternity dates are TBD)
$totalLeaveDaysVal = (float) ($request['total_leave_days'] ?? 0);
if ($totalLeaveDaysVal > 0) {
    $daysDisplay = format_working_days_in_words($totalLeaveDaysVal);
    $fontSize = strlen($daysDisplay) > 28 ? 7 : 8;
    $pdf->SetFont('Arial', 'B', $fontSize);
    $pdf->SetXY(13, 183);
    $pdf->Cell(64, 5, $daysDisplay, 0, 0, 'C');
}

// Inclusive Dates (leave blank when start/end dates are NULL/TBD)
if (!empty($request['start_datetime'])) {
    $startDate = date('F j, Y', strtotime((string) $request['start_datetime']));
    $endDate   = !empty($request['end_datetime'])
        ? date('F j, Y', strtotime((string) $request['end_datetime']))
        : $startDate;
    $inclusiveDates = $startDate === $endDate
        ? $startDate
        : $startDate . ' - ' . $endDate;

    $pdf->SetFont('Arial', 'B', 8);
    $pdf->SetXY(20, 195);
    $pdf->Write(5, $inclusiveDates);
}

// ── Dynamic Section 7 Signatories from `leave_signatories` ──────
try {
    $sigTemplateType = $isPrincipalApplicant ? 'SCHOOL_HEAD' : 'REGULAR';
    $sigStmt = $pdo->prepare("
        SELECT slot_code, signatory_name, signatory_position
        FROM leave_signatories
        WHERE UPPER(template_type) = ?
          AND is_active = 1
    ");
    $sigStmt->execute([$sigTemplateType]);
    $sigRows = $sigStmt->fetchAll(PDO::FETCH_ASSOC);

    if (!empty($sigRows)) {
        $sigBySlot = [];
        foreach ($sigRows as $sr) {
            $slot = strtoupper(trim((string) ($sr['slot_code'] ?? '')));
            if ($slot !== '') {
                $sigBySlot[$slot] = $sr;
            }
        }

        $pw = (float) $pageSize['width'];
        $ph = (float) $pageSize['height'];

        $drawSignatorySlot = static function (
            Fpdi $pdfDoc,
            float $boxX,
            float $boxY,
            float $boxW,
            float $boxH,
            float $lineY,
            string $name,
            string $positionText
        ): void {
            // Mask the static baked-in signatory area cleanly
            $pdfDoc->SetFillColor(255, 255, 255);
            $pdfDoc->Rect($boxX, $boxY, $boxW, $boxH, 'F');

            // Draw signature rule line
            $pdfDoc->SetDrawColor(0, 0, 0);
            $pdfDoc->SetLineWidth(0.25);
            $linePad = $boxW * 0.14;
            $pdfDoc->Line($boxX + $linePad, $lineY, $boxX + $boxW - $linePad, $lineY);

            // Print signatory name (bold, centered) right above the line
            $pdfDoc->SetTextColor(0, 0, 0);
            $pdfDoc->SetFont('Arial', 'B', 8);
            $pdfDoc->SetXY($boxX, $lineY - 4.2);
            $pdfDoc->Cell($boxW, 4, $name, 0, 0, 'C');

            // Print signatory position/title (supports multiple lines) below the line
            $posLines = array_values(array_filter(
                array_map('trim', preg_split('/\r\n|\r|\n/', $positionText) ?: []),
                static fn(string $l): bool => $l !== ''
            ));
            $pdfDoc->SetFont('Arial', '', 7.5);
            $curY = $lineY + 0.8;
            foreach ($posLines as $line) {
                $pdfDoc->SetXY($boxX, $curY);
                $pdfDoc->Cell($boxW, 3.6, $line, 0, 0, 'C');
                $curY += 3.6;
            }
        };

        // 7.A — Certification of Leave Credits (left box)
        if (isset($sigBySlot['7A'])) {
            $drawSignatorySlot(
                $pdf,
                $pw * 0.04,
                $ph * 0.695,
                $pw * 0.45,
                $ph * 0.038,
                $ph * 0.717,
                trim((string) $sigBySlot['7A']['signatory_name']),
                trim((string) $sigBySlot['7A']['signatory_position'])
            );
        }

        // 7.B — Recommendation / Immediate Supervisor (right box)
        if (isset($sigBySlot['7B'])) {
            $drawSignatorySlot(
                $pdf,
                $pw * 0.56,
                $ph * 0.690,
                $pw * 0.40,
                $ph * 0.045,
                $ph * 0.717,
                trim((string) $sigBySlot['7B']['signatory_name']),
                trim((string) $sigBySlot['7B']['signatory_position'])
            );
        }

        // 7.C — Approving Officer (bottom center box)
        if (isset($sigBySlot['7C'])) {
            $drawSignatorySlot(
                $pdf,
                $pw * 0.22,
                $ph * 0.835,
                $pw * 0.56,
                $ph * 0.075,
                $ph * 0.861,
                trim((string) $sigBySlot['7C']['signatory_name']),
                trim((string) $sigBySlot['7C']['signatory_position'])
            );
        }
    }
} catch (Throwable $sigErr) {
    // Non-fatal: fall back to static PDF template signatories if table unavailable
    error_log('PERSYS Form 6 signatory overlay warning: ' . $sigErr->getMessage());
}

// ── Stream PDF inline (single clean header set + Content-Length) ──
$safeNumber = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $request['request_number']);
$filename   = 'Form6_' . $safeNumber . '.pdf';

$pdfBytes = $pdf->Output('S');

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . $filename . '"');
header('Content-Length: ' . strlen($pdfBytes));
header('Cache-Control: private, max-age=0, must-revalidate');
header('Pragma: public');

echo $pdfBytes;
exit;
