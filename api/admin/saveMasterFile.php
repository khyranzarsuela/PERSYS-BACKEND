<?php
require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/database.php';
require_once dirname(__DIR__, 2) . '/DateValidator.php';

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

function isValidDate(?string $date): bool
{
    if ($date === null || $date === '') {
        return false;
    }

    $parsedDate = DateTime::createFromFormat(
        'Y-m-d',
        $date
    );

    return $parsedDate !== false
        && $parsedDate->format('Y-m-d') === $date;
}


/*
|--------------------------------------------------------------------------
| Request validation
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
| Read JSON body
|--------------------------------------------------------------------------
*/

$rawInput = file_get_contents('php://input');

$data = json_decode($rawInput, true);

if (!is_array($data)) {

    respond([
        'success' => false,
        'message' => 'Invalid JSON data received.'
    ], 400);
}

if (
    !isset($data['rows']) ||
    !is_array($data['rows'])
) {

    respond([
        'success' => false,
        'message' => 'No employee records were received.'
    ], 400);
}


/*
|--------------------------------------------------------------------------
| Basic row count validation
|--------------------------------------------------------------------------
*/

if (count($data['rows']) === 0) {

    respond([
        'success' => false,
        'message' => 'No employee records were found.'
    ], 400);
}


/*
|--------------------------------------------------------------------------
| Validate employee rows
|--------------------------------------------------------------------------
*/

$pdo = db();

// Load positions lookup map (by ID and lowercase position_name)
$positionsRows = $pdo->query('SELECT position_id, position_name, plantilla_code FROM positions')->fetchAll(PDO::FETCH_ASSOC);
$positionsById = [];
$positionsByName = [];
foreach ($positionsRows as $pr) {
    $pid = (int) $pr['position_id'];
    $pname = trim((string) $pr['position_name']);
    $pcode = strtoupper(trim((string) ($pr['plantilla_code'] ?? '')));
    $entry = ['position_id' => $pid, 'position_name' => $pname, 'plantilla_code' => $pcode];
    $positionsById[$pid] = $entry;
    $positionsByName[strtolower($pname)] = $entry;
}

$validRows = [];
$invalidRows = [];

$fileEmployeeNumbers = [];
$fileEmails = [];
$filePlantillas = [];
$filePlantillas = [];

