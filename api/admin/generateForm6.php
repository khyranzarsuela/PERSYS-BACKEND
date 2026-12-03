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
        e.position,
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
    $isPrincipalApplicant && $isMaternityLeave => 'Form6_SH_MATERNITY_LEAVE.pdf',
    $isMaternityLeave                          => 'Form6_Maternity_Leave.pdf',
    $isPrincipalApplicant                      => 'Form6_SH_Leave.pdf',
    default                                    => 'Form6_Regular_Leave.pdf',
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
if ($templateFile === 'Form6_SH_Leave.pdf') {
    $pdf->SetXY(28, 45);
    $pdf->Write(5, 'BCSHS- SAN ANTONIO CAMPUS');
}

// Employee name (Last | First | Middle)
$pdf->SetXY(110, 45);
$pdf->Write(5, strtoupper($request['last_name']));

$pdf->SetXY(135, 45);
$pdf->Write(5, strtoupper($request['first_name']));

$pdf->SetXY(150, 45);
$pdf->Write(5, strtoupper($request['middle_name'] ?? ''));

// Date of Filing
$pdf->SetXY(53, 53);
$pdf->Write(5, date('m/d/Y', strtotime($request['date_filed'])));

// Position
$pdf->SetXY(130, 53);
$pdf->Write(5, strtoupper($request['position']));

// Leave type checkbox — reuses $leaveTypeNorm from template selection above
$leaveType = $leaveTypeNorm;

$pdf->SetFont('Arial', 'B', 12);

$checkboxPositions = [
    'vacation leave'                      => [7, 70],
    'mandatory/forced leave'              => [7, 75],
    'sick leave'                          => [7, 80],
    'maternity leave'                     => [7, 85],
    'paternity leave'                     => [7, 90],
    'special privilege leave'             => [7, 95],
    'solo parent leave'                   => [7, 100],
    'study leave'                         => [7, 105],
    '10-day vawc leave'                   => [7, 110],
    'rehabilitation privilege leave'      => [7, 115],
    'special leave benefits for women'    => [7, 120],
    'special emergency (calamity) leave'  => [7, 125],
    'adoption leave'                      => [7, 130],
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
        $pdf->SetXY(30, 140);
        $pdf->Write(5, $otherDescription);
    }
}

// Total Working Days (leave blank when optional Maternity/Paternity dates are TBD)
$totalLeaveDaysVal = (float) ($request['total_leave_days'] ?? 0);
if ($totalLeaveDaysVal > 0) {
    $pdf->SetFont('Arial', 'B', 8);
    $pdf->SetXY(43, 150);
    $pdf->Write(5, rtrim(
        rtrim(number_format($totalLeaveDaysVal, 2, '.', ''), '0'),
        '.'
    ));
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
    $pdf->SetXY(20, 160);
    $pdf->Write(5, $inclusiveDates);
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
