<?php
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/DateValidator.php';
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;

start_app_session();
require_admin();
require_principal_feature_json('can_edit_employees', 'Master File Upload is disabled for Principal accounts.');

header('Content-Type: application/json');

function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}


/*
|--------------------------------------------------------------------------
| Only POST is allowed
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond([
        'success' => false,
        'message' => 'Invalid request method.'
    ], 405);
}


/*
|--------------------------------------------------------------------------
| Check uploaded file
|--------------------------------------------------------------------------
*/

if (!isset($_FILES['masterfile'])) {
    respond([
        'success' => false,
        'message' => 'Please choose an Excel file.'
    ], 400);
}

$file = $_FILES['masterfile'];

if ($file['error'] !== UPLOAD_ERR_OK) {
    respond([
        'success' => false,
        'message' => 'The Excel file could not be uploaded.'
    ], 400);
}


/*
|--------------------------------------------------------------------------
| Check file extension
|--------------------------------------------------------------------------
*/

$extension = strtolower(
    pathinfo($file['name'], PATHINFO_EXTENSION)
);

$allowedExtensions = ['xlsx', 'xls'];

if (!in_array($extension, $allowedExtensions, true)) {
    respond([
        'success' => false,
        'message' => 'Please upload an .xlsx or .xls file.'
    ], 400);
}


/*
|--------------------------------------------------------------------------
| Read Excel file
|--------------------------------------------------------------------------
*/

try {

    $spreadsheet = IOFactory::load($file['tmp_name']);

} catch (Throwable $e) {

    respond([
        'success' => false,
        'message' => 'The Excel file could not be read.'
    ], 400);
}


$worksheet = $spreadsheet->getActiveSheet();

$highestRow = $worksheet->getHighestRow();


/*
|--------------------------------------------------------------------------
| Expected Excel headers (New 13-column Master File format)
|--------------------------------------------------------------------------
| Primary format:
|   Employee Number | Personnel Type | Last Name | First Name | Middle Name |
|   Sex | Plantilla Number | Position (Position_id) | Salary Grade |
|   Step Increment | Date of Original Appointment | Date of Last Promotion |
|   DepEd Email
|
| Flexible header normalization supports aliases such as:
|   - PLANTILLA NUMBER / PLANTILLA ITEM NUMBER
|   - POSITION / POSITION (POSITION_ID) / POSITION_ID
*/

$canonicalFieldMap = [
    'EMPLOYEE NUMBER'              => 'employee_number',
    'PERSONNEL TYPE'               => 'personnel_type',
    'LAST NAME'                    => 'last_name',
    'FIRST NAME'                   => 'first_name',
    'MIDDLE NAME'                  => 'middle_name',
    'SEX'                          => 'sex',
    'PLANTILLA NUMBER'             => 'plantilla_item_number',
    'PLANTILLA ITEM NUMBER'        => 'plantilla_item_number',
    'POSITION'                     => 'position',
    'POSITION (POSITION_ID)'       => 'position',
    'POSITION(POSITION_ID)'        => 'position',
    'POSITION_ID'                  => 'position',
    'POSITION ID'                  => 'position',
    'SALARY GRADE'                 => 'salary_grade',
    'STEP INCREMENT'               => 'step_increment',
    'DATE OF ORIGINAL APPOINTMENT' => 'date_original_appointment',
    'DATE OF LAST PROMOTION'       => 'date_last_promotion',
    'DEPED EMAIL'                  => 'deped_email',
];

$expectedDisplayHeaders = [
    'EMPLOYEE NUMBER',
    'PERSONNEL TYPE',
    'LAST NAME',
    'FIRST NAME',
    'MIDDLE NAME',
    'SEX',
    'PLANTILLA NUMBER',
    'POSITION (POSITION_ID)',
    'SALARY GRADE',
    'STEP INCREMENT',
    'DATE OF ORIGINAL APPOINTMENT',
    'DATE OF LAST PROMOTION',
    'DEPED EMAIL'
];

$requiredCanonicalFields = [
    'employee_number',
    'personnel_type',
    'last_name',
    'first_name',
    'middle_name',
    'sex',
    'plantilla_item_number',
    'position',
    'salary_grade',
    'step_increment',
    'date_original_appointment',
    'date_last_promotion',
    'deped_email',
];

$highestColIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString(
    $worksheet->getHighestColumn()
);
$scanMaxCol = max(13, min(26, $highestColIndex));

$headers = [];
$colIndexByField = [];
for ($column = 1; $column <= $scanMaxCol; $column++) {
    $rawHeader = (string) $worksheet->getCell([$column, 1])->getFormattedValue();
    $cleanHeader = strtoupper(preg_replace('/\s+/', ' ', trim($rawHeader)) ?? '');
    if ($cleanHeader === '') {
        continue;
    }
    $headers[] = $cleanHeader;
    if (isset($canonicalFieldMap[$cleanHeader]) && !isset($colIndexByField[$canonicalFieldMap[$cleanHeader]])) {
        $colIndexByField[$canonicalFieldMap[$cleanHeader]] = $column;
    }
}

$missingFields = [];
foreach ($requiredCanonicalFields as $reqField) {
    if (!isset($colIndexByField[$reqField])) {
        $missingFields[] = $reqField;
    }
}

if (!empty($missingFields)) {
    respond([
        'success' => false,
        'message' => 'The Excel headers do not match the required Employee Master File format.',
        'expected_headers' => $expectedDisplayHeaders,
        'received_headers' => $headers,
        'missing_fields' => $missingFields,
    ], 400);
}


/*
|--------------------------------------------------------------------------
| Helper functions
|--------------------------------------------------------------------------
*/

function cleanValue($value): string
{
    return trim((string) $value);
}

function normalizePersonnelType(string $value): ?string
{
    $cleaned = strtolower(trim($value));
    if ($cleaned === '') {
        return null;
    }

    $normalized = preg_replace('/[\s_-]+/', '-', $cleaned);
    if ($normalized === 'teaching') {
        return 'Teaching';
    }
    if ($normalized === 'non-teaching' || $normalized === 'nonteaching') {
        return 'Non-Teaching';
    }

    return null;
}


function parseExcelDate($value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }

    /*
     * Excel stores dates internally as numbers.
     */
    if (is_numeric($value)) {

        try {

            return Date::excelToDateTimeObject($value)
                ->format('Y-m-d');

        } catch (Throwable $e) {

            return null;
        }
    }


    /*
     * Try common date formats.
     */

    $formats = [
        'm/d/Y',
        'm/d/y',
        'Y-m-d',
        'n/j/Y',
        'n/j/y'
    ];

    foreach ($formats as $format) {

        $date = DateTime::createFromFormat(
            $format,
            trim((string) $value)
        );

        if ($date !== false) {

            return $date->format('Y-m-d');
        }
    }

    return null;
}


/*
|--------------------------------------------------------------------------
| Read database records for duplicate checking
|--------------------------------------------------------------------------
*/

$pdo = db();

