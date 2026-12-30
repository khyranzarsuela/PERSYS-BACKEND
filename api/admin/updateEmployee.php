<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/session.php';
require_once dirname(__DIR__, 2) . '/DateValidator.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function send_update_json(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function update_validation_error(string $message): never
{
    send_update_json(422, [
        'success' => false,
        'message' => $message
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    send_update_json(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

start_app_session();

try {
    if (!is_logged_in()) {
        send_update_json(401, [
            'success' => false,
            'message' => 'Please log in to continue.'
        ]);
    }

    // Only the admin view can access this endpoint.
    require_view_json(VIEW_ADMIN);
    require_principal_feature_json('can_edit_employees', 'Editing employees is disabled for Principal accounts.');

    $employeeIdRaw = $_POST['employee_id'] ?? '';

    if (
        !is_string($employeeIdRaw) ||
        !ctype_digit($employeeIdRaw) ||
        (int) $employeeIdRaw < 1
    ) {
        update_validation_error('Invalid employee ID.');
    }

    $employeeId = (int) $employeeIdRaw;

    $fields = [
        'employee_number',
        'last_name',
        'first_name',
        'middle_name',
        'sex',
        'plantilla_item_number',
        'position_id',
        'position',
        'salary_grade',
        'step_increment',
        'date_original_appointment',
        'date_last_promotion',
        'deped_email'
    ];

    $input = [];

    foreach ($fields as $field) {
        $value = $_POST[$field] ?? '';

        if (!is_string($value)) {
            update_validation_error('Invalid input for ' . $field . '.');
        }

        $input[$field] = trim($value);
    }

    $required = [
        'employee_number' => 'Employee number',
        'last_name' => 'Last name',
        'first_name' => 'First name',
        'sex' => 'Sex',
        'plantilla_item_number' => 'Plantilla item number',
        'salary_grade' => 'Salary grade',
        'step_increment' => 'Step increment',
        'date_original_appointment' => 'Date of original appointment',
        'deped_email' => 'DepEd email'
    ];

    foreach ($required as $field => $label) {
        if ($input[$field] === '') {
            update_validation_error($label . ' is required.');
        }
    }

    // Consistent casing normalization (uniform ALL CAPS for employee names)
    $input['last_name']   = persys_normalize_employee_name($input['last_name']);
    $input['first_name']  = persys_normalize_employee_name($input['first_name']);
    $input['middle_name'] = $input['middle_name'] !== ''
        ? persys_normalize_employee_name($input['middle_name'])
        : '';
    $input['deped_email'] = persys_normalize_email($input['deped_email']);

    $empNumCheck = persys_validate_employee_number($input['employee_number']);
    if (!$empNumCheck['ok']) {
        update_validation_error($empNumCheck['error']);
    }
    $input['employee_number'] = $empNumCheck['value'];

    $sexCheck = persys_validate_sex($input['sex']);
    if (!$sexCheck['ok']) {
        update_validation_error($sexCheck['error']);
    }
    $input['sex'] = $sexCheck['value'];

    if (str_starts_with($input['salary_grade'], '-')) {
        update_validation_error('Negative numbers are not allowed for Salary Grade.');
    }
    if (!ctype_digit($input['salary_grade']) || (int) $input['salary_grade'] < 1 || (int) $input['salary_grade'] > 20) {
        update_validation_error('Salary grade must be a whole number from 1 to 20.');
    }

    if (str_starts_with($input['step_increment'], '-')) {
        update_validation_error('Negative numbers are not allowed for Step Increment.');
    }
    if (!ctype_digit($input['step_increment']) || (int) $input['step_increment'] < 1 || (int) $input['step_increment'] > 5) {
        update_validation_error('Step increment must be a whole number from 1 to 5.');
    }

    // Centralized server-driven date validation (appointment_edit allows historical dates >= 1950-01-01 .. serverToday).
    $dateRangeCheck = DateValidator::validateRange(
        $input['date_original_appointment'],
        $input['date_last_promotion'],
        DateValidator::RULE_APPOINTMENT_EDIT,
        [
            'start_required' => true,
            'end_required'   => false,
            'start_label'    => 'Date of original appointment',
            'end_label'      => 'Date of last promotion',
        ]
    );
    if (!$dateRangeCheck['valid']) {
        update_validation_error($dateRangeCheck['error'] ?? 'Invalid employment date.');
    }

    if (!filter_var($input['deped_email'], FILTER_VALIDATE_EMAIL)) {
        update_validation_error('Invalid DepEd email address.');
    }

    $pdo = db();

    // Validate position against `positions` table
    $posRow = null;
    if ($input['position_id'] !== '' && ctype_digit($input['position_id'])) {
        $posStmt = $pdo->prepare('SELECT position_id, position_name, plantilla_code FROM positions WHERE position_id = ? LIMIT 1');
        $posStmt->execute([(int) $input['position_id']]);
        $posRow = $posStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } elseif ($input['position'] !== '') {
        $posStmt = $pdo->prepare('SELECT position_id, position_name, plantilla_code FROM positions WHERE LOWER(position_name) = LOWER(?) LIMIT 1');
        $posStmt->execute([$input['position']]);
        $posRow = $posStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if (!$posRow) {
        update_validation_error('Please select a valid Position from the available Positions list.');
    }

    $positionId    = (int) $posRow['position_id'];
    $plantillaCode = trim((string) ($posRow['plantilla_code'] ?? ''));

    $plantillaCheck = persys_validate_plantilla_number($input['plantilla_item_number'], $plantillaCode);
    if (!$plantillaCheck['ok']) {
        update_validation_error($plantillaCheck['error']);
    }
    $input['plantilla_item_number'] = $plantillaCheck['value'];

    $pdo->beginTransaction();

    // Lock the selected employee while updating.
 

    // Prevent incompatible account roles.
   

    // Exclude this employee from duplicate checks.
   
    // Lock the employee record while updating.
    $stmt = $pdo->prepare("
        SELECT employee_id
        FROM employees
        WHERE employee_id = :employee_id
        FOR UPDATE
    ");

    $stmt->execute([
        ':employee_id' => $employeeId
    ]);

    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$existing) {
        $pdo->rollBack();

        send_update_json(404, [
            'success' => false,
            'message' => 'Employee record not found.'
        ]);
    }

    // Check ALL account roles linked to this employee.
 

    
    // ================================================
    // CHECK DUPLICATE EMPLOYEE NUMBER
    // ================================================

    $check = $pdo->prepare("
        SELECT employee_id
        FROM employees
        WHERE employee_number = :employee_number
          AND employee_id <> :employee_id
        LIMIT 1
    ");

    $check->execute([
        ':employee_number' => $input['employee_number'],
        ':employee_id' => $employeeId
    ]);

    if ($check->fetch()) {
        $pdo->rollBack();

        send_update_json(409, [
            'success' => false,
            'message' => 'Employee number already belongs to another employee.'
        ]);
    }

    // ================================================
    // CHECK DUPLICATE DEPED EMAIL
    // ================================================

    $check = $pdo->prepare("
        SELECT employee_id
        FROM employees
        WHERE deped_email = :deped_email
          AND employee_id <> :employee_id
        LIMIT 1
    ");

    $check->execute([
        ':deped_email' => $input['deped_email'],
        ':employee_id' => $employeeId
    ]);

    if ($check->fetch()) {
        $pdo->rollBack();

        send_update_json(409, [
            'success' => false,
            'message' => 'DepEd email already belongs to another employee.'
        ]);
    }

    // ================================================
    // CHECK DUPLICATE PLANTILLA ITEM NUMBER
    // ================================================

    $check = $pdo->prepare("
        SELECT employee_id
        FROM employees
        WHERE plantilla_item_number = :plantilla_item_number
          AND employee_id <> :employee_id
        LIMIT 1
    ");

    $check->execute([
        ':plantilla_item_number' => $input['plantilla_item_number'],
        ':employee_id' => $employeeId
    ]);

    if ($check->fetch()) {
        $pdo->rollBack();

        send_update_json(409, [
            'success' => false,
            'message' => 'Plantilla item number already belongs to another employee.'
        ]);
    }

    // ================================================
    // UPDATE EMPLOYEE INFORMATION
    // ================================================

    $update = $pdo->prepare("
        UPDATE employees SET
            employee_number = :employee_number,
            last_name = :last_name,
            first_name = :first_name,
            middle_name = :middle_name,
            sex = :sex,
            plantilla_item_number = :plantilla_item_number,
            position_id = :position_id,
            salary_grade = :salary_grade,
            step_increment = :step_increment,
            date_original_appointment = :date_original_appointment,
            date_last_promotion = :date_last_promotion,
            deped_email = :deped_email
        WHERE employee_id = :employee_id
    ");

    $update->execute([
        ':employee_id' => $employeeId,
        ':employee_number' => $input['employee_number'],
        ':last_name' => $input['last_name'],
        ':first_name' => $input['first_name'],
        ':middle_name' => $input['middle_name'] !== ''
            ? $input['middle_name'] : null,
        ':sex' => $input['sex'],
        ':plantilla_item_number' => $input['plantilla_item_number'],
        ':position_id' => $positionId,
        ':salary_grade' => (int) $input['salary_grade'],
        ':step_increment' => (int) $input['step_increment'],
        ':date_original_appointment' =>
            $input['date_original_appointment'],
        ':date_last_promotion' =>
            $input['date_last_promotion'] !== ''
                ? $input['date_last_promotion'] : null,
        ':deped_email' => $input['deped_email']
    ]);

    // Save the transaction.
    $pdo->commit();

    // Return successful response.
    send_update_json(200, [
        'success' => true,
        'message' => 'Employee information updated successfully.',
        'data' => [
            'employee_id' => $employeeId
        ]
    ]);



} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('PERSYS update employee DB error: ' . $e->getMessage());

    if ($e->getCode() === '23000') {
        $errMsg = strtolower($e->getMessage());
        if (str_contains($errMsg, 'deped_email') || str_contains($errMsg, 'email')) {
            $dupMessage = 'DepEd email already belongs to another employee.';
        } elseif (str_contains($errMsg, 'employee_number')) {
            $dupMessage = 'Employee number already belongs to another employee.';
        } elseif (str_contains($errMsg, 'plantilla')) {
            $dupMessage = 'Plantilla item number already belongs to another employee.';
        } else {
            $dupMessage = 'Employee number, Plantilla item number, or DepEd email already exists.';
        }

        send_update_json(409, [
            'success' => false,
            'message' => $dupMessage
        ]);
    }

    send_update_json(500, [
        'success' => false,
        'message' => 'Unable to update employee information.'
    ]);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('PERSYS update employee error: ' . $e->getMessage());

    send_update_json(500, [
        'success' => false,
        'message' => 'An unexpected error occurred.'
    ]);
}