foreach ($data['rows'] as $index => $row) {

    $displayRowNumber = $index + 1;

    if (!is_array($row)) {

        $invalidRows[] = [
            'row' => $displayRowNumber,
            'errors' => [
                'Invalid employee record.'
            ]
        ];

        continue;
    }


    /*
    |--------------------------------------------------------------------------
    | Read values
    |--------------------------------------------------------------------------
    */

    $employeeNumber = cleanValue(
        $row['employee_number'] ?? ''
    );

    $lastName = cleanValue(
        $row['last_name'] ?? ''
    );

    $firstName = cleanValue(
        $row['first_name'] ?? ''
    );

    $middleName = cleanValue(
        $row['middle_name'] ?? ''
    );

    $sexRaw = cleanValue(
        $row['sex'] ?? ''
    );

    $plantillaItemNumber = cleanValue(
        $row['plantilla_item_number'] ?? ''
    );

    $positionIdRaw = cleanValue(
        $row['position_id'] ?? ''
    );

    $position = cleanValue(
        $row['position'] ?? ''
    );

    $salaryGrade = cleanValue(
        $row['salary_grade'] ?? ''
    );

    $stepIncrement = cleanValue(
        $row['step_increment'] ?? ''
    );

    $dateOriginalAppointment = cleanValue(
        $row['date_original_appointment'] ?? ''
    );

    $dateLastPromotion = cleanValue(
        $row['date_last_promotion'] ?? ''
    );

    $depedEmail = cleanValue(
        $row['deped_email'] ?? ''
    );

    $personnelType = cleanValue(
        $row['personnel_type'] ?? ''
    );


    /*
    |--------------------------------------------------------------------------
    | Error collection
    |--------------------------------------------------------------------------
    */

    $errors = [];


    /*
    |--------------------------------------------------------------------------
    | Required fields
    |--------------------------------------------------------------------------
    */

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

    $lastName = persys_normalize_employee_name($lastName);
    $firstName = persys_normalize_employee_name($firstName);
    $middleName = persys_normalize_employee_name($middleName);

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

    // Validate Position against `positions` table (supports both position_id and position name)
    $matchedPosition = null;
    if ($positionIdRaw !== '' && ctype_digit($positionIdRaw) && isset($positionsById[(int) $positionIdRaw])) {
        $matchedPosition = $positionsById[(int) $positionIdRaw];
    } elseif ($position !== '' && ctype_digit($position) && isset($positionsById[(int) $position])) {
        $matchedPosition = $positionsById[(int) $position];
    } elseif ($position !== '') {
        $posKey = strtolower(preg_replace('/\s+/', ' ', $position));
        if (isset($positionsByName[$posKey])) {
            $matchedPosition = $positionsByName[$posKey];
        } else {
            $errors[] = sprintf('Position "%s" is not in the Positions table. Add it in Reference Data first.', $position);
        }
    } else {
        $errors[] = 'Position is required.';
    }

    if ($plantillaItemNumber === '') {
        $errors[] = 'Plantilla item number is required.';
    } elseif ($matchedPosition !== null) {
        $plantillaCheck = persys_validate_plantilla_number($plantillaItemNumber, $matchedPosition['plantilla_code']);
        if (!$plantillaCheck['ok']) {
            $errors[] = $plantillaCheck['error'];
        } else {
            $plantillaItemNumber = $plantillaCheck['value'];
        }
    } else {
        $plantillaItemNumber = strtoupper($plantillaItemNumber);
    }

    if ($salaryGrade === '') {
        $errors[] = 'Salary grade is required.';
    }

    if ($stepIncrement === '') {
        $errors[] = 'Step increment is required.';
    }

    if ($dateOriginalAppointment === '') {
        $errors[] = 'Original appointment date is required.';
    }

    if ($depedEmail === '') {
        $errors[] = 'DepEd email is required.';
    }

    if ($personnelType === '') {
        $errors[] = 'Personnel type is required.';
    }


    /*
    |--------------------------------------------------------------------------
    | Numeric validation
    |--------------------------------------------------------------------------
    */

    if ($salaryGrade !== '') {
        if (str_starts_with($salaryGrade, '-')) {
            $errors[] = 'Negative numbers are not allowed for Salary grade.';
        } elseif (!ctype_digit($salaryGrade) || (int) $salaryGrade < 1 || (int) $salaryGrade > 20) {
            $errors[] = 'Salary grade must be a whole number from 1 to 20.';
        }
    }

    if ($stepIncrement !== '') {
        if (str_starts_with($stepIncrement, '-')) {
            $errors[] = 'Negative numbers are not allowed for Step increment.';
        } elseif (!ctype_digit($stepIncrement) || (int) $stepIncrement < 1 || (int) $stepIncrement > 5) {
            $errors[] = 'Step increment must be a whole number from 1 to 5.';
        }
    }


    /*
    |--------------------------------------------------------------------------
    | Date validation (centralized server-driven DateValidator: appointment preset)
    |--------------------------------------------------------------------------
    */

    if ($dateOriginalAppointment !== '') {
        $origCheck = DateValidator::validate(
            $dateOriginalAppointment,
            DateValidator::RULE_APPOINTMENT,
            ['required' => true, 'label' => 'Original appointment date']
        );
        if (!$origCheck['valid']) {
            $errors[] = $origCheck['error'];
        }
    }

    if ($dateLastPromotion !== '') {
        $promoCheck = DateValidator::validate(
            $dateLastPromotion,
            DateValidator::RULE_APPOINTMENT,
            ['required' => false, 'label' => 'Last promotion date']
        );
        if (!$promoCheck['valid']) {
            $errors[] = $promoCheck['error'];
        } elseif ($dateOriginalAppointment !== '' && $dateLastPromotion < $dateOriginalAppointment) {
            $errors[] = 'Last promotion date cannot be earlier than original appointment date.';
        }
    }


    /*
    |--------------------------------------------------------------------------
    | Email validation
    |--------------------------------------------------------------------------
    */

    if ($depedEmail !== '') {
        $depedEmail = persys_normalize_email($depedEmail);
        if (!filter_var($depedEmail, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Invalid DepEd email address.';
        }
    }


    /*
    |--------------------------------------------------------------------------
    | Personnel type validation (case-insensitive)
    |--------------------------------------------------------------------------
    */

    $normalizedPersonnelType = normalizePersonnelType($personnelType);
    if ($normalizedPersonnelType !== null) {
        $personnelType = $normalizedPersonnelType;
    } else {
        $errors[] =
            'Personnel type must be Teaching or Non-Teaching.';
    }


    /*
    |--------------------------------------------------------------------------
    | Duplicate detection inside uploaded file
    |--------------------------------------------------------------------------
    */

    $employeeNumberKey =
        strtolower($employeeNumber);

    $emailKey =
        strtolower($depedEmail);


    if (
        $employeeNumber !== '' &&
        in_array(
            $employeeNumberKey,
            $fileEmployeeNumbers,
            true
        )
    ) {

        $errors[] =
            'Duplicate employee number in this upload.';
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
            'Duplicate DepEd email in this upload.';
    }

    $plantillaKey = strtoupper($plantillaItemNumber);
    if (
        $plantillaKey !== '' &&
        isset($filePlantillas[$plantillaKey])
    ) {
        $errors[] = 'Duplicate plantilla item number in this upload.';
    }


    if ($employeeNumber !== '') {

        $fileEmployeeNumbers[] =
            $employeeNumberKey;
    }

    if ($depedEmail !== '') {

        $fileEmails[] =
            $emailKey;
    }

    if ($plantillaKey !== '') {
        $filePlantillas[$plantillaKey] = true;
    }


    /*
    |--------------------------------------------------------------------------
    | Store result
    |--------------------------------------------------------------------------
    */

    if (empty($errors)) {

        $validRows[] = [
            'excel_row' =>
                $row['excel_row'] ?? $displayRowNumber,

            'employee_number' =>
                $employeeNumber,

            'last_name' =>
                $lastName,

            'first_name' =>
                $firstName,

            'middle_name' =>
                $middleName,

            'sex' =>
                $sexValue,

            'plantilla_item_number' =>
                $plantillaItemNumber,

            'position_id' =>
                $matchedPosition ? $matchedPosition['position_id'] : null,

            'position' =>
                $matchedPosition ? $matchedPosition['position_name'] : $position,

            'salary_grade' =>
                (int) $salaryGrade,

            'step_increment' =>
                (int) $stepIncrement,

            'date_original_appointment' =>
                $dateOriginalAppointment,

            'date_last_promotion' =>
                $dateLastPromotion !== ''
                    ? $dateLastPromotion
                    : null,

            'deped_email' =>
                $depedEmail,

            'personnel_type' =>
                $personnelType
        ];

    } else {

        $invalidRows[] = [
            'row' =>
                $row['excel_row'] ?? $displayRowNumber,

            'errors' =>
                $errors
        ];
    }
}


/*
|--------------------------------------------------------------------------
| Database duplicate checking
|--------------------------------------------------------------------------
*/

$existingEmployees = $pdo
    ->query("
        SELECT
            employee_number,
            deped_email,
            plantilla_item_number
        FROM employees
    ")
    ->fetchAll();

$existingEmployeeNumbers = [];
$existingEmails = [];
$existingPlantillas = [];

foreach ($existingEmployees as $employee) {

    $existingEmployeeNumbers[] =
        strtolower(
            trim($employee['employee_number'])
        );

    $existingEmails[] =
        strtolower(
            trim($employee['deped_email'])
        );

    if (!empty($employee['plantilla_item_number'])) {
        $existingPlantillas[] = strtoupper(trim((string) $employee['plantilla_item_number']));
    }
}


/*
|--------------------------------------------------------------------------
| Check valid rows against database
|--------------------------------------------------------------------------
*/

$finalValidRows = [];

foreach ($validRows as $row) {

    $errors = [];

    $employeeNumberKey =
        strtolower($row['employee_number']);

    $emailKey =
        strtolower($row['deped_email']);


    if (
        in_array(
            $employeeNumberKey,
            $existingEmployeeNumbers,
            true
        )
    ) {

        $errors[] =
            'Employee number already exists in the database.';
    }


    if (
        in_array(
            $emailKey,
            $existingEmails,
            true
        )
    ) {

        $errors[] =
            'DepEd email already exists in the database.';
    }

    if (
        $row['plantilla_item_number'] !== '' &&
        in_array(strtoupper($row['plantilla_item_number']), $existingPlantillas, true)
    ) {
        $errors[] = 'Plantilla item number already exists in the database.';
    }


    if (empty($errors)) {

        $finalValidRows[] = $row;

    } else {

        $invalidRows[] = [
            'row' =>
                $row['excel_row'],

            'errors' =>
                $errors
        ];
    }
}


/*
|--------------------------------------------------------------------------
| Stop if there are invalid records
|--------------------------------------------------------------------------
*/

if (!empty($invalidRows)) {

    respond([
        'success' => false,
        'message' =>
            'Some employee records contain errors. No records were imported.',
        'valid_count' =>
            count($finalValidRows),
        'invalid_count' =>
            count($invalidRows),
        'invalid_rows' =>
            $invalidRows
    ], 422);
}


/*
|--------------------------------------------------------------------------
| Insert employees into database
|--------------------------------------------------------------------------
*/

try {

    $pdo->beginTransaction();

    $insertEmployee = $pdo->prepare("
        INSERT INTO employees (
            employee_number,
            personnel_type,
            last_name,
            first_name,
            middle_name,
            sex,
            plantilla_item_number,
            position_id,
            salary_grade,
            step_increment,
            date_original_appointment,
            date_last_promotion,
            deped_email
        )
        VALUES (
            :employee_number,
            :personnel_type,
            :last_name,
            :first_name,
            :middle_name,
            :sex,
            :plantilla_item_number,
            :position_id,
            :salary_grade,
            :step_increment,
            :date_original_appointment,
            :date_last_promotion,
            :deped_email
        )
    ");

    $insertedCount = 0;

    foreach ($finalValidRows as $row) {

        $insertEmployee->execute([

            ':employee_number' =>
                $row['employee_number'],

            ':personnel_type' =>
                $row['personnel_type'],

            ':last_name' =>
                $row['last_name'],

            ':first_name' =>
                $row['first_name'],

            ':middle_name' =>
                $row['middle_name'] !== ''
                    ? $row['middle_name']
                    : null,

            ':sex' =>
                $row['sex'],

            ':plantilla_item_number' =>
                $row['plantilla_item_number'],

            ':position_id' =>
                $row['position_id'],

            ':salary_grade' =>
                $row['salary_grade'],

            ':step_increment' =>
                $row['step_increment'],

            ':date_original_appointment' =>
                $row['date_original_appointment'],

            ':date_last_promotion' =>
                $row['date_last_promotion'],

            ':deped_email' =>
                $row['deped_email']
        ]);

        $insertedCount++;
    }

    $pdo->commit();


    /*
    |--------------------------------------------------------------------------
    | Success response
    |--------------------------------------------------------------------------
    */

    respond([

        'success' => true,

        'message' =>
            'Employee records were successfully imported.',

        'inserted_count' =>
            $insertedCount

    ]);

} catch (Throwable $e) {

    /*
    |--------------------------------------------------------------------------
    | Rollback
    |--------------------------------------------------------------------------
    */

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'Master file import failed: ' .
        $e->getMessage()
    );

    respond([

        'success' => false,

        'message' =>
            'The employee records could not be imported. No changes were saved.'

    ], 500);
}