$existingEmployees = $pdo
    ->query("
        SELECT employee_number, deped_email, plantilla_item_number
        FROM employees
    ")
    ->fetchAll();

$existingEmployeeNumbers = [];
$existingEmails = [];
$existingPlantillas = [];

foreach ($existingEmployees as $employee) {

    $existingEmployeeNumbers[] =
        strtolower(trim((string) ($employee['employee_number'] ?? '')));

    $existingEmails[] =
        strtolower(trim((string) ($employee['deped_email'] ?? '')));

    $pNum = strtoupper(trim((string) ($employee['plantilla_item_number'] ?? '')));
    if ($pNum !== '') {
        $existingPlantillas[] = $pNum;
    }
}


/*
|--------------------------------------------------------------------------
| Process Excel rows
|--------------------------------------------------------------------------
*/

$rows = [];

$validCount = 0;
$invalidCount = 0;
$duplicateCount = 0;


/*
 * Keep track of duplicates inside
 * the uploaded Excel file itself.
 */

$fileEmployeeNumbers = [];
$fileEmails = [];
$filePlantillas = [];


for ($rowNumber = 2; $rowNumber <= $highestRow; $rowNumber++) {

    /*
     * Read values using mapped column indices (supports the new 13-column order).
     */

    $employeeNumber = cleanValue(
        $worksheet->getCell([$colIndexByField['employee_number'], $rowNumber])->getFormattedValue()
    );

    $personnelType = cleanValue(
        $worksheet->getCell([$colIndexByField['personnel_type'], $rowNumber])->getFormattedValue()
    );

    $lastName = cleanValue(
        $worksheet->getCell([$colIndexByField['last_name'], $rowNumber])->getFormattedValue()
    );

    $firstName = cleanValue(
        $worksheet->getCell([$colIndexByField['first_name'], $rowNumber])->getFormattedValue()
    );

    $middleName = cleanValue(
        $worksheet->getCell([$colIndexByField['middle_name'], $rowNumber])->getFormattedValue()
    );

    $sexRaw = cleanValue(
        $worksheet->getCell([$colIndexByField['sex'], $rowNumber])->getFormattedValue()
    );

    $plantillaItemNumber = cleanValue(
        $worksheet->getCell([$colIndexByField['plantilla_item_number'], $rowNumber])->getFormattedValue()
    );

    $position = cleanValue(
        $worksheet->getCell([$colIndexByField['position'], $rowNumber])->getFormattedValue()
    );

    $salaryGrade = cleanValue(
        $worksheet->getCell([$colIndexByField['salary_grade'], $rowNumber])->getFormattedValue()
    );

    $stepIncrement = cleanValue(
        $worksheet->getCell([$colIndexByField['step_increment'], $rowNumber])->getFormattedValue()
    );

    $originalAppointmentRaw =
        $worksheet->getCell([$colIndexByField['date_original_appointment'], $rowNumber])->getValue();

    $lastPromotionRaw =
        $worksheet->getCell([$colIndexByField['date_last_promotion'], $rowNumber])->getValue();

    $depedEmail = cleanValue(
        $worksheet->getCell([$colIndexByField['deped_email'], $rowNumber])->getFormattedValue()
    );

    /*
     * Skip completely empty rows.
     */

    $allValues = [
        $employeeNumber,
        $personnelType,
        $lastName,
        $firstName,
        $middleName,
        $sexRaw,
        $plantillaItemNumber,
        $position,
        $salaryGrade,
        $stepIncrement,
        $originalAppointmentRaw,
        $lastPromotionRaw,
        $depedEmail
    ];

    $hasAnyValue = false;

    foreach ($allValues as $value) {

        if ($value !== null && $value !== '') {
            $hasAnyValue = true;
            break;
        }
    }

    if (!$hasAnyValue) {
        continue;
    }


    /*
     * Convert dates.
     */

    $dateOriginalAppointment =
        parseExcelDate($originalAppointmentRaw);

    $dateLastPromotion =
        parseExcelDate($lastPromotionRaw);


    /*
     * Validation errors.
     */

    $errors = [];


    /*
     * Required fields.
     */

    // Load positions lookup once (supports matching by BOTH position_id and position_name)
    static $previewPositionsMap = null;
    static $previewPositionsById = null;
    if ($previewPositionsMap === null) {
        $previewPositionsMap = [];
        $previewPositionsById = [];
        $pRows = $pdo->query('SELECT position_id, position_name, plantilla_code FROM positions')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($pRows as $pr) {
            $item = [
                'position_id'    => (int) $pr['position_id'],
                'position_name'  => trim((string) $pr['position_name']),
                'plantilla_code' => strtoupper(trim((string) ($pr['plantilla_code'] ?? ''))),
            ];
            $previewPositionsById[$item['position_id']] = $item;
            $previewPositionsMap[strtolower(trim((string) $pr['position_name']))] = $item;
        }
    }

    if ($employeeNumber === '') {
        $errors[] = 'Employee number is required.';
    } else {
        $empNumCheck = persys_validate_employee_number($employeeNumber);
        if (!$empNumCheck['ok']) {
            $errors[] = $empNumCheck['error'];
        } else {
            $employeeNumber = $empNumCheck['value'];
        }
    }

    // Always normalize Last Name, First Name, Middle Name, and Plantilla Number to UPPERCASE for preview
    $lastName = persys_normalize_employee_name($lastName);
    $firstName = persys_normalize_employee_name($firstName);
    $middleName = persys_normalize_employee_name($middleName);
    $plantillaItemNumber = strtoupper(trim($plantillaItemNumber));

    if ($lastName === '') {
        $errors[] = 'Last name is required.';
    } elseif (preg_match('/\d/', $lastName)) {
        $errors[] = 'Last name must contain letters only (no numbers).';
    }

    if ($firstName === '') {
        $errors[] = 'First name is required.';
    } elseif (preg_match('/\d/', $firstName)) {
        $errors[] = 'First name must contain letters only (no numbers).';
    }

    if ($middleName !== '' && preg_match('/\d/', $middleName)) {
        $errors[] = 'Middle name must contain letters only (no numbers).';
    }

    $sexValue = '';
    if ($sexRaw === '') {
        $errors[] = 'Sex is required (Male or Female).';
    } else {
        $sexCheck = persys_validate_sex($sexRaw);
        if (!$sexCheck['ok']) {
            $errors[] = $sexCheck['error'];
        } else {
            $sexValue = $sexCheck['value'];
        }
    }

    // Resolve Position by numeric position_id OR by position_name (case-insensitive)
    $matchedPos = null;
    if ($position === '') {
        $errors[] = 'Position is required.';
    } elseif (ctype_digit($position) && isset($previewPositionsById[(int) $position])) {
        $matchedPos = $previewPositionsById[(int) $position];
        $position   = $matchedPos['position_name'];
    } else {
        $posKey = strtolower(preg_replace('/\s+/', ' ', $position));
        if (isset($previewPositionsMap[$posKey])) {
            $matchedPos = $previewPositionsMap[$posKey];
            $position   = $matchedPos['position_name'];
        } else {
            $errors[] = sprintf('Position "%s" is not in the Positions table.', $position);
        }
    }

    if ($plantillaItemNumber === '') {
        $errors[] = 'Plantilla item number is required.';
    } elseif ($matchedPos !== null) {
        $plantillaCheck = persys_validate_plantilla_number($plantillaItemNumber, $matchedPos['plantilla_code']);
        if (!$plantillaCheck['ok']) {
            $errors[] = $plantillaCheck['error'];
        } else {
            $plantillaItemNumber = $plantillaCheck['value'];
        }
    }

    if ($salaryGrade === '') {
        $errors[] = 'Salary grade is required.';
    }

    if ($stepIncrement === '') {
        $errors[] = 'Step increment is required.';
    }

    if ($dateOriginalAppointment === null) {
        $errors[] = 'Original appointment date is invalid or missing.';
    } else {
        $origCheck = DateValidator::validate(
            $dateOriginalAppointment,
            DateValidator::RULE_APPOINTMENT,
            ['required' => true, 'label' => 'Original appointment date']
        );
        if (!$origCheck['valid']) {
            $errors[] = $origCheck['error'];
        }
    }

    if ($lastPromotionRaw !== '' && $dateLastPromotion === null) {
        $errors[] = 'Last promotion date is invalid.';
    } elseif ($dateLastPromotion !== null) {
        $promoCheck = DateValidator::validate(
            $dateLastPromotion,
            DateValidator::RULE_APPOINTMENT,
            ['required' => false, 'label' => 'Last promotion date']
        );
        if (!$promoCheck['valid']) {
            $errors[] = $promoCheck['error'];
        } elseif ($dateOriginalAppointment !== null && $dateLastPromotion < $dateOriginalAppointment) {
            $errors[] = 'Last promotion date cannot be earlier than original appointment date.';
        }
    }

    if ($depedEmail === '') {
        $errors[] = 'DepEd email is required.';
    }


    /*
     * Salary grade validation (whole number 1 to 20, no negatives).
     */

    if ($salaryGrade !== '') {
        if (str_starts_with($salaryGrade, '-')) {
            $errors[] = 'Negative numbers are not allowed for Salary grade.';
        } elseif (!ctype_digit($salaryGrade) || (int) $salaryGrade < 1 || (int) $salaryGrade > 20) {
            $errors[] = 'Salary grade must be a whole number from 1 to 20.';
        }
    }


    /*
     * Step increment validation (whole number 1 to 5, no negatives).
     */

    if ($stepIncrement !== '') {
        if (str_starts_with($stepIncrement, '-')) {
            $errors[] = 'Negative numbers are not allowed for Step increment.';
        } elseif (!ctype_digit($stepIncrement) || (int) $stepIncrement < 1 || (int) $stepIncrement > 5) {
            $errors[] = 'Step increment must be a whole number from 1 to 5.';
        }
    }


    /*
     * Email validation.
     */

    if ($depedEmail !== '') {
        $depedEmail = persys_normalize_email($depedEmail);
        if (!filter_var($depedEmail, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Invalid DepEd email address.';
        }
    }


    /*
     * Personnel type validation (case-insensitive: Teaching / Non-Teaching).
     */

    $normalizedPersonnelType = normalizePersonnelType($personnelType);
    if ($normalizedPersonnelType !== null) {
        $personnelType = $normalizedPersonnelType;
    } else {
        $errors[] =
            'Personnel type must be Teaching or Non-Teaching.';
    }


    /*
     * Check duplicates against database.
     */

    $employeeNumberKey =
        strtolower($employeeNumber);

    $emailKey =
        strtolower($depedEmail);


    if (
        $employeeNumber !== '' &&
        in_array(
            $employeeNumberKey,
            $existingEmployeeNumbers,
            true
        )
    ) {

        $errors[] =
            'Employee number already exists in the database.';

        $duplicateCount++;
    }


    if (
        $depedEmail !== '' &&
        in_array(
            $emailKey,
            $existingEmails,
            true
        )
    ) {

        $errors[] =
            'DepEd email already exists in the database.';

        $duplicateCount++;
    }

    $plantillaKey = strtoupper($plantillaItemNumber);
    if (
        $plantillaKey !== '' &&
        in_array($plantillaKey, $existingPlantillas, true)
    ) {
        $errors[] = 'Plantilla item number already exists in the database.';
        $duplicateCount++;
    }


    /*
     * Check duplicates inside uploaded Excel.
     */

    if (
        $employeeNumber !== '' &&
        in_array(
            $employeeNumberKey,
            $fileEmployeeNumbers,
            true
        )
    ) {

        $errors[] =
            'Duplicate employee number in this Excel file.';

        $duplicateCount++;
    }


    if (
        $depedEmail !== '' &&
        in_array(
            $emailKey,
            $fileEmails,
            true
        )
    ) {

        $errors[] =
            'Duplicate DepEd email in this Excel file.';

        $duplicateCount++;
    }

    if (
        $plantillaKey !== '' &&
        in_array($plantillaKey, $filePlantillas, true)
    ) {
        $errors[] = 'Duplicate plantilla item number in this Excel file.';
        $duplicateCount++;
    }


    /*
     * Remember current row for future duplicate checking.
     */

    if ($employeeNumber !== '') {
        $fileEmployeeNumbers[] = $employeeNumberKey;
    }

    if ($depedEmail !== '') {
        $fileEmails[] = $emailKey;
    }

    if ($plantillaKey !== '') {
        $filePlantillas[] = $plantillaKey;
    }


    /*
     * Determine row status.
     */

    $status = empty($errors)
        ? 'valid'
        : 'invalid';


    if ($status === 'valid') {
        $validCount++;
    } else {
        $invalidCount++;
    }


    /*
     * Add row to preview.
     */

    $rows[] = [

        'excel_row' => $rowNumber,

        'employee_number' => $employeeNumber,
        'last_name' => $lastName,
        'first_name' => $firstName,
        'middle_name' => $middleName,
        'sex' => $sexValue,
        'plantilla_item_number' => $plantillaItemNumber,
        'position_id' => $matchedPos ? $matchedPos['position_id'] : null,
        'position' => $position,
        'salary_grade' => $salaryGrade,
        'step_increment' => $stepIncrement,

        'date_original_appointment' =>
            $dateOriginalAppointment,

        'date_last_promotion' =>
            $dateLastPromotion,

        'deped_email' => $depedEmail,
        'personnel_type' => $personnelType,

        'status' => $status,
        'errors' => $errors
    ];
}


/*
|--------------------------------------------------------------------------
| Return preview data
|--------------------------------------------------------------------------
*/

respond([

    'success' => true,

    'file_name' => $file['name'],

    'total_records' => count($rows),

    'valid_count' => $validCount,

    'invalid_count' => $invalidCount,

    'duplicate_count' => $duplicateCount,

    'existing_employee_numbers' => $existingEmployeeNumbers,

    'existing_emails' => $existingEmails,

    'existing_plantillas' => $existingPlantillas,

    'rows' => $rows

]);